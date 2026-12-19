/* Health Check – "Android sync" panel: pairing QR code, status of the companion app, freshness per metric, stale banner. */
(function (root) {
  'use strict';
  var HC = root.HC, h = HC.h, doc = root.document;
  var t = function (k, p) { return HC.i18n.t(k, p); };
  var A = HC.android = {};
  var REPO = 'https://github.com/Mikweb2025-design/healthcheck-sync/releases/latest';

  /* hours -> "3 h", "2 d" */
  A.ago = function (hours) {
    if (hours === null || hours === undefined) { return '–'; }
    return hours < 48 ? hours + ' h' : Math.round(hours / 24) + ' ' + t('days_short');
  };
  /* freshness colour: <= 24 h good, <= 72 h watch, older bad */
  A.level = function (hours) { return hours <= 24 ? 'ok' : hours <= 72 ? 'watch' : 'bad'; };

  /* red banner on Today when the phone went silent, amber one when the last push was refused */
  A.banner = function (st, go) {
    var a = st && st.android;
    if (!a || !a.paired) { return null; }
    if (a.stale) {
      return h('div', { class: 'hc-banner hc-banner-danger', role: 'alert' }, [h('strong', { text: t('and_stale_title', { h: a.hoursSince === null ? '?' : a.hoursSince }) }),
        h('p', { text: t('and_stale_text', { limit: a.staleHours }) }), h('button', { type: 'button', class: 'hc-btn', text: t('go_more'), onclick: go })]);
    }
    if (a.error) {
      return h('div', { class: 'hc-banner hc-banner-warn' }, [h('strong', { text: t('and_error_title') }), h('p', { text: t('and_err_' + a.error.code) !== 'and_err_' + a.error.code ? t('and_err_' + a.error.code) : a.error.code + (a.error.detail ? ' (' + a.error.detail + ')' : '') }),
        h('button', { type: 'button', class: 'hc-btn', text: t('go_more'), onclick: go })]);
    }
    return null;
  };

  function qrBox(pairUrl, onDone) {
    var box = h('div', { class: 'hc-qr' });
    var svgHolder = h('div', { class: 'hc-qr-svg', role: 'img', 'aria-label': t('and_qr_label') });
    var timer = h('p', { class: 'hc-muted hc-small' });
    box.appendChild(svgHolder);
    var qr = root.HCQR.encode(pairUrl, 'M');
    root.HCQR.render(svgHolder, qr, { scale: 6, quiet: 3, fg: '#111', bg: '#fff', title: t('and_qr_label'), duration: 1100 });
    box.appendChild(timer);
    var left = 300;
    var iv = root.setInterval(function () {
      left--;
      if (!doc.body.contains(box)) { root.clearInterval(iv); return; }
      timer.textContent = t('and_qr_hide', { s: left });
      if (left <= 0) { root.clearInterval(iv); onDone(); }
    }, 1000);
    box.stop = function () { root.clearInterval(iv); };
    return box;
  }

  /* the whole panel. ui: {card, btn, toast, errText, reload} from hc-app.js */
  A.card = function (ui) {
    var body = h('div', { class: 'hc-and' });
    var c = ui.card(t('and_title'), [body], { id: 'hc-android' });
    var qrOut = h('div', { class: 'hc-and-pair' });
    var copy = function (text) { return ui.btn(t('copy'), function () { try { root.navigator.clipboard.writeText(text).then(function () { ui.toast(t('copied')); }); } catch (e) { ui.toast(text); } }, 'hc-btn-small'); };

    function pairing(a) {
      var mk = ui.btn(a.tokenSet ? t('and_repair') : t('and_pair'), function () {
        if (a.tokenSet && !root.confirm(t('and_rotate_confirm'))) { return; }
        HC.api('POST', '/api/ingest/token').then(function (r) {
          HC.clear(qrOut);
          var q = qrBox(r.pairUrl, function () { HC.clear(qrOut); });
          qrOut.appendChild(h('div', { class: 'hc-banner hc-banner-info' }, [h('strong', { text: t('and_scan') }), h('p', { class: 'hc-small', text: t('and_scan_once') }), q,
            h('div', { class: 'hc-row' }, [h('code', { class: 'hc-secret', text: r.ingestUrl || r.server }), copy(r.pairUrl)])]));
          a.tokenSet = true;
          draw(a, true);
        }, function (e) { ui.toast(ui.errText(e), true); });
      }, 'hc-btn-primary');
      var rv = ui.btn(t('and_revoke'), function () {
        if (!root.confirm(t('push_revoke_confirm'))) { return; }
        HC.api('DELETE', '/api/ingest/token').then(function () { ui.toast(t('push_revoked')); HC.clear(qrOut); return ui.reload(); });
      }, 'hc-btn-danger');
      return h('div', { class: 'hc-row' }, [mk, a.tokenSet ? rv : null]);
    }

    function statusBlock(a) {
      var lvl = !a.paired ? 'off' : a.stale ? 'bad' : a.error ? 'watch' : 'ok';
      var title = !a.paired ? t('and_not_paired') : a.stale ? t('and_stale_title', { h: a.hoursSince }) : t('and_ok');
      var dev = a.device && (a.device.label || a.device.model) ? [a.device.label, a.device.model && a.device.model !== a.device.label ? a.device.model : '', a.device.os, a.device.app ? 'app ' + a.device.app : ''].filter(Boolean).join(' · ') : '';
      return h('div', { class: 'hc-and-status hc-lvl-' + lvl }, [h('span', { class: 'hc-dot', 'aria-hidden': 'true' }), h('div', {}, [
        h('strong', { text: title }),
        a.lastAt ? h('div', { class: 'hc-small hc-muted', text: t('and_last', { at: HC.dateTime(a.lastAt) }) + (a.lastReceived !== null && a.lastReceived !== undefined ? ' · ' + t('and_rows', { n: HC.num(a.lastReceived, 0), m: HC.num(a.lastNew || 0, 0) }) : '') }) : null,
        dev ? h('div', { class: 'hc-small hc-muted', text: dev }) : null,
        a.error ? h('div', { class: 'hc-small hc-and-err', text: t('and_last_error', { at: HC.dateTime(a.error.at) }) + ': ' + (t('and_err_' + a.error.code) !== 'and_err_' + a.error.code ? t('and_err_' + a.error.code) : a.error.code) + (a.error.detail ? ' (' + a.error.detail + ')' : '') }) : null])]);
    }

    function freshTable(a) {
      if (!a.fresh.length) { return h('p', { class: 'hc-muted hc-small', text: t('and_fresh_none') }); }
      return h('table', { class: 'hc-table hc-small hc-and-fresh' }, [h('thead', {}, [h('tr', {}, [h('th', { text: t('and_metric') }), h('th', { text: t('and_newest') }), h('th', { text: t('and_age') })])]),
        h('tbody', {}, a.fresh.map(function (f) {
          return h('tr', {}, [h('td', {}, [h('span', { class: 'hc-dot hc-lvl-' + A.level(f.ageHours), 'aria-hidden': 'true' }), ' ' + t('am_' + f.metric)]), h('td', { class: 'hc-num', text: HC.dateTime(f.dataAt) }), h('td', { class: 'hc-num', text: A.ago(f.ageHours) })]);
        }))]);
    }

    function logTable(a) {
      if (!a.log.length) { return null; }
      return h('details', { class: 'hc-how' }, [h('summary', { text: t('and_log') }), h('table', { class: 'hc-table hc-small' }, [h('tbody', {}, a.log.slice(0, 10).map(function (l) {
        return h('tr', {}, [h('td', { text: HC.dateTime(l.at) }), h('td', { text: l.ok ? '✓ ' + HC.num(l.received, 0) + ' / +' + HC.num(l.new, 0) : '✗ ' + (t('and_err_' + l.code) !== 'and_err_' + l.code ? t('and_err_' + l.code) : l.code) }), h('td', { class: 'hc-muted', text: l.device || '' })]);
      }))])]);
    }

    function settings(a) {
      var sel = h('select', { name: 'androidStaleHours', 'aria-label': t('and_stale_after') }, [0, 12, 24, 48, 72, 168].map(function (v) {
        return h('option', { value: String(v), selected: a.staleHours === v ? true : null, text: v === 0 ? t('and_stale_off') : v < 72 ? v + ' h' : v === 72 ? '72 h' : '7 ' + t('days_short') });
      }));
      var chk = h('input', { type: 'checkbox', checked: a.notify ? true : null });
      var save = function () {
        HC.api('PUT', '/api/settings', { androidStaleHours: Number(sel.value), androidStaleNotify: chk.checked }).then(function () { ui.toast(t('saved')); return ui.reload(); }, function (e) { ui.toast(ui.errText(e), true); });
      };
      sel.addEventListener('change', save); chk.addEventListener('change', save);
      return h('div', { class: 'hc-row' }, [h('label', { class: 'hc-field hc-inline' }, [h('span', { text: t('and_stale_after') }), sel]), h('label', { class: 'hc-check' }, [chk, h('span', { text: t('and_notify') })])]);
    }

    function draw(a, keepQr) {
      var keep = keepQr ? qrOut : null;
      HC.clear(body);
      body.appendChild(h('p', { class: 'hc-muted', text: t('and_intro') }));
      body.appendChild(statusBlock(a));
      body.appendChild(pairing(a));
      body.appendChild(keep || qrOut);
      if (a.paired) { body.appendChild(h('h3', { text: t('and_fresh_title') })); body.appendChild(freshTable(a)); body.appendChild(settings(a)); }
      var lt = logTable(a); if (lt) { body.appendChild(lt); }
      body.appendChild(h('details', { class: 'hc-how', open: a.paired ? null : true }, [h('summary', { text: t('and_how') }),
        h('ol', {}, [1, 2, 3, 4, 5].map(function (i) { return h('li', { text: t('and_step_' + i) }); })),
        h('p', {}, [h('a', { class: 'hc-btn hc-btn-small', href: REPO, target: '_blank', rel: 'noopener', text: t('and_get_app') })]),
        h('p', { class: 'hc-muted hc-small', text: t('and_shared_token') })]));
    }

    HC.api('GET', '/api/android').then(function (a) { draw(a, false); }, function () { c.hidden = true; });
    return c;
  };
})(self);
