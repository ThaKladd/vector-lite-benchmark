<?php

namespace App\Console\Commands;

use App\Models\BenchmarkRun;
use Illuminate\Console\Command;

class BenchShow extends Command
{
    protected $signature = 'bench:show {run? : Run id (default: latest bench:run)} {--log : Print the log too}';

    protected $description = 'Show the results of a run';

    public function handle(): int
    {
        $run = $this->argument('run')
            ? BenchmarkRun::query()->findOrFail($this->argument('run'))
            : BenchmarkRun::query()->where('command', 'bench:run')->latest('id')->firstOrFail();

        $this->info("Run #{$run->id}: {$run->commandLine()} [{$run->status}]");
        $f = fn ($v, $d = 2) => $v === null ? '' : number_format($v, $d);
        $this->table(
            ['backend', 'variant', 'size', 'op', 'k', 'n', 'mean ms', 'p50', 'p95', 'p99', 'ops/s', 'recall', 'total s', 'mem MB'],
            $run->results()->orderBy('size')->orderBy('operation')->orderBy('backend')->get()->map(fn ($r) => [
                $r->backend, $r->variant, number_format($r->size), $r->operation, $r->k, $r->samples,
                $f($r->mean_ms), $f($r->p50_ms), $f($r->p95_ms), $f($r->p99_ms), $f($r->ops_per_sec, 1),
                $f($r->recall, 3), $f($r->total_seconds, 1), $f($r->peak_memory_mb, 0),
            ])
        );

        if ($this->option('log')) {
            $this->line((string) $run->log);
        }

        return self::SUCCESS;
    }
}
