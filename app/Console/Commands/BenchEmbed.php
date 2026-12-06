<?php

namespace App\Console\Commands;

use App\Benchmark\Support\Vec;
use App\Console\Commands\Concerns\RecordsRun;
use App\Models\DatasetDocument;
use App\Models\DatasetQuery;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use ThaKladd\VectorLite\Embeddings;
use Throwable;

class BenchEmbed extends Command
{
    use RecordsRun;

    protected $signature = 'bench:embed
        {--batch=64 : Texts per embedding request}
        {--only= : documents or queries}
        {--limit= : Embed at most this many documents (the lowest ids first)}
        {--fresh : Throw away existing embeddings first}
        {--run= : Attach to a queued run}';

    protected $description = 'Embed the dataset with the configured embedding server (vector-lite Embeddings, e.g. LM Studio / Bionic)';

    public function handle(): int
    {
        return $this->recorded(function () {
            $this->say(sprintf('Embedding with %s at %s (%d dims)', config('vector-lite.embeddings.model'), config('vector-lite.embeddings.url'), config('benchmark.dimensions')));

            if ($this->option('only') !== 'documents') {
                $this->embed(DatasetQuery::class, 'text', asQuery: true);
            }
            if ($this->option('only') !== 'queries' && ! $this->cancelled()) {
                $this->embed(DatasetDocument::class, 'body', asQuery: false);
            }

            return $this->cancelled() ? self::FAILURE : self::SUCCESS;
        });
    }

    /** @param class-string<DatasetDocument|DatasetQuery> $model */
    private function embed(string $model, string $column, bool $asQuery): void
    {
        $name = $asQuery ? 'queries' : 'documents';
        if ($this->option('fresh')) {
            $model::query()->update(['embedding' => null]);
        }

        $pending = $model::query()->whereNull('embedding');
        if (! $asQuery && $this->option('limit')) {
            $pending->where('id', '<=', (int) $this->option('limit'));
        }
        $total = $pending->count();
        if ($total === 0) {
            $this->say("All {$name} are embedded.");

            return;
        }

        $this->say("Embedding {$total} {$name}...");
        $batch = max(1, (int) $this->option('batch'));
        $dimensions = (int) config('benchmark.dimensions');
        $done = 0;
        $started = microtime(true);
        $lastReport = $started;

        $pending->orderBy('id')->select(['id', $column])->chunkById($batch * 16, function ($rows) use ($model, $column, $asQuery, $batch, $dimensions, $total, $name, &$done, $started, &$lastReport) {
            foreach ($rows->chunk($batch) as $chunk) {
                $texts = $chunk->pluck($column)->all();
                $vectors = $this->generate($texts, $asQuery);

                DB::connection('sqlite')->transaction(function () use ($chunk, $vectors, $dimensions, $model) {
                    foreach ($chunk->values() as $i => $row) {
                        if (count($vectors[$i]) !== $dimensions) {
                            throw new \RuntimeException('Embedding has '.count($vectors[$i])." dimensions, expected {$dimensions} (VECTOR_LITE_DEFAULT_DIMENSIONS)");
                        }
                        $model::query()->whereKey($row->id)->update(['embedding' => Vec::pack($vectors[$i])]);
                    }
                });
                $done += $chunk->count();

                if (microtime(true) - $lastReport > 10 || $done === $total) {
                    $lastReport = microtime(true);
                    $rate = $done / max(microtime(true) - $started, 0.001);
                    $this->say(sprintf('  %s/%s %s, %.0f/s, ~%s left', number_format($done), number_format($total), $name, $rate, gmdate('H:i:s', (int) (($total - $done) / max($rate, 0.001)))));
                }
                if ($this->cancelled()) {
                    return false;
                }
            }
        });
    }

    /** @return list<list<float>> */
    private function generate(array $texts, bool $asQuery): array
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                $request = Embeddings::for($texts);

                return ($asQuery ? $request->asQuery() : $request)->generate()->embeddings;
            } catch (Throwable $e) {
                if ($attempt >= 5) {
                    throw $e;
                }
                $this->say("  embedding request failed ({$e->getMessage()}), retrying...");
                sleep(2 * $attempt);
            }
        }
    }
}
