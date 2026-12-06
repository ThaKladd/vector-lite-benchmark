<?php

namespace App\Benchmark;

use Composer\InstalledVersions;

/** What a run was measured on, stored with every run. */
class Environment
{
    public static function capture(): array
    {
        $cpu = null;
        if (is_readable('/proc/cpuinfo') && preg_match('/model name\s*:\s*(.+)/', (string) file_get_contents('/proc/cpuinfo'), $m)) {
            $cpu = trim($m[1]);
        }
        $memory = null;
        if (is_readable('/proc/meminfo') && preg_match('/MemTotal:\s*(\d+)/', (string) file_get_contents('/proc/meminfo'), $m)) {
            $memory = round($m[1] / 1024 / 1024, 1).' GB';
        }

        return [
            'php' => PHP_VERSION,
            'laravel' => app()->version(),
            'vector_lite' => InstalledVersions::getPrettyVersion('thakladd/vector-lite'),
            'os' => php_uname('s').' '.php_uname('r'),
            'cpu' => $cpu,
            'cpu_cores' => (int) trim((string) @shell_exec('nproc')) ?: null,
            'memory' => $memory,
            'ffi_extension' => extension_loaded('ffi'),
            'embedding_model' => config('vector-lite.embeddings.model'),
            'dimensions' => (int) config('benchmark.dimensions'),
            'dataset' => config('benchmark.dataset.name'),
            'git' => trim((string) @shell_exec('git -C '.escapeshellarg(base_path()).' rev-parse --short HEAD 2>/dev/null')) ?: null,
        ];
    }
}
