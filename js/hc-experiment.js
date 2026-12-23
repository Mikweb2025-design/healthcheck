/* Health Check – the coin trial ("Experiment"): a randomised experiment on oneself. The server (Domain/Experiment.php) tosses the
 * coins, keeps the future envelopes to itself and evaluates the trial with an exact randomisation test; this file words and draws
 * it. Plain DOM + SVG, text only through textContent. Pure helpers are exported (HC.experiment._pure) for node tests. */
(function (root) {
  'use strict';
  var HC = root.HC = root.HC || {}, h = HC.h;
  var t = function (k, p) { return HC.i18n.t(k, p); };
  var doc = root.document;
  var NS = 'http://www.w3.org/2000/svg';
  var E = HC.experiment = { S: null };
  var UNIT = { sleep_total: ['min', 0], sleep_deep: ['min', 0], hrv: ['ms', 1], resting_hr: ['bpm', 1], steps: ['', 0] };
  var ICON = 'M9 3h6M10 3v5l-5 10a2 2 0 0 0 2 3h10a2 2 0 0 0 2-3L14 8V3M7.500 15h9';

  /* ====================================================== pure helpers ====================================================== */
  function r1(v) { return Math.round(v * 100) / 100; }
  function fmt(o, v, signed) {
    if (v === null || v === undefined) { return '–'; }
    var u = UNIT[o] || ['', 0], p = Math.pow(10, u[1]), x = Math.round(Math.abs(v) * p) / p;
    var sign = x === 0 ? (signed ? '±' : '') : v < 0 ? '−' : signed ? '+' : '';
    if ((o === 'sleep_total' || o === 'sleep_deep') && !signed && x >= 60) {
      var min = Math.round(x);
      return sign + Math.floor(min / 60) + ' h ' + (min % 60 < 10 ? '0' : '') + (min % 60);
    }
    return sign + HC.num(x, u[1]) + (u[0] ? ' ' + u[0] : '');
  }
  function lever(x) { return x.lever === 'custom' ? x.label : t('ex.l.' + x.lever); }
  /* "0.6 %", never "0 %": the observed coin fall itself always counts */
  function percent(p) { var v = p * 100; return (v < 0.1 ? '< ' + HC.num(0.1, 1) : HC.num(v, v < 10 ? 1 : 0)) + ' %'; }
  function verdict(r) {
    if (r.verdict === 'open' || r.verdict === 'short') { return t('ex.v.' + r.verdict); }
    return t('ex.v.' + r.verdict + (r.effect * r.better >= 0 ? '.better' : '.worse'));
  }
  function sentences(r) {
    if (r.verdict === 'short') { return [t('ex.r.short', { k: r.k, n: 6 })]; }
    var out = [t('ex.r.sentence', { what: lever(r), outcome: t('ex.o.' + r.outcome), delta: fmt(r.outcome, r.effect, true) }),
      t('ex.r.ways', { n: HC.num(r.ways, 0), x: HC.num(r.extreme, 0), p: percent(r.p) })];
    if (r.verdict === 'open') { out.push(t('ex.r.open', { n: r.days })); }
    return out;
  }
  /* bars of the coin histogram and where the observed difference lies, in a W x H box */
  function coinLayout(r, W, H, pad) {
    var n = r.hist.length, top = Math.max.apply(null, r.hist), inner = W - pad.l - pad.r, bw = inner / n, base = H - pad.b;
    var X = function (v) { var half = (n - 1) / 2; return r1(pad.l + bw * (half + 0.5 + (r.max > 0 ? v / r.max : 0) * half)); };
    var bars = r.hist.map(function (c, i) {
      // square root keeps the rare, extreme outcomes visible
      var hh = c ? Math.max(2, Math.sqrt(c / top) * (base - pad.t)) : 0;
      return { x: r1(pad.l + i * bw + bw * 0.12), w: r1(bw * 0.76), y: r1(base - hh), h: r1(hh), far: r.far[i] > 0 };
    });
    return { bars: bars, X: X, base: base };
  }
  function pairLayout(r, W, H, pad) {
    var m = Math.max.apply(null, r.list.map(function (p) { return Math.abs(p.diff); }).concat([Math.abs(r.effect || 0), 1e-9])) * 1.12;
    var mid = pad.t + (H - pad.t - pad.b) / 2, Y = function (v) { return r1(mid - v / m * (H - pad.t - pad.b) / 2); };
    var bw = (W - pad.l - pad.r) / Math.max(1, r.list.length);
    var bars = r.list.map(function (p, i) {
      var y = Y(p.diff), w = Math.min(34, bw * 0.62);
      return { x: r1(pad.l + i * bw + (bw - w) / 2), w: r1(w), y: Math.min(y, mid), h: Math.max(1.5, r1(Math.abs(y - mid))), up: p.diff >= 0 };
    });
    return { bars: bars, Y: Y, mid: mid, max: m };
  }

  /* ====================================================== svg bits ====================================================== */
  function s(tag, attrs, kids) {
    var el = doc.createElementNS(NS, tag);
    Object.keys(attrs || {}).forEach(function (k) { if (attrs[k] !== null && attrs[k] !== undefined) { el.setAttribute(k, String(attrs[k])); } });
    (kids || []).forEach(function (c) { if (c) { el.appendChild(c); } });
    return el;
  }
  function txt(x, y, cls, str, anchor) { var el = s('text', { x: x, y: y, class: cls, 'text-anchor': anchor || 'middle' }); el.textContent = str; return el; }
  function icon(d, cls) { return s('svg', { viewBox: '0 0 24 24', class: cls, 'aria-hidden': 'true', focusable: 'false' }, [s('path', { d: d, fill: 'none', stroke: 'currentColor', 'stroke-width': 1.8, 'stroke-linecap': 'round', 'stroke-linejoin': 'round' })]); }
  /* an envelope: sealed (with a dot of wax) or open with its card */
  function envelope(side) {
    var kids;
    if (side === null) {
      kids = [s('rect', { x: 2, y: 8, width: 44, height: 30, rx: 4, class: 'hc-ex-env' }), s('path', { d: 'M3 10l21 16 21-16', class: 'hc-ex-flap' }), s('circle', { cx: 24, cy: 26, r: 5, class: 'hc-ex-wax' })];
    } else {
      kids = [s('path', { d: 'M2 20L24 4l22 16v18a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4z', class: 'hc-ex-env' }), s('rect', { x: 9, y: 9, width: 30, height: 26, rx: 3, class: 'hc-ex-card is-' + side }),
        side === 'A' ? s('path', { d: 'M24 13l8 8-8 8-8-8z', class: 'hc-ex-mark' }) : s('circle', { cx: 24, cy: 21, r: 6.5, class: 'hc-ex-ring' }),
        s('path', { d: 'M2 22l22 14 22-14v16a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4z', class: 'hc-ex-pocket' })];
    }
    return s('svg', { viewBox: '0 0 48 46', class: 'hc-ex-envsvg', 'aria-hidden': 'true', focusable: 'false' }, kids);
  }

  /* ====================================================== setting up ====================================================== */
  function chips(label, list, current, pick) {
    var box = h('div', { class: 'hc-ex-chips', role: 'group', 'aria-label': label });
    list.forEach(function (x) {
      box.appendChild(h('button', { type: 'button', class: 'hc-ex-chip', 'aria-pressed': x[0] === current ? 'true' : 'false', 'data-v': x[0], text: x[1],
        onclick: function () { Array.prototype.forEach.call(box.children, function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-v') === String(x[0]) ? 'true' : 'false'); }); pick(x[0]); } }));
    });
    return box;
  }
  function setupView(S, d) {
    var f = S.form, su = d.setup;
    var custom = h('input', { type: 'text', class: 'hc-ex-input', maxlength: '60', value: f.label, 'aria-label': t('ex.custom'), placeholder: t('ex.custom') });
    custom.addEventListener('input', function () { f.label = custom.value; });
    custom.hidden = f.lever !== 'custom';
    var lengths = h('div', { class: 'hc-ex-lengths', role: 'group', 'aria-label': t('ex.q.days') });
    function fillLengths() {
      HC.clear(lengths);
      su.lengths.forEach(function (n) {
        var v = su.detectable[f.outcome][n];
        lengths.appendChild(h('button', { type: 'button', class: 'hc-ex-length', 'aria-pressed': n === f.days ? 'true' : 'false', onclick: function () {
          f.days = n; fillLengths(); var b = lengths.querySelector('[aria-pressed="true"]'); if (b) { b.focus(); }
        } }, [h('strong', { text: t('ex.len', { n: n }) }), h('span', { text: t('ex.pairs', { n: n / 2 }) }),
          h('span', { class: 'hc-ex-detect', text: v === null ? t('ex.detect.none') : t('ex.detect', { v: '±' + fmt(f.outcome, v, false) }) })]));
      });
    }
    fillLengths();
    var msg = h('p', { class: 'hc-ex-msg', role: 'status' });
    var go = h('button', { type: 'button', class: 'hc-ex-go', text: t('ex.start'), onclick: function () {
      if (f.lever === 'custom' && !f.label.trim()) { msg.textContent = t('ex.need.label'); custom.focus(); return; }
      send(S, go, 'POST', '/api/experiment', { lever: f.lever, label: f.label, outcome: f.outcome, days: f.days });
    } });
    return h('section', { class: 'hc-card hc-ex-hero' }, [
      h('div', { class: 'hc-ex-intro' }, [
        h('div', {}, [h('h2', { text: t('ex.title') }), h('h3', { class: 'hc-ex-big', text: t('ex.head') }), h('p', { class: 'hc-ex-sub', text: t('ex.lead') })]),
        h('div', { class: 'hc-ex-art', 'aria-hidden': 'true' }, [envelope('A'), envelope('B'), envelope(null), envelope(null)])
      ]),
      h('h4', { text: t('ex.q.lever') }),
      chips(t('ex.q.lever'), su.levers.map(function (l) { return [l, t('ex.l.' + l)]; }), f.lever, function (v) { f.lever = v; custom.hidden = v !== 'custom'; if (v === 'custom') { custom.focus(); } }),
      custom,
      h('h4', { text: t('ex.q.outcome') }),
      chips(t('ex.q.outcome'), su.outcomes.map(function (o) { return [o, t('ex.o.' + o)]; }), f.outcome, function (v) { f.outcome = v; fillLengths(); }),
      h('h4', { text: t('ex.q.days') }), lengths,
      h('p', { class: 'hc-ex-note', text: t('ex.detect.note') }),
      h('p', { class: 'hc-ex-note', text: t('ex.safety') }),
      go, msg
    ]);
  }

  /* ====================================================== running ====================================================== */
  function runView(S, c, today) {
    var mine = c.envelopes.filter(function (e) { return e.today; })[0] || null;
    var head, sub;
    if (mine) {
      head = mine.side === 'A' ? t('ex.today.a', { what: lever(c) }) : t('ex.today.b');
      sub = t(mine.side === 'A' ? 'ex.today.a.sub' : 'ex.today.b.sub');
    } else {
      head = t('ex.phase.' + c.phase);
      sub = '';
    }
    var top = h('div', { class: 'hc-ex-intro' }, [
      h('div', {}, [h('h2', { text: t('ex.title') }),
        c.phase === 'running' ? h('p', { class: 'hc-ex-day', text: t('ex.phase.running', { n: c.dayNo, m: c.days }) }) : null,
        h('h3', { class: 'hc-ex-big', 'aria-live': 'polite', text: head }),
        sub ? h('p', { class: 'hc-ex-sub', text: sub }) : null,
        h('p', { class: 'hc-ex-sub', text: t('ex.testing', { what: lever(c), outcome: t('ex.o.' + c.outcome) }) })]),
      h('div', { class: 'hc-ex-today' + (c.phase === 'ready' ? ' is-ready' : ''), 'aria-hidden': 'true' }, [envelope(mine ? mine.side : null)])
    ]);
    var kids = [top];
    if (mine) {
      var follow = function (ok) { return h('button', { type: 'button', class: 'hc-ex-chip', 'aria-pressed': mine.off !== ok ? 'true' : 'false', 'data-k': ok ? 'did' : 'didnot', text: t(ok ? 'ex.done' : 'ex.notdone'),
        onclick: function (ev) { send(S, ev.currentTarget, 'POST', '/api/experiment/day', { day: mine.day, followed: ok ? 1 : 0 }); } }); };
      kids.push(h('div', { class: 'hc-ex-follow' }, [h('span', { text: t('ex.follow') }), follow(true), follow(false)]));
    }
    var grid = h('ol', { class: 'hc-ex-grid' });
    c.envelopes.forEach(function (e, i) {
      var what = e.side === null ? t('ex.tile.sealed') : t(e.side === 'A' ? 'ex.tile.a' : 'ex.tile.b') + (e.off ? ', ' + t('ex.tile.off') : '');
      var inner = [envelope(e.side), h('span', { class: 'hc-ex-tday', text: HC.shortDay(e.day) }), h('span', { class: 'hc-ex-tside', text: e.side === null ? '' : t(e.off ? 'ex.tile.off' : e.side === 'A' ? 'ex.tile.a' : 'ex.tile.b') })];
      var cls = 'hc-ex-tile' + (e.today ? ' is-today' : '') + (e.off ? ' is-off' : '') + (e.side === null ? ' is-sealed' : '');
      var el = e.side === null
        ? h('div', { class: cls, role: 'img', 'aria-label': t('ex.tile.label', { d: HC.day(e.day), what: what }) }, inner)
        : h('button', { type: 'button', class: cls, 'data-k': e.day, 'aria-pressed': e.off ? 'true' : 'false', 'aria-label': t('ex.tile.label', { d: HC.day(e.day), what: what }),
          onclick: function (ev) { send(S, ev.currentTarget, 'POST', '/api/experiment/day', { day: e.day, followed: e.off ? 1 : 0 }); } }, inner);
      el.style.animationDelay = (i * 25) + 'ms';
      grid.appendChild(h('li', { class: i % 2 ? 'is-second' : 'is-first' }, [el]));
    });
    kids.push(grid);
    if (today >= c.start) { kids.push(h('p', { class: 'hc-ex-note', text: t('ex.tile.hint') })); }
    if (c.phase === 'ready') {
      if (c.completePairs < c.minPairs) { kids.push(h('p', { class: 'hc-ex-sub', text: t('ex.waiting.data', { k: c.completePairs, m: c.pairs, n: c.minPairs }) })); }
      if (c.canOpen) {
        kids.push(h('button', { type: 'button', class: 'hc-ex-go', text: t('ex.open'), onclick: function (ev) { send(S, ev.currentTarget, 'POST', '/api/experiment/open'); } }));
        kids.push(h('p', { class: 'hc-ex-note', text: t('ex.open.note') }));
      }
    } else {
      kids.push(h('p', { class: 'hc-ex-note', text: t('ex.sealed.until', { d: HC.day(c.unseals) }) }));
    }
    var stop = h('div', { class: 'hc-ex-stop' });
    function ask() {
      var b = h('button', { type: 'button', class: 'hc-ex-link', text: t('ex.cancel'), onclick: function () {
        HC.clear(stop);
        var no = h('button', { type: 'button', class: 'hc-ex-chip', text: t('ex.cancel.no'), onclick: function () { HC.clear(stop); ask().focus(); } });
        [h('span', { role: 'alert', text: t('ex.cancel.ask') }),
          h('button', { type: 'button', class: 'hc-ex-chip', text: t('ex.cancel.yes'), onclick: function (ev) { send(S, ev.currentTarget, 'DELETE', '/api/experiment'); } }), no
        ].forEach(function (x) { stop.appendChild(x); });
        no.focus();
      } });
      stop.appendChild(b);
      return b;
    }
    ask();
    kids.push(stop);
    return h('section', { class: 'hc-card hc-ex-hero' }, kids);
  }

  /* ====================================================== the result ====================================================== */
  function coinChart(S, r, box) {
    var W = Math.max(280, box.clientWidth || 700), H = W < 520 ? 230 : 290, pad = { l: 8, r: 8, t: 34, b: 30 };
    var L = coinLayout(r, W, H, pad);
    var svg = s('svg', { viewBox: '0 0 ' + W + ' ' + H, width: W, height: H, class: 'hc-ex-coins', role: 'img', 'aria-label': t('ex.coins.label', { n: HC.num(r.ways, 0), delta: fmt(r.outcome, r.effect, true), x: HC.num(r.extreme, 0) }) });
    L.bars.forEach(function (b, i) {
      if (!b.h) { return; }
      var el = s('rect', { x: b.x, y: b.y, width: b.w, height: b.h, rx: Math.min(3, b.w / 3), class: 'hc-ex-bar' + (b.far ? ' is-far' : '') });
      el.style.animationDelay = Math.round(Math.abs(i - (r.hist.length - 1) / 2) * 28) + 'ms';
      svg.appendChild(el);
    });
    svg.appendChild(s('line', { x1: pad.l, x2: W - pad.r, y1: L.base + 0.5, y2: L.base + 0.5, class: 'hc-ex-axis' }));
    var x = L.X(r.effect), anchor = x < W * 0.22 ? 'start' : x > W * 0.78 ? 'end' : 'middle';
    svg.appendChild(s('line', { x1: x, x2: x, y1: 22, y2: L.base, class: 'hc-ex-mine' }));
    svg.appendChild(s('circle', { cx: x, cy: 22, r: 5, class: 'hc-ex-minedot' }));
    svg.appendChild(txt(x, 13, 'hc-ex-tt is-strong', t('ex.yours') + ' ' + fmt(r.outcome, r.effect, true), anchor));
    [[-r.max, 'start'], [0, 'middle'], [r.max, 'end']].forEach(function (k) { svg.appendChild(txt(L.X(k[0]) + (k[1] === 'start' ? -4 : k[1] === 'end' ? 4 : 0), H - 9, 'hc-ex-tt', fmt(r.outcome, k[0], true), k[1])); });
    HC.clear(box).appendChild(svg);
  }
  function pairChart(S, r, box) {
    var W = Math.max(280, box.clientWidth || 700), H = 220, pad = { l: W < 520 ? 52 : 66, r: 8, t: 12, b: 24 };
    var L = pairLayout(r, W, H, pad);
    var svg = s('svg', { viewBox: '0 0 ' + W + ' ' + H, width: W, height: H, class: 'hc-ex-pairs', role: 'img', 'aria-label': t('ex.pairchart.label', { k: r.k, delta: fmt(r.outcome, r.effect, true) }) });
    L.bars.forEach(function (b, i) {
      var el = s('rect', { x: b.x, y: b.y, width: b.w, height: b.h, rx: 3, class: 'hc-ex-pbar ' + (b.up === (r.better > 0) ? 'is-good' : 'is-bad') });
      var ti = s('title', {}); ti.textContent = HC.day(r.list[i].a) + ' / ' + HC.day(r.list[i].b) + ' · ' + fmt(r.outcome, r.list[i].diff, true); el.appendChild(ti);
      svg.appendChild(el);
      svg.appendChild(txt(b.x + b.w / 2, H - 7, 'hc-ex-tt', String(i + 1)));
    });
    svg.appendChild(s('line', { x1: pad.l, x2: W - pad.r, y1: L.mid, y2: L.mid, class: 'hc-ex-axis' }));
    svg.appendChild(s('line', { x1: pad.l, x2: W - pad.r, y1: L.Y(r.effect), y2: L.Y(r.effect), class: 'hc-ex-mean' }));
    [-L.max / 1.12, 0, L.max / 1.12].forEach(function (v) { svg.appendChild(txt(pad.l - 8, L.Y(v) + 4, 'hc-ex-tt', fmt(r.outcome, v, true), 'end')); });
    HC.clear(box).appendChild(svg);
  }
  function resultView(S, r) {
    var out = [], o = r.outcome;
    var stat = function (label, value, cls) { return h('div', { class: 'hc-ex-stat ' + (cls || '') }, [h('strong', { text: value }), h('span', { text: label })]); };
    var lines = sentences(r);
    out.push(h('section', { class: 'hc-card hc-ex-hero is-' + r.verdict }, [
      h('h2', { text: t('ex.title') }),
      h('p', { class: 'hc-ex-day', text: t('ex.testing', { what: lever(r), outcome: t('ex.o.' + o) }) + ' · ' + t('ex.past.item', { from: HC.day(r.start), to: HC.day(r.end) }) }),
      h('h3', { class: 'hc-ex-big', 'aria-live': 'polite', text: verdict(r) })
    ].concat(lines.map(function (x) { return h('p', { class: 'hc-ex-sub', text: x }); }), [
      r.verdict === 'short' ? null : h('div', { class: 'hc-ex-stats' }, [stat(t('ex.with'), fmt(o, r.a, false), 'is-a'), stat(t('ex.without'), fmt(o, r.b, false), 'is-b'), stat(t('ex.effect'), fmt(o, r.effect, true), 'is-d')])
    ])));
    S.draw = [];
    if (r.verdict !== 'short') {
      var coins = h('div', { class: 'hc-ex-chartbox' }), pairs = h('div', { class: 'hc-ex-chartbox' });
      out.push(h('section', { class: 'hc-card hc-ex-night' }, [h('h2', { text: t('ex.coins') }), h('p', { class: 'hc-ex-note', text: t('ex.coins.sub') }), coins]));
      out.push(h('section', { class: 'hc-card' }, [h('h2', { text: t('ex.pairchart') }), h('p', { class: 'hc-muted hc-small', text: t('ex.pairchart.sub') }), pairs]));
      S.draw.push(function () { coinChart(S, r, coins); }, function () { pairChart(S, r, pairs); });
    }
    var notes = [];
    if (r.followed) { notes.push(r.followed.effect === null ? t('ex.followed.none', { n: r.offDays }) : t('ex.followed', { k: r.followed.k, delta: fmt(o, r.followed.effect, true) })); }
    if (r.planned > r.k) { notes.push(t('ex.dropped', { n: r.planned - r.k, m: r.planned })); }
    var table = r.list.length ? h('details', { class: 'hc-ex-more' }, [h('summary', { text: t('ex.table') }), h('div', { class: 'hc-ex-scroll', tabindex: '0', role: 'region', 'aria-label': t('ex.table') }, [h('table', { class: 'hc-table hc-small' }, [
      h('thead', {}, [h('tr', {}, ['ex.t.pair', 'ex.t.a', 'ex.t.b', 'ex.t.diff'].map(function (k) { return h('th', { scope: 'col', text: t(k) }); }))]),
      h('tbody', {}, r.list.map(function (p, i) {
        return h('tr', {}, [h('td', { text: String(i + 1) }), h('td', { class: 'hc-num', text: HC.shortDay(p.a) + ' · ' + fmt(o, p.va, false) }),
          h('td', { class: 'hc-num', text: HC.shortDay(p.b) + ' · ' + fmt(o, p.vb, false) }), h('td', { class: 'hc-num', text: fmt(o, p.diff, true) })]);
      }))
    ])])]) : null;
    if (notes.length || table) { out.push(h('section', { class: 'hc-card' }, notes.map(function (x) { return h('p', { class: 'hc-small', text: x }); }).concat([table]))); }
    if (r.others.length) {
      out.push(h('section', { class: 'hc-card' }, [h('h2', { text: t('ex.others') }), h('ul', { class: 'hc-ex-others' }, r.others.map(function (x) {
        return h('li', {}, [h('span', { text: t('ex.o.' + x.outcome) }), h('span', { class: 'hc-muted hc-small', text: fmt(x.outcome, x.a, false) + ' / ' + fmt(x.outcome, x.b, false) }), h('strong', { text: fmt(x.outcome, x.effect, true) })]);
      }))]));
    }
    return out;
  }

  /* ====================================================== the view ====================================================== */
  function render(S) {
    var d = S.data, box = h('div', { class: 'hc-ex' });
    HC.clear(S.main).appendChild(box);
    S.draw = [];
    if (d.current) {
      box.appendChild(runView(S, d.current, d.today));
    } else if (S.show !== null && d.results[S.show]) {
      resultView(S, d.results[S.show]).forEach(function (x) { box.appendChild(x); });
      box.appendChild(setupView(S, d));
    } else {
      box.appendChild(setupView(S, d));
    }
    if (d.results.length > (d.current || S.show === null ? 0 : 1)) {
      box.appendChild(h('section', { class: 'hc-card' }, [h('h2', { text: t('ex.past') }), h('ul', { class: 'hc-ex-past' }, d.results.map(function (r, i) {
        return h('li', {}, [h('button', { type: 'button', class: 'hc-ex-pastbtn', 'aria-pressed': !d.current && S.show === i ? 'true' : 'false', disabled: !!d.current, onclick: function () { S.show = i; render(S); root.scrollTo(0, 0); } }, [
          h('strong', { text: lever(r) }), h('span', { text: t('ex.past.item', { from: HC.day(r.start), to: HC.day(r.end) }) }), h('span', { text: verdict(r) })])]);
      }))]));
    }
    box.appendChild(h('section', { class: 'hc-card' }, [h('h2', { text: t('ex.how') }), h('p', { class: 'hc-muted', text: t('ex.how.text') })]));
    S.draw.forEach(function (f) { f(); });
  }
  function send(S, btn, method, path, body) {
    btn.disabled = true;
    HC.api(method, path, body).then(function (d) {
      if (!S.alive) { return; }
      var y = root.scrollY, key = btn.getAttribute('data-k');
      S.data = d;
      S.show = path === '/api/experiment/open' ? 0 : null;
      render(S);
      if (path === '/api/experiment/day') {
        root.scrollTo(0, y);
        var again = key ? S.main.querySelector('[data-k="' + key + '"]') : null;
        if (again) { again.focus({ preventScroll: true }); }
      } else { root.scrollTo(0, 0); }
    }, function () {
      btn.disabled = false;
      if (S.ui && S.ui.toast) { S.ui.toast(t('ex.error'), true); }
    });
  }
  function fail(S, e) {
    HC.clear(S.main).appendChild(h('section', { class: 'hc-card' }, [h('h2', { text: t('ex.title') }), h('p', { text: S.ui && S.ui.errText ? S.ui.errText(e) : t('err_generic') }),
      h('button', { type: 'button', class: 'hc-btn', text: t('ex.retry'), onclick: function () { E.view(S.main, S.ui); } })]));
  }

  E.destroy = function () {
    var S = E.S;
    if (!S) { return; }
    S.alive = false;
    if (S.onResize) { root.removeEventListener('resize', S.onResize); }
    E.S = null;
  };
  E.view = function (main, ui) {
    E.destroy();
    var S = E.S = { alive: true, main: main, ui: ui, data: null, show: null, draw: [], form: { lever: 'alcohol', label: '', outcome: 'sleep_total', days: 14 } };
    HC.clear(main).appendChild(h('div', { class: 'hc-card hc-tp-loading', 'aria-busy': 'true', text: t('ex.loading') }));
    var last = 0;
    S.onResize = function () { var w = S.main.clientWidth; if (w !== last) { last = w; S.draw.forEach(function (f) { f(); }); } };
    root.addEventListener('resize', S.onResize);
    HC.api('GET', '/api/experiment').then(function (d) {
      if (!S.alive) { return; }
      S.data = d;
      S.show = !d.current && d.results.length ? 0 : null;
      last = S.main.clientWidth;
      render(S);
    }, function (e) { if (S.alive) { fail(S, e); } });
  };

  /* what the card on Today says about a running trial */
  function entryLine(c) {
    if (!c) { return t('ex.entry'); }
    var mine = c.envelopes.filter(function (e) { return e.today; })[0];
    if (mine) { return mine.side === 'A' ? t('ex.entry.today', { what: lever(c) }) : t('ex.entry.usual'); }
    return c.phase === 'waiting' ? t('ex.entry.wait') : c.phase === 'ready' ? t('ex.entry.ready') : t('ex.entry.sealed', { d: HC.day(c.unseals) });
  }
  /* link card for Today and More; a running trial shows today's envelope on it */
  E.entryCard = function () {
    var line = h('div', { class: 'hc-muted hc-small', text: t('ex.entry') });
    var card = h('a', { class: 'hc-card hc-tp-mini hc-ex-entry', href: '#experiment' }, [
      h('span', { class: 'hc-tp-mini-ico', 'aria-hidden': 'true' }, [icon(ICON, 'hc-tp-mini-glyph')]),
      h('div', { class: 'hc-tp-mini-main' }, [h('div', { class: 'hc-tp-mini-title', text: t('ex.title') }), line]),
      h('span', { class: 'hc-tp-mini-go', 'aria-hidden': 'true', text: '›' })
    ]);
    HC.api('GET', '/api/experiment').then(function (d) { line.textContent = entryLine(d.current); }, function () {});
    return card;
  };

  E._pure = { fmt: fmt, percent: percent, verdict: verdict, sentences: sentences, coinLayout: coinLayout, pairLayout: pairLayout, entryLine: entryLine };
  if (typeof module === 'object' && module.exports) { module.exports = E; }
})(typeof self !== 'undefined' ? self : this);
