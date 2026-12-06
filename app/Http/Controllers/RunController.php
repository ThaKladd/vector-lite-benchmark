<?php

namespace App\Http\Controllers;

use App\Benchmark\CommandLine;
use App\Benchmark\Registry;
use App\Benchmark\ResultsView;
use App\Jobs\RunBenchCommand;
use App\Models\BenchmarkRun;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class RunController extends Controller
{
    public function index()
    {
        return view('runs.index', [
            'runs' => BenchmarkRun::query()->withCount('results')->latest('id')->paginate(30),
        ]);
    }

    public function create(Request $request)
    {
        $from = $request->integer('from') ? BenchmarkRun::query()->find($request->integer('from')) : null;

        return view('runs.create', [
            'backends' => collect(Registry::backends())->mapWithKeys(fn ($b) => [$b => [
                'label' => config("benchmark.backends.{$b}.label"),
                'slot' => ResultsView::slot($b),
                'variants' => collect(config("benchmark.backends.{$b}.variants"))->map(fn ($v, $key) => ['label' => $v['label'], 'params' => $v['params'] ?? []])->all(),
            ]])->all(),
            'sizes' => config('benchmark.sizes'),
            'operations' => config('benchmark.operations'),
            'defaults' => config('benchmark.defaults'),
            'from' => $from,
            'active' => BenchmarkRun::query()->whereIn('status', ['queued', 'running', 'cancelling'])->latest('id')->get(),
        ]);
    }

    public function store(Request $request)
    {
        $command = $request->validate(['command' => ['required', Rule::in(CommandLine::ALLOWED)]])['command'];
        $backends = Registry::backends();
        $sizes = array_map('strval', config('benchmark.sizes'));

        $data = $request->validate([
            'backend' => ['array'], 'backend.*' => [Rule::in($backends)],
            'variant' => ['array'], 'variant.*' => ['string', 'regex:/^[\w-]+:[\w-]+$/'],
            'size' => ['array'], 'size.*' => [Rule::in($sizes)],
            'ops' => ['array'], 'ops.*' => [Rule::in(array_keys(config('benchmark.operations')))],
            'k' => ['nullable', 'integer', 'min:1', 'max:100'],
            'queries' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'warmup' => ['nullable', 'integer', 'min:0', 'max:100'],
            'inserts' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'time_limit' => ['nullable', 'integer', 'min:1', 'max:3600'],
            'param' => ['nullable', 'string', 'max:500'],
            'sweep' => ['nullable', 'string', 'regex:/^\w+:[\w.,-]+$/'],
            'label' => ['nullable', 'string', 'max:200'],
            'batch' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'fresh' => ['nullable', 'boolean'],
            'only' => ['nullable', Rule::in(['documents', 'queries'])],
        ]);

        $params = array_values(array_filter(array_map('trim', preg_split('/[\r\n;]+/', (string) ($data['param'] ?? '')))));

        // Variants come in as "backend:variant"; bench:run takes plain variant names.
        $variants = collect($data['variant'] ?? [])->map(fn ($v) => explode(':', $v, 2))
            ->filter(fn ($p) => in_array($p[0], $data['backend'] ?? $backends, true) && array_key_exists($p[1], config("benchmark.backends.{$p[0]}.variants")))
            ->map(fn ($p) => $p[1])->unique()->values()->all();

        $arguments = match ($command) {
            'bench:run' => [
                'backend' => $data['backend'] ?? [],
                'variant' => $variants,
                'size' => $data['size'] ?? [],
                'ops' => $data['ops'] ?? [],
                'k' => $data['k'] ?? null,
                'queries' => $data['queries'] ?? null,
                'warmup' => $data['warmup'] ?? null,
                'inserts' => $data['inserts'] ?? null,
                'time-limit' => $data['time_limit'] ?? null,
                'param' => $params,
                'sweep' => $data['sweep'] ?? null,
                'label' => $data['label'] ?? null,
            ],
            'bench:load' => [
                'backend' => $data['backend'] ?? [],
                'size' => $data['size'] ?? [],
                'batch' => $data['batch'] ?? null,
                'fresh' => (bool) ($data['fresh'] ?? false),
                'param' => $params,
                'label' => $data['label'] ?? null,
            ],
            'bench:truth' => ['size' => $data['size'] ?? [], 'fresh' => (bool) ($data['fresh'] ?? false)],
            'bench:embed' => ['only' => $data['only'] ?? null, 'fresh' => (bool) ($data['fresh'] ?? false)],
            'bench:dataset' => ['fresh' => (bool) ($data['fresh'] ?? false)],
        };
        $arguments = array_filter($arguments, fn ($v) => $v !== null && $v !== false && $v !== [] && $v !== '');

        $run = BenchmarkRun::query()->create([
            'command' => $command,
            'arguments' => $arguments,
            'label' => $data['label'] ?? null,
            'status' => 'queued',
            'source' => 'web',
        ]);
        RunBenchCommand::dispatch($run->id);

        return redirect()->route('runs.show', $run);
    }

    public function show(BenchmarkRun $run)
    {
        return view('runs.show', [
            'run' => $run,
            'rows' => ResultsView::rows($run->results()->orderBy('id')->get()),
        ]);
    }

    /** Polled by the run page while the run is active. */
    public function poll(BenchmarkRun $run)
    {
        return response()->json([
            'status' => $run->status,
            'log' => (string) $run->log,
            'error' => $run->error,
            'results' => $run->results()->count(),
            'duration' => $run->durationSeconds(),
        ]);
    }

    public function cancel(BenchmarkRun $run)
    {
        if ($run->status === 'queued') {
            $run->update(['status' => 'cancelled', 'finished_at' => now()]);
        } elseif ($run->status === 'running') {
            // Commands and the worker launcher check for this and stop.
            $run->update(['status' => 'cancelling']);
        }

        return redirect()->route('runs.show', $run);
    }

    public function destroy(BenchmarkRun $run)
    {
        abort_if($run->isActive() || $run->status === 'cancelling', 422, 'Cancel the run first.');
        $run->delete();

        return redirect()->route('runs.index');
    }
}
