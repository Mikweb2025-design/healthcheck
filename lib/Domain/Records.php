<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/**
 * "Personal bests": the hall of fame of the person's own data (all time) and the lifetime milestones. Pure, aggregates only, nothing is stored.
 * The answer holds keys and numbers, never translated text: the browser words it.
 *
 * Rules (documented in docs/RECORDS.md):
 * - Values are compared as shown (rounded to the metric's precision). A record is only broken by a strictly better value: on a tie the
 *   EARLIER day keeps it ("first to reach it"), later equal days never count as new.
 * - Protection limits drop implausible values before anything is compared (LIMITS); they are never clamped, the value simply does not count.
 * - "New" = the record's current value was reached in the last 7 days AND an earlier record existed (the very first value of a metric is
 *   the baseline, not a record that fell) AND there are at least READY_DAYS days of data. Weight is neutral: never "new", no comparison.
 * - Streaks need consecutive calendar days; a gap or a missing value ends them. Today's step count is still growing, so today only extends a
 *   step streak when it already reached the goal, and never ends one.
 * - The best week counts ISO weeks (Mon-Sun) that are over and have at least 6 days with steps.
 * Rows: ['day' => 'YYYY-MM-DD', <Aggregator::COLUMNS>...] sorted ascending; workouts as stored by Store::workouts().
 */
final class Records {
	public const RECENT_DAYS = 7;
	public const COUNT_DAYS = 30;
	public const READY_DAYS = 30;
	public const RATE_DAYS = 90;
	public const RATE_MIN_DAYS = 14;
	public const ETA_MAX_DAYS = 3650;
	public const TOP = 10;
	public const DEFAULT_STEP_GOAL = 8000;
	public const SLEEP_STREAK_MIN = 420; // a night of 7 h
	public const WEEK_MIN_DAYS = 6;
	/** key => [unit, direction, decimals, [min, max]] */
	public const LIMITS = [
		'steps_day' => ['steps', 'max', 0, [1, 100000]],
		'sleep_night' => ['min', 'max', 0, [120, 720]],
		'rhr_low' => ['bpm', 'min', 0, [30, 110]],
		'hrv_high' => ['ms', 'max', 0, [5, 250]],
		'vo2_high' => ['vo2', 'max', 1, [10, 90]],
		'kcal_day' => ['kcal', 'max', 0, [1, 8000]],
		'workout_long' => ['min', 'max', 0, [1, 1440]],
		'run_far' => ['km', 'max', 1, [0.1, 300]],
		'ride_far' => ['km', 'max', 1, [0.1, 1000]],
		'week_steps' => ['steps', 'max', 0, [1, 700000]],
		'weight_low' => ['kg', 'min', 1, [30, 250]],
	];
	/** average speed limits in km/h of a run / a ride (a typing error or a car trip does not become a record) */
	public const SPEED = ['Running' => [3.0, 25.0], 'Cycling' => [5.0, 70.0]];
	/** order of the records in the answer */
	public const KEYS = ['steps_day', 'sleep_night', 'rhr_low', 'hrv_high', 'vo2_high', 'kcal_day', 'workout_long', 'run_far', 'ride_far', 'week_steps', 'streak_steps', 'streak_sleep', 'weight_low'];
	/** straight-line distances in km, for the comparisons and as milestones */
	public const ROUTES = ['marathon' => 42.195, 'berlin_rome' => 1184.0, 'london_moscow' => 2500.0, 'earth' => 40075.0];
	/** milestone key => [unit, thresholds, ref names of thresholds (threshold => ref)] */
	public const LADDERS = [
		'steps' => ['steps', [1000000, 2500000, 5000000, 10000000, 20000000, 50000000, 100000000, 200000000, 500000000, 1000000000]],
		'km' => ['km', [42.195, 100, 250, 500, 1184, 2500, 5000, 10000, 20000, 40075, 80000, 160000]],
		'workouts' => ['workouts', [10, 25, 50, 100, 250, 500, 1000, 2500, 5000]],
		'days' => ['days', [30, 100, 365, 500, 1000, 1500, 2000, 3000, 5000]],
		'nights7' => ['nights', [10, 50, 100, 250, 500, 1000, 2000, 3000]],
	];
	private const MAIN_COLS = ['steps', 'distance_m', 'active_kcal', 'sleep_total', 'resting_hr', 'hrv', 'vo2max', 'weight', 'hr_avg', 'spo2_avg', 'flights', 'cycling_m'];

