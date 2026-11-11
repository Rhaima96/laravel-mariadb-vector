<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Filtered vector search: "WHERE tenant = X ORDER BY distance LIMIT k", the typical multi-tenant query.
 * Uses the embeddings stored by bench:embed.
 *
 * Two kinds of filter column:
 *  - random: uniform random integers, unrelated to the text (about 50%, 10%, 1% and 0.1% of the rows).
 *  - content: bucket of the row obtained with random hyperplanes on the embedding itself, so similar
 *    passages share a bucket (like the documents of one tenant). A query is filtered on ITS OWN bucket.
 *    The share of rows kept is measured, not nominal.
 * Phase A: vector index only. Phase B: vector index + a BTREE index on each filter column.
 * MariaDB is also run with the vector index ignored (IGNORE INDEX), i.e. the filter plus a scan.
 * Truth = exact filtered top-k from a MariaDB table without vector index (so MariaDB must be running).
 * One laptop, single client: a measurement, not a verdict.
 */
class BenchFilteredCommand extends Command
{
    protected $signature = 'bench:filtered
        {--engine=mariadb,pgsql}
        {--filters=random,content : random, content or both}
        {--rows=50000 : Use only the first N stored rows}
        {--queries=50 : Queries per filter column}
        {--limit=10}
        {--m=16 : MariaDB index parameter M}
        {--ef=100 : mhnsw_ef_search / hnsw.ef_search}
        {--mhnsw-cache=1G : MariaDB mhnsw_max_cache_size (global)}
        {--keep}';

    protected $description = 'Benchmark: vector search with a WHERE filter, MariaDB vs pgvector';

    /** column => distinct values (selectivity = 1 / n) */
    private const RANDOM = ['s2' => 2, 's10' => 10, 's100' => 100, 's1000' => 1000];

    /** column => number of hyperplane bits kept (2^bits buckets) */
    private const CONTENT = ['b3' => 3, 'b5' => 5, 'b7' => 7, 'b9' => 9];

    private const PLANES = 9;

    /** column => ['random'|'content', n] for the columns used in this run */
    private array $cols = [];

    private array $rowsOut = [];

    public function handle(): int
    {
        ini_set('memory_limit', '-1');
        ini_set('serialize_precision', '7');

        $dir = storage_path('app/bench');
        $meta = is_file($dir.'/meta.json') ? json_decode(file_get_contents($dir.'/meta.json'), true) : null;
        if (! $meta || empty($meta['dims']) || ! is_file($dir.'/corpus.bin')) {
            $this->error('Run bench:embed first.');

            return self::FAILURE;
        }
        $dims = (int) $meta['dims'];
        $rowBytes = $dims * 4;
        $rows = min((int) $this->option('rows'), intdiv(filesize($dir.'/corpus.bin'), $rowBytes));
        $limit = (int) $this->option('limit');
        $corpus = file_get_contents($dir.'/corpus.bin', false, null, 0, $rows * $rowBytes);
        $queryBin = file_get_contents($dir.'/queries.bin');
        $nQ = min((int) $this->option('queries'), intdiv(strlen($queryBin), $rowBytes));
        $queries = [];
        for ($i = 0; $i < $nQ; $i++) {
            $queries[] = array_values(unpack('g'.$dims, $queryBin, $i * $rowBytes));
        }

        $kinds = explode(',', (string) $this->option('filters'));
        if (in_array('random', $kinds, true)) {
            foreach (self::RANDOM as $c => $n) {
                $this->cols[$c] = ['random', $n];
            }
        }
        if (in_array('content', $kinds, true)) {
            foreach (self::CONTENT as $c => $n) {
                $this->cols[$c] = ['content', $n];
            }
        }
        if (! $this->cols) {
            $this->error('--filters must contain random and/or content.');

            return self::FAILURE;
        }

        // Random filters (fixed seed: identical in both engines, and identical to the first version of this command).
        mt_srand(7);
        $filters = [];
        for ($r = 0; $r < $rows; $r++) {
            foreach ($this->cols as $c => [$kind, $n]) {
                if ($kind === 'random') {
                    $filters[$r][$c] = mt_rand(0, $n - 1);
                }
            }
        }
        $wanted = [];
        $kept = []; // share of the rows kept by the filter, averaged over the queries
        foreach ($this->cols as $c => [$kind, $n]) {
            if ($kind === 'random') {
                for ($i = 0; $i < $nQ; $i++) {
                    $wanted[$c][$i] = mt_rand(0, $n - 1);
                }
                $kept[$c] = 1 / $n;
            }
        }

        if (in_array('content', $kinds, true)) {
            $this->computeContentBuckets($corpus, $dims, $rows, $queries, $filters, $wanted, $kept);
        }

        $this->info(sprintf('%d rows x %d dims, %d queries per filter column, LIMIT %d, M=%d, ef=%d, filters: %s', $rows, $dims, $nQ, $limit, $this->option('m'), $this->option('ef'), implode(',', $kinds)));
        $this->defineConnections();

        $truth = $this->truth($corpus, $dims, $rows, $filters, $queries, $wanted, $limit);

        foreach (explode(',', $this->option('engine')) as $engine) {
            try {
                $this->runEngine($engine, $corpus, $dims, $rows, $filters, $queries, $wanted, $truth, $kept, $limit);
            } catch (Throwable $e) {
                $this->error("Engine $engine failed: ".$e->getMessage());
            }
        }

        $this->newLine();
        $this->table(['engine', 'phase', 'variant', 'filter keeps', 'avg ms', 'p95 ms', 'rows returned (of '.$limit.')', 'recall@'.$limit.' vs exact filtered', 'plan'], $this->rowsOut);
        $this->line('recall = share of the true filtered neighbours returned (queries returning fewer rows lose recall). Phase A = vector index only; B = also BTREE indexes on the filter columns. "random" = filter unrelated to the text; "content" = filter on the query\'s own bucket of similar passages.');

        return self::SUCCESS;
    }

