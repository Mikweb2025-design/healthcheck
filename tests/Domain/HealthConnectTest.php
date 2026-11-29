<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Tests\Domain;

use OCA\HealthCheck\Domain\Aggregator;
use OCA\HealthCheck\Domain\HealthConnect;
use OCA\HealthCheck\Domain\ImportFormat;
use OCA\HealthCheck\Tests\TestCase;

/**
 * Android Health Connect export: a tiny synthetic SQLite database with the platform schema (table and column names
 * of AOSP HealthFitness), built inside the test. Nothing of a real person is involved.
 */
class HealthConnectTest extends TestCase {
	private static ?string $db = null;

	/** epoch ms of a local time in UTC+1 */
	private static function ms(string $local): int {
		return (new \DateTimeImmutable($local, new \DateTimeZone('+0100')))->getTimestamp() * 1000;
	}

	public static function buildDb(string $path): void {
		@unlink($path);
		$p = new \PDO('sqlite:' . $path);
		$p->exec('PRAGMA journal_mode = DELETE');
		$common = 'row_id INTEGER PRIMARY KEY AUTOINCREMENT, uuid BLOB, last_modified_time INTEGER, client_record_id TEXT, client_record_version TEXT, device_info_id INTEGER, app_info_id INTEGER, recording_method INTEGER, dedupe_hash BLOB';
		$interval = $common . ', start_time INTEGER NOT NULL, start_zone_offset INTEGER, end_time INTEGER NOT NULL, end_zone_offset INTEGER, local_date INTEGER';
		$instant = $common . ', time INTEGER NOT NULL, zone_offset INTEGER, local_date INTEGER';
		$p->exec('CREATE TABLE application_info_table (row_id INTEGER PRIMARY KEY AUTOINCREMENT, package_name TEXT, app_name TEXT, app_icon BLOB, record_types_used TEXT)');
		$p->exec('CREATE TABLE device_info_table (row_id INTEGER PRIMARY KEY AUTOINCREMENT, manufacturer TEXT, model TEXT, device_type INTEGER)');
		$p->exec("INSERT INTO application_info_table (package_name, app_name) VALUES ('com.example.watchapp', 'Watch App'), ('com.example.fit', 'Phone Fit'), ('com.example.cuff', 'Cuff Connect')");
		$p->exec("INSERT INTO device_info_table (manufacturer, model, device_type) VALUES ('Acme', 'Acme Watch 3', 1), ('Acme', 'Pixel 9', 2)");
		$p->exec("CREATE TABLE steps_record_table ($interval, count INTEGER NOT NULL)");
		$p->exec("CREATE TABLE distance_record_table ($interval, distance REAL NOT NULL)");
		$p->exec("CREATE TABLE active_calories_burned_record_table ($interval, energy REAL NOT NULL)");
		$p->exec("CREATE TABLE heart_rate_record_table ($interval)");
		$p->exec('CREATE TABLE heart_rate_record_series_table (parent_key INTEGER NOT NULL, beats_per_minute INTEGER NOT NULL, epoch_millis INTEGER NOT NULL)');
		$p->exec("CREATE TABLE resting_heart_rate_record_table ($instant, beats_per_minute INTEGER NOT NULL)");
		$p->exec("CREATE TABLE oxygen_saturation_record_table ($instant, percentage REAL NOT NULL)");
		$p->exec("CREATE TABLE weight_record_table ($instant, weight REAL NOT NULL)");
		$p->exec("CREATE TABLE blood_pressure_record_table ($instant, measurement_location INTEGER, systolic REAL NOT NULL, diastolic REAL NOT NULL, body_position INTEGER)");
		$p->exec("CREATE TABLE blood_glucose_record_table ($instant, specimen_source INTEGER, level REAL NOT NULL, relation_to_meal INTEGER, meal_type INTEGER)");
		$p->exec("CREATE TABLE sleep_session_record_table ($interval, notes TEXT, title TEXT)");
		$p->exec('CREATE TABLE sleep_stages_table (parent_key INTEGER NOT NULL, stage_start_time INTEGER NOT NULL, stage_end_time INTEGER NOT NULL, stage_type INTEGER NOT NULL)');
		$p->exec("CREATE TABLE exercise_session_record_table ($interval, notes TEXT, exercise_type INTEGER NOT NULL, title TEXT, has_route INTEGER)");
		$p->exec('CREATE TABLE read_access_logs_table (row_id INTEGER PRIMARY KEY)');
		$o = 3600;
		$ins = fn (string $sql, array $v) => $p->prepare($sql)->execute($v);
		// steps: the watch 08-09 and 18-19, the phone the same morning hour plus 12-13 (watch not synced there)
		foreach ([['2026-03-09 08:00', '2026-03-09 09:00', 4000, 1, 1], ['2026-03-09 18:00', '2026-03-09 19:00', 3500, 1, 1],
			['2026-03-09 08:00', '2026-03-09 09:00', 3800, 2, 2], ['2026-03-09 12:00', '2026-03-09 13:00', 900, 2, 2]] as [$s, $e, $n, $app, $dev]) {
			$ins('INSERT INTO steps_record_table (app_info_id, device_info_id, start_time, start_zone_offset, end_time, end_zone_offset, count) VALUES (?,?,?,?,?,?,?)', [$app, $dev, self::ms($s), $o, self::ms($e), $o, $n]);
		}
		$ins('INSERT INTO distance_record_table (app_info_id, device_info_id, start_time, start_zone_offset, end_time, end_zone_offset, distance) VALUES (?,?,?,?,?,?,?)', [1, 1, self::ms('2026-03-09 08:00'), $o, self::ms('2026-03-09 09:00'), $o, 3100.0]);
		$ins('INSERT INTO active_calories_burned_record_table (app_info_id, device_info_id, start_time, start_zone_offset, end_time, end_zone_offset, energy) VALUES (?,?,?,?,?,?,?)', [1, 1, self::ms('2026-03-09 08:00'), $o, self::ms('2026-03-09 09:00'), $o, 250000.0]);
		$ins('INSERT INTO heart_rate_record_table (app_info_id, device_info_id, start_time, start_zone_offset, end_time, end_zone_offset) VALUES (?,?,?,?,?,?)', [1, 1, self::ms('2026-03-09 10:00'), $o, self::ms('2026-03-09 10:10'), $o]);
		foreach ([[0, 58], [5, 74], [10, 120]] as [$min, $bpm]) {
			$ins('INSERT INTO heart_rate_record_series_table (parent_key, beats_per_minute, epoch_millis) VALUES (1,?,?)', [$bpm, self::ms('2026-03-09 10:00') + $min * 60000]);
		}
		$ins('INSERT INTO resting_heart_rate_record_table (app_info_id, device_info_id, time, zone_offset, beats_per_minute) VALUES (?,?,?,?,?)', [1, 1, self::ms('2026-03-09 06:00'), $o, 54]);
		$ins('INSERT INTO oxygen_saturation_record_table (app_info_id, device_info_id, time, zone_offset, percentage) VALUES (?,?,?,?,?)', [1, 1, self::ms('2026-03-09 03:00'), $o, 96.0]);
		$ins('INSERT INTO weight_record_table (app_info_id, device_info_id, time, zone_offset, weight) VALUES (?,?,?,?,?)', [2, null, self::ms('2026-03-09 07:00'), $o, 78400.0]);
		$ins('INSERT INTO blood_pressure_record_table (app_info_id, device_info_id, time, zone_offset, systolic, diastolic) VALUES (?,?,?,?,?,?)', [3, null, self::ms('2026-03-09 07:30'), $o, 131.0, 86.0]);
		$ins('INSERT INTO blood_glucose_record_table (app_info_id, device_info_id, time, zone_offset, level, relation_to_meal) VALUES (?,?,?,?,?,?)', [3, null, self::ms('2026-03-09 07:35'), $o, 5.8, 2]);
		// night 9→10 March: session 22:30-06:30 with stages (type 1 awake, 4 light, 5 deep, 6 rem)
		$ins('INSERT INTO sleep_session_record_table (app_info_id, device_info_id, start_time, start_zone_offset, end_time, end_zone_offset) VALUES (?,?,?,?,?,?)', [1, 1, self::ms('2026-03-09 22:30'), $o, self::ms('2026-03-10 06:30'), $o]);
		foreach ([['2026-03-09 22:30', '2026-03-09 22:45', 1], ['2026-03-09 22:45', '2026-03-10 00:15', 4], ['2026-03-10 00:15', '2026-03-10 01:30', 5],
			['2026-03-10 01:30', '2026-03-10 03:30', 4], ['2026-03-10 03:30', '2026-03-10 05:00', 6], ['2026-03-10 05:00', '2026-03-10 06:30', 4]] as [$s, $e, $t]) {
			$ins('INSERT INTO sleep_stages_table (parent_key, stage_start_time, stage_end_time, stage_type) VALUES (1,?,?,?)', [self::ms($s), self::ms($e), $t]);
		}
		// an older session without stages: counts as "asleep"
		$ins('INSERT INTO sleep_session_record_table (app_info_id, device_info_id, start_time, start_zone_offset, end_time, end_zone_offset) VALUES (?,?,?,?,?,?)', [2, 2, self::ms('2026-03-07 23:00'), $o, self::ms('2026-03-08 06:00'), $o]);
		$ins('INSERT INTO exercise_session_record_table (app_info_id, device_info_id, start_time, start_zone_offset, end_time, end_zone_offset, exercise_type, title) VALUES (?,?,?,?,?,?,?,?)', [1, 1, self::ms('2026-03-09 17:00'), $o, self::ms('2026-03-09 17:45'), $o, 56, null]);
		unset($p);
	}

