/* Health Check – "Personal challenge": pick a daily target (steps or sleep) for 7, 14 or 30 days.
 * The server (Domain/Challenge.php) evaluates the challenge live from the person's own daily rows; this file only
 * shows the progress and starts/ends a challenge. Nothing is sent anywhere. Pure helpers exported (HC.challenge._pure). */
(function (root) {
  'use strict';
  var HC = root.HC = root.HC || {}, h = HC.h;
  var t = function (k, p) { return HC.i18n.t(k, p); };
  var C = HC.challenge = {};

  function valText(metric, v) {
    if (v === null || v === undefined || isNaN(v)) { return '–'; }
    if (metric === 'sleep_total') { return HC.hm(v); }
    return HC.num(v, 0) + ' ' + t('ch.unit.steps');
  }

  function dayState(it) {
    return it.future ? 'future' : (it.met ? 'met' : 'open');
  }

  function formView(d, onDone) {
    var metric = d.challenge ? d.challenge.metric : (d.suggest && d.suggest.sleep_total !== null && d.suggest.steps === null ? 'sleep_total' : 'steps');
    var target = d.challenge ? d.challenge.target : (d.suggest ? d.suggest[metric] : null);
    var days = d.challenge ? d.challenge.days : 7;
    var sel = h('select', { class: 'hc-select', 'aria-label': t('ch.metric') }, (d.metrics || ['steps', 'sleep_total']).map(function (m) {
      return h('option', { value: m, selected: m === metric ? 'selected' : null, text: t('ch.m.' + m) });
    }));
    var min = metric === 'sleep_total' ? 180 : 500, max = metric === 'sleep_total' ? 720 : 100000, step = metric === 'sleep_total' ? 5 : 100;
    var inp = h('input', { class: 'hc-input', type: 'number', min: String(min), max: String(max), step: String(step), value: target !== null && target !== undefined ? String(target) : '', placeholder: target === null ? '–' : '' });
    var dsel = h('select', { class: 'hc-select', 'aria-label': t('ch.days') }, (d.lengths || [7, 14, 30]).map(function (n) {
      return h('option', { value: String(n), selected: n === days ? 'selected' : null, text: t('ch.days_n', { n: n }) });
    }));
    sel.addEventListener('change', function () {
      metric = sel.value;
      var s = d.suggest ? d.suggest[metric] : null;
      inp.min = metric === 'sleep_total' ? '180' : '500';
      inp.max = metric === 'sleep_total' ? '720' : '100000';
      inp.step = metric === 'sleep_total' ? '5' : '100';
      inp.value = s !== null && s !== undefined ? String(s) : '';
      inp.placeholder = s === null ? '–' : '';
      hint.textContent = s === null ? t('ch.not_enough') : t('ch.suggest') + ': ' + valText(metric, s);
    });
    var sug = d.suggest ? d.suggest[metric] : null;
    var hint = h('p', { class: 'hc-muted hc-small', text: sug === null || sug === undefined ? t('ch.not_enough') : t('ch.suggest') + ': ' + valText(metric, sug) });
    var btn = h('button', { class: 'hc-btn hc-btn-primary', type: 'submit', text: t('ch.start') });
    var form = h('form', { class: 'hc-ch-form' }, [
      h('label', { class: 'hc-field' }, [h('span', { text: t('ch.metric') }), sel]),
      h('label', { class: 'hc-field' }, [h('span', { text: t('ch.target') }), inp]),
      h('label', { class: 'hc-field' }, [h('span', { text: t('ch.days') }), dsel]),
      btn
    ]);
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      btn.disabled = true;
      HC.api('POST', '/api/challenge', { metric: sel.value, target: inp.value, days: dsel.value }).then(function (r) {
        if (HC.ui && HC.ui.toast) { HC.ui.toast(t('ch.saved')); }
        onDone(r);
      }, function () {
        btn.disabled = false;
        if (HC.ui && HC.ui.toast) { HC.ui.toast(t('ch.error'), true); }
      });
    });
    return h('div', { class: 'hc-ch-new' }, [form, hint]);
  }

  function activeView(c, onDone) {
    var box = h('div', { class: 'hc-ch-on' });
    var pct = Math.max(0, Math.min(100, c.percent || 0));
    box.appendChild(h('div', { class: 'hc-ch-bar', role: 'progressbar', 'aria-valuemin': '0', 'aria-valuemax': '100', 'aria-valuenow': String(pct) }, [
      h('div', { class: 'hc-ch-fill', style: 'width:' + pct + '%' })
    ]));
    box.appendChild(h('p', { class: 'hc-ch-line' }, [
      h('strong', { text: t('ch.progress', { met: HC.num(c.metDays, 0), days: HC.num(c.days, 0) }) }),
      h('span', { class: 'hc-muted hc-small', text: ' · ' + t('ch.streak', { n: HC.num(c.currentStreak, 0) }) + ' · ' + t('ch.best', { n: HC.num(c.bestStreak, 0) }) })
    ]));
    var dayText;
    if (c.todayValue === null || c.todayValue === undefined) { dayText = t('ch.today_nodata'); }
    else { dayText = valText(c.metric, c.todayValue) + ' · ' + (c.todayMet ? t('ch.today_hit') : t('ch.today_miss')); }
    var stateLine = c.status === 'ended' ? t('ch.ended') + ' · ' + t('ch.ended_sum', { met: HC.num(c.metDays, 0), days: HC.num(c.days, 0) })
      : t('ch.today') + ': ' + dayText + ' · ' + t('ch.left', { n: Math.max(0, c.days - c.elapsed) });
    box.appendChild(h('p', { class: 'hc-muted hc-small', text: stateLine }));
    box.appendChild(h('div', { class: 'hc-ch-days', 'aria-hidden': 'true' }, (c.items || []).map(function (it) {
      var st = dayState(it);
      return h('span', { class: 'hc-ch-day ' + st, title: it.day + ' · ' + valText(c.metric, it.value), text: st === 'met' ? '✓' : '·' });
    })));
    var row = h('div', { class: 'hc-row' });
    var reset = h('button', { class: 'hc-btn hc-btn-small', type: 'button', text: t('ch.reset') });
    reset.addEventListener('click', function () {
      reset.disabled = true;
      HC.api('DELETE', '/api/challenge').then(function (r) { if (HC.ui && HC.ui.toast) { HC.ui.toast(t('ch.cleared')); } onDone(r); }, function () { reset.disabled = false; });
    });
    row.appendChild(reset);
    if (c.status === 'ended') {
      var nw = h('button', { class: 'hc-btn hc-btn-small', type: 'button', text: t('ch.new') });
      nw.addEventListener('click', function () { onDone(Object.assign({}, HC.challenge._last, { challenge: null })); });
      row.appendChild(nw);
    }
    box.appendChild(row);
    return box;
  }

  function widget(ui) {
    var card = h('section', { class: 'hc-card hc-ch' });
    function paint(d) {
      HC.challenge._last = d;
      HC.clear(card);
      card.appendChild(h('h2', { text: t('ch.title') }));
      card.appendChild(h('p', { class: 'hc-muted hc-small', text: t('ch.intro') }));
      if (d.challenge) {
        card.appendChild(activeView(d.challenge, paint));
      } else {
        card.appendChild(formView(d, paint));
      }
    }
    HC.api('GET', '/api/challenge').then(paint, function () { if (card.parentNode) { card.parentNode.removeChild(card); } });
    return card;
  }

  C.todayCard = function (ui) { return widget(ui); };
  C.moreCard = function (ui) { return widget(ui); };
  C._pure = { valText: valText, dayState: dayState };
  if (typeof module === 'object' && module.exports) { module.exports = C; }
})(typeof self !== 'undefined' ? self : this);
