/* Health Check – "Constellations" (Sternbilder / Costellazioni / Constelaciones): the kinds of days a person lives. Every complete day
 * is a star, days that look alike gather into a constellation. Everything is computed by the server (Domain/Constellations.php) when
 * the view opens; this file words and draws it. Canvas for the sky, real buttons for everything that can be chosen, text only
 * through textContent. Pure helpers are exported for node tests. */
(function (root) {
  'use strict';
  var HC = root.HC = root.HC || {}, h = HC.h;
  var t = function (k, p) { return HC.i18n.t(k, p); };
  var doc = root.document;
  var NS = 'http://www.w3.org/2000/svg';
  var R = HC.stars = { S: null };
  var COLORS = ['#ffd27a', '#6fd3ff', '#c3a6ff', '#6ff0b5', '#ff8fb1'];

  /* ====================================================== pure helpers ====================================================== */
  function value(m, v) {
    if (v === null || v === undefined) { return '–'; }
    if (m === 'sleep_total') { var min = Math.round(v); return Math.floor(min / 60) + ' h ' + (min % 60 < 10 ? '0' : '') + (min % 60); }
    return HC.num(Math.round(v), 0) + (m === 'resting_hr' ? ' bpm' : m === 'hrv' ? ' ms' : '');
  }
  /* names built from what sets a group apart; twins get a number */
  function names(groups) {
    var base = groups.map(function (g) {
      if (!g.traits.length) { return t('sk.ordinary'); }
      var s = g.traits.map(function (x) { return t('sk.tr.' + x[0] + (x[1] > 0 ? '.up' : '.down')); }).join(' · ');
      return s.charAt(0).toUpperCase() + s.slice(1);
    });
    var seen = {};
    return base.map(function (n) {
      if (base.filter(function (x) { return x === n; }).length < 2) { return n; }
      seen[n] = (seen[n] || 0) + 1;
      return n + ' ' + ['I', 'II', 'III', 'IV', 'V'][seen[n] - 1];
    });
  }
  function pct(v) { return Math.round(v * 100); }
  function weekdayName(n) {
    // 2024-01-01 was a Monday
    return new Intl.DateTimeFormat(HC.i18n.locale ? HC.i18n.locale() : HC.i18n.lang, { weekday: 'long', timeZone: 'UTC' }).format(new Date(Date.UTC(2024, 0, n)));
  }
  function finding(d) {
    if (d.status === 'nodata') { return { line: t('sk.f.nodata'), proof: t('sk.p.nodata') }; }
    if (d.status === 'thin') { return { line: t('sk.f.thin'), proof: t('sk.p.thin') }; }
    if (d.status === 'history') { return { line: t('sk.f.history'), proof: t('sk.p.history', { have: d.have, need: d.need }) }; }
    if (d.status === 'alike') { return { line: t('sk.f.alike'), proof: t('sk.p.alike', { n: d.have }) }; }
    var last = d.stars[d.stars.length - 1], nm = names(d.groups);
    return { line: t('sk.f.ok', { k: d.groups.length }), proof: t('sk.p.last', { date: HC.day(last[0]), name: nm[last[1]] }) };
  }
  function shiftText(d) {
    var s = d.shift;
    if (!s) { return ''; }
    return t(s.d > 0 ? 'sk.shift.more' : 'sk.shift.less', { name: names(d.groups)[s.group], a: s.now, an: s.nowOf, b: s.before, bn: s.beforeOf });
  }
  /* what followed the day after, the most frequent kind first */
  function after(d, g) {
    var x = d.groups[g];
    if (x.next.n < 5) { return null; }
    var best = 0;
    x.next.to.forEach(function (c, i) { if (c > x.next.to[best]) { best = i; } });
    return { group: best, c: x.next.to[best], n: x.next.n, usual: d.groups[best].share };
  }
  /* the few stars that draw a constellation: those closest to the middle of their group, joined by the shortest tree */
  function figure(pts, max) {
    if (pts.length < 2) { return []; }
    var cx = 0, cy = 0;
    pts.forEach(function (p) { cx += p[0] / pts.length; cy += p[1] / pts.length; });
    var dist = function (a, b) { return Math.hypot(a[0] - b[0], a[1] - b[1]); };
    var near = pts.slice().sort(function (a, b) { return dist(a, [cx, cy]) - dist(b, [cx, cy]); });
    // spread them out so the figure has a shape
    var pick = [near[0]], limit = Math.floor(near.length * 0.75);
    while (pick.length < Math.min(max, near.length)) {
      var best = null, far = -1;
      for (var i = 0; i < Math.max(limit, max); i++) {
        if (!near[i] || pick.indexOf(near[i]) >= 0) { continue; }
        var m = Math.min.apply(null, pick.map(function (q) { return dist(q, near[i]); }));
        if (m > far) { far = m; best = near[i]; }
      }
      if (!best) { break; }
      pick.push(best);
    }
    var inTree = [pick[0]], rest = pick.slice(1), edges = [];
    while (rest.length) {
      var e = null;
      inTree.forEach(function (a) { rest.forEach(function (b) { if (!e || dist(a, b) < e[2]) { e = [a, b, dist(a, b)]; } }); });
      edges.push([e[0], e[1]]);
      inTree.push(e[1]);
      rest.splice(rest.indexOf(e[1]), 1);
    }
    return edges;
  }
  /* the stretch of sky that holds the stars */
  function extent(stars) {
    var b = [1, -1, 1, -1];
    stars.forEach(function (s) { b = [Math.min(b[0], s[2]), Math.max(b[1], s[2]), Math.min(b[2], s[3]), Math.max(b[3], s[3])]; });
    return stars.length ? b : [-1, 1, -1, 1];
  }
  /* star coordinates to canvas pixels, filling the sky; the two directions differ by at most half */
  function place(x, y, W, H, pad, box) {
    var bw = Math.max(0.05, box[1] - box[0]), bh = Math.max(0.05, box[3] - box[2]), sx = (W - 2 * pad) / bw, sy = (H - 2 * pad) / bh, s = Math.min(sx, sy);
    sx = Math.min(sx, s * 1.5); sy = Math.min(sy, s * 1.5);
    return [W / 2 + (x - (box[0] + box[1]) / 2) * sx, H / 2 - (y - (box[2] + box[3]) / 2) * sy];
  }
  function nearest(points, x, y, max) {
    var best = -1, d = max;
    points.forEach(function (p, i) { var m = Math.hypot(p[0] - x, p[1] - y); if (m < d) { d = m; best = i; } });
    return best;
  }
  /* labels must not lie on each other: push the lower one down */
  function unstack(boxes, H) {
    var out = boxes.map(function (b) { return { x: b.x, y: b.y, w: b.w, h: b.h }; });
    var order = out.map(function (_, i) { return i; }).sort(function (a, b) { return out[a].y - out[b].y; });
    order.forEach(function (i, n) {
      var a = out[i];
      for (var again = true; again;) {
        again = false;
        for (var k = 0; k < n; k++) {
          var b = out[order[k]];
          if (Math.abs(a.x - b.x) < (a.w + b.w) / 2 && Math.abs(a.y - b.y) < (a.h + b.h) / 2 + 2) { a.y = b.y + (a.h + b.h) / 2 + 3; again = true; }
        }
      }
      a.y = Math.min(a.y, H - a.h / 2 - 4);
    });
    return out;
  }

  /* ====================================================== the sky ====================================================== */
  function calm() { return root.matchMedia && root.matchMedia('(prefers-reduced-motion: reduce)').matches; }
  function layout(S) {
    var c = S.canvas, W = c.clientWidth || 600, H = c.clientHeight || 520, dpr = Math.min(2, root.devicePixelRatio || 1);
    c.width = Math.round(W * dpr); c.height = Math.round(H * dpr);
    S.ctx = c.getContext('2d'); S.ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    S.W = W; S.H = H;
    var pad = W < 500 ? 30 : 52, d = S.data, n = d.stars.length, ext = extent(d.stars);
    S.pos = d.stars.map(function (s) { return place(s[2], s[3], W, H, pad, ext); });
    // where a star starts: on a spiral in the order of the days, so the sky visibly sorts itself
    S.from = d.stars.map(function (_, i) { var f = i / Math.max(1, n - 1), a = f * Math.PI * 9, r = 20 + f * (Math.min(W, H) / 2 - 30); return [W / 2 + r * Math.cos(a), H / 2 + r * Math.sin(a)]; });
    S.figures = d.groups.map(function (g) { return figure(S.pos.filter(function (_, i) { return d.stars[i][1] === g.id; }), W < 500 ? 7 : 9); });
    labels(S);
  }
  function labels(S) {
    var d = S.data;
    var boxes = d.groups.map(function (g) {
      var mine = S.pos.filter(function (_, i) { return d.stars[i][1] === g.id; });
      var x = 0, ys = mine.map(function (p) { return p[1]; }).sort(function (a, b) { return a - b; });
      mine.forEach(function (p) { x += p[0] / mine.length; });
      var el = S.labels[g.id], w = el.offsetWidth || 120, hh = el.offsetHeight || 34;
      // above the bulk of its stars, so the figure stays visible
      return { x: Math.max(w / 2 + 6, Math.min(S.W - w / 2 - 6, x)), y: Math.max(hh / 2 + 4, ys[Math.floor(ys.length * 0.04)] - hh / 2 - 8), w: w, h: hh };
    });
    unstack(boxes, S.H).forEach(function (b, i) { S.labels[i].style.left = Math.round(b.x - b.w / 2) + 'px'; S.labels[i].style.top = Math.round(b.y - b.h / 2) + 'px'; });
  }
  function draw(S, p) {
    var c = S.ctx, d = S.data;
    if (!c) { return; }
    c.clearRect(0, 0, S.W, S.H);
    var ease = 1 - Math.pow(1 - p, 3), n = d.stars.length;
    var base = S.W < 500 ? 1.7 : n > 500 ? 2 : 2.6;
    d.stars.forEach(function (s, i) {
      if (i > S.upto) { return; }
      var a = S.from[i], b = S.pos[i], x = a[0] + (b[0] - a[0]) * ease, y = a[1] + (b[1] - a[1]) * ease;
      var on = S.sel === null || S.sel === s[1], age = n < 2 ? 1 : i / (n - 1);
      c.fillStyle = COLORS[s[1]];
      // newer days shine brighter
      c.globalAlpha = on ? 0.1 : 0.02;
      c.beginPath(); c.arc(x, y, base * 3, 0, 6.2832); c.fill();
      c.globalAlpha = on ? 0.45 + 0.55 * age : 0.12;
      c.beginPath(); c.arc(x, y, base * (0.75 + 0.45 * age), 0, 6.2832); c.fill();
    });
    if (p >= 1) {
      d.groups.forEach(function (g) {
        var on = S.sel === null || S.sel === g.id;
        c.strokeStyle = COLORS[g.id]; c.globalAlpha = on ? (S.sel === null ? 0.75 : 1) : 0.1; c.lineWidth = 1.1;
        c.beginPath();
        S.figures[g.id].forEach(function (e) { c.moveTo(e[0][0], e[0][1]); c.lineTo(e[1][0], e[1][1]); });
        c.stroke();
        c.fillStyle = '#fff'; c.globalAlpha = on ? 0.95 : 0.1;
        S.figures[g.id].forEach(function (e, i) {
          (i ? [e[1]] : e).forEach(function (q) { c.beginPath(); c.arc(q[0], q[1], S.W < 500 ? 1.7 : 2.3, 0, 6.2832); c.fill(); });
        });
      });
    }
    var mark = function (i, r, color) {
      if (i < 0 || i > S.upto || p < 1) { return; }
      c.globalAlpha = 1; c.strokeStyle = color; c.lineWidth = 1.6;
      c.beginPath(); c.arc(S.pos[i][0], S.pos[i][1], r, 0, 6.2832); c.stroke();
    };
    mark(n - 1, 9, '#fff');
    mark(n - 1, 14, 'rgba(255,255,255,.35)');
    mark(S.star, 7, '#fff');
    c.globalAlpha = 1;
  }
  function animate(S, ms, step) {
    if (S.raf) { root.cancelAnimationFrame(S.raf); S.raf = 0; }
    if (calm()) { step(1); return; }
    var start = null;
    var tick = function (now) {
      if (!S.alive) { return; }
      if (start === null) { start = now; }
      var p = Math.min(1, (now - start) / ms);
      step(p);
      S.raf = p < 1 ? root.requestAnimationFrame(tick) : 0;
    };
    S.raf = root.requestAnimationFrame(tick);
  }
  function compass(d) {
    var svg = doc.createElementNS(NS, 'svg'), add = function (tag, attrs, text) {
      var el = doc.createElementNS(NS, tag);
      Object.keys(attrs).forEach(function (k) { el.setAttribute(k, attrs[k]); });
      if (text) { el.textContent = text; }
      svg.appendChild(el);
    };
    svg.setAttribute('viewBox', '-110 -66 220 132'); svg.setAttribute('class', 'hc-sk-compass'); svg.setAttribute('role', 'img');
    svg.setAttribute('aria-label', t('sk.compass'));
    var placed = [];
    d.axes.forEach(function (a) {
      var len = Math.hypot(a.x, a.y);
      if (len < 0.25) { return; }
      var x = a.x * 40, y = -a.y * 40;
      add('line', { x1: 0, y1: 0, x2: x.toFixed(1), y2: y.toFixed(1) });
      add('circle', { cx: x.toFixed(1), cy: y.toFixed(1), r: 2.4 });
      var side = a.x / len > 0.3 ? 'start' : a.x / len < -0.3 ? 'end' : 'middle', tx = x + a.x / len * 8, ty = y - a.y / len * 9 + 4;
      placed.forEach(function (q) { if (Math.abs(q[1] - ty) < 13 && Math.abs(q[0] - tx) < 70) { ty = q[1] + (ty >= q[1] ? 13 : -13); } });
      placed.push([tx, ty]);
      add('text', { x: tx.toFixed(1), y: ty.toFixed(1), 'text-anchor': side }, t('sk.more.' + a.m));
    });
    return svg;
  }

  /* ====================================================== below the sky ====================================================== */
  function starText(S, i) {
    var d = S.data, s = d.stars[i];
    return HC.day(s[0]) + ' · ' + S.names[s[1]] + ' · ' + d.metrics.map(function (m, j) { return t('sk.m.' + m) + ' ' + value(m, s[4][j]); }).join(' · ');
  }
  function pickStar(S, i) {
    S.star = i;
    S.info.textContent = i < 0 ? t('sk.tap') : starText(S, i);
    draw(S, 1);
  }
  function select(S, g) {
    S.sel = g;
    S.labels.forEach(function (el, i) { el.setAttribute('aria-pressed', g === i ? 'true' : 'false'); el.classList.toggle('is-off', g !== null && g !== i); });
    Array.prototype.forEach.call(S.list.querySelectorAll('button'), function (b, i) { b.setAttribute('aria-pressed', g === i ? 'true' : 'false'); });
    draw(S, 1);
    detail(S);
  }
  function dot(g) { var i = h('i', { class: 'hc-sk-dot', 'aria-hidden': 'true' }); i.style.background = COLORS[g]; return i; }
  function everyDay(S, g) {
    var d = S.data, mine = d.stars.filter(function (s) { return s[1] === g; }).slice().reverse();
    return h('div', { class: 'hc-sk-scroll', tabindex: '0', role: 'region', 'aria-label': t('sk.days') }, [h('table', { class: 'hc-table hc-small' }, [
      h('thead', {}, [h('tr', {}, [h('th', { scope: 'col', text: t('sk.date') })].concat(d.metrics.map(function (m) { return h('th', { scope: 'col', text: t('sk.m.' + m) }); })))]),
      h('tbody', {}, mine.map(function (s) {
        return h('tr', {}, [h('th', { scope: 'row', text: HC.day(s[0]) })].concat(d.metrics.map(function (m, j) { return h('td', { class: 'hc-num', text: value(m, s[4][j]) }); })));
      }))
    ])]);
  }
  function detail(S) {
    var d = S.data, box = HC.clear(S.detail), g = S.sel === null ? d.stars[d.stars.length - 1][1] : S.sel, x = d.groups[g];
    var facts = [];
    var next = after(d, g);
    if (next) { facts.push(t(next.group === g ? 'sk.d.stays' : 'sk.d.next', { name: S.names[next.group], c: next.c, n: next.n, u: pct(next.usual) })); }
    if (x.weekday) { facts.push(t('sk.d.weekday', { day: weekdayName(x.weekday.day), n: x.weekday.n, of: x.weekday.of })); }
    if (Math.abs(x.workout.in - x.workout.all) >= 0.1) { facts.push(t('sk.d.workout', { a: pct(x.workout.in), b: pct(x.workout.all) })); }
    x.tags.forEach(function (tg) {
      var label = tg.tag.indexOf('c:') === 0 ? tg.tag.slice(2) : t('tag_' + tg.tag);
      facts.push(t('sk.d.tag', { tag: label, n: tg.n, of: tg.of }));
    });
    var all = d.metrics.map(function (m, j) {
      var v = d.stars.map(function (s) { return s[4][j]; }).sort(function (a, b) { return a - b; }), n = v.length;
      return n % 2 ? v[(n - 1) / 2] : (v[n / 2 - 1] + v[n / 2]) / 2;
    });
    var holder = h('div', {}), det = h('details', { class: 'hc-sk-more' }, [h('summary', { text: t('sk.d.all', { n: x.n }) }), holder]);
    det.addEventListener('toggle', function () { if (det.open && !holder.firstChild) { holder.appendChild(everyDay(S, g)); } });
    box.appendChild(h('h2', {}, [dot(g), h('span', { text: S.names[g] })]));
    box.appendChild(h('p', { class: 'hc-muted hc-small', text: t('sk.d.sub', { n: x.n, p: pct(x.share), date: HC.day(x.last) }) }));
    box.appendChild(h('dl', { class: 'hc-sk-values' }, d.metrics.map(function (m, j) {
      return h('div', {}, [h('dt', { text: t('sk.m.' + m) }), h('dd', { text: value(m, x.values[m]) }), h('dd', { class: 'hc-muted hc-small', text: t('sk.d.overall', { v: value(m, all[j]) }) })]);
    })));
    box.appendChild(facts.length ? h('ul', { class: 'hc-sk-facts' }, facts.map(function (f) { return h('li', { text: f }); })) : h('p', { class: 'hc-muted hc-small', text: t('sk.d.nofacts') }));
    box.appendChild(det);
  }
  function months(S) {
    var d = S.data, fmtm = new Intl.DateTimeFormat(HC.i18n.locale ? HC.i18n.locale() : HC.i18n.lang, { month: 'short', year: '2-digit', timeZone: 'UTC' });
    var cols = d.months.map(function (m) {
      var total = m.n.reduce(function (a, b) { return a + b; }, 0), name = fmtm.format(new Date(m.month + '-15T12:00:00Z'));
      var text = name + ': ' + m.n.map(function (c, g) { return S.names[g] + ' ' + c; }).join(', ');
      var bar = h('div', { class: 'hc-sk-bar', role: 'img', 'aria-label': text, title: text }, m.n.map(function (c, g) {
        var seg = h('i', {}); seg.style.height = (total ? c / total * 100 : 0) + '%'; seg.style.background = COLORS[g]; return seg;
      }));
      return h('div', { class: 'hc-sk-month' }, [bar, h('span', { text: name })]);
    });
    var scroll = h('div', { class: 'hc-sk-months', tabindex: '0', role: 'region', 'aria-label': t('sk.months') }, cols);
    root.setTimeout(function () { scroll.scrollLeft = scroll.scrollWidth; }, 0);
    return h('section', { class: 'hc-card' }, [h('h2', { text: t('sk.months') }), h('p', { class: 'hc-muted hc-small', text: shiftText(d) || t('sk.months.sub') }), scroll]);
  }

  /* ====================================================== the view ====================================================== */
  function render(S) {
    var d = S.data, f = finding(d), box = h('div', { class: 'hc-sk' });
    HC.clear(S.main).appendChild(box);
    var hero = h('section', { class: 'hc-card hc-sk-hero' }, [h('h2', { class: 'hc-sk-kicker', text: t('sk.title') }), h('h3', { class: 'hc-sk-find', text: f.line }), h('p', { class: 'hc-sk-proof', text: f.proof })]);
    box.appendChild(hero);
    if (d.status !== 'ok') {
      hero.appendChild(h('p', { class: 'hc-sk-note', text: t('sk.sub') }));
      hero.appendChild(h('div', { class: 'hc-row' }, [h('a', { class: 'hc-btn', href: '#more', text: t('go_more') })]));
      box.appendChild(h('section', { class: 'hc-card' }, [h('h2', { text: t('sk.how') }), h('p', { class: 'hc-muted', text: t('sk.how.text') })]));
      return;
    }
    S.names = names(d.groups);
    S.upto = d.stars.length - 1;
    S.sel = null;
    S.star = -1;
    S.canvas = h('canvas', { class: 'hc-sk-canvas', role: 'img', 'aria-label': t('sk.sky', { n: d.stars.length, k: d.groups.length }) });
    S.labels = d.groups.map(function (g) {
      return h('button', { type: 'button', class: 'hc-sk-label', 'aria-pressed': 'false', onclick: function () { select(S, S.sel === g.id ? null : g.id); } }, [dot(g.id), h('span', { text: S.names[g.id] })]);
    });
    var sky = h('div', { class: 'hc-sk-sky' }, [S.canvas].concat(S.labels));
    S.info = h('p', { class: 'hc-sk-info', 'aria-live': 'polite', text: t('sk.tap') });
    S.canvas.addEventListener('click', function (e) {
      var r = S.canvas.getBoundingClientRect();
      pickStar(S, nearest(S.pos, e.clientX - r.left, e.clientY - r.top, 18));
    });
    var step = function (by) { pickStar(S, S.star < 0 ? d.stars.length - 1 : Math.max(0, Math.min(d.stars.length - 1, S.star + by))); };
    S.play = h('button', { type: 'button', class: 'hc-btn', text: t('sk.play'), onclick: function () {
      S.sel = null; select(S, null);
      var n = d.stars.length;
      animate(S, Math.min(14000, 3000 + n * 12), function (p) {
        S.upto = Math.min(n - 1, Math.floor(p * (n - 1)));
        S.info.textContent = p < 1 ? HC.day(d.stars[S.upto][0]) : t('sk.tap');
        draw(S, 1);
      });
    } });
    var controls = h('div', { class: 'hc-sk-controls' }, [S.play,
      h('button', { type: 'button', class: 'hc-btn hc-sk-step', text: '‹', 'aria-label': t('sk.prev'), onclick: function () { step(-1); } }),
      h('button', { type: 'button', class: 'hc-btn hc-sk-step', text: '›', 'aria-label': t('sk.next'), onclick: function () { step(1); } })]);
    S.list = h('ul', { class: 'hc-sk-list', 'aria-label': t('sk.groups') }, d.groups.map(function (g) {
      var bar = h('i', { class: 'hc-sk-share', 'aria-hidden': 'true' }); bar.style.width = pct(g.share) + '%'; bar.style.background = COLORS[g.id];
      return h('li', {}, [h('button', { type: 'button', class: 'hc-sk-item', 'aria-pressed': 'false', onclick: function () { select(S, S.sel === g.id ? null : g.id); } }, [
        h('span', { class: 'hc-sk-name' }, [dot(g.id), h('strong', { text: S.names[g.id] }), h('b', { text: pct(g.share) + ' %' })]),
        h('span', { class: 'hc-sk-sum', text: d.metrics.map(function (m) { return t('sk.m.' + m) + ' ' + value(m, g.values[m]); }).join(' · ') }), bar])]);
    }));
    hero.appendChild(h('div', { class: 'hc-sk-stage' }, [
      h('div', { class: 'hc-sk-left' }, [sky, S.info, controls]),
      h('div', { class: 'hc-sk-right' }, [S.list, compass(d),
        h('p', { class: 'hc-sk-note', text: t(d.clear ? 'sk.clear' : 'sk.soft') }),
        h('p', { class: 'hc-sk-note', text: t('sk.note', { n: d.stars.length, skipped: d.skipped }) })])]));
    S.detail = h('section', { class: 'hc-card hc-sk-detail', 'aria-live': 'polite' });
    box.appendChild(S.detail);
    box.appendChild(months(S));
    box.appendChild(h('section', { class: 'hc-card' }, [h('h2', { text: t('sk.how') }), h('p', { class: 'hc-muted', text: t('sk.how.text') })]));
    detail(S);
    layout(S);
    animate(S, 1800, function (p) { draw(S, p); });
  }
  function fail(S, e) {
    HC.clear(S.main).appendChild(h('section', { class: 'hc-card' }, [h('h2', { text: t('sk.title') }), h('p', { text: S.ui && S.ui.errText ? S.ui.errText(e) : t('err_generic') }),
      h('button', { type: 'button', class: 'hc-btn', text: t('sk.retry'), onclick: function () { R.view(S.main, S.ui); } })]));
  }

  R.destroy = function () {
    var S = R.S;
    if (!S) { return; }
    S.alive = false;
    if (S.raf) { root.cancelAnimationFrame(S.raf); }
    if (S.onResize) { root.removeEventListener('resize', S.onResize); }
    R.S = null;
  };
  R.view = function (main, ui) {
    R.destroy();
    var S = R.S = { alive: true, main: main, ui: ui, data: null, raf: 0 };
    HC.clear(main).appendChild(h('div', { class: 'hc-card hc-tp-loading', 'aria-busy': 'true', text: t('sk.loading') }));
    S.onResize = function () {
      if (!S.canvas || !S.data || S.data.status !== 'ok' || S.canvas.clientWidth === S.W) { return; }
      layout(S); draw(S, 1);
    };
    root.addEventListener('resize', S.onResize);
    HC.api('GET', '/api/constellations').then(function (d) {
      if (!S.alive) { return; }
      S.data = d;
      render(S);
    }, function (e) { if (S.alive) { fail(S, e); } });
  };
  /* link card for Today and More: no request, nothing is computed until the view opens */
  R.entryCard = function () {
    var svg = doc.createElementNS(NS, 'svg'), p = doc.createElementNS(NS, 'path');
    svg.setAttribute('viewBox', '0 0 24 24'); svg.setAttribute('class', 'hc-tp-mini-glyph'); svg.setAttribute('aria-hidden', 'true');
    p.setAttribute('d', 'M4 17L9 9l6 4 5-8M4 17h.01M9 9h.01M15 13h.01M20 5h.01M18 19h.01');
    p.setAttribute('fill', 'none'); p.setAttribute('stroke', 'currentColor'); p.setAttribute('stroke-width', '1.6'); p.setAttribute('stroke-linecap', 'round'); p.setAttribute('stroke-linejoin', 'round');
    svg.appendChild(p);
    return h('a', { class: 'hc-card hc-tp-mini hc-sk-entry', href: '#constellations' }, [
      h('span', { class: 'hc-tp-mini-ico', 'aria-hidden': 'true' }, [svg]),
      h('div', { class: 'hc-tp-mini-main' }, [h('div', { class: 'hc-tp-mini-title', text: t('sk.title') }), h('div', { class: 'hc-muted hc-small', text: t('sk.entry') })]),
      h('span', { class: 'hc-tp-mini-go', 'aria-hidden': 'true', text: '›' })
    ]);
  };

  R._pure = { value: value, names: names, finding: finding, shiftText: shiftText, after: after, figure: figure, extent: extent, place: place, nearest: nearest, unstack: unstack, weekdayName: weekdayName };
  if (typeof module === 'object' && module.exports) { module.exports = R; }
})(typeof self !== 'undefined' ? self : this);
