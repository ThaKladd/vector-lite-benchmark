import { bars, scatter, fmt, showTip, hideTip } from './charts.js';

const dataEl = document.getElementById('bench-data');
if (dataEl) init(JSON.parse(dataEl.textContent));

function init(data) {
  const { rows, backends } = data;
  const queryOps = ['search', 'filtered', 'similar', 'lookup', 'insert'];
  const recallOps = ['search', 'filtered', 'similar'];
  const params = new URLSearchParams(location.search);

  const sizesWithData = [...new Set(rows.filter((r) => queryOps.includes(r.op)).map((r) => r.size))].sort((a, b) => a - b);
  const state = {
    size: +(params.get('size') || sizesWithData[sizesWithData.length - 1] || data.sizes[0]),
    op: params.get('op') || 'search',
    metric: params.get('metric') || 'p50',
    scale: params.get('scale') || 'log',
    sweeps: params.get('sweeps') || 'hide',
  };

  // Filter controls (one row above everything they scope)
  document.querySelectorAll('.seg[data-filter]').forEach((seg) => {
    const key = seg.dataset.filter;
    seg.querySelectorAll('button').forEach((b) => {
      const has = key === 'size' ? rows.some((r) => r.size === +b.dataset.value) : key === 'op' ? rows.some((r) => r.op === b.dataset.value) : true;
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

  // Charts size to their container: redraw (only the current selection) on resize.
  let draw = () => {};
  let raf;
  window.addEventListener('resize', () => { cancelAnimationFrame(raf); raf = requestAnimationFrame(() => draw()); });

  const metricName = { p50: 'p50 (median)', p95: 'p95', mean: 'mean' };
  const backendOrder = Object.fromEntries(backends.map((b, i) => [b.key, i]));

  function legend(container, keys) {
    container.replaceChildren();
    for (const b of backends) {
      if (!keys.has(b.key)) continue;
      const span = document.createElement('span');
      const sw = document.createElement('i'); sw.className = `sw s${b.slot}`;
      span.append(sw, document.createTextNode(b.label));
      container.appendChild(span);
    }
  }

  function tipRows(r) {
    const out = [
      ['p50', fmt.ms(r.p50)], ['p95', fmt.ms(r.p95)], ['p99', fmt.ms(r.p99)], ['mean', fmt.ms(r.mean)],
      ['throughput', fmt.num(r.ops, 1) + ' ops/s'],
    ];
    if (r.recall != null) out.push([`recall@${r.k}`, fmt.recall(r.recall)]);
    out.push(['samples', fmt.num(r.samples)], ['peak memory', fmt.num(r.memory) + ' MB'], ['run', '#' + r.run + ' · ' + r.when]);
    return out;
  }

  function render() {
    document.querySelectorAll('.seg[data-filter]').forEach((seg) => {
      seg.querySelectorAll('button').forEach((b) => b.setAttribute('aria-pressed', String(String(state[seg.dataset.filter]) === b.dataset.value)));
    });

    // Sweep rows (non-default parameters) only when asked for; the recall chart always has them.
    const visible = (r) => state.sweeps === 'show' || !r.sweep;
    const current = rows.filter((r) => r.size === state.size && r.op === state.op && visible(r));
    const m = state.metric;
    const sizeText = fmt.num(state.size) + ' documents';

    // Tiles: the fastest default-settings variant of each backend that still
    // finds most true neighbours (recall >= 0.9; lookups/inserts have none).
    const minRecall = 0.9;
    const tiles = document.getElementById('tiles');
    tiles.replaceChildren();
    for (const b of backends) {
      const mine = current.filter((r) => r.backend === b.key && r[m] != null && !r.sweep && (r.recall == null || r.recall >= minRecall)).sort((x, y) => x[m] - y[m]);
      const tile = document.createElement('div'); tile.className = 'tile';
      const label = document.createElement('div'); label.className = 'label';
      const sw = document.createElement('i'); sw.className = `sw s${b.slot}`;
      label.append(sw, document.createTextNode(b.label + ' · fastest' + (recallOps.includes(state.op) ? ` at recall ≥ ${minRecall}` : '')));
      const value = document.createElement('div'); value.className = 'value';
      const sub = document.createElement('div'); sub.className = 'sub';
      if (mine.length) {
        value.textContent = fmt.ms(mine[0][m]);
        sub.textContent = mine[0].variantLabel + (mine[0].recall != null ? ` · recall ${fmt.recall(mine[0].recall)}` : '');
      } else {
        value.textContent = '–';
        sub.textContent = current.some((r) => r.backend === b.key) ? `no variant reaches recall ${minRecall}` : 'not measured at this size';
      }
      tile.append(label, value, sub);
      tiles.appendChild(tile);
    }

    // Latency bars, ranked
    document.getElementById('latency-title').textContent = `${state.op} latency, ${metricName[m]}`;
    document.getElementById('latency-desc').textContent = `${sizeText}` + (current[0]?.k ? `, k = ${current[0].k}` : '') + '. Lower is better. Hover a bar for percentiles, recall and memory.';
    legend(document.getElementById('legend-latency'), new Set(current.map((r) => r.backend)));
    const latencyItems = current.filter((r) => r[m] != null).sort((a, b) => a[m] - b[m]).map((r) => ({
      label: r.variantLabel, sub: r.backendLabel + (r.recall != null ? ` · recall ${fmt.recall(r.recall)}` : ''), slot: r.slot,
      value: r[m], tipTitle: `${r.backendLabel} · ${r.variantLabel}`, tip: tipRows(r),
    }));

    // Recall vs latency
    const recallRows = rows.filter((r) => r.size === state.size && r.op === (recallOps.includes(state.op) ? state.op : 'search') && r.recall != null);
    legend(document.getElementById('legend-recall'), new Set(recallRows.map((r) => r.backend)));

    // Load & index build
    const loadRows = rows.filter((r) => r.size === state.size && (r.op === 'load' || r.op === 'index'))
      .sort((a, b) => backendOrder[a.backend] - backendOrder[b.backend] || (a.op === 'load' ? -1 : 1));

    draw = () => {
      bars(document.getElementById('chart-latency'), latencyItems, { log: state.scale === 'log', axisTitle: `${metricName[m]} latency`, title: 'latency by variant' });
      scatter(document.getElementById('chart-recall'), recallRows.map((r) => ({
        x: r[m], y: r.recall, slot: r.slot, label: r.short, tipTitle: `${r.backendLabel} · ${r.variantLabel}`, tip: tipRows(r),
      })), { xLog: true, xTitle: `${metricName[m]} latency of ${recallOps.includes(state.op) ? state.op : 'search'}`, yTitle: `recall@${recallRows[0]?.k ?? 10}`, yFormat: (v) => v.toFixed(1) });
      bars(document.getElementById('chart-load'), loadRows.map((r) => ({
        label: r.variantLabel, sub: r.backendLabel + (r.op === 'load' ? ` · ${fmt.num(r.ops)} docs/s` : ''), slot: r.slot, value: r.seconds,
        tipTitle: `${r.backendLabel} · ${r.variantLabel}`,
        tip: [['time', fmt.s(r.seconds)], ...(r.op === 'load' ? [['throughput', fmt.num(r.ops) + ' docs/s']] : []), ['peak memory', fmt.num(r.memory) + ' MB'], ['run', '#' + r.run + ' · ' + r.when]],
      })), { log: state.scale === 'log', format: fmt.s, axisTitle: 'seconds', empty: 'Nothing loaded at this size yet (bench:load).' });
    };
    draw();

    renderScaling();
    renderTable(current);
  }

  // Heatmap table: variants × sizes, shaded on a log scale of the chosen metric
  function renderScaling() {
    const m = state.metric;
    const opRows = rows.filter((r) => r.op === state.op && r[m] != null && (state.sweeps === 'show' || !r.sweep));
    const sizes = [...new Set(opRows.map((r) => r.size))].sort((a, b) => a - b);
    document.getElementById('scaling-desc').textContent = `${state.op}, ${metricName[m]} latency per corpus size (darker = slower)` + (recallOps.includes(state.op) ? ', recall underneath.' : '.');
    const container = document.getElementById('table-scaling');
    container.replaceChildren();
    if (!opRows.length) { container.textContent = 'No results.'; return; }

    const series = new Map();
    for (const r of opRows) {
      const key = r.backend + '|' + r.variantLabel;
      if (!series.has(key)) series.set(key, { r, cells: {} });
      series.get(key).cells[r.size] = r;
    }
    const values = opRows.map((r) => Math.log10(r[m]));
    const lo = Math.min(...values), hi = Math.max(...values);
    const ramp = ['--seq-1', '--seq-2', '--seq-3', '--seq-4', '--seq-5', '--seq-6', '--seq-7'];

    const table = document.createElement('table');
    const head = table.createTHead().insertRow();
    for (const h of ['backend', 'variant', ...sizes.map((s) => fmt.num(s) + ' docs')]) {
      const th = document.createElement('th'); th.textContent = h; if (h.endsWith('docs')) th.className = 'num'; head.appendChild(th);
    }
    const body = table.createTBody();
    const sorted = [...series.values()].sort((a, b) => backendOrder[a.r.backend] - backendOrder[b.r.backend] || a.r.variantLabel.localeCompare(b.r.variantLabel));
    for (const { r, cells } of sorted) {
      const tr = body.insertRow();
      const b = tr.insertCell(); b.style.whiteSpace = 'nowrap';
      const sw = document.createElement('i'); sw.className = `sw s${r.slot}`;
      b.append(sw, document.createTextNode(' ' + r.backendLabel));
      tr.insertCell().textContent = r.variantLabel;
      for (const s of sizes) {
        const td = tr.insertCell(); td.className = 'heat';
        const c = cells[s];
        if (!c) { td.textContent = '–'; continue; }
        const t = hi > lo ? (Math.log10(c[m]) - lo) / (hi - lo) : 0;
        const step = Math.min(ramp.length - 1, Math.floor(t * ramp.length));
        td.style.background = `var(${ramp[step]})`;
        td.style.color = step >= 3 ? '#ffffff' : '#0b0b0b';
        td.textContent = fmt.ms(c[m]);
        if (c.recall != null) { const sm = document.createElement('small'); sm.textContent = 'recall ' + fmt.recall(c.recall); td.appendChild(sm); }
        td.addEventListener('pointermove', (e) => showTip(e, `${c.backendLabel} · ${c.variantLabel} @ ${fmt.num(s)}`, c.slot, tipRows(c)));
        td.addEventListener('pointerleave', hideTip);
      }
    }
    container.appendChild(table);
  }

  // Table view: every number for the current selection
  function renderTable(current) {
    document.getElementById('table-desc').textContent = `${state.op} at ${fmt.num(state.size)} documents. Every chart value is here too.`;
    const container = document.getElementById('table-results');
    container.replaceChildren();
    if (!current.length) { container.textContent = 'No results.'; return; }
    const cols = [
      ['backend', (r) => r.backendLabel], ['variant', (r) => r.variantLabel], ['k', (r) => r.k ?? ''], ['n', (r) => fmt.num(r.samples)],
      ['mean', (r) => fmt.ms(r.mean)], ['p50', (r) => fmt.ms(r.p50)], ['p95', (r) => fmt.ms(r.p95)], ['p99', (r) => fmt.ms(r.p99)],
      ['ops/s', (r) => fmt.num(r.ops, 1)], ['recall', (r) => fmt.recall(r.recall)], ['peak MB', (r) => fmt.num(r.memory)], ['run', (r) => r.run],
    ];
    const table = document.createElement('table');
    const head = table.createTHead().insertRow();
    cols.forEach(([h], i) => { const th = document.createElement('th'); th.textContent = h; if (i > 1) th.className = 'num'; head.appendChild(th); });
    const body = table.createTBody();
    for (const r of [...current].sort((a, b) => (a[state.metric] ?? Infinity) - (b[state.metric] ?? Infinity))) {
      const tr = body.insertRow();
      cols.forEach(([h, f], i) => {
        const td = tr.insertCell();
        if (h === 'run') { const a = document.createElement('a'); a.href = `/runs/${r.run}`; a.textContent = '#' + r.run; td.appendChild(a); }
        else td.textContent = f(r);
        if (i > 1) td.className = 'num';
      });
    }
    container.appendChild(table);
  }

  render();
}
