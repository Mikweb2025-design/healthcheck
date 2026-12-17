<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Usage: php bin/demo-brief.php
 * Writes tests/frontend/brief-demo.json: the exact answers of GET /api/brief for a made-up person (synthetic data only, fixed date 2026-12-17 and a
 * fixed random seed, so the file is the same on every run), for the saved date of the last visit and for the quick choices 30 / 90 / 180 days, plus an
 * "all calm" and a "no data" brief. Uses the same domain code as the endpoint (VisitBrief, EarlyWarning, Labs, Meds, Symptoms), without a database.
 */

require __DIR__ . '/../tests/bootstrap.php';

use OCA\HealthCheck\Domain\EarlyWarning;
use OCA\HealthCheck\Domain\Insights;
use OCA\HealthCheck\Domain\Labs;
use OCA\HealthCheck\Domain\Meds;
use OCA\HealthCheck\Domain\SymptomsBook;
use OCA\HealthCheck\Domain\VisitBrief;

const TODAY = '2026-12-17'; // a Thursday
const TZ = 'Europe/Berlin';
const LAST_VISIT = '2026-10-08';
const NEXT_VISIT = '2026-12-20';

mt_srand((int)($argv[1] ?? 7));
$rnd = fn (): float => mt_rand() / mt_getrandmax();
$jit = fn (float $a): float => ($rnd() * 2 - 1) * $a;

// ---- daily rows: 290 days; the autumn is worse than the summer, and a rough patch around 9-14 December -----------------------------------------
$rows = [];
$workouts = [];
$from = Insights::addDays(TODAY, -289);
for ($d = $from; $d <= TODAY; $d = Insights::addDays($d, 1)) {
	$late = $d >= LAST_VISIT;
	$rough = $d >= '2026-12-09' && $d <= '2026-12-14';
	$row = ['day' => $d,
		'resting_hr' => round(($late ? 61.0 : 57.0) + ($rough ? 6 : 0) + $jit(1.2), 1),
		'hrv' => round(($late ? 47.0 : 53.0) - ($rough ? 18 : 0) + $jit(4), 1),
		'sleep_total' => (int)round(($late ? 405 : 445) - ($rough ? 70 : 0) + $jit(22)),
		'steps' => (int)round(($late ? 6500 : 9200) + $jit(1400)),
		'weight' => null];
	if ((int)substr($d, -2) % 5 === 0 || $d === TODAY) {
		$row['weight'] = round(74.0 + max(0, self_days(LAST_VISIT, $d)) * 0.045 + $jit(0.3), 1);
	}
	$rows[] = $row;
	if ($rnd() < 0.25) {
		$workouts[] = ['day' => $d, 'duration_min' => 25 + (int)($rnd() * 40)];
	}
}
function self_days(string $a, string $b): int {
	return (int)round((strtotime($b . ' 12:00 UTC') - strtotime($a . ' 12:00 UTC')) / 86400);
}

// ---- readings --------------------------------------------------------------------------------------------------------------------------------
$measures = [];
$mid = 0;
foreach (['2026-10-14' => [138, 88], '2026-10-21' => [141, 90], '2026-10-28' => [136, 86], '2026-11-04' => [144, 92], '2026-11-11' => [139, 89], '2026-11-18' => [146, 94],
	'2026-11-25' => [143, 91], '2026-12-02' => [168, 102], '2026-12-09' => [147, 93], '2026-12-15' => [140, 90]] as $day => [$sys, $dia]) {
	$measures[] = ['id' => ++$mid, 'kind' => 'bp', 'day' => $day, 'ts' => strtotime($day . ' 08:00 UTC'), 'sys' => (float)$sys, 'dia' => (float)$dia, 'pulse' => null, 'value' => null, 'context' => null, 'source' => null, 'manual' => true];
}
foreach (['2026-10-20' => 94.0, '2026-11-10' => 99.0, '2026-12-01' => 101.0] as $day => $v) {
	$measures[] = ['id' => ++$mid, 'kind' => 'glucose', 'day' => $day, 'ts' => strtotime($day . ' 07:30 UTC'), 'sys' => null, 'dia' => null, 'pulse' => null, 'value' => $v, 'context' => 'fasting', 'source' => null, 'manual' => true];
}

// ---- blood work --------------------------------------------------------------------------------------------------------------------------------
$res = [['2026-06-12', 'ldl', 128], ['2026-12-03', 'ldl', 162], ['2026-06-12', 'hdl', 52], ['2026-12-03', 'hdl', 51], ['2026-12-03', 'tsh', 4.3], ['2026-06-12', 'tsh', 2.9],
	['2026-06-12', 'vit_d', 22], ['2026-12-03', 'vit_d', 41], ['2026-12-03', 'ferritin', 11], ['2026-12-03', 'hba1c', 5.4], ['2026-06-12', 'hba1c', 5.4], ['2026-12-03', 'crp', 1.2], ['2026-06-12', 'crp', 0.9]];
