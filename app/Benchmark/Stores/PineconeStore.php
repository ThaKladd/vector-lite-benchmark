<?php

namespace App\Benchmark\Stores;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use RuntimeException;
use Throwable;

/**
 * Pinecone serverless, over its REST API. One index (created on first load,
 * cosine, 768 dims) with one namespace per corpus size. The text is kept as
 * metadata so a search returns it like the other stores do.
 */
class PineconeStore extends VectorStore
{
    private ?Client $control = null;

    private ?Client $data = null;

    private static function namespace(int $size): string
    {
        return "size-{$size}";
    }

    private function headers(): array
    {
        return [
            'Api-Key' => (string) config('benchmark.pinecone.api_key'),
            'X-Pinecone-API-Version' => config('benchmark.pinecone.api_version'),
            'Content-Type' => 'application/json',
        ];
    }

    private function control(): Client
    {
        return $this->control ??= new Client(['base_uri' => 'https://api.pinecone.io', 'timeout' => 60, 'headers' => $this->headers()]);
    }

    private function data(): Client
    {
        if ($this->data) {
            return $this->data;
        }

        $index = $this->describeIndex();
        if (! $index) {
            throw new RuntimeException('Pinecone index "'.config('benchmark.pinecone.index').'" does not exist yet; run bench:load pinecone first.');
        }

        return $this->data = new Client(['base_uri' => 'https://'.$index['host'], 'timeout' => 60, 'headers' => $this->headers()]);
    }

    private function describeIndex(): ?array
    {
        try {
            return $this->json($this->control()->get('/indexes/'.config('benchmark.pinecone.index')));
        } catch (ClientException $e) {
            if ($e->getResponse()->getStatusCode() === 404) {
                return null;
            }
            throw $e;
        }
    }

    private function ensureIndex(callable $log): array
    {
        $index = $this->describeIndex();
        if (! $index) {
            $log('Creating Pinecone serverless index '.config('benchmark.pinecone.index').'...');
            $this->control()->post('/indexes', ['json' => [
                'name' => config('benchmark.pinecone.index'),
                'dimension' => (int) config('benchmark.dimensions'),
                'metric' => 'cosine',
                'spec' => ['serverless' => [
                    'cloud' => config('benchmark.pinecone.cloud'),
                    'region' => config('benchmark.pinecone.region'),
                ]],
                'deletion_protection' => 'disabled',
            ]]);
        }

        for ($i = 0; $i < 120; $i++) {
            $index = $this->describeIndex();
            if (($index['status']['ready'] ?? false) === true) {
                return $index;
            }
            sleep(2);
        }

        throw new RuntimeException('Pinecone index did not become ready');
    }

    public function unavailableReason(): ?string
    {
        if (! config('benchmark.pinecone.api_key')) {
            return 'PINECONE_API_KEY is not set in .env';
        }

        try {
            $this->control()->get('/indexes');

            return null;
        } catch (Throwable $e) {
            return 'Pinecone API not reachable: '.$e->getMessage();
        }
    }

    public function info(): array
    {
        $index = $this->describeIndex();

        return [
            'index' => config('benchmark.pinecone.index'),
            'cloud' => $index['spec']['serverless']['cloud'] ?? config('benchmark.pinecone.cloud'),
            'region' => $index['spec']['serverless']['region'] ?? config('benchmark.pinecone.region'),
            'api_version' => config('benchmark.pinecone.api_version'),
        ];
    }

    public function count(int $size): int
    {
        if (! $this->describeIndex()) {
            return 0;
        }
        $stats = $this->json($this->data()->post('/describe_index_stats', ['json' => (object) []]));

        return (int) ($stats['namespaces'][self::namespace($size)]['vectorCount'] ?? 0);
    }

    public function reset(int $size): void
    {
        $this->ensureIndex(fn () => null);
        try {
            $this->data()->post('/vectors/delete', ['json' => ['deleteAll' => true, 'namespace' => self::namespace($size)]]);
        } catch (ClientException $e) {
            if ($e->getResponse()->getStatusCode() !== 404) { // namespace does not exist yet
                throw $e;
            }
        }
    }

