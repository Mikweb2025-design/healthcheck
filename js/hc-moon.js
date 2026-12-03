/* Health Check – HCMoon: 24-hour sleep dial (night-sky ring, bedtime window, wind-down, usual midpoint, last night, animated moon,
 * sleep debt count-up with 14-day pay-down arc, chronotype badge, social-jet-lag chip). Plain SVG + CSS, no dependencies.
 * Pure helpers are exported (HCMoon._pure) for node tests. Docs: docs/dev/analytics-ui.md */
(function (root) {
  'use strict';
  var NS = 'http://www.w3.org/2000/svg';
  var DAY = 1440, CX = 200, CY = 200;
  var R_OUT = 172, R_IN = 136, R_MID = 154, R_WIN = 168, R_LAST = 141, R_LABEL = 189, R_PAY = 122;
  var uidN = 0;

  /* ---------------- pure helpers ---------------- */
  function clamp(v, lo, hi) { return Math.max(lo, Math.min(hi, v)); }
  function mod(a, n) { return ((a % n) + n) % n; }
  /* number = minutes since local midnight; "HH:MM"; ISO date-time (the wall-clock part is used as written, no timezone conversion) */
  function toMinutes(v) {
    if (v === null || v === undefined || v === '') { return null; }
    if (typeof v === 'number') { return isNaN(v) ? null : mod(v, DAY); }
    var s = String(v), m = /[T ](\d{1,2}):(\d{2})/.exec(s) || /^(\d{1,2}):(\d{2})/.exec(s);
    return m ? mod(+m[1] * 60 + +m[2], DAY) : null;
  }
  function minToAngle(min) { return mod(min, DAY) / DAY * 360; } // 00:00 at the top, clockwise
  function angleToMin(a) { return mod(a, 360) / 360 * DAY; }
  function polar(r, ang, cx, cy) {
    var a = ang * Math.PI / 180; cx = cx === undefined ? CX : cx; cy = cy === undefined ? CY : cy;
    return [cx + r * Math.sin(a), cy - r * Math.cos(a)];
  }
  function f1(n) { return (Math.round(n * 100) / 100).toString(); }
  /* clockwise arc from angle a0 to a1 (degrees); the span wraps around midnight */
  function arcPath(r, a0, a1) {
    var span = mod(a1 - a0, 360);
    if (span < 0.01) { span = 0.01; }
    if (span > 359.9) { var m = polar(r, a0 + 180); var p = polar(r, a0); return 'M' + f1(p[0]) + ' ' + f1(p[1]) + ' A' + r + ' ' + r + ' 0 1 1 ' + f1(m[0]) + ' ' + f1(m[1]) + ' A' + r + ' ' + r + ' 0 1 1 ' + f1(p[0]) + ' ' + f1(p[1]); }
    var s = polar(r, a0), e = polar(r, a0 + span);
    return 'M' + f1(s[0]) + ' ' + f1(s[1]) + ' A' + r + ' ' + r + ' 0 ' + (span > 180 ? 1 : 0) + ' 1 ' + f1(e[0]) + ' ' + f1(e[1]);
  }
  /* annular sector (for the sky gradient) */
  function sectorPath(rIn, rOut, a0, a1) {
    var o0 = polar(rOut, a0), o1 = polar(rOut, a1), i1 = polar(rIn, a1), i0 = polar(rIn, a0), large = mod(a1 - a0, 360) > 180 ? 1 : 0;
    return 'M' + f1(o0[0]) + ' ' + f1(o0[1]) + ' A' + rOut + ' ' + rOut + ' 0 ' + large + ' 1 ' + f1(o1[0]) + ' ' + f1(o1[1]) +
      ' L' + f1(i1[0]) + ' ' + f1(i1[1]) + ' A' + rIn + ' ' + rIn + ' 0 ' + large + ' 0 ' + f1(i0[0]) + ' ' + f1(i0[1]) + ' Z';
  }
  function spanMinutes(from, to) { return mod(to - from, DAY); }
  function midpoint(from, to) { return mod(from + spanMinutes(from, to) / 2, DAY); }
  function pad2(n) { return (n < 10 ? '0' : '') + n; }
  function clock(min) { if (min === null || min === undefined) { return '–'; } min = Math.round(mod(min, DAY)) % DAY; return pad2(Math.floor(min / 60)) + ':' + pad2(min % 60); }
  /* minutes -> "1 h 20 min" / "45 min" (h and min are international symbols; pass opts.fmtDuration to localise) */
  function fmtDur(min) {
    min = Math.round(Math.abs(min));
    var h = Math.floor(min / 60), m = min % 60;
    return h > 0 ? h + ' h ' + pad2(m) + ' min' : m + ' min';
  }
  function easeOutCubic(t) { t = clamp(t, 0, 1); return 1 - Math.pow(1 - t, 3); }
  var SKY = [[0, [11, 16, 48]], [3, [17, 26, 77]], [5, [45, 58, 140]], [6.5, [161, 90, 143]], [8, [227, 154, 114]], [10, [127, 176, 216]], [12, [106, 163, 214]],
    [15, [127, 176, 216]], [17, [224, 138, 106]], [18.5, [161, 79, 138]], [20, [75, 53, 144]], [22, [27, 31, 102]], [24, [11, 16, 48]]];
  /* dusk -> night -> dawn colour of the ring at a minute of the day: [r,g,b] */
  function skyColor(min) {
    var h = mod(min, DAY) / 60;
    for (var i = 1; i < SKY.length; i++) {
      if (h <= SKY[i][0]) {
        var a = SKY[i - 1], b = SKY[i], k = (h - a[0]) / (b[0] - a[0]);
        return [0, 1, 2].map(function (j) { return Math.round(a[1][j] + (b[1][j] - a[1][j]) * k); });
      }
    }
    return SKY[0][1];
  }
  function rgb(c) { return 'rgb(' + c[0] + ',' + c[1] + ',' + c[2] + ')'; }
  /* debt paid down relative to the peak of the history: {progress 0..1, pct, days, trend} */
  function paydown(hist, debt) {
    var h = (hist || []).filter(function (x) { return x && typeof x.debtMin === 'number'; }).slice(-14);
    if (!h.length) { return { progress: 0, pct: 0, days: 0, trend: 'flat' }; }
    var peak = Math.max.apply(null, h.map(function (x) { return x.debtMin; }).concat([debt || 0])), first = h[0].debtMin;
    var progress = peak > 0 ? clamp((peak - debt) / peak, 0, 1) : 0;
    var trend = debt > first + 5 ? 'up' : debt < first - 5 ? 'down' : 'flat';
    return { progress: progress, pct: Math.round(progress * 100), days: h.length, trend: trend };
  }
  function sjlLevel(min) { return min === null || min === undefined ? null : min < 30 ? 'low' : min < 60 ? 'mid' : 'high'; }
  /* moon starts at noon (bottom of the dial) and travels clockwise to the bedtime: absolute degrees, always increasing */
  function moonTravel(bedMin) {
    var start = minToAngle(720), target = minToAngle(bedMin);
    while (target <= start) { target += 360; }
    return { start: start, target: target };
  }
  /* seeded random for the stars: the same sky every time */
  function rng(seed) { return function () { seed |= 0; seed = seed + 0x6D2B79F5 | 0; var t = Math.imul(seed ^ seed >>> 15, 1 | seed); t = t + Math.imul(t ^ t >>> 7, 61 | t) ^ t; return ((t ^ t >>> 14) >>> 0) / 4294967296; }; }
  function stars(n) {
    var rnd = rng(42), out = [];
    while (out.length < n) {
      var m = rnd() * DAY, h = m / 60;
      if (h > 7.2 && h < 19.6) { continue; } // only in the dark part
      var r = R_IN + 5 + rnd() * (R_OUT - R_IN - 10), p = polar(r, minToAngle(m));
      out.push({ x: p[0], y: p[1], r: 0.5 + rnd() * 1.1, dur: 2.4 + rnd() * 3.8, delay: -rnd() * 6, min: 0.15 + rnd() * 0.3 });
    }
    return out;
  }
  function smoothPath(pts) {
    if (pts.length < 2) { return ''; }
    var d = 'M' + f1(pts[0][0]) + ' ' + f1(pts[0][1]);
    for (var i = 0; i < pts.length - 1; i++) {
      var p0 = pts[i - 1] || pts[i], p1 = pts[i], p2 = pts[i + 1], p3 = pts[i + 2] || p2, k = 1 / 6;
      d += ' C' + f1(p1[0] + (p2[0] - p0[0]) * k) + ' ' + f1(p1[1] + (p2[1] - p0[1]) * k) + ' ' + f1(p2[0] - (p3[0] - p1[0]) * k) + ' ' + f1(p2[1] - (p3[1] - p1[1]) * k) + ' ' + f1(p2[0]) + ' ' + f1(p2[1]);
    }
    return d;
  }
  /* normalise the incoming data (time fields to minutes) */
  function normalize(d) {
    d = d || {};
    var w = d.bedtimeWindow || null, ln = d.lastNight || null;
    var from = w ? toMinutes(w.from) : null, to = w ? toMinutes(w.to) : null;
    if (from === null || to === null) { from = to = null; }
    var ls = ln ? toMinutes(ln.start) : null, le = ln ? toMinutes(ln.end) : null;
    var dur = ln && typeof ln.durationMin === 'number' ? ln.durationMin : (ls !== null && le !== null ? spanMinutes(ls, le) : null);
    var usual = toMinutes(d.usualMidpoint), wd = toMinutes(d.windDown);
    var bed = from !== null ? midpoint(from, to) : (usual !== null && typeof d.needMin === 'number' ? mod(usual - d.needMin / 2, DAY) : ls);
    var ch = d.chronotype || null;
    return { needMin: typeof d.needMin === 'number' ? d.needMin : null, debtMin: typeof d.debtMin === 'number' ? d.debtMin : null, history: d.debtHistory || [],
      from: from, to: to, windDown: wd, usual: usual, last: ls !== null && le !== null ? { start: ls, end: le, dur: dur } : null, bed: bed,
      chrono: ch && ch.key ? { key: String(ch.key), mid: toMinutes(ch.midSleepFree) } : null, sjl: typeof d.socialJetlagMin === 'number' ? d.socialJetlagMin : null,
      reg: typeof d.regularitySdMin === 'number' ? d.regularitySdMin : null };
  }

  /* ---------------- DOM helpers ---------------- */
  function S(tag, attrs, kids) {
    var el = root.document.createElementNS(NS, tag);
    if (attrs) { Object.keys(attrs).forEach(function (k) { var v = attrs[k]; if (v === null || v === undefined || v === false) { return; } if (k === 'text') { el.textContent = String(v); } else { el.setAttribute(k, String(v)); } }); }
    (kids || []).forEach(function (c) { if (c) { el.appendChild(c); } });
    return el;
  }
  function H(tag, cls, text, kids) {
    var el = root.document.createElement(tag);
    if (cls) { el.className = cls; }
    if (text !== undefined && text !== null) { el.textContent = String(text); }
    (kids || []).forEach(function (c) { if (c) { el.appendChild(typeof c === 'string' ? root.document.createTextNode(c) : c); } });
    return el;
  }
  function reduced(opts) {
    if (opts && typeof opts.reducedMotion === 'boolean') { return opts.reducedMotion; }
    try { return root.matchMedia('(prefers-reduced-motion: reduce)').matches; } catch (e) { return false; }
  }
  function tt(opts) { return opts && typeof opts.t === 'function' ? opts.t : function (k) { return k; }; }

  /* ---------------- widget ---------------- */
  function mount(el, opts) {
    opts = opts || {};
    var t = tt(opts), fdur = typeof opts.fmtDuration === 'function' ? opts.fmtDuration : fmtDur;
    var uid = 'hcm' + (++uidN), raf = 0, prev = null, destroyed = false, timers = [];
    var host = H('div', 'hc-lab hc-lab-moon');
    el.appendChild(host);

    function cancelAnim() { if (raf) { root.cancelAnimationFrame(raf); raf = 0; } timers.forEach(clearTimeout); timers = []; }
    function countUp(node, from, to, ms, fmt, rm) {
      if (rm || !root.requestAnimationFrame || from === to) { node.textContent = fmt(to); return; }
      var t0 = null; node.textContent = fmt(from);
      (function step(ts) {
        if (destroyed) { return; }
        if (t0 === null) { t0 = ts; }
        var p = Math.min(1, (ts - t0) / ms);
        node.textContent = fmt(from + (to - from) * easeOutCubic(p));
        if (p < 1) { raf = root.requestAnimationFrame(step); } else { raf = 0; }
      })(root.performance.now());
    }

    function render(raw) {
      cancelAnim();
      var d = normalize(raw), rm = reduced(opts);
      while (host.firstChild) { host.removeChild(host.firstChild); }
      if (!d || (d.debtMin === null && !d.last && d.from === null && d.usual === null)) {
        host.appendChild(H('div', 'hc-lab-empty', null, [H('div', 'hc-lab-empty-ill', '☾'), H('strong', '', t('moon_empty_title')), H('p', 'hc-lab-muted', t('moon_empty_text'))]));
        host.setAttribute('data-state', 'empty'); prev = null; return;
      }
      host.setAttribute('data-state', 'ready');
      var debt = d.debtMin === null ? 0 : d.debtMin;
      var pay = paydown(d.history, debt);
      var svg = S('svg', { viewBox: '0 0 400 400', class: 'hc-lab-moon-svg', role: 'img', 'aria-label': ariaText(d) });
      var defs = S('defs');
      defs.appendChild(S('linearGradient', { id: uid + 'w', x1: 0, y1: 0, x2: 1, y2: 1 }, [S('stop', { offset: '0%', 'stop-color': '#c4b5fd' }), S('stop', { offset: '100%', 'stop-color': '#818cf8' })]));
      defs.appendChild(S('linearGradient', { id: uid + 'l', x1: 0, y1: 0, x2: 1, y2: 1 }, [S('stop', { offset: '0%', 'stop-color': '#5eead4' }), S('stop', { offset: '100%', 'stop-color': '#38bdf8' })]));
      defs.appendChild(S('radialGradient', { id: uid + 'm', cx: '38%', cy: '34%', r: '75%' }, [S('stop', { offset: '0%', 'stop-color': '#fffdf2' }), S('stop', { offset: '100%', 'stop-color': '#f1d98a' })]));
      defs.appendChild(S('filter', { id: uid + 'g', x: '-30%', y: '-30%', width: '160%', height: '160%' }, [S('feGaussianBlur', { stdDeviation: 4 })]));
      defs.appendChild(S('filter', { id: uid + 'h', x: '-200%', y: '-200%', width: '500%', height: '500%' }, [S('feGaussianBlur', { stdDeviation: 7 })]));
      defs.appendChild(S('mask', { id: uid + 'k', maskUnits: 'userSpaceOnUse', x: CX - 20, y: CY - R_MID - 20, width: 40, height: 40 }, [
        S('rect', { x: CX - 20, y: CY - R_MID - 20, width: 40, height: 40, fill: '#fff' }), S('circle', { cx: CX + 5.5, cy: CY - R_MID - 3, r: 8.6, fill: '#000' })]));
      svg.appendChild(defs);

      svg.appendChild(S('circle', { cx: CX, cy: CY, r: R_IN - 1.5, class: 'hc-lab-disc' }));
      // sky: 96 sectors, dusk -> night -> dawn
      var sky = S('g', { class: 'hc-lab-sky', 'aria-hidden': 'true' });
      for (var i = 0; i < 96; i++) {
        var m0 = i * 15, col = rgb(skyColor(m0 + 7.5));
        sky.appendChild(S('path', { d: sectorPath(R_IN, R_OUT, minToAngle(m0) - 0.6, minToAngle(m0 + 15) + 0.6), fill: col, stroke: col, 'stroke-width': 0.8 }));
      }
      svg.appendChild(sky);
      var st = S('g', { 'aria-hidden': 'true' });
      stars(34).forEach(function (s) { st.appendChild(S('circle', { cx: f1(s.x), cy: f1(s.y), r: f1(s.r), class: 'hc-lab-star', style: '--tw:' + f1(s.dur) + 's;--td:' + f1(s.delay) + 's;--tm:' + f1(s.min) })); });
      svg.appendChild(st);
      // hour ticks and labels
      var tk = S('g', { 'aria-hidden': 'true' });
      for (var h = 0; h < 24; h++) {
        var major = h % 6 === 0, a = h * 15, p1 = polar(R_OUT, a), p2 = polar(R_OUT - (major ? 8 : 4), a);
        tk.appendChild(S('line', { x1: f1(p1[0]), y1: f1(p1[1]), x2: f1(p2[0]), y2: f1(p2[1]), class: major ? 'hc-lab-tick hc-lab-tick-major' : 'hc-lab-tick' }));
        if (major) { var lp = polar(R_LABEL, a); tk.appendChild(S('text', { x: f1(lp[0]), y: f1(lp[1] + 4), 'text-anchor': 'middle', class: 'hc-lab-hour', text: pad2(h) })); }
      }
      var sp = polar(R_MID, 180); tk.appendChild(S('circle', { cx: f1(sp[0]), cy: f1(sp[1]), r: 4.5, class: 'hc-lab-sun' }));
      svg.appendChild(tk);

      var arcs = S('g', { class: 'hc-lab-arcs' });
      var delay = 0.15;
      function drawArc(path, cls, w, stroke, delaySec, title, filter) {
        var g = S('g');
        if (filter) { g.appendChild(S('path', { d: path, pathLength: 1, class: 'hc-lab-draw hc-lab-glow ' + cls + '-glow', 'stroke-width': w + 8, stroke: stroke, fill: 'none', 'stroke-linecap': 'round', filter: 'url(#' + uid + filter + ')', style: '--dl:' + delaySec + 's' })); }
        var p = S('path', { d: path, pathLength: 1, class: 'hc-lab-draw ' + cls, 'stroke-width': w, stroke: stroke, fill: 'none', 'stroke-linecap': 'round', style: '--dl:' + delaySec + 's' }, [title ? S('title', { text: title }) : null]);
        g.appendChild(p); arcs.appendChild(g);
      }
      if (d.from !== null) {
        drawArc(arcPath(R_WIN, minToAngle(d.from), minToAngle(d.from) + spanMinutes(d.from, d.to)), 'hc-lab-window', 8, 'url(#' + uid + 'w)', delay, t('moon_bedtime') + ' ' + clock(d.from) + '–' + clock(d.to), 'g');
        delay += 0.2;
      }
      if (d.windDown !== null) {
        var wdTo = d.from !== null ? minToAngle(d.from) : minToAngle(d.windDown + 30);
        arcs.appendChild(S('path', { d: arcPath(R_WIN, minToAngle(d.windDown), wdTo), class: 'hc-lab-wd hc-lab-fade', fill: 'none', 'stroke-width': 3, 'stroke-linecap': 'round', style: '--dl:' + (delay + 0.3) + 's' }));
        var wp = polar(R_WIN, minToAngle(d.windDown));
        arcs.appendChild(S('g', { class: 'hc-lab-fade', style: '--dl:' + (delay + 0.4) + 's' }, [S('circle', { cx: f1(wp[0]), cy: f1(wp[1]), r: 7, class: 'hc-lab-wdmark' }, [S('title', { text: t('moon_winddown') + ' ' + clock(d.windDown) })]), S('circle', { cx: f1(wp[0]), cy: f1(wp[1]), r: 2.6, class: 'hc-lab-wddot' })]));
      }
      if (d.last) {
        drawArc(arcPath(R_LAST, minToAngle(d.last.start), minToAngle(d.last.start) + spanMinutes(d.last.start, d.last.end)), 'hc-lab-last', 8, 'url(#' + uid + 'l)', delay + 0.1, t('moon_last') + ' ' + clock(d.last.start) + '–' + clock(d.last.end), 'g');
      }
      svg.appendChild(arcs);
      if (d.usual !== null) {
        var ua = minToAngle(d.usual), u1 = polar(R_OUT + 1, ua), u2 = polar(R_IN - 11, ua), u3 = polar(R_IN - 9, ua);
        svg.appendChild(S('g', { class: 'hc-lab-mid hc-lab-fade', style: '--dl:' + (delay + 0.5) + 's' }, [
          S('line', { x1: f1(u1[0]), y1: f1(u1[1]), x2: f1(u2[0]), y2: f1(u2[1]), class: 'hc-lab-mid-line' }),
          S('path', { d: 'M' + f1(u3[0]) + ' ' + f1(u3[1]) + ' l-5 -7 l10 0 z', transform: 'rotate(' + f1(ua) + ' ' + f1(u3[0]) + ' ' + f1(u3[1]) + ')', class: 'hc-lab-mid-tri' }), S('title', { text: t('moon_usual') + ' ' + clock(d.usual) })]));
      }
      // moon
      var moonG = null, moonIn = null, trail = null;
      if (d.bed !== null) {
        var tr = moonTravel(d.bed), from = tr.start;
        if (prev && prev.angle !== undefined) { from = prev.angle; while (tr.target < from) { tr.target += 360; } }
        trail = S('path', { d: arcPath(R_MID, minToAngle(720), minToAngle(720) + (tr.target - tr.start)), pathLength: 1, class: 'hc-lab-trail hc-lab-draw', fill: 'none', 'stroke-width': 2, 'stroke-linecap': 'round', style: '--dl:.3s' });
        svg.appendChild(trail);
        moonG = S('g', { class: 'hc-lab-moon-rot', style: 'transform-origin:' + CX + 'px ' + CY + 'px;transform:rotate(' + f1(rm ? tr.target : from) + 'deg)' });
        moonIn = S('g', { class: 'hc-lab-moon-rot', style: 'transform-origin:' + CX + 'px ' + (CY - R_MID) + 'px;transform:rotate(' + f1(-(rm ? tr.target : from)) + 'deg)' }, [
          S('circle', { cx: CX, cy: CY - R_MID, r: 17, class: 'hc-lab-moon-halo', filter: 'url(#' + uid + 'h)' }),
          S('g', { mask: 'url(#' + uid + 'k)' }, [S('circle', { cx: CX, cy: CY - R_MID, r: 10.5, fill: 'url(#' + uid + 'm)' })]),
          S('title', { text: t('moon_tonight') + ' ' + clock(d.bed) })]);
        moonG.appendChild(moonIn); svg.appendChild(moonG);
        prev = { bed: d.bed, angle: tr.target };
        if (!rm) {
          root.requestAnimationFrame(function () { root.requestAnimationFrame(function () {
            if (destroyed) { return; }
            moonG.style.transform = 'rotate(' + f1(tr.target) + 'deg)'; moonIn.style.transform = 'rotate(' + f1(-tr.target) + 'deg)';
          }); });
        }
      } else { prev = null; }
      // centre
      var fin = debt < 0 ? '+' + fdur(-debt) : debt > 0 ? '−' + fdur(debt) : fdur(0);
      var fs = fin.length <= 8 ? 40 : fin.length <= 10 ? 33 : 27;
      var ctr = S('g', { class: 'hc-lab-centre' });
      ctr.appendChild(S('text', { x: CX, y: 157, 'text-anchor': 'middle', class: 'hc-lab-debt-label', text: debt > 0 ? t('moon_debt') : debt < 0 ? t('moon_surplus') : t('moon_no_debt') }));
      var num = S('text', { x: CX, y: 160 + fs * 0.95, 'text-anchor': 'middle', class: 'hc-lab-debt-num', 'font-size': fs, text: fin });
      ctr.appendChild(num);
      var capY = 160 + fs * 0.95 + 24;
      if (d.history.length > 1 && pay.days) {
        ctr.appendChild(S('text', { x: CX, y: capY, 'text-anchor': 'middle', class: 'hc-lab-debt-cap hc-lab-cap-' + pay.trend, text: pay.trend === 'up' ? t('moon_paydown_up', { days: pay.days }) : t('moon_paydown', { pct: pay.pct, days: pay.days }) }));
        var hs = d.history.slice(-14), hv = hs.map(function (x) { return x.debtMin; }), lo = Math.min.apply(null, hv), hi = Math.max.apply(null, hv), rg = Math.max(1, hi - lo);
        var pts = hs.map(function (x, k) { return [CX - 46 + 92 * k / Math.max(1, hs.length - 1), capY + 30 - 20 * (x.debtMin - lo) / rg]; });
        if (hs.length > 1) {
          var line = S('path', { d: smoothPath(pts), class: 'hc-lab-spark hc-lab-draw', pathLength: 1, fill: 'none', 'stroke-width': 2, 'stroke-linecap': 'round', style: '--dl:.7s' });
          ctr.appendChild(line);
          ctr.appendChild(S('circle', { cx: f1(pts[pts.length - 1][0]), cy: f1(pts[pts.length - 1][1]), r: 3, class: 'hc-lab-spark-dot hc-lab-fade', style: '--dl:1.6s' }));
        }
      }
      svg.appendChild(ctr);
      // pay-down gauge (300 degrees, gap at the bottom)
      var g0 = 210, g1 = 510, gp = arcPath(R_PAY, g0, g1);
      svg.appendChild(S('path', { d: gp, class: 'hc-lab-pd-track', fill: 'none', 'stroke-width': 3, 'stroke-linecap': 'round', 'aria-hidden': 'true' }));
      svg.appendChild(S('path', { d: gp, pathLength: 1, class: 'hc-lab-pd-fill hc-lab-draw', fill: 'none', 'stroke-width': 3, 'stroke-linecap': 'round', style: '--dl:.4s;--off:' + f1(1 - pay.progress) }));
      var stage = H('div', 'hc-lab-moon-stage');
      stage.appendChild(svg);
      host.appendChild(stage);

      // chips
      var chips = H('div', 'hc-lab-chips');
      if (d.chrono) {
        var cname = t('moon_chrono_' + d.chrono.key); if (cname === 'moon_chrono_' + d.chrono.key) { cname = d.chrono.key.replace(/_/g, ' '); }
        chips.appendChild(H('div', 'hc-lab-chip hc-lab-chip-chrono', null, [H('span', 'hc-lab-chip-ico', d.chrono.key.indexOf('late') >= 0 ? '☾' : d.chrono.key.indexOf('early') >= 0 ? '☀' : '◐'),
          H('span', 'hc-lab-chip-body', null, [H('strong', '', cname), d.chrono.mid !== null ? H('small', 'hc-lab-muted', t('moon_midfree', { time: clock(d.chrono.mid) })) : null])]));
      }
      var lv = sjlLevel(d.sjl);
      if (lv) {
        chips.appendChild(H('div', 'hc-lab-chip hc-lab-sjl hc-lab-sjl-' + lv, null, [H('span', 'hc-lab-chip-ico', lv === 'low' ? '✓' : lv === 'mid' ? '◔' : '!'),
          H('span', 'hc-lab-chip-body', null, [H('strong', '', t('moon_sjl')), H('small', '', fdur(d.sjl) + ' · ' + t('moon_sjl_' + lv))])]));
      }
      if (d.reg !== null) {
        chips.appendChild(H('div', 'hc-lab-chip', null, [H('span', 'hc-lab-chip-ico', '≈'), H('span', 'hc-lab-chip-body', null, [H('strong', '', t('moon_reg')), H('small', 'hc-lab-muted', '±' + fdur(d.reg))])]));
      }
      if (chips.firstChild) { host.appendChild(chips); }
      // legend
      var leg = H('ul', 'hc-lab-legend');
      [['window', d.from !== null, t('moon_bedtime')], ['wd', d.windDown !== null, t('moon_winddown')], ['mid', d.usual !== null, t('moon_usual')], ['last', !!d.last, t('moon_last')]].forEach(function (x) {
        if (x[1]) { leg.appendChild(H('li', '', null, [H('i', 'hc-lab-sw hc-lab-sw-' + x[0]), x[2]])); }
      });
      host.appendChild(leg);
      // screen reader list with the same facts
      var sr = H('ul', 'hc-lab-sr');
      if (d.from !== null) { sr.appendChild(H('li', '', t('moon_sr_window', { from: clock(d.from), to: clock(d.to) }))); }
      if (d.windDown !== null) { sr.appendChild(H('li', '', t('moon_sr_winddown', { time: clock(d.windDown) }))); }
      if (d.usual !== null) { sr.appendChild(H('li', '', t('moon_sr_usual', { time: clock(d.usual) }))); }
      if (d.last) { sr.appendChild(H('li', '', t('moon_sr_last', { from: clock(d.last.start), to: clock(d.last.end), dur: fdur(d.last.dur) }))); }
      host.appendChild(sr);

      // entrance
      var finishIn = function () { if (!destroyed) { host.classList.add('hc-lab-in'); } };
      if (rm) { finishIn(); num.textContent = fin; } else {
        void host.offsetWidth; root.requestAnimationFrame(function () { root.requestAnimationFrame(finishIn); });
        countUp(num, 0, Math.abs(debt), 1500, function (v) { return debt < 0 ? '+' + fdur(v) : debt > 0 ? '−' + fdur(v) : fdur(v); }, false);
      }
      if (prev) { prev.debt = debt; }
    }
    function ariaText(d) {
      var parts = [t('moon_title')];
      if (d.debtMin !== null) { parts.push((d.debtMin > 0 ? t('moon_debt') : d.debtMin < 0 ? t('moon_surplus') : t('moon_no_debt')) + ' ' + (d.debtMin ? fdur(d.debtMin) : '')); }
      if (d.bed !== null) { parts.push(t('moon_tonight') + ' ' + clock(d.bed)); }
      return parts.join('. ');
    }
    render(null);
    return {
      set: function (data) { if (!destroyed) { render(data); } },
      destroy: function () { destroyed = true; cancelAnim(); if (host.parentNode) { host.parentNode.removeChild(host); } }
    };
  }

  var api = { mount: mount, _pure: { toMinutes: toMinutes, minToAngle: minToAngle, angleToMin: angleToMin, polar: polar, arcPath: arcPath, sectorPath: sectorPath, spanMinutes: spanMinutes,
    midpoint: midpoint, clock: clock, fmtDur: fmtDur, skyColor: skyColor, paydown: paydown, sjlLevel: sjlLevel, moonTravel: moonTravel, easeOutCubic: easeOutCubic, stars: stars,
    smoothPath: smoothPath, normalize: normalize } };
  root.HCMoon = api;
  if (typeof module === 'object' && module.exports) { module.exports = api; }
})(typeof window !== 'undefined' ? window : typeof self !== 'undefined' ? self : this);
