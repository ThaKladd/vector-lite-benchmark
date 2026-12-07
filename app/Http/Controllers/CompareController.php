<?php

namespace App\Http\Controllers;

use App\Benchmark\ResultsView;

/** vector-lite: the installed version against the version before it. */
class CompareController extends Controller
{
    public function __invoke()
    {
        $comparison = ResultsView::versionComparison();

        return view('compare', [
            'comparison' => $comparison,
            'sizes' => collect($comparison['rows'])->pluck('size')->unique()->sort()->values()->all(),
            'operations' => config('benchmark.operations'),
        ]);
    }
}