    public function insertBatch(int $size, array $documents): void
    {
        // Pinecone takes at most 2 MB per upsert; 100 vectors of 768 floats plus text stay well below.
        foreach (array_chunk($documents, 100) as $chunk) {
            $this->withRetry(fn () => $this->data()->post('/vectors/upsert', ['json' => [
                'namespace' => self::namespace($size),
                'vectors' => array_map(self::vector(...), $chunk),
            ]]));
        }
    }

    public function buildIndexes(int $size, callable $log): array
    {
        // Pinecone indexes on its own; measure how long until every vector is counted.
        $log('Waiting for Pinecone to report all vectors...');
        $start = hrtime(true);
        do {
            $count = $this->count($size);
            if ($count >= $size) {
                break;
            }
            sleep(2);
        } while ((hrtime(true) - $start) / 1e9 < 1800);
        $seconds = (hrtime(true) - $start) / 1e9;
        $log(sprintf('  %d vectors visible after %.1fs', $count, $seconds));

        return [['variant' => 'serverless', 'name' => 'Pinecone freshness (until all vectors counted)', 'seconds' => $seconds]];
    }

    public function search(int $size, array $vector, int $k, ?int $label = null): array
    {
        $body = [
            'namespace' => self::namespace($size),
            'vector' => $vector,
            'topK' => $k,
            'includeMetadata' => true,
            'includeValues' => false,
        ];
        if ($label !== null) {
            $body['filter'] = ['label' => ['$eq' => $label]];
        }

        return self::hits($this->json($this->withRetry(fn () => $this->data()->post('/query', ['json' => $body]))));
    }

    public function similar(int $size, int $id, int $k): array
    {
        // Pinecone can query by the id of a stored vector.
        $response = $this->json($this->withRetry(fn () => $this->data()->post('/query', ['json' => [
            'namespace' => self::namespace($size),
            'id' => (string) $id,
            'topK' => $k + 1,
            'includeMetadata' => true,
            'includeValues' => false,
        ]])));

        $hits = array_values(array_filter(self::hits($response), fn ($hit) => $hit['id'] !== $id));

        return array_slice($hits, 0, $k);
    }

    public function lookup(int $size, int $id): ?array
    {
        $response = $this->json($this->withRetry(fn () => $this->data()->get('/vectors/fetch', ['query' => [
            'ids' => (string) $id,
            'namespace' => self::namespace($size),
        ]])));
        $vector = $response['vectors'][(string) $id] ?? null;

        return $vector ? ['id' => $id, 'body' => $vector['metadata']['body'] ?? '', 'vector' => $vector['values']] : null;
    }

    public function insert(int $size, array $document): void
    {
        $this->withRetry(fn () => $this->data()->post('/vectors/upsert', ['json' => [
            'namespace' => self::namespace($size),
            'vectors' => [self::vector($document)],
        ]]));
    }

    public function delete(int $size, array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $this->data()->post('/vectors/delete', ['json' => [
            'namespace' => self::namespace($size),
            'ids' => array_map('strval', $ids),
        ]]);
    }

    private static function vector(array $document): array
    {
        return [
            'id' => (string) $document['id'],
            'values' => $document['vector'],
            'metadata' => ['label' => $document['label'], 'title' => $document['title'], 'body' => $document['body']],
        ];
    }

    private function withRetry(callable $request): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $request();
            } catch (ClientException $e) {
                if ($e->getResponse()->getStatusCode() !== 429 || $attempt >= 6) {
                    throw $e;
                }
                usleep(500_000 * 2 ** $attempt); // rate limited: back off
            }
        }
    }

    private function json($response): array
    {
        return json_decode((string) $response->getBody(), true) ?? [];
    }

    /** @return list<array{id: int, score: float, body: string}> */
    private static function hits(array $response): array
    {
        return array_map(fn ($match) => [
            'id' => (int) $match['id'],
            'score' => (float) $match['score'],
            'body' => $match['metadata']['body'] ?? '',
        ], $response['matches'] ?? []);
    }
}
