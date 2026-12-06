@extends('layouts.app')
@section('title', 'Run')

@php
    $fromArgs = $from?->arguments ?? [];
    $tab = $from?->command ?? request('command', 'bench:run');
    $checked = fn ($key, $value, $default = true) => $from ? in_array((string) $value, array_map('strval', (array) ($fromArgs[$key] ?? [])), true) : $default;
@endphp

@section('content')
<div class="page-head">
    <div>
        <h1>Run a benchmark</h1>
        <p class="muted">Queued here, run by the queue worker as the same <code>php artisan</code> command shown under each form. Anything you can click, you can type.</p>
    </div>
</div>

@if ($active->isNotEmpty())
    <div class="note">
        @foreach ($active as $a)
            <span class="pill {{ $a->status }}">{{ $a->status }}</span> <a href="{{ route('runs.show', $a) }}">#{{ $a->id }} {{ $a->command }}</a>@if (! $loop->last) · @endif
        @endforeach
        — runs execute one at a time, new ones wait in the queue.
    </div>
@endif

@if ($errors->any())
    <div class="note" style="border-color:var(--critical)">{{ implode(' ', $errors->all()) }}</div>
@endif

<div class="tabs" role="tablist">
    @foreach (['bench:run' => 'Benchmark', 'bench:load' => 'Load backends', 'bench:truth' => 'Ground truth', 'bench:embed' => 'Embed', 'bench:dataset' => 'Dataset'] as $command => $title)
        <button type="button" role="tab" data-tab="{{ $command }}" aria-selected="{{ $tab === $command ? 'true' : 'false' }}">{{ $title }}</button>
    @endforeach
</div>

{{-- bench:run --}}
<form method="post" action="{{ route('runs.store') }}" class="card" data-panel="bench:run" data-command="bench:run">
    @csrf
    <input type="hidden" name="command" value="bench:run">
    <fieldset>
        <legend>Backends and variants</legend>
        @foreach ($backends as $key => $backend)
            <div class="variant-group">
                <header>
                    <label><input type="checkbox" name="backend[]" value="{{ $key }}" @checked($checked('backend', $key))> <span class="sw s{{ $backend['slot'] }}"></span> {{ $backend['label'] }}</label>
                </header>
                <div class="checks">
                    @foreach ($backend['variants'] as $vkey => $variant)
                        <label title="{{ json_encode($variant['params']) }}"><input type="checkbox" name="variant[]" value="{{ $key }}:{{ $vkey }}" data-backend="{{ $key }}" @checked($from ? $checked('variant', $vkey) : true)> {{ $variant['label'] }} <span class="muted small mono">{{ $vkey }}</span></label>
                    @endforeach
                </div>
            </div>
        @endforeach
        <p class="muted small">Leaving every variant of a backend ticked runs them all. Clustered vector-lite and approximate indexes trade recall for speed: compare them in the recall chart.</p>
    </fieldset>

    <fieldset>
        <legend>Corpus sizes</legend>
        <div class="checks">
            @foreach ($sizes as $size)
                <label><input type="checkbox" name="size[]" value="{{ $size }}" @checked($checked('size', $size, $size <= 10000))> {{ number_format($size) }}</label>
            @endforeach
        </div>
    </fieldset>

    <fieldset>
        <legend>Operations</legend>
        <div class="checks">
            @foreach ($operations as $op => $description)
                <label title="{{ $description }}"><input type="checkbox" name="ops[]" value="{{ $op }}" @checked($checked('ops', $op))> {{ $op }}</label>
            @endforeach
        </div>
    </fieldset>

    <fieldset>
        <legend>Settings</legend>
        <div class="fields">
            <label class="field"><span>k (neighbours)</span><input type="number" name="k" min="1" max="100" placeholder="{{ $defaults['k'] }}" value="{{ $fromArgs['k'] ?? '' }}"></label>
            <label class="field"><span>queries per op (max)</span><input type="number" name="queries" min="1" max="1000" placeholder="{{ $defaults['queries'] }}" value="{{ $fromArgs['queries'] ?? '' }}"></label>
            <label class="field"><span>warmup</span><input type="number" name="warmup" min="0" max="100" placeholder="{{ $defaults['warmup'] }}" value="{{ $fromArgs['warmup'] ?? '' }}"></label>
            <label class="field"><span>inserts</span><input type="number" name="inserts" min="1" max="1000" placeholder="{{ $defaults['inserts'] }}" value="{{ $fromArgs['inserts'] ?? '' }}"></label>
            <label class="field"><span>time limit per op (s)</span><input type="number" name="time_limit" min="1" max="3600" placeholder="{{ $defaults['time_limit'] }}" value="{{ $fromArgs['time-limit'] ?? '' }}"></label>
        </div>
        <div class="fields" style="margin-top:1rem">
            <label class="field" style="flex:1;min-width:260px"><span>parameter overrides, one per line (ef_search=100, probes=20, clusters=10, flush_cache=0)</span>
                <textarea name="param" rows="2" placeholder="ef_search=100">{{ implode("\n", (array) ($fromArgs['param'] ?? [])) }}</textarea></label>
            <label class="field" style="flex:1;min-width:260px"><span>sweep one parameter (recall/latency trade-off)</span>
                <input type="text" name="sweep" placeholder="clusters:1,3,10,30   or   ef_search:20,40,100,200" value="{{ $fromArgs['sweep'] ?? '' }}"></label>
            <label class="field" style="flex:1;min-width:200px"><span>label</span><input type="text" name="label" placeholder="a note for this run" value="{{ $from?->label }}"></label>
        </div>
        <p class="muted small" style="margin-top:.5rem">Each operation stops at the query count or the time limit, whichever comes first (at least {{ $defaults['min_samples'] }} samples). Brute-force PHP at 100k takes seconds per query, so the time limit keeps a run bounded.</p>
    </fieldset>

    <p class="muted small">Command</p>
    <div class="cmd" data-preview></div>
    <p style="margin-top:1rem"><button class="btn primary">Queue benchmark</button></p>
