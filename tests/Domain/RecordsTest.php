<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Tests\Domain;

use OCA\HealthCheck\Domain\Insights;
use OCA\HealthCheck\Domain\Records;
use OCA\HealthCheck\Tests\TestCase;

/** Personal bests and milestones from synthetic days (2026-12-17 is a Thursday). */
class RecordsTest extends TestCase {
	private const TODAY = '2026-12-17';

	/** $n consecutive days ending at $last, each with the base values; $set = day => column overrides (null removes the day) */
	private static function rows(string $last, int $n, array $base = [], array $set = []): array {
		$rows = [];
		for ($i = $n - 1; $i >= 0; $i--) {
			$day = Insights::addDays($last, -$i);
			if (array_key_exists($day, $set) && $set[$day] === null) {
				continue;
			}
			$rows[] = ['day' => $day] + ($set[$day] ?? []) + $base;
		}
		return $rows;
	}

	private static function rec(array $r, string $key): ?array {
		foreach ($r['records'] as $x) {
			if ($x['key'] === $key) {
				return $x;
			}
		}
		return null;
	}

	private static function wo(string $day, string $act, float $min, ?int $m, int $ts = 0): array {
		return ['wkey' => $day . $act . $ts, 'day' => $day, 'activity' => $act, 'source' => 'x', 'start_ts' => $ts, 'end_ts' => $ts + 60, 'duration_min' => $min, 'distance_m' => $m, 'kcal' => null, 'hr_avg' => null];
	}

	/** 60 days with one gap (11-15), peaks, nonsense values and a few workouts */
	private static function big(): array {
		$base = ['steps' => 9000, 'sleep_total' => 450, 'resting_hr' => 55, 'hrv' => 50, 'active_kcal' => 400];
		$set = ['2026-11-15' => null];
		foreach (['2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10', '2026-12-13'] as $d) {
			$set[$d] = ['steps' => 12000];
		}
		$set['2026-12-11'] = ['steps' => 22000]; // the day record, new (6 days ago)
		$set['2026-12-12'] = ['steps' => 22000]; // a tie: the earlier day keeps it
		$set['2026-11-01'] = ['steps' => 20000, 'weight' => 82.4];
		$set['2026-11-05'] = ['sleep_total' => 900]; // not a night
		$set['2026-11-20'] = ['sleep_total' => 600, 'vo2max' => 44.1];
		$set['2026-12-16'] = ['sleep_total' => 600, 'weight' => 79.5];
		$set['2026-11-10'] = ['resting_hr' => 25]; // not a heart rate
		$set['2026-12-15'] = ['resting_hr' => 48];
		$set['2026-12-14'] = ['resting_hr' => 48];
		$set['2026-12-01'] = ['hrv' => 400]; // not an HRV
		$set['2026-12-02'] = ['hrv' => 80];
		$set['2026-10-25'] = ['vo2max' => 95]; // not a VO2max
		$set['2026-11-02'] = ['vo2max' => 42.3];
		$set['2026-12-12'] = ['steps' => 22000, 'vo2max' => 43.0];
		$set['2026-12-05'] = ['active_kcal' => 900];
		$set['2026-12-10'] = ['steps' => 12000, 'weight' => 79.0];
		$set['2026-11-20']['weight'] = 80.1;
		$set[self::TODAY] = ['steps' => 3000]; // today is not over: it must not end the step streak
		$wo = [
			self::wo('2026-11-02', 'Running', 60, 10000, 1),
			self::wo('2026-11-10', 'Cycling', 90, 40000, 2),
			self::wo('2026-11-12', 'Yoga', 1500, null, 3),   // 25 h: not a workout
			self::wo('2026-12-01', 'Cycling', 60, 100000, 4), // 100 km/h: not a ride
			self::wo('2026-12-14', 'Running', 120, 21100, 5),
			self::wo('2026-12-15', 'Running', 60, 50000, 6), // 50 km/h: not a run
		];
		return [self::rows(self::TODAY, 60, $base, $set), $wo];
	}

