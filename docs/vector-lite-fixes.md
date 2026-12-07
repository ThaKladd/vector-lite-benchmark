# vector-lite: what the benchmark found to fix

Notes from benchmarking `thakladd/vector-lite` **v0.5.1** (file and line references are to that version, as installed in `vendor/thakladd/vector-lite`). Ordered by how much they matter. Each entry says what happens, where, a suggested fix, and how the benchmark shows it.

The "before" numbers are the runs listed at the bottom; after the fixes, rerun the vector-lite part and compare (see *Rerunning after the fixes*).

## Status in v1.0.0 (2026-12-07): all fixed

vector-lite 1.0 addresses every item below. The benchmark now uses the real API everywhere (the workarounds for #1 and #2 are gone) and was rerun on the same machine and data. 100k documents unless noted; p50 latency:

| # | Item | v0.5.1 | v1.0.0 |
| --- | --- | --- | --- |
| 1 | `filterByClosestClusters()` | returns no rows | works; the benchmark's clustered variants use it |
| 2 | cluster search with a model excludes the wrong cluster | workaround needed | fixed (`similar` uses `filterByClosestClusters()->bestByVector($document)`) |
| 3 | `findBestVectorMatch()` on SQLite | result thrown away | fixed (not measured separately) |
| 4 | `CACHE_DRIVER` writes the cache per row | yes | own `VECTOR_LITE_CACHE_DRIVER`, written once per request |
| 5 | cluster id index on SQLite | missing (65 ms, 18.6 ms with it) | in the migrations; clustered search 8.5 ms |
| 6 | cluster vectors are seeds, not centroids | recall 0.25 (3 clusters), 0.73 (100) | k-means centroids: 0.53 (3), 0.97 (100); default √n clusters: 0.84 in 8.5 ms |
| 7 | rebuilding clusters | 6.0 min, 1,328 clusters | 3.8 s, 343 clusters |
| 8 | insert spikes with clusters | p99 44.6 ms | p99 1.9 ms (C in SQLite), 0.44 ms (FFI) |
| 9 | PHP 8× slower than FFI, FFI off by default | FFI 172 ms, PHP 1.38 s | FFI on by default (115 ms), and C inside SQLite without FFI (69 ms); PHP 878 ms |
| 10 | `COSIM_CACHE` unbounded | out of memory at 4 GB | bounded: 79 MB peak, warm search 934 ms |
| 11 | SQL functions on the default connection only, config snapshot | yes | registered on every SQLite connection; config read when used |

What 1.0 leaves open, from these runs: the default 64-dim reduced clustering vectors route searches less well than the full vectors on these 768-dim embeddings. At 100k and the default √n clusters, recall is 0.84 with 64 dims, 0.93 with 256 and 0.95 with the full vectors, at the same 8-10 ms (`cluster-ext`, `cluster-ext-d256`, `cluster-ext-full`). Clustering on the full vectors was also as fast to build (5.7 s) and to load (6.9 s, no reduction), so it may be the better default once the math runs in C.

Runs: #38 (load), #39 (every variant), #40 (clusters sweep), #41/#42 (loads of the 256-dim and full-vector layouts), #43/#44 (their runs and sweep). The site's **vector-lite versions** page compares them with the baseline.

---

## Bugs

### 1. `filterByClosestClusters()` filters on a column that does not exist, and returns nothing

- **Where:** `src/QueryBuilders/VectorLiteQueryBuilder.php:249`, in `searchClusters()`:
  ```php
  $clusterModel = $resolvedModel->getClusterModel();
  $this->whereIn($clusterModel->getClusterForeignKey(), $ids);
  ```
  `getClusterForeignKey()` is asked of the *cluster* model, so for `Document` it returns `document_cluster_cluster_id` instead of `document_cluster_id`.
- **Effect:** SQLite treats an unknown double-quoted identifier as a string literal, so the query does not fail: it compares the string `'document_cluster_cluster_id'` with the ids and silently returns **zero rows**. Every clustered search through the documented API is empty.
- **Fix:** `$this->whereIn($resolvedModel->getClusterForeignKey(), $ids);` (and a test that a clustered `bestByVector()` returns rows).
- **Benchmark:** `VectorLiteStore::query()` works around it with `getBestClustersByVector()` + `whereIn('document_cluster_id', ...)`. After the fix, switch the store back to `filterByClosestClusters($clusters)` so it measures the real API.

### 2. Searching clusters with a model excludes the cluster whose id equals the model's id

- **Where:** `getBestClustersByVector($vector, $amount, $excludeInputModel = true)` (`VectorLiteQueryBuilder.php:262`) and `searchClusters()` (line 243, via `searchBestByVector($vector, $limit)` with the default `$excludeInputModel = true`). With a `VectorModel` as `$vector`, `resolveVector()` (line 60) calls `withoutModels($vector)` **on the cluster query**.
- **Effect:** `similar` for document #42 drops cluster #42 from the candidates, whatever it contains, which can be exactly the cluster the document is in. Results quietly get worse for some documents.
- **Fix:** cluster lookups should never exclude the input model: pass `false` from `searchClusters()` and default `getBestClustersByVector()`'s `$excludeInputModel` to `false` (or remove it).
- **Benchmark:** the store passes `VectorLite::vectorToArray($document)` instead of the model to avoid it.

### 3. `findBestVectorMatch()` throws away the SQLite result

- **Where:** `src/Traits/HasVector.php:344`:
  ```php
  if ($config->isSqlLite) {
      ...
      $query->bestByVector($this, 1)->first();   // no return
  }
  ```
- **Effect:** the SQL query runs, its result is discarded, and the method falls through to the non-SQLite path: it loads every member of the model's own cluster into PHP and searches there. Twice the work, and a different (cluster-only) answer than the SQLite path intends.
- **Fix:** `return $query->bestByVector($this, 1)->first();`

### 4. With `CACHE_DRIVER` set, every cached similarity writes the whole cache to the Laravel cache

- **Where:** `src/VectorLite.php:701` and `:735`, inside `cosineSimilarityBinaryCache()` / the model variant:
  ```php
  if (isset(self::$driver) && self::$driver) {
      Cache::store(self::$driver)->put('vector-lite-cache', self::$dot, self::$cacheTime);
  }
  ```
  `cache_driver` defaults to `env('CACHE_DRIVER', false)` (`config/vector-lite.php:150`).
- **Effect:** called **once per row** from SQL. With `use_cached_cosim` on and `CACHE_DRIVER` set (normal in Laravel ≤ 10 apps, e.g. `CACHE_DRIVER=file` or `redis`), a search over 100k rows serializes and writes the ever-growing `$dot` array 100,000 times. Quadratic, and it will look like a hang. Not measured here, because Laravel 11+ uses `CACHE_STORE`, so this app has no `CACHE_DRIVER`.
- **Fix:** write the cache once at the end of a query or request (e.g. `app()->terminating()`), or drop the cross-request store; and read the key from its own env var (`VECTOR_LITE_CACHE_DRIVER`), not the app's generic `CACHE_DRIVER`.

---

## Performance

### 5. The cluster foreign key has no index on SQLite: clustered search scans the whole table

- **Where:** the migration `vector-lite:cluster` generates (`src/Commands/VectorLiteClusterCommand.php:70`):
  ```php
  $table->foreignId('{{foreignColumn}}_id')->nullable()->constrained();
  ```
  MySQL indexes a foreign key by itself; **SQLite and Postgres do not**.
- **Effect:** `WHERE document_cluster_id IN (...)` is a full table scan (`EXPLAIN QUERY PLAN` → `SCAN documents`). The column is added after the 3 KB vector blob, so reading it means walking each row's overflow pages: at 100k, the 620 documents of 3 clusters took **133 ms** to search, against 2.8 ms to pick the clusters. That is about the cost of a brute-force FFI scan of all 100k (173 ms), so clustering buys almost nothing.
- **Fix:** `$table->foreignId(...)->nullable()->index()->constrained();` in the stub (and a note in the upgrade guide: existing apps should add the index).
- **Benchmark:** variant `cluster-ffi-idx` is `cluster-ffi` plus exactly that index (runs #26, #27), compared with `cluster-ffi` (runs #21, #22). At 100k, searching 3 clusters drops from **65 ms to 18.6 ms** (1 cluster: 62 → 15 ms). Two things to look at while fixing it:
  - at 100 clusters the indexed query is *slower* (124 ms vs 81 ms): it then reads ~7,500 rows scattered through the file by index, and a table scan wins. Another reason to keep the number of clusters searched small and the clusters good (#6);
  - inserts got slower with the index (p50 2.9 ms → 20 ms at 100k), more than one extra index should cost. Probably a cluster-maintenance query that now picks the index; worth an `EXPLAIN QUERY PLAN` on the queries `processCreated()`/`handleFullCluster()` run.

### 6. Cluster vectors are never centroids, so clustered search has low recall

- **Seen:**
  - with `clusters_size = 500`, 100k documents became **1,328 clusters (75 documents on average)**; 10k became 160 (62 on average);
  - recall@10 at 100k when searching 1 / 3 / 10 / 30 / 100 clusters: **0.15 / 0.25 / 0.37 / 0.52 / 0.73**. Even 100 clusters (~7,500 documents, 7.5% of the corpus) misses a quarter of the true neighbours;
  - for comparison, pgvector IVFFlat with 100 lists: 3 probes 0.88, 10 probes 0.97, 30 probes 0.997.
- **Why:**
  - `createNewCluster()` (`src/VectorLite.php:283`) copies the vector of the document that starts the cluster, and nothing ever updates it. A cluster is represented by one arbitrary member, not the centre of its members, so a query is routed by similarity to that one document;
  - routing also uses the 64-dimension RPM-reduced vectors, which lose more;
  - `handleFullCluster()` splits by moving only the single least-similar member into a new cluster (seeded with that outlier), so clusters are cut long before they are full and never rebalance.
- **Suggestions:**
  - keep a centroid: the normalized mean of the members, updated incrementally on insert, update and delete (`count` is already kept), or recomputed on split;
  - route queries with the full vector against centroids (1,328 × 768 dot products is ~1 ms with FFI), or at least recompute the small vector from the centroid;
  - in `rebuildClusters()`, run a few k-means iterations (k ≈ √N, or N / `clusters_size`) instead of assigning row by row;
  - choose the number of clusters to search from the corpus, not a fixed default (IVFFlat's rule of thumb: probes ≈ √lists).
- **Benchmark:** the sweeps `clusters:1,3,10,30,100` (runs #22 without the index, #27 with it) give the recall/latency curve.

### 7. Rebuilding clusters is slow and grows faster than linearly

- **Seen:** `rebuildClusters()` took **11.4 s for 10k** and **360 s for 100k**. For comparison, pgvector's HNSW took 26 s and IVFFlat 3 s for 100k.
- **Why:** one `processCreated()` per row (a COSIM pass over all clusters, plus updates), and every overflowing cluster re-checks all its members against all clusters.
- **Suggestions:** bulk assignment in memory (load the small vectors once, assign in PHP/FFI, write the FKs and counts in batched updates); a centroid-based rebuild.

### 8. Single inserts into a clustered table have spikes

- **Seen at 100k:** insert p50 0.67 ms without clusters, **4.65 ms** with them (cluster-ffi 2.88 ms), and p99 **44.6 ms** for `cluster`: a split re-checks every member of the cluster.
- **Suggestion:** fine for most apps, but worth deferring `handleFullCluster()` work (queue, or batch at the end of a transaction).

### 9. Brute force in PHP is about 8× slower than FFI; FFI is off unless you know to enable it

- **Seen at 100k:** search p50 **1,371 ms** in PHP vs **173 ms** with FFI (and pgvector's exact scan 163 ms). At 10k: 141 ms vs ~18 ms.
- **Suggestions:**
  - when `VectorLiteFfi::isAvailable()`, use it by default and say so in `vector-lite:status` or the install output;
  - document `ffi.enable`: its default, `preload`, allows FFI on the CLI but **not in PHP-FPM web requests** unless the code is preloaded, so a web search silently runs the PHP path;
  - ship the prebuilt `.so` for more platforms (macOS arm64 at least).

### 10. `COSIM_CACHE` grows without limit, and only helps a warm long-running process

- **Seen at 100k:**
  - `php-cache` (cache emptied between queries, like PHP-FPM) is no faster than plain `php` (1,421 vs 1,371 ms) and peaks at **2 GB**;
  - `php-cache-warm` (kept, like a queue worker or Octane) is 1,044 ms and peaks at **3.9 GB**.
- **Why:** `$cache` keeps every unpacked target vector (768 PHP floats ≈ 24 KB per row in PHP arrays) and `$dot` keeps every pair.
- **Suggestions:**
  - cap it (LRU or a max entry count);
  - store unpacked vectors as packed strings and unpack on demand;
  - with FFI available nothing needs unpacking (the code already skips `$cache` then), so only `$dot` needs a cap;
  - document that the cache is for repeated queries in long-running processes.
- **It also crashes:** in run #21 (10 warm-up queries instead of 3), `php-cache-warm` at 100k hit PHP's **4 GB memory limit** (`Allowed memory size ... exhausted` in `VectorLite.php:698`) after 58 searches and 100 filtered searches. A queue worker or Octane process using `COSIM_CACHE` on a 100k table will die after about 150 distinct queries.

---

## Design

### 11. The SQL functions are registered on the default connection only, and the config is a process-wide snapshot

- **Where:** `VectorLiteServiceProvider::boot()` registers `COSIM`/`COSIM_CACHE` on `DB::connection()` (the default) at boot; `VectorLiteConfig` / `VectorLite::init()` read config once into statics.
- **Effect:** a `VectorModel` on a non-default SQLite connection gets `no such function: COSIM`, and config changed at runtime (tests, multi-tenant apps, a benchmark switching FFI/cache settings) is ignored. The benchmark has to run every vector-lite variant in its own process with `DB_CONNECTION` pointed at the vector-lite database.
- **Suggestions:**
  - register the functions on every SQLite connection when it connects (listen for `Illuminate\Database\Events\ConnectionEstablished`, or wrap the `sqlite` connector), and use the model's own connection;
  - have `VectorLiteConfig` read live config, or give it a public `refresh()`.

---

## Rerunning after the fixes

1. Point the benchmark at the fixed package, either a released version (`ddev composer update thakladd/vector-lite`) or the local checkout via a Composer path repository:
   ```json
   "repositories": [{ "type": "path", "url": "../vector-lite", "options": { "symlink": false } }]
   ```
   (The DDEV container must be able to see `../vector-lite`: add it as a mount or copy it in.)
2. If the fix touches the schema (#5) or clustering (#6, #7), reload: `ddev artisan bench:load vectorlite --fresh`. The new load and index times are recorded too.
3. In `app/Benchmark/Stores/VectorLiteStore.php`, remove the workarounds for #1 and #2 so the real API is measured.
4. Run the same vector-lite runs again:
   ```bash
   ddev artisan bench:run --backend=vectorlite --label="vector-lite after fixes"
   ddev artisan bench:run --backend=vectorlite --variant=cluster-ffi --size=10000,100000 --ops=search,filtered --sweep=clusters:1,3,10,30,100 --label="after fixes: clusters searched"
   ```
5. Compare with the baseline runs below (the site's Results page takes `?run=ID`; the JSON files in `results/` have every number).

### Baseline (v0.5.1)

| Run | What |
| --- | --- |
| #17 | load 100k (bulk insert 56 s, clustering 360 s, 1,328 clusters) |
| #13 | load 10k (bulk insert 9.5 s, clustering 11.4 s, 160 clusters) |
| #21 | every vector-lite variant, all sizes, all operations (warm caches) |
| #22 | `cluster-ffi`, `clusters` sweep 1/3/10/30/100 at 10k and 100k |
| #26 | `cluster-ffi-idx` (same, with the index from #5), all sizes |
| #27 | `cluster-ffi-idx`, `clusters` sweep |
