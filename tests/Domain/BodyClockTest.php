<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Tests\Domain;

use OCA\HealthCheck\Domain\BodyClock;
use OCA\HealthCheck\Domain\Insights;
use OCA\HealthCheck\Tests\TestCase;

/** Body clock: circular statistics, main sleep block, windows, shift, travel-like runs, clock changes, hours of activity. */
class BodyClockTest extends TestCase {
	private const TZ = 'Europe/Berlin';

	/** a night that ends on wake-up day $day; $bed / $wake in minutes of the day, bed after noon = evening before */
	private static function night(string $day, int $bed, int $wake, string $tz = self::TZ, bool $seg = true): array {
		$z = new \DateTimeZone($tz);
		$at = fn (string $d, int $m) => (new \DateTimeImmutable(sprintf('%s %02d:%02d:00', $d, intdiv($m, 60), $m % 60), $z))->getTimestamp();
		$s = $at($bed >= 720 ? Insights::addDays($day, -1) : $day, $bed);
		$e = $at($day, $wake);
		$len = intdiv($e - $s, 60);
		return ['day' => $day, 'sleep_start' => $s, 'sleep_end' => $e, 'sleep_total' => $len, 'sleep_seg' => $seg ? json_encode(['t0' => $s, 'seg' => [[0, $len, 'c']]]) : null];
	}

	/** @param callable(int,string,bool):array{0:int,1:int} $f days before $to, day, free => bed, wake */
	private static function rows(string $to, int $n, callable $f, string $tz = self::TZ): array {
		$out = [];
		for ($i = $n - 1; $i >= 0; $i--) {
			$d = Insights::addDays($to, -$i);
			[$b, $w] = $f($i, $d, (int)(new \DateTimeImmutable($d))->format('N') >= 6);
			$out[] = self::night($d, $b, $w, $tz);
		}
		return $out;
	}

	private static function build(array $rows, string $today, array $workouts = [], array $steps = [], string $tz = self::TZ): array {
		return BodyClock::build($rows, $workouts, $steps, $today, $tz);
	}

	private static function last(array $o): array {
		return $o['frames'][count($o['frames']) - 1];
	}

	public function testCircularStatisticsAcrossMidnight(): void {
		[$m, $r] = BodyClock::circMean([1430, 10]);
		$this->assertSame(0, (int)round($m) % 1440);
		$this->assertTrue($r > 0.99);
		$this->assertSame(20.0, BodyClock::diff(1430, 10));
		$this->assertSame(-20.0, BodyClock::diff(10, 1430));
		$this->assertSame(-720.0, BodyClock::diff(0, 720)); // opposite: one fixed side
		$this->assertNull(BodyClock::circMean([]));
		$this->assertSame(0.0, BodyClock::circSd(1.0));
		$this->assertSame(5.0, BodyClock::circMedian([1430, 5, 20]));
		$this->assertTrue(BodyClock::circMean([0, 720])[1] < 0.001);
	}

	public function testEmptyAndSingleNight(): void {
		$o = self::build([], '2026-12-17');
		$this->assertSame('empty', $o['status']);
		$this->assertSame([], $o['frames']);
		$this->assertSame('none', $o['activity']['kind']);
		$o = self::build([self::night('2026-12-17', 1410, 420)], '2026-12-17');
		$this->assertSame('few', $o['status']);
		$this->assertSame(['key' => 'few', 'n' => 1], $o['finding']);
		$this->assertCount(1, $o['nights']);
		$this->assertSame('empty', self::build([self::night('2026-12-17', 730, 700)], '2026-12-17')['status']); // almost 24 h: a recording error
		$this->assertCount(1, $o['frames']);
		$this->assertNull(self::last($o)['mid']);
		$this->assertSame(1410, $o['nights'][0]['s']);
		$this->assertSame(420, $o['nights'][0]['e']);
		$this->assertSame(195, $o['nights'][0]['m']);
	}

