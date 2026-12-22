/* Node tests for the body clock (js/hc-clock.js, js/hc-i18n-clock.js): node tests/frontend/clock.test.js */
'use strict';
const assert = require('assert'), fs = require('fs'), path = require('path');
global.self = global;
const i18n = require('../../js/hc-i18n.js'); require('../../js/hc-core.js');
const add = require('../../js/hc-i18n-clock.js');
const P = require('../../js/hc-clock.js')._pure;
let n = 0, failed = 0;
function test(name, fn) { n++; try { fn(); } catch (e) { failed++; console.log('FAIL ' + name + '\n  ' + (e && e.message)); } }
const LANGS = ['en', 'de', 'it', 'es'];
const frame = (o) => Object.assign({ from: '2026-11-25', to: '2026-12-22', n: 28, used: 28, status: 'ok', start: 1410, end: 420, mid: 195, sd: 30, work: { n: 20, mid: 180 }, free: { n: 8, mid: 260 }, jetlag: 80, aside: [] }, o);
const data = (o) => Object.assign({ tz: 'Europe/Berlin', minNights: 14, minWork: 5, minFree: 3, window: 28, nights: [], runs: [], dst: [], finding: { key: 'later', min: 44 },
  frames: [frame({ mid: 150, jetlag: 60 }), frame(), frame(), frame(), frame()], activity: { kind: 'steps', n: 27, hours: Array(24).fill(1), peakFrom: 1320, peakTo: 60 } }, o);

test('i18n: same keys and placeholders in four languages, every used key exists', () => {
  const keys = Object.keys(add.en).sort(), ph = (s) => (s.match(/\{\w+\}/g) || []).sort().join();
  LANGS.forEach((l) => {
    assert.deepStrictEqual(Object.keys(add[l]).sort(), keys, l);
    keys.forEach((k) => { assert.ok(add[l][k].trim(), l + ':' + k); assert.strictEqual(ph(add[l][k]), ph(add.en[k]), l + ' ' + k); });
  });
  const src = fs.readFileSync(path.join(__dirname, '../../js/hc-clock.js'), 'utf8');
  (src.match(/'clk\.[\w.]*\w'/g) || []).forEach((k) => assert.ok(add.en[k.slice(1, -1)], k));
});
test('clock arithmetic across midnight', () => {
  assert.strictEqual(P.hhmm(1439.6), '00:00'); assert.strictEqual(P.hhmm(-10), '23:50'); assert.strictEqual(P.hhmm(null), '–');
  assert.strictEqual(P.diff(1430, 10), 20); assert.strictEqual(P.diff(10, 1430), -20); assert.strictEqual(P.diff(0, 720), -720);
});
test('dial geometry: midnight on top, clockwise, large arc flag', () => {
  assert.deepStrictEqual(P.pt(0, 100), [300, 200]); assert.deepStrictEqual(P.pt(360, 100), [400, 300]);
  assert.strictEqual(P.arc(1080, 360, 100), 'M200 300A100 100 0 0 1 400 300');
  assert.ok(P.arc(0, 800, 100).includes(' 0 1 1 ')); assert.ok(P.wedge(1410, 420, 50, 100).endsWith('Z'));
});
test('radius follows the date, a missing night leaves a gap', () => {
  const f = frame(), a = P.radiusOf(f, '2026-11-25', 28), b = P.radiusOf(f, '2026-11-26', 28), c = P.radiusOf(f, '2026-11-28', 28);
  assert.ok(a < b && Math.abs((c - b) - 2 * (b - a)) < 0.05);
  assert.strictEqual(P.radiusOf(f, '2026-12-22', 28), 205);
});
test('every finding is worded without leftovers in all languages', () => {
  LANGS.forEach((l) => {
    i18n.setLang(l);
    ['empty', 'few', 'scattered', 'later', 'earlier', 'jetlag', 'jetlag_rev', 'steadier', 'looser', 'steady', 'alone'].forEach((key) => {
      const x = P.finding(data(Object.assign({ finding: { key, min: 44, n: 3, sd: 20, before: 40 } }, key === 'empty' ? { frames: [] } : {})));
      [x.line, x.proof].forEach((s) => assert.ok(s && !/[{}]|undefined|NaN|clk\./.test(s), l + ' ' + key + ': ' + s));
    });
  });
  i18n.setLang('en');
  assert.strictEqual(P.finding(data()).proof, 'Middle of sleep: 02:30 in the 4 weeks before (28 nights), 03:15 in the last 4 weeks (28 nights).');
});
test('facts: comparison, too few nights, missing free nights, no activity', () => {
  let f = P.facts(data(), 4);
  assert.deepStrictEqual(f.map((x) => x.key), ['work', 'free', 'jetlag', 'spread', 'active']);
  assert.strictEqual(f[2].v, '1 h 20'); assert.strictEqual(f[2].was, '4 weeks before: 1 h 00'); assert.strictEqual(f[4].v, '22:00–01:00');
  assert.strictEqual(P.facts(data(), 2)[0].was, '');
  f = P.facts(data({ frames: [frame({ jetlag: null, free: { n: 1, mid: null }, work: { n: 20, mid: null } })] }), 0);
  assert.strictEqual(f[0].key, 'mid');
  f = P.facts(data({ frames: [frame({ status: 'few', used: 9, mid: null, sd: null, jetlag: null })], activity: { kind: 'none', hours: [], n: 0 } }), 0);
  assert.strictEqual(f[0].v, '9 / 14'); assert.strictEqual(f[1].v, '–');
});
test('notes: trip and clock changes', () => {
  const x = P.notes(data({ runs: [{ from: '2026-12-10', to: '2026-12-16', n: 7, off: -355, setAside: false }], dst: [{ d: '2026-10-25', min: -60 }, { d: '2027-03-28', min: 60 }] }));
  assert.strictEqual(x.length, 3); assert.ok(/5 h 55 earlier/.test(x[0]) && /so they count/.test(x[0]));
  assert.ok(/went back on 2026-10-25/.test(x[1])); assert.ok(/went forward/.test(x[2]));
});
test('now in the time zone of the account', () => {
  assert.strictEqual(P.nowMinute(new Date('2026-12-22T23:30:00Z'), 'Europe/Berlin'), 30);
  assert.strictEqual(P.nowMinute(new Date('2026-07-01T10:00:00Z'), 'America/New_York'), 360);
});
test('course: gap where a window has no numbers, middles around midnight stay together', () => {
  const none = { status: 'few', mid: null, jetlag: null, work: { mid: null }, free: { mid: null } };
  const L = P.traceLayout(data({ frames: [frame(), frame(none), frame({ work: { n: 20, mid: 1430 }, free: { n: 8, mid: 15 }, mid: 1435 })] }), 600, 130, { l: 40, r: 10, t: 10, b: 10 });
  assert.strictEqual((L.lines.work.match(/M/g) || []).length, 2); assert.strictEqual(L.pts.length, 4);
  L.pts.forEach((p) => assert.ok(p.y >= 10 && p.y <= 120, JSON.stringify(p)));
  assert.deepStrictEqual(P.traceLayout(data({ frames: [frame(none)] }), 600, 130, { l: 40, r: 10, t: 10, b: 10 }).pts, []);
});
console.log((failed ? 'FAILED' : 'OK') + ': ' + n + ' tests, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
