/* Health Check – "Emergency pass" (Notfallpass / Pass di emergenza / Pase de emergencia): the facts a paramedic needs on a public page without login.
 * In the app: a credit card sized wallet card (3D flip: front with name, age, blood group, allergies; back with the QR code), a pulsing heart line,
 * a live "as the paramedic sees it" preview in a phone frame, a completeness ring with concrete hints, the link (create, replace, revoke, expiry),
 * the access log, and "take it with you": print view (85.6 x 54 mm, cut marks, 2 copies per A4), lock screen image (PNG via canvas) and copy link.
 * The server (Domain/Emergency*.php, Controller/EmergencyController.php) validates, stores and renders the public page; this file draws the app view.
 * The link token is shown only once by the server; the browser can keep it for the card and the exports (opt-out, this browser only).
 * Plain DOM + SVG + CSS, no dependencies, text only through textContent. The 3D flip has a flat fallback (reduced motion, no preserve-3d support).
 * Pure helpers are exported (HC.emergency._pure) for node tests. */
(function (root) {
  'use strict';
  var HC = root.HC = root.HC || {}, h = HC.h;
  var t = function (k, p) { return HC.i18n.t(k, p); };
  var doc = root.document;
  var NS = 'http://www.w3.org/2000/svg';
  var E = HC.emergency = { S: null };

  /* ====================================================== pure helpers ====================================================== */
  var BLOOD = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', '0+', '0-'];
  var SHOW = ['name', 'age', 'blood', 'allergies', 'conditions', 'implants', 'donor', 'meds', 'contacts', 'doctor', 'note'];
  var WEIGHTS = { name: 10, age: 5, blood: 20, allergies: 15, conditions: 10, implants: 5, contacts: 20, meds: 10, doctor: 5 };
  var HINT_ORDER = ['contacts', 'blood', 'allergies', 'conditions', 'meds', 'name', 'age', 'implants', 'doctor'];
  var LIMITS = { list: 20, item: 60, contacts: 3, name: 40, note: 300, extra: 10 };
  var LOCK = { w: 1170, h: 2532 };
  var CARD_MM = { w: 85.6, h: 54 };
  var LOCK_FIELDS = ['name', 'age', 'blood', 'allergies', 'conditions', 'implants', 'meds', 'contact', 'donor', 'note'];
  var LOCK_DEFAULT = ['blood', 'allergies'];
  var UNIT = { iu: 'IU', mg: 'mg', mcg: 'mcg', g: 'g', ml: 'ml' };

  function blank() {
    var show = {}; SHOW.forEach(function (k) { show[k] = k !== 'meds'; });
    return { name: '', birthYear: null, blood: '', allergies: [], conditions: [], implants: [], donor: '', medsLive: false, medsExtra: [],
      none: { allergies: false, conditions: false, meds: false }, contacts: [], doctor: { name: '', phone: '' }, lang: 'auto', note: '', show: show };
  }
  function copy(o) { return JSON.parse(JSON.stringify(o)); }
  /* comparable text of a form: empty contact rows do not count */
  function norm(d) { var c = copy(d); c.contacts = (c.contacts || []).filter(function (x) { return x && (x.name || x.phone || x.relation); }); return JSON.stringify(c); }
  function lines(s) { return String(s || '').split(/[\r\n]+/).map(function (x) { return x.trim(); }).filter(Boolean); }
  /* same rule as Domain/Emergency::phone(): optional +, digits and the usual separators; "00" counts as "+"; 3 to 15 digits. Returns the tel: form or '' */
  function tel(v) {
    var s = String(v || '').trim();
    if (!/^\+?\(?[0-9][0-9 ()\-.\/]*$/.test(s)) { return ''; }
    var plus = s.charAt(0) === '+', d = s.replace(/\D/g, '');
    if (!plus && d.indexOf('00') === 0) { plus = true; d = d.slice(2); }
    return d.length >= 3 && d.length <= 15 ? (plus ? '+' : '') + d : '';
  }
  function doseText(m) {
    if (m.text) { return m.text; }
    if (m.dose === null || m.dose === undefined) { return ''; }
    return (HC.num ? HC.num(m.dose, m.dose % 1 ? 1 : 0) : String(m.dose)) + (UNIT[m.unit] ? ' ' + UNIT[m.unit] : (m.unit ? ' ' + m.unit : ''));
  }
  /* what the page may show: only fields whose switch is on and that have content (same rules as Domain/Emergency::view) */
  function buildView(d, activeMeds, year) {
    var on = function (k) { return d.show && d.show[k] === true; }, v = {};
    if (on('name') && d.name) { v.name = d.name; }
    if (on('age') && d.birthYear) { v.age = Math.max(0, year - d.birthYear); }
    if (on('blood') && d.blood) { v.blood = d.blood; }
    ['allergies', 'conditions', 'implants'].forEach(function (k) {
      if (!on(k)) { return; }
      if (d[k].length) { v[k] = d[k].slice(); } else if (k !== 'implants' && d.none[k]) { v[k + 'None'] = true; }
    });
    if (on('donor') && d.donor) { v.donor = d.donor; }
    if (on('meds')) {
      var m = [];
      if (d.medsLive) { (activeMeds || []).forEach(function (a) { m.push({ name: a.name, text: doseText(a) }); }); }
      d.medsExtra.forEach(function (x) { m.push({ name: x, text: '' }); });
      if (m.length) { v.meds = m; } else if (d.none.meds) { v.medsNone = true; }
    }
    if (on('contacts')) {
      var c = d.contacts.filter(function (x) { return x.name || x.phone || x.relation; });
      if (c.length) { v.contacts = c.map(function (x) { return { name: x.name, relation: x.relation, phone: x.phone, tel: tel(x.phone) }; }); }
    }
    if (on('doctor') && (d.doctor.name || d.doctor.phone)) { v.doctor = { name: d.doctor.name, phone: d.doctor.phone, tel: tel(d.doctor.phone) }; }
    if (on('note') && d.note) { v.note = d.note; }
    return v;
  }
  /* completeness 0..100 and hint keys, same weights as Domain/Emergency::completeness */
  function completeness(d, activeCount) {
    var on = function (k) { return !d.show || d.show[k] !== false; };
    var p = {
      name: !!d.name && on('name'), age: !!d.birthYear && on('age'), blood: !!d.blood && on('blood'),
      allergies: (d.allergies.length > 0 || d.none.allergies) && on('allergies'), conditions: (d.conditions.length > 0 || d.none.conditions) && on('conditions'),
      implants: (d.implants.length > 0 || !!d.donor) && (on('implants') || on('donor')), contacts: false,
      meds: ((d.medsLive && activeCount > 0) || d.medsExtra.length > 0 || d.none.meds) && on('meds'), doctor: !!(d.doctor.name || d.doctor.phone) && on('doctor')
    };
    var score = 0;
    Object.keys(p).forEach(function (k) { if (p[k]) { score += WEIGHTS[k]; } });
    var n = d.contacts.filter(function (x) { return x.name || x.phone || x.relation; }).length;
    if (on('contacts')) { p.contacts = n >= 1; score += n >= 1 ? 15 : 0; score += n >= 2 ? 5 : 0; }
    var hints = HINT_ORDER.filter(function (k) { return !p[k]; });
    if (p.contacts && n < 2 && on('contacts')) { hints.push('contact2'); }
    return { score: score, hints: hints };
  }
  /* the lines of the lock screen image and the printed card, from the ticked fields: [{k, label, text, big}] */
  function textLines(d, activeMeds, year, fields, lbl) {
    var out = [], has = function (k) { return fields.indexOf(k) >= 0; };
    if (has('name') && d.name) { out.push({ k: 'name', label: '', text: d.name, big: true }); }
    if (has('age') && d.birthYear) { out.push({ k: 'age', label: '', text: lbl.age + ': ' + lbl.ageText.replace('{n}', Math.max(0, year - d.birthYear)), small: true }); }
    if (has('blood') && d.blood) { out.push({ k: 'blood', label: lbl.blood, text: d.blood, badge: true }); }
    if (has('allergies')) {
      if (d.allergies.length) { out.push({ k: 'allergies', label: lbl.allergies, text: d.allergies.join(' · '), alert: true }); } else if (d.none.allergies) { out.push({ k: 'allergies', label: lbl.allergies, text: lbl.allergiesNone }); }
    }
    if (has('conditions') && d.conditions.length) { out.push({ k: 'conditions', label: lbl.conditions, text: d.conditions.join(' · ') }); }
    if (has('implants') && d.implants.length) { out.push({ k: 'implants', label: lbl.implants, text: d.implants.join(' · '), alert: true }); }
    if (has('meds')) {
      var m = [];
      if (d.medsLive) { (activeMeds || []).forEach(function (a) { m.push((a.name + ' ' + doseText(a)).trim()); }); }
      d.medsExtra.forEach(function (x) { m.push(x); });
      if (m.length) { out.push({ k: 'meds', label: lbl.meds, text: m.join(' · ') }); }
    }
    if (has('contact')) {
      var c = d.contacts.filter(function (x) { return x.phone; })[0];
      if (c) { out.push({ k: 'contact', label: lbl.contact, text: ((c.name ? c.name + ' ' : '') + c.phone).trim() }); }
    }
    if (has('donor') && d.donor) { out.push({ k: 'donor', label: lbl.donor, text: d.donor === 'yes' ? lbl.yes : lbl.no }); }
    if (has('note') && d.note) { out.push({ k: 'note', label: lbl.note, text: d.note.replace(/\s*\n\s*/g, ' · ') }); }
    return out;
  }
  /* word wrap with a measuring function (so it can be tested without a canvas): returns the lines, at most maxLines, the last one ends with an ellipsis if cut */
  function wrap(text, maxWidth, measure, maxLines) {
    var words = String(text).split(/\s+/).filter(Boolean), out = [], cur = '';
    words.forEach(function (w) {
      var tryIt = cur ? cur + ' ' + w : w;
      if (measure(tryIt) <= maxWidth || !cur) { cur = tryIt; } else { out.push(cur); cur = w; }
    });
    if (cur) { out.push(cur); }
    if (maxLines && out.length > maxLines) {
      out = out.slice(0, maxLines);
      var last = out[maxLines - 1];
      while (last.length > 1 && measure(last + '…') > maxWidth) { last = last.slice(0, -1); }
      out[maxLines - 1] = last + '…';
    }
    return out;
  }
  function linkOk(u) { return typeof u === 'string' && u.length < 400 && /^https?:\/\/[^\s"'<>]+\/e\/[A-Za-z0-9]{32}$/.test(u); }
  /* the link stored on this device counts only while it is the server's current link */
  function storedLink(raw, linkCreatedAt, status) {
    var j; try { j = JSON.parse(raw); } catch (e) { return null; }
    if (!j || status !== 'active' || !linkOk(j.url) || j.at !== linkCreatedAt) { return null; }
    return j.url;
  }
  function trimTo(s, n) { s = String(s || ''); return s.length > n ? s.slice(0, n) : s; }

  /* ====================================================== small DOM helpers ====================================================== */
  function s(tag, attrs, kids) {
    var el = doc.createElementNS(NS, tag);
    Object.keys(attrs || {}).forEach(function (k) { el.setAttribute(k, attrs[k]); });
    (kids || []).forEach(function (c) { el.appendChild(c); });
    return el;
  }
  function reduced() { try { return root.matchMedia('(prefers-reduced-motion: reduce)').matches; } catch (e) { return false; } }
  function flat3d() {
    try { return reduced() || !(root.CSS && root.CSS.supports && root.CSS.supports('transform-style', 'preserve-3d') && root.CSS.supports('backface-visibility', 'hidden')); } catch (e) { return true; }
  }
  function fieldLabel(k) { return t('em.pv.' + (k === 'age' ? 'age' : k)); }
  function lbl() {
    return { age: t('em.pv.age'), ageText: t('em.card.age'), blood: t('em.pv.blood'), allergies: t('em.pv.allergies'), allergiesNone: t('em.pv.allergies_none'), conditions: t('em.pv.conditions'),
      implants: t('em.pv.implants'), meds: t('em.pv.meds'), contact: t('em.lock.f_contact'), donor: t('em.pv.donor'), yes: t('em.ed.yes'), no: t('em.ed.no'), note: t('em.pv.note') };
  }
  function year() { return new Date().getFullYear(); }
  function heartSvg(cls) {
    var sv = s('svg', { viewBox: '0 0 120 36', class: cls || 'hc-em-heart', 'aria-hidden': 'true', focusable: 'false' });
    sv.appendChild(s('path', { class: 'hc-em-heart-base', d: 'M2 20h30l7-14 11 28 9-18 5 4h54', fill: 'none', 'stroke-width': '3', 'stroke-linecap': 'round', 'stroke-linejoin': 'round' }));
    sv.appendChild(s('path', { class: 'hc-em-heart-live', d: 'M2 20h30l7-14 11 28 9-18 5 4h54', fill: 'none', 'stroke-width': '3.4', 'stroke-linecap': 'round', 'stroke-linejoin': 'round', pathLength: '100' }));
    return sv;
  }

  /* ====================================================== the wallet card ====================================================== */
  function cardFront(model) {
    var a = model.allergies.slice(0, 3), more = model.allergies.length - a.length;
    return h('div', { class: 'hc-em-face hc-em-front', 'aria-label': t('em.card.front') }, [
      h('div', { class: 'hc-em-card-top' }, [heartSvg('hc-em-heart hc-em-heart-card'), h('span', { text: t('em.card.label') })]),
      h('div', { class: 'hc-em-card-main' }, [
        h('div', { class: 'hc-em-card-id' }, [
          h('div', { class: 'hc-em-card-name' + (model.name ? '' : ' is-empty'), text: model.name || t('em.card.noname') }),
          model.age !== null ? h('div', { class: 'hc-em-card-age', text: t('em.card.age', { n: model.age }) }) : null]),
        model.blood ? h('div', { class: 'hc-em-card-blood', 'aria-label': t('em.pv.blood') + ' ' + model.blood }, [h('small', { text: t('em.card.blood') }), h('b', { text: model.blood })]) : null]),
      a.length || model.allergiesNone ? h('div', { class: 'hc-em-card-all' }, [h('small', { text: t('em.card.allergies') }),
        h('span', { text: a.length ? a.join(' · ') + (more > 0 ? ' +' + more : '') : t('em.pv.allergies_none') })]) : null]);
  }
  function cardModel(d, year_) {
    var v = buildView(d, [], year_);
    return { name: d.name, age: d.birthYear ? Math.max(0, year_ - d.birthYear) : null, blood: d.blood, allergies: d.allergies, allergiesNone: !d.allergies.length && d.none.allergies, v: v };
  }
  function qrNode(url, scale, animate) {
    var host = h('div', { class: 'hc-em-qr', role: 'img', 'aria-label': t('em.card.qr_label') });
    try { root.HCQR.render(host, root.HCQR.encode(url, 'M'), { scale: scale || 4, quiet: 1, fg: '#000', bg: '#fff', animate: !!animate, duration: 700, title: t('em.card.qr_label') }); } catch (e) { host.textContent = ''; }
    return host;
  }
  function cardBack(url, animate) {
    var inner = url ? [qrNode(url, 4, animate), h('div', { class: 'hc-em-back-text' }, [h('strong', { text: t('em.card.scan') }), h('span', { text: t('em.card.label') })])]
      : [h('div', { class: 'hc-em-noqr' }, [h('strong', { text: t('em.card.nolink') }), h('span', { text: t('em.card.nolink_hint') })])];
    return h('div', { class: 'hc-em-face hc-em-back', 'aria-label': t('em.card.back') }, [h('div', { class: 'hc-em-back-row' }, inner)]);
  }

  /* ====================================================== phone preview (what the page shows) ====================================================== */
  function pvBox(cls, title, children) { return h('section', { class: 'hc-em-pv-box ' + cls }, [h('h4', { text: title })].concat(children)); }
  function pvList(a) { return h('ul', {}, a.map(function (x) { return h('li', { text: x }); })); }
  function previewNode(v, updatedAt) {
    var kids = [];
    var top = h('header', { class: 'hc-em-pv-top' }, [h('div', { class: 'hc-em-pv-k' }, [heartSvg('hc-em-pv-heart'), h('span', { text: t('em.pv.title_page') })])]);
    if (v.name) { top.appendChild(h('div', { class: 'hc-em-pv-name', text: v.name })); }
    if (v.age !== undefined) { top.appendChild(h('div', { class: 'hc-em-pv-sub', text: t('em.pv.age') + ' ' + v.age + ' ' + t('em.pv.years') })); }
    kids.push(top);
    var main = h('div', { class: 'hc-em-pv-main' });
    if (v.blood) { main.appendChild(h('div', { class: 'hc-em-pv-blood' }, [h('span', { text: t('em.pv.blood') }), h('b', { text: v.blood })])); }
    if (v.allergies) { main.appendChild(pvBox('is-alert', t('em.pv.allergies'), [pvList(v.allergies)])); } else if (v.allergiesNone) { main.appendChild(pvBox('', t('em.pv.allergies'), [h('p', { text: t('em.pv.allergies_none') })])); }
    if (v.conditions) { main.appendChild(pvBox('', t('em.pv.conditions'), [pvList(v.conditions)])); } else if (v.conditionsNone) { main.appendChild(pvBox('', t('em.pv.conditions'), [h('p', { text: t('em.pv.conditions_none') })])); }
    if (v.implants) { main.appendChild(pvBox('is-alert', t('em.pv.implants'), [pvList(v.implants)])); }
    if (v.meds) { main.appendChild(pvBox('', t('em.pv.meds'), [pvList(v.meds.map(function (m) { return (m.name + ' ' + (m.text || '')).trim(); }))])); } else if (v.medsNone) { main.appendChild(pvBox('', t('em.pv.meds'), [h('p', { text: t('em.pv.meds_none') })])); }
    if (v.donor) { main.appendChild(pvBox('', t('em.pv.donor'), [h('p', { text: v.donor === 'yes' ? t('em.ed.yes') : t('em.ed.no') })])); }
    function call(c) {
      return c.tel ? h('span', { class: 'hc-em-pv-call' }, [h('small', { text: t('em.pv.call') }), c.phone]) : h('p', { text: c.phone });
    }
    if (v.contacts) {
      main.appendChild(pvBox('', t('em.pv.contacts'), v.contacts.map(function (c) {
        return h('div', {}, [(c.name || c.relation) ? h('div', { class: 'hc-em-pv-who', text: c.name + (c.relation ? ' (' + c.relation + ')' : '') }) : null, call(c)]);
      })));
    }
    if (v.doctor) { main.appendChild(pvBox('', t('em.pv.doctor'), [v.doctor.name ? h('div', { class: 'hc-em-pv-who', text: v.doctor.name }) : null, v.doctor.phone ? call(v.doctor) : null])); }
    if (v.note) { main.appendChild(pvBox('', t('em.pv.note'), [h('p', { class: 'hc-em-pv-note', text: v.note })])); }
    if (!main.firstChild) { main.appendChild(h('p', { class: 'hc-em-pv-empty', text: t('em.pv.empty') })); }
    main.appendChild(h('p', { class: 'hc-em-pv-foot' }, [h('b', { text: t('em.pv.updated') + ': ' + (updatedAt ? HC.day(new Date(updatedAt * 1000).toISOString().slice(0, 10)) : HC.day(new Date().toISOString().slice(0, 10))) }), t('em.pv.disclaimer')]));
    kids.push(main);
    return kids;
  }

  /* ====================================================== editor widgets ====================================================== */
  function sw(checked, label, onchange) {
    var inp = h('input', { type: 'checkbox', role: 'switch', class: 'hc-em-sw-in', 'aria-label': label });
    inp.checked = !!checked;
    inp.addEventListener('change', function () { onchange(inp.checked); });
    return h('label', { class: 'hc-em-sw', title: label }, [inp, h('span', { class: 'hc-em-sw-track', 'aria-hidden': 'true' }), h('span', { class: 'hc-em-sw-text', text: t('em.ed.show') })]);
  }
  function field(S, key, label, control, hint, extraTop) {
    var head = h('div', { class: 'hc-em-field-head' }, [h('span', { class: 'hc-em-field-label', text: label }), key ? sw(S.data.show[key], label + ' – ' + t('em.ed.show'), function (on) { S.data.show[key] = on; S.touch(); }) : null]);
    return h('div', { class: 'hc-em-field' + (key ? ' hc-em-field-' + key : '') }, [head, extraTop || null, control, hint ? h('div', { class: 'hc-muted hc-small', text: hint }) : null]);
  }
  function textInput(S, get, set, opts) {
    var inp = h('input', { type: opts.type || 'text', class: 'hc-input', maxlength: opts.max, autocomplete: 'off', placeholder: opts.ph || null, inputmode: opts.mode || null, 'aria-label': opts.label || null, 'data-f': opts.f || null });
    inp.value = get() === null || get() === undefined ? '' : String(get());
    inp.addEventListener('input', function () { set(inp.value); S.touch(); });
    return inp;
  }
  function listEditor(S, key, ph) {
    var list = S.data[key], wrap_ = h('div', { class: 'hc-em-list' }), chips = h('div', { class: 'hc-em-chips' });
    var inp = h('input', { type: 'text', class: 'hc-input', maxlength: LIMITS.item, placeholder: ph, autocomplete: 'off', 'aria-label': t('em.ed.' + key), 'data-f': key });
    var count = h('span', { class: 'hc-muted hc-small' });
    function draw() {
      HC.clear(chips);
      list.forEach(function (x, i) {
        var b = h('button', { type: 'button', class: 'hc-em-chip', 'aria-label': t('em.ed.remove') + ': ' + x }, [h('span', { text: x }), h('i', { 'aria-hidden': 'true', text: '×' })]);
        b.addEventListener('click', function () { list.splice(i, 1); draw(); S.touch(); });
        chips.appendChild(b);
      });
      count.textContent = t('em.ed.items_left', { n: list.length, max: LIMITS.list });
      inp.disabled = list.length >= LIMITS.list;
    }
    function add(text) {
      String(text).split(/[\r\n,;]+/).forEach(function (raw) {
        var x = raw.replace(/\s+/g, ' ').trim().slice(0, LIMITS.item);
        if (x && list.length < LIMITS.list && !list.some(function (y) { return y.toLowerCase() === x.toLowerCase(); })) { list.push(x); }
      });
      inp.value = ''; draw(); S.touch();
    }
    inp.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ',') { e.preventDefault(); if (inp.value.trim()) { add(inp.value); } } });
    inp.addEventListener('blur', function () { if (inp.value.trim()) { add(inp.value); } });
    inp.addEventListener('paste', function (e) {
      var tx = e.clipboardData && e.clipboardData.getData('text'); if (tx && /[\r\n,;]/.test(tx)) { e.preventDefault(); add(tx); }
    });
    wrap_.appendChild(chips); wrap_.appendChild(inp); wrap_.appendChild(count);
    draw();
    wrap_.redraw = draw;
    return wrap_;
  }
  function noneBox(S, key) {
    var inp = h('input', { type: 'checkbox', 'data-f': 'none-' + key });
    inp.checked = !!S.data.none[key];
    inp.addEventListener('change', function () { S.data.none[key] = inp.checked; S.touch(); });
    return h('label', { class: 'hc-em-check' }, [inp, h('span', { text: t('em.ed.none_' + key) })]);
  }
  function selectEl(S, opts, get, set, label, f) {
    var sel = h('select', { class: 'hc-input', 'aria-label': label, 'data-f': f || null });
    opts.forEach(function (o) { sel.appendChild(h('option', { value: o[0], text: o[1] })); });
    sel.value = get();
    sel.addEventListener('change', function () { set(sel.value); S.touch(); });
    return sel;
  }

  /* ====================================================== API + storage ====================================================== */
  function linkKey() { var el = HC.rootEl(); return 'hc-em-link:' + ((el && el.getAttribute('data-uid')) || ''); }
  function loadLink(S) {
    var raw = HC.store('get', linkKey());
    S.link = raw ? storedLink(raw, S.meta.link.createdAt, S.meta.status) : null;
    if (raw && !S.link) { try { root.localStorage.removeItem(linkKey()); } catch (e) { /* ignore */ } }
  }
  function forgetLink(S) { try { root.localStorage.removeItem(linkKey()); } catch (e) { /* ignore */ } S.link = null; }
  function errMsg(ui, e) {
    var k = 'em.err.' + (e && e.code);
    return HC.i18n.t(k) !== k ? t(k) : ui.errText(e);
  }
  function fmtDate(ts) { return ts ? HC.dateTime(ts) : '–'; }
  function copyText(text, ui) {
    function fallback() {
      var ta = h('textarea', { style: 'position:fixed;left:-9999px;top:0', 'aria-hidden': 'true' }); ta.value = text; doc.body.appendChild(ta); ta.select();
      var ok = false; try { ok = doc.execCommand('copy'); } catch (e) { ok = false; }
      ta.remove(); ui.toast(ok ? t('em.link.copied') : t('em.link.copy_fail'), !ok);
    }
    try { if (root.navigator.clipboard && root.navigator.clipboard.writeText) { root.navigator.clipboard.writeText(text).then(function () { ui.toast(t('em.link.copied')); }, fallback); return; } } catch (e) { /* fall through */ }
    fallback();
  }

  /* ====================================================== print sheet ====================================================== */
  function marks() {
    var w = CARD_MM.w + 10, hh = CARD_MM.h + 10, L = 3.2, sv = s('svg', { class: 'hc-em-marks', viewBox: '0 0 ' + w + ' ' + hh, 'aria-hidden': 'true' });
    [[5, 5, -1, -1], [w - 5, 5, 1, -1], [5, hh - 5, -1, 1], [w - 5, hh - 5, 1, 1]].forEach(function (c) {
      sv.appendChild(s('path', { d: 'M' + (c[0] + c[2] * 1) + ' ' + c[1] + 'h' + (c[2] * L) + 'M' + c[0] + ' ' + (c[1] + c[3] * 1) + 'v' + (c[3] * L), fill: 'none', stroke: '#000', 'stroke-width': '0.2' }));
    });
    return sv;
  }
  function printCard(inner) { return h('div', { class: 'hc-em-pc' }, [marks(), h('div', { class: 'hc-em-pc-card hc-em-card' }, [inner])]); }
  function printFront(S) {
    var d = S.data, y = year(), v = buildView(d, S.meta.activeMeds, y);
    var mini = ['implants', 'conditions'].filter(function (k) { return v[k] && v[k].length; }).map(function (k) { return fieldLabel(k) + ': ' + v[k].join(', '); });
    var c0 = v.contacts && v.contacts.filter(function (c) { return c.phone; })[0];
    return h('div', { class: 'hc-em-face hc-em-front hc-em-print-face' }, [
      h('div', { class: 'hc-em-card-top' }, [heartSvg('hc-em-heart hc-em-heart-card'), h('span', { text: t('em.card.label') })]),
      h('div', { class: 'hc-em-card-main' }, [
        h('div', { class: 'hc-em-card-id' }, [h('div', { class: 'hc-em-card-name', text: v.name || '' }), v.age !== undefined ? h('div', { class: 'hc-em-card-age', text: t('em.card.age', { n: v.age }) }) : null]),
        v.blood ? h('div', { class: 'hc-em-card-blood' }, [h('small', { text: t('em.card.blood') }), h('b', { text: v.blood })]) : null]),
      v.allergies ? h('div', { class: 'hc-em-card-all' }, [h('small', { text: t('em.card.allergies') }), h('span', { text: v.allergies.join(' · ') })]) : (v.allergiesNone ? h('div', { class: 'hc-em-card-all' }, [h('small', { text: t('em.card.allergies') }), h('span', { text: t('em.pv.allergies_none') })]) : null),
      mini.length ? h('div', { class: 'hc-em-card-mini', text: mini.join(' · ') }) : null,
      c0 ? h('div', { class: 'hc-em-card-mini hc-em-card-contact', text: (c0.name ? c0.name + ' ' : '') + c0.phone }) : null]);
  }
  function printBack(S) {
    var kids = S.link ? [qrNode(S.link, 4, false), h('div', { class: 'hc-em-back-text' }, [h('strong', { text: t('em.card.scan') }), h('span', { text: t('em.card.label') }),
      h('span', { class: 'hc-em-card-mini', text: t('em.print.updated', { d: HC.day(new Date((S.meta.updatedAt || Date.now() / 1000) * 1000).toISOString().slice(0, 10)) }) })])]
      : [h('div', { class: 'hc-em-noqr' }, [h('strong', { text: t('em.card.nolink') }), h('span', { text: t('em.print.noqr') })])];
    return h('div', { class: 'hc-em-face hc-em-back hc-em-print-face' }, [h('div', { class: 'hc-em-back-row' }, kids)]);
  }
  function openPrint(S, ui) {
    closePrint();
    var sheet = h('div', { class: 'hc-em-sheet' }, [0, 1].map(function () { return h('div', { class: 'hc-em-sheet-row' }, [printCard(printFront(S)), printCard(printBack(S))]); }));
    var bar = h('div', { class: 'hc-em-print-bar' }, [h('strong', { text: t('em.print.title') }), h('span', { class: 'hc-muted hc-small', text: t('em.print.cut') }),
      ui.btn(t('em.print.button'), function () { root.print(); }, 'hc-btn-primary'), ui.btn(t('em.print.close'), closePrint)]);
    var wrap_ = h('div', { class: 'hc-em-sheet-wrap' }, [sheet]);
    var ov = h('div', { class: 'hc-em-print-overlay', role: 'dialog', 'aria-modal': 'true', 'aria-label': t('em.print.title') }, [bar, h('div', { class: 'hc-em-print-scroll' }, [wrap_])]);
    doc.body.appendChild(ov); doc.body.classList.add('hc-em-printing');
    // on a narrow screen the A4 sheet is shown scaled down (printing always uses the real size)
    var px = 210 * 96 / 25.4, sc = Math.min(1, (root.innerWidth - 28) / px);
    wrap_.style.width = Math.round(px * sc) + 'px'; wrap_.style.height = Math.round(297 * 96 / 25.4 * sc) + 'px'; wrap_.style.margin = '0 auto'; sheet.style.transform = 'scale(' + sc + ')';
    S.printEl = ov;
    var first = bar.querySelector('button'); if (first) { first.focus(); }
    E._esc = function (e) { if (e.key === 'Escape') { closePrint(); } };
    doc.addEventListener('keydown', E._esc);
  }
  function closePrint() {
    var S = E.S;
    if (S && S.printEl && S.printEl.parentNode) { S.printEl.parentNode.removeChild(S.printEl); }
    if (S) { S.printEl = null; }
    doc.body.classList.remove('hc-em-printing');
    if (E._esc) { doc.removeEventListener('keydown', E._esc); E._esc = null; }
  }

  /* ====================================================== lock screen image (canvas) ====================================================== */
  function drawLock(S, fields) {
    var c = doc.createElement('canvas'); c.width = LOCK.w; c.height = LOCK.h;
    var x = c.getContext('2d'), W = LOCK.w, F = '-apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif';
    var g = x.createLinearGradient(0, 0, 0, LOCK.h); g.addColorStop(0, '#2a0507'); g.addColorStop(1, '#0c0203');
    x.fillStyle = g; x.fillRect(0, 0, W, LOCK.h);
    var y = 720, pad = 90, inner = W - 2 * pad;
    // heart line header
    x.strokeStyle = '#ff5a5f'; x.lineWidth = 9; x.lineCap = 'round'; x.lineJoin = 'round'; x.beginPath();
    var hx = pad, hy = y + 40; x.moveTo(hx, hy); x.lineTo(hx + 120, hy); x.lineTo(hx + 150, hy - 55); x.lineTo(hx + 195, hy + 55); x.lineTo(hx + 230, hy - 15); x.lineTo(hx + 250, hy + 5); x.lineTo(hx + 330, hy); x.stroke();
    x.fillStyle = '#fff'; x.font = '800 54px ' + F; x.textBaseline = 'middle'; x.fillText(t('em.card.label'), hx + 370, hy);
    y += 110;
    var L = textLines(S.data, S.meta.activeMeds, year(), fields, lbl()), measure = function (txt) { return x.measureText(txt).width; }, bottomLimit = 1650;
    for (var li = 0; li < L.length; li++) {
      var ln = L[li];
      if (ln.badge) {
        if (y + 220 > bottomLimit) { break; }
        x.fillStyle = '#d3161c'; x.beginPath(); x.roundRect ? x.roundRect(pad, y, inner, 200, 40) : x.rect(pad, y, inner, 200); x.fill();
        x.fillStyle = '#ffd7d8'; x.font = '700 42px ' + F; x.textAlign = 'left'; x.textBaseline = 'middle'; x.fillText(ln.label.toUpperCase(), pad + 50, y + 100);
        x.fillStyle = '#fff'; x.font = '900 170px ' + F; x.textAlign = 'right'; x.fillText(ln.text, pad + inner - 50, y + 106); x.textAlign = 'left';
        y += 236; continue;
      }
      var size = ln.big ? 88 : ln.alert ? 60 : ln.small ? 50 : 52;
      x.textBaseline = 'alphabetic'; x.textAlign = 'left';
      x.font = (ln.big ? '800 ' : ln.alert ? '800 ' : '600 ') + size + 'px ' + F;
      var rows = wrap(ln.text, inner, measure, ln.big ? 2 : 3), need = (ln.label ? 46 : 0) + rows.length * Math.round(size * 1.2) + 28;
      if (y + need > bottomLimit) { break; }
      if (ln.label) { x.fillStyle = ln.alert ? '#ff8a8e' : '#d9b8b9'; x.font = '700 34px ' + F; x.fillText(ln.label.toUpperCase(), pad, y + 34); y += 46; x.font = (ln.alert ? '800 ' : '600 ') + size + 'px ' + F; }
      x.fillStyle = ln.small ? '#f3d9da' : '#fff';
      rows.forEach(function (r) { x.fillText(r, pad, y + size); y += Math.round(size * 1.2); });
      y += 28;
    }
    // QR on a white plate
    var qrSize = 560, qx = (W - qrSize) / 2, qy = 1760;
    x.fillStyle = '#fff'; x.beginPath(); x.roundRect ? x.roundRect(qx - 40, qy - 40, qrSize + 80, qrSize + 80, 48) : x.rect(qx - 40, qy - 40, qrSize + 80, qrSize + 80); x.fill();
    var qr = root.HCQR.encode(S.link, 'M'), quiet = 1, mod = Math.floor(qrSize / (qr.size + 2 * quiet)), off = qx + Math.floor((qrSize - mod * (qr.size + 2 * quiet)) / 2) + quiet * mod, offY = qy + Math.floor((qrSize - mod * (qr.size + 2 * quiet)) / 2) + quiet * mod;
    x.fillStyle = '#000';
    qr.modules.forEach(function (row, yy) { row.forEach(function (v, xx) { if (v === 1) { x.fillRect(off + xx * mod, offY + yy * mod, mod, mod); } }); });
    x.fillStyle = '#fff'; x.font = '700 48px ' + F; x.textAlign = 'center'; x.textBaseline = 'alphabetic';
    x.fillText(t('em.lock.scan'), W / 2, qy + qrSize + 120);
    x.fillStyle = '#d9b8b9'; x.font = '500 38px ' + F;
    x.fillText(String(S.link).replace(/^https?:\/\//, '').replace(/\/e\/[A-Za-z0-9]{32}$/, '/e/…'), W / 2, qy + qrSize + 178);
    return c;
  }

  /* ====================================================== the tab ====================================================== */
  E.destroy = function () {
    var S = E.S;
    closePrint();
    if (S) { S.alive = false; if (S.raf) { root.cancelAnimationFrame(S.raf); } }
    E.S = null;
  };

  function moreTab() {
    Array.prototype.forEach.call(doc.querySelectorAll('.hc-tab'), function (a) { a.setAttribute('aria-selected', a.getAttribute('data-tab') === 'more' ? 'true' : 'false'); });
  }

  E.view = function (main, ui) {
    E.destroy();
    moreTab();
    var S = E.S = { alive: true, data: blank(), meta: null, link: null, fresh: null, dirty: false, flipped: false, lockFields: LOCK_DEFAULT.slice(), remember: true };
    HC.clear(main).appendChild(h('div', { class: 'hc-card hc-em-loading', 'aria-busy': 'true', text: t('em.loading') }));
    HC.api('GET', '/api/emergency').then(function (st) {
      if (!S.alive) { return; }
      S.meta = st; S.data = copy(st.data); S.snapshot = norm(st.data); loadLink(S);
      build(main, ui, S);
    }, function (e) {
      if (!S.alive) { return; }
      HC.clear(main).appendChild(ui.card(t('em.title'), [h('p', { text: errMsg(ui, e) }), ui.btn(t('em.retry'), function () { E.view(main, ui); })]));
    });
  };

  function build(main, ui, S) {
    HC.clear(main);
    var root_ = h('div', { class: 'hc-em' });
    main.appendChild(root_);
    var els = {};

    /* ----- hero: heart line, intro, completeness ring ----- */
    var ringHost = h('div', { class: 'hc-em-ring' }), hintEl = h('p', { class: 'hc-em-hint' });
    var hero = h('section', { class: 'hc-card hc-em-hero' }, [
      h('div', { class: 'hc-em-hero-line' }, [heartSvg('hc-em-heart hc-em-heart-hero')]),
      h('div', { class: 'hc-em-hero-grid' }, [ringHost, h('div', { class: 'hc-em-hero-text' }, [h('h2', { class: 'hc-em-h', text: t('em.title') }), h('p', { class: 'hc-em-intro', text: t('em.intro') }), hintEl])])]);
    root_.appendChild(hero);
    function drawRing(score) {
      HC.clear(ringHost);
      var r = 44, circ = 2 * Math.PI * r, sv = s('svg', { viewBox: '0 0 110 110', class: 'hc-em-ring-svg', role: 'img', 'aria-label': t('em.ring.aria', { n: score }) });
      sv.appendChild(s('circle', { cx: 55, cy: 55, r: r, fill: 'none', 'stroke-width': 10, class: 'hc-em-ring-track' }));
      var arc = s('circle', { cx: 55, cy: 55, r: r, fill: 'none', 'stroke-width': 10, 'stroke-linecap': 'round', class: 'hc-em-ring-arc', transform: 'rotate(-90 55 55)', 'stroke-dasharray': (circ * score / 100).toFixed(1) + ' ' + circ.toFixed(1) });
      sv.appendChild(arc);
      var tx = s('text', { x: 55, y: 62, 'text-anchor': 'middle', class: 'hc-em-ring-num' }); tx.textContent = score + '%'; sv.appendChild(tx);
      ringHost.appendChild(sv);
    }

    /* ----- wallet card + preview ----- */
    var cardWrap = h('div', { class: 'hc-em-flip' + (flat3d() ? ' is-flat' : '') }), cardIn = h('div', { class: 'hc-em-flip-in' });
    cardWrap.appendChild(cardIn);
    var flipBtn = h('button', { type: 'button', class: 'hc-btn hc-em-flipbtn', 'aria-pressed': 'false', text: t('em.card.flip') });
    function setFlip(on) {
      S.flipped = on; cardWrap.classList.toggle('is-flipped', on); flipBtn.setAttribute('aria-pressed', on ? 'true' : 'false');
      if (on && S.link && !S.qrDone) { drawCard(true); S.qrDone = true; }
    }
    flipBtn.addEventListener('click', function () { setFlip(!S.flipped); });
    cardWrap.addEventListener('click', function (e) { if (e.target !== flipBtn) { setFlip(!S.flipped); } });
    function drawCard(animate) {
      HC.clear(cardIn);
      cardIn.appendChild(cardFront(cardModel(S.data, year())));
      cardIn.appendChild(cardBack(S.link, animate));
    }
    var phone = h('div', { class: 'hc-em-phone', role: 'group', 'aria-label': t('em.pv.title') }, [h('div', { class: 'hc-em-phone-notch', 'aria-hidden': 'true' }), els.screen = h('div', { class: 'hc-em-screen' })]);
    root_.appendChild(h('div', { class: 'hc-em-stage' }, [
      h('section', { class: 'hc-card hc-em-cardbox' }, [h('div', { class: 'hc-em-cardstage' }, [cardWrap]), h('div', { class: 'hc-row hc-em-cardrow' }, [flipBtn]),
        S.link ? null : h('p', { class: 'hc-muted hc-small hc-em-cardnote', text: t('em.card.nolink_hint') })]),
      h('section', { class: 'hc-card hc-em-pvbox' }, [h('h2', { text: t('em.pv.title') }), h('p', { class: 'hc-muted hc-small', text: t('em.pv.sub') }), h('div', { class: 'hc-em-phonewrap' }, [phone])])]));
    S.cardNote = root_.querySelector('.hc-em-cardnote');

    /* ----- editor ----- */
    var saveMsg = h('span', { class: 'hc-muted hc-small', role: 'status', 'aria-live': 'polite' });
    var saveBtn = ui.btn(t('em.ed.save'), save, 'hc-btn-primary');
    var d = S.data;
    var medsPreview = h('div', { class: 'hc-muted hc-small' });
    function medsInfo() {
      var a = S.meta.activeMeds || [];
      medsPreview.textContent = a.length ? t('em.ed.meds_active', { names: a.map(function (m) { return (m.name + ' ' + (m.text || '')).trim(); }).join(', ') }) : t('em.ed.meds_no_active');
    }
    medsInfo();
    var liveBox = h('input', { type: 'checkbox', 'data-f': 'medsLive' }); liveBox.checked = d.medsLive;
    liveBox.addEventListener('change', function () { d.medsLive = liveBox.checked; S.touch(); });
    var extra = h('textarea', { class: 'hc-input hc-em-ta', rows: 3, maxlength: 700, 'aria-label': t('em.ed.meds_extra'), 'data-f': 'medsExtra' }); extra.value = d.medsExtra.join('\n');
    extra.addEventListener('input', function () { d.medsExtra = lines(extra.value).map(function (x) { return x.slice(0, LIMITS.item); }).slice(0, LIMITS.extra); S.touch(); });
    var note = h('textarea', { class: 'hc-input hc-em-ta', rows: 3, maxlength: LIMITS.note, 'aria-label': t('em.ed.note'), 'data-f': 'note' }); note.value = d.note;
    var noteCount = h('span', { class: 'hc-muted hc-small' });
    note.addEventListener('input', function () { d.note = note.value; noteCount.textContent = t('em.ed.note_hint', { n: note.value.length }); S.touch(); });
    noteCount.textContent = t('em.ed.note_hint', { n: d.note.length });
    var contactsHost = h('div', { class: 'hc-em-contacts' });
    for (var ci = 0; ci < LIMITS.contacts; ci++) {
      (function (i) {
        d.contacts[i] = d.contacts[i] || { name: '', relation: '', phone: '' };
        var cc = d.contacts[i];
        contactsHost.appendChild(h('div', { class: 'hc-em-contact' }, [
          textInput(S, function () { return cc.name; }, function (v) { cc.name = v; }, { max: LIMITS.name, ph: t('em.ed.c_name'), label: t('em.ed.c_name') + ' ' + (i + 1), f: 'c' + i + 'name' }),
          textInput(S, function () { return cc.relation; }, function (v) { cc.relation = v; }, { max: 30, ph: t('em.ed.c_rel'), label: t('em.ed.c_rel') + ' ' + (i + 1), f: 'c' + i + 'rel' }),
          textInput(S, function () { return cc.phone; }, function (v) { cc.phone = v; }, { max: 40, ph: t('em.ed.c_phone'), type: 'tel', mode: 'tel', label: t('em.ed.c_phone') + ' ' + (i + 1), f: 'c' + i + 'phone' })]));
      })(ci);
    }
    var yes = [['', t('em.ed.donor_unspec')], ['yes', t('em.ed.yes')], ['no', t('em.ed.no')]];
    var langs = [['auto', t('em.ed.lang_auto')], ['en', 'English'], ['de', 'Deutsch'], ['it', 'Italiano']];
    var bloods = [['', t('em.ed.blood_unknown')]].concat(BLOOD.map(function (b) { return [b, b]; }));
    var form = h('form', { class: 'hc-em-form', novalidate: 'novalidate' }, [
      field(S, 'name', t('em.ed.name'), textInput(S, function () { return d.name; }, function (v) { d.name = v; }, { max: LIMITS.name, ph: t('em.ed.name_ph'), f: 'name', label: t('em.ed.name') }), t('em.ed.name_hint')),
      h('div', { class: 'hc-em-two' }, [
        field(S, 'age', t('em.ed.birth'), textInput(S, function () { return d.birthYear; }, function (v) { d.birthYear = /^\d{4}$/.test(v.trim()) ? parseInt(v, 10) : (v.trim() === '' ? null : v.trim()); }, { max: 4, type: 'text', mode: 'numeric', ph: '1980', f: 'birthYear', label: t('em.ed.birth') }), t('em.ed.birth_hint')),
        field(S, 'blood', t('em.ed.blood'), selectEl(S, bloods, function () { return d.blood; }, function (v) { d.blood = v; }, t('em.ed.blood'), 'blood'))]),
      field(S, 'allergies', t('em.ed.allergies'), listEditor(S, 'allergies', t('em.ed.allergies_ph')), null, noneBox(S, 'allergies')),
      field(S, 'conditions', t('em.ed.conditions'), listEditor(S, 'conditions', t('em.ed.conditions_ph')), null, noneBox(S, 'conditions')),
      field(S, 'implants', t('em.ed.implants'), listEditor(S, 'implants', t('em.ed.implants_ph'))),
      field(S, 'donor', t('em.ed.donor'), selectEl(S, yes, function () { return d.donor; }, function (v) { d.donor = v; }, t('em.ed.donor'), 'donor')),
      field(S, 'meds', t('em.ed.meds'), h('div', { class: 'hc-em-meds' }, [h('label', { class: 'hc-em-check' }, [liveBox, h('span', { text: t('em.ed.meds_live') })]),
        h('div', { class: 'hc-muted hc-small', text: t('em.ed.meds_live_hint') }), medsPreview, h('label', { class: 'hc-em-sub' }, [h('span', { text: t('em.ed.meds_extra') }), extra]), noneBox(S, 'meds')])),
      field(S, 'contacts', t('em.ed.contacts'), contactsHost),
      field(S, 'doctor', t('em.ed.doctor'), h('div', { class: 'hc-em-contact hc-em-doctor' }, [
        textInput(S, function () { return d.doctor.name; }, function (v) { d.doctor.name = v; }, { max: LIMITS.name, ph: t('em.ed.c_name'), label: t('em.ed.doctor') + ' ' + t('em.ed.c_name'), f: 'docname' }),
        textInput(S, function () { return d.doctor.phone; }, function (v) { d.doctor.phone = v; }, { max: 40, ph: t('em.ed.c_phone'), type: 'tel', mode: 'tel', label: t('em.ed.doctor') + ' ' + t('em.ed.c_phone'), f: 'docphone' })])),
      field(S, 'note', t('em.ed.note'), h('div', {}, [note, noteCount])),
      field(S, null, t('em.ed.lang'), selectEl(S, langs, function () { return d.lang; }, function (v) { d.lang = v; }, t('em.ed.lang'), 'lang')),
      h('div', { class: 'hc-row hc-em-savebar' }, [saveBtn, saveMsg])]);
    form.addEventListener('submit', function (e) { e.preventDefault(); save(); });
    root_.appendChild(ui.card(t('em.ed.title'), [h('p', { class: 'hc-muted hc-small', text: t('em.ed.intro') }), form], { id: 'hc-em-editor', cls: 'hc-em-editor' }));

    /* ----- link + access log ----- */
    var linkHost = h('div', { class: 'hc-em-linkhost' });
    root_.appendChild(ui.card(t('em.link.title'), [linkHost], { id: 'hc-em-link' }));

    /* ----- take it with you ----- */
    var takeHost = h('div', { class: 'hc-em-take' });
    root_.appendChild(ui.card(t('em.take.title'), [takeHost], { id: 'hc-em-take' }));

    /* ----- privacy ----- */
    root_.appendChild(ui.card(t('em.priv.title'), [h('ul', { class: 'hc-em-priv' }, [1, 2, 3, 4, 5, 6].map(function (i) { return h('li', { text: t('em.priv.p' + i) }); })),
      h('div', { class: 'hc-row' }, [ui.btn(t('em.del.button'), function () {
        if (!root.confirm(t('em.del.confirm'))) { return; }
        HC.api('DELETE', '/api/emergency').then(function () { forgetLink(S); ui.toast(t('em.del.done')); E.view(main, ui); }, function (e) { ui.toast(errMsg(ui, e), true); });
      }, 'hc-btn-danger hc-btn-small')])], { cls: 'hc-em-privacy', id: 'hc-em-privacy' }));

    /* ----- drawing ----- */
    function refresh() {
      S.raf = 0;
      if (!S.alive) { return; }
      var y = year(), v = buildView(S.data, S.meta.activeMeds, y), c = completeness(S.data, (S.meta.activeMeds || []).length);
      drawRing(c.score);
      hero.querySelector('.hc-em-hero-text h2').textContent = t('em.complete.title', { n: c.score });
      hintEl.textContent = c.hints.length ? t('em.complete.next', { hint: t('em.hint.' + c.hints[0]) }) : t('em.complete.done');
      HC.clear(els.screen); previewNode(v, S.meta.updatedAt).forEach(function (n) { els.screen.appendChild(n); });
      var flipped = S.flipped; drawCard(false); cardWrap.classList.toggle('is-flipped', flipped);
      S.dirty = norm(S.data) !== S.snapshot;
      saveMsg.textContent = S.dirty ? t('em.ed.dirty') : '';
      saveBtn.disabled = !S.dirty;
    }
    S.touch = function () { if (!S.raf) { S.raf = root.requestAnimationFrame(refresh); } };

    function save() {
      saveBtn.disabled = true;
      HC.api('PUT', '/api/emergency', copy(S.data)).then(function (st) {
        if (!S.alive) { return; }
        S.meta = st; S.data = copy(st.data); S.snapshot = norm(st.data);
        var y = root.pageYOffset;
        build(main, ui, S); // the server's cleaned values replace the form (also drops empty rows)
        root.scrollTo(0, y);
        ui.toast(t('em.ed.saved'));
      }, function (e) { saveBtn.disabled = false; saveMsg.textContent = errMsg(ui, e); ui.toast(errMsg(ui, e), true); });
    }

    /* ----- link card ----- */
    function drawLinkCard() {
      HC.clear(linkHost);
      var m = S.meta, st = m.status, L = m.link;
      linkHost.appendChild(h('div', { class: 'hc-em-status hc-em-status-' + st, role: 'status' }, [h('i', { class: 'hc-em-dot', 'aria-hidden': 'true' }),
        h('span', { text: st === 'active' ? t('em.link.active') : st === 'expired' ? t('em.link.expired', { d: fmtDate(L.expiresAt) }) : st === 'revoked' ? t('em.link.revoked', { d: fmtDate(L.revokedAt) }) : t('em.link.none') })]));
      if (st === 'active') {
        linkHost.appendChild(h('p', { class: 'hc-muted hc-small', text: (L.expiresAt ? t('em.link.valid_until', { d: fmtDate(L.expiresAt) }) : t('em.link.never')) + ' · ' + t('em.link.created', { d: fmtDate(L.createdAt) }) }));
      }
      if (S.fresh) {
        var urlBox = h('code', { class: 'hc-secret hc-em-url', text: S.fresh.url, 'data-testid': 'em-url' });
        linkHost.appendChild(h('div', { class: 'hc-banner hc-banner-info hc-em-fresh' }, [h('strong', { text: t('em.link.once') }), h('p', { class: 'hc-small', text: t('em.link.once_text') }), urlBox,
          h('div', { class: 'hc-row' }, [ui.btn(t('em.link.copy'), function () { copyText(S.fresh.url, ui); }, 'hc-btn-small')]),
          h('label', { class: 'hc-em-check' }, [(function () { var c = h('input', { type: 'checkbox', 'data-f': 'remember' }); c.checked = S.remember; c.addEventListener('change', function () { S.remember = c.checked; remember(); }); return c; })(), h('span', { text: t('em.link.remember') })]),
          h('div', { class: 'hc-muted hc-small', text: t('em.link.remember_hint') })]));
      } else if (S.link) {
        linkHost.appendChild(h('div', { class: 'hc-row hc-em-linkrow' }, [h('span', { class: 'hc-muted hc-small', text: t('em.link.url_label') + ':' }), h('code', { class: 'hc-secret hc-em-url', text: S.link.replace(/\/e\/[A-Za-z0-9]{32}$/, '/e/…') }),
          ui.btn(t('em.link.copy'), function () { copyText(S.link, ui); }, 'hc-btn-small'), ui.btn(t('em.link.forget'), function () { forgetLink(S); drawLinkCard(); drawCard(false); drawTake(); ui.toast(t('em.link.forgotten')); }, 'hc-btn-small')]));
      }
      // validity + create
      var exp = h('select', { class: 'hc-input hc-em-exp', 'aria-label': t('em.link.valid'), 'data-f': 'expiry' }, [['never', t('em.link.never')], ['1y', t('em.link.1y')], ['custom', t('em.link.custom')]].map(function (o) { return h('option', { value: o[0], text: o[1] }); }));
      var until = h('input', { type: 'date', class: 'hc-input hc-em-until', 'aria-label': t('em.link.until'), hidden: true, 'data-f': 'until' });
      var untilLab = h('label', { class: 'hc-field', hidden: true }, [h('span', { text: t('em.link.until') }), until]);
      exp.addEventListener('change', function () { until.hidden = exp.value !== 'custom'; untilLab.hidden = until.hidden; });
      var create = ui.btn(st === 'active' ? t('em.link.regen') : t('em.link.create'), function () {
        if (st === 'active' && !root.confirm(t('em.link.regen_confirm'))) { return; }
        create.disabled = true;
        HC.api('POST', '/api/emergency/token', { expiry: exp.value, until: until.value }).then(function (r) {
          S.meta = r.state; S.fresh = { url: r.url }; S.link = r.url; S.qrDone = false; remember(); S.touch(); drawLinkCard(); drawTake(); drawCard(false); cardWrap.classList.toggle('is-flipped', S.flipped);
          if (S.cardNote) { S.cardNote.hidden = true; }
          ui.toast(t('em.link.created_done'));
          if (S.flipped) { drawCard(true); }
        }, function (e) { create.disabled = false; ui.toast(errMsg(ui, e), true); });
      }, 'hc-btn-primary');
      var ctl = h('div', { class: 'hc-em-linkctl' }, [h('label', { class: 'hc-field' }, [h('span', { text: t('em.link.valid') }), exp]), untilLab,
        h('div', { class: 'hc-row' }, [create, st === 'active' ? ui.btn(t('em.link.revoke'), function () {
          if (!root.confirm(t('em.link.revoke_confirm'))) { return; }
          HC.api('DELETE', '/api/emergency/token').then(function (r) { S.meta = r; S.fresh = null; forgetLink(S); drawLinkCard(); drawTake(); drawCard(false); ui.toast(t('em.link.revoked_done')); }, function (e) { ui.toast(errMsg(ui, e), true); });
        }, 'hc-btn-danger') : null])]);
      linkHost.appendChild(ctl);
      // access log
      var o = m.opens, log = h('div', { class: 'hc-em-log' }, [h('h3', { text: t('em.log.title') }),
        h('p', { class: 'hc-em-logsum', 'data-testid': 'em-opens', text: o.count ? (o.count === 1 ? t('em.log.once', { d: fmtDate(o.last) }) : t('em.log.many', { n: o.count, d: fmtDate(o.last) })) : t('em.log.never') })]);
      if (o.log.length) {
        log.appendChild(h('ul', { class: 'hc-em-loglist' }, o.log.slice(0, 8).map(function (x) { return h('li', {}, [h('span', { text: fmtDate(x.at) }), h('span', { class: 'hc-muted', text: t('em.log.' + (['phone', 'tablet', 'desktop', 'bot'].indexOf(x.device) >= 0 ? x.device : 'unknown')) })]); })));
      }
      var nb = h('input', { type: 'checkbox', 'data-f': 'notify' }); nb.checked = m.notify;
      nb.addEventListener('change', function () { HC.api('PUT', '/api/emergency/settings', { notify: nb.checked }).then(function (r) { S.meta = r; }, function (e) { nb.checked = !nb.checked; ui.toast(errMsg(ui, e), true); }); });
      log.appendChild(h('label', { class: 'hc-em-check' }, [nb, h('span', { text: t('em.log.notify') })]));
      log.appendChild(h('div', { class: 'hc-muted hc-small', text: t('em.log.notify_hint') + ' ' + t('em.log.note') }));
      linkHost.appendChild(log);
    }
    function remember() {
      if (!S.fresh) { return; }
      try {
        if (S.remember) { root.localStorage.setItem(linkKey(), JSON.stringify({ url: S.fresh.url, at: S.meta.link.createdAt })); } else { root.localStorage.removeItem(linkKey()); }
      } catch (e) { /* private mode: the link just stays on screen until reload */ }
    }

    /* ----- take it with you ----- */
    function drawTake() {
      HC.clear(takeHost);
      var hasLink = !!S.link;
      var printBtn = ui.btn(t('em.take.print'), function () { openPrint(S, ui); }, 'hc-btn-primary');
      var copyBtn = ui.btn(t('em.take.copy'), function () { copyText(S.link, ui); });
      copyBtn.disabled = !hasLink;
      var checks = h('div', { class: 'hc-em-lockfields' }, LOCK_FIELDS.map(function (f) {
        var c = h('input', { type: 'checkbox', 'data-f': 'lock-' + f }); c.checked = S.lockFields.indexOf(f) >= 0;
        c.addEventListener('change', function () { S.lockFields = LOCK_FIELDS.filter(function (k) { var el = takeHost.querySelector('[data-f="lock-' + k + '"]'); return el && el.checked; }); preview(); });
        return h('label', { class: 'hc-em-check' }, [c, h('span', { text: t('em.lock.f_' + f) })]);
      }));
      var cv = h('div', { class: 'hc-em-lockprev' });
      var dl = ui.btn(t('em.take.lock_download'), function () {
        var c = drawLock(S, S.lockFields);
        c.toBlob(function (b) {
          if (!b) { return; }
          var a = h('a', { href: root.URL.createObjectURL(b), download: 'emergency-pass-lockscreen.png' }); doc.body.appendChild(a); a.click(); a.remove();
          root.setTimeout(function () { root.URL.revokeObjectURL(a.href); }, 2000); ui.toast(t('em.take.lock_done'));
        }, 'image/png');
      }, 'hc-btn-primary');
      dl.setAttribute('data-testid', 'em-lock-download'); dl.disabled = !hasLink;
      function preview() {
        HC.clear(cv);
        if (!hasLink) { return; }
        try { var c = drawLock(S, S.lockFields); c.className = 'hc-em-lockcanvas'; c.setAttribute('role', 'img'); c.setAttribute('aria-label', t('em.take.lock')); cv.appendChild(c); } catch (e) { /* canvas not available */ }
      }
      takeHost.appendChild(h('div', { class: 'hc-em-takegrid' }, [
        h('div', { class: 'hc-em-takecol' }, [h('h3', { text: t('em.take.print') }), h('p', { class: 'hc-muted hc-small', text: t('em.take.print_hint') }), h('div', { class: 'hc-row' }, [printBtn, copyBtn]),
          hasLink ? null : h('p', { class: 'hc-muted hc-small', text: t('em.take.nolink') })]),
        h('div', { class: 'hc-em-takecol' }, [h('h3', { text: t('em.take.lock') }), h('p', { class: 'hc-muted hc-small', text: t('em.take.lock_hint') }),
          h('div', { class: 'hc-banner hc-banner-warn hc-em-lockwarn', role: 'note', text: t('em.take.lock_warn') }), checks, h('div', { class: 'hc-row' }, [dl]), cv])]));
      preview();
    }

    drawLinkCard(); drawTake(); refresh();
    if (S.cardNote && S.link) { S.cardNote.hidden = true; }
  }

  /* ====================================================== entry cards (Today, More) ====================================================== */
  E.todayCard = function (ui) {
    var slot = h('div', { class: 'hc-em-todayslot' });
    HC.api('GET', '/api/emergency').then(function (st) {
      var c = st.completeness.score, started = c > 0 || st.status !== 'none';
      slot.appendChild(h('a', { class: 'hc-card hc-em-mini', href: '#emergency', 'aria-label': t('em.today.title') + ': ' + (started ? t('em.today.state', { n: c, state: st.status === 'active' ? t('em.today.state_active') : t('em.today.state_off') }) : t('em.today.none')) }, [
        h('span', { class: 'hc-em-mini-ico', 'aria-hidden': 'true' }, [heartSvg('hc-em-heart hc-em-heart-mini')]),
        h('div', { class: 'hc-em-mini-main' }, [h('div', { class: 'hc-em-mini-title', text: t('em.today.title') }),
          h('div', { class: 'hc-muted hc-small', text: started ? t('em.today.state', { n: c, state: st.status === 'active' ? t('em.today.state_active') : t('em.today.state_off') }) : t('em.today.none') })]),
        h('span', { class: 'hc-em-mini-go', 'aria-hidden': 'true', text: '›' })]));
    }, function () { slot.remove(); });
    return slot;
  };
  E.moreCard = function (ui) {
    return h('a', { class: 'hc-card hc-em-mini hc-em-more', href: '#emergency' }, [
      h('span', { class: 'hc-em-mini-ico', 'aria-hidden': 'true' }, [heartSvg('hc-em-heart hc-em-heart-mini')]),
      h('div', { class: 'hc-em-mini-main' }, [h('div', { class: 'hc-em-mini-title', text: t('em.title') }), h('div', { class: 'hc-muted hc-small', text: t('em.more.text') })]),
      h('span', { class: 'hc-em-mini-go', 'aria-hidden': 'true', text: '›' })]);
  };

  E._pure = { blank: blank, tel: tel, buildView: buildView, completeness: completeness, textLines: textLines, wrap: wrap, linkOk: linkOk, storedLink: storedLink, doseText: doseText,
    BLOOD: BLOOD, SHOW: SHOW, WEIGHTS: WEIGHTS, LIMITS: LIMITS, LOCK: LOCK, LOCK_FIELDS: LOCK_FIELDS, LOCK_DEFAULT: LOCK_DEFAULT, CARD_MM: CARD_MM, trimTo: trimTo, lines: lines };
  if (typeof module === 'object' && module.exports) { module.exports = E; }
})(typeof self !== 'undefined' ? self : this);
