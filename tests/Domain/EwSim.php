<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Tests\Domain;

use OCA\HealthCheck\Domain\Insights;

/**
 * Synthetic daily rows for the Early Warning tests and bin/early-warning-sim.php. Nothing here comes from a real person.
 * Normal variation: every signal has its own AR(1) noise plus a shared AR(1) "load" factor (so resting HR up / HRV down / sleep short
 * tend to move together on ordinary hard days, which makes the test harder than independent noise), a weekend sleep effect and ~5 % missing values.
 */
final class EwSim {
	private int $s;
	private ?float $spare = null;

	public function __construct(int $seed) {
		$this->s = $seed & 0x7fffffff ?: 1;
	}

	public function u(): float {
		$this->s = (int)(($this->s * 1103515245 + 12345) & 0x7fffffff);
		return ($this->s + 0.5) / 2147483648.0;
	}

	public function gauss(): float {
		if ($this->spare !== null) {
			$g = $this->spare;
			$this->spare = null;
			return $g;
		}
		$r = sqrt(-2 * log($this->u()));
		$a = 2 * M_PI * $this->u();
		$this->spare = $r * sin($a);
		return $r * cos($a);
	}

	/**
	 * @param array $opts sick: ['from' => dayIndex, 'days' => n, 'shift' => ['rhr'=>+z,...]] shifts in own SD units; with: list of optional extra columns ('resp','temp')
	 * @return list<array>
	 */
	public function rows(int $n, string $start = '2026-01-01', array $opts = []): array {
		$base = ['rhr' => [58.0, 2.2, 0.5], 'hrv' => [48.0, 8.0, -0.5], 'spo2' => [0.96, 0.006, -0.1], 'sleep' => [430.0, 40.0, -0.3], 'eff' => [0.9, 0.03, -0.2],
			'resp' => [14.5, 0.7, 0.3], 'temp' => [36.4, 0.25, 0.2]];
		$use = array_merge(['rhr', 'hrv', 'spo2', 'sleep', 'eff'], $opts['with'] ?? []);
		$drop = $opts['without'] ?? [];
		$use = array_values(array_diff($use, $drop));
		$load = 0.0;
		$own = array_fill_keys($use, 0.0);
		$rows = [];
		for ($i = 0; $i < $n; $i++) {
			$day = Insights::addDays($start, $i);
			$load = 0.5 * $load + sqrt(1 - 0.25) * $this->gauss();
			$wd = (int)(new \DateTimeImmutable($day))->format('N');
			$row = ['day' => $day, 'resting_hr' => null, 'hrv' => null, 'spo2_avg' => null, 'sleep_total' => null, 'sleep_inbed' => null, 'steps' => null, 'resp_rate' => null, 'wrist_temp' => null];
			$z = [];
			foreach ($use as $k) {
				[$mu, $sd, $a] = $base[$k];
				$own[$k] = 0.3 * $own[$k] + sqrt(1 - 0.09) * $this->gauss();
				$a2 = abs($a);
				$noise = $a2 * ($a > 0 ? 1 : -1) * $load + sqrt(1 - $a2 * $a2) * $own[$k];
				$shift = 0.0;
				if (isset($opts['sick']) && $i >= $opts['sick']['from'] && $i < $opts['sick']['from'] + $opts['sick']['days']) {
					$shift = (float)($opts['sick']['shift'][$k] ?? 0.0);
				}
				$z[$k] = $mu + $sd * ($noise + $shift);
			}
			if (isset($z['sleep']) && $wd >= 6) {
				$z['sleep'] += 25;
			}
			foreach ($z as $k => $v) {
				if ($this->u() < 0.05) {
					continue;
				}
				switch ($k) {
					case 'rhr': $row['resting_hr'] = round($v, 1); break;
					case 'hrv': $row['hrv'] = round($v, 1); break;
					case 'spo2': $row['spo2_avg'] = round(min(0.995, $v), 4); break;
					case 'sleep': $row['sleep_total'] = (int)round($v); break;
					case 'eff':
						$eff = min(0.99, max(0.6, $v));
						$row['sleep_total'] = $row['sleep_total'] ?? (int)round(430 + 25 * ($wd >= 6 ? 1 : 0));
						$row['sleep_inbed'] = (int)round($row['sleep_total'] / $eff);
						break;
					case 'resp': $row['resp_rate'] = round($v, 2); break;
					case 'temp': $row['wrist_temp'] = round($v, 2); break;
				}
			}
			$rows[] = $row;
		}
		return $rows;
	}
}
