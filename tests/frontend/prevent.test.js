/* Node tests for "Check-ups & vaccinations" (js/hc-prevent.js, js/hc-i18n-prevent.js, css/hc-prevent.css): node tests/frontend/prevent.test.js */
'use strict';
const fs = require('fs'), path = require('path'), assert = require('assert');
global.self = global;
const i18n = require('../../js/hc-i18n.js'); require('../../js/hc-core.js');
const add = require('../../js/hc-i18n-prevent.js');
const PV = require('../../js/hc-prevent.js');
const P = PV._pure;
const ROOT = path.join(__dirname, '../..'), JS = path.join(ROOT, 'js'), CSS = path.join(ROOT, 'css');
let n = 0, failed = 0;
function test(name, fn) { n++; try { fn(); } catch (e) { failed++; console.log('FAIL ' + name + '\n  ' + (e && e.stack)); } }
const LANGS = ['en', 'de', 'it', 'es'];
const read = (f) => fs.readFileSync(path.join(ROOT, f), 'utf8');
const demo = JSON.parse(read('tests/frontend/prevent-demo.json'));
const src = read('js/hc-prevent.js');
const css = read('css/hc-prevent.css');
const phpDomain = read('lib/Domain/Prevention.php');
const presetKeys = [...phpDomain.matchAll(/^\t\t'(\w+)' => \['kind' => '(\w+)', 'months' => (\d+)\],$/gm)].map((m) => ({ key: m[1], kind: m[2], months: +m[3] }));
const phpConst = (name) => { const m = new RegExp('const ' + name + ' = ([^;]+);').exec(phpDomain); assert.ok(m, name); return m[1]; };

