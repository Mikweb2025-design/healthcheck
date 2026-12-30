<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Synthetic data for Constellations: 400 days of a fictional person with a few kinds of days. Nothing comes from a real person.
 *
 *   php bin/demo-constellations.php [end YYYY-MM-DD] > data.json              day rows, workouts and habit tags
 *   php bin/demo-constellations.php --demo tests/frontend/stars-demo.json     server answers for the frontend test harness
 */

function constellationsDemo(string $end, int $days = 400): array {
	mt_srand(20261230);
	$noise = static function (float $sd): float {
		return sqrt(-2 * log((mt_rand(1, 1000000)) / 1000000)) * cos(2 * M_PI * mt_rand(0, 999999) / 1000000) * $sd;
	};
	$startTs = strtotime($end . ' UTC') - ($days - 1) * 86400;
	// kind => [sleep, resting pulse, HRV, steps]
	$kinds = ['steady' => [440, 55, 55, 7600], 'active' => [455, 53.5, 63, 14500], 'short' => [335, 61, 40, 6200], 'slow' => [535, 54, 62, 3300]];
	$rows = [];
	$workouts = [];
	$habits = [];
	for ($i = 0; $i < $days; $i++) {
		$day = gmdate('Y-m-d', $startTs + $i * 86400);
		$wd = (int)gmdate('N', $startTs + $i * 86400);
		$r = mt_rand(0, 99);
		$kind = 'steady';
		if ($wd === 6) {
			$kind = $r < 60 ? 'active' : ($r < 75 ? 'short' : 'steady');
		} elseif ($wd === 7) {
			$kind = $r < 62 ? 'slow' : ($r < 75 ? 'active' : 'steady');
		} elseif ($r < 14) {
			$kind = 'short';
		} elseif ($r < 30) {
			$kind = 'active';
		} elseif ($r < 36) {
			$kind = 'slow';
		}
		// a more active last month, so the month view has something to show
		if ($i >= $days - 30 && $kind !== 'active' && mt_rand(0, 99) < 30) {
			$kind = 'active';
		}
		[$sl, $hr, $hv, $st] = $kinds[$kind];
		if (($kind === 'short' && mt_rand(0, 99) < 45) || mt_rand(0, 99) < 3) {
			$habits[$day] = ['alcohol'];
		}
		if ($kind === 'active' && mt_rand(0, 99) < 70) {
			$workouts[] = ['day' => $day, 'duration_min' => 45 + mt_rand(0, 50)];
		} elseif (mt_rand(0, 99) < 12) {
			$workouts[] = ['day' => $day, 'duration_min' => 30];
		}
		$rows[] = ['day' => $day,
			'sleep_total' => (int)round($sl + $noise(22)),
			'resting_hr' => round($hr + $noise(1.3), 1),
			'hrv' => $i % 31 === 9 ? null : round($hv + $noise(4.2), 1),
			'steps' => (int)max(900, round($st + $noise(1000))),
			'spo2_avg' => null];
	}
	mt_srand();
	return ['rows' => $rows, 'workouts' => $workouts, 'habits' => $habits];
}

if (PHP_SAPI === 'cli' && isset($argv) && realpath($argv[0]) === __FILE__) {
	if (($argv[1] ?? '') !== '--demo') {
		echo json_encode(constellationsDemo($argv[1] ?? gmdate('Y-m-d', time() - 86400)), JSON_THROW_ON_ERROR), "\n";
		exit;
	}
	require __DIR__ . '/../tests/bootstrap.php';
	$d = constellationsDemo('2026-12-29');
	$build = static fn (array $rows, array $w = [], array $h = []): array => \OCA\HealthCheck\Domain\Constellations::build($rows, $w, $h, '2026-12-30');
	$same = array_map(static fn (array $r): array => ['day' => $r['day'], 'sleep_total' => 440, 'resting_hr' => 55, 'hrv' => 56, 'steps' => 8000], $d['rows']);
	$out = ['default' => $build($d['rows'], $d['workouts'], $d['habits']), 'alike' => $build($same), 'history' => $build(array_slice($d['rows'], -20)),
		'thin' => $build(array_map(static fn (array $r): array => ['day' => $r['day'], 'steps' => $r['steps']], $d['rows'])), 'empty' => $build([])];
	file_put_contents($argv[2], json_encode($out, JSON_THROW_ON_ERROR));
}
