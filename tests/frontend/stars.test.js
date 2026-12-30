/* Node tests for Constellations (js/hc-stars.js, js/hc-i18n-stars.js): node tests/frontend/stars.test.js */
'use strict';
const assert = require('assert'), fs = require('fs'), path = require('path');
global.self = global;
const i18n = require('../../js/hc-i18n.js'); require('../../js/hc-core.js');
const add = require('../../js/hc-i18n-stars.js');
const P = require('../../js/hc-stars.js')._pure;
const demo = require('./stars-demo.json');
let n = 0, failed = 0;
function test(name, fn) { n++; try { fn(); } catch (e) { failed++; console.log('FAIL ' + name + '\n  ' + (e && e.message)); } }
const LANGS = ['en', 'de', 'it', 'es'];

test('i18n: same keys and placeholders in four languages, every used key exists', () => {
  const keys = Object.keys(add.en).sort(), ph = (s) => (s.match(/\{\w+\}/g) || []).sort().join();
  LANGS.forEach((l) => {
    assert.deepStrictEqual(Object.keys(add[l]).sort(), keys, l);
    keys.forEach((k) => { assert.ok(add[l][k].trim(), l + ':' + k); assert.strictEqual(ph(add[l][k]), ph(add.en[k]), l + ' ' + k); });
  });
  const src = fs.readFileSync(path.join(__dirname, '../../js/hc-stars.js'), 'utf8');
  (src.match(/'sk\.[\w.]*\w'/g) || []).forEach((k) => assert.ok(add.en[k.slice(1, -1)], k));
  ['sleep_total', 'resting_hr', 'hrv', 'steps'].forEach((m) => ['sk.m.', 'sk.more.', 'sk.tr.'].forEach((p) => assert.ok(add.en[p + m] || (add.en[p + m + '.up'] && add.en[p + m + '.down']), p + m)));
});
test('every state is worded without leftovers in all languages', () => {
  LANGS.forEach((l) => {
    i18n.setLang(l);
    Object.keys(demo).forEach((k) => {
      const d = demo[k], f = P.finding(d);
      [f.line, f.proof, P.shiftText(d) || 'x'].concat(P.names(d.groups)).forEach((s) => assert.ok(s && !/[{}]|undefined|NaN|sk\./.test(s), l + ' ' + k + ': ' + s));
    });
    assert.ok(P.weekdayName(1).length > 3);
  });
  i18n.setLang('en');
  assert.strictEqual(P.weekdayName(1), 'Monday');
});
test('names: traits joined, none is ordinary, twins are numbered', () => {
  const g = (traits) => ({ traits });
  assert.deepStrictEqual(P.names([g([['sleep_total', -1], ['resting_hr', 1]]), g([]), g([])]), ['Short nights · raised pulse', 'Ordinary days I', 'Ordinary days II']);
});
test('values with unit', () => {
  assert.strictEqual(P.value('sleep_total', 425), '7 h 05');
  assert.strictEqual(P.value('resting_hr', 54.6), '55 bpm');
  assert.strictEqual(P.value('hrv', null), '–');
});
test('what follows needs five pairs', () => {
  const d = { groups: [{ share: 0.6, next: { n: 4, to: [4, 0] } }, { share: 0.4, next: { n: 9, to: [3, 6] } }] };
  assert.strictEqual(P.after(d, 0), null);
  assert.deepStrictEqual(P.after(d, 1), { group: 1, c: 6, n: 9, usual: 0.4 });
});
test('figure is a tree without loops, also with one or equal points', () => {
  assert.deepStrictEqual(P.figure([], 9), []);
  assert.deepStrictEqual(P.figure([[1, 1]], 9), []);
  assert.strictEqual(P.figure([[1, 1], [1, 1], [1, 1]], 9).length <= 2, true);
  const pts = Array.from({ length: 80 }, (_, i) => [Math.cos(i) * i, Math.sin(i * 3) * 40]);
  assert.strictEqual(P.figure(pts, 9).length, 8);
});
test('stars stay inside the sky, the nearest one is picked, labels do not overlap', () => {
  [[320, 430], [700, 560]].forEach(([W, H]) => {
    demo.default.stars.forEach((s) => { const p = P.place(s[2], s[3], W, H, 28, P.extent(demo.default.stars)); assert.ok(p[0] >= 0 && p[0] <= W && p[1] >= 0 && p[1] <= H); });
  });
  assert.strictEqual(P.nearest([[0, 0], [10, 0]], 8, 0, 18), 1);
  assert.strictEqual(P.nearest([[0, 0]], 100, 100, 18), -1);
  const out = P.unstack([{ x: 100, y: 50, w: 120, h: 30 }, { x: 110, y: 52, w: 120, h: 30 }, { x: 105, y: 60, w: 120, h: 30 }], 400);
  for (let i = 0; i < 3; i++) { for (let j = i + 1; j < 3; j++) { assert.ok(Math.abs(out[i].y - out[j].y) >= 30, i + ' ' + j); } }
});
console.log((failed ? 'FAILED' : 'OK') + ': ' + n + ' tests, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
