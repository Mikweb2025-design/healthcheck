/* Node tests for the Visit brief (js/hc-brief.js, js/hc-i18n-brief.js, css/hc-brief.css): node tests/frontend/brief.test.js */
'use strict';
const fs = require('fs'), path = require('path'), assert = require('assert');
global.self = global;
const i18n = require('../../js/hc-i18n.js'); require('../../js/hc-core.js');
['hc-i18n-090.js', 'hc-i18n-091.js', 'hc-i18n-body.js'].forEach((f) => { if (fs.existsSync(path.join(__dirname, '../../js', f))) { require('../../js/' + f); } });
const add = require('../../js/hc-i18n-brief.js');
const B = require('../../js/hc-brief.js');
const P = B._pure;
const ROOT = path.join(__dirname, '../..');
const read = (f) => fs.readFileSync(path.join(ROOT, f), 'utf8');
let n = 0, failed = 0;
function test(name, fn) { n++; try { fn(); } catch (e) { failed++; console.log('FAIL ' + name + '\n  ' + (e && e.stack)); } }
const LANGS = ['en', 'de', 'it', 'es'];
const php = read('lib/Domain/VisitBrief.php');
const kinds = [...php.match(/public const PRIORITY = \[([\s\S]*?)\];/)[1].matchAll(/'(\w+)' =>/g)].map((m) => m[1]);
const phpSources = [...php.match(/public const SOURCES = \[([^\]]*)\]/)[1].matchAll(/'(\w+)'/g)].map((m) => m[1]);
const js = read('js/hc-brief.js'), css = read('css/hc-brief.css');

