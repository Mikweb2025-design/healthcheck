/* Health Check – "Body map" (Mappa del corpo / Körperkarte / Mapa corporal): a diary of discomfort on an interactive body. The body is a hand drawn
 * SVG (front / back, 28 areas that are real buttons); areas with discomfort glow in one amber-to-red scale and always carry the number, so colour is
 * never the only signal. Around it: a "film of the body" (the last 30/90/180/365 days played back day by day, ribbon + scrubber), the "trigger
 * detective" (which habits came before the days with discomfort; always careful, numeric, never causal) and a printable summary for the doctor.
 * The server (Domain/Symptoms*.php, Controller/BodyController.php) computes everything; this file only draws it. The discomfort entries never go
 * to the AI and are only shared with the explicit scope "symptoms". Plain DOM + SVG + CSS, no dependencies, text only through textContent. Timers only run while the
 * tab is shown and visible; with prefers-reduced-motion nothing pulses or rotates. Pure helpers are exported (HC.body._pure) for node tests. */
(function (root) {
  'use strict';
  var HC = root.HC = root.HC || {}, h = HC.h;
  var t = function (k, p) { return HC.i18n.t(k, p); };
  var doc = root.document;
  var NS = 'http://www.w3.org/2000/svg';
  var B = HC.body = { S: null, pending: null };

  /* ====================================================== pure helpers ====================================================== */
  var REGIONS = ['head', 'neck', 'shoulder_l', 'shoulder_r', 'chest', 'upper_back', 'lower_back', 'abdomen', 'upper_arm_l', 'upper_arm_r', 'elbow_l', 'elbow_r',
    'forearm_l', 'forearm_r', 'hand_l', 'hand_r', 'hip_l', 'hip_r', 'thigh_l', 'thigh_r', 'knee_l', 'knee_r', 'calf_l', 'calf_r', 'ankle_l', 'ankle_r', 'foot_l', 'foot_r'];
  var KINDS = ['pain', 'tension', 'ache', 'swelling', 'other'];
  var FACTORS = ['sleep_short', 'rhr_high', 'load_high', 'steps_low', 'sleep_late'];
  var RANGES = [30, 90, 180, 365];
  var PERIODS = [1, 7, 30, 90];
  var FILM_MS = { 1: 520, 2: 260, 3: 130, 4: 60 }; // milliseconds per day at speed 1x .. 4x
  var DEFAULT_CHIPS = ['head', 'lower_back', 'knee_l'];
  var VIEWBOX = [200, 470];

  function clamp(v, lo, hi) { return Math.max(lo, Math.min(hi, v)); }
  function sideOf(k) { var m = /_(l|r)$/.exec(k); return m ? m[1] : null; }
  function baseOf(k) { return String(k).replace(/_(l|r)$/, ''); }
  /* chest and abdomen exist on the front only, upper and lower back on the back only; everything else on both */
  function onView(k, view) {
    if (k === 'chest' || k === 'abdomen') { return view === 'front'; }
    if (k === 'upper_back' || k === 'lower_back') { return view === 'back'; }
    return true;
  }
  /* Left/right are the sides of the PERSON. Seen from the front the person's left is on the right of the screen, seen from behind on the left.
   * Returns true when the area is drawn on the left half of the screen. */
  function onScreenLeft(k, view) {
    var s = sideOf(k);
    if (!s) { return null; }
    return view === 'front' ? s === 'r' : s === 'l';
  }
  /* severity 1..10 -> one scale from amber to red (hue, saturation, lightness all move, so it still reads for colour blind people); 0/none -> null */
  function sevColor(s) {
    s = Math.round(Number(s));
    if (!s || s < 1) { return null; }
    s = clamp(s, 1, 10);
    var f = (s - 1) / 9, hue = Math.round(46 - 50 * f);
    if (hue < 0) { hue += 360; }
    return 'hsl(' + hue + ', ' + Math.round(92 - 10 * f) + '%, ' + Math.round(60 - 18 * f) + '%)';
  }
  function sevAlpha(s) { return s > 0 ? Math.round((0.3 + 0.07 * clamp(s, 1, 10)) * 100) / 100 : 0; }
  function sevBand(s) { return s <= 0 ? 0 : s <= 2 ? 1 : s <= 4 ? 2 : s <= 6 ? 3 : s <= 8 ? 4 : 5; }
  function sevWord(s) { var b = sevBand(s); return b ? t('body.sev.b' + b) : ''; }
  function regionLabel(k) { return t('body.reg.' + k); }
  /* inside a sentence: lower case except in German (nouns) */
  function regionPhrase(k) {
    var s = regionLabel(k);
    return HC.i18n.lang() === 'de' ? s : s.charAt(0).toLowerCase() + s.slice(1);
  }
  function ariaRegion(k, sev) {
    return t('body.region.aria', { region: regionLabel(k), state: sev > 0 ? t('body.sev.of', { n: sev }) : t('body.state.none') });
  }

  /* entries -> {day: {region: {id, sev, kind, note}}}; per day and area the strongest entry counts (an "over" entry has severity 0) */
  function dayMap(entries) {
    var out = {};
    (entries || []).forEach(function (e) {
      var d = out[e.day] || (out[e.day] = {}), c = d[e.region];
      if (!c || e.severity > c.sev || (e.severity === c.sev && e.id > c.id)) { d[e.region] = { id: e.id, sev: e.severity, kind: e.kind, note: e.note || '' }; }
    });
    return out;
  }
  /* heat of the last `span` days up to and including today: {region: {peak, days, last, kind}} */
  function heat(dm, today, span) {
    var out = {};
    for (var i = 0; i < span; i++) {
      var d = HC.addDays(today, -i), m = dm[d];
      if (!m) { continue; }
      Object.keys(m).forEach(function (r) {
        if (!(m[r].sev > 0)) { return; }
        var o = out[r] || (out[r] = { peak: 0, days: 0, last: d, kind: m[r].kind });
        o.days++;
        if (m[r].sev > o.peak) { o.peak = m[r].sev; o.kind = m[r].kind; }
      });
    }
    return out;
  }
  function peakMap(hm) { var o = {}; Object.keys(hm).forEach(function (k) { o[k] = hm[k].peak; }); return o; }
  /* {region: severity} -> strongest first (ties in body order) */
  function wordsList(map, limit) {
    var arr = Object.keys(map).filter(function (k) { return map[k] > 0; }).map(function (k) { return { region: k, sev: map[k] }; });
    arr.sort(function (a, b) { return b.sev - a.sev || REGIONS.indexOf(a.region) - REGIONS.indexOf(b.region); });
    var shown = limit ? arr.slice(0, limit) : arr;
    return { items: shown, more: arr.length - shown.length };
  }
  /* "left knee 6/10, back 4/10" */
  function captionText(w) {
    var s = w.items.map(function (x) { return regionPhrase(x.region) + ' ' + x.sev + '/10'; }).join(', ');
    return w.more > 0 ? s + ' ' + t('body.film.others', { n: w.more }) : s;
  }
  /* up to three quick chips for the Today card: the most recent active areas, filled up with head / lower back / knee */
  function chipRegions(active) {
    var act = (active || []).slice().sort(function (a, b) { return a.last < b.last ? 1 : a.last > b.last ? -1 : b.severity - a.severity; });
    var out = [];
    act.forEach(function (a) { if (out.length < 3 && out.indexOf(a.region) < 0 && REGIONS.indexOf(a.region) >= 0) { out.push(a.region); } });
    DEFAULT_CHIPS.forEach(function (r) { if (out.length < 3 && out.indexOf(r) < 0) { out.push(r); } });
    return out;
  }
  /* last n days newest first, for the day picker */
  function dayOptions(today, n) {
    var out = [];
    for (var i = 0; i < n; i++) { out.push(HC.addDays(today, -i)); }
    return out;
  }
  /* last n days of one area, oldest first: sev null = nothing, 0 = marked as over */
  function historyBars(dm, region, today, n) {
    var out = [];
    for (var i = n - 1; i >= 0; i--) {
      var d = HC.addDays(today, -i), e = dm[d] && dm[d][region];
      out.push({ day: d, sev: e ? e.sev : null });
    }
    return out;
  }
  /* ---- trigger detective ---- */
  function trigCounts(side) { var n = (side && side.n) || 0; return { a: Math.round(((side && side.rate) || 0) * n), b: n }; }
  function triggerText(it) {
    var a = trigCounts(it.with), c = trigCounts(it.without);
    var p = { when: t('body.trig.when.' + it.factor), a: a.a, b: a.b, c: c.a, d: c.b };
    if (it.region && it.region !== 'any' && REGIONS.indexOf(it.region) >= 0) { p.region = regionLabel(it.region); return t('body.trig.one', p); }
    return t('body.trig.any', p);
  }
  /* how many days are still missing, and the share already collected (0..100) */
  function triggerProgress(tr) {
    var need = tr.need || {}, have = tr.have || {}, ns = need.symptom_days || 0, nc = need.clean_days || 0;
    var s = Math.max(0, ns - (have.symptom_days || 0)), c = Math.max(0, nc - (have.clean_days || 0)), tot = ns + nc;
    var done = Math.min(have.symptom_days || 0, ns) + Math.min(have.clean_days || 0, nc);
    return { s: s, c: c, pct: tot ? Math.round(100 * done / tot) : 0 };
  }
  function progressText(p) {
    if (p.s && p.c) { return t('body.trig.need.both', { s: p.s, c: p.c }); }
    if (p.s) { return t('body.trig.need.sym', { s: p.s }); }
    if (p.c) { return t('body.trig.need.clean', { c: p.c }); }
    return t('body.trig.need.none');
  }
  /* findings worth showing: more often with the factor, strongest first (the server already ranks; this only guards the display) */
  function usableItems(items, limit) {
    return (items || []).filter(function (x) { return x && FACTORS.indexOf(x.factor) >= 0 && x.with && x.without && x.with.rate > x.without.rate; })
      .sort(function (a, b) { return (b.lift || 0) - (a.lift || 0); }).slice(0, limit || 4);
  }
  /* ---- film ---- */
  function filmMax(day) { var m = 0; Object.keys((day && day.regions) || {}).forEach(function (k) { if (day.regions[k] > m) { m = day.regions[k]; } }); return m; }
  function filmStats(film) {
    var days = (film && film.days) || [], k = 0;
    days.forEach(function (d) { if (filmMax(d) > 0) { k++; } });
    return { n: days.length, k: k };
  }
  function filmNext(i, n) { return i + 1 >= n - 1 ? { i: n - 1, end: true } : { i: i + 1, end: false }; }
  function indexFromX(x, left, width, n) { return clamp(Math.round((x - left) / Math.max(1, width) * n - 0.5), 0, n - 1); }
  function filmDays(film, n) { // exactly n rows, missing early days filled with empty ones (the film always covers the whole period)
    var days = (film && film.days) || [];
    return days.length >= n ? days.slice(days.length - n) : days;
  }
  /* ---- report ---- */
  function trendKey(tr) { return tr === 'up' || tr === 'down' || tr === 'flat' ? 'body.report.trend.' + tr : null; }
  function reportText(rep) {
    var L = [t('body.report.title'), t('body.report.period', { from: HC.day(rep.from), to: HC.day(rep.to) }), ''];
    (rep.regions || []).forEach(function (r) {
      var st = [r.ongoing ? t('body.report.ongoing') : t('body.report.ended')];
      var tk = trendKey(r.trend); if (tk) { st.push(t(tk)); }
      L.push('- ' + regionLabel(r.region) + ': ' + r.days + ' ' + t('body.report.col.days').toLowerCase() + ', ' + t('body.report.col.avg').toLowerCase() + ' ' + HC.num(r.avg, 1) + ', ' +
        t('body.report.col.peak').toLowerCase() + ' ' + r.peak + '/10 (' + HC.shortDay(r.first) + ' – ' + HC.shortDay(r.last) + '), ' + st.join(', '));
    });
    if (!(rep.regions || []).length) { L.push(t('body.report.empty')); }
    var tr = rep.triggers || {}, it = tr.ready ? usableItems(tr.items, 4) : [];
    if (it.length) { L.push('', t('body.report.patterns')); it.forEach(function (x) { L.push('- ' + triggerText(x)); }); L.push(t('body.trig.fixed')); }
    L.push('', t(rep.disclaimer_key || 'body.report.disclaimer'));
    return L.join('\n');
  }

  /* ====================================================== drawing: geometry ====================================================== */
  /* The body is 200 x 470. Areas on the middle line are whole shapes; paired areas are drawn for the right half of the SCREEN and mirrored for the other.
   * c = [centre x, centre y, glow radius x, glow radius y]. */
  var MID = {
    head: { d: 'M100 12 C118 12 124 28 123 42 C122 56 112 66 100 66 C88 66 78 56 77 42 C76 28 82 12 100 12 Z', c: [100, 39, 34, 38] },
    neck: { d: 'M91 64 Q100 68 109 64 L111 82 Q112 88 119 92 L81 92 Q88 88 89 82 Z', c: [100, 80, 24, 18] },
    chest: { d: 'M66 96 Q84 88 100 90 Q116 88 134 96 Q138 116 136 134 Q135 150 131 162 Q100 168 69 162 Q65 150 64 134 Q62 116 66 96 Z', c: [100, 128, 46, 38] },
    abdomen: { d: 'M69 165 Q100 171 131 165 Q129 193 131 221 Q100 229 69 221 Q71 193 69 165 Z', c: [100, 194, 42, 36] },
    upper_back: { d: 'M66 96 Q84 88 100 90 Q116 88 134 96 Q138 114 136 130 C126 138 112 140 100 140 C88 140 74 138 64 130 Q62 114 66 96 Z', c: [100, 114, 46, 30] },
    lower_back: { d: 'M64 132 C74 140 88 142 100 142 C112 142 126 140 136 132 Q136 150 131 164 Q129 193 131 221 Q100 229 69 221 Q71 193 69 164 Q64 150 64 132 Z', c: [100, 182, 44, 42] }
  };
  var HALF = {
    shoulder: { d: 'M133 93 Q154 86 165 102 Q171 116 164 126 Q150 130 138 122 Q135 108 133 93 Z', c: [151, 108, 25, 22] },
    upper_arm: { d: 'M143 125 Q153 129 163 126 Q168 150 165 177 Q157 181 149 177 Q144 150 143 125 Z', c: [155, 152, 20, 34] },
    elbow: { d: 'M149 179 Q157 183 165 179 Q168 190 164 200 Q157 204 150 200 Q146 190 149 179 Z', c: [157, 190, 18, 17] },
    forearm: { d: 'M150 202 Q157 205 164 202 Q170 226 170 252 Q164 256 158 252 Q151 228 150 202 Z', c: [160, 228, 18, 34] },
    hand: { d: 'M158 254 Q164 257 170 254 Q176 272 173 288 Q168 296 163 290 Q157 276 158 254 Z', c: [166, 274, 18, 26] },
    hip: { d: 'M101 223 Q122 229 131 223 Q142 240 141 266 Q122 274 101 270 Z', c: [122, 246, 26, 28] },
    thigh: { d: 'M102 272 Q122 278 141 268 Q141 306 137 340 Q122 344 107 340 Q101 306 102 272 Z', c: [121, 306, 26, 44] },
    knee: { d: 'M107 342 Q122 346 137 342 Q138 358 134 374 Q122 378 110 374 Q106 358 107 342 Z', c: [122, 358, 22, 24] },
    calf: { d: 'M110 376 Q122 380 134 376 Q137 396 131 420 Q122 424 113 420 Q107 396 110 376 Z', c: [122, 398, 22, 32] },
    ankle: { d: 'M113 422 Q122 426 131 422 Q131 430 130 438 Q122 441 114 438 Q113 430 113 422 Z', c: [122, 430, 18, 17] },
    foot: { d: 'M114 440 Q122 443 130 440 Q138 446 142 458 Q136 463 120 463 Q112 458 114 440 Z', c: [126, 451, 24, 19] }
  };
  var DRAW_ORDER = ['chest', 'abdomen', 'upper_back', 'lower_back', 'neck', 'head', 'hip', 'thigh', 'knee', 'calf', 'ankle', 'foot', 'upper_arm', 'elbow', 'forearm', 'hand', 'shoulder'];
  /* shape of an area for a view: path, glow centre/radii (already mirrored) */
  function geo(k, view) {
    var base = baseOf(k), g = MID[k] || HALF[base], mir = onScreenLeft(k, view) === true;
    return { d: g.d, mirror: mir, cx: mir ? 200 - g.c[0] : g.c[0], cy: g.c[1], rx: g.c[2], ry: g.c[3] };
  }
  B._pure = { REGIONS: REGIONS, KINDS: KINDS, FACTORS: FACTORS, RANGES: RANGES, PERIODS: PERIODS, FILM_MS: FILM_MS, sideOf: sideOf, baseOf: baseOf, onView: onView, onScreenLeft: onScreenLeft,
    sevColor: sevColor, sevAlpha: sevAlpha, sevBand: sevBand, sevWord: sevWord, regionLabel: regionLabel, regionPhrase: regionPhrase, ariaRegion: ariaRegion, dayMap: dayMap, heat: heat,
    peakMap: peakMap, wordsList: wordsList, captionText: captionText, chipRegions: chipRegions, dayOptions: dayOptions, historyBars: historyBars, trigCounts: trigCounts, triggerText: triggerText,
    triggerProgress: triggerProgress, progressText: progressText, usableItems: usableItems, filmMax: filmMax, filmStats: filmStats, filmNext: filmNext, indexFromX: indexFromX, filmDays: filmDays,
    reportText: reportText, geo: geo, MID: MID, HALF: HALF, VIEWBOX: VIEWBOX };

  /* ====================================================== drawing: DOM helpers ====================================================== */
  function sv(tag, attrs, kids) {
    var el = doc.createElementNS(NS, tag);
    Object.keys(attrs || {}).forEach(function (k) { if (attrs[k] !== null && attrs[k] !== undefined) { el.setAttribute(k, attrs[k]); } });
    (kids || []).forEach(function (c) { el.appendChild(c); });
    return el;
  }
  function reduced() { return !!(root.matchMedia && root.matchMedia('(prefers-reduced-motion: reduce)').matches); }
  function isSheet() { return !!(root.matchMedia && root.matchMedia('(max-width: 719px)').matches); }
  function dayLabel(day) { return (HC.weekday ? HC.weekday(day) + ' ' : '') + (HC.shortDay ? HC.shortDay(day) : day); }
  function icon(d, cls) { return sv('svg', { viewBox: '0 0 24 24', class: cls || 'hc-bd-ico', 'aria-hidden': 'true', focusable: 'false' }, [sv('path', { d: d })]); }
  var ICO = { play: 'M8 5.5v13l11-6.5z', pause: 'M7 5h4v14H7zM13 5h4v14h-4z', prev: 'M15 6l-6 6 6 6', next: 'M9 6l6 6-6 6', close: 'M6 6l12 12M18 6L6 18', tap: 'M9 11V5.5a1.5 1.5 0 0 1 3 0V11m0-1.5a1.5 1.5 0 0 1 3 0V12m0-1a1.5 1.5 0 0 1 3 0v4.5c0 3-2 5-5 5h-1.5c-2 0-3.2-.8-4.3-2.3L5 14.5a1.6 1.6 0 0 1 2.5-2L9 14' };
  var FID = 0;

  /* The figure: one SVG with both views stacked (only one visible); setValues({region: severity}) lights the areas up. */
  function figure(opts) {
    opts = opts || {};
    var uid = 'hcbd' + (++FID), views = {}, reg = {}, cur = 'front', last = {};
    var svg = sv('svg', { viewBox: '0 0 ' + VIEWBOX[0] + ' ' + VIEWBOX[1], class: 'hc-bd-svg', role: opts.readonly ? 'img' : 'group', 'aria-label': opts.label || t('body.figure.aria'), 'data-view': 'front' });
    var defs = sv('defs');
    for (var s = 1; s <= 10; s++) {
      defs.appendChild(sv('radialGradient', { id: uid + '-g' + s }, [
        sv('stop', { offset: '0%', 'stop-color': sevColor(s), 'stop-opacity': '0.95' }), sv('stop', { offset: '55%', 'stop-color': sevColor(s), 'stop-opacity': '0.5' }),
        sv('stop', { offset: '100%', 'stop-color': sevColor(s), 'stop-opacity': '0' })]));
    }
    svg.appendChild(defs);
    ['front', 'back'].forEach(function (view) {
      var g = sv('g', { class: 'hc-bd-view hc-bd-v-' + view + (view === cur ? ' is-on' : ''), 'aria-hidden': view === cur ? null : 'true' });
      var lRegs = sv('g', { class: 'hc-bd-regs' }), lDet = sv('g', { class: 'hc-bd-det', 'aria-hidden': 'true' }), lGlow = sv('g', { class: 'hc-bd-glows', 'aria-hidden': 'true' });
      var lRing = sv('g', { class: 'hc-bd-rings', 'aria-hidden': 'true' }), lBadge = sv('g', { class: 'hc-bd-badges', 'aria-hidden': 'true' });
      views[view] = g;
      var keys = REGIONS.filter(function (k) { return onView(k, view); });
      var rank = function (k) { return DRAW_ORDER.indexOf(baseOf(k)); };
      keys.slice().sort(function (a, b) { return rank(a) - rank(b); }).forEach(function (k) {
        var q = geo(k, view), tf = q.mirror ? 'translate(200 0) scale(-1 1)' : null;
        var node = sv('g', { class: 'hc-bd-r', 'data-region': k, 'aria-hidden': opts.readonly ? 'true' : null });
        node.appendChild(sv('path', { class: 'hc-bd-p', d: q.d, transform: tf }));
        if (!opts.readonly) {
          node.setAttribute('role', 'button'); node.setAttribute('tabindex', '0'); node.setAttribute('aria-label', ariaRegion(k, 0)); node.setAttribute('aria-haspopup', 'dialog');
          node.addEventListener('click', function () { if (opts.onPick) { opts.onPick(k); } });
          node.addEventListener('keydown', function (ev) { if (ev.key === 'Enter' || ev.key === ' ' || ev.key === 'Spacebar') { ev.preventDefault(); if (opts.onPick) { opts.onPick(k); } } });
        }
        var ring = sv('path', { class: 'hc-bd-ring', d: q.d, transform: tf });
        node.addEventListener('focus', function () { ring.classList.add('is-focus'); });
        node.addEventListener('blur', function () { ring.classList.remove('is-focus'); });
        node.addEventListener('mouseenter', function () { ring.classList.add('is-hover'); });
        node.addEventListener('mouseleave', function () { ring.classList.remove('is-hover'); });
        lRegs.appendChild(node); lRing.appendChild(ring);
        var glow = sv('ellipse', { class: 'hc-bd-glow', cx: q.cx, cy: q.cy, rx: q.rx, ry: q.ry, visibility: 'hidden' });
        lGlow.appendChild(glow);
        var bt = sv('text', { class: 'hc-bd-bn', x: q.cx, y: q.cy + 3.4, 'text-anchor': 'middle' });
        var badge = sv('g', { class: 'hc-bd-badge', visibility: 'hidden' }, [sv('circle', { class: 'hc-bd-bc', cx: q.cx, cy: q.cy, r: 8 }), bt]);
        lBadge.appendChild(badge);
        (reg[k] = reg[k] || {})[view] = { node: node, ring: ring, glow: glow, badge: badge, bt: bt };
      });
      if (view === 'front') {
        lDet.appendChild(sv('path', { class: 'hc-bd-line', d: 'M84 100 Q92 104 100 102 Q108 104 116 100' }));
        lDet.appendChild(sv('circle', { class: 'hc-bd-dot', cx: 100, cy: 199, r: 1.7 }));
      } else {
        lDet.appendChild(sv('path', { class: 'hc-bd-line hc-bd-spine', d: 'M100 94 L100 220' }));
      }
      // which side is which: L / R of the person, not of the screen
      var leftSide = view === 'front' ? 'r' : 'l';
      lDet.appendChild(sv('text', { class: 'hc-bd-side', x: 22, y: 26, 'text-anchor': 'middle' }, [])).textContent = t('body.side.' + leftSide + '_short');
      lDet.appendChild(sv('text', { class: 'hc-bd-side', x: 178, y: 26, 'text-anchor': 'middle' }, [])).textContent = t('body.side.' + (leftSide === 'l' ? 'r' : 'l') + '_short');
      [lRegs, lDet, lGlow, lRing, lBadge].forEach(function (l) { g.appendChild(l); });
      svg.appendChild(g);
    });

    function setValues(map) {
      REGIONS.forEach(function (k) {
        var sev = Math.round((map && map[k]) || 0);
        if (last[k] === sev) { return; }
        last[k] = sev;
        var col = sev > 0 ? sevColor(sev) : null;
        ['front', 'back'].forEach(function (view) {
          var r = reg[k] && reg[k][view];
          if (!r) { return; }
          if (col) {
            r.node.style.setProperty('--c', col); r.node.classList.add('is-hot');
            var q = geo(k, view), sc = 0.8 + 0.04 * sev;
            r.glow.setAttribute('fill', 'url(#' + uid + '-g' + clamp(sev, 1, 10) + ')'); r.glow.setAttribute('rx', (q.rx * sc).toFixed(1)); r.glow.setAttribute('ry', (q.ry * sc).toFixed(1));
            r.glow.style.opacity = String(sevAlpha(sev)); r.glow.setAttribute('visibility', 'visible');
            r.glow.setAttribute('class', 'hc-bd-glow' + (sev >= 7 ? ' hc-bd-hi' : ''));
            r.bt.textContent = String(sev); r.badge.setAttribute('visibility', 'visible'); r.badge.style.setProperty('--c', col);
          } else {
            r.node.style.removeProperty('--c'); r.node.classList.remove('is-hot');
            r.glow.setAttribute('visibility', 'hidden'); r.glow.setAttribute('class', 'hc-bd-glow'); r.badge.setAttribute('visibility', 'hidden');
          }
          if (!opts.readonly) { r.node.setAttribute('aria-label', ariaRegion(k, sev)); }
        });
      });
    }
    function setView(v) {
      if (v === cur) { return; }
      cur = v; svg.setAttribute('data-view', v);
      ['front', 'back'].forEach(function (x) {
        views[x].classList.toggle('is-on', x === v);
        if (x === v) { views[x].removeAttribute('aria-hidden'); } else { views[x].setAttribute('aria-hidden', 'true'); }
      });
    }
    function setSelected(k) {
      Object.keys(reg).forEach(function (key) { ['front', 'back'].forEach(function (v) { if (reg[key][v]) { reg[key][v].ring.classList.toggle('is-sel', key === k); reg[key][v].node.classList.toggle('is-sel', key === k); } }); });
    }
    function focusRegion(k) { var r = reg[k] && reg[k][cur]; if (r) { r.node.focus(); } }
    return { el: svg, setValues: setValues, setView: setView, getView: function () { return cur; }, setSelected: setSelected, focusRegion: focusRegion, reg: reg };
  }

  /* a tiny silhouette for the Today card */
  function miniBody() {
    var svg = sv('svg', { viewBox: '40 4 120 466', class: 'hc-bd-mini', 'aria-hidden': 'true', focusable: 'false' });
    REGIONS.filter(function (k) { return onView(k, 'front'); }).sort(function (a, b) { return DRAW_ORDER.indexOf(baseOf(a)) - DRAW_ORDER.indexOf(baseOf(b)); }).forEach(function (k) {
      var q = geo(k, 'front'); svg.appendChild(sv('path', { class: 'hc-bd-p', d: q.d, transform: q.mirror ? 'translate(200 0) scale(-1 1)' : null }));
    });
    return svg;
  }

  /* ====================================================== small UI pieces ====================================================== */
  function segmented(label, items, current, onPick, cls) {
    var wrap = h('div', { class: 'hc-seg hc-bd-seg ' + (cls || ''), role: 'group', 'aria-label': label });
    items.forEach(function (it) {
      var b = h('button', { type: 'button', class: 'hc-seg-b', 'aria-pressed': it.id === current ? 'true' : 'false', text: it.label });
      b.addEventListener('click', function () {
        Array.prototype.forEach.call(wrap.children, function (x) { x.setAttribute('aria-pressed', 'false'); });
        b.setAttribute('aria-pressed', 'true'); onPick(it.id);
      });
      wrap.appendChild(b);
    });
    return wrap;
  }
  function setSegmented(wrap, id, items) { Array.prototype.forEach.call(wrap.children, function (b, i) { b.setAttribute('aria-pressed', items[i].id === id ? 'true' : 'false'); }); }
  function errMsg(ui, e) { return ui && ui.errText ? ui.errText(e) : String((e && e.code) || e); }
  function card(cls, kids) { return h('section', { class: 'hc-card hc-bd-card ' + cls }, kids); }
  function sevBar(vals, opts) { // mini bar chart: array of {day, sev}
    opts = opts || {};
    var n = vals.length, W = 300, H = 56, gap = 2, bw = (W - gap * (n - 1)) / n;
    var svg = sv('svg', { viewBox: '0 0 ' + W + ' ' + H, class: 'hc-bd-hist', preserveAspectRatio: 'none', role: 'img', 'aria-label': opts.label || '' });
    vals.forEach(function (v, i) {
      var x = (i * (bw + gap)).toFixed(2);
      if (v.sev && v.sev > 0) {
        var bh = 6 + v.sev / 10 * (H - 10);
        svg.appendChild(sv('rect', { x: x, y: (H - bh).toFixed(1), width: bw.toFixed(2), height: bh.toFixed(1), rx: 1.5, fill: sevColor(v.sev), class: 'hc-bd-hb' }, [sv('title', {})])).firstChild.textContent = t('body.history.bar', { day: dayLabel(v.day), n: v.sev });
      } else if (v.sev === 0) {
        svg.appendChild(sv('rect', { x: x, y: H - 5, width: bw.toFixed(2), height: 4, rx: 1.5, class: 'hc-bd-hb-over' }, [sv('title', {})])).firstChild.textContent = t('body.history.over', { day: dayLabel(v.day) });
      } else {
        svg.appendChild(sv('rect', { x: x, y: H - 2, width: bw.toFixed(2), height: 2, rx: 1, class: 'hc-bd-hb-none' }));
      }
    });
    return svg;
  }

  /* ====================================================== the report (also used by the share page) ====================================================== */
  function reportBody(rep, ui) {
    var host = h('article', { class: 'hc-bd-report' });
    host.appendChild(h('h2', { text: t('body.report.title') }));
    host.appendChild(h('p', { class: 'hc-muted', text: t('body.report.period', { from: HC.day(rep.from), to: HC.day(rep.to) }) }));
    var regs = rep.regions || [];
    if (!regs.length) { host.appendChild(h('p', { text: t('body.report.empty') })); } else {
      var head = h('tr', {}, [['region', 'body.report.col.region'], ['days', 'body.report.col.days'], ['avg', 'body.report.col.avg'], ['peak', 'body.report.col.peak'], ['span', 'body.report.col.span'], ['state', 'body.report.col.state']].map(function (c) { return h('th', { scope: 'col', text: t(c[1]) }); }));
      var rows = regs.map(function (r) {
        var st = [r.ongoing ? t('body.report.ongoing') : t('body.report.ended')], tk = trendKey(r.trend); if (tk) { st.push(t(tk)); }
        var cells = [[r.region, regionLabel(r.region), 'body.report.col.region'], [null, String(r.days), 'body.report.col.days'], [null, HC.num(r.avg, 1), 'body.report.col.avg'], [null, r.peak + '/10', 'body.report.col.peak'],
          [null, HC.shortDay(r.first) + ' – ' + HC.shortDay(r.last), 'body.report.col.span'], [null, st.join(' · '), 'body.report.col.state']];
        return h('tr', {}, cells.map(function (c, i) { return h(i === 0 ? 'th' : 'td', { scope: i === 0 ? 'row' : null, 'data-l': t(c[2]), text: c[1] }); }));
      });
      host.appendChild(h('div', { class: 'hc-bd-tablewrap' }, [h('table', { class: 'hc-table hc-bd-table' }, [h('thead', {}, [head]), h('tbody', {}, rows)])]));
    }
    var tr = rep.triggers || {}, it = tr.ready ? usableItems(tr.items, 4) : [];
    host.appendChild(h('h3', { text: t('body.report.patterns') }));
    if (it.length) {
      host.appendChild(h('ul', { class: 'hc-bd-rtrig' }, it.map(function (x) { return h('li', { text: triggerText(x) }); })));
      host.appendChild(h('p', { class: 'hc-muted hc-small', text: t('body.trig.fixed') }));
    } else { host.appendChild(h('p', { class: 'hc-muted', text: t('body.report.no_patterns') })); }
    host.appendChild(h('p', { class: 'hc-disclaimer', text: t(rep.disclaimer_key || 'body.report.disclaimer') }));
    return host;
  }
  /* section of the shared page / printed report (scope "symptoms") */
  B.reportSection = function (rep) {
    if (!rep || !rep.regions) { return null; }
    return reportBody(rep);
  };

  /* ====================================================== Today card ====================================================== */
  B.todayCard = function (ui) {
    var chips = h('div', { class: 'hc-bd-chips' });
    function fill(regions) {
      HC.clear(chips);
      regions.forEach(function (r) {
        var b = h('button', { type: 'button', class: 'hc-chip hc-bd-chip', text: regionLabel(r) });
        b.addEventListener('click', function () { B.pending = r; root.location.hash = '#body'; });
        chips.appendChild(b);
      });
    }
    fill(DEFAULT_CHIPS);
    var host = card('hc-bd-todaycard', [h('div', { class: 'hc-bd-todayrow' }, [miniBody(),
      h('div', { class: 'hc-bd-todaytext' }, [h('h2', { text: t('body.today.title') }), h('p', { class: 'hc-muted', text: t('body.today.text') }), chips,
        h('a', { class: 'hc-bd-open', href: '#body', text: t('body.today.open') + ' ›' })])])]);
    HC.api('GET', '/api/body', undefined, { days: 90 }).then(function (d) { fill(chipRegions(d.active)); }, function () { /* the default chips stay */ });
    return host;
  };

  /* ====================================================== the tab ====================================================== */
  B.destroy = function () {
    var S = B.S;
    if (!S) { return; }
    S.alive = false;
    stopFilm(S);
    if (S.onKey) { doc.removeEventListener('keydown', S.onKey, true); }
    if (S.onVis) { doc.removeEventListener('visibilitychange', S.onVis); }
    B.S = null;
  };

  B.view = function (main, ui) {
    B.destroy();
    var S = B.S = { alive: true, ui: ui, data: null, dm: {}, view: 'front', period: 7, sel: null, panel: null, film: null, rep: { open: false, days: 90 }, timer: 0 };
    var wrap = h('div', { class: 'hc-bd' });
    main.appendChild(wrap);
    S.wrap = wrap;
    S.onKey = function (ev) {
      if (!S.alive) { return; }
      if (ev.key === 'Escape' && S.panel) { ev.stopPropagation(); closePanel(S); }
    };
    S.onVis = function () { if (doc.hidden) { stopFilm(S); } wrap.classList.toggle('hc-bd-hidden', !!doc.hidden); };
    doc.addEventListener('keydown', S.onKey, true);
    doc.addEventListener('visibilitychange', S.onVis);
    wrap.appendChild(h('p', { class: 'hc-muted hc-bd-loading', role: 'status', text: t('body.loading') }));
    fetchOverview(S).then(function () { if (S.alive) { build(S); } }, function (e) {
      if (!S.alive) { return; }
      HC.clear(wrap).appendChild(card('', [h('h2', { text: t('body.title') }), h('p', { text: errMsg(ui, e) }), h('button', { type: 'button', class: 'hc-btn', text: t('body.retry'), onclick: function () { B.view(HC.clear(main), ui); } })]));
    });
  };

  function fetchOverview(S) {
    return HC.api('GET', '/api/body', undefined, { days: 90 }).then(function (d) { S.data = d; S.dm = dayMap(d.entries); return d; });
  }

  /* ---------- page ---------- */
  function build(S) {
    var wrap = HC.clear(S.wrap), d = S.data;
    S.flagsHost = h('div', { class: 'hc-bd-flagshost' });
    wrap.appendChild(S.flagsHost);

    /* map card */
    S.fig = figure({ onPick: function (k) { openPanel(S, k); } });
    var viewItems = [{ id: 'front', label: t('body.view.front') }, { id: 'back', label: t('body.view.back') }];
    S.viewSeg = segmented(t('body.view.group'), viewItems, S.view, function (id) { setView(S, id); }, 'hc-bd-viewseg');
    var perItems = PERIODS.map(function (p) { return { id: p, label: t(p === 1 ? 'body.period.today' : 'body.period.' + p) }; });
    S.perSeg = segmented(t('body.period.group'), perItems, S.period, function (id) { S.period = id; paintHeat(S); }, 'hc-bd-perseg');
    S.legendNote = h('p', { class: 'hc-muted hc-small hc-bd-legnote' });
    var legend = h('div', { class: 'hc-bd-legend' }, [h('span', { class: 'hc-bd-legt hc-small hc-muted', text: t('body.legend.title') }), h('span', { class: 'hc-bd-legl hc-small', text: t('body.legend.low') }),
      h('span', { class: 'hc-bd-legbar', 'aria-hidden': 'true' }), h('span', { class: 'hc-bd-legl hc-small', text: t('body.legend.high') })]);
    S.wordsHost = h('div', { class: 'hc-bd-words' });
    S.panelHost = h('div', { class: 'hc-bd-panelhost' });
    S.backdrop = h('div', { class: 'hc-bd-backdrop', hidden: true });
    S.backdrop.addEventListener('click', function () { closePanel(S); });
    S.emptyHost = h('div', { class: 'hc-bd-emptyhost' });
    var figbox = h('div', { class: 'hc-bd-figbox' }, [S.fig.el]);
    var side = h('div', { class: 'hc-bd-side-col' }, [S.panelHost, S.emptyHost, S.wordsHost, legend, S.legendNote, h('p', { class: 'hc-muted hc-small', text: t('body.side.note') })]);
    wrap.appendChild(card('hc-bd-map', [h('h2', { text: t('body.title') }), h('p', { class: 'hc-muted', text: t('body.intro') }),
      h('div', { class: 'hc-bd-controls' }, [S.viewSeg, S.perSeg]), h('div', { class: 'hc-bd-stage' }, [figbox, side])]));
    wrap.appendChild(S.backdrop);

    /* film card, trigger card, report card */
    S.filmHost = card('hc-bd-film', []); wrap.appendChild(S.filmHost);
    S.trigHost = card('hc-bd-trig', []); wrap.appendChild(S.trigHost);
    S.repHost = card('hc-bd-rep', []); wrap.appendChild(S.repHost);
    buildReportCard(S);
    paintAll(S);
    buildFilm(S);
    if (B.pending) { var r = B.pending; B.pending = null; openPanel(S, r); }
  }

  function setView(S, v) {
    S.view = v; S.fig.setView(v); setSegmented(S.viewSeg, v, [{ id: 'front' }, { id: 'back' }]);
  }

  function paintAll(S) {
    paintFlags(S); paintHeat(S); paintTriggers(S);
    if (S.rep.open) { loadReport(S); }
  }

  function paintFlags(S) {
    HC.clear(S.flagsHost);
    var fl = (S.data.flags || []).map(function (f) { return f.region; });
    var head = fl.indexOf('head') >= 0, chest = fl.indexOf('chest') >= 0;
    if (!head && !chest) { return; }
    S.flagsHost.appendChild(h('div', { class: 'hc-bd-flags', role: 'note' }, [h('p', { text: t(head && chest ? 'body.flags.both' : head ? 'body.flags.head' : 'body.flags.chest') })]));
  }

  function paintHeat(S) {
    var hm = heat(S.dm, S.data.today, S.period), vals = peakMap(hm);
    S.fig.setValues(vals);
    S.hm = hm;
    S.legendNote.textContent = t(S.period === 1 ? 'body.legend.today' : 'body.legend.peak');
    HC.clear(S.wordsHost);
    var w = wordsList(vals, 0);
    var any = (S.data.entries || []).length > 0;
    HC.clear(S.emptyHost);
    if (!any) {
      S.emptyHost.appendChild(h('div', { class: 'hc-bd-empty' }, [icon(ICO.tap, 'hc-bd-emptyico'), h('div', {}, [h('h3', { text: t('body.empty.title') }), h('p', { class: 'hc-muted', text: t('body.empty.text') })])]));
      return;
    }
    S.wordsHost.appendChild(h('h3', { text: t('body.words.title') }));
    if (!w.items.length) { S.wordsHost.appendChild(h('p', { class: 'hc-muted', text: t('body.words.none') })); return; }
    S.wordsHost.appendChild(h('ul', { class: 'hc-bd-wlist' }, w.items.map(function (x) {
      var b = h('button', { type: 'button', class: 'hc-bd-wbtn', 'aria-label': ariaRegion(x.region, x.sev) }, [
        h('span', { class: 'hc-bd-wnum', style: 'background:' + sevColor(x.sev), text: String(x.sev) }), h('span', { class: 'hc-bd-wname', text: regionLabel(x.region) }),
        h('span', { class: 'hc-bd-wsev hc-muted hc-small', text: sevWord(x.sev) })]);
      b.addEventListener('click', function () { openPanel(S, x.region); });
      return h('li', {}, [b]);
    })));
  }

  /* ---------- trigger detective ---------- */
  function paintTriggers(S) {
    var host = HC.clear(S.trigHost), tr = S.data.triggers || { ready: false, need: {}, have: {}, items: [] };
    host.appendChild(h('h2', { text: t('body.trig.title') }));
    host.appendChild(h('p', { class: 'hc-muted', text: t('body.trig.intro') }));
    if (!tr.ready) {
      var p = triggerProgress(tr), have = tr.have || {};
      host.appendChild(h('div', { class: 'hc-bd-prog' }, [
        h('div', { class: 'hc-bd-progbar', role: 'progressbar', 'aria-label': t('body.trig.progress'), 'aria-valuemin': '0', 'aria-valuemax': '100', 'aria-valuenow': String(p.pct) }, [h('i', { style: 'width:' + p.pct + '%' })]),
        h('p', { class: 'hc-bd-progtext', text: progressText(p) }),
        h('p', { class: 'hc-muted hc-small', text: t('body.trig.have', { s: have.symptom_days || 0, c: have.clean_days || 0 }) })]));
      host.appendChild(h('p', { class: 'hc-muted', text: t('body.trig.how') }));
    } else {
      var items = usableItems(tr.items, 4);
      if (!items.length) { host.appendChild(h('p', { text: t('body.trig.none') })); } else {
        host.appendChild(h('ul', { class: 'hc-bd-trlist' }, items.map(function (x) {
          var a = trigCounts(x.with), c = trigCounts(x.without);
          var pw = a.b ? Math.round(100 * a.a / a.b) : 0, po = c.b ? Math.round(100 * c.a / c.b) : 0;
          var li = h('li', { class: 'hc-bd-tr' }, [h('p', { class: 'hc-bd-trtext', text: triggerText(x) }),
            h('div', { class: 'hc-bd-trbars', 'aria-hidden': 'true' }, [
              h('div', { class: 'hc-bd-trbar' }, [h('span', { class: 'hc-small', text: t('body.trig.with') }), h('i', {}, [h('b', { style: 'width:' + Math.max(2, pw) + '%' })]), h('span', { class: 'hc-small hc-num', text: a.a + '/' + a.b })]),
              h('div', { class: 'hc-bd-trbar hc-bd-trbar-o' }, [h('span', { class: 'hc-small', text: t('body.trig.without') }), h('i', {}, [h('b', { style: 'width:' + Math.max(2, po) + '%' })]), h('span', { class: 'hc-small hc-num', text: c.a + '/' + c.b })])])]);
          if (isFinite(x.lift) && x.lift >= 1.5) { li.firstChild.appendChild(h('span', { class: 'hc-bd-lift', text: ' ' + t('body.trig.times', { x: HC.num(x.lift, x.lift >= 10 ? 0 : 1) }) })); }
          return li;
        })));
      }
    }
    host.appendChild(h('p', { class: 'hc-bd-fixed', text: t('body.trig.fixed') }));
  }

  /* ---------- panel: log one area ---------- */
  function openPanel(S, region) {
    if (!S.data) { return; }
    var restore = S.panel ? S.panel.restore : doc.activeElement;
    S.sel = region; S.fig.setSelected(region);
    if (!onView(region, S.view)) { setView(S, S.view === 'front' ? 'back' : 'front'); }
    var P = S.panel = { region: region, day: S.data.today, kind: 'pain', sev: 4, note: '', entry: null, restore: restore, busy: false };
    buildPanel(S);
    prefill(S);
    S.backdrop.hidden = !isSheet();
    P.title.focus();
    if (isSheet()) { P.el.scrollTop = 0; }
  }

  function closePanel(S) {
    var P = S.panel;
    if (!P) { return; }
    S.panel = null; S.sel = null; S.fig.setSelected(null);
    HC.clear(S.panelHost); S.backdrop.hidden = true;
    if (S.sheetEl && S.sheetEl.parentNode) { S.sheetEl.parentNode.removeChild(S.sheetEl); } S.sheetEl = null;
    var el = P.restore;
    if (el && el.isConnected && el.focus && el !== doc.body) { el.focus(); } else { S.fig.focusRegion(P.region); }
  }

  function buildPanel(S) {
    var P = S.panel, region = P.region, ui = S.ui;
    var title = h('h3', { class: 'hc-bd-ptitle', tabindex: '-1', text: regionLabel(region) });
    var closeBtn = h('button', { type: 'button', class: 'hc-btn hc-bd-pclose', 'aria-label': t('body.close'), title: t('body.close') }, [icon(ICO.close)]);
    closeBtn.addEventListener('click', function () { closePanel(S); });
    var ongoing = h('p', { class: 'hc-muted hc-small hc-bd-ongoing' });
    /* type */
    var kindWrap = h('div', { class: 'hc-bd-kinds', role: 'radiogroup', 'aria-label': t('body.kind.group') });
    var kindBtns = KINDS.map(function (k) {
      var b = h('button', { type: 'button', class: 'hc-chip hc-bd-kind', role: 'radio', 'aria-checked': 'false', text: t('body.kind.' + k) });
      b.addEventListener('click', function () { P.kind = k; syncKinds(); });
      kindWrap.appendChild(b); return b;
    });
    function syncKinds() { kindBtns.forEach(function (b, i) { var on = KINDS[i] === P.kind; b.setAttribute('aria-checked', on ? 'true' : 'false'); b.classList.toggle('hc-chip-on', on); b.tabIndex = on ? 0 : -1; }); }
    kindWrap.addEventListener('keydown', function (ev) {
      var i = KINDS.indexOf(P.kind), d = ev.key === 'ArrowRight' || ev.key === 'ArrowDown' ? 1 : ev.key === 'ArrowLeft' || ev.key === 'ArrowUp' ? -1 : 0;
      if (!d) { return; }
      ev.preventDefault(); P.kind = KINDS[(i + d + KINDS.length) % KINDS.length]; syncKinds(); kindBtns[KINDS.indexOf(P.kind)].focus();
    });
    /* strength */
    var big = h('div', { class: 'hc-bd-bignum', 'aria-hidden': 'true' });
    var bandTxt = h('div', { class: 'hc-bd-band', 'aria-live': 'polite' });
    var range = h('input', { type: 'range', class: 'hc-bd-range', min: 1, max: 10, step: 1, value: P.sev, 'aria-label': t('body.sev.slider') });
    var numRow = h('div', { class: 'hc-bd-nums', role: 'group', 'aria-label': t('body.sev.label') });
    var numBtns = [];
    for (var i = 1; i <= 10; i++) {
      (function (n) {
        var b = h('button', { type: 'button', class: 'hc-bd-numb', text: String(n), 'aria-label': t('body.sev.of', { n: n }), 'aria-pressed': 'false' });
        b.style.setProperty('--c', sevColor(n)); b.addEventListener('click', function () { P.sev = n; syncSev(); });
        numBtns.push(b); numRow.appendChild(b);
      }(i));
    }
    function syncSev() {
      range.value = String(P.sev); big.textContent = String(P.sev); bandTxt.textContent = sevWord(P.sev);
      P.el.style.setProperty('--sc', sevColor(P.sev));
      numBtns.forEach(function (b, k) { b.setAttribute('aria-pressed', k + 1 === P.sev ? 'true' : 'false'); });
    }
    range.addEventListener('input', function () { P.sev = parseInt(range.value, 10); syncSev(); });
    /* note + day */
    var note = h('textarea', { class: 'hc-bd-note', rows: 2, maxlength: 200, placeholder: t('body.note.ph'), 'aria-label': t('body.note.label') });
    note.addEventListener('input', function () { P.note = note.value; });
    var daySel = h('select', { class: 'hc-bd-day', 'aria-label': t('body.day.label') });
    dayOptions(S.data.today, 14).forEach(function (dd, k) {
      daySel.appendChild(h('option', { value: dd, text: k === 0 ? t('body.day.today') + ' · ' + HC.shortDay(dd) : k === 1 ? t('body.day.yesterday') + ' · ' + HC.shortDay(dd) : dayLabel(dd) }));
    });
    daySel.addEventListener('change', function () { P.day = daySel.value; prefill(S); });
    var err = h('p', { class: 'hc-bd-err', role: 'alert', hidden: true });
    var saveBtn = h('button', { type: 'button', class: 'hc-btn hc-btn-primary', text: t('body.save') });
    var pastBtn = h('button', { type: 'button', class: 'hc-btn', text: t('body.past') });
    var delBtn = h('button', { type: 'button', class: 'hc-btn hc-btn-danger', text: t('body.delete') });
    saveBtn.addEventListener('click', function () { submit(S, P.sev, 'body.saved'); });
    pastBtn.addEventListener('click', function () { submit(S, 0, 'body.marked'); });
    delBtn.addEventListener('click', function () { remove(S); });
    var hist = h('div', { class: 'hc-bd-histbox' });
    var el = h('div', { class: 'hc-bd-panel', role: 'dialog', 'aria-modal': isSheet() ? 'true' : 'false', 'aria-label': t('body.panel.aria', { region: regionLabel(region) }) }, [
      h('div', { class: 'hc-bd-phead' }, [title, closeBtn]), ongoing,
      h('div', { class: 'hc-bd-field' }, [h('div', { class: 'hc-bd-lab', text: t('body.kind.group') }), kindWrap]),
      h('div', { class: 'hc-bd-field' }, [h('div', { class: 'hc-bd-lab', text: t('body.sev.label') }), h('div', { class: 'hc-bd-sevrow' }, [big, h('div', { class: 'hc-bd-sevcol' }, [bandTxt, range])]),
        h('div', { class: 'hc-bd-scale hc-small hc-muted', 'aria-hidden': 'true' }, [h('span', { text: t('body.sev.min') }), h('span', { text: t('body.sev.max') })]), numRow]),
      h('div', { class: 'hc-bd-field hc-bd-two' }, [h('label', {}, [h('span', { class: 'hc-bd-lab', text: t('body.day.label') }), daySel]), h('label', {}, [h('span', { class: 'hc-bd-lab', text: t('body.note.label') }), note])]),
      err, h('div', { class: 'hc-bd-actions' }, [saveBtn, pastBtn, delBtn]),
      hist]);
    el.addEventListener('keydown', function (ev) {
      if (ev.key !== 'Tab' || !isSheet()) { return; }
      var f = Array.prototype.filter.call(el.querySelectorAll('button, input, select, textarea, [tabindex="0"]'), function (x) { return !x.disabled && x.offsetParent !== null; });
      if (!f.length) { return; }
      var first = f[0], lastEl = f[f.length - 1];
      if (ev.shiftKey && (doc.activeElement === first || doc.activeElement === title)) { ev.preventDefault(); lastEl.focus(); } else if (!ev.shiftKey && doc.activeElement === lastEl) { ev.preventDefault(); first.focus(); }
    });
    Object.assign(P, { el: el, title: title, kindBtns: kindBtns, syncKinds: syncKinds, syncSev: syncSev, note: '', noteEl: note, daySel: daySel, err: err, saveBtn: saveBtn, pastBtn: pastBtn, delBtn: delBtn, hist: hist, ongoing: ongoing });
    HC.clear(S.panelHost);
    if (S.sheetEl && S.sheetEl.parentNode) { S.sheetEl.parentNode.removeChild(S.sheetEl); }
    // a phone shows it as a bottom sheet: it must sit outside the animated cards, which would otherwise become the frame of a fixed element
    if (isSheet()) { S.sheetEl = el; S.wrap.appendChild(el); } else { S.sheetEl = null; S.panelHost.appendChild(el); }
  }

  /* fill the form from what is already logged for that day and area */
  function prefill(S) {
    var P = S.panel; if (!P) { return; }
    var e = S.dm[P.day] && S.dm[P.day][P.region];
    P.entry = e || null;
    if (e) { P.kind = e.kind; P.sev = e.sev > 0 ? e.sev : 4; P.note = e.note || ''; } else {
      P.sev = 4; P.note = '';
      var latest = null; // same type as the most recent entry of this area
      (S.data.entries || []).forEach(function (x) { if (x.region === P.region && (!latest || x.day > latest.day || (x.day === latest.day && x.id > latest.id))) { latest = x; } });
      P.kind = latest && KINDS.indexOf(latest.kind) >= 0 ? latest.kind : 'pain';
    }
    P.daySel.value = P.day; P.noteEl.value = P.note;
    P.syncKinds(); P.syncSev();
    var act = (S.data.active || []).filter(function (a) { return a.region === P.region; })[0];
    P.ongoing.textContent = act ? t('body.panel.ongoing', { day: HC.day(act.since), n: act.days }) : '';
    P.ongoing.hidden = !act;
    P.delBtn.hidden = !e;
    P.pastBtn.hidden = !(act || (e && e.sev > 0));
    P.err.hidden = true;
    var bars = historyBars(S.dm, P.region, S.data.today, 30), n = bars.filter(function (b) { return b.sev > 0; }), peak = n.reduce(function (m, b) { return Math.max(m, b.sev); }, 0);
    HC.clear(P.hist).appendChild(h('div', { class: 'hc-bd-lab', text: t('body.history.title') }));
    if (!n.length && !bars.some(function (b) { return b.sev === 0; })) { P.hist.appendChild(h('p', { class: 'hc-muted hc-small', text: t('body.history.none') })); } else {
      P.hist.appendChild(sevBar(bars, { label: t('body.history.aria', { n: n.length, p: peak }) }));
      P.hist.appendChild(h('div', { class: 'hc-bd-histaxis hc-small hc-muted', 'aria-hidden': 'true' }, [h('span', { text: HC.shortDay(bars[0].day) }), h('span', { text: HC.shortDay(bars[bars.length - 1].day) })]));
    }
  }

  function showErr(S, e) {
    var P = S.panel; if (!P) { return; }
    var known = e && ['day', 'region', 'kind', 'severity', 'note'].indexOf(e.code) >= 0;
    P.err.textContent = known ? t('body.bad.' + e.code) : errMsg(S.ui, e); P.err.hidden = false;
  }
  function busy(P, on) { P.busy = on; [P.saveBtn, P.pastBtn, P.delBtn].forEach(function (b) { b.disabled = on; }); }

  function submit(S, sev, okKey) {
    var P = S.panel; if (!P || P.busy) { return; }
    var body = { region: P.region, kind: P.kind, severity: sev };
    if (P.day !== S.data.today) { body.day = P.day; }
    var note = (P.noteEl.value || '').trim();
    if (note) { body.note = note.slice(0, 200); }
    busy(P, true); P.err.hidden = true;
    HC.api('POST', '/api/body', body).then(function () {
      if (!S.alive) { return; }
      if (S.ui && S.ui.toast) { S.ui.toast(t(okKey)); }
      closePanel(S);
      return refreshAfterChange(S);
    }, function (e) { if (S.alive && S.panel === P) { busy(P, false); showErr(S, e); } });
  }
  function remove(S) {
    var P = S.panel; if (!P || P.busy || !P.entry) { return; }
    busy(P, true);
    HC.api('DELETE', '/api/body/' + encodeURIComponent(P.entry.id)).then(function () {
      if (!S.alive) { return; }
      if (S.ui && S.ui.toast) { S.ui.toast(t('body.deleted')); }
      closePanel(S);
      return refreshAfterChange(S);
    }, function (e) { if (S.alive && S.panel === P) { busy(P, false); showErr(S, e); } });
  }
  function refreshAfterChange(S) {
    return fetchOverview(S).then(function () { if (S.alive) { paintAll(S); reloadFilm(S); } }, function (e) { if (S.alive && S.ui && S.ui.toast) { S.ui.toast(errMsg(S.ui, e), true); } });
  }

  /* ====================================================== film of the body ====================================================== */
  function stopFilm(S) {
    var F = S && S.film;
    if (!F) { return; }
    F.playing = false;
    if (F.timer) { root.clearTimeout(F.timer); F.timer = 0; }
    setPlayBtn(F);
  }
  function setPlayBtn(F) {
    if (!F || !F.playBtn) { return; }
    var on = F.playing, lab = on ? t('body.film.pause') : t('body.film.play');
    F.playBtn.setAttribute('aria-label', lab); F.playBtn.setAttribute('title', lab); F.playBtn.setAttribute('aria-pressed', on ? 'true' : 'false');
    HC.clear(F.playBtn).appendChild(icon(on ? ICO.pause : ICO.play));
  }
  function loadFilm(S, n) { return HC.api('GET', '/api/body/film', undefined, { days: n }); }
  function buildFilm(S) {
    S.film = { range: 90, speed: 2, idx: 0, playing: false, timer: 0, data: null, days: [] };
    var host = HC.clear(S.filmHost);
    host.appendChild(h('h2', { text: t('body.film.title') }));
    host.appendChild(h('p', { class: 'hc-muted', text: t('body.film.intro') }));
    S.filmBody = h('div', { class: 'hc-bd-filmbody' }, [h('p', { class: 'hc-muted', role: 'status', text: t('body.film.loading') })]);
    host.appendChild(S.filmBody);
    loadFilm(S, S.film.range).then(function (d) { if (S.alive) { S.film.data = d; drawFilm(S, false); } }, function (e) { if (S.alive) { filmError(S, e); } });
  }
  function filmError(S, e) {
    HC.clear(S.filmBody).appendChild(h('p', { text: errMsg(S.ui, e) }));
    S.filmBody.appendChild(h('button', { type: 'button', class: 'hc-btn', text: t('body.retry'), onclick: function () { buildFilm(S); } }));
  }
  function reloadFilm(S) {
    var F = S.film; if (!F || !F.els) { return; }
    var keep = F.idx;
    stopFilm(S);
    loadFilm(S, F.range).then(function (d) { if (S.alive && S.film === F) { F.data = d; drawFilm(S, false, keep); } }, function () { /* keep the old film */ });
  }

  function drawFilm(S, autoplay, keepIdx) {
    var F = S.film, d = F.data, days = filmDays(d, F.range), n = days.length;
    F.days = days;
    var body = HC.clear(S.filmBody);
    F.els = null;
    F.rangeSeg = null;
    var rangeItems = RANGES.map(function (r) { return { id: r, label: t('body.film.r' + r) }; });
    F.rangeSeg = segmented(t('body.film.range'), rangeItems, F.range, function (id) {
      stopFilm(S); F.range = id; HC.clear(S.filmBody).appendChild(h('p', { class: 'hc-muted', role: 'status', text: t('body.film.loading') }));
      loadFilm(S, id).then(function (dd) { if (S.alive && S.film === F) { F.data = dd; F.idx = 0; drawFilm(S, true); } }, function (e) { if (S.alive) { filmError(S, e); } });
    }, 'hc-bd-rangeseg');
    var st = filmStats({ days: days });
    if (!n || !st.k) {
      body.appendChild(h('div', { class: 'hc-bd-filmtop' }, [F.rangeSeg]));
      body.appendChild(h('p', { class: 'hc-muted hc-bd-filmempty', text: t('body.film.empty') }));
      return;
    }
    // front and back side by side, so a lit area is never on the side you do not see
    var fig = figure({ readonly: true, label: t('body.film.title') }), figB = figure({ readonly: true, label: t('body.view.back') });
    figB.setView('back'); figB.el.setAttribute('aria-hidden', 'true');
    F.fig = fig;
    var dateEl = h('div', { class: 'hc-bd-fdate' });
    var capEl = h('p', { class: 'hc-bd-fcap' });
    var sr = h('p', { class: 'hc-sr', role: 'status', 'aria-live': 'polite' });
    /* ribbon */
    var Wd = 600, Hh = 56, gap = n > 120 ? 0.35 : 2, bw = (Wd - gap * (n - 1)) / n;
    var tl = sv('svg', { viewBox: '0 0 ' + Wd + ' ' + Hh, class: 'hc-bd-tl', preserveAspectRatio: 'none', 'aria-hidden': 'true' });
    days.forEach(function (x, i) {
      var m = filmMax(x), bh = m ? 8 + m / 10 * (Hh - 12) : 3;
      tl.appendChild(sv('rect', { x: (i * (bw + gap)).toFixed(2), y: (Hh - bh).toFixed(1), width: bw.toFixed(2), height: bh.toFixed(1), class: m ? 'hc-bd-tlb' : 'hc-bd-tlb hc-bd-tlb-none', fill: m ? sevColor(m) : null }));
    });
    var veil = sv('rect', { x: 0, y: 0, width: 0, height: Hh, class: 'hc-bd-veil' });
    var headLn = sv('line', { x1: 0, y1: 0, x2: 0, y2: Hh, class: 'hc-bd-head', 'vector-effect': 'non-scaling-stroke' });
    tl.appendChild(veil); tl.appendChild(headLn);
    var ribbon = h('div', { class: 'hc-bd-ribbon', role: 'presentation' }, [tl]);
    var slider = h('input', { type: 'range', class: 'hc-bd-fslider', min: 0, max: n - 1, step: 1, value: 0, 'aria-label': t('body.film.slider') });
    var axis = h('div', { class: 'hc-bd-faxis hc-muted hc-small' }, [h('span', { text: HC.shortDay(days[0].day) }), h('span', { text: t('body.film.hint') }), h('span', { text: HC.shortDay(days[n - 1].day) })]);
    /* controls */
    function ib(label, ico, fn, cls) { var b = h('button', { type: 'button', class: 'hc-btn hc-bd-ib' + (cls ? ' ' + cls : ''), 'aria-label': label, title: label }, [icon(ico)]); b.addEventListener('click', fn); return b; }
    var playBtn = ib(t('body.film.play'), ICO.play, function () { setPlaying(S, !F.playing); }, 'hc-bd-play');
    var speedSeg = segmented(t('body.film.speed'), [1, 2, 3, 4].map(function (k) { return { id: k, label: k + '×' }; }), F.speed, function (id) { F.speed = id; }, 'hc-bd-speedseg');
    Array.prototype.forEach.call(speedSeg.children, function (b, i) { b.setAttribute('aria-label', t('body.film.speed_n', { n: i + 1 })); });
    var controls = h('div', { class: 'hc-bd-fctl' }, [ib(t('body.film.prev'), ICO.prev, function () { stopFilm(S); showFrame(S, F.idx - 1); }), playBtn, ib(t('body.film.next'), ICO.next, function () { stopFilm(S); showFrame(S, F.idx + 1); })]);
    F.els = { fig: fig, figB: figB, dateEl: dateEl, capEl: capEl, sr: sr, veil: veil, head: headLn, slider: slider, playBtn: playBtn, Wd: Wd };
    F.playBtn = playBtn;
    body.appendChild(h('div', { class: 'hc-bd-filmtop' }, [F.rangeSeg]));
    body.appendChild(h('div', { class: 'hc-bd-filmstage' }, [h('div', { class: 'hc-bd-filmfig' }, [h('div', { class: 'hc-bd-pair' }, [h('div', {}, [fig.el, h('div', { class: 'hc-bd-cap hc-small hc-muted', text: t('body.view.front') })]), h('div', {}, [figB.el, h('div', { class: 'hc-bd-cap hc-small hc-muted', text: t('body.view.back') })])])]), h('div', { class: 'hc-bd-filmtext' }, [dateEl, capEl, h('p', { class: 'hc-muted hc-small', text: t('body.film.summary', { n: st.n, k: st.k }) }), sr])]));
    body.appendChild(h('div', { class: 'hc-bd-filmdeck' }, [controls, speedSeg]));
    body.appendChild(ribbon); body.appendChild(slider); body.appendChild(axis);
    /* pointer on the ribbon */
    var down = false;
    function pick(ev) { var r = ribbon.getBoundingClientRect(); showFrame(S, indexFromX(ev.clientX, r.left, r.width, n)); }
    ribbon.addEventListener('pointerdown', function (ev) { down = true; stopFilm(S); if (ribbon.setPointerCapture) { try { ribbon.setPointerCapture(ev.pointerId); } catch (e) { /* ignore */ } } pick(ev); ev.preventDefault(); });
    ribbon.addEventListener('pointermove', function (ev) { if (down) { pick(ev); } });
    var up = function () { down = false; };
    ribbon.addEventListener('pointerup', up); ribbon.addEventListener('pointercancel', up);
    slider.addEventListener('input', function () { stopFilm(S); showFrame(S, parseInt(slider.value, 10)); });
    /* arrow keys step through the days anywhere in the film card (the slider does it natively) */
    S.filmHost.onkeydown = function (ev) {
      if (!S.alive || (ev.key !== 'ArrowLeft' && ev.key !== 'ArrowRight')) { return; }
      var tag = ev.target && ev.target.tagName;
      if (tag === 'INPUT' || tag === 'SELECT' || tag === 'TEXTAREA') { return; }
      ev.preventDefault(); stopFilm(S); showFrame(S, F.idx + (ev.key === 'ArrowRight' ? 1 : -1));
    };
    setPlayBtn(F);
    showFrame(S, clamp(keepIdx === undefined ? F.idx : keepIdx, 0, n - 1));
    if (autoplay) { setPlaying(S, true); }
  }

  function showFrame(S, i) {
    var F = S.film; if (!F || !F.els) { return; }
    var n = F.days.length; i = clamp(i, 0, n - 1); F.idx = i;
    var day = F.days[i], E = F.els, vals = day.regions || {};
    E.fig.setValues(vals); E.figB.setValues(vals);
    E.dateEl.textContent = dayLabel(day.day);
    var w = wordsList(vals, 4), txt = w.items.length ? captionText(w) : t('body.film.nothing');
    E.capEl.textContent = txt; E.capEl.classList.toggle('is-empty', !w.items.length);
    var x = (i + 0.5) / n * E.Wd;
    E.head.setAttribute('x1', x.toFixed(2)); E.head.setAttribute('x2', x.toFixed(2));
    E.veil.setAttribute('x', x.toFixed(2)); E.veil.setAttribute('width', Math.max(0, E.Wd - x).toFixed(2));
    if (String(i) !== E.slider.value) { E.slider.value = String(i); }
    if (!F.playing) { E.sr.textContent = t('body.film.sr', { day: dayLabel(day.day), words: txt }); }
  }

  function setPlaying(S, on) {
    var F = S.film; if (!F || !F.els) { return; }
    var n = F.days.length;
    if (F.timer) { root.clearTimeout(F.timer); F.timer = 0; }
    F.playing = false;
    if (!on) { setPlayBtn(F); showFrame(S, F.idx); return; }
    if (F.idx >= n - 1) { showFrame(S, 0); }
    F.playing = true; setPlayBtn(F);
    (function tick() {
      F.timer = root.setTimeout(function () {
        if (!S.alive || !F.playing || !S.filmHost.isConnected) { stopFilm(S); return; }
        var nx = filmNext(F.idx, n);
        showFrame(S, nx.i);
        if (nx.end) { stopFilm(S); showFrame(S, nx.i); return; }
        tick();
      }, FILM_MS[F.speed] || FILM_MS[2]);
    }());
  }

  /* ====================================================== summary for the doctor ====================================================== */
  function buildReportCard(S) {
    var host = HC.clear(S.repHost);
    S.repBody = h('div', { class: 'hc-bd-repbody', hidden: true });
    var toggle = h('button', { type: 'button', class: 'hc-btn hc-bd-repbtn', 'aria-expanded': 'false', text: t('body.report.btn') });
    toggle.addEventListener('click', function () {
      S.rep.open = !S.rep.open;
      toggle.setAttribute('aria-expanded', S.rep.open ? 'true' : 'false'); S.repBody.hidden = !S.rep.open;
      S.wrap.classList.toggle('hc-bd-rep-open', S.rep.open);
      if (S.rep.open) { loadReport(S); }
    });
    S.repToggle = toggle;
    host.appendChild(h('div', { class: 'hc-bd-repbar hc-noprint' }, [toggle]));
    host.appendChild(S.repBody);
  }
  function loadReport(S) {
    var box = HC.clear(S.repBody), days = S.rep.days;
    var items = RANGES.map(function (r) { return { id: r, label: t('body.film.r' + r) }; });
    var seg = segmented(t('body.report.range'), items, days, function (id) { S.rep.days = id; loadReport(S); }, 'hc-bd-repseg hc-noprint');
    box.appendChild(seg);
    var out = h('div', { class: 'hc-bd-repout' }, [h('p', { class: 'hc-muted', role: 'status', text: t('body.report.loading') })]);
    box.appendChild(out);
    HC.api('GET', '/api/body/report', undefined, { days: days }).then(function (rep) {
      if (!S.alive || S.rep.days !== days) { return; }
      var art = reportBody(rep, S.ui);
      var copy = h('button', { type: 'button', class: 'hc-btn', text: t('body.report.copy') });
      copy.addEventListener('click', function () {
        var txt = reportText(rep), done = function () { copy.textContent = t('body.report.copied'); root.setTimeout(function () { copy.textContent = t('body.report.copy'); }, 1800); };
        if (root.navigator && root.navigator.clipboard && root.navigator.clipboard.writeText) { root.navigator.clipboard.writeText(txt).then(done, function () { /* clipboard blocked */ }); }
      });
      var prn = h('button', { type: 'button', class: 'hc-btn hc-btn-primary', text: t('body.report.print'), onclick: function () { root.print(); } });
      HC.clear(out).appendChild(art);
      out.appendChild(h('div', { class: 'hc-row hc-noprint' }, [prn, copy]));
      out.appendChild(h('p', { class: 'hc-muted hc-small hc-noprint', text: t('body.report.sharehint') }));
    }, function (e) { if (S.alive) { HC.clear(out).appendChild(h('p', { text: errMsg(S.ui, e) })); } });
  }

  if (typeof module === 'object' && module.exports) { module.exports = B; }
})(typeof self !== 'undefined' ? self : this);