$flat = [];
foreach ($res as $i => [$day, $a, $v]) {
	$flat[] = ['day' => $day, 'analyte' => $a, 'value' => (float)$v, 'unit' => Labs::catalogue()[$a]['canonical'], 'refLow' => null, 'refHigh' => null, 'id' => $i + 1];
}
$analytes = Labs::evaluate($flat, 'f', 1982, 'conv', 'en')['analytes'];

// ---- medications ---------------------------------------------------------------------------------------------------------------------------------
$base = ['kind' => 'supp', 'dose' => null, 'unit' => 'mg', 'weekdays' => [], 'notes' => null, 'color' => '#7c6cf2', 'icon' => 'pill', 'stock' => null, 'perDose' => 1.0, 'refillDays' => 7,
	'remind' => false, 'refillAlert' => true, 'createdAt' => 0, 'updatedAt' => 0, 'endDay' => null, 'sched' => 'daily', 'times' => ['08:00']];
$items = [
	['id' => 1, 'name' => 'Vitamin D3', 'startDay' => '2026-11-12', 'schedFrom' => '2026-11-12', 'stock' => 40.0] + $base,
	['id' => 2, 'name' => 'Magnesium', 'startDay' => '2026-03-01', 'schedFrom' => '2026-03-01'] + $base,
	['id' => 3, 'name' => 'Iron tablets', 'startDay' => '2026-10-20', 'schedFrom' => '2026-10-20', 'stock' => 6.0, 'times' => ['07:00']] + $base,
	['id' => 4, 'name' => 'Antihistamine', 'startDay' => '2026-04-01', 'schedFrom' => '2026-04-01', 'endDay' => '2026-11-03', 'kind' => 'med'] + $base,
];
$logs = [];
$tz = new DateTimeZone(TZ);
$now = (new DateTimeImmutable(TODAY . ' 12:00:00', $tz))->getTimestamp();
for ($d = '2026-03-01'; $d <= TODAY; $d = Insights::addDays($d, 1)) {
	foreach ($items as $m) {
		if (!Meds::activeOn($m, $d)) {
			continue;
		}
		$p = match ($m['id']) { 1 => 0.97, 2 => 0.52, 3 => 0.9, default => 0.95 };
		foreach (Meds::slotsOn($m, $d) as $slot) {
			if ($rnd() < $p) {
				$logs[$m['id']][$d][$slot] = ['status' => 'taken', 'at' => Meds::dueAt($d, $slot, $tz), 'snoozeUntil' => null];
			}
		}
	}
}

function meds_input(array $items, array $logs, string $from, DateTimeZone $tz, int $now): array {
	$adh = Meds::adherence($items, $logs, $from, TODAY, $now, $tz);
	$out = [];
	foreach ($items as $m) {
		$t = $adh['items'][$m['id']]['total'];
		$rf = Meds::refill($m, $logs[$m['id']] ?? [], TODAY, $now, $tz);
		$out[] = ['id' => $m['id'], 'name' => $m['name'], 'sched' => $m['sched'], 'startDay' => $m['startDay'], 'endDay' => $m['endDay'], 'taken' => $t['taken'], 'decided' => $t['taken'] + $t['skipped'] + $t['missed'],
			'refill' => $rf === null ? null : ['low' => $rf['low'], 'empty' => $rf['empty'], 'daysLeft' => $rf['daysLeft']]];
	}
	return $out;
}

// ---- body map ----------------------------------------------------------------------------------------------------------------------------------------
$entries = [];
$id = 0;
for ($d = '2026-09-01'; $d <= TODAY; $d = Insights::addDays($d, 1)) {
	$short = (($rows[array_search($d, array_column($rows, 'day'), true)]['sleep_total'] ?? 450) < 390);
	if ($rnd() < ($short ? 0.7 : 0.12)) {
		$entries[] = ['id' => ++$id, 'day' => $d, 'region' => 'lower_back', 'kind' => 'ache', 'severity' => 4 + (int)($rnd() * 4), 'note' => null];
	}
	if ($d >= '2026-11-20' && $rnd() < 0.35) {
		$entries[] = ['id' => ++$id, 'day' => $d, 'region' => 'neck', 'kind' => 'tension', 'severity' => 2 + (int)($rnd() * 3), 'note' => null];
	}
}
$entries[] = ['id' => ++$id, 'day' => TODAY, 'region' => 'lower_back', 'kind' => 'ache', 'severity' => 7, 'note' => null];
$repo = new class($entries) implements \OCA\HealthCheck\Domain\SymptomsRepository {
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

	public function upsert(string $uid, array $c, int $now): array {
		return [];
	}

	public function delete(string $uid, int $id): bool {
		return false;
	}

	public function createdSince(string $uid, int $ts): int {
		return 0;
	}

	public function updatedAt(string $uid): int {
		return 1797465600;
	}
};
$book = new SymptomsBook($repo);

