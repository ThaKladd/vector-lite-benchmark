@extends('layouts.app')
@section('title', 'vector-lite versions')

@section('content')
<div class="page-head">
    <div>
        <h1>vector-lite {{ $comparison['before'] ?? '?' }} → {{ $comparison['after'] }}</h1>
        <p class="muted">
            The same vector-lite benchmark, run with the version before and the installed one. Results are matched on variant, corpus size,
            operation and every parameter; a row without a {{ $comparison['before'] ?? 'previous' }} value is a variant or setting that version did not have.
            Other backends are on <a href="{{ route('dashboard') }}">Results</a>.
        </p>
    </div>
</div>

@if (! $comparison['before'] || empty($comparison['rows']))
    <div class="card">
        <h2>Nothing to compare yet</h2>
        <p>This page needs vector-lite results from two versions: run the vector-lite benchmark, upgrade the package, and run it again.</p>
    </div>
@else
<div class="filters" role="toolbar" aria-label="Filters">
    <label>Corpus size <span class="seg" data-filter="size">
        @foreach ($sizes as $size)
            <button type="button" data-value="{{ $size }}">{{ number_format($size) }}</button>
        @endforeach
    </span></label>
    <label>Operation <span class="seg" data-filter="op">
        @foreach (['search', 'filtered', 'similar', 'lookup', 'insert'] as $op)
            <button type="button" data-value="{{ $op }}" title="{{ $operations[$op] ?? '' }}">{{ $op }}</button>
        @endforeach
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
            <h2 id="latency-title">p50 latency</h2>
            <p class="muted small" id="latency-desc"></p>
        </div>
        <div class="legend">
            <span><i class="sw before"></i>{{ $comparison['before'] }}</span>
            <span><i class="sw s1 dot"></i>{{ $comparison['after'] }}</span>
        </div>
    </div>
    <div class="chart" id="chart-latency"></div>
</section>

<div class="grid-2">
    <section class="card">
        <div class="card-head">
            <div>
                <h2>Clustered search: recall vs latency</h2>
                <p class="muted small" id="sweep-desc">Each point searches a number of the closest clusters (the label); up and to the left is better.</p>
            </div>
        </div>
        <div class="chart" id="chart-sweep"></div>
        <div class="legend" style="margin-top:.5rem">
            <span><i class="sw before"></i>{{ $comparison['before'] }}</span>
            <span><i class="sw s1 dot"></i>{{ $comparison['after'] }}</span>
        </div>
    </section>
    <section class="card">
        <div class="card-head">
            <div>
                <h2>Load &amp; clustering</h2>
                <p class="muted small" id="load-desc"></p>
            </div>
        </div>
        <div class="table-wrap" id="table-load"></div>
    </section>
</div>

<section class="card">
    <div class="card-head">
        <div>
            <h2>All numbers</h2>
            <p class="muted small" id="table-desc"></p>
        </div>
    </div>
    <div class="table-wrap" id="table-results"></div>
</section>

<script type="application/json" id="compare-data">{!! json_encode($comparison, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) !!}</script>
@endif
@endsection

@push('scripts')
<script type="module" src="{{ asset('js/compare.js') }}?v={{ filemtime(public_path('js/compare.js')) }}"></script>
@endpush
