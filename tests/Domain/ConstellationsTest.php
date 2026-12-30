<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Tests\Domain;

use OCA\HealthCheck\Domain\Constellations;
use OCA\HealthCheck\Domain\Insights;
use OCA\HealthCheck\Tests\TestCase;

final class ConstellationsTest extends TestCase {
	private const TODAY = '2027-01-10';

	/** two plainly different kinds of days, alternating in blocks of three */
	private function two(int $n, string $today = self::TODAY): array {
		$rows = [];
		for ($i = $n; $i >= 1; $i--) {
			$a = intdiv($i, 3) % 2 === 0;
			$rows[] = ['day' => Insights::addDays($today, -$i), 'sleep_total' => ($a ? 480 : 340) + $i % 7, 'resting_hr' => ($a ? 52 : 62) + ($i % 5) / 5,
				'hrv' => ($a ? 66 : 40) + $i % 4, 'steps' => ($a ? 12000 : 5000) + ($i % 11) * 40];
		}
		return $rows;
	}

	public function testEmpty(): void {
		$o = Constellations::build([], [], [], self::TODAY);
		$this->assertSame('nodata', $o['status']);
		$this->assertSame([], $o['stars']);
	}

	public function testOneDayAndShortHistory(): void {
		$o = Constellations::build($this->two(1), [], [], self::TODAY);
		$this->assertSame('history', $o['status']);
		$this->assertSame(1, $o['have']);
		$this->assertSame('history', Constellations::build($this->two(Constellations::MIN_DAYS - 1), [], [], self::TODAY)['status']);
		$this->assertSame('ok', Constellations::build($this->two(Constellations::MIN_DAYS), [], [], self::TODAY)['status']);
	}

	public function testOneKindOfValueIsNotEnough(): void {
		$rows = array_map(static fn (array $r): array => ['day' => $r['day'], 'steps' => $r['steps']], $this->two(100));
		$this->assertSame('thin', Constellations::build($rows, [], [], self::TODAY)['status']);
	}

	public function testIdenticalDaysGiveNoGroups(): void {
		$rows = array_map(static fn (array $r): array => ['day' => $r['day'], 'sleep_total' => 420, 'resting_hr' => 55, 'hrv' => 50, 'steps' => 8000], $this->two(100));
		$this->assertSame('alike', Constellations::build($rows, [], [], self::TODAY)['status']);
	}

	public function testTwoKindsAreFoundAndNamed(): void {
		$o = Constellations::build($this->two(120), [], [], self::TODAY);
		$this->assertSame('ok', $o['status']);
		$this->assertCount(2, $o['groups']);
		$this->assertTrue($o['clear']);
		$this->assertSame(120, count($o['stars']));
		$this->assertSame(120, $o['groups'][0]['n'] + $o['groups'][1]['n']);
		$this->assertTrue($o['groups'][0]['n'] >= $o['groups'][1]['n']);
		foreach ($o['groups'] as $g) {
			$this->assertCount(2, $g['traits']);
			$this->assertTrue($g['next']['n'] > 0 && array_sum($g['next']['to']) === $g['next']['n']);
		}
		foreach ($o['stars'] as $s) {
			$this->assertTrue(abs($s[2]) <= 1 && abs($s[3]) <= 1);
		}
	}

	public function testSameDaysSameSkyAndOrderDoesNotMatter(): void {
		$a = Constellations::build($this->two(150), [], [], self::TODAY);
		$this->assertSame(json_encode($a), json_encode(Constellations::build(array_reverse($this->two(150)), [], [], self::TODAY)));
	}

	public function testTodayFutureAndTooOldAreLeftOut(): void {
		$rows = $this->two(100);
		foreach ([self::TODAY, '2027-03-01', Insights::addDays(self::TODAY, -Constellations::HISTORY - 1)] as $day) {
			$rows[] = ['day' => $day, 'sleep_total' => 400, 'resting_hr' => 55, 'hrv' => 50, 'steps' => 900];
		}
		$o = Constellations::build($rows, [], [], self::TODAY);
		$this->assertSame(100, $o['have']);
		$this->assertSame(Insights::addDays(self::TODAY, -1), $o['to']);
	}

