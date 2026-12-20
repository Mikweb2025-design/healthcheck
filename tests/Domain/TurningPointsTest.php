<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Tests\Domain;

use OCA\HealthCheck\Domain\Insights;
use OCA\HealthCheck\Domain\TurningPoints;
use OCA\HealthCheck\Tests\TestCase;

/** Turning points from synthetic days (2026-12-17 is a Thursday). */
class TurningPointsTest extends TestCase {
	private const TODAY = '2026-12-17';
	private const MONDAY = '2026-12-14'; // Monday of the current week

	/** deterministic ripple, no randomness */
	private static function wave(int $i): float {
		return sin($i * 1.7) * 0.6 + cos($i * 0.9) * 0.4;
	}

	/**
	 * Full synthetic days: for every week (0 = oldest) a level per metric. Weeks are Monday–Sunday; days after TODAY are left out.
	 *
	 * @param array<string, list<float>> $levels metric => level per week
	 * @return list<array> rows for TurningPoints::build()
	 */
	private static function series(int $weeks, array $levels, float $amp = 1.0, array $skip = []): array {
		$start = Insights::addDays(self::MONDAY, -7 * ($weeks - 1));
		$rows = [];
		for ($w = 0; $w < $weeks; $w++) {
			for ($d = 0; $d < 7; $d++) {
				$day = Insights::addDays($start, $w * 7 + $d);
				if ($day > self::TODAY) {
					continue;
				}
				$row = ['day' => $day];
				$i = $w * 7 + $d;
				foreach ($levels as $metric => $lv) {
					if (isset($skip[$metric]) && in_array($w, $skip[$metric], true)) {
						continue;
					}
					$row[$metric] = round($lv[$w] + self::wave($i) * $amp, 2);
				}
				$rows[] = $row;
			}
		}
		return $rows;
	}

	private static function levels(float $before, float $after, int $turn, int $weeks): array {
		$out = [];
		for ($w = 0; $w < $weeks; $w++) {
			$out[] = $w < $turn ? $before : $after;
		}
		return $out;
	}

	private static function metric(array $r, string $key): array {
		foreach ($r['metrics'] as $m) {
			if ($m['key'] === $key) {
				return $m;
			}
		}
		$this->fail('metric ' . $key . ' missing');
	}

	private static function planWeek(string $day): bool {
		return (new \DateTimeImmutable($day . ' 12:00:00 UTC'))->format('N') === '1';
	}

	public function testEmptyShortAndShape(): void {
		$r = TurningPoints::build([], self::TODAY);
		$this->assertFalse($r['hasData']);
		$this->assertFalse($r['ready']);
		$this->assertSame(0, $r['count']);
		$this->assertNull($r['biggest']);
		$this->assertSame(TurningPoints::METRICS, $r['missing']);
		$this->assertCount(6, $r['metrics']);
		$this->assertSame('nodata', self::metric($r, 'resting_hr')['status']);
		$this->assertNull(self::metric($r, 'resting_hr')['from']);

		// 14 weeks (98 days): enough for medians, not enough for two 8-week windows
		$short = TurningPoints::build(self::series(14, ['resting_hr' => self::levels(55, 63, 7, 14)]), self::TODAY);
		$this->assertTrue($short['hasData']);
		$this->assertFalse($short['ready']);
		$m = self::metric($short, 'resting_hr');
		$this->assertSame('insufficient', $m['status']);
		$this->assertSame([], $m['changes']);
		$this->assertCount(1, $m['segments']);
		$this->assertCount(14, $m['series']);
		$this->assertFalse(array_key_exists('days', $m), 'raw day list is not sent');
		$this->assertSame(95, $short['daysWithData'], '13 full weeks plus Monday to Thursday of the last week');
		$this->assertContains('hrv', $short['missing']);
	}

