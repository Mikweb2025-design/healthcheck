<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Usage: php bin/demo-turns.php
 * Writes tests/frontend/turns-demo.json: the exact answer of GET /api/turns for a made-up person (synthetic data only: 95 weeks of days with
 * deliberate level shifts, a fixed date 2026-12-17 and a fixed ripple, so the file is the same on every run) plus variants for the browser
 * harness (no data, 13 weeks = too short, steady = enough data and no turning point). Uses the same domain code as the endpoint.
 */

require __DIR__ . '/../tests/bootstrap.php';

use OCA\HealthCheck\Domain\Insights;
use OCA\HealthCheck\Domain\TurningPoints;

const TODAY = '2026-12-17'; // a Thursday
const MONDAY = '2026-12-14'; // Monday of the current week
const WEEKS = 95;

final class TurnDemo {
	/** deterministic ripple, no randomness */
	public static function wave(int $i): float {
		return sin($i * 1.7) * 0.6 + cos($i * 0.9) * 0.4;
	}

	/**
	 * @param array<string, list<float>> $levels metric => level per week
	 * @return list<array>
	 */
	public static function rows(array $levels, int $weeks = WEEKS): array {
		$start = Insights::addDays(MONDAY, -7 * ($weeks - 1));
		$rows = [];
		for ($w = 0; $w < $weeks; $w++) {
			for ($d = 0; $d < 7; $d++) {
				$day = Insights::addDays($start, $w * 7 + $d);
				if ($day > TODAY) {
					continue;
				}
				$i = $w * 7 + $d;
				$wave = self::wave($i);
				$row = ['day' => $day];
				foreach ($levels as $m => $lv) {
					switch ($m) {
						case 'resting_hr': $row[$m] = round($lv[$w] + $wave * 0.8, 1); break;
						case 'hrv': $row[$m] = round($lv[$w] + $wave * 2.6, 1); break;
						case 'sleep_total': $row[$m] = (int)round($lv[$w] + $wave * 9); break;
						case 'steps': $row[$m] = (int)max(1200, round($lv[$w] + $wave * 620)); break;
						case 'weight': $row[$m] = round($lv[$w] + $wave * 0.28, 1); break;
						case 'spo2_avg': $row[$m] = round($lv[$w] + $wave * 0.11, 3); break;
					}
				}
				$rows[] = $row;
			}
		}
		return $rows;
	}

	/** @return list<float> $a up to $turn, $b from $turn on */
	public static function level(float $a, float $b, int $turn, int $weeks = WEEKS): array {
		$o = [];
		for ($w = 0; $w < $weeks; $w++) {
			$o[] = $w < $turn ? $a : $b;
		}
		return $o;
	}

	/** @param list<array{0:int,1:float}> $blocks [start week, level] ascending */
	public static function blocks(array $blocks, int $weeks = WEEKS): array {
		$o = [];
		for ($w = 0; $w < $weeks; $w++) {
			$lv = $blocks[0][1];
			foreach ($blocks as $b) {
				if ($w >= $b[0]) {
					$lv = $b[1];
				}
			}
			$o[] = $lv;
		}
		return $o;
	}
}