	private function db(): string {
		if (self::$db === null) {
			self::$db = sys_get_temp_dir() . '/hc-test-hc-' . getmypid() . '.db';
			self::buildDb(self::$db);
		}
		return self::$db;
	}

	private function parse(?string $path = null): Aggregator {
		$a = new Aggregator('Europe/Berlin');
		HealthConnect::parseFile($path ?? $this->db(), $a, sys_get_temp_dir());
		return $a;
	}

	public function testDailyValuesInBaseUnits(): void {
		$d = $this->parse()->days()['2026-03-09'];
		$this->assertSame(8400, $d['steps'], 'per hour the source with more: 4000 (watch) + 3500 (watch) + 900 (phone, hour without watch)');
		$this->assertSame(3100, $d['distance_m']);
		$this->assertSame(250, $d['active_kcal'], 'energy is stored in calories');
		$this->assertSame([58, 84, 120], [$d['hr_min'], $d['hr_avg'], $d['hr_max']], 'heart rate series joined by parent_key');
		$this->assertSame(54.0, $d['resting_hr']);
		$this->assertSame(0.96, $d['spo2_avg']);
		$this->assertSame(78.4, $d['weight'], 'weight is stored in grams');
		$this->assertSame([131.0, 86.0, 1], [$d['bp_sys'], $d['bp_dia'], $d['bp_n']]);
		$this->assertSame(104.5, $d['glucose_avg'], '5.8 mmol/L');
	}

