<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Tests\Domain;

use OCA\HealthCheck\Domain\AiTasks;
use OCA\HealthCheck\Domain\Correlations;
use OCA\HealthCheck\Domain\Insights;
use OCA\HealthCheck\Domain\Weight;
use OCA\HealthCheck\Tests\TestCase;

class WeightTest extends TestCase {
	/** 61 days, weight falls 0.1 kg per day from 90 kg, weigh-in every second day */
	private function rows(): array {
		$rows = [];
		for ($i = 0; $i <= 60; $i++) {
			$day = Insights::addDays('2026-01-01', $i);
			$rows[] = ['day' => $day, 'weight' => $i % 2 === 0 ? round(90 - 0.1 * $i, 2) : null, 'bmi' => $i === 60 ? 27.1 : null, 'bodyfat' => $i === 58 ? 0.235 : null,
				'steps' => 5000 + ($i % 7) * 1000, 'sleep_total' => 400 + ($i % 7) * 10, 'resting_hr' => 65 - ($i % 7) * 1.0, 'sleep_deep' => 60, 'active_kcal' => 300];
		}
		return $rows;
	}

	/** issue #2: a BMI imported with an old weight must not be shown next to the new weight */
	public function testBmiFollowsTheCurrentWeight(): void {
		// BMI 27.1 recorded at 90.8 kg (height 1.83 m), the newest weigh-in is 80 kg
		$rows = [
			['day' => '2026-01-01', 'weight' => 90.8, 'bmi' => 27.1],
			['day' => '2026-03-01', 'weight' => 80.0, 'bmi' => null],
		];
		$s = Weight::stats($rows, null, '2026-03-02');
		$this->assertSame(23.9, $s['bmi']['value']);
		$this->assertSame('normal', $s['bmi']['category']);
		$this->assertSame('derived', $s['bmi']['source']);
		$this->assertSame('2026-03-01', $s['bmi']['day']);
		// a height from the settings wins
		$h = Weight::stats($rows, null, '2026-03-02', 183.0);
		$this->assertSame(23.9, $h['bmi']['value']);
		$this->assertSame('height', $h['bmi']['source']);
		$this->assertSame(183.0, $h['bmi']['heightCm']);
		$this->assertSame(26.7, Weight::stats($rows, null, '2026-03-02', 173.0)['bmi']['value']);
		// an imported BMI without any weight on its day cannot be scaled and is hidden
		$old = [['day' => '2026-01-01', 'weight' => null, 'bmi' => 27.1], ['day' => '2026-03-01', 'weight' => 80.0, 'bmi' => null]];
		$this->assertNull(Weight::stats($old, null, '2026-03-02')['bmi']);
		$same = [['day' => '2026-03-01', 'weight' => 80.0, 'bmi' => 25.0]];
		$this->assertSame(25.0, Weight::stats($same, null, '2026-03-02')['bmi']['value']);
		$this->assertNull(Weight::height('50'));
		$this->assertNull(Weight::height('abc'));
		$this->assertSame(175.5, Weight::height('175.5'));
		$this->assertSame('derived', Weight::stats($rows, null, '2026-03-02', 20.0)['bmi']['source'], 'an implausible height is ignored');
	}

	public function testStats(): void {
		$s = Weight::stats($this->rows(), 80.0, '2026-03-12');
		$this->assertSame(['day' => '2026-03-02', 'kg' => 84.0, 'manual' => false], $s['last']);
		$this->assertSame(10, $s['age_days']);
		$this->assertTrue($s['reminder']);
		$this->assertSame(-0.8, $s['change'][7]['kg']);
		$this->assertSame(-3.0, $s['change'][30]['kg']);
		$this->assertNull($s['change'][90], 'no weigh-in 90 days before');
		$this->assertSame(27.1, $s['bmi']['value'], 'the imported BMI of the same weigh-in day stays as it is');
		$this->assertSame('derived', $s['bmi']['source']);
		$this->assertSame(23.5, $s['bodyfat']['pct']);
		$this->assertSame(-0.7, $s['rate_kg_week']);
		$this->assertSame(['reached' => false, 'days' => 40, 'date' => '2026-04-11'], $s['eta']);
		$away = Weight::stats($this->rows(), 95.0, '2026-03-03');
		$this->assertSame('away', $away['eta']['direction']);
		$this->assertFalse(Weight::stats([['day' => '2026-01-01', 'weight' => null]], null, '2026-01-02')['has']);
		$this->assertSame('normal', Weight::bmiCategory(22.0));
		$this->assertSame('obese', Weight::bmiCategory(30.0));
	}

	public function testMovingAverage(): void {
		$ma = Weight::movingAverage([['day' => '2026-01-01', 'weight' => 80.0], ['day' => '2026-01-03', 'weight' => 82.0], ['day' => '2026-01-10', 'weight' => 84.0]]);
		$this->assertSame([80.0, 81.0, 84.0], array_column($ma, 'avg'));
	}

	public function testCorrelations(): void {
		$this->assertSame(1.0, round(Correlations::pearson([1, 2, 3, 4], [2, 4, 6, 8]), 6));
		$this->assertSame(-1.0, round(Correlations::pearson([1, 2, 3], [3, 2, 1]), 6));
		$this->assertNull(Correlations::pearson([1, 1, 1], [1, 2, 3]));
		$c = Correlations::compute($this->rows(), [], 365);
		$byKey = array_column($c['pairs'], null, 'key');
		$this->assertSame(-1.0, $byKey['sleep_rhr']['r'], 'more sleep, lower resting HR in this synthetic data');
		$this->assertSame(61, $byKey['sleep_rhr']['n']);
		$this->assertSame('strong', $byKey['sleep_rhr']['strength']);
		$this->assertCount(7, $c['weekday']);
		$this->assertTrue($c['weekday'][0]['steps_n'] >= 8);
		$few = Correlations::compute(array_slice($this->rows(), 0, 10), [], 365);
		$this->assertSame([], $few['pairs'], 'below the minimum sample size nothing is reported');
	}

