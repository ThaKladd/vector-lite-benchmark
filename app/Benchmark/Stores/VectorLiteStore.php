<?php

namespace App\Benchmark\Stores;

use App\Models\VectorLite\Document;
use Composer\InstalledVersions;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ThaKladd\VectorLite\Support\VectorLiteFfi;
use ThaKladd\VectorLite\VectorLite;

/**
 * vector-lite on SQLite, used the way an application would: through the
 * Document VectorModel and vector-lite's query builder.
 *
 * Every size has its own database file (database/vectorlite/{size}.sqlite),
 * which the worker makes the default connection (DB_CONNECTION=vectorlite,
 * VECTORLITE_DATABASE=...). vector-lite 0.5 needed that, since it registered
 * COSIM on the default connection only and read its config once; 1.0 does
 * neither, but one process per variant still keeps every run clean.
 */
class VectorLiteStore extends VectorStore
{
    public static function databasePath(int $size, ?string $layout = null): string
    {
        return database_path('vectorlite/'.$size.($layout ? "-{$layout}" : '').'.sqlite');
    }

    public function unavailableReason(): ?string
    {
        if (DB::getDefaultConnection() !== 'vectorlite') {
            return 'vector-lite must run in a worker with DB_CONNECTION=vectorlite';
        }

        return null;
    }

    public function info(): array
    {
        return [
            'vector_lite' => InstalledVersions::getPrettyVersion('thakladd/vector-lite'),
            'sqlite' => DB::selectOne('select sqlite_version() as v')->v,
            'php' => PHP_VERSION,
            'ffi' => VectorLiteFfi::isAvailable(),
            'sqlite_extension' => (bool) config('vector-lite.sqlite_extension'),
            'cached_cosim' => (bool) config('vector-lite.use_cached_cosim'),
            'clusters_size' => config('vector-lite.clusters_size'),
            'clustering_dimensions' => config('vector-lite.use_clustering_dimensions') ? config('vector-lite.clustering_dimensions') : 'full',
        ];
    }

    public function count(int $size): int
    {
        if (! is_file(self::databasePath($size)) || ! Schema::hasTable('documents')) {
            return 0;
        }

        return Document::query()->count();
    }

    public function reset(int $size): void
    {
        Schema::dropIfExists('documents');
        Schema::dropIfExists('document_clusters');
        Schema::dropIfExists('vector_lite_cluster_versions');

        // Same shape as vector-lite 1.0's vector-lite:make + vector-lite:cluster
        // migrations, including the cluster id index and the versions table.
        Schema::create('document_clusters', function (Blueprint $table) {
            $table->id();
            $table->vectorLiteCluster('vector');
            $table->integer('document_count')->default(0);
            $table->timestamps();
        });

        Schema::create('documents', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->unsignedTinyInteger('label')->index();
            $table->string('title');
            $table->text('body');
            $table->vectorLite('vector', dimensions: config('benchmark.dimensions'));
            $table->foreignId('document_cluster_id')->nullable()->index()->constrained();
            $table->double('document_cluster_match')->nullable();
        });

        Schema::create('vector_lite_cluster_versions', function (Blueprint $table) {
            $table->string('cluster_table')->primary();
            $table->unsignedBigInteger('version')->default(0);
        });

