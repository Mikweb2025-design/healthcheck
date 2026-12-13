<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Tests\Domain;

use OCA\HealthCheck\Domain\Insights;
use OCA\HealthCheck\Domain\SymptomTriggers;
use OCA\HealthCheck\Tests\TestCase;

class SymptomTriggersTest extends TestCase {
	private const TODAY = '2026-12-13';

	/** days 0..n-1 ending yesterday-ish; sleep: short on every 3rd night; back pain the day of a short night (hit rate param) */
	private function scenario(int $n, callable $short, callable $pain): array {
		$from = Insights::addDays(self::TODAY, -($n - 1));
		$rows = [];
		$entries = [];
		$id = 1;
		for ($i = 0; $i < $n; $i++) {
			$d = Insights::addDays($from, $i);
			$sh = $short($i);
			$rows[] = ['day' => $d, 'sleep_total' => $sh ? 330 : 450, 'resting_hr' => 58, 'steps' => 8000];
			$sev = $pain($i, $sh);
			if ($sev !== null) {
				$entries[] = ['id' => $id++, 'day' => $d, 'region' => 'lower_back', 'kind' => 'ache', 'severity' => $sev, 'note' => null];
			}
		}
		return [$entries, $rows, $from];
	}

	public function testNoEntriesAndFewDaysAreNotReady(): void {
		$r = SymptomTriggers::compute([], [], [], '2026-09-14', self::TODAY);
		$this->assertSame(['ready' => false, 'need' => ['symptom_days' => 8, 'clean_days' => 8], 'have' => ['symptom_days' => 0, 'clean_days' => 0], 'items' => []], $r);
		// 7 symptom days and plenty of clean days: still not ready
		[$e, $rows, $from] = $this->scenario(60, fn ($i) => $i % 3 === 0, fn ($i, $sh) => ($sh && $i < 21) ? 6 : null);
		$r = SymptomTriggers::compute($e, $rows, [], $from, self::TODAY);
		$this->assertFalse($r['ready']);
		$this->assertSame(7, $r['have']['symptom_days']);
		$this->assertSame([], $r['items']);
		// 20 symptom days but too few clean days: the days before the first entry are unknown, not clean
		[$e, $rows, $from] = $this->scenario(60, fn ($i) => $i % 2 === 0, fn ($i, $sh) => $i >= 50 ? 6 : ($i >= 40 ? 6 : null));
		$r = SymptomTriggers::compute($e, $rows, [], $from, self::TODAY);
		$this->assertSame(20, $r['have']['symptom_days']);
		$this->assertSame(0, $r['have']['clean_days']);
		$this->assertFalse($r['ready']);
	}

	public function testFindsTheShortNightPatternWithNumbersOnly(): void {
		[$e, $rows, $from] = $this->scenario(90, fn ($i) => $i % 3 === 0, fn ($i, $sh) => $sh ? ($i % 6 === 0 ? 7 : 5) : ($i % 17 === 1 ? 5 : null));
		$r = SymptomTriggers::compute($e, $rows, [], $from, self::TODAY);
		$this->assertTrue($r['ready']);
		$this->assertTrue($r['have']['symptom_days'] >= 8 && $r['have']['clean_days'] >= 8);
		$this->assertTrue(count($r['items']) >= 1);
		$top = $r['items'][0];
		$this->assertSame(['region', 'factor', 'with', 'without', 'lift'], array_keys($top));
		$this->assertTrue(in_array($top['region'], ['any', 'lower_back'], true), 'the only region logged, so "any" is the same days');
		$this->assertSame('sleep_short', $top['factor']);
		$this->assertSame(30, $top['with']['n']);
		$this->assertSame(1.0, $top['with']['rate']);
		$this->assertSame(['n', 'rate'], array_keys($top['without']));
		$this->assertTrue($top['lift'] >= 1.5);
		$this->assertTrue(abs($top['with']['rate'] / $top['without']['rate'] - $top['lift']) / $top['lift'] < 0.1, 'lift = rate with / rate without (rates are rounded to 2 decimals)');
		// ordered by lift, at most 5, only the known factors, nothing but numbers and keys
		$lifts = array_column($r['items'], 'lift');
		$sorted = $lifts;
		rsort($sorted);
		$this->assertSame($sorted, $lifts);
		$this->assertTrue(count($r['items']) <= 5);
		foreach ($r['items'] as $i) {
			$this->assertContains($i['factor'], SymptomTriggers::FACTORS);
			$this->assertTrue($i['region'] === 'any' || in_array($i['region'], \OCA\HealthCheck\Domain\Symptoms::REGIONS, true));
			$this->assertTrue($i['with']['n'] >= 5 && $i['lift'] >= 1.5);
		}
		$json = (string)json_encode($r);
		foreach (['because', 'cause', 'diagnos', 'should'] as $w) {
			$this->assertStringNotContainsString($w, $json);
		}
	}

	public function testDeterministic(): void {
		[$e, $rows, $from] = $this->scenario(90, fn ($i) => $i % 3 === 0, fn ($i, $sh) => $sh ? 6 : ($i % 13 === 1 ? 4 : null));
		$this->assertSame(SymptomTriggers::compute($e, $rows, [], $from, self::TODAY), SymptomTriggers::compute($e, $rows, [], $from, self::TODAY));
	}

	public function testNoPatternGivesNoItems(): void {
		// complaints on a fixed rhythm that has nothing to do with the nights
		[$e, $rows, $from] = $this->scenario(90, fn ($i) => $i % 3 === 0, fn ($i, $sh) => $i % 4 === 0 ? 6 : null);
		$r = SymptomTriggers::compute($e, $rows, [], $from, self::TODAY);
		$this->assertTrue($r['ready']);
		foreach ($r['items'] as $i) {
			$this->assertTrue($i['factor'] !== 'sleep_short' || $i['lift'] < 1.5 || false, 'unexpected short-sleep trigger');
		}
	}

