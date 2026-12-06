<?php

namespace App\Http\Controllers;

use App\Benchmark\Status;

class StatusController extends Controller
{
    public function __invoke()
    {
        return view('status', [
            'status' => Status::collect(),
            'sizes' => config('benchmark.sizes'),
            'embedding' => [
                'url' => config('vector-lite.embeddings.url'),
                'model' => config('vector-lite.embeddings.model'),
                'dimensions' => config('benchmark.dimensions'),
            ],
        ]);
    }
}
