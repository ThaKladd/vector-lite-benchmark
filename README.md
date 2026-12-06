# vector-lite benchmark

How fast is [vector-lite](https://github.com/ThaKladd/vector-lite), vector search inside your existing SQLite database for Laravel, next to a real vector database? This repository measures it against **pgvector**, **Turso / libSQL**, **Milvus** and **Pinecone** on the same 100,000 embedded documents, from the same PHP code, and shows the results on a small local site where you can also start new runs.

<!-- RESULTS:START -->
<!-- RESULTS:END -->

## What is measured

| Operation | What one sample is |
| --- | --- |
| `search` | Top-k nearest neighbours of a query embedding. Queries are the held-out AG News test split, so they are not in the corpus. |
| `filtered` | The same, restricted to the query's own category (vector search + a metadata filter). |
| `similar` | Top-k documents similar to an existing document, by id, excluding itself (vector-lite's `$model->getBestVectorMatches()`, Pinecone's query-by-id). |
| `lookup` | Fetch one document, text and embedding, by id. |
| `insert` | Insert one new, already-embedded document into the live, indexed store (removed again afterwards). |
| `load` / `index` | Bulk insert time of the whole corpus, then the time to build each index (vector-lite clusters, HNSW, IVFFlat, DiskANN, and Pinecone's time until every vector is counted). |

Every sample is timed end to end from PHP: building the query, the round trip where there is one, and decoding the hits **with their text**. Each operation reports mean, p50, p95, p99, throughput, peak memory and, for the searches, **recall@k** against the exact neighbours (computed by a full scan, `bench:truth`).

### Backends and variants

| Backend | Variants | How it is reached |
| --- | --- | --- |
| **vector-lite** 0.5 on SQLite | `php` brute force, `php-cache` (COSIM_CACHE, emptied per query like a PHP-FPM request), `php-cache-warm` (cache kept, like a queue worker/Octane), `ffi` (dot product in C through FFI), `cluster` and `cluster-ffi` (search only the 3 closest clusters, schema as `vector-lite:cluster` creates it), `cluster-ffi-idx` (the same with an index on `document_cluster_id`) | in-process, through the `VectorModel` / query builder API an app would use |
| **pgvector** 0.8 on Postgres 17 | `exact` (sequential scan), `hnsw` (m=16, ef_construction=64, ef_search=40), `ivfflat` (lists = rows/1000, probes=10) | TCP to a local container |
| **Turso / libSQL** (sqld) | `exact` (`vector_distance_cos` scan), `diskann` (`vector_top_k`, float8-compressed, 32 neighbours) | HTTP (Hrana) to a local container |
| **Pinecone** serverless | `serverless` | HTTPS to Pinecone's cloud (aws us-east-1) |
| **Milvus** 3.0 standalone | `exact` (FLAT), `hnsw` (M=16, efConstruction=64, ef=40), `ivfflat` (IVF_FLAT, nlist = rows/1000, nprobe=10): the same settings as pgvector | REST API to a local container |

Search parameters can be changed per run (`--param ef_search=100`, which Milvus reads as `ef` and `probes` as `nprobe`) or swept to draw the recall/latency trade-off (`--sweep=clusters:1,3,10,30`).

### Data

[AG News](https://huggingface.co/datasets/sh0416/ag_news): news titles and descriptions in four categories (World, Sports, Business, Sci/Tech), about 240 characters each. Documents 1-100,000 of the train split are the corpus (sizes 1k, 10k and 100k are the first N), documents 100,001-120,000 are new documents for the insert benchmark, and the first 1,000 of the test split are the queries. Everything is embedded once with **nomic-embed-text-v1.5** (768 dimensions, `search_document:` / `search_query:` prefixes) through vector-lite's own `Embeddings` API, against a local LM Studio / Bionic server. The dataset is downloaded at setup and not part of this repository.

## Running it

Requirements: [DDEV](https://ddev.com) and an OpenAI-compatible embedding endpoint (LM Studio/Bionic, Ollama, or OpenAI itself). Pinecone is optional. `ddev start` also starts Postgres + pgvector, libSQL (sqld) and Milvus standalone (embedded etcd, local storage, about 1 GB of RAM idle).

```bash
git clone https://github.com/ThaKladd/vector-lite-benchmark && cd vector-lite-benchmark
cp .env.example .env            # then set the embedding endpoint, and PINECONE_API_KEY if you want Pinecone
ddev start                      # web + pgvector + libsql + milvus containers, queue worker
ddev composer install
ddev artisan key:generate
ddev artisan migrate

ddev artisan bench:setup        # download, embed, load every backend at every size, ground truth
ddev artisan bench:run          # everything; see the options below
ddev launch                     # the results site
```

`bench:setup` is the same as running these one by one:

```bash
ddev artisan bench:dataset                          # AG News → database/database.sqlite
ddev artisan bench:embed --batch=64                 # 121k embeddings (~20 min with a local GPU model)
ddev artisan bench:load                             # all backends, sizes 1k, 10k, 100k (+ index builds)
ddev artisan bench:load pinecone --size=10000       # or one backend / size at a time
ddev artisan bench:truth                            # exact neighbours for recall
ddev artisan bench:status                           # what is ready
```

### bench:run

```bash
ddev artisan bench:run --size=10000                                  # every backend and variant at 10k
ddev artisan bench:run --backend=vectorlite,pgvector --size=100000 --ops=search,filtered
ddev artisan bench:run --variant=ffi,cluster-ffi,hnsw --k=50 --queries=500
ddev artisan bench:run --backend=pgvector --variant=hnsw --sweep=ef_search:10,20,40,100,200
ddev artisan bench:run --backend=vectorlite --sweep=clusters:1,3,10,30 --size=100000
ddev artisan bench:run --param flush_cache=0 --label="warm caches"
```

| Option | Default | |
| --- | --- | --- |
| `--backend=` | all | `vectorlite`, `pgvector`, `libsql`, `pinecone`, `milvus` (comma separated or repeated) |
| `--variant=` | all | variant names from the table above |
| `--size=` | all | `1000`, `10000`, `100000` |
| `--ops=` | all | `search`, `filtered`, `similar`, `lookup`, `insert` |
| `--k=` | 10 | neighbours per search |
| `--queries=` | 100 | measured operations per op, at most |
| `--warmup=` | 10 | unmeasured operations first (after the store has read its table and index into memory) |
| `--inserts=` | 50 | measured inserts |
| `--time-limit=` | 60 | seconds per op per variant before stopping early (at least 5 samples are always taken) |
| `--param=` | | override a variant parameter: `ef_search`, `probes`, `clusters`, `flush_cache`, `overfetch`, `iterative_scan` |
| `--sweep=` | | run every variant that has the parameter once per value |
| `--label=` | | a note shown with the run |

Other commands: `bench:runs` (history), `bench:show {id} --log`, `bench:export` (write `results/*.json`).

### The site

`ddev launch` opens it. **Results** charts the newest result of every backend and variant (or one run): latency per variant, recall against latency, load and index build times, and a size-by-size table, all filterable by size, operation and percentile, with every number also in a table. **Run** queues any of the commands above (the form shows the exact command line), **History** lists every run with its live log, and **Setup** shows what is loaded where. Runs started from the site go through the queue worker that DDEV keeps running. The site starts processes on your machine, so keep it local.

Every run is stored in `database/database.sqlite` and, when it has results, exported to [`results/`](results) as JSON with the machine it ran on.

## How each backend is used

- **vector-lite**: a `Document extends VectorModel` with `$table->vectorLite('vector', dimensions: 768)` plus the cluster table from `vector-lite:cluster`, one SQLite file per corpus size. Bulk loading packs each vector with the model's own mutator and inserts in batches; clusters are then built with vector-lite's `rebuildClusters()` (the path `vector-lite:reembed` uses). Searches use `bestByVector()`, `where('label', ...)`, `getBestVectorMatches()` and `getBestClustersByVector()`. Each variant runs in its own PHP process, because vector-lite reads its config once and registers `COSIM` on the default connection.
- **pgvector**: `COPY` for the bulk load, one table per index type so inserts pay only their own index, `<=>` cosine distance, `hnsw.iterative_scan` / `ivfflat.iterative_scan` so filtered searches still return k rows.
- **libSQL**: `F32_BLOB(768)` columns, inserts batched in one transaction per HTTP request, `libsql_vector_idx` with `compress_neighbors=float8, max_neighbors=32` (the uncompressed default cost 45-65 ms per row already at 1,000 rows), `vector_top_k` for the indexed search and over-fetching ×10 when filtering, since the index cannot filter.
- **Pinecone**: one serverless index (cosine, 768) with a namespace per size, text and category as metadata, upserts of 100, metadata filter for `filtered`, query-by-id for `similar`. The benchmark only ever touches an index it created itself (tagged `created_by=vector-lite-benchmark`).
- **Milvus**: one collection per index type (`docs_{size}_exact|hnsw|ivfflat`, COSINE), id/label/title/body/embedding fields, inserts of 500, flush + index + load timed together as the index build, `label == n` filter expressions, and `similar` as two requests (get the stored vector, then search), since there is no search by id. Default (Bounded) consistency for searches.

Caveats: everything except Pinecone runs on one machine (WSL2 / Docker Desktop here), so the numbers compare the approaches rather than predict production; vector-lite has no network hop while the others do, and Pinecone's numbers are mostly the internet round trip. Recall is measured against a pgvector full scan of the same float32 vectors.

## Findings along the way

- vector-lite 0.5.1's `filterByClosestClusters()` filters on `document_cluster_cluster_id` (it asks the *cluster* model for the foreign key), which SQLite treats as a string literal, so a clustered search returns no rows. The benchmark does the same thing with `getBestClustersByVector()` + `whereIn('document_cluster_id', ...)` until that is fixed.
- vector-lite's `vector-lite:cluster` migration adds `foreignId('document_cluster_id')->constrained()`. MySQL indexes a foreign key by itself, SQLite does not, so the cluster filter scans the whole table, and because the cluster id is stored after the 3 KB vector, it reads every row's overflow pages: at 100k, searching the 620 documents of 3 clusters took 133 ms, as long as a brute-force scan. The `cluster-ffi-idx` variant is the same search with that index added: 65 → 18.6 ms at 100k. Clustered recall stays low regardless (0.25 with 3 clusters, 0.73 with 100), because a cluster's vector is its first member's vector, never a centroid. Details and suggested fixes: [docs/vector-lite-fixes.md](docs/vector-lite-fixes.md).
- Cold caches: at 100k, pgvector HNSW measured 85 ms per search and DiskANN 162 ms when the index was still on disk, against 1.9 ms and 6.3 ms once it was in memory. Every store now reads its table and index once (`pg_prewarm` for Postgres) before measuring, then runs 10 unmeasured warm-up operations.
- libSQL's DiskANN index with default settings stores full float32 neighbour vectors in every node: ~45-65 ms per indexed row even at 1,000 rows, and gigabytes of replication log. Compressed neighbours make it 5-10× faster.

## License

MIT. AG News is distributed by its authors for research and non-commercial use and is downloaded, not redistributed, by this repository.
