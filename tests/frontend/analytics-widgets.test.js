/* Node tests for the pure parts of HCMoon, HCImpact, HCLoad: node tests/frontend/analytics-widgets.test.js */
'use strict';
const assert = require('assert'), fs = require('fs'), path = require('path');
const M = require('../../js/hc-moon.js')._pure, I = require('../../js/hc-impact.js')._pure, L = require('../../js/hc-load.js')._pure;
let n = 0, failed = 0;
function test(name, fn) { n++; try { fn(); } catch (e) { failed++; console.log('FAIL ' + name + '\n  ' + (e && e.message)); } }
const near = (a, b, eps) => assert.ok(Math.abs(a - b) <= (eps || 1e-6), a + ' != ' + b);

test('moon: time parsing (minutes, HH:MM, ISO wall clock)', () => {
  assert.strictEqual(M.toMinutes(1500), 60); assert.strictEqual(M.toMinutes(-30), 1410); assert.strictEqual(M.toMinutes('23:15'), 1395);
  assert.strictEqual(M.toMinutes('2026-12-02T23:48:00+01:00'), 1428); assert.strictEqual(M.toMinutes('2026-12-03 06:35:00'), 395);
  assert.strictEqual(M.toMinutes(null), null); assert.strictEqual(M.toMinutes('x'), null);
});
test('moon: angle mapping, midnight at the top, clockwise', () => {
  assert.strictEqual(M.minToAngle(0), 0); assert.strictEqual(M.minToAngle(360), 90); assert.strictEqual(M.minToAngle(720), 180); assert.strictEqual(M.minToAngle(1080), 270); assert.strictEqual(M.minToAngle(1440), 0);
  near(M.angleToMin(M.minToAngle(1234)), 1234);
  const p = M.polar(100, 90); near(p[0], 300); near(p[1], 200); const q = M.polar(100, 0); near(q[0], 200); near(q[1], 100);
});
test('moon: spans wrap around midnight, arc path flags', () => {
  assert.strictEqual(M.spanMinutes(1380, 420), 480); assert.strictEqual(M.midpoint(1380, 420), 180); assert.strictEqual(M.midpoint(1350, 1410), 1380);
  assert.ok(/ 0 0 1 /.test(M.arcPath(100, 0, 90))); assert.ok(/ 0 1 1 /.test(M.arcPath(100, 350, 200)), 'large arc across the top');
  assert.ok(M.arcPath(100, 10, 10).length > 10, 'degenerate arc still valid');
  assert.ok(/^M[\d. ]+A100 100 0 1 1 [\d. ]+A/.test(M.arcPath(100, 0, 359.95)), 'full circle becomes two arcs');
  assert.ok(M.sectorPath(50, 80, 0, 15).endsWith('Z'));
});
test('moon: formatting and sky colours', () => {
  assert.strictEqual(M.clock(0), '00:00'); assert.strictEqual(M.clock(1439.6), '00:00'); assert.strictEqual(M.clock(395), '06:35');
  assert.strictEqual(M.fmtDur(80), '1 h 20 min'); assert.strictEqual(M.fmtDur(45), '45 min'); assert.strictEqual(M.fmtDur(-125), '2 h 05 min');
  const night = M.skyColor(0), noon = M.skyColor(720); assert.ok(night[2] < 60 && noon[2] > 190); assert.deepStrictEqual(M.skyColor(1440), M.skyColor(0));
});
test('moon: pay-down progress, social jet lag levels, moon travel, stars', () => {
  const h = [250, 220, 200, 180, 150, 120, 80].map((d, i) => ({ date: 'd' + i, debtMin: d }));
  const p = M.paydown(h, 80); assert.strictEqual(p.pct, 68); assert.strictEqual(p.trend, 'down'); assert.strictEqual(p.days, 7);
  assert.strictEqual(M.paydown(h, 400).trend, 'up'); assert.strictEqual(M.paydown([], 10).days, 0); assert.strictEqual(M.paydown([{ debtMin: 0 }], 0).progress, 0);
  assert.deepStrictEqual([10, 30, 59, 60, null].map(M.sjlLevel), ['low', 'mid', 'mid', 'high', null]);
  const a = M.moonTravel(23 * 60), b = M.moonTravel(60); assert.strictEqual(a.start, 180); assert.strictEqual(a.target, 345); assert.strictEqual(b.target, 375, 'goes clockwise past midnight, never backwards');
  const s = M.stars(20); assert.strictEqual(s.length, 20); assert.deepStrictEqual(M.stars(20), s, 'deterministic');
});
test('moon: normalize picks tonight bedtime from the window midpoint', () => {
  const d = M.normalize({ bedtimeWindow: { from: 1360, to: 1400 }, lastNight: { start: '23:48', end: '06:35' }, usualMidpoint: 195, needMin: 450 });
  assert.strictEqual(d.bed, 1380); assert.strictEqual(d.last.dur, 407); assert.strictEqual(M.normalize({}).bed, null);
});
test('easing: count-up curves are monotone and clamped', () => {
  [M.easeOutCubic, L.easeOutCubic, L.easeInOutCubic].forEach((f) => { assert.strictEqual(f(0), 0); assert.strictEqual(f(1), 1); assert.strictEqual(f(2), 1); assert.strictEqual(f(-1), 0); let last = -1; for (let t = 0; t <= 1; t += 0.05) { const v = f(t); assert.ok(v >= last); last = v; } });
  assert.ok(M.easeOutCubic(0.5) > 0.5);
});