test('i18n: en/de/it/es have the same keys and placeholders, no empty text, merged into the app dictionary', () => {
  const ph = (s) => (s.match(/\{\w+\}/g) || []).sort().join();
  const keys = Object.keys(add.en).sort();
  assert.ok(keys.length >= 150, 'keys: ' + keys.length);
  LANGS.forEach((l) => {
    assert.deepStrictEqual(Object.keys(add[l]).sort(), keys, l + ' keys');
    keys.forEach((k) => { assert.ok(add[l][k] && add[l][k].trim(), l + ':' + k); assert.strictEqual(ph(add[l][k]), ph(add.en[k]), l + ' placeholders ' + k); });
    assert.strictEqual(i18n.dict[l]['brief.title'], add[l]['brief.title']);
  });
  assert.deepStrictEqual(LANGS.map((l) => add[l]['brief.title']), ['Visit brief', 'Arzttermin-Brief', 'Scheda per la visita', 'Ficha para la consulta']);
});
test('i18n: real translations, not English copies', () => {
  const same = new Set(['brief.range.both', 'brief.src.found']);
  ['de', 'it', 'es'].forEach((l) => Object.keys(add.en).forEach((k) => { if (!same.has(k) && add.en[k].length > 14) { assert.notStrictEqual(add[l][k], add.en[k], l + ' ' + k); } }));
});
test('i18n: every key used by hc-brief.js exists, and every brief key is used', () => {
  const used = new Set(); const re = /\bt\('([a-z0-9_.]+)'(?!\s*\+)/g; let m;
  while ((m = re.exec(js))) { used.add(m[1]); }
  phpSources.forEach((s) => used.add('brief.src.' + s));
  ['high', 'mid', 'low'].forEach((x) => used.add('brief.prio.' + x));
  ['nosources', 'nodata', 'empty', 'empty_default'].forEach((x) => used.add('brief.' + x));
  ['saved', 'default', 'temp', 'clamped'].forEach((x) => used.add('brief.since.hint_' + x));
  ['since', 'lastVisit', 'nextVisit', 'reason', 'sources', 'text', 'notes', 'asked'].forEach((x) => used.add('brief.bad.' + x));
  ['not_found', 'limit', 'generic'].forEach((x) => used.add('brief.err.' + x));
  kinds.forEach((k) => { used.add('brief.f.' + k + '.t'); used.add('brief.f.' + k + '.x'); });
  ['optimal', 'normal', 'high_normal', 'grade1', 'grade2', 'grade3'].forEach((c) => used.add('bpc_' + c));
  ['sleep_short', 'sleep_late', 'rhr_high', 'load_high'].forEach((f) => used.add('body.trig.when.' + f));
  LANGS.forEach((l) => [...used].forEach((k) => assert.ok(i18n.dict[l][k], l + ' missing ' + k)));
  const own = Object.keys(add.en).filter((k) => !used.has(k));
  assert.deepStrictEqual(own, [], 'unused keys');
});
test('sources and kinds: the JS knows the same sources as the PHP domain, every kind has a text per source', () => {
  assert.deepStrictEqual(P.SOURCES, phpSources);
  assert.strictEqual(kinds.length, 36);
  kinds.forEach((k) => assert.ok(add.en['brief.f.' + k + '.t'] && add.en['brief.f.' + k + '.x'], k));
});

test('tier: stripe and word by priority, boundaries', () => {
  assert.strictEqual(P.tier(80), 'high'); assert.strictEqual(P.tier(66), 'high'); assert.strictEqual(P.tier(65), 'mid'); assert.strictEqual(P.tier(50), 'mid'); assert.strictEqual(P.tier(49), 'low'); assert.strictEqual(P.tier(1), 'low');
});
test('nice / rangeText: no needless decimals; the three range shapes', () => {
  i18n.setLang('en');
  assert.strictEqual(P.nice(162), '162'); assert.strictEqual(P.nice(4.3), '4.3'); assert.strictEqual(P.nice(4.25), '4.25'); assert.strictEqual(P.nice(4.256), '4.26'); assert.strictEqual(P.nice(1234.5), '1,234.5'); assert.strictEqual(P.nice(null), '–');
  assert.strictEqual(P.rangeText(15, 150), '15–150'); assert.strictEqual(P.rangeText(null, 130), 'up to 130'); assert.strictEqual(P.rangeText(0.4, null), 'at least 0.4'); assert.strictEqual(P.rangeText(null, null), '–');
  i18n.setLang('de'); assert.strictEqual(P.rangeText(null, 130), 'bis 130'); assert.strictEqual(P.nice(4.3), '4,3');
});
test('prep: dates, signed numbers, minutes and labels in the person\'s language', () => {
  i18n.setLang('de');
  let o = P.prep('weight_up', { kg: 2.9, pct: 3.8, start: 74.2, end: 77.1, from: '2026-10-10', to: '2026-12-17', n: 15 });
  assert.strictEqual(o.kg, '+2,9 kg'); assert.strictEqual(o.pct, '+3,8 %'); assert.strictEqual(o.from, '10.10.2026'); assert.strictEqual(o.n, '15'); assert.strictEqual(o.start, '74,2');
  o = P.prep('sleep_down', { now: 405, base: 445, diff: -40, days: 30, baseDays: 90 }); assert.strictEqual(o.now, '6 h 45'); assert.strictEqual(o.diff, '−40 min');
  o = P.prep('rhr_up', { now: 62.2, base: 58.7, diff: 3.5 }); assert.strictEqual(o.diff, '+3,5 bpm');
  o = P.prep('steps_down', { now: 6500, base: 9200, pct: -29 }); assert.strictEqual(o.now, '6.500'); assert.strictEqual(o.pct, '−29 %');
  o = P.prep('bp_high', { sys: 144, dia: 92, n: 10, cat: 'grade1' }); assert.strictEqual(o.cat, i18n.dict.de.bpc_grade1);
  o = P.prep('body_trigger_one', { factor: 'sleep_short', region: 'lower_back', a: 4, b: 6, c: 19, d: 84 }); assert.strictEqual(o.region, i18n.dict.de['body.reg.lower_back']); assert.strictEqual(o.when, i18n.dict.de['body.trig.when.sleep_short']);
  o = P.prep('body_trigger_any', { factor: 'rhr_high', region: 'any', a: 5, b: 6, c: 20, d: 79 }); assert.strictEqual(o.region, 'any');
  o = P.prep('lab_high_prev', { name: 'LDL cholesterol', value: 162, unit: 'mg/dL', day: '2026-12-03', low: null, high: 130, prev: 128, prevDay: '2026-06-12' });
  assert.strictEqual(o.range, 'bis 130'); assert.strictEqual(o.day, '03.12.2026'); assert.strictEqual(o.name, 'LDL cholesterol'); assert.strictEqual(o.prevDay, '12.06.2026');
  o = P.prep('lab_move', { name: 'X', value: 5, unit: 'u', day: '2026-12-03', low: 1, high: 9, prev: 3, prevDay: '2026-06-12', pct: 66.7 }); assert.strictEqual(o.pct, '+67 %');
  o = P.prep('bodyage_down', { diff: -2.1, now: 38.1, then: 40.2, from: '2026-10-01', to: '2026-12-17' }); assert.strictEqual(o.diff, '−2,1');
  o = P.prep('prev_overdue', { name: '2026-looking name', due: '2026-05-01' }); assert.strictEqual(o.due, '01.05.2026'); assert.strictEqual(o.name, '2026-looking name');
  o = P.prep('glucose_high', { count: 2, n: 5, value: 131.5, unit: 'mg/dL', day: '2026-12-01' }); assert.strictEqual(o.value, '131,5');
  i18n.setLang('en');
});
test('every finding of the demo briefs reads cleanly in all four languages (no raw keys, placeholders, NaN)', () => {
  const demo = JSON.parse(read('tests/frontend/brief-demo.json'));
  const all = []; Object.values(demo.briefs).concat([demo.calm, demo.nodata]).forEach((b) => b.findings.forEach((f) => all.push(f)));
  assert.ok(all.length > 30);
  const seen = new Set(); all.forEach((f) => seen.add(f.kind)); assert.ok(seen.size >= 12, 'kinds in the demo: ' + seen.size);
  LANGS.forEach((l) => { i18n.setLang(l); all.forEach((f) => {
    const t = i18n.t(f.title, P.prep(f.kind, f.params)) + ' ' + i18n.t(f.text, P.prep(f.kind, f.params));
    assert.ok(!/\{\w+\}|NaN|undefined|brief\.f\./.test(t), l + ' ' + f.kind + ': ' + t);
  }); });
  i18n.setLang('en');
});
test('untilVisit: today card only from today to 14 days ahead', () => {
  assert.strictEqual(P.untilVisit('2026-12-20', '2026-12-17'), 3); assert.strictEqual(P.untilVisit('2026-12-17', '2026-12-17'), 0); assert.strictEqual(P.untilVisit('2026-12-31', '2026-12-17'), 14);
  assert.strictEqual(P.untilVisit('2027-01-01', '2026-12-17'), null); assert.strictEqual(P.untilVisit('2026-12-16', '2026-12-17'), null); assert.strictEqual(P.untilVisit(null, '2026-12-17'), null); assert.strictEqual(P.untilVisit('nonsense', '2026-12-17'), null);
  assert.strictEqual(P.untilVisit('2027-01-02', '2026-12-31'), 2); // across the year end
});
test('printable: ticked findings only, questions not asked yet', () => {
  const f = [{ id: 'a' }, { id: 'b' }, { id: 'c' }];
  const r = P.printable(f, { b: true }, [{ text: 'one', asked: false }, { text: 'two', asked: true }, { text: 'three', asked: false }]);
  assert.deepStrictEqual(r.findings.map((x) => x.id), ['a', 'c']); assert.deepStrictEqual(r.questions, ['one', 'three']);
  assert.deepStrictEqual(P.printable([], {}, []), { findings: [], questions: [] });
});
test('emptyKind / sourceState / hintKind: honest wording states', () => {
  const b = (enabled, sources, def) => ({ findings: [], checked: { enabled: enabled, sources: sources, days: 30 }, period: { default: def } });
  assert.strictEqual(P.emptyKind(b(0, 0, false)), 'nosources'); assert.strictEqual(P.emptyKind(b(5, 0, false)), 'nodata'); assert.strictEqual(P.emptyKind(b(5, 3, false)), 'empty'); assert.strictEqual(P.emptyKind(b(5, 3, true)), 'empty_default');
  assert.strictEqual(P.emptyKind({ findings: [1], checked: {}, period: {} }), null);
  assert.strictEqual(P.sourceState({ on: false }), 'off'); assert.strictEqual(P.sourceState({ on: true, has: false, count: 0 }), 'nodata'); assert.strictEqual(P.sourceState({ on: true, has: true, count: 0 }), 'none'); assert.strictEqual(P.sourceState({ on: true, has: true, count: 2 }), 'found');
  assert.strictEqual(P.hintKind({ period: { clamped: true, default: false } }, true), 'clamped'); assert.strictEqual(P.hintKind({ period: { clamped: false, default: false } }, true), 'temp');
  assert.strictEqual(P.hintKind({ period: { clamped: false, default: true } }, false), 'default'); assert.strictEqual(P.hintKind({ period: { clamped: false, default: false } }, false), 'saved');
});

test('safety: no innerHTML / outerHTML / insertAdjacentHTML / document.write / eval in the view code', () => {
  assert.ok(!/innerHTML|outerHTML|insertAdjacentHTML|document\.write|\beval\s*\(|new Function/.test(js));
});
test('privacy: the page keeps nothing in the browser and calls only its own endpoints', () => {
  assert.ok(!/localStorage|sessionStorage|HC\.store|indexedDB|document\.cookie|navigator\.sendBeacon|XMLHttpRequest|https?:\/\//.test(js.replace(/\/\*[\s\S]*?\*\//g, '').replace("'http://www.w3.org/2000/svg'", '')));
  const paths = [...js.matchAll(/HC\.api\('(\w+)', '([^']+)'/g)].map((m) => m[1] + ' ' + m[2].replace(/\/\d+$/, ''));
  paths.forEach((p) => assert.ok(/ \/api\/brief(\/(notes|questions))?$/.test(p) || /\/api\/brief\/questions\/' \+/.test(p) || / \/api\/brief\/questions\/$/.test(p), p));
  assert.ok(/\/api\/brief\/questions\/' \+ i/.test(js));
});
test('app wiring: route, destroy, entry cards, files in the page lists', () => {
  const app = read('js/hc-app.js');
  assert.ok(/hash === 'brief'/.test(app) && /HC\.brief\.destroy\(\)/.test(app) && /brief: function \(m\) \{ HC\.brief\.view\(m, HC\.ui\); \}/.test(app) && /HC\.brief\.todayCard\(HC\.ui\)/.test(app) && /HC\.brief\.moreCard\(HC\.ui\)/.test(app));
  const sp = read('lib/Domain/StandalonePage.php');
  assert.ok(sp.indexOf("'hc-i18n-brief'") > sp.indexOf("'hc-i18n-emergency'") && sp.indexOf("'hc-brief'") > 0);
  const scripts = sp.slice(sp.indexOf('function scripts'), sp.indexOf('function styles'));
  assert.ok(scripts.indexOf("'hc-brief'") < scripts.indexOf("'hc-app'") && scripts.indexOf("'hc-brief'") > 0);
  assert.ok(/styles[\s\S]*'hc-brief'/.test(sp.slice(sp.indexOf('function styles'))));
});
test('css: tokens, priority stripe, dark mode (system and harness), phones, reduced motion, print', () => {
  assert.ok(/\.hc-br-f \{[^}]*border-left: 6px solid var\(--stripe\)/.test(css), 'stripe');
  assert.ok(/\.hc-br-badge-high/.test(css) && /\.hc-br-badge-mid/.test(css) && /\.hc-br-badge-low/.test(css), 'badges');
  assert.ok(/@media \(prefers-color-scheme: dark\)/.test(css) && /:root\[data-theme="dark"\]/.test(css), 'dark');
  assert.ok(/@media \(max-width: 480px\)/.test(css), 'phone');
  assert.ok(/@media \(prefers-reduced-motion: reduce\)[\s\S]*animation: none !important/.test(css), 'reduced motion');
  const print = css.slice(css.indexOf('@media print'));
  assert.ok(/@page \{ size: A4 portrait/.test(print), 'A4');
  assert.ok(/body\.hc-br-printing > \*:not\(\.hc-br-print-overlay\) \{ display: none !important/.test(print), 'only the sheet prints');
  assert.ok(/\.hc-br-print-bar \{ display: none/.test(print) && /\.hc-br-paper \{[^}]*transform: none !important/.test(print), 'bar hidden, no scaling');
  assert.ok(/\.hc-br-paper \{[^}]*background: #fff; color: #111/.test(css), 'white paper whatever the theme');
  assert.ok(/:focus-visible/.test(css), 'focus ring');
  // colours of the page itself come from variables (hex only where the variables are defined and on the white sheet)
  const page = css.split('/* ---------- print preview and page ---------- */')[0].split('\n').filter((l) => !/--br-(hi|brand)\s*:|^:root|^  :root/.test(l)).join('\n');
  assert.ok(!/#[0-9a-fA-F]{3,8}\b/.test(page.replace(/rgba?\([^)]*\)/g, '')), 'no hard-coded colours outside the variable definitions');
});
test('docs and shared files: the document exists, pack.sh runs this test', () => {
  assert.ok(fs.existsSync(path.join(ROOT, 'docs/VISIT-BRIEF.md')));
  assert.ok(/node tests\/frontend\/brief\.test\.js/.test(read('bin/pack.sh')));
  assert.ok(/hc-i18n-brief\.js/.test(read('tests/frontend/run.js')));
});
console.log((failed ? 'FAILED: ' : 'OK: ') + n + ' tests' + (failed ? ', ' + failed + ' failed' : ''));
process.exit(failed ? 1 : 0);
