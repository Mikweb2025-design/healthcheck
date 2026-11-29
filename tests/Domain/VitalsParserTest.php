<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Tests\Domain;

use OCA\HealthCheck\Domain\Aggregator;
use OCA\HealthCheck\Domain\HealthParser;
use OCA\HealthCheck\Domain\ImportFormat;
use OCA\HealthCheck\Domain\SleepStages;
use OCA\HealthCheck\Tests\TestCase;

/** Apple export: blood pressure correlations, glucose units, sleep stages and the hypnogram (synthetic fixture) */
class VitalsParserTest extends TestCase {
	private function parse(): Aggregator {
		$a = new Aggregator('Europe/Berlin');
		HealthParser::parse(dirname(__DIR__) . '/fixtures/export_vitals.xml', $a);
		return $a;
	}

	public function testBloodPressurePairsCountOnceAndBestSourceWins(): void {
		$a = $this->parse();
		$d = $a->days()['2026-03-09'];
		$this->assertSame(2, $d['bp_n'], 'top-level + correlation copy = one reading, plus the evening reading');
		$this->assertSame(125.0, $d['bp_sys']);
		$this->assertSame(82.0, $d['bp_dia']);
		$bp = array_values(array_filter($a->measurements(), fn ($m) => $m['kind'] === 'bp'));
		$this->assertCount(2, $bp);
		$this->assertSame('Cuff App', $bp[0]['source'], 'an app beats the phone');
		$this->assertSame([128.0, 84.0], [$bp[0]['sys'], $bp[0]['dia']]);
	}

	public function testGlucoseUnitsAndPlausibility(): void {
		$a = $this->parse();
		$d = $a->days()['2026-03-09'];
		$this->assertSame(99.1, $d['glucose_min'], '5.5 mmol/L = 99.1 mg/dL');
		$this->assertSame(131.0, $d['glucose_max'], '900 mg/dL is rejected as implausible');
		$this->assertSame(115.1, $d['glucose_avg']);
		$this->assertSame(99.1, Aggregator::glucoseMgdl(5.5, 'mmol/L'));
		$this->assertSame(99.1, Aggregator::glucoseMgdl(5.5, ''), 'no unit and < 35: mmol/L');
		$this->assertSame(110.0, Aggregator::glucoseMgdl(110, ''));
		$this->assertNull(Aggregator::glucoseMgdl(5.5, 'g/L'), 'unknown unit');
		$this->assertSame(5.5, Aggregator::mgdlToMmol(99.1));
		$gl = array_values(array_filter($a->measurements(), fn ($m) => $m['kind'] === 'glucose'));
		$this->assertCount(2, $gl);
		$this->assertSame([null, 'after_meal'], [$gl[0]['context'], $gl[1]['context']], 'HKBloodGlucoseMealTime 2 = after a meal');
		$this->assertSame('before_meal', HealthParser::mealTime('<Record><MetadataEntry key="HKBloodGlucoseMealTime" value="1"/></Record>'));
		$this->assertNull(HealthParser::mealTime('<Record/>'));
	}

	public function testStagedNightAndHypnogram(): void {
		$d = $this->parse()->days()['2026-03-10'];
		$this->assertSame(460, $d['sleep_total'], '22:40-06:30 = 470 min minus 10 min awake');
		$this->assertSame(90, $d['sleep_deep']);
		$this->assertSame(90, $d['sleep_rem']);
		$this->assertSame(280, $d['sleep_core']);
		$this->assertSame(10, $d['sleep_awake']);
		$this->assertSame(490, $d['sleep_inbed'], 'in bed 22:30-06:40, never counted as sleep');
		$h = SleepStages::decode($d['sleep_seg']);
		$this->assertTrue($h !== null);
		$this->assertSame([[0, 80, 'c'], [80, 90, 'd'], [170, 10, 'a'], [180, 140, 'c'], [320, 90, 'r'], [410, 60, 'c']], $h['seg']);
		$m = SleepStages::minutes($h);
		$this->assertSame(['a' => 10, 'd' => 90, 'r' => 90, 'c' => 280, 's' => 0], $m);
		$n = SleepStages::night(['day' => '2026-03-10'] + $d);
		$this->assertSame(0.196, $n['share']['deep']);
		$this->assertSame(1, $n['wake_ups']);
	}

	public function testHypnogramOverlapsAndAwakeEdges(): void {
		$t = 1_700_000_000 - (1_700_000_000 % 60);
		// core 0-60, deep 20-40 inside it (deep wins), awake 30 min before sleep (kept), awake 3 h after (cut)
		$st = ['core' => [$t, $t + 3600], 'deep' => [$t + 1200, $t + 2400], 'awake' => [$t - 1800, $t, $t + 4 * 3600, $t + 4 * 3600 + 600]];
		$h = json_decode((string)Aggregator::hypnogram($st, $t, $t + 3600), true);
		$this->assertSame($t - 1800, $h['t0']);
		$this->assertSame([[0, 30, 'a'], [30, 20, 'c'], [50, 20, 'd'], [70, 20, 'c']], $h['seg']);
		$this->assertNull(Aggregator::hypnogram([], null, null));
		$this->assertNull(SleepStages::decode('{"t0":"x"}'));
		$this->assertNull(SleepStages::decode('{"t0":1,"seg":[[0,5,"x"]]}'), 'unknown stage letter');
	}

	public function testDetectsAppleXmlAndZip(): void {
		$f = dirname(__DIR__) . '/fixtures/export_vitals.xml';
		$this->assertSame(ImportFormat::APPLE, ImportFormat::detect($f));
		$zip = sys_get_temp_dir() . '/hc-vit-' . getmypid() . '.zip';
		$z = new \ZipArchive();
		$z->open($zip, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
		$z->addFile($f, 'apple_health_export/Export.xml');
		$z->close();
		$this->assertSame(ImportFormat::APPLE, ImportFormat::detect($zip));
		@unlink($zip);
		$this->assertTrue(ImportFormat::accepted('Health Connect.zip'));
		$this->assertTrue(ImportFormat::accepted('steps.CSV'));
		$this->assertFalse(ImportFormat::accepted('notes.txt'));
	}
}