        DB::statement('VACUUM');
    }

    public function insertBatch(int $size, array $documents): void
    {
        $rows = [];
        foreach ($documents as $document) {
            $model = new Document([
                'id' => $document['id'],
                'label' => $document['label'],
                'title' => $document['title'],
                'body' => $document['body'],
            ]);
            // vector-lite's mutator: normalizes, packs, hashes and makes the reduced clustering vector.
            $model->vector = $document['vector'];
            $rows[] = $model->getAttributes();
        }

        // Bulk insert skips model events, so clustering happens in buildIndexes().
        DB::transaction(function () use ($rows) {
            foreach (array_chunk($rows, 250) as $chunk) {
                Document::query()->insert($chunk);
            }
        });

        VectorLite::flushMemoryCache();
    }

    public function buildIndexes(int $size, callable $log): array
    {
        if ($this->param('skip_clusters')) {
            return [];
        }

        $dims = config('vector-lite.use_clustering_dimensions') ? config('vector-lite.clustering_dimensions') : config('benchmark.dimensions').' (full)';
        $log('Clustering with vector-lite (clusters_size='.config('vector-lite.clusters_size').", {$dims} dims)...");
        $start = hrtime(true);
        $done = 0;
        $clustered = (new VectorLite(new Document))->rebuildClusters(function () use (&$done, $size, $log) {
            if (++$done % max(1, intdiv($size, 10)) === 0) {
                $log("  clustered {$done}/{$size}");
            }
        });
        $seconds = (hrtime(true) - $start) / 1e9;
        $clusters = DB::table('document_clusters')->count();
        $log(sprintf('  %d documents in %d clusters, %.1fs', $clustered, $clusters, $seconds));

        DB::statement('ANALYZE');

        return [[
            'variant' => 'cluster',
            'name' => "vector-lite clusters ({$dims} dims)",
            'seconds' => $seconds,
            'extra' => ['clusters' => $clusters, 'clusters_size' => config('vector-lite.clusters_size'), 'clustering_dimensions' => $dims],
        ]];
    }

    public function prepareSession(int $size): void
    {
        // Read every row once (the same for every variant), so the first
        // measured operation is not a cold read.
        $small = config('vector-lite.use_clustering_dimensions') ? ' + sum(length(vector_small))' : '';
        DB::select("select sum(length(vector)){$small} + sum(length(body)) from documents");
        DB::select('select count(*) from document_clusters');
    }

    /**
     * "clusters": 0 searches every row, "sqrt" calls filterByClosestClusters()
     * without a number (vector-lite 1.0 then searches the square root of the
     * number of clusters), a number searches that many clusters.
     */
    private function clustered(): bool
    {
        $clusters = $this->param('clusters', 0);

        return $clusters === 'sqrt' || (int) $clusters > 0;
    }

    private function query()
    {
        $query = Document::query();
        if ($this->clustered()) {
            $clusters = $this->param('clusters');
            $query->filterByClosestClusters($clusters === 'sqrt' ? null : (int) $clusters);
        }

        return $query;
    }

    public function search(int $size, array $vector, int $k, ?int $label = null): array
    {
        $query = $this->query();
        if ($label !== null) {
            $query->where('label', $label);
        }

        return $this->hits($query->bestByVector($vector, $k)->get());
    }

    public function similar(int $size, int $id, int $k): array
    {
        $document = Document::query()->find($id);
        if (! $document) {
            return [];
        }

        if ($this->clustered()) {
            // bestByVector($document) leaves the document itself out.
            return $this->hits($this->query()->bestByVector($document, $k)->get());
        }

        // The model API an application would use (on SQLite: every row).
        return $this->hits($document->getBestVectorMatches($k));
    }

    public function lookup(int $size, int $id): ?array
    {
        $document = Document::query()->select(['id', 'label', 'title', 'body', 'vector', 'vector_norm'])->find($id);
        if (! $document) {
            return null;
        }

        return [
            'id' => $document->id,
            'body' => $document->body,
            // Stored normalized; scale back with the norm to get the original embedding.
            'vector' => VectorLite::denormalizeFromBinary($document->getRawOriginal('vector'), (float) $document->vector_norm),
        ];
    }

    public function insert(int $size, array $document): void
    {
        $model = new Document([
            'id' => $document['id'],
            'label' => $document['label'],
            'title' => $document['title'],
            'body' => $document['body'],
        ]);
        $model->vector = $document['vector'];

        if ($this->clustered()) {
            $model->save(); // the created event assigns it to a cluster
        } else {
            Document::withoutEvents(fn () => $model->save());
        }
    }

    public function delete(int $size, array $ids): void
    {
        // Through the model, so cluster counts are kept right.
        Document::query()->whereIn('id', $ids)->get()->each->delete();
    }

    public function afterOperation(): void
    {
        // A PHP-FPM request starts with empty static caches; "flush_cache=0"
        // instead keeps them, like a long-running worker (queue, Octane).
        if ($this->param('flush_cache', 1)) {
            VectorLite::flushMemoryCache();
        }
    }

    /** @return list<array{id: int, score: float, body: string}> */
    private function hits(iterable $models): array
    {
        $hits = [];
        foreach ($models as $model) {
            $hits[] = ['id' => (int) $model->id, 'score' => (float) $model->similarity, 'body' => $model->body];
        }

        return $hits;
    }
}