	public function testSleepStagesAndSessionWithoutStages(): void {
		$days = $this->parse()->days();
		$n = $days['2026-03-10'];
		$this->assertSame(465, $n['sleep_total']);
		$this->assertSame(75, $n['sleep_deep']);
		$this->assertSame(90, $n['sleep_rem']);
		$this->assertSame(300, $n['sleep_core']);
		$this->assertSame(15, $n['sleep_awake']);
		$this->assertSame(480, $n['sleep_inbed'], 'the session is the time in bed');
		$h = json_decode((string)$n['sleep_seg'], true);
		$this->assertSame([0, 15, 'a'], $h['seg'][0]);
		$this->assertSame(6, count($h['seg']));
		$this->assertSame(420, $days['2026-03-08']['sleep_total']);
		$this->assertNull($days['2026-03-08']['sleep_deep']);
	}

	public function testSourcesMeasurementsWorkouts(): void {
		$a = $this->parse();
		$m = $a->measurements();
		$this->assertCount(2, $m);
		$this->assertSame('Cuff Connect', $m[0]['source']);
		$this->assertSame('fasting', $m[1]['context'], 'relation_to_meal 2');
		$w = $a->workouts();
		$this->assertCount(1, $w);
		$this->assertSame('Running', $w[0]['activity']);
		$this->assertSame(45.0, $w[0]['duration_min']);
		$this->assertSame('Watch App · Acme Watch 3', $w[0]['source']);
		$hc = new HealthConnect($this->db());
		$this->assertSame('Phone Fit · Pixel 9 Phone', $hc->source(2, 2));
		$this->assertSame('Health Connect', $hc->source(null, null));
	}

