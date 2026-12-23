/* Health Check – "Echoes" (Echos / Echi / Ecos): the past stretches of days that looked like the last few, and what came next.
 * A spiral holds every past stretch of the history (one dot each, brighter = more alike), light arcs join today to the echoes, and a
 * fan chart lays the last days over each echo and lets the days that followed run out to the right. Everything is computed by the
 * server (Domain/Echoes.php) when the view opens; this file words and draws it. Nothing is stored or sent anywhere.
 * Plain DOM + SVG, text only through textContent. Pure helpers are exported (HC.echoes._pure) for node tests. */
(function (root) {
  'use strict';
  var HC = root.HC = root.HC || {}, h = HC.h;
  var t = function (k, p) { return HC.i18n.t(k, p); };
  var doc = root.document;
  var NS = 'http://www.w3.org/2000/svg';
  var E = HC.echoes = { S: null };
  var UNIT = { resting_hr: ['bpm', 0], hrv: ['ms', 0], sleep_total: ['', 0], steps: ['', 0], spo2_avg: ['%', 1] };
  var SKY = { c: 300, out: 268, in: 74 };

  /* ====================================================== pure helpers ====================================================== */
  function r1(v) { return Math.round(v * 100) / 100; }
  function fmt(m, v, signed) {
    if (v === null || v === undefined) { return '–'; }
    var u = UNIT[m] || ['', 0], p = Math.pow(10, u[1]), x = Math.round(Math.abs(v) * p) / p;
    var sign = x === 0 ? (signed ? '±' : '') : v < 0 ? '−' : signed ? '+' : '';
    if (m === 'sleep_total') {
      var min = Math.round(x);
      return sign + (min < 60 && signed ? min + ' min' : Math.floor(min / 60) + ' h ' + (min % 60 < 10 ? '0' : '') + (min % 60));
    }
    return sign + HC.num(x, u[1]) + (u[0] ? (u[0] === '%' ? ' %' : ' ' + u[0]) : '');
  }
  function median(a) {
    var v = a.filter(function (x) { return x !== null && x !== undefined; }).sort(function (x, y) { return x - y; });
    if (!v.length) { return null; }
    var i = Math.floor(v.length / 2);
    return v.length % 2 ? v[i] : (v[i - 1] + v[i]) / 2;
  }
  /* length of one turn of the spiral: whole weeks, about four turns for the whole history */
  function period(span) {
    var best = 28;
    [28, 91, 182, 364].forEach(function (p) { if (Math.abs(p - span / 4) < Math.abs(best - span / 4)) { best = p; } });
    return best;
  }
  /* position of a stretch that ended $off days before now: now on top outside, older ones further in and counter-clockwise */
  function skyPoint(off, span, per) {
    var a = -off / per * 2 * Math.PI, rad = SKY.out - Math.min(1, off / Math.max(1, span)) * (SKY.out - SKY.in);
    return [r1(SKY.c + rad * Math.sin(a)), r1(SKY.c - rad * Math.cos(a))];
  }
  function closeness(dist) { return Math.max(0, Math.min(1, 1 - (dist - 0.8) / 2.6)); }
  /* what the echoes say about the metric that stands out now */
  function outcome(d) {
    var m = d.lead.metric, seen = 0, days = [];
    d.echoes.forEach(function (e) {
      if (!e.next[m] || !e.next[m].some(function (x) { return x !== null; })) { return; }
      seen++;
      if (e.back[m] !== null && e.back[m] !== undefined) { days.push(e.back[m]); }
    });
    return { metric: m, m: seen, k: days.length, d: days.length ? Math.ceil(median(days)) : null };
  }
  function finding(d) {
    if (d.status === 'nodata') { return { line: t('ec.f.nodata'), proof: t('ec.p.nodata') }; }
    if (d.status === 'few') { return { line: t('ec.f.few'), proof: t('ec.p.few', { w: d.window }) }; }
    if (d.status === 'history') { return { line: t('ec.f.history'), proof: t('ec.p.history', { have: d.have, need: d.need }) }; }
    if (d.status === 'noecho') { return { line: t('ec.f.noecho'), proof: t('ec.p.noecho', { from: HC.day(d.closest.from), to: HC.day(d.closest.to), s: d.closest.score }) }; }
    var n = d.echoes.length;
    var line = d.ordinary ? t('ec.f.ordinary') : t(n === 1 ? 'ec.f.one' : 'ec.f.ok', { w: d.window, n: n });
    if (d.ordinary) { return { line: line, proof: t('ec.p.ordinary', { c: HC.num(d.matching, 0) }) }; }
    var m = d.lead.metric, parts = [t('ec.p.lead', { metric: t('ec.m.' + m), delta: fmt(m, d.lead.delta, true) })];
    if (Math.abs(d.lead.z) >= 0.75) {
      var o = outcome(d);
      if (o.m) { parts.push(o.k ? t('ec.p.back', { k: o.k, m: o.m, d: o.d }) : t('ec.p.noback', { m: o.m, h: d.horizon })); }
    }
    return { line: line, proof: parts.join(' ') };
  }
  /* the middle of the echoes day by day after the stretch; only where at least three of them have a value */
  function medianLine(d, m) {
    var out = [];
    for (var k = 0; k < d.horizon; k++) {
      var v = d.echoes.map(function (e) { return e.next[m] ? e.next[m][k] : null; }).filter(function (x) { return x !== null; });
      out.push(v.length >= 3 ? median(v) : null);
    }
    return out;
  }
  function chartLayout(d, m, W, H, pad) {
    var all = [d.scale[m], -d.scale[m]];
    var add = function (a) { (a || []).forEach(function (x) { if (x !== null) { all.push(x); } }); };
    add(d.now[m]);
    d.echoes.forEach(function (e) { add(e.past[m]); add(e.next[m]); });
    var lo = Math.min.apply(null, all), hi = Math.max.apply(null, all), g = (hi - lo) * 0.08; lo -= g; hi += g;
    var n = d.window + d.horizon - 1;
    var X = function (rel) { return r1(pad.l + (rel + d.window - 1) / Math.max(1, n) * (W - pad.l - pad.r)); };
    var Y = function (v) { return r1(pad.t + (hi - v) / (hi - lo) * (H - pad.t - pad.b)); };
    var base = [1, 2, 5, 10, 15, 30, 60, 120, 250, 500, 1000, 2000, 2500, 5000, 10000, 20000], want = (hi - lo) / 4;
    var step = m === 'spo2_avg' && want < 0.8 ? 0.5 : base.filter(function (s) { return s >= want; })[0] || 50000;
    var ticks = [];
    for (var v = Math.ceil(lo / step) * step; v <= hi; v += step) { ticks.push({ v: Math.abs(v) < 1e-9 ? 0 : v, y: Y(v) }); }
    return { X: X, Y: Y, ticks: ticks };
  }
  /* path through values that start at day $from (relative), gaps stay gaps */
  function path(L, values, from) {
    var d = '', pen = false;
    values.forEach(function (v, i) {
      if (v === null) { pen = false; return; }
      d += (pen ? 'L' : 'M') + L.X(from + i) + ' ' + L.Y(v);
      pen = true;
    });
    return d;
  }
  function tagText(tags, sport) {
    var out = [];
    Object.keys(tags || {}).forEach(function (k) { out.push((k.indexOf('c:') === 0 ? k.slice(2) : t('tag_' + k)) + ' ×' + tags[k]); });
    if (sport) { out.push(t('ec.workouts', { n: sport })); }
    return out.length ? out.join(' · ') : t('ec.nothing');
  }

  /* ====================================================== svg bits ====================================================== */
  function s(tag, attrs, kids) {
    var el = doc.createElementNS(NS, tag);
    Object.keys(attrs || {}).forEach(function (k) { if (attrs[k] !== null && attrs[k] !== undefined) { el.setAttribute(k, String(attrs[k])); } });
    (kids || []).forEach(function (c) { if (c) { el.appendChild(c); } });
    return el;
  }
  function txt(x, y, cls, str, anchor) { var el = s('text', { x: x, y: y, class: cls, 'text-anchor': anchor || 'middle' }); el.textContent = str; return el; }
  var ICON = 'M12 10.5a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3zM8 8a5.5 5.5 0 0 0 0 8M16 8a5.5 5.5 0 0 1 0 8M5 5a10 10 0 0 0 0 14M19 5a10 10 0 0 1 0 14';
  function icon(d, cls) { return s('svg', { viewBox: '0 0 24 24', class: cls, 'aria-hidden': 'true', focusable: 'false' }, [s('path', { d: d, fill: 'none', stroke: 'currentColor', 'stroke-width': 1.8, 'stroke-linecap': 'round' })]); }

  /* ====================================================== the sky ====================================================== */
  function sky(S) {
    var d = S.data, span = Math.max(1, d.span - 1), per = period(d.span), C = SKY.c;
    var svg = s('svg', { viewBox: '0 0 600 600', class: 'hc-ec-sky', role: 'img', 'aria-label': t('ec.sky.label', { c: d.sky.length, n: d.echoes.length }) });
    var thread = '';
    for (var off = span; off >= 0; off -= Math.max(1, per / 90)) { var p = skyPoint(off, span, per); thread += (thread ? 'L' : 'M') + p[0] + ' ' + p[1]; }
    svg.appendChild(s('path', { d: thread, class: 'hc-ec-thread' }));
    var dots = s('g', { class: 'hc-ec-dots' });
    d.sky.forEach(function (x) {
      var p = skyPoint(x[0], span, per), c = closeness(x[1]);
      var el = s('circle', { cx: p[0], cy: p[1], r: r1(2 + 3.6 * c * c), class: 'hc-ec-dot' + (x[1] <= 1.5 ? ' is-near' : x[1] <= 2.2 ? ' is-mid' : ''), 'fill-opacity': r1(0.34 + 0.66 * c * c) });
      el.style.animationDelay = Math.round((1 - x[0] / span) * 700) + 'ms';
      dots.appendChild(el);
    });
    svg.appendChild(dots);
    // the days being compared: the outer end of the thread
    var cur = '';
    for (var k = d.window - 1; k >= 0; k--) { var q = skyPoint(k, span, per); cur += (cur ? 'L' : 'M') + q[0] + ' ' + q[1]; }
    var now = skyPoint(0, span, per);
    S.arcs = d.echoes.map(function (e, i) {
      var p = skyPoint(e.ago, span, per), mx = (now[0] + p[0]) / 2, my = (now[1] + p[1]) / 2;
      var cx = r1(mx + (C - mx) * 0.55), cy = r1(my + (C - my) * 0.55);
      var g = s('g', { class: 'hc-ec-link' }, [
        s('path', { d: 'M' + now[0] + ' ' + now[1] + 'Q' + cx + ' ' + cy + ' ' + p[0] + ' ' + p[1], class: 'hc-ec-arc', pathLength: 1 }),
        s('circle', { cx: p[0], cy: p[1], r: 13, class: 'hc-ec-halo' }),
        s('circle', { cx: p[0], cy: p[1], r: 10, class: 'hc-ec-node' }),
        txt(p[0], p[1] + 4.2, 'hc-ec-nn', String(i + 1))
      ]);
      var ti = s('title', {}); ti.textContent = HC.day(e.from) + ' – ' + HC.day(e.to) + ' · ' + t('ec.match', { s: e.score }); g.appendChild(ti);
      g.addEventListener('click', function () { select(S, i); });
      g.style.animationDelay = (750 + i * 130) + 'ms';
      svg.appendChild(g);
      return g;
    });
    svg.appendChild(s('path', { d: cur, class: 'hc-ec-cur' }));
    svg.appendChild(s('circle', { cx: now[0], cy: now[1], r: 7, class: 'hc-ec-now' }));
    svg.appendChild(txt(now[0] + 16, now[1] - 8, 'hc-ec-nowt', t('ec.now'), 'start'));
    svg.appendChild(s('circle', { cx: C, cy: C, r: 52, class: 'hc-ec-core' }));
    svg.appendChild(txt(C, C + 6, 'hc-ec-big', String(d.echoes.length)));
    svg.appendChild(txt(C, C + 28, 'hc-ec-unit', t(d.echoes.length === 1 ? 'ec.center.one' : 'ec.center.other')));
    svg.appendChild(txt(C, 592, 'hc-ec-turn', t('ec.turn', { n: per / 7 })));
    return svg;
  }

  /* ====================================================== the fan chart ====================================================== */
  function drawChart(S) {
    var box = S.chartBox;
    if (!box) { return; }
    var d = S.data, m = S.metric, W = Math.max(280, box.clientWidth || 700), H = W < 520 ? 270 : 330, pad = { l: W < 520 ? 52 : 68, r: 14, t: 26, b: 28 };
    var L = chartLayout(d, m, W, H, pad), sc = d.scale[m];
    var svg = s('svg', { viewBox: '0 0 ' + W + ' ' + H, width: W, height: H, class: 'hc-ec-chart', role: 'img', 'aria-label': t('ec.chart.label', { metric: t('ec.m.' + m), w: d.window, h: d.horizon, n: d.echoes.length }) });
    var nx = L.X(0);
    svg.appendChild(s('rect', { x: nx, y: pad.t, width: W - pad.r - nx, height: H - pad.t - pad.b, class: 'hc-ec-future' }));
    svg.appendChild(s('rect', { x: pad.l, y: L.Y(sc), width: W - pad.l - pad.r, height: r1(L.Y(-sc) - L.Y(sc)), class: 'hc-ec-band' }));
    L.ticks.forEach(function (k) {
      svg.appendChild(s('line', { x1: pad.l, x2: W - pad.r, y1: k.y, y2: k.y, class: 'hc-ec-grid' + (k.v === 0 ? ' is-zero' : '') }));
      svg.appendChild(txt(pad.l - 8, k.y + 4, 'hc-ec-tt', fmt(m, k.v, true), 'end'));
    });
    svg.appendChild(s('line', { x1: nx, x2: nx, y1: pad.t - 8, y2: H - pad.b, class: 'hc-ec-nowline' }));
    svg.appendChild(txt(nx, pad.t - 13, 'hc-ec-tt is-strong', t('ec.now')));
    [-(d.window - 1), 5, d.horizon].forEach(function (rel) {
      if (rel === 0) { return; }
      svg.appendChild(txt(L.X(rel), H - 9, 'hc-ec-tt', rel > 0 ? '+' + rel : '−' + (-rel), rel === d.horizon ? 'end' : rel < 0 ? 'start' : 'middle'));
    });
    var order = d.echoes.map(function (e, i) { return i; }).sort(function (a, b) { return (a === S.sel ? 1 : 0) - (b === S.sel ? 1 : 0); });
    order.forEach(function (i) {
      var e = d.echoes[i];
      if (!e.past[m]) { return; }
      var cls = 'hc-ec-e' + (i === S.sel ? ' is-sel' : S.sel !== null ? ' is-dim' : '');
      var g = s('g', { class: cls });
      g.appendChild(s('path', { d: path(L, e.past[m], -(d.window - 1)), class: 'hc-ec-past' }));
      var tail = e.past[m][e.past[m].length - 1];
      g.appendChild(s('path', { d: path(L, [tail].concat(e.next[m]), 0), class: 'hc-ec-next' }));
      e.next[m].forEach(function (v, k) { if (v !== null) { g.appendChild(s('circle', { cx: L.X(k + 1), cy: L.Y(v), r: i === S.sel ? 3.2 : 1.8, class: 'hc-ec-pt' })); } });
      var lastK = -1; e.next[m].forEach(function (v, k) { if (v !== null) { lastK = k; } });
      if (i === S.sel && lastK >= 0) { g.appendChild(txt(L.X(lastK + 1) - 4, L.Y(e.next[m][lastK]) - 9, 'hc-ec-tag', String(i + 1), 'end')); }
      svg.appendChild(g);
    });
    var med = medianLine(d, m);
    if (med.some(function (v) { return v !== null; })) { svg.appendChild(s('path', { d: path(L, med, 1), class: 'hc-ec-med' })); }
    S.medKey.style.display = med.some(function (v) { return v !== null; }) ? '' : 'none';
    svg.appendChild(s('path', { d: path(L, d.now[m], -(d.window - 1)), class: 'hc-ec-mine' }));
    d.now[m].forEach(function (v, k) {
      if (v === null) { return; }
      var c = s('circle', { cx: L.X(k - d.window + 1), cy: L.Y(v), r: 3.6, class: 'hc-ec-mp' }), ti = s('title', {});
      ti.textContent = HC.day(d.days[k].d) + ' · ' + fmt(m, d.days[k].v[m], false) + ' (' + fmt(m, v, true) + ')';
      c.appendChild(ti);
      svg.appendChild(c);
    });
    HC.clear(box).appendChild(svg);
  }

  /* ====================================================== the view ====================================================== */
  function select(S, i) {
    S.sel = S.sel === i ? null : i;
    S.arcs.forEach(function (g, k) { g.setAttribute('class', 'hc-ec-link' + (S.sel === null ? '' : k === S.sel ? ' is-sel' : ' is-dim')); });
    S.items.forEach(function (b, k) { b.setAttribute('aria-pressed', S.sel === k ? 'true' : 'false'); });
    drawChart(S);
  }
  function chips(label, list, current, pick) {
    var box = h('div', { class: 'hc-ec-chips', role: 'group', 'aria-label': label });
    list.forEach(function (x) {
      box.appendChild(h('button', { type: 'button', class: 'hc-ec-chip', 'aria-pressed': x[0] === current ? 'true' : 'false', 'data-v': x[0], text: x[1], onclick: function () { pick(x[0], box); } }));
    });
    return box;
  }
  function press(box, v) { Array.prototype.forEach.call(box.children, function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-v') === String(v) ? 'true' : 'false'); }); }
  function daysTable(d, rows) {
    return h('div', { class: 'hc-ec-scroll', tabindex: '0', role: 'region', 'aria-label': t('ec.show') }, [h('table', { class: 'hc-table hc-small' }, [
      h('thead', {}, [h('tr', {}, [h('th', { scope: 'col', text: t('ec.t.day') })].concat(d.metrics.map(function (m) { return h('th', { scope: 'col', text: t('ec.m.' + m) }); })))]),
      h('tbody', {}, rows.map(function (r) {
        return h('tr', { class: r.rel > 0 ? 'is-after' : null }, [h('td', { text: HC.day(r.d) + (r.rel > 0 ? ' · +' + r.rel : '') })].concat(d.metrics.map(function (m) { return h('td', { class: 'hc-num', text: fmt(m, r.v[m], false) }); })));
      }))
    ])]);
  }
  function lazyTable(d, rows) {
    var holder = h('div', {}), det = h('details', { class: 'hc-ec-more' }, [h('summary', { text: t('ec.show') }), holder]);
    det.addEventListener('toggle', function () { if (det.open && !holder.firstChild) { holder.appendChild(daysTable(d, rows)); } });
    return det;
  }
  function echoCard(d, e, i) {
    var m = d.lead.metric, week = e.week[m];
    var back = e.next[m] && e.next[m].some(function (x) { return x !== null; })
      ? (e.back[m] ? t('ec.back', { d: e.back[m] }) : t('ec.back.none', { h: d.horizon })) : null;
    return h('li', { class: 'hc-ec-card' }, [
      h('div', { class: 'hc-ec-cardhead' }, [h('span', { class: 'hc-ec-no', 'aria-hidden': 'true', text: String(i + 1) }),
        h('h3', { text: HC.day(e.from) + ' – ' + HC.day(e.to) }), h('span', { class: 'hc-ec-badge', text: t('ec.match', { s: e.score }) })]),
      h('p', { class: 'hc-ec-week', text: week === null || week === undefined ? t('ec.week.none') : t('ec.week', { metric: t('ec.m.' + m), delta: fmt(m, week, true) }) }),
      back ? h('p', { class: 'hc-muted hc-small', text: back }) : null,
      h('dl', { class: 'hc-ec-noted' }, [h('dt', { text: t('ec.then') }), h('dd', { text: tagText(e.tags, e.workouts) }), h('dt', { text: t('ec.next') }), h('dd', { text: tagText(e.tagsNext, e.workoutsNext) })]),
      lazyTable(d, e.days)
    ]);
  }
  function render(S) {
    var d = S.data, f = finding(d), box = h('div', { class: 'hc-ec' });
    HC.clear(S.main).appendChild(box);
    var win = chips(t('ec.window'), [[3, t('ec.days', { n: 3 })], [7, t('ec.days', { n: 7 })], [14, t('ec.days', { n: 14 })]], d.window, function (v, b) { if (v !== S.window) { press(b, v); S.window = v; load(S); } });
    var right = h('div', { class: 'hc-ec-right' }, [
      h('h3', { class: 'hc-ec-find', 'aria-live': 'polite', text: f.line }),
      h('p', { class: 'hc-ec-proof', text: f.proof })
    ]);
    var hero = h('section', { class: 'hc-card hc-ec-hero' }, [
      h('div', { class: 'hc-ec-top' }, [h('h2', { text: t('ec.title') }), h('div', { class: 'hc-ec-win' }, [h('span', { 'aria-hidden': 'true', text: t('ec.window') }), win])])
    ]);
    box.appendChild(hero);
    var hasSky = d.sky.length > 0;
    S.items = []; S.arcs = []; S.chartBox = null;
    if (hasSky) {
      hero.appendChild(h('div', { class: 'hc-ec-stage' }, [h('div', { class: 'hc-ec-left' }, [sky(S), h('p', { class: 'hc-ec-cap', text: t('ec.sky') })]), right]));
    } else {
      hero.appendChild(right);
    }
    if (d.echoes.length) {
      var list = h('ul', { class: 'hc-ec-list', 'aria-label': t('ec.list') });
      d.echoes.forEach(function (e, i) {
        var b = h('button', { type: 'button', class: 'hc-ec-item', 'aria-pressed': 'false', onclick: function () { select(S, i); } }, [
          h('span', { class: 'hc-ec-no', 'aria-hidden': 'true', text: String(i + 1) }),
          h('span', { class: 'hc-ec-when' }, [h('strong', { text: HC.day(e.from) + ' – ' + HC.day(e.to) }), h('span', { text: t('ec.ago', { n: HC.num(Math.round(e.ago / 7), 0) }) })]),
          h('span', { class: 'hc-ec-score' }, [h('strong', { text: String(e.score) }), h('span', { text: t(e.close ? 'ec.close' : 'ec.loose') })])
        ]);
        S.items.push(b);
        list.appendChild(h('li', {}, [b]));
      });
      right.appendChild(list);
    }
    if (d.status !== 'ok' && d.status !== 'noecho') { right.appendChild(h('div', { class: 'hc-row' }, [h('a', { class: 'hc-btn', href: '#more', text: t('go_more') })])); }
    if (d.age !== null && d.age > 3) { right.appendChild(h('p', { class: 'hc-ec-stale', text: t('ec.stale', { d: HC.day(d.end), n: d.age }) })); }
    right.appendChild(h('p', { class: 'hc-ec-note', text: t('ec.note') }));

    if (d.echoes.length) {
      S.metric = d.metrics.indexOf(S.metric) >= 0 ? S.metric : d.lead.metric;
      S.sel = null;
      S.medKey = h('li', { class: 'hc-ec-key is-med' }, [h('i', { 'aria-hidden': 'true' }), h('span', { text: t('ec.l.median') })]);
      S.chartBox = h('div', { class: 'hc-ec-chartbox' });
      box.appendChild(h('section', { class: 'hc-card hc-ec-next-card' }, [
        h('h2', { text: t('ec.chart') }), h('p', { class: 'hc-muted hc-small', text: t('ec.chart.sub') }),
        chips(t('ec.metric'), d.metrics.map(function (m) { return [m, t('ec.m.' + m)]; }), S.metric, function (v, b) { press(b, v); S.metric = v; drawChart(S); }),
        S.chartBox,
        h('ul', { class: 'hc-ec-legend' }, ['mine', 'each', 'med', 'band'].map(function (k) {
          if (k === 'med') { return S.medKey; }
          return h('li', { class: 'hc-ec-key is-' + k }, [h('i', { 'aria-hidden': 'true' }), h('span', { text: t(k === 'mine' ? 'ec.l.now' : k === 'each' ? 'ec.l.echo' : 'ec.usual') })]);
        }))
      ]));
      box.appendChild(h('ul', { class: 'hc-ec-cards' }, d.echoes.map(function (e, i) { return echoCard(d, e, i); })));
    }
    if (d.days.length) { box.appendChild(h('section', { class: 'hc-card' }, [h('h2', { text: t('ec.yours') }), lazyTable(d, d.days)])); }
    box.appendChild(h('section', { class: 'hc-card hc-ec-method' }, [h('h2', { text: t('ec.how') }), h('p', { class: 'hc-muted', text: t('ec.how.text') })]));
    if (S.chartBox) { drawChart(S); }
  }
  function fail(S, e) {
    HC.clear(S.main).appendChild(h('section', { class: 'hc-card' }, [h('h2', { text: t('ec.title') }), h('p', { text: S.ui && S.ui.errText ? S.ui.errText(e) : t('err_generic') }),
      h('button', { type: 'button', class: 'hc-btn', text: t('ec.retry'), onclick: function () { E.view(S.main, S.ui); } })]));
  }
  function load(S) {
    var want = S.window;
    if (S.data) { S.main.setAttribute('aria-busy', 'true'); }
    HC.api('GET', '/api/echoes?window=' + want).then(function (d) {
      if (!S.alive || want !== S.window) { return; }
      S.main.removeAttribute('aria-busy');
      S.data = d;
      render(S);
    }, function (e) {
      if (!S.alive || want !== S.window) { return; }
      S.main.removeAttribute('aria-busy');
      fail(S, e);
    });
  }

  E.destroy = function () {
    var S = E.S;
    if (!S) { return; }
    S.alive = false;
    S.main.removeAttribute('aria-busy');
    if (S.onResize) { root.removeEventListener('resize', S.onResize); }
    E.S = null;
  };
  E.view = function (main, ui) {
    E.destroy();
    var S = E.S = { alive: true, main: main, ui: ui, data: null, window: 7, metric: null, sel: null, items: [], arcs: [] };
    HC.clear(main).appendChild(h('div', { class: 'hc-card hc-tp-loading', 'aria-busy': 'true', text: t('ec.loading') }));
    var last = 0;
    S.onResize = function () { if (S.chartBox && S.chartBox.clientWidth !== last) { last = S.chartBox.clientWidth; drawChart(S); } };
    root.addEventListener('resize', S.onResize);
    load(S);
  };
  /* link card for Today and More: no request, nothing is computed until the view opens */
  E.entryCard = function () {
    return h('a', { class: 'hc-card hc-tp-mini hc-ec-entry', href: '#echoes' }, [
      h('span', { class: 'hc-tp-mini-ico', 'aria-hidden': 'true' }, [icon(ICON, 'hc-tp-mini-glyph')]),
      h('div', { class: 'hc-tp-mini-main' }, [h('div', { class: 'hc-tp-mini-title', text: t('ec.title') }), h('div', { class: 'hc-muted hc-small', text: t('ec.entry') })]),
      h('span', { class: 'hc-tp-mini-go', 'aria-hidden': 'true', text: '›' })
    ]);
  };

  E._pure = { fmt: fmt, median: median, period: period, skyPoint: skyPoint, closeness: closeness, outcome: outcome, finding: finding, medianLine: medianLine, chartLayout: chartLayout, path: path, tagText: tagText };
  if (typeof module === 'object' && module.exports) { module.exports = E; }
})(typeof self !== 'undefined' ? self : this);
