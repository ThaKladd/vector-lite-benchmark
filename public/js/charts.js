// Small SVG chart helpers for the benchmark site. No dependencies.
// Marks follow one spec: <=24px bars with a 4px rounded data end and a square
// baseline, 2px surface rings on dots, hairline solid grid, text in ink colours
// (identity rides on the coloured mark beside it), hover + focus tooltips.

const SVG = 'http://www.w3.org/2000/svg';

export const fmt = {
  ms(v) {
    if (v == null || Number.isNaN(v)) return '–';
    if (v >= 1000) return (v / 1000).toFixed(v >= 10000 ? 1 : 2) + ' s';
    if (v >= 100) return v.toFixed(0) + ' ms';
    if (v >= 10) return v.toFixed(1) + ' ms';
    if (v >= 1) return v.toFixed(2) + ' ms';
    return (v * 1000).toFixed(0) + ' µs';
  },
  s(v) {
    if (v == null) return '–';
    if (v >= 3600) return (v / 3600).toFixed(1) + ' h';
    if (v >= 120) return (v / 60).toFixed(1) + ' min';
    if (v >= 10) return v.toFixed(0) + ' s';
    return v.toFixed(v >= 1 ? 1 : 2) + ' s';
  },
  num(v, d = 0) {
    return v == null ? '–' : Number(v).toLocaleString('en-US', { maximumFractionDigits: d, minimumFractionDigits: d });
  },
  recall(v) { return v == null ? '–' : v.toFixed(3); },
  size(v) { return v >= 1000 ? (v / 1000).toLocaleString('en-US') + 'k' : String(v); },
};

function el(name, attrs = {}, parent) {
  const node = document.createElementNS(SVG, name);
  for (const [k, v] of Object.entries(attrs)) if (v != null) node.setAttribute(k, v);
  if (parent) parent.appendChild(node);
  return node;
}

function text(parent, x, y, content, cls, attrs = {}) {
  const t = el('text', { x, y, class: cls, ...attrs }, parent);
  t.textContent = content; // labels are data: textContent, never innerHTML
  return t;
}

// Shorten to fit a width (approximate glyph width); the full text stays in the tooltip.
function clip(str, width, glyph) {
  const max = Math.floor(width / glyph);
  return str.length <= max ? str : str.slice(0, Math.max(1, max - 1)).trimEnd() + '…';
}

// ---- tooltip ------------------------------------------------------------

let tip;
function tooltip() {
  if (!tip) {
    tip = document.createElement('div');
    tip.className = 'tooltip';
    tip.setAttribute('role', 'status');
    document.body.appendChild(tip);
  }
  return tip;
}

// rows: [[label, value], ...]; value leads (bold), label follows.
export function showTip(event, title, slot, rows) {
  const t = tooltip();
  t.replaceChildren();
  const head = document.createElement('div');
  head.className = 't-title';
  if (slot) {
    const key = document.createElement('span');
    key.className = 't-key';
    key.style.background = `var(--series-${slot})`;
    head.appendChild(key);
  }
  head.appendChild(document.createTextNode(title));
  t.appendChild(head);
  for (const [label, value] of rows) {
    const row = document.createElement('div');
    row.className = 't-row';
    const l = document.createElement('span'); l.textContent = label;
    const v = document.createElement('b'); v.textContent = value;
    row.append(l, v);
    t.appendChild(row);
  }
  let x, y;
  if (event.clientX != null && event.type !== 'focus') { x = event.clientX; y = event.clientY; }
  else { const r = event.target.getBoundingClientRect(); x = r.right; y = r.top + r.height / 2; }
  t.classList.add('show');
  const w = t.offsetWidth, h = t.offsetHeight;
  t.style.left = Math.min(x + 14, window.innerWidth - w - 8) + 'px';
  t.style.top = Math.min(Math.max(8, y - h / 2), window.innerHeight - h - 8) + 'px';
}

export function hideTip() { tip?.classList.remove('show'); }

function bindTip(node, title, slot, rows) {
  node.setAttribute('tabindex', '0');
  node.setAttribute('aria-label', `${title}: ` + rows.map(([l, v]) => `${l} ${v}`).join(', '));
  const show = (e) => showTip(e, title, slot, rows);
  node.addEventListener('pointermove', show);
  node.addEventListener('focus', show);
  node.addEventListener('pointerleave', hideTip);
  node.addEventListener('blur', hideTip);
}

