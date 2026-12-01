<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Tests\Domain;

use OCA\HealthCheck\Domain\BodyAge;
use OCA\HealthCheck\Domain\Insights;
use OCA\HealthCheck\Tests\TestCase;

/** Body age from synthetic rows only. */
class BodyAgeTest extends TestCase {
	/** $n days ending on $last with fixed values; bed at 23:00 + $jitter(i) minutes (Europe/Berlin, winter) */
	public static function rows(string $last, int $n, array $v, ?callable $jitter = null): array {
		$rows = [];
		for ($i = $n - 1; $i >= 0; $i--) {
			$day = Insights::addDays($last, -$i);
			$wake = (new \DateTimeImmutable($day . ' 07:00', new \DateTimeZone('Europe/Berlin')))->getTimestamp();
			$sleep = (int)($v['sleep_total'] ?? 450);
			$shift = $jitter ? (int)$jitter($i) * 60 : 0;
			$rows[] = ['day' => $day, 'steps' => $v['steps'] ?? 9000, 'resting_hr' => $v['resting_hr'] ?? 55, 'hrv' => $v['hrv'] ?? 55,
				'vo2max' => $i % 7 === 0 ? ($v['vo2max'] ?? 45) : null, 'sleep_total' => $sleep, 'spo2_avg' => $v['spo2_avg'] ?? 0.97,
				'sleep_start' => $wake - $sleep * 60 + $shift, 'sleep_end' => $wake + $shift, 'distance_m' => 6000, 'active_kcal' => 400];
		}
		return $rows;
	}

	public function testFitAndRegularIsYounger(): void {
		$p = BodyAge::profile(1980, 'm', 2026);
		$b = BodyAge::compute(self::rows('2026-11-30', 40, ['vo2max' => 48, 'resting_hr' => 52, 'hrv' => 60, 'steps' => 11000]), $p);
		$this->assertSame(46, $b['age']);
		$this->assertCount(6, $b['factors']);
		$this->assertTrue($b['bodyAge'] < 40, 'fit, regular sleeper: clearly younger, got ' . $b['bodyAge']);
		$this->assertSame(round($b['bodyAge'] - 46, 1), $b['diff']);
		$this->assertTrue($b['score'] > 70);
		$byKey = array_column($b['factors'], null, 'key');
		$this->assertSame('good', $byKey['vo2max']['status']);
		$this->assertSame(35, $byKey['vo2max']['fitnessAge'], 'm: (62.5 − 48) / 0.42 ≈ 34.5');
		$this->assertSame('good', $byKey['sleep_regularity']['status']);
		$this->assertFalse($b['needsProfile']);
	}

	public function testUnfitIsOlderAndIrregularSleepCounts(): void {
		$p = BodyAge::profile(1980, 'f', 2026);
		$jit = fn (int $i) => ($i % 2 ? 1 : -1) * 90; // midpoint jumps by 3 h between nights
		$b = BodyAge::compute(self::rows('2026-11-30', 40, ['vo2max' => 25, 'resting_hr' => 76, 'hrv' => 22, 'steps' => 3000, 'sleep_total' => 330], $jit), $p);
		$this->assertTrue($b['bodyAge'] > 56, 'got ' . $b['bodyAge']);
		$byKey = array_column($b['factors'], null, 'key');
		$this->assertSame('work', $byKey['sleep_regularity']['status']);
		$this->assertSame('work', $byKey['sleep_duration']['status']);
		$this->assertSame(3.0, $byKey['steps']['years'], 'capped at +3');
		$this->assertTrue($b['score'] < 30);
	}

	public function testWithoutBirthYearOnlyScore(): void {
		$b = BodyAge::compute(self::rows('2026-11-30', 40, []), BodyAge::profile(null, '', 2026));
		$this->assertNull($b['bodyAge']);
		$this->assertNull($b['age']);
		$this->assertTrue($b['needsProfile']);
		$this->assertTrue(is_int($b['score']));
	}

	public function testTooFewFactorsAndMissing(): void {
		$rows = [];
		for ($i = 29; $i >= 0; $i--) {
			$rows[] = ['day' => Insights::addDays('2026-11-30', -$i), 'steps' => 8000, 'resting_hr' => 60];
		}
		$b = BodyAge::compute($rows, BodyAge::profile(1990, '', 2026));
		$this->assertNull($b['bodyAge'], 'two factors are not enough');
		$this->assertNull($b['score']);
		$this->assertContains('vo2max', $b['missing']);
		$this->assertNull(BodyAge::compute([], BodyAge::profile(1990, '', 2026)));
	}

	public function testProfileValidationAndHelpers(): void {
		$this->assertNull(BodyAge::profile(2020, 'x', 2026)['birthYear'], 'younger than 10');
		$this->assertNull(BodyAge::profile('abc', 'm', 2026)['birthYear']);
		$this->assertSame('', BodyAge::profile(1980, 'x', 2026)['sex']);
		$this->assertSame(1980, BodyAge::profile('1980', 'f', 2026)['birthYear']);
		$this->assertSame(18.0, BodyAge::fitnessAge(80, 'm'), 'clamped');
		$this->assertSame(90.0, BodyAge::fitnessAge(5, 'f'), 'clamped');
		$tz = new \DateTimeZone('Europe/Berlin');
		$s = (new \DateTimeImmutable('2026-01-10 23:00', $tz))->getTimestamp();
		$this->assertSame(900.0, BodyAge::midpoint(['sleep_start' => $s, 'sleep_end' => $s + 8 * 3600], $tz), '03:00 = 15 h after noon');
		$this->assertNull(BodyAge::midpoint(['sleep_start' => $s, 'sleep_end' => $s], $tz));
	}

	public function testHistoryPerMonth(): void {
		$p = BodyAge::profile(1980, 'm', 2026);
		$rows = array_merge(self::rows('2026-08-31', 120, ['resting_hr' => 70, 'steps' => 4000]), self::rows('2026-11-30', 91, ['resting_hr' => 52, 'steps' => 12000]));
		$h = BodyAge::history($rows, $p, 6);
		$this->assertSame('2026-11-30', $h[count($h) - 1]['day']);
		$this->assertSame('2026-06-30', $h[0]['day']);
		$this->assertTrue($h[count($h) - 1]['bodyAge'] < $h[0]['bodyAge'], 'improves after the change');
	}
}