	/**
	 * @param list<array> $rows days ascending
	 * @param list<array> $workouts
	 * @return array{today:string,hasData:bool,from:?string,to:?string,daysWithData:int,ready:bool,readyDays:int,daysToReady:int,recentDays:int,count30:int,newKeys:list<string>,newest:?string,stepGoal:int,records:list<array>,missing:list<string>,milestones:list<array>}
	 */
	public static function build(array $rows, array $workouts, int $stepGoal, string $today): array {
		$goal = $stepGoal >= 1000 && $stepGoal <= 40000 ? $stepGoal : self::DEFAULT_STEP_GOAL;
		$rows = self::clean($rows, $today);
		$withData = array_values(array_filter($rows, fn ($r) => self::hasAny($r)));
		$n = count($withData);
		$ready = $n >= self::READY_DAYS;
		$out = [
			'today' => $today, 'hasData' => $n > 0, 'from' => $n ? $withData[0]['day'] : null, 'to' => $n ? $withData[$n - 1]['day'] : null,
			'daysWithData' => $n, 'ready' => $ready, 'readyDays' => self::READY_DAYS, 'daysToReady' => max(0, self::READY_DAYS - $n),
			'recentDays' => self::RECENT_DAYS, 'count30' => 0, 'newKeys' => [], 'newest' => null, 'stepGoal' => $goal,
			'records' => [], 'missing' => [], 'milestones' => [],
		];
		if ($n === 0) {
			return $out;
		}
		$wk = self::cleanWorkouts($workouts, $today);

		$cands = [
			'steps_day' => self::dayCands($rows, 'steps', 'steps_day'),
			'sleep_night' => self::dayCands($rows, 'sleep_total', 'sleep_night'),
			'rhr_low' => self::dayCands($rows, 'resting_hr', 'rhr_low'),
			'hrv_high' => self::dayCands($rows, 'hrv', 'hrv_high'),
			'vo2_high' => self::dayCands($rows, 'vo2max', 'vo2_high'),
			'kcal_day' => self::dayCands($rows, 'active_kcal', 'kcal_day'),
			'workout_long' => self::workoutCands($wk, null, 'workout_long'),
			'run_far' => self::workoutCands($wk, 'Running', 'run_far'),
			'ride_far' => self::workoutCands($wk, 'Cycling', 'ride_far'),
			'week_steps' => self::weekCands($rows, $today),
			'streak_steps' => self::runCands($rows, $today, fn ($r) => ($v = self::val($r, 'steps')) !== null && $v >= $goal, 'steps'),
			'streak_sleep' => self::runCands($rows, $today, fn ($r) => ($v = self::val($r, 'sleep_total')) !== null && $v >= self::SLEEP_STREAK_MIN && $v <= self::LIMITS['sleep_night'][3][1], null),
			'weight_low' => self::dayCands($rows, 'weight', 'weight_low'),
		];
		foreach (self::KEYS as $key) {
			$c = $cands[$key] ?? [];
			$neutral = $key === 'weight_low';
			if ($c === [] || ($neutral && count($c) < 2)) { // one weigh-in is no "lowest": it needs something to compare with
				$out['missing'][] = $key;
				continue;
			}
			$out['records'][] = self::assemble($key, $c, $today, $ready, $neutral);
		}
		foreach ($out['records'] as $r) {
			if ($r['neutral']) {
				continue;
			}
			$out['count30'] += $r['events30'];
			if ($r['isNew']) {
				$out['newKeys'][] = $r['key'];
			}
		}
		$newest = null;
		foreach ($out['records'] as $r) {
			if ($r['isNew'] && ($newest === null || $r['day'] > $newest['day'])) {
				$newest = $r;
			}
		}
		$out['newest'] = $newest['key'] ?? null;
		$out['milestones'] = self::milestones($rows, $withData, $wk, $today, $ready);
		return $out;
	}

	// ---- input hygiene ---------------------------------------------------------------------------------------------------