	public function testMissingAndImplausibleValuesAreNotFilledIn(): void {
		$rows = $this->two(100);
		$rows[0]['hrv'] = null;
		$rows[1]['resting_hr'] = 900;
		$o = Constellations::build($rows, [], [], self::TODAY);
		$this->assertSame(98, $o['have']);
		$this->assertSame(2, $o['skipped']);
	}

	public function testRareValueDoesNotShrinkTheSky(): void {
		$rows = $this->two(100);
		foreach ($rows as $i => &$r) {
			if ($i % 2) {
				$r['hrv'] = null;
			}
		}
		unset($r);
		$o = Constellations::build($rows, [], [], self::TODAY);
		$this->assertNotContains('hrv', $o['metrics']);
		$this->assertSame(100, $o['have']);
	}

	public function testMonthsAcrossYearEndAndSummerTime(): void {
		$o = Constellations::build($this->two(120), [], [], self::TODAY);
		$this->assertSame(['2026-09', '2026-10', '2026-11', '2026-12', '2027-01'], array_column($o['months'], 'month'));
		$this->assertSame(120, array_sum(array_map(static fn (array $m): int => array_sum($m['n']), $o['months'])));
		// 2027-01-04 was a Monday, 2026-03-29 (clock change) a Sunday
		$this->assertSame(1, Constellations::weekday(\OCA\HealthCheck\Domain\Echoes::num('2027-01-04')));
		$this->assertSame(7, Constellations::weekday(\OCA\HealthCheck\Domain\Echoes::num('2026-03-29')));
	}

	public function testTagsAndWorkoutsOfAGroup(): void {
		$rows = $this->two(120);
		$short = array_values(array_filter($rows, static fn (array $r): bool => $r['sleep_total'] < 400));
		$habits = [];
		foreach (array_slice($short, 0, 10) as $r) {
			$habits[$r['day']] = ['alcohol'];
		}
		$o = Constellations::build($rows, array_map(static fn (array $r): array => ['day' => $r['day'], 'duration_min' => 40], $short), $habits, self::TODAY);
		$hit = array_values(array_filter($o['groups'], static fn (array $g): bool => $g['tags'] !== []));
		$this->assertCount(1, $hit);
		$this->assertSame(['tag' => 'alcohol', 'n' => 10, 'of' => 10], $hit[0]['tags'][0]);
		$this->assertSame(1.0, (float)$hit[0]['workout']['in']);
	}

	public function testShiftNeedsEnoughDaysAndARealChange(): void {
		$now = 1000;
		$labels = [];
		for ($i = $now - 120; $i < $now; $i++) {
			$labels[$i] = $i >= $now - 30 ? 1 : 0;
		}
		$s = Constellations::shift($labels, 2, $now);
		$this->assertSame([30, 0], [$s['group'] === 0 ? $s['nowOf'] : $s['now'], $s['group'] === 0 ? $s['now'] : $s['before']]);
		$this->assertNull(Constellations::shift(array_slice($labels, -20, null, true), 2, $now));
		$this->assertNull(Constellations::shift(array_fill_keys(range($now - 120, $now - 1), 0), 2, $now));
	}

	public function testMedianAndFlatPlane(): void {
		$this->assertSame(2.5, Constellations::median([4, 1, 3, 2]));
		$this->assertSame(0.0, Constellations::median([]));
		[$x, $y] = Constellations::plane([[0.0, 0.0], [1.0, 0.0], [2.0, 0.0]], [[0.0, 0.0], [2.0, 0.0]], [2, 1]);
		$this->assertTrue(abs(abs($x[0]) - 1) < 1e-6 && abs($x[0] * $y[0] + $x[1] * $y[1]) < 1e-6);
	}

	public function testBigHistoryStaysFast(): void {
		$rows = $this->two(1095);
		$t = microtime(true);
		$this->assertSame('ok', Constellations::build($rows, [], [], self::TODAY)['status']);
		$this->assertTrue(microtime(true) - $t < 5.0);
	}
}
