<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/**
 * Personal challenge ("Sfida personale"): pick one daily metric and a target for 7, 14 or 30 days.
 * Pure computation from the person's own daily rows; nothing stored here (the challenge settings live in
 * the app's user values). Neutral, non-medical wording: a target reached or not is never a judgement.
 */
final class Challenge {
	public const METRICS = ['steps', 'sleep_total'];
	public const LENGTHS = [7, 14, 30];
	private const LIMITS = [
		'steps' => [500.0, 100000.0],
		'sleep_total' => [180.0, 720.0],
	];

	/** @return array{metric:string,target:float,days:int,start:string}|null */
	public static function sanitize(string $metric, mixed $target, mixed $days): ?array {
		if (!in_array($metric, self::METRICS, true)) {
			return null;
		}
		if (!is_numeric($target) || !is_numeric($days)) {
			return null;
		}
		$target = (float)$target;
		$days = (int)$days;
		[$min, $max] = self::LIMITS[$metric];
		if ($target < $min || $target > $max || !in_array($days, self::LENGTHS, true)) {
			return null;
		}
		return ['metric' => $metric, 'target' => round($target), 'days' => $days];
	}

	/**
	 * Suggested targets from the last 28 days with data: median rounded up to a gentle next step
	 * (steps to the next 500, sleep to the next 5 minutes). Null when there is no data.
	 *
	 * @param array<int,array<string,mixed>> $rows
	 * @return array{steps:?int,sleep_total:?int}
	 */
	public static function suggest(array $rows, string $today): array {
		$from = Insights::addDays($today, -27);
		$vals = ['steps' => [], 'sleep_total' => []];
		foreach ($rows as $r) {
			$day = (string)($r['day'] ?? '');
			if ($day < $from || $day > $today) {
				continue;
			}
			foreach (self::METRICS as $m) {
				if (isset($r[$m]) && is_numeric($r[$m])) {
					$vals[$m][] = (float)$r[$m];
				}
			}
		}
		$out = ['steps' => null, 'sleep_total' => null];
		foreach (self::METRICS as $m) {
			if ($vals[$m] === []) {
				continue;
			}
			$med = self::median($vals[$m]);
			$out[$m] = $m === 'steps'
				? (int)(ceil($med / 500.0) * 500)
				: (int)(ceil($med / 5.0) * 5);
		}
		return $out;
	}

	/**
	 * @param array<int,array<string,mixed>> $rows daily rows (any range; only dates inside the challenge are used)
	 * @param array{metric:string,target:float|int,days:int,start:string} $challenge
	 * @return array<string,mixed>
	 */
	public static function build(array $rows, array $challenge, string $today): array {
		$metric = (string)$challenge['metric'];
		$target = (float)$challenge['target'];
		$days = max(1, (int)$challenge['days']);
		$start = (string)$challenge['start'];
		$byDay = [];
		foreach ($rows as $r) {
			if (isset($r['day'])) {
				$byDay[(string)$r['day']] = $r;
			}
		}
		$list = [];
		$metDays = 0;
		$withData = 0;
		$elapsed = 0;
		$maxStreak = 0;
		$curRun = 0;
		$todayValue = null;
		$todayMet = false;
		$end = $start;
		for ($i = 0; $i < $days; $i++) {
			$day = Insights::addDays($start, $i);
			$end = $day;
			$future = $day > $today;
			$raw = $byDay[$day][$metric] ?? null;
			$value = ($raw !== null && is_numeric($raw)) ? (float)$raw : null;
			$met = $value !== null && $value >= $target;
			if (!$future) {
				$elapsed++;
				if ($value !== null) {
					$withData++;
				}
				if ($met) {
					$metDays++;
					$curRun++;
					if ($curRun > $maxStreak) {
						$maxStreak = $curRun;
					}
				} else {
					$curRun = 0;
				}
			}
			if ($day === $today) {
				$todayValue = $value;
				$todayMet = $met;
			}
			$list[] = ['day' => $day, 'value' => $value, 'met' => $met, 'future' => $future];
		}
		$status = $today < $start ? 'upcoming' : ($today > $end ? 'ended' : 'active');
		// current streak: consecutive met days counting backwards from today (or the last day of an ended challenge)
		$streakFrom = $status === 'ended' ? $days - 1 : $elapsed - 1;
		$streak = 0;
		for ($i = $streakFrom; $i >= 0; $i--) {
			if (!empty($list[$i]['met'])) {
				$streak++;
			} else {
				break;
			}
		}
		return [
			'metric' => $metric,
			'target' => $target,
			'days' => $days,
			'start' => $start,
			'end' => $end,
			'today' => $today,
			'status' => $status,
			'elapsed' => $elapsed,
			'metDays' => $metDays,
			'daysWithData' => $withData,
			'percent' => $days > 0 ? (int)round(100 * $metDays / $days) : 0,
			'currentStreak' => $streak,
			'bestStreak' => $maxStreak,
			'todayValue' => $todayValue,
			'todayMet' => $todayMet,
			'items' => $list,
		];
	}

	/**
	 * @param array<int,float> $values
	 */
	private static function median(array $values): float {
		sort($values);
		$n = count($values);
		$mid = intdiv($n, 2);
		return $n % 2 === 1 ? $values[$mid] : ($values[$mid - 1] + $values[$mid]) / 2.0;
	}
}
