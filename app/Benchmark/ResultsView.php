<?php

namespace App\Benchmark;

use App\Models\BenchmarkResult;
use Composer\InstalledVersions;
use Illuminate\Support\Collection;

/** Results shaped for the dashboard charts. */
class ResultsView
{
    /** Fixed categorical slot per backend, so a backend keeps its colour everywhere. */
    public static function slot(string $backend): int
    {
        $index = array_search($backend, Registry::backends(), true);

        return $index === false ? 8 : $index + 1;
    }

    /**
     * The newest result for each (backend, variant, size, operation, k, params),
     * optionally limited to one run.
     */
    public static function latest(?int $runId = null): Collection
    {
        return BenchmarkResult::query()
            ->with('run:id,label,started_at,environment')
            ->when($runId, fn ($q) => $q->where('benchmark_run_id', $runId))
            ->orderByDesc('id')
            ->get()
            // Across runs, vector-lite counts only with the installed version
            // and the variants it still has: older ones are on /compare.
            ->when(! $runId, fn ($results) => $results->filter(fn (BenchmarkResult $r) => $r->backend !== 'vectorlite' || (
                self::vectorLiteVersion($r) === self::installedVectorLite()
                && (in_array($r->operation, ['load', 'index'], true) || Registry::hasVariant($r->backend, (string) $r->variant))
            )))
            ->unique(fn ($r) => implode('|', [$r->backend, $r->variant, $r->size, $r->operation, $r->k, json_encode(self::nonDefaultParams($r))]))
            ->values();
    }

    public static function installedVectorLite(): string
    {
        return (string) InstalledVersions::getPrettyVersion('thakladd/vector-lite');
    }

    /** The vector-lite version a result was measured with ("v1.0.0"). */
    public static function vectorLiteVersion(BenchmarkResult $r): ?string
    {
        return $r->extra['store']['vector_lite'] ?? $r->run?->environment['vector_lite'] ?? null;
    }

    /**
     * vector-lite's results under the installed version next to the newest
     * results of the version before it, matched on variant, size, operation, k
     * and every parameter.
     *
     * @return array{before: ?string, after: string, rows: list<array<string, mixed>>}
     */
    public static function versionComparison(): array
    {
        $after = self::installedVectorLite();
        $results = BenchmarkResult::query()
            ->with('run:id,label,started_at,environment')
            ->where('backend', 'vectorlite')
            ->orderByDesc('id')
            ->get()
            ->groupBy(fn (BenchmarkResult $r) => self::vectorLiteVersion($r) ?? '?');

        $before = $results->keys()
            ->filter(fn ($v) => $v !== '?' && version_compare(ltrim($v, 'v'), ltrim($after, 'v'), '<'))
            ->sort(fn ($a, $b) => version_compare(ltrim($b, 'v'), ltrim($a, 'v')))
            ->first();

        $key = fn (BenchmarkResult $r) => in_array($r->operation, ['load', 'index'], true)
            ? "{$r->operation}|{$r->variant}|{$r->size}"
            : implode('|', [$r->variant, $r->size, $r->operation, $r->k, json_encode(collect($r->params ?? [])->sortKeys()->all())]);
        $newest = fn (?Collection $rs) => ($rs ?? collect())->unique($key)->keyBy($key);
        $old = $newest($before ? $results->get($before) : null);
        $new = $newest($results->get($after));

        $rows = [];
        foreach ($new as $k => $r) {
            if (! in_array($r->operation, ['load', 'index'], true) && ! Registry::hasVariant('vectorlite', (string) $r->variant)) {
                continue;
            }
            $was = $old->get($k);
            $params = self::nonDefaultParams($r);
            $rows[] = [
                'variant' => $r->variant,
                'variantLabel' => $r->operation === 'load' ? 'bulk insert' : ($r->operation === 'index' ? 'clustering' : $r->variantLabel()),
                'params' => collect($params)->map(fn ($v, $k) => "{$k}={$v}")->implode(', '),
                'clusters' => $r->params['clusters'] ?? null,
                'sweep' => $params !== [],
                'size' => $r->size,
                'op' => $r->operation,
                'before' => $was ? self::numbers($was) : null,
                'after' => self::numbers($r),
            ];
        }

        return ['before' => $before, 'after' => $after, 'rows' => $rows];
    }

    /** @return array<string, mixed> */
    private static function numbers(BenchmarkResult $r): array
    {
        return [
            'run' => $r->benchmark_run_id,
            'p50' => $r->p50_ms,
            'p95' => $r->p95_ms,
            'p99' => $r->p99_ms,
            'recall' => $r->recall,
            'ops' => $r->ops_per_sec,
            'seconds' => $r->total_seconds,
            'clusters' => $r->extra['clusters'] ?? null,
            'memory' => $r->peak_memory_mb,
        ];
    }

    /** @return list<array<string, mixed>> */
    public static function rows(Collection $results): array
    {
        return $results->map(function (BenchmarkResult $r) {
            $params = self::nonDefaultParams($r);
            $paramText = collect($params)->map(fn ($v, $k) => "{$k}={$v}")->implode(', ');
            $variantLabel = in_array($r->operation, ['load', 'index'], true)
                ? ($r->operation === 'load'
                    ? 'bulk insert'.(str_starts_with((string) $r->variant, 'bulk-') ? ' ('.substr($r->variant, 5).' layout)' : '')
                    : ($r->extra['name'] ?? $r->variantLabel()))
                : $r->variantLabel();

            return [
                'id' => $r->id,
                'run' => $r->benchmark_run_id,
                'backend' => $r->backend,
                'backendLabel' => $r->backendLabel(),
                'slot' => self::slot($r->backend),
                'variant' => $r->variant,
                'variantLabel' => $variantLabel.($paramText ? " ({$paramText})" : ''),
                'short' => $r->variant.($paramText ? " {$paramText}" : ''),
                'sweep' => $params !== [],
                'size' => $r->size,
                'op' => $r->operation,
                'k' => $r->k,
                'samples' => $r->samples,
                'mean' => $r->mean_ms,
                'p50' => $r->p50_ms,
                'p95' => $r->p95_ms,
                'p99' => $r->p99_ms,
                'ops' => $r->ops_per_sec,
                'recall' => $r->recall,
                'seconds' => $r->total_seconds,
                'memory' => $r->peak_memory_mb,
                'when' => $r->created_at?->format('Y-m-d H:i'),
            ];
        })->all();
    }

    /** Params that differ from the variant's configured defaults (e.g. a sweep value). */
    public static function nonDefaultParams(BenchmarkResult $r): array
    {
        if (in_array($r->operation, ['load', 'index'], true)) {
            return [];
        }
        $defaults = config("benchmark.backends.{$r->backend}.variants.{$r->variant}.params", []);

        return collect($r->params ?? [])
            ->reject(fn ($v, $k) => array_key_exists($k, $defaults) && (string) $defaults[$k] === (string) $v)
            ->reject(fn ($v, $k) => in_array($k, ['skip_clusters'], true))
            ->sortKeys()
            ->all();
    }
}
