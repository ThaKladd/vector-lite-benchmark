<?php

use App\Benchmark\Stores\LibsqlStore;
use App\Benchmark\Stores\MilvusStore;
use App\Benchmark\Stores\PgvectorStore;
use App\Benchmark\Stores\PineconeStore;
use App\Benchmark\Stores\VectorLiteStore;

/*
|--------------------------------------------------------------------------
| vector-lite benchmark
|--------------------------------------------------------------------------
|
| The corpus is AG News (news titles + descriptions in four categories).
| The first `corpus` rows of the train split are the searchable documents,
| the rows after them are a pool of new documents for the insert benchmark,
| and the test split provides the search queries. Everything is embedded
| once by `bench:embed` and then loaded into each backend by `bench:load`.
|
*/

return [

    'dataset' => [
        'name' => 'AG News',
        'train_url' => env('BENCH_TRAIN_URL', 'https://huggingface.co/datasets/sh0416/ag_news/resolve/main/train.jsonl'),
        'test_url' => env('BENCH_TEST_URL', 'https://huggingface.co/datasets/sh0416/ag_news/resolve/main/test.jsonl'),
        'corpus' => 100_000,
        'insert_pool' => 20_000,
        'queries' => 1_000,
        'labels' => [1 => 'World', 2 => 'Sports', 3 => 'Business', 4 => 'Sci/Tech'],
    ],

    // Corpus sizes every backend is loaded at. Size N is documents 1..N.
    'sizes' => [1_000, 10_000, 100_000],

    'dimensions' => (int) env('VECTOR_LITE_DEFAULT_DIMENSIONS', 768),

    // Ground truth keeps this many exact neighbours per query; recall@k
    // can be measured for any k up to it.
    'truth_depth' => 100,

    // How many distinct documents the lookup/similar benchmarks draw from.
    'probe_documents' => 1_000,

    'defaults' => [
        'k' => 10,
        'queries' => 100,
        'warmup' => 10,
        'inserts' => 50,
        'time_limit' => 60, // seconds per operation per variant, at least `min_samples` are always taken
        'min_samples' => 5,
        'operations' => ['search', 'filtered', 'similar', 'lookup', 'insert'],
    ],

    'operations' => [
        'search' => 'Top-k nearest neighbours of a query embedding (from the held-out test split)',
        'filtered' => 'Top-k within one category (the query\'s own label), i.e. vector search + metadata filter',
        'similar' => 'Top-k documents similar to an existing document, by id (excluding itself)',
        'lookup' => 'Fetch one document (text + embedding) by id',
        'insert' => 'Insert one new, already-embedded document into the live index (removed again afterwards)',
    ],

    /*
    | Backends and their variants. `params` are the defaults, any of them can
    | be overridden from the command line with --param name=value.
    */
    'backends' => [

        'vectorlite' => [
            'label' => 'vector-lite',
            'description' => 'SQLite + vector-lite (thakladd/vector-lite), in-process: cosine similarity as an SQLite function, in C inside SQLite (1.0 default), in PHP calling C through FFI, or in plain PHP.',
            'store' => VectorLiteStore::class,
            // Every variant names all three switches, so .env never decides.
            // VECTOR_LITE_SQLITE_EXTENSION: COSIM as a C function inside SQLite (new in 1.0).
            // VECTOR_LITE_FFI_ENABLED: COSIM in PHP, calling C through FFI.
            // Neither: COSIM in plain PHP (with COSIM_CACHE when USE_CACHED_COSIM).
            'variants' => [
                'php' => [
                    'label' => 'brute force (PHP)',
                    'env' => ['VECTOR_LITE_SQLITE_EXTENSION' => false, 'VECTOR_LITE_USE_CACHED_COSIM' => false, 'VECTOR_LITE_FFI_ENABLED' => false],
                    'params' => ['clusters' => 0],
                ],
                // COSIM_CACHE keeps unpacked vectors and dot products in static
                // arrays. "flush_cache=1" empties them after every operation,
                // like a fresh PHP-FPM request; the warm variant keeps them,
                // like a long-running worker (queue, Octane) would.
                'php-cache' => [
                    'label' => 'brute force (PHP, COSIM_CACHE, cold)',
                    'env' => ['VECTOR_LITE_SQLITE_EXTENSION' => false, 'VECTOR_LITE_USE_CACHED_COSIM' => true, 'VECTOR_LITE_FFI_ENABLED' => false],
                    'params' => ['clusters' => 0, 'flush_cache' => 1],
                ],
                'php-cache-warm' => [
                    'label' => 'brute force (PHP, COSIM_CACHE, warm process)',
                    'env' => ['VECTOR_LITE_SQLITE_EXTENSION' => false, 'VECTOR_LITE_USE_CACHED_COSIM' => true, 'VECTOR_LITE_FFI_ENABLED' => false],
                    'params' => ['clusters' => 0, 'flush_cache' => 0],
                ],
                'ffi' => [
                    'label' => 'brute force (C via FFI)',
                    'env' => ['VECTOR_LITE_SQLITE_EXTENSION' => false, 'VECTOR_LITE_USE_CACHED_COSIM' => false, 'VECTOR_LITE_FFI_ENABLED' => true],
                    'params' => ['clusters' => 0],
                ],
                'ext' => [
                    'label' => 'brute force (C in SQLite)',
                    'env' => ['VECTOR_LITE_SQLITE_EXTENSION' => true, 'VECTOR_LITE_USE_CACHED_COSIM' => true, 'VECTOR_LITE_FFI_ENABLED' => true],
                    'params' => ['clusters' => 0],
                ],
                // "clusters": how many of the closest clusters to search; "sqrt"
                // is filterByClosestClusters() without a number (1.0's default:
                // the square root of the number of clusters).
                'cluster' => [
                    'label' => 'clustered (PHP)',
                    'env' => ['VECTOR_LITE_SQLITE_EXTENSION' => false, 'VECTOR_LITE_USE_CACHED_COSIM' => true, 'VECTOR_LITE_FFI_ENABLED' => false],
                    'params' => ['clusters' => 'sqrt', 'flush_cache' => 1],
                ],
                'cluster-ffi' => [
                    'label' => 'clustered (C via FFI)',
                    'env' => ['VECTOR_LITE_SQLITE_EXTENSION' => false, 'VECTOR_LITE_USE_CACHED_COSIM' => false, 'VECTOR_LITE_FFI_ENABLED' => true],
                    'params' => ['clusters' => 'sqrt'],
                ],
                'cluster-ext' => [
                    'label' => 'clustered (C in SQLite)',
                    'env' => ['VECTOR_LITE_SQLITE_EXTENSION' => true, 'VECTOR_LITE_USE_CACHED_COSIM' => true, 'VECTOR_LITE_FFI_ENABLED' => true],
                    'params' => ['clusters' => 'sqrt'],
                ],
                // The same, on a database clustered another way (see "layouts").
                'cluster-ext-d256' => [
                    'label' => 'clustered (C in SQLite), 256-dim clustering vectors',
                    'layout' => 'd256',
                    'env' => ['VECTOR_LITE_SQLITE_EXTENSION' => true, 'VECTOR_LITE_USE_CACHED_COSIM' => true, 'VECTOR_LITE_FFI_ENABLED' => true],
                    'params' => ['clusters' => 'sqrt'],
                ],
                'cluster-ext-full' => [
                    'label' => 'clustered (C in SQLite), full 768-dim vectors',
                    'layout' => 'full',
                    'env' => ['VECTOR_LITE_SQLITE_EXTENSION' => true, 'VECTOR_LITE_USE_CACHED_COSIM' => true, 'VECTOR_LITE_FFI_ENABLED' => true],
                    'params' => ['clusters' => 'sqrt'],
                ],
            ],
            // Clustering settings are fixed when a table is clustered, so each
            // layout is its own database file (database/vectorlite/{size}-{layout}.sqlite),
            // loaded with `bench:load vectorlite --variant=<a variant using it>`.
            // Without a layout: vector-lite's defaults (64-dim RPM-reduced vectors).
            'layouts' => [
                'd256' => ['VECTOR_LITE_CLUSTERING_DIMENSIONS' => 256],
                'full' => ['VECTOR_LITE_USE_CLUSTERING_DIMENSIONS' => false],
            ],
        ],

        'pgvector' => [
            'label' => 'pgvector',
            'description' => 'PostgreSQL 17 + pgvector, over TCP to the ddev pgvector container.',
            'store' => PgvectorStore::class,
            'variants' => [
                'exact' => [
                    'label' => 'exact (sequential scan)',
                    'params' => [],
                ],
                'hnsw' => [
                    'label' => 'HNSW index',
                    'params' => ['ef_search' => 40],
                ],
                'ivfflat' => [
                    'label' => 'IVFFlat index',
                    'params' => ['probes' => 10],
                ],
            ],
            // Build parameters, used by bench:load.
            // ivfflat_lists auto = rows / 1000 (at least 10), pgvector's own advice.
            'build' => ['hnsw_m' => 16, 'hnsw_ef_construction' => 64, 'ivfflat_lists' => 'auto'],
        ],

        'libsql' => [
            'label' => 'Turso / libSQL',
            'description' => 'libSQL server (sqld, Turso\'s SQLite fork) with native F32_BLOB vectors, over HTTP (Hrana) to the ddev libsql container.',
            'store' => LibsqlStore::class,
            'variants' => [
                'exact' => [
                    'label' => 'exact (vector_distance_cos scan)',
                    'params' => [],
                ],
                'diskann' => [
                    'label' => 'DiskANN index (vector_top_k)',
                    'params' => ['overfetch' => 10],
                ],
            ],
            // The uncompressed default (full float32 neighbour vectors in every
            // node) took ~45-65 ms per row already at 1,000 rows; float8 with 32
            // neighbours is what makes a 100k index build feasible. Override with
            // bench:load libsql --param index_options="metric=cosine,max_neighbors=64".
            'build' => ['index_options' => 'metric=cosine,compress_neighbors=float8,max_neighbors=32'],
        ],

        'pinecone' => [
            'label' => 'Pinecone',
            'description' => 'Pinecone serverless index over HTTPS (needs PINECONE_API_KEY). One namespace per corpus size.',
            'store' => PineconeStore::class,
            'variants' => [
                'serverless' => [
                    'label' => 'serverless',
                    'params' => [],
                ],
            ],
        ],

        'milvus' => [
            'label' => 'Milvus',
            'description' => 'Milvus standalone (ddev milvus container) over its REST API. One collection per index type, with the same HNSW and IVF settings as pgvector.',
            'store' => MilvusStore::class,
            'variants' => [
                'exact' => [
                    'label' => 'FLAT (brute force)',
                    'params' => [],
                ],
                'hnsw' => [
                    'label' => 'HNSW index',
                    'params' => ['ef_search' => 40],
                ],
                'ivfflat' => [
                    'label' => 'IVF_FLAT index',
                    'params' => ['probes' => 10],
                ],
            ],
            'build' => [
                'hnsw_m' => 16,
                'hnsw_ef_construction' => 64,
                'ivfflat_lists' => 'auto', // rows / 1000, at least 10 (as pgvector)
            ],
        ],
    ],

    'libsql' => [
        'url' => env('LIBSQL_URL', 'http://libsql:8080'),
        'auth_token' => env('LIBSQL_AUTH_TOKEN'),
    ],

    'pinecone' => [
        'api_key' => env('PINECONE_API_KEY'),
        'index' => env('PINECONE_INDEX', 'vector-lite-benchmark'),
        'cloud' => env('PINECONE_CLOUD', 'aws'),
        'region' => env('PINECONE_REGION', 'us-east-1'),
        'api_version' => env('PINECONE_API_VERSION', '2025-04'),
    ],

    'milvus' => [
        'url' => env('MILVUS_URL', 'http://milvus:19530'),
        'token' => env('MILVUS_TOKEN'),
        'version' => 'v3.0.7', // the image in .ddev/docker-compose.milvus.yaml
    ],

    // Where finished runs are exported as JSON (committed to the repository).
    'results_path' => base_path('results'),
];
