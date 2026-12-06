<?php

namespace App\Benchmark\Stores;

use App\Benchmark\Support\LibsqlClient;
use App\Benchmark\Support\Vec;
use Throwable;

/**
 * Turso's libSQL server (sqld): SQLite with native F32_BLOB vector columns
 * and DiskANN vector indexes, over HTTP. Two tables per size, like pgvector:
 * docs_{size}_plain (exact scans) and docs_{size}_ann (with the DiskANN index).
 */
class LibsqlStore extends VectorStore
{
    private ?LibsqlClient $client = null;

    private function client(): LibsqlClient
    {
        return $this->client ??= new LibsqlClient(config('benchmark.libsql.url'), config('benchmark.libsql.auth_token'));
    }

    private function table(int $size, ?string $kind = null): string
    {
        $kind ??= $this->variant === 'diskann' ? 'ann' : 'plain';

        return "docs_{$size}_{$kind}";
    }

    private function index(int $size): string
    {
        return "docs_{$size}_ann_idx";
    }

    public function unavailableReason(): ?string
    {
        try {
            $this->client()->query('select 1');

            return null;
        } catch (Throwable $e) {
            return 'libSQL server not reachable at '.config('benchmark.libsql.url').': '.$e->getMessage();
        }
    }

    public function info(): array
    {
        return [
            'libsql_sqlite' => $this->client()->query('select sqlite_version() as v')[0]['v'] ?? null,
            'url' => config('benchmark.libsql.url'),
        ];
    }

    public function count(int $size): int
    {
        $table = $this->table($size);
        if (! $this->client()->query("select name from sqlite_master where type = 'table' and name = ?", [$table])) {
            return 0;
        }

        return (int) $this->client()->query("select count(*) as c from {$table}")[0]['c'];
    }

    public function reset(int $size): void
    {
        $dimensions = (int) config('benchmark.dimensions');
        foreach (['plain', 'ann'] as $kind) {
            $table = $this->table($size, $kind);
            $this->client()->batch([
                "DROP TABLE IF EXISTS {$table}",
                "CREATE TABLE {$table} (id INTEGER PRIMARY KEY, label INTEGER NOT NULL, title TEXT NOT NULL, body TEXT NOT NULL, embedding F32_BLOB({$dimensions}) NOT NULL)",
                "CREATE INDEX {$table}_label ON {$table} (label)",
            ]);
        }
    }

    public function insertBatch(int $size, array $documents): void
    {
        // One HTTP request per batch, in one transaction.
        $statements = ['BEGIN'];
        foreach ($documents as $document) {
            $statements[] = [
                "INSERT INTO {$this->table($size, 'plain')} (id, label, title, body, embedding) VALUES (?, ?, ?, ?, ?)",
                [$document['id'], $document['label'], $document['title'], $document['body'], LibsqlClient::blob(Vec::pack($document['vector']))],
            ];
        }
        $statements[] = 'COMMIT';
        $this->client()->batch($statements);
    }

    public function buildIndexes(int $size, callable $log): array
    {
        $plain = $this->table($size, 'plain');
        $ann = $this->table($size, 'ann');
        $options = (string) $this->param('index_options', config('benchmark.backends.libsql.build.index_options', 'metric=cosine'));

        $this->client()->statement("INSERT INTO {$ann} SELECT * FROM {$plain}");

        $log("Building DiskANN index ({$options})...");
        $start = hrtime(true);
        $this->client()->statement("CREATE INDEX {$this->index($size)} ON {$ann} (libsql_vector_idx(embedding, '".str_replace(',', "', '", $options)."'))");
        $seconds = (hrtime(true) - $start) / 1e9;
        $log(sprintf('  %.1fs', $seconds));

        return [['variant' => 'diskann', 'name' => 'DiskANN index', 'seconds' => $seconds, 'extra' => ['options' => $options]]];
    }

