<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/**
 * Reads the Android Health Connect export (Settings → Health Connect → Export data, Android 14+): a zip ("Health
 * Connect.zip") with one SQLite database (health_connect_export.db). The tables and columns are those of the Health
 * Connect platform module (AOSP packages/modules/HealthFitness, storage/datatypehelpers):
 *
 *  - every record table: row_id, uuid, app_info_id → application_info_table(row_id, app_name, package_name),
 *    device_info_id → device_info_table(row_id, manufacturer, model, device_type)
 *  - interval records: start_time, end_time (epoch milliseconds), start_zone_offset, end_zone_offset (seconds)
 *  - instant records: time (epoch milliseconds), zone_offset (seconds)
 *  - values in the platform base units: energy in calories (not kcal), weight in grams, distance in metres,
 *    blood glucose `level` in mmol/L, percentages 0–100, blood pressure in mmHg
 *  - series and stages in child tables joined by parent_key → row_id: heart_rate_record_series_table
 *    (beats_per_minute, epoch_millis), sleep_stages_table (stage_start_time, stage_end_time, stage_type)
 *
 * The reader checks every table and column before using it (PRAGMA table_info), so a missing table or an older
 * export with fewer columns is skipped instead of failing. Rows are streamed into the same Aggregator as the Apple
 * export, so source preference, per-hour sums and sleep nights work the same way. Needs pdo_sqlite.
 */
final class HealthConnect {
	public const DB_NAME = 'health_connect_export.db';
	public const SQLITE_MAGIC = "SQLite format 3\0";

	/** table => [value column, HealthKit type, unit, scale, instant] */
	public const MAP = [
		'steps_record_table' => ['count', 'HKQuantityTypeIdentifierStepCount', 'count', 1.0, false],
		'distance_record_table' => ['distance', 'HKQuantityTypeIdentifierDistanceWalkingRunning', 'm', 1.0, false],
		'active_calories_burned_record_table' => ['energy', 'HKQuantityTypeIdentifierActiveEnergyBurned', 'kcal', 0.001, false],
		'floors_climbed_record_table' => ['floors', 'HKQuantityTypeIdentifierFlightsClimbed', 'count', 1.0, false],
		'resting_heart_rate_record_table' => ['beats_per_minute', 'HKQuantityTypeIdentifierRestingHeartRate', 'count/min', 1.0, true],
		'oxygen_saturation_record_table' => ['percentage', 'HKQuantityTypeIdentifierOxygenSaturation', '%', 1.0, true],
		'heart_rate_variability_rmssd_record_table' => ['heart_rate_variability_millis', 'HKQuantityTypeIdentifierHeartRateVariabilitySDNN', 'ms', 1.0, true],
		'vo2_max_record_table' => ['vo2_milliliters_per_minute_kilogram', 'HKQuantityTypeIdentifierVO2Max', 'mL/min·kg', 1.0, true],
		'weight_record_table' => ['weight', 'HKQuantityTypeIdentifierBodyMass', 'g', 1.0, true],
		'body_fat_record_table' => ['percentage', 'HKQuantityTypeIdentifierBodyFatPercentage', '%', 1.0, true],
		'blood_glucose_record_table' => ['level', 'HKQuantityTypeIdentifierBloodGlucose', 'mmol/L', 1.0, true],
	];
	/** SleepSessionRecord.StageType => HealthKit sleep value (0 unknown is skipped) */
	public const STAGES = [1 => 'Awake', 2 => 'AsleepUnspecified', 3 => 'Awake', 4 => 'AsleepCore', 5 => 'AsleepDeep', 6 => 'AsleepREM', 7 => 'Awake'];
	/** ExerciseSessionRecord.EXERCISE_TYPE_* (androidx / platform ExerciseSessionType values) => activity name used by the app */
	public const EXERCISE = [8 => 'Cycling', 9 => 'Cycling', 37 => 'Hiking', 56 => 'Running', 57 => 'Running', 70 => 'TraditionalStrengthTraining',
		81 => 'TraditionalStrengthTraining', 73 => 'Swimming', 74 => 'Swimming', 79 => 'Walking', 83 => 'Yoga', 48 => 'Pilates', 53 => 'Rowing', 54 => 'Rowing',
		25 => 'Elliptical', 36 => 'HighIntensityIntervalTraining', 0 => 'Other'];
	/** BloodGlucoseRecord.RelationToMealType */
	public const MEAL = [1 => 'random', 2 => 'fasting', 3 => 'before_meal', 4 => 'after_meal'];
	/** Device types counted as wearables (watch, ring, fitness band, chest strap) */
	private const WEARABLE = [1, 4, 6, 7];

