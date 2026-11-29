<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Tests\Domain;

use OCA\HealthCheck\Domain\Insights;
use OCA\HealthCheck\Domain\SleepStages;
use OCA\HealthCheck\Domain\Vitals;
use OCA\HealthCheck\Tests\TestCase;

class VitalsTest extends TestCase {
	public function testBloodPressureCategoriesEscEsh(): void {
		$this->assertSame('optimal', Vitals::bpCategory(119, 79));
		$this->assertSame('normal', Vitals::bpCategory(120, 70));
		$this->assertSame('normal', Vitals::bpCategory(110, 80), 'diastolic alone lifts the category');
		$this->assertSame('high_normal', Vitals::bpCategory(130, 84));
		$this->assertSame('high_normal', Vitals::bpCategory(125, 85));
		$this->assertSame('grade1', Vitals::bpCategory(140, 85));
		$this->assertSame('grade1', Vitals::bpCategory(135, 90));
		$this->assertSame('grade2', Vitals::bpCategory(160, 95));
		$this->assertSame('grade2', Vitals::bpCategory(150, 100));
		$this->assertSame('grade3', Vitals::bpCategory(180, 90));
		$this->assertSame('grade3', Vitals::bpCategory(150, 110));
		$this->assertTrue(Vitals::isolatedSystolic(150, 85));
		$this->assertFalse(Vitals::isolatedSystolic(150, 92));
	}

	public function testGlucoseCategoriesAndConversion(): void {
		$this->assertSame('low', Vitals::glucoseCategory(65, null));
		$this->assertSame('normal', Vitals::glucoseCategory(92, 'fasting'));
		$this->assertSame('elevated', Vitals::glucoseCategory(100, 'fasting'));
		$this->assertSame('high', Vitals::glucoseCategory(126, 'before_meal'));
		$this->assertSame('normal', Vitals::glucoseCategory(139, 'after_meal'));
		$this->assertSame('elevated', Vitals::glucoseCategory(140, 'after_meal'));
		$this->assertSame('high', Vitals::glucoseCategory(200, 'after_meal'));
		$this->assertNull(Vitals::glucoseCategory(150, 'random'), 'no general reference for a random reading below 200');
		$this->assertSame('high', Vitals::glucoseCategory(210, null));
		$this->assertSame(5.0, Vitals::toMmol(90.1));
		$this->assertSame(126.1, Vitals::toMgdl(7.0));
		$this->assertSame(126.1, Vitals::parseGlucose('7,0', 'mmol'));
		$this->assertSame(98.0, Vitals::parseGlucose('98', 'mgdl'));
		$this->assertNull(Vitals::parseGlucose('abc', 'mgdl'));
		$this->assertNull(Vitals::parseGlucose('900', 'mgdl'));
	}

	/** 120 days: normal ~120/78; the last week clearly higher */
	private function rows(bool $up): array {
		$rows = [];
		for ($i = 119; $i >= 0; $i--) {
			$day = Insights::addDays('2026-11-28', -$i);
			$s = 120 + ($i % 3) - 1;
			$d = 78 + ($i % 2);
			if ($up && $i < 7) {
				$s += 14;
				$d += 6;
			}
			$rows[] = ['day' => $day, 'bp_sys' => (float)$s, 'bp_dia' => (float)$d, 'bp_n' => 1, 'glucose_avg' => $up && $i < 7 ? 118.0 : 95.0 + ($i % 4),
				'glucose_min' => 90.0, 'glucose_max' => 130.0, 'sleep_total' => null];
		}
		return $rows;
	}

	public function testStatsAgainstOwnNormal(): void {
		$rows = $this->rows(true);
		$m = [['id' => 1, 'kind' => 'bp', 'day' => '2026-11-28', 'ts' => 1795000000, 'sys' => 136.0, 'dia' => 85.0, 'pulse' => 66.0, 'value' => null, 'context' => null, 'source' => 'x', 'manual' => true],
			['id' => 2, 'kind' => 'glucose', 'day' => '2026-11-28', 'ts' => 1795000100, 'sys' => null, 'dia' => null, 'pulse' => null, 'value' => 104.0, 'context' => 'fasting', 'source' => 'x', 'manual' => true]];
		$v = Vitals::stats($rows, $m, '2026-11-29');
		$this->assertTrue($v['bp']['has']);
		$this->assertSame('high_normal', $v['bp']['last']['category']);
		$this->assertSame(7, $v['bp']['avg7']['days']);
		$this->assertTrue($v['bp']['avg7']['sys'] > 130);
		$this->assertSame(90, $v['bp']['normal']['sys']['n']);
		$this->assertTrue(abs($v['bp']['normal']['sys']['mean'] - 120) < 1);
		$this->assertSame(1, $v['bp']['age_days']);
		$this->assertSame('elevated', $v['glucose']['last']['category']);
		$this->assertSame(['min' => 90.0, 'max' => 130.0], $v['glucose']['range30']);
	}

	public function testNeutralHintsOnlyWhenClearlyAboveOwnPast(): void {
		$keys = fn ($rows) => array_column(Vitals::hints($rows, '2026-11-28'), 'key');
		$this->assertSame(['bp_up', 'glucose_up'], $keys($this->rows(true)));
		$this->assertSame([], $keys($this->rows(false)));
		$h = Vitals::hints($this->rows(true), '2026-11-28')[0];
		$this->assertSame(7, $h['params']['days']);
		// part of the general early hints
		$this->assertContains('bp_up', array_column(Insights::warnings($this->rows(true)), 'key'));
		// too few own readings: no hint at all
		$this->assertSame([], $keys(array_slice($this->rows(true), -12)));
	}

	public function testSleepStageAveragesAndNormal(): void {
		$rows = [];
		for ($i = 59; $i >= 0; $i--) {
			$deep = $i < 7 ? 45 : 70;
			$rows[] = ['day' => Insights::addDays('2026-11-28', -$i), 'sleep_total' => 420, 'sleep_deep' => $deep, 'sleep_rem' => 90, 'sleep_core' => 420 - 90 - $deep,
				'sleep_awake' => 12, 'sleep_start' => null, 'sleep_end' => null, 'sleep_seg' => null];
		}
		$s = SleepStages::summary($rows);
		$this->assertSame(7, $s['avg7']['nights']);
		$this->assertSame(45, $s['avg7']['deep']);
		$this->assertSame(0.107, $s['avg7']['deep_share']);
		$this->assertSame(0.167, $s['normal']['deep']['median']);
		$this->assertSame(53, $s['normal']['nights']);
		$this->assertSame(30, $s['avg30']['nights']);
		$this->assertCount(7, SleepStages::nights($rows, 7));
		$this->assertSame(['has' => false], SleepStages::summary([]));
		// a night without stages (old import) still has a total but no shares
		$n = SleepStages::night(['day' => '2026-01-01', 'sleep_total' => 400, 'sleep_deep' => null, 'sleep_rem' => null, 'sleep_core' => null]);
		$this->assertFalse($n['staged']);
		$this->assertNull($n['hypnogram']);
	}
}
