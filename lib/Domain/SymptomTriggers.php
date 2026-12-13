<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/**
 * Trigger detective: which habits come before the days with a complaint. Pure and deterministic (no random numbers).
 * It only counts: "of the days that followed a short night, N% had the complaint, of the other days M%". No causal wording, no medical conclusion.
 *
 * Days: the analysis starts on the first day the person logged anything (earlier days are unknown, not "clean") and ends on $to.
 *  - symptom day (for a region, or "any"): severity >= 4;
 *  - clean day: no entry with severity >= 1 for it, and not the current day (it may not be logged yet);
 *  - days with only mild entries (1-3) are left out, they are neither.
 * Factors of a day D (a night is stored on the wake-up day, so "the night before D" is the row of D):
 *  - sleep_short: sleep of the night before D under 6h30, or under the own 25th percentile (but never counted below 7h);
 *  - sleep_late:  bedtime of the night before D later than the own 75th percentile and later than 23:00 (needs 14 nights with a start time);
 *  - rhr_high:    resting heart rate of D-1 above the own mean + 1 standard deviation (needs 14 values);
 *  - load_high:   workout minutes of D-1 and D-2 above the own 75th percentile of that sum and at least 20 min (needs workouts on 5 days);
 *  - steps_low:   steps of D-1 under the own 25th percentile (needs 14 values).
 * A factor is judged only on days where its data exists. Per (region, factor): with = days where the factor was present, without = days where
 * it was not; rate = share of those days that were symptom days; lift = rate with / rate without (a rate of 0 without is counted as
 * 0.5 / (n + 1), so that the lift stays finite). Shown: lift >= 1.5, at least 5 days (and 3 symptom days) with and 5 days without; best 5 by lift.
 * Ready only with at least 8 symptom days and 8 clean days in the window.
 */
final class SymptomTriggers {
	public const NEED_SYMPTOM_DAYS = 8;
	public const NEED_CLEAN_DAYS = 8;
	public const MIN_WITH = 5;
	public const MIN_WITHOUT = 5;
	public const MIN_HITS = 3;
	public const MIN_LIFT = 1.5;
	public const MAX_ITEMS = 5;
	public const MIN_REGION_DAYS = 5;
	public const SHORT_SLEEP_MIN = 390;
	public const SHORT_SLEEP_CAP = 420;
	public const LATE_BED_MIN = 180; // minutes after 20:00 = 23:00
	public const LOAD_MIN = 20;
	public const MIN_SAMPLES = 14;
	public const FACTORS = ['sleep_short', 'rhr_high', 'load_high', 'steps_low', 'sleep_late'];

	/** linear-interpolated percentile (p in 0..1) of a non-empty list */
	public static function percentile(array $v, float $p): float {
		sort($v);
		$n = count($v);
		if ($n === 1) {
			return (float)$v[0];
		}
		$pos = $p * ($n - 1);
		$lo = (int)floor($pos);
		$hi = min($n - 1, $lo + 1);
		return $v[$lo] + ($v[$hi] - $v[$lo]) * ($pos - $lo);
	}

	/** minutes after 20:00 of a sleep start timestamp in the given time zone */
	public static function bedMinutes(int $ts, string $tz): int {
		try {
			$z = new \DateTimeZone($tz);
		} catch (\Throwable) {
			$z = new \DateTimeZone('UTC');
		}
		$t = (new \DateTimeImmutable('@' . $ts))->setTimezone($z);
		$m = (int)$t->format('G') * 60 + (int)$t->format('i') - 20 * 60;
		return $m < 0 ? $m + 24 * 60 : $m;
	}

