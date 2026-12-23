<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Tests\Domain;

use OCA\HealthCheck\Domain\Echoes;
use OCA\HealthCheck\Domain\Insights;
use OCA\HealthCheck\Tests\TestCase;

/** Echoes: matching past stretches, what followed, honest states, year ends and gaps. */
class EchoesTest extends TestCase {
	private const TODAY = '2027-01-10';

	/** $n days ending yesterday; $f(daysBeforeYesterday) => [resting_hr, sleep_total] with a small deterministic ripple */
	private static function rows(int $n, ?callable $f = null, string $today = self::TODAY): array {
		$out = [];
		for ($b = $n - 1; $b >= 0; $b--) {
			[$hr, $sl] = $f ? $f($b) : [0, 0];
			$out[] = ['day' => Insights::addDays($today, -1 - $b), 'resting_hr' => 55 + $b % 3 + $hr, 'sleep_total' => 430 + ($b % 5) * 6 + $sl,
				'hrv' => null, 'steps' => null, 'spo2_avg' => null];
		}
		return $out;
	}

	/** a bump of +8 bpm for seven days ending $at days before yesterday, fading over three days after it */
	private static function bumps(array $at): callable {
		return static function (int $b) use ($at): array {
			foreach ($at as $a) {
				if ($b >= $a && $b < $a + 7) {
					return [8, -60];
				}
				if ($b < $a && $b >= $a - 3) {
					return [$a - $b === 1 ? 5 : 2, 0];
				}
			}
			return [0, 0];
		};
	}

	private static function build(array $rows, int $w = 7, array $workouts = [], array $habits = []): array {
		return Echoes::build($rows, $workouts, $habits, self::TODAY, $w);
	}

	public function testDayNumbersRoundTripAcrossYearEnd(): void {
		$this->assertSame('2027-01-01', Echoes::day(Echoes::num('2026-12-31') + 1));
		$this->assertSame(1, Echoes::num('2028-02-29') - Echoes::num('2028-02-28'));
	}

	public function testEmptyAndSingleDay(): void {
		$this->assertSame('nodata', self::build([])['status']);
		$r = self::build(self::rows(1));
		$this->assertSame('few', $r['status']);
		$this->assertSame(1, $r['have']);
		$this->assertSame([], $r['echoes']);
	}

	public function testTodayIsNotCounted(): void {
		$rows = self::rows(60);
		$rows[] = ['day' => self::TODAY, 'resting_hr' => 120, 'sleep_total' => 100];
		$this->assertSame(Insights::addDays(self::TODAY, -1), self::build($rows)['end']);
	}

	public function testOneMetricIsNotEnough(): void {
		$rows = array_map(static fn (array $r): array => ['sleep_total' => null] + $r, self::rows(120));
		$this->assertSame('few', self::build($rows)['status']);
	}

	public function testShortHistory(): void {
		$r = self::build(self::rows(45));
		$this->assertSame('history', $r['status']);
		$this->assertTrue($r['candidates'] < Echoes::MIN_CANDIDATES);
		$this->assertSame(7 + 10 + 14 + 30, $r['need']);
	}

	public function testFindsThePastBumpsAndWhatFollowed(): void {
		$r = self::build(self::rows(400, self::bumps([0, 90, 200])));
		$this->assertSame('ok', $r['status']);
		$this->assertFalse($r['ordinary']);
		$first = array_slice($r['echoes'], 0, 2);
		$to = array_column($first, 'ago');
		sort($to);
		$this->assertSame([90, 200], $to);
		foreach ($first as $e) {
			$this->assertTrue($e['score'] >= 60 && $e['close']);
			$this->assertSame(17, count($e['days']));
			$this->assertSame(0, $e['days'][6]['rel']);
			$this->assertSame(10, count($e['next']['resting_hr']));
			$this->assertTrue($e['next']['resting_hr'][0] > 3.0, 'still elevated the day after');
			$this->assertContains($e['back']['resting_hr'], [3, 4], 'the fading days still lie above the usual spread');
		}
		$this->assertTrue($r['lead']['delta'] > 6.0);
	}

