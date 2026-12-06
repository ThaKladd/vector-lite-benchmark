<?php

namespace App\Jobs;

use App\Benchmark\CommandLine;
use App\Models\BenchmarkRun;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Runs a bench:* command queued from the web UI, as a separate artisan
 * process attached to the run (--run=ID), so the CLI and the UI share one
 * code path and the log streams into the run record.
 */
class RunBenchCommand implements ShouldQueue
{
    use Queueable;

    public int $timeout = 0;

    public int $tries = 1;

    public function __construct(public int $runId)
    {
        $this->onQueue('benchmarks');
    }

    public function handle(): void
    {
        $run = BenchmarkRun::query()->find($this->runId);
        if (! $run || $run->status !== 'queued') {
            return; // cancelled before it started
        }

        $argv = CommandLine::argv($run->command, $run->arguments ?? []);
        $process = new Process([PHP_BINARY, base_path('artisan'), ...$argv, "--run={$run->id}", '--no-ansi'], base_path(), null, null, null);

        $errors = '';
        try {
            $process->run(function ($type, $buffer) use (&$errors) {
                if ($type === Process::ERR) {
                    $errors .= $buffer;
                }
            });
        } catch (Throwable $e) {
            $errors .= $e->getMessage();
        }

        $run->refresh();
        if ($run->isActive() || $run->status === 'cancelling') {
            // The command died before it could record its own end.
            $run->update([
                'status' => $run->status === 'cancelling' ? 'cancelled' : ($process->getExitCode() === 0 ? 'done' : 'failed'),
                'error' => $process->getExitCode() === 0 ? null : (trim(substr($errors, -2000)) ?: 'Exited with code '.$process->getExitCode()),
                'finished_at' => now(),
                'pid' => null,
            ]);
        }
    }
}
