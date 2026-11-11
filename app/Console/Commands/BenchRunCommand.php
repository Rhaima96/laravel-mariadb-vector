<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Step 2 of the benchmark: load the embeddings made by bench:embed into MariaDB (native vector)
 * and/or PostgreSQL (pgvector), build the HNSW index before or after the load, and measure
 * build time, query latency and result quality against exact neighbours computed in PHP
 * (independent of both databases).
 *
 * Databases come from docker-compose.bench.yml. Everything is local and single-client:
 * this is a measurement on one laptop, not a general MariaDB-vs-PostgreSQL verdict.
 */
class BenchRunCommand extends Command
{
    protected $signature = 'bench:run
        {--engine=mariadb,pgsql : mariadb, pgsql or both}
        {--build=before,after : Create the index before loading the rows, after, or both}
        {--m=6 : MariaDB index parameter M (comma-separated, e.g. 6,16). pgvector uses its defaults (m=16, ef_construction=64)}
        {--ef=20,40,100,500 : Search effort (mhnsw_ef_search / hnsw.ef_search), comma-separated}
        {--rows=0 : Use only the first N stored rows (0 = all)}
        {--limit=10 : Neighbours requested per query}
        {--exact-queries=20 : Queries used to time the exact (no index) search}
        {--shape=laravel : Query shape: laravel, binary or both. binary = MariaDB only, vector sent as a float32 hex literal (no vec_fromtext per row). pgvector always uses its normal query}
        {--mhnsw-cache= : Set MariaDB mhnsw_max_cache_size, e.g. 1G (global; default is 16M)}
        {--keep : Keep the tables}';

    protected $description = 'Benchmark step 2: MariaDB Vector vs pgvector on the same stored embeddings';

    private array $buildRows = [];

    private array $queryRows = [];

    private array $shapes = ['laravel'];

