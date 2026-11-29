/* SPDX-License-Identifier: AGPL-3.0-or-later
 * Health Check - Blood pressure and glucose: last readings, 7/30-day averages, personal normal, categories, manual entry.
 */
(function (root) {
  'use strict';
  var HC = root.HC = root.HC || {};
  var L = ((document.documentElement.lang || 'en').slice(0, 2));
  if (['de', 'it'].indexOf(L) < 0) { L = 'en'; }
  var T = {
    en: { title: 'Pressure & glucose', sys: 'Systolic', dia: 'Diastolic', pulse: 'Pulse', glucose: 'Glucose', mgdl: 'mg/dL', mmol: 'mmol/L',
      manual: 'Manual entry', category: 'Category', avg7: 'Last 7 days', avg30: 'Last 30 days', normal: 'Normal range', readings: 'Readings',
      cat_optimal: 'Optimal', cat_normal: 'Normal', cat_high_normal: 'High normal', cat_grade1: 'Grade 1 hypertension', cat_grade2: 'Grade 2 hypertension', cat_grade3: 'Grade 3 hypertension',
      cat_fasting_low: 'Low (fasting)', cat_fasting_normal: 'Normal (fasting)', cat_fasting_elevated: 'Elevated (fasting)', cat_fasting_high: 'High (fasting)',
      cat_after_low: 'Low (after meal)', cat_after_elevated: 'Elevated (after meal)', cat_after_high: 'High (after meal)', cat_random_low: 'Low', cat_random_high: 'High',
      add: 'Add', save: 'Save', cancel: 'Cancel', err: 'Could not save' },
    de: { title: 'Druck & Glukose', sys: 'Systolisch', dia: 'Diastolisch', pulse: 'Puls', glucose: 'Glukose', mgdl: 'mg/dL', mmol: 'mmol/L',
      manual: 'Manuelle Eingabe', category: 'Kategorie', avg7: 'Letzte 7 Tage', avg30: 'Letzte 30 Tage', normal: 'Normalbereich', readings: 'Messungen',
      cat_optimal: 'Optimal', cat_normal: 'Normal', cat_high_normal: 'Hochnormal', cat_grade1: 'Hypertonie Grad 1', cat_grade2: 'Hypertonie Grad 2', cat_grade3: 'Hypertonie Grad 3',
      cat_fasting_low: 'Niedrig (nüchtern)', cat_fasting_normal: 'Normal (nüchtern)', cat_fasting_elevated: 'Erhöht (nüchtern)', cat_fasting_high: 'Hoch (nüchtern)',
      cat_after_low: 'Niedrig (nach Mahlzeit)', cat_after_elevated: 'Erhöht (nach Mahlzeit)', cat_after_high: 'Hoch (nach Mahlzeit)', cat_random_low: 'Niedrig', cat_random_high: 'Hoch',
      add: 'Hinzufügen', save: 'Speichern', cancel: 'Abbrechen', err: 'Speichern fehlgeschlagen' },
    it: { title: 'Pressione & glicemia', sys: 'Sistolica', dia: 'Diastolica', pulse: 'Polso', glucose: 'Glicemia', mgdl: 'mg/dL', mmol: 'mmol/L',
      manual: 'Inserimento manuale', category: 'Categoria', avg7: 'Ultimi 7 giorni', avg30: 'Ultimi 30 giorni', normal: 'Intervallo normale', readings: 'Letture',
      cat_optimal: 'Ottimale', cat_normal: 'Normale', cat_high_normal: 'Normale alto', cat_grade1: 'Ipertensione grado 1', cat_grade2: 'Ipertensione grado 2', cat_grade3: 'Ipertensione grado 3',
      cat_fasting_low: 'Bassa (a digiuno)', cat_fasting_normal: 'Normale (a digiuno)', cat_fasting_elevated: 'Elevata (a digiuno)', cat_fasting_high: 'Alta (a digiuno)',
      cat_after_low: 'Bassa (dopo pasto)', cat_after_elevated: 'Elevata (dopo pasto)', cat_after_high: 'Alta (dopo pasto)', cat_random_low: 'Bassa', cat_random_high: 'Alta',
      add: 'Aggiungi', save: 'Salva', cancel: 'Annulla', err: 'Salvataggio non riuscito' }
  }[L];
  var COL = { bp_sys: '#e5484d', bp_dia: '#e5484d', glucose: '#3ba7e0' };

  function url(p) { return (window.OC && OC.generateUrl) ? OC.generateUrl('/apps/healthcheck' + p) : '/index.php/apps/healthcheck' + p; }
  function tok() { return (window.OC && OC.requestToken) || (document.head && document.head.getAttribute('data-requesttoken')) || ''; }
  function api(method, p, body) {
    return fetch(url(p), { method: method, headers: { 'Content-Type': 'application/json', requesttoken: tok(), 'OCS-APIREQUEST': 'true' }, body: body ? JSON.stringify(body) : undefined, credentials: 'same-origin' })
      .then(function (r) { return r.json().then(function (j) { if (!r.ok) { throw j; } return j; }); });
  }
  function h(tag, attrs, kids) {
    var e = document.createElement(tag), k;
    for (k in (attrs || {})) { if (k === 'text') { e.textContent = attrs[k]; } else if (k === 'class') { e.className = attrs[k]; } else { e.setAttribute(k, attrs[k]); } }
    (kids || []).forEach(function (c) { if (c) { e.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); } });
    return e;
  }
  function num(v, lo, hi) { var i = h('input', { type: 'number', min: lo, max: hi }); i.value = v; return i; }
  function sel(opts, val) { var s = h('select'); Object.keys(opts).forEach(function (k) { var o = h('option', { value: k, text: opts[k] }); if (k === val) { o.selected = true; } s.appendChild(o); }); return s; }

  function bpCat(sys, dia) {
    if (sys >= 180 || dia >= 110) { return 'cat_grade3'; }
    if (sys >= 160 || dia >= 100) { return 'cat_grade2'; }
    if (sys >= 140 || dia >= 90) { return 'cat_grade1'; }
    if (sys >= 130 || dia >= 85) { return 'cat_high_normal'; }
    if (sys >= 120 || dia >= 80) { return 'cat_normal'; }
    return 'cat_optimal';
  }
  function gluCat(mgdl, ctx) {
    if (mgdl < 70) { return ctx === 'fasting' || ctx === 'before_meal' ? 'cat_fasting_low' : (ctx === 'after_meal' ? 'cat_after_low' : 'cat_random_low'); }
    if (ctx === 'fasting' || ctx === 'before_meal') {
      if (mgdl >= 126) { return 'cat_fasting_high'; }
      if (mgdl >= 100) { return 'cat_fasting_elevated'; }
      return 'cat_fasting_normal';
    }
    if (ctx === 'after_meal') {
      if (mgdl >= 200) { return 'cat_after_high'; }
      if (mgdl >= 140) { return 'cat_after_elevated'; }
      return 'cat_after_low';
    }
    return mgdl >= 200 ? 'cat_random_high' : null;
  }

  function drawMeasures(d) {
    var rootEl = document.getElementById('hc-vitals');
    if (!rootEl) { return; }
    var unitGlu = d.settings && d.settings.unit_glucose === 'mmol' ? 'mmol' : 'mgdl';

    function formatGlu(v) { return unitGlu === 'mmol' ? HC.num(v / 18.0156, 1) + ' mmol/L' : HC.num(v, 0) + ' mg/dL'; }
    function formatGluNum(v) { return unitGlu === 'mmol' ? (v / 18.0156).toFixed(1) : v; }

    var main = h('div', { class: 'hc-main' });

    // BP
    var bp = d.blood_pressure;
    if (bp && bp.has) {
      var bpc = bp.last ? bpCat(bp.last.sys, bp.last.dia) : null;
      var last = bp.last ? h('div', { class: 'hc-num', style: 'color:' + COL.bp_sys }, [
        HC.num(bp.last.sys, 0), '/', HC.num(bp.last.dia, 0), ' ', T.dia, ' ', bp.last.pulse ? '(' + HC.num(bp.last.pulse, 0) + ' ' + T.pulse + ')' : ''
      ]) : h('p', { text: '–' });
      main.appendChild(h('div', { class: 'hc-card hc-vitals-bp', id: 'hc-vitals-bp' }, [
        h('h3', { text: T.title }),
        h('div', { class: 'hc-vitals-row' }, [h('div', {}, [h('span', { text: T.sys + ':' }), ' ', last])]),
        h('div', { class: 'hc-muted', text: (bp.last && bp.last.category ? T[bp.last.category] : '') + ' · ' + (bp.last.manual ? T.manual : T.readings + ' ' + bp.count) }),
        bp.avg7 ? h('div', { class: 'hc-muted hc-small', text: T.avg7 + ': ' + HC.num(bp.avg7.sys, 0) + '/' + HC.num(bp.avg7.dia, 0) }) : null,
        bp.avg30 ? h('div', { class: 'hc-muted hc-small', text: T.avg30 + ': ' + HC.num(bp.avg30.sys, 0) + '/' + HC.num(bp.avg30.dia, 0) }) : null,
        h('div', { class: 'hc-muted', text: T.normal + ': ' + (bp.normal.sys ? HC.num(bp.normal.sys.lo, 0) + '-' + HC.num(bp.normal.sys.hi, 0) : '–') + ' / ' + (bp.normal.dia ? HC.num(bp.normal.dia.lo, 0) + '-' + HC.num(bp.normal.dia.hi, 0) : '–') }),
        bp.readings && bp.readings.length ? h('div', { class: 'hc-table hc-small hc-vitals-readings' }, [
          h('table', { class: 'hc-table hc-small' }, [
            h('thead', {}, [h('tr', {}, [h('th', { text: T.readings }), h('th', { text: T.sys }), h('th', { text: T.dia }), h('th', { text: T.pulse }), h('th', { text: T.category })])]),
            h('tbody', {}, bp.readings.slice(0, 10).map(function (r) {
              var cat = r.category ? bpCat(r.sys, r.dia) : null;
              return h('tr', {}, [
                h('td', { text: r.day }),
                h('td', { class: 'hc-num', text: HC.num(r.sys, 0) }),
                h('td', { class: 'hc-num', text: HC.num(r.dia, 0) }),
                h('td', { class: 'hc-num', text: r.pulse ? HC.num(r.pulse, 0) : '–' }),
                h('td', { text: T[cat] || '' })
              ]);
            }))
          ])
        ]) : null,
        h('div', { class: 'hc-vitals-actions' }, [
          h('button', { type: 'button', class: 'hc-btn hc-btn-primary', text: T.manual, onclick: function () { openBpModal(); } })
        ])
      ]));
    }

    // Glucose
    var gl = d.glucose;
    if (gl && gl.has) {
      var glc = gl.last ? gluCat(gl.last.value, gl.last.context) : null;
      var lastGlu = gl.last ? h('div', { class: 'hc-num', style: 'color:' + COL.glucose }, [formatGlu(gl.last.value)]) : h('p', { text: '–' });
      main.appendChild(h('div', { class: 'hc-card hc-vitals-gl', id: 'hc-vitals-gl' }, [
        h('h3', { text: T.glucose }),
        h('div', { class: 'hc-vitals-row' }, [h('div', {}, [h('span', { text: T.glucose + ':' }), ' ', lastGlu])]),
        h('div', { class: 'hc-muted', text: (gl.last && gl.last.category ? T[gl.last.category] : '') + ' · ' + (gl.last.manual ? T.manual : T.readings + ' ' + gl.count) }),
        gl.avg7 ? h('div', { class: 'hc-muted hc-small', text: T.avg7 + ': ' + formatGlu(gl.avg7.avg) }) : null,
        gl.avg30 ? h('div', { class: 'hc-muted hc-small', text: T.avg30 + ': ' + formatGlu(gl.avg30.avg) }) : null,
        h('div', { class: 'hc-vitals-actions' }, [
          h('button', { type: 'button', class: 'hc-btn hc-btn-primary', text: T.manual, onclick: function () { openGluModal(); } })
        ])
      ]));
    }

    rootEl.appendChild(main);

    function openBpModal() {
      var prev = document.activeElement;
      var body = h('div', { class: 'hc-modal-body' });
      var sysI = num(bp.last ? bp.last.sys : 120, 50, 300);
      var diaI = num(bp.last ? bp.last.dia : 80, 30, 200);
      var pulI = num(bp.last ? bp.last.pulse || 60 : 60, 30, 250);
      var catO = sel({ cat_optimal: T.cat_optimal, cat_normal: T.cat_normal, cat_high_normal: T.cat_high_normal, cat_grade1: T.cat_grade1, cat_grade2: T.cat_grade2, cat_grade3: T.cat_grade3 }, bpCat(sysI.value, diaI.value));
      sysI.addEventListener('input', function () { catO.value = bpCat(sysI.value, diaI.value); });
      diaI.addEventListener('input', function () { catO.value = bpCat(sysI.value, diaI.value); });
      var msg = h('span', { class: 'hc-muted' }), save = h('button', { type: 'button', class: 'hc-btn hc-btn-primary', text: T.save });
      body.appendChild(h('div', { class: 'hc-row hc-mb' }, [h('label', { text: T.sys }), sysI, h('span', { class: 'hc-muted', text: 'mmHg' })]));
      body.appendChild(h('div', { class: 'hc-row hc-mb' }, [h('label', { text: T.dia }), diaI, h('span', { class: 'hc-muted', text: 'mmHg' })]));
      body.appendChild(h('div', { class: 'hc-row hc-mb' }, [h('label', { text: T.pulse }), pulI, h('span', { class: 'hc-muted', text: 'bpm' })]));
      body.appendChild(h('div', { class: 'hc-row', style: 'align-items:flex-start' }, [h('label', { text: T.category }), catO]));

      var modal = h('div', { class: 'hc-modal' }, [
        h('div', { class: 'hc-modal-backdrop', onclick: function (e) { if (e.target === modal) { close(); } } }, [
          h('div', { class: 'hc-modal-dialog' }, [
            h('h2', { text: T.manual }),
            body,
            h('div', { class: 'hc-row hc-modal-actions' }, [save, h('button', { type: 'button', class: 'hc-btn', text: T.cancel, onclick: close })]),
            msg
          ])
        ])
      ]);
      document.body.appendChild(modal);
      sysI.focus();

      function close() {
        document.removeEventListener('keydown', key);
        modal.parentNode && modal.parentNode.removeChild(modal);
        if (prev && prev.focus) { prev.focus(); }
      }
      function key(e) { if (e.key === 'Escape') { close(); } }
      save.addEventListener('click', function () {
        save.disabled = true; msg.textContent = '';
        api('POST', '/api/measures', { kind: 'bp', sys: parseInt(sysI.value, 10), dia: parseInt(diaI.value, 10), pulse: pulI.value ? parseInt(pulI.value, 10) : null, category: catO.value, manual: true })
          .then(function () { close(); rootEl.parentNode && rootEl.parentNode.removeChild(rootEl); })
          .catch(function (e) { msg.textContent = T.err + ': ' + (e && e.error || ''); save.disabled = false; });
      });
      document.addEventListener('keydown', key, true);
    }

    function openGluModal() {
      var prev = document.activeElement;
      var body = h('div', { class: 'hc-modal-body' });
      var valI = h('input', { type: 'number', step: unitGlu === 'mmol' ? '0.1' : '1' });
      valI.value = unitGlu === 'mmol' ? '5.5' : '99';
      var ctxO = sel({ fasting: 'A digiuno', before_meal: 'Prima del pasto', after_meal: 'Dopo il pasto', random: 'Casuale' }, 'fasting');
      var catO = sel({ cat_fasting_low: T.cat_fasting_low, cat_fasting_normal: T.cat_fasting_normal, cat_fasting_elevated: T.cat_fasting_elevated, cat_fasting_high: T.cat_fasting_high,
        cat_after_low: T.cat_after_low, cat_after_elevated: T.cat_after_elevated, cat_after_high: T.cat_after_high, cat_random_low: T.cat_random_low, cat_random_high: T.cat_random_high }, gluCat(parseFloat(valI.value), 'fasting'));
      valI.addEventListener('input', function () { catO.value = gluCat(parseFloat(valI.value), ctxO.value); });
      ctxO.addEventListener('change', function () { catO.value = gluCat(parseFloat(valI.value), ctxO.value); });
      var msg = h('span', { class: 'hc-muted' }), save = h('button', { type: 'button', class: 'hc-btn hc-btn-primary', text: T.save });

      var unitLabel = unitGlu === 'mmol' ? 'mmol/L' : 'mg/dL';
      body.appendChild(h('div', { class: 'hc-row hc-mb' }, [h('label', { text: T.glucose }), valI, h('span', { class: 'hc-muted', text: unitLabel })]));
      body.appendChild(h('div', { class: 'hc-row hc-mb' }, [h('label', { text: T.context || (unitGlu === 'mmol' ? ' contesto' : ' contesto') }), ctxO]));
      body.appendChild(h('div', { class: 'hc-row', style: 'align-items:flex-start' }, [h('label', { text: T.category }), catO]));

      var modal = h('div', { class: 'hc-modal' }, [
        h('div', { class: 'hc-modal-backdrop', onclick: function (e) { if (e.target === modal) { close(); } } }, [
          h('div', { class: 'hc-modal-dialog' }, [
            h('h2', { text: T.manual }),
            body,
            h('div', { class: 'hc-row hc-modal-actions' }, [save, h('button', { type: 'button', class: 'hc-btn', text: T.cancel, onclick: close })]),
            msg
          ])
        ])
      ]);
      document.body.appendChild(modal);
      valI.focus();

      function close() {
        document.removeEventListener('keydown', key);
        modal.parentNode && modal.parentNode.removeChild(modal);
        if (prev && prev.focus) { prev.focus(); }
      }
      function key(e) { if (e.key === 'Escape') { close(); } }
      save.addEventListener('click', function () {
        var v = parseFloat(valI.value);
        if (isNaN(v) || (unitGlu === 'mmol' && (v < 1 || v > 50)) || (unitGlu === 'mgdl' && (v < 20 || v > 600))) {
          msg.textContent = 'Value not valid';
          return;
        }
        save.disabled = true; msg.textContent = '';
        api('POST', '/api/measures', { kind: 'glucose', value: v, context: ctxO.value, category: catO.value, manual: true })
          .then(function () { close(); rootEl.parentNode && rootEl.parentNode.removeChild(rootEl); })
          .catch(function (e) { msg.textContent = T.err + ': ' + (e && e.error || ''); save.disabled = false; });
      });
      document.addEventListener('keydown', key, true);
    }
  }

  HC.vitalsDraw = drawMeasures;
}(typeof self !== 'undefined' ? self : this));
