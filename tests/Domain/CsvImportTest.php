<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Tests\Domain;

use OCA\HealthCheck\Domain\Aggregator;
use OCA\HealthCheck\Domain\CsvImport;
use OCA\HealthCheck\Domain\ImportFormat;
use OCA\HealthCheck\Domain\Ingest;
use OCA\HealthCheck\Tests\TestCase;

class CsvImportTest extends TestCase {
	private function file(string $csv): string {
		$f = sys_get_temp_dir() . '/hc-test-' . getmypid() . '-' . md5($csv) . '.csv';
		file_put_contents($f, $csv);
		return $f;
	}

	public function testDocumentedFormat(): void {
		$f = $this->file("type,value,unit,start,end,source,context\n"
			. "steps,812,count,2026-11-28 08:00,2026-11-28 09:00,Pixel Watch,\n"
			. "steps,400,count,2026-11-28 09:00,2026-11-28 10:00,Pixel Watch,\n"
			. "blood_pressure,128/82,mmHg,2026-11-28 07:30,,Cuff,\n"
			. "blood_glucose,5.4,mmol/L,2026-11-28 07:35,,Meter,fasting\n"
			. "heart_rate,61,bpm,2026-11-28 07:00,,Pixel Watch,\n"
			. "sleep,deep,,2026-11-27 23:10,2026-11-28 00:05,Pixel Watch,\n"
			. "sleep,light,,2026-11-28 00:05,2026-11-28 06:00,Pixel Watch,\n"
			. "workout,Running,,2026-11-28 18:00,2026-11-28 18:40,Strava,\n"
			. "nonsense,1,,2026-11-28 10:00,,x,\n\n");
		$this->assertSame(ImportFormat::CSV, ImportFormat::detect($f));
		$a = new Aggregator('Europe/Berlin');
		$st = CsvImport::parse($f, $a, 'Europe/Berlin');
		@unlink($f);
		$this->assertSame(9, $st['rows']);
		$this->assertSame(1, $st['rejected'], 'unknown type');
		$this->assertSame(1, $st['workouts']);
		$d = $a->days()['2026-11-28'];
		$this->assertSame(1212, $d['steps']);
		$this->assertSame([128.0, 82.0], [$d['bp_sys'], $d['bp_dia']]);
		$this->assertSame(97.3, $d['glucose_avg']);
		$this->assertSame(410, $d['sleep_total']);
		$this->assertSame(55, $d['sleep_deep']);
		$this->assertSame(355, $d['sleep_core'], '"light" = core');
		$m = $a->measurements();
		$this->assertSame('fasting', $m[1]['context']);
		$this->assertSame('Running', $a->workouts()[0]['activity']);
	}

	public function testSemicolonAliasesAndSeparateColumns(): void {
		$f = $this->file("\xEF\xBB\xBFDatum;Typ;Wert;Einheit;Quelle;Systolic;Diastolic\n"
			. "28.11.2026 07:30;Blutdruck;;mmHg;Manschette;131;85\n"
			. "28.11.2026 08:00;Gewicht;78,4;kg;Waage;;\n"
			. "28.11.2026 08:05;Blutzucker;102;mg/dL;Messgerät;;\n");
		$a = new Aggregator('Europe/Berlin');
		CsvImport::parse($f, $a, 'Europe/Berlin');
		@unlink($f);
		$d = $a->days()['2026-11-28'];
		$this->assertSame([131.0, 85.0], [$d['bp_sys'], $d['bp_dia']]);
		$this->assertSame(78.4, $d['weight']);
		$this->assertSame(102.0, $d['glucose_avg']);
		$this->assertSame(';', CsvImport::separator('a;b;c'));
		$this->assertSame("\t", CsvImport::separator("a\tb\tc"));
		$this->assertNull(CsvImport::header('name,email,phone'), 'not our CSV');
		$this->assertTrue(CsvImport::header('Type,Value,Start') !== null);
	}

	public function testPushAcceptsAndroidStyleSamples(): void {
		$tz = new \DateTimeZone('Europe/Berlin');
		$r = Ingest::parse(['samples' => [
			['type' => 'BloodPressureRecord', 'systolic' => 124, 'diastolic' => 79, 'start' => '2026-11-28T07:30:00+01:00', 'source' => 'Tasker'],
			['type' => 'blood_pressure', 'value' => '135/88', 'start' => '2026-11-28T19:30:00+01:00'],
			['type' => 'blood_pressure', 'value' => 'high', 'start' => '2026-11-28T19:30:00+01:00'],
			['type' => 'BloodGlucoseRecord', 'value' => 6.1, 'unit' => 'mmol/L', 'relation_to_meal' => 4, 'start' => '2026-11-28T13:00:00+01:00'],
			['type' => 'StepsRecord', 'value' => 5230, 'start' => '2026-11-28T08:00:00+01:00', 'end' => '2026-11-28T20:00:00+01:00'],
			['type' => 'androidx.health.connect.client.records.HeartRateRecord', 'value' => 64, 'start' => '2026-11-28T08:00:00+01:00'],
			['type' => 'SleepSessionRecord', 'value' => 'STAGE_TYPE_SLEEPING_REM', 'start' => '2026-11-28T03:00:00+01:00', 'end' => '2026-11-28T04:00:00+01:00'],
		]], $tz);
		$this->assertSame(1, $r['rejected'], '"high" is not a reading');
		$types = array_column($r['samples'], 'type');
		$this->assertSame(['bp_systolic', 'bp_diastolic', 'bp_systolic', 'bp_diastolic', 'blood_glucose', 'steps', 'heart_rate', 'sleep'], $types);
		$this->assertSame('124', $r['samples'][0]['value']);
		$this->assertSame('mmHg', $r['samples'][0]['unit']);
		$this->assertSame('after_meal', $r['samples'][4]['context']);
		$this->assertSame('mmol/L', $r['samples'][4]['unit']);
		$this->assertSame('HKCategoryValueSleepAnalysisAsleepREM', $r['samples'][7]['value']);
		$this->assertSame('blood_pressure', Ingest::typeKey('Blutdruck'));
		$this->assertSame('bp_systolic', Ingest::typeKey('Pressione sistolica'));
		$this->assertSame('blood_glucose', Ingest::typeKey('Glicemia'));
		$this->assertSame('fasting', Ingest::glucoseContext('nüchtern'));
		$this->assertSame('before_meal', Ingest::glucoseContext('3'));
		$this->assertNull(Ingest::glucoseContext('lunch'));
		// the pair of the push becomes one reading in the Aggregator
		$a = new Aggregator('Europe/Berlin');
		foreach ($r['samples'] as $s) {
			$a->record($s['hk'], $s['source'], $s['unit'], Ingest::appleDate($s['start'], $tz), Ingest::appleDate($s['end'], $tz), $s['value'], $s['context'] ?? null);
		}
		$d = $a->days()['2026-11-28'];
		$this->assertSame(1, $d['bp_n'], 'Tasker reading; the other one has source Shortcuts, Tasker (other app) is preferred');
		$this->assertSame(109.9, $d['glucose_avg']);
	}
}
