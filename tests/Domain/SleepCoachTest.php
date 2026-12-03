<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Tests\Domain;

use OCA\HealthCheck\Domain\Insights;
use OCA\HealthCheck\Domain\SleepCoach;
use OCA\HealthCheck\Tests\TestCase;

/** Sleep coach on fixtures: early bird, night owl, shift pattern, sparse data, need estimate, debt arithmetic. */
class SleepCoachTest extends TestCase {
	/** 2026-11-02 is a Monday; wake-up days run from there */
	private const START = '2026-11-02';

	/** @param callable(int,int):array{0:int,1:int} $f (dayIndex, isoWeekday) => [bedMinutesAfterPrevMidnight(may be negative), wakeMinutes] */
	private static function nights(int $n, callable $f): array {
		$out = [];
		for ($i = 0; $i < $n; $i++) {
			$wake = Insights::addDays(self::START, $i);
			$wd = (int)(new \DateTimeImmutable($wake))->format('N');
			[$bed, $up] = $f($i, $wd);
			$s = (new \DateTimeImmutable($wake . ' 00:00:00'))->modify(($bed >= 0 ? '+' : '') . $bed . ' minutes')->format('Y-m-d H:i');
			$e = (new \DateTimeImmutable($wake . ' 00:00:00'))->modify('+' . $up . ' minutes')->format('Y-m-d H:i');
			$out[] = ['start' => $s, 'end' => $e, 'source' => 'watch'];
		}
		return $out;
	}

	public function testEarlyBird(): void {
		// work days 21:45 -> 05:45 (mid 01:45), free days 22:30 -> 06:30 (mid 02:30)
		$n = self::nights(28, fn ($i, $wd) => $wd >= 6 ? [-90, 390] : [-135 + ($i % 3 - 1) * 5, 345]);
		$r = SleepCoach::compute($n, ['birthYear' => 1985, 'needMin' => 480]);
		$this->assertSame('early', $r['chronotype']['label']);
		$this->assertTrue($r['chronotype']['msfscMin'] < 180);
		$this->assertSame('regular', $r['regularity']['label']);
		$this->assertTrue($r['socialJetlag']['minutes'] >= 30 && $r['socialJetlag']['minutes'] <= 60, (string)$r['socialJetlag']['minutes']);
		$this->assertSame('mild', $r['socialJetlag']['level']);
		$this->assertSame('05:45', $r['tonight']['wake']);
		$this->assertSame('21:30', $r['tonight']['bedtime'], 'wake 05:45 − 8 h − 15 min');
		$this->assertSame('20:30', $r['tonight']['windDown']);
		$this->assertTrue($r['score']['value'] >= 80);
	}

	public function testNightOwl(): void {
		// work days 00:30 -> 07:30 (mid 04:00), free days 02:30 -> 11:00 (mid 06:45)
		$n = self::nights(28, fn ($i, $wd) => $wd >= 6 ? [150, 660] : [30, 450]);
		$r = SleepCoach::compute($n, ['birthYear' => 1995, 'needMin' => 480]);
		$this->assertSame('late', $r['chronotype']['label']);
		$this->assertTrue($r['chronotype']['msfscMin'] >= 300);
		$this->assertSame('high', $r['socialJetlag']['level']);
		$this->assertSame(165, $r['socialJetlag']['minutes']);
		$this->assertSame(165, $r['socialJetlag']['signed']);
		$this->assertSame('irregular', $r['regularity']['label'], 'weekend shift of 2.75 h shows up as spread');
	}

	public function testShiftPatternIsNotLabelled(): void {
		// a week of night shifts (sleep 08:00 -> 15:00), a week of days (23:00 -> 07:00)
		$n = self::nights(28, fn ($i, $wd) => intdiv($i, 7) % 2 === 0 ? [480, 900] : [-60, 420]);
		$r = SleepCoach::compute($n, ['needMin' => 480]);
		$this->assertSame('irregular', $r['chronotype']['label']);
		$this->assertSame('shift_like', $r['chronotype']['reason']);
		$this->assertSame('irregular', $r['regularity']['label']);
		$this->assertNull($r['socialJetlag']);
		$this->assertTrue($r['regularity']['sdMin'] > 120);
	}

