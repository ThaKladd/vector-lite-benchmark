@extends('layouts.app')
@section('title', 'Results')

@section('content')
<div class="page-head">
    <div>
        <h1>vector-lite vs pgvector, libSQL, Pinecone and Milvus</h1>
        <p class="muted">
            AG News, {{ number_format(config('benchmark.dataset.corpus')) }} news snippets embedded with
            <span class="mono">{{ config('vector-lite.embeddings.model') }}</span> ({{ config('benchmark.dimensions') }} dims).
            @if ($run)
                Showing run <a href="{{ route('runs.show', $run) }}">#{{ $run->id }}</a> only · <a href="{{ route('dashboard') }}">show latest of all runs</a>
            @else
                Showing the newest result of every backend, variant and size across all runs.
            @endif
        </p>
    </div>
    <a class="btn primary" href="{{ route('runs.create') }}">New benchmark run</a>
</div>

@if (empty($rows))
    <div class="card">
        <h2>No results yet</h2>
        <p>Prepare the data and load the backends on the <a href="{{ route('status') }}">Setup</a> page (or <code>php artisan bench:setup</code>), then <a href="{{ route('runs.create') }}">start a run</a>.</p>
    </div>
@else
<div class="filters" role="toolbar" aria-label="Filters">
    <label>Corpus size <span class="seg" data-filter="size">
        @foreach ($sizes as $size)
            <button type="button" data-value="{{ $size }}">{{ number_format($size) }}</button>
        @endforeach
    </span></label>
    <label>Operation <span class="seg" data-filter="op">
        @foreach ($operations as $op => $description)
            <button type="button" data-value="{{ $op }}" title="{{ $description }}">{{ $op }}</button>
        @endforeach
    </span></label>
    <label>Latency <span class="seg" data-filter="metric">
        <button type="button" data-value="p50">p50</button>
        <button type="button" data-value="p95">p95</button>
        <button type="button" data-value="mean">mean</button>
    </span></label>
    <label>Scale <span class="seg" data-filter="scale">
        <button type="button" data-value="log">log</button>
        <button type="button" data-value="linear">linear</button>
    </span></label>
    <label>Parameter sweeps <span class="seg" data-filter="sweeps">
        <button type="button" data-value="hide">hide</button>
        <button type="button" data-value="show">show</button>
    </span></label>
</div>

<div class="tiles" id="tiles"></div>

<section class="card">
    <div class="card-head">
        <div>
            <h2 id="latency-title">Latency</h2>
            <p class="muted small" id="latency-desc"></p>
        </div>
        <div class="legend" id="legend-latency"></div>
    </div>
    <div class="chart" id="chart-latency"></div>
</section>

<div class="grid-2">
    <section class="card">
        <div class="card-head">
            <div>
                <h2>Recall vs latency</h2>
                <p class="muted small">Up and to the left is better. Recall@k against exact neighbours (full scan).</p>
            </div>
        </div>
        <div class="chart" id="chart-recall"></div>
        <div class="legend" id="legend-recall" style="margin-top:.5rem"></div>
    </section>
    <section class="card">
        <div class="card-head">
            <div>
                <h2>Load &amp; index build</h2>
                <p class="muted small" id="load-desc">Time to bulk insert the corpus, and to build each index afterwards.</p>
            </div>
        </div>
        <div class="chart" id="chart-load"></div>
    </section>
</div>

<section class="card">
    <div class="card-head">
        <div>
            <h2>Scaling with corpus size</h2>
            <p class="muted small" id="scaling-desc"></p>
        </div>
    </div>
    <div class="table-wrap" id="table-scaling"></div>
</section>

<section class="card">
    <div class="card-head">
        <div>
            <h2>All numbers</h2>
            <p class="muted small" id="table-desc"></p>
        </div>
    </div>
    <div class="table-wrap" id="table-results"></div>
</section>

<section class="card">
    <h2>What is being compared</h2>
    <div class="table-wrap"><table>
        <tbody>
        @foreach ($backends as $backend)
            <tr>
                <td style="white-space:nowrap"><span class="sw s{{ $backend['slot'] }}"></span> <strong>{{ $backend['label'] }}</strong></td>
                <td>{{ $backend['description'] }}</td>
            </tr>
        @endforeach
        </tbody>
    </table></div>
    <p class="muted small" style="margin-top:.75rem">
        Every variant runs in its own PHP process, timed end-to-end from PHP (query building, network round trip where there is one, and decoding the hits with their text).
        Operations: @foreach ($operations as $op => $description)<strong>{{ $op }}</strong> – {{ $description }}@if (! $loop->last); @endif @endforeach.
    </p>
</section>

@php($benchData = ['rows' => $rows, 'backends' => $backends, 'sizes' => $sizes, 'operations' => array_keys($operations)])
<script type="application/json" id="bench-data">{!! json_encode($benchData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) !!}</script>
@endif
@endsection

@push('scripts')
<script type="module" src="{{ asset('js/dashboard.js') }}?v={{ filemtime(public_path('js/dashboard.js')) }}"></script>
@endpush