	public function testEmptyAndSingleDay(): void {
		$r = Records::build([], [], 8000, self::TODAY);
		$this->assertFalse($r['hasData']);
		$this->assertSame([], $r['records']);
		$this->assertSame([], $r['milestones']);
		$this->assertSame(0, $r['count30']);
		$this->assertSame(30, $r['daysToReady']);
		$this->assertFalse($r['ready']);
		// rows that carry no data at all (only "src") are no days with data
		$r = Records::build([['day' => '2026-12-16', 'src' => 'x', 'steps' => null]], [], 8000, self::TODAY);
		$this->assertFalse($r['hasData']);

		$one = Records::build([['day' => '2026-12-16', 'steps' => 9500, 'sleep_total' => 480, 'weight' => 80.0]], [], 8000, self::TODAY);
		$this->assertTrue($one['hasData']);
		$this->assertSame(1, $one['daysWithData']);
		$this->assertSame(29, $one['daysToReady']);
		$s = self::rec($one, 'steps_day');
		$this->assertSame(9500, $s['value']);
		$this->assertNull($s['prev']);
		$this->assertFalse($s['isNew'], 'the first value is the baseline, nothing fell');
		$this->assertSame(1, $s['holdDays']);
		$this->assertNull(self::rec($one, 'weight_low'), 'one weigh-in is no lowest weight');
		$this->assertContains('weight_low', $one['missing']);
		$this->assertContains('rhr_low', $one['missing']);
		$this->assertSame(1, self::rec($one, 'streak_steps')['value']);
		$this->assertTrue(self::rec($one, 'streak_steps')['ongoing']);
		$this->assertSame(0, $one['count30'], 'not enough data yet');
		$this->assertSame([], $one['newKeys']);
	}

