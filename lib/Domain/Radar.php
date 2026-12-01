<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/**
 * Body radar: one daily "strain" signal from several measurements at once, compared with the own robust normal.
 * Pure. The single hints of Insights::warnings react to one metric crossing a fixed line; the radar combines small
 * deviations that point the same way (resting heart rate up, HRV down, night SpO2 down, less sleep) – the pattern
 * that often shows up a day or two before you feel a cold or after a hard week.
 *
 * Per day and signal: z = direction × (value − median) / robust SD of the 57 days before (day −60 … day −4, the
 * last three days are left out so a starting episode does not hide itself), at least 14 values. Only deviations in
 * the strain direction count (max(0, z), capped at 4). Score = weighted mean over the available signals
 * (resting HR 0.4, HRV 0.3, SpO2 0.15, sleep 0.15), at least one of resting HR / HRV.
 * Levels: calm < 0.8 ≤ watch < 1.5 ≤ alert (alert needs two days in a row ≥ 1.2, otherwise watch).
 * Orientation only, never a diagnosis.
 */
final class Radar {
	/** signal => [column, direction, weight, minimum SD] */
	public const SIGNALS = [
		'rhr' => ['resting_hr', 1, 0.4, 1.5],
		'hrv' => ['hrv', -1, 0.3, 4.0],
		'spo2' => ['spo2_avg', -1, 0.15, 0.005],
		'sleep' => ['sleep_total', -1, 0.15, 30.0],
	];
	public const WATCH = 0.8;
	public const ALERT = 1.5;
	private const ALERT_PREV = 1.2;
	private const BASE_FROM = 60;
	private const BASE_TO = 4;
	private const MIN_BASE = 14;

	/** robust centre and spread: median and 1.4826 × median absolute deviation (at least $floor) */
	public static function robust(array $v, float $floor): ?array {
		if (count($v) < self::MIN_BASE) {
			return null;
		}
		$med = (float)Insights::median($v);
		$mad = (float)Insights::median(array_map(fn ($x) => abs($x - $med), $v));
		return [$med, max($floor, 1.4826 * $mad)];
	}

	public static function idx(string $day): int {
		return intdiv((int)gmmktime(12, 0, 0, (int)substr($day, 5, 2), (int)substr($day, 8, 2), (int)substr($day, 0, 4)), 86400);
	}

	/** @param array<int,array> $byIdx day number => row */
	private static function dayScore(array $byIdx, int $day): ?array {
		$z = [];
		$base = [];
		$val = [];
		foreach (self::SIGNALS as $k => [$col, $dir, , $floor]) {
			$v = $byIdx[$day][$col] ?? null;
			if ($v === null || ($col === 'sleep_total' && (int)$v < 120)) {
				continue;
			}
			$hist = [];
			for ($i = self::BASE_FROM; $i >= self::BASE_TO; $i--) {
				$x = $byIdx[$day - $i][$col] ?? null;
				if ($x !== null && !($col === 'sleep_total' && (int)$x < 120)) {
					$hist[] = (float)$x;
				}
			}
			$rb = self::robust($hist, $floor);
			if ($rb === null) {
				continue;
			}
			$z[$k] = round(max(-4.0, min(4.0, $dir * ((float)$v - $rb[0]) / $rb[1])), 2);
			$base[$k] = round($rb[0], 3);
			$val[$k] = round((float)$v, 3);
		}
		if (!isset($z['rhr']) && !isset($z['hrv'])) {
			return null;
		}
		$sum = 0.0;
		$w = 0.0;
		foreach ($z as $k => $zz) {
			$sum += self::SIGNALS[$k][2] * max(0.0, $zz);
			$w += self::SIGNALS[$k][2];
		}
		return ['score' => round($sum / $w, 2), 'z' => $z, 'base' => $base, 'value' => $val];
	}

	private static function level(?float $score, ?float $prev): string {
		if ($score === null) {
			return 'none';
		}
		if ($score >= self::ALERT) {
			return $prev !== null && $prev >= self::ALERT_PREV ? 'alert' : 'watch';
		}
		return $score >= self::WATCH ? 'watch' : 'calm';
	}

	/**
	 * @return array{level:string,day:?string,score:?float,days:list<array>,drivers:list<array>,signals:list<string>,episodes:array}|null
	 */
	public static function compute(array $rows, ?string $end = null, int $days = 21, int $historyDays = 365): ?array {
		if ($rows === []) {
			return null;
		}
		$end ??= $rows[count($rows) - 1]['day'];
		$byIdx = [];
		foreach ($rows as $r) {
			if ($r['day'] <= $end) {
				$byIdx[self::idx($r['day'])] = $r;
			}
		}
		$span = max($days, $historyDays);
		$series = [];
		$prev = null;
		$from = max($rows[0]['day'], Insights::addDays($end, -($span - 1)));
		for ($d = $from; $d <= $end; $d = Insights::addDays($d, 1)) {
			$i = self::idx($d);
			$s = isset($byIdx[$i]) ? self::dayScore($byIdx, $i) : null;
			$score = $s['score'] ?? null;
			$series[$d] = ['day' => $d, 'score' => $score, 'level' => self::level($score, $prev)] + ($s === null ? [] : ['z' => $s['z']]);
			$prev = $score;
			if ($s !== null) {
				$series[$d]['_s'] = $s;
			}
		}
		// episodes: runs of alert days within the history
		$episodes = [];
		$run = null;
		foreach ($series as $d => $p) {
			if ($p['level'] === 'alert') {
				$run = $run === null ? ['from' => $d, 'to' => $d, 'peak' => $p['score']] : ['from' => $run['from'], 'to' => $d, 'peak' => max($run['peak'], $p['score'])];
			} elseif ($p['level'] !== 'none' && $run !== null) {
				$episodes[] = $run;
				$run = null;
			}
		}
		if ($run !== null) {
			$episodes[] = $run;
		}
		// the current state: the newest scored day of the last 3 days
		$cur = null;
		foreach (array_reverse($series) as $p) {
			if ($p['day'] < Insights::addDays($end, -2)) {
				break;
			}
			if ($p['score'] !== null) {
				$cur = $p;
				break;
			}
		}
		$drivers = [];
		$signals = [];
		if ($cur !== null) {
			$s = $cur['_s'];
			$signals = array_keys($s['z']);
			foreach ($s['z'] as $k => $zz) {
				$drivers[] = ['key' => $k, 'z' => $zz, 'value' => $s['value'][$k], 'base' => $s['base'][$k]];
			}
			usort($drivers, fn ($a, $b) => $b['z'] <=> $a['z']);
		}
		$recent = array_map(function ($p) {
			unset($p['_s']);
			return $p;
		}, array_values(array_slice($series, -$days, null, true)));
		$past = array_values(array_filter($episodes, fn ($e) => $cur === null || $e['to'] < Insights::addDays($cur['day'], -$days)));
		return [
			'level' => $cur === null ? 'none' : $cur['level'],
			'day' => $cur['day'] ?? null,
			'score' => $cur['score'] ?? null,
			'days' => $recent,
			'drivers' => $drivers,
			'signals' => $signals,
			'episodes' => ['count' => count($past), 'last' => $past === [] ? null : $past[count($past) - 1]['from'], 'days' => $historyDays],
			'thresholds' => ['watch' => self::WATCH, 'alert' => self::ALERT],
		];
	}
}
