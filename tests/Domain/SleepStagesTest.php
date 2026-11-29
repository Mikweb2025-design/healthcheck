<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Tests\Domain;

use OCA\HealthCheck\Domain\Aggregator;
use OCA\HealthCheck\Domain\Insights;
use OCA\HealthCheck\Domain\SleepStages;
use OCA\HealthCheck\Tests\TestCase;

/** Sleep stages of single nights, 7/30-day averages and the own normal (synthetic nights only). */
class SleepStagesTest extends TestCase {
	/** $n nights ending on $last; deep/rem/core minutes, a night without stages every $plainEvery-th night */
	private static function nights(string $last, int $n, int $deep = 60, int $rem = 90, int $core = 270, int $plainEvery = 0): array {
		$rows = [];
		for ($i = $n - 1; $i >= 0; $i--) {
			$day = Insights::addDays($last, -$i);
			$plain = $plainEvery > 0 && $i % $plainEvery === 0;
			$rows[] = ['day' => $day, 'sleep_total' => $deep + $rem + $core, 'sleep_deep' => $plain ? null : $deep, 'sleep_rem' => $plain ? null : $rem,
				'sleep_core' => $plain ? null : $core, 'sleep_awake' => 12, 'sleep_inbed' => null, 'sleep_start' => null, 'sleep_end' => null, 'sleep_seg' => null];
		}
		return $rows;
	}

	public function testNightTotalsSharesAndWakeUps(): void {
		$seg = (string)json_encode(['t0' => 1773092400, 'seg' => [[0, 80, 'c'], [80, 90, 'd'], [170, 10, 'a'], [180, 140, 'c'], [320, 3, 'a'], [323, 90, 'r']]]);
		$n = SleepStages::night(['day' => '2026-03-10', 'sleep_total' => 400, 'sleep_deep' => 90, 'sleep_core' => 220, 'sleep_rem' => 90, 'sleep_awake' => 13,
			'sleep_start' => 1773093000, 'sleep_end' => 1773117000, 'sleep_inbed' => 430, 'sleep_seg' => $seg]);
		$this->assertSame(400, $n['total']);
		$this->assertSame(0.225, $n['share']['deep']);
		$this->assertSame(0.55, $n['share']['core']);
		$this->assertTrue($n['staged']);
		$this->assertSame(1, $n['wake_ups'], 'only awake phases of 5 minutes or more count');
		$this->assertSame(430, $n['inbed']);
		$m = SleepStages::minutes($n['hypnogram']);
		$this->assertSame([90, 220, 90, 13], [$m['d'], $m['c'], $m['r'], $m['a']]);
		$this->assertNull(SleepStages::night(['day' => '2026-03-10', 'sleep_total' => 0]));
		$this->assertNull(SleepStages::night(null));
	}

	public function testNightWithoutStages(): void {
		$n = SleepStages::night(['day' => '2026-03-10', 'sleep_total' => 420, 'sleep_deep' => null, 'sleep_rem' => null, 'sleep_core' => null]);
		$this->assertFalse($n['staged'], 'a total without stages (older import, phone only) is not a staged night');
		$this->assertNull($n['share']['deep']);
		$this->assertNull($n['hypnogram']);
		$this->assertNull($n['wake_ups']);
	}

	public function testAveragesSkipNightsWithoutStages(): void {
		$rows = self::nights('2026-03-31', 30, 60, 90, 270, 3);
		$a = SleepStages::average($rows, '2026-03-25', '2026-03-31');
		$this->assertSame(4, $a['nights'], '7 days, 3 of them without stages');
		$this->assertSame(60, $a['deep']);
		$this->assertSame(420, $a['total']);
		$this->assertSame(0.143, $a['deep_share']);
		$this->assertSame(0.214, $a['rem_share']);
		$this->assertNull(SleepStages::average($rows, '2027-01-01', '2027-01-07'));
	}

	public function testOwnNormalNeedsTwoWeeksAndExcludesTheLastSevenNights(): void {
		$this->assertNull(SleepStages::normal(self::nights('2026-03-31', 20), '2026-03-31'), '13 nights before the last 7: not enough');
		$rows = array_merge(self::nights('2026-03-24', 60, 80, 100, 240), self::nights('2026-03-31', 7, 20, 40, 360));
		$n = SleepStages::normal($rows, '2026-03-31');
		$this->assertSame(60, $n['nights']);
		$this->assertSame(0.19, $n['deep']['median'], 'the short-deep last week does not move the normal');
		$this->assertSame($n['deep']['lo'], $n['deep']['hi']);
		$s = SleepStages::summary($rows);
		$this->assertTrue($s['has']);
		$this->assertSame('2026-03-31', $s['last']['day']);
		$this->assertSame(20, $s['avg7']['deep']);
		$this->assertTrue($s['avg7']['deep_share'] < $s['normal']['deep']['lo'], '7-day share below the own normal range');
		$this->assertSame(30, $s['avg30']['nights']);
	}

	public function testNightsNewestLastAndBoundedByDay(): void {
		$rows = self::nights('2026-03-31', 10);
		$n = SleepStages::nights($rows, 7);
		$this->assertCount(7, $n);
		$this->assertSame('2026-03-31', $n[6]['day']);
		$this->assertSame('2026-03-25', $n[0]['day']);
		$b = SleepStages::nights($rows, 3, '2026-03-28');
		$this->assertSame(['2026-03-26', '2026-03-27', '2026-03-28'], array_column($b, 'day'));
		$this->assertSame(['has' => false], SleepStages::summary([]));
	}

	public function testHypnogramFromStagesRoundTrip(): void {
		$t = 1773092400; // 22:40 local in the fixture night
		$st = ['core' => [$t, $t + 3600], 'deep' => [$t + 3600, $t + 7200], 'awake' => [$t + 7200, $t + 7800], 'rem' => [$t + 7800, $t + 9000]];
		$h = SleepStages::decode(Aggregator::hypnogram($st, $t, $t + 9000));
		$this->assertSame($t, $h['t0']);
		$this->assertSame([[0, 60, 'c'], [60, 60, 'd'], [120, 10, 'a'], [130, 20, 'r']], $h['seg']);
		$this->assertNull(Aggregator::hypnogram([], null, null));
	}
}