</form>

{{-- bench:load --}}
<form method="post" action="{{ route('runs.store') }}" class="card" data-panel="bench:load" data-command="bench:load">
    @csrf
    <input type="hidden" name="command" value="bench:load">
    <p>Loads the embedded corpus into each backend at each size and times the bulk insert, then builds and times the indexes: vector-lite clusters, pgvector HNSW + IVFFlat, libSQL DiskANN, Milvus HNSW + IVF_FLAT (each including the time to load the collection into memory), and how long Pinecone takes until every vector is counted. Already loaded sizes are skipped unless <em>fresh</em> is ticked.</p>
    <fieldset>
        <legend>Backends</legend>
        <div class="checks">
            @foreach ($backends as $key => $backend)
                <label><input type="checkbox" name="backend[]" value="{{ $key }}" @checked($checked('backend', $key))> <span class="sw s{{ $backend['slot'] }}"></span> {{ $backend['label'] }}</label>
            @endforeach
        </div>
    </fieldset>
    <fieldset>
        <legend>Corpus sizes</legend>
        <div class="checks">
            @foreach ($sizes as $size)
                <label><input type="checkbox" name="size[]" value="{{ $size }}" @checked($checked('size', $size))> {{ number_format($size) }}</label>
            @endforeach
        </div>
    </fieldset>
    <div class="fields">
        <label class="field"><span>batch size</span><input type="number" name="batch" placeholder="1000" value="{{ $fromArgs['batch'] ?? '' }}"></label>
        <label class="field" style="flex:1;min-width:260px"><span>build parameters, one per line (hnsw_m=32, ivfflat_lists=200, index_options=metric=cosine,max_neighbors=64)</span>
            <textarea name="param" rows="2">{{ implode("\n", (array) ($fromArgs['param'] ?? [])) }}</textarea></label>
    </div>
    <p><label><input type="checkbox" name="fresh" value="1" @checked($fromArgs['fresh'] ?? false)> fresh: drop and reload even if already loaded</label></p>
    <div class="cmd" data-preview></div>
    <p style="margin-top:1rem"><button class="btn primary">Queue load</button></p>
</form>

{{-- bench:truth --}}
<form method="post" action="{{ route('runs.store') }}" class="card" data-panel="bench:truth" data-command="bench:truth">
    @csrf
    <input type="hidden" name="command" value="bench:truth">
    <p>Computes the exact top-{{ config('benchmark.truth_depth') }} neighbours for every query (plain, per category, and for the probe documents) with a full scan in pgvector, so recall can be scored. Needs pgvector loaded at that size.</p>
    <div class="checks">
        @foreach ($sizes as $size)
            <label><input type="checkbox" name="size[]" value="{{ $size }}" checked> {{ number_format($size) }}</label>
        @endforeach
    </div>
    <p><label><input type="checkbox" name="fresh" value="1"> fresh: recompute</label></p>
    <div class="cmd" data-preview></div>
    <p style="margin-top:1rem"><button class="btn primary">Queue ground truth</button></p>
</form>

{{-- bench:embed --}}
<form method="post" action="{{ route('runs.store') }}" class="card" data-panel="bench:embed" data-command="bench:embed">
    @csrf
    <input type="hidden" name="command" value="bench:embed">
    <p>Embeds every document and query that has no embedding yet, through vector-lite's <code>Embeddings</code> API against <span class="mono">{{ config('vector-lite.embeddings.url') }}</span> (<span class="mono">{{ config('vector-lite.embeddings.model') }}</span>).</p>
    <p>
        <label><input type="radio" name="only" value="" checked> documents and queries</label>
        <label><input type="radio" name="only" value="documents"> documents</label>
        <label><input type="radio" name="only" value="queries"> queries</label>
    </p>
    <p><label><input type="checkbox" name="fresh" value="1"> fresh: re-embed everything (after changing model)</label></p>
    <div class="cmd" data-preview></div>
    <p style="margin-top:1rem"><button class="btn primary">Queue embedding</button></p>
