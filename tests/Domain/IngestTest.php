<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Tests\Domain;

use OCA\HealthCheck\Domain\Aggregator;
use OCA\HealthCheck\Domain\Ingest;
use OCA\HealthCheck\Tests\TestCase;

class IngestTest extends TestCase {
	private function tz(): \DateTimeZone {
		return new \DateTimeZone('Europe/Berlin');
	}

	public function testStepsPerHourBestSource(): void {
		$a = new Aggregator('Europe/Berlin');
		$t = 'HKQuantityTypeIdentifierStepCount';
		// watch synced only until 05:00, the phone counted the whole morning; at 05 both counted the same walk
		$a->record($t, 'HUAWEI Health', 'count', '2026-11-26 05:10:00 +0100', '2026-11-26 05:20:00 +0100', '500');
		$a->record($t, 'iPhone', 'count', '2026-11-26 05:10:00 +0100', '2026-11-26 05:20:00 +0100', '300');
		$a->record($t, 'iPhone', 'count', '2026-11-26 09:00:00 +0100', '2026-11-26 09:30:00 +0100', '2000');
		$a->record($t, 'iPhone', 'count', '2026-11-26 13:00:00 +0100', '2026-11-26 13:30:00 +0100', '1500');
		$this->assertSame(4000, $a->days()['2026-11-26']['steps']);
	}

	public function testNumbers(): void {
		$this->assertSame(62.5, Ingest::number('62,5'));
		$this->assertSame(1234.5, Ingest::number('1.234,5'));
		$this->assertSame(1234.5, Ingest::number('1,234.5'));
		$this->assertSame(97.0, Ingest::number('97 %'));
		$this->assertSame(62.0, Ingest::number("62\u{00A0}bpm"));
		$this->assertSame(0.97, Ingest::number(0.97));
		$this->assertNull(Ingest::number('abc'));
		$this->assertSame('bpm', Ingest::unitOf('62 bpm'));
	}

	public function testDates(): void {
		$exp = (new \DateTimeImmutable('2026-11-18 23:41:00', $this->tz()))->getTimestamp();
		foreach (['2026-11-18T23:41:00+01:00', '2026-11-18 23:41:00 +0100', '18.11.2026, 23:41', '18/11/2026, 23:41', '18 nov 2026, 23:41', '18 nov 2026 alle ore 23:41',
			'18. Nov. 2026 um 23:41', 'Nov 18, 2026 at 11:41 PM', '2026-11-18T22:41:00Z', (string)$exp] as $d) {
			$this->assertSame($exp, Ingest::date($d, $this->tz()), $d);
		}
		$this->assertSame((new \DateTimeImmutable('2026-03-05 00:00:00', $this->tz()))->getTimestamp(), Ingest::date('5.3.2026', $this->tz()));
		$this->assertNull(Ingest::date('31.02.2026, 10:00', $this->tz()));
		$this->assertNull(Ingest::date('gestern', $this->tz()));
	}

	public function testTypesAndSleep(): void {
		$this->assertSame('heart_rate', Ingest::typeKey('Frequenza cardiaca'));
		$this->assertSame('heart_rate', Ingest::typeKey('HKQuantityTypeIdentifierHeartRate'));
		$this->assertSame('sleep', Ingest::typeKey('Analisi del sonno'));
		$this->assertSame('steps', Ingest::typeKey('Schritte'));
		$this->assertNull(Ingest::typeKey('Caffeine'));
		$this->assertSame('HKCategoryValueSleepAnalysisAsleepDeep', Ingest::sleepValue('Sonno profondo'));
		$this->assertSame('HKCategoryValueSleepAnalysisAsleepCore', Ingest::sleepValue('Sonno leggero'));
		$this->assertSame('HKCategoryValueSleepAnalysisAsleepCore', Ingest::sleepValue('Kern'));
		$this->assertSame('HKCategoryValueSleepAnalysisAsleepREM', Ingest::sleepValue('REM'));
		$this->assertSame('HKCategoryValueSleepAnalysisAwake', Ingest::sleepValue('Sveglio'));
		$this->assertSame('HKCategoryValueSleepAnalysisAwake', Ingest::sleepValue('Wach'));
		// in bed is kept since 0.5.0 (time in bed, hypnogram background) but never counts as sleep
		$this->assertSame('HKCategoryValueSleepAnalysisInBed', Ingest::sleepValue('A letto'));
		$this->assertSame('HKCategoryValueSleepAnalysisInBed', Ingest::sleepValue('Im Bett'));
		$this->assertSame('HKCategoryValueSleepAnalysisAwake', Ingest::sleepValue('STAGE_TYPE_AWAKE_IN_BED'));
		$this->assertSame('HKCategoryValueSleepAnalysisAsleepDeep', Ingest::sleepValue('STAGE_TYPE_SLEEPING_DEEP'));
		$this->assertNull(Ingest::sleepValue('???'));
		$this->assertSame('HKCategoryValueSleepAnalysisAsleepUnspecified', Ingest::sleepValue('Addormentato'));
		$this->assertSame('HKCategoryValueSleepAnalysisAsleepDeep', Ingest::sleepValue('4'));
		$this->assertSame('Cycling', Ingest::activity('Ciclismo all’aperto'));
		$this->assertSame('Running', Ingest::activity('HKWorkoutActivityTypeRunning'));
	}