	/** rows with a valid day up to today, ascending, one per day (the last one of a day wins) */
	private static function clean(array $rows, string $today): array {
		$by = [];
		foreach ($rows as $r) {
			$d = $r['day'] ?? null;
			if (is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1 && $d <= $today) {
				$by[$d] = $r;
			}
		}
		ksort($by);
		return array_values($by);
	}

	private static function cleanWorkouts(array $workouts, string $today): array {
		$out = [];
		foreach ($workouts as $w) {
			$d = $w['day'] ?? null;
			$m = isset($w['duration_min']) && is_numeric($w['duration_min']) ? (float)$w['duration_min'] : null;
			if (is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1 && $d <= $today && $m !== null && $m >= 1 && $m <= 1440) {
				$out[] = $w;
			}
		}
		usort($out, fn ($a, $b) => [$a['day'], (int)($a['start_ts'] ?? 0)] <=> [$b['day'], (int)($b['start_ts'] ?? 0)]);
		return $out;
	}

	private static function val(array $r, string $col): ?float {
		return isset($r[$col]) && is_numeric($r[$col]) ? (float)$r[$col] : null;
	}

	private static function hasAny(array $r): bool {
		foreach (self::MAIN_COLS as $c) {
			if (self::val($r, $c) !== null) {
				return true;
			}
		}
		return false;
	}

	private static function plausible(string $key, float $v): bool {
		[, , , [$lo, $hi]] = self::LIMITS[$key];
		return $v >= $lo && $v <= $hi;
	}

	/** a value in its precision: whole numbers are ints (so 9000 stays 9000 in the JSON) */
	private static function n(float $v, int $dec): int|float {
		return $dec === 0 ? (int)round($v) : round($v, $dec);
	}

	public static function days(string $a, string $b): int {
		return (int)round((strtotime($b . ' 12:00:00 UTC') - strtotime($a . ' 12:00:00 UTC')) / 86400);
	}

	// ---- candidates (chronological) -------------------------------------------------------------------------------------

	private static function dayCands(array $rows, string $col, string $key): array {
		$dec = self::LIMITS[$key][2];
		$out = [];
		foreach ($rows as $r) {
			$v = self::val($r, $col);
			if ($v !== null && self::plausible($key, $v)) {
				$out[] = ['day' => $r['day'], 'value' => self::n($v, $dec)];
			}
		}
		return $out;
	}

	private static function workoutCands(array $workouts, ?string $activity, string $key): array {
		$dec = self::LIMITS[$key][2];
		$out = [];
		foreach ($workouts as $w) {
			$min = (float)$w['duration_min'];
			if ($activity === null) {
				$v = $min;
			} else {
				if (($w['activity'] ?? null) !== $activity || !isset($w['distance_m']) || !is_numeric($w['distance_m'])) {
					continue;
				}
				$v = (float)$w['distance_m'] / 1000;
				[$lo, $hi] = self::SPEED[$activity];
				$kmh = $v / ($min / 60);
				if ($kmh < $lo || $kmh > $hi) {
					continue;
				}
			}
			if (!self::plausible($key, $v)) {
				continue;
			}
			$c = ['day' => $w['day'], 'value' => self::n($v, $dec)];
			if ($activity === null) {
				$c['activity'] = (string)($w['activity'] ?? '');
			}
			$out[] = $c;
		}
		return $out;
	}

	/** complete ISO weeks (Mon-Sun, over) with at least WEEK_MIN_DAYS days with steps; day = Sunday, start = Monday */
	private static function weekCands(array $rows, string $today): array {
		$weeks = [];
		foreach ($rows as $r) {
			$v = self::val($r, 'steps');
			if ($v !== null && self::plausible('steps_day', $v)) {
				$m = Agent::monday($r['day']);
				$weeks[$m] = [($weeks[$m][0] ?? 0) + (int)round($v), ($weeks[$m][1] ?? 0) + 1];
			}
		}
		ksort($weeks);
		$out = [];
		foreach ($weeks as $monday => [$sum, $n]) {
			$sunday = Insights::addDays((string)$monday, 6);
			if ($n >= self::WEEK_MIN_DAYS && $sunday <= $today && self::plausible('week_steps', (float)$sum)) {
				$out[] = ['day' => $sunday, 'start' => (string)$monday, 'value' => $sum, 'days' => $n];
			}
		}
		return $out;
	}

