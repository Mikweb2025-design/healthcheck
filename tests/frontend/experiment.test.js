/* Node tests for the coin trial (js/hc-experiment.js, js/hc-i18n-experiment.js): node tests/frontend/experiment.test.js */
'use strict';
const assert = require('assert'), fs = require('fs'), path = require('path');
global.self = global;
const i18n = require('../../js/hc-i18n.js'); require('../../js/hc-core.js');
const add = require('../../js/hc-i18n-experiment.js');
const P = require('../../js/hc-experiment.js')._pure;
let n = 0, failed = 0;
function test(name, fn) { n++; try { fn(); } catch (e) { failed++; console.log('FAIL ' + name + '\n  ' + (e && e.message)); } }
const LANGS = ['en', 'de', 'it', 'es'];
const res = (over) => Object.assign({ lever: 'alcohol', label: '', outcome: 'sleep_total', days: 14, better: 1, k: 7, effect: 28.4, p: 0.0156, ways: 128, extreme: 2, verdict: 'clear', max: 40,
  hist: [1, 0, 3, 0, 1], far: [1, 0, 0, 0, 1], list: [{ a: '2026-01-01', b: '2026-01-02', diff: 40 }, { a: '2026-01-04', b: '2026-01-03', diff: -10 }] }, over);

test('i18n: same keys and placeholders in four languages, every used key exists', () => {
  const keys = Object.keys(add.en).sort(), ph = (s) => (s.match(/\{\w+\}/g) || []).sort().join();
  LANGS.forEach((l) => {
    assert.deepStrictEqual(Object.keys(add[l]).sort(), keys, l);
    keys.forEach((k) => { assert.ok(add[l][k].trim(), l + ':' + k); assert.strictEqual(ph(add[l][k]), ph(add.en[k]), l + ' ' + k); });
  });
  const src = fs.readFileSync(path.join(__dirname, '../../js/hc-experiment.js'), 'utf8');
  (src.match(/'ex\.[\w.]*\w'/g) || []).forEach((k) => assert.ok(add.en[k.slice(1, -1)], k));
  ['alcohol', 'caffeine', 'screen', 'earlier', 'walk', 'custom'].forEach((x) => assert.ok(add.en['ex.l.' + x], x));
  ['sleep_total', 'sleep_deep', 'hrv', 'resting_hr', 'steps'].forEach((x) => assert.ok(add.en['ex.o.' + x], x));
  ['waiting', 'running', 'sealing', 'ready'].forEach((x) => assert.ok(add.en['ex.phase.' + x], x));
});
test('verdicts and sentences are complete in all languages', () => {
  LANGS.forEach((l) => {
    i18n.setLang(l);
    [res(), res({ effect: -5 }), res({ verdict: 'hint' }), res({ verdict: 'hint', better: -1 }), res({ verdict: 'open' }), res({ verdict: 'short', k: 2 }), res({ lever: 'custom', label: '<b>x' })].forEach((r) => {
      [P.verdict(r)].concat(P.sentences(r)).forEach((s) => assert.ok(s && !/[{}]|undefined|NaN|ex\./.test(s), l + ': ' + s));
    });
  });
  i18n.setLang('en');
});
test('a lower resting heart rate counts as good', () => {
  assert.strictEqual(P.verdict(res({ outcome: 'resting_hr', better: -1, effect: -3 })), add.en['ex.v.clear.better']);
  assert.strictEqual(P.verdict(res({ outcome: 'resting_hr', better: -1, effect: 3 })), add.en['ex.v.clear.worse']);
});
test('values and chances', () => {
  assert.strictEqual(P.fmt('sleep_total', 431, false), '7 h 11');
  assert.strictEqual(P.fmt('sleep_total', 28.4, true), '+28 min');
  assert.strictEqual(P.fmt('resting_hr', -1.25, true), '−1.3 bpm');
  assert.strictEqual(P.fmt('steps', 3000, true), '+3,000');
  assert.strictEqual(P.fmt('hrv', 0.01, true), '±0.0 ms');
  assert.strictEqual(P.fmt('hrv', null, true), '–');
  assert.strictEqual(P.percent(2 / 16384), '< 0.1 %');
  assert.strictEqual(P.percent(0.0156), '1.6 %');
  assert.strictEqual(P.percent(0.32), '32 %');
});
test('histogram and pair bars stay inside the plot', () => {
  const pad = { l: 8, r: 8, t: 30, b: 30 }, L = P.coinLayout(res(), 400, 250, pad);
  L.bars.forEach((b) => { assert.ok(b.x >= 8 && b.x + b.w <= 392 && b.y >= 30 - 0.01 && b.y + b.h <= 220.01); });
  assert.strictEqual(L.bars[1].h, 0);
  assert.ok(L.X(-40) >= 8 && L.X(40) <= 392 && L.X(0) === 200);
  assert.strictEqual(P.coinLayout(res({ max: 0 }), 400, 250, pad).X(0), 200);
  const Q = P.pairLayout(res(), 400, 220, pad);
  Q.bars.forEach((b) => assert.ok(b.y >= 30 && b.y + b.h <= 190.01));
  assert.strictEqual(Q.bars[0].up, true); assert.strictEqual(Q.bars[1].up, false);
});
test('the card on Today never says more than today', () => {
  const c = { lever: 'walk', label: '', phase: 'running', unseals: '2026-01-20', envelopes: [{ today: true, side: 'A' }] };
  assert.ok(P.entryLine(c).includes(add.en['ex.l.walk']));
  c.envelopes[0].side = 'B'; assert.strictEqual(P.entryLine(c), add.en['ex.entry.usual']);
  assert.strictEqual(P.entryLine(null), add.en['ex.entry']);
  c.envelopes = []; c.phase = 'sealing'; assert.ok(P.entryLine(c).includes('2026-01-20'));
});
console.log((failed ? 'FAILED' : 'OK') + ': ' + n + ' tests, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
