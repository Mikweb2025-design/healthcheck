<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/**
 * "Since I started": the person's OWN values in the weeks before the start day of an item compared with the weeks since, with the same
 * statistics as the Habit Lab (median difference, Cliff's delta, bootstrap interval, seeded permutation test, Benjamini-Hochberg across
 * the measures, the same strength labels). Pure and deterministic.
 *
 * This is an observation, never evidence that the item did something: other things change too (season, training, sleep, other items,
 * illness). A measure with too few days is not evaluated at all, and the output says when the values were already moving before the
 * start day. No direction is rated as better or worse.
 */
final class MedsImpact {
	public const BEFORE_DAYS = 56;
	public const AFTER_DAYS = 112;
	public const MIN_N = 8;
	public const PERMUTATIONS = 2000;
	public const BOOTSTRAP = 300;

	/** measure => [day-row column, unit, decimals, smallest change that matters] */
	public const METRICS = [
		'rhr' => ['resting_hr', 'bpm', 1, 1.0],
		'hrv' => ['hrv', 'ms', 1, 3.0],
		'sleep' => ['sleep_total', 'min', 0, 15.0],
		'deep' => ['sleep_deep', 'min', 0, 8.0],
		'bp_sys' => ['bp_sys', 'mmHg', 0, 3.0],
		'bp_dia' => ['bp_dia', 'mmHg', 0, 2.0],
		'weight' => ['weight', 'kg', 1, 0.5],
		'steps' => ['steps', '', 0, 800.0],
	];

	/**
	 * @param list<array> $rows daily rows (day, resting_hr, hrv, sleep_total, sleep_deep, bp_sys, bp_dia, weight, steps)
	 * @param list<string> $excludeDays days to leave out (illness)
	 * @return array{startDay:string,daysSince:int,before:array,after:array,metrics:list<array>,tested:int}
	 */
	public static function compute(array $rows, string $startDay, string $today, array $excludeDays = [], int $seed = 20261211): array {
		$bFrom = Insights::addDays($startDay, -self::BEFORE_DAYS);
		$bTo = Insights::addDays($startDay, -1);
		$aFrom = $startDay;
		$aTo = min($today, Insights::addDays($startDay, self::AFTER_DAYS));
		$skip = array_flip($excludeDays);
		$by = [];
		foreach ($rows as $r) {
			if (isset($r['day']) && !isset($skip[$r['day']])) {
				$by[(string)$r['day']] = $r;
			}
		}
		$tested = [];
		$list = [];
		foreach (self::METRICS as $key => [$col, $unit, $dec, $minDelta]) {
			$before = [];
			$after = [];
			$points = [];
			foreach ($by as $d => $r) {
				if ($d < $bFrom || $d > $aTo || !isset($r[$col]) || $r[$col] === '' || !is_numeric($r[$col])) {
					continue;
				}
				$v = (float)$r[$col];
				$points[] = [$d, round($v, 2)];
				if ($d <= $bTo) {
					$before[] = $v;
				} elseif ($d >= $aFrom) {
					$after[] = $v;
				}
			}
			$m = ['key' => $key, 'unit' => $unit, 'decimals' => $dec, 'nBefore' => count($before), 'nAfter' => count($after), 'points' => $points];
			if (count($before) < self::MIN_N || count($after) < self::MIN_N) {
				$m['enough'] = false;
				$m['needAfter'] = max(0, self::MIN_N - count($after));
				$m['needBefore'] = max(0, self::MIN_N - count($before));
				if ($before === [] && $after === []) {
					continue; // never measured: not worth a row
				}
				$m['medianBefore'] = $before === [] ? null : round((float)Insights::median($before), 2);
				$m['medianAfter'] = $after === [] ? null : round((float)Insights::median($after), 2);
				$list[] = $m;
				continue;
			}
			$mb = (float)Insights::median($before);
			$ma = (float)Insights::median($after);
			$delta = $ma - $mb;
			$stat = self::compare($after, $before, self::PERMUTATIONS, self::BOOTSTRAP, crc32($key) ^ ($seed & 0x7fffffff));
			// were the values already moving before the start day? (first half against second half of the before window)
			$half = intdiv(count($before), 2);
			$drift = (float)Insights::median(array_slice($before, $half)) - (float)Insights::median(array_slice($before, 0, $half));
			$m += ['enough' => true, 'medianBefore' => round($mb, 2), 'medianAfter' => round($ma, 2), 'delta' => round($delta, 2),
				'deltaPct' => abs($mb) > 1e-9 ? round(100 * $delta / abs($mb), 1) : null, 'ci' => $stat['ci'], 'cliff' => $stat['cliff'], 'p' => $stat['p'],
				'minDelta' => $minDelta, 'preTrend' => abs($drift) >= 0.7 * abs($delta) && $drift * $delta > 0 && abs($drift) >= $minDelta * 0.5];
			$tested[] = count($list);
			$list[] = $m;
		}
		// Benjamini-Hochberg over the evaluated measures
		$n = count($tested);
		$order = $tested;
		usort($order, fn ($a, $b) => $list[$a]['p'] <=> $list[$b]['p']);
		$q = [];
		$prev = 1.0;
		for ($k = $n; $k >= 1; $k--) {
			$i = $order[$k - 1];
			$prev = min($prev, $list[$i]['p'] * $n / $k);
			$q[$i] = min(1.0, $prev);
		}
		foreach ($tested as $i) {
			$f = $list[$i];
			$f['q'] = round($q[$i], 4);
			$excl0 = $f['ci'][0] > 0 || $f['ci'][1] < 0;
			$meaningful = abs($f['delta']) >= $f['minDelta'] * 0.5;
			if ($f['q'] < 0.05 && $f['p'] < 0.01 && abs($f['cliff']) >= 0.25 && $excl0 && $meaningful) {
				$f['strength'] = 'clear';
			} elseif ($meaningful && $f['q'] < 0.20 && $excl0 && abs($f['cliff']) >= 0.15) {
				$f['strength'] = 'likely';
			} else {
				$f['strength'] = 'unclear';
			}
			$f['direction'] = $f['strength'] === 'unclear' || $f['delta'] == 0.0 ? 'flat' : ($f['delta'] > 0 ? 'up' : 'down');
			unset($f['minDelta']);
			$list[$i] = $f;
		}
		foreach ($list as $i => $f) {
			unset($list[$i]['minDelta']);
		}
		return ['startDay' => $startDay, 'daysSince' => max(0, (int)((strtotime($today . ' 12:00:00 UTC') - strtotime($startDay . ' 12:00:00 UTC')) / 86400)),
			'before' => ['from' => $bFrom, 'to' => $bTo], 'after' => ['from' => $aFrom, 'to' => $aTo], 'metrics' => array_values($list), 'tested' => $n];
	}

