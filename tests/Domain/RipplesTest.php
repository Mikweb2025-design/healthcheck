<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Tests\Domain;

use OCA\HealthCheck\Domain\Insights;
use OCA\HealthCheck\Domain\Ripples;
use OCA\HealthCheck\Tests\TestCase;

class RipplesTest extends TestCase {
	/** $days values ending the day before $today, small deterministic wobble; $change(i, row) edits one */
	private static function rows(int $days, ?callable $change = null, string $today = '2026-12-26'): array {
		$out = [];
		for ($i = 0; $i < $days; $i++) {
			$w = (($i * 7919) % 11) - 5;
			$r = ['day' => Insights::addDays($today, $i - $days), 'resting_hr' => 55 + $w * 0.2, 'hrv' => 55 + $w * 0.6, 'sleep_total' => 440 + $w * 3, 'steps' => 8000 + $w * 80, 'spo2_avg' => 0.96];
			$out[] = $change !== null ? $change($i, $r) : $r;
		}
		return $out;
	}

	/** a short night every 14th day; resting heart rate up on the day and the two after it */
	private static function shortNights(int $days = 300, string $today = '2026-12-26'): array {
		return self::rows($days, static function (int $i, array $r): array {
			$k = $i % 14;
			if ($i >= 40 && $k === 0) {
				$r['sleep_total'] = 290;
			}
			if ($i >= 40 && $k <= 2) {
				$r['resting_hr'] += [6, 5, 4][$k];
			}
			return $r;
		}, $today);
	}

	private static function metric(array $o, string $id): array {
		foreach ($o['metrics'] as $m) {
			if ($m['id'] === $id) {
				return $m;
			}
		}
		throw new \RuntimeException('metric ' . $id);
	}

	public function testNoData(): void {
		$o = Ripples::build([], [], [], '2026-12-26');
		$this->assertSame('nodata', $o['status']);
		$this->assertSame([], $o['metrics']);
	}

	public function testOneDayIsTooShort(): void {
		$o = Ripples::build(self::rows(1), [], [], '2026-12-26');
		$this->assertSame('history', $o['status']);
		$this->assertSame(1, $o['have']);
	}

	public function testQuietHistoryHasNoEvents(): void {
		$o = Ripples::build(self::rows(200), [], [], '2026-12-26');
		$this->assertSame('noevents', $o['status']);
		$this->assertSame(0, $o['triggers'][0]['n']);
	}

	public function testRippleIsFoundWithItsLength(): void {
		$o = Ripples::build(self::shortNights(), [], [], '2026-12-26');
		$this->assertSame('ok', $o['status']);
		$this->assertSame('short_night', $o['trigger']);
		$this->assertSame('resting_hr', $o['lead']);
		$m = self::metric($o, 'resting_hr');
		$this->assertSame(1, $m['dir']);
		$this->assertSame(0, $m['first']);
		$this->assertSame(2, $m['last']);
		$this->assertSame(3, $m['back']);
		$this->assertFalse($m['already']);
		$this->assertTrue($m['peak'] > 4.5 && $m['peak'] < 7.5);
		$this->assertSame($m['n'], count($m['lines']));
		$this->assertNull(self::metric($o, 'hrv')['peak'], 'the untouched value shows nothing');
		$sleep = self::metric($o, 'sleep_total');
		$this->assertTrue($sleep['own']);
		$this->assertNull($sleep['peak'], 'the defining value on day 0 is no finding');
	}

	public function testSameDataSameBand(): void {
		$a = Ripples::build(self::shortNights(), [], [], '2026-12-26');
		$b = Ripples::build(self::shortNights(), [], [], '2026-12-26');
		$this->assertSame($a['metrics'], $b['metrics']);
	}

	public function testYearEndAndDstDoNotShiftDays(): void {
		foreach (['2027-01-04', '2027-04-02', '2026-10-30'] as $today) {
			$o = Ripples::build(self::shortNights(300, $today), [], [], $today);
			$m = self::metric($o, 'resting_hr');
			$this->assertSame(2, $m['last'], $today);
			foreach ($m['lines'] as $l) {
				$this->assertTrue($l['v'][3] > 4, $today . ' ' . $l['d']);
			}
		}
	}

	public function testTodayIsNotUsed(): void {
		$rows = self::rows(100);
		$rows[] = ['day' => '2026-12-26', 'resting_hr' => 90, 'hrv' => 10, 'sleep_total' => 100, 'steps' => 200, 'spo2_avg' => 0.9];
		$o = Ripples::build($rows, [], [], '2026-12-26');
		$this->assertSame('2026-12-25', $o['to']);
		$this->assertSame(0, $o['triggers'][0]['n']);
	}

	public function testDaysCloseTogetherCountOnce(): void {
		$habits = [];
		foreach ([100, 101, 102, 103, 104, 120] as $i) {
			$habits[Insights::addDays('2026-12-26', $i - 200)] = ['alcohol'];
		}
		$o = Ripples::build(self::rows(200), [], $habits, '2026-12-26', 't:alcohol');
		$this->assertSame('few', $o['status']);
		$this->assertSame(2, $o['count'], 'a run of evenings is one event, however long');
	}

	public function testTagsOwnLabelsAndTheNoneTag(): void {
		$habits = [];
		for ($i = 60; $i < 200; $i += 10) {
			$habits[Insights::addDays('2026-12-26', $i - 200)] = ['c:Espresso', 'none'];
		}
		$o = Ripples::build(self::rows(200), [], $habits, '2026-12-26', 't:c:Espresso');
		$this->assertSame('ok', $o['status']);
		$this->assertSame('t:c:Espresso', $o['trigger']);
		$this->assertFalse(in_array('t:none', array_column($o['triggers'], 'id'), true));
		$this->assertNull($o['lead']);
	}

	public function testWorkoutsOfOneDayAddUpAndUnknownTriggerFallsBack(): void {
		$w = [];
		for ($i = 60; $i < 200; $i += 12) {
			$d = Insights::addDays('2026-12-26', $i - 200);
			$w[] = ['day' => $d, 'duration_min' => 30];
			$w[] = ['day' => $d, 'duration_min' => 30];
		}
		$o = Ripples::build(self::rows(200), $w, [], '2026-12-26', 'nonsense');
		$this->assertSame('long_workout', $o['trigger']);
		$this->assertSame(60, $o['rule']['minutes']);
		$this->assertSame(12, $o['count']);
	}

	public function testGapsStayGapsAndPreExistingIsSaid(): void {
		$rows = self::rows(300, static function (int $i, array $r): array {
			$k = $i % 14;
			if ($i >= 40 && $k === 0) {
				$r['sleep_total'] = 290;
			}
			if ($i >= 40 && ($k <= 1 || $k === 13)) {
				$r['resting_hr'] += 6;
			}
			if ($k === 5) {
				$r['hrv'] = null;
			}
			return $r;
		});
		$o = Ripples::build($rows, [], [], '2026-12-26', 'short_night');
		$this->assertTrue(self::metric($o, 'resting_hr')['already']);
		$this->assertNull(self::metric($o, 'hrv')['mid'][3 + 5]);
		$this->assertSame(0, self::metric($o, 'hrv')['out'][3 + 5]);
	}
}
