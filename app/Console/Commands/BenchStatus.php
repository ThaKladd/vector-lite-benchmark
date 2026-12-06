<?php

namespace App\Console\Commands;

use App\Benchmark\Status;
use Illuminate\Console\Command;

class BenchStatus extends Command
{
    protected $signature = 'bench:status';

    protected $description = 'Show what is ready: dataset, embeddings, ground truth and each backend per size';

    public function handle(): int
    {
        $status = Status::collect();
        $sizes = config('benchmark.sizes');
        $d = $status['dataset'];

        $this->info('Dataset');
        $this->table(['', 'rows', 'embedded'], [
            ['documents (corpus + insert pool)', number_format($d['documents']), number_format($d['documents_embedded'])],
            ['queries', number_format($d['queries']), number_format($d['queries_embedded'])],
        ]);

        $this->info('Ground truth (rows per kind)');
        $this->table(['size', 'search', 'filtered', 'similar'], array_map(
            fn ($size) => [number_format($size), $status['truth'][$size]['search'] ?? 0, $status['truth'][$size]['filtered'] ?? 0, $status['truth'][$size]['similar'] ?? 0],
            $sizes
        ));

        $this->info('Backends (documents loaded per size)');
        $rows = [];
        foreach ($status['backends'] as $name => $backend) {
            $cells = [$name];
            foreach ($sizes as $size) {
                $count = $backend['counts'][$size] ?? null;
                $cells[] = ! $backend['available'] ? '-' : (is_array($count)
                    ? number_format($count['documents']).($count['clusters'] ? " ({$count['clusters']} clusters)" : '')
                    : number_format((int) $count));
            }
            $cells[] = $backend['available'] ? 'ok' : $backend['reason'];
            $rows[] = $cells;
        }
        $this->table(['backend', ...array_map('number_format', $sizes), 'status'], $rows);

        return self::SUCCESS;
    }
}
