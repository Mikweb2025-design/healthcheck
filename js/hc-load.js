/* Health Check – HCLoad: readiness dial, fitness-fatigue-form chart (30/60/90 d window with brush and hover crosshair),
 * ACWR gauge and weekly load bars. Plain SVG + CSS, no dependencies. Pure helpers exported (HCLoad._pure).
 * Docs: docs/dev/analytics-ui.md */
(function (root) {
  'use strict';
  var NS = 'http://www.w3.org/2000/svg';
  var uidN = 0;

  /* ---------------- pure helpers ---------------- */
  function clamp(v, lo, hi) { return Math.max(lo, Math.min(hi, v)); }
  function mod(a, n) { return ((a % n) + n) % n; }
  function easeOutCubic(t) { t = clamp(t, 0, 1); return 1 - Math.pow(1 - t, 3); }
  function easeInOutCubic(t) { t = clamp(t, 0, 1); return t < 0.5 ? 4 * t * t * t : 1 - Math.pow(-2 * t + 2, 3) / 2; }
  function f1(n) { return (Math.round(n * 100) / 100).toString(); }
  function polar(cx, cy, r, ang) { var a = ang * Math.PI / 180; return [cx + r * Math.sin(a), cy - r * Math.cos(a)]; } // 0 = top, clockwise
  function arcPath(cx, cy, r, a0, a1) {
    var span = a1 - a0; if (span < 0.01) { span = 0.01; }
    var s = polar(cx, cy, r, a0), e = polar(cx, cy, r, a0 + span);
    return 'M' + f1(s[0]) + ' ' + f1(s[1]) + ' A' + r + ' ' + r + ' 0 ' + (span > 180 ? 1 : 0) + ' 1 ' + f1(e[0]) + ' ' + f1(e[1]);
  }
  /* readiness 0..100 -> band */
  function readinessBand(score) { return score === null || score === undefined || isNaN(score) ? null : score < 40 ? 'low' : score < 60 ? 'moderate' : score < 80 ? 'good' : 'peak'; }
  var DIAL_START = 225, DIAL_SPAN = 270; // degrees from the top, clockwise: gap of 90 degrees at the bottom
  function readinessAngle(score) { return DIAL_START + DIAL_SPAN * clamp(score, 0, 100) / 100; }
  /* ACWR value -> band (sweet spot 0.8 .. 1.3, caution up to 1.5) */
  function acwrBand(v) { return v === null || v === undefined || isNaN(v) ? null : v < 0.8 ? 'low' : v <= 1.3 ? 'safe' : v <= 1.5 ? 'caution' : 'high'; }
  var ACWR_MAX = 2;
  /* needle angle: -90 (left) .. +90 (right) from the top */
  function acwrAngle(v) { return -90 + 180 * clamp(v / ACWR_MAX, 0, 1); }
  var ACWR_ZONES = [['low', 0, 0.8], ['safe', 0.8, 1.3], ['caution', 1.3, 1.5], ['high', 1.5, 2]];
  function formState(v) { return v === null || v === undefined || isNaN(v) ? null : v > 5 ? 'fresh' : v < -10 ? 'tired' : 'neutral'; }
  function confidenceLevel(c) {
    if (c === 'low' || c === 'medium' || c === 'high') { return c; }
    if (c === null || c === undefined || c === '') { return null; }
    c = Number(c); return isNaN(c) ? null : c < 0.4 ? 'low' : c < 0.7 ? 'medium' : 'high';
  }
  /* Fritsch-Carlson monotone cubic: smooth, no overshoot above/below the data */
  function monotonePath(pts) {
    var n = pts.length; if (!n) { return ''; }
    var d = 'M' + f1(pts[0][0]) + ' ' + f1(pts[0][1]);
    if (n === 1) { return d; }
    if (n === 2) { return d + ' L' + f1(pts[1][0]) + ' ' + f1(pts[1][1]); }
    var dx = [], dy = [], m = [], i;
    for (i = 0; i < n - 1; i++) { dx[i] = pts[i + 1][0] - pts[i][0]; dy[i] = pts[i + 1][1] - pts[i][1]; m[i] = dx[i] === 0 ? 0 : dy[i] / dx[i]; }
    var tg = [m[0]];
    for (i = 1; i < n - 1; i++) { tg[i] = m[i - 1] * m[i] <= 0 ? 0 : (m[i - 1] + m[i]) / 2; }
    tg[n - 1] = m[n - 2];
    for (i = 0; i < n - 1; i++) {
      if (m[i] === 0) { tg[i] = 0; tg[i + 1] = 0; continue; }
      var a = tg[i] / m[i], b = tg[i + 1] / m[i], s = a * a + b * b;
      if (s > 9) { var k = 3 / Math.sqrt(s); tg[i] = k * a * m[i]; tg[i + 1] = k * b * m[i]; }
    }
    for (i = 0; i < n - 1; i++) {
      d += ' C' + f1(pts[i][0] + dx[i] / 3) + ' ' + f1(pts[i][1] + tg[i] * dx[i] / 3) + ' ' + f1(pts[i + 1][0] - dx[i] / 3) + ' ' + f1(pts[i + 1][1] - tg[i + 1] * dx[i] / 3) + ' ' + f1(pts[i + 1][0]) + ' ' + f1(pts[i + 1][1]);
    }
    return d;
  }
  /* "nice" axis ticks */
  function niceTicks(lo, hi, count) {
    count = count || 4;
    if (hi <= lo) { hi = lo + 1; }
    var raw = (hi - lo) / count, mag = Math.pow(10, Math.floor(Math.log(raw) / Math.LN10)), nrm = raw / mag;
    var step = (nrm < 1.5 ? 1 : nrm < 3 ? 2 : nrm < 7 ? 5 : 10) * mag, out = [];
    for (var v = Math.ceil(lo / step) * step; v <= hi + step * 1e-6; v += step) { out.push(Math.round(v / step) * step); }
    return out;
  }
  /* visible window [start,end] (float indices) for a length in days ending at index `end` */
  function windowFor(total, len, end) {
    if (total < 2) { return { start: 0, end: Math.max(1, total - 1) }; }
    len = clamp(Math.round(len), 2, total); end = clamp(end === undefined ? total - 1 : end, len - 1, total - 1);
    return { start: end - (len - 1), end: end };
  }
  function viewDomain(series, start, end) {
    var a = Math.max(0, Math.floor(start)), b = Math.min(series.length - 1, Math.ceil(end)), lo = Infinity, hi = -Infinity, flo = Infinity, fhi = -Infinity, ml = 0;
    for (var i = a; i <= b; i++) {
      var s = series[i];
      [s.fitness, s.fatigue].forEach(function (v) { if (isFinite(v)) { lo = Math.min(lo, v); hi = Math.max(hi, v); } });
      if (isFinite(s.form)) { flo = Math.min(flo, s.form); fhi = Math.max(fhi, s.form); }
      if (isFinite(s.load)) { ml = Math.max(ml, s.load); }
    }
    if (!isFinite(lo)) { lo = 0; hi = 10; } if (!isFinite(flo)) { flo = -5; fhi = 5; }
    var pad = Math.max(1, (hi - lo) * 0.14);
    var fpad = Math.max(2, (fhi - flo) * 0.18);
    return { ylo: Math.max(0, lo - pad), yhi: hi + pad, flo: Math.min(flo - fpad, -fpad), fhi: Math.max(fhi + fpad, fpad), maxLoad: ml };
  }
  function chartGeom(W) {
    var narrow = W < 420, pl = narrow ? 30 : 36, pr = narrow ? 50 : 62, mainTop = 8, mainH = narrow ? 138 : 158, gap = 16, formH = 60;
    return { W: W, pl: pl, pr: pr, plotW: Math.max(40, W - pl - pr), mainTop: mainTop, mainH: mainH, formTop: mainTop + mainH + gap, formH: formH, H: mainTop + mainH + gap + formH + 24 };
  }
  /* weekly bars: last n weeks, bar geometry in a W x H box */
  function weeklyBars(weekly, W, Hh, n) {
    var w = (weekly || []).slice(-(n || 12)), max = Math.max.apply(null, w.map(function (x) { return x.load || 0; }).concat([1])), pad = 4, gap = 5;
    var bw = w.length ? (W - pad * 2 - gap * (w.length - 1)) / w.length : 0, top = 16, base = Hh - 18, avg = w.length ? w.reduce(function (s, x) { return s + (x.load || 0); }, 0) / w.length : 0;
    return { bars: w.map(function (x, i) { var h = Math.max(2, (x.load || 0) / max * (base - top)); return { x: pad + i * (bw + gap), y: base - h, w: bw, h: h, v: x.load || 0, week: x.week, cur: i === w.length - 1 }; }), avgY: base - avg / max * (base - top), avg: avg, base: base };
  }
  function xTickIdx(start, end, n) {
    var out = [], a = Math.ceil(start), b = Math.floor(end), cnt = Math.min(n, Math.max(1, b - a + 1));
    for (var i = 0; i < cnt; i++) { out.push(cnt === 1 ? a : Math.round(a + (b - a) * i / (cnt - 1))); }
    return out.filter(function (v, i, arr) { return arr.indexOf(v) === i; });
  }
  /* tooltip rows [{key, value, kind}] for a day */
  function tooltipRows(p, fmt) {
    fmt = fmt || function (v) { return String(Math.round(v * 10) / 10); };
    var rows = [];
    if (isFinite(p.fitness)) { rows.push({ key: 'load_fitness', value: fmt(p.fitness), kind: 'fit' }); }
    if (isFinite(p.fatigue)) { rows.push({ key: 'load_fatigue', value: fmt(p.fatigue), kind: 'fat' }); }
    if (isFinite(p.form)) { rows.push({ key: 'load_form', value: (p.form > 0 ? '+' : p.form < 0 ? '−' : '') + fmt(Math.abs(p.form)), kind: 'form', state: formState(p.form) }); }
    if (isFinite(p.load)) { rows.push({ key: 'load_load', value: fmt(p.load), kind: 'load' }); }
    return rows;
  }
  function prettify(k) { return String(k).replace(/[_-]+/g, ' ').replace(/^./, function (c) { return c.toUpperCase(); }); }
  function normalize(d) {
    d = d || {};
    var series = (d.series || []).filter(function (p) { return p && p.date; }).map(function (p) { return { date: String(p.date).slice(0, 10), load: Number(p.load), fitness: Number(p.fitness), fatigue: Number(p.fatigue), form: p.form === undefined || p.form === null ? Number(p.fitness) - Number(p.fatigue) : Number(p.form) }; });
    series.sort(function (a, b) { return a.date < b.date ? -1 : a.date > b.date ? 1 : 0; });
    var rd = d.readiness && isFinite(d.readiness.score) ? { score: clamp(Number(d.readiness.score), 0, 100), suggestion: d.readiness.suggestion || null, drivers: (d.readiness.drivers || []).filter(function (x) { return x && x.key && isFinite(x.delta); }).sort(function (a, b) { return Math.abs(b.delta) - Math.abs(a.delta); }).slice(0, 3) } : null;
    var ac = d.acwr && isFinite(d.acwr.value) ? { value: Number(d.acwr.value), band: d.acwr.band || acwrBand(Number(d.acwr.value)) } : null;
    return { readiness: rd, series: series, acwr: ac, weekly: (d.weekly || []).filter(function (x) { return x && isFinite(x.load); }), confidence: confidenceLevel(d.confidence) };
  }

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
  var SUGG_ICON = { train: 'M3 -8 L-5 1 H-0.5 L-3 8 L6 -2 H1 Z', easy: 'M-8 2 Q-4 -5 0 2 T8 2', rest: 'M-2 -7 A7 7 0 1 0 7 3 A5.6 5.6 0 0 1 -2 -7 Z' };

  /* ---------------- widget ---------------- */
  function mount(el, opts) {
    opts = opts || {};
    var t = typeof opts.t === 'function' ? opts.t : function (k) { return k; };
    var uid = 'hcl' + (++uidN), host = H('div', 'hc-lab hc-lab-load'), destroyed = false, entered = false, ro = null, rafs = {}, prevScore = 0, prevAcwr = null;
    var D = null, view = null, tween = 0, lastW = 0, N = { }, G = null, rangeLen = 90, cursor = null;
    el.appendChild(host);
    function num(v, dec) { try { return new Intl.NumberFormat(opts.locale || undefined, { maximumFractionDigits: dec === undefined ? 0 : dec, minimumFractionDigits: dec || 0 }).format(v); } catch (e) { return String(Math.round(v * 100) / 100); } }
    function dateFmt(iso, long) {
      if (typeof opts.fmtDate === 'function') { return opts.fmtDate(iso, !!long); }
      try { return new Intl.DateTimeFormat(opts.locale || undefined, long ? { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' } : { day: 'numeric', month: 'short', timeZone: 'UTC' }).format(new Date(iso + 'T12:00:00Z')); } catch (e) { return iso; }
    }
    function lbl(prefix, key) { var k = prefix + key, s = t(k); return s === k ? prettify(key) : s; }
    function schedule(name, fn) { if (rafs[name]) { root.cancelAnimationFrame(rafs[name]); } rafs[name] = root.requestAnimationFrame(function () { rafs[name] = 0; fn(); }); }
    function twoFrames(fn) { root.requestAnimationFrame(function () { root.requestAnimationFrame(function () { if (!destroyed) { fn(); } }); }); }
    function countUp(node, from, to, ms, fmt) {
      if (reduced(opts) || from === to) { node.textContent = fmt(to); return; }
      var t0 = null; node.textContent = fmt(from);
      (function step(ts) { if (destroyed) { return; } if (t0 === null) { t0 = ts; } var p = Math.min(1, (ts - t0) / ms); node.textContent = fmt(from + (to - from) * easeOutCubic(p)); if (p < 1) { root.requestAnimationFrame(step); } })(root.performance.now());
    }

    /* ---- readiness ---- */
    function readinessBlock(rd) {
      var box = H('section', 'hc-lab-card hc-lab-ready', null, null, { 'aria-label': t('load_readiness') });
      var band = readinessBand(rd.score), cx = 110, cy = 112, r = 84;
      var svg = S('svg', { viewBox: '0 0 220 190', class: 'hc-lab-dialsvg', role: 'img', 'aria-label': t('load_readiness') + ' ' + Math.round(rd.score) + ' / 100, ' + t('load_band_' + band) });
      var defs = S('defs'), gid = uid + 'rg';
      defs.appendChild(S('linearGradient', { id: gid, gradientUnits: 'userSpaceOnUse', x1: 26, y1: 0, x2: 194, y2: 0 }, [S('stop', { offset: '0%', 'stop-color': 'var(--lab-low)' }), S('stop', { offset: '38%', 'stop-color': 'var(--lab-mod)' }), S('stop', { offset: '68%', 'stop-color': 'var(--lab-good)' }), S('stop', { offset: '100%', 'stop-color': 'var(--lab-peak)' })]));
      defs.appendChild(S('filter', { id: uid + 'rb', x: '-30%', y: '-30%', width: '160%', height: '160%' }, [S('feGaussianBlur', { stdDeviation: 5 })]));
      svg.appendChild(defs);
      [[0, 40, 'low'], [40, 60, 'moderate'], [60, 80, 'good'], [80, 100, 'peak']].forEach(function (z) {
        svg.appendChild(S('path', { d: arcPath(cx, cy, r, readinessAngle(z[0]) + (z[0] ? 1.2 : 0), readinessAngle(z[1]) - (z[1] < 100 ? 1.2 : 0)), class: 'hc-lab-zone hc-lab-zone-' + z[2], fill: 'none', 'stroke-width': 9, 'stroke-linecap': 'butt' }));
      });
      var full = arcPath(cx, cy, r, DIAL_START, DIAL_START + DIAL_SPAN), prog = clamp(rd.score, 0, 100) / 100, p0 = clamp(prevScore, 0, 100) / 100, rm = reduced(opts);
      var fillStyle = function (p) { return 'stroke-dasharray:1 1;stroke-dashoffset:' + f1(1 - p); };
      var glow = S('path', { d: full, pathLength: 1, class: 'hc-lab-dialfill-glow', fill: 'none', 'stroke-width': 14, 'stroke-linecap': 'round', stroke: 'url(#' + gid + ')', filter: 'url(#' + uid + 'rb)', style: fillStyle(entered ? p0 : 0) });
      var fill = S('path', { d: full, pathLength: 1, class: 'hc-lab-dialfill', fill: 'none', 'stroke-width': 12, 'stroke-linecap': 'round', stroke: 'url(#' + gid + ')', style: fillStyle(entered ? p0 : 0) });
      svg.appendChild(glow); svg.appendChild(fill);
      var knobA = function (p) { return 'transform-origin:' + cx + 'px ' + cy + 'px;transform:rotate(' + f1(DIAL_START + DIAL_SPAN * p) + 'deg)'; };
      var knob = S('g', { class: 'hc-lab-knob', style: knobA(entered ? p0 : 0) }, [S('circle', { cx: cx, cy: cy - r, r: 9.5, class: 'hc-lab-knob-o' }), S('circle', { cx: cx, cy: cy - r, r: 4.5, class: 'hc-lab-knob-i' })]);
      // knob geometry is drawn at the top; the rotation starts at DIAL_START measured from the top, so the group is rotated by that angle
      svg.appendChild(knob);
      var big = S('text', { x: cx, y: cy + 14, 'text-anchor': 'middle', class: 'hc-lab-dialnum hc-lab-c-' + band, text: Math.round(entered ? prevScore : 0) });
      svg.appendChild(S('text', { x: cx, y: cy - 28, 'text-anchor': 'middle', class: 'hc-lab-diallabel', text: t('load_readiness') }));
      svg.appendChild(big);
      svg.appendChild(S('text', { x: cx, y: cy + 38, 'text-anchor': 'middle', class: 'hc-lab-dialband hc-lab-c-' + band, text: t('load_band_' + band) }));
      [0, 100].forEach(function (v) { var a = polar(cx, cy, r + 0, readinessAngle(v)); svg.appendChild(S('text', { x: f1(a[0] + (v ? 6 : -6)), y: f1(a[1] + 16), 'text-anchor': 'middle', class: 'hc-lab-ax', text: v })); });
      var side = H('div', 'hc-lab-ready-side');
      var sg = rd.suggestion;
      if (sg) {
        side.appendChild(H('div', 'hc-lab-sugg hc-lab-sugg-' + sg, null, [S('svg', { viewBox: '-9 -9 18 18', class: 'hc-lab-sugg-ico', 'aria-hidden': 'true', width: 22, height: 22 }, [S('path', { d: SUGG_ICON[sg] || SUGG_ICON.easy, fill: 'none', 'stroke-width': 1.7, 'stroke-linecap': 'round', 'stroke-linejoin': 'round' })]), H('span', '', lbl('load_sugg_', sg))]));
      }
      var dr = H('ul', 'hc-lab-drivers');
      rd.drivers.forEach(function (x, i) {
        var up = x.delta > 0, txt = lbl('load_drv_', x.key), val = (up ? '+' : x.delta < 0 ? '−' : '±') + num(Math.abs(x.delta), 0);
        dr.appendChild(H('li', 'hc-lab-drv hc-lab-drv-' + (up ? 'up' : x.delta < 0 ? 'down' : 'flat'), null, [
          S('svg', { viewBox: '0 0 10 10', width: 10, height: 10, class: 'hc-lab-drv-ico', 'aria-hidden': 'true' }, [S('path', { d: up ? 'M5 1.5 L9 8 H1 Z' : x.delta < 0 ? 'M5 8.5 L9 2 H1 Z' : 'M1 5 H9', 'stroke-width': 1.4, 'stroke-linejoin': 'round' })]),
          H('span', 'hc-lab-drv-l', txt), H('b', 'hc-lab-drv-v', val)], { style: '--i:' + i, title: t('load_drv_aria', { label: txt, delta: val }) }));
      });
      side.appendChild(dr);
      box.appendChild(H('div', 'hc-lab-dialwrap', null, [svg])); box.appendChild(side);
      // entrance after layout
      var go = function () {
        if (destroyed) { return; }
        fill.setAttribute('style', fillStyle(prog)); glow.setAttribute('style', fillStyle(prog)); knob.setAttribute('style', knobA(prog));
        countUp(big, entered ? prevScore : 0, rd.score, 1500, function (v) { return String(Math.round(v)); });
      };
      if (rm) { fill.setAttribute('style', fillStyle(prog)); glow.setAttribute('style', fillStyle(prog)); knob.setAttribute('style', knobA(prog)); big.textContent = String(Math.round(rd.score)); } else { twoFrames(go); }
      prevScore = rd.score;
      return box;
    }

    /* ---- ACWR ---- */
    function acwrBlock(ac) {
      var box = H('section', 'hc-lab-card hc-lab-acwr', null, null, { 'aria-label': t('load_acwr') });
      var cx = 110, cy = 112, r = 86, band = ac.band, rm = reduced(opts);
      box.appendChild(H('h3', 'hc-lab-h', t('load_acwr')));
      var svg = S('svg', { viewBox: '0 0 220 140', class: 'hc-lab-gaugesvg', role: 'img', 'aria-label': t('load_acwr') + ' ' + num(ac.value, 2) + ', ' + t('load_acwr_' + band) });
      ACWR_ZONES.forEach(function (z) {
        var a0 = acwrAngle(z[1]) + (z[1] > 0 ? 0.8 : 0), a1 = acwrAngle(z[2]) - (z[2] < ACWR_MAX ? 0.8 : 0);
        svg.appendChild(S('path', { d: arcPath(cx, cy, r, a0, a1), class: 'hc-lab-gz hc-lab-gz-' + z[0] + (z[0] === band ? ' hc-lab-gz-on' : ''), fill: 'none', 'stroke-width': 15, 'stroke-linecap': 'butt' }));
      });
      [0.8, 1.3, 1.5].forEach(function (v) { var p = polar(cx, cy, r + 15, acwrAngle(v)); svg.appendChild(S('text', { x: f1(p[0]), y: f1(p[1] + 3), 'text-anchor': 'middle', class: 'hc-lab-ax', text: num(v, 1) })); });
      var from = acwrAngle(prevAcwr === null ? 0 : prevAcwr), to = acwrAngle(ac.value);
      var needle = S('g', { class: 'hc-lab-needle', style: 'transform-origin:' + cx + 'px ' + cy + 'px;transform:rotate(' + f1(entered && !rm ? from : (rm ? to : acwrAngle(0))) + 'deg)' }, [
        S('path', { d: 'M' + (cx - 4) + ' ' + cy + ' L' + cx + ' ' + (cy - r + 6) + ' L' + (cx + 4) + ' ' + cy + ' Z', class: 'hc-lab-needle-p' })]);
      svg.appendChild(needle);
      svg.appendChild(S('circle', { cx: cx, cy: cy, r: 8, class: 'hc-lab-hub' })); svg.appendChild(S('circle', { cx: cx, cy: cy, r: 3, class: 'hc-lab-hub-i' }));
      box.appendChild(H('div', 'hc-lab-gaugewrap', null, [svg]));
      var val = H('div', 'hc-lab-gval hc-lab-band-' + band, null, [H('b', 'hc-lab-gnum', num(ac.value, 2)), H('span', 'hc-lab-gband', null, [H('i', 'hc-lab-bandico', band === 'safe' ? '✓' : band === 'low' ? '↓' : band === 'caution' ? '!' : '▲'), t('load_acwr_' + band)])]);
      box.appendChild(val);
      if (!rm) { twoFrames(function () { needle.style.transform = 'rotate(' + f1(to) + 'deg)'; countUp(val.firstChild, entered && prevAcwr !== null ? prevAcwr : 0, ac.value, 1300, function (v) { return num(v, 2); }); }); } else { needle.style.transform = 'rotate(' + f1(to) + 'deg)'; }
      prevAcwr = ac.value;
      return box;
    }

    /* ---- weekly bars ---- */
    function weeklyBlock(weekly) {
      var box = H('section', 'hc-lab-card hc-lab-weekly', null, null, { 'aria-label': t('load_weekly') });
      box.appendChild(H('h3', 'hc-lab-h', t('load_weekly')));
      var W = 260, Hh = 118, L = weeklyBars(weekly, W, Hh, 12);
      var svg = S('svg', { viewBox: '0 0 ' + W + ' ' + Hh, class: 'hc-lab-weeklysvg', role: 'img', 'aria-label': t('load_weekly') + ': ' + L.bars.map(function (b) { return dateFmt(b.week) + ' ' + num(b.v, 0); }).join(', ') });
      svg.appendChild(S('line', { x1: 0, x2: W, y1: L.base, y2: L.base, class: 'hc-lab-grid' }));
      svg.appendChild(S('line', { x1: 0, x2: W, y1: f1(L.avgY), y2: f1(L.avgY), class: 'hc-lab-avgline' }));
      L.bars.forEach(function (b, i) {
        var r = Math.min(5, b.w / 2);
        svg.appendChild(S('path', { d: 'M' + f1(b.x) + ' ' + f1(b.y + b.h) + ' V' + f1(b.y + r) + ' Q' + f1(b.x) + ' ' + f1(b.y) + ' ' + f1(b.x + r) + ' ' + f1(b.y) + ' H' + f1(b.x + b.w - r) + ' Q' + f1(b.x + b.w) + ' ' + f1(b.y) + ' ' + f1(b.x + b.w) + ' ' + f1(b.y + r) + ' V' + f1(b.y + b.h) + ' Z',
          class: 'hc-lab-wbar' + (b.cur ? ' hc-lab-wbar-cur' : ''), style: '--i:' + i + ';transform-origin:' + f1(b.x + b.w / 2) + 'px ' + f1(L.base) + 'px' }, [S('title', { text: dateFmt(b.week) + ': ' + num(b.v, 0) })]));
      });
      if (L.bars.length) {
        var last = L.bars[L.bars.length - 1];
        svg.appendChild(S('text', { x: f1(last.x + last.w / 2), y: f1(last.y - 5), 'text-anchor': 'end', class: 'hc-lab-wval', text: num(last.v, 0) }));
        svg.appendChild(S('text', { x: 4, y: Hh - 4, 'text-anchor': 'start', class: 'hc-lab-ax', text: dateFmt(L.bars[0].week) }));
        svg.appendChild(S('text', { x: W - 4, y: Hh - 4, 'text-anchor': 'end', class: 'hc-lab-ax', text: dateFmt(last.week) }));
      }
      box.appendChild(H('div', 'hc-lab-weeklywrap', null, [svg]));
      return box;
    }

    /* ---- fitness / fatigue / form chart ---- */
    function chartBlock(series) {
      var box = H('section', 'hc-lab-card hc-lab-fff', null, null, { 'aria-label': t('load_fff') });
      var head = H('div', 'hc-lab-fff-head'); head.appendChild(H('h3', 'hc-lab-h', t('load_fff')));
      var seg = H('div', 'hc-lab-seg', null, null, { role: 'group', 'aria-label': t('load_range_group') });
      [30, 60, 90].forEach(function (n) {
        var b = H('button', 'hc-lab-seg-b', t('load_days', { n: n }), null, { type: 'button', 'data-n': n, 'aria-pressed': 'false', 'aria-label': t('load_range_aria', { n: n }) });
        b.addEventListener('click', function () { setRange(n); }); seg.appendChild(b);
      });
      head.appendChild(seg); box.appendChild(head);
      var leg = H('ul', 'hc-lab-legend hc-lab-fff-leg');
      [['fit', 'load_fitness'], ['fat', 'load_fatigue'], ['form', 'load_form'], ['load', 'load_load']].forEach(function (x) { leg.appendChild(H('li', '', null, [H('i', 'hc-lab-sw hc-lab-sw-' + x[0]), t(x[1])])); });
      box.appendChild(leg);
      var stage = H('div', 'hc-lab-fff-stage'), svgHost = H('div', 'hc-lab-fff-svg'), tip = H('div', 'hc-lab-tip hc-lab-fff-tip', null, null, { hidden: '', role: 'status' });
      stage.appendChild(svgHost); stage.appendChild(tip); box.appendChild(stage);
      var live = H('div', 'hc-lab-sr', null, null, { 'aria-live': 'polite' }); box.appendChild(live);
      box.appendChild(H('p', 'hc-lab-muted hc-lab-small hc-lab-brush-hint', t('load_brush_hint')));
      N = { box: box, svgHost: svgHost, tip: tip, seg: seg, live: live };
      return box;
    }

    function buildChartSvg() {
      var W = Math.max(280, Math.floor(N.svgHost.clientWidth || host.clientWidth || 360)); G = chartGeom(W); lastW = W;
      while (N.svgHost.firstChild) { N.svgHost.removeChild(N.svgHost.firstChild); }
      var s = D.series, svg = S('svg', { viewBox: '0 0 ' + G.W + ' ' + G.H, width: G.W, height: G.H, class: 'hc-lab-fffsvg', role: 'img', tabindex: 0, 'aria-label': t('load_fff') + '. ' + t('load_chart_kb') });
      var defs = S('defs'), cid = uid + 'c';
      defs.appendChild(S('clipPath', { id: cid }, [S('rect', { x: G.pl, y: 0, width: G.plotW, height: G.H })]));
      defs.appendChild(S('clipPath', { id: uid + 'cp' }, [S('rect', { id: uid + 'cpr', x: G.pl, y: G.formTop, width: G.plotW, height: G.formH / 2 })]));
      defs.appendChild(S('clipPath', { id: uid + 'cn' }, [S('rect', { id: uid + 'cnr', x: G.pl, y: G.formTop + G.formH / 2, width: G.plotW, height: G.formH / 2 })]));
      defs.appendChild(S('linearGradient', { id: uid + 'bd', x1: 0, y1: 0, x2: 0, y2: 1 }, [S('stop', { offset: '0%', 'stop-color': 'var(--lab-fit)', 'stop-opacity': 0.30 }), S('stop', { offset: '100%', 'stop-color': 'var(--lab-fat)', 'stop-opacity': 0.30 })]));
      svg.appendChild(defs);
      var gridG = S('g', { class: 'hc-lab-gridg', 'aria-hidden': 'true' }); svg.appendChild(gridG);
      var plot = S('g', { 'clip-path': 'url(#' + cid + ')', 'aria-hidden': 'true' });
      N.bars = S('path', { class: 'hc-lab-bars hc-lab-fade' }); plot.appendChild(N.bars);
      N.band = S('path', { class: 'hc-lab-formband hc-lab-fade', fill: 'url(#' + uid + 'bd)' }); plot.appendChild(N.band);
      N.fatigue = S('path', { class: 'hc-lab-line hc-lab-line-fat hc-lab-draw', pathLength: 1, fill: 'none', 'stroke-linecap': 'round', 'stroke-linejoin': 'round', style: '--dl:.25s' }); plot.appendChild(N.fatigue);
      N.fitness = S('path', { class: 'hc-lab-line hc-lab-line-fit hc-lab-draw', pathLength: 1, fill: 'none', 'stroke-linecap': 'round', 'stroke-linejoin': 'round', style: '--dl:.1s' }); plot.appendChild(N.fitness);
      N.zero = S('line', { class: 'hc-lab-zero', x1: G.pl, x2: G.pl + G.plotW }); plot.appendChild(N.zero);
      N.formPos = S('path', { class: 'hc-lab-formarea hc-lab-formarea-pos hc-lab-fade', 'clip-path': 'url(#' + uid + 'cp)' }); plot.appendChild(N.formPos);
      N.formNeg = S('path', { class: 'hc-lab-formarea hc-lab-formarea-neg hc-lab-fade', 'clip-path': 'url(#' + uid + 'cn)' }); plot.appendChild(N.formNeg);
      N.formLine = S('path', { class: 'hc-lab-line hc-lab-line-form hc-lab-draw', pathLength: 1, fill: 'none', 'stroke-linecap': 'round', 'stroke-linejoin': 'round', style: '--dl:.4s' }); plot.appendChild(N.formLine);
      N.today = S('g', { class: 'hc-lab-today hc-lab-fade', style: '--dl:1.1s' }, [S('line', { class: 'hc-lab-today-line', y1: G.mainTop, y2: G.formTop + G.formH }), S('circle', { class: 'hc-lab-today-dot-a', r: 4.5 }), S('circle', { class: 'hc-lab-today-dot-b', r: 4.5 })]);
      plot.appendChild(N.today);
      svg.appendChild(plot);
      N.grid = gridG;
      N.endLbl = S('g', { 'aria-hidden': 'true', class: 'hc-lab-endlbl hc-lab-fade', style: '--dl:1s' }); svg.appendChild(N.endLbl);
      N.todayPill = S('g', { 'aria-hidden': 'true', class: 'hc-lab-fade', style: '--dl:1.1s' }); svg.appendChild(N.todayPill);
      // crosshair
      N.cross = S('g', { class: 'hc-lab-cross', visibility: 'hidden', 'aria-hidden': 'true' }, [S('line', { class: 'hc-lab-cross-line', y1: G.mainTop, y2: G.formTop + G.formH }), S('circle', { class: 'hc-lab-cdot hc-lab-cdot-fit', r: 4.2 }), S('circle', { class: 'hc-lab-cdot hc-lab-cdot-fat', r: 4.2 }), S('circle', { class: 'hc-lab-cdot hc-lab-cdot-form', r: 4.2 })]);
      svg.appendChild(N.cross);
      var hit = S('rect', { x: G.pl, y: 0, width: G.plotW, height: G.formTop + G.formH, fill: 'transparent', class: 'hc-lab-hit' }); svg.appendChild(hit);
      N.svg = svg; N.cid = cid; N.cpr = defs.querySelector('#' + uid + 'cpr'); N.cnr = defs.querySelector('#' + uid + 'cnr');
      N.svgHost.appendChild(svg);
      bindChart(hit, svg);
      // brush overview
      var oh = 40, ov = S('svg', { viewBox: '0 0 ' + G.W + ' ' + oh, width: G.W, height: oh, class: 'hc-lab-ovsvg', role: 'group', 'aria-label': t('load_brush_aria') });
      var n = s.length, ox = function (i) { return G.pl + G.plotW * (n < 2 ? 0.5 : i / (n - 1)); };
      var vals = s.map(function (p) { return p.fitness; }).concat(s.map(function (p) { return p.fatigue; })).filter(isFinite), lo = Math.min.apply(null, vals), hi = Math.max.apply(null, vals) || 1, oy = function (v) { return oh - 6 - (oh - 12) * (v - lo) / Math.max(1e-6, hi - lo); };
      ov.appendChild(S('path', { d: monotonePath(s.map(function (p, i) { return [ox(i), oy(p.fatigue)]; })), class: 'hc-lab-ovline hc-lab-ovline-fat', fill: 'none' }));
      ov.appendChild(S('path', { d: monotonePath(s.map(function (p, i) { return [ox(i), oy(p.fitness)]; })), class: 'hc-lab-ovline hc-lab-ovline-fit', fill: 'none' }));
      N.ovShade = S('path', { class: 'hc-lab-brush-shade', 'fill-rule': 'evenodd' }); ov.appendChild(N.ovShade);
      N.brush = S('rect', { class: 'hc-lab-brush', y: 2, height: oh - 4, rx: 6, tabindex: 0, role: 'slider', 'aria-label': t('load_brush_aria') }); ov.appendChild(N.brush);
      N.hL = S('rect', { class: 'hc-lab-brush-h', y: 12, width: 4, height: oh - 24, rx: 2 }); N.hR = S('rect', { class: 'hc-lab-brush-h', y: 12, width: 4, height: oh - 24, rx: 2 });
      ov.appendChild(N.hL); ov.appendChild(N.hR);
      N.hitL = S('rect', { class: 'hc-lab-brush-hit hc-lab-ew', y: 0, height: oh, width: 16, fill: 'transparent' }); N.hitR = S('rect', { class: 'hc-lab-brush-hit hc-lab-ew', y: 0, height: oh, width: 16, fill: 'transparent' });
      ov.appendChild(N.hitL); ov.appendChild(N.hitR);
      N.ov = ov; N.ox = ox; N.oh = oh;
      N.svgHost.appendChild(ov);
      bindBrush();
    }

    function currentTodayIdx() {
      var s = D.series; if (!s.length) { return -1; }
      if (opts.today) { for (var i = s.length - 1; i >= 0; i--) { if (s[i].date <= opts.today) { return i; } } }
      return s.length - 1;
    }

    /* draw one frame of the chart for the view state v = {start,end,ylo,yhi,flo,fhi,maxLoad} */
    function draw(v) {
      var s = D.series, n = s.length; if (!n || !N.svg) { return; }
      var span = Math.max(1e-6, v.end - v.start), px = G.plotW / span;
      var x = function (i) { return G.pl + (i - v.start) * px; };
      var ym = function (val) { return G.mainTop + G.mainH - (val - v.ylo) / (v.yhi - v.ylo) * G.mainH; };
      var yf = function (val) { return G.formTop + G.formH - (val - v.flo) / (v.fhi - v.flo) * G.formH; };
      var a = Math.max(0, Math.floor(v.start) - 1), b = Math.min(n - 1, Math.ceil(v.end) + 1), fp = [], tp = [], op = [], bars = '';
      var bw = Math.max(1.5, px * 0.58), maxBar = G.mainH * 0.3;
      for (var i = a; i <= b; i++) {
        var p = s[i], X = x(i);
        if (isFinite(p.fitness)) { fp.push([X, ym(p.fitness)]); } if (isFinite(p.fatigue)) { tp.push([X, ym(p.fatigue)]); } if (isFinite(p.form)) { op.push([X, yf(p.form)]); }
        if (isFinite(p.load) && p.load > 0 && v.maxLoad > 0) { var hh = Math.max(1, p.load / v.maxLoad * maxBar); bars += 'M' + f1(X - bw / 2) + ' ' + f1(G.mainTop + G.mainH) + 'v' + f1(-hh) + 'h' + f1(bw) + 'v' + f1(hh) + 'z'; }
      }
      var fpath = monotonePath(fp), tpath = monotonePath(tp);
      N.fitness.setAttribute('d', fpath); N.fatigue.setAttribute('d', tpath);
      if (fp.length > 1 && tp.length > 1) { N.band.setAttribute('d', fpath + ' L' + f1(tp[tp.length - 1][0]) + ' ' + f1(tp[tp.length - 1][1]) + ' ' + monotonePath(tp.slice().reverse()).replace(/^M[^C]*/, '') + ' Z'); }
      N.bars.setAttribute('d', bars);
      var zy = yf(0); N.zero.setAttribute('y1', f1(zy)); N.zero.setAttribute('y2', f1(zy));
      N.cpr.setAttribute('y', G.formTop); N.cpr.setAttribute('height', Math.max(0, zy - G.formTop)); N.cnr.setAttribute('y', f1(zy)); N.cnr.setAttribute('height', Math.max(0, G.formTop + G.formH - zy));
      var fpth = monotonePath(op);
      N.formLine.setAttribute('d', fpth);
      if (op.length > 1) { var area = fpth + ' L' + f1(op[op.length - 1][0]) + ' ' + f1(zy) + ' L' + f1(op[0][0]) + ' ' + f1(zy) + ' Z'; N.formPos.setAttribute('d', area); N.formNeg.setAttribute('d', area); }
      // grid + axes
      while (N.grid.firstChild) { N.grid.removeChild(N.grid.firstChild); }
      niceTicks(v.ylo, v.yhi, 3).forEach(function (tv) {
        var y = ym(tv); if (y < G.mainTop - 1 || y > G.mainTop + G.mainH + 1) { return; }
        N.grid.appendChild(S('line', { x1: G.pl, x2: G.pl + G.plotW, y1: f1(y), y2: f1(y), class: 'hc-lab-grid' })); N.grid.appendChild(S('text', { x: G.pl - 6, y: f1(y + 3.5), 'text-anchor': 'end', class: 'hc-lab-ax', text: num(tv, 0) }));
      });
      N.grid.appendChild(S('line', { x1: G.pl, x2: G.pl + G.plotW, y1: G.mainTop + G.mainH, y2: G.mainTop + G.mainH, class: 'hc-lab-grid hc-lab-grid-base' }));
      [Math.round((v.fhi + v.flo) / 2 > 0 ? v.fhi * 0.6 : v.fhi), Math.round(v.flo * 0.6)].forEach(function (tv) {
        var y = yf(tv); if (tv === 0 || y < G.formTop || y > G.formTop + G.formH) { return; }
        N.grid.appendChild(S('line', { x1: G.pl, x2: G.pl + G.plotW, y1: f1(y), y2: f1(y), class: 'hc-lab-grid hc-lab-grid-soft' })); N.grid.appendChild(S('text', { x: G.pl - 6, y: f1(y + 3.5), 'text-anchor': 'end', class: 'hc-lab-ax', text: (tv > 0 ? '+' : '−') + num(Math.abs(tv), 0) }));
      });
      N.grid.appendChild(S('text', { x: G.pl - 6, y: f1(zy + 3.5), 'text-anchor': 'end', class: 'hc-lab-ax', text: '0' }));
      N.grid.appendChild(S('text', { x: G.pl + 2, y: G.formTop - 4, 'text-anchor': 'start', class: 'hc-lab-ax hc-lab-ax-form', text: t('load_form') }));
      xTickIdx(v.start, v.end, G.W < 420 ? 4 : 6).forEach(function (idx, k, arr) {
        N.grid.appendChild(S('text', { x: f1(x(idx)), y: G.H - 6, 'text-anchor': k === 0 ? 'start' : k === arr.length - 1 ? 'end' : 'middle', class: 'hc-lab-ax', text: dateFmt(s[idx].date) }));
      });
      // end labels + today marker
      var ti = currentTodayIdx(), eIdx = clamp(Math.floor(v.end + 1e-6), 0, n - 1);
      while (N.endLbl.firstChild) { N.endLbl.removeChild(N.endLbl.firstChild); }
      var ly1 = ym(s[eIdx].fitness), ly2 = ym(s[eIdx].fatigue);
      if (Math.abs(ly1 - ly2) < 13) { var mid = (ly1 + ly2) / 2, up = ly1 < ly2; ly1 = mid + (up ? -7 : 7); ly2 = mid + (up ? 7 : -7); }
      N.endLbl.appendChild(S('text', { x: G.pl + G.plotW + 6, y: f1(ly1 + 3.5), class: 'hc-lab-elbl hc-lab-elbl-fit', text: t('load_fitness') }));
      N.endLbl.appendChild(S('text', { x: G.pl + G.plotW + 6, y: f1(ly2 + 3.5), class: 'hc-lab-elbl hc-lab-elbl-fat', text: t('load_fatigue') }));
      if (ti >= v.start - 0.01 && ti <= v.end + 0.01 && ti >= 0) {
        var tx = x(ti); N.today.removeAttribute('visibility');
        N.today.firstChild.setAttribute('x1', f1(tx)); N.today.firstChild.setAttribute('x2', f1(tx));
        N.today.childNodes[1].setAttribute('cx', f1(tx)); N.today.childNodes[1].setAttribute('cy', f1(ym(s[ti].fitness)));
        N.today.childNodes[2].setAttribute('cx', f1(tx)); N.today.childNodes[2].setAttribute('cy', f1(ym(s[ti].fatigue)));
        while (N.todayPill.firstChild) { N.todayPill.removeChild(N.todayPill.firstChild); }
        var label = t('load_today'), pw = label.length * 6.4 + 14, px0 = clamp(tx - pw / 2, G.pl, G.pl + G.plotW - pw);
        N.todayPill.appendChild(S('rect', { x: f1(px0), y: G.mainTop - 6, width: f1(pw), height: 15, rx: 7.5, class: 'hc-lab-pill' })); N.todayPill.appendChild(S('text', { x: f1(px0 + pw / 2), y: G.mainTop + 5, 'text-anchor': 'middle', class: 'hc-lab-pill-t', text: label }));
      } else { N.today.setAttribute('visibility', 'hidden'); while (N.todayPill.firstChild) { N.todayPill.removeChild(N.todayPill.firstChild); } }
      // brush
      var bx0 = N.ox(clamp(v.start, 0, n - 1)), bx1 = N.ox(clamp(v.end, 0, n - 1));
      N.brush.setAttribute('x', f1(bx0)); N.brush.setAttribute('width', f1(Math.max(8, bx1 - bx0)));
      N.hL.setAttribute('x', f1(bx0 + 2)); N.hR.setAttribute('x', f1(bx1 - 6)); N.hitL.setAttribute('x', f1(bx0 - 8)); N.hitR.setAttribute('x', f1(bx1 - 8));
      N.ovShade.setAttribute('d', 'M' + G.pl + ' 0 H' + (G.pl + G.plotW) + ' V' + N.oh + ' H' + G.pl + ' Z M' + f1(bx0) + ' 2 V' + (N.oh - 2) + ' H' + f1(bx1) + ' V2 Z');
      N.brush.setAttribute('aria-valuemin', 0); N.brush.setAttribute('aria-valuemax', n - 1); N.brush.setAttribute('aria-valuenow', Math.round(v.end));
      N.brush.setAttribute('aria-valuetext', dateFmt(s[clamp(Math.round(v.start), 0, n - 1)].date) + ' – ' + dateFmt(s[clamp(Math.round(v.end), 0, n - 1)].date));
      var len = Math.round(v.end - v.start + 1);
      Array.prototype.forEach.call(N.seg.children, function (btn) { btn.setAttribute('aria-pressed', Math.abs(len - Number(btn.getAttribute('data-n'))) <= 1 ? 'true' : 'false'); });
      N.geo = { x: x, ym: ym, yf: yf };
    }

    function targetView(start, end) {
      var d = viewDomain(D.series, start, end); d.start = start; d.end = end; return d;
    }
    function setRange(len) {
      var n = D.series.length; if (n < 2) { return; }
      var end = view ? Math.round(view.end) : n - 1, w = windowFor(n, len, end); rangeLen = len;
      animateTo(targetView(w.start, w.end));
    }
    function animateTo(target) {
      if (tween) { root.cancelAnimationFrame(tween); tween = 0; }
      if (reduced(opts) || !view) { view = target; draw(view); return; }
      var from = {}, keys = ['start', 'end', 'ylo', 'yhi', 'flo', 'fhi', 'maxLoad'], t0 = null, ms = 420;
      keys.forEach(function (k) { from[k] = view[k]; });
      (function step(ts) {
        if (destroyed) { return; }
        if (t0 === null) { t0 = ts; }
        var p = easeInOutCubic(Math.min(1, (ts - t0) / ms)), v = {};
        keys.forEach(function (k) { v[k] = from[k] + (target[k] - from[k]) * p; });
        view = v; draw(v);
        if (ts - t0 < ms) { tween = root.requestAnimationFrame(step); } else { view = target; draw(target); tween = 0; }
      })(root.performance.now());
      tween = tween || 1;
    }

    /* ---- hover / touch / keyboard on the chart ---- */
    function bindChart(hit, svg) {
      function showAt(idx, fromKb) {
        var s = D.series; idx = clamp(idx, Math.max(0, Math.ceil(view.start)), Math.min(s.length - 1, Math.floor(view.end))); cursor = idx;
        var p = s[idx], X = N.geo.x(idx);
        N.cross.setAttribute('visibility', 'visible');
        N.cross.firstChild.setAttribute('x1', f1(X)); N.cross.firstChild.setAttribute('x2', f1(X));
        [['hc-lab-cdot-fit', N.geo.ym(p.fitness)], ['hc-lab-cdot-fat', N.geo.ym(p.fatigue)], ['hc-lab-cdot-form', N.geo.yf(p.form)]].forEach(function (c, k) { var d = N.cross.childNodes[k + 1]; d.setAttribute('cx', f1(X)); d.setAttribute('cy', f1(c[1])); });
        var tip = N.tip; while (tip.firstChild) { tip.removeChild(tip.firstChild); }
        tip.appendChild(H('div', 'hc-lab-tip-t', dateFmt(p.date, true)));
        var plain = [dateFmt(p.date, true)];
        tooltipRows(p, function (v) { return num(v, 1); }).forEach(function (r) {
          var st = r.state ? ' · ' + t('load_form_' + r.state) : '';
          tip.appendChild(H('div', 'hc-lab-tip-r', null, [H('i', 'hc-lab-sw hc-lab-sw-' + r.kind), H('span', '', t(r.key)), H('b', '', r.value + st)])); plain.push(t(r.key) + ' ' + r.value + st);
        });
        tip.removeAttribute('hidden'); tip.classList.add('hc-lab-tip-on');
        var box = N.svgHost.getBoundingClientRect(), scale = box.width / G.W, tw = tip.offsetWidth, th = tip.offsetHeight;
        var left = clamp(X * scale - tw / 2, 2, Math.max(2, box.width - tw - 2)), top = Math.max(0, (G.mainTop + 22) * scale);
        if (X * scale + tw / 2 + 12 > box.width - 4 && X * scale - tw - 14 > 0) { left = X * scale - tw - 14; } else if (X * scale - tw / 2 < 4) { left = Math.min(X * scale + 14, box.width - tw - 2); } else { left = clamp(X * scale + 14, 2, box.width - tw - 2); if (left + tw > box.width - 2) { left = X * scale - tw - 14; } }
        tip.style.transform = 'translate(' + Math.round(left) + 'px,' + Math.round(top) + 'px)';
        void th;
        if (fromKb) { N.live.textContent = plain.join(', '); }
      }
      function hide() { cursor = null; N.cross.setAttribute('visibility', 'hidden'); N.tip.classList.remove('hc-lab-tip-on'); N.tip.setAttribute('hidden', ''); }
      function onMove(e) {
        if (!view || !N.geo) { return; }
        var r = svg.getBoundingClientRect(), X = (e.clientX - r.left) / r.width * G.W;
        showAt(Math.round(view.start + (X - G.pl) / G.plotW * (view.end - view.start)));
      }
      hit.addEventListener('pointermove', onMove); hit.addEventListener('pointerdown', onMove); hit.addEventListener('pointerleave', function (e) { if (e.pointerType !== 'touch') { hide(); } });
      svg.addEventListener('keydown', function (e) {
        var k = e.key; if (k !== 'ArrowLeft' && k !== 'ArrowRight' && k !== 'Home' && k !== 'End' && k !== 'Escape') { return; }
        e.preventDefault();
        if (k === 'Escape') { hide(); return; }
        var last = Math.min(D.series.length - 1, Math.floor(view.end)), first = Math.max(0, Math.ceil(view.start));
        var cur = cursor === null ? last : cursor; showAt(k === 'Home' ? first : k === 'End' ? last : cur + (k === 'ArrowLeft' ? -1 : 1), true);
      });
      svg.addEventListener('blur', hide);
      root.document.addEventListener('pointerdown', docDown);
    }
    function docDown(e) { if (N.svgHost && cursor !== null && !N.svgHost.contains(e.target)) { N.cross.setAttribute('visibility', 'hidden'); N.tip.classList.remove('hc-lab-tip-on'); N.tip.setAttribute('hidden', ''); cursor = null; } }

    /* ---- brush interactions: drag the window, drag its edges, click the track ---- */
    function bindBrush() {
      var drag = null, n = D.series.length, minLen = 14;
      function idxAt(e) { var r = N.ov.getBoundingClientRect(), X = (e.clientX - r.left) / r.width * G.W; return (X - G.pl) / G.plotW * (n - 1); }
      function apply(start, end) { if (tween) { root.cancelAnimationFrame(tween); tween = 0; } view = targetView(start, end); draw(view); }
      function down(mode) {
        return function (e) {
          e.preventDefault(); e.stopPropagation(); drag = { mode: mode, x0: idxAt(e), start: view.start, end: view.end }; try { e.target.setPointerCapture(e.pointerId); } catch (er) { /* ignore */ }
        };
      }
      function move(e) {
        if (!drag) { return; }
        var dx = idxAt(e) - drag.x0, s = drag.start, en = drag.end;
        if (drag.mode === 'move') { var len = en - s; s = clamp(s + dx, 0, n - 1 - len); en = s + len; }
        else if (drag.mode === 'l') { s = clamp(s + dx, 0, en - minLen); } else { en = clamp(en + dx, s + minLen, n - 1); }
        apply(s, en);
      }
      function up() { if (!drag) { return; } drag = null; var len = Math.round(view.end - view.start + 1), s = clamp(Math.round(view.start), 0, n - 1 - (len - 1)); view = targetView(s, s + len - 1); draw(view); rangeLen = len; }
      N.brush.addEventListener('pointerdown', down('move')); N.hitL.addEventListener('pointerdown', down('l')); N.hitR.addEventListener('pointerdown', down('r'));
      [N.brush, N.hitL, N.hitR].forEach(function (x) { x.addEventListener('pointermove', move); x.addEventListener('pointerup', up); x.addEventListener('pointercancel', up); });
      N.ov.addEventListener('pointerdown', function (e) { // click on the track: centre the window there
        if (e.target !== N.ov && e.target !== N.ovShade && e.target.getAttribute('class') && e.target.getAttribute('class').indexOf('hc-lab-ovline') < 0) { return; }
        var c = idxAt(e), len = view.end - view.start, s = clamp(c - len / 2, 0, n - 1 - len); animateTo(targetView(s, s + len));
      });
      N.brush.addEventListener('keydown', function (e) {
        var step = e.shiftKey ? 7 : 1, len = view.end - view.start, s = view.start;
        if (e.key === 'ArrowLeft') { s -= step; } else if (e.key === 'ArrowRight') { s += step; } else if (e.key === 'Home') { s = 0; } else if (e.key === 'End') { s = n - 1 - len; } else { return; }
        e.preventDefault(); s = clamp(Math.round(s), 0, n - 1 - len); apply(s, s + len);
      });
    }

    /* ---- header (confidence + note) ---- */
    function footer(d) {
      var f = H('div', 'hc-lab-foot');
      if (d.confidence) {
        var pips = H('span', 'hc-lab-pips', null, null, { 'aria-hidden': 'true' }), lv = ['low', 'medium', 'high'].indexOf(d.confidence) + 1;
        for (var i = 1; i <= 3; i++) { pips.appendChild(H('i', i <= lv ? 'hc-lab-pip hc-lab-pip-on' : 'hc-lab-pip')); }
        f.appendChild(H('span', 'hc-lab-conf hc-lab-conf-' + d.confidence, null, [pips, H('span', '', t('load_conf') + ': ' + t('load_conf_' + d.confidence))]));
      }
      f.appendChild(H('span', 'hc-lab-muted hc-lab-small', t('load_note')));
      return f;
    }

    function render(raw) {
      if (tween) { root.cancelAnimationFrame(tween); tween = 0; }
      D = normalize(raw); cursor = null; N = {}; G = null;
      root.document.removeEventListener('pointerdown', docDown);
      while (host.firstChild) { host.removeChild(host.firstChild); }
      if (!D.readiness && D.series.length < 3 && !D.acwr && !D.weekly.length) {
        host.setAttribute('data-state', 'empty');
        host.appendChild(H('div', 'hc-lab-empty', null, [H('div', 'hc-lab-empty-ill', '◔'), H('strong', '', t('load_empty_title')), H('p', 'hc-lab-muted', t('load_empty_text'))]));
        return;
      }
      host.setAttribute('data-state', 'ready');
      if (reduced(opts)) { host.classList.add('hc-lab-rm'); } else { host.classList.remove('hc-lab-rm'); }
      if (D.readiness) { host.appendChild(readinessBlock(D.readiness)); }
      var hasChart = D.series.length >= 3;
      if (hasChart) { host.appendChild(chartBlock(D.series)); }
      var row = H('div', 'hc-lab-row2');
      if (D.acwr) { row.appendChild(acwrBlock(D.acwr)); }
      if (D.weekly.length) { row.appendChild(weeklyBlock(D.weekly)); }
      if (row.firstChild) { host.appendChild(row); }
      host.appendChild(footer(D));
      host.classList.remove('hc-lab-in');
      if (hasChart) {
        buildChartSvg();
        var w = windowFor(D.series.length, rangeLen, view && entered ? view.end : undefined); view = targetView(w.start, w.end); draw(view);
      }
      void host.offsetWidth;
      if (reduced(opts)) { host.classList.add('hc-lab-in'); } else { twoFrames(function () { host.classList.add('hc-lab-in'); }); }
      entered = true;
    }

    if (typeof root.ResizeObserver === 'function') {
      ro = new root.ResizeObserver(function () {
        if (destroyed || !D || !N.svgHost) { return; }
        var w = Math.floor(N.svgHost.clientWidth); if (w > 0 && Math.abs(w - lastW) > 6) { schedule('rs', function () { var keep = view; buildChartSvg(); view = keep; draw(view); N.svg.querySelectorAll('.hc-lab-draw,.hc-lab-fade').forEach(function (n) { n.style.transition = 'none'; }); host.classList.add('hc-lab-in'); }); }
      });
      ro.observe(host);
    }
    render(null);
    return {
      set: function (data) { if (!destroyed) { render(data); } },
      destroy: function () {
        destroyed = true; if (ro) { ro.disconnect(); } if (tween) { root.cancelAnimationFrame(tween); }
        Object.keys(rafs).forEach(function (k) { if (rafs[k]) { root.cancelAnimationFrame(rafs[k]); } });
        root.document.removeEventListener('pointerdown', docDown); if (host.parentNode) { host.parentNode.removeChild(host); }
      }
    };
  }

  var api = { mount: mount, _pure: { readinessBand: readinessBand, readinessAngle: readinessAngle, acwrBand: acwrBand, acwrAngle: acwrAngle, ACWR_ZONES: ACWR_ZONES, formState: formState, confidenceLevel: confidenceLevel,
    monotonePath: monotonePath, niceTicks: niceTicks, windowFor: windowFor, viewDomain: viewDomain, chartGeom: chartGeom, weeklyBars: weeklyBars, xTickIdx: xTickIdx, tooltipRows: tooltipRows,
    easeOutCubic: easeOutCubic, easeInOutCubic: easeInOutCubic, arcPath: arcPath, polar: polar, normalize: normalize, DIAL_START: DIAL_START, DIAL_SPAN: DIAL_SPAN } };
  root.HCLoad = api;
  if (typeof module === 'object' && module.exports) { module.exports = api; }
})(typeof window !== 'undefined' ? window : typeof self !== 'undefined' ? self : this);
