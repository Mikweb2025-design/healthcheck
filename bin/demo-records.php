<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Usage: php bin/demo-records.php
 * Writes tests/frontend/records-demo.json: the exact answer of GET /api/records for a made-up person (synthetic data only: about three years of days,
 * fixed date 2026-12-17 and fixed random seed, so the file is the same on every run) plus a few variants for the browser harness (no data, 20 days,
 * "quiet" = nothing fell lately). Uses the same domain code as the endpoint, without a database.
 */

require __DIR__ . '/../tests/bootstrap.php';

use OCA\HealthCheck\Domain\Insights;
use OCA\HealthCheck\Domain\Records;

const TODAY = '2026-12-17'; // a Thursday
const DAYS = 1100;

mt_srand((int)($argv[1] ?? 17));
$rnd = fn (): float => mt_rand() / mt_getrandmax();
$noise = fn (float $a): float => ($rnd() * 2 - 1) * $a;

$rows = [];
$workouts = [];
$ts = 1700000000;
for ($i = 0; $i < DAYS; $i++) {
	$day = Insights::addDays(TODAY, -(DAYS - 1 - $i));
	$left = DAYS - 1 - $i; // days before today
	$wd = (int)(new DateTimeImmutable($day))->format('N');
	if ($rnd() < 0.03 && $left > 6) {
		continue; // the watch stayed at home
	}
	$trend = $i / DAYS;
	$steps = 6800 + 1800 * $trend + ($wd >= 6 ? 600 : 0) + $noise(2400);
	if ($rnd() < 0.025) {
		$steps += 8500 + $rnd() * 3500; // a long hike
	}
	$sleep = 415 + 25 * $trend + ($wd >= 6 ? 25 : 0) + $noise(48);
	$row = ['day' => $day, 'steps' => (int)max(1800, $steps), 'distance_m' => (int)($steps * 0.74), 'active_kcal' => (int)(250 + $steps * 0.021 + $noise(60)),
		'sleep_total' => (int)$sleep, 'resting_hr' => round(62.5 - 7.5 * $trend + $noise(2.2), 1), 'hrv' => round(38 + 22 * $trend + $noise(7), 1)];
	if ($i % 7 === 0) {
		$row['vo2max'] = round(37.5 + 7 * $trend + $noise(0.7), 1);
	}
	if ($i % 3 === 0) {
		$row['weight'] = round(84.5 - 4.2 * $trend + $noise(0.6), 1);
	}
	$rows[$day] = $row;
	if ($rnd() < 0.42) {
		$k = $rnd();
		$min = 25 + (int)($rnd() * 50);
		if ($k < 0.5) {
			$km = 4.5 + 4 * $trend + $rnd() * 5;
			$workouts[] = ['wkey' => 'r' . $i, 'day' => $day, 'activity' => 'Running', 'source' => 'demo', 'start_ts' => $ts + $i * 86400, 'end_ts' => $ts + $i * 86400 + 3600,
				'duration_min' => round($km * 6.1, 1), 'distance_m' => (int)($km * 1000), 'kcal' => (int)($km * 62), 'hr_avg' => 148.0];
		} elseif ($k < 0.65) {
			$km = 18 + $rnd() * 35;
			$workouts[] = ['wkey' => 'c' . $i, 'day' => $day, 'activity' => 'Cycling', 'source' => 'demo', 'start_ts' => $ts + $i * 86400, 'end_ts' => $ts + $i * 86400 + 5400,
				'duration_min' => round($km * 2.6, 1), 'distance_m' => (int)($km * 1000), 'kcal' => (int)($km * 28), 'hr_avg' => 131.0];
		} else {
			$workouts[] = ['wkey' => 'y' . $i, 'day' => $day, 'activity' => $k < 0.8 ? 'Yoga' : 'TraditionalStrengthTraining', 'source' => 'demo', 'start_ts' => $ts + $i * 86400,
				'end_ts' => $ts + $i * 86400 + $min * 60, 'duration_min' => (float)$min, 'distance_m' => null, 'kcal' => $min * 6, 'hr_avg' => null];
		}
	}
}
// a few nonsense readings the protection limits must keep out of the records
$rows[Insights::addDays(TODAY, -400)]['resting_hr'] = 24.0;
$rows[Insights::addDays(TODAY, -300)]['hrv'] = 480.0;
$rows[Insights::addDays(TODAY, -200)]['sleep_total'] = 905;
// the last 38 days reach the step goal every day: a streak that is still running
for ($b = 0; $b < 38; $b++) {
	$d = Insights::addDays(TODAY, -$b);
	if (isset($rows[$d])) {
		$rows[$d]['steps'] = max($rows[$d]['steps'], 8200 + (int)($rnd() * 1200));
	}
}
// this week: some records fall
$set = function (int $back, array $v) use (&$rows): void {
	$d = Insights::addDays(TODAY, -$back);
	$rows[$d] = $v + ($rows[$d] ?? ['day' => $d]);
};
foreach ([10, 9, 8, 7, 6, 5] as $b) {
	$set($b, ['steps' => 10400 + $b * 110]); // the week Monday 12-07 .. Sunday 12-13 is the best so far
}
$set(4, ['steps' => 24180, 'active_kcal' => 780]); // 12-13 a record day
$set(2, ['resting_hr' => 48.4]);                  // 12-15 the lowest resting heart rate
$set(0, ['steps' => 6120]);                        // today is not over
$workouts[] = ['wkey' => 'rec', 'day' => Insights::addDays(TODAY, -1), 'activity' => 'Running', 'source' => 'demo', 'start_ts' => $ts + 1099 * 86400, 'end_ts' => $ts + 1099 * 86400 + 7000,
	'duration_min' => 118.0, 'distance_m' => 21100, 'kcal' => 1450, 'hr_avg' => 152.0];
ksort($rows);
$rows = array_values($rows);

$goal = 8000;
$doc = [
	'full' => Records::build($rows, $workouts, $goal, TODAY),
	'empty' => Records::build([], [], $goal, TODAY),
	'short' => Records::build(array_slice($rows, -20), array_values(array_filter($workouts, fn ($w) => $w['day'] >= $rows[count($rows) - 20]['day'])), $goal, TODAY),
];
// quiet: the same person as of a day 60 days ago, seen from today with nothing new since then
$cut = Insights::addDays(TODAY, -60);
$doc['quiet'] = Records::build(array_values(array_filter($rows, fn ($r) => $r['day'] <= $cut)), array_values(array_filter($workouts, fn ($w) => $w['day'] <= $cut)), $goal, TODAY);
$json = json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
file_put_contents(__DIR__ . '/../tests/frontend/records-demo.json', $json);
$f = $doc['full'];
fprintf(STDOUT, "tests/frontend/records-demo.json: %d days, %d records (%d missing), %d fell in 30 days, new: %s, %d milestones\n", $f['daysWithData'], count($f['records']), count($f['missing']), $f['count30'], implode(',', $f['newKeys']), count($f['milestones']));
foreach ($f['records'] as $r) {
	fprintf(STDOUT, "  %-14s %8s  %s  prev=%s new=%s hold=%d n=%d\n", $r['key'], (string)$r['value'], $r['day'], $r['prev'] ? $r['prev']['value'] : '-', $r['isNew'] ? 'Y' : 'n', $r['holdDays'], $r['n']);
}
