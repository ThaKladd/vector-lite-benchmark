<?php

namespace App\Benchmark;

use App\Models\BenchmarkResult;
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
            ->with('run:id,label,started_at')
            ->when($runId, fn ($q) => $q->where('benchmark_run_id', $runId))
            ->orderByDesc('id')
            ->get()
            ->unique(fn ($r) => implode('|', [$r->backend, $r->variant, $r->size, $r->operation, $r->k, json_encode(self::nonDefaultParams($r))]))
            ->values();
    }

    /** @return list<array<string, mixed>> */
    public static function rows(Collection $results): array
    {
        return $results->map(function (BenchmarkResult $r) {
            $params = self::nonDefaultParams($r);
            $paramText = collect($params)->map(fn ($v, $k) => "{$k}={$v}")->implode(', ');
            $variantLabel = in_array($r->operation, ['load', 'index'], true)
                ? ($r->operation === 'load' ? 'bulk insert' : ($r->extra['name'] ?? $r->variantLabel()))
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