	private \PDO $db;
	private array $apps = [];
	private array $devices = [];
	/** @var array<string,list<string>> */
	private array $columns = [];
	public array $stats = [];

	public static function isSqlite(string $path): bool {
		$h = @fopen($path, 'rb');
		if ($h === false) {
			return false;
		}
		$head = (string)fread($h, 16);
		fclose($h);
		return $head === self::SQLITE_MAGIC;
	}

	/** the database inside a Health Connect zip (health_connect_export.db, else the first *.db) */
	public static function dbEntry(string $zipPath): ?string {
		$z = new \ZipArchive();
		if ($z->open($zipPath, \ZipArchive::RDONLY) !== true) {
			return null;
		}
		$found = null;
		for ($i = 0; $i < $z->numFiles; $i++) {
			$n = (string)$z->getNameIndex($i);
			if (str_contains($n, '__MACOSX') || !str_ends_with(strtolower($n), '.db')) {
				continue;
			}
			if (strtolower(basename($n)) === self::DB_NAME) {
				$found = $n;
				break;
			}
			$found ??= $n;
		}
		$z->close();
		return $found;
	}

	/** copies the database out of the zip into $target (SQLite cannot read from inside a zip) */
	public static function extract(string $zipPath, string $entry, string $target): void {
		$in = @fopen('zip://' . $zipPath . '#' . $entry, 'rb');
		$out = @fopen($target, 'wb');
		if ($in === false || $out === false) {
			throw new \RuntimeException('cannot_open');
		}
		stream_copy_to_stream($in, $out);
		fclose($in);
		fclose($out);
		if (!self::isSqlite($target)) {
			throw new \RuntimeException('not_health_connect');
		}
	}

	public function __construct(string $dbPath) {
		if (!class_exists(\PDO::class) || !in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
			throw new \RuntimeException('no_sqlite');
		}
		if (!self::isSqlite($dbPath)) {
			throw new \RuntimeException('not_health_connect');
		}
		$opts = [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION];
		// read-only: PHP 8.4+ names the constants Pdo\Sqlite::*, older versions PDO::SQLITE_*
		if (defined('Pdo\\Sqlite::ATTR_OPEN_FLAGS')) {
			$opts[constant('Pdo\\Sqlite::ATTR_OPEN_FLAGS')] = constant('Pdo\\Sqlite::OPEN_READONLY');
		} elseif (defined('PDO::SQLITE_ATTR_OPEN_FLAGS')) {
			$opts[constant('PDO::SQLITE_ATTR_OPEN_FLAGS')] = constant('PDO::SQLITE_OPEN_READONLY');
		}
		$this->db = new \PDO('sqlite:' . $dbPath, null, null, $opts);
		$tables = $this->db->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(\PDO::FETCH_COLUMN);
		foreach ($tables as $t) {
			$t = (string)$t;
			if (preg_match('/^[a-z0-9_]+$/i', $t)) {
				$this->columns[$t] = array_map(fn ($c) => (string)$c['name'], $this->db->query('PRAGMA table_info(' . $t . ')')->fetchAll(\PDO::FETCH_ASSOC));
			}
		}
		if (!isset($this->columns['steps_record_table']) && !isset($this->columns['heart_rate_record_table']) && !isset($this->columns['sleep_session_record_table'])) {
			throw new \RuntimeException('not_health_connect');
		}
		if ($this->has('application_info_table', ['row_id'])) {
			$name = $this->has('application_info_table', ['app_name']) ? 'app_name' : ($this->has('application_info_table', ['package_name']) ? 'package_name' : null);
			if ($name !== null) {
				foreach ($this->db->query('SELECT row_id, ' . $name . ' AS n FROM application_info_table') as $r) {
					$this->apps[(int)$r['row_id']] = trim((string)$r['n']);
				}
			}
		}
		if ($this->has('device_info_table', ['row_id'])) {
			$sel = array_intersect(['manufacturer', 'model', 'device_type'], $this->columns['device_info_table']);
			foreach ($this->db->query('SELECT row_id' . ($sel ? ', ' . implode(', ', $sel) : '') . ' FROM device_info_table') as $r) {
				$this->devices[(int)$r['row_id']] = $r;
			}
		}
	}

