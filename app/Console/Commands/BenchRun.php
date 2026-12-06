<?php

namespace App\Console\Commands;

use App\Benchmark\Exporter;
use App\Benchmark\Registry;
use App\Benchmark\WorkerLauncher;
use App\Console\Commands\Concerns\RecordsRun;
use Illuminate\Console\Command;

class BenchRun extends Command
{
    use RecordsRun;

    protected $signature = 'bench:run
        {--backend=* : vectorlite, pgvector, libsql, pinecone (default: all)}
        {--variant=* : Variants to run, e.g. hnsw, cluster-ffi (default: all of each backend)}
        {--size=* : Corpus sizes (default: all configured)}
        {--ops=* : search, filtered, similar, lookup, insert (default: all)}
        {--k= : Neighbours per search}
        {--queries= : Measured operations per op (max)}
        {--warmup= : Unmeasured operations first}
        {--inserts= : Measured inserts}
        {--time-limit= : Seconds per op per variant before stopping early}
        {--min-samples= : Samples always taken, even past the time limit}
        {--param=* : Override a variant parameter, e.g. ef_search=100, probes=20, clusters=5}
        {--sweep= : Run each variant that has this parameter once per value, e.g. clusters:1,3,10 or ef_search:20,40,100}
        {--label= : A note for this run}
        {--no-export : Do not write results/*.json}
        {--run= : Attach to a queued run}';

    protected $description = 'Benchmark search, filtered search, similar-by-id, lookup and insert across backends';

    public function handle(): int
    {
        return $this->recorded(function () {
            $defaults = config('benchmark.defaults');
            $backends = Registry::expand($this->option('backend'), Registry::backends());
            $sizes = array_map('intval', Registry::expand($this->option('size'), array_map('strval', config('benchmark.sizes'))));
            $wantedVariants = Registry::expand($this->option('variant'), []);

            $options = [
                'task' => 'query',
                'ops' => implode(',', Registry::expand($this->option('ops'), $defaults['operations'])),
                'k' => $this->option('k') ?? $defaults['k'],
                'queries' => $this->option('queries') ?? $defaults['queries'],
                'warmup' => $this->option('warmup') ?? $defaults['warmup'],
                'inserts' => $this->option('inserts') ?? $defaults['inserts'],
                'time-limit' => $this->option('time-limit') ?? $defaults['time_limit'],
                'min-samples' => $this->option('min-samples') ?? $defaults['min_samples'],
                'param' => $this->option('param'),
            ];

            $this->say(sprintf('Benchmark: %s | sizes %s | ops %s | k=%s, up to %s queries, %ss per op',
                implode(', ', $backends), implode(', ', $sizes), $options['ops'], $options['k'], $options['queries'], $options['time-limit']));

            [$sweepName, $sweepValues] = $this->sweep();

            $failed = 0;
            foreach ($backends as $backend) {
                $variants = $wantedVariants ? array_values(array_intersect(Registry::variants($backend), $wantedVariants)) : Registry::variants($backend);
                foreach ($variants as $variant) {
                    // A sweep only applies to variants that have the parameter (e.g. clusters > 0).
                    $default = Registry::variant($backend, $variant)['params'][$sweepName] ?? null;
                    $values = $sweepName && $default ? $sweepValues : [null];
                    if ($sweepName && ! $default && ! $wantedVariants) {
                        continue;
                    }
                    foreach ($sizes as $size) {
                        foreach ($values as $value) {
                            if ($this->cancelled()) {
                                return self::FAILURE;
                            }
                            $workerOptions = $options;
                            if ($value !== null) {
                                $workerOptions['param'] = [...(array) $options['param'], "{$sweepName}={$value}"];
                            }
                            $code = WorkerLauncher::run($backend, $variant, $size, $workerOptions, fn ($line) => $this->say($line), $this->run);
                            if ($code === 2) {
                                continue 2; // skipped: unavailable or not loaded (already printed)
                            }
                            $failed += $code === 0 ? 0 : 1;
                        }
                    }
                }
            }

            if (! $this->option('no-export')) {
                $this->run->refresh();
                if ($this->run->results()->exists()) {
                    $this->say('Results written to '.Exporter::export($this->run));
                }
            }

            return $failed ? self::FAILURE : self::SUCCESS;
        }, $this->option('label'));
    }

    /** @return array{0: ?string, 1: list<string>} */
    private function sweep(): array
    {
        if (! $this->option('sweep')) {
            return [null, []];
        }
        if (! preg_match('/^(\w+):(.+)$/', $this->option('sweep'), $m)) {
            throw new \InvalidArgumentException('--sweep must look like name:1,2,3');
        }

        return [$m[1], array_values(array_filter(array_map('trim', explode(',', $m[2])), 'strlen'))];
    }
}
