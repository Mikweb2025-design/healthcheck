<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Tests\Domain;

use OCA\HealthCheck\Domain\HabitLab;
use OCA\HealthCheck\Domain\Insights;
use OCA\HealthCheck\Tests\TestCase;

/** Habit lab on synthetic data: planted effect found, pure noise not, small samples suppressed, deterministic. */
class HabitLabTest extends TestCase {
	private static function noise(): float {
		return (mt_rand() / mt_getrandmax() + mt_rand() / mt_getrandmax() + mt_rand() / mt_getrandmax() - 1.5) * 2;
	}

	/** @return array{0:list<array>,1:list<array>} rows and events; the tag reduces next-day sleep by $effect minutes */
	private static function data(int $seed, int $n = 150, float $effect = 0.0, float $p = 0.3, string $tag = 'alcohol'): array {
		mt_srand($seed);
		$rows = [];
		$events = [];
		$day0 = '2026-03-01';
		$tagged = [];
		for ($i = 0; $i < $n; $i++) {
			$d = Insights::addDays($day0, $i);
			$tagged[$i] = mt_rand() / mt_getrandmax() < $p;
			if ($tagged[$i]) {
				$events[] = ['date' => $d, 'tag' => $tag];
			}
		}
		for ($i = 0; $i < $n; $i++) {
			$d = Insights::addDays($day0, $i);
			$wd = (int)(new \DateTimeImmutable($d))->format('N');
			$prev = $i > 0 && $tagged[$i - 1];
			$rows[] = ['day' => $d, 'sleep_total' => 440 + ($wd >= 6 ? 25 : 0) + ($prev ? $effect : 0) + 25 * self::noise(),
				'hrv' => 50 + 6 * self::noise(), 'resting_hr' => 56 + 2 * self::noise(), 'steps' => 8000 + 2500 * self::noise(),
				'energy' => max(1, min(5, (int)round(3.4 + 0.8 * self::noise())))];
		}
		return [$rows, $events];
	}

	private static function fast(): array {
		return ['tracked' => ['alcohol'], 'bootstrap' => 200];
	}

	public function testPlantedEffectIsFound(): void {
		[$rows, $events] = self::data(11, 150, -45.0);
		$r = HabitLab::compute($rows, $events, self::fast());
		$f = null;
		foreach ($r['findings'] as $x) {
			if ($x['tag'] === 'alcohol' && $x['outcome'] === 'sleep') {
				$f = $x;
			}
		}
		$this->assertTrue($f !== null);
		$this->assertSame('clear', $f['strength']);
		$this->assertSame('worse', $f['direction']);
		$this->assertSame('habit.clear.worse', $f['textKey']);
		$this->assertTrue($f['delta'] < -30 && $f['delta'] > -60, 'delta ' . $f['delta']);
		$this->assertTrue($f['ci'][1] < 0);
		$this->assertTrue($f['q'] < 0.05);
		$this->assertSame($f, $r['findings'][0], 'sorted: strongest first');
		$this->assertTrue($f['nTag'] >= 30 && $f['nOther'] >= 70);
	}

	public function testPlantedEffectOnLowerIsBetterMetric(): void {
		[$rows, $events] = self::data(5, 160, 0.0);
		foreach ($rows as $i => $r) {
			if ($i > 0 && in_array(Insights::addDays($r['day'], -1), array_column($events, 'date'), true)) {
				$rows[$i]['resting_hr'] += 4;
			}
		}
		$res = HabitLab::compute($rows, $events, self::fast() + ['outcomes' => ['rhr', 'hrv']]);
		$this->assertSame('rhr', $res['findings'][0]['outcome']);
		$this->assertSame('worse', $res['findings'][0]['direction']);
		$this->assertTrue($res['findings'][0]['delta'] > 2);
	}

	public function testNoEffectGivesNoClearFinding(): void {
		[$rows, $events] = self::data(3, 150, 0.0);
		$r = HabitLab::compute($rows, $events, self::fast());
		foreach ($r['findings'] as $f) {
			$this->assertTrue($f['strength'] !== 'clear', $f['outcome']);
		}
		$this->assertCount(6, $r['findings']);
	}

	public function testFalsePositiveRateOverManySeeds(): void {
		$withClear = 0;
		$withAny = 0;
		$runs = 40;
		for ($s = 1; $s <= $runs; $s++) {
			[$rows, $events] = self::data(1000 + $s, 120, 0.0);
			$r = HabitLab::compute($rows, $events, ['tracked' => ['alcohol'], 'bootstrap' => 100, 'seed' => $s]);
			foreach ($r['findings'] as $f) {
				if ($f['strength'] === 'clear') {
					$withClear++;
					break;
				}
			}
			foreach ($r['findings'] as $f) {
				if ($f['strength'] !== 'unclear') {
					$withAny++;
					break;
				}
			}
		}
		$this->assertTrue($withClear <= 2, "clear false positives in $runs runs: $withClear");
		$this->assertTrue($withAny <= 6, "clear/likely false positives in $runs runs: $withAny");
	}

