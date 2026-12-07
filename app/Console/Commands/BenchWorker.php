<?php

namespace App\Console\Commands;

use App\Benchmark\Probes;
use App\Benchmark\Registry;
use App\Benchmark\Stores\VectorStore;
use App\Benchmark\Support\Stats;
use App\Models\BenchmarkResult;
use App\Models\DatasetDocument;
use App\Models\DatasetQuery;
use App\Models\GroundTruth;
use Illuminate\Console\Command;
use Throwable;

/**
 * One backend + variant + size, in its own process (started by bench:run and
 * bench:load through WorkerLauncher). Prints progress, writes results.
 */
class BenchWorker extends Command
{
    protected $signature = 'bench:worker
        {--backend= : Backend name}
        {--variant= : Variant name (query task)}
        {--size= : Corpus size}
        {--task=query : query or load}
        {--run= : BenchmarkRun id to attach results to}
        {--ops= : Comma separated operations}
        {--k=10} {--queries=100} {--warmup=3} {--inserts=50} {--time-limit=60} {--min-samples=5}
        {--param=* : name=value overrides}
        {--batch=1000 : Load batch size}
        {--fresh : Reload even when already loaded}
        {--skip-index : Load without building indexes}';

    protected $description = 'Internal: measure one backend/variant/size in a fresh process';

    protected $hidden = true;

    public function handle(): int
    {
        $backend = (string) $this->option('backend');
        $size = (int) $this->option('size');
        $variant = (string) ($this->option('variant') ?: Registry::variants($backend)[0]);
        $params = Registry::parseParams($this->option('param'));
        if ($this->option('skip-index')) {
            $params['skip_clusters'] = 1;
        }

        try {
            $store = Registry::make($backend, $variant, $params);
            if ($reason = $store->unavailableReason()) {
                $this->line("SKIP {$backend}: {$reason}");

                return 2;
            }

            return $this->option('task') === 'load'
                ? $this->load($store, $backend, $size, Registry::layout($backend, $variant))
                : $this->query($store, $backend, $variant, $size);
        } catch (Throwable $e) {
            $this->line('ERROR '.$backend.'/'.$variant.' @ '.number_format($size).': '.$e->getMessage());
            if ($this->output->isVerbose()) {
                $this->line($e->getTraceAsString());
            }

            return 1;
        }
    }

    private function load(VectorStore $store, string $backend, int $size, ?string $layout = null): int
    {
        $existing = $store->count($size);
        if ($existing === $size && ! $this->option('fresh')) {
            $this->line("{$backend} @ ".number_format($size).' already loaded, skipping (use --fresh to reload)');

            return 0;
        }

        $embedded = DatasetDocument::query()->where('id', '<=', $size)->whereNotNull('embedding')->count();
        if ($embedded < $size) {
            $this->line("ERROR only {$embedded} of the first {$size} documents are embedded; run bench:embed first");

            return 1;
        }

        $this->line("Loading {$backend} @ ".number_format($size).' documents...');
        $store->reset($size);
        memory_reset_peak_usage();

        $batch = max(1, (int) $this->option('batch'));
        $insertNs = 0;
        $done = 0;
        $reportEvery = max($batch, intdiv($size, 10));
        DatasetDocument::query()->where('id', '<=', $size)->orderBy('id')
            ->chunkById($batch, function ($chunk) use ($store, $size, &$insertNs, &$done, $reportEvery) {
                $documents = $chunk->map->toBenchmarkDocument()->all();
                $start = hrtime(true);
                $store->insertBatch($size, $documents);
                $insertNs += hrtime(true) - $start;
                $before = $done;
                $done += count($documents);
                if (intdiv($done, $reportEvery) > intdiv($before, $reportEvery)) {
                    $this->line(sprintf('  inserted %s/%s (%.0f docs/s)', number_format($done), number_format($size), $done / max($insertNs / 1e9, 1e-9)));
                }
            });

        $seconds = $insertNs / 1e9;
        $this->line(sprintf('  bulk insert: %.1fs, %.0f docs/s', $seconds, $size / max($seconds, 1e-9)));
        $this->record([
            'backend' => $backend, 'variant' => 'bulk'.($layout ? "-{$layout}" : ''), 'size' => $size, 'operation' => 'load',
            'samples' => $size, 'total_seconds' => $seconds, 'ops_per_sec' => $size / max($seconds, 1e-9),
            'params' => ['batch' => $batch],
            'peak_memory_mb' => memory_get_peak_usage(true) / 1048576,
            'extra' => ['store' => $store->info()],
        ]);

        if ($this->option('skip-index')) {
            return 0;
        }

        foreach ($store->buildIndexes($size, fn ($line) => $this->line($line)) as $index) {
            $this->record([
                'backend' => $backend, 'variant' => $index['variant'].($layout ? "-{$layout}" : ''), 'size' => $size, 'operation' => 'index',
                'samples' => 1, 'total_seconds' => $index['seconds'],
                'peak_memory_mb' => memory_get_peak_usage(true) / 1048576,
                'extra' => ['name' => $index['name']] + ($index['extra'] ?? []),
            ]);
        }

        return 0;
    }

