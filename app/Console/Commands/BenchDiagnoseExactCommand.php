<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use PDO;

/**
 * Why is "ORDER BY vec_distance_cosine(col, vec_fromtext(...)) LIMIT 10" so slow in MariaDB WITHOUT a
 * vector index? First run showed: the sort is not the cost; evaluating vec_fromtext() once PER ROW is
 * (user variable: 23 ms, same query with the text vector in the SQL: 1,070 ms for 20,000 rows).
 * This version also tries ways around it (binary parameter, hex literal, one-row join) and checks, on the
 * same table WITH a vector index, which shapes still use the index.
 */
class BenchDiagnoseExactCommand extends Command
{
    protected $signature = 'bench:diagnose-exact {--rows=20000} {--runs=3}';

    protected $description = 'Find why exact top-k (no vector index) is slow in MariaDB, and ways around it';

    public function handle(): int
    {
        ini_set('memory_limit', '-1');
        ini_set('serialize_precision', '7');

        $dir = storage_path('app/bench');
        $meta = is_file($dir.'/meta.json') ? json_decode(file_get_contents($dir.'/meta.json'), true) : null;
        if (! $meta || ! is_file($dir.'/corpus.bin')) {
            $this->error('Run bench:embed first.');

            return self::FAILURE;
        }
        $dims = (int) $meta['dims'];
        $rowBytes = $dims * 4;
        $rows = min((int) $this->option('rows'), intdiv(filesize($dir.'/corpus.bin'), $rowBytes));
        $runs = max(1, (int) $this->option('runs'));

        config(['database.connections.bench_mariadb' => [
            'driver' => 'mariadb', 'host' => '127.0.0.1', 'port' => 3309, 'database' => 'bench',
            'username' => 'root', 'password' => 'bench', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '', 'strict' => true,
        ]]);
        $db = DB::connection('bench_mariadb');
        $pdo = $db->getPdo();

        $this->info('MariaDB '.$db->scalar('select version()')." - $rows rows x $dims dims");

        $table = 'b_diag';
        $db->statement("drop table if exists $table");
        $db->statement("create table $table (id bigint unsigned not null auto_increment primary key, embedding vector($dims) not null) engine=InnoDB");

        $corpus = file_get_contents($dir.'/corpus.bin', false, null, 0, $rows * $rowBytes);
        for ($from = 0; $from < $rows; $from += 200) {
            $n = min(200, $rows - $from);
            $bindings = [];
            for ($r = $from; $r < $from + $n; $r++) {
                $bindings[] = json_encode(array_values(unpack('g'.$dims, $corpus, $r * $rowBytes)));
            }
            $db->insert("insert into $table (embedding) values ".implode(',', array_fill(0, $n, '(vec_fromtext(?))')), $bindings);
        }
        $db->statement("analyze table $table");

        $queryBin = file_get_contents($dir.'/queries.bin', false, null, 0, $rowBytes); // float32 little-endian
        $literal = json_encode(array_values(unpack('g'.$dims, $queryBin)));
        $hex = bin2hex($queryBin);
        $d = "vec_distance_cosine(embedding, vec_fromtext('$literal'))"; // text vector inside the SQL
        $dp = 'vec_distance_cosine(embedding, vec_fromtext(?))';        // bound text parameter

        $emulate = fn (bool $on) => $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, $on);
        $text = function (string $sql) use ($pdo, $emulate) {
            $emulate(true);
            $st = $pdo->query($sql);

            return $st->columnCount() > 0 ? $st->fetchAll(PDO::FETCH_ASSOC) : [];
        };
        $native = function (string $sql, array $bindings, ?string $blob = null) use ($pdo, $emulate) {
            $emulate(false);
            $st = $pdo->prepare($sql);
            if ($blob !== null) {
                $st->bindValue(1, $blob, PDO::PARAM_LOB);
                $st->execute();
            } else {
                $st->execute($bindings);
            }

            return $st->fetchAll(PDO::FETCH_ASSOC);
        };
        $median = function (callable $fn) use ($runs): array {
            $times = [];
            $last = null;
            for ($i = 0; $i < $runs; $i++) {
                $s = microtime(true);
                $last = $fn();
                $times[] = (microtime(true) - $s) * 1000;
            }
            sort($times);

            return [$times[intdiv(count($times), 2)], $last];
        };