	public function testEveryRecordType(): void {
		[$rows, $wo] = self::big();
		$r = Records::build($rows, $wo, 8000, self::TODAY);
		$this->assertTrue($r['ready']);
		$this->assertSame(59, $r['daysWithData']);
		$this->assertSame('2026-10-19', $r['from']);

		$s = self::rec($r, 'steps_day');
		$this->assertSame(22000, $s['value']);
		$this->assertSame('2026-12-11', $s['day'], 'tie on 12-12: the earlier day keeps the record');
		$this->assertSame(['value' => 20000, 'day' => '2026-11-01'], $s['prev']);
		$this->assertSame(2000, $s['improvement']);
		$this->assertTrue($s['isNew']);
		$this->assertSame(6, $s['holdDays']);
		$this->assertSame([9000, 20000, 22000], array_column($s['history'], 'value'));
		$this->assertSame(22000, $s['top'][0]['value']);
		$this->assertSame('2026-12-11', $s['top'][0]['day']);
		$this->assertSame('2026-12-12', $s['top'][1]['day'], 'second best: the tie, later');
		$this->assertCount(10, $s['top']);
		$this->assertSame('steps', $s['unit']);

		$sl = self::rec($r, 'sleep_night');
		$this->assertSame(600, $sl['value'], '900 minutes is no night');
		$this->assertSame('2026-11-20', $sl['day']);
		$this->assertSame(450, $sl['prev']['value']);
		$this->assertFalse($sl['isNew']);

		$h = self::rec($r, 'rhr_low');
		$this->assertSame(48, $h['value'], '25 bpm is dropped, lower is better');
		$this->assertSame('2026-12-14', $h['day']);
		$this->assertSame(55, $h['prev']['value']);
		$this->assertSame(7, $h['improvement']);
		$this->assertSame('min', $h['dir']);
		$this->assertTrue($h['isNew']);

		$hrv = self::rec($r, 'hrv_high');
		$this->assertSame(80, $hrv['value']);
		$this->assertSame('2026-12-02', $hrv['day'], '400 ms is dropped');

		$v = self::rec($r, 'vo2_high');
		$this->assertSame(44.1, $v['value']);
		$this->assertSame('2026-11-20', $v['day']);
		$this->assertSame(3, $v['n'], '95 is dropped: three measuring days');
		$this->assertSame([42.3, 44.1], array_column($v['history'], 'value'), '43.0 on 12-12 is lower than 44.1: no step');

		$k = self::rec($r, 'kcal_day');
		$this->assertSame(900, $k['value']);
		$this->assertSame('2026-12-05', $k['day']);
		$this->assertFalse($k['isNew']);

		$w = self::rec($r, 'workout_long');
		$this->assertSame(120, $w['value'], 'the 25 h entry does not count');
		$this->assertSame('Running', $w['activity']);
		$this->assertSame(90, $w['prev']['value']);

		$run = self::rec($r, 'run_far');
		$this->assertSame(21.1, $run['value'], 'the 50 km in one hour does not count');
		$this->assertSame(10.0, (float)$run['prev']['value']);
		$this->assertSame(11.1, $run['improvement']);
		$this->assertTrue($run['isNew']);
		$ride = self::rec($r, 'ride_far');
		$this->assertSame(40.0, (float)$ride['value'], '100 km/h is no ride');
		$this->assertNull($ride['prev']);
		$this->assertFalse($ride['isNew']);

		$wk = self::rec($r, 'week_steps');
		$this->assertSame(104000, $wk['value']);
		$this->assertSame('2026-12-13', $wk['day']);
		$this->assertSame('2026-12-07', $wk['start']);
		$this->assertSame(7, $wk['days']);
		$this->assertSame([63000, 74000, 104000], array_column($wk['history'], 'value'), 'the running week of today (4 days) is not complete');

		$st = self::rec($r, 'streak_steps');
		$this->assertSame(31, $st['value'], 'today with 3000 steps is open: it does not end the streak');
		$this->assertSame('2026-12-16', $st['day']);
		$this->assertSame('2026-11-16', $st['start']);
		$this->assertTrue($st['ongoing']);
		$this->assertSame(['value' => 27, 'day' => '2026-11-14'], $st['prev'], 'the missing day 11-15 ends the first run');

		$sn = self::rec($r, 'streak_sleep');
		$this->assertSame(32, $sn['value']);
		$this->assertSame('2026-12-17', $sn['day']);
		$this->assertSame(17, $sn['prev']['value'], '900 minutes ends the first run');

		$wt = self::rec($r, 'weight_low');
		$this->assertSame(79.0, $wt['value']);
		$this->assertSame('2026-12-10', $wt['day']);
		$this->assertTrue($wt['neutral']);
		$this->assertFalse($wt['isNew'], 'weight is never "new"');
		$this->assertNull($wt['prev']);
		$this->assertSame([], $wt['history']);

		$this->assertSame(['steps_day', 'rhr_low', 'workout_long', 'run_far', 'week_steps', 'streak_steps', 'streak_sleep'], $r['newKeys']);
		$this->assertSame('streak_sleep', $r['newest']);
		$this->assertSame(11, $r['count30'], 'record falls of the last 30 days, weight excluded');
		$this->assertSame([], $r['missing']);
	}

	public function testNewWindowIsSevenDays(): void {
		$base = ['steps' => 9000];
		$r = Records::build(self::rows(self::TODAY, 40, $base, ['2026-12-11' => ['steps' => 15000]]), [], 8000, self::TODAY);
		$this->assertTrue(self::rec($r, 'steps_day')['isNew'], '6 days ago is inside the 7 days');
		$r = Records::build(self::rows(self::TODAY, 40, $base, ['2026-12-10' => ['steps' => 15000]]), [], 8000, self::TODAY);
		$this->assertFalse(self::rec($r, 'steps_day')['isNew'], '7 days ago is outside');
		$this->assertSame(7, self::rec($r, 'steps_day')['holdDays']);
		$this->assertSame(2, $r['count30'], 'it still fell within the 30 days (the day and the week that holds it)');
		$r = Records::build(self::rows(self::TODAY, 40, $base, [self::TODAY => ['steps' => 15000]]), [], 8000, self::TODAY);
		$this->assertTrue(self::rec($r, 'steps_day')['isNew']);
		$this->assertSame(0, self::rec($r, 'steps_day')['holdDays']);
	}

