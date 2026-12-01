<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Tests\Domain;

use OCA\HealthCheck\Domain\Agent;
use OCA\HealthCheck\Domain\BodyAge;
use OCA\HealthCheck\Domain\Wrapped;
use OCA\HealthCheck\Tests\TestCase;

/** Year in review from a synthetic year. */
class WrappedTest extends TestCase {
	public function testYearNumbers(): void {
		$rows = BodyAgeTest::rows('2026-11-30', 355, ['steps' => 9000, 'sleep_total' => 450]);
		$rows[200]['steps'] = 25000;
		$workouts = [
			['day' => '2026-03-01', 'activity' => 'Running', 'duration_min' => 60, 'distance_m' => 10000, 'kcal' => 600],
			['day' => '2026-03-08', 'activity' => 'Running', 'duration_min' => 30, 'distance_m' => 5000, 'kcal' => 300],
			['day' => '2026-04-01', 'activity' => 'Cycling', 'duration_min' => 120, 'distance_m' => 40000, 'kcal' => 900],
			['day' => '2025-12-31', 'activity' => 'Yoga', 'duration_min' => 60, 'distance_m' => null, 'kcal' => 100],
		];
		$this->assertSame([2026], Wrapped::years($rows), '2025 has fewer than 30 days');
		$w = Wrapped::build($rows, $workouts, Agent::goals([]), 2026, BodyAge::profile(1980, 'm', 2026));
		$this->assertSame(2026, $w['year']);
		$this->assertSame('2026-01-01', $w['from']);
		$this->assertSame(334, $w['daysWithData']);
		$this->assertSame(25000, $w['steps']['best']['steps']);
		$this->assertSame(3, $w['workouts']['count'], 'only workouts of the year');
		$this->assertSame('Cycling', $w['workouts']['top'][0]['activity'], 'sorted by time');
		$this->assertSame(2, $w['workouts']['top'][1]['count']);
		$this->assertSame(round(334 * 6 / 42.195, 1), $w['distance']['marathons']);
		$this->assertSame(450, $w['sleep']['avg']);
		$this->assertSame(210, $w['sleep']['bedtime'], 'sleep starts 23:30 = 210 min after 20:00');
		$this->assertCount(11, $w['months']);
		$this->assertTrue($w['bodyAge'] !== null && $w['bodyAge']['from']['day'] < $w['bodyAge']['to']['day']);
		$this->assertTrue($w['topWeekday'] >= 0 && $w['topWeekday'] <= 6);
		$this->assertNull(Wrapped::build($rows, $workouts, Agent::goals([]), 2019));
	}
}
