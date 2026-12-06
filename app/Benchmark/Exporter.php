<?php

namespace App\Benchmark;

use App\Models\BenchmarkRun;

/** Writes a run and its results to results/*.json, which is committed with the repo. */
class Exporter
{
    public static function payload(BenchmarkRun $run): array
    {
        return [
            'run' => [
                'id' => $run->id,
                'command' => $run->commandLine(),
                'label' => $run->label,
                'status' => $run->status,
                'started_at' => $run->started_at?->toIso8601String(),
                'finished_at' => $run->finished_at?->toIso8601String(),
            ],
            'environment' => $run->environment,
            'results' => $run->results()->orderBy('id')->get()->map(fn ($r) => [
                'backend' => $r->backend,
                'variant' => $r->variant,
                'size' => $r->size,
                'operation' => $r->operation,
                'k' => $r->k,
                'params' => $r->params,
                'samples' => $r->samples,
                'mean_ms' => self::round($r->mean_ms),
                'p50_ms' => self::round($r->p50_ms),
                'p95_ms' => self::round($r->p95_ms),
                'p99_ms' => self::round($r->p99_ms),
                'min_ms' => self::round($r->min_ms),
                'max_ms' => self::round($r->max_ms),
                'ops_per_sec' => self::round($r->ops_per_sec),
                'recall' => self::round($r->recall, 4),
                'total_seconds' => self::round($r->total_seconds),
                'peak_memory_mb' => self::round($r->peak_memory_mb, 1),
                'extra' => $r->extra,
            ])->all(),
        ];
    }

    public static function export(BenchmarkRun $run): string
    {
        $dir = config('benchmark.results_path');
        @mkdir($dir, 0775, true);
        $name = ($run->started_at ?? $run->created_at)->format('Y-m-d_His').'-'.str_replace(':', '-', $run->command)."-{$run->id}.json";
        file_put_contents("{$dir}/{$name}", json_encode(self::payload($run), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");

        return 'results/'.$name;
    }

    private static function round(?float $value, int $precision = 3): ?float
    {
        return $value === null ? null : round($value, $precision);
    }
}
