<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Tests\Domain;

use OCA\HealthCheck\Domain\Insights;
use OCA\HealthCheck\Domain\Radar;
use OCA\HealthCheck\Tests\TestCase;

/** Body radar on synthetic rows: calm normal, a multi-signal strain episode, too little data. */
class RadarTest extends TestCase {
	/** 90 normal days with small day-to-day noise; $strain maps "days before the end" => [rhr+, hrv−, spo2−, sleep−] */
	private static function rows(string $end, int $n = 90, array $strain = []): array {
		$rows = [];
		for ($i = $n - 1; $i >= 0; $i--) {
			$noise = [0, 1, -1, 2, -2, 1, 0][$i % 7];
			[$dr, $dh, $ds, $dsl] = $strain[$i] ?? [0, 0, 0, 0];
			$rows[] = ['day' => Insights::addDays($end, -$i), 'resting_hr' => 56 + $noise + $dr, 'hrv' => 50 - 2 * $noise - $dh,
				'spo2_avg' => 0.965 + $noise / 1000 - $ds, 'sleep_total' => 440 + 10 * $noise - $dsl];
		}
		return $rows;
	}

	public function testCalm(): void {
		$r = Radar::compute(self::rows('2026-11-30'));
		$this->assertSame('calm', $r['level']);
		$this->assertSame('2026-11-30', $r['day']);
		$this->assertCount(21, $r['days']);
		$this->assertSame(['rhr', 'hrv', 'spo2', 'sleep'], $r['signals']);
		$this->assertSame(0, $r['episodes']['count']);
		$this->assertTrue($r['score'] < Radar::WATCH);
	}

	public function testMultiSignalStrainBecomesAlertAfterTwoDays(): void {
		$s = [1 => [7, 15, 0.01, 60], 0 => [8, 18, 0.012, 80]];
		$r = Radar::compute(self::rows('2026-11-30', 90, $s));
		$this->assertSame('alert', $r['level']);
		$this->assertContains($r['drivers'][0]['key'], ['rhr', 'hrv'], 'heart signals lead');
		$this->assertTrue($r['drivers'][0]['z'] >= 2);
		$days = array_column($r['days'], 'level', 'day');
		$this->assertSame('watch', $days['2026-11-29'], 'the first strained day is only "watch"');
		$this->assertSame(56.0, $r['drivers'][array_search('rhr', array_column($r['drivers'], 'key'), true)]['base']);
	}

	public function testOneMildSignalIsNotAlert(): void {
		$r = Radar::compute(self::rows('2026-11-30', 90, [0 => [3, 0, 0, 0], 1 => [3, 0, 0, 0]]));
		$this->assertTrue(in_array($r['level'], ['calm', 'watch'], true), 'got ' . $r['level']);
	}

	public function testPastEpisodesAreCounted(): void {
		$s = [40 => [9, 20, 0.01, 90], 39 => [9, 20, 0.01, 90], 38 => [9, 20, 0.01, 90]];
		$r = Radar::compute(self::rows('2026-11-30', 120, $s));
		$this->assertSame('calm', $r['level']);
		$this->assertSame(1, $r['episodes']['count']);
		$this->assertSame(Insights::addDays('2026-11-30', -39), $r['episodes']['last'], 'starts with the second strained day');
	}

	public function testTooLittleData(): void {
		$r = Radar::compute(self::rows('2026-11-30', 10));
		$this->assertSame('none', $r['level']);
		$this->assertNull($r['score']);
		$this->assertSame([], $r['drivers']);
		$this->assertNull(Radar::compute([]));
		$rows = array_map(fn ($x) => ['day' => $x['day'], 'spo2_avg' => $x['spo2_avg']], self::rows('2026-11-30'));
		$this->assertSame('none', Radar::compute($rows)['level'], 'needs resting HR or HRV');
	}

	public function testRobustBaseline(): void {
		$this->assertNull(Radar::robust([1, 2, 3], 1));
		[$m, $sd] = Radar::robust(array_merge(array_fill(0, 13, 60.0), [200.0]), 1.5);
		$this->assertSame(60.0, $m, 'an outlier does not move the median');
		$this->assertSame(1.5, $sd, 'floor');
	}
}