	/**
	 * Runs of consecutive days that meet $ok. $pendingCol = a column that is still growing today: a today that fails the test is skipped
	 * (neither extends nor ends the run). Candidates are the runs (day = last day, start = first day), chronological.
	 */
	private static function runCands(array $rows, string $today, callable $ok, ?string $pendingCol): array {
		$runs = [];
		$cur = null;
		$prev = null;
		foreach ($rows as $r) {
			$day = $r['day'];
			$good = $ok($r);
			if (!$good && $pendingCol !== null && $day === $today) {
				continue;
			}
			$contiguous = $prev !== null && Insights::addDays($prev, 1) === $day;
			if ($good) {
				if ($cur !== null && $contiguous) {
					$cur['value']++;
					$cur['day'] = $day;
				} else {
					if ($cur !== null) {
						$runs[] = $cur;
					}
					$cur = ['day' => $day, 'start' => $day, 'value' => 1];
				}
			} elseif ($cur !== null) {
				$runs[] = $cur;
				$cur = null;
			}
			$prev = $day;
		}
		if ($cur !== null) {
			$runs[] = $cur;
		}
		$yesterday = Insights::addDays($today, -1);
		return array_map(fn ($c) => $c + ['ongoing' => $c['day'] >= $yesterday], $runs);
	}

	// ---- one record ----------------------------------------------------------------------------------------------------

	private static function assemble(string $key, array $cands, string $today, bool $ready, bool $neutral): array {
		[$unit, $dir, $dec] = self::LIMITS[$key] ?? (str_starts_with($key, 'streak_') ? [$key === 'streak_steps' ? 'days' : 'nights', 'max', 0] : ['', 'max', 0]);
		$better = fn (int|float $a, int|float $b) => $dir === 'max' ? $a > $b : $a < $b;
		$hist = [];
		$best = null;
		foreach ($cands as $c) { // strictly better only: a tie keeps the earlier day
			if ($best === null || $better($c['value'], $best['value'])) {
				$hist[] = $c;
				$best = $c;
			}
		}
		$prev = count($hist) > 1 ? $hist[count($hist) - 2] : null;
		$since = self::days($best['day'], $today);
		$cut = Insights::addDays($today, -(self::COUNT_DAYS - 1));
		$events = 0;
		foreach (array_slice($hist, 1) as $h) {
			if ($h['day'] >= $cut) {
				$events++;
			}
		}
		$top = $cands;
		usort($top, fn ($a, $b) => ($dir === 'max' ? $b['value'] <=> $a['value'] : $a['value'] <=> $b['value']) ?: strcmp($a['day'], $b['day']));
		$rec = [
			'key' => $key, 'unit' => $unit, 'dir' => $dir, 'dec' => $dec, 'neutral' => $neutral,
			'value' => $best['value'], 'day' => $best['day'], 'holdDays' => max(0, $since), 'n' => count($cands),
			'prev' => $neutral || $prev === null ? null : ['value' => $prev['value'], 'day' => $prev['day']],
			'improvement' => $neutral || $prev === null ? null : self::n(abs($best['value'] - $prev['value']), $dec),
			'isNew' => !$neutral && $ready && $prev !== null && $since <= self::RECENT_DAYS - 1,
			'events30' => $neutral || !$ready ? 0 : $events,
		];
		foreach (['start', 'days', 'activity', 'ongoing'] as $k) {
			if (array_key_exists($k, $best)) {
				$rec[$k] = $best[$k];
			}
		}
		if ($neutral) {
			return $rec + ['history' => [], 'top' => [], 'spark' => []];
		}
		return $rec + [
			'history' => array_map([self::class, 'point'], $hist),
			'top' => array_map([self::class, 'point'], array_slice($top, 0, self::TOP)),
			'spark' => self::monthly($cands, $dir, $today),
		];
	}

	private static function point(array $c): array {
		return array_intersect_key($c, array_flip(['day', 'value', 'start', 'days', 'activity', 'ongoing']));
	}