    private function query(VectorStore $store, string $backend, string $variant, int $size): int
    {
        $count = $store->count($size);
        if ($count < $size) {
            $this->line("SKIP {$backend}/{$variant} @ ".number_format($size).": {$count} documents loaded, run bench:load {$backend} --size={$size}");

            return 2;
        }

        $store->prepareSession($size);
        $info = $store->info();
        $label = Registry::variant($backend, $variant)['label'];
        $overrides = Registry::parseParams($this->option('param'));
        $paramText = $overrides ? ' ['.collect($overrides)->map(fn ($v, $k) => "{$k}={$v}")->implode(', ').']' : '';
        $this->line("== {$backend} / {$variant} ({$label}){$paramText} @ ".number_format($size).' docs');
        if ($backend === 'vectorlite' && str_contains($variant, 'ffi') && ! ($info['ffi'] ?? false)) {
            $this->line('  WARNING: FFI is not available, this variant runs the PHP dot product');
        }

        $ops = Registry::expand($this->option('ops'), config('benchmark.defaults.operations'));
        foreach ($ops as $op) {
            if (! array_key_exists($op, config('benchmark.operations'))) {
                $this->line("  unknown operation {$op}, skipped");

                continue;
            }
            $this->measure($store, $backend, $variant, $size, $op, $info);
        }

        return 0;
    }