// ---- scales -------------------------------------------------------------

function logScale(min, max, from, to) {
  const lo = Math.pow(10, Math.floor(Math.log10(min)));
  const hi = Math.pow(10, Math.ceil(Math.log10(max)));
  const f = (v) => from + (Math.log10(Math.max(v, lo)) - Math.log10(lo)) / (Math.log10(hi) - Math.log10(lo) || 1) * (to - from);
  const ticks = [];
  for (let p = Math.log10(lo); p <= Math.log10(hi) + 1e-9; p++) ticks.push(Math.pow(10, p));
  return Object.assign(f, { ticks, lo, hi });
}

function linearScale(min, max, from, to, count = 5) {
  const span = max - min || 1;
  const step = Math.pow(10, Math.floor(Math.log10(span / count)));
  const err = span / count / step;
  const nice = step * (err >= 7.5 ? 10 : err >= 3.5 ? 5 : err >= 1.5 ? 2 : 1);
  const lo = Math.floor(min / nice) * nice, hi = Math.ceil(max / nice) * nice;
  const f = (v) => from + (v - lo) / (hi - lo || 1) * (to - from);
  const ticks = [];
  for (let v = lo; v <= hi + nice / 2; v += nice) ticks.push(+v.toFixed(10));
  return Object.assign(f, { ticks, lo, hi });
}

// ---- horizontal ranked bars --------------------------------------------

/**
 * items: [{ label, sub, slot, value, tip: [[label, value]], tipTitle }]
 * opts: { log: bool, format: fn, axisTitle }
 */
export function bars(container, items, opts = {}) {
  container.replaceChildren();
  items = items.filter((d) => d.value != null && d.value > 0);
  if (!items.length) {
    const p = document.createElement('div'); p.className = 'empty'; p.textContent = opts.empty || 'No results for this selection yet.';
    container.appendChild(p);
    return;
  }
  const format = opts.format || fmt.ms;
  const width = Math.max(container.clientWidth, 320);
  const labelW = Math.min(250, Math.max(150, width * 0.32));
  const valueW = 70;
  const rowH = 34, barH = 14, top = 6, axisH = 34;
  const height = top + items.length * rowH + axisH;
  const x0 = labelW + 8, x1 = width - valueW;
  const max = Math.max(...items.map((d) => d.value));
  const min = Math.min(...items.map((d) => d.value));
  const useLog = opts.log && max / min > 20;
  const x = useLog ? logScale(min, max, x0, x1) : linearScale(0, max, x0, x1);

  const svg = el('svg', { viewBox: `0 0 ${width} ${height}`, role: 'img', 'aria-label': opts.title || 'bar chart' }, container);
  const plotBottom = top + items.length * rowH;

  for (const t of x.ticks) {
    const px = x(t);
    if (px < x0 - 0.5 || px > x1 + 0.5) continue;
    el('line', { x1: px, x2: px, y1: top, y2: plotBottom, class: 'gridline' }, svg);
    text(svg, px, plotBottom + 16, format(t), 'tick', { 'text-anchor': 'middle' });
  }
  el('line', { x1: x0, x2: x0, y1: top, y2: plotBottom, class: 'baseline' }, svg);
  if (opts.axisTitle || useLog) {
    text(svg, x1, plotBottom + 31, (opts.axisTitle || '') + (useLog ? ' (log scale)' : ''), 'axis-title', { 'text-anchor': 'end' });
  }

  items.forEach((d, i) => {
    const y = top + i * rowH;
    const g = el('g', { class: 'row' }, svg);
    text(g, 0, y + rowH / 2 - 2, clip(d.label, labelW - 8, 6.4), 'rowlabel');
    if (d.sub) text(g, 0, y + rowH / 2 + 11, clip(d.sub, labelW - 8, 5.9), 'rowsub');
    const w = Math.max(2, x(d.value) - x0);
    const by = y + (rowH - barH) / 2;
    const r = Math.min(4, w);
    // square at the baseline, 4px rounded data end
    el('path', {
      class: `mark s${d.slot}`,
      d: `M${x0},${by} H${x0 + w - r} Q${x0 + w},${by} ${x0 + w},${by + r} V${by + barH - r} Q${x0 + w},${by + barH} ${x0 + w - r},${by + barH} H${x0} Z`,
    }, g);
    text(g, x0 + w + 6, by + barH / 2 + 4, format(d.value), 'value');
    const hit = el('rect', { x: 0, y, width, height: rowH, class: 'hit' }, g);
    bindTip(hit, d.tipTitle || d.label, d.slot, d.tip || [[opts.valueLabel || 'value', format(d.value)]]);
  });
}

