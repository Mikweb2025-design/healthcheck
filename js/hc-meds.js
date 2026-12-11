/* Health Check – "Meds" tab: medications and supplements. Today's doses with one-tap Taken / Skipped / Later (and undo), adherence rings, 30/90 day
 * heat map, streaks, refill countdown, "since I started" (the person's own before/after values), settings for reminders and privacy, and the
 * read-only section for the doctor report. It is a personal log: no drug database, no interaction check, no dosing advice.
 * Data comes from /api/meds (Domain/Meds.php, Domain/MedsImpact.php). Plain DOM + SVG + CSS, no dependencies.
 * Pure helpers are exported for node tests (HC.meds / module.exports). */
(function (root) {
  'use strict';
  var HC = root.HC, h = HC.h;
  var t = function (k, p) { return HC.i18n.t(k, p); };
  var doc = root.document;
  var NS = 'http://www.w3.org/2000/svg';
  var M = HC.meds = { cache: null, range: 30, focus: null, impact: null };

  /* ---------- pure helpers ---------- */
  var ICON_PATH = {
    pill: 'M8.5 4.5h7A4 4 0 0 1 19.5 8.5v7a4 4 0 0 1-4 4h-7a4 4 0 0 1-4-4v-7a4 4 0 0 1 4-4zM4.5 12h15',
    capsule: 'M7.4 16.6a4 4 0 0 1 0-5.7l3.5-3.5a4 4 0 0 1 5.7 5.7l-3.5 3.5a4 4 0 0 1-5.7 0zM9.5 9.5l5 5',
    drop: 'M12 3c3 4 6 7 6 10.5a6 6 0 0 1-12 0C6 10 9 7 12 3z',
    syringe: 'M15 4l5 5M13 6l5 5-8 8-5-5 8-8zM4 20l4-4M9.5 10.5l4 4',
    leaf: 'M5 19c0-8 5-13 14-14 0 9-5 14-13 14M5 19c3-4 6-7 10-9',
    heart: 'M12 20s-7-4.5-7-10a4 4 0 0 1 7-2.6A4 4 0 0 1 19 10c0 5.5-7 10-7 10z',
    sun: 'M12 8a4 4 0 1 0 0 8a4 4 0 0 0 0-8zM12 2v2M12 20v2M2 12h2M20 12h2M5 5l1.5 1.5M17.5 17.5L19 19M5 19l1.5-1.5M17.5 6.5L19 5',
    moon: 'M20 14.5A8 8 0 1 1 9.5 4a6.5 6.5 0 0 0 10.5 10.5z',
    bottle: 'M9 3h6M10 3v3M14 3v3M8 6h8a1 1 0 0 1 1 1v13a1 1 0 0 1-1 1H8a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1zM7 12h10',
    patch: 'M7 5h10a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2zM12 9v6M9 12h6'
  };
  var STATUS = {
    taken: { icon: 'check', key: 'md_st_taken' }, skipped: { icon: 'skip', key: 'md_st_skipped' }, later: { icon: 'clock', key: 'md_st_later' },
    due: { icon: 'bell', key: 'md_st_due' }, upcoming: { icon: 'dots', key: 'md_st_upcoming' }, missed: { icon: 'alert', key: 'md_st_missed' }
  };
  var STATUS_PATH = {
    check: 'M5 12.5l4.5 4.5L19 7.5', skip: 'M6 6l7 6-7 6zM17 6v12', clock: 'M12 7v5l3 2M12 3a9 9 0 1 0 0 18a9 9 0 0 0 0-18z',
    bell: 'M6 16V11a6 6 0 0 1 12 0v5l1.5 2h-15zM10 20h4', dots: 'M6 12h.01M12 12h.01M18 12h.01', alert: 'M12 8v5M12 16.5v.01M12 3l9.5 17h-19z'
  };

  M.statusMeta = function (status) { return STATUS[status] || STATUS.upcoming; };
  /* stroke-dasharray / offset of a ring arc for a percentage 0..100 */
  M.ringDash = function (pct, r) {
    var c = 2 * Math.PI * r, p = pct === null || pct === undefined || isNaN(pct) ? 0 : Math.max(0, Math.min(100, pct));
    return { c: c, offset: c * (1 - p / 100) };
  };
  M.clock = function (ts, tz) {
    if (!ts) { return '–'; }
    try { return new Intl.DateTimeFormat('en-GB', { hour: '2-digit', minute: '2-digit', hour12: false, timeZone: tz || undefined }).format(new Date(ts * 1000)); } catch (e) {
      var d = new Date(ts * 1000), p = function (n) { return (n < 10 ? '0' : '') + n; }; return p(d.getHours()) + ':' + p(d.getMinutes());
    }
  };
  M.unitLabel = function (unit) { var k = 'md_u_' + unit; return t(k) === k ? unit : t(k); };
  M.doseText = function (m) {
    if (m.dose === null || m.dose === undefined) { return ''; }
    return HC.num(m.dose, m.dose % 1 === 0 ? 0 : (m.dose * 10 % 1 === 0 ? 1 : 2)) + ' ' + M.unitLabel(m.unit);
  };
  M.dayNames = function () { return String(t('daynames')).split(','); };
  M.scheduleText = function (m) {
    if (m.sched === 'prn') { return t('md_prn'); }
    var times = m.times.join(', ');
    if (m.sched === 'weekdays') {
      var names = M.dayNames(), d = m.weekdays;
      var all = d.length === 7;
      return (all ? t('md_every_day') : d.map(function (i) { return names[i - 1] || i; }).join(', ')) + ' · ' + times;
    }
    return t('md_every_day') + ' · ' + times;
  };
  /* minutes until / since a moment: "in 2 h 05 min" / "25 min ago" */
  M.relative = function (ts, now) {
    var min = Math.round((ts - now) / 60);
    if (Math.abs(min) < 1) { return t('md_now'); }
    return min > 0 ? t('md_in', { t: HC.hm(min) }) : t('md_ago', { t: HC.hm(-min) });
  };
  M.refillText = function (r) {
    if (!r) { return ''; }
    if (r.empty) { return t('md_refill_empty'); }
    if (r.daysLeft === null || r.daysLeft === undefined) { return t('md_stock_n', { n: HC.num(r.stock, r.stock % 1 === 0 ? 0 : 1) }); }
    return t(r.daysLeft === 1 ? 'md_refill_1' : 'md_refill_n', { n: r.daysLeft, day: r.runsOutDay ? HC.day(r.runsOutDay) : '–' });
  };
  /* heat map layout: cells oldest first, the last one is `today`; columns are weeks starting on Monday */
  M.heatLayout = function (cells, today) {
    var n = cells.length, out = [], first = HC.addDays(today, -(n - 1));
    var wd = (new Date(first + 'T12:00:00Z').getUTCDay() + 6) % 7; // Monday = 0
    for (var i = 0; i < n; i++) {
      var pos = wd + i;
      out.push({ i: i, day: HC.addDays(first, i), col: Math.floor(pos / 7), row: pos % 7, level: cells[i][0], taken: cells[i][1], decided: cells[i][2] });
    }
    return { cells: out, cols: Math.floor((wd + n - 1) / 7) + 1 };
  };
  /* sparkline geometry for "since I started": x by calendar day, y by value */
  M.sparkGeometry = function (points, fromDay, toDay, W, H, P) {
    var vals = points.map(function (p) { return p[1]; });
    if (!vals.length) { return null; }
    var lo = Math.min.apply(null, vals), hi = Math.max.apply(null, vals);
    if (hi === lo) { hi += 1; lo -= 1; }
    var pad = (hi - lo) * 0.15; lo -= pad; hi += pad;
    var t0 = Date.parse(fromDay + 'T12:00:00Z'), t1 = Date.parse(toDay + 'T12:00:00Z');
    var span = Math.max(1, t1 - t0);
    return { lo: lo, hi: hi, X: function (day) { return P.l + (Date.parse(day + 'T12:00:00Z') - t0) / span * (W - P.l - P.r); }, Y: function (v) { return H - P.b - (v - lo) / (hi - lo) * (H - P.t - P.b); } };
  };
  /* the one sentence per measure; observational wording, never "better" or "worse" */
  M.impactText = function (m) {
    if (!m.enough) { return { key: 'md_imp_need', params: { n: Math.max(m.needBefore || 0, m.needAfter || 0) } }; }
    var key = m.strength === 'unclear' || m.direction === 'flat' ? 'md_imp_flat' : (m.direction === 'up' ? 'md_imp_up' : 'md_imp_down');
    return { key: key, params: { delta: HC.signed(m.delta, m.decimals, m.unit), pct: m.deltaPct === null || m.deltaPct === undefined ? '' : '(' + HC.signed(m.deltaPct, 1, '%') + ')' } };
  };
  M.formBody = function (v) {
    var times = (v.times || []).filter(function (x) { return x; });
    var num = function (x) { return x === '' || x === null || x === undefined ? null : String(x).replace(',', '.'); };
    return { name: String(v.name || '').trim(), kind: v.kind, dose: num(v.dose), unit: v.unit, schedule: v.schedule, times: v.schedule === 'prn' ? [] : times, weekdays: v.schedule === 'weekdays' ? v.weekdays : [],
      startDay: v.startDay || null, endDay: v.endDay || null, color: v.color, icon: v.icon, stock: num(v.stock), perDose: num(v.perDose) || '1', refillDays: parseInt(v.refillDays, 10) || 7,
      remind: !!v.remind, refillAlert: !!v.refillAlert, notes: String(v.notes || '').trim() };
  };

  /* ---------- small DOM helpers ---------- */
  function S(tag, attrs, kids) {
    var el = doc.createElementNS(NS, tag);
    Object.keys(attrs || {}).forEach(function (k) { var v = attrs[k]; if (v === null || v === undefined || v === false) { return; } if (k === 'text') { el.textContent = String(v); } else { el.setAttribute(k, String(v)); } });
    (kids || []).forEach(function (c) { if (c) { el.appendChild(c); } });
    return el;
  }
  function icon(path, cls, size) {
    return S('svg', { viewBox: '0 0 24 24', width: size || 18, height: size || 18, class: 'hc-md-ico ' + (cls || ''), 'aria-hidden': 'true', focusable: 'false' }, [S('path', { d: path, fill: 'none', stroke: 'currentColor', 'stroke-width': 1.9, 'stroke-linecap': 'round', 'stroke-linejoin': 'round' })]);
  }
  function medIcon(m, size) {
    return h('span', { class: 'hc-md-badge', style: '--md:' + m.color, 'aria-hidden': 'true' }, [icon(ICON_PATH[m.icon] || ICON_PATH.pill, '', size || 20)]);
  }
  function reduced() { try { return root.matchMedia('(prefers-reduced-motion: reduce)').matches; } catch (e) { return false; } }
  function raf(fn) { if (root.requestAnimationFrame) { root.requestAnimationFrame(function () { root.requestAnimationFrame(fn); }); } else { fn(); } }
  function byId(data, id) { for (var i = 0; i < data.items.length; i++) { if (data.items[i].id === id) { return data.items[i]; } } return null; }
  function pctText(p) { return p === null || p === undefined ? '–' : HC.num(p, p % 1 === 0 ? 0 : 1) + ' %'; }
  function countUp(el, to, dec) {
    if (reduced() || to === null || to === undefined || !root.requestAnimationFrame) { return; }
    var t0 = null, dur = 900;
    function step(ts) {
      if (t0 === null) { t0 = ts; }
      var k = Math.min(1, (ts - t0) / dur), e = 1 - Math.pow(1 - k, 3);
      el.textContent = HC.num(to * e, dec) + (el.getAttribute('data-suffix') || '');
      if (k < 1) { root.requestAnimationFrame(step); }
    }
    root.requestAnimationFrame(step);
  }

  /* animated ring: pct 0..100 (null = empty), label in the middle */
  function ring(pct, o) {
    o = o || {};
    var size = o.size || 120, sw = o.stroke || 10, r = (size - sw) / 2, d = M.ringDash(pct, r);
    var arc = S('circle', { cx: size / 2, cy: size / 2, r: r, class: 'hc-md-arc', fill: 'none', 'stroke-width': sw, 'stroke-linecap': 'round', 'stroke-dasharray': d.c.toFixed(2), 'stroke-dashoffset': (reduced() ? d.offset : d.c).toFixed(2),
      transform: 'rotate(-90 ' + size / 2 + ' ' + size / 2 + ')', style: o.color ? 'stroke:' + o.color : null });
    var svg = S('svg', { viewBox: '0 0 ' + size + ' ' + size, class: 'hc-md-ring' + (o.cls ? ' ' + o.cls : ''), role: 'img', 'aria-label': o.aria || '' }, [
      S('circle', { cx: size / 2, cy: size / 2, r: r, class: 'hc-md-track', fill: 'none', 'stroke-width': sw }), arc]);
    if (o.label !== undefined) {
      var big = S('text', { x: size / 2, y: size / 2 + (o.sub ? 2 : 6), 'text-anchor': 'middle', class: 'hc-md-ring-num', 'font-size': o.fs || Math.round(size * 0.24), text: o.label });
      svg.appendChild(big);
      if (o.sub) { svg.appendChild(S('text', { x: size / 2, y: size / 2 + size * 0.2, 'text-anchor': 'middle', class: 'hc-md-ring-sub', 'font-size': Math.max(9, Math.round(size * 0.1)), text: o.sub })); }
    }
    if (!reduced()) { raf(function () { arc.setAttribute('stroke-dashoffset', d.offset.toFixed(2)); }); }
    return svg;
  }

  function chip(status, extra) {
    var m = M.statusMeta(status);
    return h('span', { class: 'hc-md-chip hc-md-chip-' + status }, [icon(STATUS_PATH[m.icon], '', 14), h('span', { text: t(m.key) + (extra ? ' ' + extra : '') })]);
  }

  /* ---------- the tab ---------- */
  M.view = function (main, ui) {
    main.replaceChildren(h('div', { class: 'hc-skel', 'aria-busy': 'true' }, [h('p', { class: 'hc-muted', text: t('md_loading') })]));
    HC.api('GET', '/api/meds').then(function (d) { draw(main, ui, d); }, function (e) { main.replaceChildren(h('p', { text: ui.errText(e) })); });
  };

  function draw(main, ui, data, opts) {
    opts = opts || {};
    M.cache = data;
    var frag = doc.createDocumentFragment();
    var reload = function (focus) { M.focus = focus || null; HC.api('GET', '/api/meds').then(function (d) { draw(main, ui, d); }, function (e) { ui.toast(ui.errText(e), true); }); };
    var apply = function (focus) { return function (d) { M.focus = focus || null; draw(main, ui, d, { pop: focus }); }; };
    var fail = function (e) { ui.toast(ui.errText(e), true); };
    var ctx = { main: main, ui: ui, data: data, apply: apply, fail: fail, reload: reload };
    frag.appendChild(heroCard(ctx));
    var low = lowStock(ctx);
    if (low) { frag.appendChild(low); }
    if (data.items.length) {
      frag.appendChild(todayCard(ctx));
      frag.appendChild(adherenceCard(ctx));
    }
    frag.appendChild(itemsCard(ctx));
    var since = h('div', { id: 'hc-md-since' });
    frag.appendChild(since);
    ctx.sinceHost = since;
    frag.appendChild(settingsCard(ctx));
    var keepSince = M.impact && byId(data, M.impact.id);
    main.replaceChildren(frag);
    if (keepSince) { showImpact(ctx, M.impact); } else { M.impact = null; }
    if (M.focus) {
      var sel = M.focus.slot !== undefined ? '[data-med="' + M.focus.med + '"][data-slot="' + M.focus.slot + '"] [data-act="' + M.focus.act + '"]' : M.focus.sel;
      var el = sel ? main.querySelector(sel) : null;
      if (el && el.focus) { el.focus({ preventScroll: true }); }
      M.focus = null;
    }
  }

  /* hero: today's progress as a big ring, streak, what is next */
  function heroCard(ctx) {
    var d = ctx.data, c = d.todayCounts, total = c.taken + c.skipped + c.missed + c.pending;
    var done = c.taken, pct = total ? 100 * done / total : null;
    var kids = [];
    var left = h('div', { class: 'hc-md-hero-ring' });
    left.appendChild(ring(pct, { size: 132, stroke: 12, label: total ? done + '/' + total : '–', sub: t('md_today'), aria: total ? t('md_ring_aria', { a: done, b: total }) : t('md_none_today') }));
    var right = h('div', { class: 'hc-md-hero-text' });
    right.appendChild(h('h2', { text: t('md_title') }));
    right.appendChild(h('p', { class: 'hc-muted hc-small', text: t('md_intro') }));
    var next = null;
    d.slots.forEach(function (s) { if (!next && (s.status === 'upcoming' || s.status === 'due' || s.status === 'later')) { next = s; } });
    var facts = h('div', { class: 'hc-md-facts' });
    if (d.items.length) {
      var due = d.slots.filter(function (s) { return s.status === 'due'; }).length;
      if (due) { facts.appendChild(h('span', { class: 'hc-md-fact hc-md-fact-due' }, [icon(STATUS_PATH.bell, '', 16), t('md_due_now', { n: due })])); }
      else if (next) { var it = byId(d, next.medId); facts.appendChild(h('span', { class: 'hc-md-fact' }, [icon(STATUS_PATH.clock, '', 16), t('md_next', { name: it ? it.name : '', time: M.clock(next.dueAt, d.tz), rel: M.relative(next.dueAt, d.now) })])); }
      else if (total) { facts.appendChild(h('span', { class: 'hc-md-fact hc-md-fact-ok' }, [icon(STATUS_PATH.check, '', 16), t('md_all_done')])); }
      if (d.streak.current > 0) { facts.appendChild(h('span', { class: 'hc-md-fact hc-md-fact-streak', title: t('md_best_streak', { n: d.streak.best }) }, [icon('M12 3c1 3 4 4.5 4 8.5a4 4 0 0 1-8 0c0-1.7.7-2.9 1.5-3.8.3 1.3 1 2 1.5 2 0-2.5-.5-4.5 1-6.7z', '', 16), t(d.streak.current === 1 ? 'md_streak_1' : 'md_streak_n', { n: d.streak.current })])); }
    }
    right.appendChild(facts);
    var btns = h('div', { class: 'hc-row' }, [ctx.ui.btn(t('md_add'), function () { editor(ctx, null); }, 'hc-btn-primary')]);
    right.appendChild(btns);
    kids.push(left, right);
    var wrap = h('section', { class: 'hc-card hc-md-hero', 'aria-label': t('md_title') }, [h('div', { class: 'hc-md-hero-grid' }, kids), h('p', { class: 'hc-md-honest' }, [icon('M12 8v5M12 16.5v.01M12 3a9 9 0 1 0 0 18a9 9 0 0 0 0-18z', '', 16), h('span', { text: t('md_honest') })])]);
    if (!d.items.length) {
      wrap.appendChild(h('div', { class: 'hc-md-empty' }, [h('strong', { text: t('md_empty_title') }), h('p', { class: 'hc-muted', text: t('md_empty_text') })]));
    }
    return wrap;
  }

  /* running low on stock */
  function lowStock(ctx) {
    var list = ctx.data.items.filter(function (m) { return m.refill && m.refillAlert && (m.refill.low || m.refill.empty) && !m.ended; });
    if (!list.length) { return null; }
    var rows = list.map(function (m) {
      var r = m.refill, pct = r.daysLeft === null || r.daysLeft === undefined ? 0 : Math.max(4, Math.min(100, 100 * r.daysLeft / Math.max(1, m.refillDays)));
      var form = h('form', { class: 'hc-md-refillform', hidden: true }, [
        h('label', { class: 'hc-md-lbl' }, [h('span', { text: t('md_stock_now') }), h('input', { type: 'number', name: 'stock', min: '0', step: 'any', inputmode: 'decimal', required: true, value: m.stock === null ? '' : m.stock, class: 'hc-input' })]),
        h('button', { type: 'submit', class: 'hc-btn hc-btn-primary hc-btn-small', text: t('save') })]);
      var open = ctx.ui.btn(t('md_refilled'), function () { form.hidden = !form.hidden; open.setAttribute('aria-expanded', form.hidden ? 'false' : 'true'); if (!form.hidden) { form.elements.stock.focus(); } }, 'hc-btn-small');
      open.setAttribute('aria-expanded', 'false');
      form.addEventListener('submit', function (ev) {
        ev.preventDefault();
        HC.api('PUT', '/api/meds/' + m.id + '/stock', { stock: form.elements.stock.value }).then(ctx.apply({ sel: '#hc-md-low-' + m.id + ' .hc-btn' }), ctx.fail);
      });
      return h('li', { class: 'hc-md-low', id: 'hc-md-low-' + m.id }, [medIcon(m), h('div', { class: 'hc-md-low-main' }, [
        h('div', { class: 'hc-md-name', text: m.name }), h('div', { class: 'hc-md-countdown' }, [h('b', { text: M.refillText(r) })]),
        h('div', { class: 'hc-md-meter', role: 'img', 'aria-label': M.refillText(r) }, [h('i', { style: 'width:' + pct.toFixed(0) + '%' })]), form]), open]);
    });
    return h('section', { class: 'hc-card hc-md-lowcard', 'aria-label': t('md_refill_title') }, [h('h2', { text: t('md_refill_title') }), h('ul', { class: 'hc-list hc-md-list' }, rows),
      h('p', { class: 'hc-muted hc-small', text: t('md_refill_note') })]);
  }

  /* ---------- today ---------- */
  function slotRow(ctx, s, day) {
    var d = ctx.data, m = byId(d, s.medId); if (!m) { return null; }
    var key = { med: m.id, day: day };
    var li = h('li', { class: 'hc-md-slot hc-md-st-' + s.status + (M.focus && M.focus.pop && M.focus.med === m.id && M.focus.slot === s.slot ? ' hc-md-pop' : ''), 'data-med': m.id, 'data-slot': s.slot });
    var sub = [M.doseText(m), day === d.today ? s.slot : HC.day(day) + ' ' + s.slot].filter(Boolean).join(' · ');
    var main = h('div', { class: 'hc-md-slot-main' }, [h('div', { class: 'hc-md-name', text: m.name }), h('div', { class: 'hc-md-sub hc-muted hc-small', text: sub })]);
    var extra = s.status === 'taken' ? M.clock(s.at, d.tz) : s.status === 'later' ? M.clock(s.snoozeUntil, d.tz) : '';
    var state = h('div', { class: 'hc-md-slot-state' }, [chip(s.status, extra)]);
    var acts = h('div', { class: 'hc-md-acts' });
    var busy = false;
    function send(status, minutes, act) {
      if (busy) { return; }
      busy = true; li.classList.add('hc-md-busy');
      var body = { day: day, slot: s.slot, status: status };
      if (minutes) { body.minutes = minutes; }
      HC.api('POST', '/api/meds/' + m.id + '/log', body).then(ctx.apply({ med: m.id, slot: s.slot, act: act || 'undo', pop: true }), function (e) { busy = false; li.classList.remove('hc-md-busy'); ctx.fail(e); });
    }
    function undo() {
      if (busy) { return; }
      busy = true;
      HC.api('POST', '/api/meds/' + m.id + '/undo', { day: day, slot: s.slot }).then(ctx.apply({ med: m.id, slot: s.slot, act: 'taken' }), function (e) { busy = false; ctx.fail(e); });
    }
    function btn(label, act, cls, fn, aria) {
      var b = h('button', { type: 'button', class: 'hc-btn hc-btn-small ' + (cls || ''), 'data-act': act, 'aria-label': aria || (label + ': ' + m.name + ' ' + s.slot), text: label });
      b.addEventListener('click', fn);
      return b;
    }
    if (s.status === 'taken' || s.status === 'skipped') {
      acts.appendChild(btn(t('md_undo'), 'undo', '', undo));
    } else {
      var later = h('div', { class: 'hc-md-laterbox', hidden: true, role: 'group', 'aria-label': t('md_later_title') });
      d.enums.later.forEach(function (min) { later.appendChild(btn(min < 60 ? min + ' min' : (min / 60) + ' h', 'later' + min, 'hc-md-latopt', function () { send('later', min, 'taken'); }, t('md_later_for', { t: min < 60 ? min + ' min' : (min / 60) + ' h' }) + ': ' + m.name)); });
      var laterBtn = btn(t('md_later'), 'later', '', function () { later.hidden = !later.hidden; laterBtn.setAttribute('aria-expanded', later.hidden ? 'false' : 'true'); });
      laterBtn.setAttribute('aria-expanded', 'false');
      acts.appendChild(btn(s.status === 'missed' ? t('md_taken_late') : t('md_taken'), 'taken', 'hc-btn-primary', function () { send('taken', 0, 'undo'); }));
      if (day === d.today) { acts.appendChild(laterBtn); }
      acts.appendChild(btn(t('md_skip'), 'skip', '', function () { send('skipped', 0, 'undo'); }));
      if (s.status === 'later') { acts.appendChild(btn(t('md_undo'), 'undo', '', undo)); }
      if (day === d.today) { acts.appendChild(later); }
    }
    li.appendChild(medIcon(m));
    li.appendChild(main);
    li.appendChild(state);
    li.appendChild(acts);
    return li;
  }

  function todayCard(ctx) {
    var d = ctx.data, kids = [h('h2', { text: t('md_today_title') })];
    if (d.slots.length) {
      kids.push(h('ul', { class: 'hc-list hc-md-list hc-md-slots' }, d.slots.map(function (s) { return slotRow(ctx, s, d.today); })));
    } else if (!d.prn.length) {
      kids.push(h('p', { class: 'hc-muted', text: t('md_none_today') }));
    }
    if (d.prn.length) {
      kids.push(h('h3', { text: t('md_prn_title') }));
      kids.push(h('ul', { class: 'hc-list hc-md-list hc-md-prn' }, d.prn.map(function (p) {
        var m = byId(d, p.medId), last = p.events.length ? p.events[p.events.length - 1] : null;
        var take = h('button', { type: 'button', class: 'hc-btn hc-btn-small hc-btn-primary', 'data-act': 'take', 'aria-label': t('md_take_now') + ': ' + m.name, text: t('md_take_now') });
        take.addEventListener('click', function () { take.disabled = true; HC.api('POST', '/api/meds/' + m.id + '/log', { status: 'taken' }).then(ctx.apply({ sel: '#hc-md-prn-' + m.id + ' [data-act="take"]' }), function (e) { take.disabled = false; ctx.fail(e); }); });
        var kidsLi = [medIcon(m), h('div', { class: 'hc-md-slot-main' }, [h('div', { class: 'hc-md-name', text: m.name }),
          h('div', { class: 'hc-md-sub hc-muted hc-small', text: [M.doseText(m), p.count ? t('md_prn_today', { n: p.count, time: M.clock(p.last, d.tz) }) : t('md_prn_none')].filter(Boolean).join(' · ') })]), h('div', { class: 'hc-md-acts' }, [take])];
        if (last) {
          var un = h('button', { type: 'button', class: 'hc-btn hc-btn-small', 'data-act': 'undo', 'aria-label': t('md_undo') + ': ' + m.name, text: t('md_undo') });
          un.addEventListener('click', function () { HC.api('POST', '/api/meds/' + m.id + '/undo', { day: d.today, slot: last.slot }).then(ctx.apply({ sel: '#hc-md-prn-' + m.id + ' [data-act="take"]' }), ctx.fail); });
          kidsLi[2].appendChild(un);
        }
        return h('li', { class: 'hc-md-slot hc-md-prnrow', id: 'hc-md-prn-' + m.id }, kidsLi);
      })));
    }
    if (d.earlier.length) {
      kids.push(h('h3', { text: t('md_earlier') }));
      kids.push(h('ul', { class: 'hc-list hc-md-list hc-md-slots hc-md-earlier' }, d.earlier.map(function (s) { return slotRow(ctx, s, s.day); })));
    }
    return h('section', { class: 'hc-card hc-md-today', id: 'hc-md-today' }, kids);
  }

  /* ---------- adherence ---------- */
  function heatmap(cells, today, n) {
    var L = M.heatLayout(cells, today), names = M.dayNames();
    var box = h('div', { class: 'hc-md-heat hc-md-heat-' + n, role: 'list', 'aria-label': t('md_heat_aria', { n: n }), style: '--cols:' + L.cols });
    for (var r = 0; r < 7; r++) { box.appendChild(h('span', { class: 'hc-md-heat-dn', 'aria-hidden': 'true', style: 'grid-row:' + (r + 1) + ';grid-column:1', text: r % 2 === 0 ? names[r] : '' })); }
    L.cells.forEach(function (c) {
      var lab = c.level === 'none' ? t('md_heat_none', { day: HC.day(c.day) }) : c.level === 'pending' ? t('md_heat_open', { day: HC.day(c.day) }) : t('md_heat_cell', { day: HC.day(c.day), a: c.taken, b: c.decided });
      box.appendChild(h('span', { class: 'hc-md-hc hc-md-l-' + c.level, role: 'listitem', 'aria-label': lab, title: lab, style: 'grid-row:' + (c.row + 1) + ';grid-column:' + (c.col + 2) + ';--i:' + c.i }));
    });
    return box;
  }
  function legend() {
    var lv = ['none', '0', '1', '2', '3', '4'];
    var labels = { none: t('md_lg_none'), '0': t('md_lg_0'), '4': t('md_lg_4') };
    return h('div', { class: 'hc-md-legend hc-small hc-muted', 'aria-hidden': 'true' }, [h('span', { text: t('md_lg_less') })].concat(lv.map(function (l) { return h('i', { class: 'hc-md-hc hc-md-l-' + l, title: labels[l] || '' }); })).concat([h('span', { text: t('md_lg_more') })]));
  }

  function adherenceCard(ctx) {
    var d = ctx.data, n = M.range;
    var host = h('section', { class: 'hc-card hc-md-adh', id: 'hc-md-adh' });
    var seg = h('div', { class: 'hc-seg', role: 'group', 'aria-label': t('md_range') });
    [30, 90].forEach(function (k) {
      var b = h('button', { type: 'button', class: 'hc-seg-b', 'aria-pressed': k === n ? 'true' : 'false', 'data-n': k, text: t('md_days', { n: k }) });
      b.addEventListener('click', function () { M.range = k; draw(ctx.main, ctx.ui, d); var el = doc.querySelector('#hc-md-adh [data-n="' + k + '"]'); if (el) { el.focus({ preventScroll: true }); } });
      seg.appendChild(b);
    });
    host.appendChild(h('div', { class: 'hc-md-adh-head' }, [h('h2', { text: t('md_adh_title') }), seg]));
    var a = n === 30 ? d.adherence.d30 : d.adherence.d90, decided = a.taken + a.skipped + a.missed;
    var top = h('div', { class: 'hc-md-adh-top' });
    top.appendChild(ring(a.pct, { size: 128, stroke: 12, label: pctText(a.pct), sub: t('md_overall'), fs: 26, aria: t('md_adh_aria', { p: pctText(a.pct), n: n }) }));
    var stats = h('div', { class: 'hc-md-stats' }, [
      statBox(t('md_taken_n'), a.taken, 'ok'), statBox(t('md_skipped_n'), a.skipped, 'skip'), statBox(t('md_missed_n'), a.missed, 'miss'),
      statBox(t('md_streak'), d.streak.current, 'streak', t('md_best_streak', { n: d.streak.best }))]);
    top.appendChild(stats);
    host.appendChild(top);
    if (decided === 0) { host.appendChild(h('p', { class: 'hc-muted hc-small', text: t('md_adh_empty') })); }
    host.appendChild(heatmap(n === 30 ? d.adherence.heat30 : d.adherence.heat90, d.today, n));
    host.appendChild(legend());
    var rows = d.items.filter(function (m) { return m.sched !== 'prn'; });
    if (rows.length) {
      host.appendChild(h('h3', { text: t('md_per_item') }));
      host.appendChild(h('ul', { class: 'hc-list hc-md-list hc-md-peritem' }, rows.map(function (m) {
        var x = n === 30 ? m.adherence.d30 : m.adherence.d90;
        var strip = h('div', { class: 'hc-md-strip', role: 'img', 'aria-label': m.name + ': ' + pctText(x.pct) }, m.heat.slice(90 - n).map(function (c, i) { return h('i', { class: 'hc-md-hc hc-md-l-' + c[0], style: '--i:' + i }); }));
        return h('li', { class: 'hc-md-peritem-row' }, [ring(x.pct, { size: 54, stroke: 6, label: x.pct === null ? '–' : Math.round(x.pct) + '', fs: 15, color: m.color, aria: m.name + ' ' + pctText(x.pct) }),
          h('div', { class: 'hc-md-slot-main' }, [h('div', { class: 'hc-md-name', text: m.name }), h('div', { class: 'hc-md-sub hc-muted hc-small', text: t('md_item_counts', { a: x.taken, b: x.taken + x.skipped + x.missed }) + (m.streak.current ? ' · ' + t(m.streak.current === 1 ? 'md_streak_1' : 'md_streak_n', { n: m.streak.current }) : '') }), strip])]);
      })));
    }
    host.appendChild(h('p', { class: 'hc-muted hc-small', text: t('md_adh_note') }));
    return host;
  }
  function statBox(label, v, cls, sub) {
    var num = h('div', { class: 'hc-md-stat-v', 'data-suffix': '', text: HC.num(v, 0) });
    countUp(num, v, 0);
    return h('div', { class: 'hc-md-stat hc-md-stat-' + cls }, [h('div', { class: 'hc-md-stat-l', text: label }), num, sub ? h('div', { class: 'hc-md-stat-s hc-small hc-muted', text: sub }) : null]);
  }

  /* ---------- my items ---------- */
  function itemsCard(ctx) {
    var d = ctx.data, kids = [h('div', { class: 'hc-md-adh-head' }, [h('h2', { text: t('md_items_title') }), ctx.ui.btn(t('md_add'), function () { editor(ctx, null); }, 'hc-btn-small')])];
    if (!d.items.length) { kids.push(h('p', { class: 'hc-muted', text: t('md_items_empty') })); }
    var list = h('ul', { class: 'hc-list hc-md-list hc-md-items' });
    d.items.forEach(function (m) {
      var flags = [];
      if (!m.started) { flags.push(chipText(t('md_starts', { day: HC.day(m.startDay) }), 'later')); }
      if (m.ended) { flags.push(chipText(t('md_ended', { day: HC.day(m.endDay) }), 'skipped')); }
      if (m.kind === 'supp') { flags.push(chipText(t('md_kind_supp'), 'upcoming')); }
      if (m.remind) { flags.push(chipText(t('md_remind_on'), 'due')); }
      var meta = [M.doseText(m), M.scheduleText(m)].filter(Boolean).join(' · ');
      var sub = [t('md_since', { day: HC.day(m.startDay), n: m.daysSince })];
      if (m.refill) { sub.push(M.refillText(m.refill)); }
      var edit = ctx.ui.btn(t('md_edit'), function () { editor(ctx, m); }, 'hc-btn-small');
      edit.setAttribute('aria-label', t('md_edit') + ': ' + m.name);
      var since = ctx.ui.btn(t('md_since_btn'), function () { openImpact(ctx, m); }, 'hc-btn-small');
      since.setAttribute('aria-label', t('md_since_btn') + ': ' + m.name);
      since.setAttribute('data-act', 'since');
      list.appendChild(h('li', { class: 'hc-md-item', 'data-med': m.id }, [medIcon(m, 22), h('div', { class: 'hc-md-slot-main' }, [h('div', { class: 'hc-md-name', text: m.name }), h('div', { class: 'hc-md-sub hc-muted hc-small', text: meta }),
        h('div', { class: 'hc-md-sub hc-muted hc-small', text: sub.join(' · ') }), flags.length ? h('div', { class: 'hc-md-flags' }, flags) : null]), h('div', { class: 'hc-md-acts' }, [since, edit])]));
    });
    kids.push(list);
    return h('section', { class: 'hc-card hc-md-itemscard', id: 'hc-md-items' }, kids);
  }
  function chipText(text, status) { var m = M.statusMeta(status); return h('span', { class: 'hc-md-chip hc-md-chip-' + status }, [icon(STATUS_PATH[m.icon], '', 13), h('span', { text: text })]); }

  /* ---------- since I started ---------- */
  function openImpact(ctx, m) {
    ctx.sinceHost.replaceChildren(h('section', { class: 'hc-card hc-md-since' }, [h('p', { class: 'hc-muted', role: 'status', text: t('md_loading') })]));
    ctx.sinceHost.scrollIntoView ? ctx.sinceHost.scrollIntoView({ block: 'start', behavior: reduced() ? 'auto' : 'smooth' }) : null;
    HC.api('GET', '/api/meds/' + m.id + '/impact').then(function (r) { M.impact = r; showImpact(ctx, r); }, function (e) { ctx.sinceHost.replaceChildren(); ctx.fail(e); });
  }
  function sparkline(m, r) {
    var W = 330, Hh = 86, P = { l: 6, r: 6, t: 8, b: 8 };
    var from = r.before.from, to = r.after.to, g = M.sparkGeometry(m.points, from, to, W, Hh, P);
    if (!g) { return null; }
    var svg = S('svg', { viewBox: '0 0 ' + W + ' ' + Hh, class: 'hc-md-spark', role: 'img', 'aria-label': t('md_spark_aria', { name: t('md_m_' + m.key), a: m.medianBefore === null ? '–' : HC.num(m.medianBefore, m.decimals), b: m.medianAfter === null ? '–' : HC.num(m.medianAfter, m.decimals), unit: m.unit }) });
    var sx = g.X(r.startDay);
    svg.appendChild(S('rect', { x: P.l, y: P.t - 4, width: Math.max(0, sx - P.l), height: Hh - P.t - P.b + 8, class: 'hc-md-spark-before', rx: 4 }));
    var before = m.points.filter(function (p) { return p[0] < r.startDay; }), after = m.points.filter(function (p) { return p[0] >= r.startDay; });
    function path(pts) { return pts.map(function (p, i) { return (i ? 'L' : 'M') + g.X(p[0]).toFixed(1) + ' ' + g.Y(p[1]).toFixed(1); }).join(' '); }
    if (before.length > 1) { svg.appendChild(S('path', { d: path(before), class: 'hc-md-spark-line hc-md-spark-l0', fill: 'none', pathLength: 1 })); }
    if (after.length > 1) { svg.appendChild(S('path', { d: path(after), class: 'hc-md-spark-line hc-md-spark-l1', fill: 'none', pathLength: 1 })); }
    function med(v, x0, x1, cls) { if (v === null || v === undefined) { return; } svg.appendChild(S('line', { x1: x0, x2: x1, y1: g.Y(v), y2: g.Y(v), class: 'hc-md-spark-med ' + cls })); }
    med(m.medianBefore, P.l, sx, 'hc-md-spark-m0'); med(m.medianAfter, sx, W - P.r, 'hc-md-spark-m1');
    svg.appendChild(S('line', { x1: sx, x2: sx, y1: 2, y2: Hh - 2, class: 'hc-md-spark-start' }));
    svg.appendChild(S('text', { x: Math.min(W - 40, sx + 4), y: 11, class: 'hc-md-spark-t', text: t('md_start_label') }));
    return svg;
  }
  function metricCard(m, r) {
    var tx = M.impactText(m), name = t('md_m_' + m.key), unit = m.unit ? ' ' + m.unit : '';
    var card = h('article', { class: 'hc-md-metric' + (m.enough ? '' : ' hc-md-metric-off') });
    card.appendChild(h('h4', { text: name }));
    if (m.medianBefore !== null && m.medianBefore !== undefined) {
      card.appendChild(h('div', { class: 'hc-md-ba' }, [h('span', { class: 'hc-md-ba-b', text: HC.num(m.medianBefore, m.decimals) }), h('span', { class: 'hc-md-ba-arrow', 'aria-hidden': 'true', text: '→' }),
        h('span', { class: 'hc-md-ba-a', text: m.medianAfter === null ? '–' : HC.num(m.medianAfter, m.decimals) }), h('span', { class: 'hc-md-ba-u hc-muted', text: unit })]));
    }
    card.appendChild(h('p', { class: 'hc-md-metric-text', text: t(tx.key, tx.params) }));
    if (m.enough) {
      card.appendChild(h('div', { class: 'hc-md-conf hc-md-conf-' + m.strength }, [h('span', { class: 'hc-md-conf-dots', 'aria-hidden': 'true', text: m.strength === 'clear' ? '●●●' : m.strength === 'likely' ? '●●○' : '●○○' }), h('span', { text: t('imp_conf_' + m.strength) })]));
      card.appendChild(h('p', { class: 'hc-muted hc-small', text: t('md_ci', { lo: HC.signed(m.ci[0], m.decimals, m.unit), hi: HC.signed(m.ci[1], m.decimals, m.unit) }) }));
      if (m.preTrend) { card.appendChild(h('p', { class: 'hc-md-warn hc-small' }, [icon(STATUS_PATH.alert, '', 14), h('span', { text: t('md_pretrend') })])); }
    }
    var sp = sparkline(m, r);
    if (sp) { card.appendChild(sp); }
    card.appendChild(h('p', { class: 'hc-muted hc-small', text: t('md_days_basis', { a: m.nBefore, b: m.nAfter }) }));
    return card;
  }
  function showImpact(ctx, r) {
    var host = ctx.sinceHost, kids = [];
    kids.push(h('div', { class: 'hc-md-adh-head' }, [h('h2', { text: t('md_since_title', { name: r.name }) }), ctx.ui.btn(t('close'), function () { M.impact = null; host.replaceChildren(); }, 'hc-btn-small')]));
    if (r.future) {
      kids.push(h('p', { class: 'hc-muted', text: t('md_since_future', { day: HC.day(r.startDay) }) }));
    } else {
      kids.push(h('p', { class: 'hc-md-since-meta' }, [t('md_since_meta', { day: HC.day(r.startDay), n: r.daysSince }), ' ', h('span', { class: 'hc-muted', text: t('md_since_windows', { a: HC.day(r.before.from), b: HC.day(r.before.to), c: HC.day(r.after.from), d: HC.day(r.after.to) }) })]));
    }
    kids.push(h('div', { class: 'hc-md-obs', role: 'note' }, [icon('M12 8v5M12 16.5v.01M12 3a9 9 0 1 0 0 18a9 9 0 0 0 0-18z', '', 18), h('p', { text: t('md_obs_note', { name: r.name }) })]));
    if (r.otherStartsNearby) { kids.push(h('p', { class: 'hc-md-warn hc-small' }, [icon(STATUS_PATH.alert, '', 14), h('span', { text: t('md_overlap', { n: r.otherStartsNearby }) })])); }
    if (r.illnessDaysLeftOut) { kids.push(h('p', { class: 'hc-muted hc-small', text: t('md_ill_left_out', { n: r.illnessDaysLeftOut }) })); }
    if (!r.future) {
      if (!r.metrics.length) { kids.push(h('p', { class: 'hc-muted', text: t('md_since_nodata') })); }
      else {
        kids.push(h('div', { class: 'hc-md-metrics' }, r.metrics.map(function (m, i) { var c = metricCard(m, r); c.style.setProperty('--i', i); return c; })));
      }
      kids.push(h('p', { class: 'hc-muted hc-small', text: t('md_since_method', { a: r.beforeDays, b: r.afterDays, n: r.minDays }) }));
    }
    kids.push(h('p', { class: 'hc-md-doctor', text: t('md_doctor') }));
    host.replaceChildren(h('section', { class: 'hc-card hc-md-since', 'aria-label': t('md_since_title', { name: r.name }) }, kids));
  }

  /* ---------- settings ---------- */
  function settingsCard(ctx) {
    var p = ctx.data.prefs, q = p.quiet;
    function save(body, focusSel) { return HC.api('PUT', '/api/meds/settings', body).then(function (d) { ctx.apply({ sel: focusSel })(d); ctx.ui.toast(t('saved')); }, ctx.fail); }
    function toggle(id, label, hint, on, onChange) {
      var cb = h('input', { type: 'checkbox', id: id, checked: on ? true : null });
      cb.addEventListener('change', function () { onChange(cb.checked); });
      return h('label', { class: 'hc-md-switch', for: id }, [cb, h('span', { class: 'hc-md-switch-t' }, [h('b', { text: label }), hint ? h('small', { class: 'hc-muted', text: hint }) : null])]);
    }
    var from = h('input', { type: 'time', value: q.from, class: 'hc-input', id: 'hc-md-qf', 'aria-label': t('md_quiet_from') }), to = h('input', { type: 'time', value: q.to, class: 'hc-input', id: 'hc-md-qt', 'aria-label': t('md_quiet_to') });
    function saveQuiet(on) { return save({ quiet: { on: on, from: from.value || '22:00', to: to.value || '07:00' } }, '#hc-md-qon'); }
    var qon = toggle('hc-md-qon', t('md_quiet'), t('md_quiet_hint'), q.on, saveQuiet);
    var times = h('div', { class: 'hc-md-quiet-times' }, [h('label', { for: 'hc-md-qf', text: t('md_quiet_from') }), from, h('label', { for: 'hc-md-qt', text: t('md_quiet_to') }), to]);
    [from, to].forEach(function (el) { el.addEventListener('change', function () { saveQuiet(doc.getElementById('hc-md-qon').checked); }); });
    var kids = [h('h2', { text: t('md_settings_title') }),
      qon, times,
      toggle('hc-md-names', t('md_names'), t('md_names_hint'), p.names, function (v) { save({ names: v }, '#hc-md-names'); }),
      toggle('hc-md-report', t('md_in_report'), t('md_in_report_hint'), p.report, function (v) { save({ report: v }, '#hc-md-report'); })];
    if (p.aiAvailable) { kids.push(toggle('hc-md-ai', t('md_ai'), t('md_ai_hint'), p.ai, function (v) { save({ ai: v }, '#hc-md-ai'); })); }
    kids.push(h('p', { class: 'hc-md-privacy hc-small' }, [icon('M6 11V8a6 6 0 0 1 12 0v3M5 11h14v9H5z', '', 16), h('span', { text: t('md_privacy') })]));
    var base = HC.rootEl().getAttribute('data-base');
    kids.push(h('div', { class: 'hc-row' }, [h('a', { class: 'hc-btn hc-btn-small', href: base + '/api/export?format=json', download: '', text: t('md_export') })]));
    return h('section', { class: 'hc-card hc-md-settings', id: 'hc-md-settings' }, kids);
  }

  /* ---------- editor (native dialog: focus trap and Escape for free) ---------- */
  function editor(ctx, m) {
    var d = ctx.data, en = d.enums, isNew = m === null;
    var v = m ? JSON.parse(JSON.stringify(m)) : { name: '', kind: 'med', dose: null, unit: 'mg', sched: 'daily', times: ['08:00'], weekdays: [1, 2, 3, 4, 5, 6, 7], startDay: d.today, endDay: null, color: en.colors[0], icon: 'pill',
      stock: null, perDose: 1, refillDays: 7, remind: false, refillAlert: true, notes: '' };
    if (!v.weekdays.length) { v.weekdays = [1, 2, 3, 4, 5]; }
    if (!v.times.length) { v.times = ['08:00']; }
    var dlg = h('dialog', { class: 'hc-md-dlg', 'aria-labelledby': 'hc-md-dlg-t' });
    var err = h('p', { class: 'hc-md-err', role: 'alert', hidden: true });
    var form = h('form', { class: 'hc-md-form', novalidate: true, method: 'dialog' });
    function field(label, input, hint, cls) { return h('label', { class: 'hc-md-f ' + (cls || '') }, [h('span', { class: 'hc-md-lbl', text: label }), input, hint ? h('small', { class: 'hc-muted', text: hint }) : null]); }
    var name = h('input', { type: 'text', name: 'name', maxlength: 80, required: true, class: 'hc-input', value: v.name, autocomplete: 'off' });
    var kind = h('select', { name: 'kind', class: 'hc-select' }, [h('option', { value: 'med', text: t('md_kind_med'), selected: v.kind === 'med' ? true : null }), h('option', { value: 'supp', text: t('md_kind_supp'), selected: v.kind === 'supp' ? true : null })]);
    var dose = h('input', { type: 'text', inputmode: 'decimal', name: 'dose', class: 'hc-input', value: v.dose === null ? '' : String(v.dose), placeholder: t('md_dose_ph') });
    var unit = h('select', { name: 'unit', class: 'hc-select', 'aria-label': t('md_unit') }, en.units.map(function (u) { return h('option', { value: u, text: M.unitLabel(u), selected: u === v.unit ? true : null }); }));
    // schedule
    var sched = v.sched;
    var schedBox = h('fieldset', { class: 'hc-md-fs' }, [h('legend', { text: t('md_schedule') })]);
    var radios = h('div', { class: 'hc-md-radios' });
    var timesBox = h('div', { class: 'hc-md-times' }), wdBox = h('div', { class: 'hc-md-wd', role: 'group', 'aria-label': t('md_weekdays') });
    var timeInputs = v.times.slice();
    function drawTimes() {
      timesBox.replaceChildren();
      timeInputs.forEach(function (tv, i) {
        var inp = h('input', { type: 'time', class: 'hc-input hc-md-time', value: tv, required: true, 'aria-label': t('md_time_n', { n: i + 1 }) });
        inp.addEventListener('input', function () { timeInputs[i] = inp.value; });
        var rm = h('button', { type: 'button', class: 'hc-btn hc-btn-small', 'aria-label': t('md_time_remove', { n: i + 1 }), text: '×', hidden: timeInputs.length < 2 ? true : null });
        rm.addEventListener('click', function () { timeInputs.splice(i, 1); drawTimes(); });
        timesBox.appendChild(h('div', { class: 'hc-md-timerow' }, [inp, rm]));
      });
      if (timeInputs.length < en.maxTimes) {
        var add = h('button', { type: 'button', class: 'hc-btn hc-btn-small', text: '+ ' + t('md_time_add') });
        add.addEventListener('click', function () { timeInputs.push('12:00'); drawTimes(); var l = timesBox.querySelectorAll('input'); if (l.length) { l[l.length - 1].focus(); } });
        timesBox.appendChild(add);
      }
    }
    var wd = v.weekdays.slice(), names = M.dayNames();
    function drawWd() {
      wdBox.replaceChildren();
      names.forEach(function (nm, i) {
        var on = wd.indexOf(i + 1) >= 0, b = h('button', { type: 'button', class: 'hc-chip' + (on ? ' hc-chip-on' : ''), 'aria-pressed': on ? 'true' : 'false', text: nm });
        b.addEventListener('click', function () { var k = wd.indexOf(i + 1); if (k >= 0) { wd.splice(k, 1); } else { wd.push(i + 1); } wd.sort(); drawWd(); var bs = wdBox.querySelectorAll('button'); bs[i].focus(); });
        wdBox.appendChild(b);
      });
    }
    function syncSched() { timesBox.hidden = sched === 'prn'; wdBox.hidden = sched !== 'weekdays'; }
    [['daily', 'md_every_day'], ['weekdays', 'md_some_days'], ['prn', 'md_prn']].forEach(function (o) {
      var id = 'hc-md-s-' + o[0], r = h('input', { type: 'radio', name: 'sched', value: o[0], id: id, checked: sched === o[0] ? true : null });
      r.addEventListener('change', function () { sched = o[0]; syncSched(); });
      radios.appendChild(h('label', { class: 'hc-md-radio', for: id }, [r, h('span', { text: t(o[1]) })]));
    });
    drawTimes(); drawWd(); syncSched();
    schedBox.appendChild(radios); schedBox.appendChild(wdBox); schedBox.appendChild(timesBox);
    schedBox.appendChild(h('small', { class: 'hc-muted', text: t('md_schedule_hint') }));
    var start = h('input', { type: 'date', name: 'startDay', class: 'hc-input', value: v.startDay, required: true }), end = h('input', { type: 'date', name: 'endDay', class: 'hc-input', value: v.endDay || '' });
    // colour and icon
    var color = v.color, iconKey = v.icon;
    var colBox = h('div', { class: 'hc-md-swatches', role: 'radiogroup', 'aria-label': t('md_color') }), icoBox = h('div', { class: 'hc-md-swatches', role: 'radiogroup', 'aria-label': t('md_icon') });
    function drawPick() {
      colBox.replaceChildren(); icoBox.replaceChildren();
      en.colors.forEach(function (c, i) {
        var b = h('button', { type: 'button', role: 'radio', class: 'hc-md-sw' + (c === color ? ' hc-md-sw-on' : ''), style: '--md:' + c, 'aria-checked': c === color ? 'true' : 'false', 'aria-label': t('md_color_n', { n: i + 1 }), tabindex: c === color ? '0' : '-1' });
        b.addEventListener('click', function () { color = c; drawPick(); colBox.querySelector('[aria-checked="true"]').focus(); preview(); }); colBox.appendChild(b);
      });
      en.icons.forEach(function (ic) {
        var b = h('button', { type: 'button', role: 'radio', class: 'hc-md-sw hc-md-sw-ico' + (ic === iconKey ? ' hc-md-sw-on' : ''), style: '--md:' + color, 'aria-checked': ic === iconKey ? 'true' : 'false', 'aria-label': t('md_icon_' + ic), tabindex: ic === iconKey ? '0' : '-1' }, [icon(ICON_PATH[ic], '', 20)]);
        b.addEventListener('click', function () { iconKey = ic; drawPick(); icoBox.querySelector('[aria-checked="true"]').focus(); preview(); }); icoBox.appendChild(b);
      });
    }
    function arrowNav(box, items, get, set) {
      box.addEventListener('keydown', function (ev) {
        var k = ev.key, d = k === 'ArrowRight' || k === 'ArrowDown' ? 1 : k === 'ArrowLeft' || k === 'ArrowUp' ? -1 : 0;
        if (!d) { return; }
        ev.preventDefault();
        var i = items.indexOf(get()); set(items[(i + d + items.length) % items.length]);
      });
    }
    arrowNav(colBox, en.colors, function () { return color; }, function (c) { color = c; drawPick(); colBox.querySelector('[aria-checked="true"]').focus(); preview(); });
    arrowNav(icoBox, en.icons, function () { return iconKey; }, function (c) { iconKey = c; drawPick(); icoBox.querySelector('[aria-checked="true"]').focus(); preview(); });
    var prev = h('div', { class: 'hc-md-prev', 'aria-hidden': 'true' });
    function preview() { prev.replaceChildren(medIcon({ color: color, icon: iconKey }, 24), h('span', { text: name.value || t('md_name') })); }
    name.addEventListener('input', preview);
    drawPick(); preview();
    // stock
    var stock = h('input', { type: 'text', inputmode: 'decimal', name: 'stock', class: 'hc-input', value: v.stock === null ? '' : String(v.stock), placeholder: t('md_stock_ph') });
    var perDose = h('input', { type: 'text', inputmode: 'decimal', name: 'perDose', class: 'hc-input', value: String(v.perDose) });
    var refillDays = h('input', { type: 'number', min: '1', max: '90', name: 'refillDays', class: 'hc-input', value: String(v.refillDays) });
    var remind = h('input', { type: 'checkbox', name: 'remind', checked: v.remind ? true : null }), refill = h('input', { type: 'checkbox', name: 'refillAlert', checked: v.refillAlert ? true : null });
    var notes = h('textarea', { name: 'notes', maxlength: 500, rows: 2, class: 'hc-input' }); notes.value = v.notes || '';
    function syncRemind() { remind.disabled = sched === 'prn'; }
    radios.addEventListener('change', syncRemind); syncRemind();
    form.appendChild(h('h2', { id: 'hc-md-dlg-t', text: isNew ? t('md_new') : t('md_edit_title') }));
    form.appendChild(prev);
    form.appendChild(field(t('md_name'), name));
    form.appendChild(h('div', { class: 'hc-md-two' }, [field(t('md_kind'), kind), field(t('md_dose'), h('div', { class: 'hc-md-inline' }, [dose, unit]))]));
    form.appendChild(schedBox);
    form.appendChild(h('div', { class: 'hc-md-two' }, [field(t('md_start'), start), field(t('md_end'), end, t('md_end_hint'))]));
    form.appendChild(h('div', { class: 'hc-md-fs' }, [h('span', { class: 'hc-md-lbl', text: t('md_color') }), colBox, h('span', { class: 'hc-md-lbl', text: t('md_icon') }), icoBox]));
    form.appendChild(h('fieldset', { class: 'hc-md-fs' }, [h('legend', { text: t('md_stock_title') }), h('div', { class: 'hc-md-two' }, [field(t('md_stock'), stock, t('md_stock_hint')), field(t('md_per_dose'), perDose)]),
      field(t('md_refill_days'), refillDays, t('md_refill_days_hint')),
      h('label', { class: 'hc-md-check' }, [refill, h('span', { text: t('md_refill_alert') })])]));
    form.appendChild(h('label', { class: 'hc-md-check' }, [remind, h('span', { text: t('md_remind') })]));
    form.appendChild(field(t('md_notes'), notes, t('md_notes_hint')));
    form.appendChild(err);
    var save = h('button', { type: 'submit', class: 'hc-btn hc-btn-primary', text: t('save') });
    var cancel = h('button', { type: 'button', class: 'hc-btn', text: t('md_cancel') });
    var foot = h('div', { class: 'hc-md-foot' }, [save, cancel]);
    if (!isNew) {
      var del = h('button', { type: 'button', class: 'hc-btn hc-btn-danger', text: t('delete') });
      del.addEventListener('click', function () {
        if (!root.confirm(t('md_delete_confirm', { name: m.name }))) { return; }
        HC.api('DELETE', '/api/meds/' + m.id).then(function (dd) { M.impact = null; dlg.close(); ctx.apply({ sel: '#hc-md-items .hc-btn' })(dd); ctx.ui.toast(t('md_deleted')); }, ctx.fail);
      });
      foot.appendChild(del);
    }
    form.appendChild(foot);
    dlg.appendChild(form);
    doc.body.appendChild(dlg);
    cancel.addEventListener('click', function () { dlg.close(); });
    dlg.addEventListener('close', function () { if (dlg.parentNode) { dlg.parentNode.removeChild(dlg); } });
    dlg.addEventListener('click', function (ev) { if (ev.target === dlg) { dlg.close(); } });
    form.addEventListener('submit', function (ev) {
      ev.preventDefault();
      err.hidden = true;
      var body = M.formBody({ name: name.value, kind: kind.value, dose: dose.value, unit: unit.value, schedule: sched, times: timeInputs, weekdays: wd, startDay: start.value, endDay: end.value, color: color, icon: iconKey,
        stock: stock.value, perDose: perDose.value, refillDays: refillDays.value, remind: remind.checked && sched !== 'prn', refillAlert: refill.checked, notes: notes.value });
      save.disabled = true;
      (isNew ? HC.api('POST', '/api/meds', body) : HC.api('PUT', '/api/meds/' + m.id, body)).then(function (dd) {
        dlg.close(); ctx.apply({ sel: '#hc-md-items .hc-btn' })(dd); ctx.ui.toast(t('md_saved'));
      }, function (e) {
        save.disabled = false;
        var f = e && e.data && e.data.fields && e.data.fields[0];
        err.textContent = f && t('md_bad_' + f) !== 'md_bad_' + f ? t('md_bad_' + f) : ctx.ui.errText(e);
        err.hidden = false;
        var inp = f && form.elements[f === 'schedule' ? 'sched' : f]; if (inp && inp.focus) { inp.focus(); }
      });
    });
    dlg.showModal();
    name.focus();
  }

  /* ---------- Today tab: a small card with the progress of the day (only when there are items) ---------- */
  M.todayCard = function (ui) {
    var slot = h('div', { class: 'hc-md-todayslot' });
    HC.api('GET', '/api/meds').then(function (d) {
      if (!d.items.length) { slot.remove(); return; }
      var c = d.todayCounts, total = c.taken + c.skipped + c.missed + c.pending, due = d.slots.filter(function (s) { return s.status === 'due' || s.status === 'missed'; }).length;
      slot.appendChild(h('a', { class: 'hc-card hc-md-mini', href: '#meds', 'aria-label': t('md_title') + ': ' + (total ? t('md_ring_aria', { a: c.taken, b: total }) : t('md_none_today')) }, [
        ring(total ? 100 * c.taken / total : null, { size: 56, stroke: 7, label: total ? c.taken + '/' + total : '–', fs: 14, aria: '' }),
        h('div', { class: 'hc-md-slot-main' }, [h('div', { class: 'hc-md-name', text: t('md_title') }), h('div', { class: 'hc-md-sub hc-muted hc-small', text: due ? t('md_due_now', { n: due }) : (total ? t('md_taken_of', { a: c.taken, b: total }) : t('md_none_today')) })]),
        h('span', { class: 'hc-md-go', 'aria-hidden': 'true', text: '›' })]));
    }, function () { slot.remove(); });
    return slot;
  };

  /* ---------- doctor report / share page section (read-only) ---------- */
  M.reportSection = function (m) {
    if (!m || !m.items || !m.items.length) { return null; }
    var rows = m.items.map(function (i) {
      return h('tr', {}, [h('td', {}, [h('b', { text: i.name }), i.kind === 'supp' ? h('span', { class: 'hc-muted hc-small', text: ' · ' + t('md_kind_supp') }) : null]),
        h('td', { text: M.doseText(i) || '–' }), h('td', { text: M.scheduleText(i) }), h('td', { text: HC.day(i.startDay) + (i.endDay ? ' – ' + HC.day(i.endDay) : '') }),
        h('td', { class: 'hc-num', text: i.adherence30 === null || i.adherence30 === undefined ? '–' : pctText(i.adherence30) })]);
    });
    return h('section', { class: 'hc-rep-meds' }, [h('h2', { text: t('md_rep_title') }), h('div', { class: 'hc-scroll' }, [h('table', { class: 'hc-table hc-small' }, [
      h('thead', {}, [h('tr', {}, [t('md_rep_item'), t('md_dose'), t('md_schedule'), t('md_rep_period'), t('md_rep_adh')].map(function (x) { return h('th', { text: x }); }))]), h('tbody', {}, rows)])]),
      h('p', { class: 'hc-muted hc-small', text: t('md_rep_note') })]);
  };

  if (typeof module === 'object' && module.exports) {
    module.exports = { statusMeta: M.statusMeta, ringDash: M.ringDash, clock: M.clock, doseText: M.doseText, scheduleText: M.scheduleText, relative: M.relative, refillText: M.refillText, heatLayout: M.heatLayout,
      sparkGeometry: M.sparkGeometry, impactText: M.impactText, formBody: M.formBody, unitLabel: M.unitLabel };
  }
})(typeof self !== 'undefined' ? self : this);
