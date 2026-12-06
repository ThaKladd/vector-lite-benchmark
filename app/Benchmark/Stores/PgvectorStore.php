<?php

namespace App\Benchmark\Stores;

use App\Benchmark\Support\Vec;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * PostgreSQL + pgvector. Each size gets three identical tables so every
 * variant has a table of its own (inserts then pay only their own index's
 * maintenance): docs_{size}_plain (no vector index, exact search),
 * docs_{size}_hnsw and docs_{size}_ivfflat.
 */
class PgvectorStore extends VectorStore
{
    private const KINDS = ['plain', 'hnsw', 'ivfflat'];

    private function db(): Connection
    {
        return DB::connection('pgvector');
    }

    private function table(int $size, ?string $kind = null): string
    {
        $kind ??= match ($this->variant) {
            'hnsw' => 'hnsw',
            'ivfflat' => 'ivfflat',
            default => 'plain',
        };

        return "docs_{$size}_{$kind}";
    }

    public function unavailableReason(): ?string
    {
        try {
            $this->db()->statement('CREATE EXTENSION IF NOT EXISTS vector');

            return null;
        } catch (Throwable $e) {
            return 'Postgres/pgvector not reachable: '.$e->getMessage();
        }
    }

    public function info(): array
    {
        return [
            'postgres' => $this->db()->selectOne('show server_version')->server_version,
            'pgvector' => $this->db()->selectOne("select extversion from pg_extension where extname = 'vector'")?->extversion,
        ];
    }

    public function count(int $size): int
    {
        $table = $this->table($size);
        if (! $this->db()->selectOne('select to_regclass(?) as t', [$table])->t) {
            return 0;
        }

        return (int) $this->db()->selectOne("select count(*) as c from {$table}")->c;
    }

    public function reset(int $size): void
    {
        $dimensions = (int) config('benchmark.dimensions');
        $this->db()->statement('CREATE EXTENSION IF NOT EXISTS vector');
        foreach (self::KINDS as $kind) {
            $table = $this->table($size, $kind);
            $this->db()->statement("DROP TABLE IF EXISTS {$table}");
            $this->db()->statement("CREATE TABLE {$table} (
                id bigint PRIMARY KEY,
                label smallint NOT NULL,
                title text NOT NULL,
                body text NOT NULL,
                embedding vector({$dimensions}) NOT NULL
            )");
        }
    }

    public function insertBatch(int $size, array $documents): void
    {
        // COPY, Postgres' own bulk path. Only the plain table is loaded here;
        // the indexed tables are filled from it in buildIndexes().
        $rows = [];
        foreach ($documents as $document) {
            $rows[] = implode("\t", [
                $document['id'],
                $document['label'],
                self::copyEscape($document['title']),
                self::copyEscape($document['body']),
                Vec::literal($document['vector']),
            ]);
        }

        $pdo = $this->db()->getPdo();
        $table = $this->table($size, 'plain');
        $ok = method_exists($pdo, 'copyFromArray')
            ? $pdo->copyFromArray($table, $rows, "\t", '\\\\N', 'id,label,title,body,embedding')
            : $pdo->pgsqlCopyFromArray($table, $rows, "\t", '\\\\N', 'id,label,title,body,embedding');

        if (! $ok) {
            throw new \RuntimeException('COPY into '.$table.' failed: '.json_encode($pdo->errorInfo()));
        }
    }

    public function buildIndexes(int $size, callable $log): array
    {
        $build = config('benchmark.backends.pgvector.build');
        $plain = $this->table($size, 'plain');
        $results = [];

        $this->db()->statement("CREATE INDEX ON {$plain} (label)");
        $this->db()->statement("ANALYZE {$plain}");

        foreach (['hnsw', 'ivfflat'] as $kind) {
            $table = $this->table($size, $kind);
            $this->db()->statement("TRUNCATE {$table}");
            $this->db()->statement("INSERT INTO {$table} SELECT * FROM {$plain}");
            $this->db()->statement("CREATE INDEX ON {$table} (label)");
        }

        $m = (int) $this->param('hnsw_m', $build['hnsw_m']);
        $ef = (int) $this->param('hnsw_ef_construction', $build['hnsw_ef_construction']);
        $log("Building HNSW index (m={$m}, ef_construction={$ef})...");
        $start = hrtime(true);
        $this->db()->statement('SET maintenance_work_mem = \'2GB\'');
        $this->db()->statement("CREATE INDEX ON {$this->table($size, 'hnsw')} USING hnsw (embedding vector_cosine_ops) WITH (m = {$m}, ef_construction = {$ef})");
        $seconds = (hrtime(true) - $start) / 1e9;
        $log(sprintf('  %.1fs', $seconds));
        $results[] = ['variant' => 'hnsw', 'name' => 'HNSW index', 'seconds' => $seconds, 'extra' => ['m' => $m, 'ef_construction' => $ef]];

        // pgvector's advice: rows / 1000 lists up to 1M rows.
        $lists = $this->param('ivfflat_lists', $build['ivfflat_lists']);
        $lists = is_numeric($lists) ? (int) $lists : max(10, intdiv($size, 1000));
        $log("Building IVFFlat index (lists={$lists})...");
        $start = hrtime(true);
        $this->db()->statement("CREATE INDEX ON {$this->table($size, 'ivfflat')} USING ivfflat (embedding vector_cosine_ops) WITH (lists = {$lists})");
        $seconds = (hrtime(true) - $start) / 1e9;
        $log(sprintf('  %.1fs', $seconds));
        $results[] = ['variant' => 'ivfflat', 'name' => 'IVFFlat index', 'seconds' => $seconds, 'extra' => ['lists' => $lists]];

        foreach (self::KINDS as $kind) {
            $this->db()->statement("VACUUM ANALYZE {$this->table($size, $kind)}");
        }

        return $results;
    }