// ---- scatter -------------------------------------------------------------

/**
 * points: [{ x, y, slot, label, tip, tipTitle }]
 * opts: { xLog, xFormat, yFormat, xTitle, yTitle, yMin, yMax }
 */
export function scatter(container, points, opts = {}) {
  container.replaceChildren();
  points = points.filter((p) => p.x != null && p.y != null && p.x > 0);
  if (!points.length) {
    const p = document.createElement('div'); p.className = 'empty'; p.textContent = opts.empty || 'No results with recall for this selection yet.';
    container.appendChild(p);
    return;
  }
  const xFormat = opts.xFormat || fmt.ms;
  const yFormat = opts.yFormat || ((v) => v.toFixed(2));
  const width = Math.max(container.clientWidth, 320);
  const height = opts.height || 340;
  const left = 46, right = 24, top = 30, bottom = 44;
  const xs = points.map((p) => p.x), ys = points.map((p) => p.y);
  const x = opts.xLog ? logScale(Math.min(...xs), Math.max(...xs), left, width - right) : linearScale(0, Math.max(...xs), left, width - right);
  const yLo = opts.yMin ?? Math.max(0, Math.floor((Math.min(...ys) - 0.05) * 10) / 10);
  const y = linearScale(yLo, opts.yMax ?? 1, height - bottom, top, 5);

  const svg = el('svg', { viewBox: `0 0 ${width} ${height}`, role: 'img', 'aria-label': opts.title || 'scatter chart' }, container);
  for (const t of y.ticks) {
    const py = y(t);
    el('line', { x1: left, x2: width - right, y1: py, y2: py, class: 'gridline' }, svg);
    text(svg, left - 6, py + 4, yFormat(t), 'tick', { 'text-anchor': 'end' });
  }
  for (const t of x.ticks) {
    const px = x(t);
    if (px < left - 0.5 || px > width - right + 0.5) continue;
    el('line', { x1: px, x2: px, y1: top, y2: height - bottom, class: 'gridline' }, svg);
    text(svg, px, height - bottom + 16, xFormat(t), 'tick', { 'text-anchor': 'middle' });
  }
  el('line', { x1: left, x2: width - right, y1: height - bottom, y2: height - bottom, class: 'baseline' }, svg);
  if (opts.xTitle) text(svg, width - right, height - 6, opts.xTitle + (opts.xLog ? ' (log scale)' : ''), 'axis-title', { 'text-anchor': 'end' });
  if (opts.yTitle) text(svg, left - 6, 11, opts.yTitle, 'axis-title', { 'text-anchor': 'start' });

  // Optional 2px lines through a series' points (e.g. a parameter sweep), under the dots.
  for (const line of opts.lines || []) {
    const pts = line.points.filter((p) => p.x > 0 && p.y != null).map((p) => `${x(p.x)},${y(p.y)}`);
    if (pts.length > 1) el('polyline', { points: pts.join(' '), class: `line s${line.slot}` }, svg);
  }

  // Labels are selective: each one tries a few spots around its dot and is
  // dropped when none is free (the tooltip and the table view still carry it).
  const placed = [];
  const overlaps = (b) => placed.some((c) => b.x1 < c.x2 && b.x2 > c.x1 && b.y1 < c.y2 && b.y2 > c.y1);
  const dots = points.map((p) => ({ x1: x(p.x) - 6, x2: x(p.x) + 6, y1: y(p.y) - 6, y2: y(p.y) + 6 }));
  placed.push(...dots);
  const sorted = [...points].sort((a, b) => x(a.x) - x(b.x) || y(b.y) - y(a.y));
  const layer = el('g', {}, svg);
  for (const p of sorted) {
    const px = x(p.x), py = y(p.y);
    const g = el('g', { class: 'pt' }, layer);
    el('circle', { cx: px, cy: py, r: 5, class: `mark ring s${p.slot}` }, g);
    if (p.label) {
      const lw = p.label.length * 6.1;
      const spots = [
        [px + 9, py + 4, 'start'], [px - 9, py + 4, 'end'], [px, py - 10, 'middle'], [px, py + 17, 'middle'],
        [px + 9, py - 8, 'start'], [px + 9, py + 16, 'start'], [px - 9, py - 8, 'end'], [px - 9, py + 16, 'end'],
      ];
      for (const [lx, ly, anchor] of spots) {
        const x1 = anchor === 'start' ? lx : anchor === 'end' ? lx - lw : lx - lw / 2;
        const box = { x1, x2: x1 + lw, y1: ly - 10, y2: ly + 3 };
        if (box.x1 < left || box.x2 > width || box.y1 < 0 || box.y2 > height - bottom + 2 || overlaps(box)) continue;
        placed.push(box);
        text(g, lx, ly, p.label, 'ptlabel', { 'text-anchor': anchor });
        break;
      }
    }
    const hit = el('circle', { cx: px, cy: py, r: 12, class: 'hit' }, g);
    bindTip(hit, p.tipTitle || p.label, p.slot, p.tip || []);
  }
}