	public function testTieKeepsTheEarlierDay(): void {
		$r = Records::build(self::rows(self::TODAY, 40, ['steps' => 8000], ['2026-11-10' => ['steps' => 10000], '2026-12-15' => ['steps' => 10000]]), [], 8000, self::TODAY);
		$s = self::rec($r, 'steps_day');
		$this->assertSame('2026-11-10', $s['day']);
		$this->assertFalse($s['isNew'], 'an equal value two days ago is no new record');
		$this->assertSame(8000, $s['prev']['value']);
		$this->assertCount(2, $s['history']);
		// same rule for a record that is a minimum: only a strictly lower value breaks it
		$r = Records::build(self::rows(self::TODAY, 40, ['resting_hr' => 60], ['2026-11-10' => ['resting_hr' => 50], '2026-12-15' => ['resting_hr' => 50.2]]), [], 8000, self::TODAY);
		$h = self::rec($r, 'rhr_low');
		$this->assertSame('2026-11-10', $h['day'], '50.2 is shown as 50: equal, the earlier day wins');
		$this->assertFalse($h['isNew']);
	}

	public function testProtectionLimitsDropValues(): void {
		$base = ['steps' => 9000, 'sleep_total' => 450, 'resting_hr' => 55, 'hrv' => 50, 'vo2max' => 45, 'active_kcal' => 400, 'weight' => 80];
		$bad = ['steps' => 250000, 'sleep_total' => 100, 'resting_hr' => 29, 'hrv' => 251, 'vo2max' => 9, 'active_kcal' => 9000, 'weight' => 20];
		$rows = self::rows(self::TODAY, 40, $base, ['2026-12-01' => $bad]);
		$r = Records::build($rows, [], 8000, self::TODAY);
		$this->assertSame(9000, self::rec($r, 'steps_day')['value']);
		$this->assertSame(450, self::rec($r, 'sleep_night')['value']);
		$this->assertSame(55, self::rec($r, 'rhr_low')['value']);
		$this->assertSame(50, self::rec($r, 'hrv_high')['value']);
		$this->assertSame(45.0, (float)self::rec($r, 'vo2_high')['value']);
		$this->assertSame(400, self::rec($r, 'kcal_day')['value']);
		$this->assertSame(80.0, self::rec($r, 'weight_low')['value']);
		// the edges themselves are fine
		$edge = ['steps' => 100000, 'sleep_total' => 720, 'resting_hr' => 30, 'hrv' => 250, 'vo2max' => 90, 'weight' => 30];
		$r = Records::build(self::rows(self::TODAY, 40, $base, ['2026-12-01' => $edge]), [], 8000, self::TODAY);
		$this->assertSame(100000, self::rec($r, 'steps_day')['value']);
		$this->assertSame(720, self::rec($r, 'sleep_night')['value']);
		$this->assertSame(30, self::rec($r, 'rhr_low')['value']);
		$this->assertSame(250, self::rec($r, 'hrv_high')['value']);
		$this->assertSame(30.0, self::rec($r, 'weight_low')['value']);
	}

	public function testStreakDetails(): void {
		$days = self::rows(self::TODAY, 9, ['steps' => 9000], ['2026-12-11' => ['steps' => null]]);
		$r = Records::build($days, [], 8000, self::TODAY);
		$s = self::rec($r, 'streak_steps');
		$this->assertSame(6, $s['value'], '12-12 to 12-17; the missing value on 12-11 ended the first run of 2');
		$this->assertSame('2026-12-12', $s['start']);
		$this->assertSame(['value' => 2, 'day' => '2026-12-10'], $s['prev']);
		// a day that is not in the rows breaks it just the same
		$r = Records::build(self::rows(self::TODAY, 9, ['steps' => 9000], ['2026-12-13' => null]), [], 8000, self::TODAY);
		$this->assertSame(4, self::rec($r, 'streak_steps')['value']);
		// a day below the goal ends a run, today below the goal does not
		$r = Records::build(self::rows(self::TODAY, 6, ['steps' => 9000], ['2026-12-15' => ['steps' => 7999], self::TODAY => ['steps' => 100]]), [], 8000, self::TODAY);
		$this->assertSame(3, self::rec($r, 'streak_steps')['value'], '12-12 to 12-14, then 7999 steps, then 12-16 alone; today is still open');
	}