	public function testMinimumNightsBoundary(): void {
		$f = fn () => [1410, 420];
		$this->assertSame('few', self::build(self::rows('2026-12-17', 13, $f), '2026-12-17')['status']);
		$o = self::build(self::rows('2026-12-17', 14, $f), '2026-12-17');
		$this->assertSame('ok', $o['status']);
		$this->assertSame('alone', $o['finding']['key']);
		$this->assertNull($o['shift']);
		$this->assertSame(195, self::last($o)['mid']);
	}

	public function testFutureNightsAndBrokenRowsAreIgnored(): void {
		$rows = [self::night('2026-12-18', 1410, 420), ['day' => '2026-12-10', 'sleep_total' => 400, 'sleep_start' => null, 'sleep_end' => null],
			['day' => '2026-12-11', 'sleep_total' => 400, 'sleep_start' => 200, 'sleep_end' => 100], ['day' => '2026-12-12', 'sleep_total' => 100, 'sleep_start' => 100, 'sleep_end' => 6100]];
		$this->assertSame('empty', self::build($rows, '2026-12-17')['status']);
	}

	public function testSocialJetlag(): void {
		$o = self::build(self::rows('2026-12-20', 28, fn ($i, $d, $free) => $free ? [60, 540] : [1380, 420]), '2026-12-20');
		$w = self::last($o);
		$this->assertSame(['n' => 20, 'mid' => 180], $w['work']);
		$this->assertSame(['n' => 8, 'mid' => 300], $w['free']);
		$this->assertSame(120, $w['jetlag']);
		$this->assertSame(['key' => 'jetlag', 'min' => 120], $o['finding']);
		// middle of sleep on both sides of midnight
		$o = self::build(self::rows('2026-12-20', 28, fn ($i, $d, $free) => $free ? [1260, 200] : [1200, 180]), '2026-12-20');
		$this->assertSame(1410, self::last($o)['work']['mid']);
		$this->assertSame(10, self::last($o)['free']['mid']);
		$this->assertSame(40, self::last($o)['jetlag']);
		// earlier on free days
		$o = self::build(self::rows('2026-12-20', 28, fn ($i, $d, $free) => $free ? [1320, 360] : [1410, 450]), '2026-12-20');
		$this->assertSame(-90, self::last($o)['jetlag']);
		$this->assertSame('jetlag_rev', $o['finding']['key']);
	}

	public function testJetlagNeedsBothKindsOfDays(): void {
		$rows = array_values(array_filter(self::rows('2026-12-20', 28, fn () => [1410, 420]), fn ($r) => (int)(new \DateTimeImmutable($r['day']))->format('N') < 6));
		$o = self::build($rows, '2026-12-20');
		$this->assertSame('ok', $o['status']);
		$this->assertNull(self::last($o)['jetlag']);
		$this->assertSame(0, self::last($o)['free']['n']);
	}

	public function testShiftAgainstTheFourWeeksBefore(): void {
		$rows = self::rows('2026-12-17', 56, fn ($i) => $i < 28 ? [1430 + ($i % 3) * 3, 450] : [1380 + ($i % 3) * 3, 400]);
		$o = self::build($rows, '2026-12-17');
		$this->assertSame('later', $o['finding']['key']);
		$this->assertTrue(abs($o['finding']['min'] - 50) <= 1);
		$this->assertTrue($o['shift']['clear']);
		$o = self::build(self::rows('2026-12-17', 56, fn ($i) => $i < 28 ? [1380, 400] : [5, 450]), '2026-12-17');
		$this->assertSame('earlier', $o['finding']['key']);
		$o = self::build(self::rows('2026-12-17', 56, fn () => [1380, 400], 'UTC'), '2026-12-17', [], [], 'UTC');
		$this->assertSame('steady', $o['finding']['key']);
		$this->assertSame(0, $o['shift']['min']);
	}

	public function testNoisyDifferenceIsNoShift(): void {
		$a = ['mid' => 180, 'sd' => 100, 'used' => 14];
		$this->assertFalse(BodyClock::shift($a, ['mid' => 215] + $a)['clear']);
		$b = ['mid' => 180, 'sd' => 20, 'used' => 28];
		$this->assertTrue(BodyClock::shift($b, ['mid' => 215] + $b)['clear']);
		$this->assertFalse(BodyClock::shift($b, ['mid' => 199] + $b)['clear']);
	}

