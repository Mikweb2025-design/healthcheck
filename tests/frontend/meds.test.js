/* Node tests for Medications and supplements (js/hc-meds.js, js/hc-i18n-091.js): node tests/frontend/meds.test.js */
'use strict';
const fs = require('fs'), path = require('path'), assert = require('assert');
global.self = global;
const i18n = require('../../js/hc-i18n.js'); require('../../js/hc-core.js');
try { require('../../js/hc-i18n-090.js'); } catch (e) { /* optional */ }
const add = require('../../js/hc-i18n-091.js');
const JS = path.join(__dirname, '../../js');
let n = 0, failed = 0;
function test(name, fn) { n++; try { fn(); } catch (e) { failed++; console.log('FAIL ' + name + '\n  ' + (e && e.message)); } }
const LANGS = ['en', 'de', 'it', 'es'];

test('i18n 0.9.1: en/de/it/es have the same keys, same placeholders, no empty text', () => {
  const ph = (s) => (s.match(/\{\w+\}/g) || []).sort().join();
  const keys = Object.keys(add.en).sort();
  assert.ok(keys.length > 150, 'enough keys');
  LANGS.forEach((l) => {
    assert.deepStrictEqual(Object.keys(add[l]).sort(), keys, l + ' keys');
    keys.forEach((k) => { assert.ok(add[l][k] && add[l][k].trim(), l + ':' + k); assert.strictEqual(ph(add[l][k]), ph(add.en[k]), l + ' placeholders ' + k); });
  });
  LANGS.forEach((l) => assert.strictEqual(i18n.dict[l].md_title, add[l].md_title));
});
test('i18n 0.9.1: translations are real translations (not the English text)', () => {
  const same = new Set(['md_m_hrv', 'md_unit', 'md_u_mg', 'md_u_ml', 'md_u_g', 'md_u_mcg', 'md_start_label', 'md_kind_supp', 'md_luna', 'md_icon_moon', 'md_name', 'md_period', 'md_rep_period', 'md_range', 'md_prn_none', 'md_dose', 'md_stock_ph']);
  ['de', 'it', 'es'].forEach((l) => Object.keys(add.en).forEach((k) => { if (!same.has(k) && add.en[k].length > 12) { assert.notStrictEqual(add[l][k], add.en[k], l + ' still English: ' + k); } }));
});
test('i18n 0.9.1: every literal and dynamic key used by hc-meds.js exists', () => {
  const src = fs.readFileSync(path.join(JS, 'hc-meds.js'), 'utf8');
  const have = (k) => add.en[k] !== undefined || i18n.dict.en[k] !== undefined;
  const used = new Set(); const re = /\bt\('([a-z0-9_]+)'(?!\s*\+)/g; let m;
  while ((m = re.exec(src))) { used.add(m[1]); }
  const re2 = /key: '(md_[a-z0-9_]+)'/g; while ((m = re2.exec(src))) { used.add(m[1]); }
  const re3 = /\? '(md_[a-z0-9_]+)'/g; while ((m = re3.exec(src))) { used.add(m[1]); }
  const re4 = /'(md_[a-z0-9_]+)'\]/g; while ((m = re4.exec(src))) { used.add(m[1]); }
  assert.deepStrictEqual([...used].filter((k) => !have(k)), []);
  const fam = { md_st_: ['taken', 'skipped', 'later', 'due', 'upcoming', 'missed'], md_m_: ['rhr', 'hrv', 'sleep', 'deep', 'bp_sys', 'bp_dia', 'weight', 'steps'],
    md_icon_: ['pill', 'capsule', 'drop', 'syringe', 'leaf', 'heart', 'sun', 'moon', 'bottle', 'patch'], md_u_: ['mg', 'mcg', 'g', 'ml', 'iu', 'tablet', 'capsule', 'drop', 'puff', 'patch', 'unit'],
    md_bad_: ['name', 'kind', 'dose', 'unit', 'schedule', 'times', 'weekdays', 'startDay', 'endDay', 'color', 'icon', 'stock', 'perDose', 'refillDays'], imp_conf_: ['clear', 'likely', 'unclear'] };
  Object.keys(fam).forEach((p) => fam[p].forEach((s) => LANGS.forEach((l) => assert.ok(add[l][p + s] || i18n.dict[l][p + s], l + ':' + p + s))));
  ['tab_meds', 'sc_meds', 'saved', 'save', 'delete', 'close'].forEach((k) => LANGS.forEach((l) => assert.ok(add[l][k] || i18n.dict[l][k], l + ':' + k)));
});
test('wording: no drug database, no interaction check, no dosing advice, observation not causation, ask the doctor', () => {
  assert.ok(/no drug database/i.test(add.en.md_honest) && /interaction/i.test(add.en.md_honest) && /dosing/i.test(add.en.md_honest));
  assert.ok(/Arzneimitteldatenbank/.test(add.de.md_honest) && /Wechselwirk/.test(add.de.md_honest) && /Dosierung/.test(add.de.md_honest));
  assert.ok(/database di farmaci/.test(add.it.md_honest) && /interazioni/.test(add.it.md_honest) && /dosaggio/.test(add.it.md_honest));
  assert.ok(/base de datos de fármacos/.test(add.es.md_honest) && /interacciones/.test(add.es.md_honest) && /dosificación/.test(add.es.md_honest));
  assert.ok(/observation, not proof/.test(add.en.md_obs_note) && /doctor/.test(add.en.md_obs_note));
  assert.ok(/Beobachtung, kein Beweis/.test(add.de.md_obs_note) && /Arzt/.test(add.de.md_obs_note));
  assert.ok(/osservazione, non la prova/.test(add.it.md_obs_note) && /medico/.test(add.it.md_obs_note));
  assert.ok(/observación, no una prueba/.test(add.es.md_obs_note) && /médico/.test(add.es.md_obs_note));
  LANGS.forEach((l) => { ['md_imp_up', 'md_imp_down', 'md_imp_flat'].forEach((k) => assert.ok(!/better|worse|besser|schlechter|migliore|peggio|mejor|peor/i.test(add[l][k]), 'neutral ' + l + k)); });
});
test('Spanish uses informal tú, never usted', () => {
  Object.keys(add.es).forEach((k) => assert.ok(!/\busted(es)?\b/i.test(add.es[k]), k));
});

