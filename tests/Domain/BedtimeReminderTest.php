<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Tests\Domain;

use OCA\HealthCheck\Domain\BedtimeReminder as B;
use OCA\HealthCheck\Tests\TestCase;

class BedtimeReminderTest extends TestCase {
	private function at(string $local, string $tz = 'Europe/Berlin'): \DateTimeImmutable {
		return new \DateTimeImmutable($local, new \DateTimeZone($tz));
	}

	public function testDueWindowAndNoRepeat(): void {
		$this->assertFalse(B::due($this->at('2026-12-09 21:59'), '22:15', null));
		$this->assertTrue(B::due($this->at('2026-12-09 22:15'), '22:15', null));
		$this->assertTrue(B::due($this->at('2026-12-09 22:40'), '22:15', null), 'job runs every 15 min: late is fine');
		$this->assertTrue(B::due($this->at('2026-12-09 23:14'), '22:15', null));
		$this->assertFalse(B::due($this->at('2026-12-09 23:15'), '22:15', null), 'grace over');
		$this->assertFalse(B::due($this->at('2026-12-09 22:30'), '22:15', '2026-12-09'), 'already sent tonight');
		$this->assertTrue(B::due($this->at('2026-12-10 22:30'), '22:15', '2026-12-09'), 'next night');
	}

	public function testPastMidnightWindDown(): void {
		$this->assertSame('2026-12-10', B::nightKey($this->at('2026-12-10 00:40'), 30));
		$this->assertSame('2026-12-09', B::nightKey($this->at('2026-12-10 00:20'), 30), 'before the wind-down time it is still last evening');
		// wind-down 23:50, notified at 23:55 and the job runs again at 00:10: same night, no second reminder
		$first = $this->at('2026-12-09 23:55');
		$this->assertTrue(B::due($first, '23:50', null));
		$key = B::nightKey($first, 23 * 60 + 50);
		$this->assertSame('2026-12-09', $key);
		$this->assertFalse(B::due($this->at('2026-12-10 00:10'), '23:50', $key), 'crossing midnight is still the same night');
		$this->assertTrue(B::due($this->at('2026-12-10 23:55'), '23:50', $key));
	}

	public function testSnoozeAndNoSuggestion(): void {
		$now = $this->at('2026-12-09 22:20');
		$this->assertFalse(B::due($now, '22:15', null, $now->getTimestamp() + 3600), 'snoozed');
		$this->assertTrue(B::due($now, '22:15', null, $now->getTimestamp() - 1), 'snooze over');
		$this->assertFalse(B::due($now, null, null));
		$this->assertFalse(B::due($now, 'soon', null));
	}

	public function testTimeZoneIsTheUsers(): void {
		$utc = new \DateTimeImmutable('2026-12-09 21:20:00', new \DateTimeZone('UTC'));
		$tokyo = $utc->setTimezone(new \DateTimeZone('Asia/Tokyo')); // 06:20
		$berlin = $utc->setTimezone(new \DateTimeZone('Europe/Berlin')); // 22:20
		$this->assertTrue(B::due($berlin, '22:15', null));
		$this->assertFalse(B::due($tokyo, '22:15', null));
		$ny = $utc->setTimezone(new \DateTimeZone('America/New_York')); // 16:20
		$this->assertFalse(B::due($ny, '22:15', null));
	}

	public function testDstDay(): void {
		// 2026-03-29 Berlin: 02:00 -> 03:00; a 02:30 wind-down does not exist, the job is not confused
		$this->assertFalse(B::due($this->at('2026-03-29 01:59'), '02:30', null));
		$this->assertTrue(is_bool(B::due($this->at('2026-03-29 03:10'), '02:30', null)));
	}

	public function testMinutesAndSnoozeInput(): void {
		$this->assertSame(1335, B::minutes('22:15'));
		$this->assertSame(0, B::minutes('0:00'));
		$this->assertNull(B::minutes('24:00'));
		$this->assertNull(B::minutes('x'));
		$this->assertSame(1000 + 86400, B::snoozeUntil(1000, 1));
		$this->assertSame(1000 + 7 * 86400, B::snoozeUntil(1000, '7'));
		$this->assertSame(0, B::snoozeUntil(1000, 0));
		$this->assertNull(B::snoozeUntil(1000, 30));
		$this->assertNull(B::snoozeUntil(1000, 'abc'));
	}
}
