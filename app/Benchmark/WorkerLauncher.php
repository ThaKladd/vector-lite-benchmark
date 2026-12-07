<?php

namespace App\Benchmark;

use App\Models\BenchmarkRun;
use Symfony\Component\Process\Process;

/**
 * Runs one bench:worker in a fresh PHP process. vector-lite keeps its config
 * and caches in statics, and each vector-lite size lives in its own default
 * connection, so every (backend, variant, size) gets a clean process; it also
 * makes the peak memory figures per variant.
 */
class WorkerLauncher
{
    /**
     * @param  array<string, scalar|list<scalar>|null>  $options  worker options
     * @param  callable(string): void  $output  called with each line
     */
    public static function run(string $backend, ?string $variant, int $size, array $options, callable $output, ?BenchmarkRun $run = null): int
    {
        if ($backend === 'vectorlite') {
            $path = Stores\VectorLiteStore::databasePath($size, Registry::layout($backend, $variant));
            if (! is_file($path)) {
                @mkdir(dirname($path), 0775, true);
                touch($path);
            }
        }

        $command = [PHP_BINARY, base_path('artisan'), 'bench:worker', "--backend={$backend}", "--size={$size}"];
        if ($variant) {
            $command[] = "--variant={$variant}";
        }
        if ($run) {
            $command[] = "--run={$run->id}";
        }
        foreach ($options as $name => $value) {
            foreach ((array) $value as $one) {
                if ($one === null || $one === false) {
                    continue;
                }
                $command[] = $one === true ? "--{$name}" : "--{$name}={$one}";
            }
        }

        $process = new Process($command, base_path(), Registry::environment($backend, $variant, $size), null, null);
        $process->start();

        $buffer = '';
        $lastCheck = microtime(true);
        while ($process->isRunning()) {
            $buffer .= $process->getIncrementalOutput().$process->getIncrementalErrorOutput();
            $buffer = self::flushLines($buffer, $output);

            if ($run && microtime(true) - $lastCheck > 2) {
                $lastCheck = microtime(true);
                if (BenchmarkRun::query()->whereKey($run->id)->value('status') === 'cancelling') {
                    $process->stop(5);
                    $output('Cancelled.');

                    return 130;
                }
            }
            usleep(50_000);
        }

        $buffer .= $process->getIncrementalOutput().$process->getIncrementalErrorOutput();
        self::flushLines($buffer."\n", $output);

        return (int) $process->getExitCode();
    }

    private static function flushLines(string $buffer, callable $output): string
    {
        while (($pos = strpos($buffer, "\n")) !== false) {
            $line = rtrim(substr($buffer, 0, $pos), "\r");
            $buffer = substr($buffer, $pos + 1);
            if (trim($line) !== '') {
                $output($line);
            }
        }

        return $buffer;
    }
}
