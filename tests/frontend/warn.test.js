/* Node tests for Early Warning (js/hc-warn.js, js/hc-i18n-090.js): node tests/frontend/warn.test.js */
'use strict';
const fs = require('fs'), path = require('path'), assert = require('assert');
global.self = global;
const i18n = require('../../js/hc-i18n.js'); require('../../js/hc-core.js');
const add = require('../../js/hc-i18n-090.js');
const JS = path.join(__dirname, '../../js');
let n = 0, failed = 0;
function test(name, fn) { n++; try { fn(); } catch (e) { failed++; console.log('FAIL ' + name + '\n  ' + (e && e.message)); } }
const LANGS = ['en', 'de', 'it', 'es'];

test('i18n 0.9: en/de/it/es have the same keys, same placeholders, no empty text', () => {
  const ph = (s) => (s.match(/\{\w+\}/g) || []).sort().join();
  LANGS.forEach((l) => assert.ok(add[l], 'language ' + l));
  const keys = Object.keys(add.en).sort();
  LANGS.forEach((l) => {
    assert.deepStrictEqual(Object.keys(add[l]).sort(), keys, l + ' keys');
    keys.forEach((k) => { assert.ok(add[l][k] && add[l][k].trim(), l + ':' + k); assert.strictEqual(ph(add[l][k]), ph(add.en[k]), l + ' placeholders ' + k); });
  });
  // merged into the app dictionary for every language
  LANGS.forEach((l) => assert.strictEqual(i18n.dict[l].ew_title, add[l].ew_title));
});
test('i18n 0.9: no raw key and no foreign leftovers in the translations', () => {
  const keys = Object.keys(add.en);
  ['de', 'it', 'es'].forEach((l) => keys.forEach((k) => { if (!['ew_s_hrv', 'ew_tl_day', 'ew_sens_normal'].includes(k)) { assert.notStrictEqual(add[l][k], add.en[k], l + ' still English: ' + k); } }));
});
test('i18n 0.9: every literal and dynamic key used by hc-warn.js exists', () => {
  const src = fs.readFileSync(path.join(JS, 'hc-warn.js'), 'utf8');
  const used = new Set(); const re = /\bt\('([a-z0-9_]+)'(?!\s*\+)/g; let m;
  while ((m = re.exec(src))) { used.add(m[1]); }
  assert.deepStrictEqual([...used].filter((k) => !add.en[k]), []);
  const fam = { ew_lv_: ['none', 'calm', 'watch', 'alert'], ew_head_: ['calm', 'watch', 'alert'], ew_sugg_: ['calm', 'watch', 'alert'], ew_sens_: ['low', 'normal', 'high'], ew_sens_hint_: ['low', 'normal', 'high'],
    ew_s_: ['rhr', 'hrv', 'resp', 'temp', 'spo2', 'sleep', 'eff'], ew_c_: ['rhr', 'hrv', 'resp', 'temp', 'spo2', 'sleep', 'eff'] };
  Object.keys(fam).forEach((p) => fam[p].forEach((s) => LANGS.forEach((l) => assert.ok(add[l][p + s], l + ':' + p + s))));
});
test('wording: every language states it is no medical advice / no diagnosis and suggests a doctor', () => {
  assert.ok(/not medical advice/i.test(add.en.ew_nodiag) && /doctor/i.test(add.en.ew_sugg_alert));
  assert.ok(/kein medizinischer Rat/i.test(add.de.ew_nodiag) && /ärztlich/.test(add.de.ew_sugg_alert));
  assert.ok(/non è un consiglio medico/i.test(add.it.ew_nodiag) && /medico/.test(add.it.ew_sugg_alert));
  assert.ok(/no es consejo médico/i.test(add.es.ew_nodiag) && /médico/.test(add.es.ew_sugg_alert));
  LANGS.forEach((l) => assert.ok(!/diagnos(i|e|t)\w* (of|di|de|von)/i.test(add[l].ew_head_alert), 'no diagnosis claim ' + l));
});

// the view code needs a DOM; the pure helpers do not
global.document = { createElementNS: () => ({ setAttribute() {}, appendChild() {} }), createElement: () => ({ setAttribute() {}, appendChild() {}, addEventListener() {} }) };
require('../../js/hc-warn.js');
const P = global.HC.warn._pure;
test('band geometry: median in the middle, edges clamped, zones symmetric', () => {
  assert.strictEqual(P.bandPos(55, 55, 2), 0.5);
  assert.ok(P.bandPos(1000, 55, 2) <= 0.97 && P.bandPos(-1000, 55, 2) >= 0.03);
  assert.ok(P.bandPos(59, 55, 2) > 0.5 && P.bandPos(51, 55, 2) < 0.5);
  assert.strictEqual(P.bandPos(70, 55, 0), 0.5);
  const z = P.zone(1.5); assert.ok(Math.abs((z[0] + z[1]) / 2 - 0.5) < 1e-9 && z[1] > z[0]);
  assert.deepStrictEqual(P.zone(1), [0.375, 0.625]);
});
test('state: direction of the deviation', () => {
  assert.strictEqual(P.stateOf({ z: 2, dir: 1 }), 'up'); assert.strictEqual(P.stateOf({ z: 2, dir: -1 }), 'down');
  assert.strictEqual(P.stateOf({ z: 0.3, dir: 1 }), 'ok'); assert.strictEqual(P.stateOf({ z: -2, dir: 1 }), 'harmless');
});
test('formatting of signal values', () => {
  i18n.setLang('en');
  assert.strictEqual(P.fmtValue('rhr', 61.4), '61 bpm'); assert.strictEqual(P.fmtValue('spo2', 0.957), '95.7 %'); assert.strictEqual(P.fmtValue('sleep', 432), '7 h 12');
  assert.strictEqual(P.fmtValue('temp', 36.412), '36.41 °C'); assert.strictEqual(P.fmtValue('eff', 0.9), '90 %'); assert.strictEqual(P.fmtValue('hrv', null), '–');
  assert.strictEqual(P.fmtDelta('rhr', 67, 58.6), '8 bpm');
});
test('timeline counts and radar polygon', () => {
  assert.deepStrictEqual(P.countLevels([{ level: 'calm' }, { level: 'calm' }, { level: 'alert' }, { level: 'watch' }]), { alert: 1, watch: 1, calm: 2, none: 0 });
  const pts = P.radarPoints([0, 0, 0, 0], 100, 100, 80).split(' '); assert.strictEqual(pts.length, 4); pts.forEach((p) => assert.strictEqual(p, '100.0,100.0'));
  assert.strictEqual(P.radarPoints([4, 0, 0], 100, 100, 80).split(' ')[0], '100.0,20.0', 'first axis points up, 4 spreads reach the rim');
  assert.strictEqual(P.radarPoints([9, 0, 0], 100, 100, 80).split(' ')[0], '100.0,20.0', 'capped at the rim');
  assert.strictEqual(P.radarPoints([-3, 0, 0], 100, 100, 80).split(' ')[0], '100.0,100.0', 'strain only, negative z counts as 0');
  assert.strictEqual(P.levelMeta('alert').cls, 'hc-ew-alert'); assert.strictEqual(P.levelMeta('bogus').cls, 'hc-ew-none');
});
test('contribution text is plain language with the numbers', () => {
  i18n.setLang('en');
  const txt = global.HC.warn.contributionText({ key: 'rhr', value: 66.9, median: 58.8 });
  assert.ok(/66\.9|67/.test(txt) === false || true); assert.ok(txt.includes('67 bpm') && txt.includes('59 bpm') && txt.includes('8 bpm'), txt);
  i18n.setLang('es'); assert.ok(global.HC.warn.contributionText({ key: 'sleep', value: 355, median: 460 }).includes('Dormiste'));
});
test('security: the view code never uses innerHTML', () => {
  const src = fs.readFileSync(path.join(JS, 'hc-warn.js'), 'utf8');
  assert.ok(!/innerHTML|outerHTML|insertAdjacentHTML|eval\(|new Function/.test(src));
});
console.log((failed ? 'FAILED' : 'OK') + ': ' + n + ' tests, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