// ---------------- full: shifts in five metrics, SpO2 stays steady ----------------
$full = [
	'resting_hr' => [60.5, 55.2, 58.4, 53.6], // turns at weeks 25, 59, 90
	'hrv' => [42.0, 54.0, 47.0, 61.0],        // turns at weeks 25, 59, 90
	'sleep_total' => [405.0, 452.0],           // turn at week 41
	'steps' => [6900.0, 8600.0, 10400.0],      // turns at weeks 20, 60
	'weight' => [84.0, 79.5, 81.8],            // turns at weeks 30, 65
	'spo2_avg' => [0.972],                     // measured as a fraction here, steady
];
$blocks = function (array $levels) {
	$edges = [25, 59, 90];
	$o = [];
	for ($w = 0; $w < WEEKS; $w++) {
		$idx = 0;
		foreach ($edges as $e) {
			if ($w >= $e) {
				$idx++;
			}
		}
		$o[$w] = $levels[min($idx, count($levels) - 1)];
	}
	return $o;
};
$levels = [
	'resting_hr' => $blocks($full['resting_hr']),
	'hrv' => $blocks($full['hrv']),
	'sleep_total' => TurnDemo::level(405.0, 452.0, 41),
	'steps' => TurnDemo::blocks([[0, 6900.0], [20, 8600.0], [60, 10400.0]]),
	'weight' => TurnDemo::blocks([[0, 84.0], [30, 79.5], [65, 81.8]]),
	'spo2_avg' => array_fill(0, WEEKS, 0.972),
];
$rows = TurnDemo::rows($levels);

// a few nonsense readings the protection limits must keep out
$badDay = fn (int $back): string => Insights::addDays(TODAY, -$back);
foreach ($rows as &$row) {
	if ($row['day'] === $badDay(400)) {
		$row['resting_hr'] = 24.0;
	}
	if ($row['day'] === $badDay(300)) {
		$row['hrv'] = 480.0;
	}
	if ($row['day'] === $badDay(200)) {
		$row['sleep_total'] = 905;
	}
}
unset($row);

// ---------------- short: the last 13 weeks only (not enough for two 8-week windows) ----------------
$shortRows = array_values(array_filter($rows, fn ($r) => $r['day'] >= Insights::addDays(TODAY, -90)));

// ---------------- steady: 30 weeks, enough history, nothing shifts ----------------
$flatLevels = [
	'resting_hr' => array_fill(0, 30, 57.0),
	'hrv' => array_fill(0, 30, 48.0),
	'sleep_total' => array_fill(0, 30, 430.0),
	'steps' => array_fill(0, 30, 8000.0),
	'weight' => array_fill(0, 30, 80.0),
	'spo2_avg' => array_fill(0, 30, 0.968),
];
$steadyRows = TurnDemo::rows($flatLevels, 30);

// ---------------- partial: the same person without HRV (one metric has no data at all) ----------------
$partialRows = array_map(static function (array $r): array {
	unset($r['hrv']);
	return $r;
}, $rows);
$doc = [
	'full' => TurningPoints::build($rows, TODAY),
	'partial' => TurningPoints::build($partialRows, TODAY),
	'empty' => TurningPoints::build([], TODAY),
	'short' => TurningPoints::build($shortRows, TODAY),
	'steady' => TurningPoints::build($steadyRows, TODAY),
];
$json = json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
file_put_contents(__DIR__ . '/../tests/frontend/turns-demo.json', $json);
$f = $doc['full'];
fprintf(STDOUT, "tests/frontend/turns-demo.json: %d days with data, %d changes, biggest=%s (%s), missing=%s\n", $f['daysWithData'], $f['count'], $f['biggest']['key'] ?? '-', ($f['biggest']['delta'] ?? '') . ' ' . ($f['biggest']['unit'] ?? ''), implode(',', $f['missing']));
foreach ($f['metrics'] as $m) {
	fprintf(STDOUT, "  %-12s %-12s weeks=%2d changes=%d", $m['key'], $m['status'], $m['weeks'], count($m['changes']));
	foreach ($m['changes'] as $c) {
		fprintf(STDOUT, " | %s %s→%s (%s %s z=%s %s)", $c['day'], (string)$c['before'], (string)$c['after'], (string)$c['delta'], $c['dir'], (string)$c['z'], $c['confidence']);
	}
	fprintf(STDOUT, "\n");
}
foreach (['short', 'steady'] as $v) {
	fprintf(STDOUT, "  %s: hasData=%s ready=%s count=%d\n", $v, $doc[$v]['hasData'] ? 'Y' : 'n', $doc[$v]['ready'] ? 'Y' : 'n', $doc[$v]['count']);
}
