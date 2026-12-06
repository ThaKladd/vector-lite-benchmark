<?php

namespace App\Console\Commands;

use App\Models\BenchmarkRun;
use Illuminate\Console\Command;

class BenchRuns extends Command
{
    protected $signature = 'bench:runs {--limit=20}';

    protected $description = 'List recent benchmark runs';

    public function handle(): int
    {
        $runs = BenchmarkRun::query()->withCount('results')->latest('id')->limit((int) $this->option('limit'))->get();
        $this->table(['id', 'command', 'status', 'source', 'results', 'started', 'took', 'label'], $runs->map(fn ($run) => [
            $run->id,
            $run->command,
            $run->status,
            $run->source,
            $run->results_count,
            $run->started_at?->format('Y-m-d H:i'),
            $run->durationSeconds() !== null ? gmdate('H:i:s', (int) $run->durationSeconds()) : '',
            $run->label,
        ]));

        return self::SUCCESS;
    }
}
