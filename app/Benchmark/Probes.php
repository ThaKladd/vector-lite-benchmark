<?php

namespace App\Benchmark;

/** Deterministic samples of the corpus, the same for every backend. */
class Probes
{
    /**
     * Document ids for lookup/similar at a corpus size: spread over the
     * whole range by stepping with a prime.
     *
     * @return list<int>
     */
    public static function documentIds(int $size, ?int $count = null): array
    {
        $count = min($count ?? (int) config('benchmark.probe_documents'), $size);
        $ids = [];
        for ($i = 0; $i < $count; $i++) {
            $ids[] = (($i * 7919) % $size) + 1;
        }

        return array_values(array_unique($ids));
    }

    /** First id of the insert pool (documents after the corpus). */
    public static function insertPoolStart(): int
    {
        return (int) config('benchmark.dataset.corpus') + 1;
    }
}