	public function testZipDetectionAndIdempotentReimport(): void {
		$zip = sys_get_temp_dir() . '/hc-test-hczip-' . getmypid() . '.zip';
		$z = new \ZipArchive();
		$z->open($zip, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
		$z->addFile($this->db(), 'health_connect_export.db');
		$z->addFromString('readme.txt', 'x');
		$z->close();
		$this->assertSame(ImportFormat::HEALTH_CONNECT, ImportFormat::detect($zip));
		$this->assertSame(ImportFormat::HEALTH_CONNECT, ImportFormat::detect($this->db()));
		$this->assertSame('health_connect_export.db', HealthConnect::dbEntry($zip));
		$fromZip = $this->parse($zip);
		$this->assertSame($this->parse()->days(), $fromZip->days());
		$this->assertSame($this->parse()->measurements(), $fromZip->measurements(), 'same keys: a re-import adds nothing');
		$this->assertSame([], glob(sys_get_temp_dir() . '/hc-*.db.tmp') ?: [], 'no temp files left');
		@unlink($zip);
	}

	public function testRejectsOtherDatabasesAndTolerantToMissingTables(): void {
		$other = sys_get_temp_dir() . '/hc-test-other-' . getmypid() . '.db';
		@unlink($other);
		$p = new \PDO('sqlite:' . $other);
		$p->exec('CREATE TABLE notes (id INTEGER)');
		unset($p);
		try {
			new HealthConnect($other);
			$this->fail('expected not_health_connect');
		} catch (\RuntimeException $e) {
			$this->assertSame('not_health_connect', $e->getMessage());
		}
		@unlink($other);
		// only a steps table with fewer columns (no zone offsets, no app ids): still readable
		$min = sys_get_temp_dir() . '/hc-test-min-' . getmypid() . '.db';
		@unlink($min);
		$p = new \PDO('sqlite:' . $min);
		$p->exec('CREATE TABLE steps_record_table (row_id INTEGER PRIMARY KEY, start_time INTEGER, end_time INTEGER, count INTEGER)');
		$p->exec('INSERT INTO steps_record_table (start_time, end_time, count) VALUES (' . self::ms('2026-03-09 10:00') . ', ' . self::ms('2026-03-09 11:00') . ', 1234)');
		unset($p);
		$a = new Aggregator('UTC');
		HealthConnect::parseFile($min, $a, sys_get_temp_dir());
		$this->assertSame(1234, $a->days()['2026-03-09']['steps']);
		@unlink($min);
		$this->assertSame('2026-03-09 10:00:00 +0100', HealthConnect::appleDate(self::ms('2026-03-09 10:00'), 3600));
		$this->assertSame('2026-03-09 03:30:00 -0530', HealthConnect::appleDate(self::ms('2026-03-09 10:00'), -19800));
	}

	public function __destruct() {
		if (self::$db !== null) {
			@unlink(self::$db);
		}
	}
}
