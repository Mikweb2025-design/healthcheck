/* Health Check – "Ripples" (Nachwirkung / Onda lunga / Estela): how long a kind of day stays visible in the daily values. A pond with
 * one ring per day after it and one slice per value, a chart with every single time as a thin line, the middle and the band that days
 * picked by chance would give, and the measured numbers. Everything is computed by the server (Domain/Ripples.php) when the view
 * opens; this file words and draws it. Plain DOM + SVG, text only through textContent. Pure helpers are exported for node tests. */
(function (root) {
  'use strict';
  var HC = root.HC = root.HC || {}, h = HC.h;
  var t = function (k, p) { return HC.i18n.t(k, p); };
  var doc = root.document;
  var NS = 'http://www.w3.org/2000/svg';
  var R = HC.ripples = { S: null };
  var UNIT = { resting_hr: ['bpm', 0], hrv: ['ms', 0], sleep_total: ['', 0], steps: ['', 0], spo2_avg: ['%', 1] };
  var MIN = { resting_hr: 1.5, hrv: 3, sleep_total: 20, steps: 1000, spo2_avg: 0.5 };
  var C = 300, R0 = 66, RW = 25, GAP = 34;

  /* ====================================================== pure helpers ====================================================== */
  function r1(v) { return Math.round(v * 100) / 100; }
  function fmt(m, v, signed, fine) {
    if (v === null || v === undefined) { return '–'; }
    var u = UNIT[m] || ['', 0];
    if (fine && (m === 'resting_hr' || m === 'hrv')) { u = [u[0], 1]; }
    var p = Math.pow(10, u[1]), x = Math.round(Math.abs(v) * p) / p;
    var sign = x === 0 ? (signed ? '±' : '') : v < 0 ? '−' : signed ? '+' : '';
    if (m === 'sleep_total') {
      var min = Math.round(x);
      return sign + (min < 60 && signed ? min + ' min' : Math.floor(min / 60) + ' h ' + (min % 60 < 10 ? '0' : '') + (min % 60));
    }
    return sign + HC.num(x, u[1]) + (u[0] ? (u[0] === '%' ? ' %' : ' ' + u[0]) : '');
  }
  function stoneName(id) {
    if (!id) { return ''; }
    if (id.indexOf('t:c:') === 0) { return id.slice(4); }
    if (id.indexOf('t:') === 0) { return t('tag_' + id.slice(2)); }
    return t('rp.s.' + id);
  }
  function ruleText(d) {
    if (!d.trigger) { return ''; }
    if (d.trigger.indexOf('t:') === 0) { return t('rp.r.tag', { tag: stoneName(d.trigger) }); }
    return t('rp.r.' + d.trigger, { m: d.rule && d.rule.minutes ? d.rule.minutes : 0 });
  }
  function row(d, m) { return d.metrics.filter(function (x) { return x.id === m; })[0] || null; }
  /* one sentence for one value */
  function verdict(d, x) {
    if (x.peak === null) { return t('rp.v.none'); }
    var dir = x.dir > 0 ? 'up' : 'down';
    if (x.last === 0) { return t('rp.v.day0.' + dir); }
    if (x.back === null) { return t('rp.v.long.' + dir, { h: d.after }); }
    return t('rp.v.until.' + dir, { d: x.last });
  }
  function finding(d) {
    if (d.status === 'nodata') { return { line: t('rp.f.nodata'), proof: t('rp.p.nodata') }; }
    if (d.status === 'history') { return { line: t('rp.f.history'), proof: t('rp.p.history', { have: d.have, need: d.need }) }; }
    if (d.status === 'noevents') { return { line: t('rp.f.noevents'), proof: t('rp.p.noevents', { n: d.min }) }; }
    var s = stoneName(d.trigger);
    if (d.status === 'few') { return { line: t('rp.f.few', { stone: s }), proof: t('rp.p.few', { c: d.count, n: d.min }) }; }
    var x = d.lead ? row(d, d.lead) : null;
    if (!x) { return { line: t('rp.f.none', { stone: s }), proof: t('rp.p.none', { n: d.count }) }; }
    var dir = x.dir > 0 ? 'up' : 'down', p = { stone: s, metric: t('rp.m.' + x.id), d: x.last, h: d.after };
    var line = t(x.last === 0 ? 'rp.f.day0.' + dir : x.back === null ? 'rp.f.long.' + dir : 'rp.f.until.' + dir, p);
    var proof = [t('rp.p.peak', { delta: fmt(x.id, x.peak, true), d: x.peakDay, n: x.n })];
    proof.push(x.back === null ? t('rp.p.open', { h: d.after }) : t('rp.p.back', { d: x.back }));
    if (x.already) { proof.push(t('rp.p.already')); }
    return { line: line, proof: proof.join(' ') };
  }
  /* how strongly a cell of the pond is painted, 0..1 */
  function strength(m, v, out) {
    if (v === null) { return 0; }
    var z = Math.abs(v) / (MIN[m] || 1);
    return out ? r1(Math.min(1, 0.5 + 0.17 * z)) : r1(Math.min(0.22, 0.07 + 0.07 * z));
  }
  function polar(rad, deg) { var a = deg * Math.PI / 180; return [r1(C + rad * Math.sin(a)), r1(C - rad * Math.cos(a))]; }
  /* ring segment between two angles (clockwise from the top) and two radii */
  function arcPath(r0, r1_, a0, a1) {
    var p = polar(r1_, a0), q = polar(r1_, a1), u = polar(r0, a1), v = polar(r0, a0), big = a1 - a0 > 180 ? 1 : 0;
    return 'M' + p + 'A' + r1_ + ' ' + r1_ + ' 0 ' + big + ' 1 ' + q + 'L' + u + 'A' + r0 + ' ' + r0 + ' 0 ' + big + ' 0 ' + v + 'Z';
  }
  function sectors(n) {
    var w = (360 - GAP) / Math.max(1, n), out = [];
    for (var i = 0; i < n; i++) { out.push([r1(GAP / 2 + i * w + 1.2), r1(GAP / 2 + (i + 1) * w - 1.2)]); }
    return out;
  }
  function chartLayout(d, x, W, H, pad) {
    var all = [0, MIN[x.id] * 2, -MIN[x.id] * 2];
    var add = function (a) { a.forEach(function (v) { if (v !== null) { all.push(v); } }); };
    add(x.mid); add(x.lo); add(x.hi);
    // single times may lie far out: the scale follows the middle nine tenths of them, the rest is clipped at the edge
    var each = [];
    x.lines.forEach(function (l) { l.v.forEach(function (v) { if (v !== null) { each.push(v); } }); });
    each.sort(function (a, b) { return a - b; });
    if (each.length) { all.push(each[Math.floor(0.05 * (each.length - 1))], each[Math.ceil(0.95 * (each.length - 1))]); }
    var lo = Math.min.apply(null, all), hi = Math.max.apply(null, all), g = (hi - lo) * 0.06; lo -= g; hi += g;
    var n = d.before + d.after;
    var X = function (rel) { return r1(pad.l + (rel + d.before) / n * (W - pad.l - pad.r)); };
    var Y = function (v) { return r1(pad.t + (hi - Math.max(lo, Math.min(hi, v))) / (hi - lo) * (H - pad.t - pad.b)); };
    var base = [0.5, 1, 2, 5, 10, 15, 30, 60, 120, 250, 500, 1000, 2000, 2500, 5000, 10000, 20000], want = (hi - lo) / 4;
    var step = base.filter(function (s) { return s >= want; })[0] || 50000;
    var ticks = [];
    for (var v = Math.ceil(lo / step) * step; v <= hi; v += step) { ticks.push({ v: Math.abs(v) < 1e-9 ? 0 : v, y: Y(v) }); }
    return { X: X, Y: Y, ticks: ticks };
  }
  /* path through values that start at offset $from, gaps stay gaps */
  function path(L, values, from) {
    var d = '', pen = false;
    values.forEach(function (v, i) {
      if (v === null) { pen = false; return; }
      d += (pen ? 'L' : 'M') + L.X(from + i) + ' ' + L.Y(v);
      pen = true;
    });
    return d;
  }
  /* the chance band as closed shapes, one per unbroken stretch */
  function band(L, lo, hi, from) {
    var out = '', run = [];
    var close = function () {
      if (run.length > 1) {
        out += 'M' + run.map(function (i) { return L.X(from + i) + ' ' + L.Y(hi[i]); }).join('L') + 'L' + run.slice().reverse().map(function (i) { return L.X(from + i) + ' ' + L.Y(lo[i]); }).join('L') + 'Z';
      }
      run = [];
    };
    lo.forEach(function (v, i) { if (v === null || hi[i] === null) { close(); } else { run.push(i); } });
    close();
    return out;
  }

  /* ====================================================== svg bits ====================================================== */
  function s(tag, attrs, kids) {
    var el = doc.createElementNS(NS, tag);
    Object.keys(attrs || {}).forEach(function (k) { if (attrs[k] !== null && attrs[k] !== undefined) { el.setAttribute(k, String(attrs[k])); } });
    (kids || []).forEach(function (c) { if (c) { el.appendChild(c); } });
    return el;
  }
  function txt(x, y, cls, str, anchor) { var el = s('text', { x: x, y: y, class: cls, 'text-anchor': anchor || 'middle' }); el.textContent = str; return el; }
  function title(el, str) { var ti = s('title', {}); ti.textContent = str; el.appendChild(ti); return el; }
  var ICON = 'M12 11a1 1 0 1 0 0 2 1 1 0 0 0 0-2zM7.5 12a4.5 3.2 0 1 0 9 0 4.5 3.2 0 1 0-9 0zM3 12a9 6.6 0 1 0 18 0 9 6.6 0 1 0-18 0z';
  function icon(d, cls) { return s('svg', { viewBox: '0 0 24 24', class: cls, 'aria-hidden': 'true', focusable: 'false' }, [s('path', { d: d, fill: 'none', stroke: 'currentColor', 'stroke-width': 1.6 })]); }

  /* ====================================================== the pond ====================================================== */
  function pond(S) {
    var d = S.data, n = d.metrics.length, sec = sectors(n), outer = R0 + (d.after + 1) * RW;
    var svg = s('svg', { viewBox: '-62 -22 724 636', class: 'hc-rip-pond', role: 'img', 'aria-label': t('rp.pond.label', { stone: stoneName(d.trigger), n: d.count }) });
    [0, 1, 2].forEach(function (i) { var c = s('circle', { cx: C, cy: C, r: outer, class: 'hc-rip-wave' }); c.style.animationDelay = (i * 340) + 'ms'; svg.appendChild(c); });
    S.slices = [];
    d.metrics.forEach(function (x, i) {
      var g = s('g', { class: 'hc-rip-slice' });
      for (var k = 0; k <= d.after; k++) {
        var j = d.before + k, v = x.mid[j], o = x.own && k === 0 ? 0 : x.out[j];
        var cls = x.own && k === 0 ? 'is-own' : o > 0 ? 'is-up' : o < 0 ? 'is-down' : v === null ? 'is-gap' : 'is-quiet';
        var cell = s('path', { d: arcPath(R0 + k * RW + 1.5, R0 + (k + 1) * RW - 1.5, sec[i][0], sec[i][1]), class: 'hc-rip-cell ' + cls, 'fill-opacity': cls === 'is-own' || cls === 'is-gap' ? null : strength(x.id, v, o) });
        cell.style.animationDelay = (150 + k * 110) + 'ms';
        title(cell, t('rp.m.' + x.id) + ' · ' + t('rp.day', { d: k }) + ': ' + fmt(x.id, v, true) + ' · ' + t(x.own && k === 0 ? 'rp.c.own' : o > 0 ? 'rp.c.up' : o < 0 ? 'rp.c.down' : v === null ? 'rp.c.gap' : 'rp.c.quiet'));
        g.appendChild(cell);
      }
      g.appendChild(s('path', { d: arcPath(outer + 3, outer + 7, sec[i][0], sec[i][1]), class: 'hc-rip-rim' }));
      var mid = (sec[i][0] + sec[i][1]) / 2, p = polar(outer + 24, mid), side = Math.sin(mid * Math.PI / 180);
      g.appendChild(txt(p[0], p[1] + (Math.cos(mid * Math.PI / 180) < -0.5 ? 14 : 5), 'hc-rip-ml', t('rp.short.' + x.id), side > 0.35 ? 'start' : side < -0.35 ? 'end' : 'middle'));
      g.addEventListener('click', function () { pickMetric(S, x.id); });
      svg.appendChild(g);
      S.slices.push([x.id, g]);
    });
    for (var k = 0; k <= d.after; k++) { svg.appendChild(txt(C, C - R0 - k * RW - RW / 2 + 5, 'hc-rip-dn', k === 0 ? '0' : '+' + k)); }
    svg.appendChild(txt(C, C - outer - 12, 'hc-rip-turn', t('rp.days')));
    svg.appendChild(s('circle', { cx: C, cy: C, r: R0 - 8, class: 'hc-rip-stone' }));
    svg.appendChild(txt(C, C + 6, 'hc-rip-big', String(d.count)));
    svg.appendChild(txt(C, C + 28, 'hc-rip-unit', t(d.count === 1 ? 'rp.times.one' : 'rp.times')));
    return svg;
  }

  /* ====================================================== the chart ====================================================== */
  function drawChart(S) {
    var box = S.chartBox;
    if (!box) { return; }
    var d = S.data, x = row(d, S.metric), W = Math.max(280, box.clientWidth || 700), H = W < 520 ? 270 : 340, pad = { l: W < 520 ? 56 : 72, r: 14, t: 26, b: 30 };
    var L = chartLayout(d, x, W, H, pad), O = d.before;
    var svg = s('svg', { viewBox: '0 0 ' + W + ' ' + H, width: W, height: H, class: 'hc-rip-chart', role: 'img', 'aria-label': t('rp.chart.label', { metric: t('rp.m.' + x.id), stone: stoneName(d.trigger), n: x.n }) });
    svg.appendChild(s('rect', { x: L.X(-0.5), y: pad.t, width: r1(L.X(0.5) - L.X(-0.5)), height: H - pad.t - pad.b, class: 'hc-rip-zero' }));
    L.ticks.forEach(function (k) {
      svg.appendChild(s('line', { x1: pad.l, x2: W - pad.r, y1: k.y, y2: k.y, class: 'hc-rip-grid' + (k.v === 0 ? ' is-zero' : '') }));
      svg.appendChild(txt(pad.l - 8, k.y + 4, 'hc-rip-tt', fmt(x.id, k.v, true), 'end'));
    });
    svg.appendChild(txt(L.X(0), pad.t - 10, 'hc-rip-tt is-strong', t('rp.thatday')));
    for (var rel = -d.before; rel <= d.after; rel++) {
      svg.appendChild(txt(L.X(rel), H - 9, 'hc-rip-tt', rel > 0 ? '+' + rel : rel < 0 ? '−' + (-rel) : '0', 'middle'));
    }
    var lines = s('g', { class: 'hc-rip-lines' });
    x.lines.forEach(function (l) { if (l.d !== S.day) { lines.appendChild(s('path', { d: path(L, l.v, -d.before), class: 'hc-rip-line' })); } });
    svg.appendChild(lines);
    svg.appendChild(s('path', { d: band(L, x.lo, x.hi, -d.before), class: 'hc-rip-band' }));
    var one = x.lines.filter(function (l) { return l.d === S.day; })[0];
    if (one) {
      svg.appendChild(s('path', { d: path(L, one.v, -d.before), class: 'hc-rip-one' }));
      one.v.forEach(function (v, i) { if (v !== null) { svg.appendChild(title(s('circle', { cx: L.X(i - O), cy: L.Y(v), r: 3.2, class: 'hc-rip-onep' }), HC.day(HC.addDays(one.d, i - O)) + ' · ' + fmt(x.id, one.base + v, false) + ' (' + fmt(x.id, v, true) + ')')); } });
    }
    svg.appendChild(s('path', { d: path(L, x.mid, -d.before), class: 'hc-rip-mid' }));
    x.mid.forEach(function (v, i) {
      if (v === null) { return; }
      var o = x.own && i === O ? 0 : x.out[i];
      svg.appendChild(title(s('circle', { cx: L.X(i - O), cy: L.Y(v), r: o ? 6.5 : 4, class: 'hc-rip-mp' + (o > 0 ? ' is-up' : o < 0 ? ' is-down' : '') }), t('rp.day', { d: i - O }) + ' · ' + fmt(x.id, v, true)));
    });
    HC.clear(box).appendChild(svg);
  }
  function numbers(d, x) {
    var days = [];
    for (var rel = -d.before; rel <= d.after; rel++) { days.push(rel); }
    return h('div', { class: 'hc-rip-scroll', tabindex: '0', role: 'region', 'aria-label': t('rp.numbers') }, [h('table', { class: 'hc-table hc-small' }, [
      h('thead', {}, [h('tr', {}, ['rp.t.day', 'rp.t.mid', 'rp.t.band', 'rp.t.n'].map(function (k) { return h('th', { scope: 'col', text: t(k) }); }))]),
      h('tbody', {}, days.map(function (rel, i) {
        return h('tr', {}, [h('th', { scope: 'row', text: rel > 0 ? '+' + rel : String(rel).replace('-', '−') }), h('td', { class: 'hc-num', text: fmt(x.id, x.mid[i], true, true) }),
          h('td', { class: 'hc-num', text: x.lo[i] === null ? '–' : fmt(x.id, x.lo[i], true, true) + ' … ' + fmt(x.id, x.hi[i], true, true) }), h('td', { class: 'hc-num', text: String(x.count[i]) })]);
      }))
    ])]);
  }
  /* every single time with its measured values: the proof behind the lines */
  function every(d, x) {
    var head = [t('rp.t.date'), t('rp.t.base')];
    for (var rel = 0; rel <= d.after; rel++) { head.push(rel ? '+' + rel : '0'); }
    return h('div', { class: 'hc-rip-scroll', tabindex: '0', role: 'region', 'aria-label': t('rp.every') }, [h('table', { class: 'hc-table hc-small' }, [
      h('thead', {}, [h('tr', {}, head.map(function (v) { return h('th', { scope: 'col', text: v }); }))]),
      h('tbody', {}, x.lines.slice().reverse().map(function (l) {
        return h('tr', {}, [h('th', { scope: 'row', text: HC.day(l.d) }), h('td', { class: 'hc-num', text: fmt(x.id, l.base, false) })].concat(l.v.slice(d.before).map(function (v) {
          return h('td', { class: 'hc-num', text: v === null ? '–' : fmt(x.id, l.base + v, false) });
        })));
      }))
    ])]);
  }
  function lazy(label, make) {
    var holder = h('div', {}), det = h('details', { class: 'hc-rip-more' }, [h('summary', { text: label }), holder]);
    det.addEventListener('toggle', function () { if (det.open && !holder.firstChild) { holder.appendChild(make()); } });
    return det;
  }

  /* ====================================================== the view ====================================================== */
  function press(box, v) { Array.prototype.forEach.call(box.querySelectorAll('button'), function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-v') === v ? 'true' : 'false'); }); }
  function pickMetric(S, m) {
    S.metric = m;
    S.slices.forEach(function (p) { p[1].setAttribute('class', 'hc-rip-slice' + (p[0] === m ? ' is-sel' : '')); });
    press(S.list, m); press(S.chips, m);
    details(S);
  }
  function details(S) {
    var d = S.data, x = row(d, S.metric);
    if (!x.lines.some(function (l) { return l.d === S.day; })) { S.day = ''; }
    HC.clear(S.pick);
    S.pick.appendChild(h('option', { value: '', text: t('rp.all') }));
    x.lines.slice().reverse().forEach(function (l) { S.pick.appendChild(h('option', { value: l.d, text: HC.day(l.d) })); });
    S.pick.value = S.day;
    HC.clear(S.tables);
    S.tables.appendChild(lazy(t('rp.numbers'), function () { return numbers(d, x); }));
    S.tables.appendChild(lazy(t('rp.every'), function () { return every(d, x); }));
    drawChart(S);
  }
  function chip(value, label, on, pick, extra) {
    return h('button', { type: 'button', class: 'hc-rip-chip', 'aria-pressed': on ? 'true' : 'false', 'data-v': value, onclick: pick }, [h('span', { text: label })].concat(extra ? [h('b', { text: extra })] : []));
  }
  function render(S) {
    var d = S.data, f = finding(d), box = h('div', { class: 'hc-rip' });
    HC.clear(S.main).appendChild(box);
    S.chartBox = null; S.slices = [];
    var hero = h('section', { class: 'hc-card hc-rip-hero' }, [h('h2', { text: t('rp.title') }), h('p', { class: 'hc-rip-sub', text: t('rp.sub') })]);
    box.appendChild(hero);
    if (d.triggers.length) {
      var stones = h('div', { class: 'hc-rip-chips hc-rip-stones', role: 'group', 'aria-label': t('rp.stones') });
      d.triggers.forEach(function (x) {
        stones.appendChild(chip(x.id, stoneName(x.id), x.id === d.trigger, function () { if (x.id !== S.trigger) { press(stones, x.id); S.trigger = x.id; load(S); } }, HC.num(x.n, 0) + '×'));
      });
      hero.appendChild(stones);
    }
    var right = h('div', { class: 'hc-rip-right' }, [h('h3', { class: 'hc-rip-find', 'aria-live': 'polite', text: f.line }), h('p', { class: 'hc-rip-proof', text: f.proof })]);
    if (d.status === 'ok') {
      S.metric = d.metrics.some(function (x) { return x.id === S.metric; }) ? S.metric : d.lead || d.metrics[0].id;
      S.list = h('ul', { class: 'hc-rip-list', 'aria-label': t('rp.values') });
      d.metrics.forEach(function (x) {
        S.list.appendChild(h('li', {}, [h('button', { type: 'button', class: 'hc-rip-item' + (x.peak === null ? '' : x.dir > 0 ? ' is-up' : ' is-down'), 'aria-pressed': 'false', 'data-v': x.id, onclick: function () { pickMetric(S, x.id); } }, [
          h('span', { class: 'hc-rip-when' }, [h('strong', { text: t('rp.short.' + x.id) }), h('span', { text: verdict(d, x) })]),
          h('span', { class: 'hc-rip-num', text: x.peak === null ? '' : fmt(x.id, x.peak, true) })
        ])]));
      });
      right.appendChild(S.list);
      right.appendChild(h('p', { class: 'hc-rip-rule', text: ruleText(d) }));
      hero.appendChild(h('div', { class: 'hc-rip-stage' }, [h('div', { class: 'hc-rip-left' }, [pond(S),
        h('ul', { class: 'hc-rip-legend' }, ['up', 'down', 'quiet'].map(function (k) { return h('li', { class: 'is-' + k }, [h('i', { 'aria-hidden': 'true' }), h('span', { text: t('rp.k.' + k) })]); })),
        h('p', { class: 'hc-rip-cap', text: t('rp.pond') })]), right]));
    } else {
      hero.appendChild(right);
      if (d.status === 'noevents' || d.status === 'few') {
        if (d.trigger) { right.appendChild(h('p', { class: 'hc-rip-rule', text: ruleText(d) })); }
        right.appendChild(h('p', { class: 'hc-rip-proof', text: t('rp.howto') }));
        right.appendChild(h('div', { class: 'hc-row' }, [h('a', { class: 'hc-btn', href: '#lab', text: t('rp.tolab') })]));
        if (d.events.length) { right.appendChild(h('p', { class: 'hc-rip-rule', text: t('rp.found') + ' ' + d.events.map(function (e) { return HC.day(e.d); }).join(' · ') })); }
      } else {
        right.appendChild(h('div', { class: 'hc-row' }, [h('a', { class: 'hc-btn', href: '#more', text: t('go_more') })]));
      }
    }
    right.appendChild(h('p', { class: 'hc-rip-note', text: t('rp.note') }));
    if (d.status === 'ok') {
      S.chips = h('div', { class: 'hc-rip-chips', role: 'group', 'aria-label': t('rp.values') });
      d.metrics.forEach(function (x) { S.chips.appendChild(chip(x.id, t('rp.short.' + x.id), false, function () { pickMetric(S, x.id); })); });
      S.chartBox = h('div', { class: 'hc-rip-chartbox' });
      S.pick = h('select', { class: 'hc-rip-select', 'aria-label': t('rp.one'), onchange: function () { S.day = S.pick.value; drawChart(S); } });
      S.tables = h('div', {});
      box.appendChild(h('section', { class: 'hc-card hc-rip-chartcard' }, [
        h('h2', { text: t('rp.chart') }), h('p', { class: 'hc-muted hc-small', text: t('rp.chart.sub') }), S.chips, S.chartBox,
        h('ul', { class: 'hc-rip-keys' }, ['mid', 'band', 'line'].map(function (k) { return h('li', { class: 'is-' + k }, [h('i', { 'aria-hidden': 'true' }), h('span', { text: t('rp.l.' + k) })]); })),
        h('label', { class: 'hc-rip-pickrow' }, [h('span', { text: t('rp.one') }), S.pick]), S.tables]));
    }
    box.appendChild(h('section', { class: 'hc-card hc-rip-method' }, [h('h2', { text: t('rp.how') }), h('p', { class: 'hc-muted', text: t('rp.how.text') })]));
    if (d.status === 'ok') { pickMetric(S, S.metric); }
  }
  function fail(S, e) {
    HC.clear(S.main).appendChild(h('section', { class: 'hc-card' }, [h('h2', { text: t('rp.title') }), h('p', { text: S.ui && S.ui.errText ? S.ui.errText(e) : t('err_generic') }),
      h('button', { type: 'button', class: 'hc-btn', text: t('rp.retry'), onclick: function () { R.view(S.main, S.ui); } })]));
  }
  function load(S) {
    var want = S.trigger;
    if (S.data) { S.main.setAttribute('aria-busy', 'true'); }
    HC.api('GET', '/api/ripples' + (want ? '?trigger=' + encodeURIComponent(want) : '')).then(function (d) {
      if (!S.alive || want !== S.trigger) { return; }
      S.main.removeAttribute('aria-busy');
      S.data = d;
      S.day = '';
      S.metric = null;
      render(S);
      if (want) {
        var on = S.main.querySelector('.hc-rip-stones [aria-pressed="true"]');
        if (on) { on.focus({ preventScroll: true }); }
      }
    }, function (e) {
      if (!S.alive || want !== S.trigger) { return; }
      S.main.removeAttribute('aria-busy');
      fail(S, e);
    });
  }

  R.destroy = function () {
    var S = R.S;
    if (!S) { return; }
    S.alive = false;
    S.main.removeAttribute('aria-busy');
    if (S.onResize) { root.removeEventListener('resize', S.onResize); }
    R.S = null;
  };
  R.view = function (main, ui) {
    R.destroy();
    var S = R.S = { alive: true, main: main, ui: ui, data: null, trigger: '', metric: null, day: '', slices: [] };
    HC.clear(main).appendChild(h('div', { class: 'hc-card hc-tp-loading', 'aria-busy': 'true', text: t('rp.loading') }));
    var last = 0;
    S.onResize = function () { if (S.chartBox && S.chartBox.clientWidth !== last) { last = S.chartBox.clientWidth; drawChart(S); } };
    root.addEventListener('resize', S.onResize);
    load(S);
  };
  /* link card for Today and More: no request, nothing is computed until the view opens */
  R.entryCard = function () {
    return h('a', { class: 'hc-card hc-tp-mini hc-rip-entry', href: '#ripples' }, [
      h('span', { class: 'hc-tp-mini-ico', 'aria-hidden': 'true' }, [icon(ICON, 'hc-tp-mini-glyph')]),
      h('div', { class: 'hc-tp-mini-main' }, [h('div', { class: 'hc-tp-mini-title', text: t('rp.title') }), h('div', { class: 'hc-muted hc-small', text: t('rp.entry') })]),
      h('span', { class: 'hc-tp-mini-go', 'aria-hidden': 'true', text: '›' })
    ]);
  };

  R._pure = { fmt: fmt, stoneName: stoneName, ruleText: ruleText, finding: finding, verdict: verdict, strength: strength, arcPath: arcPath, sectors: sectors, chartLayout: chartLayout, path: path, band: band };
  if (typeof module === 'object' && module.exports) { module.exports = R; }
})(typeof self !== 'undefined' ? self : this);