	public function testStreakBestAndOngoing(): void {
		$r = Records::build(self::rows(self::TODAY, 6, ['steps' => 9000], ['2026-12-15' => ['steps' => 7999], self::TODAY => ['steps' => 100]]), [], 8000, self::TODAY);
		$s = self::rec($r, 'streak_steps');
		// days 12-12..12-17: 12,13,14 good | 15 short | 16 good | 17 open
		$this->assertSame(3, $s['value']);
		$this->assertSame('2026-12-14', $s['day']);
		$this->assertFalse($s['ongoing'], 'the last run (12-16) is shorter and its record holder ended 3 days ago');
		// today already above the goal extends the run
		$r = Records::build(self::rows(self::TODAY, 4, ['steps' => 9000], []), [], 8000, self::TODAY);
		$s = self::rec($r, 'streak_steps');
		$this->assertSame(4, $s['value']);
		$this->assertSame(self::TODAY, $s['day']);
		// yesterday was the last day with data and it was good: still running; two days ago: over
		$r = Records::build(self::rows('2026-12-16', 5, ['steps' => 9000]), [], 8000, self::TODAY);
		$this->assertTrue(self::rec($r, 'streak_steps')['ongoing']);
		$r = Records::build(self::rows('2026-12-15', 5, ['steps' => 9000]), [], 8000, self::TODAY);
		$this->assertFalse(self::rec($r, 'streak_steps')['ongoing']);
		// the step goal comes from the settings; nonsense falls back to 8000
		$r = Records::build(self::rows(self::TODAY, 5, ['steps' => 6000]), [], 5000, self::TODAY);
		$this->assertSame(5, self::rec($r, 'streak_steps')['value']);
		$this->assertSame(5000, $r['stepGoal']);
		$r = Records::build(self::rows(self::TODAY, 5, ['steps' => 6000]), [], 12, self::TODAY);
		$this->assertNull(self::rec($r, 'streak_steps'), '6000 is below the default goal 8000');
		$this->assertSame(8000, $r['stepGoal']);
	}

	public function testSleepStreakNeedsSevenHours(): void {
		$r = Records::build(self::rows(self::TODAY, 10, ['sleep_total' => 420], ['2026-12-12' => ['sleep_total' => 419]]), [], 8000, self::TODAY);
		$s = self::rec($r, 'streak_sleep');
		$this->assertSame(5, $s['value'], '12-13 to 12-17; exactly 7 h counts, 6 h 59 does not');
		$this->assertSame(4, $s['prev']['value'], '12-08 to 12-11 came first');
		$this->assertSame('nights', $s['unit']);
	}

	public function testBestWeekNeedsCompleteWeeksWithSixDays(): void {
		// week 12-07..12-13: 5 days of huge counts -> ignored; week 11-30..12-06: 6 days -> counts; week of today: not over
		$set = [];
		foreach (['2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11'] as $d) {
			$set[$d] = ['steps' => 30000];
		}
		$set['2026-12-12'] = null;
		$set['2026-12-13'] = null;
		foreach (['2026-11-30', '2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04', '2026-12-05'] as $d) {
			$set[$d] = ['steps' => 12000];
		}
		$set['2026-12-06'] = null;
		foreach (['2026-12-14', '2026-12-15', '2026-12-16', self::TODAY] as $d) {
			$set[$d] = ['steps' => 60000];
		}
		$r = Records::build(self::rows(self::TODAY, 40, ['steps' => 8000], $set), [], 8000, self::TODAY);
		$w = self::rec($r, 'week_steps');
		$this->assertSame(72000, $w['value'], 'only the 6-day week of 11-30');
		$this->assertSame('2026-12-06', $w['day']);
		$this->assertSame(6, $w['days']);
		// an implausible day (more than 100000 steps) is no day with steps
		$r = Records::build(self::rows(self::TODAY, 40, ['steps' => 8000], ['2026-12-10' => ['steps' => 150000]]), [], 8000, self::TODAY);
		$this->assertSame(8000, self::rec($r, 'steps_day')['value']);
		$this->assertSame(56000, self::rec($r, 'week_steps')['value'], 'the week of the bad day has 6 valid days = 48000');
	}