	public function testSustainedShiftUpAndDown(): void {
		$weeks = 30;
		$rows = self::series($weeks, [
			'resting_hr' => self::levels(54, 63, 12, $weeks), // +9 bpm
			'hrv' => self::levels(62, 49, 18, $weeks),        // -13 ms
		]);
		$r = TurningPoints::build($rows, self::TODAY);
		$this->assertTrue($r['hasData']);
		$this->assertTrue($r['ready']);
		$this->assertSame(2, $r['count']);

		$hr = self::metric($r, 'resting_hr');
		$this->assertSame('turns', $hr['status']);
		$this->assertCount(1, $hr['changes']);
		$c = $hr['changes'][0];
		$this->assertSame('up', $c['dir']);
		$this->assertTrue(self::planWeek($c['day']), 'change sits on a Monday: ' . $c['day']);
		$this->assertSame(Insights::addDays(self::MONDAY, -7 * ($weeks - 1 - 12)), $c['day']);
		$this->assertTrue($c['before'] >= 53 && $c['before'] <= 56, 'before ' . $c['before']);
		$this->assertTrue($c['after'] >= 62 && $c['after'] <= 64, 'after ' . $c['after']);
		$this->assertSame((int)$c['after'] - (int)$c['before'], $c['delta']);
		$this->assertSame('high', $c['confidence']);
		$this->assertTrue($c['z'] > 4.0, 'z ' . $c['z']);
		$this->assertCount(2, $hr['segments']);
		$this->assertSame(Insights::addDays(self::MONDAY, -7 * ($weeks - 1 - 12)), $hr['segments'][1]['from'], 'segment starts on the Monday of week 12');
		$this->assertCount($weeks, $hr['series']);

		$hv = self::metric($r, 'hrv');
		$this->assertSame('turns', $hv['status']);
		$this->assertCount(1, $hv['changes']);
		$this->assertSame('down', $hv['changes'][0]['dir']);
		$this->assertTrue($hv['changes'][0]['delta'] < -10);
		$this->assertSame('ms', $hv['unit']);

		// the biggest is the one with the higher score (unit of the metric is carried along)
		$this->assertTrue($r['biggest'] !== null);
		$this->assertContains($r['biggest']['key'], ['resting_hr', 'hrv']);
		$this->assertTrue(array_key_exists('delta', $r['biggest']));
		$this->assertTrue(array_key_exists('unit', $r['biggest']));
	}

	public function testSteadyNoiseGivesNoTurningPoint(): void {
		$weeks = 26;
		$flat = array_fill(0, $weeks, 60.0);
		$rows = self::series($weeks, ['resting_hr' => $flat, 'steps' => array_fill(0, $weeks, 8200.0), 'sleep_total' => array_fill(0, $weeks, 430.0)], 1.0);
		$r = TurningPoints::build($rows, self::TODAY);
		$this->assertTrue($r['hasData']);
		$this->assertTrue($r['ready']);
		$this->assertSame(0, $r['count']);
		$this->assertNull($r['biggest']);
		foreach (['resting_hr', 'steps', 'sleep_total'] as $k) {
			$m = self::metric($r, $k);
			$this->assertSame('steady', $m['status'], $k);
			$this->assertSame([], $m['changes']);
			$this->assertCount(1, $m['segments']);
		}
	}

	public function testWeightUsesRelativeThreshold(): void {
		$weeks = 28;
		// 1.2 kg on 80 kg is 1.5 %: below the 2 % threshold even though sleep with the same numbers would count
		$rows = self::series($weeks, ['weight' => self::levels(80.0, 78.8, 10, $weeks)], 0.1);
		$m = self::metric(TurningPoints::build($rows, self::TODAY), 'weight');
		$this->assertSame('steady', $m['status'], '1.5 % is below 2 %');
		// 2.4 kg on 80 kg is 3 %: a turning point
		$rows = self::series($weeks, ['weight' => self::levels(80.0, 77.6, 10, $weeks)], 0.1);
		$m = self::metric(TurningPoints::build($rows, self::TODAY), 'weight');
		$this->assertSame('turns', $m['status']);
		$this->assertSame('down', $m['changes'][0]['dir']);
		$this->assertSame(1, $m['dec']);
		$this->assertSame(round($m['changes'][0]['after'] - $m['changes'][0]['before'], 1), $m['changes'][0]['delta']);
	}

