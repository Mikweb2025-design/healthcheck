<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Tests\Domain;

use OCA\HealthCheck\Domain\Insights;
use OCA\HealthCheck\Domain\TrainingLoad;
use OCA\HealthCheck\Tests\TestCase;

/** Training load: known TRIMP numbers, ACWR spike, rest week, no-HR data, gaps, readiness. */
class TrainingLoadTest extends TestCase {
	private const END = '2026-11-30';

	/** one run per day for $days days ending at $end, minutes given per day index (0 = oldest) */
	private static function runs(int $days, callable $minutes, string $end = self::END, ?int $avgHr = null): array {
		$w = [];
		for ($i = 0; $i < $days; $i++) {
			$m = $minutes($i);
			if ($m <= 0) {
				continue;
			}
			$d = Insights::addDays($end, -($days - 1 - $i));
			$row = ['start' => $d . ' 18:00', 'durationMin' => $m, 'type' => 'Running'];
			if ($avgHr !== null) {
				$row['avgHr'] = $avgHr;
			}
			$w[] = $row;
		}
		return $w;
	}

	private static function rows(string $end, int $n, array $over = []): array {
		$rows = [];
		for ($i = $n - 1; $i >= 0; $i--) {
			$noise = [0, 1, -1, 2, -2, 1, 0][$i % 7];
			$r = ['day' => Insights::addDays($end, -$i), 'resting_hr' => 55 + $noise, 'hrv' => 50 - 2 * $noise, 'sleep_total' => 470 + 10 * $noise];
			$rows[] = ($over[$i] ?? []) + $r;
		}
		return $rows;
	}

	public function testTrimpKnownValues(): void {
		// HRr = (134 − 50) / (190 − 50) = 0.6 → 60 · 0.6 · 0.64 · e^(1.92·0.6) = 72.91
		$this->assertTrue(abs(TrainingLoad::trimp(60, 0.6) - 72.91) < 0.05);
		$this->assertTrue(abs(TrainingLoad::trimp(60, 0.6, 'f') - 60 * 0.6 * 0.86 * exp(1.67 * 0.6)) < 1e-9);
		$this->assertSame(0.0, TrainingLoad::trimp(60, 0.0));
		$this->assertTrue(abs(TrainingLoad::trimp(10, 5.0) - TrainingLoad::trimp(10, 1.0)) < 1e-9, 'HRr is clamped');
		$r = TrainingLoad::compute([['start' => '2026-11-30 07:00', 'durationMin' => 60, 'type' => 'Running', 'avgHr' => 134]], ['maxHr' => 190, 'restingHr' => 50, 'asOf' => '2026-11-30']);
		$this->assertTrue(abs($r['workouts'][0]['load'] - 72.9) < 0.1);
		$this->assertSame('hr', $r['workouts'][0]['source']);
		$this->assertSame(['value' => 190, 'source' => 'given'], $r['maxHr']);
	}

	public function testMaxHrSources(): void {
		$w = [['start' => '2026-11-30 07:00', 'durationMin' => 30, 'type' => 'run', 'avgHr' => 150, 'maxHr' => 186]];
		$this->assertSame(['value' => 190, 'source' => 'age'], TrainingLoad::compute($w, ['age' => 30])['maxHr'], '220 − 30 beats the lower observed 186');
		$this->assertSame(['value' => 186, 'source' => 'observed'], TrainingLoad::compute($w)['maxHr']);
		$this->assertSame(['value' => 190, 'source' => 'default'], TrainingLoad::compute([['start' => '2026-11-30 07:00', 'durationMin' => 30]])['maxHr']);
		$this->assertContains('max_hr_default', TrainingLoad::compute([['start' => '2026-11-30 07:00', 'durationMin' => 30]])['flags']);
	}

	public function testNoHeartRateUsesTypeAndKcal(): void {
		$r = TrainingLoad::compute([['start' => '2026-11-30 07:00', 'durationMin' => 60, 'type' => 'HKWorkoutActivityTypeRunning']]);
		$this->assertSame('type', $r['workouts'][0]['source']);
		$this->assertTrue(abs($r['workouts'][0]['load'] - TrainingLoad::trimp(60, 0.7)) < 0.1);
		$hard = TrainingLoad::compute([['start' => '2026-11-30 07:00', 'durationMin' => 60, 'type' => 'running', 'activeKcal' => 900]]);
		$easy = TrainingLoad::compute([['start' => '2026-11-30 07:00', 'durationMin' => 60, 'type' => 'running', 'activeKcal' => 400]]);
		$this->assertSame('kcal', $hard['workouts'][0]['source']);
		$this->assertTrue($hard['workouts'][0]['load'] > $r['workouts'][0]['load'] && $easy['workouts'][0]['load'] < $r['workouts'][0]['load']);
		$this->assertContains('few_heart_rate', $r['flags']);
		$this->assertSame('walking', TrainingLoad::normType('HKWorkoutActivityTypeWalking'));
		$this->assertSame('other', TrainingLoad::normType('Curling'));
	}

