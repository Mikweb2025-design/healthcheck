/* Node tests for the Body map (js/hc-body.js, js/hc-i18n-body.js): node tests/frontend/body.test.js */
'use strict';
const fs = require('fs'), path = require('path'), assert = require('assert');
global.self = global;
const i18n = require('../../js/hc-i18n.js'); require('../../js/hc-core.js');
const add = require('../../js/hc-i18n-body.js');
const B = require('../../js/hc-body.js');
const P = B._pure;
const JS = path.join(__dirname, '../../js');
let n = 0, failed = 0;
function test(name, fn) { n++; try { fn(); } catch (e) { failed++; console.log('FAIL ' + name + '\n  ' + (e && e.stack)); } }
const LANGS = ['en', 'de', 'it', 'es'];
const demoFile = path.join(__dirname, 'bodymap-demo.json');

test('i18n: en/de/it/es have the same keys and placeholders, no empty text', () => {
  const ph = (s) => (s.match(/\{\w+\}/g) || []).sort().join();
  const keys = Object.keys(add.en).sort();
  assert.ok(keys.length >= 150);
  LANGS.forEach((l) => {
    assert.deepStrictEqual(Object.keys(add[l]).sort(), keys, l + ' keys');
    keys.forEach((k) => { assert.ok(add[l][k] && add[l][k].trim(), l + ':' + k); assert.strictEqual(ph(add[l][k]), ph(add.en[k]), l + ' placeholders ' + k); });
    assert.strictEqual(i18n.dict[l]['body.title'], add[l]['body.title']);
  });
});
test('i18n: real translations, not English copies', () => {
  const same = new Set(['body.side.l_short', 'body.side.r_short', 'body.film.sr', 'body.region.aria', 'body.reg.abdomen', 'body.trig.when.sleep_late']);
  ['de', 'it', 'es'].forEach((l) => Object.keys(add.en).forEach((k) => { if (!same.has(k) && add.en[k].length > 12) { assert.notStrictEqual(add[l][k], add.en[k], l + ' ' + k); } }));
});
test('i18n: every key used by hc-body.js exists (literal, built from lists, tab and scope)', () => {
  const src = fs.readFileSync(path.join(JS, 'hc-body.js'), 'utf8');
  const used = new Set(); const re = /\bt\('([a-z0-9_.]+)'(?!\s*\+)/g; let m;
  while ((m = re.exec(src))) { used.add(m[1]); }
  P.REGIONS.forEach((r) => used.add('body.reg.' + r));
  P.KINDS.forEach((k) => used.add('body.kind.' + k));
  P.FACTORS.forEach((k) => used.add('body.trig.when.' + k));
  [1, 2, 3, 4, 5].forEach((b) => used.add('body.sev.b' + b));
  P.RANGES.forEach((r) => used.add('body.film.r' + r));
  [7, 30, 90].forEach((r) => used.add('body.period.' + r));
  ['day', 'region', 'kind', 'severity', 'note'].forEach((k) => used.add('body.bad.' + k));
  ['up', 'down', 'flat'].forEach((k) => used.add('body.report.trend.' + k));
  ['tab_body', 'sc_symptoms', 'body.report.disclaimer'].forEach((k) => used.add(k));
  LANGS.forEach((l) => [...used].forEach((k) => assert.ok(i18n.dict[l][k], l + ' missing ' + k)));
});
test('regions: 28, one per key, left/right pairs complete', () => {
  assert.strictEqual(P.REGIONS.length, 28); assert.strictEqual(new Set(P.REGIONS).size, 28);
  P.REGIONS.filter((k) => /_l$/.test(k)).forEach((k) => assert.ok(P.REGIONS.includes(k.replace(/_l$/, '_r')), k));
  P.REGIONS.forEach((k) => { assert.ok(P.geo(k, 'front').d && P.geo(k, 'back').d, k); assert.ok(P.onView(k, 'front') || P.onView(k, 'back'), k); });
  assert.ok(P.onView('chest', 'front') && !P.onView('chest', 'back') && P.onView('lower_back', 'back') && !P.onView('lower_back', 'front') && P.onView('knee_l', 'back'));
});
test('left/right: the person\'s left is on the right of the screen from the front, on the left from behind', () => {
  assert.strictEqual(P.onScreenLeft('knee_l', 'front'), false); assert.strictEqual(P.onScreenLeft('knee_r', 'front'), true);
  assert.strictEqual(P.onScreenLeft('knee_l', 'back'), true); assert.strictEqual(P.onScreenLeft('knee_r', 'back'), false);
  assert.strictEqual(P.onScreenLeft('head', 'front'), null);
  P.REGIONS.filter((k) => P.sideOf(k)).forEach((k) => {
    ['front', 'back'].forEach((v) => { const x = P.geo(k, v).cx; assert.ok(P.onScreenLeft(k, v) ? x < 100 : x > 100, k + ' ' + v); });
  });
  i18n.setLang('en'); assert.strictEqual(P.regionLabel('knee_l'), 'Left knee'); assert.strictEqual(P.regionLabel('shoulder_r'), 'Right shoulder');
  i18n.setLang('it'); assert.strictEqual(P.regionLabel('knee_l'), 'Ginocchio sinistro'); assert.strictEqual(P.regionLabel('hand_r'), 'Mano destra');
  i18n.setLang('es'); assert.strictEqual(P.regionLabel('knee_l'), 'Rodilla izquierda'); assert.strictEqual(P.regionLabel('foot_r'), 'Pie derecho');
  i18n.setLang('de'); assert.strictEqual(P.regionLabel('knee_l'), 'Knie links'); assert.strictEqual(P.regionLabel('hip_r'), 'Hüfte rechts');
  LANGS.forEach((l) => { i18n.setLang(l); const re = { en: [/^Left /, /^Right /], de: [/ links$/, / rechts$/], it: [/ sinistr[oa]$/, / destr[oa]$/], es: [/ izquierd[oa]$/, / derech[oa]$/] }[l];
    P.REGIONS.filter((k) => P.sideOf(k)).forEach((k) => assert.ok(re[P.sideOf(k) === 'l' ? 0 : 1].test(P.regionLabel(k)), l + ' ' + k + ' ' + P.regionLabel(k))); });
});
test('severity -> colour: one amber-to-red scale, monotone, none for 0', () => {
  assert.strictEqual(P.sevColor(0), null); assert.strictEqual(P.sevColor(null), null);
  const parse = (c) => c.match(/\d+/g).map(Number);
  let prev = null;
  for (let s = 1; s <= 10; s++) { const [h, sa, l] = parse(P.sevColor(s)); if (prev) { assert.ok(h <= prev[0] || h > 300, 'hue ' + s); assert.ok(l <= prev[2], 'lightness ' + s); } prev = [h, sa, l]; }
  assert.strictEqual(parse(P.sevColor(1))[0], 46); assert.ok(parse(P.sevColor(10))[0] >= 350); assert.strictEqual(P.sevColor(15), P.sevColor(10));
  assert.ok(P.sevAlpha(10) > P.sevAlpha(1) && P.sevAlpha(0) === 0);
  assert.deepStrictEqual([1, 2, 3, 4, 5, 6, 7, 8, 9, 10].map(P.sevBand), [1, 1, 2, 2, 3, 3, 4, 4, 5, 5]);
});
test('aria-label: region and state with the side, in every language', () => {
  i18n.setLang('en'); assert.strictEqual(P.ariaRegion('knee_l', 6), 'Left knee, 6 out of 10'); assert.strictEqual(P.ariaRegion('head', 0), 'Head, nothing logged');
  i18n.setLang('it'); assert.strictEqual(P.ariaRegion('knee_r', 3), 'Ginocchio destro, 3 su 10');
  i18n.setLang('de'); assert.strictEqual(P.ariaRegion('shoulder_l', 8), 'Schulter links, 8 von 10');
  i18n.setLang('es'); assert.strictEqual(P.ariaRegion('elbow_r', 2), 'Codo derecho, 2 de 10');
});
test('heat map: per day the strongest entry counts, periods, "over" entries', () => {
  const dm = P.dayMap([{ id: 1, day: '2026-12-13', region: 'head', kind: 'pain', severity: 5 }, { id: 2, day: '2026-12-13', region: 'head', kind: 'tension', severity: 0 }, { id: 3, day: '2026-12-10', region: 'head', kind: 'pain', severity: 8, note: 'x' },
    { id: 4, day: '2026-12-12', region: 'knee_l', kind: 'pain', severity: 0 }, { id: 5, day: '2026-10-01', region: 'neck', kind: 'ache', severity: 4 }]);
  assert.strictEqual(dm['2026-12-13'].head.sev, 5); assert.strictEqual(dm['2026-12-10'].head.note, 'x');
  const today = P.heat(dm, '2026-12-13', 1); assert.deepStrictEqual(Object.keys(today), ['head']); assert.strictEqual(today.head.peak, 5);
  const w = P.heat(dm, '2026-12-13', 7); assert.strictEqual(w.head.peak, 8); assert.strictEqual(w.head.days, 2); assert.ok(!w.knee_l, 'over is no heat'); assert.ok(!w.neck);
  assert.ok(P.heat(dm, '2026-12-13', 90).neck.peak === 4);
  assert.deepStrictEqual(P.peakMap(w), { head: 8 });
  const hist = P.historyBars(dm, 'knee_l', '2026-12-13', 3); assert.deepStrictEqual(hist.map((x) => x.sev), [null, 0, null]);
});
test('words of the day: strongest first, capped, "and n more"', () => {
  i18n.setLang('en');
  const w = P.wordsList({ knee_l: 6, lower_back: 4, head: 6, neck: 0, hand_r: 1 }, 3);
  assert.deepStrictEqual(w.items.map((x) => x.region), ['head', 'knee_l', 'lower_back']); assert.strictEqual(w.more, 1);
  assert.strictEqual(P.captionText(w), 'head 6/10, left knee 6/10, lower back 4/10 and 1 more');
  assert.strictEqual(P.captionText(P.wordsList({ knee_l: 6, lower_back: 4 }, 4)), 'left knee 6/10, lower back 4/10');
  i18n.setLang('de'); assert.strictEqual(P.captionText(P.wordsList({ knee_l: 6 }, 4)), 'Knie links 6/10');
  i18n.setLang('it'); assert.strictEqual(P.captionText(P.wordsList({ knee_l: 6, lower_back: 4 }, 4)), 'ginocchio sinistro 6/10, zona lombare 4/10');
});
test('Today chips: most recent active areas, filled up to three with head / back / knee', () => {
  assert.deepStrictEqual(P.chipRegions([]), ['head', 'lower_back', 'knee_l']);
  assert.deepStrictEqual(P.chipRegions([{ region: 'neck', last: '2026-12-10', severity: 3 }, { region: 'hand_r', last: '2026-12-13', severity: 2 }]), ['hand_r', 'neck', 'head']);
  assert.deepStrictEqual(P.chipRegions([{ region: 'head', last: '2026-12-13', severity: 8 }]), ['head', 'lower_back', 'knee_l']);
  assert.strictEqual(P.chipRegions([1, 2, 3, 4].map((i) => ({ region: P.REGIONS[i], last: '2026-12-1' + i, severity: 1 }))).length, 3);
});
test('trigger sentences: careful, numeric, never causal, all languages', () => {
  const it = { region: 'lower_back', factor: 'sleep_short', with: { n: 8, rate: 0.625 }, without: { n: 14, rate: 0.07 }, lift: 8.7 };
  i18n.setLang('en');
  assert.strictEqual(P.triggerText(it), 'On days after short nights, discomfort in “Lower back” showed up on 5 of 8 days, against 1 of 14 on the other days.');
  assert.ok(/some discomfort showed up on 5 of 8/.test(P.triggerText(Object.assign({}, it, { region: 'any' }))));
  i18n.setLang('it'); assert.ok(/^Nei giorni dopo notti corte il disturbo a «Zona lombare» è comparso in 5 giorni su 8, contro 1 su 14 negli altri giorni\.$/.test(P.triggerText(it)));
  i18n.setLang('de'); assert.ok(/an 5 von 8 Tagen/.test(P.triggerText(it)) && /1 von 14/.test(P.triggerText(it)));
  i18n.setLang('es'); assert.ok(/en 5 de 8 días, frente a 1 de 14/.test(P.triggerText(it)));
  LANGS.forEach((l) => { i18n.setLang(l); P.FACTORS.forEach((f) => { const s = P.triggerText({ region: 'any', factor: f, with: { n: 10, rate: 0.5 }, without: { n: 10, rate: 0.1 } }); assert.ok(!/\{|undefined/.test(s), l + f);
    assert.ok(!/caus(e|ed|a|ado|ata)|verursach|wegen|because|por culpa|a causa/i.test(s.replace(/non dice mai.*/i, '')), 'no causal wording ' + l + ' ' + f); }); });
  i18n.setLang('en'); assert.strictEqual(P.trigCounts({ n: 22, rate: 0.73 }).a, 16);
  const us = P.usableItems([{ factor: 'sleep_short', with: { n: 5, rate: 0.2 }, without: { n: 5, rate: 0.5 }, lift: 0.4 }, { factor: 'bogus', with: { n: 5, rate: 1 }, without: { n: 5, rate: 0 } }, it, { factor: 'steps_low', with: { n: 5, rate: 0.6 }, without: { n: 5, rate: 0.4 }, lift: 1.5 }]);
  assert.deepStrictEqual(us.map((x) => x.factor), ['sleep_short', 'steps_low'], 'only more-often findings, strongest first');
});
test('trigger progress: missing days and share collected', () => {
  i18n.setLang('it');
  const p = P.triggerProgress({ need: { symptom_days: 8, clean_days: 8 }, have: { symptom_days: 5, clean_days: 12 } });
  assert.deepStrictEqual(p, { s: 3, c: 0, pct: 81 }); assert.strictEqual(P.progressText(p), 'Ancora 3 giorni con disturbo per confrontare.');
  const q = P.triggerProgress({ need: { symptom_days: 8, clean_days: 8 }, have: { symptom_days: 0, clean_days: 2 } });
  assert.strictEqual(P.progressText(q), 'Ancora 8 giorni con disturbo e 6 senza per confrontare.'); assert.strictEqual(q.pct, 13);
  assert.strictEqual(P.triggerProgress({ need: { symptom_days: 8, clean_days: 8 }, have: { symptom_days: 20, clean_days: 20 } }).pct, 100);
  assert.strictEqual(P.triggerProgress({ need: {}, have: {} }).pct, 0);
});
test('film: next step, end, pointer position, stats, speeds', () => {
  assert.deepStrictEqual(P.filmNext(0, 90), { i: 1, end: false }); assert.deepStrictEqual(P.filmNext(88, 90), { i: 89, end: true }); assert.deepStrictEqual(P.filmNext(89, 90), { i: 89, end: true });
  assert.strictEqual(P.indexFromX(0, 0, 600, 90), 0); assert.strictEqual(P.indexFromX(300, 0, 600, 90), 45); assert.strictEqual(P.indexFromX(9999, 0, 600, 90), 89); assert.strictEqual(P.indexFromX(-5, 0, 600, 90), 0);
  const film = { days: [{ day: 'a', regions: {} }, { day: 'b', regions: { knee_l: 6, head: 2 } }, { day: 'c', regions: { head: 9 } }] };
  assert.deepStrictEqual(P.filmStats(film), { n: 3, k: 2 }); assert.strictEqual(P.filmMax(film.days[1]), 6); assert.strictEqual(P.filmMax(film.days[0]), 0); assert.strictEqual(P.filmMax(null), 0);
  assert.ok(P.FILM_MS[1] > P.FILM_MS[2] && P.FILM_MS[2] > P.FILM_MS[3] && P.FILM_MS[3] > P.FILM_MS[4]); assert.deepStrictEqual(P.RANGES, [30, 90, 180, 365]);
  assert.strictEqual(P.filmDays({ days: [1, 2, 3, 4] }, 2).length, 2);
});
test('report text for copying', () => {
  i18n.setLang('en');
  const rep = { from: '2026-09-15', to: '2026-12-13', regions: [{ region: 'knee_l', days: 23, avg: 4.2, peak: 8, first: '2026-09-15', last: '2026-11-24', ongoing: false, trend: 'down' }], triggers: { ready: false }, disclaimer_key: 'body.report.disclaimer' };
  const s = P.reportText(rep);
  assert.ok(s.includes('Left knee: 23 days, average 4.2, peak 8/10') && s.includes('over, easing') && s.includes('not a medical record or a diagnosis'), s);
});
test('demo data of the server renders through the pure functions without holes', () => {
  if (!fs.existsSync(demoFile)) { return; }
  const demo = JSON.parse(fs.readFileSync(demoFile, 'utf8')), ov = demo.overview;
  assert.strictEqual(ov.regions.length, 28); ov.regions.forEach((r) => assert.ok(P.REGIONS.includes(r), r));
  assert.deepStrictEqual(ov.regions.slice().sort(), P.REGIONS.slice().sort());
  LANGS.forEach((l) => { i18n.setLang(l); P.usableItems(ov.triggers.items).forEach((x) => assert.ok(!/\{|undefined/.test(P.triggerText(x)))); ov.entries.forEach((e) => assert.ok(P.KINDS.includes(e.kind))); });
  const hm = P.heat(P.dayMap(ov.entries), ov.today, 90); assert.ok(Object.keys(hm).length >= 3);
  demo.film.days.forEach((d) => Object.keys(d.regions).forEach((r) => assert.ok(P.REGIONS.includes(r))));
});
test('the tab is wired into the app: tab, route, today card, share scope, cleanup', () => {
  const app = fs.readFileSync(path.join(JS, 'hc-app.js'), 'utf8');
  assert.ok(/'warn', 'body', 'agent'/.test(app) && /body: function \(m\) \{ HC\.body\.view\(m, HC\.ui\)/.test(app) && /HC\.body\.todayCard\(HC\.ui\)/.test(app) && /HC\.body\.destroy\(\)/.test(app));
  assert.ok(/'meds', 'symptoms'\]/.test(app) && /checked: k === 'overview' \|\| k === 'report' \? true : null/.test(app), 'symptoms scope exists and is never ticked by default');
  assert.ok(/TAB_ICON/.test(app) && /\n    body: '/.test(app));
});
test('safety: no innerHTML/eval, no AI call, no request outside /api/body, timers cleaned, reduced motion respected', () => {
  const src = fs.readFileSync(path.join(JS, 'hc-body.js'), 'utf8'), css = fs.readFileSync(path.join(__dirname, '../../css/hc-body.css'), 'utf8');
  assert.ok(!/innerHTML|outerHTML|insertAdjacentHTML|eval\(|new Function/.test(src));
  assert.ok(!/\/api\/(ai|ask|agent)/.test(src), 'the entries never go to the AI');
  const urls = [...src.matchAll(/'(\/api\/[^']*)'/g)].map((x) => x[1]); assert.ok(urls.length >= 4 && urls.every((u) => u.startsWith('/api/body')), urls.join());
  assert.ok(!/requestAnimationFrame/.test(src), 'no animation loop at all');
  assert.ok(/clearTimeout/.test(src) && /B\.destroy/.test(src) && /removeEventListener/.test(src) && /doc\.hidden/.test(src));
  assert.ok(/prefers-reduced-motion/.test(css) && /@media print/.test(css));
});
console.log((failed ? 'FAILED ' + failed + ' of ' : 'OK: ') + n + ' tests');
process.exit(failed ? 1 : 0);
