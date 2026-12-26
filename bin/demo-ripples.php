<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Synthetic data for Ripples: 420 days in which short nights, long workouts and evenings with alcohol leave a trace for a few
 * days. Nothing in it comes from a real person.
 *
 *   php bin/demo-ripples.php [end YYYY-MM-DD] > data.json            day rows, workouts and habit tags
 *   php bin/demo-ripples.php --demo tests/frontend/ripple-demo.json  server answers for the frontend test harness
 */

function ripplesDemo(string $end, int $days = 420): array {
	mt_srand(20261226);
	$noise = static function (float $sd): float {
		return sqrt(-2 * log((mt_rand(1, 1000000)) / 1000000)) * cos(2 * M_PI * mt_rand(0, 999999) / 1000000) * $sd;
	};
	$e = array_fill(0, $days + 8, ['resting_hr' => 0.0, 'hrv' => 0.0, 'sleep_total' => 0.0, 'steps' => 0.0, 'spo2' => 0.0]);
	$add = static function (int $i, string $m, array $by) use (&$e, $days): void {
		foreach ($by as $k => $v) {
			if ($i + $k < $days) {
				$e[$i + $k][$m] += $v;
			}
		}
	};
	$workouts = [];
	$habits = [];
	$startTs = strtotime($end . ' UTC') - ($days - 1) * 86400;
	$date = static fn (int $i): string => gmdate('Y-m-d', $startTs + $i * 86400);
	for ($i = 30; $i < $days; $i++) {
		if ($i % 13 === 5) {
			$add($i, 'sleep_total', [-135 + $noise(20)]);
			$add($i, 'resting_hr', [4.2, 3.4, 2.1, 0.6]);
			$add($i, 'hrv', [-11, -9, -6, -3.5, -1]);
			$add($i, 'steps', [-1900, -700]);
		}
		if ($i % 9 === 2) {
			$min = 72 + mt_rand(0, 35);
			$workouts[] = ['day' => $date($i), 'duration_min' => $min];
			$add($i, 'hrv', [1 => -8, 2 => -4]);
			$add($i, 'resting_hr', [1 => 2.8, 2 => 1.0]);
			$add($i, 'sleep_total', [1 => 34]);
		} elseif ($i % 4 === 1) {
			$workouts[] = ['day' => $date($i), 'duration_min' => 28 + mt_rand(0, 12)];
		}
		if ($i % 17 === 11) {
			$habits[$date($i)] = ['alcohol'];
			$add($i, 'resting_hr', [1 => 5.5, 2 => 2.4]);
			$add($i, 'hrv', [1 => -13, 2 => -7, 3 => -2]);
			$add($i, 'spo2', [1 => -0.9]);
		}
	}
	$rows = [];
	for ($i = 0; $i < $days; $i++) {
		$free = in_array(gmdate('N', $startTs + $i * 86400), ['6', '7'], true);
		$rows[] = ['day' => $date($i),
			'resting_hr' => round(55 + $noise(1.1) + $e[$i]['resting_hr'], 1),
			'hrv' => round(56 + $noise(4.0) + $e[$i]['hrv'], 1),
			'sleep_total' => (int)round(440 + $noise(18) + ($free ? 14 : 0) + $e[$i]['sleep_total']),
			'steps' => (int)max(900, round(8200 + $noise(1100) + $e[$i]['steps'] + ($i % 23 === 7 ? 9000 : 0))),
			'spo2_avg' => round((96.4 + $noise(0.28) + $e[$i]['spo2']) / 100, 4)];
	}
	mt_srand();
	return ['rows' => $rows, 'workouts' => $workouts, 'habits' => $habits];
}

if (PHP_SAPI === 'cli' && isset($argv) && realpath($argv[0]) === __FILE__) {
	if (($argv[1] ?? '') !== '--demo') {
		echo json_encode(ripplesDemo($argv[1] ?? gmdate('Y-m-d', time() - 86400)), JSON_THROW_ON_ERROR), "\n";
		exit;
	}
	require __DIR__ . '/../tests/bootstrap.php';
	$d = ripplesDemo('2026-12-25');
	$build = static fn (?string $t, ?array $rows = null, ?array $habits = null, ?array $workouts = null): array => \OCA\HealthCheck\Domain\Ripples::build($rows ?? $d['rows'], $workouts ?? $d['workouts'], $habits ?? $d['habits'], '2026-12-26', $t);
	$quiet = array_map(static fn (array $r): array => ['day' => $r['day'], 'resting_hr' => 55, 'hrv' => 56, 'sleep_total' => 440, 'steps' => 8000, 'spo2_avg' => 0.96], $d['rows']);
	$out = ['default' => $build(null), 'long_workout' => $build('long_workout'), 't:alcohol' => $build('t:alcohol'), 'many_steps' => $build('many_steps'),
		'none' => $build('long_workout', $quiet), 'few' => $build('t:sauna_cold', null, $d['habits'] + ['2026-12-01' => ['sauna_cold'], '2026-11-01' => ['sauna_cold']]),
		'noevents' => $build(null, $quiet, [], []), 'history' => $build(null, array_slice($d['rows'], -20)), 'empty' => $build(null, [], [], [])];
	file_put_contents($argv[2], json_encode($out, JSON_THROW_ON_ERROR));
}