	public function testSeveralWorkoutsPerDayAndGaps(): void {
		$w = [['start' => '2026-11-29 07:00', 'durationMin' => 30, 'type' => 'run', 'avgHr' => 140],
			['start' => '2026-11-29 19:00', 'durationMin' => 30, 'type' => 'strength', 'avgHr' => 110],
			['start' => '2026-11-26 19:00', 'durationMin' => 40, 'type' => 'run', 'avgHr' => 140, 'maxHr' => 0],
			['start' => 'garbage', 'durationMin' => 40], ['start' => '2026-11-28 10:00', 'durationMin' => 0]];
		$r = TrainingLoad::compute($w, ['maxHr' => 190, 'restingHr' => 50, 'asOf' => '2026-11-30']);
		$this->assertCount(3, $r['workouts']);
		$by = array_column($r['series'], 'load', 'day');
		$this->assertTrue(abs($by['2026-11-29'] - ($r['workouts'][1]['load'] + $r['workouts'][2]['load'])) < 0.2, 'two workouts add up');
		$this->assertSame(0.0, $by['2026-11-27'], 'gap days are zero');
		$this->assertSame(0.0, $by['2026-11-30'], 'as-of day without workout');
		$this->assertSame('low', $r['confidence']);
		$this->assertNull($r['acwr'], 'less than 28 days of history');
		$this->assertContains('short_history', $r['flags']);
	}

	public function testSteadyLoadIsSweetSpot(): void {
		$r = TrainingLoad::compute(self::runs(70, fn ($i) => 45, self::END, 150), ['maxHr' => 190, 'restingHr' => 50, 'asOf' => self::END]);
		$this->assertSame('sweet', $r['acwr']['band']);
		$this->assertTrue($r['acwr']['value'] > 0.95 && $r['acwr']['value'] < 1.05, (string)$r['acwr']['value']);
		$this->assertSame('high', $r['confidence']);
		$load = $r['workouts'][0]['load'];
		$this->assertTrue(abs($r['fitness']['ctl'] - $load) < $load * 0.25, 'CTL approaches the steady load');
		$this->assertTrue(abs($r['fitness']['atl'] - $load) < 0.01 * $load, 'ATL has converged');
		$this->assertTrue($r['fitness']['form'] < 0 && $r['fitness']['form'] > -$load * 0.25, 'CTL still catching up after 70 days: slightly negative form');
		// the same load every day has no spread: monotony hits the cap
		$this->assertSame(10.0, $r['monotony']['value']);
	}

	public function testAcwrSpike(): void {
		// 8 weeks at 40 min, then a week at 160 min
		$r = TrainingLoad::compute(self::runs(63, fn ($i) => $i >= 56 ? 160 : 40, self::END, 150), ['maxHr' => 190, 'restingHr' => 50, 'asOf' => self::END]);
		$this->assertSame('high', $r['acwr']['band']);
		$this->assertTrue($r['acwr']['value'] > 1.5);
		$this->assertTrue($r['fitness']['form'] < -20, 'fatigue far above fitness: ' . $r['fitness']['form']);
		// the series shows the climb
		$s = array_column($r['series'], 'acwr');
		$this->assertTrue(end($s) > $s[count($s) - 8]);
		$this->assertSame(['sweet'], array_values(array_unique([TrainingLoad::compute(self::runs(56, fn ($i) => 40, self::END, 150), ['maxHr' => 190, 'restingHr' => 50])['acwr']['band']])));
	}

	public function testRestWeek(): void {
		$w = self::runs(56, fn ($i) => 60, Insights::addDays(self::END, -7), 150);
		$r = TrainingLoad::compute($w, ['maxHr' => 190, 'restingHr' => 50, 'asOf' => self::END]);
		$this->assertSame('under', $r['acwr']['band']);
		$this->assertTrue($r['acwr']['value'] < 0.5);
		$this->assertTrue($r['fitness']['form'] > 0, 'rested: form is positive');
		$this->assertNull($r['monotony']['value'], 'no load in the week: no monotony');
		$this->assertSame(0.0, $r['monotony']['weekLoad']);
	}