    private function measure(VectorStore $store, string $backend, string $variant, int $size, string $op, array $info): void
    {
        $k = (int) $this->option('k');
        $warmup = (int) $this->option('warmup');
        $max = $op === 'insert' ? (int) $this->option('inserts') : (int) $this->option('queries');
        $timeLimit = (float) $this->option('time-limit');
        $minSamples = (int) $this->option('min-samples');

        // Subjects to measure and some others to warm up with, as plain arrays
        // prepared before the clock starts (vectors already unpacked).
        [$subjects, $warm] = match ($op) {
            'search', 'filtered' => (function () use ($max, $warmup) {
                $queries = DatasetQuery::query()->whereNotNull('embedding')->orderBy('id')->get()
                    ->map(fn ($q) => ['id' => $q->id, 'label' => $q->label, 'vector' => $q->vector()]);

                return [$queries->take(min($max, max(0, $queries->count() - $warmup)))->values(), $queries->reverse()->take($warmup)->values()];
            })(),
            'similar', 'lookup' => (function () use ($size, $max, $warmup) {
                $ids = collect(Probes::documentIds($size))->map(fn ($id) => ['id' => $id]);

                return [$ids->take($max)->values(), $ids->reverse()->take($warmup)->values()];
            })(),
            'insert' => (function () use ($max, $warmup) {
                $docs = DatasetDocument::query()->where('id', '>=', Probes::insertPoolStart())->whereNotNull('embedding')
                    ->orderBy('id')->limit($max + $warmup)->get()
                    ->map(fn ($d) => ['id' => $d->id, 'document' => $d->toBenchmarkDocument()]);

                return [$docs->take($max)->values(), $docs->slice($max)->values()];
            })(),
        };

        if ($subjects->isEmpty()) {
            $this->line("  {$op}: nothing to measure (dataset not embedded?)");

            return;
        }

        $truth = in_array($op, ['search', 'filtered', 'similar'], true)
            ? GroundTruth::query()->where('size', $size)->where('kind', $op)->pluck('ids', 'subject_id')->map(fn ($ids) => is_array($ids) ? $ids : json_decode($ids, true))
            : collect();

        $run = fn (array $subject) => match ($op) {
            'search' => $store->search($size, $subject['vector'], $k),
            'filtered' => $store->search($size, $subject['vector'], $k, $subject['label']),
            'similar' => $store->similar($size, $subject['id'], $k),
            'lookup' => $store->lookup($size, $subject['id']),
            'insert' => $store->insert($size, $subject['document']),
        };

        $poolIds = $op === 'insert' ? $subjects->concat($warm)->pluck('id')->all() : [];
        if ($poolIds) {
            $store->delete($size, $poolIds); // leftovers from an interrupted run would collide
        }

        foreach ($warm as $subject) {
            $run($subject);
            $store->afterOperation();
        }

        memory_reset_peak_usage();
        $samples = [];
        $recalls = [];
        $empty = 0;
        $started = microtime(true);
        foreach ($subjects as $subject) {
            $start = hrtime(true);
            $result = $run($subject);
            $samples[] = (hrtime(true) - $start) / 1e6;
            $store->afterOperation();

            if (in_array($op, ['search', 'filtered', 'similar'], true)) {
                if ($result === []) {
                    $empty++;
                }
                if (isset($truth[$subject['id']])) {
                    $recalls[] = Stats::recall(array_column($result, 'id'), $truth[$subject['id']], $k);
                }
            } elseif ($op === 'lookup' && ($result === null || $result['id'] !== $subject['id'])) {
                $empty++;
            }

            $elapsed = microtime(true) - $started;
            if ($elapsed > $timeLimit && count($samples) >= $minSamples) {
                break;
            }
        }
        $elapsed = microtime(true) - $started;
        $peak = memory_get_peak_usage(true) / 1048576;

        if ($poolIds) {
            $store->delete($size, $poolIds);
        }

        $stats = Stats::summarize($samples);
        $recall = $recalls ? array_sum($recalls) / count($recalls) : null;

        $this->line(sprintf(
            '  %-8s n=%-4d mean %9.2f ms  p50 %9.2f  p95 %9.2f  p99 %9.2f  %8.1f ops/s%s%s',
            $op, $stats['samples'], $stats['mean_ms'], $stats['p50_ms'], $stats['p95_ms'], $stats['p99_ms'], $stats['ops_per_sec'] ?? 0,
            $recall !== null ? sprintf('  recall@%d %.3f', $k, $recall) : (in_array($op, ['search', 'filtered', 'similar'], true) ? '  (no ground truth, run bench:truth)' : ''),
            $empty ? "  ({$empty} empty results!)" : ''
        ));

        $this->record(array_merge($stats, [
            'backend' => $backend, 'variant' => $variant, 'size' => $size, 'operation' => $op,
            'k' => in_array($op, ['search', 'filtered', 'similar'], true) ? $k : null,
            'params' => $store->params(),
            'recall' => $recall,
            'total_seconds' => $elapsed,
            'peak_memory_mb' => $peak,
            'extra' => array_filter(['store' => $info, 'empty_results' => $empty, 'warmup' => $warm->count(), 'recall_samples' => count($recalls)]),
        ]));
    }

    private function record(array $attributes): void
    {
        if (! $this->option('run')) {
            return;
        }
        BenchmarkResult::query()->create(['benchmark_run_id' => (int) $this->option('run')] + $attributes);
    }
}