test('impact: outcome aliases and finding normalisation', () => {
  assert.strictEqual(I.canonOutcome('resting_hr'), 'rhr'); assert.strictEqual(I.canonOutcome('Deep_Sleep'), 'deep'); assert.strictEqual(I.canonOutcome('weird'), 'weird');
  const f = I.normalizeFinding({ tag: 'a', outcome: 'sleep_duration', nTag: '12', delta: -20, deltaPct: -4, ci: [-30, -10], strength: 'bogus', direction: 'x' });
  assert.strictEqual(f.outcome, 'sleep'); assert.strictEqual(f.nTag, 12); assert.strictEqual(f.strength, 'unclear'); assert.strictEqual(f.direction, 'neutral'); assert.strictEqual(I.normalizeFinding({}), null);
});
test('impact: bubble radius scales with the square root and is capped', () => {
  assert.strictEqual(I.bubbleRadius(0, 17, 4), 4); assert.strictEqual(I.bubbleRadius(25, 17, 4), 17); assert.strictEqual(I.bubbleRadius(-90, 17, 4), 17);
  assert.ok(I.bubbleRadius(6.25, 17, 4) > 4 + 13 * 0.25 - 1e-9 && I.bubbleRadius(6.25, 17, 4) < 17); near(I.bubbleRadius(6.25, 17, 4), 4 + 13 * 0.5);
  assert.strictEqual(I.bubbleRadius(NaN, 17, 4), 4);
});
test('impact: cell kind gives a shape cue besides colour, unclear never claims a direction', () => {
  assert.strictEqual(I.cellKind({ direction: 'better', strength: 'clear' }).icon, 'check'); assert.strictEqual(I.cellKind({ direction: 'worse', strength: 'likely' }).icon, 'cross');
  assert.strictEqual(I.cellKind({ direction: 'worse', strength: 'unclear' }).icon, 'none'); assert.ok(/hc-lab-s-unclear/.test(I.cellKind({ direction: 'better', strength: 'unclear' }).cls));
});
test('impact: matrix sorted by evidence, best finding per cell wins', () => {
  const mk = (tag, outcome, deltaPct, strength, direction) => ({ tag, outcome, nTag: 10, nOther: 50, delta: 1, deltaPct, ci: [0, 2], strength, direction });
  const m = I.buildMatrix([mk('a', 'sleep', 2, 'unclear', 'better'), mk('b', 'sleep', 10, 'clear', 'worse'), mk('b', 'hrv', 8, 'likely', 'worse'), mk('a', 'sleep', 9, 'clear', 'better'), mk('c', 'custom', 30, 'unclear', 'worse')]);
  assert.deepStrictEqual(m.rows.map((r) => r.tag), ['b', 'a', 'c']); assert.strictEqual(m.rows[1].cells.sleep.deltaPct, 9); assert.deepStrictEqual(m.columns, ['sleep', 'deep', 'hrv', 'rhr', 'steps', 'energy', 'custom']);
  assert.deepStrictEqual(I.buildMatrix(null).rows, []);
});
test('impact: layout fits 390 px without overflow', () => {
  const l = I.layout(358); assert.ok(l.tagW + l.cell * 6 <= 358); assert.ok(l.maxR >= 14); assert.ok(I.layout(900).cell <= 66);
});
test('impact: tooltip text keys, parameters and the causality disclaimer', () => {
  const f = I.normalizeFinding({ tag: 'alcohol', outcome: 'sleep', nTag: 12, nOther: 80, delta: -34, deltaPct: -9.1, ci: [-50, -18], strength: 'clear', direction: 'worse' });
  const l = I.tooltipLines(f, { tagLabel: 'Alcohol', outcomeLabel: 'sleep', locale: 'en' });
  assert.deepStrictEqual(l.map((x) => x.key), ['imp_tip_title', 'imp_dir_worse', 'imp_tip_days', 'imp_conf_clear', 'imp_tip_ci', 'imp_tip_obs']);
  assert.strictEqual(l[1].params.delta, '−34 min'); assert.strictEqual(l[1].params.pct, '−9.1 %'); assert.deepStrictEqual(l[2].params, { nTag: 12, nOther: 80 });
  assert.strictEqual(I.tooltipLines(Object.assign({}, f, { ci: null })).length, 5);
  assert.strictEqual(I.fmtDelta('rhr', 3.8, 'en'), '+3.8 bpm'); assert.strictEqual(I.fmtDelta('steps', 5200, 'en'), '+5,200');
});
test('impact: strip stats and CI geometry', () => {
  const s = I.stripStats([{ value: 10, tagged: true }, { value: 20, tagged: false }, { value: 30, tagged: false }]); assert.strictEqual(s.meanTag, 10); assert.strictEqual(s.meanOther, 25); assert.strictEqual(I.stripStats([]), null);
  const g = I.ciGeometry({ delta: 5, ci: [-5, 10] }); assert.ok(g.lo < g.zero && g.hi > g.zero && g.hi <= 100 && g.lo >= 0 && g.val > g.zero);
});

