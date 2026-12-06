<?php

namespace App\Benchmark\Stores;

use App\Models\DatasetDocument;
use GuzzleHttp\Client;
use RuntimeException;
use Throwable;

/**
 * Milvus standalone over its REST API (v2, /v2/vectordb). Like pgvector, each
 * size gets one collection per index type so every variant has its own and an
 * insert pays only its own index: docs_{size}_exact (FLAT, i.e. brute force),
 * docs_{size}_hnsw and docs_{size}_ivfflat, with the same HNSW/IVF settings as
 * pgvector so the two are directly comparable.
 *
 * Milvus answers HTTP 200 with a non-zero "code" on errors; call() turns those
 * into exceptions.
 */
class MilvusStore extends VectorStore
{
    private const KINDS = ['exact', 'hnsw', 'ivfflat'];

    private ?Client $client = null;

    private function client(): Client
    {
        $headers = ['Content-Type' => 'application/json'];
        if ($token = config('benchmark.milvus.token')) {
            $headers['Authorization'] = 'Bearer '.$token;
        }

        return $this->client ??= new Client([
            'base_uri' => rtrim((string) config('benchmark.milvus.url'), '/').'/v2/vectordb/',
            'timeout' => 300,
            'headers' => $headers,
        ]);
    }

    /** POST to the REST API; returns "data", throws on a Milvus error code. */
    private function call(string $path, array|object $body): mixed
    {
        $response = $this->client()->post($path, ['body' => json_encode($body, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)]);
        $json = json_decode((string) $response->getBody(), true);
        if (! is_array($json) || ($json['code'] ?? -1) !== 0) {
            throw new RuntimeException("Milvus {$path}: ".($json['message'] ?? (string) $response->getBody()));
        }

        return $json['data'] ?? null;
    }

    private function collection(int $size, ?string $kind = null): string
    {
        return "docs_{$size}_".($kind ?? $this->variant);
    }

    private function exists(string $collection): bool
    {
        return (bool) ($this->call('collections/has', ['collectionName' => $collection])['has'] ?? false);
    }

    private function isLoaded(string $collection): bool
    {
        return ($this->call('collections/get_load_state', ['collectionName' => $collection])['loadState'] ?? '') === 'LoadStateLoaded';
    }

    public function unavailableReason(): ?string
    {
        try {
            $this->call('collections/list', (object) []);

            return null;
        } catch (Throwable $e) {
            return 'Milvus not reachable at '.config('benchmark.milvus.url').' (ddev restart starts it): '.$e->getMessage();
        }
    }

    public function info(): array
    {
        return [
            'milvus' => config('benchmark.milvus.version'),
            'url' => config('benchmark.milvus.url'),
            'collection' => $this->variant,
        ];
    }

    public function count(int $size): int
    {
        $collection = $this->collection($size);
        if (! $this->exists($collection)) {
            return 0;
        }
        if ($this->isLoaded($collection)) {
            $rows = $this->call('entities/query', [
                'collectionName' => $collection, 'filter' => '', 'outputFields' => ['count(*)'], 'consistencyLevel' => 'Strong',
            ]);

            return (int) ($rows[0]['count(*)'] ?? 0);
        }

        return (int) ($this->call('collections/get_stats', ['collectionName' => $collection])['rowCount'] ?? 0);
    }

    public function reset(int $size): void
    {
        foreach (self::KINDS as $kind) {
            $collection = $this->collection($size, $kind);
            if ($this->exists($collection)) {
                $this->call('collections/drop', ['collectionName' => $collection]);
            }
        }
        $this->create($this->collection($size, 'exact'));
    }

    private function create(string $collection): void
    {
        $this->call('collections/create', [
            'collectionName' => $collection,
            'schema' => [
                'autoId' => false,
                'enableDynamicField' => false,
                'fields' => [
                    ['fieldName' => 'id', 'dataType' => 'Int64', 'isPrimary' => true],
                    ['fieldName' => 'label', 'dataType' => 'Int64'],
                    ['fieldName' => 'title', 'dataType' => 'VarChar', 'elementTypeParams' => ['max_length' => 512]],
                    ['fieldName' => 'body', 'dataType' => 'VarChar', 'elementTypeParams' => ['max_length' => 4096]],
                    ['fieldName' => 'embedding', 'dataType' => 'FloatVector', 'elementTypeParams' => ['dim' => (string) config('benchmark.dimensions')]],
                ],
            ],
        ]);
    }

    /** The bulk load goes into the exact (FLAT) collection; buildIndexes() copies it to the others. */
    public function insertBatch(int $size, array $documents): void
    {
        $this->insertInto($this->collection($size, 'exact'), $documents);
    }

    private function insertInto(string $collection, array $documents): void
    {
        foreach (array_chunk($documents, 500) as $chunk) {
            $this->call('entities/insert', ['collectionName' => $collection, 'data' => array_map(self::row(...), $chunk)]);
        }
    }

