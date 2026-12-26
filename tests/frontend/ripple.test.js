/* Node tests for Ripples (js/hc-ripple.js, js/hc-i18n-ripple.js): node tests/frontend/ripple.test.js */
'use strict';
const assert = require('assert'), fs = require('fs'), path = require('path');
global.self = global;
const i18n = require('../../js/hc-i18n.js'); require('../../js/hc-core.js');
const add = require('../../js/hc-i18n-ripple.js');
const P = require('../../js/hc-ripple.js')._pure;
const demo = require('./ripple-demo.json');
let n = 0, failed = 0;
function test(name, fn) { n++; try { fn(); } catch (e) { failed++; console.log('FAIL ' + name + '\n  ' + (e && e.message)); } }
const LANGS = ['en', 'de', 'it', 'es'];
const METRICS = ['resting_hr', 'hrv', 'sleep_total', 'steps', 'spo2_avg'];

test('i18n: same keys and placeholders in four languages, every used key exists', () => {
  const keys = Object.keys(add.en).sort(), ph = (s) => (s.match(/\{\w+\}/g) || []).sort().join();
  LANGS.forEach((l) => {
    assert.deepStrictEqual(Object.keys(add[l]).sort(), keys, l);
    keys.forEach((k) => { assert.ok(add[l][k].trim(), l + ':' + k); assert.strictEqual(ph(add[l][k]), ph(add.en[k]), l + ' ' + k); });
  });
  const src = fs.readFileSync(path.join(__dirname, '../../js/hc-ripple.js'), 'utf8');
  (src.match(/'rp\.[\w.]*\w'/g) || []).forEach((k) => assert.ok(add.en[k.slice(1, -1)], k));
  METRICS.forEach((m) => assert.ok(add.en['rp.m.' + m] && add.en['rp.short.' + m], m));
  ['until', 'day0', 'long'].forEach((a) => ['up', 'down'].forEach((b) => assert.ok(add.en['rp.f.' + a + '.' + b] && add.en['rp.v.' + a + '.' + b], a + b)));
});
test('every state is worded without leftovers in all languages', () => {
  LANGS.forEach((l) => {
    i18n.setLang(l);
    Object.keys(demo).forEach((k) => {
      const d = demo[k], f = P.finding(d);
      [f.line, f.proof, P.ruleText(d) || 'x'].concat(d.metrics.map((x) => P.verdict(d, x))).forEach((s) => assert.ok(s && !/[{}]|undefined|NaN|rp\./.test(s), l + ' ' + k + ': ' + s));
    });
  });
  i18n.setLang('en');
});
test('one sentence per kind of ripple', () => {
  const x = { id: 'hrv', peak: -5, dir: -1, peakDay: 1, last: 2, back: 3, n: 8, already: false };
  const d = { status: 'ok', trigger: 't:alcohol', lead: 'hrv', after: 7, count: 8, metrics: [x] };
  assert.strictEqual(P.finding(d).line, 'Alcohol: HRV stays below your usual up to day 2.');
  x.last = 0; assert.ok(/on the day itself/.test(P.finding(d).line));
  x.last = 7; x.back = null; x.already = true;
  assert.ok(/7 days later/.test(P.finding(d).line) && /already like this/.test(P.finding(d).proof));
});
test('own labels are shown as written', () => {
  assert.strictEqual(P.stoneName('t:c:<b>x'), '<b>x');
});
test('values with sign and unit', () => {
  assert.strictEqual(P.fmt('resting_hr', 4.4, true), '+4 bpm');
  assert.strictEqual(P.fmt('sleep_total', -35, true), '−35 min');
  assert.strictEqual(P.fmt('spo2_avg', -0.75, true), '−0.8 %');
  assert.strictEqual(P.fmt('hrv', null, true), '–');
  assert.strictEqual(P.fmt('resting_hr', -0.6, true, true), '−0.6 bpm');
});
test('pond: slices do not overlap and leave the top free, paint is bounded', () => {
  [1, 3, 5].forEach((c) => {
    const s = P.sectors(c);
    assert.ok(s[0][0] > 15 && s[c - 1][1] < 345);
    s.forEach((a, i) => { assert.ok(a[1] > a[0]); if (i) { assert.ok(a[0] > s[i - 1][1]); } });
  });
  assert.strictEqual(P.strength('hrv', null, 0), 0);
  assert.ok(P.strength('hrv', 0.2, 0) <= 0.22 && P.strength('hrv', -90, -1) === 1 && P.strength('hrv', 4, 1) > 0.5);
  assert.ok(!/NaN/.test(P.arcPath(66, 90, 17, 85)));
});
test('chart: the middle and the band stay inside the plot, gaps stay gaps', () => {
  const d = demo.default;
  d.metrics.forEach((x) => {
    const L = P.chartLayout(d, x, 600, 300, { l: 60, r: 10, t: 20, b: 30 });
    x.mid.concat(x.lo, x.hi).forEach((v) => { if (v !== null) { assert.ok(L.Y(v) >= 20 && L.Y(v) <= 270, x.id + ' ' + v); } });
    assert.strictEqual(L.X(-3), 60); assert.strictEqual(L.X(7), 590);
    assert.ok(L.ticks.length >= 2 && L.ticks.some((k) => k.v === 0));
    assert.ok(!/NaN/.test(P.path(L, x.mid, -3) + P.band(L, x.lo, x.hi, -3)));
  });
  const L = P.chartLayout(d, d.metrics[0], 600, 300, { l: 60, r: 10, t: 20, b: 30 });
  assert.strictEqual((P.path(L, [1, null, 2, 3], 0).match(/M/g) || []).length, 2);
  assert.strictEqual((P.band(L, [-1, -1, null, -1, -1], [1, 1, null, 1, 1], 0).match(/Z/g) || []).length, 2);
});
console.log((failed ? 'FAILED' : 'OK') + ': ' + n + ' tests, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