	public function testAiTasks(): void {
		$this->assertSame('Sleep was 5 h 42 min, nap 45 min', AiTasks::fixMinutes('Sleep was 342 minutes, nap 45 min'));
		$this->assertSame('Schlaf 6 h 00 min', AiTasks::fixMinutes('Schlaf 360 Minuten'));
		$this->assertSame(['a' => 1], AiTasks::json("```json\n{\"a\":1}\n```"));
		$this->assertNull(AiTasks::json('no json'));
		$c = AiTasks::clean('checkup', ['good' => ['**Steps** up 20 %'], 'watch' => ['sleep 300 min'], 'actions' => ['a', 'b', 'c', 'd'], 'doctor' => '<b>x</b>']);
		$this->assertSame(['Steps up 20 %'], $c['good']);
		$this->assertSame('RHR 62.1 bpm', AiTasks::clean('explain', ['what' => 'RHR 62.1.n bpm', 'possible' => ['x']])['what']);
		$this->assertSame(['sleep 5 h 00 min'], $c['watch']);
		$this->assertCount(3, $c['actions']);
		$this->assertSame('x', $c['doctor']);
		$this->assertNull(AiTasks::clean('checkup', ['good' => []]));
		$this->assertNull(AiTasks::clean('nope', ['a' => 1]));
		$ctx = AiTasks::periodContext($this->rows(), [], ['weight' => 80.0], 30, '2026-03-02');
		$this->assertSame('7 h 40 min', $ctx['metrics']['sleep_total']['period']['max']);
		$this->assertTrue($ctx['weight']['has']);
		$this->assertStringContainsString('must be written in Italian', AiTasks::checkupMessages($ctx, 'it')[0]['content']);
		$this->assertFalse(array_key_exists('goals', $ctx), 'raw goals (sleep_min in minutes) must not reach the model');
		$this->assertStringContainsString('goal_check', AiTasks::checkupMessages($ctx, 'en')[0]['content']);
		$gc = AiTasks::goalCheck(['sleep_min' => 450, 'steps' => 9000, 'active_kcal' => 450, 'workouts_week' => 3],
			['workouts' => ['count' => 6], 'metrics' => ['sleep_total' => ['period' => ['avg' => 422.0]], 'steps' => ['period' => ['avg' => 8941.1]], 'active_kcal' => ['period' => ['avg' => 460.0]]]],
			['sleep_total' => ['period' => 1], 'steps' => ['period' => 1], 'active_kcal' => ['period' => 1]], 28);
		$this->assertSame('7 h 30 min', $gc['sleep_per_night']['goal']);
		$this->assertSame('7 h 02 min', $gc['sleep_per_night']['period_average']);
		$this->assertSame('below', $gc['sleep_per_night']['verdict']);
		$this->assertSame('close', $gc['steps_per_day']['verdict']);
		$this->assertSame('met', $gc['active_energy_per_day']['verdict']);
		$this->assertSame(1.5, $gc['workouts_per_week']['period_average']);
		$this->assertSame('below', $gc['workouts_per_week']['verdict']);
		$ctx['goal_check'] = $gc;
		$m = AiTasks::checkupMessages($ctx, 'it')[1]['content'];
		$this->assertStringContainsString('sotto l’obiettivo', $m);
		$this->assertStringNotContainsString('"verdict"', $m);
		$w = ['key' => 'rhr_up', 'day' => '2026-03-02', 'params' => []];
		$e = AiTasks::explainContext($w, $this->rows(), [['day' => '2026-03-01', 'duration_min' => 30]]);
		$this->assertCount(14, $e['last_14_days']);
		$this->assertSame(30, $e['last_14_days'][12]['workout_min']);
	}

	public function testGoalCheckVerdicts(): void {
		$goals = ['sleep_min' => 450, 'steps' => 8000, 'active_kcal' => 400, 'workouts_week' => 3, 'weight' => 90.0];
		$mk = fn (array $avgs) => ['metrics' => array_map(fn ($a) => ['period' => ['avg' => $a]], $avgs), 'workouts' => ['count' => 2]];
		$sum = $mk(['sleep_total' => 300, 'steps' => 7700, 'active_kcal' => 420]);
		$present = array_map(fn ($m) => ['period' => $m['period']], $sum['metrics']);
		$w = ['has' => true, 'last' => ['kg' => 93.4]];
		$g = AiTasks::goalCheck($goals, $sum, $present, 7, $w);
		$this->assertSame('below', $g['sleep_per_night']['verdict']);
		$this->assertSame('5 h 00 min', $g['sleep_per_night']['period_average']);
		$this->assertSame('7 h 30 min', $g['sleep_per_night']['goal']);
		$this->assertSame('close', $g['steps_per_day']['verdict'], '7700 of 8000 is 96 %');
		$this->assertSame('met', $g['active_energy_per_day']['verdict']);
		$this->assertSame('below', $g['workouts_per_week']['verdict']);
		$this->assertSame('over_target', $g['target_weight']['verdict']);
		$this->assertSame(3.4, $g['target_weight']['difference_kg']);
		$this->assertSame('sotto l’obiettivo', AiTasks::STATUS['it']['below']);
		$this->assertSame('über dem Zielgewicht', AiTasks::STATUS['de']['over_target']);
		$none = AiTasks::goalCheck(['sleep_min' => 450, 'weight' => null], $sum, $present, 7, null);
		$this->assertFalse(isset($none['target_weight']), 'no weight goal, no weight check');
	}
}