// ---- the briefs, assembled like BriefService::input() -------------------------------------------------------------------------------------------------
$warnView = function (array $rows): array {
	$w = EarlyWarning::compute($rows, null, 'normal');
	return ($w ?? ['level' => 'none', 'episodes' => ['count' => 0, 'list' => []]]) + ['newestDay' => $rows === [] ? null : $rows[count($rows) - 1]['day']];
};
$brief = function (?string $since, array $over = []) use ($rows, $measures, $analytes, $items, $logs, $tz, $now, $book, $workouts, $warnView): array {
	$p = VisitBrief::period($since, TODAY);
	$in = ['today' => TODAY, 'since' => $since, 'enabled' => VisitBrief::SOURCES, 'tz' => TZ, 'rows' => $rows, 'measures' => $measures, 'profile' => ['birthYear' => 1982, 'sex' => 'f'], 'glucoseUnit' => 'mgdl',
		'warn' => $warnView($rows), 'labs' => $analytes, 'meds' => meds_input($items, $logs, $p['from'], $tz, $now),
		'body' => $book->report('demo', $p['days'], TODAY, array_slice($rows, -130), $workouts, TZ), 'prevention' => []];
	return VisitBrief::build($over + $in);
};

$settings = ['lastVisit' => LAST_VISIT, 'nextVisit' => NEXT_VISIT, 'reason' => 'Check-up and the back pain', 'sources' => VisitBrief::SOURCES, 'questions' => [
	['text' => 'Could the back pain have to do with my short nights?', 'asked' => false],
	['text' => 'Is the iron value low enough for a supplement?', 'asked' => false],
	['text' => 'How often should I check my blood pressure at home?', 'asked' => false],
	['text' => 'Do I need to repeat the cholesterol test?', 'asked' => true]],
	'notes' => ''];
$limits = ['questions' => VisitBrief::MAX_QUESTIONS, 'question' => VisitBrief::MAX_QUESTION, 'notes' => VisitBrief::MAX_NOTES, 'reason' => VisitBrief::MAX_REASON, 'findings' => VisitBrief::MAX_FINDINGS];

$briefs = [];
foreach ([LAST_VISIT, Insights::addDays(TODAY, -30), Insights::addDays(TODAY, -90), Insights::addDays(TODAY, -180), '2026-12-15'] as $since) {
	$briefs[$since] = $brief($since);
}
$briefs['default'] = $brief(null);

// all calm: steady values, one blood test in range
$calmRows = [];
for ($d = Insights::addDays(TODAY, -289); $d <= TODAY; $d = Insights::addDays($d, 1)) {
	$calmRows[] = ['day' => $d, 'resting_hr' => 58.0 + (int)substr($d, -1) % 2, 'hrv' => 50.0 + (int)substr($d, -1) % 3, 'sleep_total' => 430 + (int)substr($d, -2) % 4 * 5, 'steps' => 8500 + (int)substr($d, -1) * 40, 'weight' => (int)substr($d, -2) % 7 === 0 ? 70.0 : null];
}
$calm = $brief('2026-11-01', ['rows' => $calmRows, 'measures' => [], 'warn' => $warnView($calmRows), 'meds' => [], 'labs' => Labs::evaluate([['day' => '2026-12-03', 'analyte' => 'hba1c', 'value' => 5.2, 'unit' => '%', 'refLow' => null, 'refHigh' => null, 'id' => 1]], 'f', 1982, 'conv', 'en')['analytes'],
	'body' => ['regions' => [], 'triggers' => ['ready' => false, 'items' => []]]]);
$nodata = $brief('2026-11-01', ['rows' => [], 'measures' => [], 'warn' => null, 'meds' => [], 'labs' => [], 'body' => null]);

$doc = [
	'today' => TODAY, 'sourceKeys' => VisitBrief::SOURCES, 'limits' => $limits, 'settings' => $settings, 'units' => ['glucose' => 'mgdl'],
	'briefs' => $briefs, 'calm' => $calm, 'nodata' => $nodata,
];
$json = json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
file_put_contents(__DIR__ . '/../tests/frontend/brief-demo.json', $json);
$b = $briefs[LAST_VISIT];
fprintf(STDOUT, "tests/frontend/brief-demo.json: since %s: %d findings shown of %d (more %d), checked %d of %d sources; kinds: %s\n", LAST_VISIT, count($b['findings']), $b['total'], $b['more'],
	$b['checked']['sources'], $b['checked']['enabled'], implode(', ', array_column($b['findings'], 'kind')));
foreach ($briefs as $k => $x) {
	fprintf(STDOUT, "  %s: %d findings (%d total)\n", $k, count($x['findings']), $x['total']);
}
fprintf(STDOUT, "  calm: empty=%s checked=%d; nodata: empty=%s checked=%d\n", $calm['empty'] ? 'yes' : 'no', $calm['checked']['sources'], $nodata['empty'] ? 'yes' : 'no', $nodata['checked']['sources']);
