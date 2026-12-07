import { dumbbell, scatter, fmt } from './charts.js';

const dataEl = document.getElementById('compare-data');
if (dataEl) init(JSON.parse(dataEl.textContent));

function init(data) {
  const { before, after, rows } = data;
  const queryRows = rows.filter((r) => !['load', 'index'].includes(r.op));
  const params = new URLSearchParams(location.search);
  const sizes = [...new Set(queryRows.map((r) => r.size))].sort((a, b) => a - b);
  const state = {
    size: +(params.get('size') || sizes[sizes.length - 1]),
    op: params.get('op') || 'search',
    sweeps: params.get('sweeps') || 'hide',
  };

  document.querySelectorAll('.seg[data-filter]').forEach((seg) => {
    const key = seg.dataset.filter;
    seg.querySelectorAll('button').forEach((b) => {
      const has = key === 'size' ? queryRows.some((r) => r.size === +b.dataset.value) : key === 'op' ? queryRows.some((r) => r.op === b.dataset.value) : true;
      if (!has) b.disabled = true, b.style.opacity = 0.45;
      b.addEventListener('click', () => {
        state[key] = key === 'size' ? +b.dataset.value : b.dataset.value;
        const url = new URL(location.href);
        url.searchParams.set(key, b.dataset.value);
        history.replaceState(null, '', url);
        render();
      });
    });
  });

  let raf;
  window.addEventListener('resize', () => { cancelAnimationFrame(raf); raf = requestAnimationFrame(render); });

  // "3.1× faster" / "1.4× slower": how the newer value compares, from the older one.
  const change = (b, a) => {
    if (!(b > 0) || !(a > 0)) return '–';
    const f = b / a;
    if (f >= 1.05) return `${f >= 10 ? f.toFixed(0) : f.toFixed(1)}× faster`;
    if (f <= 0.95) return `${(1 / f).toFixed(1)}× slower`;
    return 'same';
  };
  const label = (r) => r.variantLabel + (r.params ? ` (${r.params})` : '');
  const find = (size, op, variant, clusters) => queryRows.find((r) => r.size === size && r.op === op && r.variant === variant && String(r.clusters) === String(clusters));

  function render() {
    for (const seg of document.querySelectorAll('.seg[data-filter]')) {
      for (const b of seg.querySelectorAll('button')) b.setAttribute('aria-pressed', String(String(state[seg.dataset.filter]) === b.dataset.value));
    }
    renderTiles();
    const current = queryRows.filter((r) => r.size === state.size && r.op === state.op && (state.sweeps === 'show' || !r.sweep));
    renderLatency(current);
    renderSweep();
    renderLoad();
    renderTable(current);
  }

  function tile(container, title, value, sub) {
    const t = document.createElement('div'); t.className = 'tile';
    const l = document.createElement('div'); l.className = 'label'; l.textContent = title;
    const v = document.createElement('div'); v.className = 'value'; v.textContent = value;
    const s = document.createElement('div'); s.className = 'sub'; s.textContent = sub;
    t.append(l, v, s);
    container.appendChild(t);
  }

  function renderTiles() {
    const box = document.getElementById('tiles');
    box.replaceChildren();
    const size = state.size;
    const index = rows.find((r) => r.op === 'index' && r.variant === 'cluster' && r.size === size);
    if (index) {
      tile(box, `Clustering ${fmt.num(size)} documents`, fmt.s(index.after.seconds),
        `${before}: ${fmt.s(index.before?.seconds)} (${fmt.num(index.before?.clusters)} clusters) · ${after}: ${fmt.num(index.after.clusters)} clusters`);
    }
    const load = rows.find((r) => r.op === 'load' && r.variant === 'bulk' && r.size === size);
    if (load) tile(box, `Bulk insert ${fmt.num(size)} documents`, fmt.s(load.after.seconds), `${before}: ${fmt.s(load.before?.seconds)} · ${change(load.before?.seconds, load.after.seconds)}`);

    const brute = find(size, 'search', 'ext', 0);
    const oldBrute = find(size, 'search', 'ffi', 0);
    if (brute) tile(box, 'Brute-force search, C in SQLite', fmt.ms(brute.after.p50), `p50, recall ${fmt.recall(brute.after.recall)} · ${before}'s fastest (FFI): ${fmt.ms(oldBrute?.before?.p50)}`);

    const clustered = find(size, 'search', 'cluster-ext', 'sqrt');
    const oldClustered = find(size, 'search', 'cluster-ffi', 3);
    if (clustered) {
      tile(box, 'Clustered search, default settings', fmt.ms(clustered.after.p50),
        `recall ${fmt.recall(clustered.after.recall)} · ${before} (3 clusters, FFI): ${fmt.ms(oldClustered?.before?.p50)} at recall ${fmt.recall(oldClustered?.before?.recall)}`);
    }
  }

  function tipRows(r) {
    const out = [];
    for (const [name, v] of [[before, r.before], [after, r.after]]) {
      if (!v) { out.push([name, 'not measured']); continue; }
      out.push([`${name} p50`, fmt.ms(v.p50)], [`${name} p95`, fmt.ms(v.p95)]);
      if (v.recall != null) out.push([`${name} recall`, fmt.recall(v.recall)]);
    }
    out.push(['change (p50)', change(r.before?.p50, r.after.p50)]);
    return out;
  }

  function renderLatency(current) {
    document.getElementById('latency-title').textContent = `${state.op}: p50 latency, ${before} → ${after}`;
    document.getElementById('latency-desc').textContent =
      `${fmt.num(state.size)} documents. Hollow ring: ${before}; filled dot: ${after}. Further left is faster.`;
    const items = [...current]
      .sort((a, b) => (a.after.p50 ?? Infinity) - (b.after.p50 ?? Infinity))
      .map((r) => ({
        label: label(r),
        sub: r.after.recall != null
          ? `recall ${r.before?.recall != null ? fmt.recall(r.before.recall) + ' → ' : ''}${fmt.recall(r.after.recall)}`
          : change(r.before?.p50, r.after.p50),
        before: r.before?.p50, after: r.after.p50, slot: 1, tip: tipRows(r), tipTitle: label(r),
      }));
    dumbbell(document.getElementById('chart-latency'), items, { axisTitle: 'p50 latency', title: `p50 latency of ${state.op}, ${before} and ${after}` });
  }

  function renderSweep() {
    const op = ['search', 'filtered'].includes(state.op) ? state.op : 'search';
    const pick = (variant, side) => queryRows
      .filter((r) => r.size === state.size && r.op === op && r.variant === variant && r[side])
      .map((r) => ({
        x: r[side].p50, y: r[side].recall, slot: side === 'before' ? 0 : 1,
        label: r.clusters === 'sqrt' ? '√n' : String(r.clusters),
        tipTitle: `${side === 'before' ? before : after} · ${r.variantLabel}`,
        tip: [['clusters searched', r.clusters === 'sqrt' ? 'square root of the count (default)' : String(r.clusters)], ['p50', fmt.ms(r[side].p50)], ['recall', fmt.recall(r[side].recall)]],
      }))
      .sort((a, b) => a.x - b.x);
    const old = pick('cluster-ffi', 'before');
    const now = pick('cluster-ext', 'after');
    document.getElementById('sweep-desc').textContent =
      `${op} at ${fmt.num(state.size)} documents. ${before}: clustered with C via FFI (its fastest); ${after}: clustered with C in SQLite (its default). Labels: clusters searched (√n is ${after}'s default). Up and to the left is better.`;
    scatter(document.getElementById('chart-sweep'), [...old, ...now], {
      xLog: true, xTitle: 'p50 latency', yTitle: 'recall@10', yMin: 0, yMax: 1,
      lines: [{ points: old, slot: 0 }, { points: now, slot: 1 }],
      empty: 'No cluster sweep at this size yet.',
    });
  }

  // Load rows come per layout: "bulk"/"cluster" is the default one, "bulk-full"/"cluster-full" etc. the others.
  const layoutName = { '': '64-dim reduced (default)', d256: '256-dim reduced', full: 'full 768-dim' };
  const pair = (b, a, f) => (b != null ? `${f(b)} → ` : '') + f(a);

  function renderLoad() {
    document.getElementById('load-desc').textContent =
      `Loading each corpus size into a fresh SQLite file, then clustering it (${before} → ${after}). Clustering vectors: what the centroids are compared on.`;
    const box = document.getElementById('table-load');
    box.replaceChildren();
    const table = document.createElement('table');
    const head = table.createTHead().insertRow();
    ['documents', 'clustering vectors', 'bulk insert', 'clustering', 'clusters'].forEach((h, i) => {
      const th = document.createElement('th'); th.textContent = h; if (i !== 1) th.className = 'num'; head.appendChild(th);
    });
    const body = table.createTBody();
    const loads = rows.filter((r) => r.op === 'load').sort((a, b) => a.size - b.size || a.variant.length - b.variant.length);
    for (const load of loads) {
      const layout = load.variant.replace(/^bulk-?/, '');
      const index = rows.find((r) => r.op === 'index' && r.size === load.size && r.variant === 'cluster' + (layout ? `-${layout}` : ''));
      const tr = body.insertRow();
      [
        fmt.num(load.size), layoutName[layout] ?? layout,
        pair(load.before?.seconds, load.after.seconds, fmt.s),
        index ? pair(index.before?.seconds, index.after.seconds, fmt.s) : '–',
        index ? pair(index.before?.clusters, index.after.clusters, (v) => fmt.num(v)) : '–',
      ].forEach((v, i) => { const td = tr.insertCell(); td.textContent = v; if (i !== 1) td.className = 'num'; });
    }
    box.appendChild(table);
  }

  function renderTable(current) {
    document.getElementById('table-desc').textContent = `${state.op} at ${fmt.num(state.size)} documents. Every chart value is here too.`;
    const box = document.getElementById('table-results');
    box.replaceChildren();
    const cols = [
      ['variant', (r) => label(r)],
      [`p50 ${before}`, (r) => fmt.ms(r.before?.p50)], [`p50 ${after}`, (r) => fmt.ms(r.after.p50)], ['change', (r) => change(r.before?.p50, r.after.p50)],
      [`p95 ${before}`, (r) => fmt.ms(r.before?.p95)], [`p95 ${after}`, (r) => fmt.ms(r.after.p95)],
      [`recall ${before}`, (r) => fmt.recall(r.before?.recall)], [`recall ${after}`, (r) => fmt.recall(r.after.recall)],
      ['runs', (r) => [r.before?.run, r.after.run]],
    ];
    const table = document.createElement('table');
    const head = table.createTHead().insertRow();
    cols.forEach(([h], i) => { const th = document.createElement('th'); th.textContent = h; if (i > 0) th.className = 'num'; head.appendChild(th); });
    const body = table.createTBody();
    for (const r of [...current].sort((a, b) => (a.after.p50 ?? Infinity) - (b.after.p50 ?? Infinity))) {
      const tr = body.insertRow();
      cols.forEach(([h, f], i) => {
        const td = tr.insertCell();
        if (h === 'runs') {
          f(r).forEach((id, j) => {
            if (!id) return;
            if (td.childNodes.length) td.append(' → ');
            const a = document.createElement('a'); a.href = `/runs/${id}`; a.textContent = '#' + id; td.appendChild(a);
          });
        } else td.textContent = f(r);
        if (i > 0) td.className = 'num';
      });
    }
    if (!current.length) { box.textContent = 'No results.'; return; }
    box.appendChild(table);
  }

  render();
}
