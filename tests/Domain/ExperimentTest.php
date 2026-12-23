<?php

declare(strict_types=1);

namespace OCA\HealthCheck\Tests\Domain;

use OCA\HealthCheck\Domain\Experiment;
use OCA\HealthCheck\Domain\Insights;
use OCA\HealthCheck\Tests\TestCase;

class ExperimentTest extends TestCase {
	private function plan(string $outcome = 'sleep_total', int $days = 14, string $start = '2026-03-23', array $off = []): array {
		return ['lever' => 'alcohol', 'label' => '', 'outcome' => $outcome, 'days' => $days, 'start' => $start,
			'bits' => substr('10110010101100', 0, intdiv($days, 2)), 'off' => $off];
	}

	/** rows where every A day gains $effect on the night after it */
	private function rows(array $plan, float $effect, float $noise = 0.0): array {
		$out = [];
		for ($i = 0; $i <= $plan['days']; $i++) {
			$prev = $i > 0 ? Experiment::side($plan['bits'], $i - 1) : 'B';
			$out[] = ['day' => Insights::addDays($plan['start'], $i), 'sleep_total' => 400 + ($prev === 'A' ? $effect : 0) + $noise * (($i * 7) % 5 - 2), 'steps' => 5000, 'resting_hr' => null];
		}
		return $out;
	}

	public function testPlanIsChecked(): void {
		$this->assertSame(['lever' => 'walk', 'label' => '', 'outcome' => 'hrv', 'days' => 14], Experiment::sanitize('walk', 'ignored', 'hrv', '14'));
		$this->assertNull(Experiment::sanitize('walk', '', 'hrv', 15));
		$this->assertNull(Experiment::sanitize('pills', '', 'hrv', 14));
		$this->assertNull(Experiment::sanitize('walk', '', 'weight', 14));
		$this->assertNull(Experiment::sanitize('custom', "  \n ", 'hrv', 14));
		$this->assertNull(Experiment::sanitize(['x'], '', 'hrv', 14));
		$this->assertSame('cold shower', Experiment::sanitize('custom', " cold\x00\n shower ", 'hrv', 28)['label']);
		$this->assertSame(60, mb_strlen(Experiment::sanitize('custom', str_repeat('ä', 100), 'hrv', 28)['label']));
		$this->assertNull(Experiment::stored(['lever' => 'walk', 'outcome' => 'hrv', 'days' => 14, 'start' => '2026-01-01', 'bits' => '101']));
		$this->assertNull(Experiment::stored(null));
	}

	public function testEveryPairHasBothSides(): void {
		$i = 0;
		$bits = Experiment::draw(14, function () use (&$i) { return $i++ % 3 === 0 ? 1 : 0; });
		$this->assertSame('1001001', $bits);
		for ($d = 0; $d < 14; $d += 2) {
			$pair = [Experiment::side($bits, $d), Experiment::side($bits, $d + 1)];
			sort($pair);
			$this->assertSame(['A', 'B'], $pair);
		}
	}

	public function testExactRandomisation(): void {
		$r = Experiment::test([1.0, 2.0, 3.0, 4.0, 5.0, 6.0]);
		$this->assertSame(64, $r['ways']);
		$this->assertSame(2, $r['extreme']); // all plus or all minus
		$this->assertSame(0.0313, $r['p']);
		$this->assertSame('clear', $r['verdict']);
		$this->assertSame(64, array_sum($r['hist']));
		$this->assertSame(2, array_sum($r['far']));
		$this->assertSame(3.5, $r['effect']);
		$zero = Experiment::test(array_fill(0, 7, 0.0)); // all ties: every coin fall is as extreme
		$this->assertSame(1.0, $zero['p']);
		$this->assertSame('open', $zero['verdict']);
		$this->assertSame('short', Experiment::test([1.0, 1.0, 1.0, 1.0, 1.0])['verdict']);
		$this->assertSame('short', Experiment::test([])['verdict']);
		$this->assertSame(16384, Experiment::test(array_map('floatval', range(1, 14)))['ways']);
		$this->assertSame('hint', Experiment::test([1, 1, 1, 1, 1, 1, -1, 1, -1, 2])['verdict']);
	}