</form>

{{-- bench:dataset --}}
<form method="post" action="{{ route('runs.store') }}" class="card" data-panel="bench:dataset" data-command="bench:dataset">
    @csrf
    <input type="hidden" name="command" value="bench:dataset">
    <p>Downloads AG News from Hugging Face and imports {{ number_format(config('benchmark.dataset.corpus')) }} corpus documents, {{ number_format(config('benchmark.dataset.insert_pool')) }} more for the insert benchmark and {{ number_format(config('benchmark.dataset.queries')) }} queries.</p>
    <p><label><input type="checkbox" name="fresh" value="1"> fresh: download again and replace (drops embeddings)</label></p>
    <div class="cmd" data-preview></div>
    <p style="margin-top:1rem"><button class="btn primary">Queue dataset import</button></p>
</form>
@endsection

@push('scripts')
<script>
(() => {
    const tabs = document.querySelectorAll('[data-tab]');
    const panels = document.querySelectorAll('[data-panel]');
    const show = (name) => {
        tabs.forEach((t) => t.setAttribute('aria-selected', String(t.dataset.tab === name)));
        panels.forEach((p) => p.hidden = p.dataset.panel !== name);
    };
    tabs.forEach((t) => t.addEventListener('click', () => show(t.dataset.tab)));
    show(document.querySelector('[data-tab][aria-selected="true"]')?.dataset.tab || 'bench:run');

    // Unticking a backend unticks its variants and vice versa.
    document.querySelectorAll('[data-panel="bench:run"] input[name="backend[]"]').forEach((b) => {
        b.addEventListener('change', () => document.querySelectorAll(`input[data-backend="${b.value}"]`).forEach((v) => v.checked = b.checked));
    });
    document.querySelectorAll('input[data-backend]').forEach((v) => v.addEventListener('change', () => {
        const all = [...document.querySelectorAll(`input[data-backend="${v.dataset.backend}"]`)];
        document.querySelector(`[data-panel="bench:run"] input[name="backend[]"][value="${v.dataset.backend}"]`).checked = all.some((x) => x.checked);
    }));

    const quote = (s) => /^[\w:,.\/=-]+$/.test(s) ? s : `'${s.replace(/'/g, `'\\''`)}'`;
    const preview = (form) => {
        const fd = new FormData(form);
        const cmd = form.dataset.command;
        const parts = ['php artisan', cmd];
        const all = (name) => fd.getAll(name).filter(Boolean);
        const boxes = (name) => form.querySelectorAll(`input[name="${name}"]`);
        const partial = (name) => all(name).length && all(name).length < boxes(name).length;

        if (cmd === 'bench:load') parts.push(...(partial('backend[]') ? all('backend[]') : []));
        if (cmd === 'bench:run' && partial('backend[]')) parts.push('--backend=' + all('backend[]').join(','));
        if (cmd === 'bench:run') {
            const chosen = all('variant[]').filter((v) => all('backend[]').includes(v.split(':')[0]));
            const everyOfChosen = [...boxes('variant[]')].filter((b) => all('backend[]').includes(b.dataset.backend)).every((b) => b.checked);
            if (!everyOfChosen) parts.push('--variant=' + [...new Set(chosen.map((v) => v.split(':')[1]))].join(','));
        }
        if (partial('size[]')) parts.push('--size=' + all('size[]').join(','));
        if (partial('ops[]')) parts.push('--ops=' + all('ops[]').join(','));
        for (const [field, opt] of [['k', 'k'], ['queries', 'queries'], ['warmup', 'warmup'], ['inserts', 'inserts'], ['time_limit', 'time-limit'], ['batch', 'batch'], ['sweep', 'sweep'], ['only', 'only'], ['label', 'label']]) {
            const v = (fd.get(field) || '').toString().trim();
            if (v) parts.push(`--${opt}=${quote(v)}`);
        }
        for (const p of (fd.get('param') || '').toString().split(/[\r\n;]+/).map((s) => s.trim()).filter(Boolean)) parts.push('--param=' + quote(p));
        if (fd.get('fresh')) parts.push('--fresh');
        form.querySelector('[data-preview]').textContent = parts.join(' ');
    };
    panels.forEach((form) => { form.addEventListener('input', () => preview(form)); form.addEventListener('change', () => preview(form)); preview(form); });
})();
</script>
@endpush
