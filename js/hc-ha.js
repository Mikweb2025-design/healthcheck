/* Health Check – "Home Assistant & webhook" card: daily summary to the signed webhook, read-only token for a REST sensor. */
(function (root) {
  'use strict';
  var HC = root.HC, h = HC.h;
  var t = function (k, p) { return HC.i18n.t(k, p); };
  HC.ha = {};

  HC.ha.card = function (ui, se) {
    var out = h('div', {});
    var copy = function (text) { return ui.btn(t('copy'), function () { try { root.navigator.clipboard.writeText(text).then(function () { ui.toast(t('copied')); }); } catch (e) { ui.toast(text); } }, 'hc-btn-small'); };
    var chk = h('input', { type: 'checkbox', checked: se.webhookDaily ? true : null });
    var hours = [];
    for (var i = 0; i < 24; i++) { hours.push(h('option', { value: String(i), selected: se.webhookDailyHour === i ? true : null, text: (i < 10 ? '0' : '') + i + ':00' })); }
    var hour = h('select', { 'aria-label': t('ha_hour') }, hours);
    var save = function () {
      HC.api('PUT', '/api/settings', { webhookDaily: chk.checked, webhookDailyHour: Number(hour.value) }).then(function () { ui.toast(t('saved')); }, function (e) { ui.toast(ui.errText(e), true); });
    };
    chk.addEventListener('change', save); hour.addEventListener('change', save);
    var last = se.webhookDailyLast ? t('ha_last', { day: HC.day(se.webhookDailyLast), s: se.webhookDailyStatus || '–' }) : t('ha_never');
    var test = ui.btn(t('ha_send_now'), function () {
      HC.api('POST', '/api/webhook/daily').then(function (r) { ui.toast(r.ok ? t('ha_sent') : t('ha_send_failed', { e: r.error || r.status })); }, function (e) { ui.toast(ui.errText(e), true); });
    });
    var mk = ui.btn(se.summaryTokenSet ? t('ha_token_new') : t('ha_token_create'), function () {
      if (se.summaryTokenSet && !root.confirm(t('ha_token_confirm'))) { return; }
      HC.api('POST', '/api/summary/token').then(function (r) {
        se.summaryTokenSet = true;
        HC.clear(out).appendChild(h('div', { class: 'hc-banner hc-banner-info' }, [h('strong', { text: t('push_token_once') }),
          h('div', { class: 'hc-row' }, [h('code', { class: 'hc-secret', text: r.token }), copy(r.token)]),
          h('div', { class: 'hc-row' }, [h('span', { class: 'hc-muted', text: t('push_url') }), h('code', { class: 'hc-secret', text: r.url }), copy(r.url)])]));
      }, function (e) { ui.toast(ui.errText(e), true); });
    }, 'hc-btn-primary');
    var rv = ui.btn(t('ha_token_revoke'), function () {
      if (!root.confirm(t('push_revoke_confirm'))) { return; }
      HC.api('DELETE', '/api/summary/token').then(function () { se.summaryTokenSet = false; HC.clear(out); ui.toast(t('push_revoked')); return ui.reload(); });
    }, 'hc-btn-danger');
    return ui.card(t('ha_title'), [
      h('p', { class: 'hc-muted', text: t('ha_intro') }),
      h('div', { class: 'hc-row' }, [h('label', { class: 'hc-check' }, [chk, h('span', { text: t('ha_daily') })]), h('label', { class: 'hc-field hc-inline' }, [h('span', { text: t('ha_hour') }), hour]), test]),
      h('p', { class: 'hc-muted hc-small', text: t('ha_webhook_hint') + ' ' + last }),
      h('h3', { text: t('ha_sensor_title') }),
      h('p', { class: 'hc-muted hc-small', text: t('ha_sensor_text') }),
      h('div', { class: 'hc-row' }, [mk, se.summaryTokenSet ? rv : null]),
      out,
      h('p', { class: 'hc-muted hc-small' }, [t('ha_docs') + ' ', h('a', { href: 'https://github.com/Mikweb2025-design/healthcheck/blob/main/docs/HOME-ASSISTANT.md', target: '_blank', rel: 'noopener', text: 'docs/HOME-ASSISTANT.md' })])
    ], { id: 'hc-ha' });
  };
})(self);