	private function has(string $table, array $cols): bool {
		return isset($this->columns[$table]) && array_diff($cols, $this->columns[$table]) === [];
	}

	/** "Samsung Health · Galaxy Watch6" (a wearable gets "Watch" so Sources::priority prefers it over the phone) */
	public function source(?int $app, ?int $device): string {
		$name = $app === null ? '' : ($this->apps[$app] ?? '');
		$d = $device === null ? null : ($this->devices[$device] ?? null);
		$parts = [$name !== '' ? $name : 'Health Connect'];
		if ($d !== null) {
			$model = trim((string)($d['model'] ?? ''));
			$type = isset($d['device_type']) ? (int)$d['device_type'] : 0;
			if (in_array($type, self::WEARABLE, true)) {
				$parts[] = ($model !== '' ? $model : 'Watch') . (stripos($model, 'watch') === false ? ' Watch' : '');
			} elseif ($type === 2) {
				$parts[] = ($model !== '' ? $model : 'Android') . ' Phone';
			} elseif ($model !== '') {
				$parts[] = $model;
			}
		}
		return mb_substr(implode(' · ', $parts), 0, 64);
	}

	/** epoch milliseconds + zone offset (seconds) => Apple export date string "2026-11-18 23:41:00 +0100" */
	public static function appleDate(int $ms, ?int $offset): string {
		$off = $offset ?? 0;
		$sign = $off < 0 ? '-' : '+';
		$a = abs($off);
		$tz = new \DateTimeZone(sprintf('%s%02d%02d', $sign, intdiv($a, 3600), intdiv($a % 3600, 60)));
		return (new \DateTimeImmutable('@' . intdiv($ms, 1000)))->setTimezone($tz)->format('Y-m-d H:i:s O');
	}

	private function meta(string $table): string {
		$c = [];
		$c[] = $this->has($table, ['app_info_id']) ? 'app_info_id' : 'NULL AS app_info_id';
		$c[] = $this->has($table, ['device_info_id']) ? 'device_info_id' : 'NULL AS device_info_id';
		return implode(', ', $c);
	}

	private function src(array $r): string {
		return $this->source($r['app_info_id'] === null ? null : (int)$r['app_info_id'], $r['device_info_id'] === null ? null : (int)$r['device_info_id']);
	}

	public function parse(Aggregator $agg): void {
		foreach (self::MAP as $table => [$col, $type, $unit, $scale, $instant]) {
			$timeCols = $instant ? ['time'] : ['start_time', 'end_time'];
			if (!$this->has($table, array_merge([$col], $timeCols))) {
				continue;
			}
			$extra = $table === 'blood_glucose_record_table' && $this->has($table, ['relation_to_meal']) ? ', relation_to_meal' : ', NULL AS relation_to_meal';
			$zone = $instant ? ($this->has($table, ['zone_offset']) ? 'zone_offset' : 'NULL AS zone_offset')
				: (($this->has($table, ['start_zone_offset']) ? 'start_zone_offset' : 'NULL AS start_zone_offset') . ', ' . ($this->has($table, ['end_zone_offset']) ? 'end_zone_offset' : 'NULL AS end_zone_offset'));
			$sql = 'SELECT ' . $col . ' AS v, ' . implode(', ', $timeCols) . ', ' . $zone . ', ' . $this->meta($table) . $extra . ' FROM ' . $table;
			$n = 0;
			foreach ($this->db->query($sql, \PDO::FETCH_ASSOC) as $r) {
				if ($r['v'] === null) {
					continue;
				}
				$n++;
				if ($instant) {
					$s = self::appleDate((int)$r['time'], $r['zone_offset'] === null ? null : (int)$r['zone_offset']);
					$e = $s;
				} else {
					$s = self::appleDate((int)$r['start_time'], $r['start_zone_offset'] === null ? null : (int)$r['start_zone_offset']);
					$e = self::appleDate((int)$r['end_time'], $r['end_zone_offset'] === null ? null : (int)$r['end_zone_offset']);
				}
				$ctx = $r['relation_to_meal'] === null ? null : (self::MEAL[(int)$r['relation_to_meal']] ?? null);
				$agg->record($type, $this->src($r), $unit, $s, $e, (string)((float)$r['v'] * $scale), $ctx);
			}
			$this->stats[$table] = $n;
		}
		$this->bloodPressure($agg);
		$this->heartRate($agg);
		$this->sleep($agg);
		$this->exercise($agg);
	}