	public function testMonotonyAndStrain(): void {
		// 7 days: 100,100,100,100,100,100,0 → mean 85.71, SD (sample) 37.8
		$loads = [];
		$w = [];
		for ($i = 0; $i < 7; $i++) {
			if ($i < 6) {
				$w[] = ['start' => Insights::addDays('2026-11-24', $i) . ' 18:00', 'durationMin' => 60, 'type' => 'run', 'avgHr' => 134];
			}
		}
		$r = TrainingLoad::compute($w, ['maxHr' => 190, 'restingHr' => 50, 'asOf' => '2026-11-30']);
		$l = 72.9;
		$mean = 6 * $l / 7;
		$sd = sqrt((6 * ($l - $mean) ** 2 + $mean ** 2) / 6);
		$this->assertTrue(abs($r['monotony']['value'] - $mean / $sd) < 0.05, (string)$r['monotony']['value']);
		$this->assertTrue(abs($r['monotony']['strain'] - 6 * $l * $mean / $sd) < 3);
	}

	public function testReadinessGoodAndBad(): void {
		$w = self::runs(60, fn ($i) => $i % 2 === 0 ? 50 : 0, self::END, 140);
		$opts = ['maxHr' => 190, 'restingHr' => 50, 'asOf' => self::END, 'sleepNeedMin' => 480];
		$good = TrainingLoad::compute($w, $opts + ['rows' => self::rows(self::END, 70, [0 => ['sleep_total' => 490, 'resting_hr' => 54, 'hrv' => 52]])]);
		$this->assertTrue($good['readiness']['score'] >= 65, 'score ' . $good['readiness']['score']);
		$this->assertContains($good['readiness']['suggestion'], ['go_hard', 'steady']);
		$this->assertCount(3, $good['readiness']['drivers']);

		$bad = TrainingLoad::compute($w, $opts + ['rows' => self::rows(self::END, 70, [0 => ['sleep_total' => 300, 'resting_hr' => 64, 'hrv' => 30]])]);
		$this->assertTrue($bad['readiness']['score'] < 45, 'score ' . $bad['readiness']['score']);
		$this->assertContains($bad['readiness']['suggestion'], ['easy', 'rest']);
		$keys = array_column($bad['readiness']['drivers'], 'key');
		$this->assertContains('readiness.driver.rhr.bad', $keys);
		$this->assertContains('readiness.driver.hrv.bad', $keys);
		$this->assertContains('readiness.driver.sleep.bad', $keys);
		$this->assertSame('readiness.suggestion.' . $bad['readiness']['suggestion'], $bad['readiness']['suggestionKey']);
		$this->assertTrue($bad['readiness']['drivers'][0]['impact'] < 0);
	}

	public function testReadinessCappedBySpikeAndLowConfidence(): void {
		$w = self::runs(63, fn ($i) => $i >= 56 ? 160 : 40, self::END, 150);
		$rows = self::rows(self::END, 70, [0 => ['sleep_total' => 520, 'hrv' => 58, 'resting_hr' => 52]]);
		$r = TrainingLoad::compute($w, ['maxHr' => 190, 'restingHr' => 50, 'asOf' => self::END, 'rows' => $rows]);
		$this->assertContains($r['readiness']['suggestion'], ['easy', 'rest']);
		$this->assertContains('readiness.driver.acwr.high', array_column($r['readiness']['drivers'], 'key'));
		// new user: never "go hard"
		$n = TrainingLoad::compute(self::runs(3, fn ($i) => 30, self::END, 120), ['maxHr' => 190, 'restingHr' => 50, 'asOf' => self::END, 'rows' => $rows]);
		$this->assertTrue($n['readiness'] === null || $n['readiness']['suggestion'] !== 'go_hard');
		$this->assertSame('low', $n['confidence']);
	}

	public function testEmptyAndNoReadinessData(): void {
		$r = TrainingLoad::compute([], ['asOf' => self::END]);
		$this->assertSame([], $r['workouts']);
		$this->assertNull($r['acwr']);
		$this->assertNull($r['fitness']);
		$this->assertNull($r['readiness']);
		$this->assertSame('low', $r['confidence']);
		// sleep, RHR, HRV only (no workouts) still give a readiness from three parts
		$x = TrainingLoad::compute([], ['asOf' => self::END, 'rows' => self::rows(self::END, 70)]);
		$this->assertTrue($x['readiness'] !== null && $x['readiness']['score'] > 60);
	}

	public function testAppRowAliasesAndUnixTime(): void {
		$ts = (new \DateTimeImmutable('2026-11-29 18:30', new \DateTimeZone('Europe/Berlin')))->getTimestamp();
		$r = TrainingLoad::compute([['start_ts' => $ts, 'duration_min' => 45, 'activity' => 'Cycling', 'hr_avg' => 130, 'kcal' => 400]], ['tz' => 'Europe/Berlin', 'asOf' => '2026-11-29', 'maxHr' => 190, 'restingHr' => 50]);
		$this->assertSame('2026-11-29', $r['workouts'][0]['day']);
		$this->assertSame('cycling', $r['workouts'][0]['type']);
		$this->assertSame('hr', $r['workouts'][0]['source']);
	}
}
