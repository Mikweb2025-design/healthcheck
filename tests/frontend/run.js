/* Node tests for the pure frontend logic: node tests/frontend/run.js */
'use strict';
const fs = require('fs'), path = require('path'), assert = require('assert');
global.self = global;
const i18n = require('../../js/hc-i18n.js'), core = require('../../js/hc-core.js'), charts = require('../../js/hc-charts.js');
let n = 0, failed = 0;
function test(name, fn) { n++; try { fn(); } catch (e) { failed++; console.log('FAIL ' + name + '\n  ' + (e && e.message)); } }
const JS = path.join(__dirname, '../../js');
const app = fs.readFileSync(path.join(JS, 'hc-app.js'), 'utf8') + fs.readFileSync(path.join(JS, 'hc-charts.js'), 'utf8');

test('i18n: de/en/it have the same keys', () => {
  const k = (l) => Object.keys(i18n.dict[l]).sort();
  assert.deepStrictEqual(k('de'), k('en')); assert.deepStrictEqual(k('it'), k('en'));
});
test('i18n: placeholders consistent, no empty texts', () => {
  Object.keys(i18n.dict.en).forEach((key) => {
    const ph = (s) => (s.match(/\{\w+\}/g) || []).sort().join();
    ['de', 'it'].forEach((l) => { assert.ok(i18n.dict[l][key], l + ':' + key); assert.strictEqual(ph(i18n.dict[l][key]), ph(i18n.dict.en[key]), l + ' placeholders ' + key); });
  });
});
test('i18n: every literal key used in the code exists', () => {
  const used = new Set(); const re = /\bt\('([a-z0-9_]+)'(?!\s*\+)/g; let m;
  while ((m = re.exec(app))) { used.add(m[1]); }
  const missing = [...used].filter((k) => i18n.dict.en[k] === undefined);
  assert.deepStrictEqual(missing, []);
});
test('i18n: dynamic key families complete', () => {
  const fam = { tab_: ['today', 'trends', 'agent', 'ask', 'more'], ring_: ['sleep', 'recovery', 'movement'], ring_how_: ['sleep', 'recovery', 'movement'], ring_none_: ['sleep', 'recovery', 'movement'],
    part_: ['duration', 'deep', 'rem', 'awake', 'rhr', 'spo2', 'hrv', 'steps', 'kcal'], warn_: ['rhr_up', 'spo2_drop', 'deep_drop', 'sleep_short', 'steps_drop', 'weight_change', 'bp_up', 'glucose_up'],
    stage_: ['deep', 'core', 'rem', 'awake', 'other', 'asleep'],
    bpc_: ['optimal', 'normal', 'high_normal', 'grade1', 'grade2', 'grade3'], glc_: ['low', 'normal', 'elevated', 'high'], ctx_: ['fasting', 'before_meal', 'after_meal', 'random'],
    sc_: ['overview', 'trends', 'vitals', 'weight', 'sleep', 'report'], sh_st_: ['active', 'expired', 'revoked'], sh_bad_: ['scopes', 'until', 'expiry', 'days', 'password'],
    vt_bad_: ['sys', 'dia', 'pulse', 'value', 'day', 'time'], how_android_: [1, 2, 3, 4], plan_: ['train', 'easy', 'rest'], per_: ['week', 'month', 'year'], info_title_: ['week', 'month', 'year'],
    bucket_: ['week', 'month'], c_workouts_: ['week', 'month'], st_: ['ok', 'error', 'running'], how_: [1, 2, 3, 4, 5],
    ba_f_: ['vo2max', 'resting_hr', 'hrv', 'sleep_duration', 'sleep_regularity', 'steps'], radar_lv_: ['none', 'calm', 'watch', 'alert'], radar_txt_: ['calm', 'watch', 'alert'],
    radar_ax_: ['rhr', 'hrv', 'spo2', 'sleep'], radar_d_: ['rhr', 'hrv', 'spo2', 'sleep'],
    import_: ['nothing', 'skipped_failed', 'running', 'error'], err_: ['offline', 'rate_limited', 'ai_not_configured', 'ai_empty', 'not_configured', 'request_failed', 'validation', 'server_error', 'sharing_disabled', 'too_many_shares', 'still_active', 'not_found'] };
  Object.keys(fam).forEach((p) => fam[p].forEach((s) => assert.ok(i18n.dict.en[p + s], p + s)));
  ['months', 'daynames'].forEach((k) => ['de', 'en', 'it'].forEach((l) => assert.strictEqual(i18n.dict[l][k].split(',').length, k === 'months' ? 12 : 7)));
});
test('i18n: placeholders and fallback', () => {
  i18n.setLang('de'); assert.strictEqual(i18n.t('range_d', { n: 30 }), '30 Tage'); assert.strictEqual(i18n.t('nope'), 'nope');
  i18n.setLang('fr'); assert.strictEqual(i18n.lang(), 'en');
});
test('format: numbers, durations, dates', () => {
  i18n.setLang('de');
  assert.strictEqual(core.num(9420, 0), '9.420'); assert.strictEqual(core.num(32.45, 1), '32,5'); assert.strictEqual(core.num(null), '–');
  assert.strictEqual(core.hm(432), '7 h 12'); assert.strictEqual(core.hm(45), '45 min'); assert.strictEqual(core.hm(65, true), '1 h 05 min');
  assert.strictEqual(core.pct(0.9745), '97,5 %'); assert.strictEqual(core.day('2026-11-18'), '18.11.2026');
  assert.strictEqual(core.signed(-3.2, 1, 'bpm'), '−3,2 bpm'); assert.strictEqual(core.signed(0, 0), '±0');
  i18n.setLang('en'); assert.strictEqual(core.num(9420.5, 1), '9,420.5'); assert.strictEqual(core.day('2026-11-18'), '2026-11-18');
});
test('aggregation: weekly / monthly averages', () => {
  const rows = [{ day: '2026-11-16', steps: 1000 }, { day: '2026-11-17', steps: 3000 }, { day: '2026-11-23', steps: 5000 }, { day: '2026-11-24', steps: null }];
  assert.deepStrictEqual(core.series(rows, 'steps', 'week'), [{ x: '2026-11-16', y: 2000, n: 2 }, { x: '2026-11-23', y: 5000, n: 1 }]);
  assert.deepStrictEqual(core.series(rows, 'steps', 'month').map((p) => p.y), [3000]);
  assert.strictEqual(core.series([{ day: '2026-01-01', spo2_avg: 0.97 }], 'spo2_avg', 'day', 100)[0].y, 97);
  assert.strictEqual(core.mondayOf('2026-11-22'), '2026-11-16'); assert.strictEqual(core.bucketFor(90), 'day'); assert.strictEqual(core.bucketFor(365), 'week'); assert.strictEqual(core.bucketFor(4000), 'month');
});
test('platform detection for the install hint', () => {
  assert.strictEqual(core.detect('Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit Version/18.0 Mobile/15E148 Safari/604.1', 'iPhone', 5).safari, true);
  assert.strictEqual(core.detect('Mozilla/5.0 (iPhone) CriOS/120 Safari/604.1', 'iPhone', 5).safari, false);
  assert.strictEqual(core.detect('Mozilla/5.0 (Macintosh)', 'MacIntel', 5).ios, true);
});
test('security: no innerHTML / eval / inline handlers in app code', () => {
  fs.readdirSync(JS).filter((f) => f.endsWith('.js')).forEach((f) => {
    const s = fs.readFileSync(path.join(JS, f), 'utf8');
    assert.ok(!/innerHTML|outerHTML|insertAdjacentHTML|eval\(|new Function/.test(s), f);
  });
});
test('service worker never caches pages or API', () => {
  const sw = fs.readFileSync(path.join(JS, 'hc-sw.js'), 'utf8');
  assert.ok(/req\.mode === 'navigate'/.test(sw) && /\/api\//.test(sw));
  const re = /\/healthcheck\/(js|css|img)\/[^?#]+\.(js|css|png|svg)$/;
  assert.ok(re.test('/apps/healthcheck/js/hc-app.js')); assert.ok(!re.test('/apps/healthcheck/api/overview')); assert.ok(!re.test('/apps/healthcheck/'));
});
test('hypnogram: segments to steps, gaps count as awake, lanes', () => {
  const st = charts.hypnoSteps([[0, 80, 'c'], [80, 90, 'd'], [180, 30, 'r'], [210, 5, 'a'], [215, 20, 's']]);
  assert.deepStrictEqual(st.map((x) => [x.m, x.len, x.code, x.lane]), [[0, 80, 'c', 2], [80, 90, 'd', 3], [170, 10, 'a', 0], [180, 30, 'r', 1], [210, 5, 'a', 0], [215, 20, 's', 2]]);
  assert.deepStrictEqual(charts.hypnoSteps([]), []); assert.deepStrictEqual(charts.hypnoSteps(null), []);
});
test('vitals: categories match the server rules (ESC/ESH, glucose references)', () => {
  const bp = [[119, 79, 'optimal'], [120, 70, 'normal'], [110, 80, 'normal'], [130, 84, 'high_normal'], [140, 85, 'grade1'], [135, 90, 'grade1'], [160, 95, 'grade2'], [150, 110, 'grade3'], [180, 90, 'grade3']];
  bp.forEach(([s, d, c]) => assert.strictEqual(core.bpCategory(s, d), c, s + '/' + d));
  assert.strictEqual(core.glucoseCategory(65, null), 'low'); assert.strictEqual(core.glucoseCategory(92, 'fasting'), 'normal');
  assert.strictEqual(core.glucoseCategory(100, 'fasting'), 'elevated'); assert.strictEqual(core.glucoseCategory(126, 'before_meal'), 'high');
  assert.strictEqual(core.glucoseCategory(140, 'after_meal'), 'elevated'); assert.strictEqual(core.glucoseCategory(150, 'random'), null); assert.strictEqual(core.glucoseCategory(201, ''), 'high');
  const php = fs.readFileSync(path.join(__dirname, '../../lib/Domain/Vitals.php'), 'utf8');
  assert.ok(php.includes("[['grade3', 180, 110], ['grade2', 160, 100], ['grade1', 140, 90], ['high_normal', 130, 85], ['normal', 120, 80]]"), 'same limits on the server');
});
test('share page and share management exist in the app', () => {
  assert.ok(/page === 'share'/.test(app) && /function sharePage/.test(app) && /\/s\/' \+ encodeURIComponent\(token\) \+ '\/data'/.test(app));
  assert.ok(/'\/api\/shares'/.test(app) && /\/revoke'/.test(app));
  assert.ok(/C\.hypnogram\(/.test(app) && /C\.bpRange\(/.test(app) && /'\/api\/measures'/.test(app));
});
test('0.6: body age, radar and year story are wired into the app and the server', () => {
  assert.ok(/bodyAgeCard\(ov\.bodyAge\)/.test(app) && /radarCard\(ov\.radar\)/.test(app) && /'\/api\/wrapped'/.test(app) && /reportExtras\(r\)/.test(app));
  const routes = fs.readFileSync(path.join(__dirname, '../../appinfo/routes.php'), 'utf8');
  assert.ok(routes.includes("'api#wrapped', 'url' => '/api/wrapped'"));
  const radar = fs.readFileSync(path.join(__dirname, '../../lib/Domain/Radar.php'), 'utf8');
  assert.ok(/WATCH = 0\.8;/.test(radar) && /ALERT = 1\.5;/.test(radar), 'the "how" text names the server thresholds');
  assert.ok(i18n.dict.en.radar_how.includes('0.8') && i18n.dict.en.radar_how.includes('1.5'));
});
test('0.6: dial angle is clamped and symmetric', () => {
  assert.strictEqual(charts.dialAngle(0), 0); assert.strictEqual(charts.dialAngle(-5), -45); assert.strictEqual(charts.dialAngle(5), 45);
  assert.strictEqual(charts.dialAngle(-30), -90); assert.strictEqual(charts.dialAngle(30), 90); assert.strictEqual(charts.dialAngle(null), 0);
});
test('0.6: year story slides from a year summary (pure)', () => {
  global.document = { readyState: 'complete', getElementById: () => null };
  require('../../js/hc-app.js');
  const HC = global.HC; i18n.setLang('en');
  const w = { year: 2026, daysWithData: 300, steps: { total: 2700000, avg: 9000, goalDays: 200, goal: 8000, best: { day: '2026-05-01', steps: 25000 }, streak: 12 },
    distance: { km: 1800, marathons: 42.7 }, sleep: { nights: 290, avg: 445, hours: 2150, bedtime: 210, regularity: 28, goalNights: 120, best: null },
    workouts: { count: 0, hours: 0, days: 0, top: [] }, heart: { resting: { start: 58, end: 55, change: -3 }, lowest: null, vo2max: null, hrv: null },
    months: [{ month: 1, steps: 8000, sleep: 440 }, { month: 2, steps: 9500, sleep: 450 }, { month: 3, steps: 9000, sleep: 445 }], bestMonth: { month: 2, steps: 9500 }, topWeekday: 5, kcal: 1, bodyAge: null, radar: { episodes: 0 } };
  const sl = HC.wrappedSlides(w);
  assert.deepStrictEqual(sl.map((x) => x.cls), ['intro', 'steps', 'distance', 'sleep', 'heart', 'months', 'outro'], 'no workout slide without workouts, no body age slide without history');
  assert.ok(sl[1].lines.every((l) => l && !/\{/.test(l)), 'all placeholders filled');
  assert.strictEqual(sl[5].big, 'Feb'); assert.strictEqual(HC.bedClock(210), '23:30'); assert.strictEqual(HC.bedClock(300), '01:00');
});
console.log((failed ? 'FAILED' : 'OK') + ': ' + n + ' tests, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
