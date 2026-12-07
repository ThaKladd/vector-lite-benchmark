<?php

namespace App\Console\Commands;

use App\Benchmark\Exporter;
use App\Benchmark\Registry;
use App\Benchmark\WorkerLauncher;
use App\Console\Commands\Concerns\RecordsRun;
use Illuminate\Console\Command;

class BenchLoad extends Command
{
    use RecordsRun;

    protected $signature = 'bench:load
        {backend?* : Backends to load (default: all)}
        {--size=* : Corpus sizes (default: all configured)}
        {--batch=1000 : Documents per insert batch}
        {--fresh : Reload even if already loaded}
        {--skip-index : Only bulk insert, no index/cluster build}
        {--variant= : Load the database this variant searches (vector-lite layouts, e.g. cluster-ext-full)}
        {--param=* : Build parameters, e.g. index_options=... (libsql)}
        {--label= : A note for this run}
        {--run= : Attach to a queued run}';

    protected $description = 'Load the embedded corpus into the backends and build their indexes, timing both';

    public function handle(): int
    {
        return $this->recorded(function () {
            $backends = Registry::expand($this->argument('backend'), Registry::backends());
            $sizes = array_map('intval', Registry::expand($this->option('size'), array_map('strval', config('benchmark.sizes'))));
            $failed = 0;

            foreach ($backends as $backend) {
                Registry::backend($backend);
                foreach ($sizes as $size) {
                    if ($this->cancelled()) {
                        return self::FAILURE;
                    }
                    $code = WorkerLauncher::run($backend, $this->option('variant') ?: null, $size, [
                        'task' => 'load',
                        'batch' => (int) $this->option('batch'),
                        'fresh' => (bool) $this->option('fresh'),
                        'skip-index' => (bool) $this->option('skip-index'),
                        'param' => $this->option('param'),
                    ], fn ($line) => $this->say($line), $this->run);

                    if ($code === 2) {
                        break; // backend unavailable, skip its other sizes
                    }
                    $failed += $code === 0 ? 0 : 1;
                }
            }

            if ($this->run->results()->exists()) {
                $this->say('Results written to '.Exporter::export($this->run->refresh()));
            }

            return $failed ? self::FAILURE : self::SUCCESS;
        }, $this->option('label'));
    }
}
