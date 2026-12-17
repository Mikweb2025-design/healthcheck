/* Health Check – "Check-ups & vaccinations" (Vorsorge & Impfpass / Prevenzione e vaccini / Prevención y vacunas): a private planner.
 * In the app: a progress ring "Up to date x %" with counters, a timeline sorted by urgency (colour AND symbol AND text for every status), one tap for
 * "Done today" or a date picker, the history of dates, quick add with typical-interval presets (two taps), a custom entry, reminder settings and a
 * printable vaccination record (A4). The server (Domain/Prevention.php, Controller/PreventController.php) validates, stores and computes every due
 * date and status; this file only draws what it gets and sends the person's input back. No medical advice: presets are typical intervals only.
 * Plain DOM + SVG + CSS, no dependencies, text only through textContent. Pure helpers are exported (HC.prevent._pure) for node tests. */
(function (root) {
  'use strict';
  var HC = root.HC = root.HC || {}, h = HC.h;
  var t = function (k, p) { return HC.i18n.t(k, p); };
  var doc = root.document;
  var NS = 'http://www.w3.org/2000/svg';
  var P = HC.prevent = { S: null };

  /* ====================================================== pure helpers ====================================================== */
  var STATUSES = ['overdue', 'soon', 'never', 'ok', 'done'];
  var KINDS = ['vaccine', 'checkup'];
  var LIMITS = { items: 80, dates: 40, name: 60, note: 200, dateNote: 120, interval: 600 };
  var LEADS = [0, 14, 30, 60];
  var SOON_DAYS = 60;
  var INTERVALS = [0, 3, 6, 12, 24, 36, 60, 120];
  var ERR_FIELDS = ['name', 'kind', 'interval', 'next', 'note', 'done', 'date', 'preset', 'remind', 'lead'];

  function pad(n) { return (n < 10 ? '0' : '') + n; }
  function isoOf(d) { return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()); }
  /* strict YYYY-MM-DD that exists in the calendar (same rule as Domain/Prevention::validDate, without the 1900 floor check on purpose: the server decides) */
  function validDate(s) {
    var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(s || ''));
    if (!m) { return false; }
    var y = +m[1], mo = +m[2], d = +m[3], dt = new Date(Date.UTC(y, mo - 1, d));
    return y >= 1900 && dt.getUTCFullYear() === y && dt.getUTCMonth() === mo - 1 && dt.getUTCDate() === d;
  }
  /* "in 3 months" / "overdue for 12 days": the unit grows with the distance (days up to 60, then months, from two years on years) */
  function relParts(days) {
    if (days === null || days === undefined || isNaN(days)) { return null; }
    if (days === 0) { return { dir: 'today', unit: '', n: 0 }; }
    var dir = days > 0 ? 'in' : 'ago', a = Math.abs(days), unit = 'd', n = a;
    if (a > SOON_DAYS) {
      var mo = Math.round(a / 30.4375);
      if (mo >= 24) { unit = 'y'; n = Math.round(a / 365.25); } else { unit = 'm'; n = mo; }
    }
    return { dir: dir, unit: unit, n: n };
  }
  function relText(days) {
    var r = relParts(days);
    if (!r) { return ''; }
    if (r.dir === 'today') { return t('pv.rel.today'); }
    return t('pv.rel.' + r.dir + '_' + r.unit + (r.n === 1 ? '1' : 'n'), { n: r.n });
  }
  /* repeat interval in months as words: 0 = one-time, whole years as years */
  function ivText(months) {
    months = +months || 0;
    if (months === 0) { return t('pv.iv.once'); }
    if (months % 12 === 0) { var y = months / 12; return t('pv.iv.y' + (y === 1 ? '1' : 'n'), { n: y }); }
    return t('pv.iv.m' + (months === 1 ? '1' : 'n'), { n: months });
  }
  /* options of the interval select: the usual ones plus the current value when it is another one */
  function ivOptions(current) {
    var o = INTERVALS.slice();
    if (typeof current === 'number' && current >= 0 && current <= LIMITS.interval && o.indexOf(current) < 0) { o.push(current); o.sort(function (a, b) { return a - b; }); }
    return o;
  }
  function statusMeta(status) {
    var s = STATUSES.indexOf(status) >= 0 ? status : 'never';
    return { status: s, key: 'pv.st.' + s, cls: 'hc-pv-st-' + s, icon: s };
  }
  function nameOf(item) { return item.preset ? t('pv.p.' + item.preset) : item.name; }
  /* the two lines under the name: last date and next due / appointment with its distance */
  function lines(item) {
    var out = { last: item.last ? t('pv.last', { date: HC.day(item.last) }) : t('pv.last_none'), next: null };
    if (item.due) {
      out.next = t(item.dueSource === 'appointment' ? 'pv.next_ap' : 'pv.next_iv', { date: HC.day(item.due) }) + ' · ' + relText(item.days);
    } else if (item.last && item.interval === 0) {
      out.next = t('pv.once');
    }
    return out;
  }
  /* what the Today card says, or '' when nothing is overdue or due soon (then there is no card) */
  function todayLine(sum) {
    if (!sum || !(sum.overdue + sum.soon > 0)) { return ''; }
    var parts = [];
    if (sum.overdue) { parts.push(t('pv.today.over', { n: sum.overdue })); }
    if (sum.soon) { parts.push(t('pv.today.soon', { n: sum.soon })); }
    return parts.join(' · ');
  }
  /* ring: share of the circle for a percentage, clamped */
  function ringDash(percent, r) {
    var c = 2 * Math.PI * r, p = Math.max(0, Math.min(100, +percent || 0));
    return { len: Math.round(c * p) / 100, circ: Math.round(c * 100) / 100 };
  }
  function ringTone(sum) { return sum.overdue > 0 ? 'overdue' : (sum.soon > 0 || sum.never > 0 ? 'soon' : 'ok'); }
  /* the vaccination record: only vaccinations with at least one date, every date oldest first, sorted by name */
  function printModel(items, labelOf) {
    var rows = items.filter(function (i) { return i.kind === 'vaccine' && i.done && i.done.length; }).map(function (i) {
      var dates = i.done.slice().sort(function (a, b) { return a.date < b.date ? -1 : a.date > b.date ? 1 : 0; });
      return { name: labelOf(i), dates: dates, next: i.due || null };
    });
    rows.sort(function (a, b) { return a.name.toLowerCase() < b.name.toLowerCase() ? -1 : a.name.toLowerCase() > b.name.toLowerCase() ? 1 : 0; });
    return rows;
  }
  function presetsOf(presets, kind) { return (presets || []).filter(function (p) { return p.kind === kind; }); }
  /* which error text: the server answers {error:'validation', fields:['name']} or a plain code */
  function errKey(e) {
    var code = e && e.code, f = e && e.data && e.data.fields && e.data.fields[0];
    if (code === 'validation' && ERR_FIELDS.indexOf(f) >= 0) { return 'pv.err.' + f; }
    if (code === 'limit' || code === 'duplicate' || code === 'not_found') { return 'pv.err.' + code; }
    return code === 'validation' ? 'pv.err.validation' : null;
  }
  function trimTo(s, n) { s = String(s || ''); return s.length > n ? s.slice(0, n) : s; }

  /* ====================================================== small DOM helpers ====================================================== */
  function s(tag, attrs, kids) {
    var el = doc.createElementNS(NS, tag);
    Object.keys(attrs || {}).forEach(function (k) { el.setAttribute(k, attrs[k]); });
    (kids || []).forEach(function (c) { el.appendChild(c); });
    return el;
  }
  var ICON = {
    overdue: ['M12 3.6 21.6 20.4H2.4z', 'M12 10v4.6', 'M12 17.4h.01'],
    soon: ['M12 3a9 9 0 1 0 0 18a9 9 0 0 0 0-18z', 'M12 7.4V12l3.2 2'],
    never: ['M12 3a9 9 0 1 0 0 18a9 9 0 0 0 0-18z', 'M12 8.5v7M8.5 12h7'],
    ok: ['M12 3a9 9 0 1 0 0 18a9 9 0 0 0 0-18z', 'M7.8 12.4l2.9 2.9 5.6-6'],
    done: ['M5 3.5h14a1.5 1.5 0 0 1 1.5 1.5v14a1.5 1.5 0 0 1-1.5 1.5H5A1.5 1.5 0 0 1 3.5 19V5A1.5 1.5 0 0 1 5 3.5z', 'M7.6 12.4l3 3 5.8-6.2'],
    vaccine: ['M14.5 4.5l5 5', 'M12 7l5 5-7.5 7.5-5-5z', 'M5 19l-2.2 2.2', 'M8.6 12.6l2.8 2.8', 'M17 2.5l4.5 4.5'],
    checkup: ['M2.5 12.5h4.2l2.3-6 4 11 2.3-5h6.2']
  };
  function icon(name, cls) {
    var sv = s('svg', { viewBox: '0 0 24 24', class: 'hc-pv-ico ' + (cls || ''), 'aria-hidden': 'true', focusable: 'false' });
    (ICON[name] || []).forEach(function (d, i) {
      var p = s('path', { d: d, fill: 'none', stroke: 'currentColor', 'stroke-width': '1.9', 'stroke-linecap': 'round', 'stroke-linejoin': 'round' });
      if (name === 'never' && i === 0) { p.setAttribute('stroke-dasharray', '3.2 3.2'); }
      sv.appendChild(p);
    });
    return sv;
  }
  function moreTab() {
    Array.prototype.forEach.call(doc.querySelectorAll('.hc-tab'), function (a) { a.setAttribute('aria-selected', a.getAttribute('data-tab') === 'more' ? 'true' : 'false'); });
  }
  function errMsg(ui, e) {
    var k = errKey(e);
    return k && HC.i18n.t(k) !== k ? t(k) : ui.errText(e);
  }
  var seq = 0;
  /* label + control (+ hint) with real label/for and aria-describedby */
  function field(label, control, hint, cls) {
    var id = 'hc-pv-f' + (++seq);
    control.id = id;
    if (hint) { control.setAttribute('aria-describedby', id + '-h'); }
    return h('div', { class: 'hc-pv-field' + (cls ? ' ' + cls : '') }, [h('label', { class: 'hc-pv-flabel', for: id, text: label }), control, hint ? h('span', { id: id + '-h', class: 'hc-muted hc-small', text: hint }) : null]);
  }
  function dateInput(value, max, f) { return h('input', { type: 'date', class: 'hc-input hc-pv-date', value: value || null, max: max || null, min: '1900-01-01', 'data-f': f || null, autocomplete: 'off' }); }
  function intervalSelect(current, f) {
    var sel = h('select', { class: 'hc-input', 'data-f': f || 'interval' });
    ivOptions(current).forEach(function (m) { sel.appendChild(h('option', { value: String(m), text: ivText(m) })); });
    sel.value = String(current);
    return sel;
  }

  /* ====================================================== the progress ring ====================================================== */
  function ring(sum) {
    var r = 52, d = ringDash(sum.percent === null ? 0 : sum.percent, r);
    var label = sum.percent === null ? t('pv.ring.none') : t('pv.ring.aria', { n: sum.percent });
    var sv = s('svg', { viewBox: '0 0 124 124', class: 'hc-pv-ring-svg', role: 'img', 'aria-label': label });
    sv.appendChild(s('circle', { class: 'hc-pv-ring-track', cx: '62', cy: '62', r: String(r), fill: 'none', 'stroke-width': '11' }));
    var arc = s('circle', { class: 'hc-pv-ring-arc hc-pv-tone-' + ringTone(sum), cx: '62', cy: '62', r: String(r), fill: 'none', 'stroke-width': '11', 'stroke-linecap': 'round', transform: 'rotate(-90 62 62)',
      'stroke-dasharray': '0 ' + d.circ });
    sv.appendChild(arc);
    var num = s('text', { class: 'hc-pv-ring-num', x: '62', y: sum.percent === null ? '68' : '66', 'text-anchor': 'middle' });
    num.textContent = sum.percent === null ? '–' : sum.percent + ' %';
    sv.appendChild(num);
    if (sum.percent !== null) { var lab = s('text', { class: 'hc-pv-ring-sub', x: '62', y: '84', 'text-anchor': 'middle' }); lab.textContent = t('pv.ring.label'); sv.appendChild(lab); }
    // grow from empty to the value (CSS turns the transition off for reduced motion)
    root.requestAnimationFrame(function () { root.requestAnimationFrame(function () { arc.setAttribute('stroke-dasharray', d.len + ' ' + d.circ); }); });
    return sv;
  }

  /* ====================================================== the tab ====================================================== */
  P.destroy = function () {
    var S = P.S;
    closePrint();
    if (S) { S.alive = false; }
    P.S = null;
  };

  P.view = function (main, ui) {
    P.destroy();
    moreTab();
    var S = P.S = { alive: true, st: null, kind: 'vaccine', editing: null, dating: null, focus: null, busy: false, err: null, main: main, ui: ui };
    HC.clear(main).appendChild(h('div', { class: 'hc-card hc-pv-loading', 'aria-busy': 'true', text: t('pv.loading') }));
    HC.api('GET', '/api/prevent').then(function (st) {
      if (!S.alive) { return; }
      S.st = st;
      build(main, ui, S);
    }, function (e) {
      if (!S.alive) { return; }
      HC.clear(main).appendChild(ui.card(t('pv.title'), [h('p', { text: errMsg(ui, e) }), ui.btn(t('pv.retry'), function () { P.view(main, ui); })]));
    });
  };

  /* one call that changes data: shows the new state, or the error next to the thing that was edited */
  function act(S, method, path, body, doneMsg, focusKey, onError) {
    if (S.busy) { return Promise.resolve(false); }
    S.busy = true;
    return HC.api(method, path, body).then(function (st) {
      S.busy = false;
      if (!S.alive) { return false; }
      S.st = st; S.editing = null; S.dating = null; S.focus = focusKey || null;
      if (doneMsg) { S.ui.toast(doneMsg); }
      draw(S);
      return true;
    }, function (e) {
      S.busy = false;
      if (!S.alive) { return false; }
      if (onError) { onError(errMsg(S.ui, e)); } else { S.ui.toast(errMsg(S.ui, e), true); }
      return false;
    });
  }

  function build(main, ui, S) {
    HC.clear(main);
    var rootEl = h('div', { class: 'hc-pv' });
    main.appendChild(rootEl);
    S.hero = h('div', { class: 'hc-pv-herohost' });
    S.list = h('div', { class: 'hc-pv-listhost' });
    S.add = h('div', { class: 'hc-pv-addhost' });
    rootEl.appendChild(S.hero); rootEl.appendChild(S.list); rootEl.appendChild(S.add);
    rootEl.appendChild(settingsCard(S));
    rootEl.appendChild(h('div', { class: 'hc-card hc-pv-foot' }, [h('p', { class: 'hc-pv-disc', text: t('pv.disc') }), h('p', { class: 'hc-muted hc-small', text: t('pv.priv') })]));
    draw(S);
  }

  function draw(S) {
    var kept = doc.activeElement && doc.activeElement.getAttribute && doc.activeElement.getAttribute('data-fk');
    drawHero(S); drawList(S); drawAdd(S);
    var fk = S.focus || null;
    S.focus = null;
    if (fk) {
      var el = S.main.querySelector('[data-fk="' + fk + '"]') || S.main.querySelector('.hc-pv-list-title');
      if (el) { el.focus({ preventScroll: false }); }
    } else if (kept) { var k = S.main.querySelector('[data-fk="' + kept + '"]'); if (k && doc.activeElement !== k) { k.focus(); } }
  }

  /* ---------- hero: ring, counters, print ---------- */
  function drawHero(S) {
    var sum = S.st.summary;
    HC.clear(S.hero);
    var counters = h('ul', { class: 'hc-pv-counters', 'aria-label': t('pv.title') }, ['overdue', 'soon', 'never'].map(function (k) {
      return h('li', { class: 'hc-pv-count hc-pv-st-' + k + (sum[k] ? '' : ' is-zero') }, [icon(k), h('b', { text: String(sum[k]) }), h('span', { text: t('pv.count.' + k) })]);
    }));
    var printable = S.st.items.some(function (i) { return i.kind === 'vaccine' && i.done.length; });
    var printBtn = S.ui.btn(t('pv.btn.print'), function () { openPrint(S); }, 'hc-pv-printbtn');
    printBtn.setAttribute('data-fk', 'print');
    printBtn.disabled = !printable;
    S.hero.appendChild(h('section', { class: 'hc-card hc-pv-hero' }, [
      h('h2', { text: t('pv.title') }),
      h('div', { class: 'hc-pv-hero-grid' }, [
        h('div', { class: 'hc-pv-ring' }, [ring(sum)]),
        h('div', { class: 'hc-pv-hero-text' }, [
          h('p', { class: 'hc-pv-of', text: sum.total ? t('pv.ring.of', { n: sum.upToDate, total: sum.total }) : t('pv.ring.none') }),
          counters,
          h('div', { class: 'hc-row hc-pv-herorow' }, [printBtn])])]),
      h('p', { class: 'hc-muted hc-pv-intro', text: t('pv.intro') })]));
  }

  /* ---------- the timeline ---------- */
  function drawList(S) {
    HC.clear(S.list);
    var items = S.st.items;
    var head = h('h2', { class: 'hc-pv-list-title', tabindex: '-1', text: t('pv.list.title') });
    if (!items.length) {
      S.list.appendChild(h('section', { class: 'hc-card hc-pv-empty' }, [head, h('div', { class: 'hc-empty-state' }, [
        h('div', { class: 'hc-pv-empty-ico', 'aria-hidden': 'true' }, [icon('vaccine')]), h('strong', { text: t('pv.empty.title') }), h('p', { class: 'hc-muted', text: t('pv.empty.text') })])]));
      return;
    }
    S.list.appendChild(h('section', { class: 'hc-card hc-pv-listcard' }, [head, h('ol', { class: 'hc-pv-list', 'aria-label': t('pv.list.aria') }, items.map(function (it) { return itemNode(S, it); }))]));
  }

  function itemNode(S, it) {
    var meta = statusMeta(it.status), nm = nameOf(it), ln = lines(it), ui = S.ui;
    var fk = function (k) { return 'i' + it.id + '-' + k; };
    var actions = h('div', { class: 'hc-pv-actions' });
    var bDone = h('button', { type: 'button', class: 'hc-btn hc-btn-small hc-pv-done', 'data-fk': fk('done'), 'aria-label': t('pv.btn.done_aria', { name: nm }), text: t('pv.btn.done') });
    bDone.addEventListener('click', function () { act(S, 'POST', '/api/prevent/' + it.id + '/done', {}, t('pv.toast.done'), fk('done')); });
    var bDate = h('button', { type: 'button', class: 'hc-btn hc-btn-small', 'data-fk': fk('date'), 'aria-label': t('pv.btn.date_aria', { name: nm }), 'aria-expanded': S.dating === it.id ? 'true' : 'false', text: t('pv.btn.date') });
    bDate.addEventListener('click', function () { S.dating = S.dating === it.id ? null : it.id; S.editing = null; S.focus = S.dating === it.id ? fk('datein') : fk('date'); drawList(S); focusFk(S); });
    var bEdit = h('button', { type: 'button', class: 'hc-btn hc-btn-small', 'data-fk': fk('edit'), 'aria-label': t('pv.btn.edit_aria', { name: nm }), 'aria-expanded': S.editing === it.id ? 'true' : 'false', text: t('pv.btn.edit') });
    bEdit.addEventListener('click', function () { S.editing = S.editing === it.id ? null : it.id; S.dating = null; S.focus = S.editing === it.id ? fk('editin') : fk('edit'); drawList(S); focusFk(S); });
    var bDel = h('button', { type: 'button', class: 'hc-btn hc-btn-small hc-btn-danger', 'data-fk': fk('del'), 'aria-label': t('pv.btn.delete_aria', { name: nm }), text: t('pv.btn.delete') });
    bDel.addEventListener('click', function () {
      if (!root.confirm(t('pv.del.confirm', { name: nm }))) { return; }
      act(S, 'DELETE', '/api/prevent/' + it.id, undefined, t('pv.toast.deleted'), 'list');
    });
    [bDone, bDate, bEdit, bDel].forEach(function (b) { actions.appendChild(b); });

    var kids = [
      h('div', { class: 'hc-pv-head' }, [
        h('h3', { class: 'hc-pv-name', text: nm }),
        h('span', { class: 'hc-pv-badge ' + meta.cls }, [icon(meta.icon), h('span', { text: t(meta.key) })])]),
      h('div', { class: 'hc-pv-meta' }, [icon(it.kind, 'hc-pv-kindico'), h('span', { text: t('pv.kind.' + it.kind) + ' · ' + ivText(it.interval) })]),
      h('div', { class: 'hc-pv-lines' }, [h('span', { class: 'hc-pv-last', text: ln.last }), ln.next ? h('span', { class: 'hc-pv-next', text: ln.next }) : null]),
      it.lastNote ? h('p', { class: 'hc-pv-lastnote hc-muted hc-small', text: it.lastNote }) : null,
      it.note ? h('p', { class: 'hc-pv-note hc-small', text: it.note }) : null,
      actions];
    if (S.dating === it.id) { kids.push(dateForm(S, it, fk)); }
    if (S.editing === it.id) { kids.push(editForm(S, it, fk)); }
    kids.push(historyNode(S, it, nm, fk));
    return h('li', { class: 'hc-pv-item ' + meta.cls, 'data-id': String(it.id) }, [
      h('span', { class: 'hc-pv-dot', 'aria-hidden': 'true' }, [icon(meta.icon)]),
      h('div', { class: 'hc-pv-body' }, kids)]);
  }

  function focusFk(S) {
    var fk = S.focus; S.focus = null;
    var el = fk && S.main.querySelector('[data-fk="' + fk + '"]');
    if (el) { el.focus(); }
  }

  function historyNode(S, it, nm, fk) {
    if (!it.done.length) { return null; }
    var ul = h('ul', { class: 'hc-pv-hist-list', 'aria-label': t('pv.hist.title') }, it.done.map(function (d) {
      var rm = h('button', { type: 'button', class: 'hc-pv-rm', 'aria-label': t('pv.btn.remove_date', { date: HC.day(d.date) }) + ' – ' + nm }, [h('span', { 'aria-hidden': 'true', text: '×' })]);
      rm.addEventListener('click', function () { act(S, 'DELETE', '/api/prevent/' + it.id + '/done/' + d.date, undefined, t('pv.toast.removed'), fk('done')); });
      return h('li', {}, [h('time', { datetime: d.date, text: HC.day(d.date) }), d.note ? h('span', { class: 'hc-muted hc-small', text: d.note }) : null, rm]);
    }));
    return h('details', { class: 'hc-pv-hist' }, [h('summary', { text: t('pv.btn.history', { n: it.done.length }) }), ul]);
  }

  function formShell(cls, label, fields, onSave, onCancel, errBox) {
    var form = h('form', { class: 'hc-pv-form ' + cls, 'aria-label': label, novalidate: 'novalidate' }, fields);
    var save = h('button', { type: 'submit', class: 'hc-btn hc-btn-primary hc-btn-small', text: t('pv.btn.save') });
    var cancel = h('button', { type: 'button', class: 'hc-btn hc-btn-small', text: t('pv.btn.cancel') });
    cancel.addEventListener('click', onCancel);
    form.addEventListener('keydown', function (e) { if (e.key === 'Escape') { e.preventDefault(); onCancel(); } });
    form.addEventListener('submit', function (e) { e.preventDefault(); onSave(); });
    form.appendChild(h('div', { class: 'hc-row' }, [save, cancel]));
    form.appendChild(errBox);
    return form;
  }

  function dateForm(S, it, fk) {
    var di = dateInput(S.st.today, S.st.today, 'date'); di.setAttribute('data-fk', fk('datein'));
    var note = h('input', { type: 'text', class: 'hc-input', maxlength: LIMITS.dateNote, autocomplete: 'off', 'data-f': 'date-note' });
    var err = h('p', { class: 'hc-pv-err', role: 'alert', hidden: 'hidden' });
    function showErr(m) { err.textContent = m; err.hidden = false; }
    return formShell('hc-pv-dateform', t('pv.btn.date'), [field(t('pv.f.date'), di), field(t('pv.f.date_note'), note)], function () {
      if (!validDate(di.value)) { showErr(t('pv.err.date')); di.focus(); return; }
      act(S, 'POST', '/api/prevent/' + it.id + '/done', { date: di.value, note: note.value }, t('pv.toast.done'), fk('date'), showErr);
    }, function () { S.dating = null; S.focus = fk('date'); drawList(S); focusFk(S); }, err);
  }

  function editForm(S, it, fk) {
    var free = !it.preset, lim = LIMITS, fields = [];
    var name, kind;
    if (free) {
      kind = h('select', { class: 'hc-input', 'data-f': 'kind' }, KINDS.map(function (k) { return h('option', { value: k, text: t('pv.kind.' + k) }); }));
      kind.value = it.kind;
      name = h('input', { type: 'text', class: 'hc-input', maxlength: lim.name, value: it.name, autocomplete: 'off', 'data-f': 'name' });
      name.setAttribute('data-fk', fk('editin'));
      fields.push(field(t('pv.f.kind'), kind), field(t('pv.f.name'), name));
    }
    var iv = intervalSelect(it.interval, 'interval');
    if (!free) { iv.setAttribute('data-fk', fk('editin')); }
    var next = dateInput(it.next || '', '', 'next');
    var note = h('input', { type: 'text', class: 'hc-input', maxlength: lim.note, value: it.note || '', autocomplete: 'off', 'data-f': 'note' });
    fields.push(field(t('pv.f.interval'), iv), field(t('pv.f.next'), next, t('pv.f.next_hint')), field(t('pv.f.note'), note));
    var err = h('p', { class: 'hc-pv-err', role: 'alert', hidden: 'hidden' });
    function showErr(m) { err.textContent = m; err.hidden = false; }
    return formShell('hc-pv-editform', t('pv.btn.edit'), fields, function () {
      if (free && !name.value.trim()) { showErr(t('pv.err.name')); name.focus(); return; }
      if (next.value && !validDate(next.value)) { showErr(t('pv.err.next')); next.focus(); return; }
      var body = { interval: +iv.value, next: next.value || null, note: note.value };
      if (free) { body.kind = kind.value; body.name = name.value; }
      act(S, 'PUT', '/api/prevent/' + it.id, body, t('pv.toast.saved'), fk('edit'), showErr);
    }, function () { S.editing = null; S.focus = fk('edit'); drawList(S); focusFk(S); }, err);
  }

  /* ---------- add: presets (two taps) and a custom entry ---------- */
  function drawAdd(S) {
    var kind = S.kind, st = S.st, have = {};
    st.items.forEach(function (i) { if (i.preset) { have[i.preset] = true; } });
    var full = st.items.length >= st.limits.items;
    HC.clear(S.add);
    var seg = h('div', { class: 'hc-pv-seg', role: 'group', 'aria-label': t('pv.add.title') }, KINDS.map(function (k) {
      var b = h('button', { type: 'button', class: 'hc-pv-segb', 'aria-pressed': kind === k ? 'true' : 'false', 'data-fk': 'seg-' + k }, [icon(k), h('span', { text: t(k === 'vaccine' ? 'pv.add.vaccines' : 'pv.add.checkups') })]);
      b.addEventListener('click', function () { S.kind = k; S.focus = 'seg-' + k; drawAdd(S); focusFk(S); });
      return b;
    }));
    var chips = h('div', { class: 'hc-pv-chips' }, presetsOf(st.presets, kind).map(function (p) {
      var nm = t('pv.p.' + p.key), added = !!have[p.key];
      var b = h('button', { type: 'button', class: 'hc-pv-addchip' + (added ? ' is-added' : ''), 'data-key': p.key, 'data-fk': 'chip-' + p.key, 'aria-disabled': added || full ? 'true' : null,
        'aria-label': added ? nm + ', ' + t('pv.add.have') : t('pv.add.chip_aria', { name: nm, interval: ivText(p.months) }) }, [
        h('span', { class: 'hc-pv-chipname' }, [h('span', { text: nm }), added ? icon('ok', 'hc-pv-chipok') : null]),
        h('small', { text: added ? t('pv.add.have') : ivText(p.months) })]);
      b.addEventListener('click', function () {
        if (added || full) { return; }
        act(S, 'POST', '/api/prevent', { preset: p.key }, t('pv.toast.added'), 'chip-' + p.key);
      });
      return b;
    }));
    S.add.appendChild(h('section', { class: 'hc-card hc-pv-addcard' }, [
      h('h2', { text: t('pv.add.title') }), seg, chips,
      full ? h('p', { class: 'hc-muted hc-small', text: t('pv.add.limit', { n: st.limits.items }) }) : null,
      h('p', { class: 'hc-muted hc-small', text: t('pv.add.hint') }), h('p', { class: 'hc-pv-disc hc-small', text: t('pv.disc') }),
      customForm(S, full)]));
  }

  function customForm(S, full) {
    var lim = S.st.limits;
    var kind = h('select', { class: 'hc-input', 'data-f': 'kind' }, KINDS.map(function (k) { return h('option', { value: k, text: t('pv.kind.' + k) }); }));
    kind.value = S.kind;
    var name = h('input', { type: 'text', class: 'hc-input', maxlength: lim.name, placeholder: t('pv.f.name_ph'), autocomplete: 'off', 'data-f': 'name' });
    var iv = intervalSelect(S.kind === 'checkup' ? 12 : 0, 'interval');
    var last = dateInput('', S.st.today, 'last');
    var next = dateInput('', '', 'next');
    var note = h('input', { type: 'text', class: 'hc-input', maxlength: lim.note, autocomplete: 'off', 'data-f': 'note' });
    var err = h('p', { class: 'hc-pv-err', role: 'alert', hidden: 'hidden' });
    function showErr(m) { err.textContent = m; err.hidden = false; }
    var form = h('form', { class: 'hc-pv-form hc-pv-customform', novalidate: 'novalidate' }, [
      field(t('pv.f.kind'), kind), field(t('pv.f.name'), name), field(t('pv.f.interval'), iv), field(t('pv.f.last'), last), field(t('pv.f.next'), next, t('pv.f.next_hint')), field(t('pv.f.note'), note)]);
    var submit = h('button', { type: 'submit', class: 'hc-btn hc-btn-primary hc-btn-small', text: t('pv.add.title') });
    if (full) { submit.disabled = true; }
    form.appendChild(h('div', { class: 'hc-row' }, [submit])); form.appendChild(err);
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      if (!name.value.trim()) { showErr(t('pv.err.name')); name.focus(); return; }
      if ((last.value && !validDate(last.value)) || (next.value && !validDate(next.value))) { showErr(t(last.value && !validDate(last.value) ? 'pv.err.date' : 'pv.err.next')); return; }
      var body = { kind: kind.value, name: name.value, interval: +iv.value, note: note.value };
      if (last.value) { body.done = [{ date: last.value }]; }
      if (next.value) { body.next = next.value; }
      act(S, 'POST', '/api/prevent', body, t('pv.toast.added'), 'custom', showErr);
    });
    return h('details', { class: 'hc-pv-custom' }, [h('summary', { 'data-fk': 'custom', text: t('pv.add.custom') }), form]);
  }

  /* ---------- reminders ---------- */
  function settingsCard(S) {
    var st = S.st.settings;
    var on = h('input', { type: 'checkbox', role: 'switch', class: 'hc-pv-sw-in', id: 'hc-pv-remind', 'data-f': 'remind' });
    on.checked = !!st.remind;
    var lead = h('select', { class: 'hc-input hc-pv-lead', id: 'hc-pv-lead', 'data-f': 'lead' }, st.leads.map(function (n) { return h('option', { value: String(n), text: n === 0 ? t('pv.set.lead_0') : t('pv.set.lead_n', { n: n }) }); }));
    lead.value = String(st.lead);
    function save(body) {
      HC.api('PUT', '/api/prevent/settings', body).then(function (r) { if (S.alive) { S.st = r; S.ui.toast(t('pv.set.saved')); } }, function (e) {
        S.ui.toast(errMsg(S.ui, e), true);
        on.checked = !!S.st.settings.remind; lead.value = String(S.st.settings.lead);
      });
    }
    on.addEventListener('change', function () { save({ remind: on.checked }); });
    lead.addEventListener('change', function () { save({ lead: +lead.value }); });
    return h('section', { class: 'hc-card hc-pv-settings' }, [h('h2', { text: t('pv.set.title') }),
      h('label', { class: 'hc-pv-sw', for: 'hc-pv-remind' }, [on, h('span', { class: 'hc-pv-sw-track', 'aria-hidden': 'true' }), h('span', { text: t('pv.set.remind') })]),
      h('label', { class: 'hc-pv-field hc-pv-leadfield', for: 'hc-pv-lead' }, [h('span', { class: 'hc-pv-flabel', text: t('pv.set.lead') }), lead]),
      h('p', { class: 'hc-muted hc-small', text: t('pv.set.note') })]);
  }

  /* ====================================================== print: the vaccination record ====================================================== */
  function closePrint() {
    var ov = doc && doc.querySelector && doc.querySelector('.hc-pv-print-overlay');
    if (ov) { ov.remove(); }
    if (doc && doc.body) { doc.body.classList.remove('hc-pv-printing'); }
    if (P._esc) { doc.removeEventListener('keydown', P._esc, true); P._esc = null; }
    if (P._opener && P._opener.focus && doc.contains(P._opener)) { P._opener.focus(); }
    P._opener = null;
  }
  function sheetNode(S) {
    var rows = printModel(S.st.items, nameOf);
    var table = rows.length
      ? h('table', { class: 'hc-pv-sheet-table' }, [
        h('thead', {}, [h('tr', {}, [h('th', { scope: 'col', text: t('pv.print.col_vaccine') }), h('th', { scope: 'col', text: t('pv.print.col_dates') }), h('th', { scope: 'col', text: t('pv.print.col_next') })])]),
        h('tbody', {}, rows.map(function (r) {
          return h('tr', {}, [h('th', { scope: 'row', text: r.name }),
            h('td', {}, [h('ul', { class: 'hc-pv-sheet-dates' }, r.dates.map(function (d) { return h('li', {}, [h('time', { datetime: d.date, text: HC.day(d.date) }), d.note ? h('span', { class: 'hc-pv-sheet-note', text: ' – ' + d.note }) : null]); }))]),
            h('td', { text: r.next ? HC.day(r.next) : '–' })]);
        }))])
      : h('p', { class: 'hc-pv-sheet-none', text: t('pv.print.none') });
    return h('article', { class: 'hc-pv-sheet' }, [
      h('header', { class: 'hc-pv-sheet-head' }, [h('h1', { text: t('pv.print.title') }), h('p', { text: t('pv.print.sub', { date: HC.day(S.st.today) }) })]),
      table, h('footer', { class: 'hc-pv-sheet-foot', text: t('pv.print.foot') })]);
  }
  function openPrint(S) {
    closePrint();
    P._opener = doc.activeElement;
    var print = S.ui.btn(t('pv.print.button'), function () { root.print(); }, 'hc-btn-primary');
    var close = S.ui.btn(t('pv.print.close'), closePrint);
    var bar = h('div', { class: 'hc-pv-print-bar' }, [h('strong', { text: t('pv.print.preview') }), print, close]);
    var ov = h('div', { class: 'hc-pv-print-overlay', role: 'dialog', 'aria-modal': 'true', 'aria-label': t('pv.print.title') }, [bar, h('div', { class: 'hc-pv-print-scroll' }, [sheetNode(S)])]);
    doc.body.appendChild(ov); doc.body.classList.add('hc-pv-printing');
    P._esc = function (e) {
      if (e.key === 'Escape') { e.stopPropagation(); closePrint(); }
      if (e.key === 'Tab') { // keep the focus inside the dialog
        var f = [print, close], i = f.indexOf(doc.activeElement);
        if (e.shiftKey && i <= 0) { e.preventDefault(); f[1].focus(); } else if (!e.shiftKey && i === 1) { e.preventDefault(); f[0].focus(); } else if (i < 0) { e.preventDefault(); f[0].focus(); }
      }
    };
    doc.addEventListener('keydown', P._esc, true);
    print.focus();
  }

  /* ====================================================== entry cards (Today, More) ====================================================== */
  /* Today: only when something is overdue or due soon; otherwise no card at all */
  P.todayCard = function (ui) {
    var slot = h('div', { class: 'hc-pv-todayslot' });
    HC.api('GET', '/api/prevent').then(function (st) {
      var line = todayLine(st.summary);
      if (!line) { slot.remove(); return; }
      var bad = st.summary.overdue > 0;
      slot.appendChild(h('a', { class: 'hc-card hc-pv-mini ' + (bad ? 'hc-pv-mini-overdue' : 'hc-pv-mini-soon'), href: '#prevent', 'aria-label': t('pv.title') + ': ' + line }, [
        h('span', { class: 'hc-pv-mini-ico', 'aria-hidden': 'true' }, [icon(bad ? 'overdue' : 'soon')]),
        h('div', { class: 'hc-pv-mini-main' }, [h('div', { class: 'hc-pv-mini-title', text: t('pv.title') }), h('div', { class: 'hc-pv-mini-line', text: line })]),
        h('span', { class: 'hc-pv-mini-go', 'aria-hidden': 'true', text: '›' })]));
    }, function () { slot.remove(); });
    return slot;
  };
  P.moreCard = function (ui) {
    return h('a', { class: 'hc-card hc-pv-mini hc-pv-more', href: '#prevent' }, [
      h('span', { class: 'hc-pv-mini-ico', 'aria-hidden': 'true' }, [icon('vaccine')]),
      h('div', { class: 'hc-pv-mini-main' }, [h('div', { class: 'hc-pv-mini-title', text: t('pv.title') }), h('div', { class: 'hc-muted hc-small', text: t('pv.more.text') })]),
      h('span', { class: 'hc-pv-mini-go', 'aria-hidden': 'true', text: '›' })]);
  };

  P._pure = { STATUSES: STATUSES, KINDS: KINDS, LIMITS: LIMITS, LEADS: LEADS, SOON_DAYS: SOON_DAYS, INTERVALS: INTERVALS, validDate: validDate, relParts: relParts, relText: relText, ivText: ivText,
    ivOptions: ivOptions, statusMeta: statusMeta, nameOf: nameOf, lines: lines, todayLine: todayLine, ringDash: ringDash, ringTone: ringTone, printModel: printModel, presetsOf: presetsOf,
    errKey: errKey, trimTo: trimTo, isoOf: isoOf };
  if (typeof module === 'object' && module.exports) { module.exports = P; }
})(typeof self !== 'undefined' ? self : this);
