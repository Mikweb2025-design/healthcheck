<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Tests\Domain;

use OCA\HealthCheck\Domain\Challenge;
use OCA\HealthCheck\Tests\TestCase;

/** Personal challenge: sanitising, suggestions and live progress (today = 2026-12-17). */
class ChallengeTest extends TestCase {
	private const TODAY = '2026-12-17';

	public function testSanitizeAcceptsValidAndRejectsNoise(): void {
		$c = Challenge::sanitize('steps', '8000', '7');
		$this->assertTrue($c !== null);
		$this->assertSame('steps', $c['metric']);
		$this->assertSame(8000.0, $c['target']);
		$this->assertSame(7, $c['days']);

		$this->assertSame(null, Challenge::sanitize('weight', '80', '7'));
		$this->assertSame(null, Challenge::sanitize('steps', '10', '7'));
		$this->assertSame(null, Challenge::sanitize('steps', '8000', '9'));
		$this->assertSame(null, Challenge::sanitize('sleep_total', 'abc', '7'));
		$this->assertTrue(Challenge::sanitize('sleep_total', '480', '30') !== null);
	}

	public function testSuggestMedianRoundedUp(): void {
		$rows = [];
		for ($i = 0; $i < 10; $i++) {
			$rows[] = ['day' => '2026-12-0' . ($i % 9 + 1), 'steps' => 6000 + $i * 100, 'sleep_total' => 470 + $i];
		}
		$s = Challenge::suggest($rows, self::TODAY);
		// steps 6000..6900: median 6450 -> next 500 = 6500; sleep 470..479: median 474.5 -> next 5 = 475
		$this->assertSame(6500, $s['steps']);
		$this->assertSame(475, $s['sleep_total']);

		$empty = Challenge::suggest([], self::TODAY);
		$this->assertSame(null, $empty['steps']);
		$this->assertSame(null, $empty['sleep_total']);
	}

	private function rows(): array {
		return [
			['day' => '2026-12-14', 'steps' => 9000],
			['day' => '2026-12-15', 'steps' => 5000],
			['day' => '2026-12-16', 'steps' => 8200],
			['day' => '2026-12-17', 'steps' => 10000],
		];
	}

	public function testBuildActiveProgressAndStreak(): void {
		$b = Challenge::build($this->rows(), ['metric' => 'steps', 'target' => 8000, 'days' => 7, 'start' => '2026-12-14'], self::TODAY);
		$this->assertSame('active', $b['status']);
		$this->assertSame('2026-12-20', $b['end']);
		$this->assertSame(4, $b['elapsed']);
		$this->assertSame(3, $b['metDays']);
		$this->assertSame(4, $b['daysWithData']);
		$this->assertSame(43, $b['percent']); // 3/7
		$this->assertSame(2, $b['currentStreak']); // 16 and 17
		$this->assertSame(2, $b['bestStreak']);
		$this->assertSame(true, $b['todayMet']);
		$this->assertSame(10000.0, $b['todayValue']);
		$this->assertSame(7, count($b['items']));
		$this->assertSame(true, $b['items'][6]['future']);
	}

	public function testBuildEndedChallenge(): void {
		$b = Challenge::build($this->rows(), ['metric' => 'steps', 'target' => 8000, 'days' => 4, 'start' => '2026-12-14'], self::TODAY);
		// 14-17 is exactly 4 days: still active today; one day later it has ended
		$this->assertSame('active', $b['status']);
		$b2 = Challenge::build($this->rows(), ['metric' => 'steps', 'target' => 8000, 'days' => 3, 'start' => '2026-12-14'], self::TODAY);
		$this->assertSame('ended', $b2['status']);
		$this->assertSame(2, $b2['metDays']);
		$this->assertSame(1, $b2['currentStreak']); // last day met, the day before not
		$this->assertSame(67, $b2['percent']);
	}

	public function testBuildUpcomingAndSleep(): void {
		$b = Challenge::build($this->rows(), ['metric' => 'steps', 'target' => 8000, 'days' => 7, 'start' => '2026-12-20'], self::TODAY);
		$this->assertSame('upcoming', $b['status']);
		$this->assertSame(0, $b['elapsed']);
		$this->assertSame(0, $b['percent']);

		$rows = [['day' => '2026-12-16', 'sleep_total' => 480], ['day' => '2026-12-17', 'sleep_total' => 430]];
		$s = Challenge::build($rows, ['metric' => 'sleep_total', 'target' => 460, 'days' => 2, 'start' => '2026-12-16'], self::TODAY);
		$this->assertSame(1, $s['metDays']);
		$this->assertSame(false, $s['todayMet']);
		$this->assertSame(50, $s['percent']);
	}
}
