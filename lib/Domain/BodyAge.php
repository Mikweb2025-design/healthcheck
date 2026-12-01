<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/**
 * Body age: an estimate of how old the body "behaves", from six transparent factors of the last 30 days. Pure.
 *
 * Each factor gives years (negative = younger than the calendar age):
 * - VO2max: fitness age = the age at which the population mean VO2max equals yours (linear approximation of
 *   published population norms, e.g. the HUNT fitness study: men 62.5 − 0.42·age, women 50.5 − 0.33·age);
 *   half of (fitness age − age) counts, at most ±7.5 years.
 * - Resting heart rate (30-day median): (bpm − 62) × 0.25, −3 … +4.
 * - HRV (SDNN, 30-day median) against an age-typical value (75 − 0.65·age ms): relative gap × 8, −3 … +4.
 * - Sleep duration (30-day mean): 7–9 h → −1; shorter +1.5 per missing hour, longer +1 per extra hour (max +3).
 * - Sleep regularity: standard deviation of the sleep midpoint; (sd − 45 min) / 30, −1.5 … +3.
 * - Steps (30-day mean): (7,500 − steps) / 1,500, −3 … +3.
 * Body age = calendar age + sum of the years (at least 3 factors). Without a birth year a reference age of 40 is used
 * only for the points of the age-dependent factors; no body age is shown then. Orientation, never a diagnosis.
 */
final class BodyAge {
	public const WINDOW = 30;
	public const REF_AGE = 40;
	public const FACTORS = ['vo2max', 'resting_hr', 'hrv', 'sleep_duration', 'sleep_regularity', 'steps'];
	private const MIN_FACTORS = 3;

	/** @return array{birthYear:?int,sex:string} */
	public static function profile(mixed $birthYear, mixed $sex, int $currentYear): array {
		$y = is_numeric($birthYear) ? (int)$birthYear : null;
		$valid = $y !== null && $y >= $currentYear - 110 && $y <= $currentYear - 10;
		return ['birthYear' => $valid ? $y : null, 'sex' => in_array($sex, ['f', 'm'], true) ? (string)$sex : ''];
	}

	private static function clamp(float $v, float $lo, float $hi): float {
		return max($lo, min($hi, $v));
	}

	/** expected VO2max for age and sex ('' = mean of both) */
	public static function expectedVo2(float $age, string $sex): float {
		return match ($sex) {
			'm' => 62.5 - 0.42 * $age,
			'f' => 50.5 - 0.33 * $age,
			default => 56.5 - 0.375 * $age,
		};
	}

	/** the age at which the population mean equals $vo2 (18 … 90) */
	public static function fitnessAge(float $vo2, string $sex): float {
		[$a, $b] = match ($sex) {
			'm' => [62.5, 0.42],
			'f' => [50.5, 0.33],
			default => [56.5, 0.375],
		};
		return self::clamp(($a - $vo2) / $b, 18, 90);
	}

	/** minutes after 12:00 local of the middle of the night (so midnight is 720, no wrap-around) */
	public static function midpoint(array $r, \DateTimeZone $tz): ?float {
		if (($r['sleep_start'] ?? null) === null || ($r['sleep_end'] ?? null) === null || (int)$r['sleep_end'] <= (int)$r['sleep_start']) {
			return null;
		}
		$mid = intdiv((int)$r['sleep_start'] + (int)$r['sleep_end'], 2);
		$t = (new \DateTimeImmutable('@' . $mid))->setTimezone($tz);
		$m = (int)$t->format('G') * 60 + (int)$t->format('i') - 12 * 60;
		return (float)($m < 0 ? $m + 1440 : $m);
	}

	private static function sd(array $v): ?float {
		if (count($v) < 2) {
			return null;
		}
		$m = array_sum($v) / count($v);
		return sqrt(array_sum(array_map(fn ($x) => ($x - $m) ** 2, $v)) / (count($v) - 1));
	}

	private static function status(float $years): string {
		return $years <= -0.75 ? 'good' : ($years >= 0.75 ? 'work' : 'ok');
	}

