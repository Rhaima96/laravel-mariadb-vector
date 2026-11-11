<?php

namespace App\Console\Commands;

use FilesystemIterator;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * Step 1 of the benchmark: turn text files into embeddings ONCE (local Ollama, no API key)
 * and keep them in storage/app/bench, so every later run (MariaDB, pgvector, other sizes)
 * uses the very same vectors. Resumable: re-run the same command to continue.
 */
class BenchEmbedCommand extends Command
{
    protected $signature = 'bench:embed {paths* : Folders to read (recursive)} {--ext=md : Comma-separated extensions, e.g. md,php} {--max=50000 : Chunks to store} {--queries=100 : Held-out chunks used as queries} {--model=nomic-embed-text} {--vendor : Also read vendor/ and node_modules/}';

    protected $description = 'Benchmark step 1: chunk files and embed them locally with Ollama (resumable)';

    public function handle(): int
    {
        ini_set('memory_limit', '-1');

        $max = (int) $this->option('max');
        $nQueries = (int) $this->option('queries');
        $model = (string) $this->option('model');
        $dir = storage_path('app/bench');
        @mkdir($dir, 0777, true);

        $extensions = array_map('trim', explode(',', (string) $this->option('ext')));
        $chunks = $this->collectChunks($this->argument('paths'), $extensions, (bool) $this->option('vendor'));
        $this->info(count($chunks).' unique chunks found');
        if (count($chunks) < $nQueries + 1000) {
            $this->error('Too little text. Add folders (more paths), more extensions (--ext=md,php) or --vendor.');

            return self::FAILURE;
        }

        mt_srand(42);
        shuffle($chunks);
        // Fingerprint of the WHOLE shuffled list: raising --max later just continues the same corpus.
        $fingerprint = md5(implode('', array_map('md5', $chunks)).$model.$nQueries);
        $chunks = array_slice($chunks, 0, $max + $nQueries);
        $queryTexts = array_slice($chunks, 0, $nQueries);
        $corpusTexts = array_slice($chunks, $nQueries);

        $metaFile = $dir.'/meta.json';
        $meta = is_file($metaFile) ? json_decode(file_get_contents($metaFile), true) : null;
        if (! $meta || $meta['fingerprint'] !== $fingerprint) {
            @unlink($dir.'/corpus.bin');
            @unlink($dir.'/queries.bin');
            foreach (glob($dir.'/truth-*.json') ?: [] as $old) {
                unlink($old);
            }
            $meta = ['fingerprint' => $fingerprint, 'model' => $model, 'dims' => null];
            $this->line('New corpus (or first run).');
        } else {
            $this->line('Same corpus as before: resuming.');
        }

        // Queries first (small), then the corpus.
        $dims = $meta['dims'];
        $queryBytes = is_file($dir.'/queries.bin') ? filesize($dir.'/queries.bin') : 0;
        if ($dims === null || $queryBytes < $nQueries * $dims * 4) {
            @unlink($dir.'/queries.bin');
            $vectors = $this->embed($queryTexts, $model);
            $dims = count($vectors[0]);
            file_put_contents($dir.'/queries.bin', $this->packAll($vectors));
            $meta['dims'] = $dims;
            file_put_contents($metaFile, json_encode($meta));
            $this->line("Queries embedded ($nQueries, $dims dimensions).");
        }

        $rowBytes = $dims * 4;
        $done = is_file($dir.'/corpus.bin') ? intdiv(filesize($dir.'/corpus.bin'), $rowBytes) : 0;
        // Drop a possible half-written row.
        if (is_file($dir.'/corpus.bin') && filesize($dir.'/corpus.bin') !== $done * $rowBytes) {
            $handle = fopen($dir.'/corpus.bin', 'r+');
            ftruncate($handle, $done * $rowBytes);
            fclose($handle);
        }

        $total = count($corpusTexts);
        $this->info("Embedding chunks: $done / $total already done");
        $start = microtime(true);
        $startDone = $done;
        $out = fopen($dir.'/corpus.bin', 'ab');

        while ($done < $total) {
            $batch = array_slice($corpusTexts, $done, 256);
            $vectors = $this->embed($batch, $model);
            fwrite($out, $this->packAll($vectors));
            fflush($out);
            $done += count($vectors);

            $rate = ($done - $startDone) / max(microtime(true) - $start, 1e-6);
            $this->line(sprintf('  %d / %d  (%.0f chunks/s, about %d min left)', $done, $total, $rate, ($total - $done) / max($rate, 1e-6) / 60));
        }
        fclose($out);

        $this->info("Done: $total chunks and $nQueries queries in storage/app/bench ($dims dimensions, $model).");

        return self::SUCCESS;
    }

    /** @param array<int, array<int, float>> $vectors */
    private function packAll(array $vectors): string
    {
        $bytes = '';
        foreach ($vectors as $vector) {
            $bytes .= pack('g*', ...$vector); // little-endian float32
        }

        return $bytes;
    }

    /**
     * @param  array<int, string>  $texts
     * @return array<int, array<int, float>>
     */
    private function embed(array $texts, string $model): array
    {
        $out = [];
        foreach (array_chunk($texts, 32) as $batch) {
            try {
                $response = Http::timeout(300)->post('http://localhost:11434/api/embed', ['model' => $model, 'input' => $batch]);
            } catch (ConnectionException $e) {
                throw new RuntimeException('Cannot reach Ollama ('.$e->getMessage().'). Run "ollama serve" and "ollama pull '.$model.'".');
            }
            if (! $response->ok()) {
                throw new RuntimeException('Ollama HTTP '.$response->status().' '.$response->body());
            }
            foreach ($response->json('embeddings') as $embedding) {
                $out[] = $embedding;
            }
        }

        return $out;
    }

    /**
     * @param  array<int, string>  $paths
     * @param  array<int, string>  $extensions
     * @return array<int, string>
     */
    private function collectChunks(array $paths, array $extensions, bool $vendor): array
    {
        $files = [];
        foreach ($paths as $path) {
            $real = realpath($path);
            if ($real === false || ! is_dir($real)) {
                $this->warn("Skipping $path (not a folder)");

                continue;
            }
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                $name = $file->getPathname();
                if (! in_array($file->getExtension(), $extensions, true)) {
                    continue;
                }
                if (preg_match('#/\.git/#', $name) || (! $vendor && preg_match('#/(node_modules|vendor)/#', $name))) {
                    continue;
                }
                $files[] = $name;
            }
        }
        sort($files); // deterministic order, so the shuffle below is repeatable

        $seen = [];
        $chunks = [];
        foreach ($files as $name) {
            foreach ($this->chunk((string) file_get_contents($name)) as $chunk) {
                // Valid UTF-8 only (vendor files can hold odd bytes), and cut on a character boundary.
                $chunk = mb_strcut(mb_scrub($chunk, 'UTF-8'), 0, 1500, 'UTF-8');
                $hash = md5($chunk);
                if (strlen($chunk) < 100 || isset($seen[$hash])) {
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
