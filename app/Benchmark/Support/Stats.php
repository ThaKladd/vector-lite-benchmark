<?php

namespace App\Benchmark\Support;

/** Latency statistics over samples in milliseconds. */
final class Stats
{
    /**
     * @param  list<float>  $samples
     * @return array{samples: int, mean_ms: ?float, p50_ms: ?float, p95_ms: ?float, p99_ms: ?float, min_ms: ?float, max_ms: ?float, stddev_ms: ?float, ops_per_sec: ?float}
     */
    public static function summarize(array $samples): array
    {
        $n = count($samples);
        if ($n === 0) {
            return ['samples' => 0, 'mean_ms' => null, 'p50_ms' => null, 'p95_ms' => null, 'p99_ms' => null, 'min_ms' => null, 'max_ms' => null, 'stddev_ms' => null, 'ops_per_sec' => null];
        }

        sort($samples);
        $mean = array_sum($samples) / $n;
        $variance = 0.0;
        foreach ($samples as $sample) {
            $variance += ($sample - $mean) ** 2;
        }

        return [
            'samples' => $n,
            'mean_ms' => $mean,
            'p50_ms' => self::percentile($samples, 50),
            'p95_ms' => self::percentile($samples, 95),
            'p99_ms' => self::percentile($samples, 99),
            'min_ms' => $samples[0],
            'max_ms' => $samples[$n - 1],
            'stddev_ms' => $n > 1 ? sqrt($variance / ($n - 1)) : 0.0,
            'ops_per_sec' => $mean > 0 ? 1000 / $mean : null,
        ];
    }

    /** Linear interpolation between closest ranks, on sorted samples. */
    public static function percentile(array $sorted, float $p): float
    {
        $n = count($sorted);
        if ($n === 1) {
            return $sorted[0];
        }
        $rank = ($p / 100) * ($n - 1);
        $low = (int) floor($rank);
        $high = (int) ceil($rank);

        return $sorted[$low] + ($sorted[$high] - $sorted[$low]) * ($rank - $low);
    }

    /** recall@k: share of the true top k found in the returned top k. */
    public static function recall(array $returnedIds, array $truthIds, int $k): float
    {
        $truth = array_slice($truthIds, 0, $k);
        if ($truth === []) {
            return 1.0;
        }

        return count(array_intersect(array_slice($returnedIds, 0, $k), $truth)) / count($truth);
    }
}