	public function testSmallSamplesAreSuppressed(): void {
		[$rows, $events] = self::data(7, 150, -60.0);
		$events = array_slice($events, 0, 5);
		$r = HabitLab::compute($rows, $events, self::fast());
		$this->assertSame([], $r['findings']);
		$this->assertTrue(count($r['suppressed']) === 8);
		$this->assertSame('too_few_days', $r['suppressed'][0]['reason']);
		[$rows, $events] = self::data(7, 14, -60.0, 0.5);
		$this->assertSame([], HabitLab::compute($rows, $events, self::fast())['findings'], 'too few comparison days');
	}

	public function testDeterministic(): void {
		[$rows, $events] = self::data(21, 120, -30.0);
		$a = HabitLab::compute($rows, $events, self::fast());
		$b = HabitLab::compute($rows, $events, self::fast());
		$this->assertSame(json_encode($a), json_encode($b));
		$c = HabitLab::compute($rows, $events, self::fast() + ['seed' => 99]);
		$this->assertSame($a['findings'][0]['tag'], $c['findings'][0]['tag']);
		$this->assertTrue($a['meta']['permutations'] >= 2000);
	}

	public function testUntrackedTagNeedsKnownComparisonDays(): void {
		[$rows, $events] = self::data(9, 150, -45.0);
		// untracked, only positive logs and nothing else logged: no comparison days are known
		$r = HabitLab::compute($rows, $events, ['bootstrap' => 100]);
		$this->assertSame([], $r['findings']);
		// explicit "no" on the other days makes them known
		$have = array_flip(array_column($events, 'date'));
		foreach ($rows as $row) {
			if (!isset($have[$row['day']])) {
				$events[] = ['date' => $row['day'], 'tag' => 'alcohol', 'value' => 0];
			}
		}
		$r = HabitLab::compute($rows, $events, ['bootstrap' => 100, 'outcomes' => ['sleep']]);
		$this->assertSame('clear', $r['findings'][0]['strength']);
	}

	public function testIllnessAndTravelExclusion(): void {
		[$rows, $events] = self::data(13, 150, 0.0, 0.3);
		// make the illness days after tag days look terrible; excluding them must remove the false "effect"
		$ill = [];
		foreach ($events as $i => $e) {
			if ($i % 2 === 0) {
				$ill[] = Insights::addDays($e['date'], 1);
			}
		}
		foreach ($rows as $i => $r) {
			if (in_array($r['day'], $ill, true)) {
				$rows[$i]['sleep_total'] -= 120;
			}
		}
		$base = self::fast() + ['outcomes' => ['sleep']];
		$with = HabitLab::compute($rows, $events, $base + ['excludeIllness' => false]);
		$without = HabitLab::compute($rows, $events, $base + ['illnessDays' => $ill]);
		$this->assertTrue($with['findings'][0]['strength'] !== 'unclear');
		$this->assertTrue($without['findings'][0]['nTag'] < $with['findings'][0]['nTag']);
		$this->assertTrue(abs($without['findings'][0]['delta']) < abs($with['findings'][0]['delta']));
		$trav = HabitLab::compute($rows, $events, $base + ['travelDays' => [$events[0]['date']]]);
		$this->assertSame($with['findings'][0]['nTag'] - 1, HabitLab::compute($rows, $events, $base + ['travelDays' => [$events[0]['date']], 'excludeIllness' => false])['findings'][0]['nTag'] + 0, 'tag day of travel dropped');
		$this->assertTrue($trav['findings'] !== []);
	}

	public function testMissingOutcomeDaysAreSkipped(): void {
		[$rows, $events] = self::data(4, 150, -45.0);
		foreach ($rows as $i => $r) {
			if ($i % 3 === 0) {
				unset($rows[$i]['sleep_total']);
			}
		}
		$r = HabitLab::compute(array_values($rows), $events, self::fast() + ['outcomes' => ['sleep']]);
		$this->assertSame(1, count($r['findings']));
		$this->assertTrue($r['findings'][0]['nTag'] < count($events));
	}

	public function testEffectSizeHelpers(): void {
		$this->assertSame(1.0, HabitLab::cliff([5, 6, 7], [1, 2, 3]));
		$this->assertSame(0.0, HabitLab::cliff([1, 2], [1, 2]));
		$this->assertEquals([1.5, 1.5, 3.0], HabitLab::ranks([1, 1, 2]));
		$g = HabitLab::hedges([5, 6, 7, 8], [1, 2, 3, 4]);
		$this->assertTrue($g !== null && $g > 2.5 && $g < 3.2);
		$this->assertNull(HabitLab::hedges([1, 1], [1, 1]));
	}
}
