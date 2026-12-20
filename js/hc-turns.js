/* Health Check – "Turning points" (Wendepunkte / Svolte / Puntos de inflexión): sustained level shifts in your own daily values on a timeline.
 * In the app: a hero with the number of turning points, a spotlight card for the clearest one with a step chart (weekly medians as a thin line,
 * levels before and after each turning point as a thick step line, markers with direction), and an explorer where every metric has a chip, its
 * own chart, start / latest levels, threshold and the list of turning points (date, before → after, delta, confidence, z). Today gets a small
 * card when a turning point happened in the last 45 days; More always links here. Everything is computed by the server (Domain/TurningPoints.php)
 * from the person's own daily rows when the page opens; the answer holds keys and numbers and this file words it. Nothing is stored or sent anywhere.
 * Plain DOM + SVG + CSS, no dependencies, text only through textContent. Pure helpers are exported (HC.turns._pure) for node tests. */
(function (root) {
  'use strict';
  var HC = root.HC = root.HC || {}, h = HC.h;
  var t = function (k, p) { return HC.i18n.t(k, p); };
  var doc = root.document;
  var NS = 'http://www.w3.org/2000/svg';
  var T = HC.turns = { S: null, cache: null };

  /* ====================================================== pure helpers ====================================================== */
  var NEED_WEEKS = 17; // 2 * 8 + 1: two 8-week windows and at least one boundary in between
  var RECENT_DAYS = 45; // the Today card speaks about turning points of the last 45 days
  var METRICS = ['resting_hr', 'hrv', 'sleep_total', 'steps', 'weight', 'spo2_avg'];
  /* colour (fills only: text and icons mix it with the text colour so they reach AA) and the 24 x 24 line icon of every metric */
  var META = {
    resting_hr: { c: '#e5484d', d: 'M12 20s-7-4.4-7-10a4 4 0 0 1 7-2.6A4 4 0 0 1 19 10c0 5.6-7 10-7 10zM8 10h2l1.2-2.2 1.8 4.4 1-2.2h2' },
    hrv: { c: '#14b8a6', d: 'M3 12h4l2-5 3 10 2.5-7 1.5 2H21' },
    sleep_total: { c: '#7c6cf2', d: 'M20 14.5A8 8 0 0 1 9.5 4a8 8 0 1 0 10.5 10.5z' },
    steps: { c: '#f2994a', d: 'M8 4.5c1.6 0 2.7 1.7 2.7 3.8S9.6 12 8 12 5.3 10.4 5.3 8.3 6.4 4.5 8 4.5zM7 14.2h2.2v1.6a1.1 1.1 0 0 1-2.2 0zM16 10c1.6 0 2.7 1.7 2.7 3.8S17.6 17.5 16 17.5s-2.7-1.6-2.7-3.7S14.4 10 16 10zM15 19.7h2.2v.9a1.1 1.1 0 0 1-2.2 0z' },
    weight: { c: '#c084fc', d: 'M5 4h14a1 1 0 0 1 1 1v14a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V5a1 1 0 0 1 1-1zM8.5 9a4.5 3 0 0 1 7 0M12 9l1.5-2' },
    spo2_avg: { c: '#3ba7e0', d: 'M12 3c3.2 4 6 7.2 6 10.4a6 6 0 0 1-12 0C6 10.2 8.8 7 12 3zM9.5 14a2.5 2.5 0 0 0 2 2.4' }
  };
  var COMPASS = 'M12 2.5a9.5 9.5 0 1 0 0 19 9.5 9.5 0 0 0 0-19zM15.6 8.4l-2 5.2-5.2 2 2-5.2z';
  var ROUTE = 'M6.5 19a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5zM17.5 10a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5zM9 16.5h3.2a3.3 3.3 0 0 0 3.3-3.3v-.2a2 2 0 0 1 2-2h.5';
  var ARROW_UP = 'M-4 -1.2L0 -5.2 4 -1.2M0 -5.2V4.5';
  var ARROW_DOWN = 'M-4 1.2L0 5.2 4 1.2M0 5.2V-4.5';

  function plural(base, n, p) { return t(base + (n === 1 ? '.one' : '.other'), Object.assign({ n: HC.num(n, 0) }, p || {})); }
  function nameOf(key) { return t('tp.m.' + key); }

  /* value with its unit as the person reads it: "54 bpm", "7 h 30", "8.200 steps", "79,5 kg", "97,2 %" */
  function valText(key, dec, v) {
    if (v === null || v === undefined || isNaN(v)) { return '–'; }
    if (key === 'sleep_total') { return HC.hm(v); }
    if (key === 'steps') { return HC.num(v, 0) + ' ' + t('tp.unit.steps'); }
    if (key === 'weight') { return HC.num(v, dec) + ' kg'; }
    if (key === 'spo2_avg') { return HC.num(v, dec) + ' %'; }
    if (key === 'hrv') { return HC.num(v, dec) + ' ms'; }
    return HC.num(v, dec) + ' bpm';
  }
  /* signed change: "+8 bpm", "−6 bpm", "+35 min", "+1.700 steps", "−3,0 kg" */
  function deltaText(key, dec, delta) {
    if (delta === null || delta === undefined || isNaN(delta)) { return '–'; }
    var sign = delta > 0 ? '+' : delta < 0 ? '\u2212' : '±';
    if (key === 'sleep_total') { return sign + HC.hm(Math.abs(delta)); }
    if (key === 'steps') { return HC.signed(delta, 0, t('tp.unit.steps')); }
    if (key === 'weight') { return HC.signed(delta, dec, 'kg'); }
    if (key === 'spo2_avg') { return HC.signed(delta, dec, '%'); }
    if (key === 'hrv') { return HC.signed(delta, dec, 'ms'); }
    return HC.signed(delta, dec, 'bpm');
  }
  /* the metric's minimum shift: "2 bpm", "3 ms", "10 min", "500 steps", "2 %", "0,5 %" */
  function thrText(m) {
    var k = m.key, v = m.threshold;
    if (k === 'sleep_total') { return HC.hm(v); }
    if (k === 'weight' || k === 'spo2_avg') { return HC.num(v, k === 'weight' ? 0 : 1) + ' %'; }
    return valText(k, 0, v);
  }
  function thrLine(m) { return t('tp.thr', { v: thrText(m) }); }
  function confText(c) { return t('tp.conf.' + c); }
  function metaText(m) { return t('tp.meta', { w: HC.num(m.weeks, 0), n: HC.num(m.values, 0) }); }
  function statusText(m) {
    if (m.status === 'nodata') { return t('tp.st.nodata'); }
    if (m.status === 'insufficient') { return t('tp.st.insufficient', { n: HC.num(m.weeks, 0), need: HC.num(NEED_WEEKS, 0) }); }
    if (m.status === 'steady') { return t('tp.st.steady'); }
    return plural('tp.st.turns', m.changes.length);
  }
  /* compact text inside a metric chip; the full status lives in the chip's title */
  function chipStatus(m) {
    if (m.status === 'nodata') { return t('tp.st.nodata'); }
    if (m.status === 'insufficient') { return HC.num(m.weeks, 0) + '/' + HC.num(NEED_WEEKS, 0); }
    if (m.status === 'steady') { return t('tp.st.steady'); }
    return HC.num(m.changes.length, 0);
  }
  function missingText(d) {
    var m = (d.missing || []).map(nameOf);
    return m.length ? t('tp.missing', { list: m.join(', ') }) : '';
  }
  function dayNum(iso) { var p = String(iso).split('-'); return Date.UTC(+p[0], +p[1] - 1, +p[2]) / 86400000; }
  /* when another week (or 4) can open the 17-week window: the furthest metric decides, at least 1 */
  function remainingWeeks(d) {
    var max = 0;
    (d.metrics || []).forEach(function (m) { if (m.status === 'insufficient' && m.weeks > max) { max = m.weeks; } });
    return max ? Math.max(1, NEED_WEEKS - max) : 1;
  }
  /* turning points of the last RECENT_DAYS days, newest first, then strongest */
  function recentChanges(d) {
    if (!d || !d.ready || !d.today) { return []; }
    var out = [];
    (d.metrics || []).forEach(function (m) {
      (m.changes || []).forEach(function (c) {
        var age = dayNum(d.today) - dayNum(c.day);
        if (age >= 0 && age <= RECENT_DAYS) { out.push({ m: m, c: c, age: age }); }
      });
    });
    out.sort(function (a, b) {
      return a.c.day < b.c.day ? 1 : a.c.day > b.c.day ? -1 : (b.c.score - a.c.score) || (METRICS.indexOf(a.m.key) - METRICS.indexOf(b.m.key));
    });
    return out;
  }
  function todayParts(d) {
    var r = recentChanges(d);
    if (!r.length) { return null; }
    var top = r[0];
    var line = t('tp.today.line', { name: nameOf(top.m.key), delta: deltaText(top.m.key, top.m.dec, top.c.delta) });
    var more = r.length > 1 ? plural('tp.today.more', r.length - 1, { days: HC.num(RECENT_DAYS, 0) }) : '';
    return { line: line, more: more, latest: top, count: r.length };
  }
  function todayLine(d) {
    var p = todayParts(d);
    return p ? p.line + (p.more ? ' · ' + p.more : '') : '';
  }
  /* relative change of weight (its threshold is relative); empty for the other metrics */
  function relText(m, c) {
    if (m.mode !== 'rel' || !c || !c.before) { return ''; }
    return t('tp.change.pct', { p: HC.num(Math.abs(c.delta / c.before) * 100, 1) });
  }
  function changeAria(m, c) {
    return t('tp.change.aria', {
      name: nameOf(m.key), conf: confText(c.confidence), a: valText(m.key, m.dec, c.before), b: valText(m.key, m.dec, c.after),
      delta: deltaText(m.key, m.dec, c.delta), d: HC.day(c.day)
    });
  }
  function chartAria(m) {
    var p = { name: nameOf(m.key), a: HC.day(m.series[0].d), b: HC.day(m.series[m.series.length - 1].d), n: HC.num(m.series.length, 0) };
    if (!m.changes.length) { return t('tp.chart.aria', p); }
    p.m = HC.num(m.changes.length, 0);
    return m.changes.length === 1 ? t('tp.chart.aria.changes.one', p) : t('tp.chart.aria.changes.other', p);
  }
  /* short axis labels without the unit (the metric name and the cards carry it) */
  function axisText(key, dec, v) {
    if (v === null || v === undefined || isNaN(v)) { return ''; }
    if (key === 'sleep_total') { return HC.hm(v); }
    if (key === 'steps') { return HC.num(v, 0); }
    if (key === 'weight' || key === 'spo2_avg') { return HC.num(v, 1); }
    return HC.num(v, 0);
  }
  function monthLabel(iso) {
    var names = t('months').split(',');
    var i = parseInt(String(iso).slice(5, 7), 10) - 1;
    return (names[i] || '').trim() + ' ' + String(iso).slice(2, 4);
  }
  function r1(v) { return Math.round(v * 10) / 10; }

  /* geometry of the step chart: weekly medians as points, segments as levels, markers on the turning weeks */
  function chartLayout(m, W, H, pad) {
    if (!m || !m.series || m.series.length < 2) { return null; }
    var series = m.series, n = series.length, i;
    var vals = series.map(function (p) { return p.v; });
    (m.segments || []).forEach(function (sg) { vals.push(sg.level); });
    var lo = Math.min.apply(null, vals), hi = Math.max.apply(null, vals);
    var dLo = lo, dHi = hi;
    if (hi === lo) { lo -= 1; hi += 1; }
    var span = hi - lo;
    lo -= span * 0.12; hi += span * 0.12;
    var x0 = pad.l, x1 = W - pad.r, yT = pad.t, yB = H - pad.b;
    var X = function (idx) { return r1(x0 + idx / Math.max(1, n - 1) * (x1 - x0)); };
    var Y = function (v) { return r1(yT + (1 - (v - lo) / (hi - lo)) * (yB - yT)); };
    var pts = series.map(function (p, idx) { return { x: X(idx), y: Y(p.v), d: p.d, v: p.v }; });
    var raw = 'M' + pts[0].x + ' ' + pts[0].y;
    for (i = 1; i < n; i++) { raw += 'L' + pts[i].x + ' ' + pts[i].y; }

    var indexOfDay = {};
    series.forEach(function (p, idx) { indexOfDay[p.d] = idx; });
    var segments = m.segments && m.segments.length ? m.segments : null;
    var changes = [];
    var step = '';
    var fill = '';
    if (segments) {
      var starts = [];
      segments.forEach(function (sg, si) {
        if (si === 0) { starts.push(0); return; }
        var idx = indexOfDay[sg.from];
        if (idx === undefined) {
          idx = 0;
          for (var q = 0; q < n; q++) { if (series[q].d >= sg.from) { idx = q; break; } if (q === n - 1) { idx = n - 1; } }
        }
        if (idx <= starts[starts.length - 1]) { idx = Math.min(n - 1, starts[starts.length - 1] + 1); }
        starts.push(idx);
      });
      if (segments.length === 1) { starts = [0]; }
      step = 'M' + X(starts[0]) + ' ' + Y(segments[0].level);
      for (i = 0; i < segments.length; i++) {
        var endIdx = i < segments.length - 1 ? starts[i + 1] : n - 1;
        if (i > 0) { step += 'V' + Y(segments[i].level); }
        step += 'H' + X(endIdx);
      }
      fill = step + 'V' + yB + 'H' + X(0) + 'Z';
      (m.changes || []).forEach(function (c, ci) {
        var idx = indexOfDay[c.day];
        if (idx === undefined) {
          idx = 0;
          for (var q = 0; q < n; q++) { if (series[q].d >= c.day) { idx = q; break; } if (q === n - 1) { idx = n - 1; } }
        }
        var before = segments[ci] ? segments[ci].level : c.before;
        var after = segments[ci + 1] ? segments[ci + 1].level : c.after;
        changes.push({ x: X(idx), y: r1((Y(before) + Y(after)) / 2), dir: c.dir, high: c.confidence === 'high', day: c.day, idx: idx, change: c });
      });
    }
    var ticks = [
      { v: dLo, y: Y(dLo), t: axisText(m.key, m.dec, dLo) },
      { v: (dLo + dHi) / 2, y: Y((dLo + dHi) / 2), t: axisText(m.key, m.dec, (dLo + dHi) / 2) },
      { v: dHi, y: Y(dHi), t: axisText(m.key, m.dec, dHi) }
    ];
    var xTicks = [{ i: 0, x: X(0), label: monthLabel(series[0].d), anchor: 'start' }];
    if (n > 2) { xTicks.push({ i: Math.floor((n - 1) / 2), x: X(Math.floor((n - 1) / 2)), label: monthLabel(series[Math.floor((n - 1) / 2)].d), anchor: 'middle' }); }
    xTicks.push({ i: n - 1, x: X(n - 1), label: monthLabel(series[n - 1].d), anchor: 'end' });
    return { W: W, H: H, pad: pad, pts: pts, raw: raw, step: step, fill: fill, changes: changes, ticks: ticks, xTicks: xTicks, x0: x0, x1: x1, yBase: yB, yTop: yT, lo: lo, hi: hi };
  }

  /* ====================================================== svg bits ====================================================== */
  function s(tag, attrs, kids) {
    var el = doc.createElementNS(NS, tag);
    Object.keys(attrs || {}).forEach(function (k) { if (attrs[k] !== null && attrs[k] !== undefined) { el.setAttribute(k, String(attrs[k])); } });
    (kids || []).forEach(function (c) { if (c) { el.appendChild(c); } });
    return el;
  }
  function icon(d, cls) {
    var sv = s('svg', { viewBox: '0 0 24 24', class: cls || 'hc-tp-ico', 'aria-hidden': 'true', focusable: 'false' });
    sv.appendChild(s('path', { d: d, fill: 'none', stroke: 'currentColor', 'stroke-width': 1.8, 'stroke-linecap': 'round', 'stroke-linejoin': 'round' }));
    return sv;
  }
  function reduced() { try { return !!root.matchMedia('(prefers-reduced-motion: reduce)').matches; } catch (e) { return false; } }
  function svgText(x, y, cls, anchor, txt) {
    var el = s('text', { x: x, y: y, class: cls, 'text-anchor': anchor });
    el.textContent = txt;
    return el;
  }
  function chartSvg(m) {
    var W = 640, H = 210, pad = { l: 66, r: 16, t: 16, b: 28 };
    var L = chartLayout(m, W, H, pad);
    var svg = s('svg', { viewBox: '0 0 ' + W + ' ' + H, class: 'hc-tp-chart', role: 'img', 'aria-label': chartAria(m), preserveAspectRatio: 'xMidYMid meet' });
    if (!L) { return svg; }
    var still = reduced();
    L.ticks.forEach(function (tk) {
      svg.appendChild(s('line', { x1: pad.l, x2: W - pad.r, y1: tk.y, y2: tk.y, class: 'hc-tp-grid' }));
      svg.appendChild(svgText(pad.l - 7, r1(tk.y + 3.5), 'hc-tp-axis-t', 'end', tk.t));
    });
    svg.appendChild(s('line', { x1: pad.l, x2: W - pad.r, y1: L.yBase, y2: L.yBase, class: 'hc-tp-axis' }));
    svg.appendChild(s('path', { d: L.raw, class: 'hc-tp-raw', fill: 'none' }));
    L.pts.forEach(function (p) { svg.appendChild(s('circle', { cx: p.x, cy: p.y, r: 1.6, class: 'hc-tp-raw-dot' })); });
    if (L.step) {
      svg.appendChild(s('path', { d: L.fill, class: 'hc-tp-step-fill' }));
      svg.appendChild(s('path', { d: L.step, class: 'hc-tp-step-line' + (still ? '' : ' hc-tp-step-anim'), pathLength: '1', fill: 'none' }));
    }
    L.changes.forEach(function (c) {
      svg.appendChild(s('line', { x1: c.x, x2: c.x, y1: L.yTop, y2: L.yBase, class: 'hc-tp-change-line' }));
      var title = s('title', {});
      title.textContent = changeAria(m, c.change);
      var inner = s('g', { class: 'hc-tp-marker-g' + (still ? '' : ' hc-tp-marker-in') }, [
        s('circle', { r: 11.5, class: 'hc-tp-marker' + (c.high ? ' is-high' : '') }),
        s('path', { d: c.dir === 'up' ? ARROW_UP : ARROW_DOWN, class: 'hc-tp-marker-arrow', fill: 'none' }),
        title
      ]);
      svg.appendChild(s('g', { transform: 'translate(' + c.x + ' ' + c.y + ')' }, [inner]));
    });
    L.xTicks.forEach(function (tk) { svg.appendChild(svgText(tk.x, H - 8, 'hc-tp-axis-t', tk.anchor, tk.label)); });
    return svg;
  }

  /* ====================================================== data ====================================================== */
  function load(force) {
    var c = T.cache;
    if (!force && c && Date.now() - c.at < 60000) { return c.p; }
    var p = HC.api('GET', '/api/turns');
    T.cache = { at: Date.now(), p: p };
    p.then(null, function () { if (T.cache && T.cache.p === p) { T.cache = null; } });
    return p;
  }
  function metricByKey(d, key) {
    var out = (d.metrics || []).filter(function (m) { return m.key === key; })[0];
    return out || (d.metrics || [])[0];
  }

  /* ====================================================== the view ====================================================== */
  T.destroy = function () {
    var S = T.S;
    if (S) { S.alive = false; }
    T.S = null;
  };

  function drop(el) {
    if (el && el.parentNode) { el.parentNode.removeChild(el); }
    else if (el && el.remove) { el.remove(); }
  }

  T.view = function (main, ui) {
    T.destroy();
    var S = T.S = { alive: true, data: null, metric: null, main: main, ui: ui, explorerEl: null };
    HC.clear(main).appendChild(h('div', { class: 'hc-card hc-tp-loading', 'aria-busy': 'true', text: t('tp.loading') }));
    load(true).then(function (d) {
      if (!S.alive) { return; }
      S.data = d;
      var pick = d.biggest ? d.biggest.key : null;
      if (!pick) {
        var order = ['turns', 'steady', 'insufficient', 'nodata'];
        for (var oi = 0; oi < order.length && !pick; oi++) {
          var hit = (d.metrics || []).filter(function (m) { return m.status === order[oi]; })[0];
          if (hit) { pick = hit.key; }
        }
      }
      S.metric = pick || 'resting_hr';
      render(S);
    }, function (e) {
      if (!S.alive) { return; }
      var retry = h('button', { type: 'button', class: 'hc-btn', text: t('tp.retry') });
      retry.addEventListener('click', function () { T.view(main, ui); });
      HC.clear(main).appendChild(h('section', { class: 'hc-card hc-tp-err' }, [
        h('h2', { text: t('tp.title') }),
        h('p', { text: ui && ui.errText ? ui.errText(e) : t('err_generic') }),
        retry
      ]));
    });
  };

  function hero(d) {
    var box = h('section', { class: 'hc-card hc-tp-hero' });
    var tile = h('span', { class: 'hc-tp-hero-tile', 'aria-hidden': 'true' }, [icon(COMPASS, 'hc-tp-hero-ico')]);
    var text = h('div', { class: 'hc-tp-hero-text' }, [h('h2', { text: t('tp.title') }), h('p', { class: 'hc-tp-hero-intro', text: t('tp.intro') })]);
    if (!d.hasData) {
      text.appendChild(h('p', { class: 'hc-tp-hero-line', text: t('tp.empty.text') }));
    } else if (!d.ready) {
      var rem = remainingWeeks(d);
      text.appendChild(h('p', { class: 'hc-tp-wait' }, [h('b', { text: plural('tp.ready', rem, { need: HC.num(NEED_WEEKS, 0) }) })]));
      text.appendChild(h('p', { class: 'hc-muted hc-small hc-tp-hero-line', text: t('tp.short.text', { need: HC.num(NEED_WEEKS, 0) }) }));
    } else if (d.count > 0) {
      text.appendChild(h('p', { class: 'hc-tp-count' }, [h('b', { class: 'hc-tp-count-n', text: HC.num(d.count, 0) }), h('span', { text: ' ' + plural('tp.count', d.count) })]));
    } else {
      text.appendChild(h('p', { class: 'hc-tp-hero-line', text: t('tp.count.none') }));
    }
    if (d.hasData) {
      text.appendChild(h('p', { class: 'hc-muted hc-small hc-tp-range', text: t('tp.range', { a: HC.day(d.from), b: HC.day(d.to), n: HC.num(d.daysWithData, 0) }) }));
    }
    box.appendChild(h('div', { class: 'hc-tp-hero-grid' }, [tile, text]));
    return box;
  }

  function confidenceChip(c) {
    return h('span', { class: 'hc-tp-conf' + (c === 'high' ? ' is-high' : ''), text: confText(c) });
  }

  function spotlight(d) {
    var b = d.biggest;
    if (!b) { return null; }
    var m = metricByKey(d, b.key);
    var card = h('section', { class: 'hc-card hc-tp-spot', style: '--tp-c:' + META[b.key].c });
    card.appendChild(h('div', { class: 'hc-tp-spot-head' }, [
      h('span', { class: 'hc-tp-icon', 'aria-hidden': 'true' }, [icon(META[b.key].d, 'hc-tp-ico')]),
      h('div', { class: 'hc-tp-spot-title' }, [h('h2', { text: t('tp.spot.title') }), h('p', { class: 'hc-tp-spot-metric', text: nameOf(b.key) + ' · ' + t('tp.change.week', { d: HC.day(b.day) }) })]),
      confidenceChip(b.confidence)
    ]));
    card.appendChild(h('p', { class: 'hc-tp-spot-delta', text: deltaText(b.key, b.dec, b.delta) }));
    card.appendChild(h('p', { class: 'hc-tp-spot-fromto', text: t('tp.change.fromTo', { a: valText(b.key, b.dec, b.before), b: valText(b.key, b.dec, b.after) }) + (relText(m, b) ? ' · ' + relText(m, b) : '') }));
    card.appendChild(h('div', { class: 'hc-tp-chartwrap hc-tp-spot-chart' }, [chartSvg(m)]));
    card.appendChild(h('p', { class: 'hc-muted hc-small hc-tp-spot-note', text: t('tp.spot.note') }));
    return card;
  }

  function statBox(label, value, sub) {
    return h('div', { class: 'hc-tp-stat' }, [
      h('div', { class: 'hc-tp-stat-l', text: label }),
      h('div', { class: 'hc-tp-stat-v', text: value }),
      sub ? h('div', { class: 'hc-tp-stat-s', text: sub }) : null
    ]);
  }

  function changeItem(m, c) {
    var pct = relText(m, c);
    return h('li', { class: 'hc-tp-ch', 'aria-label': changeAria(m, c) }, [
      h('div', { class: 'hc-tp-ch-head' }, [
        h('span', { class: 'hc-tp-dir', 'aria-hidden': 'true' }, [icon(c.dir === 'up' ? ARROW_UP : ARROW_DOWN, 'hc-tp-dir-ico')]),
        h('b', { class: 'hc-tp-ch-delta', text: deltaText(m.key, m.dec, c.delta) }),
        confidenceChip(c.confidence)
      ]),
      h('div', { class: 'hc-tp-ch-fromto', text: t('tp.change.fromTo', { a: valText(m.key, m.dec, c.before), b: valText(m.key, m.dec, c.after) }) + (pct ? ' · ' + pct : '') }),
      h('div', { class: 'hc-tp-ch-meta' }, [
        h('span', { text: t('tp.change.week', { d: HC.day(c.day) }) }),
        h('span', { class: 'hc-tp-z', text: t('tp.change.z', { z: HC.num(c.z, 1) }) })
      ])
    ]);
  }

  function renderExplorer(S) {
    var d = S.data, el = S.explorerEl;
    HC.clear(el);
    var m = metricByKey(d, S.metric);
    if (!m) { return; }
    var box = h('div', { class: 'hc-tp-exp', style: '--tp-c:' + META[m.key].c });
    var chips = h('div', { class: 'hc-tp-chips', role: 'group', 'aria-label': t('tp.explorer.title') });
    d.metrics.forEach(function (x) {
      var btn = h('button', {
        type: 'button', class: 'hc-tp-chip' + (x.key === S.metric ? ' is-on' : ''), 'data-key': x.key,
        'aria-pressed': x.key === S.metric ? 'true' : 'false', style: '--tp-c:' + META[x.key].c, title: statusText(x) + ' · ' + thrLine(x)
      }, [
        h('span', { class: 'hc-tp-chip-ico', 'aria-hidden': 'true' }, [icon(META[x.key].d, 'hc-tp-chip-glyph')]),
        h('span', { class: 'hc-tp-chip-main' }, [h('span', { class: 'hc-tp-chip-name', text: nameOf(x.key) }), h('span', { class: 'hc-tp-chip-st', text: chipStatus(x) })])
      ]);
      btn.addEventListener('click', function () {
        S.metric = x.key;
        renderExplorer(S);
        var f = el.querySelector('.hc-tp-chip[data-key="' + x.key + '"]');
        if (f) { f.focus(); }
      });
      chips.appendChild(btn);
    });
    box.appendChild(chips);

    box.appendChild(h('div', { class: 'hc-tp-m-head' }, [
      h('span', { class: 'hc-tp-icon hc-tp-icon-sm', 'aria-hidden': 'true' }, [icon(META[m.key].d, 'hc-tp-ico')]),
      h('div', { class: 'hc-tp-m-title' }, [
        h('h3', { text: nameOf(m.key) }),
        h('p', { class: 'hc-muted hc-small', text: statusText(m) + ' · ' + thrLine(m) + ' · ' + metaText(m) })
      ])
    ]));

    if (m.status === 'nodata') {
      box.appendChild(h('p', { class: 'hc-tp-note', text: t('tp.nodata.text') }));
      el.appendChild(box);
      return;
    }
    box.appendChild(h('div', { class: 'hc-tp-chartwrap' }, [chartSvg(m)]));
    box.appendChild(h('p', { class: 'hc-muted hc-small hc-tp-legend', text: t('tp.chart.legend') }));

    if (m.status === 'turns') {
      var first = m.segments[0], last = m.segments[m.segments.length - 1];
      box.appendChild(h('div', { class: 'hc-tp-stats' }, [
        statBox(t('tp.stat.start'), valText(m.key, m.dec, first.level), HC.day(m.from)),
        statBox(t('tp.stat.now'), valText(m.key, m.dec, last.level), HC.day(m.to)),
        statBox(t('tp.stat.turns'), HC.num(m.changes.length, 0), '')
      ]));
      box.appendChild(h('h3', { class: 'hc-tp-sub', text: t('tp.changes.title') }));
      var list = h('ul', { class: 'hc-tp-changes', 'aria-label': t('tp.changes.title') });
      m.changes.slice().reverse().forEach(function (c) { list.appendChild(changeItem(m, c)); });
      box.appendChild(list);
    } else if (m.status === 'steady') {
      box.appendChild(h('p', { class: 'hc-tp-note', text: t('tp.steady.text') }));
    } else {
      box.appendChild(h('p', { class: 'hc-tp-note', text: t('tp.insuff.text', { n: HC.num(m.weeks, 0), need: HC.num(NEED_WEEKS, 0) }) }));
    }
    el.appendChild(box);
  }

  function methodCard() {
    return h('section', { class: 'hc-card hc-tp-method' }, [
      h('h2', { text: t('tp.method.title') }),
      h('p', { text: t('tp.method.text') }),
      h('p', { class: 'hc-muted hc-small', text: t('tp.privacy') }),
      h('p', { class: 'hc-muted hc-small', text: t('tp.note') })
    ]);
  }

  function render(S) {
    var d = S.data, main = HC.clear(S.main);
    var root_ = h('div', { class: 'hc-tp' });
    main.appendChild(root_);
    root_.appendChild(hero(d));
    if (!d.hasData) {
      root_.appendChild(methodCard());
      return;
    }
    if (d.biggest) { root_.appendChild(spotlight(d)); }
    var exp = h('section', { class: 'hc-card hc-tp-explorer' }, [
      h('h2', { text: t('tp.explorer.title') }),
      h('p', { class: 'hc-muted hc-small hc-tp-explorer-intro', text: t('tp.explorer.intro') })
    ]);
    S.explorerEl = h('div', { class: 'hc-tp-expwrap' });
    exp.appendChild(S.explorerEl);
    root_.appendChild(exp);
    renderExplorer(S);
    if (d.missing.length) { root_.appendChild(h('p', { class: 'hc-muted hc-small hc-tp-missing', text: missingText(d) })); }
    root_.appendChild(methodCard());
  }

  /* ====================================================== entry cards (Today, More) ====================================================== */
  T.todayCard = function (ui) {
    var slot = h('div', { class: 'hc-tp-todayslot' });
    load().then(function (d) {
      var p = todayParts(d);
      if (!p || !slot.parentNode) { drop(slot); return; }
      var line = p.line + (p.more ? ' · ' + p.more : '');
      slot.appendChild(h('a', { class: 'hc-card hc-tp-mini is-recent', href: '#turns', 'aria-label': t('tp.today.title') + ': ' + line }, [
        h('span', { class: 'hc-tp-mini-ico', 'aria-hidden': 'true' }, [icon(ROUTE, 'hc-tp-mini-glyph')]),
        h('div', { class: 'hc-tp-mini-main' }, [h('div', { class: 'hc-tp-mini-title', text: t('tp.today.title') }), h('div', { class: 'hc-tp-mini-line', text: line })]),
        h('span', { class: 'hc-tp-mini-go', 'aria-hidden': 'true', text: '›' })
      ]));
    }, function () { drop(slot); });
    return slot;
  };
  T.moreCard = function (ui) {
    return h('a', { class: 'hc-card hc-tp-mini hc-tp-more', href: '#turns' }, [
      h('span', { class: 'hc-tp-mini-ico', 'aria-hidden': 'true' }, [icon(ROUTE, 'hc-tp-mini-glyph')]),
      h('div', { class: 'hc-tp-mini-main' }, [h('div', { class: 'hc-tp-mini-title', text: t('tp.title') }), h('div', { class: 'hc-muted hc-small', text: t('tp.more.text') })]),
      h('span', { class: 'hc-tp-mini-go', 'aria-hidden': 'true', text: '›' })
    ]);
  };

  T._pure = {
    METRICS: METRICS, META: META, NEED_WEEKS: NEED_WEEKS, RECENT_DAYS: RECENT_DAYS,
    valText: valText, deltaText: deltaText, thrText: thrText, thrLine: thrLine, confText: confText, statusText: statusText, chipStatus: chipStatus,
    metaText: metaText, missingText: missingText, dayNum: dayNum, remainingWeeks: remainingWeeks, recentChanges: recentChanges, todayParts: todayParts,
    todayLine: todayLine, relText: relText, changeAria: changeAria, chartAria: chartAria, axisText: axisText, monthLabel: monthLabel, chartLayout: chartLayout
  };
  if (typeof module === 'object' && module.exports) { module.exports = T; }
})(typeof self !== 'undefined' ? self : this);
