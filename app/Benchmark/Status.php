<?php

namespace App\Benchmark;

use App\Benchmark\Stores\VectorLiteStore;
use App\Models\DatasetDocument;
use App\Models\DatasetQuery;
use App\Models\GroundTruth;
use PDO;
use Throwable;

/** What is ready: dataset, embeddings, ground truth, and each backend per size. */
class Status
{
    public static function collect(): array
    {
        $sizes = config('benchmark.sizes');
        $corpus = (int) config('benchmark.dataset.corpus');

        $status = [
            'dataset' => [
                'documents' => DatasetDocument::query()->count(),
                'documents_embedded' => DatasetDocument::query()->whereNotNull('embedding')->count(),
                'corpus_embedded' => DatasetDocument::query()->where('id', '<=', $corpus)->whereNotNull('embedding')->count(),
                'queries' => DatasetQuery::query()->count(),
                'queries_embedded' => DatasetQuery::query()->whereNotNull('embedding')->count(),
            ],
            'truth' => [],
            'backends' => [],
        ];

        foreach ($sizes as $size) {
            $status['truth'][$size] = GroundTruth::query()->where('size', $size)->selectRaw('kind, count(*) as c')->groupBy('kind')->pluck('c', 'kind')->all();
        }

        foreach (Registry::backends() as $backend) {
            $row = ['label' => config("benchmark.backends.{$backend}.label"), 'available' => true, 'reason' => null, 'counts' => []];
            try {
                if ($backend === 'vectorlite') {
                    foreach ($sizes as $size) {
                        $row['counts'][$size] = self::vectorLiteCount($size);
                    }
                } else {
                    $store = Registry::make($backend, Registry::variants($backend)[0]);
                    if ($reason = $store->unavailableReason()) {
                        $row['available'] = false;
                        $row['reason'] = $reason;
                    } else {
                        foreach ($sizes as $size) {
                            $row['counts'][$size] = $store->count($size);
                        }
                    }
                }
            } catch (Throwable $e) {
                $row['available'] = false;
                $row['reason'] = $e->getMessage();
            }
            $status['backends'][$backend] = $row;
        }

        return $status;
    }

    /** Count without booting vector-lite on that file (read-only PDO). */
    private static function vectorLiteCount(int $size): array
    {
        $path = VectorLiteStore::databasePath($size);
        if (! is_file($path) || filesize($path) === 0) {
            return ['documents' => 0, 'clusters' => 0];
        }
        $pdo = new PDO('sqlite:'.$path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $has = fn ($table) => (bool) $pdo->query("select 1 from sqlite_master where type='table' and name='{$table}'")->fetchColumn();

        return [
            'documents' => $has('documents') ? (int) $pdo->query('select count(*) from documents')->fetchColumn() : 0,
            'clusters' => $has('document_clusters') ? (int) $pdo->query('select count(*) from document_clusters')->fetchColumn() : 0,
        ];
    }
}