	public function testGapsNullsAndBadInput(): void {
		$rows = [
			['day' => '2026-12-17', 'steps' => '12000'],         // numeric strings are fine
			['day' => '2026-12-10', 'steps' => 9000],             // unsorted input
			['day' => '2026-12-18', 'steps' => 99999],            // the future does not exist
			['day' => 'garbage', 'steps' => 99999],
			['steps' => 5000],
			['day' => '2026-12-12', 'steps' => null, 'sleep_total' => null, 'resting_hr' => ''],
			['day' => '2026-12-10', 'steps' => 9500],             // same day twice: the last one wins
		];
		$r = Records::build($rows, [], 8000, self::TODAY);
		$this->assertSame(2, $r['daysWithData']);
		$this->assertSame(12000, self::rec($r, 'steps_day')['value']);
		$this->assertSame(['2026-12-10', '2026-12-17'], array_column(self::rec($r, 'steps_day')['history'], 'day'));
		$this->assertSame(9500, self::rec($r, 'steps_day')['history'][0]['value']);
		$w = [['day' => '2026-12-12', 'activity' => 'Running', 'duration_min' => 'x', 'distance_m' => 5000], ['day' => 'bad', 'activity' => 'Running', 'duration_min' => 30, 'distance_m' => 5000],
			['day' => '2026-12-18', 'activity' => 'Running', 'duration_min' => 30, 'distance_m' => 5000], ['day' => '2026-12-12', 'activity' => 'Running', 'duration_min' => 0, 'distance_m' => 5000],
			['day' => '2026-12-12', 'activity' => 'Running', 'duration_min' => 30, 'distance_m' => null]];
		$r = Records::build($rows, $w, 8000, self::TODAY);
		$this->assertSame(['workout_long' => 30], ['workout_long' => self::rec($r, 'workout_long')['value']], 'only the one valid workout');
		$this->assertNull(self::rec($r, 'run_far'), 'no distance, no run record');
	}

	public function testHistorySparklineAndTopTen(): void {
		$set = [];
		foreach ([5, 4, 3, 2, 1] as $i => $back) {
			$set[Insights::addDays(self::TODAY, -$back * 20)] = ['steps' => 10000 + $i * 1000];
		}
		$r = Records::build(self::rows(self::TODAY, 120, ['steps' => 8000], $set), [], 8000, self::TODAY);
		$s = self::rec($r, 'steps_day');
		$this->assertSame([8000, 10000, 11000, 12000, 13000, 14000], array_column($s['history'], 'value'), 'a staircase: every strictly higher value');
		$this->assertCount(12, $s['spark']);
		$this->assertSame('2026-12', $s['spark'][11]['m']);
		$this->assertSame('2026-01', $s['spark'][0]['m']);
		$this->assertSame(8000, $s['spark'][11]['v'] ?? null, 'best of the month');
		$this->assertSame(14000, max(array_column($s['spark'], 'v')));
		$this->assertSame([14000, 13000, 12000, 11000, 10000], array_slice(array_column($s['top'], 'value'), 0, 5));
		$this->assertCount(10, $s['top']);
		// sparkline of a metric that exists only in some months has gaps
		$r = Records::build(self::rows(self::TODAY, 60, ['steps' => 9000], ['2026-11-20' => ['vo2max' => 44]]), [], 8000, self::TODAY);
		$sp = self::rec($r, 'vo2_high')['spark'];
		$this->assertSame(44.0, (float)$sp[10]['v']);
		$this->assertNull($sp[11]['v']);
		$this->assertNull($sp[0]['v']);
	}