// ---- before/after dumbbell ----------------------------------------------

/**
 * One row per item, two dots on a shared (log) axis: "before" a hollow
 * neutral ring, "after" a filled dot in the item's series colour, joined by
 * a line. A missing side is simply not drawn.
 * items: [{ label, sub, before, after, slot, tip, tipTitle }]
 * opts: { format, axisTitle, title }
 */
export function dumbbell(container, items, opts = {}) {
  container.replaceChildren();
  items = items.filter((d) => (d.before ?? 0) > 0 || (d.after ?? 0) > 0);
  if (!items.length) {
    const p = document.createElement('div'); p.className = 'empty'; p.textContent = opts.empty || 'No results for this selection yet.';
    container.appendChild(p);
    return;
  }
  const format = opts.format || fmt.ms;
  const width = Math.max(container.clientWidth, 320);
  const labelW = Math.min(250, Math.max(150, width * 0.3));
  const rowH = 34, top = 6, axisH = 34, padR = 120;
  const height = top + items.length * rowH + axisH;
  const x0 = labelW + 8, x1 = width - padR;
  const values = items.flatMap((d) => [d.before, d.after]).filter((v) => v > 0);
  const x = logScale(Math.min(...values), Math.max(...values), x0, x1);
  const svg = el('svg', { viewBox: `0 0 ${width} ${height}`, role: 'img', 'aria-label': opts.title || 'before and after chart' }, container);
  const plotBottom = top + items.length * rowH;

  for (const t of x.ticks) {
    const px = x(t);
    el('line', { x1: px, x2: px, y1: top, y2: plotBottom, class: 'gridline' }, svg);
    text(svg, px, plotBottom + 16, format(t), 'tick', { 'text-anchor': 'middle' });
  }
  text(svg, x1, plotBottom + 31, (opts.axisTitle || '') + ' (log scale)', 'axis-title', { 'text-anchor': 'end' });

  items.forEach((d, i) => {
    const cy = top + i * rowH + rowH / 2;
    const g = el('g', { class: 'row' }, svg);
    text(g, 0, cy - 2, clip(d.label, labelW - 8, 6.4), 'rowlabel');
    if (d.sub) text(g, 0, cy + 11, clip(d.sub, labelW - 8, 5.9), 'rowsub');
    const bx = d.before > 0 ? x(d.before) : null;
    const ax = d.after > 0 ? x(d.after) : null;
    if (bx != null && ax != null) el('line', { x1: bx, x2: ax, y1: cy, y2: cy, class: 'connector' }, g);
    if (bx != null) el('circle', { cx: bx, cy, r: 5, class: 'mark before' }, g);
    if (ax != null) el('circle', { cx: ax, cy, r: 5, class: `mark ring s${d.slot}` }, g);
    // Both values at the right end of the row, older first.
    text(g, Math.max(ax ?? 0, bx ?? 0) + 10, cy + 4, (bx != null ? `${format(d.before)} → ` : '') + (ax != null ? format(d.after) : ''), 'value');
    const hit = el('rect', { x: 0, y: cy - rowH / 2, width, height: rowH, class: 'hit' }, g);
    bindTip(hit, d.tipTitle || d.label, d.slot, d.tip || []);
  });
}

// Re-render on resize (charts size themselves to their container).
export function responsive(render) {
  render();
  let raf;
  window.addEventListener('resize', () => { cancelAnimationFrame(raf); raf = requestAnimationFrame(render); });
}
