/* Health Check – HCImpact: Habit Lab impact map. Rows = lifestyle tags, columns = outcomes; each cell is a bubble:
 * size = effect size, colour + icon = better / worse (polarity aware, colour-blind safe), fill = confidence (solid / light / hatched).
 * Tooltip with plain text, click a tag for the detail panel (confidence interval bars + optional before/after strip charts).
 * Plain SVG/HTML + CSS, no dependencies. Pure helpers exported (HCImpact._pure). Docs: docs/dev/analytics-ui.md */
(function (root) {
  'use strict';
  var NS = 'http://www.w3.org/2000/svg';
  var uidN = 0;
  var OUTCOMES = [
    { key: 'sleep', alias: ['sleep_duration', 'sleep_min', 'duration', 'sleep_minutes'], unit: 'min', dec: 0 },
    { key: 'deep', alias: ['deep_sleep', 'deep_min', 'deep_minutes'], unit: 'min', dec: 0 },
    { key: 'hrv', alias: ['hrv_ms', 'rmssd'], unit: 'ms', dec: 1 },
    { key: 'rhr', alias: ['resting_hr', 'resting_heart_rate', 'resting_pulse'], unit: 'bpm', dec: 1 },
    { key: 'steps', alias: ['step_count'], unit: '', dec: 0 },
    { key: 'energy', alias: ['energy_score', 'energy_level', 'readiness'], unit: '', dec: 1 }
  ];
  var STRENGTH_W = { clear: 1, likely: 0.55, unclear: 0.12 };
  var PCT_CAP = 25; // |deltaPct| at which a bubble reaches full size

  /* ---------------- pure helpers ---------------- */
  function clamp(v, lo, hi) { return Math.max(lo, Math.min(hi, v)); }
  function canonOutcome(k) {
    k = String(k || '').toLowerCase();
    for (var i = 0; i < OUTCOMES.length; i++) { if (OUTCOMES[i].key === k || OUTCOMES[i].alias.indexOf(k) >= 0) { return OUTCOMES[i].key; } }
    return k;
  }
  function outcomeInfo(k) { for (var i = 0; i < OUTCOMES.length; i++) { if (OUTCOMES[i].key === k) { return OUTCOMES[i]; } } return { key: k, unit: '', dec: 1 }; }
  function normStrength(s) { return s === 'clear' || s === 'likely' ? s : 'unclear'; }
  function normDirection(d) { return d === 'better' || d === 'worse' ? d : 'neutral'; }
  function magnitude(f) { var p = Math.abs(Number(f.deltaPct)); return isFinite(p) ? p : 0; }
  /* bubble radius in px: square-root scale so small effects stay visible, capped */
  function bubbleRadius(pct, maxR, minR) {
    maxR = maxR || 17; minR = minR === undefined ? 4 : minR;
    var k = clamp(Math.abs(Number(pct)) / PCT_CAP, 0, 1);
    return isFinite(k) ? minR + (maxR - minR) * Math.sqrt(k) : minR;
  }
  /* visual class of a finding: {dir, strength, cls, icon} - unclear findings never claim a direction icon */
  function cellKind(f) {
    var dir = normDirection(f.direction), st = normStrength(f.strength);
    return { dir: dir, strength: st, cls: 'hc-lab-b-' + dir + ' hc-lab-s-' + st, icon: st === 'unclear' || dir === 'neutral' ? 'none' : dir === 'better' ? 'check' : 'cross' };
  }
  function normalizeFinding(f) {
    if (!f || !f.tag) { return null; }
    var ci = Array.isArray(f.ci) && f.ci.length === 2 ? [Number(f.ci[0]), Number(f.ci[1])] : null;
    return { tag: String(f.tag), outcome: canonOutcome(f.outcome), nTag: Number(f.nTag) || 0, nOther: Number(f.nOther) || 0, delta: Number(f.delta) || 0, deltaPct: f.deltaPct === null || f.deltaPct === undefined ? null : Number(f.deltaPct),
      ci: ci && isFinite(ci[0]) && isFinite(ci[1]) ? ci : null, p: f.p, q: f.q, strength: normStrength(f.strength), direction: normDirection(f.direction) };
  }
  function rowScore(list) { return list.reduce(function (a, f) { return a + (STRENGTH_W[f.strength] || 0) * magnitude(f); }, 0); }
  /* findings -> {columns, rows:[{tag, cells:{outcome:finding}, list, score, nMax}]} sorted by strongest evidence first */
  function buildMatrix(findings) {
    var rows = {}, order = [], extra = [];
    (findings || []).map(normalizeFinding).forEach(function (f) {
      if (!f) { return; }
      var r = rows[f.tag] || (rows[f.tag] = { tag: f.tag, cells: {}, list: [] });
      if (!r.cells[f.outcome] || (STRENGTH_W[f.strength] * magnitude(f)) > (STRENGTH_W[r.cells[f.outcome].strength] * magnitude(r.cells[f.outcome]))) { r.cells[f.outcome] = f; }
      if (OUTCOMES.every(function (o) { return o.key !== f.outcome; }) && extra.indexOf(f.outcome) < 0) { extra.push(f.outcome); }
      if (order.indexOf(f.tag) < 0) { order.push(f.tag); }
    });
    var out = order.map(function (tag) { var r = rows[tag]; r.list = Object.keys(r.cells).map(function (k) { return r.cells[k]; }); r.score = rowScore(r.list); r.nMax = Math.max.apply(null, r.list.map(function (f) { return f.nTag; })); return r; });
    out.sort(function (a, b) { return b.score - a.score || (a.tag < b.tag ? -1 : 1); });
    return { columns: OUTCOMES.map(function (o) { return o.key; }).concat(extra), rows: out };
  }
  function layout(width) {
    var tagW = width < 400 ? 92 : width < 560 ? 108 : 140, n = 6;
    var cell = clamp((width - tagW) / n, 36, 66);
    return { tagW: tagW, cell: Math.floor(cell), maxR: Math.floor(cell / 2) - 4 };
  }
  function trimNum(v, dec, locale) {
    try { return new Intl.NumberFormat(locale || undefined, { maximumFractionDigits: dec, minimumFractionDigits: 0 }).format(v); } catch (e) { return String(Math.round(v * Math.pow(10, dec)) / Math.pow(10, dec)); }
  }
  function signed(v, dec, locale) { return (v > 0 ? '+' : v < 0 ? '−' : '±') + trimNum(Math.abs(v), dec, locale); }
  function fmtDelta(outcome, v, locale) {
    var o = outcomeInfo(outcome), s = signed(v, o.dec, locale);
    return o.unit ? s + ' ' + o.unit : s;
  }
  function fmtPct(p, locale) { return p === null || p === undefined || !isFinite(p) ? '' : signed(p, 1, locale) + ' %'; }
  /* tooltip as [{key, params}] so the texts come from the translation function; the last line is always the causality disclaimer */
  function tooltipLines(f, opts) {
    opts = opts || {}; var loc = opts.locale;
    var lines = [
      { key: 'imp_tip_title', params: { tag: opts.tagLabel || f.tag, outcome: opts.outcomeLabel || f.outcome } },
      { key: 'imp_dir_' + f.direction, params: { delta: fmtDelta(f.outcome, f.delta, loc), pct: fmtPct(f.deltaPct, loc) }, effect: true },
      { key: 'imp_tip_days', params: { nTag: f.nTag, nOther: f.nOther } },
      { key: 'imp_conf_' + f.strength, params: {} }
    ];
    if (f.ci) { lines.push({ key: 'imp_tip_ci', params: { lo: fmtDelta(f.outcome, f.ci[0], loc), hi: fmtDelta(f.outcome, f.ci[1], loc) } }); }
    lines.push({ key: 'imp_tip_obs', params: {} });
    return lines;
  }
  /* strip chart scale: points [{date, value, tagged}] -> {min,max,meanTag,meanOther,xs:[0..1]} */
  function stripStats(pts) {
    var v = pts.filter(function (p) { return isFinite(p.value); });
    if (!v.length) { return null; }
    var lo = Math.min.apply(null, v.map(function (p) { return p.value; })), hi = Math.max.apply(null, v.map(function (p) { return p.value; }));
    if (hi === lo) { hi += 1; lo -= 1; }
    var avg = function (a) { return a.length ? a.reduce(function (s, p) { return s + p.value; }, 0) / a.length : null; };
    return { min: lo, max: hi, meanTag: avg(v.filter(function (p) { return p.tagged; })), meanOther: avg(v.filter(function (p) { return !p.tagged; })), n: v.length };
  }
  /* CI bar geometry in a 0..100 box centred on zero */
  function ciGeometry(f) {
    var lo = f.ci ? f.ci[0] : f.delta, hi = f.ci ? f.ci[1] : f.delta, m = Math.max(Math.abs(lo), Math.abs(hi), Math.abs(f.delta)) * 1.2 || 1;
    var x = function (v) { return 50 + v / m * 50; };
    return { zero: 50, lo: x(lo), hi: x(hi), val: x(f.delta) };
  }
  function prettify(tag) { return String(tag).replace(/[_-]+/g, ' ').replace(/^./, function (c) { return c.toUpperCase(); }); }

  /* ---------------- DOM helpers ---------------- */
  function S(tag, attrs, kids) {
    var el = root.document.createElementNS(NS, tag);
    if (attrs) { Object.keys(attrs).forEach(function (k) { var v = attrs[k]; if (v === null || v === undefined || v === false) { return; } if (k === 'text') { el.textContent = String(v); } else { el.setAttribute(k, String(v)); } }); }
    (kids || []).forEach(function (c) { if (c) { el.appendChild(c); } });
    return el;
  }
  function H(tag, cls, text, kids, attrs) {
    var el = root.document.createElement(tag);
    if (cls) { el.className = cls; }
    if (text !== undefined && text !== null) { el.textContent = String(text); }
    if (attrs) { Object.keys(attrs).forEach(function (k) { if (attrs[k] !== null && attrs[k] !== undefined && attrs[k] !== false) { el.setAttribute(k, String(attrs[k])); } }); }
    (kids || []).forEach(function (c) { if (c) { el.appendChild(typeof c === 'string' ? root.document.createTextNode(c) : c); } });
    return el;
  }
  function reduced(opts) {
    if (opts && typeof opts.reducedMotion === 'boolean') { return opts.reducedMotion; }
    try { return root.matchMedia('(prefers-reduced-motion: reduce)').matches; } catch (e) { return false; }
  }
  var ICON = { check: 'M-5 0.5 L-1.6 4 L5.2 -3.6', cross: 'M-4 -4 L4 4 M4 -4 L-4 4' };
  var OUT_ICON = {
    sleep: 'M-1.5 -6 A6.5 6.5 0 1 0 6 3 A5.2 5.2 0 0 1 -1.5 -6 Z',
    deep: 'M-7 -2 Q-3.5 -6 0 -2 T7 -2 M-7 3 Q-3.5 -1 0 3 T7 3',
    hrv: 'M-8 0 H-4 L-2 -5 L1 5 L3 0 H8',
    rhr: 'M0 6 C-8 0 -7 -6 -3 -6 C-1 -6 0 -4.5 0 -4 C0 -4.5 1 -6 3 -6 C7 -6 8 0 0 6 Z',
    steps: 'M-5 5 L-5 1 L-2 -1 L-2 -6 L2 -6 L2 -1 L5 1 L5 5 Z',
    energy: 'M2 -7 L-4 1 H0 L-2 7 L5 -2 H1 Z'
  };

  /* ---------------- widget ---------------- */
  function mount(el, opts) {
    opts = opts || {};
    var t = typeof opts.t === 'function' ? opts.t : function (k) { return k; };
    var uid = 'hci' + (++uidN), host = H('div', 'hc-lab hc-lab-impact'), tip = H('div', 'hc-lab-tip', null, null, { role: 'tooltip', id: uid + 'tip', hidden: '' });
    var rendered = false, data = [], extra = {}, expanded = null, showAll = false, destroyed = false, tipFor = null, lastW = 0, ro = null, rafId = 0;
    el.appendChild(host);

    function outLabel(k, long) { var key = 'imp_o' + (long ? 'l' : '') + '_' + k, s = t(key); return s === key ? (long ? t('imp_o_' + k) : prettify(k)) : s; }
    function tagLabel(tag) { return typeof opts.tagLabel === 'function' ? opts.tagLabel(tag) : prettify(tag); }
    function tx(line) { return t(line.key, line.params); }
    function cellText(f) { return tooltipLines(f, { tagLabel: tagLabel(f.tag), outcomeLabel: outLabel(f.outcome, true), locale: opts.locale }).map(tx).join('. '); }

    function showTip(btn, f) {
      tipFor = btn;
      while (tip.firstChild) { tip.removeChild(tip.firstChild); }
      tooltipLines(f, { tagLabel: tagLabel(f.tag), outcomeLabel: outLabel(f.outcome, true), locale: opts.locale }).forEach(function (l, i) {
        tip.appendChild(H('div', i === 0 ? 'hc-lab-tip-t' : l.effect ? 'hc-lab-tip-e hc-lab-tip-' + f.direction : l.key === 'imp_tip_obs' ? 'hc-lab-tip-o' : 'hc-lab-tip-l', tx(l)));
      });
      tip.removeAttribute('hidden');
      var hr = host.getBoundingClientRect(), br = btn.getBoundingClientRect(), tw = tip.offsetWidth, th = tip.offsetHeight;
      var x = clamp(br.left - hr.left + br.width / 2 - tw / 2, 4, Math.max(4, hr.width - tw - 4));
      var y = br.top - hr.top - th - 8; if (y < 0) { y = br.bottom - hr.top + 8; }
      tip.style.transform = 'translate(' + Math.round(x) + 'px,' + Math.round(y) + 'px)';
      tip.classList.add('hc-lab-tip-on');
    }
    function hideTip() { tipFor = null; tip.classList.remove('hc-lab-tip-on'); tip.setAttribute('hidden', ''); }

    function bubbleSvg(f, size, maxR, idx, rm) {
      var k = cellKind(f), c = size / 2, r = bubbleRadius(f.deltaPct === null ? 0 : f.deltaPct, maxR);
      var svg = S('svg', { viewBox: '0 0 ' + size + ' ' + size, class: 'hc-lab-cellsvg', 'aria-hidden': 'true', focusable: 'false' });
      var g = S('g', { class: 'hc-lab-bubble ' + k.cls, style: '--i:' + idx + ';transform-origin:' + c + 'px ' + c + 'px' });
      if (k.strength === 'unclear') {
        g.appendChild(S('circle', { cx: c, cy: c, r: r, fill: 'url(#' + uid + '-h-' + k.dir + ')', class: 'hc-lab-bfill' }));
        g.appendChild(S('circle', { cx: c, cy: c, r: r, class: 'hc-lab-bring', fill: 'none' }));
      } else {
        g.appendChild(S('circle', { cx: c, cy: c, r: r, class: 'hc-lab-bfill' }));
        g.appendChild(S('circle', { cx: c, cy: c, r: r, class: 'hc-lab-bring', fill: 'none' }));
        if (k.icon !== 'none' && r >= 8) { g.appendChild(S('path', { d: ICON[k.icon], transform: 'translate(' + c + ' ' + c + ') scale(' + f1(clamp(r / 12, 0.7, 1.15)) + ')', class: 'hc-lab-bicon', fill: 'none', 'stroke-width': 2.2, 'stroke-linecap': 'round', 'stroke-linejoin': 'round' })); }
      }
      svg.appendChild(g);
      void rm;
      return svg;
    }
    function f1(n) { return Math.round(n * 100) / 100; }

    function defsSvg() {
      var s = S('svg', { width: 0, height: 0, class: 'hc-lab-defs', 'aria-hidden': 'true', focusable: 'false' }), d = S('defs');
      ['better', 'worse', 'neutral'].forEach(function (dir) {
        d.appendChild(S('pattern', { id: uid + '-h-' + dir, width: 5, height: 5, patternUnits: 'userSpaceOnUse', patternTransform: 'rotate(45)' }, [S('line', { x1: 0, y1: 0, x2: 0, y2: 5, class: 'hc-lab-hatch hc-lab-hatch-' + dir, 'stroke-width': 1.7 })]));
      });
      s.appendChild(d); return s;
    }

    function legend() {
      var items = [['better', 'check', 'imp_legend_better', 'clear'], ['worse', 'cross', 'imp_legend_worse', 'clear'], ['neutral', 'none', 'imp_legend_unclear', 'unclear']];
      var ul = H('ul', 'hc-lab-legend');
      items.forEach(function (x) {
        var svg = S('svg', { viewBox: '0 0 22 22', width: 22, height: 22, 'aria-hidden': 'true', class: 'hc-lab-legsvg' }), g = S('g', { class: 'hc-lab-bubble hc-lab-b-' + x[0] + ' hc-lab-s-' + x[3], style: 'animation:none' });
        g.appendChild(S('circle', { cx: 11, cy: 11, r: 9, class: 'hc-lab-bfill', fill: x[3] === 'unclear' ? 'url(#' + uid + '-h-neutral)' : null })); g.appendChild(S('circle', { cx: 11, cy: 11, r: 9, class: 'hc-lab-bring', fill: 'none' }));
        if (x[1] !== 'none') { g.appendChild(S('path', { d: ICON[x[1]], transform: 'translate(11 11) scale(.7)', class: 'hc-lab-bicon', fill: 'none', 'stroke-width': 2.4, 'stroke-linecap': 'round', 'stroke-linejoin': 'round' })); }
        svg.appendChild(g); ul.appendChild(H('li', '', null, [svg, H('span', '', t(x[2]))]));
      });
      ul.appendChild(H('li', 'hc-lab-leg-size', null, [H('span', 'hc-lab-leg-dots', null, [H('i'), H('i'), H('i')]), H('span', '', t('imp_legend_size'))]));
      return ul;
    }

    function detail(row) {
      var wrap = H('div', 'hc-lab-detail-in');
      var list = row.list.slice().sort(function (a, b) { return (STRENGTH_W[b.strength] * magnitude(b)) - (STRENGTH_W[a.strength] * magnitude(a)); });
      list.forEach(function (f) {
        var g = ciGeometry(f), k = cellKind(f), line = H('div', 'hc-lab-drow');
        line.appendChild(H('div', 'hc-lab-drow-h', null, [H('strong', '', outLabel(f.outcome, true)), H('span', 'hc-lab-tip-' + f.direction + ' hc-lab-drow-v', t('imp_dir_' + f.direction, { delta: fmtDelta(f.outcome, f.delta, opts.locale), pct: fmtPct(f.deltaPct, opts.locale) }))]));
        var svg = S('svg', { viewBox: '0 0 100 14', preserveAspectRatio: 'none', class: 'hc-lab-ci', role: 'img', 'aria-label': t('imp_tip_ci', f.ci ? { lo: fmtDelta(f.outcome, f.ci[0], opts.locale), hi: fmtDelta(f.outcome, f.ci[1], opts.locale) } : { lo: '', hi: '' }) });
        svg.appendChild(S('line', { x1: 0, y1: 7, x2: 100, y2: 7, class: 'hc-lab-ci-axis', 'vector-effect': 'non-scaling-stroke' }));
        svg.appendChild(S('line', { x1: 50, y1: 1, x2: 50, y2: 13, class: 'hc-lab-ci-zero', 'vector-effect': 'non-scaling-stroke' }));
        svg.appendChild(S('rect', { x: Math.min(g.zero, g.val), y: 4, width: Math.abs(g.val - g.zero), height: 6, class: 'hc-lab-ci-bar hc-lab-b-' + k.dir + ' hc-lab-s-' + k.strength }));
        if (f.ci) { svg.appendChild(S('line', { x1: g.lo, x2: g.hi, y1: 7, y2: 7, class: 'hc-lab-ci-whisk', 'stroke-width': 2, 'vector-effect': 'non-scaling-stroke' })); }
        line.appendChild(svg);
        line.appendChild(H('div', 'hc-lab-drow-f hc-lab-muted', t('imp_tip_days', { nTag: f.nTag, nOther: f.nOther }) + ' · ' + t('imp_conf_' + f.strength)));
        var ser = extra.series && extra.series[row.tag] && extra.series[row.tag][f.outcome];
        if (ser && ser.length) { line.appendChild(strip(ser, f, row.tag)); }
        wrap.appendChild(line);
      });
      wrap.appendChild(H('p', 'hc-lab-muted hc-lab-small hc-lab-obs', t('imp_tip_obs')));
      return wrap;
    }
    /* before/after strip chart: one dot per day, days with the habit filled, other days hollow, two mean lines */
    function strip(points, f) {
      var st = stripStats(points), W = 300, Hh = 64, pl = 6, pr = 6, pt = 8, pb = 8, k = cellKind(f);
      var box = H('figure', 'hc-lab-strip');
      box.appendChild(H('figcaption', 'hc-lab-small hc-lab-muted', t('imp_strip_title', { tag: tagLabel(f.tag) })));
      if (!st) { return box; }
      var svg = S('svg', { viewBox: '0 0 ' + W + ' ' + Hh, class: 'hc-lab-stripsvg', role: 'img', 'aria-label': t('imp_strip_title', { tag: tagLabel(f.tag) }) });
      var xs = function (i) { return pl + (W - pl - pr) * (points.length < 2 ? 0.5 : i / (points.length - 1)); }, ys = function (v) { return Hh - pb - (Hh - pt - pb) * (v - st.min) / (st.max - st.min); };
      [['meanOther', 'hc-lab-mean-other'], ['meanTag', 'hc-lab-mean-tag hc-lab-b-' + k.dir]].forEach(function (m) {
        if (st[m[0]] !== null) { svg.appendChild(S('line', { x1: pl, x2: W - pr, y1: ys(st[m[0]]), y2: ys(st[m[0]]), class: 'hc-lab-mean ' + m[1] })); }
      });
      points.forEach(function (p, i) {
        if (!isFinite(p.value)) { return; }
        svg.appendChild(S('circle', { cx: f1(xs(i)), cy: f1(ys(p.value)), r: p.tagged ? 3.4 : 2.6, class: p.tagged ? 'hc-lab-sdot hc-lab-sdot-tag hc-lab-b-' + k.dir : 'hc-lab-sdot hc-lab-sdot-other', style: '--i:' + Math.min(i, 40) }, [S('title', { text: (p.date || '') + ' ' + trimNum(p.value, 1, opts.locale) })]));
      });
      box.appendChild(svg);
      box.appendChild(H('div', 'hc-lab-strip-leg hc-lab-small', null, [H('span', '', null, [H('i', 'hc-lab-sw hc-lab-sw-with hc-lab-b-' + k.dir), t('imp_strip_with')]), H('span', '', null, [H('i', 'hc-lab-sw hc-lab-sw-without'), t('imp_strip_without')])]));
      return box;
    }

    function render() {
      if (destroyed) { return; }
      hideTip();
      var rm = reduced(opts), M = buildMatrix(data), w = host.clientWidth || el.clientWidth || 360, L = layout(w);
      lastW = w;
      while (host.firstChild) { host.removeChild(host.firstChild); }
      host.style.setProperty('--cols', M.columns.length); host.style.setProperty('--hc-tagw', L.tagW + 'px'); host.style.setProperty('--hc-cell', L.cell + 'px');
      host.classList.toggle('hc-lab-in', true); host.classList.toggle('hc-lab-still', rendered); rendered = true;
      host.appendChild(defsSvg());
      if (!M.rows.length) {
        host.setAttribute('data-state', 'empty');
        var ill = S('svg', { viewBox: '0 0 220 120', class: 'hc-lab-empty-svg', 'aria-hidden': 'true' });
        for (var r = 0; r < 3; r++) { for (var c = 0; c < 5; c++) { ill.appendChild(S('circle', { cx: 30 + c * 40, cy: 24 + r * 36, r: (r * 5 + c) % 3 === 0 ? 11 : (r + c) % 2 ? 6 : 8, class: 'hc-lab-ghost', style: '--i:' + (r * 5 + c) })); } }
        ill.appendChild(S('circle', { cx: 150, cy: 72, r: 20, class: 'hc-lab-lens', fill: 'none', 'stroke-width': 3 })); ill.appendChild(S('line', { x1: 164, y1: 86, x2: 182, y2: 106, class: 'hc-lab-lens', 'stroke-width': 4, 'stroke-linecap': 'round' }));
        host.appendChild(H('div', 'hc-lab-empty', null, [ill, H('strong', '', t('imp_empty_title')), H('p', 'hc-lab-muted', t('imp_empty_text'))]));
        host.appendChild(tip); return;
      }
      host.setAttribute('data-state', 'ready');
      var table = H('div', 'hc-lab-matrix', null, null, { role: 'table', 'aria-label': t('imp_title') });
      var head = H('div', 'hc-lab-mrow hc-lab-mhead', null, null, { role: 'row' });
      head.appendChild(H('div', 'hc-lab-mcorner', '', null, { role: 'columnheader' }));
      M.columns.forEach(function (k) {
        var svg = S('svg', { viewBox: '-9 -9 18 18', class: 'hc-lab-oicon', 'aria-hidden': 'true', focusable: 'false' }, [S('path', { d: OUT_ICON[k] || 'M-4 0 H4', fill: 'none', 'stroke-width': 1.6, 'stroke-linecap': 'round', 'stroke-linejoin': 'round' })]);
        head.appendChild(H('div', 'hc-lab-mcol', null, [svg, H('span', '', outLabel(k))], { role: 'columnheader' }));
      });
      table.appendChild(head);
      var limit = opts.maxRows || 8, rows = showAll ? M.rows : M.rows.slice(0, limit), idx = 0;
      rows.forEach(function (row) {
        var open = expanded === row.tag, rid = uid + '-d-' + idx;
        var line = H('div', 'hc-lab-mrow' + (open ? ' hc-lab-open' : ''), null, null, { role: 'row' });
        var tb = H('button', 'hc-lab-tagbtn', null, null, { type: 'button', 'aria-expanded': open ? 'true' : 'false', 'aria-controls': rid, 'aria-label': t('imp_expand_aria', { tag: tagLabel(row.tag) }) });
        tb.appendChild(H('span', 'hc-lab-tagtxt', null, [H('strong', '', tagLabel(row.tag)), H('small', 'hc-lab-muted', t('imp_n', { n: row.nMax }))]));
        tb.appendChild(S('svg', { viewBox: '0 0 10 10', class: 'hc-lab-chev', 'aria-hidden': 'true', width: 10, height: 10 }, [S('path', { d: 'M2 3.5 L5 6.5 L8 3.5', fill: 'none', 'stroke-width': 1.6, 'stroke-linecap': 'round', 'stroke-linejoin': 'round' })]));
        tb.addEventListener('click', function () {
          expanded = expanded === row.tag ? null : row.tag;
          if (expanded && typeof opts.onSelect === 'function') {
            try { opts.onSelect(row.tag, { findings: row.list.slice(), setSeries: function (outcome, pts) { extra.series = extra.series || {}; (extra.series[row.tag] = extra.series[row.tag] || {})[outcome] = pts; if (expanded === row.tag) { render(); } } }); } catch (e) { /* host callback must not break the widget */ }
          }
          render();
          var again = host.querySelector('[data-tag="' + CSS_escape(row.tag) + '"]'); if (again) { again.focus(); }
        });
        tb.setAttribute('data-tag', row.tag);
        var rh = H('div', 'hc-lab-mrowhead', null, [tb], { role: 'rowheader' });
        line.appendChild(rh);
        M.columns.forEach(function (k) {
          var f = row.cells[k], cell = H('div', 'hc-lab-mcell', null, null, { role: 'cell' });
          if (!f) { cell.appendChild(H('span', 'hc-lab-nodata', '·')); line.appendChild(cell); return; }
          var btn = H('button', 'hc-lab-cellbtn', null, [bubbleSvg(f, L.cell, L.maxR, idx * 6 + M.columns.indexOf(k), rm)], { type: 'button', 'aria-label': cellText(f), 'aria-describedby': uid + 'tip' });
          btn.addEventListener('pointerenter', function (e) { if (e.pointerType !== 'touch') { showTip(btn, f); } });
          btn.addEventListener('pointerleave', function () { if (tipFor === btn) { hideTip(); } });
          btn.addEventListener('focus', function () { showTip(btn, f); });
          btn.addEventListener('blur', function () { if (tipFor === btn) { hideTip(); } });
          btn.addEventListener('click', function () { if (tipFor === btn && tip.classList.contains('hc-lab-tip-on') && btn.getAttribute('data-tapped') === '1') { btn.removeAttribute('data-tapped'); hideTip(); } else { btn.setAttribute('data-tapped', '1'); showTip(btn, f); } });
          cell.appendChild(btn); line.appendChild(cell);
        });
        table.appendChild(line);
        var dp = H('div', 'hc-lab-detail' + (open ? ' hc-lab-detail-open' : ''), null, open ? [detail(row)] : [], { id: rid, role: 'region', 'aria-label': tagLabel(row.tag) });
        if (!open) { dp.setAttribute('aria-hidden', 'true'); }
        table.appendChild(dp);
        idx++;
      });
      host.appendChild(table);
      if (M.rows.length > limit) {
        host.appendChild(H('button', 'hc-lab-more', showAll ? t('imp_less') : t('imp_more', { n: M.rows.length }), null, { type: 'button' }));
        host.lastChild.addEventListener('click', function () { showAll = !showAll; render(); });
      }
      host.appendChild(legend());
      host.appendChild(H('p', 'hc-lab-muted hc-lab-small hc-lab-obs', t('imp_tip_obs')));
      host.appendChild(tip);
    }
    function CSS_escape(s) { return String(s).replace(/["\\]/g, '\\$&'); }
    host.addEventListener('keydown', function (e) { if (e.key === 'Escape') { hideTip(); } });
    root.document.addEventListener('pointerdown', onDocDown);
    function onDocDown(e) { if (tipFor && !host.contains(e.target)) { hideTip(); } }
    if (typeof root.ResizeObserver === 'function') {
      ro = new root.ResizeObserver(function () { if (destroyed) { return; } var w = host.clientWidth; if (Math.abs(w - lastW) > 24 && w > 0) { root.cancelAnimationFrame(rafId); rafId = root.requestAnimationFrame(render); } });
      ro.observe(host);
    }
    render();
    return {
      set: function (findings, more) { data = findings || []; extra = more || extra || {}; if (more === null) { extra = {}; } render(); },
      destroy: function () { destroyed = true; if (ro) { ro.disconnect(); } root.cancelAnimationFrame(rafId); root.document.removeEventListener('pointerdown', onDocDown); if (host.parentNode) { host.parentNode.removeChild(host); } }
    };
  }

  var api = { mount: mount, _pure: { canonOutcome: canonOutcome, bubbleRadius: bubbleRadius, cellKind: cellKind, normalizeFinding: normalizeFinding, rowScore: rowScore, buildMatrix: buildMatrix, layout: layout,
    tooltipLines: tooltipLines, fmtDelta: fmtDelta, stripStats: stripStats, ciGeometry: ciGeometry, prettify: prettify, OUTCOMES: OUTCOMES } };
  root.HCImpact = api;
  if (typeof module === 'object' && module.exports) { module.exports = api; }
})(typeof window !== 'undefined' ? window : typeof self !== 'undefined' ? self : this);
