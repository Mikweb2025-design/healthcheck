/* Node tests for the pure frontend logic: node tests/frontend/run.js */
'use strict';
const fs = require('fs'), path = require('path'), assert = require('assert');
global.self = global;
const i18n = require('../../js/hc-i18n.js'), core = require('../../js/hc-core.js'), charts = require('../../js/hc-charts.js');
let n = 0, failed = 0;
function test(name, fn) { n++; try { fn(); } catch (e) { failed++; console.log('FAIL ' + name + '\n  ' + (e && e.message)); } }
const JS = path.join(__dirname, '../../js');
const app = ['hc-app.js', 'hc-charts.js', 'hc-android.js', 'hc-ha.js', 'hc-lab.js', 'hc-blood.js', 'hc-meds.js', 'hc-moon.js', 'hc-impact.js', 'hc-load.js', 'hc-body.js'].map((f) => fs.readFileSync(path.join(JS, f), 'utf8')).join('\n');

const LANGS = ['de', 'it', 'es'];
// later feature files add their own strings to the same dictionary: they must carry every language too
['hc-i18n-090.js', 'hc-i18n-091.js', 'hc-i18n-body.js', 'hc-i18n-prevent.js', 'hc-i18n-records.js', 'hc-i18n-brief.js', 'hc-i18n-turns.js', 'hc-i18n-challenge.js', 'hc-i18n-clock.js', 'hc-i18n-echo.js', 'hc-i18n-experiment.js', 'hc-i18n-ripple.js', 'hc-i18n-stars.js'].forEach((f) => { if (fs.existsSync(path.join(JS, f))) { require(path.join(JS, f)); } });
test('i18n: de/en/it/es have the same keys', () => {
  const k = (l) => Object.keys(i18n.dict[l]).sort();
  LANGS.forEach((l) => assert.deepStrictEqual(k(l), k('en'), l));
});
test('i18n: placeholders consistent, no empty texts', () => {
  Object.keys(i18n.dict.en).forEach((key) => {
    const ph = (s) => (s.match(/\{\w+\}/g) || []).sort().join();
    LANGS.forEach((l) => { assert.ok(i18n.dict[l][key], l + ':' + key); assert.strictEqual(ph(i18n.dict[l][key]), ph(i18n.dict.en[key]), l + ' placeholders ' + key); });
  });
});
test('i18n: every literal key used in the code exists', () => {
  const used = new Set(); const re = /\bt\('([a-z0-9_]+)'(?!\s*\+)/g; let m;
  while ((m = re.exec(app))) { used.add(m[1]); }
  const missing = [...used].filter((k) => i18n.dict.en[k] === undefined);
  assert.deepStrictEqual(missing, []);
});
test('i18n: dynamic key families complete', () => {
  const fam = { tab_: ['today', 'trends', 'lab', 'blood', 'agent', 'ask', 'more', 'body'], ring_: ['sleep', 'recovery', 'movement'], ring_how_: ['sleep', 'recovery', 'movement'], ring_none_: ['sleep', 'recovery', 'movement'],
    part_: ['duration', 'deep', 'rem', 'awake', 'rhr', 'spo2', 'hrv', 'steps', 'kcal'], warn_: ['rhr_up', 'spo2_drop', 'deep_drop', 'sleep_short', 'steps_drop', 'weight_change', 'bp_up', 'glucose_up'],
    stage_: ['deep', 'core', 'rem', 'awake', 'other', 'asleep'],
    bpc_: ['optimal', 'normal', 'high_normal', 'grade1', 'grade2', 'grade3'], glc_: ['low', 'normal', 'elevated', 'high'], ctx_: ['fasting', 'before_meal', 'after_meal', 'random'],
    sc_: ['overview', 'trends', 'vitals', 'weight', 'sleep', 'report', 'labs'], sh_st_: ['active', 'expired', 'revoked'], sh_bad_: ['scopes', 'until', 'expiry', 'days', 'password'],
    vt_bad_: ['sys', 'dia', 'pulse', 'value', 'day', 'time'], how_android_: [1, 2, 3, 4], plan_: ['train', 'easy', 'rest'], per_: ['week', 'month', 'year'], info_title_: ['week', 'month', 'year'],
    bucket_: ['week', 'month'], c_workouts_: ['week', 'month'], st_: ['ok', 'error', 'running'], how_: [1, 2, 3, 4, 5],
    ba_f_: ['vo2max', 'resting_hr', 'hrv', 'sleep_duration', 'sleep_regularity', 'steps'], radar_lv_: ['none', 'calm', 'watch', 'alert'], radar_txt_: ['calm', 'watch', 'alert'],
    radar_ax_: ['rhr', 'hrv', 'spo2', 'sleep'], radar_d_: ['rhr', 'hrv', 'spo2', 'sleep'],
    import_: ['nothing', 'skipped_failed', 'running', 'error'], err_: ['offline', 'rate_limited', 'ai_not_configured', 'ai_empty', 'not_configured', 'request_failed', 'validation', 'server_error', 'sharing_disabled', 'too_many_shares', 'still_active', 'not_found'] };
  Object.keys(fam).forEach((p) => fam[p].forEach((s) => assert.ok(i18n.dict.en[p + s], p + s)));
  ['months', 'daynames'].forEach((k) => ['de', 'en', 'it', 'es'].forEach((l) => assert.strictEqual(i18n.dict[l][k].split(',').length, k === 'months' ? 12 : 7)));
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
test('i18n: lab, android and analytics key families complete in de/en/it', () => {
  const need = ['habit.clear.better', 'habit.clear.worse', 'habit.likely.better', 'habit.likely.worse', 'habit.unclear.neutral', 'habit.suppressed', 'sleepcoach.need', 'sleepcoach.need.prior',
    'sleepcoach.debt.none', 'sleepcoach.debt.some', 'sleepcoach.debt.high', 'sleepcoach.tonight', 'sleepcoach.tonight.stepped', 'readiness.suggestion.go_hard', 'readiness.suggestion.steady',
    'readiness.suggestion.easy', 'readiness.suggestion.rest', 'trainingload.confidence.low'];
  ['early', 'intermediate', 'late', 'irregular', 'sparse'].forEach((k) => need.push('sleepcoach.chrono.' + k));
  ['low', 'mild', 'moderate', 'high'].forEach((k) => need.push('sleepcoach.sjl.' + k));
  ['regular', 'moderate', 'irregular'].forEach((k) => need.push('sleepcoach.regularity.' + k));
  ['form', 'sleep', 'rhr', 'hrv'].forEach((k) => ['good', 'bad'].forEach((g) => need.push('readiness.driver.' + k + '.' + g)));
  ['elevated', 'high'].forEach((k) => need.push('readiness.driver.acwr.' + k));
  ['sleep', 'deep', 'rem', 'hrv', 'rhr', 'energy', 'steps', 'steps_same_day'].forEach((o) => need.push('habit.outcome.' + o));
  ['alcohol', 'late_caffeine', 'late_meal', 'screen_late', 'stress', 'medication', 'travel', 'illness', 'hard_workout', 'nap', 'sauna_cold', 'none'].forEach((k) => need.push('tag_' + k));
  ['short_history', 'few_workouts', 'few_heart_rate', 'max_hr_default'].forEach((k) => need.push('tl_flag_' + k));
  ['steps', 'distance', 'active_energy', 'flights', 'heart_rate', 'resting_hr', 'hrv', 'spo2', 'vo2max', 'sleep', 'weight', 'body_fat', 'blood_pressure', 'glucose', 'workouts'].forEach((k) => need.push('am_' + k));
  ['unsupported_version', 'invalid_payload', 'bad_json', 'bad_encoding', 'empty', 'too_large', 'too_many_items', 'server_error'].forEach((k) => need.push('and_err_' + k));
  ['train', 'steady', 'easy', 'rest'].forEach((k) => need.push('load_sugg_' + k));
  ['low', 'safe', 'caution', 'high'].forEach((k) => need.push('load_acwr_' + k));
  ['early', 'intermediate', 'late'].forEach((k) => need.push('moon_chrono_' + k));
  ['clear', 'likely', 'unclear'].forEach((k) => need.push('imp_conf_' + k));
  ['better', 'worse', 'neutral'].forEach((k) => need.push('imp_dir_' + k));
  const miss = []; ['de', 'en', 'it', 'es'].forEach((l) => need.forEach((k) => { if (!i18n.dict[l][k]) { miss.push(l + ':' + k); } }));
  assert.deepStrictEqual(miss, []);
});
test('lab adapters: TrainingLoad / SleepCoach output -> widget data', () => {
  global.HC = global.HC || {}; require('../../js/hc-lab.js'); const L = global.HC.lab;
  const ld = { series: [{ day: '2026-12-01', load: 50, ctl: 30, atl: 40, form: -10 }, { day: '2026-12-02', load: 30, ctl: 31, atl: 38, form: -7 }], acwr: { value: 1.6, band: 'high' },
    readiness: { score: 41, suggestion: 'go_hard', confidence: 'medium', drivers: [{ key: 'readiness.driver.acwr.high', impact: -25 }] }, confidence: 'low' };
  const d = L.loadData(ld);
  assert.strictEqual(d.series[0].fitness, 30); assert.strictEqual(d.series[0].fatigue, 40); assert.strictEqual(d.readiness.suggestion, 'train'); assert.strictEqual(d.readiness.drivers[0].key, 'acwr');
  assert.strictEqual(d.acwr.band, 'high'); assert.deepStrictEqual(d.weekly, [{ week: '2026-11-30', load: 80 }]); assert.strictEqual(d.confidence, 'medium');
  assert.strictEqual(L.loadData({ series: [], readiness: null }), null);
  const m = L.moonData({ need: { minutes: 450 }, debt: { minutes: 90 }, tonight: { windowFrom: '23:30', windowTo: '00:00', windDown: '22:45' }, chronotype: { label: 'late', msf: '06:45', msfsc: '06:13' }, socialJetlag: { minutes: 65 }, regularity: { sdMin: 40 } }, { start: '23:10', end: '06:50', durationMin: 440 });
  assert.strictEqual(m.bedtimeWindow.from, '23:30'); assert.strictEqual(m.chronotype.key, 'late'); assert.strictEqual(m.lastNight.durationMin, 440); assert.strictEqual(L.moonData(null), null);
  assert.deepStrictEqual(L.toggle(['none'], 'alcohol'), ['alcohol']); assert.deepStrictEqual(L.toggle(['alcohol', 'stress'], 'none'), ['none']); assert.deepStrictEqual(L.toggle(['alcohol'], 'alcohol'), []);
  i18n.setLang('en');
  assert.strictEqual(L.tagLabel('late_caffeine'), 'Late caffeine'); assert.strictEqual(L.tagLabel('c:Evening yoga'), 'Evening yoga');
  const f = { tag: 'alcohol', outcome: 'sleep', delta: -41.75, nTag: 45, nOther: 104, textKey: 'habit.clear.worse', params: { delta: -41.75, unit: 'min' } };
  assert.ok(/Alcohol|alcohol/.test(L.findingText(f)) && /42 min worse/.test(L.findingText(f)) && /45 vs 104/.test(L.findingText(f)), L.findingText(f));
});
test('qr: pairing URL encodes to a valid matrix, no innerHTML path', () => {
  const QR = require('../../js/hc-qr.js'); const url = 'healthcheck://pair?server=https%3A%2F%2Fcloud.example.org&token=hc_' + 'A'.repeat(45) + '&v=1';
  const q = QR.encode(url, 'M'); assert.ok(q.size >= 41 && q.size <= 57, 'version ' + q.version); assert.strictEqual(q.modules.length, q.size);
  assert.deepStrictEqual(QR.encode(url, 'M').modules, q.modules, 'deterministic'); assert.ok(/<svg/.test(QR.toSvg(q)));
  const sch = QR.schedule(q, 900); assert.ok(sch.length > 300 && sch.every((s) => s[2] >= 0 && s[2] <= 900));
});
test('0.8 blood: status glyphs, marker position, zone, ranges, matchUnit', () => {
  const B = require('../../js/hc-blood.js'); i18n.setLang('en');
  assert.deepStrictEqual([B.statusMeta('in', null).icon, B.statusMeta('slight', 'high').icon, B.statusMeta('out', 'low').icon, B.statusMeta('unknown').icon], ['✓', '▲', '▼▼', '–']);
  assert.strictEqual(B.statusMeta('slight', 'low').key, 'bl_st_slight_low'); assert.strictEqual(B.statusMeta('out', 'high').cls, 'hc-bl-out');
  assert.strictEqual(B.markerPos(85, [55, 115]), 0.5); assert.strictEqual(B.markerPos(500, [55, 115]), 0.98); assert.strictEqual(B.markerPos(-5, [55, 115]), 0.02); assert.strictEqual(B.markerPos(1, null), 0.5);
  assert.deepStrictEqual(B.zone(70, 100, [55, 115]).map((x) => Math.round(x * 100)), [25, 75]); assert.deepStrictEqual(B.zone(null, 130, [0, 195]).map((x) => Math.round(x * 100)), [0, 67]); assert.strictEqual(B.zone(1, 2, null), null);
  assert.strictEqual(B.rangeText(70, 99, 'mg/dL', 0), '70 – 99 mg/dL'); assert.strictEqual(B.rangeText(null, 200, 'mg/dL', 0), 'up to 200 mg/dL'); assert.strictEqual(B.rangeText(40, null, 'mg/dL', 0), 'from 40 mg/dL'); assert.strictEqual(B.rangeText(null, null, 'x'), '');
  assert.strictEqual(B.matchUnit(['mg/dL', 'mmol/L'], 'MMOL/l'), 'mmol/L'); assert.strictEqual(B.matchUnit(['µmol/L'], 'umol/l'), 'µmol/L'); assert.strictEqual(B.matchUnit(['mg/dL'], 'kg'), null);
  const g = B.trendGeometry([{ day: '2026-01-01', value: 10, low: 8, high: 12 }, { day: '2026-03-01', value: 14, low: null, high: null }], 640, 190, { l: 46, r: 14, t: 12, b: 26 });
  assert.ok(g.lo <= 8 && g.hi >= 14 && g.X(0) === 46 && g.X(1) === 626 && g.Y(g.lo) > g.Y(g.hi));
  assert.strictEqual(B.trendGeometry([{ day: '2026-01-01', value: 5 }], 640, 190, { l: 46, r: 14, t: 12, b: 26 }).X(0), 336);
  assert.strictEqual(B.deltaText({ delta: null }), 'First value'); assert.ok(/−16 mg\/dL \(−11\.9 %\) since 2026-05-22 · towards the range/.test(B.deltaText({ delta: { abs: -16, pct: -11.9, dir: 'down', prevDay: '2026-05-22', toward: 'toward' }, decimals: 0, unit: 'mg/dL' })));
  assert.strictEqual(B.fieldError({ data: { fields: ['value:ldl'] } }, [{ key: 'ldl', name: 'LDL cholesterol' }]), 'Check the value of LDL cholesterol.'); assert.strictEqual(B.fieldError({ code: 'server_error' }, []), null);
});
test('0.8 blood: every panel and status has texts, the server catalogue panels match', () => {
  const php = fs.readFileSync(path.join(__dirname, '../../lib/Domain/Labs.php'), 'utf8');
  const panels = /PANELS = \[(.*?)\]/.exec(php)[1].match(/'(\w+)'/g).map((x) => x.replace(/'/g, ''));
  panels.forEach((p) => ['de', 'en', 'it', 'es'].forEach((l) => assert.ok(i18n.dict[l]['bl_panel_' + p], l + ' panel ' + p)));
  ['in', 'slight_low', 'slight_high', 'out_low', 'out_high', 'unknown'].forEach((k) => assert.ok(i18n.dict.en['bl_st_' + k], k));
  [0, 3, 6, 12, 24].forEach((n) => assert.ok(i18n.dict.en[n === 0 ? 'bl_int_0' : 'bl_int_n']));
  const msgs = fs.readFileSync(path.join(__dirname, '../../lib/Domain/Messages.php'), 'utf8');
  panels.forEach((p) => assert.ok(msgs.includes("'lp_" + p + "'"), 'server panel name ' + p));
});
test('0.8 blood: wired into the app (tab, today card, report, share scope, export)', () => {
  assert.ok(/blood: function \(m\) \{ HC\.blood\.view/.test(app) && /todayCard\(ov\.labs/.test(app) && /reportSection\(r\.labs\)/.test(app) && /reportSection\(d\.labs\)/.test(app) && /format=labs/.test(app));
  const sp = fs.readFileSync(path.join(__dirname, '../../lib/Domain/StandalonePage.php'), 'utf8'); assert.ok(sp.includes("'hc-blood'"));
  const routes = fs.readFileSync(path.join(__dirname, '../../appinfo/routes.php'), 'utf8'); ['/api/labs', '/api/labs/reports/{id}', '/api/labs/import', '/api/labs/parse', '/api/bedtime/snooze'].forEach((r) => assert.ok(routes.includes(r), r));
});
test('es: formats (decimal comma, grouping from five digits, dd/mm/yyyy), locale, es_MX', () => {
  i18n.setLang('es');
  assert.strictEqual(core.num(9420, 0), '9420'); assert.strictEqual(core.num(12345, 0), '12.345'); assert.strictEqual(core.num(1234567.5, 1), '1.234.567,5');
  assert.strictEqual(core.num(32.45, 1), '32,5'); assert.strictEqual(core.num(-1234, 0), '-1234');
  assert.strictEqual(core.day('2026-11-18'), '18/11/2026'); assert.strictEqual(core.shortDay('2026-11-18'), '18/11');
  assert.strictEqual(core.signed(-3.2, 1, 'bpm'), '−3,2 bpm'); assert.strictEqual(core.pct(0.9745), '97,5 %');
  assert.strictEqual(i18n.locale(), 'es-ES'); assert.strictEqual(i18n.t('range_d', { n: 30 }), '30 días');
  i18n.setLang('es_MX'); assert.strictEqual(i18n.lang(), 'es'); i18n.setLang('es-AR'); assert.strictEqual(i18n.lang(), 'es');
  i18n.setLang('en'); assert.strictEqual(i18n.locale(), 'en');
});
test('es: admin page texts have the same keys as en, language lists offer Spanish', () => {
  const adm = fs.readFileSync(path.join(JS, 'hc-admin.js'), 'utf8');
  const T = eval('(' + adm.match(/var T = (\{[\s\S]*?\})\[L\];/)[1] + ')');
  const k = (l) => Object.keys(T[l]).sort().join();
  ['de', 'it', 'es'].forEach((l) => assert.strictEqual(k(l), k('en'), 'admin ' + l));
  assert.ok(/es: 'Español'/.test(adm) && /\['de', 'it', 'es'\]/.test(adm));
  assert.ok(/\['es', 'Español'\]/.test(app) && /lang=\(de\|en\|it\|es\)/.test(app) && /\['it', 'de', 'en', 'es'\]/.test(app));
});
test('charts: firstDraw lets a draw-in play once per key, an empty key always animates', () => {
  assert.strictEqual(charts.firstDraw('k:a'), true);
  assert.strictEqual(charts.firstDraw('k:a'), false);
  assert.strictEqual(charts.firstDraw('k:b'), true);
  assert.strictEqual(charts.firstDraw(''), true);
  assert.strictEqual(charts.firstDraw(''), true);
});
test('charts: easeOutCubic is monotonic, clamped and ends exactly at 1 (ring count-up)', () => {
  assert.strictEqual(charts.easeOutCubic(0), 0);
  assert.strictEqual(charts.easeOutCubic(1), 1);
  assert.strictEqual(charts.easeOutCubic(-3), 0);
  assert.strictEqual(charts.easeOutCubic(9), 1);
  let prev = -1;
  for (let p = 0; p <= 1.0001; p += 0.05) { const v = charts.easeOutCubic(p); assert.ok(v >= prev); prev = v; }
  assert.ok(charts.easeOutCubic(0.5) > 0.8);
});
console.log((failed ? 'FAILED: ' : 'OK: ') + n + ' tests, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