	/** best value per month, last 12 months including the current one: [{m:'YYYY-MM', v:?float}] */
	private static function monthly(array $cands, string $dir, string $today): array {
		$idx = (int)substr($today, 0, 4) * 12 + (int)substr($today, 5, 2) - 1;
		$best = [];
		foreach ($cands as $c) {
			$m = substr($c['day'], 0, 7);
			if (!isset($best[$m]) || ($dir === 'max' ? $c['value'] > $best[$m] : $c['value'] < $best[$m])) {
				$best[$m] = $c['value'];
			}
		}
		$out = [];
		for ($i = 11; $i >= 0; $i--) {
			$k = $idx - $i;
			$m = sprintf('%04d-%02d', intdiv($k, 12), $k % 12 + 1);
			$out[] = ['m' => $m, 'v' => $best[$m] ?? null];
		}
		return $out;
	}

	// ---- milestones ----------------------------------------------------------------------------------------------------

	private static function milestones(array $rows, array $withData, array $workouts, string $today, bool $ready): array {
		$series = ['steps' => [], 'km' => [], 'workouts' => [], 'days' => [], 'nights7' => []];
		foreach ($rows as $r) {
			if (($v = self::val($r, 'steps')) !== null && self::plausible('steps_day', $v)) {
				$series['steps'][] = [$r['day'], (float)round($v)];
			}
			if (($v = self::val($r, 'distance_m')) !== null && $v > 0 && $v <= 500000) {
				$series['km'][] = [$r['day'], $v / 1000];
			}
			if (($v = self::val($r, 'sleep_total')) !== null && $v >= self::SLEEP_STREAK_MIN && $v <= self::LIMITS['sleep_night'][3][1]) {
				$series['nights7'][] = [$r['day'], 1.0];
			}
		}
		foreach ($withData as $r) {
			$series['days'][] = [$r['day'], 1.0];
		}
		foreach ($workouts as $w) {
			$series['workouts'][] = [$w['day'], 1.0];
		}
		$from = Insights::addDays($today, -(self::RATE_DAYS - 1));
		$dataDays = count(array_filter($withData, fn ($r) => $r['day'] >= $from));
		$recent = Insights::addDays($today, -(self::RECENT_DAYS - 1));
		$out = [];
		foreach (self::LADDERS as $key => [$unit, $thresholds]) {
			$total = 0.0;
			$reached = [];
			$ti = 0;
			$win = 0.0;
			foreach ($series[$key] as [$day, $amount]) {
				$total += $amount;
				if ($day >= $from) {
					$win += $amount;
				}
				while ($ti < count($thresholds) && $total >= $thresholds[$ti]) {
					$reached[] = ['threshold' => $thresholds[$ti], 'day' => $day, 'isNew' => $ready && $day >= $recent]
						+ ($key === 'km' && ($ref = array_search((float)$thresholds[$ti], self::ROUTES, true)) !== false ? ['ref' => $ref] : []);
					$ti++;
				}
			}
			if ($total <= 0) {
				continue; // nothing of this kind recorded: no empty bar
			}
			$rate = $key === 'days' ? 1.0 : ($dataDays >= self::RATE_MIN_DAYS && $win > 0 ? $win / $dataDays : null);
			$next = null;
			if ($ti < count($thresholds)) {
				$lo = $ti > 0 ? (float)$thresholds[$ti - 1] : 0.0;
				$hi = (float)$thresholds[$ti];
				$remaining = $hi - $total;
				$eta = $rate !== null && $rate > 0 ? (int)ceil($remaining / $rate) : null;
				$next = ['threshold' => $thresholds[$ti], 'from' => $lo, 'remaining' => $key === 'km' ? round($remaining, 1) : (int)ceil($remaining),
					'progress' => round(max(0.0, min(1.0, ($total - $lo) / ($hi - $lo))), 3), 'etaDays' => $eta !== null && $eta <= self::ETA_MAX_DAYS ? max(1, $eta) : null]
					+ ($key === 'km' && ($ref = array_search((float)$hi, self::ROUTES, true)) !== false ? ['ref' => $ref] : []);
			}
			$m = ['key' => $key, 'unit' => $unit, 'total' => $key === 'km' ? round($total, 1) : (int)round($total), 'reached' => $reached, 'next' => $next,
				'rate' => $rate === null ? null : round($rate, 2)];
			if ($key === 'km') {
				$m['comparisons'] = array_map(fn ($r, $km) => ['key' => $r, 'km' => $km, 'ratio' => round($total / $km, 2)], array_keys(self::ROUTES), array_values(self::ROUTES));
			}
			$out[] = $m;
		}
		return $out;
	}
}
