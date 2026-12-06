@extends('layouts.app')
@section('title', 'Run #'.$run->id)

@section('content')
<div class="page-head">
    <div>
        <h1>Run #{{ $run->id }} <span class="pill {{ $run->status }}" id="status">{{ $run->status }}</span></h1>
        <p class="muted">{{ $run->label }}</p>
    </div>
    <div style="display:flex;gap:.5rem;flex-wrap:wrap">
        @if (in_array($run->status, ['queued', 'running'], true))
            <form method="post" action="{{ route('runs.cancel', $run) }}">@csrf <button class="btn danger">Cancel</button></form>
        @endif
        @if (in_array($run->command, \App\Benchmark\CommandLine::ALLOWED, true))
            <a class="btn" href="{{ route('runs.create', ['from' => $run->id]) }}">Run again…</a>
        @endif
        @if ($rows && $run->command === 'bench:run')
            <a class="btn primary" href="{{ route('dashboard', ['run' => $run->id]) }}">Charts for this run</a>
        @endif
        @if (! $run->isActive() && $run->status !== 'cancelling')
            <form method="post" action="{{ route('runs.destroy', $run) }}" onsubmit="return confirm('Delete run #{{ $run->id }} and its results?')">@csrf @method('delete') <button class="btn">Delete</button></form>
        @endif
    </div>
</div>

<div class="card">
    <p class="muted small">Command (run it yourself with <code>ddev</code> in front)</p>
    <div class="cmd">{{ $run->commandLine() }}</div>
    <dl class="kv" style="margin-top:1rem">
        <dt>source</dt><dd>{{ $run->source }}</dd>
        <dt>started</dt><dd>{{ $run->started_at?->format('Y-m-d H:i:s') ?? '–' }}</dd>
        <dt>finished</dt><dd id="finished">{{ $run->finished_at?->format('Y-m-d H:i:s') ?? '–' }}</dd>
        <dt>duration</dt><dd id="duration">{{ $run->durationSeconds() !== null ? gmdate('H:i:s', (int) $run->durationSeconds()) : '–' }}</dd>
        @foreach ($run->environment ?? [] as $key => $value)
            <dt>{{ str_replace('_', ' ', $key) }}</dt><dd>{{ is_bool($value) ? ($value ? 'yes' : 'no') : $value }}</dd>
        @endforeach
    </dl>
    @if ($run->error)
        <p class="bad" style="margin-top:1rem" id="error">{{ $run->error }}</p>
    @endif
</div>

<div class="card">
    <div class="card-head"><h2>Log</h2><span class="muted small" id="log-note">@if ($run->isActive() || $run->status === 'cancelling') live, refreshing every 2 s @endif</span></div>
    <pre class="log" id="log">{{ $run->log ?: 'Waiting for the queue worker…' }}</pre>
</div>

@if ($rows)
<div class="card table-wrap">
    <h2>Results</h2>
    <table>
        <thead><tr>
            <th>backend</th><th>variant</th><th class="num">size</th><th>op</th><th class="num">k</th><th class="num">n</th>
            <th class="num">mean</th><th class="num">p50</th><th class="num">p95</th><th class="num">p99</th><th class="num">ops/s</th>
            <th class="num">recall</th><th class="num">total</th><th class="num">peak MB</th>
        </tr></thead>
        <tbody>
        @php
            $ms = fn ($v) => $v === null ? '–' : ($v >= 1000 ? number_format($v / 1000, 2).' s' : ($v >= 10 ? number_format($v, 1) : number_format($v, 2)).' ms');
        @endphp
        @foreach ($rows as $r)
            <tr>
                <td style="white-space:nowrap"><span class="sw s{{ $r['slot'] }}"></span> {{ $r['backendLabel'] }}</td>
                <td>{{ $r['variantLabel'] }}</td>
                <td class="num">{{ number_format($r['size']) }}</td>
                <td>{{ $r['op'] }}</td>
                <td class="num">{{ $r['k'] }}</td>
                <td class="num">{{ number_format($r['samples']) }}</td>
                <td class="num">{{ $ms($r['mean']) }}</td>
                <td class="num">{{ $ms($r['p50']) }}</td>
                <td class="num">{{ $ms($r['p95']) }}</td>
                <td class="num">{{ $ms($r['p99']) }}</td>
                <td class="num">{{ $r['ops'] !== null ? number_format($r['ops'], 1) : '–' }}</td>
                <td class="num">{{ $r['recall'] !== null ? number_format($r['recall'], 3) : '–' }}</td>
                <td class="num">{{ $r['seconds'] !== null ? number_format($r['seconds'], 1).' s' : '–' }}</td>
                <td class="num">{{ $r['memory'] !== null ? number_format($r['memory']) : '–' }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
</div>
@endif
@endsection

@push('scripts')
@if ($run->isActive() || $run->status === 'cancelling')
<script>
(() => {
    const log = document.getElementById('log');
    let results = {{ count($rows) }};
    const tick = async () => {
        const res = await fetch('{{ route('runs.poll', $run) }}', { headers: { Accept: 'application/json' } });
        if (!res.ok) return setTimeout(tick, 4000);
        const data = await res.json();
        const atBottom = log.scrollTop + log.clientHeight >= log.scrollHeight - 30;
        if (data.log) log.textContent = data.log;
        if (atBottom) log.scrollTop = log.scrollHeight;
        const status = document.getElementById('status');
        status.textContent = data.status;
        status.className = 'pill ' + data.status;
        if (data.duration != null) document.getElementById('duration').textContent = new Date(data.duration * 1000).toISOString().substring(11, 19);
        if (['queued', 'running', 'cancelling'].includes(data.status)) {
            if (data.results !== results && data.results > 0 && data.results % 5 === 0) results = data.results;
            setTimeout(tick, 2000);
        } else {
            location.reload(); // finished: show the results table
        }
    };
    log.scrollTop = log.scrollHeight;
    setTimeout(tick, 1000);
})();
</script>
@endif
@endpush