	/**
	 * after against before: Cliff's delta, percentile bootstrap interval of the median difference, two-sided permutation p on the rank sum.
	 *
	 * @return array{cliff:float,ci:array{0:float,1:float},p:float}
	 */
	public static function compare(array $a, array $b, int $perms, int $boot, int $seed): array {
		$nA = count($a);
		$nB = count($b);
		$delta = (float)Insights::median($a) - (float)Insights::median($b);
		$all = array_merge($a, $b);
		$ranks = HabitLab::ranks($all);
		$n = $nA + $nB;
		$obs = array_sum(array_slice($ranks, 0, $nA));
		$exp = $nA * ($n + 1) / 2;
		$dev = abs($obs - $exp) - 1e-9;
		$s = ($seed & 0xffffffff) ?: 0x9e3779b9;
		$next = function () use (&$s): int {
			$x = $s;
			$x ^= ($x << 13) & 0xffffffff;
			$x ^= $x >> 17;
			$x ^= ($x << 5) & 0xffffffff;
			return $s = $x & 0xffffffff;
		};
		for ($w = 0; $w < 8; $w++) {
			$next();
		}
		$ge = 0;
		$idx = range(0, $n - 1);
		for ($i = 0; $i < $perms; $i++) {
			$sum = 0.0;
			for ($j = 0; $j < $nA; $j++) {
				$k = $j + $next() % ($n - $j);
				$tmp = $idx[$j];
				$idx[$j] = $idx[$k];
				$idx[$k] = $tmp;
				$sum += $ranks[$idx[$j]];
			}
			if (abs($sum - $exp) >= $dev) {
				$ge++;
			}
		}
		$lo = $delta;
		$hi = $delta;
		if ($boot > 0) {
			$ds = [];
			for ($i = 0; $i < $boot; $i++) {
				$ba = [];
				for ($j = 0; $j < $nA; $j++) {
					$ba[] = $a[$next() % $nA];
				}
				$bb = [];
				for ($j = 0; $j < $nB; $j++) {
					$bb[] = $b[$next() % $nB];
				}
				$ds[] = (float)Insights::median($ba) - (float)Insights::median($bb);
			}
			sort($ds);
			$lo = $ds[(int)floor(0.025 * ($boot - 1))];
			$hi = $ds[(int)ceil(0.975 * ($boot - 1))];
		}
		return ['cliff' => round(HabitLab::cliff($a, $b), 3), 'ci' => [round($lo, 2), round($hi, 2)], 'p' => round(($ge + 1) / ($perms + 1), 4)];
	}
}
