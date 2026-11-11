<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Measures whether MariaDB really uses its vector index, with EXPLAIN and timings,
 * on synthetic clustered vectors (no embedding provider, no API key needed).
 * Two identical tables: one with a vector index, one without (exact search).
 */
class BenchVectorCommand extends Command
{
    protected $signature = 'bench:vector {--rows=20000} {--dims=768} {--queries=20} {--limit=4} {--similarity=0.25} {--ef=} {--keep}';

    protected $description = 'EXPLAIN + timing of vector queries with and without a vector index (synthetic data)';

    public function handle(): int
    {
        $rows = (int) $this->option('rows');
        $dims = (int) $this->option('dims');
        $nQueries = (int) $this->option('queries');
        $limit = (int) $this->option('limit');
        $minSimilarity = (float) $this->option('similarity');

        mt_srand(42);

        foreach (['bench_indexed', 'bench_plain'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::create('bench_indexed', function (Blueprint $t) use ($dims) {
            $t->id();
            $t->vector('embedding', $dims);
            $t->vectorIndex('embedding'); // M=6, cosine: same as the reference app
        });
        Schema::create('bench_plain', function (Blueprint $t) use ($dims) {
            $t->id();
            $t->vector('embedding', $dims);
        });

        $this->info("MariaDB ".DB::scalar('select version()').", {$rows} rows x {$dims} dims");

        if ($this->option('ef') !== null && $this->option('ef') !== '') {
            DB::statement('set session mhnsw_ef_search = '.(int) $this->option('ef'));
        }
        $this->line('mhnsw_ef_search = '.DB::scalar('select @@mhnsw_ef_search'));

        // 30 clusters, so that "nearest" means something (uniform noise would make all distances equal).
        $centroids = array_map(fn () => $this->randomVector($dims, 1.0), range(1, 30));

        $point = fn () => $this->noisy($centroids[mt_rand(0, 29)], 0.5);

        // Load identical rows into both tables.
        $this->line('Loading...');
        $batch = 100;
        $loadIndexed = $loadPlain = 0.0;
        for ($done = 0; $done < $rows; $done += $batch) {
            $n = min($batch, $rows - $done);
            $bindings = [];
            for ($i = 0; $i < $n; $i++) {
                $bindings[] = json_encode($point());
            }
            $sql = 'insert into %s (embedding) values '.implode(',', array_fill(0, $n, '(vec_fromtext(?))'));

            $s = microtime(true);
            DB::insert(sprintf($sql, 'bench_indexed'), $bindings);
            $loadIndexed += microtime(true) - $s;

            $s = microtime(true);
            DB::insert(sprintf($sql, 'bench_plain'), $bindings);
            $loadPlain += microtime(true) - $s;

            if ((($done / $batch) % 20) === 0) {
                $this->line(sprintf('  %d / %d', $done + $n, $rows));
            }
        }
        DB::statement('analyze table bench_indexed, bench_plain');
        $this->line(sprintf('Load time: with index %.1fs, without %.1fs', $loadIndexed, $loadPlain));

        // Fresh query vectors, not stored in the tables.
        $queries = [];
        for ($i = 0; $i < $nQueries; $i++) {
            $queries[] = $point();
        }

        // The three query shapes. $q is the base query for a given table and vector.
        $shapes = [
            'ORDER BY distance LIMIT' => fn ($t, $v) => DB::table($t)->select('id')
                ->orderByVectorDistance('embedding', $v)->limit($limit),
            'Document::search() shape (select distance + WHERE + ORDER BY + LIMIT)' => fn ($t, $v) => DB::table($t)->select('id')
                ->selectVectorDistance('embedding', $v, as: 'distance')
                ->whereVectorSimilarTo('embedding', $v, minSimilarity: $minSimilarity)->limit($limit),
            'WHERE distance <= x only (no ORDER BY, no LIMIT)' => fn ($t, $v) => DB::table($t)->select('id')
                ->whereVectorDistanceLessThan('embedding', $v, 1 - $minSimilarity),
        ];

        $summary = [];
        foreach ($shapes as $name => $make) {
            $this->newLine();
            $this->info($name);

            foreach (['bench_indexed', 'bench_plain'] as $t) {
                $q = $make($t, $queries[0]);
                $plan = DB::select('explain '.$q->toSql(), $q->getBindings());
                $this->line("  EXPLAIN on {$t}:");
                foreach ($plan as $p) {
                    $p = (array) $p;
                    $this->line(sprintf('    type=%s key=%s rows=%s extra=%s', $p['type'] ?? '-', $p['key'] ?? 'NULL', $p['rows'] ?? '-', $p['Extra'] ?? ''));
                }

                $times = [];
                $ids[$t] = [];
                foreach ($queries as $v) {
                    $s = microtime(true);
                    $res = $make($t, $v)->pluck('id')->all();
                    $times[] = (microtime(true) - $s) * 1000;
                    $ids[$t][] = $res;
                }
                sort($times);
                $summary[] = [
                    $name === array_key_first($shapes) ? 'ORDER BY+LIMIT' : (str_starts_with($name, 'Document') ? 'search() shape' : 'WHERE only'),
                    $t,
                    sprintf('%.1f', array_sum($times) / count($times)),
                    sprintf('%.1f', $times[(int) floor(0.95 * (count($times) - 1))]),
                    $plan[0]->key ?? 'NULL',
                ];
            }

            // Recall: how many of the exact results (plain table) the indexed table also returns.
            $hit = $tot = 0;
            foreach ($queries as $i => $_) {
                $hit += count(array_intersect($ids['bench_indexed'][$i], $ids['bench_plain'][$i]));
                $tot += count($ids['bench_plain'][$i]);
            }
            $recall = $tot ? sprintf('%.1f%% (%d/%d)', 100 * $hit / $tot, $hit, $tot) : 'n/a';
            $this->line("  Overlap indexed vs exact results: {$recall}");

            if ($name === array_key_first($shapes)) {
                // Compare distances, not row ids: ties make ids a poor recall measure.
                $d1 = $dk = $d100 = $gap = $worst = 0.0;
                foreach ($queries as $v) {
                    $dist = fn ($t, $n) => DB::table($t)
                        ->selectVectorDistance('embedding', $v, as: 'distance')
                        ->orderByVectorDistance('embedding', $v)->limit($n)
                        ->pluck('distance')->map(fn ($d) => (float) $d)->values()->all();
                    $exact = $dist('bench_plain', 100);
                    $indexed = $dist('bench_indexed', $limit);
                    $exactK = array_slice($exact, 0, $limit);
                    $ratio = array_sum($indexed) / max(array_sum($exactK), 1e-9);
                    $gap += $ratio;
                    $worst = max($worst, $ratio);
                    $d1 += $exact[0];
                    $dk += $exact[$limit - 1];
                    $d100 += $exact[99];
                }
                $n = count($queries);
                $this->line(sprintf(
                    '  Exact distances (mean over queries): rank 1 = %.4f, rank %d = %.4f, rank 100 = %.4f',
                    $d1 / $n, $limit, $dk / $n, $d100 / $n
                ));
                $this->line(sprintf(
                    '  Indexed sum of distances / exact sum (1.00 = same quality): mean %.3f, worst %.3f',
                    $gap / $n, $worst
                ));
            }
        }

        $this->newLine();
        $this->table(['Shape', 'Table', 'avg ms', 'p95 ms', 'key (EXPLAIN)'], $summary);

        if (! $this->option('keep')) {
            Schema::dropIfExists('bench_indexed');
            Schema::dropIfExists('bench_plain');
            $this->line('Tables dropped (use --keep to keep them).');
        }

        return self::SUCCESS;
    }

    /** @return array<int, float> */
    private function randomVector(int $dims, float $scale): array
    {
        $v = [];
        for ($i = 0; $i < $dims; $i++) {
            $v[] = round((mt_rand() / mt_getrandmax() * 2 - 1) * $scale, 4);
        }

        return $v;
    }

    /** @return array<int, float> */
    private function noisy(array $centroid, float $scale): array
    {
        return array_map(fn ($x) => round($x + (mt_rand() / mt_getrandmax() * 2 - 1) * $scale, 4), $centroid);
    }
}