	/**
	 * @param list<array> $entries symptom entries (day, region, severity)
	 * @param list<array> $rows daily rows (day, sleep_total, sleep_start, resting_hr, steps), also some days before $from
	 * @param list<array> $workouts (day, duration_min)
	 * @return array{ready:bool,need:array{symptom_days:int,clean_days:int},have:array{symptom_days:int,clean_days:int},items:list<array>}
	 */
	public static function compute(array $entries, array $rows, array $workouts, string $from, string $to, string $tz = 'UTC'): array {
		$need = ['symptom_days' => self::NEED_SYMPTOM_DAYS, 'clean_days' => self::NEED_CLEAN_DAYS];
		$first = null;
		$sev = []; // day => region => severity (max of the day)
		foreach ($entries as $e) {
			if ($e['day'] > $to) {
				continue;
			}
			$first = $first === null ? $e['day'] : min($first, $e['day']);
			$sev[$e['day']][$e['region']] = max($sev[$e['day']][$e['region']] ?? 0, (int)$e['severity']);
		}
		$empty = ['ready' => false, 'need' => $need, 'have' => ['symptom_days' => 0, 'clean_days' => 0], 'items' => []];
		if ($first === null) {
			return $empty;
		}
		$start = max($from, $first);
		$lastClean = Insights::addDays($to, -1);
		$cls = function (string $day, ?string $region) use ($sev, $lastClean): ?string {
			$vals = $region === null ? ($sev[$day] ?? []) : (isset($sev[$day][$region]) ? [$sev[$day][$region]] : []);
			$max = $vals === [] ? 0 : max($vals);
			if ($max >= Symptoms::SYMPTOM_SEVERITY) {
				return 'hit';
			}
			if ($max >= 1) {
				return null; // mild
			}
			return $day <= $lastClean ? 'clean' : null;
		};
		$days = [];
		for ($d = $start; $d <= $to; $d = Insights::addDays($d, 1)) {
			$days[] = $d;
		}
		$have = ['symptom_days' => 0, 'clean_days' => 0];
		foreach ($days as $d) {
			$c = $cls($d, null);
			if ($c === 'hit') {
				$have['symptom_days']++;
			} elseif ($c === 'clean') {
				$have['clean_days']++;
			}
		}
		$ready = $have['symptom_days'] >= $need['symptom_days'] && $have['clean_days'] >= $need['clean_days'];
		if (!$ready) {
			return ['ready' => false, 'need' => $need, 'have' => $have, 'items' => []];
		}

		$by = [];
		foreach ($rows as $r) {
			if (isset($r['day'])) {
				$by[(string)$r['day']] = $r;
			}
		}
		$statFrom = Insights::addDays($start, -2);
		$col = function (string $c) use ($by, $statFrom, $to): array {
			$out = [];
			foreach ($by as $d => $r) {
				if ($d >= $statFrom && $d <= $to && isset($r[$c]) && is_numeric($r[$c])) {
					$out[] = (float)$r[$c];
				}
			}
			return $out;
		};
		$sleepV = $col('sleep_total');
		$sleepCut = (float)self::SHORT_SLEEP_MIN;
		if (count($sleepV) >= self::MIN_SAMPLES) {
			$sleepCut = max($sleepCut, min(self::percentile($sleepV, 0.25), (float)self::SHORT_SLEEP_CAP));
		}
		$bed = [];
		foreach ($by as $d => $r) {
			if ($d >= $statFrom && $d <= $to && isset($r['sleep_start']) && is_numeric($r['sleep_start']) && (int)$r['sleep_start'] > 0) {
				$bed[$d] = self::bedMinutes((int)$r['sleep_start'], $tz);
			}
		}
		$bedCut = count($bed) >= self::MIN_SAMPLES ? max((float)self::LATE_BED_MIN, self::percentile(array_values($bed), 0.75)) : null;
		$rhrV = $col('resting_hr');
		$rhrCut = null;
		if (count($rhrV) >= self::MIN_SAMPLES) {
			$mean = array_sum($rhrV) / count($rhrV);
			$sd = sqrt(array_sum(array_map(fn ($x) => ($x - $mean) ** 2, $rhrV)) / count($rhrV));
			$rhrCut = $mean + max($sd, 1.0);
		}
		$stepsV = array_values(array_filter($col('steps'), fn ($x) => $x > 0));
		$stepsCut = count($stepsV) >= self::MIN_SAMPLES ? self::percentile($stepsV, 0.25) : null;
		$wmin = [];
		foreach ($workouts as $w) {
			if (isset($w['day'], $w['duration_min'])) {
				$wmin[(string)$w['day']] = ($wmin[(string)$w['day']] ?? 0.0) + (float)$w['duration_min'];
			}
		}
		$loadOf = fn (string $d) => ($wmin[Insights::addDays($d, -1)] ?? 0.0) + ($wmin[Insights::addDays($d, -2)] ?? 0.0);
		$loadCut = null;
		if (count($wmin) >= 5) {
			$sums = array_map($loadOf, $days);
			$loadCut = max((float)self::LOAD_MIN, self::percentile($sums, 0.75));
		}

		// factor value per day: true / false / null (no data)
		$factor = [];
		foreach ($days as $d) {
			$row = $by[$d] ?? null;
			$prev = $by[Insights::addDays($d, -1)] ?? null;
			$f = [];
			$f['sleep_short'] = $row !== null && isset($row['sleep_total']) && is_numeric($row['sleep_total']) ? (float)$row['sleep_total'] < $sleepCut : null;
			$f['sleep_late'] = $bedCut !== null && isset($bed[$d]) ? $bed[$d] > $bedCut : null;
			$f['rhr_high'] = $rhrCut !== null && $prev !== null && isset($prev['resting_hr']) && is_numeric($prev['resting_hr']) ? (float)$prev['resting_hr'] > $rhrCut : null;
			$f['load_high'] = $loadCut !== null ? $loadOf($d) > $loadCut : null;
			$f['steps_low'] = $stepsCut !== null && $prev !== null && isset($prev['steps']) && is_numeric($prev['steps']) && (float)$prev['steps'] > 0 ? (float)$prev['steps'] < $stepsCut : null;
			$factor[$d] = $f;
		}

		$regions = ['any'];
		$hitDays = [];
		foreach ($sev as $day => $byRegion) {
			if ($day < $start) {
				continue;
			}
			foreach ($byRegion as $region => $s) {
				if ($s >= Symptoms::SYMPTOM_SEVERITY) {
					$hitDays[$region] = ($hitDays[$region] ?? 0) + 1;
				}
			}
		}
		foreach (Symptoms::REGIONS as $r) {
			if (($hitDays[$r] ?? 0) >= self::MIN_REGION_DAYS) {
				$regions[] = $r;
			}
		}

		$items = [];
		foreach ($regions as $region) {
			foreach (self::FACTORS as $fi => $name) {
				$w = ['n' => 0, 'hit' => 0];
				$o = ['n' => 0, 'hit' => 0];
				foreach ($days as $d) {
					$fv = $factor[$d][$name];
					$c = $fv === null ? null : $cls($d, $region === 'any' ? null : $region);
					if ($c === null) {
						continue;
					}
					$g = $fv ? 'w' : 'o';
					if ($g === 'w') {
						$w['n']++;
						$w['hit'] += $c === 'hit' ? 1 : 0;
					} else {
						$o['n']++;
						$o['hit'] += $c === 'hit' ? 1 : 0;
					}
				}
				if ($w['n'] < self::MIN_WITH || $w['hit'] < self::MIN_HITS || $o['n'] < self::MIN_WITHOUT) {
					continue;
				}
				$rw = $w['hit'] / $w['n'];
				$ro = $o['hit'] / $o['n'];
				$lift = $rw / ($o['hit'] > 0 ? $ro : 0.5 / ($o['n'] + 1));
				if ($lift < self::MIN_LIFT) {
					continue;
				}
				$items[] = ['region' => $region, 'factor' => $name, 'with' => ['n' => $w['n'], 'rate' => round($rw, 2)], 'without' => ['n' => $o['n'], 'rate' => round($ro, 2)],
					'lift' => round($lift, 2), '_o' => [$region === 'any' ? -1 : (int)array_search($region, Symptoms::REGIONS, true), $fi]];
			}
		}
		usort($items, fn ($a, $b) => [-$a['lift'], -$a['with']['n'], $a['_o']] <=> [-$b['lift'], -$b['with']['n'], $b['_o']]);
		$items = array_map(function ($i) {
			unset($i['_o']);
			return $i;
		}, array_slice($items, 0, self::MAX_ITEMS));
		return ['ready' => true, 'need' => $need, 'have' => $have, 'items' => $items];
	}
}