	public function testSparseData(): void {
		$n = self::nights(4, fn ($i, $wd) => [-60, 420]);
		$r = SleepCoach::compute($n, ['birthYear' => 1990]);
		$this->assertSame(480, $r['need']['minutes']);
		$this->assertSame('prior', $r['need']['confidence']);
		$this->assertNull($r['chronotype']['label']);
		$this->assertSame('sparse', $r['chronotype']['reason']);
		$this->assertNull($r['regularity']);
		$this->assertNull($r['tonight']);
		$this->assertSame('low', $r['confidence']);
		$this->assertSame('unknown', $r['debt']['level']);
		$e = SleepCoach::compute([]);
		$this->assertSame(0, $e['nights']);
		$this->assertNull($e['score']);
		$this->assertSame(450, SleepCoach::compute([], ['birthYear' => 1950, 'asOf' => '2026-11-30'])['need']['minutes']);
		$this->assertSame(540, SleepCoach::compute([], ['birthYear' => 2014, 'asOf' => '2026-11-30'])['need']['minutes']);
	}

	public function testDebtArithmeticAndPlan(): void {
		// 14 nights of 7 h against a need of 8 h: debt = 60 · Σ 0.9^i (i = 0..13)
		$n = self::nights(14, fn ($i, $wd) => [-60, 360]);
		$r = SleepCoach::compute($n, ['needMin' => 480]);
		$sum = 0.0;
		for ($i = 0; $i < 14; $i++) {
			$sum += 60 * 0.9 ** $i;
		}
		$this->assertSame((int)round($sum), $r['debt']['minutes']);
		$this->assertSame('high', $r['debt']['level']);
		$this->assertSame(5, $r['debt']['plan']['nights']);
		$this->assertSame(45, $r['debt']['plan']['extraPerNightMin']);
		// bedtime moves earlier but at most 45 min per step against the usual 23:00
		$this->assertTrue($r['tonight']['stepLimited']);
		$this->assertSame('22:15', $r['tonight']['bedtime']);
		// no debt when sleeping 8.5 h
		$ok = SleepCoach::compute(self::nights(14, fn ($i, $wd) => [-60, 450]), ['needMin' => 480]);
		$this->assertSame(0, $ok['debt']['minutes']);
		$this->assertNull($ok['debt']['plan']);
	}

	public function testNeedFromGoodDays(): void {
		// duration varies 6.0 .. 9.0 h; HRV and energy are best after long nights, so the estimate moves above the 8 h prior but stays shrunk
		$nights = [];
		$rows = [];
		for ($i = 0; $i < 60; $i++) {
			$wake = Insights::addDays(self::START, $i);
			$dur = 360 + ($i * 37 % 13) * 15;
			$s = (new \DateTimeImmutable($wake . ' 07:00'))->modify('-' . $dur . ' minutes')->format('Y-m-d H:i');
			$nights[] = ['start' => $s, 'end' => $wake . ' 07:00', 'durationMin' => $dur];
			$rows[] = ['day' => $wake, 'hrv' => 40 + ($dur - 360) / 12, 'energy' => $dur >= 480 ? 4 : 2];
		}
		$r = SleepCoach::compute($nights, ['birthYear' => 1988, 'rows' => $rows]);
		$this->assertTrue($r['need']['goodNights'] >= 12);
		$this->assertTrue($r['need']['rawMinutes'] > $r['need']['priorMinutes'], 'raw ' . $r['need']['rawMinutes']);
		$this->assertTrue($r['need']['minutes'] > 480 && $r['need']['minutes'] < $r['need']['rawMinutes']);
		$this->assertTrue($r['need']['minutes'] <= 570 && $r['need']['minutes'] >= 390);
		$this->assertContains($r['need']['confidence'], ['low', 'medium', 'high']);
	}

	public function testUnixInputWithTimeZoneAndNaps(): void {
		$tz = new \DateTimeZone('Europe/Berlin');
		$s = (new \DateTimeImmutable('2026-11-10 23:00', $tz))->getTimestamp();
		$e = (new \DateTimeImmutable('2026-11-11 07:00', $tz))->getTimestamp();
		$nap = ['start' => '2026-11-11 14:00', 'end' => '2026-11-11 14:40'];
		$n = SleepCoach::normalize([['start' => $s, 'end' => $e], $nap], 'Europe/Berlin');
		$this->assertCount(1, $n);
		$this->assertSame('2026-11-11', $n[0]['day']);
		$this->assertSame(480.0, $n[0]['dur']);
		$this->assertSame(420, $n[0]['wake']);
		$this->assertEquals(180, $n[0]['mid']);
	}
}