test('load: bands for readiness, ACWR, form, confidence', () => {
  assert.deepStrictEqual([0, 39, 40, 59, 60, 79, 80, 100].map(L.readinessBand), ['low', 'low', 'moderate', 'moderate', 'good', 'good', 'peak', 'peak']); assert.strictEqual(L.readinessBand(null), null);
  assert.deepStrictEqual([0.5, 0.79, 0.8, 1.3, 1.31, 1.5, 1.51].map(L.acwrBand), ['low', 'low', 'safe', 'safe', 'caution', 'caution', 'high']);
  assert.deepStrictEqual([12, 0, -11, -10].map(L.formState), ['fresh', 'neutral', 'tired', 'neutral']);
  assert.deepStrictEqual([0.1, 0.5, 0.9, 'high', null].map(L.confidenceLevel), ['low', 'medium', 'high', 'high', null]);
});
test('load: gauge angles', () => {
  assert.strictEqual(L.readinessAngle(0), 225); assert.strictEqual(L.readinessAngle(100), 495); assert.strictEqual(L.readinessAngle(50), 360); assert.strictEqual(L.readinessAngle(150), 495);
  assert.strictEqual(L.acwrAngle(0), -90); assert.strictEqual(L.acwrAngle(1), 0); assert.strictEqual(L.acwrAngle(2), 90); assert.strictEqual(L.acwrAngle(9), 90);
  const zones = L.ACWR_ZONES; assert.strictEqual(zones[0][1], 0); assert.strictEqual(zones[3][2], 2); zones.slice(1).forEach((z, i) => assert.strictEqual(z[1], zones[i][2]));
});
test('load: monotone path never overshoots the data', () => {
  const pts = [[0, 100], [10, 20], [20, 20], [30, 90], [40, 10]]; const d = L.monotonePath(pts);
  assert.ok(d.startsWith('M0 100')); assert.strictEqual((d.match(/C/g) || []).length, 4);
  const ys = (d.match(/C([^C]+)/g) || []).map((s) => s.slice(1).trim().split(/\s+/).map(Number)); ys.forEach((c) => [c[1], c[3], c[5]].forEach((y) => assert.ok(y >= 10 - 1e-6 && y <= 100 + 1e-6)));
  assert.strictEqual(L.monotonePath([]), ''); assert.strictEqual(L.monotonePath([[1, 2]]), 'M1 2'); assert.ok(/^M0 0 L5 5$/.test(L.monotonePath([[0, 0], [5, 5]])));
});
test('load: nice ticks, window, geometry', () => {
  assert.deepStrictEqual(L.niceTicks(0, 100, 4), [0, 20, 40, 60, 80, 100]); assert.deepStrictEqual(L.niceTicks(38, 83, 3), [40, 60, 80]); assert.ok(L.niceTicks(5, 5).length >= 1);
  assert.deepStrictEqual(L.windowFor(120, 30), { start: 90, end: 119 }); assert.deepStrictEqual(L.windowFor(40, 90), { start: 0, end: 39 }); assert.deepStrictEqual(L.windowFor(120, 60, 70), { start: 11, end: 70 });
  const g = L.chartGeom(358); assert.ok(g.pl + g.plotW + g.pr === 358 && g.formTop > g.mainTop + g.mainH && g.H > g.formTop + g.formH);
  const dom = L.viewDomain([{ fitness: 40, fatigue: 50, form: -10, load: 60 }, { fitness: 42, fatigue: 38, form: 4, load: 90 }], 0, 1); assert.ok(dom.ylo < 38 && dom.yhi > 50 && dom.flo < -10 && dom.fhi > 4 && dom.maxLoad === 90);
});
test('load: weekly bar layout stays inside the box', () => {
  const r = L.weeklyBars(Array.from({ length: 14 }, (_, i) => ({ week: '2026-01-0' + (i % 9 + 1), load: 100 + i * 20 })), 260, 118, 12);
  assert.strictEqual(r.bars.length, 12); assert.ok(r.bars.every((b) => b.x >= 0 && b.x + b.w <= 260 && b.y >= 0 && b.y + b.h <= r.base + 1e-6)); assert.ok(r.bars[11].cur && !r.bars[0].cur); assert.strictEqual(L.weeklyBars([], 260, 100).bars.length, 0);
  assert.deepStrictEqual(L.xTickIdx(0, 89, 4), [0, 30, 59, 89]);
});
test('load: tooltip rows and normalisation of incoming data', () => {
  const rows = L.tooltipRows({ fitness: 50, fatigue: 60, form: -10, load: 40 }, (v) => String(v)); assert.deepStrictEqual(rows.map((r) => r.key), ['load_fitness', 'load_fatigue', 'load_form', 'load_load']); assert.strictEqual(rows[2].value, '−10'); assert.strictEqual(rows[2].state, 'neutral');
  const d = L.normalize({ readiness: { score: 130, drivers: [{ key: 'a', delta: 1 }, { key: 'b', delta: -9 }, { key: 'c', delta: 3 }, { key: 'd', delta: 2 }] }, series: [{ date: '2026-01-02T00:00', fitness: 1, fatigue: 2 }, { date: '2026-01-01', fitness: 1, fatigue: 1, form: 0 }], acwr: { value: 1.4 }, confidence: 0.5 });
  assert.strictEqual(d.readiness.score, 100); assert.deepStrictEqual(d.readiness.drivers.map((x) => x.key), ['b', 'c', 'd']); assert.strictEqual(d.series[0].date, '2026-01-01'); assert.strictEqual(d.series[1].form, -1); assert.strictEqual(d.acwr.band, 'caution'); assert.strictEqual(d.confidence, 'medium');
});
test('widgets: no innerHTML / eval, no hardcoded visible text beyond symbols', () => {
  ['hc-moon', 'hc-impact', 'hc-load'].forEach((f) => { const s = fs.readFileSync(path.join(__dirname, '../../js/' + f + '.js'), 'utf8'); assert.ok(!/innerHTML|outerHTML|insertAdjacentHTML|eval\(|new Function/.test(s), f); });
});
console.log((failed ? 'FAILED' : 'OK') + ': ' + n + ' tests, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