	private function bloodPressure(Aggregator $agg): void {
		$t = 'blood_pressure_record_table';
		if (!$this->has($t, ['systolic', 'diastolic', 'time'])) {
			return;
		}
		$zone = $this->has($t, ['zone_offset']) ? 'zone_offset' : 'NULL AS zone_offset';
		$n = 0;
		foreach ($this->db->query('SELECT systolic, diastolic, time, ' . $zone . ', ' . $this->meta($t) . ' FROM ' . $t, \PDO::FETCH_ASSOC) as $r) {
			$s = self::appleDate((int)$r['time'], $r['zone_offset'] === null ? null : (int)$r['zone_offset']);
			$src = $this->src($r);
			$agg->record(Aggregator::BP_SYS, $src, 'mmHg', $s, $s, (string)(float)$r['systolic']);
			$agg->record(Aggregator::BP_DIA, $src, 'mmHg', $s, $s, (string)(float)$r['diastolic']);
			$n++;
		}
		$this->stats[$t] = $n;
	}

	private function heartRate(Aggregator $agg): void {
		$p = 'heart_rate_record_table';
		$c = 'heart_rate_record_series_table';
		$key = $this->parentKey($c);
		if ($key === null || !$this->has($p, ['row_id']) || !$this->has($c, ['beats_per_minute', 'epoch_millis'])) {
			return;
		}
		$zone = $this->has($p, ['start_zone_offset']) ? 'p.start_zone_offset' : 'NULL';
		$app = $this->has($p, ['app_info_id']) ? 'p.app_info_id' : 'NULL';
		$dev = $this->has($p, ['device_info_id']) ? 'p.device_info_id' : 'NULL';
		$sql = 'SELECT c.beats_per_minute AS v, c.epoch_millis AS t, ' . $zone . ' AS z, ' . $app . ' AS app_info_id, ' . $dev . ' AS device_info_id'
			. ' FROM ' . $c . ' c JOIN ' . $p . ' p ON p.row_id = c.' . $key;
		$n = 0;
		foreach ($this->db->query($sql, \PDO::FETCH_ASSOC) as $r) {
			$s = self::appleDate((int)$r['t'], $r['z'] === null ? null : (int)$r['z']);
			$agg->record('HKQuantityTypeIdentifierHeartRate', $this->src($r), 'count/min', $s, $s, (string)(float)$r['v']);
			$n++;
		}
		$this->stats[$c] = $n;
	}

