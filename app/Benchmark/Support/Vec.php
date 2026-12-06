<?php

namespace App\Benchmark\Support;

/** Float32 vector helpers shared by the stores. */
final class Vec
{
    /** @param list<float> $vector */
    public static function pack(array $vector): string
    {
        return pack('g*', ...$vector);
    }

    /** @return list<float> */
    public static function unpack(string $binary): array
    {
        return $binary === '' ? [] : array_values(unpack('g*', $binary));
    }

    /** pgvector / libSQL text literal: [0.1,0.2,...] */
    public static function literal(array $vector): string
    {
        return '['.implode(',', array_map(static fn ($v) => (string) (float) $v, $vector)).']';
    }

    /** @param list<float> $vector */
    public static function normalize(array $vector): array
    {
        $sum = 0.0;
        foreach ($vector as $v) {
            $sum += $v * $v;
        }
        $norm = sqrt($sum) ?: 1.0;

        return array_map(static fn ($v) => $v / $norm, $vector);
    }
}
