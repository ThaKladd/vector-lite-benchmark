# vector-lite benchmark

How fast is [vector-lite](https://github.com/ThaKladd/vector-lite), vector search inside your existing SQLite database for Laravel, next to a real vector database? This repository measures it against **pgvector**, **Turso / libSQL**, **Milvus** and **Pinecone** on the same 100,000 embedded documents, from the same PHP code, and shows the results on a small local site where you can also start new runs.

## In short

The [v1.1.0 comparison](#clustered-search-in-v110) measures the effect of the upgrade from v1.0.1. The [full results](#results) cover search, filtering, similar documents, lookups, inserts and index builds at 1,000, 10,000 and 100,000 documents. We reran vector-lite with the published v1.1.0 package and kept the earlier measurements for the other backends.

- **First search with full centroids.** At 100k documents, clearing the in-process centroid index between searches showed a **31%** reduction in median latency with FFI (12.63 → 8.67 ms) and **47%** without FFI (15.44 → 8.16 ms). Recall held at 95.2%.
- **Warm clustered search.** In the same comparison with FFI, v1.1.0 took 7.66 ms with default clustering (83.5% recall) and 8.00 ms with full centroids (95.2%).
- **Tuning.** Across [all 1,000 test queries](#tuning-on-all-1000-held-out-queries), eight full clusters took **4.03 ms** at 90.74% recall. Twenty took 7.99 ms at 96.08% recall.
- **Search across backends.** At 100k, pgvector HNSW took 2.07 ms and Milvus HNSW 4.03 ms, both at 97% recall. For a full scan, Milvus took 36.2 ms, vector-lite 53.2 ms, libSQL 146.9 ms and pgvector 159.9 ms.
- **Local reads and writes.** With default clustering, vector-lite took 0.07 ms to look up a document and 0.30 ms to insert one. SQLite runs in the PHP process. All other backends pay for a network round trip.

These are single-client measurements on one machine with 768-dimensional embeddings and k = 10. See [what the benchmark does not show](#what-this-benchmark-does-not-show).

## Clustered search in v1.1.0

On 17 December 2026 we compared [v1.0.1](https://github.com/ThaKladd/vector-lite/tree/v1.0.1) with [v1.1.0](https://github.com/ThaKladd/vector-lite/tree/v1.1.0). Both builds searched the same 100,000 AG News documents with SQLite’s native `COSIM` function. **Recall@10 was unchanged** in every paired comparison.

The largest saving comes on the first search that needs full 768-dimensional centroids. With FFI, the loader now joins the packed centroids once per dimension group. Without FFI, SQLite ranks the centroids directly, so PHP can skip loading and unpacking them.

### Search latency before and after

Times are in milliseconds. **Reset** clears only the in-process centroid index before each search. The database pages, SQLite connection and application stay warm. **Warm** reuses the index across searches. Negative changes mean less time per search.

| Centroid dimensions | FFI | Reset, before → after | Change | Warm, before → after | Change | Recall@10 |
| ---: | :---: | ---: | ---: | ---: | ---: | ---: |
| 64 | on | 9.38 → 8.61 | −8.1% | 7.79 → 7.66 | −1.7% | 83.5% |
| 64 | off | 10.10 → 8.44 | −16.4% | 8.70 → 8.71 | +0.1% | 83.5% |
| 256 | on | 11.00 → 10.26 | −6.8% | 9.43 → 9.42 | −0.1% | 92.7% |
| 256 | off | 13.81 → 11.89 | −13.9% | 11.96 → 11.87 | −0.8% | 92.7% |
| 768 | on | 12.63 → 8.67 | −31.3% | 7.69 → 8.00 | +4.0% | 95.2% |
| 768 | off | 15.44 → 8.16 | −47.1% | 10.10 → 7.97 | −21.1% | 95.2% |

The default 64-dimensional layout searches 19 of 343 clusters. The 256-dimensional layout searches 19 of 354, and the full layout searches 20 of 378. The index is small at 64 dimensions, so loading it accounts for less of a search. With full centroids and a warm index, latency fell 21% without FFI and rose 4.0% with FFI. The warm FFI timings overlapped between builds.

**Fewer clusters trade recall for speed.** With full centroids, FFI and a warm index, searching 8 clusters took 3.63 ms at 88.4% recall. Searching 12 took 6.07 ms at 92.7%. Both are separate tuning runs on v1.1.0. The paired measurements above keep the search settings fixed.

### Tuning on all 1,000 held-out queries

On v1.1.0 with FFI, searching **8 full clusters** instead of the reduced default took about half the time and recovered **6.32 percentage points more** of the exact top ten. This gain comes from switching the layout and cluster count. Changing the layout requires reclustering. At almost the same latency as the reduced default, searching 20 full clusters recovered 96.08%.

| Centroid dimensions | Clusters searched | p50 | p95 | Recall@10 |
| ---: | ---: | ---: | ---: | ---: |
| 64 | 19 | 7.98 ms | 10.05 ms | 84.42% |
| 256 | 19 | 9.75 ms | 12.48 ms | 93.90% |
| 768 | 8 | 4.03 ms | 4.91 ms | 90.74% |
| 768 | 12 | 5.30 ms | 6.91 ms | 93.65% |
| 768 | 20 | 7.99 ms | 9.44 ms | 96.08% |

Each setting ran once with database pages warmed and all 1,000 queries timed, including the first index load. For eight full clusters, recall rose from 88.4% on the first 100 queries to 90.74% across all 1,000. The larger sample gives a better basis for choosing the count on this corpus.

<details>
<summary>How to reproduce the comparison</summary>

The [per-run data](results/2026-12-17-vector-lite-clusters.csv) includes p50, p95, p99, recall and PHP peak memory. We used this repository at `3f2bb0d`, PHP 8.5.7, Laravel 13.45.0 and SQLite 3.46.1 on an AMD Ryzen AI 9 HX 370. In the CSV, `before` is the package source at `5595198`, identical to v1.0.1, and `after` is the source released as v1.1.0. Each worker read a copy of the same prebuilt database, warmed it with 10 queries, then timed the first 100 held-out queries with k = 10. The benchmark uses the saved exact pgvector neighbours for recall.

Run the standard warm search with each package build. The optional cluster counts and 1,000-query runs use v1.1.0.

```bash
ddev artisan bench:run --backend=vectorlite --size=100000 --ops=search --variant=cluster-ext,cluster-ext-d256,cluster-ext-full
ddev artisan bench:run --backend=vectorlite --size=100000 --ops=search --variant=cluster-ext-full --sweep=clusters:8,12
# Repeat both commands with --queries=1000 --warmup=0 for the tuning table.
```

For the FFI-off cases, set `VECTOR_LITE_FFI_ENABLED` to `false` in the selected variants in `config/benchmark.php` and leave `VECTOR_LITE_SQLITE_EXTENSION` enabled. Variant settings override `.env`. For the reset cases, add `\ThaKladd\VectorLite\Support\ClusterIndex::reset()` to `VectorLiteStore::afterOperation()` in a temporary copy. This puts the reset outside the timer, including after the last warmup. The usual `flushMemoryCache()` clears the similarity cache only.

Each paired cell is the median of four worker p50s per build. The first group ran the old, new, new and old builds in order. The second ran new, old, old and new, reversing the order of layouts, FFI settings and index states too. Run 5 in the CSV contains the separate tuning and multi-operation runs. Run 10 covers all 1,000 queries without reserving any for warmup and supplies the tuning table. Changes use unrounded medians. The [full benchmark tables](#results) use a separate run of the published package. The [previous README](https://github.com/ThaKladd/vector-lite-benchmark/blob/3f2bb0d/README.md#results) preserves the original v1.0.0 tables.

</details>

## What the results mean

### How to read the numbers

The tables below use the benchmark's standard warm workload. Each worker reads the database into memory and runs ten warmups, then measures up to 100 operations (50 for inserts). Each time includes building the query, any network round trip and reading the ten hits with their text. Recall@10 measures how many of the true ten nearest neighbours the search returned. A recall of 0.84 means 8.4 matches out of ten on average.

The [version comparison](#search-latency-before-and-after) uses four runs per build, and the [tuning table](#tuning-on-all-1000-held-out-queries) uses ten times as many queries. The [full results](#results) below use one run per configuration. For example, full centroids with FFI took 8.00 ms in the repeated warm comparison and 8.31 ms in the full suite. Both returned 95.2% of the exact top ten on those 100 queries.

### Search at 100k: approximate indexes against brute force

- **HNSW** gave the lowest latency at high recall. pgvector took 2.07 ms and Milvus 4.03 ms at 97% recall. Milvus IVF_FLAT took 6.23 ms and pgvector IVFFlat 9.23 ms at the same recall. libSQL DiskANN took 7.02 ms at 100% recall.
- **vector-lite** took 9.85 ms with 64-dimensional centroids, 10.1 ms with 256 and 8.31 ms with full vectors. Recall rose from 83.5% to 92.7% to 95.2%. Full vectors placed the query in more relevant clusters on these embeddings.
- **Exact search** compared all 100,000 rows. In vector-lite, the median was 53.2 ms with native SQLite, 102.5 ms with FFI alone and 834.3 ms in plain PHP. At 10,000 rows, native SQLite took 6.84 ms.

### The recall/latency trade-off

The number of clusters searched in vector-lite plays a similar role to `ef_search` for HNSW and `probes` for IVFFlat. On the same data, pgvector HNSW went from 86% recall at 1.5 ms (`ef_search=10`) to 99% at 3.1 ms (`ef_search=100`). With full centroids, vector-lite went from 90.74% recall with eight clusters to 96.08% with twenty across the 1,000 test queries. The [tuning table](#tuning-on-all-1000-held-out-queries) shows the cost per query.

### How it scales with corpus size

For 1,000 documents, a native SQLite scan took 0.82 ms and beat the default clustered search at 0.98 ms. At 10,000 documents clustering reduced latency from 6.84 ms to 2.38 ms. At 100,000 the same two searches took 53.2 ms and 9.85 ms. A scan checks every document. Clustering saves more work as the table grows, at the cost of missing some neighbours.

### Filtered search

Filtering by category leaves about a quarter of the documents. In vector-lite the full scan dropped from 53.2 to 18.7 ms. With full centroids the filtered search took 8.97 ms at 95.5% recall.

pgvector HNSW took 2.06 ms with a category filter and 1.86 ms for search by ID. libSQL DiskANN over-fetches tenfold and filters afterwards (8.63 ms, 99% recall).

### Similar documents (search by id)

Fetching a document's vector and searching with it took 9.43 ms with default clustering and 10.0 ms with full centroids (96.4% recall). Pinecone's hosted index took 110 ms per query from Europe and 430 ms for a search by ID.

### Lookups and inserts

At 100k rows, vector-lite with full centroids took 0.07 ms for a lookup and 0.27 ms for an insert. pgvector took 0.6–0.8 ms and 1.7–3.3 ms, and Milvus took 1.3–2.5 ms and 1.7–1.9 ms. Milvus and Pinecone can acknowledge an insert before the vector is searchable. vector-lite assigns the new row to an existing cluster immediately. Rebuilding the clusters periodically helps when many rows change.

### Loading and index builds

At 100k rows, vector-lite took 12.4 seconds to bulk insert the documents with the default layout. Building clusters then took 3.7 seconds at 64 dimensions, 5.0 seconds at 256 and 6.8 seconds with full vectors. These are separate builds on fresh copies of the corpus. The query runs reused the same prebuilt clusters as the version comparison.

For comparison, pgvector built IVFFlat in 3.2 seconds and HNSW in 26.2 seconds. Milvus took 3.6–7.2 seconds including loading into memory. libSQL built DiskANN in 10.2 minutes.

### Which one, when

- **vector-lite** keeps vectors in the same SQLite file as your other data. A scan is a good starting point for small tables. At 100k rows, use the cluster measurements above to pick a balance between recall and latency.
- **pgvector** gave the quickest high-recall searches here, with filtering and the rest of Postgres available in the same query.
- **Milvus** had the fastest full scan and came close to pgvector on HNSW searches. It runs as a separate service.
- **Turso / libSQL** reached 100% recall with DiskANN on this test set. Building the index took over ten minutes and an insert took 18.8 ms.
- **Pinecone** runs as a managed service. Network latency between your application and its region can dominate small searches.

### What this benchmark does not show

- **Concurrency.** Queries run one at a time. Throughput under concurrent load could rank these backends differently.
- **Server memory.** The worker records PHP peak memory. It does not track the database servers’ memory use.
- **Other datasets.** This is one embedding model on up to 100k news snippets. Measure recall on your own queries, especially after a lot of inserts or deletes.
- **Other deployments.** Local services ran in containers on one laptop. Pinecone ran in AWS us-east-1.

### Reproducing the v1.1.0 tables

Runs 45–50 in [results](results) used the published package with the benchmark at [57b3b2c](https://github.com/ThaKladd/vector-lite-benchmark/tree/57b3b2c). The plain PHP full scans used a 15-second limit per operation type. At 100k rows, the uncached PHP scan completed 18 measured searches. Other variants used the standard 60-second limit. The 1k corpus only had the default cluster layout.

If you copy a prebuilt SQLite database with reduced vectors, copy its matching `storage/app/random_project_*.json` files too. A different projection can silently change which clusters a query selects.

After [setting up the benchmark](#running-it), use the following commands on the loaded databases. For the load measurements, we ran `bench:load vectorlite` in a separate copy with empty databases. We loaded the full and 256-dimensional layouts for 10k and 100k before loading the default layout at all three sizes.

```bash
ddev artisan bench:run --backend=vectorlite --variant=cluster-ext,cluster-ext-d256,cluster-ext-full
ddev artisan bench:run --backend=vectorlite --variant=ext,ffi,cluster-ffi,cluster
ddev artisan bench:run --backend=vectorlite --variant=php,php-cache,php-cache-warm --time-limit=15
ddev artisan bench:readme
```

<!-- RESULTS:START -->
## Results

Measured on AMD Ryzen AI 9 HX 370 w/ Radeon 890M (24 cores, 30.9 GB), PHP 8.5.7, vector-lite v1.1.0, 768-dim embeddings. Median (p50) latency per operation, k = 10, recall@10 in brackets. Generated by `php artisan bench:readme` from [`results/`](results); the site shows p95/p99, memory and every run.

### 100,000 documents

| Backend | Variant | search | filtered | similar | lookup | insert |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| vector-lite | brute force (PHP) | 834.3 ms (1.00) | 214.0 ms (1.00) | 824.6 ms (1.00) | 0.06 ms | 0.45 ms |
| vector-lite | brute force (PHP, COSIM_CACHE, cold) | 881.4 ms (1.00) | 222.7 ms (1.00) | 884.9 ms (1.00) | 0.07 ms | 0.76 ms |
| vector-lite | brute force (PHP, COSIM_CACHE, warm process) | 904.2 ms (1.00) | 237.5 ms (1.00) | 899.6 ms (1.00) | 0.07 ms | 0.49 ms |
| vector-lite | brute force (C via FFI) | 102.5 ms (1.00) | 31.3 ms (1.00) | 95.3 ms (1.00) | 0.06 ms | 0.22 ms |
| vector-lite | brute force (C in SQLite) | 53.2 ms (1.00) | 18.7 ms (1.00) | 54.0 ms (1.00) | 0.06 ms | 0.13 ms |
| vector-lite | clustered (PHP) | 59.5 ms (0.83) | 38.6 ms (0.83) | 60.2 ms (0.85) | 0.21 ms | 1.12 ms |
| vector-lite | clustered (C via FFI) | 10.9 ms (0.83) | 9.20 ms (0.83) | 11.8 ms (0.85) | 0.07 ms | 0.30 ms |
| vector-lite | clustered (C in SQLite) | 9.85 ms (0.83) | 8.66 ms (0.83) | 9.43 ms (0.85) | 0.07 ms | 0.30 ms |
| vector-lite | clustered (C in SQLite), 256-dim clustering vectors | 10.1 ms (0.93) | 8.38 ms (0.93) | 9.69 ms (0.94) | 0.07 ms | 0.30 ms |
| vector-lite | clustered (C in SQLite), full 768-dim vectors | 8.31 ms (0.95) | 8.97 ms (0.95) | 10.0 ms (0.96) | 0.07 ms | 0.27 ms |
| pgvector | exact (sequential scan) | 159.9 ms (1.00) | 102.9 ms (1.00) | 228.9 ms (1.00) | 0.83 ms | 2.07 ms |
| pgvector | HNSW index | 2.07 ms (0.97) | 2.06 ms (0.97) | 1.86 ms (0.97) | 0.72 ms | 3.25 ms |
| pgvector | IVFFlat index | 9.23 ms (0.97) | 8.83 ms (0.97) | 8.94 ms (0.96) | 0.59 ms | 1.71 ms |
| Turso / libSQL | exact (vector_distance_cos scan) | 146.9 ms (1.00) | 42.4 ms (1.00) | 147.0 ms (1.00) | 0.99 ms | 3.90 ms |
| Turso / libSQL | DiskANN index (vector_top_k) | 7.02 ms (1.00) | 8.63 ms (0.99) | 43.7 ms (0.99) | 0.99 ms | 18.8 ms |
| Pinecone | serverless | 110.3 ms (0.99) | 110.2 ms (0.99) | 429.7 ms (0.99) | 169.1 ms | 240.0 ms |
| Milvus | FLAT (brute force) | 36.2 ms (1.00) | 32.0 ms (1.00) | 45.2 ms (1.00) | 2.50 ms | 1.89 ms |
| Milvus | HNSW index | 4.03 ms (0.97) | 4.66 ms (0.98) | 4.73 ms (0.97) | 1.46 ms | 1.77 ms |
| Milvus | IVF_FLAT index | 6.23 ms (0.97) | 4.42 ms (0.97) | 6.54 ms (0.97) | 1.33 ms | 1.68 ms |

Loading 100,000 documents:

| Backend | Bulk insert | Index build |
| --- | ---: | --- |
| vector-lite | 12.4 s (8,084 docs/s) | vector-lite clusters (64 dims) 3.7 s, vector-lite clusters (256 dims) 5.0 s, vector-lite clusters (768 (full) dims) 6.8 s |
| pgvector | 36.1 s (2,771 docs/s) | IVFFlat index 3.2 s, HNSW index 26.2 s |
| Turso / libSQL | 31.0 s (3,222 docs/s) | DiskANN index 10.2 min |
| Pinecone | 12.9 min (129 docs/s) | Pinecone freshness (until all vectors counted) 1.2 s |
| Milvus | 47.6 s (2,102 docs/s) | IVF_FLAT index + load 6.6 s, HNSW index + load 7.2 s, FLAT (brute force) + load 3.6 s |

### 10,000 documents

| Backend | Variant | search | filtered | similar | lookup | insert |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| vector-lite | brute force (PHP) | 83.7 ms (1.00) | 22.9 ms (1.00) | 84.9 ms (1.00) | 0.06 ms | 0.47 ms |
| vector-lite | brute force (PHP, COSIM_CACHE, cold) | 90.7 ms (1.00) | 24.0 ms (1.00) | 88.2 ms (1.00) | 0.06 ms | 0.47 ms |
| vector-lite | brute force (PHP, COSIM_CACHE, warm process) | 87.6 ms (1.00) | 23.5 ms (1.00) | 91.4 ms (1.00) | 0.06 ms | 0.45 ms |
| vector-lite | brute force (C via FFI) | 11.0 ms (1.00) | 3.41 ms (1.00) | 10.8 ms (1.00) | 0.06 ms | 0.14 ms |
| vector-lite | brute force (C in SQLite) | 6.84 ms (1.00) | 2.43 ms (1.00) | 6.75 ms (1.00) | 0.07 ms | 0.14 ms |
| vector-lite | clustered (PHP) | 19.4 ms (0.85) | 11.0 ms (0.83) | 20.2 ms (0.89) | 0.06 ms | 0.62 ms |
| vector-lite | clustered (C via FFI) | 3.23 ms (0.85) | 2.95 ms (0.83) | 3.52 ms (0.89) | 0.06 ms | 0.25 ms |
| vector-lite | clustered (C in SQLite) | 2.38 ms (0.85) | 2.54 ms (0.83) | 2.70 ms (0.89) | 0.07 ms | 1.09 ms |
| vector-lite | clustered (C in SQLite), 256-dim clustering vectors | 2.97 ms (0.93) | 3.41 ms (0.94) | 3.07 ms (0.95) | 0.06 ms | 0.39 ms |
| vector-lite | clustered (C in SQLite), full 768-dim vectors | 2.38 ms (0.96) | 3.28 ms (0.95) | 2.65 ms (0.95) | 0.07 ms | 0.24 ms |
| pgvector | exact (sequential scan) | 37.6 ms (1.00) | 11.3 ms (1.00) | 55.7 ms (1.00) | 0.66 ms | 1.61 ms |
| pgvector | HNSW index | 1.79 ms (0.99) | 10.3 ms (1.00) | 1.55 ms (0.99) | 0.68 ms | 3.37 ms |
| pgvector | IVFFlat index | 8.69 ms (1.00) | 11.4 ms (1.00) | 7.83 ms (1.00) | 0.60 ms | 1.74 ms |
| Turso / libSQL | exact (vector_distance_cos scan) | 16.8 ms (1.00) | 5.64 ms (1.00) | 17.0 ms (1.00) | 1.02 ms | 3.96 ms |
| Turso / libSQL | DiskANN index (vector_top_k) | 4.67 ms (1.00) | 4.63 ms (0.99) | 6.91 ms (1.00) | 1.10 ms | 13.1 ms |
| Pinecone | serverless | 110.1 ms (0.99) | 110.0 ms (0.99) | 620.1 ms (1.00) | 855.7 ms | 240.1 ms |
| Milvus | FLAT (brute force) | 7.55 ms (1.00) | 7.24 ms (1.00) | 9.44 ms (1.00) | 1.27 ms | 1.69 ms |
| Milvus | HNSW index | 2.59 ms (0.98) | 2.76 ms (0.99) | 4.09 ms (0.99) | 1.33 ms | 1.73 ms |
| Milvus | IVF_FLAT index | 7.10 ms (1.00) | 5.43 ms (1.00) | 6.83 ms (1.00) | 2.22 ms | 1.84 ms |

Loading 10,000 documents:

| Backend | Bulk insert | Index build |
| --- | ---: | --- |
| vector-lite | 0.93 s (10,697 docs/s) | vector-lite clusters (64 dims) 0.30 s, vector-lite clusters (256 dims) 0.40 s, vector-lite clusters (768 (full) dims) 0.45 s |
| pgvector | 3.1 s (3,234 docs/s) | IVFFlat index 0.49 s, HNSW index 4.1 s |
| Turso / libSQL | 4.9 s (2,031 docs/s) | DiskANN index 64.3 s |
| Pinecone | 57.1 s (175 docs/s) | Pinecone freshness (until all vectors counted) 0.87 s |
| Milvus | 5.0 s (2,011 docs/s) | IVF_FLAT index + load 3.1 s, HNSW index + load 3.1 s, FLAT (brute force) + load 3.1 s |

### 1,000 documents

| Backend | Variant | search | filtered | similar | lookup | insert |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| vector-lite | brute force (PHP) | 9.26 ms (1.00) | 2.18 ms (1.00) | 10.3 ms (1.00) | 0.07 ms | 0.47 ms |
| vector-lite | brute force (PHP, COSIM_CACHE, cold) | 9.09 ms (1.00) | 2.21 ms (1.00) | 9.62 ms (1.00) | 0.06 ms | 0.44 ms |
| vector-lite | brute force (PHP, COSIM_CACHE, warm process) | 7.45 ms (1.00) | 0.54 ms (1.00) | 7.67 ms (1.00) | 0.06 ms | 0.44 ms |
| vector-lite | brute force (C via FFI) | 1.30 ms (1.00) | 0.55 ms (1.00) | 1.32 ms (1.00) | 0.07 ms | 0.13 ms |
| vector-lite | brute force (C in SQLite) | 0.82 ms (1.00) | 0.43 ms (1.00) | 0.88 ms (1.00) | 0.06 ms | 0.26 ms |
| vector-lite | clustered (PHP) | 7.30 ms (0.91) | 2.57 ms (0.92) | 7.49 ms (0.91) | 0.06 ms | 0.59 ms |
| vector-lite | clustered (C via FFI) | 1.21 ms (0.91) | 0.65 ms (0.92) | 1.35 ms (0.91) | 0.06 ms | 0.25 ms |
| vector-lite | clustered (C in SQLite) | 0.98 ms (0.91) | 0.54 ms (0.92) | 1.04 ms (0.91) | 0.06 ms | 0.40 ms |
| pgvector | exact (sequential scan) | 4.18 ms (1.00) | 2.02 ms (1.00) | 5.87 ms (1.00) | 0.68 ms | 1.70 ms |
| pgvector | HNSW index | 1.07 ms (1.00) | 1.71 ms (1.00) | 0.84 ms (1.00) | 0.57 ms | 2.47 ms |
| pgvector | IVFFlat index | 1.37 ms (1.00) | 1.52 ms (1.00) | 1.26 ms (1.00) | 0.58 ms | 1.66 ms |
| Turso / libSQL | exact (vector_distance_cos scan) | 3.13 ms (1.00) | 1.65 ms (1.00) | 2.83 ms (1.00) | 1.13 ms | 3.87 ms |
| Turso / libSQL | DiskANN index (vector_top_k) | 4.21 ms (1.00) | 4.14 ms (1.00) | 3.99 ms (1.00) | 1.00 ms | 12.1 ms |
| Pinecone | serverless | 110.2 ms (1.00) | 110.0 ms (1.00) | 558.9 ms (1.00) | 110.1 ms | 239.9 ms |
| Milvus | FLAT (brute force) | 3.14 ms (1.00) | 2.98 ms (1.00) | 4.78 ms (1.00) | 1.40 ms | 1.81 ms |
| Milvus | HNSW index | 3.05 ms (1.00) | 2.87 ms (1.00) | 4.33 ms (1.00) | 1.53 ms | 1.71 ms |
| Milvus | IVF_FLAT index | 3.20 ms (1.00) | 3.17 ms (1.00) | 4.51 ms (1.00) | 1.30 ms | 1.86 ms |

Loading 1,000 documents:

| Backend | Bulk insert | Index build |
| --- | ---: | --- |
| vector-lite | 0.09 s (11,055 docs/s) | vector-lite clusters (64 dims) 0.04 s |
| pgvector | 0.43 s (2,308 docs/s) | IVFFlat index 0.30 s, HNSW index 0.47 s |
| Turso / libSQL | 0.75 s (1,326 docs/s) | DiskANN index 7.4 s |
| Pinecone | 12.2 s (82 docs/s) | Pinecone freshness (until all vectors counted) 0.88 s |
| Milvus | 0.50 s (1,995 docs/s) | IVF_FLAT index + load 4.1 s, HNSW index + load 3.6 s, FLAT (brute force) + load 3.6 s |
<!-- RESULTS:END -->

## The results in pictures

<details>
<summary>Archived cross-backend charts from v1.0.0</summary>

These screenshots show the original cross-backend run with vector-lite v1.0.0. They cover 100,000 documents unless labelled otherwise. Colours identify the backend.

**Fastest search per backend that finds at least 9 of the 10 true neighbours (recall ≥ 0.9):**

![Fastest search per backend at recall ≥ 0.9, 100k documents](docs/images/fastest-100k.png)

**Search latency, every variant:**

![Search latency at 100k documents](docs/images/search-100k.png)

**Recall against latency** (including parameter sweeps: `ef_search`, `probes`, clusters searched). Up and to the left is better:

![Recall against latency at 100k documents](docs/images/recall-100k.png)

**How search latency grows from 1k to 10k to 100k documents** (cell shade is latency, darker is slower, not the backend):

![Search latency per corpus size](docs/images/scaling-search.png)

**Filtered search** (top 10 within the query's category):

![Filtered search latency at 100k](docs/images/filtered-100k.png)

**Lookup by id** and **insert of one document into the live index:**

![Lookup latency at 100k](docs/images/lookup-100k.png)

![Insert latency at 100k](docs/images/insert-100k.png)

**Loading 100k documents and building the indexes:**

![Load and index build times at 100k](docs/images/load-100k.png)

</details>

## What vector-lite 1.0 improved over 0.5.1

This benchmark was first run with vector-lite 0.5.1 and rerun with 1.0 on the same machine and data. At 100k documents:

- **Building the clusters:** 6 minutes → 3.8 seconds (k-means in C), and 1,328 half-empty clusters → 343.
- **Clustered search:** 65 ms at recall 0.25 → 8.5 ms at recall 0.84 with the default settings, and 8.1 ms at 0.95 when clustering on the full vectors. `filterByClosestClusters()` works; in 0.5.1 it returned nothing.
- **Exact search:** 172 ms → 69 ms, because similarity now runs in C inside SQLite, no FFI setup needed.
- **Bulk insert:** 56 s → 9.4 s.
- **Inserts into a clustered table:** p99 44.6 ms → 1.9 ms.
- **Memory:** the similarity cache that ran out of memory at 4 GB is now bounded (79 MB peak).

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
| **vector-lite** 1.1 on SQLite | Brute force: `ext` (COSIM in C inside SQLite, 1.0's default), `ffi` (COSIM in PHP calling C through FFI), `php`, `php-cache` (COSIM_CACHE, emptied per query like a PHP-FPM request), `php-cache-warm` (cache kept, like a queue worker/Octane). Clustered (`filterByClosestClusters()`, by default the √n closest of n clusters): `cluster-ext`, `cluster-ffi`, `cluster` (PHP), and `cluster-ext-d256` / `cluster-ext-full`, clustered on 256-dim reduced or on the full 768-dim vectors instead of the default 64 (each in its own database file) | in-process, through the `VectorModel` / query builder API an app would use |
| **pgvector** 0.8 on Postgres 17 | `exact` (sequential scan), `hnsw` (m=16, ef_construction=64, ef_search=40), `ivfflat` (lists = rows/1000, probes=10) | TCP to a local container |
| **Turso / libSQL** (sqld) | `exact` (`vector_distance_cos` scan), `diskann` (`vector_top_k`, float8-compressed, 32 neighbours) | HTTP (Hrana) to a local container |
| **Pinecone** serverless | `serverless` | HTTPS to Pinecone's cloud (aws us-east-1) |
| **Milvus** 3.0 standalone | `exact` (FLAT), `hnsw` (M=16, efConstruction=64, ef=40), `ivfflat` (IVF_FLAT, nlist = rows/1000, nprobe=10): the same settings as pgvector | REST API to a local container |

Search parameters can be changed per run (`--param ef_search=100`, which Milvus reads as `ef` and `probes` as `nprobe`) or swept to draw the recall/latency trade-off (`--sweep=clusters:1,3,10,30`; vector-lite's `clusters` is a number or `sqrt`).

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
ddev artisan bench:load vectorlite --variant=cluster-ext-full   # the database a vector-lite layout variant searches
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

`ddev launch` opens it. **vector-lite versions** puts the installed vector-lite next to the version measured before it. **Results** charts the newest result of every backend and variant (or one run): latency per variant, recall against latency, load and index build times, and a size-by-size table, all filterable by size, operation and percentile, with every number also in a table. **Run** queues any of the commands above (the form shows the exact command line), **History** lists every run with its live log, and **Setup** shows what is loaded where. Runs started from the site go through the queue worker that DDEV keeps running. The site starts processes on your machine, so keep it local.

Every run is stored in `database/database.sqlite` and, when it has results, exported to [`results/`](results) as JSON with the machine it ran on.

## How each backend is used

- **vector-lite**: a `Document extends VectorModel` with `$table->vectorLite('vector', dimensions: 768)` plus the cluster table, cluster id index and `vector_lite_cluster_versions` table that 1.0's `vector-lite:cluster` creates, one SQLite file per corpus size (and per clustering layout). Bulk loading packs each vector with the model's own mutator and inserts in batches; clusters are then built with `rebuildClusters()` (k-means, what `vector-lite:recluster` runs). Searches use `bestByVector()`, `where('label', ...)`, `getBestVectorMatches()` and `filterByClosestClusters()`. Each variant runs in its own PHP process with its own settings.
- **pgvector**: `COPY` for the bulk load, one table per index type so inserts pay only their own index, `<=>` cosine distance, `hnsw.iterative_scan` / `ivfflat.iterative_scan` so filtered searches still return k rows.
- **libSQL**: `F32_BLOB(768)` columns, inserts batched in one transaction per HTTP request, `libsql_vector_idx` with `compress_neighbors=float8, max_neighbors=32` (the uncompressed default cost 45-65 ms per row already at 1,000 rows), `vector_top_k` for the indexed search and over-fetching ×10 when filtering, since the index cannot filter.
- **Pinecone**: one serverless index (cosine, 768) with a namespace per size, text and category as metadata, upserts of 100, metadata filter for `filtered`, query-by-id for `similar`. The benchmark only ever touches an index it created itself (tagged `created_by=vector-lite-benchmark`).
- **Milvus**: one collection per index type (`docs_{size}_exact|hnsw|ivfflat`, COSINE), id/label/title/body/embedding fields, inserts of 500, flush + index + load timed together as the index build, `label == n` filter expressions, and `similar` as two requests (get the stored vector, then search), since there is no search by id. Default (Bounded) consistency for searches.

Caveats: everything except Pinecone runs on one machine (WSL2 / Docker Desktop here), so the numbers compare the approaches rather than predict production; vector-lite has no network hop while the others do, and Pinecone's numbers are mostly the internet round trip. Recall is measured against a pgvector full scan of the same float32 vectors.

## Findings along the way

- The new 100k run recovered 83.5% of the exact top ten with 64-dimensional centroids, 92.7% with 256 and 95.2% with full vectors. In the 100-query tuning run, 12 full clusters matched the 256-dimensional layout’s 92.7% recall in 6.07 ms. See [the comparison](#clustered-search-in-v110) for the effect of index reuse.
- Cold caches: at 100k, pgvector HNSW measured 85 ms per search and DiskANN 162 ms when the index was still on disk, against 1.9 ms and 6.3 ms once it was in memory. Every store now reads its table and index once (`pg_prewarm` for Postgres) before measuring, then runs 10 unmeasured warm-up operations.
- pgvector at 10k: the planner ignored both vector indexes and scanned the table (37 ms instead of 2.3 ms). 768-dim vectors are stored out of line (TOAST), so the heap looks small and a sequential scan looks cheap; at 100k the estimate flips and the index is used. The `hnsw`/`ivfflat` variants run with `SET enable_seqscan = off`; an application on a small-to-medium table should check `EXPLAIN` for the same thing.
- libSQL's DiskANN index with default settings stores full float32 neighbour vectors in every node: ~45-65 ms per indexed row even at 1,000 rows, and gigabytes of replication log. Compressed neighbours make it 5-10× faster.

## License

MIT. AG News is distributed by its authors for research and non-commercial use and is downloaded, not redistributed, by this repository.
