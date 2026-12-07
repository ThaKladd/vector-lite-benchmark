# vector-lite benchmark

Laravel 13 app (PHP 8.5, DDEV) that benchmarks `thakladd/vector-lite` (vector search inside SQLite) against pgvector, Turso/libSQL, Milvus and Pinecone, with artisan commands and a small web UI to run them and read the results.

**PHP, Composer and Node only exist inside DDEV**: prefix every tool command with `ddev` (`ddev artisan bench:status`, `ddev composer ...`).

## Services

- `web`: the app. SQLite `database/database.sqlite` holds the dataset, embeddings, ground truth, runs and results.
- `pgvector` (`.ddev/docker-compose.pgvector.yaml`): Postgres 17 + pgvector, connection `pgvector` (host `pgvector`, db/user/pass `db`).
- `libsql` (`.ddev/docker-compose.libsql.yaml`): Turso's sqld, Hrana HTTP at `http://libsql:8080`. Client: `App\Benchmark\Support\LibsqlClient` (JSON must be sent with unescaped slashes: sqld rejects `\/` in base64 blobs).
- `milvus` (`.ddev/docker-compose.milvus.yaml`): Milvus v3 standalone (embedded etcd, local storage), REST v2 at `http://milvus:19530/v2/vectordb/`. Errors come back as HTTP 200 with a non-zero `code` (`MilvusStore::call()` throws on those). Collections must be flushed, indexed and loaded before search/count.
- Pinecone: REST API, needs `PINECONE_API_KEY`; the index is created on first `bench:load pinecone`. The account has other indexes: `PineconeStore` only uses an index tagged `created_by=vector-lite-benchmark` and must never touch others.
- Embeddings: Bionic (LM Studio) on the Windows host, `http://host.docker.internal:1235/v1/`, `text-embedding-nomic-embed-text-v1.5`, 768 dims, prefixes `search_document: ` / `search_query: `. Start it with `/mnt/c/Users/johni/.lmstudio/bin/lms.exe server start` and `lms.exe load text-embedding-nomic-embed-text-v1.5 --gpu max -y`.
- Queue worker: a DDEV `web_extra_daemons` entry runs `queue:work` for runs started from the UI. It caches code: `ddev exec supervisorctl restart webextradaemons:queue` after changing PHP.

## Flow

`bench:dataset` (AG News → `dataset_documents` 1..120000, `dataset_queries`) → `bench:embed` → `bench:load` (per backend and size) → `bench:truth` (exact neighbours via a pgvector full scan) → `bench:run`. `bench:setup` does the first four, `bench:status` shows what is ready. Corpus size N = documents 1..N; documents after 100k are the insert pool.

## Design

- `config/benchmark.php` is the single source of backends, variants (with default `params` and per-variant `env`), sizes, operations and defaults.
- Stores (`app/Benchmark/Stores/*`) extend `VectorStore`: reset, insertBatch, buildIndexes, search, similar, lookup, insert, delete. pgvector and libSQL keep one table per index type (`docs_{size}_plain|hnsw|ivfflat`, `docs_{size}_plain|ann`).
- **Every (backend, variant, size) runs in its own process** (`bench:worker`, started by `WorkerLauncher`), with the variant's `env`. vector-lite workers get `DB_CONNECTION=vectorlite` and `VECTORLITE_DATABASE=database/vectorlite/{size}.sqlite`. App models pin `$connection = 'sqlite'`.
- Every bench command records a `BenchmarkRun` (trait `RecordsRun`); `--run=ID` attaches to a run the UI queued. Results are `BenchmarkResult` rows and are exported to `results/*.json` (committed).
- vector-lite is on 1.0. Every vector-lite variant sets `VECTOR_LITE_SQLITE_EXTENSION` (COSIM in C inside SQLite), `VECTOR_LITE_FFI_ENABLED` and `VECTOR_LITE_USE_CACHED_COSIM` explicitly. The `clusters` param is 0 (brute force), `sqrt` (`filterByClosestClusters()` without a number, 1.0's default) or a number. The schema in `VectorLiteStore::reset()` mirrors 1.0's migrations (cluster id index, `vector_lite_cluster_versions`).
- The Results page shows vector-lite results of the installed version only (`ResultsView::latest()`); `/compare` (`ResultsView::versionComparison()`) puts them next to the previous version's (0.5.1, baseline runs in `docs/vector-lite-fixes.md`). `bench:readme` writes both into README.md.
- libSQL's default DiskANN settings (uncompressed neighbours) cost ~45-65 ms per row; the default build is `compress_neighbors=float8,max_neighbors=32`.
- Web UI: plain Blade + `public/css/app.css` + `public/js/{charts,dashboard}.js` (no build step, hand-written SVG charts). Backend colours are fixed categorical slots (`ResultsView::slot`).
