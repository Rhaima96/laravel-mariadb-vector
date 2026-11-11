<?php

namespace App\Console\Commands;

use FilesystemIterator;
use Illuminate\Console\Command;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;

/**
 * Same question as bench:vector, on REAL text: chunks of the markdown files under {path},
 * embedded locally with Ollama (no API key). Queries are held-out chunks (not stored).
 * For each mhnsw_ef_search value, compares the indexed results with the exact ones:
 * row overlap AND distances (distances are the honest measure when near-ties exist).
 */
class BenchVectorRealCommand extends Command
{
    protected $signature = 'bench:vector-real {path : Folder containing markdown files (searched recursively)} {--max=6000} {--queries=50} {--limit=4} {--ef=20,100,500} {--model=nomic-embed-text} {--keep}';

    protected $description = 'Vector index quality and speed on real text chunks embedded with Ollama';

    public function handle(): int
    {
        $max = (int) $this->option('max');
        $nQueries = (int) $this->option('queries');
        $limit = (int) $this->option('limit');
        $model = (string) $this->option('model');
        $efs = array_map('intval', explode(',', (string) $this->option('ef')));

        $path = realpath($this->argument('path'));
        if ($path === false || ! is_dir($path)) {
            $this->error('Folder not found: '.$this->argument('path'));

            return self::FAILURE;
        }

        try {
            $probe = $this->embed(['connection test'], $model);
        } catch (Throwable $e) {
            $this->error('Cannot get embeddings from Ollama: '.$e->getMessage());
            $this->line('Is Ollama running (ollama serve) and the model pulled (ollama pull '.$model.')?');

            return self::FAILURE;
        }
        $dims = count($probe[0]);

        $chunks = $this->collectChunks($path);
        $this->info(count($chunks).' unique chunks found under '.$path);
        if (count($chunks) < $nQueries + 500) {
            $this->error('Not enough text for a meaningful test (need at least '.($nQueries + 500).' unique chunks).');

            return self::FAILURE;
        }

        mt_srand(42);
        shuffle($chunks);
        $chunks = array_slice($chunks, 0, $max + $nQueries);
        $queryTexts = array_splice($chunks, 0, $nQueries); // held out: never stored

        $this->info(sprintf('MariaDB %s, %d stored chunks, %d held-out queries, %d dims (%s)', DB::scalar('select version()'), count($chunks), $nQueries, $dims, $model));

        // Embed everything first (the slow part), so the database timings are not mixed with it.
        $this->line('Embedding with Ollama...');
        $start = microtime(true);
        $vectors = $this->embed($chunks, $model, fn ($done) => $this->line(sprintf('  %d / %d (%.0fs)', $done, count($chunks), microtime(true) - $start)));
        $queryVectors = $this->embed($queryTexts, $model);

        foreach (['bench_real_indexed', 'bench_real_plain'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::create('bench_real_indexed', function (Blueprint $t) use ($dims) {
            $t->id();
            $t->vector('embedding', $dims);
            $t->vectorIndex('embedding'); // M=6, cosine, like the reference app
        });
        Schema::create('bench_real_plain', function (Blueprint $t) use ($dims) {
            $t->id();
            $t->vector('embedding', $dims);
        });

        $this->line('Inserting...');
        $loadIndexed = $loadPlain = 0.0;
        foreach (array_chunk($vectors, 100) as $batch) {
            $sql = 'insert into %s (embedding) values '.implode(',', array_fill(0, count($batch), '(vec_fromtext(?))'));
            $bindings = array_map('json_encode', $batch);

            $s = microtime(true);
            DB::insert(sprintf($sql, 'bench_real_indexed'), $bindings);
            $loadIndexed += microtime(true) - $s;

            $s = microtime(true);
            DB::insert(sprintf($sql, 'bench_real_plain'), $bindings);
            $loadPlain += microtime(true) - $s;
        }
        DB::statement('analyze table bench_real_indexed, bench_real_plain');
        $this->line(sprintf('Insert time: with index %.1fs, without %.1fs', $loadIndexed, $loadPlain));

        $nearest = fn (string $table, array $v) => DB::table($table)->select('id')
            ->selectVectorDistance('embedding', $v, as: 'distance')
            ->orderByVectorDistance('embedding', $v)->limit($limit);

        $q = $nearest('bench_real_indexed', $queryVectors[0]);
        $plan = (array) DB::select('explain '.$q->toSql(), $q->getBindings())[0];
        $this->line(sprintf('EXPLAIN (indexed): type=%s key=%s rows=%s', $plan['type'] ?? '-', $plan['key'] ?? 'NULL', $plan['rows'] ?? '-'));

        // Exact results (table without index) and the cost of scanning every row.
        $exact = [];
        $scan = [];
        $d1 = $dk = 0.0;
        foreach ($queryVectors as $i => $v) {
            $exact[$i] = $nearest('bench_real_plain', $v)->get()->map(fn ($r) => ['id' => $r->id, 'd' => (float) $r->distance])->all();
            $d1 += $exact[$i][0]['d'];
            $dk += $exact[$i][$limit - 1]['d'];

            $s = microtime(true);
            DB::table('bench_real_plain')->whereVectorDistanceLessThan('embedding', $v, 2.0)->count();
            $scan[] = (microtime(true) - $s) * 1000;
        }
        $this->line(sprintf('Exact distances (mean): rank 1 = %.4f, rank %d = %.4f  (rank 1 near 0 would mean near-duplicate chunks)', $d1 / $nQueries, $limit, $dk / $nQueries));
        $this->line(sprintf('Exact scan of every row (distance computed for all): %.1f ms on average', array_sum($scan) / count($scan)));

        $rows = [];
        foreach ($efs as $ef) {
            DB::statement('set session mhnsw_ef_search = '.$ef);
            $times = [];
            $hit = $tot = 0;
            $ratioSum = $worst = 0.0;
            foreach ($queryVectors as $i => $v) {
                $s = microtime(true);
                $res = $nearest('bench_real_indexed', $v)->get()->map(fn ($r) => ['id' => $r->id, 'd' => (float) $r->distance])->all();
                $times[] = (microtime(true) - $s) * 1000;

                $hit += count(array_intersect(array_column($res, 'id'), array_column($exact[$i], 'id')));
                $tot += count($exact[$i]);
                $ratio = array_sum(array_column($res, 'd')) / max(array_sum(array_column($exact[$i], 'd')), 1e-9);
                $ratioSum += $ratio;
                $worst = max($worst, $ratio);
            }
            sort($times);
            $rows[] = [
                $ef,
                sprintf('%.1f', array_sum($times) / count($times)),
                sprintf('%.1f', $times[(int) floor(0.95 * (count($times) - 1))]),
                sprintf('%.1f%% (%d/%d)', 100 * $hit / $tot, $hit, $tot),
                sprintf('%.3f', $ratioSum / $nQueries),
                sprintf('%.3f', $worst),
            ];
        }

        $this->newLine();
        $this->table(['mhnsw_ef_search', 'avg ms', 'p95 ms', 'same rows as exact', 'distance ratio mean (1.000 = exact)', 'worst'], $rows);

        if (! $this->option('keep')) {
            Schema::dropIfExists('bench_real_indexed');
            Schema::dropIfExists('bench_real_plain');
            $this->line('Tables dropped (use --keep to keep them).');
        }

        return self::SUCCESS;
    }

    /**
     * @param  array<int, string>  $texts
     * @return array<int, array<int, float>>
     */
    private function embed(array $texts, string $model, ?callable $progress = null): array
    {
        $out = [];
        foreach (array_chunk($texts, 32) as $n => $batch) {
            $response = Http::timeout(300)->post('http://localhost:11434/api/embed', ['model' => $model, 'input' => $batch]);
            if (! $response->ok()) {
                throw new RuntimeException('HTTP '.$response->status().' '.$response->body());
            }
            foreach ($response->json('embeddings') as $embedding) {
                $out[] = $embedding;
            }
            if ($progress && ($n + 1) % 20 === 0) {
                $progress(count($out));
            }
        }

        return $out;
    }

    /** @return array<int, string> */
    private function collectChunks(string $path): array
    {
        $seen = [];
        $chunks = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if ($file->getExtension() !== 'md' || preg_match('#/(node_modules|vendor|\.git)/#', $file->getPathname())) {
                continue;
            }
            foreach ($this->chunk((string) file_get_contents($file->getPathname())) as $chunk) {
                $chunk = substr($chunk, 0, 1500);
                $hash = md5($chunk);
                if (strlen($chunk) < 100 || isset($seen[$hash])) { // skip tiny and exact-duplicate chunks
                    continue;
                }
                $seen[$hash] = true;
                $chunks[] = $chunk;
            }
        }

        return $chunks;
    }

    /** @return array<int, string> */
    private function chunk(string $text, int $max = 600): array
    {
        $chunks = [];
        $current = '';

        foreach (preg_split("/\n\s*\n/", $text) as $paragraph) {
            if ($current !== '' && strlen($current) + strlen($paragraph) > $max) {
                $chunks[] = trim($current);
                $current = '';
            }
            $current .= $paragraph."\n\n";
        }

        return array_values(array_filter(array_merge($chunks, [trim($current)])));
    }
}