	public function testRegularityChange(): void {
		$o = self::build(self::rows('2026-12-17', 56, fn ($i) => $i < 28 ? [1410 + ($i % 2 ? 5 : -5), 420 + ($i % 2 ? 5 : -5)] : [1350 + ($i % 2) * 85, 370 + ($i % 2) * 85]), '2026-12-17');
		$this->assertSame('steadier', $o['finding']['key']);
		$this->assertTrue($o['finding']['before'] > $o['finding']['sd'] + 15);
	}

	public function testScatteredNightsGetNoAverage(): void {
		$o = self::build(self::rows('2026-12-17', 28, fn ($i) => [[1380, 420], [480, 900], [60, 540], [700, 1120]][$i % 4]), '2026-12-17');
		$this->assertSame('scattered', $o['status']);
		$this->assertNull(self::last($o)['mid']);
		$this->assertSame('scattered', $o['finding']['key']);
	}

	public function testTripIsSetAsideAndNamed(): void {
		// six nights six hours later in the account's zone, like a week in New York
		$o = self::build(self::rows('2026-12-17', 28, fn ($i) => $i >= 5 && $i <= 10 ? [330, 780] : [1410, 420]), '2026-12-17');
		$this->assertCount(1, $o['runs']);
		$this->assertSame(['from' => '2026-12-07', 'to' => '2026-12-12', 'n' => 6, 'off' => 360, 'setAside' => true], $o['runs'][0]);
		$this->assertSame(195, self::last($o)['mid']);
		$this->assertSame(22, self::last($o)['used']);
		$this->assertCount(6, self::last($o)['aside']);
		// two late nights are ordinary life
		$o = self::build(self::rows('2026-12-17', 28, fn ($i) => $i < 2 ? [330, 780] : [1410, 420]), '2026-12-17');
		$this->assertSame([], $o['runs']);
		$this->assertSame(28, self::last($o)['used']);
	}

	public function testLongRunIsNamedButKept(): void {
		$o = self::build(self::rows('2026-12-17', 28, fn ($i) => $i < 12 ? [330, 780] : [1410, 420]), '2026-12-17');
		$this->assertFalse($o['runs'][0]['setAside']);
		$this->assertSame(28, self::last($o)['used']);
	}

	public function testClockChangeKeepsWallClockTimes(): void {
		// Berlin goes back to winter time on 2026-10-25
		$o = self::build(self::rows('2026-11-05', 28, fn () => [1410, 420]), '2026-11-05');
		$this->assertSame([['d' => '2026-10-25', 'min' => -60]], $o['dst']);
		$this->assertSame(1410, self::last($o)['start']);
		$this->assertSame(420, self::last($o)['end']);
		$byDay = array_column($o['nights'], null, 'd');
		$this->assertSame(510, $byDay['2026-10-25']['len']); // the long night really lasted an hour more
		$this->assertSame(1410, $byDay['2026-10-24']['s']);
		$this->assertSame([], self::build(self::rows('2026-12-17', 28, fn () => [1410, 420], 'UTC'), '2026-12-17', [], [], 'UTC')['dst']);
	}

	public function testYearEndAndUnknownZone(): void {
		$o = self::build(self::rows('2027-01-10', 28, fn () => [1410, 420], 'UTC'), '2027-01-10', [], [], 'Mars/Olympus');
		$this->assertSame('UTC', $o['tz']);
		$this->assertSame('ok', $o['status']);
		$this->assertSame('2026-12-14', self::last($o)['from']);
	}

