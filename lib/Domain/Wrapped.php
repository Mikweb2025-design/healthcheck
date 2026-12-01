<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/**
 * "Your year": the numbers behind the animated year-in-review story. Pure, aggregates only.
 * Every slide is computed here; the browser only animates it.
 */
final class Wrapped {
	public const MARATHON_KM = 42.195;

	/** years with at least 30 days of data, newest first */
	public static function years(array $rows): array {
		$n = [];
		foreach ($rows as $r) {
			$y = substr($r['day'], 0, 4);
			$n[$y] = ($n[$y] ?? 0) + 1;
		}
		$out = array_keys(array_filter($n, fn ($c) => $c >= 30));
		rsort($out);
		return array_map('intval', $out);
	}

	/** mean of a column over the first / last $n days with a value */
	private static function edges(array $rows, string $col, int $n = 30): ?array {
		$v = [];
		foreach ($rows as $r) {
			if (($r[$col] ?? null) !== null) {
				$v[] = (float)$r[$col];
			}
		}
		if (count($v) < 2 * min($n, 10)) {
			return null;
		}
		$k = min($n, intdiv(count($v), 2));
		$a = array_sum(array_slice($v, 0, $k)) / $k;
		$b = array_sum(array_slice($v, -$k)) / $k;
		return ['start' => round($a, 1), 'end' => round($b, 1), 'change' => round($b - $a, 1)];
	}