    /**
     * Bucket = sign pattern of the centred embedding against random hyperplanes; column bK keeps the first K bits.
     * A query is filtered on the bucket it falls in.
     */
    private function computeContentBuckets(string $corpus, int $dims, int $rows, array $queries, array &$filters, array &$wanted, array &$kept): void
    {
        $this->line('Computing content buckets (random hyperplanes, a few seconds to a minute)...');
        $rowBytes = $dims * 4;

        mt_srand(11);
        $planes = [];
        for ($j = 0; $j < self::PLANES; $j++) {
            for ($d = 0; $d < $dims; $d++) {
                $planes[$j][$d] = mt_rand() / mt_getrandmax() * 2 - 1;
            }
        }

        $mean = array_fill(0, $dims, 0.0);
        $n = min($rows, 5000);
        for ($r = 0; $r < $n; $r++) {
            $v = array_values(unpack('g'.$dims, $corpus, $r * $rowBytes));
            for ($d = 0; $d < $dims; $d++) {
                $mean[$d] += $v[$d] / $n;
            }
        }
        $offset = [];
        for ($j = 0; $j < self::PLANES; $j++) {
            $offset[$j] = 0.0;
            for ($d = 0; $d < $dims; $d++) {
                $offset[$j] += $mean[$d] * $planes[$j][$d];
            }
        }

        $signature = function (array $v) use ($planes, $offset, $dims): int {
            $s = 0;
            for ($j = 0; $j < self::PLANES; $j++) {
                $dot = 0.0;
                $p = $planes[$j];
                for ($d = 0; $d < $dims; $d++) {
                    $dot += $v[$d] * $p[$d];
                }
                $s = ($s << 1) | (($dot - $offset[$j]) > 0 ? 1 : 0);
            }

            return $s;
        };

        $counts = [];
        for ($r = 0; $r < $rows; $r++) {
            $s = $signature(array_values(unpack('g'.$dims, $corpus, $r * $rowBytes)));
            foreach ($this->cols as $c => [$kind, $bits]) {
                if ($kind === 'content') {
                    $value = $s >> (self::PLANES - $bits);
                    $filters[$r][$c] = $value;
                    $counts[$c][$value] = ($counts[$c][$value] ?? 0) + 1;
                }
            }
        }

        foreach ($queries as $i => $v) {
            $s = $signature($v);
            foreach ($this->cols as $c => [$kind, $bits]) {
                if ($kind === 'content') {
                    $wanted[$c][$i] = $s >> (self::PLANES - $bits);
                }
            }
        }
        foreach ($this->cols as $c => [$kind, $bits]) {
            if ($kind === 'content') {
                $kept[$c] = array_sum(array_map(fn ($value) => ($counts[$c][$value] ?? 0) / $rows, $wanted[$c])) / count($wanted[$c]);
            }
        }
    }

