<?php

namespace Tests\Unit;

use App\Benchmark\Support\Stats;
use App\Benchmark\Support\Vec;
use PHPUnit\Framework\TestCase;

class StatsTest extends TestCase
{
    public function test_percentiles_interpolate_between_ranks(): void
    {
        $stats = Stats::summarize([4.0, 1.0, 3.0, 2.0, 5.0]);

        $this->assertSame(5, $stats['samples']);
        $this->assertEqualsWithDelta(3.0, $stats['mean_ms'], 1e-9);
        $this->assertEqualsWithDelta(3.0, $stats['p50_ms'], 1e-9);
        $this->assertEqualsWithDelta(4.8, $stats['p95_ms'], 1e-9);
        $this->assertSame(1.0, $stats['min_ms']);
        $this->assertSame(5.0, $stats['max_ms']);
        $this->assertEqualsWithDelta(1000 / 3, $stats['ops_per_sec'], 1e-9);
    }

    public function test_empty_samples(): void
    {
        $this->assertSame(0, Stats::summarize([])['samples']);
        $this->assertNull(Stats::summarize([])['p50_ms']);
    }

    public function test_recall_compares_the_top_k_only(): void
    {
        $truth = [1, 2, 3, 4, 5, 6];

        $this->assertSame(1.0, Stats::recall([3, 2, 1], $truth, 3));
        $this->assertEqualsWithDelta(2 / 3, Stats::recall([1, 2, 6], $truth, 3), 1e-9);
        $this->assertSame(0.0, Stats::recall([], $truth, 3));
    }

    public function test_vectors_round_trip_as_little_endian_float32(): void
    {
        $vector = [0.5, -1.25, 3.0];

        $this->assertSame(12, strlen(Vec::pack($vector)));
        $this->assertSame($vector, Vec::unpack(Vec::pack($vector)));
        $this->assertSame('[0.5,-1.25,3]', Vec::literal($vector));
    }
}