// the view code needs a DOM; the pure helpers do not
global.document = { createElementNS: () => ({ setAttribute() {}, appendChild() {} }), createElement: () => ({ setAttribute() {}, appendChild() {}, addEventListener() {} }) };
const P = require('../../js/hc-meds.js');
i18n.setLang('en');
test('ring geometry', () => {
  const c = 2 * Math.PI * 40;
  assert.ok(Math.abs(P.ringDash(100, 40).offset) < 1e-9); assert.ok(Math.abs(P.ringDash(0, 40).offset - c) < 1e-9);
  assert.ok(Math.abs(P.ringDash(50, 40).offset - c / 2) < 1e-9);
  assert.ok(Math.abs(P.ringDash(250, 40).offset) < 1e-9); assert.ok(Math.abs(P.ringDash(-5, 40).offset - c) < 1e-9); assert.ok(Math.abs(P.ringDash(null, 40).offset - c) < 1e-9);
});
test('status meta covers every status and falls back', () => {
  ['taken', 'skipped', 'later', 'due', 'upcoming', 'missed'].forEach((s) => { const m = P.statusMeta(s); assert.ok(m.icon && add.en[m.key], s); });
  assert.strictEqual(P.statusMeta('weird').key, 'md_st_upcoming');
});
test('clock in the user time zone', () => {
  const ts = Date.UTC(2026, 5, 10, 6, 5) / 1000;
  assert.strictEqual(P.clock(ts, 'Europe/Berlin'), '08:05'); assert.strictEqual(P.clock(ts, 'America/New_York'), '02:05'); assert.strictEqual(P.clock(null, 'UTC'), '–');
});
test('dose and schedule text', () => {
  assert.strictEqual(P.doseText({ dose: 2.5, unit: 'mg' }), '2.5 mg'); assert.strictEqual(P.doseText({ dose: 500, unit: 'mg' }), '500 mg'); assert.strictEqual(P.doseText({ dose: null, unit: 'mg' }), '');
  assert.strictEqual(P.doseText({ dose: 1, unit: 'iu' }), '1 IU');
  assert.strictEqual(P.scheduleText({ sched: 'daily', times: ['08:00', '20:00'], weekdays: [] }), 'Every day · 08:00, 20:00');
  assert.strictEqual(P.scheduleText({ sched: 'weekdays', times: ['07:00'], weekdays: [1, 3, 5] }), 'Mon, Wed, Fri · 07:00');
  assert.strictEqual(P.scheduleText({ sched: 'prn', times: [], weekdays: [] }), 'As needed');
  i18n.setLang('de'); assert.strictEqual(P.scheduleText({ sched: 'weekdays', times: ['07:00'], weekdays: [2, 4] }), 'Di, Do · 07:00'); i18n.setLang('en');
});
test('relative time and refill text', () => {
  assert.strictEqual(P.relative(1000 + 3900, 1000), 'in 1 h 05'); assert.strictEqual(P.relative(1000 - 1500, 1000), '25 min ago'); assert.strictEqual(P.relative(1010, 1000), 'now');
  assert.strictEqual(P.refillText({ stock: 0, empty: true, daysLeft: 0 }), add.en.md_refill_empty);
  assert.ok(/5 days left/.test(P.refillText({ stock: 10, daysLeft: 5, runsOutDay: '2026-06-15', empty: false })));
  assert.ok(/^1 day left/.test(P.refillText({ stock: 2, daysLeft: 1, runsOutDay: '2026-06-11', empty: false })));
  assert.ok(/12 left/.test(P.refillText({ stock: 12, daysLeft: null, empty: false })));
  assert.strictEqual(P.refillText(null), '');
});
test('heat map layout: Monday first rows, weeks as columns, last cell is today', () => {
  const cells = []; for (let i = 0; i < 30; i++) { cells.push(['4', 1, 1]); }
  const L = P.heatLayout(cells, '2026-06-10'); // 30 days back: 2026-05-12 is a Tuesday
  assert.strictEqual(L.cells.length, 30); assert.strictEqual(L.cells[0].day, '2026-05-12'); assert.strictEqual(L.cells[0].row, 1); assert.strictEqual(L.cells[0].col, 0);
  assert.strictEqual(L.cells[29].day, '2026-06-10'); assert.strictEqual(L.cells[29].row, 2); // Wednesday
  assert.ok(L.cells.every((c) => c.row >= 0 && c.row < 7 && c.col < L.cols));
  const seen = new Set(L.cells.map((c) => c.col + ':' + c.row)); assert.strictEqual(seen.size, 30, 'no two days share a cell');
  assert.strictEqual(L.cols, 5);
});
test('sparkline geometry stays inside the box', () => {
  const pts = [['2026-05-01', 60], ['2026-05-10', 64], ['2026-05-20', 58]];
  const g = P.sparkGeometry(pts, '2026-05-01', '2026-05-20', 330, 86, { l: 6, r: 6, t: 8, b: 8 });
  pts.forEach((p) => { const x = g.X(p[0]), y = g.Y(p[1]); assert.ok(x >= 6 && x <= 324 && y >= 8 && y <= 78, p.join()); });
  assert.ok(g.Y(64) < g.Y(58));
  assert.strictEqual(P.sparkGeometry([], 'a', 'b', 1, 1, { l: 0, r: 0, t: 0, b: 0 }), null);
  const flat = P.sparkGeometry([['2026-05-01', 5], ['2026-05-02', 5]], '2026-05-01', '2026-05-02', 330, 86, { l: 6, r: 6, t: 8, b: 8 }); assert.ok(isFinite(flat.Y(5)));
});
test('impact wording is neutral and complete', () => {
  assert.strictEqual(P.impactText({ enough: false, needBefore: 3, needAfter: 5 }).key, 'md_imp_need');
  assert.strictEqual(P.impactText({ enough: true, strength: 'clear', direction: 'down', delta: -4, decimals: 0, unit: 'bpm', deltaPct: -6.4 }).key, 'md_imp_down');
  assert.strictEqual(P.impactText({ enough: true, strength: 'likely', direction: 'up', delta: 2, decimals: 0, unit: 'ms', deltaPct: null }).key, 'md_imp_up');
  assert.strictEqual(P.impactText({ enough: true, strength: 'unclear', direction: 'up', delta: 0.2, decimals: 1, unit: 'kg', deltaPct: 0.3 }).key, 'md_imp_flat');
  assert.strictEqual(P.impactText({ enough: true, strength: 'clear', direction: 'flat', delta: 0, decimals: 0, unit: 'kg', deltaPct: 0 }).key, 'md_imp_flat');
});
test('form body: trims, comma decimals, schedule-dependent fields', () => {
  const b = P.formBody({ name: '  Magnesium ', kind: 'supp', dose: '2,5', unit: 'mg', schedule: 'daily', times: ['08:00', ''], weekdays: [1], startDay: '2026-06-10', endDay: '', color: '#fff', icon: 'pill', stock: '', perDose: '', refillDays: '7', remind: 1, refillAlert: 0, notes: ' x ' });
  assert.strictEqual(b.name, 'Magnesium'); assert.strictEqual(b.dose, '2.5'); assert.deepStrictEqual(b.times, ['08:00']); assert.deepStrictEqual(b.weekdays, []); assert.strictEqual(b.endDay, null);
  assert.strictEqual(b.stock, null); assert.strictEqual(b.perDose, '1'); assert.strictEqual(b.remind, true); assert.strictEqual(b.refillAlert, false); assert.strictEqual(b.notes, 'x');
  const p = P.formBody({ name: 'x', schedule: 'prn', times: ['08:00'], weekdays: [1], refillDays: 'abc' });
  assert.deepStrictEqual(p.times, []); assert.strictEqual(p.refillDays, 7);
});
test('the tab is wired into the app and the page', () => {
  const app = fs.readFileSync(path.join(JS, 'hc-app.js'), 'utf8');
  assert.ok(/TABS = \[[^\]]*'meds'/.test(app) && /TAB_ICON = \{[\s\S]*meds:/.test(app) && /meds: function \(m\) \{ HC\.meds\.view/.test(app));
  assert.ok(/SCOPES = \[[^\]]*'meds'/.test(app), 'share scope'); assert.ok(app.includes('HC.meds && HC.meds.reportSection(r.meds)'), 'doctor report');
  const page = fs.readFileSync(path.join(JS, '../lib/Domain/StandalonePage.php'), 'utf8');
  assert.ok(page.includes("'hc-i18n-091'") && page.includes("'hc-meds'"));
  assert.ok(page.indexOf("'hc-i18n-091'") < page.indexOf("'hc-core'") && page.indexOf("'hc-meds'") < page.indexOf("'hc-app']"));
});
test('css respects reduced motion and has dark-safe colours', () => {
  const css = fs.readFileSync(path.join(JS, '../css/hc-meds.css'), 'utf8');
  assert.ok(/prefers-reduced-motion: reduce/.test(css));
  assert.ok(!/#fff\b[^;]*;[^}]*background:\s*#fff/.test(css)); assert.ok(!/@import|url\(http/.test(css), 'no external resources');
});

console.log((failed ? 'FAILED: ' : 'OK: ') + n + ' tests, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
