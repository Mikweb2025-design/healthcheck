/* Health Check – "Personal bests" (Rekorde / Record personali / Récords): the hall of fame of your own data and the lifetime milestones.
 * In the app: a header with the number of records that fell in the last 30 days, a grid of medal cards (one per record: big value, date, "NEW" badge,
 * the record before it, a sparkline of the monthly bests), a detail view per record (staircase chart of how it grew, the ten best, how it is counted)
 * and the milestones (steps, kilometres, workouts, days, nights) with progress bars and a forecast. New records get a light sparkle, except with
 * prefers-reduced-motion (then they are just marked). Everything is computed by the server (Domain/Records.php) from the person's own data when the
 * page opens; the answer holds keys and numbers and this file words it. Nothing is stored or sent anywhere.
 * Plain DOM + SVG + CSS, no dependencies, text only through textContent. Pure helpers are exported (HC.records._pure) for node tests. */
(function (root) {
  'use strict';
  var HC = root.HC = root.HC || {}, h = HC.h;
  var t = function (k, p) { return HC.i18n.t(k, p); };
  var doc = root.document;
  var NS = 'http://www.w3.org/2000/svg';
  var R = HC.records = { S: null, cache: null };

  /* ====================================================== pure helpers ====================================================== */
  var KEYS = ['steps_day', 'sleep_night', 'rhr_low', 'hrv_high', 'vo2_high', 'kcal_day', 'workout_long', 'run_far', 'ride_far', 'week_steps', 'streak_steps', 'streak_sleep', 'weight_low'];
  var MILESTONES = ['steps', 'km', 'workouts', 'days', 'nights7'];
  var ROUTES = ['marathon', 'berlin_rome', 'london_moscow', 'earth'];
  /* colour (fills only: text and icons use a mix with the text colour so they reach AA) and the line icon of every record, 24 x 24 */
  var META = {
    steps_day: { c: '#f2994a', d: 'M8 4.5c1.6 0 2.7 1.7 2.7 3.8S9.6 12 8 12 5.3 10.4 5.3 8.3 6.4 4.5 8 4.5zM7 14.2h2.2v1.6a1.1 1.1 0 0 1-2.2 0zM16 10c1.6 0 2.7 1.7 2.7 3.8S17.6 17.5 16 17.5s-2.7-1.6-2.7-3.7S14.4 10 16 10zM15 19.7h2.2v.9a1.1 1.1 0 0 1-2.2 0z' },
    sleep_night: { c: '#7c6cf2', d: 'M20 14.5A8 8 0 0 1 9.5 4a8 8 0 1 0 10.5 10.5z' },
    rhr_low: { c: '#e5484d', d: 'M12 20s-7-4.4-7-10a4 4 0 0 1 7-2.6A4 4 0 0 1 19 10c0 5.6-7 10-7 10z' },
    hrv_high: { c: '#14b8a6', d: 'M3 12h4l2-5 3 10 2.5-7 1.5 2H21' },
    vo2_high: { c: '#3ba7e0', d: 'M12 4v8M12 12c-1-3-4-4-6-3-1 3-1 8 1 10 2 1 4-1 5-3M12 12c1-3 4-4 6-3 1 3 1 8-1 10-2 1-4-1-5-3' },
    kcal_day: { c: '#ef6c3a', d: 'M12 3c1 3 5 5 5 10a5 5 0 0 1-10 0c0-2 1-3 2-4 0 2 1 3 2 3 0-3-1-5 1-9z' },
    workout_long: { c: '#22c55e', d: 'M12 6a7 7 0 1 0 0 14 7 7 0 0 0 0-14zM12 13V9.5M9.5 3h5M18.5 6.5l1.3-1.3' },
    run_far: { c: '#22c55e', d: 'M12 21s-6-5.3-6-10a6 6 0 0 1 12 0c0 4.7-6 10-6 10zM12 8.5a2.5 2.5 0 1 0 0 5 2.5 2.5 0 0 0 0-5z' },
    ride_far: { c: '#14b8a6', d: 'M6 17.5a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7zM18 17.5a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7zM6 14l3.5-6H14l4 6M9.5 8H8M12 14L9.5 8' },
    week_steps: { c: '#f2994a', d: 'M5 6h14v13H5zM5 10h14M9 3v4M15 3v4M9 14l2 2 4-4' },
    streak_steps: { c: '#d9a300', d: 'M13 3L5 13h6l-1 8 8-10h-6z' },
    streak_sleep: { c: '#7c6cf2', d: 'M18 15a7 7 0 0 1-9-9 7 7 0 1 0 9 9zM17 3v3M15.5 4.5h3' },
    weight_low: { c: '#8b95a1', d: 'M5 4h14a1 1 0 0 1 1 1v14a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V5a1 1 0 0 1 1-1zM8.5 9a4.5 3 0 0 1 7 0M12 9l1.5-2' }
  };
  var TROPHY = 'M8 4h8v5a4 4 0 0 1-8 0zM8 6H5v1a3 3 0 0 0 3 3M16 6h3v1a3 3 0 0 1-3 3M12 13v4M9 20h6M10 17h4';
  var STAR = 'M12 2.5l2.9 6 6.6.8-4.9 4.5 1.3 6.5L12 17l-5.9 3.3 1.3-6.5L2.5 9.3l6.6-.8z';

  function plural(base, n, p) { return t(base + (n === 1 ? '.one' : '.other'), Object.assign({ n: HC.num(n, 0) }, p || {})); }
  /* value + unit as the person reads it: {n:'21,430', u:'steps'}; minutes as "2 h 05" */
  function fmt(unit, dec, v) {
    if (v === null || v === undefined || isNaN(v)) { return { n: '–', u: '' }; }
    if (unit === 'min') { return { n: HC.hm(v), u: '' }; }
    if (unit === 'steps') { return { n: HC.num(v, 0), u: t('rc.u.steps') }; }
    if (unit === 'days' || unit === 'nights' || unit === 'workouts') { return { n: HC.num(v, 0), u: t('rc.u.' + unit + (v === 1 ? '.one' : '.other')) }; }
    if (unit === 'vo2') { return { n: HC.num(v, dec), u: 'ml/kg/min' }; }
    return { n: HC.num(v, dec), u: unit };
  }
  function valueText(unit, dec, v) { var f = fmt(unit, dec, v); return f.u ? f.n + ' ' + f.u : f.n; }
  function recValue(rec, v) { return valueText(rec.unit, rec.dec, v === undefined ? rec.value : v); }
  function actName(a) { var k = 'act_' + a; return t(k) !== k ? t(k) : String(a || ''); }
  function title(key) { return t('rc.r.' + key); }
  function ruleText(key, goal) { return t('rc.rule.' + key, { goal: HC.num(goal || 8000, 0) }); }

  /* when the record was reached: a day, or the span of a week / a streak (a running streak says since when) */
  function whenText(rec) {
    var d = HC.day;
    if (rec.key === 'week_steps' && rec.start) { return t('rc.span', { a: d(rec.start), b: d(rec.day) }); }
    if (rec.start && rec.key.indexOf('streak_') === 0) { return rec.ongoing ? t('rc.since', { a: d(rec.start) }) : t('rc.span', { a: d(rec.start), b: d(rec.day) }); }
    return d(rec.day) + (rec.key === 'workout_long' && rec.activity ? ' · ' + actName(rec.activity) : '');
  }
  function holdText(rec) {
    if (rec.ongoing) { return t('rc.hold.running'); }
    if (rec.holdDays === 0) { return t('rc.hold.today'); }
    return plural('rc.hold', rec.holdDays);
  }
  function prevText(rec) { return rec.prev ? t('rc.prev', { v: recValue(rec, rec.prev.value), d: HC.day(rec.prev.day) }) : t('rc.prev.none'); }
  function gainText(rec) { return rec.prev && rec.improvement ? t('rc.gain', { v: recValue(rec, rec.improvement) }) : ''; }
  /* the full sentence a screen reader gets for a medal button */
  function ariaFor(rec) {
    var p = [title(rec.key) + ': ' + recValue(rec), whenText(rec)];
    if (rec.isNew) { p.push(t('rc.new.aria')); }
    if (!rec.neutral) { p.push(holdText(rec)); p.push(prevText(rec)); }
    p.push(t('rc.open'));
    return p.join('. ');
  }
  function dayNum(iso) { var p = String(iso).split('-'); return Date.UTC(+p[0], +p[1] - 1, +p[2]) / 86400000; }
  function newOnes(d) {
    return (d.records || []).filter(function (r) { return r.isNew; }).sort(function (a, b) { return a.day < b.day ? 1 : a.day > b.day ? -1 : KEYS.indexOf(a.key) - KEYS.indexOf(b.key); });
  }
  /* the line on the Today card, or '' when no record fell in the last 7 days */
  function todayLine(d) {
    var n = newOnes(d);
    if (!d.ready || !n.length) { return ''; }
    var s = t('rc.today.one', { name: t('rc.s.' + n[0].key), v: recValue(n[0]) });
    return n.length > 1 ? s + ' ' + t('rc.today.more', { n: n.length - 1 }) : s;
  }
  function missingText(d) {
    var m = (d.missing || []).map(function (k) { return t('rc.s.' + k); });
    return m.length ? t('rc.missing', { list: m.join(', ') }) : '';
  }
  /* compact threshold of a ladder: 2.5 million steps, "Berlin to Rome" for the route thresholds */
  function thrText(key, thr, ref) {
    if (key === 'steps') { return thr >= 1e6 ? t('rc.mio', { n: HC.num(thr / 1e6, thr % 1e6 ? 1 : 0) }) : HC.num(thr, 0); }
    if (key === 'km') { return ref ? t('rc.route.' + ref) : HC.num(thr, 0) + ' km'; }
    return HC.num(thr, 0);
  }
  function totalText(m) {
    return m.key === 'km' ? HC.num(m.total, 1) + ' km' : m.key === 'steps' ? HC.num(m.total, 0) : HC.num(m.total, 0);
  }
  function leftText(m) {
    var n = m.next;
    return t('rc.ms.left', { v: m.key === 'km' ? HC.num(n.remaining, 1) + ' km' : valueText(m.unit, 0, n.remaining) });
  }
  function etaText(days) {
    if (days === null || days === undefined) { return ''; }
    if (days <= 60) { return plural('rc.eta.d', days); }
    var mo = Math.round(days / 30.4);
    if (mo <= 24) { return plural('rc.eta.m', mo); }
    var y = Math.round(days / 36.5) / 10;
    return t('rc.eta.y.' + (y === 1 ? 'one' : 'other'), { n: HC.num(y, y % 1 ? 1 : 0) });
  }
  function cmpText(c) {
    var key = 'rc.cmp.' + c.key + (c.ratio < 1 ? '.part' : '.full');
    return t(key, { p: HC.num(Math.floor(c.ratio * 100), 0), n: HC.num(c.ratio, c.ratio < 10 ? 1 : 0) });
  }
  /* staircase of a record: x = time (first record .. today), y = value; the line holds a value until the next record */
  function stairLayout(hist, today, W, H, pad) {
    if (!hist || !hist.length) { return null; }
    var x0 = dayNum(hist[0].day), x1 = Math.max(dayNum(today), dayNum(hist[hist.length - 1].day));
    if (x1 === x0) { x1 = x0 + 1; }
    var vals = hist.map(function (p) { return p.value; }), lo = Math.min.apply(null, vals), hi = Math.max.apply(null, vals);
    if (hi === lo) { lo -= 1; hi += 1; }
    var sx = function (iso) { return pad.l + (dayNum(iso) - x0) / (x1 - x0) * (W - pad.l - pad.r); };
    var sy = function (v) { return H - pad.b - (v - lo) / (hi - lo) * (H - pad.t - pad.b); };
    var pts = hist.map(function (p) { return { x: Math.round(sx(p.day) * 10) / 10, y: Math.round(sy(p.value) * 10) / 10, day: p.day, value: p.value }; });
    var d = 'M' + pts[0].x + ' ' + pts[0].y, i;
    for (i = 1; i < pts.length; i++) { d += 'H' + pts[i].x + 'V' + pts[i].y; }
    var xEnd = Math.round(sx(today >= hist[hist.length - 1].day ? today : hist[hist.length - 1].day) * 10) / 10;
    d += 'H' + xEnd;
    return { d: d, pts: pts, xEnd: xEnd, lo: lo, hi: hi, yBase: H - pad.b };
  }
  /* sparkline of the monthly bests: line segments (a month without a value breaks the line), single months as dots */
  function sparkLayout(spark, W, H, pad) {
    var v = (spark || []).map(function (p) { return p.v; }), ok = v.filter(function (x) { return x !== null && x !== undefined; });
    if (!ok.length) { return null; }
    var lo = Math.min.apply(null, ok), hi = Math.max.apply(null, ok);
    if (hi === lo) { lo -= 1; hi += 1; }
    var n = spark.length, segs = [], cur = [], dots = [];
    var X = function (i) { return Math.round((pad + i / Math.max(1, n - 1) * (W - 2 * pad)) * 10) / 10; };
    var Y = function (x) { return Math.round((H - pad - (x - lo) / (hi - lo) * (H - 2 * pad)) * 10) / 10; };
    var flush = function () { if (cur.length > 1) { segs.push('M' + cur.join('L')); } cur = []; };
    spark.forEach(function (p, i) {
      if (p.v === null || p.v === undefined) { flush(); return; }
      var pt = X(i) + ' ' + Y(p.v);
      cur.push(pt); dots.push({ x: X(i), y: Y(p.v), m: p.m, v: p.v, last: false });
    });
    flush();
    dots[dots.length - 1].last = true;
    return { segs: segs, dots: dots };
  }
  /* deterministic sparkle pieces for a record (derived from the key, so the same every time: calm and testable) */
  function seedOf(s) { var x = 2166136261, i; for (i = 0; i < s.length; i++) { x ^= s.charCodeAt(i); x = Math.imul(x, 16777619) >>> 0; } return x >>> 0; }
  function rng(seed) { var a = seed >>> 0; return function () { a = (Math.imul(a, 1664525) + 1013904223) >>> 0; return a / 4294967296; }; }
  function confetti(key, n) {
    var r = rng(seedOf(key)), out = [], i;
    for (i = 0; i < n; i++) {
      var ang = (i / n) * 2 * Math.PI + (r() - 0.5) * 0.6, dist = 24 + r() * 22;
      out.push({ dx: Math.round(Math.cos(ang) * dist), dy: Math.round(Math.sin(ang) * dist - 6), rot: Math.round(r() * 540 - 270), c: i % 4, w: 4 + Math.floor(r() * 3), delay: Math.round(r() * 180) });
    }
    return out;
  }
  function reduced() { try { return !!root.matchMedia('(prefers-reduced-motion: reduce)').matches; } catch (e) { return false; } }

  /* ====================================================== svg bits ====================================================== */
  function s(tag, attrs, kids) {
    var el = doc.createElementNS(NS, tag);
    Object.keys(attrs || {}).forEach(function (k) { if (attrs[k] !== null && attrs[k] !== undefined) { el.setAttribute(k, String(attrs[k])); } });
    (kids || []).forEach(function (c) { if (c) { el.appendChild(c); } });
    return el;
  }
  function icon(d, cls, filled) {
    var sv = s('svg', { viewBox: '0 0 24 24', class: cls || 'hc-rc-ico', 'aria-hidden': 'true', focusable: 'false' });
    sv.appendChild(s('path', filled ? { d: d, fill: 'currentColor' } : { d: d, fill: 'none', stroke: 'currentColor', 'stroke-width': 1.8, 'stroke-linecap': 'round', 'stroke-linejoin': 'round' }));
    return sv;
  }
  function sparkSvg(spark) {
    var W = 120, H = 30, L = sparkLayout(spark, W, H, 4);
    var sv = s('svg', { viewBox: '0 0 ' + W + ' ' + H, class: 'hc-rc-spark', 'aria-hidden': 'true', focusable: 'false', preserveAspectRatio: 'none' });
    if (!L) { return sv; }
    sv.appendChild(s('line', { x1: 4, x2: W - 4, y1: H - 2, y2: H - 2, class: 'hc-rc-spark-base' }));
    L.segs.forEach(function (d) { sv.appendChild(s('path', { d: d, class: 'hc-rc-spark-line', fill: 'none', 'vector-effect': 'non-scaling-stroke' })); });
    L.dots.forEach(function (p) { sv.appendChild(s('circle', { cx: p.x, cy: p.y, r: p.last ? 3.2 : 1.8, class: p.last ? 'hc-rc-spark-last' : 'hc-rc-spark-dot' })); });
    return sv;
  }

  /* ====================================================== data ====================================================== */
  function load(force) {
    var c = R.cache;
    if (!force && c && Date.now() - c.at < 60000) { return c.p; }
    var p = HC.api('GET', '/api/records');
    R.cache = { at: Date.now(), p: p };
    p.then(null, function () { if (R.cache && R.cache.p === p) { R.cache = null; } });
    return p;
  }

  /* ====================================================== medals ====================================================== */
  function medalIcon(rec) {
    var wrap = h('span', { class: 'hc-rc-icon', 'aria-hidden': 'true' }, [icon(META[rec.key].d)]);
    if (rec.isNew && !reduced()) {
      var box = h('span', { class: 'hc-rc-confetti' });
      confetti(rec.key, 12).forEach(function (p) {
        box.appendChild(h('i', { class: 'hc-rc-cf hc-rc-cf' + p.c, style: '--dx:' + p.dx + 'px;--dy:' + p.dy + 'px;--rot:' + p.rot + 'deg;--dl:' + p.delay + 'ms;width:' + p.w + 'px;height:' + (p.w + 3) + 'px' }));
      });
      wrap.appendChild(box);
    }
    return wrap;
  }
  function badge() { return h('span', { class: 'hc-rc-badge' }, [icon(STAR, 'hc-rc-badge-ico', true), h('span', { text: t('rc.new') })]); }

  function medal(rec, open) {
    var f = fmt(rec.unit, rec.dec, rec.value);
    var b = h('button', { type: 'button', class: 'hc-rc-medal' + (rec.isNew ? ' is-new' : '') + (rec.neutral ? ' is-neutral' : ''), 'data-key': rec.key, style: '--rc-c:' + META[rec.key].c, 'aria-label': ariaFor(rec) }, [
      h('span', { class: 'hc-rc-top' }, [medalIcon(rec), rec.isNew ? badge() : null]),
      h('span', { class: 'hc-rc-name', text: title(rec.key) }),
      h('span', { class: 'hc-rc-val' }, [h('b', { text: f.n }), f.u ? h('span', { class: 'hc-rc-unit', text: f.u }) : null]),
      h('span', { class: 'hc-rc-date', text: whenText(rec) }),
      h('span', { class: 'hc-rc-hold', text: holdText(rec) }),
      rec.neutral ? h('span', { class: 'hc-rc-prev', text: t('rc.neutral.short') }) : h('span', { class: 'hc-rc-prev', text: prevText(rec) }),
      rec.neutral ? null : sparkSvg(rec.spark)]);
    b.addEventListener('click', function () { open(rec.key); });
    return b;
  }

  /* ====================================================== milestones ====================================================== */
  function milestone(m) {
    var last = m.reached.length ? m.reached[m.reached.length - 1] : null;
    var box = h('div', { class: 'hc-rc-ms' }, [
      h('div', { class: 'hc-rc-ms-head' }, [h('h3', { text: t('rc.m.' + m.key) }), h('span', { class: 'hc-rc-ms-total', text: totalText(m) })])]);
    if (m.next) {
      var pct = Math.round(m.next.progress * 100);
      box.appendChild(h('div', { class: 'hc-rc-bar', role: 'progressbar', 'aria-valuemin': '0', 'aria-valuemax': '100', 'aria-valuenow': String(pct), 'aria-label': t('rc.ms.bar', { name: t('rc.m.' + m.key), thr: thrText(m.key, m.next.threshold, m.next.ref), p: pct }) }, [h('i', { style: 'width:' + pct + '%' })]));
      box.appendChild(h('p', { class: 'hc-rc-ms-next' }, [h('b', { text: t('rc.ms.next', { thr: thrText(m.key, m.next.threshold, m.next.ref) }) }), ' · ' + leftText(m) + ' · ' + pct + '\u00a0%']));
      var eta = etaText(m.next.etaDays);
      if (eta) { box.appendChild(h('p', { class: 'hc-muted hc-small hc-rc-eta', text: t('rc.ms.eta', { when: eta }) })); }
    } else {
      box.appendChild(h('p', { class: 'hc-rc-ms-next', text: t('rc.ms.done') }));
    }
    if (m.reached.length) {
      var chips = h('ul', { class: 'hc-rc-chips', 'aria-label': t('rc.ms.reached.list') });
      m.reached.slice().reverse().forEach(function (r) {
        chips.appendChild(h('li', { class: 'hc-rc-chip' + (r.isNew ? ' is-new' : '') }, [h('span', { class: 'hc-rc-check', 'aria-hidden': 'true' }, [icon('M5 12.5l4.2 4.2L19 7', 'hc-rc-check-ico')]),
          h('span', { class: 'hc-rc-chip-t', text: thrText(m.key, r.threshold, r.ref) }), h('span', { class: 'hc-rc-chip-d', text: HC.day(r.day) }), r.isNew ? h('span', { class: 'hc-rc-chip-new', text: t('rc.new') }) : null]));
      });
      box.appendChild(chips);
    } else if (last === null) {
      box.appendChild(h('p', { class: 'hc-muted hc-small', text: t('rc.ms.none') }));
    }
    if (m.comparisons) {
      box.appendChild(h('ul', { class: 'hc-rc-cmp', 'aria-label': t('rc.cmp.title') }, m.comparisons.map(function (c) { return h('li', { text: cmpText(c) }); })));
    }
    return box;
  }

  /* ====================================================== the view ====================================================== */
  R.destroy = function () {
    var S = R.S;
    if (S) { S.alive = false; if (S.key) { doc.removeEventListener('keydown', S.key); } }
    R.S = null;
  };

  function moreTab() {
    Array.prototype.forEach.call(doc.querySelectorAll('.hc-tab'), function (a) { a.setAttribute('aria-selected', a.getAttribute('data-tab') === 'more' ? 'true' : 'false'); });
  }

  R.view = function (main, ui) {
    R.destroy();
    moreTab();
    var S = R.S = { alive: true, data: null, openKey: null, main: main, ui: ui };
    HC.clear(main).appendChild(h('div', { class: 'hc-card hc-rc-loading', 'aria-busy': 'true', text: t('rc.loading') }));
    load(true).then(function (d) {
      if (!S.alive) { return; }
      S.data = d;
      S.key = function (e) { if (e.key === 'Escape' && S.openKey) { e.preventDefault(); back(S); } };
      doc.addEventListener('keydown', S.key);
      list(S);
    }, function (e) {
      if (!S.alive) { return; }
      var retry = h('button', { type: 'button', class: 'hc-btn', text: t('rc.retry') });
      retry.addEventListener('click', function () { R.view(main, ui); });
      HC.clear(main).appendChild(h('section', { class: 'hc-card' }, [h('h2', { text: t('rc.title') }), h('p', { text: ui && ui.errText ? ui.errText(e) : t('err_generic') }), retry]));
    });
  };

  function hero(d) {
    var n = d.count30, box = h('section', { class: 'hc-card hc-rc-hero' });
    var left = h('div', { class: 'hc-rc-hero-text' }, [h('h2', { text: t('rc.title') })]);
    if (!d.hasData) {
      left.appendChild(h('p', { class: 'hc-rc-hero-line', text: t('rc.empty.text') }));
    } else if (!d.ready) {
      left.appendChild(h('p', { class: 'hc-rc-wait' }, [h('b', { text: plural('rc.ready', d.daysToReady) })]));
      left.appendChild(h('p', { class: 'hc-muted hc-rc-hero-line', text: t('rc.ready.text', { min: d.readyDays }) }));
    } else if (n > 0) {
      left.appendChild(h('p', { class: 'hc-rc-count' }, [h('b', { class: 'hc-rc-count-n', text: HC.num(n, 0) }), h('span', { text: ' ' + t('rc.count.' + (n === 1 ? 'one' : 'other')) })]));
    } else {
      left.appendChild(h('p', { class: 'hc-rc-hero-line', text: t('rc.count.none') }));
    }
    if (d.hasData) { left.appendChild(h('p', { class: 'hc-muted hc-small hc-rc-range', text: t('rc.range', { a: HC.day(d.from), b: HC.day(d.to), n: HC.num(d.daysWithData, 0) }) })); }
    box.appendChild(h('div', { class: 'hc-rc-hero-grid' }, [h('span', { class: 'hc-rc-trophy', 'aria-hidden': 'true' }, [icon(TROPHY, 'hc-rc-trophy-ico')]), left]));
    return box;
  }

  function list(S) {
    var d = S.data, main = HC.clear(S.main);
    S.openKey = null;
    var root_ = h('div', { class: 'hc-rc' });
    main.appendChild(root_);
    root_.appendChild(hero(d));
    if (!d.hasData) { return; }
    var grid = h('ul', { class: 'hc-rc-grid', 'aria-label': t('rc.grid.aria') });
    d.records.forEach(function (rec) { grid.appendChild(h('li', { class: 'hc-rc-cell' }, [medal(rec, function (k) { openDetail(S, k); })])); });
    root_.appendChild(h('section', { class: 'hc-card hc-rc-board' }, [h('h2', { text: t('rc.board.title') }), h('p', { class: 'hc-muted hc-small hc-rc-intro', text: t('rc.intro') }), grid, d.missing.length ? h('p', { class: 'hc-muted hc-small hc-rc-missing', text: missingText(d) }) : null]));
    if (d.milestones.length) {
      root_.appendChild(h('section', { class: 'hc-card hc-rc-mscard' }, [h('h2', { text: t('rc.ms.title') }), h('p', { class: 'hc-muted hc-small', text: t('rc.ms.intro') })].concat(d.milestones.map(milestone))));
    }
    root_.appendChild(h('p', { class: 'hc-muted hc-small hc-rc-privacy', text: t('rc.privacy') }));
    if (S.focusKey) {
      var el = root_.querySelector('[data-key="' + S.focusKey + '"]');
      if (el) { el.focus({ preventScroll: false }); }
      S.focusKey = null;
    }
  }

  function back(S) {
    S.focusKey = S.openKey;
    list(S);
    root.scrollTo && root.scrollTo(0, S.scroll || 0);
  }

  function openDetail(S, key) {
    var d = S.data, rec = d.records.filter(function (r) { return r.key === key; })[0];
    if (!rec) { return; }
    S.scroll = root.pageYOffset || 0;
    S.openKey = key;
    var main = HC.clear(S.main);
    var box = h('div', { class: 'hc-rc hc-rc-detail', style: '--rc-c:' + META[key].c });
    main.appendChild(box);
    var bk = h('button', { type: 'button', class: 'hc-btn hc-rc-back', text: '‹ ' + t('rc.back') });
    bk.addEventListener('click', function () { back(S); });
    box.appendChild(bk);
    var f = fmt(rec.unit, rec.dec, rec.value);
    var head = h('section', { class: 'hc-card hc-rc-dhead' + (rec.isNew ? ' is-new' : '') }, [
      h('div', { class: 'hc-rc-dtop' }, [medalIcon(rec), h('div', { class: 'hc-rc-dtitle' }, [h('h2', { tabindex: '-1', id: 'hc-rc-dh', text: title(rec.key) }), rec.isNew ? badge() : null])]),
      h('p', { class: 'hc-rc-dval' }, [h('b', { text: f.n }), f.u ? h('span', { class: 'hc-rc-unit', text: ' ' + f.u }) : null]),
      h('p', { class: 'hc-rc-dwhen', text: whenText(rec) })]);
    if (!rec.neutral) {
      head.appendChild(h('p', { class: 'hc-rc-dhold', text: holdText(rec) }));
      head.appendChild(h('p', { class: 'hc-rc-dprev', text: prevText(rec) + (gainText(rec) ? ' · ' + gainText(rec) : '') }));
    }
    box.appendChild(head);
    if (rec.neutral) {
      box.appendChild(h('section', { class: 'hc-card' }, [h('p', { text: t('rc.neutral.note') }), h('p', { class: 'hc-muted hc-small', text: ruleText(rec.key, d.stepGoal) }), h('p', { class: 'hc-muted hc-small', text: t('rc.basis.' + (rec.n === 1 ? 'one' : 'other'), { n: HC.num(rec.n, 0) }) })]));
    } else {
      box.appendChild(growCard(rec, d.today));
      box.appendChild(topCard(rec));
      box.appendChild(h('section', { class: 'hc-card' }, [h('h2', { text: t('rc.detail.rule') }), h('p', { text: ruleText(rec.key, d.stepGoal) }), h('p', { class: 'hc-muted hc-small', text: t('rc.rule.tie') }),
        h('p', { class: 'hc-muted hc-small', text: t('rc.basis.' + (rec.n === 1 ? 'one' : 'other'), { n: HC.num(rec.n, 0) }) })]));
    }
    var hd = doc.getElementById('hc-rc-dh');
    if (hd) { hd.focus(); }
    root.scrollTo && root.scrollTo(0, 0);
  }

  function growCard(rec, today) {
    var card = h('section', { class: 'hc-card hc-rc-grow' }, [h('h2', { text: t('rc.detail.grow') })]);
    var hist = rec.history;
    if (hist.length < 2) { card.appendChild(h('p', { class: 'hc-muted', text: t('rc.grow.single', { v: recValue(rec), d: HC.day(rec.day) }) })); return card; }
    var W = 360, H = 170, pad = { l: 10, r: 14, t: 14, b: 26 }, L = stairLayout(hist, today, W, H, pad);
    var sv = s('svg', { viewBox: '0 0 ' + W + ' ' + H, class: 'hc-rc-stair', role: 'img', 'aria-label': t('rc.chart.aria', { a: HC.day(hist[0].day), b: HC.day(today), n: hist.length }) });
    sv.appendChild(s('line', { x1: pad.l, x2: W - pad.r, y1: L.yBase, y2: L.yBase, class: 'hc-rc-axis' }));
    sv.appendChild(s('path', { d: L.d + 'V' + L.yBase + 'H' + L.pts[0].x + 'Z', class: 'hc-rc-stair-fill' }));
    sv.appendChild(s('path', { d: L.d, class: 'hc-rc-stair-line', fill: 'none' }));
    L.pts.forEach(function (p, i) {
      var last = i === L.pts.length - 1;
      sv.appendChild(s('circle', { cx: p.x, cy: p.y, r: last ? 5 : 3.2, class: last ? 'hc-rc-stair-last' : 'hc-rc-stair-dot' }, [s('title', {})]));
      sv.lastChild.firstChild.textContent = recValue(rec, p.value) + ' · ' + HC.day(p.day);
    });
    sv.appendChild(s('text', { x: pad.l, y: H - 8, class: 'hc-rc-axis-t' })); sv.lastChild.textContent = HC.day(hist[0].day);
    sv.appendChild(s('text', { x: W - pad.r, y: H - 8, class: 'hc-rc-axis-t', 'text-anchor': 'end' })); sv.lastChild.textContent = HC.day(today);
    card.appendChild(sv);
    var ol = h('ol', { class: 'hc-rc-steps', 'aria-label': t('rc.detail.grow') });
    hist.slice().reverse().slice(0, 8).forEach(function (p, i, arr) {
      var idx = hist.length - 1 - i, before = idx > 0 ? hist[idx - 1] : null;
      ol.appendChild(h('li', {}, [h('b', { text: recValue(rec, p.value) }), h('span', { class: 'hc-muted', text: ' · ' + (p.start && rec.key !== 'week_steps' ? t('rc.span', { a: HC.day(p.start), b: HC.day(p.day) }) : HC.day(p.day)) + (before ? '' : ' · ' + t('rc.grow.first')) })]));
    });
    card.appendChild(ol);
    if (hist.length > 8) { card.appendChild(h('p', { class: 'hc-muted hc-small', text: t('rc.grow.more', { n: hist.length - 8 }) })); }
    return card;
  }

  function topCard(rec) {
    var ol = h('ol', { class: 'hc-rc-top10' });
    rec.top.forEach(function (p, i) {
      var when = p.start ? t('rc.span', { a: HC.day(p.start), b: HC.day(p.day) }) : HC.day(p.day) + (p.activity ? ' · ' + actName(p.activity) : '');
      ol.appendChild(h('li', {}, [h('span', { class: 'hc-rc-rank', 'aria-hidden': 'true', text: String(i + 1) }), h('b', { text: recValue(rec, p.value) }), h('span', { class: 'hc-muted', text: ' · ' + when })]));
    });
    return h('section', { class: 'hc-card' }, [h('h2', { text: t('rc.detail.top') }), ol]);
  }

  /* ====================================================== entry cards (Today, More) ====================================================== */
  R.todayCard = function (ui) {
    var slot = h('div', { class: 'hc-rc-todayslot' });
    load().then(function (d) {
      var line = todayLine(d);
      if (!line) { slot.remove(); return; }
      slot.appendChild(h('a', { class: 'hc-card hc-rc-mini is-new', href: '#records', 'aria-label': t('rc.today.title') + ': ' + line }, [
        h('span', { class: 'hc-rc-mini-ico', 'aria-hidden': 'true' }, [icon(TROPHY, 'hc-rc-trophy-ico')]),
        h('div', { class: 'hc-rc-mini-main' }, [h('div', { class: 'hc-rc-mini-title', text: t('rc.today.title') }), h('div', { class: 'hc-rc-mini-line', text: line })]),
        h('span', { class: 'hc-rc-mini-go', 'aria-hidden': 'true', text: '›' })]));
    }, function () { slot.remove(); });
    return slot;
  };
  R.moreCard = function (ui) {
    return h('a', { class: 'hc-card hc-rc-mini hc-rc-more', href: '#records' }, [
      h('span', { class: 'hc-rc-mini-ico', 'aria-hidden': 'true' }, [icon(TROPHY, 'hc-rc-trophy-ico')]),
      h('div', { class: 'hc-rc-mini-main' }, [h('div', { class: 'hc-rc-mini-title', text: t('rc.title') }), h('div', { class: 'hc-muted hc-small', text: t('rc.more.text') })]),
      h('span', { class: 'hc-rc-mini-go', 'aria-hidden': 'true', text: '›' })]);
  };

  R._pure = { KEYS: KEYS, MILESTONES: MILESTONES, ROUTES: ROUTES, META: META, fmt: fmt, valueText: valueText, recValue: recValue, whenText: whenText, holdText: holdText, prevText: prevText, gainText: gainText, ariaFor: ariaFor,
    newOnes: newOnes, todayLine: todayLine, missingText: missingText, thrText: thrText, totalText: totalText, leftText: leftText, etaText: etaText, cmpText: cmpText, stairLayout: stairLayout,
    sparkLayout: sparkLayout, confetti: confetti, plural: plural, ruleText: ruleText, dayNum: dayNum, actName: actName };
  if (typeof module === 'object' && module.exports) { module.exports = R; }
})(typeof self !== 'undefined' ? self : this);