    public function prepareSession(int $size): void
    {
        $db = $this->db();
        match ($this->variant) {
            // The plain table has no vector index; keep the planner from using the label index for unfiltered scans too.
            'exact' => $db->statement('SET enable_indexscan = off'),
            'hnsw' => (function () use ($db) {
                $db->statement('SET hnsw.ef_search = '.(int) $this->param('ef_search', 40));
                // pgvector 0.8: keep scanning until enough rows pass a WHERE filter.
                $db->statement("SET hnsw.iterative_scan = '".($this->param('iterative_scan', 'strict_order'))."'");
            })(),
            'ivfflat' => (function () use ($db) {
                $db->statement('SET ivfflat.probes = '.(int) $this->param('probes', 10));
                $db->statement("SET ivfflat.iterative_scan = '".($this->param('iterative_scan', 'relaxed_order'))."'");
            })(),
            default => null,
        };

        // 768-dim vectors are stored out of line (TOAST), so the planner thinks
        // a sequential scan of a 10k table is cheap and skips the vector index
        // (it does use it at 100k). The index variants exist to measure the
        // index: keep the planner on it, as pgvector's FAQ suggests.
        if (in_array($this->variant, ['hnsw', 'ivfflat'], true)) {
            $db->statement('SET enable_seqscan = off');
        }

        // Load the table, its TOASTed vectors and its indexes into shared
        // buffers, so the first measured operation is not a cold read.
        $table = $this->table($size);
        $db->statement('CREATE EXTENSION IF NOT EXISTS pg_prewarm');
        $db->select(
            'SELECT pg_prewarm(c.oid) FROM pg_class c WHERE c.oid = ?::regclass
                OR c.oid = (SELECT reltoastrelid FROM pg_class WHERE oid = ?::regclass)
                OR c.oid IN (SELECT indexrelid FROM pg_index WHERE indrelid = ?::regclass)',
            [$table, $table, $table]
        );
    }

    public function search(int $size, array $vector, int $k, ?int $label = null): array
    {
        $table = $this->table($size);
        $literal = Vec::literal($vector);
        $where = $label !== null ? 'WHERE label = ?' : '';
        $bindings = $label !== null ? [$literal, $label, $literal, $k] : [$literal, $literal, $k];

        $rows = $this->db()->select(
            "SELECT id, body, 1 - (embedding <=> ?::vector) AS score FROM {$table} {$where} ORDER BY embedding <=> ?::vector LIMIT ?",
            $bindings
        );

        return self::hits($rows);
    }

    public function similar(int $size, int $id, int $k): array
    {
        $table = $this->table($size);
        // The subquery runs once (an InitPlan), so the index can still order by it.
        $rows = $this->db()->select(
            "SELECT id, body, 1 - (embedding <=> (SELECT embedding FROM {$table} WHERE id = ?)) AS score
             FROM {$table} WHERE id <> ?
             ORDER BY embedding <=> (SELECT embedding FROM {$table} WHERE id = ?) LIMIT ?",
            [$id, $id, $id, $k]
        );

        return self::hits($rows);
    }

    public function lookup(int $size, int $id): ?array
    {
        $row = $this->db()->selectOne("SELECT id, body, embedding::text AS embedding FROM {$this->table($size)} WHERE id = ?", [$id]);
        if (! $row) {
            return null;
        }

        return ['id' => (int) $row->id, 'body' => $row->body, 'vector' => json_decode($row->embedding, true)];
    }

    public function insert(int $size, array $document): void
    {
        $this->db()->insert(
            "INSERT INTO {$this->table($size)} (id, label, title, body, embedding) VALUES (?, ?, ?, ?, ?::vector)",
            [$document['id'], $document['label'], $document['title'], $document['body'], Vec::literal($document['vector'])]
        );
    }

    public function delete(int $size, array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $this->db()->table($this->table($size))->whereIn('id', $ids)->delete();
    }

    /** Ground truth: exact top-n by a full scan of the plain table. @return list<int> */
    public function exactIds(int $size, array $vector, int $n, ?int $label = null, ?int $excludeId = null): array
    {
        $table = $this->table($size, 'plain');
        $conditions = [];
        $bindings = [];
        if ($label !== null) {
            $conditions[] = 'label = ?';
            $bindings[] = $label;
        }
        if ($excludeId !== null) {
            $conditions[] = 'id <> ?';
            $bindings[] = $excludeId;
        }
        $bindings[] = Vec::literal($vector);
        $bindings[] = $n;
        $where = $conditions ? 'WHERE '.implode(' AND ', $conditions) : '';

        return array_map(
            fn ($row) => (int) $row->id,
            $this->db()->select("SELECT id FROM {$table} {$where} ORDER BY embedding <=> ?::vector LIMIT ?", $bindings)
        );
    }

    private static function copyEscape(string $value): string
    {
        return strtr($value, ['\\' => '\\\\', "\t" => '\\t', "\n" => '\\n', "\r" => '\\r']);
    }

    /** @return list<array{id: int, score: float, body: string}> */
    private static function hits(array $rows): array
    {
        return array_map(fn ($row) => ['id' => (int) $row->id, 'score' => (float) $row->score, 'body' => $row->body], $rows);
    }
}