        // Query shapes that return the 10 nearest rows.
        $shapes = [
            'A' => ['A  bound text parameter vec_fromtext(?) (what Laravel sends)', 'native', "select id, $dp as distance from $table order by $dp limit 10", [$literal, $literal], null, null],
            'B' => ['B  text vector written in the SQL', 'text', "select id, $d as distance from $table order by $d limit 10", [], null, null],
            'D' => ['D  SET @q = vec_fromtext(...) once, then vec_distance(embedding, @q)', 'text', "select id, vec_distance_cosine(embedding, @q) as distance from $table order by distance limit 10", [], "set @q = vec_fromtext('$literal')", null],
            'I' => ['I  binary vector as a BLOB parameter, cast(? as binary) (no vec_fromtext)', 'native', "select id, vec_distance_cosine(embedding, cast(? as binary)) as distance from $table order by distance limit 10", [], null, $queryBin],
            'J' => ['J  binary vector as a hex literal x\'..\' (no vec_fromtext)', 'text', "select id, vec_distance_cosine(embedding, x'$hex') as distance from $table order by distance limit 10", [], null, null],
            'L' => ['L  join with a one-row derived table holding vec_fromtext(...)', 'text', "select t.id, vec_distance_cosine(t.embedding, q.v) as distance from $table t cross join (select vec_fromtext('$literal') as v) q order by distance limit 10", [], null, null],
        ];
        $run = function (array $s, string $prefix = '') use ($text, $native) {
            [, $mode, $sql, $bindings, $pre, $blob] = $s;
            if ($pre) {
                $text($pre);
            }

            return $mode === 'text' ? $text($prefix.$sql) : $native($prefix.$sql, $bindings, $blob);
        };

        // ---- Phase 1: no vector index
        $out = [];
        $reference = null;
        foreach ($shapes as $key => $s) {
            try {
                [$ms, $result] = $median(fn () => $run($s));
            } catch (\Throwable $e) {
                $out[] = [$s[0], 'ERROR', substr($e->getMessage(), 0, 90)];

                continue;
            }
            $ids = array_map('intval', array_column($result, 'id'));
            if ($key === 'B') {
                $reference = $ids;
            }
            $check = $reference === null ? '' : ($ids === $reference ? 'same 10 rows as B' : 'DIFFERENT ROWS');
            $out[] = [$s[0], sprintf('%.0f', $ms), $check];
        }
        // Reference measurements (distance alone, sort alone, sort buffer).
        [$ms] = $median(fn () => $text("select min($d) from $table"));
        $out[] = ['F  min(distance), no sort: the distance computed for every row (text vector in SQL)', sprintf('%.0f', $ms), ''];
        [$ms] = $median(fn () => $native("select count(*) from $table where $dp <= 2", [$literal]));
        $out[] = ['G  count(*) WHERE distance <= 2 (same bound parameter, in WHERE)', sprintf('%.0f', $ms), ''];
        [$ms] = $median(fn () => $text("select id, distance from (select id, $d as distance from $table) x order by distance limit 10"));
        $out[] = ['E  derived table then ORDER BY (sort only id + distance)', sprintf('%.0f', $ms), ''];

        $this->newLine();
        $this->info("Without a vector index ($rows rows, median of $runs runs)");
        $this->table(['Query shape', 'ms', 'check'], $out);

        // ---- Phase 2: with a vector index
        $this->line('Adding a vector index (M=16, cosine)...');
        $db->statement("alter table $table add vector index (embedding) M=16 DISTANCE=cosine");
        $db->statement("analyze table $table");

        $out = [];
        foreach ($shapes as $key => $s) {
            try {
                $plan = $run($s, 'explain ');
                [$ms, $result] = $median(fn () => $run($s));
            } catch (\Throwable $e) {
                $out[] = [$s[0], 'ERROR', substr($e->getMessage(), 0, 60), ''];

                continue;
            }
            $ids = array_map('intval', array_column($result, 'id'));
            $overlap = count(array_intersect($ids, $reference ?? []));
            $out[] = [$s[0], sprintf('%.1f', $ms), $plan[0]['key'] ?? 'NULL', $overlap.'/10 same rows as exact'];
        }
        $this->newLine();
        $this->info('With a vector index (which shapes can use it?)');
        $this->table(['Query shape', 'ms', 'index used (EXPLAIN key)', 'rows vs exact'], $out);

        $db->statement("drop table if exists $table");

        return self::SUCCESS;
    }
}