	public function testNotEnoughDataIsHonest(): void {
		[$rows, $wo] = self::big();
		$rows = array_slice($rows, -20);
		$r = Records::build($rows, $wo, 8000, self::TODAY);
		$this->assertFalse($r['ready']);
		$this->assertSame(10, $r['daysToReady']);
		$this->assertSame(0, $r['count30']);
		$this->assertSame([], $r['newKeys']);
		$this->assertNull($r['newest']);
		foreach ($r['records'] as $x) {
			$this->assertFalse($x['isNew'], $x['key']);
			$this->assertSame(0, $x['events30'], $x['key']);
		}
		$this->assertTrue(count($r['records']) > 5, 'records are still shown');
	}

	public function testMilestonesProgressAndForecast(): void {
		$rows = self::rows(self::TODAY, 400, ['steps' => 10000, 'distance_m' => 5000, 'sleep_total' => 450]);
		$wo = [];
		for ($i = 0; $i < 400; $i += 5) {
			$wo[] = self::wo(Insights::addDays(self::TODAY, -(399 - $i)), 'Running', 30, 5000, $i);
		}
		$r = Records::build($rows, $wo, 8000, self::TODAY);
		$m = array_column($r['milestones'], null, 'key');
		$this->assertSame(['steps', 'km', 'workouts', 'days', 'nights7'], array_keys($m));

		$st = $m['steps'];
		$this->assertSame(4000000, $st['total']);
		$this->assertSame([1000000, 2500000], array_column($st['reached'], 'threshold'));
		$this->assertSame(Insights::addDays(self::TODAY, -(399 - 99)), $st['reached'][0]['day'], '100 days of 10000 reach 1 million');
		$this->assertSame(Insights::addDays(self::TODAY, -(399 - 249)), $st['reached'][1]['day']);
		$this->assertSame(5000000, $st['next']['threshold']);
		$this->assertSame(1000000, $st['next']['remaining']);
		$this->assertSame(0.6, $st['next']['progress'], 'from 2.5 million to 5 million');
		$this->assertSame(100, $st['next']['etaDays'], '10000 a day in the last 90 days');
		$this->assertSame(10000.0, $st['rate']);

		$km = $m['km'];
		$this->assertSame(2000.0, $km['total']);
		$this->assertSame([42.195, 100, 250, 500, 1184], array_column($km['reached'], 'threshold'));
		$this->assertSame('marathon', $km['reached'][0]['ref']);
		$this->assertSame('berlin_rome', $km['reached'][4]['ref']);
		$this->assertFalse(isset($km['reached'][1]['ref']));
		$this->assertSame(Insights::addDays(self::TODAY, -(399 - 8)), $km['reached'][0]['day'], '9 days of 5 km pass 42.2 km');
		$this->assertSame(2500, $km['next']['threshold']);
		$this->assertSame('london_moscow', $km['next']['ref']);
		$this->assertSame(500.0, $km['next']['remaining']);
		$this->assertSame(100, $km['next']['etaDays']);
		$this->assertSame(['marathon', 'berlin_rome', 'london_moscow', 'earth'], array_column($km['comparisons'], 'key'));
		$this->assertSame(round(2000 / 42.195, 2), $km['comparisons'][0]['ratio']);
		$this->assertSame(round(2000 / 1184, 2), $km['comparisons'][1]['ratio']);

		$w = $m['workouts'];
		$this->assertSame(80, $w['total']);
		$this->assertSame([10, 25, 50], array_column($w['reached'], 'threshold'));
		$this->assertSame(100, $w['next']['threshold']);
		$this->assertSame(20, $w['next']['remaining']);
		$this->assertSame(0.6, $w['next']['progress'], 'from 50 to 100 workouts');
		$this->assertSame(100, $w['next']['etaDays'], '18 workouts in 90 days = 0.2 a day');

		$d = $m['days'];
		$this->assertSame(400, $d['total']);
		$this->assertSame([30, 100, 365], array_column($d['reached'], 'threshold'));
		$this->assertSame(500, $d['next']['threshold']);
		$this->assertSame(100, $d['next']['etaDays']);
		$this->assertSame(round(35 / 135, 3), $d['next']['progress']);

		$n = $m['nights7'];
		$this->assertSame(400, $n['total']);
		$this->assertSame(500, $n['next']['threshold']);
		$this->assertFalse($r['milestones'][0]['reached'][1]['isNew']);
	}

