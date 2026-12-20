/* Node tests for Turning points (js/hc-turns.js, js/hc-i18n-turns.js, css/hc-turns.css): node tests/frontend/turns.test.js */
'use strict';
const fs = require('fs'), path = require('path'), assert = require('assert');
global.self = global;
const i18n = require('../../js/hc-i18n.js'); require('../../js/hc-core.js');
const add = require('../../js/hc-i18n-turns.js');
const T = require('../../js/hc-turns.js');
const P = T._pure;
const JS = path.join(__dirname, '../../js'), CSS = path.join(__dirname, '../../css/hc-turns.css');
let n = 0, failed = 0;
function test(name, fn) { n++; try { fn(); } catch (e) { failed++; console.log('FAIL ' + name + '\n  ' + (e && e.stack)); } }
const LANGS = ['en', 'de', 'it', 'es'];
const demo = JSON.parse(fs.readFileSync(path.join(__dirname, 'turns-demo.json'), 'utf8'));
const full = demo.full, steady = demo.steady, short = demo.short, empty = demo.empty;

test('i18n: en/de/it/es have the same keys and placeholders, no empty text', () => {
  const ph = (s) => (s.match(/\{\w+\}/g) || []).sort().join();
  const keys = Object.keys(add.en).sort();
  assert.ok(keys.length >= 55, 'keys: ' + keys.length);
  LANGS.forEach((l) => {
    assert.deepStrictEqual(Object.keys(add[l]).sort(), keys, l + ' keys');
    keys.forEach((k) => { assert.ok(add[l][k] && add[l][k].trim(), l + ':' + k); assert.strictEqual(ph(add[l][k]), ph(add.en[k]), l + ' placeholders ' + k); });
    assert.strictEqual(i18n.dict[l]['tp.title'], add[l]['tp.title']);
  });
  assert.deepStrictEqual(LANGS.map((l) => add[l]['tp.title']), ['Turning points', 'Wendepunkte', 'Svolte', 'Puntos de inflexión']);
});
test('i18n: real translations, not English copies', () => {
  const same = new Set(['tp.m.hrv', 'tp.change.z', 'tp.stat.turns', 'tp.today.line', 'tp.ready.one', 'tp.ready.other']);
  ['de', 'it', 'es'].forEach((l) => Object.keys(add.en).forEach((k) => { if (!same.has(k) && add.en[k].length > 12) { assert.notStrictEqual(add[l][k], add.en[k], l + ' ' + k); } }));
});
test('i18n: no unfilled placeholders, neutral wording (never a diagnosis)', () => {
  LANGS.forEach((l) => Object.keys(add[l]).forEach((k) => {
    assert.ok(!/\{\{|\}\}|undefined|\bnull\b/.test(add[l][k]), l + ' ' + k);
    assert.ok(!/\b(diagnos|diagnose|diagnosi|diagnóstico)\w*|versag|sconfitt|fracas|patolog|malatt|enfermedad|krankheit/i.test(add[l][k].replace(/\b(?:not an? diagnosis|keine diagnose|non (?:è )?una diagnosi|no es un diagnóstico)\b/gi, '')), 'neutral tone ' + l + ' ' + k);
  }));
  LANGS.forEach((l) => { assert.strictEqual(i18n.t.call(i18n, 'nope'), 'nope'); });
});
test('i18n: every key used by hc-turns.js exists (literal, dynamic families, plurals)', () => {
  const src = fs.readFileSync(path.join(JS, 'hc-turns.js'), 'utf8');
  const used = new Set(); const re = /\bt\('(tp\.[a-z0-9_.]+)'(?!\s*\+)/g; let m;
  while ((m = re.exec(src))) { used.add(m[1]); }
  const plur = /plural\('(tp\.[a-z0-9_.]+)'/g; while ((m = plur.exec(src))) { ['one', 'other'].forEach((f) => used.add(m[1] + '.' + f)); }
  P.METRICS.forEach((k) => used.add('tp.m.' + k));
  ['nodata', 'insufficient', 'steady'].forEach((s) => used.add('tp.st.' + s));
  ['high', 'clear'].forEach((c) => used.add('tp.conf.' + c));
  used.add('tp.unit.steps');
  assert.ok(used.size > 45, 'used keys: ' + used.size);
  LANGS.forEach((l) => [...used].forEach((k) => assert.ok(i18n.dict[l][k], l + ' missing ' + k)));
});
test('css: scoped classes, responsive, reduced motion, no fixed text colours that ignore the theme', () => {
  const css = fs.readFileSync(CSS, 'utf8');
  assert.ok(/\.hc-tp-hero/.test(css) && /\.hc-tp-chart/.test(css) && /\.hc-tp-chip/.test(css) && /\.hc-tp-ch/.test(css) && /\.hc-tp-mini/.test(css));
  assert.ok(/prefers-reduced-motion/.test(css), 'reduced motion block');
  assert.ok(/@media \(max-width: 420px\)/.test(css), 'mobile breakpoint');
  assert.ok(!/#[0-9a-f]{3,6}/i.test(css.replace(/#fff\b/g, '')), 'no hard-coded hex colours besides white on brand');
});
test('format: values and deltas in every language', () => {
  i18n.setLang('en');
  assert.strictEqual(P.valText('resting_hr', 0, 62), '62 bpm');
  assert.strictEqual(P.valText('hrv', 0, 54), '54 ms');
  assert.strictEqual(P.valText('sleep_total', 0, 452), '7 h 32');
  assert.strictEqual(P.valText('steps', 0, 8610), '8,610 steps');
  assert.strictEqual(P.valText('weight', 1, 79.5), '79.5 kg');
  assert.strictEqual(P.valText('spo2_avg', 1, 94.5), '94.5 %');
  assert.strictEqual(P.deltaText('resting_hr', 0, -6), '−6 bpm');
  assert.strictEqual(P.deltaText('sleep_total', 0, 47), '+47 min');
  assert.strictEqual(P.deltaText('sleep_total', 0, 90), '+1 h 30');
  assert.strictEqual(P.deltaText('steps', 0, 1704), '+1,704 steps');
  assert.strictEqual(P.deltaText('weight', 1, -4.5), '−4.5 kg');
  assert.strictEqual(P.deltaText('spo2_avg', 1, -2.5), '−2.5 %');
  assert.strictEqual(P.thrText({ key: 'resting_hr', threshold: 2 }), '2 bpm');
  assert.strictEqual(P.thrText({ key: 'sleep_total', threshold: 10 }), '10 min');
  assert.strictEqual(P.thrText({ key: 'weight', threshold: 2 }), '2 %');
  assert.strictEqual(P.thrText({ key: 'spo2_avg', threshold: 0.5 }), '0.5 %');
  i18n.setLang('de');
  assert.strictEqual(P.valText('steps', 0, 8610), '8.610 Schritte');
  assert.strictEqual(P.valText('weight', 1, 79.5), '79,5 kg');
  assert.strictEqual(P.deltaText('resting_hr', 0, -6), '−6 bpm');
  i18n.setLang('it');
  assert.strictEqual(P.valText('steps', 0, 8610), '8.610 passi');
  assert.strictEqual(P.deltaText('weight', 1, -4.5), '−4,5 kg');
  i18n.setLang('en');
});
test('status and labels: honest states', () => {
  i18n.setLang('en');
  const by = (d, k) => d.metrics.find((m) => m.key === k);
  assert.strictEqual(P.statusText(by(full, 'resting_hr')), '3 turning points');
  assert.strictEqual(P.statusText(by(full, 'spo2_avg')), 'Steady');
  assert.strictEqual(P.statusText(by(short, 'resting_hr')), 'Few data (14 of 17 weeks)');
  assert.strictEqual(P.chipStatus(by(full, 'resting_hr')), '3');
  assert.strictEqual(P.chipStatus(by(full, 'weight')), '2');
  assert.strictEqual(P.statusText(by(full, 'weight')), '2 turning points');
  assert.strictEqual(P.statusText(empty.metrics[0]), 'No data');
  assert.strictEqual(P.missingText(empty), 'No data yet for: ' + P.METRICS.map((k) => i18n.t('tp.m.' + k)).join(', '));
  assert.strictEqual(P.confText('high'), 'Very clear');
  assert.strictEqual(P.confText('clear'), 'Clear');
  assert.strictEqual(P.metaText(by(full, 'resting_hr')), '95 weeks with data · 661 readings');
});
test('weeks to go: driven by the furthest metric, at least one', () => {
  assert.strictEqual(P.remainingWeeks(short), 3, '14 of 17 weeks -> 3 left');
  assert.strictEqual(P.remainingWeeks({ metrics: [] }), 1);
  assert.strictEqual(P.remainingWeeks({ metrics: [{ status: 'insufficient', weeks: 17 }] }), 1);
  assert.strictEqual(P.remainingWeeks({ metrics: [{ status: 'insufficient', weeks: 5 }] }), 12);
});
test('today: newest recent turning points, age window, plural wording', () => {
  const parts = P.todayParts(full);
  assert.ok(parts, 'recent turning point on demo data');
  assert.ok(parts.line.startsWith('Heart rate variability: '), parts.line);
  assert.strictEqual(parts.count, 2);
  assert.ok(/^\+1 more in the last 45 days$/.test(parts.more), parts.more);
  assert.strictEqual(P.todayParts(steady), null);
  assert.strictEqual(P.todayParts(short), null);
  assert.strictEqual(P.todayParts(empty), null);
  // oldest recent date is the cut-off: exactly 45 days old still counts
  const custom = {
    ready: true, today: '2026-12-17', metrics: [{ key: 'resting_hr', dec: 0, changes: [
      { day: '2026-11-02', before: 60, after: 63, delta: 3, dir: 'up', confidence: 'clear', score: 4 },
      { day: '2026-11-03', before: 60, after: 63, delta: 3, dir: 'up', confidence: 'clear', score: 4 },
      { day: '2026-11-01', before: 60, after: 63, delta: 3, dir: 'up', confidence: 'clear', score: 4 }
    ] }]
  };
  const p = P.todayParts(custom);
  assert.strictEqual(p.count, 2, '45 days old counts, 46 does not');
  assert.strictEqual(p.more, '+1 more in the last 45 days');
});
test('relative change only for weight', () => {
  const w = full.metrics.find((m) => m.key === 'weight');
  const hr = full.metrics.find((m) => m.key === 'resting_hr');
  i18n.setLang('en');
  assert.strictEqual(P.relText(hr, hr.changes[0]), '');
  assert.ok(/^[\d.]+ % change$/.test(P.relText(w, w.changes[0])), P.relText(w, w.changes[0]));
});
test('chart geometry: step line, markers on turning weeks, axis ticks inside the box', () => {
  const m = full.metrics.find((x) => x.key === 'resting_hr');
  const L = P.chartLayout(m, 640, 210, { l: 50, r: 16, t: 16, b: 28 });
  assert.strictEqual(L.pts.length, m.series.length);
  assert.strictEqual(L.changes.length, m.changes.length);
  assert.ok(L.step.startsWith('M') && L.step.includes('V') && L.step.includes('H'), 'step path');
  assert.ok(L.fill.endsWith('Z'));
  assert.strictEqual(L.ticks.length, 3);
  assert.strictEqual(L.xTicks.length, 3);
  L.pts.forEach((p) => { assert.ok(p.x >= 49 && p.x <= 625, 'x ' + p.x); assert.ok(p.y >= 15 && p.y <= 183, 'y ' + p.y); });
  L.changes.forEach((c, i) => { assert.strictEqual(c.dir, m.changes[i].dir); assert.ok(c.x >= 50 && c.x <= 624); });
  assert.ok(L.ticks[0].y > L.ticks[2].y, 'lower value is lower on screen');
  // every turning week sits on a Monday of the weekly series
  m.changes.forEach((c) => assert.ok(m.series.some((p) => p.d === c.day), c.day));
  // no segments -> still returns raw only (nodata-safe)
  const bare = P.chartLayout({ key: 'steps', dec: 0, series: [{ d: '2026-01-05', v: 1 }, { d: '2026-01-12', v: 2 }] }, 640, 210, { l: 50, r: 16, t: 16, b: 28 });
  assert.strictEqual(bare.step, '');
  assert.strictEqual(bare.changes.length, 0);
  assert.strictEqual(P.chartLayout({ key: 'steps', series: [{ d: '2026-01-05', v: 1 }] }, 640, 210, { l: 50, r: 16, t: 16, b: 28 }), null);
  // flat series do not divide by zero
  const flat = P.chartLayout({ key: 'resting_hr', dec: 0, series: [{ d: '2026-01-05', v: 5 }, { d: '2026-01-12', v: 5 }], segments: [{ from: '2026-01-05', to: '2026-01-12', level: 5 }] }, 640, 210, { l: 50, r: 16, t: 16, b: 28 });
  assert.ok(Number.isFinite(flat.pts[0].y) && Number.isFinite(flat.pts[1].y));
});
test('aria labels: full sentences with names, values and dates', () => {
  i18n.setLang('en');
  const m = full.metrics.find((x) => x.key === 'hrv');
  const c = m.changes[0];
  const a = P.changeAria(m, c);
  assert.ok(/^Heart rate variability, Very clear turning point: from \d+ ms to \d+ ms, \+\d+ ms, from the week of \d{4}-\d{2}-\d{2}$/.test(a), a);
  const ca = P.chartAria(m);
  assert.ok(/^Heart rate variability, weekly medians from .* to .*, \d+ weeks, 3 turning points$/.test(ca), ca);
  const one = P.chartAria({ key: 'sleep_total', series: [{ d: '2026-01-05' }, { d: '2026-12-07' }], changes: [{}] });
  assert.ok(/1 turning point$/.test(one), one);
});
test('axis and month labels', () => {
  i18n.setLang('en');
  assert.strictEqual(P.axisText('sleep_total', 0, 452), '7 h 32');
  assert.strictEqual(P.axisText('steps', 0, 8610), '8,610');
  assert.strictEqual(P.axisText('weight', 1, 79.5), '79.5');
  assert.strictEqual(P.monthLabel('2026-11-16'), 'Nov 26');
  i18n.setLang('de');
  assert.strictEqual(P.monthLabel('2025-08-18'), 'Aug 25');
  i18n.setLang('en');
});
test('app wiring: script/style order, route, Today and More cards, destroy', () => {
  const page = fs.readFileSync(path.join(__dirname, '../../lib/Domain/StandalonePage.php'), 'utf8');
  assert.ok(page.indexOf("'hc-i18n-turns'") < page.indexOf("'hc-core'"), 'i18n before core');
  const sc = page.slice(page.indexOf('function scripts'), page.indexOf('function styles'));
  assert.ok(sc.indexOf("'hc-turns'") > sc.indexOf("'hc-records'") && sc.indexOf("'hc-turns'") < sc.indexOf("'hc-app'"));
  assert.ok(page.includes("'hc-turns'"));
  const app = fs.readFileSync(path.join(JS, 'hc-app.js'), 'utf8');
  assert.ok(app.includes("hash === 'turns'") && app.includes('HC.turns.view') && app.includes('HC.turns.destroy') && app.includes('HC.turns.moreCard') && app.includes('HC.turns.todayCard'));
  const routes = fs.readFileSync(path.join(__dirname, '../../appinfo/routes.php'), 'utf8');
  assert.ok(routes.includes("'turns#get'") && routes.includes("'/api/turns'"));
  assert.ok(typeof T.view === 'function' && typeof T.todayCard === 'function' && typeof T.moreCard === 'function' && typeof T.destroy === 'function');
});
test('security: no innerHTML / eval in the feature files', () => {
  ['hc-turns.js', 'hc-i18n-turns.js'].forEach((f) => {
    const s = fs.readFileSync(path.join(JS, f), 'utf8');
    assert.ok(!/innerHTML|outerHTML|insertAdjacentHTML|eval\(|new Function|fetch\(/.test(s), f);
  });
});

console.log((failed ? 'FAILED: ' : 'OK: ') + n + ' tests, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