	/** stages per session; a session without stages counts as one "asleep" block */
	private function sleep(Aggregator $agg): void {
		$p = 'sleep_session_record_table';
		if (!$this->has($p, ['row_id', 'start_time', 'end_time'])) {
			return;
		}
		$zone = $this->has($p, ['start_zone_offset']) ? 'start_zone_offset' : 'NULL AS start_zone_offset';
		$c = 'sleep_stages_table';
		$key = $this->parentKey($c);
		$hasStages = $key !== null && $this->has($c, ['stage_start_time', 'stage_end_time', 'stage_type']);
		$stmt = $hasStages ? $this->db->prepare('SELECT stage_start_time, stage_end_time, stage_type FROM ' . $c . ' WHERE ' . $key . ' = ?') : null;
		$n = 0;
		foreach ($this->db->query('SELECT row_id, start_time, end_time, ' . $zone . ', ' . $this->meta($p) . ' FROM ' . $p, \PDO::FETCH_ASSOC)->fetchAll() as $r) {
			$z = $r['start_zone_offset'] === null ? null : (int)$r['start_zone_offset'];
			$src = $this->src($r);
			$stages = [];
			if ($stmt !== null) {
				$stmt->execute([(int)$r['row_id']]);
				$stages = $stmt->fetchAll(\PDO::FETCH_ASSOC);
			}
			$n++;
			if ($stages === []) {
				$agg->record(Aggregator::SLEEP, $src, '', self::appleDate((int)$r['start_time'], $z), self::appleDate((int)$r['end_time'], $z), 'HKCategoryValueSleepAnalysisAsleepUnspecified');
				continue;
			}
			// the session itself is the time in bed
			$agg->record(Aggregator::SLEEP, $src, '', self::appleDate((int)$r['start_time'], $z), self::appleDate((int)$r['end_time'], $z), 'HKCategoryValueSleepAnalysisInBed');
			foreach ($stages as $st) {
				$v = self::STAGES[(int)$st['stage_type']] ?? null;
				if ($v !== null) {
					$agg->record(Aggregator::SLEEP, $src, '', self::appleDate((int)$st['stage_start_time'], $z), self::appleDate((int)$st['stage_end_time'], $z), 'HKCategoryValueSleepAnalysis' . $v);
				}
			}
		}
		$this->stats[$p] = $n;
	}

	private function exercise(Aggregator $agg): void {
		$t = 'exercise_session_record_table';
		if (!$this->has($t, ['start_time', 'end_time'])) {
			return;
		}
		$type = $this->has($t, ['exercise_type']) ? 'exercise_type' : 'NULL AS exercise_type';
		$title = $this->has($t, ['title']) ? 'title' : 'NULL AS title';
		$zone = $this->has($t, ['start_zone_offset']) ? 'start_zone_offset' : 'NULL AS start_zone_offset';
		$n = 0;
		foreach ($this->db->query('SELECT start_time, end_time, ' . $type . ', ' . $title . ', ' . $zone . ', ' . $this->meta($t) . ' FROM ' . $t, \PDO::FETCH_ASSOC) as $r) {
			$z = $r['start_zone_offset'] === null ? null : (int)$r['start_zone_offset'];
			$activity = self::EXERCISE[(int)$r['exercise_type']] ?? ($r['title'] !== null && trim((string)$r['title']) !== '' ? Ingest::activity((string)$r['title']) : 'Other');
			$agg->workout(['activity' => $activity, 'source' => $this->src($r), 'start' => self::appleDate((int)$r['start_time'], $z), 'end' => self::appleDate((int)$r['end_time'], $z),
				'duration_min' => round(((int)$r['end_time'] - (int)$r['start_time']) / 60000, 2), 'distance_m' => null, 'kcal' => null, 'hr_avg' => null]);
			$n++;
		}
		$this->stats[$t] = $n;
	}

	/** the column that links a child table to its parent record (parent_key in the platform schema) */
	private function parentKey(string $table): ?string {
		foreach ($this->columns[$table] ?? [] as $c) {
			if ($c === 'parent_key' || str_ends_with($c, 'parent_key')) {
				return $c;
			}
		}
		return null;
	}

	/**
	 * Convenience: parse a .db file or a zip containing one.
	 * @param string $tmpDir writable directory for the extracted database
	 */
	public static function parseFile(string $path, Aggregator $agg, string $tmpDir): array {
		$db = $path;
		$tmp = null;
		if (!self::isSqlite($path)) {
			$entry = self::dbEntry($path);
			if ($entry === null) {
				throw new \RuntimeException('not_health_connect');
			}
			$tmp = rtrim($tmpDir, '/') . '/hc-' . bin2hex(random_bytes(6)) . '.db';
			self::extract($path, $entry, $tmp);
			$db = $tmp;
		}
		try {
			$hc = new self($db);
			$hc->parse($agg);
			$stats = $hc->stats;
			unset($hc);
			return $stats;
		} finally {
			if ($tmp !== null && is_file($tmp)) {
				@unlink($tmp);
			}
		}
	}
}