    public function handle(): int
    {
        ini_set('memory_limit', '-1');
        ini_set('serialize_precision', '7'); // short vector literals

        $dir = storage_path('app/bench');
        $meta = is_file($dir.'/meta.json') ? json_decode(file_get_contents($dir.'/meta.json'), true) : null;
        if (! $meta || empty($meta['dims']) || ! is_file($dir.'/corpus.bin')) {
            $this->error('Run bench:embed first.');

            return self::FAILURE;
        }

        $dims = (int) $meta['dims'];
        $rowBytes = $dims * 4;
        $stored = intdiv(filesize($dir.'/corpus.bin'), $rowBytes);
        $rows = (int) $this->option('rows') > 0 ? min((int) $this->option('rows'), $stored) : $stored;
        $limit = (int) $this->option('limit');
        $efs = array_map('intval', explode(',', $this->option('ef')));
        $builds = explode(',', $this->option('build'));
        $ms = array_map('intval', explode(',', $this->option('m')));
        $engines = explode(',', $this->option('engine'));
        $this->shapes = explode(',', $this->option('shape'));

        $corpus = file_get_contents($dir.'/corpus.bin', false, null, 0, $rows * $rowBytes);
        $queryBin = file_get_contents($dir.'/queries.bin');
        $queries = [];
        for ($i = 0; $i < intdiv(strlen($queryBin), $rowBytes); $i++) {
            $queries[] = array_values(unpack('g'.$dims, $queryBin, $i * $rowBytes));
        }

        $this->info(sprintf('%d rows x %d dims (%s), %d queries, LIMIT %d', $rows, $dims, $meta['model'], count($queries), $limit));

        $truth = $this->truth($queries, $corpus, $dims, $rows, $limit, $dir.'/truth-'.$rows.'-'.$limit.'.json');

        $this->defineConnections();

        foreach ($engines as $engine) {
            try {
                $this->runEngine($engine, $builds, $ms, $efs, $corpus, $dims, $rows, $queries, $truth, $limit);
            } catch (Throwable $e) {
                $this->error("Engine $engine failed: ".$e->getMessage());
            }
        }

        $this->newLine();
        $this->info('Index build (rows loaded + index created)');
        $this->table(['engine', 'index built', 'M', 'load s', 'index s', 'total s'], $this->buildRows);
        $this->newLine();
        $this->info("Queries (LIMIT $limit, single client, $rows rows)");
        $this->table(['engine', 'shape', 'index built', 'M', 'ef', 'avg ms', 'p50', 'p95', 'p99', 'recall@'.$limit, 'distance ratio', 'index used'], $this->queryRows);
        $this->line('recall = share of the true nearest neighbours returned; distance ratio = returned distances / true distances (1.000 = same quality).');

        return self::SUCCESS;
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

    private function runEngine(string $engine, array $builds, array $ms, array $efs, string $corpus, int $dims, int $rows, array $queries, array $truth, int $limit): void
    {
        $this->newLine();
        $this->info("=== $engine ===");
        $conn = 'bench_'.$engine;

        if ($engine === 'pgsql') {
            if (! extension_loaded('pdo_pgsql')) {
                throw new \RuntimeException('PHP extension pdo_pgsql is missing (needed for PostgreSQL).');
            }
            DB::connection($conn)->statement('create extension if not exists vector');
            $this->line('PostgreSQL: '.DB::connection($conn)->scalar('select version()'));
            $this->line('pgvector '.DB::connection($conn)->scalar("select extversion from pg_extension where extname = 'vector'")
                .', shared_buffers='.DB::connection($conn)->scalar('show shared_buffers')
                .', maintenance_work_mem='.DB::connection($conn)->scalar('show maintenance_work_mem')
                .', max_parallel_maintenance_workers='.DB::connection($conn)->scalar('show max_parallel_maintenance_workers'));
        } else {
            if ($this->option('mhnsw-cache')) {
                try {
                    DB::connection($conn)->statement('set global mhnsw_max_cache_size = '.$this->bytes($this->option('mhnsw-cache')));
                } catch (Throwable $e) {
                    $this->warn('Could not set mhnsw_max_cache_size: '.$e->getMessage());
                }
            }
            $this->line('MariaDB: '.DB::connection($conn)->scalar('select version()'));
            $this->line('innodb_buffer_pool_size='.DB::connection($conn)->scalar('select @@innodb_buffer_pool_size')
                .', mhnsw_max_cache_size='.DB::connection($conn)->scalar('select @@global.mhnsw_max_cache_size'));
        }

        // Exact search, no index: reference point on the same engine.
        $plain = "b_{$engine}_plain";
        $this->createTable($conn, $engine, $plain, $dims);
        $this->line("Loading $plain (no index)...");
        $this->load($conn, $engine, $plain, $corpus, $dims, $rows);
        $this->analyze($conn, $engine, $plain);
        $this->timeExact($conn, $engine, $plain, $queries, $limit);

        foreach ($engine === 'mariadb' ? $ms : [0] as $m) {
            foreach ($builds as $build) {
                $table = $engine === 'mariadb' ? "b_{$engine}_{$build}_m{$m}" : "b_{$engine}_{$build}";
                $this->newLine();
                $this->line("-- $table: index created $build the load".($engine === 'mariadb' ? ", M=$m" : ' (pgvector defaults)'));

                $this->createTable($conn, $engine, $table, $dims);
                $indexSeconds = 0.0;
                if ($build === 'before') {
                    $indexSeconds += $this->createIndex($conn, $engine, $table, $m);
                }
                $loadSeconds = $this->load($conn, $engine, $table, $corpus, $dims, $rows);
                if ($build === 'after') {
                    $indexSeconds += $this->createIndex($conn, $engine, $table, $m);
                }
                $this->analyze($conn, $engine, $table);
                $this->line(sprintf('   load %.1fs, index %.1fs', $loadSeconds, $indexSeconds));
                $this->buildRows[] = [$engine, $build, $engine === 'mariadb' ? $m : 'm=16', sprintf('%.1f', $loadSeconds), sprintf('%.1f', $indexSeconds), sprintf('%.1f', $loadSeconds + $indexSeconds)];

                $this->measure($conn, $engine, $table, $build, $engine === 'mariadb' ? (string) $m : 'm=16', $efs, $queries, $truth, $limit);

                if (! $this->option('keep')) {
                    DB::connection($conn)->statement("drop table if exists $table");
                }
            }
        }

        if (! $this->option('keep')) {
            DB::connection($conn)->statement("drop table if exists $plain");
        }
    }

    private function createTable(string $conn, string $engine, string $table, int $dims): void
    {
        $db = DB::connection($conn);
        $db->statement("drop table if exists $table");
        $db->statement($engine === 'mariadb'
            ? "create table $table (id bigint unsigned not null auto_increment primary key, embedding vector($dims) not null) engine=InnoDB"
            : "create table $table (id bigserial primary key, embedding vector($dims) not null)");
    }

    private function createIndex(string $conn, string $engine, string $table, int $m): float
    {
        $start = microtime(true);
        DB::connection($conn)->statement($engine === 'mariadb'
            ? "alter table $table add vector index (embedding) M=$m DISTANCE=cosine"
            : "create index {$table}_hnsw on $table using hnsw (embedding vector_cosine_ops)");

        return microtime(true) - $start;
    }

    private function analyze(string $conn, string $engine, string $table): void
    {
        DB::connection($conn)->statement($engine === 'mariadb' ? "analyze table $table" : "analyze $table");
    }

    /** Insert all rows in batches; returns the seconds spent in the database. */
    private function load(string $conn, string $engine, string $table, string $corpus, int $dims, int $rows): float
    {
        $rowBytes = $dims * 4;
        $placeholder = $engine === 'mariadb' ? '(vec_fromtext(?))' : '(?::vector)';
        $seconds = 0.0;

        for ($from = 0; $from < $rows; $from += 200) {
            $n = min(200, $rows - $from);
            $bindings = [];
            for ($r = $from; $r < $from + $n; $r++) {
                $bindings[] = json_encode(array_values(unpack('g'.$dims, $corpus, $r * $rowBytes)));
            }
            $start = microtime(true);
            DB::connection($conn)->insert("insert into $table (embedding) values ".implode(',', array_fill(0, $n, $placeholder)), $bindings);
            $seconds += microtime(true) - $start;

            if ((($from / 200) % 50) === 0 && $from > 0) {
                $this->line(sprintf('   %d / %d rows (%.0fs in the database)', $from + $n, $rows, $seconds));
            }
        }

        return $seconds;
    }

    /** Shapes that apply to this engine: pgvector has only the normal one. */
    private function shapesFor(string $engine): array
    {
        return $engine === 'mariadb' ? $this->shapes : ['laravel'];
    }

    /** @return array{0: string, 1: array} SQL and bindings for the nearest-neighbour query */
    private function sqlFor(string $conn, string $shape, string $table, array $vector, int $limit): array
    {
        if ($shape === 'binary') {
            $hex = bin2hex(pack('g*', ...$vector)); // float32 little-endian, what MariaDB stores
            return ["select id, vec_distance_cosine(embedding, x'$hex') as distance from $table order by distance limit $limit", []];
        }
        $q = DB::connection($conn)->table($table)->select('id')
            ->selectVectorDistance('embedding', $vector, as: 'distance')
            ->orderByVectorDistance('embedding', $vector)
            ->limit($limit);

        return [$q->toSql(), $q->getBindings()];
    }

    private function fetchNearest(string $conn, string $shape, string $table, array $vector, int $limit): array
    {
        [$sql, $bindings] = $this->sqlFor($conn, $shape, $table, $vector, $limit);

        return DB::connection($conn)->select($sql, $bindings);
    }

    private function timeExact(string $conn, string $engine, string $table, array $queries, int $limit): void
    {
        $n = min((int) $this->option('exact-queries'), count($queries));
        $scan = [];
        for ($i = 0; $i < $n; $i++) {
            $s = microtime(true);
            DB::connection($conn)->table($table)->whereVectorDistanceLessThan('embedding', $queries[$i], 2.0)->count();
            $scan[] = (microtime(true) - $s) * 1000;
        }
        $this->line(sprintf('   distance computed for every row (count WHERE) = %.0f ms (mean of %d queries)', array_sum($scan) / $n, $n));

        foreach ($this->shapesFor($engine) as $shape) {
            $topk = [];
            for ($i = 0; $i < $n; $i++) {
                $s = microtime(true);
                $this->fetchNearest($conn, $shape, $table, $queries[$i], $limit);
                $topk[] = (microtime(true) - $s) * 1000;
            }
            $this->line(sprintf('   exact search without index, shape %s: ORDER BY distance LIMIT %d = %.0f ms (mean of %d queries)', $shape, $limit, array_sum($topk) / $n, $n));
            $this->queryRows[] = [$engine, $shape, 'none (exact)', '-', '-', sprintf('%.0f', array_sum($topk) / $n), '', '', '', '100%', '1.000', 'no'];
        }
    }

    private function measure(string $conn, string $engine, string $table, string $build, string $m, array $efs, array $queries, array $truth, int $limit): void
    {
        $db = DB::connection($conn);

        foreach ($efs as $ef) {
            $db->statement($engine === 'mariadb' ? "set session mhnsw_ef_search = $ef" : "set hnsw.ef_search = $ef");

            foreach ($this->shapesFor($engine) as $shape) {
                foreach ($queries as $v) { // warm-up pass, not timed
                    $this->fetchNearest($conn, $shape, $table, $v, $limit);
                }

                $times = [];
                $hits = 0;
                $ratioSum = 0.0;
                foreach ($queries as $qi => $v) {
                    $start = microtime(true);
                    $result = collect($this->fetchNearest($conn, $shape, $table, $v, $limit));
                    $times[] = (microtime(true) - $start) * 1000;

                    $ids = $result->pluck('id')->map(fn ($id) => (int) $id)->all();
                    $dist = $result->pluck('distance')->map(fn ($d) => (float) $d)->all();
                    $hits += count(array_intersect($ids, $truth[$qi]['ids']));
                    $ratioSum += array_sum($dist) / max(array_sum($truth[$qi]['d']), 1e-9);
                }
                sort($times);
                $pick = fn (float $p) => $times[(int) floor($p * (count($times) - 1))];

                $this->queryRows[] = [
                    $engine, $shape, $build, $m, $ef,
                    sprintf('%.1f', array_sum($times) / count($times)),
                    sprintf('%.1f', $pick(0.5)), sprintf('%.1f', $pick(0.95)), sprintf('%.1f', $pick(0.99)),
                    sprintf('%.1f%%', 100 * $hits / (count($queries) * $limit)),
                    sprintf('%.3f', $ratioSum / count($queries)),
                    $this->indexUsed($conn, $engine, $shape, $table, $queries[0], $limit) ? 'yes' : 'NO',
                ];
            }
        }
    }

    private function indexUsed(string $conn, string $engine, string $shape, string $table, array $vector, int $limit): bool
    {
        [$sql, $bindings] = $this->sqlFor($conn, $shape, $table, $vector, $limit);
        $plan = DB::connection($conn)->select('explain '.$sql, $bindings);
        if ($engine === 'mariadb') {
            return ! empty(((array) $plan[0])['key']); // single-table query: first row is the table
        }

        return str_contains(implode("\n", array_map(fn ($row) => (string) array_values((array) $row)[0], $plan)), 'Index Scan');
    }

    /** Exact nearest neighbours by brute force in PHP, cached on disk. */
    private function truth(array $queries, string $corpus, int $dims, int $rows, int $k, string $file): array
    {
        if (is_file($file)) {
            $this->line('Exact neighbours: loaded from '.basename($file));

            return json_decode(file_get_contents($file), true);
        }

        $this->line('Computing exact neighbours in PHP (one time per size; a few minutes)...');
        $nq = count($queries);
        $unit = [];
        foreach ($queries as $qi => $v) {
            $norm = sqrt(array_sum(array_map(fn ($x) => $x * $x, $v)));
            $unit[$qi] = array_merge([0], array_map(fn ($x) => $x / $norm, $v)); // 1-indexed, like unpack()
        }

        $best = array_fill(0, $nq, []);
        $threshold = array_fill(0, $nq, INF);
        $rowBytes = $dims * 4;
        $start = microtime(true);

        for ($r = 0; $r < $rows; $r++) {
            $row = unpack('g'.$dims, $corpus, $r * $rowBytes);
            $sum = 0.0;
            foreach ($row as $x) {
                $sum += $x * $x;
            }
            $inverseNorm = $sum > 0 ? 1 / sqrt($sum) : 0.0;

            for ($qi = 0; $qi < $nq; $qi++) {
                $u = $unit[$qi];
                $dot = 0.0;
                for ($d = 1; $d <= $dims; $d++) {
                    $dot += $u[$d] * $row[$d];
                }
                $distance = 1 - $dot * $inverseNorm;
                if ($distance < $threshold[$qi]) {
                    $best[$qi][] = [$distance, $r + 1];
                    usort($best[$qi], fn ($a, $b) => $a[0] <=> $b[0]);
                    if (count($best[$qi]) > $k) {
                        array_pop($best[$qi]);
                    }
                    if (count($best[$qi]) === $k) {
                        $threshold[$qi] = $best[$qi][$k - 1][0];
                    }
                }
            }

            if (($r + 1) % 5000 === 0) {
                $this->line(sprintf('   %d / %d rows (%.0fs)', $r + 1, $rows, microtime(true) - $start));
            }
        }

        $truth = [];
        foreach ($best as $qi => $list) {
            $truth[$qi] = ['ids' => array_column($list, 1), 'd' => array_column($list, 0)];
        }
        file_put_contents($file, json_encode($truth));

        return $truth;
    }

    private function bytes(string $value): int
    {
        $number = (int) $value;

        return match (strtoupper(substr($value, -1))) {
            'G' => $number * 1024 ** 3,
            'M' => $number * 1024 ** 2,
            'K' => $number * 1024,
            default => $number,
        };
    }
}