	public function testGroupsNeedFiveDaysWithTheFactor(): void {
		// only 4 short nights, each followed by pain: not enough days "with"
		[$e, $rows, $from] = $this->scenario(60, fn ($i) => in_array($i, [10, 20, 30, 40], true), fn ($i, $sh) => $sh ? 8 : ($i % 7 === 3 ? 5 : null));
		$r = SymptomTriggers::compute($e, $rows, [], $from, self::TODAY);
		foreach ($r['items'] as $i) {
			$this->assertTrue($i['factor'] !== 'sleep_short');
		}
	}

	public function testMildDaysAreNeitherSymptomNorClean(): void {
		[$e, $rows, $from] = $this->scenario(40, fn ($i) => false, fn ($i, $sh) => $i % 2 === 0 ? 2 : null);
		$r = SymptomTriggers::compute($e, $rows, [], $from, self::TODAY);
		$this->assertSame(0, $r['have']['symptom_days']);
		$this->assertTrue($r['have']['clean_days'] <= 20, 'mild days (severity 1-3) do not count as clean');
	}

	public function testOtherFactorsAndSleepLateOmittedWithoutData(): void {
		// high load the two days before a complaint, resting heart rate high the day before, steps low the day before
		$n = 100;
		$from = Insights::addDays(self::TODAY, -($n - 1));
		$rows = [];
		$workouts = [];
		$entries = [];
		$id = 1;
		for ($i = 0; $i < $n; $i++) {
			$d = Insights::addDays($from, $i);
			$spike = $i % 10 === 2; // spike day: hard training, high resting hr, few steps; the complaint follows next day
			$rows[] = ['day' => $d, 'sleep_total' => 440, 'resting_hr' => $spike ? 72 : 56 + ($i % 3), 'steps' => $spike ? 1500 : 8000 + ($i % 7) * 100];
			if ($spike) {
				$workouts[] = ['day' => $d, 'duration_min' => 90];
			} elseif ($i % 10 === 0) {
				$workouts[] = ['day' => $d, 'duration_min' => 30];
			}
			if ($i % 10 === 3) {
				$entries[] = ['id' => $id++, 'day' => $d, 'region' => 'knee_r', 'kind' => 'pain', 'severity' => 6, 'note' => null];
			}
		}
		$r = SymptomTriggers::compute($entries, $rows, $workouts, $from, self::TODAY, 'Europe/Berlin');
		$this->assertTrue($r['ready']);
		$f = array_unique(array_column($r['items'], 'factor'));
		sort($f);
		$this->assertSame(['load_high', 'rhr_high', 'steps_low'], $f);
		$this->assertTrue(!in_array('sleep_late', $f, true) && !in_array('sleep_short', $f, true), 'no bedtime data and normal sleep: those factors are not reported');
	}

	public function testSleepLateUsesTheOwnBedtimeInTheLocalTimeZone(): void {
		$n = 90;
		$from = Insights::addDays(self::TODAY, -($n - 1));
		$rows = [];
		$entries = [];
		$id = 1;
		for ($i = 0; $i < $n; $i++) {
			$d = Insights::addDays($from, $i);
			$late = $i % 4 === 0;
			// local bedtime 22:30 the evening before, or 01:15 on $d itself (Europe/Berlin, UTC+1 in winter)
			$local = new \DateTimeImmutable($late ? $d . ' 01:15:00' : Insights::addDays($d, -1) . ' 22:30:00', new \DateTimeZone('Europe/Berlin'));
			$rows[] = ['day' => $d, 'sleep_total' => 450, 'sleep_start' => $local->getTimestamp(), 'resting_hr' => 58, 'steps' => 8000];
			if ($late || $i % 9 === 1) {
				$entries[] = ['id' => $id++, 'day' => $d, 'region' => 'head', 'kind' => 'pain', 'severity' => $late ? 6 : 4, 'note' => null];
			}
		}
		$r = SymptomTriggers::compute($entries, $rows, [], $from, self::TODAY, 'Europe/Berlin');
		$this->assertTrue($r['ready']);
		$this->assertSame('sleep_late', $r['items'][0]['factor']);
		$this->assertSame(SymptomTriggers::bedMinutes((new \DateTimeImmutable('2026-12-01 23:30:00', new \DateTimeZone('Europe/Berlin')))->getTimestamp(), 'Europe/Berlin'), 210);
		$this->assertSame(0, SymptomTriggers::bedMinutes((new \DateTimeImmutable('2026-12-01 20:00:00', new \DateTimeZone('UTC')))->getTimestamp(), 'UTC'));
	}

	public function testPercentile(): void {
		$this->assertSame(1.0, SymptomTriggers::percentile([1], 0.25));
		$this->assertSame(2.0, SymptomTriggers::percentile([1, 2, 3, 4, 5], 0.25));
		$this->assertSame(4.0, SymptomTriggers::percentile([5, 4, 3, 2, 1], 0.75));
		$this->assertSame(2.5, SymptomTriggers::percentile([1, 2, 3, 4], 0.5));
	}

	public function testEntriesAfterTheWindowEndAreIgnored(): void {
		[$e, $rows, $from] = $this->scenario(60, fn ($i) => $i % 3 === 0, fn ($i, $sh) => $sh ? 6 : null);
		$future = $e;
		$future[] = ['id' => 999, 'day' => '2027-01-05', 'region' => 'head', 'kind' => 'pain', 'severity' => 9, 'note' => null];
		$this->assertSame(SymptomTriggers::compute($e, $rows, [], $from, self::TODAY), SymptomTriggers::compute($future, $rows, [], $from, self::TODAY));
	}
}
