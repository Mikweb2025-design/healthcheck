/* Health Check – "Blood" tab: lab results (blood work). Shows the values the server evaluated (Domain/Labs.php): latest values with range bar and
 * status, change since the previous test, trend per value with the range band, wearable averages around each test, reminders, entry form,
 * CSV import / export. Wording is neutral: status against a range, never a diagnosis. Pure helpers are exported for node tests. */
(function (root) {
  'use strict';
  var HC = root.HC, h = HC.h;
  var t = function (k, p) { return HC.i18n.t(k, p); };
  var doc = root.document;
  var B = HC.blood = { cache: null };
  var openCards = {};

  /* ---------- pure helpers ---------- */
  var ICON = { in: '✓', slight: '▲', out: '▲', unknown: '–' };
  /* status of a value -> text key, glyph (shape differs, not only colour), css class */
  B.statusMeta = function (state, dir) {
    var s = state === 'in' || state === 'slight' || state === 'out' ? state : 'unknown';
    var key = s === 'in' ? 'bl_st_in' : s === 'unknown' ? 'bl_st_unknown' : 'bl_st_' + s + '_' + (dir === 'low' ? 'low' : 'high');
    var icon = s === 'unknown' || s === 'in' ? ICON[s] : (dir === 'low' ? '▼' : '▲');
    if (s === 'out') { icon = icon + icon; }
    return { key: key, icon: icon, cls: 'hc-bl-' + s };
  };
  /* position 0..1 of a value on the axis [min, max] (kept inside the bar so the marker stays visible) */
  B.markerPos = function (v, scale) {
    if (!scale || scale[1] <= scale[0]) { return 0.5; }
    return Math.max(0.02, Math.min(0.98, (v - scale[0]) / (scale[1] - scale[0])));
  };
  /* the range zone of the bar as [from, to] in 0..1 */
  B.zone = function (low, high, scale) {
    if (!scale || scale[1] <= scale[0]) { return null; }
    var p = function (v) { return Math.max(0, Math.min(1, (v - scale[0]) / (scale[1] - scale[0]))); };
    return [low === null || low === undefined ? 0 : p(low), high === null || high === undefined ? 1 : p(high)];
  };
  B.rangeText = function (low, high, unit, dec) {
    var f = function (v) { return HC.num(v, dec === undefined ? 1 : dec); };
    if ((low === null || low === undefined) && (high === null || high === undefined)) { return ''; }
    if (low === null || low === undefined) { return t('bl_range_max', { hi: f(high), unit: unit }); }
    if (high === null || high === undefined) { return t('bl_range_min', { lo: f(low), unit: unit }); }
    return t('bl_range', { lo: f(low), hi: f(high), unit: unit });
  };
  B.refNote = function (src) { return src === 'lab' ? t('bl_ref_lab') : src === 'general' ? t('bl_ref_general') : t('bl_ref_none'); };
  B.statusText = function (p) {
    var m = B.statusMeta(p.state, p.dir);
    return t(m.key) + (p.state === 'slight' || p.state === 'out' ? ' (' + t('bl_dist', { p: HC.num(p.distancePct, 1) }) + ')' : '');
  };
  B.deltaText = function (a) {
    var d = a.delta;
    if (!d) { return t('bl_first'); }
    var base = d.dir === 'flat' ? t('bl_delta_flat', { day: HC.day(d.prevDay) }) : t('bl_delta', { d: HC.signed(d.abs, a.decimals, a.unit), p: d.pct === null ? '–' : HC.signed(d.pct, 1, '%'), day: HC.day(d.prevDay) });
    return d.toward && d.toward !== 'within' ? base + ' · ' + t('bl_delta_' + d.toward) : base;
  };
  /* unit option that matches a typed unit ("mg/dl" -> "mg/dL"), or null */
  B.matchUnit = function (units, typed) {
    var n = function (s) { return String(s || '').toLowerCase().replace(/\s+/g, '').replace(/[µμ]/g, 'u'); };
    for (var i = 0; i < units.length; i++) { if (n(units[i]) === n(typed)) { return units[i]; } }
    return null;
  };
  /* y/x geometry of the trend chart (pure: used by the chart and by tests) */
  B.trendGeometry = function (points, W, H, P) {
    var vals = [];
    points.forEach(function (p) { vals.push(p.value); if (p.low !== null && p.low !== undefined) { vals.push(p.low); } if (p.high !== null && p.high !== undefined) { vals.push(p.high); } });
    var lo = Math.min.apply(null, vals), hi = Math.max.apply(null, vals);
    if (hi === lo) { hi += 1; lo -= 1; }
    var pad = (hi - lo) * 0.12; lo = Math.max(0, lo - pad); hi += pad;
    var days = points.map(function (p) { return Date.parse(p.day + 'T12:00:00Z'); });
    var t0 = days[0], t1 = days[days.length - 1];
    var X = function (i) { return points.length === 1 || t1 === t0 ? (P.l + (W - P.l - P.r) / 2) : P.l + (days[i] - t0) / (t1 - t0) * (W - P.l - P.r); };
    var Y = function (v) { return H - P.b - (v - lo) / (hi - lo) * (H - P.t - P.b); };
    return { lo: lo, hi: hi, X: X, Y: Y };
  };

  /* ---------- trend chart with the range band and the test dates ---------- */
  function trendChart(a, o) {
    o = o || {};
    var C = HC.charts, W = 640, H = o.height || 190, P = { l: 46, r: 14, t: 12, b: 26 };
    var pts = a.points, g = B.trendGeometry(pts, W, H, P);
    var last = pts[pts.length - 1];
    var w = C.svg(W, H, 'hc-bl-trend', t('bl_trend_label', { name: a.name, n: pts.length, v: HC.num(last.value, a.decimals), unit: a.unit }));
    [0, 0.5, 1].forEach(function (f) {
      var v = g.lo + (g.hi - g.lo) * f, y = g.Y(v);
      w.appendChild(C.s('line', { x1: P.l, x2: W - P.r, y1: y, y2: y, class: f === 0 ? 'hc-grid' : 'hc-grid hc-grid-soft' }));
      w.appendChild(C.s('text', { x: P.l - 6, y: y + 4, 'text-anchor': 'end', class: 'hc-ax', text: HC.num(v, a.decimals > 1 ? 1 : a.decimals) }));
    });
    // the range band: one block per test, each with the range that applied then
    pts.forEach(function (p, i) {
      if ((p.low === null || p.low === undefined) && (p.high === null || p.high === undefined)) { return; }
      var x0 = i === 0 ? (pts.length === 1 ? P.l : g.X(0)) : (g.X(i - 1) + g.X(i)) / 2, x1 = i === pts.length - 1 ? W - P.r : (g.X(i) + g.X(i + 1)) / 2;
      if (i === 0) { x0 = P.l; }
      var yTop = p.high === null || p.high === undefined ? P.t : g.Y(p.high), yBot = p.low === null || p.low === undefined ? H - P.b : g.Y(p.low);
      w.appendChild(C.s('rect', { x: x0, y: Math.min(yTop, yBot), width: Math.max(1, x1 - x0), height: Math.abs(yBot - yTop), class: 'hc-bl-band' }, [C.s('title', { text: t('bl_band') + ': ' + B.rangeText(p.low, p.high, a.unit, a.decimals) })]));
    });
    var d = pts.map(function (p, i) { return (i ? 'L' : 'M') + g.X(i).toFixed(1) + ' ' + g.Y(p.value).toFixed(1); }).join(' ');
    if (pts.length > 1) { w.appendChild(C.s('path', { d: d, class: 'hc-bl-line' })); }
    pts.forEach(function (p, i) {
      var m = B.statusMeta(p.state, p.dir);
      w.appendChild(C.s('circle', { cx: g.X(i), cy: g.Y(p.value), r: 5, class: 'hc-bl-pt ' + m.cls }, [C.s('title', { text: HC.day(p.day) + ' · ' + HC.num(p.value, a.decimals) + ' ' + a.unit + ' · ' + t(m.key) })]));
    });
    var idxs = pts.length <= 3 ? pts.map(function (_, i) { return i; }) : [0, Math.floor((pts.length - 1) / 2), pts.length - 1];
    idxs.forEach(function (i, k) {
      w.appendChild(C.s('text', { x: g.X(i), y: H - 6, 'text-anchor': k === 0 && idxs.length > 1 ? 'start' : (k === idxs.length - 1 && idxs.length > 1 ? 'end' : 'middle'), class: 'hc-ax', text: HC.day(pts[i].day) }));
    });
    return w;
  }
  B.trendChart = trendChart;

  /* ---------- range bar with an animated marker ---------- */
  function rangeBar(a) {
    var p = a.latest, m = B.statusMeta(p.state, p.dir);
    var z = B.zone(p.low, p.high, a.scale);
    var label = t('bl_marker', { name: a.name, v: HC.num(p.value, a.decimals), unit: a.unit, st: t(m.key) });
    var dot = h('i', { class: 'hc-bl-dot ' + m.cls });
    var zone = z ? h('i', { class: 'hc-bl-zone', style: 'left:' + (z[0] * 100).toFixed(1) + '%;width:' + Math.max(1, (z[1] - z[0]) * 100).toFixed(1) + '%' }) : null;
    var bar = h('div', { class: 'hc-bl-bar', role: 'img', 'aria-label': label }, [h('div', { class: 'hc-bl-track' }, [zone, dot])]);
    var target = (B.markerPos(p.value, a.scale) * 100).toFixed(1) + '%';
    dot.style.left = z ? ((z[0] + z[1]) / 2 * 100).toFixed(1) + '%' : '50%';
    if (!z) { dot.style.display = 'none'; }
    root.requestAnimationFrame ? root.requestAnimationFrame(function () { root.requestAnimationFrame(function () { dot.style.left = target; }); }) : (dot.style.left = target);
    return bar;
  }

  function fmtNum(v, dec) { return HC.num(v, dec); }

  /* ---------- one analyte card ---------- */
  function analyteCard(a, data, ui) {
    var p = a.latest, m = B.statusMeta(p.state, p.dir);
    var big = h('span', { class: 'hc-bl-num' });
    if (HC.countUp) { HC.countUp(big, p.value, function (v) { return fmtNum(v, a.decimals); }, 900); } else { big.textContent = fmtNum(p.value, a.decimals); }
    var pinned = data.prefs.pins.indexOf(a.key) >= 0;
    var detail = h('div', { class: 'hc-bl-detail', hidden: true });
    var open = !!openCards[a.key];
    var toggle = h('button', { type: 'button', class: 'hc-btn hc-btn-small hc-bl-more', 'aria-expanded': open ? 'true' : 'false', text: t('bl_details') });
    function fill() {
      HC.clear(detail);
      detail.appendChild(a.count > 1 ? trendChart(a) : h('p', { class: 'hc-muted hc-small', text: t('bl_first') }));
      detail.appendChild(h('p', { class: 'hc-muted hc-small', text: B.refNote(p.refSource) }));
      var rows = a.points.slice().reverse().map(function (x) {
        var mm = B.statusMeta(x.state, x.dir);
        return h('tr', {}, [h('td', { text: HC.day(x.day) }), h('td', { class: 'hc-num', text: fmtNum(x.value, a.decimals) + ' ' + a.unit }), h('td', { class: 'hc-num hc-small', text: B.rangeText(x.low, x.high, a.unit, a.decimals) || '–' }),
          h('td', {}, [h('span', { class: 'hc-bl-chip ' + mm.cls }, [h('b', { 'aria-hidden': 'true', text: mm.icon }), ' ' + t(mm.key)])])]);
      });
      detail.appendChild(h('div', { class: 'hc-scroll' }, [h('table', { class: 'hc-table hc-small' }, [h('thead', {}, [h('tr', {}, [t('bl_th_date'), t('bl_th_value'), t('bl_th_range'), t('bl_th_status')].map(function (x) { return h('th', { text: x }); }))]), h('tbody', {}, rows)])]));
      var pin = h('label', { class: 'hc-check hc-small' }, [h('input', { type: 'checkbox', checked: pinned ? true : null }), h('span', { text: t('bl_pin') })]);
      pin.firstChild.addEventListener('change', function () {
        var pins = data.prefs.pins.filter(function (k) { return k !== a.key; });
        if (pin.firstChild.checked) { pins.push(a.key); }
        HC.api('PUT', '/api/labs/settings', { pins: pins }).then(function (d2) { data.prefs.pins = d2.prefs.pins; B.cache.prefs = d2.prefs; }, function (e) { ui.toast(ui.errText(e), true); });
      });
      detail.appendChild(pin);
    }
    toggle.addEventListener('click', function () {
      var on = detail.hidden; openCards[a.key] = on;
      if (on && !detail.firstChild) { fill(); }
      detail.hidden = !on; toggle.setAttribute('aria-expanded', on ? 'true' : 'false'); art.classList.toggle('hc-bl-open', on);
    });
    if (open) { fill(); detail.hidden = false; }
    var note = p.state === 'slight' || p.state === 'out' ? t('bl_dist', { p: HC.num(p.distancePct, 1) }) : '';
    var art = h('article', { class: 'hc-bl-card ' + m.cls + (open ? ' hc-bl-open' : ''), 'data-key': a.key }, [
      h('header', { class: 'hc-bl-head' }, [h('h3', { text: a.name }), h('span', { class: 'hc-bl-chip ' + m.cls, title: note }, [h('b', { 'aria-hidden': 'true', text: m.icon }), ' ' + t(m.key)])]),
      h('div', { class: 'hc-bl-val' }, [big, h('span', { class: 'hc-bl-unit', text: ' ' + a.unit })]),
      rangeBar(a),
      h('div', { class: 'hc-bl-range hc-small hc-muted', text: (B.rangeText(p.low, p.high, a.unit, a.decimals) || t('bl_st_unknown')) + (note ? ' · ' + note : '') }),
      h('div', { class: 'hc-bl-delta hc-small', text: B.deltaText(a) }),
      toggle, detail]);
    return art;
  }

  /* ---------- summary, changes, panels ---------- */
  function names(data, keys) {
    var by = {}; data.analytes.forEach(function (a) { by[a.key] = a.name; });
    return keys.map(function (k) { return by[k] || k; }).join(', ');
  }
  function summaryCard(data) {
    var total = data.analytes.length, inr = 0, counted = 0;
    data.analytes.forEach(function (a) { if (a.latest.state !== 'unknown') { counted++; if (a.latest.state === 'in') { inr++; } } });
    var nvals = 0; data.reports.forEach(function (r) { nvals += r.results.length; });
    var big = h('span', { class: 'hc-bl-sum-num' });
    HC.countUp ? HC.countUp(big, inr, function (v) { return HC.num(v, 0); }, 1000) : (big.textContent = inr);
    var kids = [h('div', { class: 'hc-bl-sum' }, [h('div', { class: 'hc-bl-sum-big' }, [big, h('span', { class: 'hc-muted', text: ' / ' + counted })]), h('div', {}, [h('strong', { text: t('bl_inrange_all', { a: inr, b: counted }) }),
      h('div', { class: 'hc-muted hc-small', text: t('bl_summary', { day: HC.day(data.lastDay), n: nvals, r: data.reports.length }) })])])];
    var tiles = h('div', { class: 'hc-bl-panels' }, data.panels.map(function (p) {
      var share = p.share === null ? 0 : p.share;
      return h('a', { class: 'hc-bl-panel', href: '#blood-' + p.panel, 'data-panel': p.panel }, [h('span', { class: 'hc-bl-panel-n', text: t('bl_panel_' + p.panel) }),
        h('span', { class: 'hc-bl-panel-bar', 'aria-hidden': 'true' }, [h('i', { style: 'width:' + Math.round(share * 100) + '%' })]), h('span', { class: 'hc-muted hc-small', text: t('bl_panel_share', { a: p.inRange, b: p.counted }) })]);
    }));
    kids.push(tiles);
    var c = data.changes, rows = [];
    [['left', 'bl_chg_left'], ['back', 'bl_chg_back'], ['better', 'bl_chg_better'], ['worse', 'bl_chg_worse'], ['new', 'bl_chg_new']].forEach(function (x) {
      if (c[x[0]].length && !(x[0] === 'new' && c.left.length + c.back.length + c.better.length + c.worse.length + c.stable === 0)) { rows.push(h('li', {}, [h('strong', { text: t(x[1]) + ': ' }), names(data, c[x[0]])])); }
    });
    if (c.stable) { rows.push(h('li', { class: 'hc-muted', text: t('bl_chg_stable', { n: c.stable }) })); }
    var anyCompare = data.analytes.some(function (a) { return a.delta; });
    kids.push(h('h3', { text: t('bl_changes_title') }));
    kids.push(anyCompare ? h('ul', { class: 'hc-list hc-small' }, rows) : h('p', { class: 'hc-muted hc-small', text: t('bl_chg_none') }));
    return kids;
  }

  function dueList(data) {
    var rows = data.due.map(function (d) {
      var txt = d.state === 'overdue' ? t('bl_due_overdue', { day: HC.day(d.dueDay) }) : d.daysLeft === 0 ? t('bl_due_today') : d.state === 'soon' ? t('bl_due_soon', { day: HC.day(d.dueDay), n: d.daysLeft }) : t('bl_due_ok', { day: HC.day(d.dueDay) });
      return h('li', { class: 'hc-bl-due hc-bl-due-' + d.state }, [h('strong', { text: t('bl_panel_' + d.panel) }), ' · ' + txt]);
    });
    return rows.length ? h('ul', { class: 'hc-list hc-small' }, rows) : h('p', { class: 'hc-muted hc-small', text: t('bl_due_off') });
  }

  function wearableCard(data) {
    var days = data.reports.map(function (r) { return r.day; }).filter(function (d, i, arr) { return arr.indexOf(d) === i; }).slice(0, 5);
    var rows = days.map(function (d) {
      var w = data.wearable[d];
      var cells = [['resting_hr', 'bl_w_resting_hr', ' bpm', 1], ['hrv', 'bl_w_hrv', ' ms', 0], ['sleep_total', 'bl_w_sleep', '', 0], ['weight', 'bl_w_weight', ' kg', 1]].map(function (m) {
        var x = w && w.metrics[m[0]];
        return h('td', { class: 'hc-num', text: x ? (m[0] === 'sleep_total' ? HC.hm(x.avg) : HC.num(x.avg, m[3]) + m[2]) : '–', title: x ? t('bl_w_days', { n: x.n }) : '' });
      });
      return h('tr', {}, [h('td', { text: HC.day(d) })].concat(cells));
    });
    return HC.ui.card(t('bl_w_title'), [h('p', { class: 'hc-muted hc-small', text: t('bl_w_note') }), h('div', { class: 'hc-scroll' }, [h('table', { class: 'hc-table hc-small hc-bl-wtable' }, [
      h('thead', {}, [h('tr', {}, [t('bl_th_date'), t('bl_w_resting_hr'), t('bl_w_hrv'), t('bl_w_sleep'), t('bl_w_weight')].map(function (x) { return h('th', { text: x }); }))]), h('tbody', {}, rows)])])], { id: 'hc-bl-wearable' });
  }

  /* ---------- settings: units, reminders, AI ---------- */
  function settingsCard(data, ui, rerender) {
    var pr = data.prefs;
    function save(body, msg) { return HC.api('PUT', '/api/labs/settings', body).then(function (d) { B.cache = d; if (msg) { ui.toast(msg); } rerender(); }, function (e) { ui.toast(ui.errText(e), true); }); }
    var seg = h('div', { class: 'hc-seg', role: 'group', 'aria-label': t('bl_units') }, [['conv', 'bl_u_conv'], ['si', 'bl_u_si']].map(function (u) {
      return h('button', { type: 'button', class: 'hc-seg-b', 'aria-pressed': pr.units === u[0] ? 'true' : 'false', text: t(u[1]), onclick: function () { save({ units: u[0] }); } });
    }));
    var rem = h('label', { class: 'hc-check' }, [h('input', { type: 'checkbox', checked: pr.remind ? true : null }), h('span', { text: t('bl_remind') })]);
    rem.firstChild.addEventListener('change', function () { save({ remind: rem.firstChild.checked }, t('saved')); });
    var seen = {}, sels = [];
    data.analytes.forEach(function (a) { if (!seen[a.panel]) { seen[a.panel] = 1; } });
    Object.keys(seen).forEach(function (pid) {
      var cur = pr.intervals[pid] === undefined ? 12 : pr.intervals[pid];
      var sel = h('select', { 'aria-label': t('bl_interval') + ': ' + t('bl_panel_' + pid) }, data.intervalChoices.map(function (n) { return h('option', { value: n, selected: n === cur ? true : null, text: n === 0 ? t('bl_int_0') : t('bl_int_n', { n: n }) }); }));
      sel.addEventListener('change', function () { var iv = Object.assign({}, pr.intervals); iv[pid] = parseInt(sel.value, 10); save({ intervals: iv }, t('saved')); });
      sels.push(h('label', { class: 'hc-field hc-bl-int' }, [h('span', { text: t('bl_panel_' + pid) }), sel]));
    });
    var ai = h('label', { class: 'hc-check' }, [h('input', { type: 'checkbox', checked: pr.ai ? true : null, disabled: pr.aiAvailable ? null : true }), h('span', { text: t('bl_ai') })]);
    ai.firstChild.addEventListener('change', function () { save({ ai: ai.firstChild.checked }, t('saved')); });
    return ui.card(t('bl_set_title'), [h('div', { class: 'hc-field' }, [h('span', { text: t('bl_units') }), seg]), rem, h('h3', { text: t('bl_due_title') }), dueList(data), h('div', { class: 'hc-bl-ints' }, sels), ai,
      pr.aiAvailable ? null : h('p', { class: 'hc-muted hc-small', text: t('bl_ai_off') })], { id: 'hc-bl-settings' });
  }

  /* ---------- entry form ---------- */
  var FIELD_ERR = { day: 'bl_bad_day', results: 'bl_bad_results', value: 'bl_bad_value', unit: 'bl_bad_unit', range: 'bl_bad_range', analyte: 'bl_bad_analyte', too_many: 'bl_bad_too_many' };
  B.fieldError = function (e, catalogue) {
    var f = e && e.data && e.data.fields && e.data.fields[0] || (e && e.code) || '';
    var parts = String(f).split(':'), key = FIELD_ERR[parts[0]];
    if (!key) { return null; }
    var name = parts[1] || '';
    (catalogue || []).forEach(function (c) { if (c.key === name) { name = c.name; } });
    return t(key, { name: name.replace(/^c:/, '') });
  };

  function reportForm(data, ui, editing, done) {
    var pr = data.prefs, system = pr.units;
    var cat = data.catalogue;
    var rowEls = {}, customBox = h('div', { class: 'hc-bl-customs' }), ownOn = false;
    var dayIn = h('input', { type: 'date', name: 'day', required: true, max: HC.addDays(data.today, 1), min: '1950-01-01', value: editing ? editing.day : data.today });
    var labIn = h('input', { type: 'text', name: 'lab', maxlength: 80, value: editing && editing.lab ? editing.lab : '', autocomplete: 'off' });
    var noteIn = h('input', { type: 'text', name: 'note', maxlength: 500, value: editing && editing.note ? editing.note : '', autocomplete: 'off' });
    var counter = h('span', { class: 'hc-muted hc-small', role: 'status', 'aria-live': 'polite' });
    var own = h('label', { class: 'hc-check' }, [h('input', { type: 'checkbox' }), h('span', { text: t('bl_own_ranges') })]);
    var form = h('form', { class: 'hc-form hc-bl-form', novalidate: true });
    function defUnit(c) { return system === 'si' ? c.si : c.canonical; }
    function count() {
      var n = 0; Object.keys(rowEls).forEach(function (k) { if (rowEls[k].val.value.trim() !== '') { n++; } });
      Array.prototype.forEach.call(customBox.querySelectorAll('.hc-bl-crow'), function (r) { if (r.querySelector('[name=cval]').value.trim() !== '') { n++; } });
      counter.textContent = n ? t('bl_filled', { n: n }) : '';
    }
    function showOwn(on) { ownOn = on; own.firstChild.checked = on; form.classList.toggle('hc-bl-own', on); }
    own.firstChild.addEventListener('change', function () { showOwn(own.firstChild.checked); });
    function rangeInputs() {
      return h('span', { class: 'hc-bl-rr' }, [h('input', { type: 'text', inputmode: 'decimal', 'aria-label': t('bl_range_low'), placeholder: t('bl_range_low'), name: 'lo' }), h('input', { type: 'text', inputmode: 'decimal', 'aria-label': t('bl_range_high'), placeholder: t('bl_range_high'), name: 'hi' })]);
    }
    function mkRow(c) {
      var val = h('input', { type: 'text', inputmode: 'decimal', autocomplete: 'off', 'aria-label': c.name + ' – ' + t('bl_value'), name: 'v' });
      var unit = c.units.length > 1 ? h('select', { 'aria-label': c.name + ' – ' + t('bl_custom_unit'), tabindex: '-1' }, c.units.map(function (u) { return h('option', { value: u, selected: u === defUnit(c) ? true : null, text: u }); })) : h('span', { class: 'hc-muted hc-small', text: c.units[0] });
      var rr = rangeInputs();
      var el = h('div', { class: 'hc-bl-row', 'data-key': c.key }, [h('label', { class: 'hc-bl-rl', text: c.name }), val, unit, rr]);
      val.addEventListener('input', count);
      val.addEventListener('keydown', function (ev) {
        if (ev.key !== 'Enter') { return; }
        ev.preventDefault();
        var all = Array.prototype.slice.call(form.querySelectorAll('.hc-bl-row [name=v], .hc-bl-crow [name=cval]')).filter(function (x) { return x.offsetParent !== null; });
        var i = all.indexOf(val); if (all[i + 1]) { all[i + 1].focus(); }
      });
      rowEls[c.key] = { el: el, val: val, unit: c.units.length > 1 ? unit : null, rr: rr, c: c };
      return el;
    }
    var panels = {};
    cat.forEach(function (c) { (panels[c.panel] = panels[c.panel] || []).push(c); });
    var groups = Labs_panelsOrder(data).filter(function (p) { return panels[p]; }).map(function (pid, i) {
      var d = h('details', { class: 'hc-bl-group', open: i === 0 ? true : null }, [h('summary', { text: t('bl_panel_' + pid) })].concat(panels[pid].map(mkRow)));
      return d;
    });
    function addCustom(pre) {
      pre = pre || {};
      var n = h('input', { type: 'text', maxlength: 30, name: 'cname', 'aria-label': t('bl_custom_name'), placeholder: t('bl_custom_name'), value: pre.name || '' });
      var v = h('input', { type: 'text', inputmode: 'decimal', name: 'cval', 'aria-label': t('bl_value'), placeholder: t('bl_value'), value: pre.value === undefined || pre.value === null ? '' : String(pre.value) });
      var u = h('input', { type: 'text', maxlength: 20, name: 'cunit', 'aria-label': t('bl_custom_unit'), placeholder: t('bl_custom_unit'), value: pre.unit || '' });
      var rr = rangeInputs();
      if (pre.refLow !== undefined && pre.refLow !== null) { rr.firstChild.value = String(pre.refLow); }
      if (pre.refHigh !== undefined && pre.refHigh !== null) { rr.lastChild.value = String(pre.refHigh); }
      var rm = h('button', { type: 'button', class: 'hc-btn hc-btn-small', 'aria-label': t('delete'), text: '×' });
      var row = h('div', { class: 'hc-bl-crow' }, [n, v, u, rr, rm]);
      rm.addEventListener('click', function () { row.remove(); count(); });
      v.addEventListener('input', count);
      customBox.appendChild(row);
      return row;
    }
    var paste = h('textarea', { rows: 4, class: 'hc-input', placeholder: t('bl_paste_ph'), 'aria-label': t('bl_paste') });
    var pasteMsg = h('span', { class: 'hc-muted hc-small', role: 'status' });
    var readBtn = ui.btn(t('bl_paste_read'), function () {
      var txt = paste.value; if (!txt.trim()) { return; }
      readBtn.disabled = true;
      HC.api('POST', '/api/labs/parse', { text: txt }).then(function (r) {
        var ok = 0, unk = 0;
        r.rows.forEach(function (x) {
          if (x.analyte && rowEls[x.analyte]) {
            var re = rowEls[x.analyte]; ok++;
            re.val.value = String(x.value);
            if (re.unit && x.unit) { var mu = B.matchUnit(re.c.units, x.unit); if (mu) { re.unit.value = mu; } }
            if (x.refLow !== null || x.refHigh !== null) { showOwn(true); re.rr.firstChild.value = x.refLow === null ? '' : String(x.refLow); re.rr.lastChild.value = x.refHigh === null ? '' : String(x.refHigh); }
            var grp = re.el.closest('details'); if (grp) { grp.open = true; }
          } else {
            unk++;
            if (x.refLow !== null || x.refHigh !== null) { showOwn(true); }
            addCustom({ name: x.name, value: x.value, unit: x.unit, refLow: x.refLow, refHigh: x.refHigh });
          }
        });
        pasteMsg.textContent = r.rows.length ? t('bl_paste_result', { n: ok + unk, u: unk }) : t('bl_paste_empty');
        count();
        if (r.rows.length) { pasteBox.open = false; }
      }, function (e) { ui.toast(ui.errText(e), true); }).then(function () { readBtn.disabled = false; });
    }, 'hc-btn-small');
    var sysSeg = h('div', { class: 'hc-seg', role: 'group', 'aria-label': t('bl_unit_system') }, [['conv', 'bl_u_conv'], ['si', 'bl_u_si']].map(function (u) {
      return h('button', { type: 'button', class: 'hc-seg-b', 'aria-pressed': system === u[0] ? 'true' : 'false', text: t(u[1]), onclick: function (ev) {
        system = u[0];
        Array.prototype.forEach.call(sysSeg.children, function (b) { b.setAttribute('aria-pressed', b === ev.currentTarget ? 'true' : 'false'); });
        Object.keys(rowEls).forEach(function (k) { var r = rowEls[k]; if (r.unit && r.val.value.trim() === '') { r.unit.value = defUnit(r.c); } });
      } });
    }));
    // prefill when editing: values are in the unit shown in the list (the preferred system)
    var prefillCustom = [];
    if (editing) {
      editing.results.forEach(function (r) {
        if (rowEls[r.analyte]) {
          var re = rowEls[r.analyte]; re.val.value = String(r.value);
          if (re.unit) { var mu = B.matchUnit(re.c.units, r.unit); if (mu) { re.unit.value = mu; } }
          if (r.refLow !== null || r.refHigh !== null) { ownOn = true; re.rr.firstChild.value = r.refLow === null ? '' : String(r.refLow); re.rr.lastChild.value = r.refHigh === null ? '' : String(r.refHigh); }
          var grp = re.el.closest('details'); if (grp) { grp.open = true; }
        } else { prefillCustom.push(r); }
      });
    }
    var save = h('button', { type: 'submit', class: 'hc-btn hc-btn-primary', text: t('bl_save') });
    var cancel = ui.btn(t('bl_cancel'), function () { done(false); });
    var del = editing ? ui.btn(t('bl_delete'), function () {
      if (!root.confirm(t('bl_delete_confirm'))) { return; }
      HC.api('DELETE', '/api/labs/reports/' + editing.id).then(function (d) { B.cache = d; ui.toast(t('bl_deleted')); done(true); }, function (e) { ui.toast(ui.errText(e), true); });
    }, 'hc-btn-danger') : null;
    form.appendChild(h('div', { class: 'hc-vital-form' }, [h('label', { class: 'hc-field' }, [h('span', { text: t('bl_date') }), dayIn]), h('label', { class: 'hc-field' }, [h('span', { text: t('bl_lab') }), labIn])]));
    form.appendChild(h('label', { class: 'hc-field' }, [h('span', { text: t('bl_note') }), noteIn]));
    var pasteBox = h('details', { class: 'hc-bl-pastebox' }, [h('summary', { text: t('bl_paste') }), h('p', { class: 'hc-muted hc-small', text: t('bl_paste_hint') }), paste, h('div', { class: 'hc-row' }, [readBtn])]);
    form.appendChild(pasteBox); form.appendChild(pasteMsg);
    form.appendChild(h('div', { class: 'hc-field' }, [h('span', { text: t('bl_unit_system') }), sysSeg]));
    form.appendChild(own);
    groups.forEach(function (g) { form.appendChild(g); });
    form.appendChild(h('details', { class: 'hc-bl-group', open: true }, [h('summary', { text: t('bl_custom_title') }), customBox, ui.btn(t('bl_add_custom'), function () { addCustom(); customBox.lastChild.querySelector('input').focus(); }, 'hc-btn-small')]));
    prefillCustom.forEach(function (r) { addCustom({ name: r.name, value: r.value, unit: r.unit, refLow: r.refLow, refHigh: r.refHigh }); });
    showOwn(ownOn);
    count();
    form.appendChild(h('div', { class: 'hc-row hc-bl-actions' }, [save, cancel, del, counter]));
    form.addEventListener('submit', function (ev) {
      ev.preventDefault();
      var results = [];
      Object.keys(rowEls).forEach(function (k) {
        var r = rowEls[k]; if (r.val.value.trim() === '') { return; }
        results.push({ analyte: k, value: r.val.value.trim(), unit: r.unit ? r.unit.value : r.c.units[0], refLow: ownOn ? r.rr.firstChild.value.trim() : '', refHigh: ownOn ? r.rr.lastChild.value.trim() : '' });
      });
      var bad = false;
      Array.prototype.forEach.call(customBox.querySelectorAll('.hc-bl-crow'), function (row) {
        var v = row.querySelector('[name=cval]').value.trim(), n = row.querySelector('[name=cname]').value.trim(), rr = row.querySelector('.hc-bl-rr');
        if (v === '' && n === '') { return; }
        if (n === '') { bad = true; return; }
        if (v === '') { return; }
        results.push({ analyte: 'c:' + n, value: v, unit: row.querySelector('[name=cunit]').value.trim(), refLow: rr.firstChild.value.trim(), refHigh: rr.lastChild.value.trim() });
      });
      if (bad) { ui.toast(t('bl_bad_analyte'), true); return; }
      save.disabled = true;
      var body = { day: dayIn.value, lab: labIn.value, note: noteIn.value, results: results };
      (editing ? HC.api('PUT', '/api/labs/reports/' + editing.id, body) : HC.api('POST', '/api/labs/reports', body)).then(function (d) { B.cache = d; ui.toast(t('bl_saved')); done(true); },
        function (e) { save.disabled = false; ui.toast(B.fieldError(e, cat) || ui.errText(e), true); });
    });
    return ui.card(editing ? t('bl_form_edit') : t('bl_form_new'), [form], { id: 'hc-bl-form', cls: 'hc-bl-formcard' });
  }
  function Labs_panelsOrder(data) { return data.panelIds || []; }

  /* ---------- import / export ---------- */
  function importExport(data, ui, rerender) {
    var file = h('input', { type: 'file', accept: '.csv,text/csv,text/plain', hidden: true, 'aria-label': t('bl_import_csv') });
    file.addEventListener('change', function () {
      var f = file.files && file.files[0]; if (!f) { return; }
      if (f.size > 1048576) { ui.toast(t('bl_import_bad'), true); return; }
      var rd = new root.FileReader();
      rd.onload = function () {
        HC.api('POST', '/api/labs/import', { csv: String(rd.result || '') }).then(function (r) {
          ui.toast(t('bl_import_done', { n: r.imported, r: r.reports }) + (r.errors.length ? ' ' + t('bl_import_errors', { n: r.errors.length, line: r.errors[0].line, field: r.errors[0].error }) : ''), r.imported === 0);
          return HC.api('GET', '/api/labs');
        }).then(function (d) { B.cache = d; rerender(); }, function (e) { ui.toast(e && e.data && e.data.fields ? t('bl_import_bad') : ui.errText(e), true); });
        file.value = '';
      };
      rd.readAsText(f);
    });
    var base = HC.rootEl().getAttribute('data-base');
    return [file, ui.btn(t('bl_import_csv'), function () { file.click(); }), h('a', { class: 'hc-btn', href: base + '/api/export?format=labs', download: '', text: t('bl_export_csv') }),
      h('a', { class: 'hc-btn hc-btn-small', href: 'https://github.com/Mikweb2025-design/healthcheck/blob/main/docs/LABS.md#csv-format', target: '_blank', rel: 'noopener noreferrer', text: t('bl_csv_help') })];
  }

  /* ---------- the tab ---------- */
  B.view = function (main, ui) {
    HC.clear(main);
    var slot = h('div', { class: 'hc-skel', 'aria-busy': 'true' }, [h('p', { class: 'hc-muted', text: t('bl_loading') })]);
    main.appendChild(slot);
    function draw(data) {
      B.cache = data;
      HC.clear(main);
      var form = h('div', { id: 'hc-bl-formslot' });
      function again() { B.view(main, ui); }
      function openForm(editing) {
        HC.clear(form);
        form.appendChild(reportForm(data, ui, editing, function (changed) { if (changed) { ui.reload(); } else { HC.clear(form); } }));
        form.scrollIntoView ? form.scrollIntoView({ block: 'start', behavior: 'auto' }) : null;
      }
      var head = h('section', { class: 'hc-card hc-bl-hero' }, [h('h2', { text: t('bl_title') }), h('p', { class: 'hc-muted', text: t('bl_intro') }),
        h('div', { class: 'hc-row' }, [ui.btn(t('bl_add'), function () { openForm(null); }, 'hc-btn-primary')].concat(importExport(data, ui, again)))]);
      main.appendChild(head); main.appendChild(form);
      if (!data.analytes.length) {
        main.appendChild(ui.card(t('bl_empty_title'), [h('p', { class: 'hc-muted', text: t('bl_empty_text') })], { cls: 'hc-bl-empty' }));
        return;
      }
      main.appendChild(ui.card(null, summaryCard(data), { id: 'hc-bl-summary' }));
      var hash = (root.location.hash || '').slice(1);
      data.panels.forEach(function (p) {
        var list = data.analytes.filter(function (a) { return a.panel === p.panel; });
        main.appendChild(h('section', { class: 'hc-card hc-bl-panelcard', id: 'hc-bl-' + p.panel }, [h('h2', {}, [t('bl_panel_' + p.panel) + ' ', h('span', { class: 'hc-muted hc-small', text: t('bl_panel_share', { a: p.inRange, b: p.counted }) })]),
          h('div', { class: 'hc-bl-grid' }, list.map(function (a) { return analyteCard(a, data, ui); }))]));
      });
      main.appendChild(wearableCard(data));
      main.appendChild(settingsCard(data, ui, function () { B.view(main, ui); }));
      var rows = data.reports.map(function (r) {
        return h('li', { class: 'hc-bl-rep' }, [h('span', { text: t('bl_report_row', { day: HC.day(r.day), lab: r.lab || t('bl_report_nolab'), n: r.results.length }) }), ui.btn(t('bl_edit'), function () { openForm(r); }, 'hc-btn-small')]);
      });
      main.appendChild(ui.card(t('bl_reports_title'), [h('ul', { class: 'hc-list hc-bl-replist' }, rows)], { id: 'hc-bl-reports' }));
      var m = /^blood-(\w+)$/.exec(hash); if (m) { var el = doc.getElementById('hc-bl-' + m[1]); if (el && el.scrollIntoView) { el.scrollIntoView(); } }
    }
    HC.api('GET', '/api/labs').then(draw, function (e) { HC.clear(slot).appendChild(h('p', { text: ui.errText(e) })); });
  };

  /* card for Today: only when a test is due or overdue (reminders on) */
  B.todayCard = function (labs, ui) {
    if (!labs || !labs.remind || !labs.due || !labs.due.length) { return null; }
    var list = labs.due.map(function (d) {
      return t('bl_panel_' + d.panel) + ' – ' + (d.state === 'overdue' ? t('bl_due_overdue', { day: HC.day(d.dueDay) }) : d.daysLeft === 0 ? t('bl_due_today') : t('bl_due_soon', { day: HC.day(d.dueDay), n: d.daysLeft }));
    });
    return ui.card(t('bl_due_card'), [h('ul', { class: 'hc-list hc-small' }, list.map(function (x) { return h('li', { text: x }); })), h('a', { class: 'hc-btn hc-btn-small', href: '#blood', text: t('bl_due_open') })], { id: 'hc-bl-due', cls: 'hc-card-hint' });
  };

  /* ---------- doctor report / share page section (read-only) ---------- */
  B.reportSection = function (l) {
    if (!l) { return null; }
    var kids = [h('h2', { text: t('bl_rep_title') }), h('p', { text: t('bl_rep_latest', { day: HC.day(l.lastDay) }) })];
    if (l.panels && l.panels.length) {
      kids.push(h('p', { class: 'hc-small', text: l.panels.map(function (p) { return t('bl_panel_' + p.panel) + ' ' + t('bl_panel_share', { a: p.inRange, b: p.counted }); }).join(' · ') }));
    }
    kids.push(h('h3', { text: t('bl_rep_outside') }));
    if (l.outside.length) {
      kids.push(h('div', { class: 'hc-scroll' }, [h('table', { class: 'hc-table hc-small' }, [h('thead', {}, [h('tr', {}, [t('bl_title'), t('bl_th_value'), t('bl_th_range'), t('bl_th_status'), t('bl_th_date')].map(function (x) { return h('th', { text: x }); }))]),
        h('tbody', {}, l.outside.map(function (o) {
          var m = B.statusMeta(o.state, o.dir);
          return h('tr', {}, [h('td', { text: o.name }), h('td', { class: 'hc-num', text: HC.num(o.value, o.decimals) + ' ' + o.unit }), h('td', { class: 'hc-num', text: B.rangeText(o.low, o.high, o.unit, o.decimals) || '–' }),
            h('td', {}, [h('span', { class: 'hc-bl-chip ' + m.cls }, [h('b', { 'aria-hidden': 'true', text: m.icon }), ' ' + t(m.key)])]), h('td', { text: HC.day(o.day) })]);
        }))])]));
    } else { kids.push(h('p', { class: 'hc-muted', text: t('bl_rep_none_out') })); }
    if (l.trends && l.trends.length) {
      kids.push(h('h3', { text: t('bl_rep_trends') }));
      l.trends.forEach(function (a) {
        if (!a.points.length) { return; }
        var model = { name: a.name, unit: a.unit, decimals: a.decimals, points: a.points.map(function (p) { return { day: p.day, value: p.value, state: p.state, dir: null, low: a.low, high: a.high }; }) };
        kids.push(h('figure', { class: 'hc-bl-fig' }, [h('figcaption', { text: a.name + ' (' + a.unit + ')' }), a.points.length > 1 ? trendChart(model, { height: 150 }) : h('p', { text: HC.num(a.points[0].value, a.decimals) + ' ' + a.unit + ' · ' + HC.day(a.points[0].day) })]));
      });
    }
    kids.push(h('p', { class: 'hc-muted hc-small', text: t('bl_rep_note') }));
    return h('section', { class: 'hc-rep-labs' }, kids);
  };

  if (typeof module === 'object' && module.exports) { module.exports = { statusMeta: B.statusMeta, markerPos: B.markerPos, zone: B.zone, rangeText: B.rangeText, matchUnit: B.matchUnit, trendGeometry: B.trendGeometry, deltaText: B.deltaText, fieldError: B.fieldError }; }
})(typeof self !== 'undefined' ? self : this);
