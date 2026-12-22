/* Health Check – "Lab" tab: Habit Lab (tags + impact map), Sleep Coach (moon dial) and readiness / training load.
 * Maps the output of /api/lab (Domain/HabitLab, SleepCoach, TrainingLoad) to the widgets HCImpact, HCMoon and HCLoad.
 * The adapters are pure and exported for node tests. Wording is observational, never causal. */
(function (root) {
  'use strict';
  var HC = root.HC, h = HC.h;
  var t = function (k, p) { return HC.i18n.t(k, p); };
  var L = HC.lab = { cache: null };
  var widgets = [];

  /* ---------- pure adapters ---------- */
  var BAND = { under: 'low', sweet: 'safe', elevated: 'caution', high: 'high' };
  var SUGG = { go_hard: 'train', steady: 'steady', easy: 'easy', rest: 'rest' };

  function mondayOf(iso) {
    var d = new Date(iso + 'T12:00:00Z'); var dow = (d.getUTCDay() + 6) % 7; d.setUTCDate(d.getUTCDate() - dow);
    return d.toISOString().slice(0, 10);
  }
  /* TrainingLoad::compute -> HCLoad data; null when nothing to show */
  L.loadData = function (ld) {
    if (!ld || (!ld.readiness && !(ld.series && ld.series.length))) { return null; }
    var series = (ld.series || []).map(function (p) { return { date: p.day, load: p.load, fitness: p.ctl, fatigue: p.atl, form: p.form }; });
    var wk = {}, order = [];
    series.forEach(function (p) { var k = mondayOf(p.date); if (wk[k] === undefined) { wk[k] = 0; order.push(k); } wk[k] += p.load || 0; });
    var rd = ld.readiness ? { score: ld.readiness.score, suggestion: SUGG[ld.readiness.suggestion] || ld.readiness.suggestion,
      drivers: (ld.readiness.drivers || []).map(function (d) { return { key: String(d.key).split('.')[2] || 'load', delta: d.impact }; }) } : null;
    return { readiness: rd, series: series, acwr: ld.acwr && ld.acwr.value !== null && ld.acwr.value !== undefined ? { value: ld.acwr.value, band: BAND[ld.acwr.band] || undefined } : null,
      weekly: order.slice(-12).map(function (k) { return { week: k, load: Math.round(wk[k]) }; }), confidence: ld.readiness && ld.readiness.confidence ? ld.readiness.confidence : ld.confidence };
  };
  /* SleepCoach::compute (+ lastNight) -> HCMoon data; null without a coach result */
  L.moonData = function (sc, last) {
    if (!sc) { return null; }
    var tn = sc.tonight || null, ch = sc.chronotype || {};
    return { needMin: sc.need ? sc.need.minutes : null, debtMin: sc.debt ? sc.debt.minutes : null,
      bedtimeWindow: tn ? { from: tn.windowFrom, to: tn.windowTo } : null, windDown: tn ? tn.windDown : null, usualMidpoint: ch.msf || null,
      lastNight: last ? { start: last.start, end: last.end, durationMin: last.durationMin } : null,
      chronotype: ch.label ? { key: ch.label, midSleepFree: ch.msfsc || null } : null,
      socialJetlagMin: sc.socialJetlag ? sc.socialJetlag.minutes : null, regularitySdMin: sc.regularity ? sc.regularity.sdMin : null };
  };
  /* tags toggled: a tag removes "nothing special" and the other way round */
  L.toggle = function (tags, tag) {
    var on = tags.indexOf(tag) >= 0, out;
    if (on) { return tags.filter(function (x) { return x !== tag; }); }
    out = tag === 'none' ? [] : tags.filter(function (x) { return x !== 'none'; });
    out.push(tag);
    return out;
  };
  L.tagLabel = function (tag) {
    if (tag.indexOf('c:') === 0) { return tag.slice(2); }
    var k = 'tag_' + tag; return t(k) === k ? tag.replace(/_/g, ' ') : t(k);
  };
  function outLabel(o) { var k = 'habit.outcome.' + o; return t(k) === k ? o : t(k); }
  function nfmt(v) { var a = Math.abs(v); return HC.num(a, a < 10 ? 1 : 0); }
  L.findingText = function (f) {
    var p = f.params || {};
    return t(f.textKey, { tag: L.tagLabel(f.tag), outcome: outLabel(f.outcome), delta: nfmt(p.delta === undefined ? f.delta : p.delta), unit: p.unit === 'min' ? t('lab_unit_min') : (p.unit || ''), nTag: f.nTag, nOther: f.nOther });
  };

  /* ---------- views ---------- */
  L.destroy = function () { widgets.forEach(function (w) { try { w.destroy(); } catch (e) { /* gone */ } }); widgets = []; };
  function mountW(W, el, opts, data) {
    var w = W.mount(el, Object.assign({ t: t, locale: HC.i18n.locale() }, opts || {}));
    widgets.push(w); w.set(data); return w;
  }
  function p(text, cls) { return h('p', { class: cls || '', text: text }); }

  function habitsCard(ui, hb, onChange) {
    var tags = (hb.tags || []).slice();
    var box = h('div', { class: 'hc-habit-box' }), msg = h('span', { class: 'hc-muted hc-small', role: 'status' });
    var all = hb.presets.concat(hb.custom || []);
    function save(next) {
      HC.api('PUT', '/api/habits', { day: hb.today, tags: next }).then(function (r) { tags = r.tags; hb = r; msg.textContent = t('lab_habits_saved'); draw(); onChange(); }, function (e) { ui.toast(ui.errText(e), true); });
    }
    function chip(tag) {
      var on = tags.indexOf(tag) >= 0;
      return h('button', { type: 'button', class: 'hc-chip' + (on ? ' hc-chip-on' : ''), 'aria-pressed': on ? 'true' : 'false', text: L.tagLabel(tag), onclick: function () { save(L.toggle(tags, tag)); } });
    }
    function draw() {
      HC.clear(box);
      all = hb.presets.concat(hb.custom || []);
      box.appendChild(h('div', { class: 'hc-chips', role: 'group', 'aria-label': t('lab_habits_title') }, all.map(chip).concat([chip('none')])));
      var inp = h('input', { type: 'text', class: 'hc-input', maxlength: '30', placeholder: t('lab_habits_add_ph'), 'aria-label': t('lab_habits_add') });
      var add = h('button', { type: 'button', class: 'hc-btn hc-btn-small', text: t('lab_habits_add'), onclick: function () {
        var v = inp.value.trim(); if (!v) { return; }
        var tag = 'c:' + v; if (hb.custom.indexOf(tag) < 0) { hb.custom = hb.custom.concat([tag]); }
        save(L.toggle(tags.filter(function (x) { return x !== tag; }), tag));
      } });
      box.appendChild(h('div', { class: 'hc-row' }, [inp, add, msg]));
    }
    draw();
    return ui.card(t('lab_habits_title'), [p(t('lab_habits_hint'), 'hc-muted'), box], { id: 'hc-habits' });
  }

  function impactCard(ui, lab) {
    var hl = lab.habitLab || { findings: [], suppressed: [] };
    var el = h('div', {});
    var body = [p(t('lab_impact_note'), 'hc-muted hc-small'), el];
    var shown = hl.findings.filter(function (f) { return f.strength !== 'unclear'; });
    var unclear = hl.findings.filter(function (f) { return f.strength === 'unclear'; });
    var c = ui.card(t('lab_impact_title'), body, { id: 'hc-impact' });
    mountW(root.HCImpact, el, { tagLabel: L.tagLabel }, hl.findings);
    if (shown.length) {
      c.appendChild(h('h3', { text: t('lab_impact_findings') }));
      c.appendChild(h('ul', { class: 'hc-list hc-habit-findings' }, shown.slice(0, 8).map(function (f) { return h('li', { class: 'hc-small', text: L.findingText(f) + ' ' + t('imp_tip_obs') }); })));
    } else {
      c.appendChild(p(t('lab_impact_none'), 'hc-muted'));
    }
    if (unclear.length) {
      var names = {}; unclear.forEach(function (f) { names[L.tagLabel(f.tag)] = 1; });
      c.appendChild(p(t('lab_impact_unclear', { list: Object.keys(names).join(', ') }), 'hc-muted hc-small'));
    }
    if (hl.suppressed && hl.suppressed.length) {
      var seen = {}; hl.findings.forEach(function (f) { seen[f.tag] = 1; });
      var s = {}; hl.suppressed.forEach(function (x) { if (!seen[x.tag]) { s[L.tagLabel(x.tag)] = 1; } });
      if (Object.keys(s).length) { c.appendChild(p(t('lab_impact_suppressed', { list: Object.keys(s).join(', ') }), 'hc-muted hc-small')); }
    }
    return c;
  }

  /* evening reminder of the Sleep Coach: off by default, snooze for tonight or 7 days */
  function bedtimeBox(ui) {
    var se = ui.state().ov.settings, box = h('div', { class: 'hc-bedtime' });
    function draw() {
      HC.clear(box);
      var on = !!se.bedtimeRemind;
      var cb = h('label', { class: 'hc-check' }, [h('input', { type: 'checkbox', checked: on ? true : null }), h('span', { text: t('lab_remind_bed') })]);
      cb.firstChild.addEventListener('change', function () {
        HC.api('PUT', '/api/settings', { bedtimeRemind: cb.firstChild.checked }).then(function (s) { se.bedtimeRemind = s.bedtimeRemind; se.bedtimeSnoozeUntil = s.bedtimeSnoozeUntil; ui.toast(t('lab_remind_saved')); draw(); }, function (e) { ui.toast(ui.errText(e), true); });
      });
      box.appendChild(cb); box.appendChild(p(t('lab_remind_bed_hint'), 'hc-muted hc-small'));
      if (on) {
        var snz = function (days) { return HC.api('POST', '/api/bedtime/snooze', { days: days }).then(function (r) { se.bedtimeSnoozeUntil = r.snoozeUntil; draw(); }, function (e) { ui.toast(ui.errText(e), true); }); };
        var row = h('div', { class: 'hc-row' }, []);
        if (se.bedtimeSnoozeUntil) {
          row.appendChild(h('span', { class: 'hc-small hc-muted', text: t('lab_snoozed', { d: HC.dateTime(se.bedtimeSnoozeUntil) }) }));
          row.appendChild(ui.btn(t('lab_snooze_off'), function () { snz(0); }, 'hc-btn-small'));
        } else {
          row.appendChild(ui.btn(t('lab_snooze_1'), function () { snz(1); }, 'hc-btn-small'));
          row.appendChild(ui.btn(t('lab_snooze_7'), function () { snz(7); }, 'hc-btn-small'));
        }
        box.appendChild(row);
      }
    }
    draw();
    return box;
  }

  function sleepCard(ui, lab) {
    var sc = lab.sleep, el = h('div', {});
    var c = ui.card(t('lab_sleep_title'), [el], { id: 'hc-sleepcoach' });
    if (!sc) { c.appendChild(p(t('lab_sleep_none'), 'hc-muted')); return c; }
    mountW(root.HCMoon, el, { fmtDuration: HC.hm }, L.moonData(sc, lab.lastNight));
    var lines = [], hrs = function (m) { return HC.num(m / 60, 1); };
    lines.push(sc.need.confidence === 'prior' || sc.need.confidence === 'low' ? t('sleepcoach.need.prior', { hours: hrs(sc.need.minutes) }) : t('sleepcoach.need', { hours: hrs(sc.need.minutes), goodNights: sc.need.goodNights }));
    var lvl = sc.debt.level === 'none' ? 'none' : sc.debt.level === 'high' ? 'high' : 'some';
    lines.push(t('sleepcoach.debt.' + lvl, { hours: hrs(sc.debt.minutes), extra: sc.debt.plan ? sc.debt.plan.extraPerNightMin : '', nights: sc.debt.plan ? sc.debt.plan.nights : '' }));
    var ch = sc.chronotype;
    if (ch && ch.label) { lines.push(t('sleepcoach.chrono.' + ch.label, { msfsc: ch.msfsc })); } else if (ch && ch.reason === 'sparse') { lines.push(t('sleepcoach.chrono.sparse')); }
    if (sc.socialJetlag) { lines.push(t('sleepcoach.sjl.' + sc.socialJetlag.level, { minutes: Math.abs(sc.socialJetlag.minutes) })); }
    if (sc.regularity) { lines.push(t('sleepcoach.regularity.' + sc.regularity.label, { sdMin: sc.regularity.sdMin })); }
    if (sc.tonight) {
      lines.push(t('sleepcoach.tonight', sc.tonight));
      if (sc.tonight.stepLimited) { lines.push(t('sleepcoach.tonight.stepped', sc.tonight)); }
    }
    c.appendChild(h('ul', { class: 'hc-list hc-small' }, lines.map(function (x) { return h('li', { text: x }); })));
    if (sc.score) { c.appendChild(p(t('lab_sleep_score', { v: sc.score.value }) + ' · ' + sc.score.keys.map(function (k) { return t(k); }).join(' '), 'hc-muted hc-small')); }
    c.appendChild(h('div', { class: 'hc-row' }, [h('a', { class: 'hc-btn', href: '#clock', text: t('clk.title') + ' ›' })]));
    c.appendChild(bedtimeBox(ui));
    c.appendChild(p(t('lab_sleep_note'), 'hc-muted hc-small'));
    return c;
  }

  function readyCard(ui, lab) {
    var ld = lab.load, el = h('div', {});
    var c = ui.card(t('lab_ready_title'), [el], { id: 'hc-readiness' });
    mountW(root.HCLoad, el, { fmtDate: function (iso, long) { return long ? HC.day(iso) : HC.shortDay(iso); } }, L.loadData(ld));
    if (ld && ld.readiness) {
      var rd = ld.readiness;
      c.appendChild(h('p', { class: 'hc-lab-sugg-text', text: t(rd.suggestionKey) }));
      c.appendChild(h('ul', { class: 'hc-list hc-small' }, (rd.drivers || []).map(function (d) { return h('li', { text: t(d.key, d.params) }); })));
    }
    if (ld) {
      var flags = (ld.flags || []).map(function (f) { return t('tl_flag_' + f); }).filter(function (x) { return x.indexOf('tl_flag_') !== 0; });
      if (ld.confidence === 'low') { c.appendChild(p(t('trainingload.confidence.low'), 'hc-muted hc-small')); }
      if (flags.length) { c.appendChild(p(flags.join(' · '), 'hc-muted hc-small')); }
    }
    c.appendChild(p(t('lab_ready_note'), 'hc-muted hc-small'));
    return c;
  }

  L.view = function (main, ui) {
    L.destroy();
    var ov = ui.state().ov;
    if (!ov.hasData) { main.appendChild(h('div', { class: 'hc-banner hc-banner-info', text: t('lab_nodata') })); }
    var slot = h('div', { class: 'hc-skel', 'aria-busy': 'true', 'aria-label': t('lab_loading') }, [h('p', { class: 'hc-muted', text: t('lab_loading') })]);
    main.appendChild(slot);
    HC.api('GET', '/api/lab').then(function (lab) {
      L.cache = lab;
      if (!slot.parentNode) { return; }
      var frag = root.document.createDocumentFragment();
      frag.appendChild(readyCard(ui, lab));
      frag.appendChild(sleepCard(ui, lab));
      var habits = habitsCard(ui, lab.habits, function () { HC.api('GET', '/api/lab').then(function (l2) { L.cache = l2; var old = root.document.getElementById('hc-impact'); if (old && old.parentNode) { var n = impactCard(ui, l2); old.parentNode.replaceChild(n, old); } }); });
      frag.appendChild(habits);
      frag.appendChild(impactCard(ui, lab));
      slot.parentNode.replaceChild(frag, slot);
    }, function (e) { HC.clear(slot).appendChild(p(ui.errText(e))); });
  };

  /* small readiness chip for Today: appears when /api/lab answers, links to the Lab tab */
  L.chip = function () {
    var a = h('a', { class: 'hc-chip hc-chip-link', href: '#lab', hidden: true });
    HC.api('GET', '/api/lab').then(function (lab) {
      L.cache = lab;
      var r = lab.load && lab.load.readiness;
      if (!r) { return; }
      a.textContent = t('lab_ready_chip', { v: r.score }) + ' · ' + t(r.suggestionKey);
      a.hidden = false;
    }, function () { /* the Lab tab shows the error */ });
    return a;
  };

  if (typeof module === 'object' && module.exports) { module.exports = { loadData: L.loadData, moonData: L.moonData, toggle: L.toggle }; }
})(typeof self !== 'undefined' ? self : this);