    private function defineConnections(): void
    {
        config(['database.connections.bench_mariadb' => [
            'driver' => 'mariadb', 'host' => '127.0.0.1', 'port' => 3309, 'database' => 'bench',
            'username' => 'root', 'password' => 'bench', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '', 'strict' => true,
        ]]);
        config(['database.connections.bench_pgsql' => [
            'driver' => 'pgsql', 'host' => '127.0.0.1', 'port' => 5433, 'database' => 'bench',
            'username' => 'bench', 'password' => 'bench', 'charset' => 'utf8',
            'prefix' => '', 'search_path' => 'public', 'sslmode' => 'prefer',
        ]]);
    }

    private function createTable(string $engine, string $table, int $dims): void
    {
        $db = DB::connection('bench_'.$engine);
        $db->statement("drop table if exists $table");
        $cols = implode(', ', array_map(fn ($c) => "$c int not null", array_keys($this->cols)));
        $db->statement($engine === 'mariadb'
            ? "create table $table (id bigint unsigned not null auto_increment primary key, embedding vector($dims) not null, $cols) engine=InnoDB"
            : "create table $table (id bigserial primary key, embedding vector($dims) not null, $cols)");
    }

    private function load(string $engine, string $table, string $corpus, int $dims, int $rows, array $filters): void
    {
        $rowBytes = $dims * 4;
        $names = array_keys($this->cols);
        $one = ($engine === 'mariadb' ? '(vec_fromtext(?)' : '(?::vector').str_repeat(',?', count($names)).')';
        for ($from = 0; $from < $rows; $from += 200) {
            $n = min(200, $rows - $from);
            $bindings = [];
            for ($r = $from; $r < $from + $n; $r++) {
                $bindings[] = json_encode(array_values(unpack('g'.$dims, $corpus, $r * $rowBytes)));
                foreach ($names as $c) {
                    $bindings[] = $filters[$r][$c];
                }
            }
            DB::connection('bench_'.$engine)->insert("insert into $table (embedding,".implode(',', $names).') values '.implode(',', array_fill(0, $n, $one)), $bindings);
        }
    }

    /** @return array{0: string, 1: array} */
    private function sqlFor(string $engine, string $table, string $col, int $value, array $vector, int $limit, bool $ignoreVectorIndex = false): array
    {
        if ($engine === 'mariadb') {
            $hex = bin2hex(pack('g*', ...$vector)); // binary shape: no vec_fromtext per row
            $ignore = $ignoreVectorIndex ? ' ignore index (embedding)' : '';

            return ["select id, vec_distance_cosine(embedding, x'$hex') as distance from $table$ignore where $col = ? order by distance limit $limit", [$value]];
        }
        $text = json_encode($vector);

        return ["select id, embedding <=> ?::vector as distance from $table where $col = ? order by embedding <=> ?::vector limit $limit", [$text, $value, $text]];
    }

    /** Exact filtered neighbours from a MariaDB table without vector index. */
    private function truth(string $corpus, int $dims, int $rows, array $filters, array $queries, array $wanted, int $limit): array
    {
        $this->line('Computing exact filtered neighbours (MariaDB, no vector index)...');
        $this->createTable('mariadb', 'b_filt_truth', $dims);
        $this->load('mariadb', 'b_filt_truth', $corpus, $dims, $rows, $filters);
        $truth = [];
        foreach (array_keys($this->cols) as $col) {
            foreach ($queries as $i => $v) {
                [$sql, $b] = $this->sqlFor('mariadb', 'b_filt_truth', $col, $wanted[$col][$i], $v, $limit);
                $truth[$col][$i] = array_map(fn ($r) => (int) $r->id, DB::connection('bench_mariadb')->select($sql, $b));
            }
        }
        DB::connection('bench_mariadb')->statement('drop table if exists b_filt_truth');

        return $truth;
    }

