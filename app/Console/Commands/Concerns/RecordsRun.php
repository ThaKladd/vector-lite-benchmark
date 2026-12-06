<?php

namespace App\Console\Commands\Concerns;

use App\Benchmark\Environment;
use App\Models\BenchmarkRun;
use Throwable;

/**
 * Every bench:* command records itself as a BenchmarkRun, so the web UI can
 * show its log and status. With --run=ID it continues a run the web UI queued.
 */
trait RecordsRun
{
    protected ?BenchmarkRun $run = null;

    protected function beginRun(?string $label = null): BenchmarkRun
    {
        $arguments = array_filter(
            array_merge($this->arguments(), $this->options()),
            fn ($value, $name) => ! in_array($name, ['command', 'run', 'help', 'quiet', 'verbose', 'version', 'ansi', 'no-interaction', 'env', 'silent'], true)
                && $value !== null && $value !== false && $value !== [],
            ARRAY_FILTER_USE_BOTH
        );

        if ($id = $this->option('run')) {
            $this->run = BenchmarkRun::query()->findOrFail($id);
        } else {
            $this->run = BenchmarkRun::query()->create([
                'command' => $this->getName(),
                'arguments' => $arguments,
                'label' => $label,
                'source' => 'cli',
            ]);
        }

        $this->run->update([
            'status' => 'running',
            'pid' => getmypid(),
            'started_at' => now(),
            'environment' => Environment::capture(),
        ]);

        return $this->run;
    }

    protected function endRun(string $status = 'done', ?string $error = null): void
    {
        if (! $this->run) {
            return;
        }
        $this->run->refresh();
        if ($this->run->status === 'cancelling') {
            $status = 'cancelled';
        }
        $this->run->update(['status' => $status, 'error' => $error, 'finished_at' => now(), 'pid' => null]);
    }

    /** Write to the console and the run's log. */
    protected function say(string $message, ?string $style = null): void
    {
        $style ? $this->line($message, $style) : $this->line($message);
        $this->run?->appendLog($message.PHP_EOL);
    }

    protected function cancelled(): bool
    {
        return $this->run !== null && BenchmarkRun::query()->whereKey($this->run->id)->value('status') === 'cancelling';
    }

    /** Run the command body, recording failures on the run. */
    protected function recorded(callable $body, ?string $label = null): int
    {
        $this->beginRun($label);
        try {
            $code = $body();
            $this->endRun($code === self::SUCCESS ? 'done' : 'failed', $code === self::SUCCESS ? null : 'Exited with code '.$code);

            return $code;
        } catch (Throwable $e) {
            $this->say('ERROR: '.$e->getMessage(), 'error');
            $this->endRun('failed', $e->getMessage());

            throw $e;
        }
    }
}