	/**
	 * @param array{birthYear:?int,sex:string} $profile
	 * @return array|null null when the year has no data
	 */
	public static function build(array $rows, array $workouts, array $goals, int $year, array $profile = ['birthYear' => null, 'sex' => ''], string $tz = 'Europe/Berlin'): ?array {
		$from = sprintf('%04d-01-01', $year);
		$to = sprintf('%04d-12-31', $year);
		$yr = Insights::range($rows, $from, $to);
		if ($yr === []) {
			return null;
		}
		$wy = array_values(array_filter($workouts, fn ($w) => $w['day'] >= $from && $w['day'] <= $to));
		$steps = Insights::values($yr, 'steps');
		$km = array_sum(Insights::values($yr, 'distance_m')) / 1000;
		$sleep = array_values(array_filter(Insights::values($yr, 'sleep_total'), fn ($v) => $v >= 120));

		// months: mean steps and sleep per month
		$months = [];
		foreach ($yr as $r) {
			$m = (int)substr($r['day'], 5, 2);
			$months[$m] ??= ['month' => $m, 'steps' => [], 'sleep' => []];
			if (($r['steps'] ?? null) !== null) {
				$months[$m]['steps'][] = (float)$r['steps'];
			}
			if (($r['sleep_total'] ?? null) !== null && (int)$r['sleep_total'] >= 120) {
				$months[$m]['sleep'][] = (float)$r['sleep_total'];
			}
		}
		ksort($months);
		$monthly = array_values(array_map(fn ($m) => ['month' => $m['month'],
			'steps' => $m['steps'] === [] ? null : (int)round(array_sum($m['steps']) / count($m['steps'])),
			'sleep' => $m['sleep'] === [] ? null : (int)round(array_sum($m['sleep']) / count($m['sleep']))], $months));
		$best = null;
		foreach ($monthly as $m) {
			if ($m['steps'] !== null && ($best === null || $m['steps'] > $best['steps'])) {
				$best = $m;
			}
		}
		// weekday with the most steps on average (0 = Monday)
		$wd = array_fill(0, 7, []);
		foreach ($yr as $r) {
			if (($r['steps'] ?? null) !== null) {
				$wd[(int)(new \DateTimeImmutable($r['day']))->format('N') - 1][] = (float)$r['steps'];
			}
		}
		$wdAvg = array_map(fn ($v) => $v === [] ? 0 : array_sum($v) / count($v), $wd);
		$topWd = array_keys($wdAvg, max($wdAvg))[0];

		// bedtime: median sleep start (minutes after 20:00)
		$beds = [];
		$mids = [];
		$zone = new \DateTimeZone($tz);
		foreach ($yr as $r) {
			$b = Correlations::bedMinutes($r);
			if ($b !== null) {
				$beds[] = $b;
			}
			$m = BodyAge::midpoint($r, $zone);
			if ($m !== null) {
				$mids[] = $m;
			}
		}
		$bed = $beds === [] ? null : (int)round((float)Insights::median($beds));

		// sports
		$by = [];
		foreach ($wy as $w) {
			$a = (string)$w['activity'];
			$by[$a] = ['activity' => $a, 'count' => ($by[$a]['count'] ?? 0) + 1, 'minutes' => ($by[$a]['minutes'] ?? 0) + (float)$w['duration_min'],
				'km' => ($by[$a]['km'] ?? 0) + (($w['distance_m'] ?? null) === null ? 0 : (float)$w['distance_m'] / 1000)];
		}
		usort($by, fn ($a, $b) => $b['minutes'] <=> $a['minutes']);
		$sports = array_map(fn ($s) => ['activity' => $s['activity'], 'count' => $s['count'], 'hours' => round($s['minutes'] / 60, 1), 'km' => round($s['km'], 1)], array_slice($by, 0, 3));
		$wkDays = count(array_unique(array_column($wy, 'day')));

		$records = Infographic::records($yr, $wy);
		$age = null;
		$hist = BodyAge::history(Insights::range($rows, '0000-00-00', $to), $profile, 13, min($to, $rows[count($rows) - 1]['day']), $tz);
		$hist = array_values(array_filter($hist, fn ($h) => substr($h['day'], 0, 4) === (string)$year || $h['day'] === sprintf('%04d-12-31', $year - 1)));
		if (count($hist) >= 2) {
			$a = $hist[0];
			$b = $hist[count($hist) - 1];
			$age = ['from' => $a, 'to' => $b, 'scoreChange' => $b['score'] - $a['score'],
				'ageChange' => $a['bodyAge'] !== null && $b['bodyAge'] !== null ? round($b['bodyAge'] - $a['bodyAge'], 1) : null];
		}
		$radar = Radar::compute(Insights::range($rows, '0000-00-00', $to), min($to, $rows[count($rows) - 1]['day']), 1, 366);

		return [
			'year' => $year,
			'from' => $yr[0]['day'],
			'to' => $yr[count($yr) - 1]['day'],
			'daysWithData' => count($yr),
			'steps' => ['total' => (int)array_sum($steps), 'avg' => $steps === [] ? null : (int)round(array_sum($steps) / count($steps)),
				'goalDays' => count(array_filter($steps, fn ($s) => $s >= $goals['steps'])), 'goal' => (int)$goals['steps'], 'best' => $records['most_steps'],
				'streak' => Agent::streak($yr, 'steps', (float)$goals['steps'])['best']],
			'distance' => ['km' => round($km, 1), 'marathons' => round($km / self::MARATHON_KM, 1)],
			'sleep' => ['nights' => count($sleep), 'avg' => $sleep === [] ? null : (int)round(array_sum($sleep) / count($sleep)),
				'hours' => (int)round(array_sum($sleep) / 60), 'bedtime' => $bed, 'regularity' => count($mids) >= 10 ? (int)round((float)self::sdOf($mids)) : null,
				'goalNights' => count(array_filter($sleep, fn ($s) => $s >= $goals['sleep_min'])), 'best' => $records['best_sleep']],
			'workouts' => ['count' => count($wy), 'hours' => round(array_sum(array_column($wy, 'duration_min')) / 60, 1), 'days' => $wkDays, 'top' => $sports],
			'heart' => ['resting' => self::edges($yr, 'resting_hr'), 'lowest' => $records['lowest_rhr'], 'vo2max' => self::edges($yr, 'vo2max', 3),
				'hrv' => self::edges($yr, 'hrv')],
			'months' => $monthly,
			'bestMonth' => $best,
			'topWeekday' => $topWd,
			'kcal' => (int)round(array_sum(Insights::values($yr, 'active_kcal'))),
			'bodyAge' => $age,
			'radar' => $radar === null ? null : ['episodes' => $radar['episodes']['count'] + ($radar['level'] === 'alert' ? 1 : 0)],
		];
	}

	private static function sdOf(array $v): ?float {
		if (count($v) < 2) {
			return null;
		}
		$m = array_sum($v) / count($v);
		return sqrt(array_sum(array_map(fn ($x) => ($x - $m) ** 2, $v)) / (count($v) - 1));
	}
}
