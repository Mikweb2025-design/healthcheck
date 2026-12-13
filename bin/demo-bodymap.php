<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Usage: php bin/demo-bodymap.php
 * Writes tests/frontend/bodymap-demo.json: the exact answers of GET /api/body?days=90, /api/body/film?days=90 and /api/body/report?days=90
 * for a made-up person (synthetic data only, fixed date and fixed random seed, so the file is the same on every run). Uses the same
 * domain code as the endpoints, without a database.
 */

require __DIR__ . '/../tests/bootstrap.php';

use OCA\HealthCheck\Domain\Insights;
use OCA\HealthCheck\Domain\Symptoms;
use OCA\HealthCheck\Domain\SymptomsBook;
use OCA\HealthCheck\Domain\SymptomTriggers;

const TODAY = '2026-12-13'; // a Sunday
const DAYS = 90;
const TZ = 'Europe/Berlin';

mt_srand((int)($argv[1] ?? 24));
$rnd = fn (): float => mt_rand() / mt_getrandmax();

// ---- daily rows: 100 days of sleep, resting heart rate, steps, bedtime; and some workouts --------------------------------
$rows = [];
$workouts = [];
$from = Insights::addDays(TODAY, -(DAYS - 1 + 10));
for ($d = $from; $d <= TODAY; $d = Insights::addDays($d, 1)) {
	$wd = (int)(new DateTimeImmutable($d))->format('N'); // 1 = Monday
	$short = $rnd() < 0.24;
	$sleep = $short ? 300 + (int)($rnd() * 75) : 400 + (int)($rnd() * 90);
	$friSat = $wd === 6 || $wd === 7; // the night before Saturday / Sunday is stored on Saturday / Sunday
	$bedMin = $friSat ? 23 * 60 + 30 + (int)($rnd() * 80) : 22 * 60 + 15 + (int)($rnd() * 50);
	$bedTs = (new DateTimeImmutable($d . ' 00:00:00', new DateTimeZone(TZ)))->modify('-1 day')->setTime(0, 0)->getTimestamp() + $bedMin * 60;
	$rows[] = ['day' => $d, 'sleep_total' => $sleep, 'sleep_start' => $bedTs, 'resting_hr' => 56 + (int)($rnd() * 7), 'steps' => 4000 + (int)($rnd() * 8500)];
	if ($rnd() < 0.3) {
		$workouts[] = ['day' => $d, 'duration_min' => 25 + (int)($rnd() * 50)];
	}
}
$bySleep = array_column($rows, 'sleep_total', 'day');

// ---- entries ------------------------------------------------------------------------------------------------------------------
$entries = [];
$id = 0;
$add = function (string $day, string $region, string $kind, int $sev, ?string $note = null) use (&$entries, &$id): void {
	$entries[$day . '|' . $region] = ['id' => 0, 'day' => $day, 'region' => $region, 'kind' => $kind, 'severity' => $sev, 'note' => $note];
};
$start = Insights::addDays(TODAY, -(DAYS - 1));
for ($i = 0; $i < DAYS; $i++) {
	$d = Insights::addDays($start, $i);
	$wd = (int)(new DateTimeImmutable($d))->format('N');
	// left knee: bad after a fall in September, better week after week, gone around day 75
	if ($i < 78 && $i % 3 === (int)($i > 40) && $rnd() < 0.95) {
		$sev = max(0, (int)round(7.5 - $i * 0.1 + ($rnd() * 2 - 1)));
		$add($d, 'knee_l', 'pain', $sev, $i === 0 ? 'after the fall on the stairs' : null);
	}
	// lower back: gets worse over the weeks, mostly the day after a short night
	$short = ($bySleep[$d] ?? 450) < 390;
	$p = $short ? 0.75 : 0.05;
	if ($rnd() < $p) {
		$add($d, 'lower_back', $rnd() < 0.5 ? 'tension' : 'ache', min(9, 4 + (int)($i / 25) + (int)($rnd() * 3)));
	}
	// head: weekends, more often after a late Friday or Saturday evening
	if (($wd === 6 || $wd === 7) && $rnd() < 0.7) {
		$add($d, 'head', 'pain', 4 + (int)($rnd() * 3));
	}
	// neck and right shoulder: a few days at the desk
	if ($wd <= 3 && $i > 50 && $rnd() < 0.2) {
		$add($d, 'neck', 'tension', 2 + (int)($rnd() * 3));
	}
	if ($i > 20 && $i < 36 && $rnd() < 0.3) {
		$add($d, 'shoulder_r', 'ache', 3 + (int)($rnd() * 2));
	}
}
// the case with a flag: a severe headache today
$add(TODAY, 'head', 'pain', 8, 'sudden, behind the eyes');
$add(Insights::addDays(TODAY, -2), 'lower_back', 'ache', 0); // an episode ended: the "0 = gone" marker
ksort($entries);
$list = [];
foreach (array_values($entries) as $e) {
	$list[] = ['id' => ++$id] + $e;
}
usort($list, fn ($a, $b) => [$a['day'], $a['id']] <=> [$b['day'], $b['id']]);

// ---- answers, built exactly like the service does ---------------------------------------------------------------------------
$repo = new class($list) implements \OCA\HealthCheck\Domain\SymptomsRepository {
	public function __construct(private array $l) {
	}

	public function entries(string $uid, string $from, string $to): array {
		return array_values(array_filter($this->l, fn ($e) => $e['day'] >= $from && $e['day'] <= $to));
	}

	public function find(string $uid, int $id): ?array {
		return null;
	}

	public function exists(string $uid, string $day, string $region): bool {
		return false;
	}

	public function upsert(string $uid, array $clean, int $now): array {
		return [];
	}

	public function delete(string $uid, int $id): bool {
		return false;
	}

	public function createdSince(string $uid, int $ts): int {
		return 0;
	}

	public function updatedAt(string $uid): int {
		return 1797120000; // 2026-12-13 00:00:00 UTC
	}
};
$book = new SymptomsBook($repo);
$doc = [
	'overview' => $book->overview('demo', DAYS, TODAY, $rows, $workouts, TZ),
	'film' => $book->film('demo', DAYS, TODAY),
	'report' => $book->report('demo', DAYS, TODAY, $rows, $workouts, TZ),
];
$json = json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
file_put_contents(__DIR__ . '/../tests/frontend/bodymap-demo.json', $json);
$o = $doc['overview'];
fprintf(STDOUT, "tests/frontend/bodymap-demo.json: %d entries, %d active, %d regions in summary, triggers ready=%s items=%d, flags=%d, film rows=%d\n",
	count($o['entries']), count($o['active']), count($o['summary']), $o['triggers']['ready'] ? 'true' : 'false', count($o['triggers']['items']), count($o['flags']), count($doc['film']['days']));
