<?php

namespace App\Benchmark\Support;

use GuzzleHttp\Client;
use RuntimeException;

/**
 * Minimal libSQL / Turso client over the Hrana HTTP pipeline API
 * (POST /v2/pipeline). One Guzzle client is kept for the whole process,
 * so the connection is reused like a database connection would be.
 */
class LibsqlClient
{
    private Client $http;

    public function __construct(string $url, ?string $authToken = null, float $timeout = 3600)
    {
        $this->http = new Client([
            'base_uri' => rtrim($url, '/'),
            'timeout' => $timeout,
            'headers' => array_filter([
                'Content-Type' => 'application/json',
                'Authorization' => $authToken ? "Bearer {$authToken}" : null,
            ]),
        ]);
    }

    /**
     * Run statements in one pipeline (one HTTP request) and return each
     * statement's rows as associative arrays.
     *
     * @param  list<string|array{0: string, 1?: list<mixed>}>  $statements
     * @return list<list<array<string, mixed>>>
     */
    public function batch(array $statements): array
    {
        $requests = [];
        foreach ($statements as $statement) {
            [$sql, $args] = is_string($statement) ? [$statement, []] : [$statement[0], $statement[1] ?? []];
            $requests[] = ['type' => 'execute', 'stmt' => ['sql' => $sql, 'args' => array_map(self::encode(...), $args)]];
        }
        $requests[] = ['type' => 'close'];

        // Unescaped slashes: sqld reads base64 blobs as borrowed strings and rejects "\/" escapes in them.
        $body = json_encode(['requests' => $requests], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $response = json_decode((string) $this->http->post('/v2/pipeline', ['body' => $body])->getBody(), true);

        $results = [];
        foreach ($response['results'] as $i => $result) {
            if ($i === count($statements)) {
                break; // the close
            }
            if ($result['type'] !== 'ok') {
                throw new RuntimeException('libSQL: '.($result['error']['message'] ?? json_encode($result)));
            }
            $rows = [];
            $columns = array_column($result['response']['result']['cols'], 'name');
            foreach ($result['response']['result']['rows'] as $row) {
                $rows[] = array_combine($columns, array_map(self::decode(...), $row));
            }
            $results[] = $rows;
        }

        return $results;
    }

    /** @return list<array<string, mixed>> */
    public function query(string $sql, array $args = []): array
    {
        return $this->batch([[$sql, $args]])[0];
    }

    public function statement(string $sql, array $args = []): void
    {
        $this->batch([[$sql, $args]]);
    }

    /** Wrap a value so it is sent as a BLOB (e.g. a packed float32 vector). */
    public static function blob(string $bytes): array
    {
        return ['__blob' => $bytes];
    }

    private static function encode(mixed $value): array
    {
        return match (true) {
            $value === null => ['type' => 'null'],
            is_array($value) && isset($value['__blob']) => ['type' => 'blob', 'base64' => base64_encode($value['__blob'])],
            is_int($value) => ['type' => 'integer', 'value' => (string) $value],
            is_float($value) => ['type' => 'float', 'value' => $value],
            default => ['type' => 'text', 'value' => (string) $value],
        };
    }

    private static function decode(array $value): mixed
    {
        return match ($value['type']) {
            'null' => null,
            'integer' => (int) $value['value'],
            'float' => (float) $value['value'],
            'blob' => base64_decode($value['base64']),
            default => $value['value'],
        };
    }
}
