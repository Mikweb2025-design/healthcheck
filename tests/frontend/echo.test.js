/* Node tests for Echoes (js/hc-echo.js, js/hc-i18n-echo.js): node tests/frontend/echo.test.js */
'use strict';
const assert = require('assert'), fs = require('fs'), path = require('path');
global.self = global;
const i18n = require('../../js/hc-i18n.js'); require('../../js/hc-core.js');
const add = require('../../js/hc-i18n-echo.js');
const P = require('../../js/hc-echo.js')._pure;
const demo = require('./echo-demo.json');
let n = 0, failed = 0;
function test(name, fn) { n++; try { fn(); } catch (e) { failed++; console.log('FAIL ' + name + '\n  ' + (e && e.message)); } }
const LANGS = ['en', 'de', 'it', 'es'];

test('i18n: same keys and placeholders in four languages, every used key exists', () => {
  const keys = Object.keys(add.en).sort(), ph = (s) => (s.match(/\{\w+\}/g) || []).sort().join();
  LANGS.forEach((l) => {
    assert.deepStrictEqual(Object.keys(add[l]).sort(), keys, l);
    keys.forEach((k) => { assert.ok(add[l][k].trim(), l + ':' + k); assert.strictEqual(ph(add[l][k]), ph(add.en[k]), l + ' ' + k); });
  });
  const src = fs.readFileSync(path.join(__dirname, '../../js/hc-echo.js'), 'utf8');
  (src.match(/'ec\.[\w.]*\w'/g) || []).forEach((k) => assert.ok(add.en[k.slice(1, -1)], k));
  ['resting_hr', 'hrv', 'sleep_total', 'steps', 'spo2_avg'].forEach((m) => assert.ok(add.en['ec.m.' + m], m));
});
test('every state is worded without leftovers in all languages', () => {
  LANGS.forEach((l) => {
    i18n.setLang(l);
    const ord = Object.assign({}, demo.w7, { ordinary: true });
    [demo.w3, demo.w7, demo.w14, demo.noecho, demo.short, demo.few, demo.empty, ord].forEach((d) => {
      const f = P.finding(d);
      [f.line, f.proof].forEach((s) => assert.ok(s && !/[{}]|undefined|NaN|ec\./.test(s), l + ' ' + d.status + ': ' + s));
    });
  });
  i18n.setLang('en');
});
test('values are written with sign and unit', () => {
  assert.strictEqual(P.fmt('resting_hr', 4.4, true), '+4 bpm');
  assert.strictEqual(P.fmt('resting_hr', -0.2, true), '±0 bpm');
  assert.strictEqual(P.fmt('sleep_total', -35, true), '−35 min');
  assert.strictEqual(P.fmt('sleep_total', 425, false), '7 h 05');
  assert.strictEqual(P.fmt('spo2_avg', -0.75, true), '−0.8 %');
  assert.strictEqual(P.fmt('hrv', null, true), '–');
});
test('median, ties and empties', () => {
  assert.strictEqual(P.median([]), null); assert.strictEqual(P.median([null, 3]), 3); assert.strictEqual(P.median([4, 1, 3, 2]), 2.5);
});
test('outcome counts only echoes with following values', () => {
  const d = { lead: { metric: 'hrv' }, echoes: [{ next: { hrv: [1] }, back: { hrv: 3 } }, { next: { hrv: [null] }, back: { hrv: null } }, { next: { hrv: [2] }, back: { hrv: null } }, { next: { hrv: [1] }, back: { hrv: 4 } }] };
  assert.deepStrictEqual(P.outcome(d), { metric: 'hrv', m: 3, k: 2, d: 4 });
});
test('middle line needs three echoes', () => {
  const e = (a) => ({ next: { x: a } });
  assert.deepStrictEqual(P.medianLine({ horizon: 2, echoes: [e([1, 1]), e([3, null]), e([2, 5])] }, 'x'), [2, null]);
});
test('spiral: now on top outside, older dots further in, whole weeks per turn', () => {
  assert.deepStrictEqual(P.skyPoint(0, 700, 182), [300, 32]);
  const old = P.skyPoint(700, 700, 182);
  assert.ok(Math.hypot(old[0] - 300, old[1] - 300) <= 74.01);
  [10, 100, 400, 800, 1095].forEach((span) => assert.strictEqual(P.period(span) % 7, 0));
  assert.strictEqual(P.period(1095), 364); assert.strictEqual(P.period(800), 182);
  assert.strictEqual(P.closeness(0.5), 1); assert.strictEqual(P.closeness(9), 0);
});
test('chart: every value inside the plot, gaps stay gaps', () => {
  const d = demo.w7, L = P.chartLayout(d, 'resting_hr', 600, 300, { l: 60, r: 10, t: 20, b: 30 });
  d.echoes.forEach((e) => e.past.resting_hr.concat(e.next.resting_hr).forEach((v) => { if (v !== null) { assert.ok(L.Y(v) >= 20 && L.Y(v) <= 270, String(v)); } }));
  assert.strictEqual(L.X(-6), 60); assert.strictEqual(L.X(10), 590);
  assert.strictEqual((P.path(L, [1, null, 2, 3], 0).match(/M/g) || []).length, 2);
  assert.ok(L.ticks.length >= 2 && L.ticks.some((k) => k.v === 0));
});
test('noted tags: presets translated, own labels as written', () => {
  assert.strictEqual(P.tagText(null, 0), 'nothing noted');
  assert.strictEqual(P.tagText({ 'c:<b>x': 2 }, 1), '<b>x ×2 · workouts: 1');
});
console.log((failed ? 'FAILED' : 'OK') + ': ' + n + ' tests, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