	public function testSpo2FractionIsShownAsPercent(): void {
		$weeks = 26;
		// the export stores fractions, some imports percent: both mean the same and the answer is always percent
		$rows = self::series($weeks, ['spo2_avg' => self::levels(0.97, 0.945, 11, $weeks)], 0.0005);
		$r = TurningPoints::build($rows, self::TODAY);
		$m = self::metric($r, 'spo2_avg');
		$this->assertSame('%', $m['unit']);
		$this->assertSame('turns', $m['status']);
		$this->assertSame('down', $m['changes'][0]['dir']);
		$this->assertTrue($m['changes'][0]['before'] >= 96.5 && $m['changes'][0]['before'] <= 97.5, 'before in percent: ' . $m['changes'][0]['before']);
		$this->assertTrue($m['changes'][0]['after'] >= 94.0 && $m['changes'][0]['after'] <= 95.0, 'after in percent: ' . $m['changes'][0]['after']);
		$this->assertTrue($m['series'][0]['v'] > 90.0);

		// mixed sources in one file: a percent value > 1.5 must not be multiplied again
		$mixed = $rows;
		foreach ($mixed as &$row) {
			if (isset($row['spo2_avg']) && $row['day'] > Insights::addDays(self::TODAY, -20)) {
				$row['spo2_avg'] = 97.0;
			}
		}
		unset($row);
		$m = self::metric(TurningPoints::build($mixed, self::TODAY), 'spo2_avg');
		$this->assertTrue(max(array_column($m['series'], 'v')) < 99.0, 'no 9700 %');
	}

	public function testProtectionLimitsAndDataHygiene(): void {
		$weeks = 24;
		$rows = self::series($weeks, ['resting_hr' => array_fill(0, $weeks, 56.0)]);
		// nonsense readings and a future day
		$rows[3]['resting_hr'] = 24.0;
		$rows[4]['resting_hr'] = 180.0;
		$rows[] = ['day' => Insights::addDays(self::TODAY, 1), 'resting_hr' => 120.0];
		// duplicate day: the last row wins
		$rows[] = ['day' => $rows[2]['day'], 'resting_hr' => 56.0];
		$r = TurningPoints::build($rows, self::TODAY);
		$m = self::metric($r, 'resting_hr');
		$this->assertSame('steady', $m['status']);
		$this->assertNotContains(24.0, array_column($m['series'], 'v'));
		$this->assertTrue(max(array_column($m['series'], 'v')) < 60.0);
		$this->assertTrue($r['to'] <= self::TODAY);
		$this->assertTrue($r['from'] >= Insights::addDays(self::TODAY, -(TurningPoints::MAX_DAYS - 1)));

		// old data beyond two years is ignored
		$old = self::series($weeks, ['resting_hr' => array_fill(0, $weeks, 56.0)]);
		$old[] = ['day' => Insights::addDays(self::TODAY, -900), 'resting_hr' => 50.0];
		$r = TurningPoints::build($old, self::TODAY);
		$this->assertTrue($r['from'] >= Insights::addDays(self::TODAY, -(TurningPoints::MAX_DAYS - 1)));
		// a metric with only invalid readings counts as missing
		$bad = [['day' => self::TODAY, 'hrv' => 900.0], ['day' => Insights::addDays(self::TODAY, -1), 'hrv' => 0.0]];
		$r = TurningPoints::build($bad, self::TODAY);
		$this->assertContains('hrv', $r['missing']);
		$this->assertSame('nodata', self::metric($r, 'hrv')['status']);
	}