    public function buildIndexes(int $size, callable $log): array
    {
        $build = config('benchmark.backends.milvus.build');

        // Same data in the hnsw and ivfflat collections (not timed: the bulk
        // load is measured once, on the exact collection).
        foreach (['hnsw', 'ivfflat'] as $kind) {
            $collection = $this->collection($size, $kind);
            $log("Copying the corpus into {$collection}...");
            $this->create($collection);
            DatasetDocument::query()->whereBetween('id', [1, $size])->orderBy('id')
                ->chunk(1000, fn ($docs) => $this->insertInto($collection, $docs->map->toBenchmarkDocument()->all()));
        }

        $m = (int) $this->param('hnsw_m', $build['hnsw_m']);
        $ef = (int) $this->param('hnsw_ef_construction', $build['hnsw_ef_construction']);
        $lists = $this->param('ivfflat_lists', $build['ivfflat_lists']);
        $lists = is_numeric($lists) ? (int) $lists : max(10, intdiv($size, 1000));

        $indexes = [
            'exact' => ['FLAT', [], 'FLAT (brute force) + load', []],
            'hnsw' => ['HNSW', ['M' => $m, 'efConstruction' => $ef], 'HNSW index + load', ['m' => $m, 'ef_construction' => $ef]],
            'ivfflat' => ['IVF_FLAT', ['nlist' => $lists], 'IVF_FLAT index + load', ['nlist' => $lists]],
        ];

        $results = [];
        foreach ($indexes as $kind => [$type, $params, $name, $extra]) {
            $collection = $this->collection($size, $kind);
            $log("Building {$type} on {$collection}".($params ? ' ('.http_build_query($params, '', ', ').')' : '').'...');
            $start = hrtime(true);
            // Seal the segments first, so the index covers every row instead of
            // leaving them in growing segments that are searched by brute force.
            $this->call('collections/flush', ['collectionName' => $collection]);
            $this->call('indexes/create', ['collectionName' => $collection, 'indexParams' => [[
                'fieldName' => 'embedding', 'indexName' => 'embedding', 'metricType' => 'COSINE', 'indexType' => $type, 'params' => (object) $params,
            ]]]);
            $this->waitFor(function () use ($collection) {
                $index = $this->call('indexes/describe', ['collectionName' => $collection, 'indexName' => 'embedding'])[0] ?? [];
                if (($index['indexState'] ?? '') === 'Failed') {
                    throw new RuntimeException("Milvus index build failed: {$index['failReason']}");
                }

                return ($index['indexState'] ?? '') === 'Finished' && (int) ($index['pendingRows'] ?? 1) === 0;
            });
            $this->load($collection);
            $seconds = (hrtime(true) - $start) / 1e9;
            $log(sprintf('  %.1fs', $seconds));
            $results[] = ['variant' => $kind, 'name' => $name, 'seconds' => $seconds, 'extra' => $extra];
        }

        return $results;
    }

    private function load(string $collection): void
    {
        $this->call('collections/load', ['collectionName' => $collection]);
        $this->waitFor(fn () => $this->isLoaded($collection));
    }

    private function waitFor(callable $done, int $seconds = 3600): void
    {
        $until = microtime(true) + $seconds;
        while (! $done()) {
            if (microtime(true) > $until) {
                throw new RuntimeException('Milvus: timed out waiting');
            }
            usleep(250_000);
        }
    }

    public function prepareSession(int $size): void
    {
        // Loaded collections are held in memory: Milvus' equivalent of warm caches.
        $this->load($this->collection($size));
    }

    private function searchParams(): array
    {
        return match ($this->variant) {
            'hnsw' => ['metricType' => 'COSINE', 'params' => ['ef' => (int) $this->param('ef_search', 40)]],
            'ivfflat' => ['metricType' => 'COSINE', 'params' => ['nprobe' => (int) $this->param('probes', 10)]],
            default => ['metricType' => 'COSINE'],
        };
    }

    public function search(int $size, array $vector, int $k, ?int $label = null): array
    {
        return $this->searchRaw($size, $vector, $k, $label !== null ? 'label == '.(int) $label : null);
    }

    private function searchRaw(int $size, array $vector, int $limit, ?string $filter): array
    {
        $body = [
            'collectionName' => $this->collection($size),
            'data' => [$vector],
            'annsField' => 'embedding',
            'limit' => $limit,
            'outputFields' => ['body'],
            'searchParams' => $this->searchParams(),
        ];
        if ($filter !== null) {
            $body['filter'] = $filter;
        }

        return array_map(fn ($hit) => [
            'id' => (int) $hit['id'],
            'score' => (float) $hit['distance'], // COSINE: higher is closer
            'body' => $hit['body'] ?? '',
        ], $this->call('entities/search', $body) ?? []);
    }

    public function similar(int $size, int $id, int $k): array
    {
        // Two requests, as an application would do it: fetch the stored vector, then search with it.
        $rows = $this->call('entities/get', ['collectionName' => $this->collection($size), 'id' => [$id], 'outputFields' => ['embedding']]);
        if (! $rows) {
            return [];
        }
        $hits = array_values(array_filter($this->searchRaw($size, $rows[0]['embedding'], $k + 1, null), fn ($hit) => $hit['id'] !== $id));

        return array_slice($hits, 0, $k);
    }

    public function lookup(int $size, int $id): ?array
    {
        $rows = $this->call('entities/get', ['collectionName' => $this->collection($size), 'id' => [$id], 'outputFields' => ['title', 'body', 'embedding']]);

        return $rows ? ['id' => (int) $rows[0]['id'], 'body' => $rows[0]['body'], 'vector' => $rows[0]['embedding']] : null;
    }

    public function insert(int $size, array $document): void
    {
        $this->call('entities/insert', ['collectionName' => $this->collection($size), 'data' => [self::row($document)]]);
    }

    public function delete(int $size, array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $this->call('entities/delete', ['collectionName' => $this->collection($size), 'filter' => 'id in ['.implode(',', array_map('intval', $ids)).']']);
    }

    private static function row(array $document): array
    {
        return [
            'id' => (int) $document['id'],
            'label' => (int) $document['label'],
            'title' => $document['title'],
            'body' => $document['body'],
            'embedding' => array_map('floatval', $document['vector']),
        ];
    }
}
