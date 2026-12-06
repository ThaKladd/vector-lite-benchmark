@extends('layouts.app')
@section('title', 'Setup')

@section('content')
@php
    $d = $status['dataset'];
    $corpus = config('benchmark.dataset.corpus');
    $total = $corpus + config('benchmark.dataset.insert_pool');
    $step = fn (bool $done) => $done ? '<span class="ok">✓ done</span>' : '<span class="muted">○ to do</span>';
@endphp
<div class="page-head">
    <div>
        <h1>Setup</h1>
        <p class="muted">What has to exist before benchmarking, in order. <code>php artisan bench:setup</code> does all of it; <code>php artisan bench:status</code> prints this page.</p>
    </div>
</div>

<div class="card table-wrap">
    <table>
        <thead><tr><th>step</th><th>state</th><th>command</th><th></th></tr></thead>
        <tbody>
            <tr>
                <td><strong>1. Dataset</strong><br><span class="muted small">AG News: {{ number_format($d['documents']) }} / {{ number_format($total) }} documents, {{ number_format($d['queries']) }} queries</span></td>
                <td>{!! $step($d['documents'] >= $total && $d['queries'] > 0) !!}</td>
                <td class="mono">bench:dataset</td>
                <td><a href="{{ route('runs.create', ['command' => 'bench:dataset']) }}">run…</a></td>
            </tr>
            <tr>
                <td><strong>2. Embeddings</strong><br><span class="muted small">{{ number_format($d['documents_embedded']) }} documents, {{ number_format($d['queries_embedded']) }} queries embedded with <span class="mono">{{ $embedding['model'] }}</span> ({{ $embedding['dimensions'] }} dims) at <span class="mono">{{ $embedding['url'] }}</span></span></td>
                <td>{!! $step($d['documents'] > 0 && $d['documents_embedded'] >= $d['documents'] && $d['queries_embedded'] >= $d['queries']) !!}</td>
                <td class="mono">bench:embed</td>
                <td><a href="{{ route('runs.create', ['command' => 'bench:embed']) }}">run…</a></td>
            </tr>
            <tr>
                <td><strong>3. Backends loaded</strong><br><span class="muted small">see below</span></td>
                <td>{!! $step(collect($status['backends'])->filter(fn ($b) => $b['available'])->every(fn ($b) => collect($b['counts'])->every(fn ($c, $size) => (is_array($c) ? $c['documents'] : $c) >= $size))) !!}</td>
                <td class="mono">bench:load</td>
                <td><a href="{{ route('runs.create', ['command' => 'bench:load']) }}">run…</a></td>
            </tr>
            <tr>
                <td><strong>4. Ground truth</strong><br><span class="muted small">exact neighbours for recall, per size</span></td>
                <td>{!! $step(collect($sizes)->every(fn ($s) => ($status['truth'][$s]['search'] ?? 0) > 0)) !!}</td>
                <td class="mono">bench:truth</td>
                <td><a href="{{ route('runs.create', ['command' => 'bench:truth']) }}">run…</a></td>
            </tr>
        </tbody>
    </table>
</div>

<div class="card table-wrap">
    <h2>Backends</h2>
    <table>
        <thead><tr><th>backend</th>@foreach ($sizes as $size)<th class="num">{{ number_format($size) }}</th>@endforeach<th>status</th></tr></thead>
        <tbody>
        @foreach ($status['backends'] as $key => $backend)
            <tr>
                <td style="white-space:nowrap"><span class="sw s{{ \App\Benchmark\ResultsView::slot($key) }}"></span> {{ $backend['label'] }}</td>
                @foreach ($sizes as $size)
                    @php $c = $backend['counts'][$size] ?? null; $n = is_array($c) ? $c['documents'] : $c; @endphp
                    <td class="num">
                        @if (! $backend['available']) –
                        @else
                            <span @class(['ok' => $n >= $size, 'muted' => $n < $size])>{{ number_format((int) $n) }}</span>
                            @if (is_array($c) && $c['clusters'])<br><span class="muted small">{{ number_format($c['clusters']) }} clusters</span>@endif
                        @endif
                    </td>
                @endforeach
                <td>@if ($backend['available'])<span class="ok">reachable</span>@else<span class="bad">unavailable</span> <span class="small muted">{{ $backend['reason'] }}</span>@endif</td>
            </tr>
        @endforeach
        </tbody>
    </table>
    <p class="muted small" style="margin-top:.75rem">pgvector, libSQL and Milvus keep one table (collection) per index type, so the count shown is that of the plain/exact one. Pinecone needs <code>PINECONE_API_KEY</code> in <code>.env</code>; the index is created on the first load.</p>
</div>

<div class="card table-wrap">
    <h2>Ground truth rows</h2>
    <table>
        <thead><tr><th>size</th><th class="num">search</th><th class="num">filtered</th><th class="num">similar</th></tr></thead>
        <tbody>
        @foreach ($sizes as $size)
            <tr><td>{{ number_format($size) }}</td>
                @foreach (['search', 'filtered', 'similar'] as $kind)<td class="num">{{ number_format($status['truth'][$size][$kind] ?? 0) }}</td>@endforeach
            </tr>
        @endforeach
        </tbody>
    </table>
</div>
@endsection