    private function runEngine(string $engine, string $corpus, int $dims, int $rows, array $filters, array $queries, array $wanted, array $truth, array $kept, int $limit): void
    {
        $conn = 'bench_'.$engine;
        $db = DB::connection($conn);
        $table = "b_filt_$engine";
        $ef = (int) $this->option('ef');

        $this->newLine();
        $this->info("=== $engine ===");
        if ($engine === 'pgsql') {
            $db->statement('create extension if not exists vector');
            $this->line('PostgreSQL '.$db->scalar('show server_version').', pgvector '.$db->scalar("select extversion from pg_extension where extname = 'vector'"));
        } else {
            $db->statement('set global mhnsw_max_cache_size = '.$this->bytes((string) $this->option('mhnsw-cache')));
            $this->line('MariaDB '.$db->scalar('select version()'));
        }

        $this->createTable($engine, $table, $dims);
        $this->line('Loading...');
        $this->load($engine, $table, $corpus, $dims, $rows, $filters);

        $this->line('Vector index...');
        $db->statement($engine === 'mariadb'
            ? "alter table $table add vector index (embedding) M=".(int) $this->option('m').' DISTANCE=cosine'
            : "create index {$table}_hnsw on $table using hnsw (embedding vector_cosine_ops)");
        $db->statement($engine === 'mariadb' ? "analyze table $table" : "analyze $table");
        $db->statement($engine === 'mariadb' ? "set session mhnsw_ef_search = $ef" : "set hnsw.ef_search = $ef");

        // name => [pgvector iterative_scan setting | null, MariaDB: ignore the vector index?]
        $variants = $engine === 'mariadb'
            ? ['default' => [null, false], 'vector index ignored' => [null, true]]
            : ['no iterative scan' => ['off', false], 'iterative relaxed_order' => ['relaxed_order', false]];

        foreach (['A' => 'vector index only', 'B' => 'vector index + BTREE on filters'] as $phase => $label) {
            if ($phase === 'B') {
                $this->line('Adding BTREE indexes on the filter columns...');
                foreach (array_keys($this->cols) as $col) {
                    $db->statement("create index {$table}_$col on $table ($col)");
                }
                $db->statement($engine === 'mariadb' ? "analyze table $table" : "analyze $table");
            }
            $this->line("Phase $phase: $label");

            foreach ($variants as $name => [$setting, $ignore]) {
                if ($engine === 'pgsql') {
                    $db->statement('set hnsw.iterative_scan = '.$setting);
                }
                foreach ($this->cols as $col => [$kind, $n]) {
                    $this->rowsOut[] = $this->measure($engine, $phase, $name, $ignore, $table, $col, $kind, $kept[$col], $queries, $wanted, $truth, $limit);
                }
            }
        }

        if (! $this->option('keep')) {
            $db->statement("drop table if exists $table");
        }
    }

    private function measure(string $engine, string $phase, string $variant, bool $ignore, string $table, string $col, string $kind, float $share, array $queries, array $wanted, array $truth, int $limit): array
    {
        $db = DB::connection('bench_'.$engine);
        foreach ($queries as $i => $v) { // warm-up, not timed
            [$sql, $b] = $this->sqlFor($engine, $table, $col, $wanted[$col][$i], $v, $limit, $ignore);
            $db->select($sql, $b);
        }

        $times = [];
        $returned = $hits = $expected = 0;
        foreach ($queries as $i => $v) {
            [$sql, $b] = $this->sqlFor($engine, $table, $col, $wanted[$col][$i], $v, $limit, $ignore);
            $s = microtime(true);
            $res = $db->select($sql, $b);
            $times[] = (microtime(true) - $s) * 1000;

            $ids = array_map(fn ($r) => (int) $r->id, $res);
            $returned += count($ids);
            $hits += count(array_intersect($ids, $truth[$col][$i]));
            $expected += count($truth[$col][$i]);
        }
        sort($times);

        [$sql, $b] = $this->sqlFor($engine, $table, $col, $wanted[$col][0], $queries[0], $limit, $ignore);
        $plan = $db->select('explain '.$sql, $b);
        if ($engine === 'mariadb') {
            $r = (array) $plan[0];
            $planText = ($r['type'] ?? '-').' / key='.($r['key'] ?? 'NULL');
        } else {
            $lines = array_map(fn ($row) => trim((string) array_values((array) $row)[0]), $plan);
            $scan = array_values(array_filter($lines, fn ($l) => str_contains($l, 'Scan')));
            $planText = preg_replace('/\s*\(cost.*$/', '', $scan[0] ?? $lines[0]);
        }

        return [
            $engine, $phase, $variant,
            sprintf('%s %s%% of rows', $kind, rtrim(rtrim(number_format(100 * $share, 2), '0'), '.')),
            sprintf('%.1f', array_sum($times) / count($times)),
            sprintf('%.1f', $times[(int) floor(0.95 * (count($times) - 1))]),
            sprintf('%.1f', $returned / count($queries)),
            sprintf('%.1f%%', 100 * $hits / max($expected, 1)),
            $planText,
        ];
    }

    private function bytes(string $value): int
    {
        $n = (int) $value;
        $unit = strtoupper(substr(trim($value), -1));

        return match ($unit) {
            'K' => $n * 1024,
            'M' => $n * 1024 ** 2,
            'G' => $n * 1024 ** 3,
            default => $n,
        };
    }
}
