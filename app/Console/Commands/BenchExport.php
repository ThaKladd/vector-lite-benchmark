<?php

namespace App\Console\Commands;

use App\Benchmark\Exporter;
use App\Models\BenchmarkRun;
use Illuminate\Console\Command;

class BenchExport extends Command
{
    protected $signature = 'bench:export {run?* : Run ids (default: every run with results)}';

    protected $description = 'Write runs with results to results/*.json';

    public function handle(): int
    {
        $runs = $this->argument('run')
            ? BenchmarkRun::query()->findMany($this->argument('run'))
            : BenchmarkRun::query()->has('results')->get();

        foreach ($runs as $run) {
            $this->line(Exporter::export($run));
        }

        return self::SUCCESS;
    }
}
