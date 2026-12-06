<?php

namespace App\Console\Commands;

use App\Benchmark\Probes;
use App\Benchmark\Registry;
use App\Benchmark\Stores\PgvectorStore;
use App\Console\Commands\Concerns\RecordsRun;
use App\Models\DatasetQuery;
use App\Models\GroundTruth;
use Illuminate\Console\Command;

class BenchTruth extends Command
{
    use RecordsRun;

    protected $signature = 'bench:truth
        {--size=* : Corpus sizes (default: all configured)}
        {--kind=* : search, filtered, similar (default: all)}
        {--fresh : Recompute existing ground truth}
        {--run= : Attach to a queued run}';

    protected $description = 'Compute exact nearest neighbours (full scan in pgvector) to score recall';

    public function handle(): int
    {
        return $this->recorded(function () {
            $store = new PgvectorStore('exact');
            if ($reason = $store->unavailableReason()) {
                $this->say($reason, 'error');

                return self::FAILURE;
            }

            $sizes = array_map('intval', Registry::expand($this->option('size'), array_map('strval', config('benchmark.sizes'))));
            $kinds = Registry::expand($this->option('kind'), ['search', 'filtered', 'similar']);
            $depth = (int) config('benchmark.truth_depth');
            $queries = DatasetQuery::query()->whereNotNull('embedding')->orderBy('id')->get();

            foreach ($sizes as $size) {
                if ($store->count($size) < $size) {
                    $this->say("pgvector is not loaded at {$size}; run bench:load pgvector --size={$size} first", 'error');

                    return self::FAILURE;
                }

                foreach ($kinds as $kind) {
                    if ($this->option('fresh')) {
                        GroundTruth::query()->where('size', $size)->where('kind', $kind)->delete();
                    }
                    $have = GroundTruth::query()->where('size', $size)->where('kind', $kind)->pluck('subject_id')->flip();
                    $subjects = $kind === 'similar' ? Probes::documentIds($size) : $queries->pluck('id')->all();
                    $todo = array_values(array_filter($subjects, fn ($id) => ! isset($have[$id])));
                    $this->say(sprintf('Ground truth %s @ %s: %d to compute', $kind, number_format($size), count($todo)));

                    $started = microtime(true);
                    $rows = [];
                    foreach ($todo as $i => $id) {
                        $ids = match ($kind) {
                            'search' => $store->exactIds($size, $queries->find($id)->vector(), $depth),
                            'filtered' => $store->exactIds($size, $queries->find($id)->vector(), $depth, $queries->find($id)->label),
                            'similar' => $store->exactIds($size, $store->lookup($size, $id)['vector'], $depth, null, $id),
                        };
                        $rows[] = ['size' => $size, 'kind' => $kind, 'subject_id' => $id, 'ids' => json_encode($ids)];
                        if (count($rows) === 100 || $i === count($todo) - 1) {
                            GroundTruth::query()->upsert($rows, ['size', 'kind', 'subject_id'], ['ids']);
                            $rows = [];
                            $this->say(sprintf('  %d/%d (%.1fs)', $i + 1, count($todo), microtime(true) - $started));
                        }
                        if ($this->cancelled()) {
                            return self::FAILURE;
                        }
                    }
                }
            }

            return self::SUCCESS;
        });
    }
}