	/**
	 * @param array{birthYear:?int,sex:string} $profile
	 * @return array{day:string,age:?int,bodyAge:?float,diff:?float,score:?int,factors:list<array>,missing:list<string>,needsProfile:bool}|null
	 */
	public static function compute(array $rows, array $profile, ?string $end = null, string $tz = 'Europe/Berlin'): ?array {
		if ($rows === []) {
			return null;
		}
		$end ??= $rows[count($rows) - 1]['day'];
		$win = Insights::range($rows, Insights::addDays($end, -(self::WINDOW - 1)), $end);
		if ($win === []) {
			return null;
		}
		$age = $profile['birthYear'] !== null ? (int)substr($end, 0, 4) - (int)$profile['birthYear'] : null;
		$refAge = (float)($age ?? self::REF_AGE);
		$sex = $profile['sex'] ?? '';
		$zone = new \DateTimeZone($tz);
		$f = [];

		// VO2max: the latest value of the last 120 days (watches estimate it only now and then)
		$vRow = Insights::latestWith($rows, ['vo2max'], $end);
		if ($vRow !== null && $vRow['day'] >= Insights::addDays($end, -119)) {
			$vo2 = (float)$vRow['vo2max'];
			$fa = self::fitnessAge($vo2, $sex);
			$f['vo2max'] = ['value' => round($vo2, 1), 'unit' => 'ml/kg/min', 'years' => self::clamp(($fa - $refAge) / 2, -7.5, 7.5),
				'ref' => round(self::expectedVo2($refAge, $sex), 1), 'fitnessAge' => $age === null ? null : (int)round($fa), 'n' => 1];
		}
		$rhr = Insights::values($win, 'resting_hr');
		if (count($rhr) >= 7) {
			$m = (float)Insights::median($rhr);
			$f['resting_hr'] = ['value' => round($m, 1), 'unit' => 'bpm', 'years' => self::clamp(($m - 62) * 0.25, -3, 4), 'ref' => 62, 'n' => count($rhr)];
		}
		$hrv = Insights::values($win, 'hrv');
		if (count($hrv) >= 7) {
			$m = (float)Insights::median($hrv);
			$exp = max(20.0, 75 - 0.65 * $refAge);
			$f['hrv'] = ['value' => round($m, 1), 'unit' => 'ms', 'years' => self::clamp(($exp - $m) / $exp * 8, -3, 4), 'ref' => round($exp, 1), 'n' => count($hrv)];
		}
		$sl = array_values(array_filter(Insights::values($win, 'sleep_total'), fn ($v) => $v >= 120 && $v <= 900));
		if (count($sl) >= 10) {
			$a = array_sum($sl) / count($sl);
			$y = $a < 420 ? min(3.0, (420 - $a) / 60 * 1.5) : ($a > 540 ? min(3.0, ($a - 540) / 60) : -1.0);
			$f['sleep_duration'] = ['value' => (int)round($a), 'unit' => 'min', 'years' => $y, 'ref' => [420, 540], 'n' => count($sl)];
		}
		$mids = [];
		foreach ($win as $r) {
			$m = self::midpoint($r, $zone);
			if ($m !== null) {
				$mids[] = $m;
			}
		}
		if (count($mids) >= 10) {
			$sd = (float)self::sd($mids);
			$f['sleep_regularity'] = ['value' => (int)round($sd), 'unit' => 'min', 'years' => self::clamp(($sd - 45) / 30, -1.5, 3), 'ref' => 45, 'n' => count($mids)];
		}
		// steps: complete days only (the newest day is usually cut off)
		$st = Insights::values(array_filter($win, fn ($r) => $r['day'] < $end), 'steps');
		if (count($st) >= 10) {
			$a = array_sum($st) / count($st);
			$f['steps'] = ['value' => (int)round($a), 'unit' => 'steps', 'years' => self::clamp((7500 - $a) / 1500, -3, 3), 'ref' => 7500, 'n' => count($st)];
		}

		$factors = [];
		$sum = 0.0;
		$pts = [];
		foreach (self::FACTORS as $k) {
			if (!isset($f[$k])) {
				continue;
			}
			$y = round($f[$k]['years'], 1);
			$sum += $y;
			$p = (int)round(self::clamp(60 - $f[$k]['years'] * 12, 0, 100));
			$pts[] = $p;
			$factors[] = ['key' => $k] + $f[$k] + ['years' => $y, 'points' => $p, 'status' => self::status($y)];
		}
		$enough = count($factors) >= self::MIN_FACTORS;
		$bodyAge = $enough && $age !== null ? round($age + $sum, 1) : null;
		return [
			'day' => $end,
			'age' => $age,
			'bodyAge' => $bodyAge,
			'diff' => $bodyAge === null ? null : round($bodyAge - $age, 1),
			'score' => $enough ? (int)round(array_sum($pts) / count($pts)) : null,
			'factors' => $factors,
			'missing' => array_values(array_diff(self::FACTORS, array_keys($f))),
			'needsProfile' => $age === null,
		];
	}

	/** body age and score at the end of each of the last $months months (oldest first; months without enough data are skipped) */
	public static function history(array $rows, array $profile, int $months = 12, ?string $end = null, string $tz = 'Europe/Berlin'): array {
		if ($rows === []) {
			return [];
		}
		$end ??= $rows[count($rows) - 1]['day'];
		$out = [];
		$first = $rows[0]['day'];
		for ($i = $months - 1; $i >= 0; $i--) {
			$monthEnd = $i === 0 ? $end : (new \DateTimeImmutable(substr($end, 0, 7) . '-01'))->modify('-' . ($i - 1) . ' month')->modify('-1 day')->format('Y-m-d');
			if ($monthEnd < Insights::addDays($first, 20)) {
				continue;
			}
			$c = self::compute($rows, $profile, $monthEnd, $tz);
			if ($c !== null && $c['score'] !== null) {
				$out[] = ['day' => $monthEnd, 'bodyAge' => $c['bodyAge'], 'score' => $c['score']];
			}
		}
		return $out;
	}
}