	/** what the provided shortcut sends on an Italian iPhone: flat columns, newline separated */
	private function payload(): array {
		return [
			'v' => '1',
			'heart_rate_values' => "62\n70\n58",
			'heart_rate_starts' => "18 nov 2026, 08:00\n18 nov 2026, 12:00\n18 nov 2026, 23:10",
			'heart_rate_ends' => "18 nov 2026, 08:00\n18 nov 2026, 12:00\n18 nov 2026, 23:10",
			'heart_rate_units' => 'bpm',
			'heart_rate_sources' => 'HUAWEI Health: Europa',
			'steps_values' => "4.200\n3.900",
			'steps_starts' => "18.11.2026, 09:00\n18.11.2026, 18:00",
			'steps_ends' => "18.11.2026, 10:00\n18.11.2026, 19:00",
			'steps_sources' => "HUAWEI Health: Europa\nHUAWEI Health: Europa",
			'spo2_values' => "97 %\n95 %",
			'spo2_starts' => "18 nov 2026, 03:00\n18 nov 2026, 04:00",
			'weight_values' => '93,4',
			'weight_units' => 'kg',
			'weight_starts' => '18.11.2026, 07:10',
			'sleep_values' => "Sonno leggero\nSonno profondo\nREM\nSveglio\nA letto",
			'sleep_starts' => "17 nov 2026, 23:30\n18 nov 2026, 01:00\n18 nov 2026, 02:00\n18 nov 2026, 03:00\n17 nov 2026, 23:00",
			'sleep_ends' => "18 nov 2026, 01:00\n18 nov 2026, 02:00\n18 nov 2026, 03:00\n18 nov 2026, 03:10\n18 nov 2026, 07:00",
			'resting_hr_values' => '57',
			'resting_hr_starts' => '18.11.2026, 06:00',
			'workout_types' => 'Ciclismo',
			'workout_starts' => '18.11.2026, 17:00',
			'workout_ends' => '18.11.2026, 17:45',
			'unknown_values' => 'x',
		];
	}

	public function testColumnarPayloadAggregates(): void {
		$r = Ingest::parse($this->payload(), $this->tz());
		$this->assertSame(14, count($r['samples']), '3 HR + 2 steps + 2 SpO2 + 1 weight + 5 sleep (in bed kept, not counted as sleep) + 1 resting');
		$this->assertSame(1, $r['rejected'], 'unknown type');
		$this->assertCount(1, $r['workouts']);
		$this->assertSame('Cycling', $r['workouts'][0]['activity']);
		$this->assertSame(45.0, $r['workouts'][0]['duration_min']);
		$agg = new Aggregator('Europe/Berlin');
		foreach ($r['samples'] as $s) {
			$agg->record($s['hk'], $s['source'], $s['unit'], Ingest::appleDate($s['start'], $this->tz()), Ingest::appleDate($s['end'], $this->tz()), $s['value']);
		}
		$d = $agg->days()['2026-11-18'];
		$this->assertSame(8100, $d['steps'], 'Italian thousands dot');
		$this->assertSame(58, $d['hr_min']);
		$this->assertSame(70, $d['hr_max']);
		$this->assertSame(57.0, $d['resting_hr']);
		$this->assertSame(0.96, $d['spo2_avg']);
		$this->assertSame(93.4, $d['weight']);
		$this->assertSame(210, $d['sleep_total'], '23:30-03:00 asleep');
		$this->assertSame(60, $d['sleep_deep']);
		$this->assertSame(10, $d['sleep_awake']);
	}

