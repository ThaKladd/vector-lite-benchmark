<?php

namespace App\Http\Controllers;

use App\Benchmark\Registry;
use App\Benchmark\ResultsView;
use App\Models\BenchmarkRun;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function __invoke(Request $request)
    {
        $run = $request->integer('run') ? BenchmarkRun::query()->findOrFail($request->integer('run')) : null;
        $rows = ResultsView::rows(ResultsView::latest($run?->id));

        $backends = collect(Registry::backends())->map(fn ($b) => [
            'key' => $b,
            'label' => config("benchmark.backends.{$b}.label"),
            'description' => config("benchmark.backends.{$b}.description"),
            'slot' => ResultsView::slot($b),
        ])->all();

        return view('dashboard', [
            'run' => $run,
            'rows' => $rows,
            'backends' => $backends,
            'sizes' => collect($rows)->pluck('size')->merge(config('benchmark.sizes'))->unique()->sort()->values()->all(),
            'operations' => config('benchmark.operations'),
            'latestRun' => BenchmarkRun::query()->where('command', 'bench:run')->where('status', 'done')->latest('id')->first(),
        ]);
    }
}