	public function testMilestoneForecastOnlyWhenMeaningful(): void {
		// 10 days of data: no 90-day average to speak of
		$r = Records::build(self::rows(self::TODAY, 10, ['steps' => 9000]), [], 8000, self::TODAY);
		$m = array_column($r['milestones'], null, 'key');
		$this->assertNull($m['steps']['rate']);
		$this->assertNull($m['steps']['next']['etaDays']);
		$this->assertSame(1000000, $m['steps']['next']['threshold']);
		$this->assertSame(0.09, $m['steps']['next']['progress']);
		$this->assertSame(1.0, $m['days']['rate'], 'one day a day');
		$this->assertSame(20, $m['days']['next']['etaDays']);
		$this->assertFalse(isset($m['km']), 'no distance recorded: no bar');
		$this->assertFalse(isset($m['workouts']));
		// no workout in the last 90 days: average 0, no forecast
		$old = [self::wo('2026-01-05', 'Running', 30, 5000, 1)];
		$r = Records::build(self::rows(self::TODAY, 200, ['steps' => 9000]), $old, 8000, self::TODAY);
		$m = array_column($r['milestones'], null, 'key');
		$this->assertNull($m['workouts']['rate']);
		$this->assertNull($m['workouts']['next']['etaDays']);
		// a forecast that is more than ten years away is not given
		$wo = [];
		for ($i = 0; $i < 12; $i++) {
			$wo[] = self::wo(Insights::addDays(self::TODAY, -300 + $i), 'Running', 30, 5000, $i);
		}
		$wo[] = self::wo(Insights::addDays(self::TODAY, -3), 'Running', 30, 5000, 99);
		$wo[] = self::wo(Insights::addDays(self::TODAY, -2), 'Running', 30, 5000, 100);
		$r = Records::build(self::rows(self::TODAY, 400, ['steps' => 9000]), $wo, 8000, self::TODAY);
		$m = array_column($r['milestones'], null, 'key');
		$this->assertSame(14, $m['workouts']['total']);
		$this->assertSame(25, $m['workouts']['next']['threshold']);
		$this->assertSame(round(2 / 90, 2), $m['workouts']['rate']);
		$this->assertSame((int)ceil(11 / (2 / 90)), $m['workouts']['next']['etaDays']);
	}

	public function testMilestoneIsNewWithinSevenDays(): void {
		// 111 days of 9000 = 999000, today (the 112th) crosses 1 million
		$rows = self::rows(self::TODAY, 112, ['steps' => 9000]);
		$r = Records::build($rows, [], 8000, self::TODAY);
		$st = array_column($r['milestones'], null, 'key')['steps'];
		$this->assertSame(1000000, $st['reached'][0]['threshold']);
		$this->assertSame(self::TODAY, $st['reached'][0]['day']);
		$this->assertTrue($st['reached'][0]['isNew']);
		$this->assertSame(0.005, $st['next']['progress']);
	}

	public function testOnlyAggregatesAreReturned(): void {
		[$rows, $wo] = self::big();
		$r = Records::build($rows, $wo, 8000, self::TODAY);
		$json = json_encode($r);
		$this->assertStringNotContainsString('wkey', $json);
		$this->assertStringNotContainsString('sleep_seg', $json);
		foreach ($r['records'] as $x) {
			$this->assertTrue(is_string($x['key']) && is_string($x['unit']));
		}
		// answers are keys and numbers: no translated sentence anywhere
		$this->assertStringNotContainsString('record', strtolower(preg_replace('/"(records|recentDays)"/', '', $json)));
	}
}