	public function testEvaluationFindsTheNightAfterTheDay(): void {
		$plan = $this->plan();
		$r = Experiment::evaluate($plan, $this->rows($plan, 30.0), '2026-04-10');
		$this->assertSame(7, $r['k']);
		$this->assertSame(30.0, $r['effect']);
		$this->assertSame(430.0, $r['a']);
		$this->assertSame(400.0, $r['b']);
		$this->assertSame(0.0156, $r['p']);
		$this->assertNull($r['followed']);
		$this->assertSame(['steps'], array_column($r['others'], 'outcome'));
	}

	public function testNothingIsShownWhileRunning(): void {
		$plan = $this->plan();
		$rows = $this->rows($plan, 30.0);
		$p = Experiment::progress($plan, $rows, '2026-03-26');
		$this->assertSame('running', $p['phase']);
		$this->assertSame(4, $p['dayNo']);
		$this->assertFalse($p['canOpen']);
		$this->assertCount(4, array_filter($p['envelopes'], fn ($e) => $e['side'] !== null));
		$this->assertFalse(str_contains(json_encode($p), 'bits'));
		$this->assertFalse(str_contains(json_encode($p), '430'));
		$this->assertSame('waiting', Experiment::progress($plan, [], '2026-03-22')['phase']);
		// summer time starts on 2026-03-29 in Europe: days stay calendar days
		$this->assertSame('2026-04-05', $p['end']);
		$this->assertSame('2026-04-07', $p['unseals']);
		$this->assertSame('sealing', Experiment::progress($plan, $rows, '2026-04-06')['phase']);
		$this->assertTrue(Experiment::progress($plan, $rows, '2026-04-07')['canOpen']);
		$this->assertSame('2026-03-23', Experiment::progress($plan, $rows, '2026-04-07')['start']);
	}

	public function testMissingValuesDropThePairAndAllowOpeningLate(): void {
		$plan = $this->plan('resting_hr', 14, '2026-12-25');
		$this->assertSame('2027-01-07', Experiment::lastDay($plan));
		$rows = $this->rows($plan, 30.0); // no resting heart rate at all
		$this->assertFalse(Experiment::progress($plan, $rows, '2027-01-10')['canOpen']);
		$this->assertTrue(Experiment::progress($plan, $rows, '2027-02-01')['canOpen']);
		$r = Experiment::evaluate($plan, $rows, '2027-02-01');
		$this->assertSame('short', $r['verdict']);
		$this->assertSame(0, $r['k']);
		$this->assertNull($r['a']);
	}

	public function testDaysNotFollowedAreReportedSeparately(): void {
		$plan = $this->plan('sleep_total', 14, '2026-03-23', ['2026-03-23']);
		$r = Experiment::evaluate($plan, $this->rows($plan, 30.0), '2026-04-10');
		$this->assertSame(7, $r['k']);
		$this->assertSame(6, $r['followed']['k']);
		$this->assertSame(1, $r['offDays']);
	}

	public function testStepsCountTheDayItself(): void {
		$plan = $this->plan('steps');
		$rows = [];
		for ($i = 0; $i < 14; $i++) {
			$rows[] = ['day' => Insights::addDays($plan['start'], $i), 'steps' => Experiment::side($plan['bits'], $i) === 'A' ? 9000 : 6000];
		}
		$this->assertSame(3000.0, Experiment::evaluate($plan, $rows, '2026-04-06')['effect']);
		$this->assertSame(6, Experiment::evaluate($plan, $rows, '2026-04-05')['k'], 'today is still running');
	}

	public function testDetectableNeedsHistory(): void {
		$this->assertSame([14 => null, 20 => null, 28 => null], Experiment::detectable([], 'hrv', '2026-12-23'));
		$rows = [];
		for ($i = 1; $i <= 60; $i++) {
			$rows[] = ['day' => Insights::addDays('2026-12-23', -$i), 'hrv' => $i % 2 ? 50 : 56];
		}
		$d = Experiment::detectable($rows, 'hrv', '2026-12-23');
		$this->assertTrue($d[14] > $d[20] && $d[20] > $d[28]);
		$this->assertSame(7.6, $d[14]);
	}
}
