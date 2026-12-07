<?php

namespace Tests\Feature;

use App\Benchmark\CommandLine;
use App\Benchmark\Probes;
use App\Benchmark\Registry;
use App\Benchmark\ResultsView;
use App\Jobs\RunBenchCommand;
use App\Models\BenchmarkResult;
use App\Models\BenchmarkRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class BenchmarkTest extends TestCase
{
    use RefreshDatabase;

    public function test_registry_expands_lists_and_parses_params(): void
    {
        $this->assertSame(Registry::backends(), Registry::expand(null, Registry::backends()));
        $this->assertSame(['pgvector', 'libsql'], Registry::expand(['pgvector,libsql'], Registry::backends()));
        $this->assertSame(['ef_search' => 100, 'iterative_scan' => 'off'], Registry::parseParams(['ef_search=100', 'iterative_scan = off']));
    }

    public function test_vector_lite_workers_get_their_own_database_and_variant_env(): void
    {
        $env = Registry::environment('vectorlite', 'ffi', 10000);

        $this->assertSame('vectorlite', $env['DB_CONNECTION']);
        $this->assertStringEndsWith('vectorlite/10000.sqlite', $env['VECTORLITE_DATABASE']);
        $this->assertSame('true', $env['VECTOR_LITE_FFI_ENABLED']);
        $this->assertSame('false', $env['VECTOR_LITE_SQLITE_EXTENSION']);
        $this->assertSame([], Registry::environment('pgvector', 'hnsw', 10000));

        // A layout variant searches its own database, clustered with its own settings.
        $full = Registry::environment('vectorlite', 'cluster-ext-full', 10000);
        $this->assertStringEndsWith('vectorlite/10000-full.sqlite', $full['VECTORLITE_DATABASE']);
        $this->assertSame('false', $full['VECTOR_LITE_USE_CLUSTERING_DIMENSIONS']);
    }

    public function test_vector_lite_versions_are_compared_and_kept_apart(): void
    {
        $this->get('/compare')->assertOk()->assertSee('Nothing to compare yet');

        $installed = ResultsView::installedVectorLite();
        foreach (['v0.5.1' => 140.0, $installed => 9.0] as $version => $p50) {
            $run = BenchmarkRun::query()->create(['command' => 'bench:run', 'status' => 'done', 'environment' => ['vector_lite' => $version]]);
            BenchmarkResult::query()->create([
                'benchmark_run_id' => $run->id, 'backend' => 'vectorlite', 'variant' => 'ffi', 'size' => 10000,
                'operation' => 'search', 'k' => 10, 'samples' => 10, 'p50_ms' => $p50, 'mean_ms' => $p50, 'recall' => 1.0,
                'params' => ['clusters' => 0],
            ]);
        }

        $comparison = ResultsView::versionComparison();
        $this->assertSame('v0.5.1', $comparison['before']);
        $this->assertCount(1, $comparison['rows']);
        $this->assertSame(140.0, $comparison['rows'][0]['before']['p50']);
        $this->assertSame(9.0, $comparison['rows'][0]['after']['p50']);

        // Results shows the installed version only.
        $this->assertSame([9.0], ResultsView::latest()->pluck('p50_ms')->all());
        $this->get('/compare')->assertOk()->assertSee('compare-data', false);
    }

    public function test_probe_documents_are_spread_over_the_corpus_and_stay_in_range(): void
    {
        $ids = Probes::documentIds(1000);

        $this->assertCount(1000, $ids);
        $this->assertSame(1, min($ids));
        $this->assertSame(1000, max($ids));
    }

    public function test_stored_arguments_become_an_artisan_command_line(): void
    {
        $this->assertSame(
            ['bench:load', 'pgvector', 'libsql', '--size=10000', '--fresh'],
            CommandLine::argv('bench:load', ['backend' => ['pgvector', 'libsql'], 'size' => ['10000'], 'fresh' => true, 'batch' => null])
        );
        $this->assertSame(
            ['bench:run', '--backend=vectorlite', '--param=clusters=10'],
            CommandLine::argv('bench:run', ['backend' => ['vectorlite'], 'param' => ['clusters=10'], 'unknown' => 'x'])
        );
    }

    public function test_pages_render_without_and_with_results(): void
    {
        $this->get('/')->assertOk()->assertSee('No results yet');
        $this->get('/runs/new')->assertOk()->assertSee('Queue benchmark');

        $run = BenchmarkRun::query()->create(['command' => 'bench:run', 'arguments' => ['size' => ['1000']], 'status' => 'done']);
        BenchmarkResult::query()->create([
            'benchmark_run_id' => $run->id, 'backend' => 'pgvector', 'variant' => 'hnsw', 'size' => 1000,
            'operation' => 'search', 'k' => 10, 'samples' => 10, 'p50_ms' => 1.2, 'mean_ms' => 1.3, 'recall' => 0.99,
            'params' => ['ef_search' => 40],
        ]);

        $this->get('/')->assertOk()->assertSee('bench-data', false);
        $this->get('/runs')->assertOk()->assertSee('bench:run --size=1000');
        $this->get("/runs/{$run->id}")->assertOk()->assertSee('HNSW index');
        $this->getJson("/runs/{$run->id}/poll")->assertOk()->assertJson(['status' => 'done', 'results' => 1]);
    }

    public function test_queueing_a_run_from_the_site(): void
    {
        Queue::fake();

        $this->post('/runs', [
            'command' => 'bench:run',
            'backend' => ['pgvector'],
            'variant' => ['pgvector:hnsw', 'vectorlite:ffi'],
            'size' => ['1000'],
            'param' => "ef_search=80\n",
        ])->assertRedirect();

        $run = BenchmarkRun::query()->latest('id')->first();
        $this->assertSame('queued', $run->status);
        $this->assertSame(['hnsw'], $run->arguments['variant']); // the vectorlite variant was not for a chosen backend
        $this->assertSame(['ef_search=80'], $run->arguments['param']);
        Queue::assertPushed(RunBenchCommand::class);

        $this->post('/runs', ['command' => 'rm -rf'])->assertSessionHasErrors('command');
    }
}
