<?php

namespace App\Benchmark;

use App\Benchmark\Stores\VectorStore;
use InvalidArgumentException;

/** Backends, variants and their settings from config/benchmark.php. */
class Registry
{
    /** @return list<string> */
    public static function backends(): array
    {
        return array_keys(config('benchmark.backends'));
    }

    /** @return list<string> */
    public static function variants(string $backend): array
    {
        return array_keys(self::backend($backend)['variants']);
    }

    public static function backend(string $backend): array
    {
        return config("benchmark.backends.{$backend}") ?? throw new InvalidArgumentException("Unknown backend [{$backend}]. Known: ".implode(', ', self::backends()));
    }

    /** The database layout a variant searches (vector-lite: how it is clustered), or null for the default one. */
    public static function layout(string $backend, ?string $variant): ?string
    {
        return $variant ? config("benchmark.backends.{$backend}.variants.{$variant}.layout") : null;
    }

    public static function hasVariant(string $backend, string $variant): bool
    {
        return config("benchmark.backends.{$backend}.variants.{$variant}") !== null;
    }

    public static function variant(string $backend, string $variant): array
    {
        return self::backend($backend)['variants'][$variant] ?? throw new InvalidArgumentException("Unknown variant [{$variant}] for {$backend}. Known: ".implode(', ', self::variants($backend)));
    }

    /** @param array<string, mixed> $overrides */
    public static function make(string $backend, string $variant, array $overrides = []): VectorStore
    {
        $class = self::backend($backend)['store'];
        $params = array_merge(self::variant($backend, $variant)['params'] ?? [], $overrides);

        return new $class($variant, $params);
    }

    /**
     * Environment a worker needs for this backend/variant/size.
     *
     * @return array<string, string>
     */
    public static function environment(string $backend, ?string $variant, int $size): array
    {
        $env = [];
        if ($backend === 'vectorlite') {
            $layout = self::layout($backend, $variant);
            $env['DB_CONNECTION'] = 'vectorlite';
            $env['VECTORLITE_DATABASE'] = Stores\VectorLiteStore::databasePath($size, $layout);
            foreach ($layout ? config("benchmark.backends.{$backend}.layouts.{$layout}", []) : [] as $name => $value) {
                $env[$name] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            }
        }
        foreach ($variant ? (self::variant($backend, $variant)['env'] ?? []) : [] as $name => $value) {
            $env[$name] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        }

        return $env;
    }

    /**
     * "--param ef_search=100 --param probes=20" style overrides.
     *
     * @param  list<string>  $pairs
     * @return array<string, int|float|string>
     */
    public static function parseParams(array $pairs): array
    {
        $params = [];
        foreach ($pairs as $pair) {
            if (! str_contains($pair, '=')) {
                throw new InvalidArgumentException("--param must look like name=value, got [{$pair}]");
            }
            [$name, $value] = array_map('trim', explode('=', $pair, 2));
            $params[$name] = is_numeric($value) ? $value + 0 : $value;
        }

        return $params;
    }

    /**
     * Expand "all", comma lists and repeated options into a clean list.
     *
     * @param  list<string>|string|null  $values
     * @param  list<string>  $all
     * @return list<string>
     */
    public static function expand(array|string|null $values, array $all): array
    {
        $values = array_filter(array_map('trim', explode(',', implode(',', (array) $values))));
        if ($values === [] || in_array('all', $values, true)) {
            return $all;
        }

        return array_values(array_unique($values));
    }
}
