/* Health Check – "Body clock" (Innere Uhr / Orologio interno / Reloj interno): the person's own 24-hour rhythm on one dial.
 * Every night of a four-week window is a fine translucent arc (oldest inside, newest outside; free days carry round end points and
 * another colour), the usual sleep window glows behind them, the outer bars show the hours with the most steps, a hand shows now.
 * A slider moves the window week by week through up to six months. Everything is computed by the server (Domain/BodyClock.php) when
 * the view opens; the answer holds keys and numbers and this file words and draws it. Nothing is stored or sent anywhere.
 * Plain DOM + SVG, text only through textContent. Pure helpers are exported (HC.clockdial._pure) for node tests. */
(function (root) {
  'use strict';
  var HC = root.HC = root.HC || {}, h = HC.h;
  var t = function (k, p) { return HC.i18n.t(k, p); };
  var doc = root.document;
  var NS = 'http://www.w3.org/2000/svg';
  var B = HC.clockdial = { S: null };

  /* ====================================================== pure helpers ====================================================== */
  var DAY = 1440, C = 300; // the dial is drawn on 600 x 600, midnight on top, clockwise
  var R = { in: 124, out: 208, ghost: 215, act0: 223, act1: 253, lab: 275 };
  var BACK = 4; // frames are a week apart: four frames back = the four weeks before

  function mod(v) { return ((v % DAY) + DAY) % DAY; }
  function hhmm(m) {
    if (m === null || m === undefined || isNaN(m)) { return '–'; }
    m = mod(Math.round(m));
    var a = Math.floor(m / 60), b = m % 60;
    return (a < 10 ? '0' : '') + a + ':' + (b < 10 ? '0' : '') + b;
  }
  /* signed way from a to b on the clock, -720..719 */
  function diff(a, b) { var d = mod(b - a); return d >= 720 ? d - DAY : d; }
  function r1(v) { return Math.round(v * 100) / 100; }
  function pt(min, r) { var a = min / DAY * 2 * Math.PI; return [r1(C + r * Math.sin(a)), r1(C - r * Math.cos(a))]; }
  /* clockwise arc from minute a to minute b */
  function arc(a, b, r) {
    var len = mod(b - a), p = pt(a, r), q = pt(b, r);
    return 'M' + p[0] + ' ' + p[1] + 'A' + r + ' ' + r + ' 0 ' + (len > 720 ? 1 : 0) + ' 1 ' + q[0] + ' ' + q[1];
  }
  function wedge(a, b, r0, r) {
    var big = mod(b - a) > 720 ? 1 : 0, p = pt(a, r), q = pt(b, r), u = pt(b, r0), v = pt(a, r0);
    return 'M' + p.join(' ') + 'A' + r + ' ' + r + ' 0 ' + big + ' 1 ' + q.join(' ') + 'L' + u.join(' ') + 'A' + r0 + ' ' + r0 + ' 0 ' + big + ' 0 ' + v.join(' ') + 'Z';
  }
  function dayNum(iso) { var p = String(iso).split('-'); return Date.UTC(+p[0], +p[1] - 1, +p[2]) / 86400000; }
  function nightsOf(d, f) { return d.nights.filter(function (n) { return n.d >= f.from && n.d <= f.to; }); }
  /* radius by date, not by count: a missing night leaves a gap */
  function radiusOf(f, day, win) { return r1(R.in + 3 + (dayNum(day) - dayNum(f.from)) * (R.out - R.in - 6) / Math.max(1, win - 1)); }
  function before(d, i) { var p = d.frames[i - BACK]; return p && p.status === 'ok' ? p : null; }
  function spanText(f) { return t('clk.span', { a: HC.day(f.from), b: HC.day(f.to) }); }

  /* { line, proof } of the finding at the top */
  function finding(d) {
    var f = d.finding, k = f.key, now = d.frames[d.frames.length - 1], prev = d.frames.length ? before(d, d.frames.length - 1) : null;
    var p = { v: f.min !== undefined ? HC.hm(f.min) : '', n: HC.num(f.n, 0), need: HC.num(d.minNights, 0), sd: HC.hm(f.sd), before: HC.hm(f.before), mid: now ? hhmm(now.mid) : '' };
    var proof = '';
    if (k === 'empty' || k === 'few' || k === 'scattered') { proof = t('clk.p.' + k, p); }
    else if (k === 'jetlag' || k === 'jetlag_rev') { proof = t('clk.p.jetlag', { a: hhmm(now.work.mid), n: HC.num(now.work.n, 0), b: hhmm(now.free.mid), m: HC.num(now.free.n, 0) }); }
    else if (k === 'alone') { proof = t('clk.p.alone', { n: HC.num(now.used, 0), need: p.need }); }
    else { proof = t('clk.p.compare', { a: hhmm(prev.mid), n: HC.num(prev.used, 0), b: hhmm(now.mid), m: HC.num(now.used, 0) }); }
    return { line: t('clk.f.' + k, p), proof: proof };
  }
  /* the facts beside the dial: label, value, detail, comparison with the four weeks before */
  function facts(d, i) {
    var f = d.frames[i], b = before(d, i), out = [];
    var was = function (txt) { return b && txt ? t('clk.was', { v: txt }) : ''; };
    var add = function (key, v, sub, cmp) { out.push({ key: key, label: t('clk.k.' + key), v: v, sub: sub || '', was: cmp || '' }); };
    if (f.status === 'ok') {
      if (f.jetlag !== null) {
        add('work', hhmm(f.work.mid), t('clk.nights', { n: HC.num(f.work.n, 0) }), was(b && b.work.mid !== null ? hhmm(b.work.mid) : ''));
        add('free', hhmm(f.free.mid), t('clk.nights', { n: HC.num(f.free.n, 0) }), was(b && b.free.mid !== null ? hhmm(b.free.mid) : ''));
        add('jetlag', HC.hm(Math.abs(f.jetlag)), f.jetlag === 0 ? t('clk.same') : t(f.jetlag > 0 ? 'clk.jl.later' : 'clk.jl.earlier'), was(b && b.jetlag !== null ? HC.hm(Math.abs(b.jetlag)) : ''));
      } else {
        add('mid', hhmm(f.mid), t('clk.jl.need', { w: HC.num(d.minWork, 0), f: HC.num(d.minFree, 0) }), was(b ? hhmm(b.mid) : ''));
      }
      add('spread', '±' + HC.hm(f.sd), t('clk.spread.sub'), was(b ? '±' + HC.hm(b.sd) : ''));
    } else if (f.status === 'scattered') {
      add('spread', '±' + HC.hm(f.sd), t('clk.spread.sub'), '');
    } else {
      add('count', HC.num(f.used, 0) + ' / ' + HC.num(d.minNights, 0), t('clk.count.sub'), '');
    }
    var a = d.activity;
    if (a.kind === 'none') { add('active', '–', t('clk.act.none'), ''); }
    else { add('active', hhmm(a.peakFrom) + '–' + hhmm(a.peakTo), t('clk.act.' + a.kind, { n: HC.num(a.n, 0) }), ''); }
    return out;
  }
  function frameText(d, i) {
    var f = d.frames[i];
    if (f.status !== 'ok') { return spanText(f) + '. ' + t(f.status === 'scattered' ? 'clk.f.scattered' : 'clk.f.few', { n: HC.num(f.used, 0), need: HC.num(d.minNights, 0) }); }
    return spanText(f) + '. ' + t('clk.c.usual') + ' ' + hhmm(f.start) + '–' + hhmm(f.end) + ', ' + t('clk.c.mid', { v: hhmm(f.mid) }) +
      (f.jetlag === null ? '' : ', ' + t('clk.k.jetlag') + ' ' + HC.hm(Math.abs(f.jetlag)));
  }
  function notes(d) {
    var out = [];
    d.runs.forEach(function (r) {
      out.push(t(r.off > 0 ? 'clk.run.later' : 'clk.run.earlier', { n: HC.num(r.n, 0), a: HC.day(r.from), b: HC.day(r.to), v: HC.hm(Math.abs(r.off)) }) + ' ' + t(r.setAside ? 'clk.run.aside' : 'clk.run.kept'));
    });
    d.dst.forEach(function (c) { out.push(t(c.min > 0 ? 'clk.dst.fwd' : 'clk.dst.back', { d: HC.day(c.d) })); });
    return out;
  }
  /* minute of the day in the account's time zone */
  function nowMinute(date, tz) {
    try {
      var o = {};
      new Intl.DateTimeFormat('en-GB', { timeZone: tz, hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).formatToParts(date).forEach(function (p) { o[p.type] = +p.value; });
      return mod(o.hour * 60 + o.minute);
    } catch (e) { return date.getHours() * 60 + date.getMinutes(); }
  }
  /* geometry of the course under the dial: middle of sleep on work days and free days, week by week, around one reference */
  function traceLayout(d, W, H, pad) {
    var ok = d.frames.filter(function (f) { return f.status === 'ok'; });
    var X = function (i) { return r1(pad.l + (d.frames.length < 2 ? 0.5 : i / (d.frames.length - 1)) * (W - pad.l - pad.r)); };
    if (!ok.length) { return { X: X, lines: {}, ticks: [], pts: [] }; }
    var ref = ok[ok.length - 1].mid, lo = 0, hi = 0;
    var U = function (m) { return diff(ref, m); };
    var val = { work: function (f) { return f.jetlag === null ? null : f.work.mid; }, free: function (f) { return f.jetlag === null ? null : f.free.mid; }, all: function (f) { return f.jetlag === null ? f.mid : null; } };
    ok.forEach(function (f) { Object.keys(val).forEach(function (k) { var v = val[k](f); if (v !== null) { lo = Math.min(lo, U(v)); hi = Math.max(hi, U(v)); } }); });
    var grow = Math.max(0, (60 - (hi - lo)) / 2); lo -= grow + 8; hi += grow + 8;
    var Y = function (u) { return r1(pad.t + (u - lo) / (hi - lo) * (H - pad.t - pad.b)); }; // later = lower, like a day that goes on
    var lines = { work: '', free: '', all: '' }, pts = [];
    Object.keys(val).forEach(function (k) {
      var pen = false;
      d.frames.forEach(function (f, i) {
        var v = f.status === 'ok' ? val[k](f) : null;
        if (v === null) { pen = false; return; }
        lines[k] += (pen ? 'L' : 'M') + X(i) + ' ' + Y(U(v)); pen = true;
        pts.push({ k: k, i: i, x: X(i), y: Y(U(v)) });
      });
    });
    var step = hi - lo > 300 ? 120 : hi - lo > 130 ? 60 : 30, ticks = [];
    for (var m = Math.ceil((ref + lo) / step) * step; m <= ref + hi; m += step) { ticks.push({ y: Y(m - ref), t: hhmm(m) }); }
    return { X: X, lines: lines, ticks: ticks, pts: pts };
  }

  /* ====================================================== svg bits ====================================================== */
  function s(tag, attrs, kids) {
    var el = doc.createElementNS(NS, tag);
    Object.keys(attrs || {}).forEach(function (k) { if (attrs[k] !== null && attrs[k] !== undefined) { el.setAttribute(k, String(attrs[k])); } });
    (kids || []).forEach(function (c) { if (c) { el.appendChild(c); } });
    return el;
  }
  function txt(x, y, cls, str, anchor) { var el = s('text', { x: x, y: y, class: cls, 'text-anchor': anchor || 'middle' }); el.textContent = str; return el; }
  function icon(d, cls) {
    return s('svg', { viewBox: '0 0 24 24', class: cls, 'aria-hidden': 'true', focusable: 'false' }, [s('path', { d: d, fill: 'none', stroke: 'currentColor', 'stroke-width': 1.8, 'stroke-linecap': 'round', 'stroke-linejoin': 'round' })]);
  }
  var DIAL = 'M12 2.5a9.5 9.5 0 1 0 0 19 9.5 9.5 0 0 0 0-19zM6.6 12A5.4 5.4 0 0 1 15 7.5M12 12l3.6 2.4';
  var PLAY = 'M8 5.5v13l10.5-6.5z', PAUSE = 'M8.5 5.5v13M15.5 5.5v13';
  function reduced() { try { return !!root.matchMedia('(prefers-reduced-motion: reduce)').matches; } catch (e) { return false; } }
  function gradient(tag, id, attrs, stops) { return s(tag, Object.assign({ id: id }, attrs), stops.map(function (x) { return s('stop', { offset: x[0], class: x[1] }); })); }

  /* ====================================================== the dial ====================================================== */
  function buildDial(S) {
    var d = S.data, svg = s('svg', { viewBox: '0 0 600 600', class: 'hc-bc-dial', role: 'img' });
    svg.appendChild(s('defs', {}, [
      gradient('radialGradient', 'hc-bc-face', { cx: '50%', cy: '32%', r: '72%' }, [['0%', 'hc-bc-f0'], ['58%', 'hc-bc-f1'], ['100%', 'hc-bc-f2']]),
      s('filter', { id: 'hc-bc-blur', x: '-30%', y: '-30%', width: '160%', height: '160%' }, [s('feGaussianBlur', { stdDeviation: 14 })])
    ]));
    svg.appendChild(s('circle', { cx: C, cy: C, r: 297, fill: 'url(#hc-bc-face)', class: 'hc-bc-rim' }));
    for (var q = 0; q < 24; q++) {
      var a = pt(q * 60, R.act0 - 3), b = pt(q * 60, q % 3 ? R.act0 + 2 : R.act0 + 6);
      if (d.activity.kind === 'none') { svg.appendChild(s('line', { x1: a[0], y1: a[1], x2: b[0], y2: b[1], class: 'hc-bc-tick' })); }
      if (q % 3 === 0) { var l = pt(q * 60, R.lab); svg.appendChild(txt(l[0], l[1] + 6, 'hc-bc-hour' + (q % 6 ? '' : ' is-main'), (q < 10 ? '0' : '') + q)); }
    }
    svg.appendChild(s('circle', { cx: C, cy: C, r: R.in, class: 'hc-bc-track' }));
    svg.appendChild(s('circle', { cx: C, cy: C, r: R.out, class: 'hc-bc-track' }));
    if (d.activity.kind !== 'none') {
      var max = Math.max.apply(null, d.activity.hours), g = s('g', { class: 'hc-bc-act' });
      d.activity.hours.forEach(function (v, i) {
        var peak = mod(i * 60 - d.activity.peakFrom) < 180;
        g.appendChild(s('path', { d: wedge(i * 60 + 6, i * 60 + 54, R.act0, R.act0 + 2 + (R.act1 - R.act0 - 2) * v / max), class: 'hc-bc-bar' + (peak ? ' is-peak' : '') }));
      });
      svg.appendChild(g);
      S.act = g;
    }
    S.glow = s('path', { class: 'hc-bc-glow', filter: 'url(#hc-bc-blur)' });
    S.band = s('path', { class: 'hc-bc-band' });
    S.nightsEl = s('g', {});
    S.ghost = s('path', { class: 'hc-bc-ghost' });
    S.mWork = s('g', { class: 'hc-bc-m is-work' }, [s('line', { x1: C, x2: C, y1: C - R.in + 4, y2: C - R.out - 3 }), s('path', { d: 'M' + C + ' ' + (C - R.in - 2) + 'l8 9 -8 9 -8 -9z' })]);
    S.mFree = s('g', { class: 'hc-bc-m is-free' }, [s('line', { x1: C, x2: C, y1: C - R.in - 2, y2: C - R.out - 2 }), s('circle', { cx: C, cy: C - R.out - 8, r: 7 })]);
    S.hand = s('g', { class: 'hc-bc-hand' }, [s('line', { x1: C, x2: C, y1: C - 104, y2: C - R.act1 - 2 }), s('circle', { cx: C, cy: C - R.act1 - 2, r: 5.5 })]);
    S.c1 = txt(C, 264, 'hc-bc-c1', ''); S.c2 = txt(C, 304, 'hc-bc-c2', ''); S.c3 = txt(C, 336, 'hc-bc-c3', ''); S.c4 = txt(C, 364, 'hc-bc-c4', '');
    [S.glow, S.band, S.nightsEl, S.ghost, S.mWork, S.mFree, S.hand, S.c1, S.c2, S.c3, S.c4].forEach(function (e) { svg.appendChild(e); });
    S.dial = svg;
    return svg;
  }
  function show(el, on) { el.style.display = on ? '' : 'none'; }
  /* the usual window and the two middles at interpolated positions */
  function place(S, v) {
    show(S.glow, v.start !== null); show(S.band, v.start !== null);
    if (v.start !== null) { S.glow.setAttribute('d', wedge(v.start, v.end, R.in, R.out)); S.band.setAttribute('d', wedge(v.start, v.end, R.in, R.out)); }
    [['mWork', v.work], ['mFree', v.free]].forEach(function (x) {
      show(S[x[0]], x[1] !== null);
      if (x[1] !== null) { S[x[0]].setAttribute('transform', 'rotate(' + r1(x[1] / 4) + ' 300 300)'); }
    });
    S.at = v;
  }
  function target(f) { return { start: f.start, end: f.end, work: f.jetlag === null ? null : f.work.mid, free: f.jetlag === null ? null : f.free.mid }; }
  function glide(S, to) {
    if (S.raf) { root.cancelAnimationFrame(S.raf); S.raf = 0; }
    var from = S.at;
    if (!from || reduced() || !root.requestAnimationFrame) { place(S, to); return; }
    var t0 = null;
    var tick = function (now) {
      if (!S.alive) { return; }
      if (t0 === null) { t0 = now; }
      var k = Math.min(1, (now - t0) / 380), e = 1 - Math.pow(1 - k, 3), v = {};
      Object.keys(to).forEach(function (x) { v[x] = to[x] === null ? null : from[x] === null ? to[x] : mod(from[x] + diff(from[x], to[x]) * e); });
      place(S, v);
      S.raf = k < 1 ? root.requestAnimationFrame(tick) : 0;
    };
    S.raf = root.requestAnimationFrame(tick);
  }
  function drawNights(S, f, first) {
    var g = S.nightsEl, d = S.data;
    while (g.firstChild) { g.removeChild(g.firstChild); }
    nightsOf(d, f).forEach(function (n, i) {
      var r = radiusOf(f, n.d, d.window), aside = f.aside.indexOf(n.d) >= 0;
      var kids = [
        aside ? null : s('path', { d: wedge(n.s, n.e, R.in, R.out), class: 'hc-bc-veil' }),
        s('path', { d: arc(n.s, n.e, r), class: 'hc-bc-arc' })
      ];
      if (n.free) { [n.s, n.e].forEach(function (m) { var p = pt(m, r); kids.push(s('circle', { cx: p[0], cy: p[1], r: 3.1, class: 'hc-bc-end' })); }); }
      var ti = s('title', {});
      ti.textContent = HC.day(n.d) + ' · ' + hhmm(n.s) + '–' + hhmm(n.e) + ' · ' + t(n.free ? 'clk.freeday' : 'clk.workday') + (aside ? ' · ' + t('clk.aside') : '');
      kids.push(ti);
      var el = s('g', { class: 'hc-bc-night ' + (n.free ? 'is-free' : 'is-work') + (aside ? ' is-aside' : '') + (first ? ' is-in' : '') }, kids);
      if (first) { el.style.animationDelay = (i * 22) + 'ms'; }
      g.appendChild(el);
    });
  }
  function setNow(S) {
    var m = nowMinute(new Date(), S.data.tz);
    S.hand.setAttribute('transform', 'rotate(' + m / 4 + ' 300 300)');
    S.c4.textContent = t('clk.c.now', { v: hhmm(m) });
  }

  /* ====================================================== the view ====================================================== */
  function setFrame(S, i, first) {
    var d = S.data, f = d.frames[i], b = before(d, i), last = i === d.frames.length - 1;
    S.i = i;
    drawNights(S, f, first && !reduced());
    glide(S, target(f));
    show(S.ghost, !!b);
    if (b) { S.ghost.setAttribute('d', arc(b.start, b.end, R.ghost)); }
    S.c1.textContent = f.status === 'ok' ? t('clk.c.usual') : t('clk.c.nights');
    S.c2.textContent = f.status === 'ok' ? hhmm(f.start) + '–' + hhmm(f.end) : HC.num(f.used, 0);
    S.c3.textContent = f.status === 'ok' ? t('clk.c.mid', { v: hhmm(f.mid) }) : (f.status === 'few' ? t('clk.c.of', { need: HC.num(d.minNights, 0) }) : '');
    if (S.act) { S.act.setAttribute('class', 'hc-bc-act' + (last ? '' : ' is-off')); }
    S.dial.setAttribute('aria-label', t('clk.dial') + ' ' + frameText(d, i));

    HC.clear(S.factsEl);
    facts(d, i).forEach(function (x) {
      var off = x.key === 'active' && !last;
      S.factsEl.appendChild(h('div', { class: 'hc-bc-fact is-' + x.key + (off ? ' is-off' : '') }, [
        h('dt', {}, [h('span', { class: 'hc-bc-sw', 'aria-hidden': 'true' }), h('span', { text: x.label })]),
        h('dd', { class: 'hc-bc-v', text: off ? '–' : x.v }),
        h('dd', { class: 'hc-bc-sub', text: off ? t('clk.act.latest') : x.sub }),
        x.was ? h('dd', { class: 'hc-bc-was', text: x.was }) : null
      ]));
    });
    show(S.ghostKey, !!b);
    S.spanEl.textContent = spanText(f);
    if (S.range) {
      S.range.value = String(i);
      S.range.setAttribute('aria-valuetext', frameText(d, i));
      S.agoEl.textContent = last ? t('clk.latest') : t(d.frames.length - 1 - i === 1 ? 'clk.ago.one' : 'clk.ago.other', { n: HC.num(d.frames.length - 1 - i, 0) });
      cursor(S);
    }
    if (S.tableOpen) { fillTable(S); }
  }
  function cursor(S) {
    if (!S.cur || !S.L) { return; }
    var x = S.L.X(S.i);
    S.cur.setAttribute('x1', x); S.cur.setAttribute('x2', x);
    S.L.dots.forEach(function (c) { c.el.setAttribute('r', c.i === S.i ? 5 : 2.2); });
  }
  function drawTrace(S) {
    var box = S.traceEl, W = Math.max(260, box.clientWidth || 600), H = 132, pad = { l: 46, r: 14, t: 10, b: 10 };
    if (S.traceW === W) { return; }
    S.traceW = W;
    var L = S.L = traceLayout(S.data, W, H, pad);
    HC.clear(box);
    var svg = s('svg', { viewBox: '0 0 ' + W + ' ' + H, width: W, height: H, class: 'hc-bc-trace', 'aria-hidden': 'true', focusable: 'false' });
    L.ticks.forEach(function (k) { svg.appendChild(s('line', { x1: pad.l, x2: W - pad.r, y1: k.y, y2: k.y, class: 'hc-bc-grid' })); svg.appendChild(txt(pad.l - 8, k.y + 4, 'hc-bc-tt', k.t, 'end')); });
    S.cur = s('line', { y1: 2, y2: H, class: 'hc-bc-cur' });
    svg.appendChild(S.cur);
    ['all', 'work', 'free'].forEach(function (k) { if (L.lines[k]) { svg.appendChild(s('path', { d: L.lines[k], class: 'hc-bc-line is-' + k })); } });
    L.dots = L.pts.map(function (p) { var el = s('circle', { cx: p.x, cy: p.y, r: 2.2, class: 'hc-bc-dot is-' + p.k }); svg.appendChild(el); return { i: p.i, el: el }; });
    box.appendChild(svg);
    S.range.style.marginLeft = (pad.l - 11) + 'px';
    S.range.style.width = (W - pad.l - pad.r + 22) + 'px';
    cursor(S);
  }
  function stop(S) {
    if (S.timer) { root.clearInterval(S.timer); S.timer = 0; }
    if (S.playBtn) { HC.clear(S.playBtn).appendChild(icon(PLAY, 'hc-bc-pico')); S.playBtn.setAttribute('aria-label', t('clk.play')); }
  }
  function play(S) {
    if (S.timer) { stop(S); return; }
    var n = S.data.frames.length;
    if (S.i >= n - 1) { setFrame(S, 0); }
    HC.clear(S.playBtn).appendChild(icon(PAUSE, 'hc-bc-pico')); S.playBtn.setAttribute('aria-label', t('clk.pause'));
    S.timer = root.setInterval(function () {
      if (!S.alive || S.i >= n - 1) { stop(S); return; }
      setFrame(S, S.i + 1);
      if (S.i >= n - 1) { stop(S); }
    }, 620);
  }
  function scrubber(S) {
    var n = S.data.frames.length;
    S.playBtn = h('button', { type: 'button', class: 'hc-btn hc-bc-play', onclick: function () { play(S); } });
    S.agoEl = h('span', { class: 'hc-bc-ago' });
    S.traceEl = h('div', { class: 'hc-bc-tracebox' });
    S.range = h('input', { type: 'range', class: 'hc-bc-range', min: '0', max: String(n - 1), step: '1', 'aria-label': t('clk.scrub') });
    S.range.addEventListener('input', function () { stop(S); setFrame(S, +S.range.value); });
    stop(S);
    return h('div', { class: 'hc-bc-scrub' }, [
      h('div', { class: 'hc-bc-scrubhead' }, [S.playBtn, h('div', { class: 'hc-bc-scrubtext' }, [h('h3', { text: t('clk.course') }), h('p', { class: 'hc-muted hc-small', text: t('clk.course.sub') })]), S.agoEl]),
      S.traceEl, S.range
    ]);
  }
  function key(cls, label) { return h('li', { class: 'hc-bc-key ' + cls }, [h('i', { 'aria-hidden': 'true' }), h('span', { text: label })]); }
  function fillTable(S) {
    var f = S.data.frames[S.i];
    HC.clear(S.tableEl).appendChild(h('table', { class: 'hc-table hc-small hc-bc-table' }, [
      h('caption', { class: 'hc-muted hc-small', text: spanText(f) }),
      h('thead', {}, [h('tr', {}, [h('th', { scope: 'col', text: t('clk.t.day') }), h('th', { scope: 'col', text: t('clk.t.sleep') }), h('th', { scope: 'col', text: t('clk.t.mid') })])]),
      h('tbody', {}, nightsOf(S.data, f).reverse().map(function (n) {
        return h('tr', {}, [h('td', {}, [h('span', { text: HC.day(n.d) }), h('span', { class: 'hc-muted', text: ' · ' + t(n.free ? 'clk.freeday' : 'clk.workday') + (f.aside.indexOf(n.d) >= 0 ? ' · ' + t('clk.aside') : '') })]),
          h('td', { class: 'hc-num', text: hhmm(n.s) + '–' + hhmm(n.e) }), h('td', { class: 'hc-num', text: hhmm(n.m) })]);
      }))
    ]));
  }
  function method(d) {
    return h('section', { class: 'hc-card hc-bc-method' }, [
      h('h2', { text: t('clk.how') }),
      h('p', { text: t('clk.how.text', { need: HC.num(d.minNights, 0), w: HC.num(d.minWork, 0), f: HC.num(d.minFree, 0) }) }),
      h('p', { text: t('clk.how.tz', { tz: d.tz }) }),
      h('p', { class: 'hc-muted hc-small', text: t('clk.note') })
    ]);
  }
  function render(S) {
    var d = S.data, box = h('div', { class: 'hc-bc' }), f = finding(d);
    HC.clear(S.main).appendChild(box);
    var card = h('section', { class: 'hc-card hc-bc-main' }, [
      h('h2', { text: t('clk.title') }),
      h('p', { class: 'hc-bc-find', text: f.line }),
      h('p', { class: 'hc-muted hc-bc-proof', text: f.proof })
    ]);
    box.appendChild(card);
    if (!d.frames.length) {
      card.appendChild(h('div', { class: 'hc-row' }, [h('a', { class: 'hc-btn', href: '#more', text: t('go_more') })]));
      S.data = Object.assign({}, d, { frames: [{ from: d.today, to: d.today, n: 0, used: 0, status: 'few', start: null, end: null, mid: null, jetlag: null, aside: [] }] });
    }
    S.factsEl = h('dl', { class: 'hc-bc-facts' });
    S.spanEl = h('p', { class: 'hc-bc-span' });
    S.ghostKey = key('is-ghost', t('clk.l.before'));
    card.appendChild(h('div', { class: 'hc-bc-stage' }, [
      h('div', { class: 'hc-bc-left' }, [buildDial(S)]),
      h('div', { class: 'hc-bc-right' }, [d.frames.length ? S.spanEl : null, S.factsEl])
    ]));
    if (d.frames.length) {
      card.appendChild(h('ul', { class: 'hc-bc-legend' }, [key('is-work', t('clk.l.work')), key('is-free', t('clk.l.free')), S.ghostKey,
        d.activity.kind === 'none' ? null : key('is-act', t(d.activity.kind === 'steps' ? 'clk.l.steps' : 'clk.l.workouts')), key('is-now', t('clk.l.now'))]));
    }
    if (d.frames.length > 1) { card.appendChild(scrubber(S)); }
    var no = notes(d), nowMin = nowMinute(new Date(), d.tz), dev = new Date();
    if (Math.abs(diff(nowMin, dev.getHours() * 60 + dev.getMinutes())) > 2) { no.push(t('clk.devtz', { tz: d.tz })); }
    if (no.length) { box.appendChild(h('section', { class: 'hc-card hc-bc-notes' }, [h('h2', { text: t('clk.notes') }), h('ul', { class: 'hc-list' }, no.map(function (x) { return h('li', { text: x }); }))])); }
    if (d.nights.length) {
      S.tableEl = h('div', {});
      var det = h('details', { class: 'hc-card hc-bc-details' }, [h('summary', { text: t('clk.table') }), S.tableEl]);
      det.addEventListener('toggle', function () { S.tableOpen = det.open; if (det.open) { fillTable(S); } });
      box.appendChild(det);
    }
    box.appendChild(method(d));
    setNow(S);
    setFrame(S, S.data.frames.length - 1, true);
    if (S.range) { drawTrace(S); S.onResize = function () { drawTrace(S); }; root.addEventListener('resize', S.onResize); }
    S.nowTimer = root.setInterval(function () { setNow(S); }, 20000);
  }

  B.destroy = function () {
    var S = B.S;
    if (!S) { return; }
    S.alive = false;
    if (S.timer) { root.clearInterval(S.timer); }
    if (S.nowTimer) { root.clearInterval(S.nowTimer); }
    if (S.raf) { root.cancelAnimationFrame(S.raf); }
    if (S.onResize) { root.removeEventListener('resize', S.onResize); }
    B.S = null;
  };
  B.view = function (main, ui) {
    B.destroy();
    var S = B.S = { alive: true, main: main, data: null, i: 0, at: null };
    HC.clear(main).appendChild(h('div', { class: 'hc-card hc-tp-loading', 'aria-busy': 'true', text: t('clk.loading') }));
    HC.api('GET', '/api/clock').then(function (d) {
      if (S.alive) { S.data = d; render(S); }
    }, function (e) {
      if (!S.alive) { return; }
      HC.clear(main).appendChild(h('section', { class: 'hc-card' }, [h('h2', { text: t('clk.title') }), h('p', { text: ui && ui.errText ? ui.errText(e) : t('err_generic') }),
        h('button', { type: 'button', class: 'hc-btn', text: t('clk.retry'), onclick: function () { B.view(main, ui); } })]));
    });
  };
  /* link card for Today and More: no request, nothing is computed until the view opens */
  B.entryCard = function () {
    return h('a', { class: 'hc-card hc-tp-mini hc-bc-entry', href: '#clock' }, [
      h('span', { class: 'hc-tp-mini-ico', 'aria-hidden': 'true' }, [icon(DIAL, 'hc-tp-mini-glyph')]),
      h('div', { class: 'hc-tp-mini-main' }, [h('div', { class: 'hc-tp-mini-title', text: t('clk.title') }), h('div', { class: 'hc-muted hc-small', text: t('clk.entry') })]),
      h('span', { class: 'hc-tp-mini-go', 'aria-hidden': 'true', text: '›' })
    ]);
  };

  B._pure = { hhmm: hhmm, diff: diff, pt: pt, arc: arc, wedge: wedge, radiusOf: radiusOf, nightsOf: nightsOf, finding: finding, facts: facts, notes: notes, frameText: frameText,
    nowMinute: nowMinute, traceLayout: traceLayout };
  if (typeof module === 'object' && module.exports) { module.exports = B; }
})(typeof self !== 'undefined' ? self : this);