	public function testEchoesNeverOverlapThePresentOrEachOther(): void {
		$r = self::build(self::rows(400));
		$this->assertTrue($r['ordinary']);
		$this->assertTrue($r['matching'] > 100);
		$this->assertCount(Echoes::MAX_ECHOES, $r['echoes']);
		$ago = array_column($r['echoes'], 'ago');
		foreach ($ago as $i => $a) {
			$this->assertTrue($a >= $r['window'] + $r['horizon'], 'follow-up ends before the current stretch');
			foreach ($ago as $j => $b) {
				$this->assertTrue($i === $j || abs($a - $b) >= 14);
			}
		}
	}

	public function testUnlikeEverythingGivesNoEcho(): void {
		$r = self::build(self::rows(200, static fn (int $b): array => $b < 7 ? [30, -200] : [0, 0]));
		$this->assertSame('noecho', $r['status']);
		$this->assertSame([], $r['echoes']);
		$this->assertTrue($r['closest']['dist'] > Echoes::LIMIT);
		$this->assertTrue($r['candidates'] >= Echoes::MIN_CANDIDATES);
	}

	public function testAFarStrongerStretchIsNotAnEchoOfMildOnes(): void {
		$mild = self::bumps([90, 200]);
		$r = self::build(self::rows(400, static fn (int $b): array => $b < 7 ? [35, -60] : $mild($b)));
		$this->assertSame('noecho', $r['status']);
		$this->assertTrue($r['closest']['dist'] > 5);
	}

	public function testBloodOxygenIsStoredAsAFractionAndShownInPercent(): void {
		$rows = self::rows(120);
		foreach ($rows as $i => $r) {
			$rows[$i]['spo2_avg'] = $i % 2 ? 0.96 : 0.97;
		}
		$r = self::build($rows);
		$this->assertContains('spo2_avg', $r['metrics']);
		$this->assertTrue($r['days'][0]['v']['spo2_avg'] >= 96.0);
	}

	public function testWindowAndGaps(): void {
		$rows = self::rows(300, self::bumps([0, 100]));
		$this->assertSame(3, self::build($rows, 3)['window']);
		$this->assertSame(14, self::build($rows, 14)['window']);
		$this->assertSame(7, self::build($rows, 5)['window']);
		$gappy = array_values(array_filter($rows, static fn (int $k): bool => $k % 6 !== 0, ARRAY_FILTER_USE_KEY));
		$r = self::build($gappy);
		$this->assertContains($r['status'], ['ok', 'noecho']);
		$nulls = 0;
		foreach ($r['echoes'] as $e) {
			$nulls += count(array_filter($e['next']['resting_hr'], static fn ($x): bool => $x === null));
		}
		$this->assertTrue($nulls > 0, 'a missing day stays missing');
	}

	public function testTagsAndWorkoutsOfTheEcho(): void {
		$rows = self::rows(400, self::bumps([0, 90]));
		$at = static fn (int $b): string => Insights::addDays(self::TODAY, -1 - $b);
		$r = self::build($rows, 7, [['day' => $at(92)], ['day' => $at(85)]], [$at(91) => ['alcohol', 'none'], $at(88) => ['illness']]);
		$e = array_values(array_filter($r['echoes'], static fn (array $x): bool => $x['ago'] === 90))[0];
		$this->assertSame(['alcohol' => 1], $e['tags']);
		$this->assertSame(['illness' => 1], $e['tagsNext']);
		$this->assertSame(1, $e['workouts']);
		$this->assertSame(1, $e['workoutsNext']);
	}

	public function testBackAfterNeedsTwoDaysInRange(): void {
		$this->assertSame(4, Echoes::backAfter([5.0, 0.0, 4.0, 1.0, 1.0], 1.0));
		$this->assertSame(2, Echoes::backAfter([5.0, 0.0, 1.0], 1.0));
		$this->assertNull(Echoes::backAfter([0.0, null, 0.0], 1.0));
		$this->assertNull(Echoes::backAfter([], 1.0));
	}

	public function testScore(): void {
		$this->assertSame(100, Echoes::score(0.0));
		$this->assertSame(50, Echoes::score(1.0));
	}
}