	public function testMainBlockIgnoresNap(): void {
		$z = new \DateTimeZone(self::TZ);
		$s = (new \DateTimeImmutable('2026-12-16 23:30', $z))->getTimestamp();
		// night 23:30-07:00 with a short awake gap, nap 14:00-15:30 stored on the same day
		$r = ['day' => '2026-12-17', 'sleep_start' => $s, 'sleep_end' => $s + 960 * 60, 'sleep_total' => 530,
			'sleep_seg' => json_encode(['t0' => $s, 'seg' => [[0, 200, 'c'], [200, 10, 'a'], [210, 240, 'd'], [870, 90, 's']]])];
		$n = BodyClock::nights([$r], $z);
		$this->assertSame(420, $n[0]['e']);
		$this->assertSame(450, $n[0]['len']);
		// without segments such a window is ambiguous and left out, a plain one is used
		$this->assertSame([], BodyClock::nights([['sleep_seg' => null] + $r], $z));
		$this->assertCount(1, BodyClock::nights([self::night('2026-12-17', 1410, 420, self::TZ, false)], $z));
		// broken segments fall back to the window
		$this->assertSame([], BodyClock::nights([['sleep_seg' => '{oops'] + $r], $z));
		// several fragments, none of them a night
		$this->assertNull(BodyClock::mainBlock(['sleep_seg' => json_encode(['t0' => $s, 'seg' => [[0, 120, 's'], [400, 120, 's']]])] + $r));
	}

	public function testFramesRunWeeklyOldestFirst(): void {
		$o = self::build(self::rows('2026-12-17', 380, fn () => [1410, 420]), '2026-12-17');
		$this->assertCount(BodyClock::FRAMES, $o['frames']);
		$this->assertSame('2026-12-17', self::last($o)['to']);
		$this->assertSame('2026-12-10', $o['frames'][BodyClock::FRAMES - 2]['to']);
		$this->assertCount(28 + 7 * (BodyClock::FRAMES - 1), $o['nights']);
	}

	public function testHourlySteps(): void {
		$z = new \DateTimeZone(self::TZ);
		$steps = [];
		for ($i = 0; $i < 10; $i++) {
			$t = (new \DateTimeImmutable(Insights::addDays('2026-12-17', -$i) . ' 17:00', $z))->getTimestamp();
			$steps[] = [$t, $t + 3600, 3000.0, 'Watch'];
			$steps[] = [$t, $t + 3600, 2800.0, 'Phone']; // same hour, second device: not added
			$steps[] = [$t + 1800 + 3600, $t + 2 * 3600 + 1800, 1000.0, 'Watch']; // 18:30-19:30: half and half
			$steps[] = [$t - 17 * 3600, $t + 6 * 3600, 9000.0, 'Totals']; // daily total: says nothing about the hour
			$steps[] = [$t - 9 * 3600, $t - 9 * 3600, 100.0, 'Watch']; // a moment
		}
		$a = BodyClock::activity($steps, [], '2026-12-17', $z);
		$this->assertSame('steps', $a['kind']);
		$this->assertSame(10, $a['days']);
		$this->assertSame(3000, $a['hours'][17]);
		$this->assertSame(500, $a['hours'][18]);
		$this->assertSame(500, $a['hours'][19]);
		$this->assertSame(100, $a['hours'][8]);
		$this->assertSame([17 * 60, 20 * 60], [$a['peakFrom'], $a['peakTo']]);
		$this->assertSame('none', BodyClock::activity(array_slice($steps, 0, 5 * 6), [], '2026-12-17', $z)['kind']);
	}

	public function testWorkoutsWhenThereAreNoHourlySteps(): void {
		$z = new \DateTimeZone(self::TZ);
		$w = [];
		for ($i = 0; $i < 5; $i++) {
			$t = (new \DateTimeImmutable(Insights::addDays('2026-12-17', -7 * $i) . ' 23:30', $z))->getTimestamp();
			$w[] = ['start_ts' => $t, 'end_ts' => $t + 3600];
		}
		$a = BodyClock::activity([], $w, '2026-12-17', $z);
		$this->assertSame('workouts', $a['kind']);
		$this->assertSame(5, $a['hours'][23]);
		$this->assertSame(5, $a['hours'][0]);
		$this->assertSame(0, $a['hours'][1]);
		$this->assertSame('none', BodyClock::activity([], array_slice($w, 1), '2026-12-17', $z)['kind']);
	}
}
