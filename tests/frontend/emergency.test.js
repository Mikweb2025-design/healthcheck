/* Node tests for the Emergency pass (js/hc-emergency.js, js/hc-i18n-emergency.js, css/hc-emergency.css): node tests/frontend/emergency.test.js */
'use strict';
const fs = require('fs'), path = require('path'), assert = require('assert');
global.self = global;
const i18n = require('../../js/hc-i18n.js'); require('../../js/hc-core.js');
const add = require('../../js/hc-i18n-emergency.js');
const E = require('../../js/hc-emergency.js');
const P = E._pure;
const JS = path.join(__dirname, '../../js'), CSS = path.join(__dirname, '../../css');
let n = 0, failed = 0;
function test(name, fn) { n++; try { fn(); } catch (e) { failed++; console.log('FAIL ' + name + '\n  ' + (e && e.stack)); } }
const LANGS = ['en', 'de', 'it', 'es'];
const demo = JSON.parse(fs.readFileSync(path.join(__dirname, 'emergency-demo.json'), 'utf8'));
const src = fs.readFileSync(path.join(JS, 'hc-emergency.js'), 'utf8');
const css = fs.readFileSync(path.join(CSS, 'hc-emergency.css'), 'utf8');

test('i18n: en/de/it/es have the same keys and placeholders, no empty text', () => {
  const ph = (s) => (s.match(/\{\w+\}/g) || []).sort().join();
  const keys = Object.keys(add.en).sort();
  assert.ok(keys.length >= 150);
  LANGS.forEach((l) => {
    assert.deepStrictEqual(Object.keys(add[l]).sort(), keys, l + ' keys');
    keys.forEach((k) => { assert.ok(add[l][k] && add[l][k].trim(), l + ':' + k); assert.strictEqual(ph(add[l][k]), ph(add.en[k]), l + ' placeholders ' + k); assert.strictEqual(i18n.dict[l][k], add[l][k]); });
  });
});
test('i18n: real translations, not English copies', () => {
  const same = new Set(['em.log.note', 'em.card.label', 'em.pv.allergies', 'em.ed.c_name', 'em.log.tablet', 'em.card.age', 'em.ed.no']);
  ['de', 'it', 'es'].forEach((l) => Object.keys(add.en).forEach((k) => { if (!same.has(k) && add.en[k].length > 14) { assert.notStrictEqual(add[l][k], add.en[k], l + ' ' + k); } }));
});
test('i18n: every key used by hc-emergency.js exists (literal and built from lists)', () => {
  const used = new Set(); const re = /\bt\('(em\.[a-z0-9_.]+)'(?!\s*\+)/g; let m;
  while ((m = re.exec(src))) { used.add(m[1]); }
  ['age', 'blood', 'allergies', 'conditions', 'implants', 'donor', 'meds', 'contacts', 'doctor', 'note'].forEach((k) => used.add('em.pv.' + k));
  ['contacts', 'contact2', 'blood', 'allergies', 'conditions', 'meds', 'name', 'age', 'implants', 'doctor'].forEach((k) => used.add('em.hint.' + k));
  ['allergies', 'conditions', 'meds'].forEach((k) => used.add('em.ed.none_' + k));
  ['allergies', 'conditions', 'implants'].forEach((k) => used.add('em.ed.' + k));
  P.LOCK_FIELDS.forEach((k) => used.add('em.lock.f_' + k));
  ['phone', 'tablet', 'desktop', 'bot', 'unknown'].forEach((k) => used.add('em.log.' + k));
  [1, 2, 3, 4, 5, 6].forEach((k) => used.add('em.priv.p' + k));
  ['birthYear', 'blood', 'donor', 'phone', 'contacts', 'lang', 'expiry', 'until', 'not_found'].forEach((k) => used.add('em.err.' + k));
  assert.ok(used.size > 100);
  LANGS.forEach((l) => [...used].forEach((k) => assert.ok(i18n.dict[l][k], l + ' missing ' + k)));
});
test('safety: no innerHTML / outerHTML / insertAdjacentHTML / document.write / eval in the view code', () => {
  assert.ok(!/innerHTML|outerHTML|insertAdjacentHTML|document\.write|\beval\(|new Function/.test(src));
});
test('css: nothing in the card tree can break Firefox (no filter, backdrop-filter, mix-blend-mode, clip-path anywhere in the file)', () => {
  const stripped = css.replace(/\/\*[\s\S]*?\*\//g, '');
  assert.ok(!/(^|[\s;{])(-webkit-)?(filter|backdrop-filter|mix-blend-mode|clip-path)\s*:/.test(stripped), 'forbidden property');
  assert.ok(/backface-visibility/.test(css) && /@supports not \(transform-style: preserve-3d\)/.test(css) && /prefers-reduced-motion: reduce/.test(css), 'fallbacks present');
  assert.ok(/\.hc-em-flip\.is-flipped \.hc-em-front \{ opacity: 0; \}/.test(css), 'explicit opacity fallback');
  assert.ok(!/preserve-3d[^;]*;[^}]*(filter|backdrop|blend|clip-path)/.test(stripped));
});
test('css: no external requests (no url(), @import, fonts from outside)', () => {
  assert.ok(!/@import|url\(\s*['"]?https?:|\/\//.test(css.replace(/\/\*[\s\S]*?\*\//g, '')));
});
test('tel: same normalisation as the server', () => {
  assert.strictEqual(P.tel('+39 333 123 4567'), '+393331234567');
  assert.strictEqual(P.tel('0049 30 123456'), '+4930123456');
  assert.strictEqual(P.tel('(030) 123-456'), '030123456');
  ['javascript:alert(1)', '12', 'abc', '', '+49;ext=5', '+' + '1'.repeat(16), '112,1'].forEach((x) => assert.strictEqual(P.tel(x), '', x));
});
test('buildView: only switched on fields with content, same shape as the server view', () => {
  const d = JSON.parse(JSON.stringify(demo.data));
  const v = P.buildView(d, demo.activeMeds, 2026);
  assert.strictEqual(v.name, 'Anna'); assert.strictEqual(v.age, 46); assert.strictEqual(v.blood, 'A+');
  assert.deepStrictEqual(v.allergies, demo.view.allergies); assert.deepStrictEqual(v.conditions, demo.view.conditions); assert.deepStrictEqual(v.implants, demo.view.implants);
  assert.strictEqual(v.donor, demo.view.donor);
  assert.deepStrictEqual(v.meds.map((m) => m.name), demo.view.meds.map((m) => m.name));
  assert.deepStrictEqual(v.contacts.map((c) => c.tel), demo.view.contacts.map((c) => c.tel));
  assert.strictEqual(v.doctor.tel, demo.view.doctor.tel); assert.strictEqual(v.note, demo.view.note);
  d.show.allergies = false; d.show.contacts = false; d.show.meds = false; d.show.age = false;
  const w = P.buildView(d, demo.activeMeds, 2026);
  ['allergies', 'contacts', 'meds', 'age'].forEach((k) => assert.ok(!(k in w), k));
  assert.ok(!JSON.stringify(w).includes('Penicillin') && !JSON.stringify(w).includes('+393331234567'));
  d.show.meds = true; d.medsLive = false;
  assert.deepStrictEqual(P.buildView(d, demo.activeMeds, 2026).meds.map((m) => m.name), ['Glucagon emergency kit'], 'live view off: extra lines only');
});
test('completeness: same weights and numbers as Domain/Emergency (PHP tests: 100, 95, 75, 35, 10)', () => {
  assert.strictEqual(Object.values(P.WEIGHTS).reduce((a, b) => a + b, 0), 100);
  assert.strictEqual(P.completeness(P.blank(), 0).score, 0);
  assert.strictEqual(P.completeness(P.blank(), 0).hints[0], 'contacts');
  assert.strictEqual(P.completeness(demo.data, 1).score, demo.completeness.score, 'same as the server for the demo person');
  assert.deepStrictEqual(P.completeness(demo.data, 1).hints, demo.completeness.hints);
  const full = { name: 'A', birthYear: 1980, blood: 'A+', allergies: ['x'], conditions: ['y'], implants: [], donor: 'no', medsLive: false, medsExtra: ['z'], none: {}, doctor: { name: 'Dr', phone: '' },
    contacts: [{ name: 'M', phone: '112', relation: '' }, { name: 'N', phone: '110', relation: '' }], show: { name: true, age: true, blood: true, allergies: true, conditions: true, implants: true, donor: true, meds: true, contacts: true, doctor: true, note: true } };
  full.none = { allergies: false, conditions: false, meds: false };
  assert.strictEqual(P.completeness(full, 0).score, 100);
  full.contacts = [full.contacts[0], { name: '', phone: '', relation: '' }];
  assert.strictEqual(P.completeness(full, 0).score, 95); assert.deepStrictEqual(P.completeness(full, 0).hints, ['contact2']);
  full.show.blood = false; assert.strictEqual(P.completeness(full, 0).score, 75);
  const none = P.blank(); none.none = { allergies: true, conditions: true, meds: true }; none.show.meds = true;
  assert.strictEqual(P.completeness(none, 0).score, 35);
  const live = P.blank(); live.medsLive = true; live.show.meds = true;
  assert.strictEqual(P.completeness(live, 0).score, 0); assert.strictEqual(P.completeness(live, 2).score, 10);
});
test('textLines: lock screen image and card carry only the ticked fields, as plain text', () => {
  const lbl = { age: 'Age', ageText: '{n} years', blood: 'Blood group', allergies: 'ALLERGIES', allergiesNone: 'None', conditions: 'Conditions', implants: 'Implants', meds: 'Meds', contact: 'Contact', donor: 'Donor', yes: 'Yes', no: 'No', note: 'Note' };
  const L = P.textLines(demo.data, demo.activeMeds, 2026, P.LOCK_DEFAULT, lbl);
  assert.deepStrictEqual(L.map((x) => x.k), ['blood', 'allergies']);
  assert.strictEqual(L[0].text, 'A+'); assert.strictEqual(L[1].text, 'Penicillin · Peanuts');
  const all = P.textLines(demo.data, demo.activeMeds, 2026, P.LOCK_FIELDS, lbl);
  assert.deepStrictEqual(all.map((x) => x.k), ['name', 'age', 'blood', 'allergies', 'conditions', 'implants', 'meds', 'contact', 'donor', 'note']);
  assert.ok(all.find((x) => x.k === 'meds').text.includes('Ramipril 5 mg'));
  assert.ok(all.find((x) => x.k === 'contact').text.includes('+39 333 123 4567'));
  assert.deepStrictEqual(P.textLines(demo.data, [], 2026, [], lbl), []);
  assert.deepStrictEqual(P.LOCK_DEFAULT, ['blood', 'allergies'], 'default: blood group and allergies only');
});
test('wrap: breaks at the width, cuts with an ellipsis at the line limit', () => {
  const m = (s) => s.length * 10;
  assert.deepStrictEqual(P.wrap('aaa bbb ccc', 70, m, 5), ['aaa bbb', 'ccc']);
  assert.deepStrictEqual(P.wrap('a b c d e f g h', 30, m, 2).length, 2);
  assert.ok(P.wrap('aaaa bbbb cccc dddd', 50, m, 2)[1].endsWith('…'));
  assert.deepStrictEqual(P.wrap('x'.repeat(40), 50, m, 3).length, 1, 'a single long word stays on its line');
  assert.deepStrictEqual(P.wrap('', 50, m, 3), []);
});
test('stored link: only while it is the current link, shape checked (no javascript: or foreign shapes)', () => {
  const tok = 'aB3'.repeat(10) + 'xy', url = 'https://nc.example/apps/healthcheck/e/' + tok;
  assert.ok(P.linkOk(url));
  ['javascript:alert(1)//e/' + tok, 'https://x/e/short', url + 'z', 'https://x/y/' + tok, url + '"><script>', 'data:text/html,<b>', ''].forEach((u) => assert.ok(!P.linkOk(u), u));
  const raw = JSON.stringify({ url: url, at: 100 });
  assert.strictEqual(P.storedLink(raw, 100, 'active'), url);
  assert.strictEqual(P.storedLink(raw, 101, 'active'), null, 'a newer link exists');
  assert.strictEqual(P.storedLink(raw, 100, 'revoked'), null);
  assert.strictEqual(P.storedLink(raw, 100, 'expired'), null);
  assert.strictEqual(P.storedLink('{broken', 100, 'active'), null);
  assert.strictEqual(P.storedLink(JSON.stringify({ url: 'javascript:alert(1)', at: 100 }), 100, 'active'), null);
});
test('limits match the server', () => {
  assert.deepStrictEqual([P.LIMITS.list, P.LIMITS.item, P.LIMITS.contacts, P.LIMITS.name, P.LIMITS.note], [20, 60, 3, 40, 300]);
  assert.deepStrictEqual(P.LOCK, { w: 1170, h: 2532 });
  assert.deepStrictEqual(P.CARD_MM, { w: 85.6, h: 54 });
  assert.deepStrictEqual(P.BLOOD, ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', '0+', '0-']);
});
test('registered: scripts and styles are loaded by the standalone page and the pack gate', () => {
  const php = fs.readFileSync(path.join(__dirname, '../../lib/Domain/StandalonePage.php'), 'utf8');
  assert.ok(/'hc-i18n-emergency'/.test(php) && /'hc-emergency'/.test(php));
  const pack = fs.readFileSync(path.join(__dirname, '../../bin/pack.sh'), 'utf8');
  assert.ok(pack.includes('tests/frontend/emergency.test.js'));
  const app = fs.readFileSync(path.join(JS, 'hc-app.js'), 'utf8');
  assert.ok(/HC\.emergency\.view/.test(app) && /HC\.emergency\.todayCard/.test(app));
});
console.log((failed === 0 ? 'OK' : 'FAILED') + ': ' + n + ' tests, ' + failed + ' failed');
process.exit(failed === 0 ? 0 : 1);