	public function testOtherShapesAndHash(): void {
		$r = Ingest::parse(['samples' => [['type' => 'Herzfrequenz', 'value' => '61', 'start' => '18.11.2026, 10:00', 'end' => '18.11.2026, 10:00', 'source' => 'Uhr']],
			'lines' => "Passi;1200;;18/11/2026, 11:00;18/11/2026, 12:00;Telefono\nbad line"], $this->tz());
		$this->assertCount(2, $r['samples']);
		$this->assertSame('steps', $r['samples'][1]['type']);
		$this->assertSame(Ingest::hash($r['samples'][0]), Ingest::hash(Ingest::parse(['samples' => [['type' => 'heart_rate', 'value' => '61,0', 'start' => '2026-11-18T10:00:00+01:00', 'source' => 'Uhr']]], $this->tz())['samples'][0]), 'same sample, same hash');
		$this->assertSame(64, strlen(Ingest::tokenHash('abc')));
	}

	/** exactly what the shortcut sent from the iOS 27.3 Simulator: joules without the k, blood oxygen as a fraction with the unit "count" */
	public function testUnitsAsShortcutsSendsThem(): void {
		$at = ['starts' => '2026-12-29T10:44:03+01:00', 'ends' => '2026-12-29T10:45:03+01:00', 'sources' => 'Watch'];
		$p = ['client' => 'shortcut-5'];
		foreach (['active_energy' => ['129704', 'J'], 'spo2' => ['0.98', 'count']] as $k => [$v, $u]) {
			$p += [$k . '_values' => $v, $k . '_units' => $u, $k . '_starts' => $at['starts'], $k . '_ends' => $at['ends'], $k . '_sources' => $at['sources']];
		}
		$by = array_column(Ingest::parse($p, $this->tz())['samples'], null, 'type');
		$this->assertSame(31.0, round((float)Aggregator::normalize('active_kcal', (float)$by['active_energy']['value'], $by['active_energy']['unit']), 3));
		$this->assertSame(0.98, Aggregator::normalize('spo2', (float)$by['spo2']['value'], $by['spo2']['unit']));
	}

	public function testWorkoutDaysOfHealthCheckPlus(): void {
		$day = static fn (string $d, array $w): string => json_encode(['date' => $d, 'metrics' => ['steps' => ['total' => 5000]], 'workouts' => $w, 'state_of_mind' => []], JSON_PRETTY_PRINT);
		$text = $day('2026-12-30', [
			['id' => 'a', 'type' => 'outdoor_run', 'start_date' => '2026-12-30T07:00:00Z', 'end_date' => '2026-12-30T07:50:00Z', 'duration_minutes' => 45, 'duration_seconds' => 2730.0, 'distance_km' => 8.04,
				'distance_meters' => 8041.6, 'active_energy_kcal' => 412.3, 'avg_hr' => 151.2, 'source_name' => 'HUAWEI Health'],
			['id' => 'b', 'type' => 'functional_strength_training', 'start_date' => '2026-12-30T09:00:00Z', 'end_date' => '2026-12-30T09:30:00Z', 'duration_minutes' => 30],
		]) . "\n" . $day('2026-12-29', []) . "\n" . $day('2026-12-28', [
			['type' => 'high_intensity_interval_training', 'start_date' => '2026-12-28T09:00:00Z', 'end_date' => '2026-12-28T09:20:00Z', 'distance_km' => -1, 'avg_hr' => 'x'],
			['type' => 'yoga', 'start_date' => '2026-12-28T09:00:00Z', 'end_date' => '2026-12-28T08:00:00Z'], 7]);
		$r = Ingest::parse(['client' => 'shortcut-7', 'token' => 'x', 'workout_days' => $text], new \DateTimeZone('Europe/Berlin'));
		$this->assertSame([], $r['samples']);
		$this->assertCount(3, $r['workouts']);
		$w = $r['workouts'][0];
		$this->assertSame(['Running', 'HUAWEI Health', 45.5, 8042.0, 412.0, 151], [$w['activity'], $w['source'], $w['duration_min'], $w['distance_m'], $w['kcal'], $w['hr_avg']]);
		$this->assertSame(['FunctionalStrengthTraining', 'iPhone'], [$r['workouts'][1]['activity'], $r['workouts'][1]['source']]);
		$this->assertSame(['HighIntensityIntervalTraining', null, null], [$r['workouts'][2]['activity'], $r['workouts'][2]['distance_m'], $r['workouts'][2]['hr_avg']]);
		$this->assertSame([], Ingest::parse(['workout_days' => ''], new \DateTimeZone('UTC'))['workouts']);
	}
}
