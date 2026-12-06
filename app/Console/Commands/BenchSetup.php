<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class BenchSetup extends Command
{
    protected $signature = 'bench:setup
        {backend?* : Backends to load (default: all available)}
        {--size=* : Corpus sizes (default: all configured)}';

    protected $description = 'Everything before benchmarking: dataset, embeddings, loading every backend, ground truth';

    public function handle(): int
    {
        $sizes = $this->option('size');

        foreach ([
            ['bench:dataset', []],
            ['bench:embed', []],
            ['bench:load', ['backend' => $this->argument('backend'), '--size' => $sizes]],
            ['bench:truth', ['--size' => $sizes]],
        ] as [$command, $arguments]) {
            $this->newLine();
            $this->info("> php artisan {$command}");
            if ($this->call($command, array_filter($arguments)) !== self::SUCCESS) {
                $this->error("{$command} failed, stopping.");

                return self::FAILURE;
            }
        }

        $this->newLine();
        $this->info('Ready. Try: php artisan bench:run --size=10000');

        return self::SUCCESS;
    }
}