    public function prepareSession(int $size): void
    {
        // Read every row and, for DiskANN, every index node once, so the first
        // measured operation is not a cold read.
        $this->client()->query("select sum(length(embedding)) + sum(length(body)) from {$this->table($size)}");
        if ($this->variant === 'diskann') {
            $this->client()->query("select sum(length(data)) from {$this->index($size)}_shadow");
        }
    }

    public function search(int $size, array $vector, int $k, ?int $label = null): array
    {
        $blob = LibsqlClient::blob(Vec::pack($vector));
        $table = $this->table($size);

        if ($this->variant === 'diskann') {
            // vector_top_k returns the k nearest rowids; a filter can only be
            // applied afterwards, so over-fetch when filtering.
            $fetch = $label !== null ? $k * (int) $this->param('overfetch', 10) : $k;
            $where = $label !== null ? 'WHERE d.label = ?' : '';
            $args = $label !== null ? [$blob, $blob, $fetch, $label, $k] : [$blob, $blob, $fetch, $k];
            $rows = $this->client()->query(
                "SELECT d.id, d.body, 1 - vector_distance_cos(d.embedding, ?) AS score
                 FROM vector_top_k('{$this->index($size)}', ?, ?) AS t JOIN {$table} d ON d.rowid = t.id
                 {$where} ORDER BY score DESC LIMIT ?",
                $args
            );
        } else {
            $where = $label !== null ? 'WHERE label = ?' : '';
            $args = $label !== null ? [$blob, $label, $k] : [$blob, $k];
            $rows = $this->client()->query(
                "SELECT id, body, 1 - vector_distance_cos(embedding, ?) AS score FROM {$table} {$where} ORDER BY score DESC LIMIT ?",
                $args
            );
        }

        return self::hits($rows);
    }

    public function similar(int $size, int $id, int $k): array
    {
        $table = $this->table($size);
        if ($this->variant === 'diskann') {
            $rows = $this->client()->query(
                "SELECT d.id, d.body, 1 - vector_distance_cos(d.embedding, (SELECT embedding FROM {$table} WHERE id = ?)) AS score
                 FROM vector_top_k('{$this->index($size)}', (SELECT embedding FROM {$table} WHERE id = ?), ?) AS t JOIN {$table} d ON d.rowid = t.id
                 WHERE d.id <> ? ORDER BY score DESC LIMIT ?",
                [$id, $id, $k + 1, $id, $k]
            );
        } else {
            $rows = $this->client()->query(
                "SELECT id, body, 1 - vector_distance_cos(embedding, (SELECT embedding FROM {$table} WHERE id = ?)) AS score
                 FROM {$table} WHERE id <> ? ORDER BY score DESC LIMIT ?",
                [$id, $id, $k]
            );
        }

        return self::hits($rows);
    }

    public function lookup(int $size, int $id): ?array
    {
        $row = $this->client()->query("SELECT id, body, embedding FROM {$this->table($size)} WHERE id = ?", [$id])[0] ?? null;

        return $row ? ['id' => $row['id'], 'body' => $row['body'], 'vector' => Vec::unpack($row['embedding'])] : null;
    }

    public function insert(int $size, array $document): void
    {
        $this->client()->statement(
            "INSERT INTO {$this->table($size)} (id, label, title, body, embedding) VALUES (?, ?, ?, ?, ?)",
            [$document['id'], $document['label'], $document['title'], $document['body'], LibsqlClient::blob(Vec::pack($document['vector']))]
        );
    }

    public function delete(int $size, array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $this->client()->statement('DELETE FROM '.$this->table($size).' WHERE id IN ('.implode(',', array_map('intval', $ids)).')');
    }

    /** @return list<array{id: int, score: float, body: string}> */
    private static function hits(array $rows): array
    {
        return array_map(fn ($row) => ['id' => (int) $row['id'], 'score' => (float) $row['score'], 'body' => $row['body']], $rows);
    }
}
