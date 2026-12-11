<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Measures the false-positive rate and the detection rate of Early Warning on synthetic data. Usage: php bin/early-warning-sim.php [runs=1000]
declare(strict_types=1);
require __DIR__ . '/../tests/bootstrap.php';

use OCA\HealthCheck\Domain\EarlyWarning;
use OCA\HealthCheck\Tests\Domain\EwSim;

$runs = (int)($argv[1] ?? 1000);
$sick = ['from' => 70, 'days' => 5, 'shift' => ['rhr' => 2.5, 'hrv' => -2.5, 'sleep' => -1.8, 'spo2' => -1.5, 'eff' => -1.5]];
foreach (EarlyWarning::SENSITIVITIES as $sens) {
	$anyAlert = 0; $anyWatch = 0; $watchDays = 0; $alertDays = 0; $episodes = 0; $days = 0; $detected = 0; $lead = [];
	for ($r = 0; $r < $runs; $r++) {
		$rows = (new EwSim(1000 + $r))->rows(118);
		$res = EarlyWarning::compute($rows, null, $sens, 90, 90);
		$eps = $res['episodes']['count'];
		$ad = count(array_filter($res['days'], fn ($d) => $d['level'] === 'alert'));
		$wd = count(array_filter($res['days'], fn ($d) => $d['level'] === 'watch'));
		$watchDays += $wd; $anyAlert += $eps > 0 ? 1 : 0; $anyWatch += ($wd + $ad) > 0 ? 1 : 0; $alertDays += $ad; $episodes += $eps; $days += 90;
		$rows = (new EwSim(50000 + $r))->rows(118, '2026-01-01', ['sick' => $sick]);
		$hit = null;
		foreach (EarlyWarning::compute($rows, null, $sens, 118, 118)['days'] as $i => $d) {
			if ($i >= $sick['from'] && $i < $sick['from'] + 8 && $d['level'] === 'alert') { $hit = $i - $sick['from']; break; }
		}
		if ($hit !== null) { $detected++; $lead[] = $hit; }
	}
	printf("%-7s runs=%d  false alert episodes: %.3f per 90 days, runs with >=1 alert: %.1f %%, alert days: %.2f %%, watch days: %.1f %% | sick episode detected: %.1f %% (median day %s)\n",
		$sens, $runs, $episodes / $runs, 100 * $anyAlert / $runs, 100 * $alertDays / $days, 100 * $watchDays / $days, 100 * $detected / $runs, $lead ? (sort($lead) ? $lead[intdiv(count($lead), 2)] : '') : '-');
}