test('i18n: en/de/it/es have the same keys and placeholders, no empty text', () => {
  const ph = (s) => (s.match(/\{\w+\}/g) || []).sort().join();
  const keys = Object.keys(add.en).sort();
  assert.ok(keys.length >= 130);
  LANGS.forEach((l) => {
    assert.deepStrictEqual(Object.keys(add[l]).sort(), keys, l + ' keys');
    keys.forEach((k) => { assert.ok(add[l][k] && add[l][k].trim(), l + ':' + k); assert.strictEqual(ph(add[l][k]), ph(add.en[k]), l + ' placeholders ' + k); assert.strictEqual(i18n.dict[l][k], add[l][k]); });
  });
});
test('i18n: real translations, not English copies', () => {
  const same = new Set(['pv.p.covid', 'pv.p.hepa', 'pv.p.hepb', 'pv.p.hpv', 'pv.p.dentist', 'pv.f.name', 'pv.f.kind', 'pv.title']);
  ['de', 'it', 'es'].forEach((l) => Object.keys(add.en).forEach((k) => { if (!same.has(k) && add.en[k].length > 14) { assert.notStrictEqual(add[l][k], add.en[k], l + ' ' + k); } }));
});
test('i18n: every key used by hc-prevent.js exists (literal and built from lists)', () => {
  const used = new Set(); const re = /\bt\('(pv\.[a-z0-9_.]+)'(?!\s*\+)/g; let m;
  while ((m = re.exec(src))) { used.add(m[1]); }
  presetKeys.forEach((p) => used.add('pv.p.' + p.key));
  P.STATUSES.forEach((k) => { used.add('pv.st.' + k); });
  ['overdue', 'soon', 'never'].forEach((k) => used.add('pv.count.' + k));
  P.KINDS.forEach((k) => used.add('pv.kind.' + k));
  ['in', 'ago'].forEach((d) => ['d', 'm', 'y'].forEach((u) => ['1', 'n'].forEach((c) => used.add('pv.rel.' + d + '_' + u + c))));
  ['m', 'y'].forEach((u) => ['1', 'n'].forEach((c) => used.add('pv.iv.' + u + c)));
  ['validation', 'name', 'kind', 'interval', 'next', 'note', 'done', 'date', 'preset', 'remind', 'lead', 'limit', 'duplicate', 'not_found'].forEach((k) => used.add('pv.err.' + k));
  assert.ok(used.size > 70);
  LANGS.forEach((l) => [...used].forEach((k) => assert.ok(i18n.dict[l][k], l + ' missing ' + k)));
  // and nothing is defined twice or never used by accident: every pv.* key is referenced somewhere in the code or in these lists
  const unused = Object.keys(add.en).filter((k) => !used.has(k) && !src.includes("'" + k + "'"));
  assert.deepStrictEqual(unused, [], 'unused texts');
});
test('safety: no innerHTML / outerHTML / insertAdjacentHTML / document.write / eval in the view code', () => {
  assert.ok(!/innerHTML|outerHTML|insertAdjacentHTML|document\.write|\beval\(|new Function/.test(src));
  assert.ok(!/\bhref:\s*(it|d|item|r)\./.test(src), 'no link built from stored text');
});
test('css: no external requests, nothing that breaks Firefox (filter, backdrop-filter, mix-blend-mode, clip-path)', () => {
  const stripped = css.replace(/\/\*[\s\S]*?\*\//g, '');
  assert.ok(!/@import|url\(|\/\//.test(stripped));
  assert.ok(!/(^|[\s;{])(-webkit-)?(filter|backdrop-filter|mix-blend-mode|clip-path)\s*:/.test(stripped));
});
test('css: dark mode, phone, reduced motion and print rules exist; colours come from the AA tokens', () => {
  assert.ok(/@media \(prefers-color-scheme: dark\)/.test(css), 'dark');
  assert.ok(/@media \(max-width: 480px\)/.test(css), 'phone');
  assert.ok(/@media \(prefers-reduced-motion: reduce\)[\s\S]*hc-pv-ring-arc[\s\S]*transition: none/.test(css), 'reduced motion');
  assert.ok(/@media print[\s\S]*body\.hc-pv-printing > \*:not\(\.hc-pv-print-overlay\) \{ display: none !important; \}/.test(css), 'print shows only the record');
  assert.ok(/@page hc-pv \{ size: A4 portrait; margin: 15mm; \}/.test(css), 'A4');
  P.STATUSES.forEach((s) => assert.ok(new RegExp('\\.hc-pv-st-' + s + ' \\{ --st: var\\(--(accent-t|warn-t|mu|ok|blue)').test(css), 'colour of ' + s));
  assert.ok(/:focus-visible/.test(css) && /\[aria-pressed="true"\]/.test(css));
  assert.ok(/overflow-wrap: anywhere/.test(css), 'long names wrap');
  assert.ok(!/#[0-9a-fA-F]{6}\b(?![^{]*\{)/.test(css.replace(/var\([^)]*\)/g, '')), 'no stray colours outside rules');
});
test('contrast: status text on card and badge backgrounds reaches AA (4.5:1) in light and dark', () => {
  const hc = read('css/hc.css');
  const hex = (name, dark) => {
    const blocks = dark ? [...hc.matchAll(/@media \(prefers-color-scheme: dark\) \{([\s\S]*?)\n\}/g)].map((m) => m[1]).join('\n') : hc.replace(/@media \(prefers-color-scheme: dark\) \{[\s\S]*?\n\}/g, '');
    const all = [...blocks.matchAll(new RegExp('--' + name + ': (#[0-9a-fA-F]{6})', 'g'))]; assert.ok(all.length, name + (dark ? ' dark' : ' light'));
    return all[all.length - 1][1];
  };
  const rgb = (h) => [1, 3, 5].map((i) => parseInt(h.slice(i, i + 2), 16));
  const lum = (c) => { const f = c.map((v) => { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); }); return 0.2126 * f[0] + 0.7152 * f[1] + 0.0722 * f[2]; };
  const ratio = (a, b) => { const x = lum(a), y = lum(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); };
  const mix = (a, b, p) => a.map((v, i) => Math.round(v * p + b[i] * (1 - p)));
  [false, true].forEach((dark) => {
    const card = rgb(hex('card', dark)), bg = rgb(hex('bg', dark));
    const tok = { overdue: hex('accent-t', dark), soon: hex('warn-t', dark), never: hex('mu', dark), ok: hex('ok', dark), done: hex('blue', dark) };
    Object.keys(tok).forEach((k) => {
      const c = rgb(tok[k]);
      [['card', card], ['bg', bg], ['badge 6% on card', mix(c, card, 0.06)], ['counter 6% on card', mix(c, card, 0.06)], ['dot 8% on card (symbol, needs 3:1)', mix(c, card, 0.08), 3]].forEach(([w, b, min]) => {
        assert.ok(ratio(c, b) >= (min || 4.5), (dark ? 'dark ' : 'light ') + k + ' on ' + w + ': ' + ratio(c, b).toFixed(2));
      });
    });
  });
});
test('limits, intervals and statuses match the server (Domain/Prevention.php)', () => {
  assert.deepStrictEqual([P.LIMITS.items, P.LIMITS.dates, P.LIMITS.name, P.LIMITS.note, P.LIMITS.dateNote, P.LIMITS.interval],
    ['MAX_ITEMS', 'MAX_DATES', 'MAX_NAME', 'MAX_NOTE', 'MAX_DATE_NOTE', 'MAX_INTERVAL'].map((c) => +phpConst(c)));
  assert.strictEqual(P.SOON_DAYS, +phpConst('SOON_DAYS'));
  assert.deepStrictEqual(P.LEADS, JSON.parse(phpConst('LEADS').replace(/'/g, '"')));
  assert.deepStrictEqual(P.STATUSES, JSON.parse(phpConst('STATUSES').replace(/'/g, '"')));
  assert.deepStrictEqual(P.KINDS, JSON.parse(phpConst('KINDS').replace(/'/g, '"')));
  assert.deepStrictEqual(demo.presets, presetKeys, 'the demo (made by the server code) carries the same presets');
  assert.ok(presetKeys.length >= 14 && presetKeys.length <= 20);
  assert.strictEqual(demo.limits.items, 80); assert.strictEqual(demo.soonDays, 60);
});
test('relative texts: days up to 60, then months, from two years on years; singular and plural; four languages', () => {
  assert.deepStrictEqual(P.relParts(0), { dir: 'today', unit: '', n: 0 });
  assert.deepStrictEqual(P.relParts(1), { dir: 'in', unit: 'd', n: 1 });
  assert.deepStrictEqual(P.relParts(-12), { dir: 'ago', unit: 'd', n: 12 });
  assert.deepStrictEqual(P.relParts(60), { dir: 'in', unit: 'd', n: 60 });
  assert.deepStrictEqual(P.relParts(61), { dir: 'in', unit: 'm', n: 2 });
  assert.deepStrictEqual(P.relParts(91), { dir: 'in', unit: 'm', n: 3 });
  assert.deepStrictEqual(P.relParts(-365), { dir: 'ago', unit: 'm', n: 12 });
  assert.deepStrictEqual(P.relParts(730), { dir: 'in', unit: 'y', n: 2 });
  assert.deepStrictEqual(P.relParts(3652), { dir: 'in', unit: 'y', n: 10 });
  assert.strictEqual(P.relParts(null), null); assert.strictEqual(P.relText(undefined), '');
  const exp = { en: ['due today', 'in 1 day', 'in 3 months', 'overdue for 12 days', 'overdue for 2 years'], de: ['heute fällig', 'in 1 Tag', 'in 3 Monaten', 'seit 12 Tagen überfällig', 'seit 2 Jahren überfällig'],
    it: ['scade oggi', 'tra 1 giorno', 'tra 3 mesi', 'scaduto da 12 giorni', 'scaduto da 2 anni'], es: ['vence hoy', 'en 1 día', 'en 3 meses', 'vencido hace 12 días', 'vencido hace 2 años'] };
  LANGS.forEach((l) => { i18n.setLang(l); assert.deepStrictEqual([P.relText(0), P.relText(1), P.relText(91), P.relText(-12), P.relText(-800)], exp[l], l); });
  i18n.setLang('en'); assert.strictEqual(P.relText(-366), 'overdue for 12 months'); assert.strictEqual(P.relText(-24 * 30.4375), 'overdue for 2 years');
  i18n.setLang('en');
});
test('interval texts and the select options', () => {
  i18n.setLang('en');
  assert.deepStrictEqual([0, 1, 6, 12, 18, 24, 120].map(P.ivText), ['One-time (no repeat)', 'every month', 'every 6 months', 'every year', 'every 18 months', 'every 2 years', 'every 10 years']);
  i18n.setLang('de'); assert.deepStrictEqual([0, 12, 24, 6].map(P.ivText), ['Einmalig (keine Wiederholung)', 'jedes Jahr', 'alle 2 Jahre', 'alle 6 Monate']);
  i18n.setLang('en');
  assert.deepStrictEqual(P.ivOptions(12), [0, 3, 6, 12, 24, 36, 60, 120]);
  assert.deepStrictEqual(P.ivOptions(18), [0, 3, 6, 12, 18, 24, 36, 60, 120], 'a value of an existing entry stays selectable');
  assert.deepStrictEqual(P.ivOptions(601), [0, 3, 6, 12, 24, 36, 60, 120]);
});
test('status meta: every status has its own symbol, word and class (never colour alone)', () => {
  const m = P.STATUSES.map(P.statusMeta);
  assert.strictEqual(new Set(m.map((x) => x.icon)).size, 5, 'five different symbols');
  assert.strictEqual(new Set(m.map((x) => x.key)).size, 5);
  m.forEach((x) => { assert.strictEqual(x.cls, 'hc-pv-st-' + x.status); LANGS.forEach((l) => assert.ok(i18n.dict[l][x.key])); });
  assert.strictEqual(P.statusMeta('bogus').status, 'never');
  for (const l of LANGS) { assert.strictEqual(new Set(P.STATUSES.map((s) => i18n.dict[l]['pv.st.' + s])).size, 5, l + ' five different words'); }
  assert.ok(/overdue: \[/.test(src) && /ok: \[/.test(src) && /soon: \[/.test(src) && /never: \[/.test(src) && /done: \[/.test(src), 'five icons drawn');
});
test('lines under the name: last date, next due with distance, appointments, one-time', () => {
  i18n.setLang('en');
  const by = (key) => demo.items.find((i) => (i.preset || i.name) === key);
  const flu = P.lines(by('flu'));
  assert.strictEqual(flu.last, 'Last: 2025-10-05'); assert.strictEqual(flu.next, 'Next: 2026-10-05 · overdue for 2 months');
  const skin = P.lines(by('skin'));
  assert.strictEqual(skin.last, 'Not done yet'); assert.strictEqual(skin.next, 'Appointment: 2027-01-12 · in 26 days');
  assert.strictEqual(P.lines(by('mmr')).next, 'One-time, no repeat');
  assert.strictEqual(P.lines(by('covid')).next, null);
  assert.strictEqual(P.lines(by('Rabies booster')).next, 'Next: 2027-08-20 · in 8 months');
  i18n.setLang('de'); assert.strictEqual(P.lines(by('dentist')).last, 'Zuletzt: 03.06.2026'); assert.strictEqual(P.lines(by('dentist')).next, 'Nächste Fälligkeit: 03.12.2026 · seit 14 Tagen überfällig');
  i18n.setLang('en');
});
test('names: presets by key in the reader\'s language, free text as typed (never as HTML)', () => {
  i18n.setLang('it'); assert.strictEqual(P.nameOf({ preset: 'flu', name: '' }), 'Influenza'); assert.strictEqual(P.nameOf({ preset: null, name: '<b>x</b> Rabbia' }), '<b>x</b> Rabbia');
  i18n.setLang('de'); assert.strictEqual(P.nameOf({ preset: 'tbe', name: '' }), 'FSME (Zecken)'); i18n.setLang('en');
  presetKeys.forEach((p) => LANGS.forEach((l) => assert.ok(add[l]['pv.p.' + p.key].length >= 3, l + p.key)));
});
test('Today card line: nothing when nothing is overdue or due soon', () => {
  i18n.setLang('en');
  assert.strictEqual(P.todayLine({ overdue: 0, soon: 0, never: 5 }), '', 'never-done entries alone do not nag');
  assert.strictEqual(P.todayLine({ overdue: 2, soon: 0 }), '2 overdue');
  assert.strictEqual(P.todayLine({ overdue: 0, soon: 1 }), '1 due soon');
  assert.strictEqual(P.todayLine(demo.summary), '2 overdue · 2 due soon');
  assert.strictEqual(P.todayLine(null), '');
  i18n.setLang('es'); assert.strictEqual(P.todayLine({ overdue: 1, soon: 3 }), '1 vencidos · 3 próximos a vencer'); i18n.setLang('en');
});
test('progress ring: share of the circle, clamped; colour by the worst status', () => {
  const full = P.ringDash(100, 52), half = P.ringDash(50, 52);
  assert.strictEqual(full.len, full.circ); assert.ok(Math.abs(half.len - full.circ / 2) < 0.01);
  assert.strictEqual(P.ringDash(-5, 52).len, 0); assert.strictEqual(P.ringDash(250, 52).len, full.circ); assert.strictEqual(P.ringDash(null, 52).len, 0);
  assert.strictEqual(P.ringTone({ overdue: 1, soon: 2, never: 0 }), 'overdue'); assert.strictEqual(P.ringTone({ overdue: 0, soon: 1, never: 0 }), 'soon');
  assert.strictEqual(P.ringTone({ overdue: 0, soon: 0, never: 1 }), 'soon'); assert.strictEqual(P.ringTone({ overdue: 0, soon: 0, never: 0 }), 'ok');
});
test('the demo summary is consistent: quota = (ok + soon + done) / total, counts add up, sorted by urgency', () => {
  const s = demo.summary;
  assert.strictEqual(s.overdue + s.soon + s.never + s.ok + s.done, s.total);
  assert.strictEqual(s.percent, Math.round((s.ok + s.soon + s.done) * 100 / s.total));
  const rank = { overdue: 0, soon: 1, never: 2, ok: 3, done: 4 };
  assert.deepStrictEqual(demo.items.map((i) => rank[i.status]), demo.items.map((i) => rank[i.status]).sort((a, b) => a - b));
  assert.deepStrictEqual(demo.items.filter((i) => i.status === 'overdue').map((i) => i.days), [-73, -14], 'longest overdue first');
});
test('vaccination record: only vaccinations with dates, oldest date first, by name; no check-ups', () => {
  i18n.setLang('en');
  const rows = P.printModel(demo.items, P.nameOf);
  assert.deepStrictEqual(rows.map((r) => r.name), ['Hepatitis B', 'Influenza (flu)', 'Measles, mumps, rubella', 'Rabies booster', 'Tetanus, diphtheria, pertussis', 'Tick-borne encephalitis (TBE)']);
  assert.deepStrictEqual(rows[0].dates.map((d) => d.date), ['2011-02-01', '2011-03-01', '2011-08-01']);
  assert.deepStrictEqual(rows.find((r) => r.name.startsWith('Tick')).dates.map((d) => d.date), ['2020-05-02', '2021-03-08', '2022-02-10']);
  assert.strictEqual(rows.find((r) => r.name === 'Rabies booster').dates[0].note, 'travel clinic');
  assert.strictEqual(rows.find((r) => r.name.startsWith('Measles')).next, null);
  assert.ok(!rows.some((r) => /dentist|eye|skin|check/i.test(r.name)));
  assert.ok(!rows.some((r) => r.name === 'COVID-19'), 'never done: not in the record');
  assert.deepStrictEqual(P.printModel([], P.nameOf), []);
});
test('errors: the server field names map to texts, anything else to the generic text', () => {
  assert.strictEqual(P.errKey({ code: 'validation', data: { fields: ['name'] } }), 'pv.err.name');
  assert.strictEqual(P.errKey({ code: 'validation', data: { fields: ['done'] } }), 'pv.err.done');
  assert.strictEqual(P.errKey({ code: 'validation', data: { fields: ['whatever'] } }), 'pv.err.validation');
  assert.strictEqual(P.errKey({ code: 'duplicate' }), 'pv.err.duplicate'); assert.strictEqual(P.errKey({ code: 'limit' }), 'pv.err.limit'); assert.strictEqual(P.errKey({ code: 'not_found' }), 'pv.err.not_found');
  assert.strictEqual(P.errKey({ code: 'server_error' }), null); assert.strictEqual(P.errKey(null), null);
});
test('dates typed in the forms: strict like the server', () => {
  ['2026-12-17', '2024-02-29', '1900-01-01'].forEach((d) => assert.ok(P.validDate(d), d));
  ['2026-02-30', '2026-13-01', '17.12.2026', '2026-1-1', '', null, '1899-12-31', '2026-12-17 '].forEach((d) => assert.ok(!P.validDate(d), String(d)));
  assert.strictEqual(P.isoOf(new Date(2026, 11, 7)), '2026-12-07');
  assert.deepStrictEqual(P.presetsOf(demo.presets, 'checkup').map((p) => p.key), ['gp', 'dentist', 'skin', 'eyes', 'colon', 'gyn', 'uro']);
  assert.strictEqual(P.presetsOf(demo.presets, 'vaccine').length, 11);
  assert.strictEqual(P.trimTo('abcdef', 3), 'abc');
});
test('registered: scripts, styles, tests, routes, job, notifier and the wiring in the app', () => {
  const sp = read('lib/Domain/StandalonePage.php');
  assert.ok(/'hc-i18n-emergency', 'hc-i18n-prevent'/.test(sp) && /'hc-ha', 'hc-prevent', 'hc-app'/.test(sp) && /'hc-emergency', 'hc-prevent'\]/.test(sp));
  assert.ok(read('bin/pack.sh').includes('node tests/frontend/prevent.test.js >/dev/null'));
  assert.ok(read('tests/frontend/run.js').includes("'hc-i18n-prevent.js'"));
  const app = read('js/hc-app.js');
  assert.ok(/HC\.prevent\.view\(m, HC\.ui\)/.test(app) && /HC\.prevent\.todayCard\(HC\.ui\)/.test(app) && /HC\.prevent\.moreCard\(HC\.ui\)/.test(app) && /HC\.prevent\.destroy\(\)/.test(app) && /hash === 'prevent'/.test(app));
  const routes = read('appinfo/routes.php');
  ['/api/prevent\'', '/api/prevent/settings', '/api/prevent/{id}\'', '/api/prevent/{id}/done\'', '/api/prevent/{id}/done/{date}'].forEach((r) => assert.ok(routes.includes(r), r));
  assert.ok(/'prevent#removeDone'/.test(routes) && /'prevent#settings'/.test(routes));
  assert.ok(read('appinfo/info.xml').includes('Cron\\PreventReminderJob'));
  assert.ok(read('lib/AppInfo/Application.php').includes('registerNotifierService(PreventNotifier::class)'));
  assert.ok(fs.existsSync(path.join(ROOT, 'docs/PREVENTION.md')));
});
console.log((failed === 0 ? 'OK' : 'FAILED') + ': ' + n + ' tests, ' + failed + ' failed');
process.exit(failed === 0 ? 0 : 1);