	public function testMinGapAndMaxChanges(): void {
		// four alternating 14-week blocks: candidates every 14 weeks, at most MAX_CHANGES are kept
		$weeks = 70;
		$lv = [];
		for ($w = 0; $w < $weeks; $w++) {
			$lv[] = intdiv($w, 14) % 2 === 0 ? 52.0 : 64.0;
		}
		$rows = self::series($weeks, ['resting_hr' => $lv], 0.8);
		$m = self::metric(TurningPoints::build($rows, self::TODAY), 'resting_hr');
		$this->assertTrue(count($m['changes']) >= 1 && count($m['changes']) <= TurningPoints::MAX_CHANGES, 'count ' . count($m['changes']));
		$this->assertSame('turns', $m['status']);
		// boundaries at least MIN_GAP_WEEKS apart (91 days)
		for ($i = 1; $i < count($m['changes']); $i++) {
			$gap = (int)round((strtotime($m['changes'][$i]['day']) - strtotime($m['changes'][$i - 1]['day'])) / 86400);
			$this->assertTrue($gap >= TurningPoints::MIN_GAP_WEEKS * 7, 'gap ' . $gap);
		}
		// segments follow the changes
		$this->assertCount(count($m['changes']) + 1, $m['segments']);
		foreach ($m['changes'] as $i => $c) {
			$this->assertSame($c['day'], $m['segments'][$i + 1]['from']);
			$this->assertSame($m['segments'][$i]['level'], $c['before']);
			$this->assertSame($m['segments'][$i + 1]['level'], $c['after']);
		}
	}

	public function testMedianAndRankZ(): void {
		$this->assertSame(0.0, TurningPoints::median([]));
		$this->assertSame(5.0, TurningPoints::median([9, 5, 1]));
		$this->assertSame(5.5, TurningPoints::median([9, 5, 6, 1]));
		$this->assertSame(4.0, TurningPoints::median([4, 4, 4, 4]));
		// identical groups: no evidence
		$this->assertSame(0.0, TurningPoints::rankZ([1, 2, 3], [1, 2, 3]));
		$this->assertSame(0.0, TurningPoints::rankZ([], [1, 2]));
		// clearly separated groups: symmetric, large
		$a = [50, 51, 52, 53, 54, 55, 56, 57];
		$b = [60, 61, 62, 63, 64, 65, 66, 67];
		$z = TurningPoints::rankZ($a, $b);
		$this->assertSame($z, TurningPoints::rankZ($b, $a));
		$this->assertTrue($z > 3.0, 'z ' . $z);
		$this->assertTrue($z < 4.5, 'z ' . $z);
		// ties shrink the evidence; overlapping groups are weak
		$tied = TurningPoints::rankZ([1, 1, 1, 2], [1, 1, 2, 2]);
		$this->assertTrue($tied >= 0.0 && $tied < 1.0, 'tied ' . $tied);
	}

	public function testRowsMayArriveInAnyOrderAndTodayDefault(): void {
		$weeks = 26;
		$rows = self::series($weeks, ['sleep_total' => self::levels(420, 480, 13, $weeks)], 0.5);
		shuffle($rows);
		$r = TurningPoints::build($rows, self::TODAY);
		$m = self::metric($r, 'sleep_total');
		$this->assertSame('turns', $m['status']);
		$this->assertSame('up', $m['changes'][0]['dir']);
		$this->assertSame(60, $m['changes'][0]['delta']);
		$this->assertSame(60, $m['changes'][0]['after'] - $m['changes'][0]['before']);
		// series is ascending by Monday
		$days = array_column($m['series'], 'd');
		$sorted = $days;
		sort($sorted);
		$this->assertSame($sorted, $days);
		// a bad "today" falls back to the server date, never fails
		$r = TurningPoints::build([], 'not-a-date');
		$this->assertTrue((bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $r['today']));
	}
}
