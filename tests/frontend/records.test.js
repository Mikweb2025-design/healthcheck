/* Node tests for Personal bests (js/hc-records.js, js/hc-i18n-records.js, css/hc-records.css): node tests/frontend/records.test.js */
'use strict';
const fs = require('fs'), path = require('path'), assert = require('assert');
global.self = global;
const i18n = require('../../js/hc-i18n.js'); require('../../js/hc-core.js');
const add = require('../../js/hc-i18n-records.js');
const R = require('../../js/hc-records.js');
const P = R._pure;
const JS = path.join(__dirname, '../../js'), CSS = path.join(__dirname, '../../css/hc-records.css');
let n = 0, failed = 0;
function test(name, fn) { n++; try { fn(); } catch (e) { failed++; console.log('FAIL ' + name + '\n  ' + (e && e.stack)); } }
const LANGS = ['en', 'de', 'it', 'es'];
const demoFile = path.join(__dirname, 'records-demo.json');

test('i18n: en/de/it/es have the same keys and placeholders, no empty text', () => {
  const ph = (s) => (s.match(/\{\w+\}/g) || []).sort().join();
  const keys = Object.keys(add.en).sort();
  assert.ok(keys.length >= 120, 'keys: ' + keys.length);
  LANGS.forEach((l) => {
    assert.deepStrictEqual(Object.keys(add[l]).sort(), keys, l + ' keys');
    keys.forEach((k) => { assert.ok(add[l][k] && add[l][k].trim(), l + ':' + k); assert.strictEqual(ph(add[l][k]), ph(add.en[k]), l + ' placeholders ' + k); });
    assert.strictEqual(i18n.dict[l]['rc.title'], add[l]['rc.title']);
  });
  assert.deepStrictEqual(LANGS.map((l) => add[l]['rc.title']), ['Personal bests', 'Rekorde', 'Record personali', 'Récords']);
});
test('i18n: real translations, not English copies', () => {
  const same = new Set(['rc.s.hrv_high', 'rc.s.vo2_high', 'rc.r.vo2_high', 'rc.today.one', 'rc.r.vo2_high', 'rc.mio', 'rc.s.steps_day']);
  ['de', 'it', 'es'].forEach((l) => Object.keys(add.en).forEach((k) => { if (!same.has(k) && add.en[k].length > 12) { assert.notStrictEqual(add[l][k], add.en[k], l + ' ' + k); } }));
});
test('i18n: no unfilled or doubled placeholders, no medical wording of failure', () => {
  LANGS.forEach((l) => Object.keys(add[l]).forEach((k) => {
    assert.ok(!/\{\{|\}\}|undefined|\bnull\b/.test(add[l][k]), l + ' ' + k);
    assert.ok(!/versag|fail|sconfitt|fracas|dolor|schlecht\b(?!er)/i.test(add[l][k].replace(/weder besser noch schlechter|better or worse|né meglio né peggio|mejor ni peor/g, '')), 'neutral tone ' + l + ' ' + k);
  }));
});
test('i18n: every key used by hc-records.js exists (literal, dynamic families, plurals)', () => {
  const src = fs.readFileSync(path.join(JS, 'hc-records.js'), 'utf8');
  const used = new Set(); const re = /\bt\('(rc\.[a-z0-9_.]+)'(?!\s*\+)/g; let m;
  while ((m = re.exec(src))) { used.add(m[1]); }
  const plur = /plural\('(rc\.[a-z0-9_.]+)'/g; while ((m = plur.exec(src))) { ['one', 'other'].forEach((f) => used.add(m[1] + '.' + f)); }
  P.KEYS.forEach((k) => ['r', 's', 'rule'].forEach((x) => used.add('rc.' + x + '.' + k)));
  P.MILESTONES.forEach((k) => used.add('rc.m.' + k));
  P.ROUTES.forEach((k) => { used.add('rc.route.' + k); used.add('rc.cmp.' + k + '.part'); used.add('rc.cmp.' + k + '.full'); });
  ['steps', 'days', 'nights', 'workouts'].forEach((u) => ['one', 'other'].forEach((f) => used.add('rc.u.' + u + (u === 'steps' ? '' : '.' + f))));
  ['d', 'm', 'y'].forEach((u) => ['one', 'other'].forEach((f) => used.add('rc.eta.' + u + '.' + f)));
  ['one', 'other'].forEach((f) => ['rc.count.', 'rc.basis.'].forEach((p) => used.add(p + f)));
  ['act_Running'].forEach((k) => used.add(k));
  assert.ok(used.size > 100, 'used keys: ' + used.size);
  LANGS.forEach((l) => [...used].forEach((k) => assert.ok(i18n.dict[l][k], l + ' missing ' + k)));
  // and nothing in the file set that no code can reach (typos in key names)
  const reach = new Set([...used]);
  Object.keys(add.en).forEach((k) => { assert.ok(reach.has(k), 'unused key ' + k); });
});
test('formatting: values, units, minutes, plurals in each language', () => {
  i18n.setLang('en');
  assert.strictEqual(P.valueText('steps', 0, 24180), '24,180 steps'); assert.strictEqual(P.valueText('min', 0, 510), '8 h 30'); assert.strictEqual(P.valueText('min', 0, 45), '45 min');
  assert.strictEqual(P.valueText('bpm', 0, 48), '48 bpm'); assert.strictEqual(P.valueText('km', 1, 21.1), '21.1 km'); assert.strictEqual(P.valueText('kg', 1, 79.7), '79.7 kg');
  assert.strictEqual(P.valueText('vo2', 1, 45), '45.0 ml/kg/min'); assert.strictEqual(P.valueText('days', 0, 1), '1 day'); assert.strictEqual(P.valueText('days', 0, 28), '28 days');
  assert.strictEqual(P.valueText('nights', 0, 1), '1 night'); assert.strictEqual(P.valueText('workouts', 0, 76), '76 workouts'); assert.strictEqual(P.valueText('km', 1, null), '–');
  i18n.setLang('de'); assert.strictEqual(P.valueText('steps', 0, 24180), '24.180 Schritte'); assert.strictEqual(P.valueText('km', 1, 21.1), '21,1 km'); assert.strictEqual(P.valueText('days', 0, 1), '1 Tag');
  i18n.setLang('it'); assert.strictEqual(P.valueText('nights', 0, 14), '14 notti'); i18n.setLang('es'); assert.strictEqual(P.valueText('days', 0, 1), '1 día');
  i18n.setLang('en');
  assert.strictEqual(P.plural('rc.hold', 1, {}), 'Held for 1 day'); assert.strictEqual(P.plural('rc.hold', 4), 'Held for 4 days'); assert.strictEqual(P.plural('rc.ready', 1), '1 more day with data until records mean something');
  i18n.setLang('es'); assert.strictEqual(P.plural('rc.ready', 12), 'Faltan 12 días con datos para que los récords signifiquen algo'); i18n.setLang('en');
});
test('texts of a record: when, hold, before, gain, aria', () => {
  i18n.setLang('en');
  const rec = { key: 'rhr_low', unit: 'bpm', dec: 0, value: 48, day: '2026-12-15', holdDays: 2, isNew: true, neutral: false, prev: { value: 53, day: '2026-09-22' }, improvement: 5 };
  assert.strictEqual(P.whenText(rec), '2026-12-15'); assert.strictEqual(P.holdText(rec), 'Held for 2 days'); assert.strictEqual(P.holdText(Object.assign({}, rec, { holdDays: 0 })), 'Reached today');
  assert.strictEqual(P.holdText(Object.assign({}, rec, { holdDays: 1 })), 'Held for 1 day'); assert.strictEqual(P.prevText(rec), 'Before: 53 bpm on 2026-09-22'); assert.strictEqual(P.gainText(rec), 'Beat it by 5 bpm');
  assert.strictEqual(P.prevText(Object.assign({}, rec, { prev: null })), 'No earlier record yet'); assert.strictEqual(P.gainText(Object.assign({}, rec, { prev: null })), '');
  const a = P.ariaFor(rec); assert.ok(/^Lowest resting heart rate: 48 bpm\. 2026-12-15\. New record in the last 7 days\. Held for 2 days\. Before: 53 bpm on 2026-09-22\. Open details$/.test(a), a);
  const st = { key: 'streak_steps', unit: 'days', dec: 0, value: 28, day: '2026-12-16', start: '2026-11-19', ongoing: true, holdDays: 1, prev: null };
  assert.strictEqual(P.whenText(st), 'since 2026-11-19'); assert.strictEqual(P.holdText(st), 'Still running');
  assert.strictEqual(P.whenText(Object.assign({}, st, { ongoing: false })), '2026-11-19 to 2026-12-16');
  assert.strictEqual(P.whenText({ key: 'week_steps', day: '2026-12-13', start: '2026-12-07' }), '2026-12-07 to 2026-12-13');
  assert.strictEqual(P.whenText({ key: 'workout_long', day: '2026-02-12', activity: 'Cycling' }), '2026-02-12 · Cycling');
  i18n.setLang('de'); assert.strictEqual(P.whenText({ key: 'workout_long', day: '2026-02-12', activity: 'Cycling' }), '12.02.2026 · Radfahren'); assert.strictEqual(P.holdText(rec), 'Hält seit 2 Tagen');
  assert.ok(!/Neu|NEU/.test(P.ariaFor(Object.assign({}, rec, { isNew: false }))));
  const w = P.ariaFor({ key: 'weight_low', unit: 'kg', dec: 1, value: 79.7, day: '2026-12-16', holdDays: 1, neutral: true, isNew: false, prev: null });
  assert.ok(!/Held|Hält|Before|Vorher/.test(w), 'weight: no holding, no comparison: ' + w);
  i18n.setLang('en');
});
test('today line: only when a record fell in the last 7 days and there is enough data', () => {
  i18n.setLang('en');
  const r = (k, day, v, u, isNew) => ({ key: k, unit: u, dec: 0, value: v, day, isNew });
  const d = { ready: true, records: [r('steps_day', '2026-12-13', 24180, 'steps', true), r('rhr_low', '2026-12-15', 48, 'bpm', true), r('hrv_high', '2026-11-30', 66, 'ms', false)] };
  assert.strictEqual(P.todayLine(d), 'Resting heart rate: 48 bpm +1 more');
  d.records[0].isNew = false; assert.strictEqual(P.todayLine(d), 'Resting heart rate: 48 bpm');
  d.records[1].isNew = false; assert.strictEqual(P.todayLine(d), '');
  assert.strictEqual(P.todayLine({ ready: false, records: [r('steps_day', '2026-12-13', 1, 'steps', true)] }), '', 'not ready: no card');
  assert.strictEqual(P.todayLine({ ready: true, records: [] }), '');
  assert.strictEqual(P.newOnes({ records: [r('a', '2026-12-10', 1, 'x', true), r('b', '2026-12-12', 1, 'x', true)] })[0].key, 'b', 'newest first');
  i18n.setLang('it'); assert.strictEqual(P.todayLine({ ready: true, records: [r('rhr_low', '2026-12-15', 48, 'bpm', true)] }), 'Frequenza a riposo: 48 bpm'); i18n.setLang('en');
  assert.strictEqual(P.missingText({ missing: ['hrv_high', 'weight_low'] }), 'No data yet for: HRV, Lowest weight'); assert.strictEqual(P.missingText({ missing: [] }), '');
});
test('milestones: thresholds, left, forecast wording, comparisons', () => {
  i18n.setLang('en');
  assert.strictEqual(P.thrText('steps', 2500000), '2.5M'); assert.strictEqual(P.thrText('steps', 10000000), '10M'); assert.strictEqual(P.thrText('km', 1184, 'berlin_rome'), 'Berlin to Rome (about 1,184 km)'); assert.strictEqual(P.thrText('km', 500), '500 km');
  assert.strictEqual(P.thrText('workouts', 1000), '1,000'); i18n.setLang('de'); assert.strictEqual(P.thrText('steps', 2500000), '2,5 Mio.'); i18n.setLang('en');
  assert.strictEqual(P.leftText({ key: 'steps', unit: 'steps', next: { remaining: 1415158 } }), '1,415,158 steps to go'); assert.strictEqual(P.leftText({ key: 'km', unit: 'km', next: { remaining: 3670.2 } }), '3,670.2 km to go');
  assert.strictEqual(P.leftText({ key: 'workouts', unit: 'workouts', next: { remaining: 1 } }), '1 workout to go');
  assert.strictEqual(P.etaText(1), 'in about 1 day'); assert.strictEqual(P.etaText(45), 'in about 45 days'); assert.strictEqual(P.etaText(152), 'in about 5 months'); assert.strictEqual(P.etaText(400), 'in about 13 months');
  assert.strictEqual(P.etaText(1500), 'in about 4.1 years'); assert.strictEqual(P.etaText(3650), 'in about 10 years'); assert.strictEqual(P.etaText(null), '');
  assert.strictEqual(P.cmpText({ key: 'marathon', ratio: 150.01 }), '150 marathons'); assert.strictEqual(P.cmpText({ key: 'berlin_rome', ratio: 5.34 }), '5.3 times from Berlin to Rome');
  assert.strictEqual(P.cmpText({ key: 'earth', ratio: 0.157 }), '15 % of the way around the Earth'); assert.strictEqual(P.cmpText({ key: 'marathon', ratio: 0.5 }), '50 % of a marathon');
  i18n.setLang('it'); assert.strictEqual(P.cmpText({ key: 'london_moscow', ratio: 2.54 }), '2,5 volte da Londra a Mosca'); i18n.setLang('en');
});
test('staircase layout: steps hold their value, last point at the right, equal values and a single record', () => {
  const hist = [{ day: '2026-01-01', value: 10 }, { day: '2026-03-01', value: 20 }, { day: '2026-12-01', value: 30 }];
  const L = P.stairLayout(hist, '2026-12-17', 360, 170, { l: 10, r: 14, t: 14, b: 26 });
  assert.strictEqual(L.pts.length, 3); assert.strictEqual(L.pts[0].x, 10); assert.ok(L.pts[2].x < L.xEnd && L.xEnd <= 346 + 0.1, 'ends at today inside the frame');
  assert.ok(L.pts[0].y > L.pts[1].y && L.pts[1].y > L.pts[2].y, 'higher value, higher on screen'); assert.strictEqual(L.pts[2].y, 14); assert.strictEqual(L.pts[0].y, 144);
  assert.ok(/^M10 144H[\d.]+V[\d.]+H[\d.]+V14H[\d.]+$/.test(L.d), L.d);
  const dn = P.stairLayout([{ day: '2026-01-01', value: 60 }, { day: '2026-02-01', value: 50 }], '2026-12-17', 360, 170, { l: 10, r: 14, t: 14, b: 26 }); assert.ok(dn.pts[1].y > dn.pts[0].y, 'a falling record goes down');
  const one = P.stairLayout([{ day: '2026-12-17', value: 5 }], '2026-12-17', 360, 170, { l: 10, r: 14, t: 14, b: 26 }); assert.ok(one && isFinite(one.pts[0].y) && isFinite(one.xEnd));
  assert.strictEqual(P.stairLayout([], '2026-12-17', 360, 170, { l: 0, r: 0, t: 0, b: 0 }), null);
});
test('sparkline layout: months without value break the line, last dot marked, nothing without data', () => {
  const sp = [8, 9, null, 7, 10, null, null, 12].map((v, i) => ({ m: '2026-0' + (i + 1), v }));
  const L = P.sparkLayout(sp, 120, 30, 4);
  assert.strictEqual(L.segs.length, 2, 'two segments: 8-9 and 7-10; 12 stands alone'); assert.strictEqual(L.dots.length, 5); assert.ok(L.dots[4].last && !L.dots[3].last);
  assert.ok(L.dots[4].y < L.dots[0].y, 'the highest value is the highest point');
  assert.strictEqual(P.sparkLayout([{ m: 'a', v: null }, { m: 'b', v: null }], 120, 30, 4), null); assert.strictEqual(P.sparkLayout([], 120, 30, 4), null);
  const flat = P.sparkLayout([{ m: 'a', v: 5 }, { m: 'b', v: 5 }], 120, 30, 4); assert.ok(flat.dots.every((d) => isFinite(d.y)));
});
test('sparkle pieces: deterministic, bounded, a few colours', () => {
  const a = P.confetti('steps_day', 12), b = P.confetti('steps_day', 12), c = P.confetti('rhr_low', 12);
  assert.deepStrictEqual(a, b); assert.notDeepStrictEqual(a, c); assert.strictEqual(a.length, 12);
  a.forEach((p) => { assert.ok(Math.abs(p.dx) <= 50 && Math.abs(p.dy) <= 50 && p.c >= 0 && p.c <= 3 && p.w >= 4 && p.w <= 6 && p.delay >= 0 && p.delay <= 180); });
});
test('records: 13 keys with icon and colour; demo answer words through the pure functions without holes', () => {
  assert.strictEqual(P.KEYS.length, 13); assert.strictEqual(new Set(P.KEYS).size, 13);
  P.KEYS.forEach((k) => { assert.ok(P.META[k] && /^#[0-9a-f]{6}$/.test(P.META[k].c) && P.META[k].d.length > 10, k); });
  if (!fs.existsSync(demoFile)) { return; }
  const demo = JSON.parse(fs.readFileSync(demoFile, 'utf8'));
  assert.deepStrictEqual(demo.full.records.map((r) => r.key), P.KEYS);
  LANGS.forEach((l) => {
    i18n.setLang(l);
    ['full', 'short', 'quiet', 'empty'].forEach((v) => {
      const d = demo[v];
      d.records.forEach((r) => { [P.ariaFor(r), P.whenText(r), P.holdText(r), P.prevText(r), P.gainText(r), P.ruleText(r.key, d.stepGoal), P.recValue(r)].forEach((s) => assert.ok(!/\{|undefined|NaN|null/.test(s), l + ' ' + r.key + ' ' + s));
        r.history.forEach((h) => assert.ok(!/NaN/.test(P.recValue(r, h.value)))); });
      d.milestones.forEach((m) => { [P.totalText(m), m.next ? P.leftText(m) : '', m.next ? P.etaText(m.next.etaDays) : '', m.next ? P.thrText(m.key, m.next.threshold, m.next.ref) : ''].concat((m.comparisons || []).map(P.cmpText)).concat(m.reached.map((x) => P.thrText(m.key, x.threshold, x.ref)))
        .forEach((s) => assert.ok(!/\{|undefined|NaN/.test(s), l + ' ' + m.key + ' ' + s)); });
      assert.ok(!/\{|undefined/.test(P.todayLine(d) + P.missingText(d)));
    });
  });
  i18n.setLang('en');
  assert.strictEqual(P.todayLine(demo.quiet), ''); assert.ok(P.todayLine(demo.full).length > 5); assert.strictEqual(demo.empty.hasData, false);
});
test('the view is wired into the app: route, cleanup, Today card, More card', () => {
  const app = fs.readFileSync(path.join(JS, 'hc-app.js'), 'utf8');
  assert.ok(/hash === 'records'/.test(app) && /HC\.records\.destroy\(\)/.test(app) && /HC\.records\.view\(main, HC\.ui\)/.test(app) && /HC\.records\.todayCard\(HC\.ui\)/.test(app) && /HC\.records\.moreCard\(HC\.ui\)/.test(app));
  const sp = fs.readFileSync(path.join(__dirname, '../../lib/Domain/StandalonePage.php'), 'utf8');
  assert.ok(/'hc-i18n-emergency', 'hc-i18n-records', 'hc-core'/.test(sp) && /'hc-records', 'hc-android'/.test(sp) && /'hc-emergency', 'hc-records'\]/.test(sp));
  assert.ok(/'records#get'|records#get/.test(fs.readFileSync(path.join(__dirname, '../../appinfo/routes.php'), 'utf8')));
  assert.ok(/records\.test\.js/.test(fs.readFileSync(path.join(__dirname, '../../bin/pack.sh'), 'utf8')));
});
test('safety: no innerHTML/eval, only GET /api/records, no AI call, no storage, no timers left', () => {
  const src = fs.readFileSync(path.join(JS, 'hc-records.js'), 'utf8');
  assert.ok(!/innerHTML|outerHTML|insertAdjacentHTML|eval\(|new Function/.test(src));
  const urls = [...src.matchAll(/'(\/api\/[^']*)'/g)].map((x) => x[1]); assert.deepStrictEqual(urls, ['/api/records']);
  assert.ok(!/HC\.api\('(POST|PUT|DELETE)'/.test(src) && !/\/api\/(ai|ask|agent|chat|webhook)/.test(src));
  assert.ok(!/localStorage|sessionStorage|indexedDB|document\.cookie|HC\.store|Math\.random|setInterval|requestAnimationFrame/.test(src), 'nothing is kept in the browser, the sparkle is pure CSS');
  assert.ok(/removeEventListener\('keydown'/.test(src) && /R\.destroy/.test(src));
  assert.ok(/aria-valuenow/.test(src) && /role: 'progressbar'/.test(src) && /type: 'button'/.test(src) && /role: 'img'/.test(src));
  assert.ok(/R\.cache/.test(src) && /60000/.test(src), 'one request is shared by the Today card and the view for a minute');
});
test('css: dark mode through tokens, phone layout, reduced motion, one-shot sparkle, no colour-only signal', () => {
  const css = fs.readFileSync(CSS, 'utf8');
  assert.ok(/prefers-reduced-motion: reduce/.test(css)); const rm = css.slice(css.indexOf('prefers-reduced-motion: reduce'));
  assert.ok(/\.hc-rc-confetti, \.hc-rc-cf \{ display: none/.test(rm) && /\.hc-rc-medal\.is-new::after[^}]*display: none; animation: none/.test(rm), 'sparkle and shine are switched off');
  assert.ok(/max-width: 420px/.test(css) && /minmax\(140px, 1fr\)/.test(css), 'two columns on a 375 px phone');
  [...css.matchAll(/animation:[^;]*;/g)].forEach((m) => assert.ok(/ 1 both/.test(m[0]) || /animation: none/.test(m[0]), 'every animation runs once: ' + m[0]));
  assert.ok(!/#[0-9a-fA-F]{3,6}\b[^;{}]*;\s*\/\*\s*text/.test(css));
  const hardText = [...css.matchAll(/(?:^|[\s;{])color:\s*(#[0-9a-fA-F]{3,8})/g)].map((m) => m[1].toLowerCase()); assert.deepStrictEqual(hardText, [], 'no fixed text colours: text uses tokens or --rc-ink');
  assert.ok(/--rc-ink: #3b2a00/.test(css) && /background: var\(--rc-gold\); color: var\(--rc-ink\)/.test(css), 'dark ink on the gold badge');
  assert.ok(/var\(--card\)/.test(css) && /var\(--fg\)/.test(css) && /var\(--mu\)/.test(css), 'tokens of hc.css');
  const lum = (hex) => { const c = [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16) / 255).map((v) => v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4)); return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2]; };
  const ratio = (a, b) => { const x = lum(a), y = lum(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); };
  assert.ok(ratio('#3b2a00', '#f5c542') >= 7, 'badge text on gold: ' + ratio('#3b2a00', '#f5c542')); assert.ok(ratio('#3b2a00', '#e0a21f') >= 4.5, 'icon ink on the darker gold');
});
console.log((failed ? 'FAILED ' + failed + ' of ' : 'OK: ') + n + ' tests');
process.exit(failed ? 1 : 0);
