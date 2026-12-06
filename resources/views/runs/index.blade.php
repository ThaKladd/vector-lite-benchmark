@extends('layouts.app')
@section('title', 'History')

@section('content')
<div class="page-head">
    <div>
        <h1>History</h1>
        <p class="muted">Every command run, from the CLI or this site. Finished runs with results are also written to <code>results/*.json</code>.</p>
    </div>
    <a class="btn primary" href="{{ route('runs.create') }}">New run</a>
</div>

<div class="card table-wrap">
    <table>
        <thead><tr><th>#</th><th>command</th><th>status</th><th>from</th><th class="num">results</th><th>started</th><th class="num">took</th><th></th></tr></thead>
        <tbody>
        @forelse ($runs as $run)
            <tr>
                <td><a href="{{ route('runs.show', $run) }}">#{{ $run->id }}</a></td>
                <td><a href="{{ route('runs.show', $run) }}" class="mono">{{ \Illuminate\Support\Str::limit($run->commandLine(), 110) }}</a>@if ($run->label)<br><span class="muted small">{{ $run->label }}</span>@endif</td>
                <td><span class="pill {{ $run->status }}">{{ $run->status }}</span></td>
                <td class="muted">{{ $run->source }}</td>
                <td class="num">{{ $run->results_count ?: '' }}</td>
                <td class="muted" style="white-space:nowrap">{{ $run->started_at?->format('Y-m-d H:i') ?? $run->created_at->format('Y-m-d H:i') }}</td>
                <td class="num">{{ $run->durationSeconds() !== null ? gmdate('H:i:s', (int) $run->durationSeconds()) : '' }}</td>
                <td style="white-space:nowrap">@if ($run->results_count && $run->command === 'bench:run')<a href="{{ route('dashboard', ['run' => $run->id]) }}">charts</a>@endif</td>
            </tr>
        @empty
            <tr><td colspan="8" class="muted">No runs yet.</td></tr>
        @endforelse
        </tbody>
    </table>
    @if ($runs->hasPages())
        <div class="pagination">
            @if ($runs->previousPageUrl())<a class="btn small" href="{{ $runs->previousPageUrl() }}">← newer</a>@endif
            @if ($runs->nextPageUrl())<a class="btn small" href="{{ $runs->nextPageUrl() }}">older →</a>@endif
        </div>
    @endif
</div>
@endsection
