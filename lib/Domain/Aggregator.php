<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/**
 * Collects single Apple Health records into one row per day. Pure (no Nextcloud), fed by HealthParser.
 *
 * - Every metric is first kept per day AND per source; finish() then takes, per day and metric, the most preferred
 *   source that has data (Sources::priority). Sums (steps, distance, kcal, floors) take per hour the source with the
 *   most and add the hours: no double counting of watch + phone, and a late watch sync does not hide the phone's hours.
 * - Sleep: a segment belongs to the night that ends on the wake-up day (segment start + 6 h, local time), overlapping
 *   segments of one stage are merged, only one source per night is used.
 * - Workouts: duplicates (same activity, start within 2 minutes) from several sources are collapsed.
 * - Blood pressure: systolic and diastolic records of one source with the same start form one reading (the export
 *   has them as top-level records and again inside the HKCorrelationTypeIdentifierBloodPressure correlation; both
 *   write the same pair). Blood glucose is stored in mg/dL (mmol/L × 18.0156). Per day the best source wins.
 * - The hypnogram of a night (sleep_seg) is the stage per minute of the chosen source, compressed into segments.
 */
final class Aggregator {
	/** HealthKit type => [column, mode]  mode: sum|avg|last */
	public const QUANTITY = [
		'HKQuantityTypeIdentifierStepCount' => ['steps', 'sum'],
		'HKQuantityTypeIdentifierDistanceWalkingRunning' => ['distance_m', 'sum'],
		'HKQuantityTypeIdentifierDistanceCycling' => ['cycling_m', 'sum'],
		'HKQuantityTypeIdentifierFlightsClimbed' => ['flights', 'sum'],
		'HKQuantityTypeIdentifierActiveEnergyBurned' => ['active_kcal', 'sum'],
		'HKQuantityTypeIdentifierRestingHeartRate' => ['resting_hr', 'avg'],
		'HKQuantityTypeIdentifierOxygenSaturation' => ['spo2', 'avg'],
		'HKQuantityTypeIdentifierHeartRateVariabilitySDNN' => ['hrv', 'avg'],
		'HKQuantityTypeIdentifierVO2Max' => ['vo2max', 'last'],
		'HKQuantityTypeIdentifierBodyMass' => ['weight', 'last'],
		'HKQuantityTypeIdentifierBodyMassIndex' => ['bmi', 'last'],
		'HKQuantityTypeIdentifierBodyFatPercentage' => ['bodyfat', 'last'],
		'HKQuantityTypeIdentifierHeartRate' => ['hr', 'hr'],
	];
	public const SLEEP = 'HKCategoryTypeIdentifierSleepAnalysis';
	public const BP_SYS = 'HKQuantityTypeIdentifierBloodPressureSystolic';
	public const BP_DIA = 'HKQuantityTypeIdentifierBloodPressureDiastolic';
	public const GLUCOSE = 'HKQuantityTypeIdentifierBloodGlucose';
	/** 1 mmol/L glucose = 18.0156 mg/dL (molar mass 180.156 g/mol) */
	public const MMOL_TO_MGDL = 18.0156;
	/** stage => one letter in the hypnogram, and its precedence when stages of one source overlap */
	public const SEG_CODE = ['awake' => 'a', 'deep' => 'd', 'rem' => 'r', 'core' => 'c', 'asleep' => 's'];
	private const SEG_PRIO = ['asleep' => 1, 'core' => 2, 'rem' => 3, 'deep' => 4, 'awake' => 5];
	private const STAGE = [
		'HKCategoryValueSleepAnalysisAsleepCore' => 'core',
		'HKCategoryValueSleepAnalysisAsleepDeep' => 'deep',
		'HKCategoryValueSleepAnalysisAsleepREM' => 'rem',
		'HKCategoryValueSleepAnalysisAsleepUnspecified' => 'asleep',
		'HKCategoryValueSleepAnalysisAsleep' => 'asleep',
		'HKCategoryValueSleepAnalysisAwake' => 'awake',
		'HKCategoryValueSleepAnalysisInBed' => 'inbed',
	];
	/** columns of a finished day row (besides day) */
	public const COLUMNS = ['steps', 'distance_m', 'cycling_m', 'flights', 'active_kcal', 'hr_min', 'hr_avg', 'hr_max', 'resting_hr',
		'spo2_avg', 'spo2_min', 'hrv', 'vo2max', 'weight', 'bmi', 'bodyfat', 'sleep_total', 'sleep_deep', 'sleep_rem', 'sleep_core',
		'sleep_awake', 'sleep_start', 'sleep_end', 'src', 'bp_sys', 'bp_dia', 'bp_n', 'glucose_avg', 'glucose_min', 'glucose_max', 'sleep_inbed', 'sleep_seg'];

	private \DateTimeZone $tz;
	/** @var array<string,string> "YYYY-MM-DD HH|+0100" => local day */
	private array $dayCache = [];
	/** @var array<string,array<string,array<string,array>>> day => col => source => acc */
	private array $q = [];
	/** @var array<string,array<string,array<string,list<int>>>> day => source => stage => flat [s,e,s,e,...] */
	private array $sleep = [];
	/** @var array<string,array<string,array<string,array>>> day => source => start string => [sys, dia, ts] */
	private array $bp = [];
	/** @var array<string,array<string,array<string,array{0:int,1:float,2:?string}>>> day => source => start => [ts, mg/dL, context] */
	private array $glu = [];
	/** @var list<array> */
	private array $workouts = [];
	public int $records = 0;
	public int $used = 0;
	public ?string $exportDate = null;

	public function __construct(string $timezone = 'Europe/Berlin') {
		try {
			$this->tz = new \DateTimeZone($timezone);
		} catch (\Throwable) {
			$this->tz = new \DateTimeZone('Europe/Berlin');
		}
	}

	/** "2026-11-18 23:41:00 +0100" => unix seconds (null when unparsable) */
	public static function ts(string $s): ?int {
		$d = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s O', $s);
		return $d === false ? null : $d->getTimestamp();
	}

	/** local calendar day of an Apple timestamp string; cached per hour+offset (millions of records) */
	public function day(string $s): ?string {
		if (strlen($s) < 25) {
			return null;
		}
		$key = substr($s, 0, 13) . substr($s, 19);
		if (isset($this->dayCache[$key])) {
			return $this->dayCache[$key];
		}
		$d = \DateTimeImmutable::createFromFormat('Y-m-d H O', substr($s, 0, 13) . substr($s, 19));
		if ($d === false) {
			return null;
		}
		return $this->dayCache[$key] = $d->setTimezone($this->tz)->format('Y-m-d');
	}

	public function dayOfTs(int $ts): string {
		return (new \DateTimeImmutable('@' . $ts))->setTimezone($this->tz)->format('Y-m-d');
	}

	public static function wanted(string $type): bool {
		return isset(self::QUANTITY[$type]) || $type === self::SLEEP || $type === self::BP_SYS || $type === self::BP_DIA || $type === self::GLUCOSE;
	}

	/** glucose value in mg/dL; Apple writes mmol/L as "mmol<180.15588000005408>/L". Without a unit: < 35 means mmol/L */
	public static function glucoseMgdl(float $v, string $unit): ?float {
		$u = strtolower(trim($unit));
		if (str_starts_with($u, 'mmol')) {
			$v *= self::MMOL_TO_MGDL;
		} elseif ($u === '' && $v < 35) {
			$v *= self::MMOL_TO_MGDL;
		} elseif ($u !== '' && !str_starts_with($u, 'mg')) {
			return null;
		}
		return ($v < 20 || $v > 600) ? null : round($v, 1);
	}

	public static function mgdlToMmol(float $mg): float {
		return round($mg / self::MMOL_TO_MGDL, 1);
	}

	private function vitalRecord(string $type, string $source, string $unit, string $start, string $value, ?string $context): void {
		$day = $this->day($start);
		$ts = self::ts($start);
		if ($day === null || $ts === null) {
			return;
		}
		$v = (float)$value;
		if ($type === self::GLUCOSE) {
			$mg = self::glucoseMgdl($v, $unit);
			if ($mg !== null) {
				$this->used++;
				$this->glu[$day][$source][$start] = [$ts, $mg, in_array($context, Vitals::GLUCOSE_CONTEXTS, true) ? $context : null];
			}
			return;
		}
		if (strtolower($unit) === 'kpa') {
			$v *= 7.50062;
		}
		$isSys = $type === self::BP_SYS;
		if ($isSys ? ($v < 60 || $v > 260) : ($v < 30 || $v > 160)) {
			return;
		}
		$this->used++;
		$a = &$this->bp[$day][$source][$start];
		$a ??= [null, null, $ts];
		$a[$isSys ? 0 : 1] = round($v, 1);
		unset($a);
	}

	/** one <Record>: attributes as strings */
	/** @param ?string $context glucose only: fasting|before_meal|after_meal|random */
	public function record(string $type, string $source, string $unit, string $start, string $end, string $value, ?string $context = null): void {
		$this->records++;
		if ($type === self::SLEEP) {
			$this->sleepRecord($source, $start, $end, $value);
			return;
		}
		if (($type === self::BP_SYS || $type === self::BP_DIA || $type === self::GLUCOSE) && is_numeric($value)) {
			$this->vitalRecord($type, $source, $unit, $start, $value, $context);
			return;
		}
		if (!isset(self::QUANTITY[$type]) || !is_numeric($value)) {
			return;
		}
		$day = $this->day($start);
		if ($day === null) {
			return;
		}
		[$col, $mode] = self::QUANTITY[$type];
		$v = self::normalize($col, (float)$value, $unit);
		if ($v === null) {
			return;
		}
		$this->used++;
		$a = &$this->q[$day][$col][$source];
		if ($a === null) {
			$a = match ($mode) {
				'sum' => [0.0, []],
				'avg' => [0.0, 0, INF],
				'last' => ['', 0.0],
				default => [INF, -INF, 0.0, 0],
			};
		}
		switch ($mode) {
			case 'sum':
				$a[0] += $v;
				$h = substr($start, 11, 2);
				$a[1][$h] = ($a[1][$h] ?? 0.0) + $v;
				break;
			case 'avg':
				$a[0] += $v;
				$a[1]++;
				$a[2] = min($a[2], $v);
				break;
			case 'last':
				if ($start >= $a[0]) {
					$a = [$start, $v];
				}
				break;
			default: // heart rate
				$a[0] = min($a[0], $v);
				$a[1] = max($a[1], $v);
				$a[2] += $v;
				$a[3]++;
		}
		unset($a);
	}

	/** units to the stored unit: metres, kcal, kg, fraction 0..1 */
	public static function normalize(string $col, float $v, string $unit): ?float {
		$u = strtolower($unit);
		switch ($col) {
			case 'distance_m':
			case 'cycling_m':
				return match ($u) {
					'km' => $v * 1000, 'm' => $v, 'mi' => $v * 1609.344, 'cm' => $v / 100, 'ft' => $v * 0.3048, default => $v * 1000,
				};
			case 'active_kcal':
				return $u === 'kj' ? $v / 4.184 : ($u === 'cal' ? $v / 1000 : $v);
			case 'weight':
				$kg = match ($u) { 'lb', 'lbs' => $v * 0.45359237, 'g' => $v / 1000, 'st' => $v * 6.35029318, default => $v };
				return ($kg <= 20 || $kg > 300) ? null : $kg; // scales send 0 or junk now and then
			case 'bmi':
				return ($v < 10 || $v > 80) ? null : $v;
			case 'spo2':
			case 'bodyfat':
				$f = $v > 1.0 ? $v / 100 : $v;
				return ($f <= 0 || $f > 1) ? null : $f;
			case 'hr':
			case 'resting_hr':
				return ($v < 20 || $v > 250) ? null : $v;
			default:
				return $v;
		}
	}

	private function sleepRecord(string $source, string $start, string $end, string $value): void {
		$stage = self::STAGE[$value] ?? null;
		if ($stage === null) {
			return; // InBed and unknown values are ignored
		}
		$s = self::ts($start);
		$e = self::ts($end);
		if ($s === null || $e === null || $e <= $s || $e - $s > 24 * 3600) {
			return;
		}
		$this->used++;
		$night = $this->dayOfTs($s + 6 * 3600);
		$this->sleep[$night][$source][$stage][] = $s;
		$this->sleep[$night][$source][$stage][] = $e;
	}

	/**
	 * @param array{activity:string,source:string,start:string,end:string,duration_min:?float,distance_m:?float,kcal:?float,hr_avg:?float} $w
	 */
	public function workout(array $w): void {
		$s = self::ts($w['start']);
		$e = self::ts($w['end']);
		if ($s === null || $e === null) {
			return;
		}
		$this->workouts[] = [
			'activity' => $w['activity'],
			'source' => $w['source'],
			'start_ts' => $s,
			'end_ts' => max($s, $e),
			'duration_min' => $w['duration_min'] ?? round(($e - $s) / 60, 1),
			'distance_m' => $w['distance_m'],
			'kcal' => $w['kcal'],
			'hr_avg' => $w['hr_avg'],
		];
	}

	/** merged length in seconds of flat [s,e,s,e...] intervals, plus earliest start / latest end */
	public static function union(array $flat): array {
		$iv = [];
		for ($i = 0, $n = count($flat); $i + 1 < $n; $i += 2) {
			$iv[] = [$flat[$i], $flat[$i + 1]];
		}
		if ($iv === []) {
			return [0, null, null];
		}
		usort($iv, fn ($a, $b) => $a[0] <=> $b[0]);
		$total = 0;
		[$cs, $ce] = $iv[0];
		$first = $cs;
		$last = $ce;
		foreach ($iv as [$s, $e]) {
			if ($s > $ce) {
				$total += $ce - $cs;
				[$cs, $ce] = [$s, $e];
			} else {
				$ce = max($ce, $e);
			}
			$last = max($last, $e);
		}
		$total += $ce - $cs;
		return [$total, $first, $last];
	}

	private static function best(array $bySource): ?string {
		$best = null;
		$bp = PHP_INT_MAX;
		foreach ($bySource as $src => $_) {
			$p = Sources::priority((string)$src);
			if ($p < $bp || ($p === $bp && strcmp((string)$src, (string)$best) < 0)) {
				$bp = $p;
				$best = (string)$src;
			}
		}
		return $best;
	}

	/** @return array<string,array<string,mixed>> day => row (all COLUMNS, null when missing), sorted by day */
	public function days(): array {
		$out = [];
		foreach ($this->q as $day => $cols) {
			$row = array_fill_keys(self::COLUMNS, null);
			$srcCount = [];
			foreach ($cols as $col => $bySource) {
				$src = self::best($bySource);
				$a = $bySource[$src];
				$srcCount[$src] = ($srcCount[$src] ?? 0) + 1;
				$mode = self::modeOf($col);
				if ($mode === 'sum') {
					// per hour the source with the most, summed over the day: no watch+phone double count, and when the
					// watch has not synced the rest of the day yet the phone's hours still count
					$hours = [];
					foreach ($bySource as $b) {
						foreach ($b[1] as $h => $v) {
							$hours[$h] = max($hours[$h] ?? 0.0, $v);
						}
					}
					$row[$col] = (int)round(array_sum($hours));
				} elseif ($mode === 'avg') {
					if ($col === 'spo2') {
						$row['spo2_avg'] = round($a[0] / $a[1], 4);
						$row['spo2_min'] = round($a[2], 4);
					} else {
						$row[$col] = round($a[0] / $a[1], 1);
					}
				} elseif ($mode === 'last') {
					$row[$col] = round($a[1], $col === 'bodyfat' ? 4 : 2);
				} else {
					$row['hr_min'] = (int)round($a[0]);
					$row['hr_max'] = (int)round($a[1]);
					$row['hr_avg'] = (int)round($a[2] / $a[3]);
				}
			}
			arsort($srcCount);
			$row['src'] = (string)array_key_first($srcCount);
			$out[$day] = $row;
		}
		foreach ($this->sleep as $night => $bySource) {
			// prefer the best source that has real sleep (not only awake or in-bed segments)
			$cands = array_filter($bySource, fn ($st) => count(array_diff(array_keys($st), ['awake', 'inbed'])) > 0);
			if ($cands === []) {
				continue;
			}
			$st = $bySource[self::best($cands)];
			$asleep = array_merge($st['core'] ?? [], $st['deep'] ?? [], $st['rem'] ?? [], $st['asleep'] ?? []);
			[$total, $first, $last] = self::union($asleep);
			if ($total < 30 * 60) {
				continue; // naps and fragments are not a night
			}
			$row = $out[$night] ?? array_fill_keys(self::COLUMNS, null);
			$row['sleep_total'] = intdiv($total, 60);
			$row['sleep_deep'] = isset($st['deep']) ? intdiv(self::union($st['deep'])[0], 60) : null;
			$row['sleep_rem'] = isset($st['rem']) ? intdiv(self::union($st['rem'])[0], 60) : null;
			$row['sleep_core'] = isset($st['core']) ? intdiv(self::union($st['core'])[0], 60) : null;
			$row['sleep_awake'] = isset($st['awake']) ? intdiv(self::union($st['awake'])[0], 60) : 0;
			$row['sleep_start'] = $first;
			$row['sleep_end'] = $last;
			$row['sleep_inbed'] = isset($st['inbed']) ? intdiv(self::union($st['inbed'])[0], 60) : null;
			$row['sleep_seg'] = self::hypnogram($st, $first, $last);
			if ($row['src'] === null) {
				$row['src'] = (string)self::best($cands);
			}
			$out[$night] = $row;
		}
		foreach ($this->bp as $day => $bySource) {
			$readings = $this->bpReadings($bySource);
			if ($readings === []) {
				continue;
			}
			$row = $out[$day] ?? array_fill_keys(self::COLUMNS, null);
			$row['bp_sys'] = round(array_sum(array_column($readings, 'sys')) / count($readings), 1);
			$row['bp_dia'] = round(array_sum(array_column($readings, 'dia')) / count($readings), 1);
			$row['bp_n'] = count($readings);
			$row['src'] ??= $readings[0]['source'];
			$out[$day] = $row;
		}
		foreach ($this->glu as $day => $bySource) {
			$src = (string)self::best($bySource);
			$vals = array_column($bySource[$src], 1);
			$row = $out[$day] ?? array_fill_keys(self::COLUMNS, null);
			$row['glucose_avg'] = round(array_sum($vals) / count($vals), 1);
			$row['glucose_min'] = round(min($vals), 1);
			$row['glucose_max'] = round(max($vals), 1);
			$row['src'] ??= $src;
			$out[$day] = $row;
		}
		ksort($out);
		return $out;
	}

	/** complete systolic/diastolic pairs of the best source of one day, oldest first */
	private function bpReadings(array $bySource): array {
		$complete = [];
		foreach ($bySource as $src => $pairs) {
			foreach ($pairs as $p) {
				if ($p[0] !== null && $p[1] !== null && $p[0] > $p[1]) {
					$complete[(string)$src][] = ['ts' => $p[2], 'sys' => $p[0], 'dia' => $p[1], 'source' => (string)$src];
				}
			}
		}
		if ($complete === []) {
			return [];
		}
		$list = $complete[(string)self::best($complete)];
		usort($list, fn ($a, $b) => $a['ts'] <=> $b['ts']);
		return $list;
	}

	/**
	 * Single blood pressure and glucose measurements (best source per day), for hc_measure.
	 * @return list<array{kind:string,day:string,ts:int,sys:?float,dia:?float,value:?float,context:?string,source:string,mkey:string}>
	 */
	public function measurements(): array {
		$out = [];
		foreach ($this->bp as $day => $bySource) {
			foreach ($this->bpReadings($bySource) as $r) {
				$out[] = ['kind' => 'bp', 'day' => (string)$day, 'ts' => $r['ts'], 'sys' => $r['sys'], 'dia' => $r['dia'], 'value' => null, 'context' => null, 'source' => $r['source']];
			}
		}
		foreach ($this->glu as $day => $bySource) {
			$src = (string)self::best($bySource);
			foreach ($bySource[$src] as [$ts, $mg, $ctx]) {
				$out[] = ['kind' => 'glucose', 'day' => (string)$day, 'ts' => $ts, 'sys' => null, 'dia' => null, 'value' => $mg, 'context' => $ctx, 'source' => $src];
			}
		}
		usort($out, fn ($a, $b) => [$a['ts'], $a['kind']] <=> [$b['ts'], $b['kind']]);
		foreach ($out as &$m) {
			$m['mkey'] = self::measureKey($m['kind'], $m['ts'], $m['source']);
		}
		unset($m);
		return $out;
	}

	public static function measureKey(string $kind, int $ts, string $source): string {
		return sha1($kind . '|' . $ts . '|' . $source);
	}

	/**
	 * Stage per minute of one night (one source), compressed into segments: {"t0":<unix start>,"seg":[[offset_min,
	 * length_min,"d"],...]} with a=awake, d=deep, r=rem, c=core/light, s=asleep (no stage). Awake time more than an hour
	 * before falling asleep or after waking up is cut off. Returns null without stages.
	 */
	public static function hypnogram(array $stages, ?int $first, ?int $last): ?string {
		if ($first === null || $last === null || $last <= $first) {
			return null;
		}
		$t0 = $first;
		$t1 = $last;
		foreach ($stages['awake'] ?? [] as $i => $ts) {
			if ($i % 2 === 0 && $ts >= $first - 3600 && $ts < $t0) {
				$t0 = $ts;
			} elseif ($i % 2 === 1 && $ts <= $last + 3600 && $ts > $t1) {
				$t1 = $ts;
			}
		}
		$t0 -= $t0 % 60;
		$n = min(24 * 60, (int)ceil(($t1 - $t0) / 60));
		$min = array_fill(0, $n, 0);
		$code = [0 => ''];
		foreach (self::SEG_PRIO as $stage => $prio) {
			$code[$prio] = self::SEG_CODE[$stage];
			$flat = $stages[$stage] ?? [];
			for ($i = 0, $c = count($flat); $i + 1 < $c; $i += 2) {
				$a = max(0, intdiv($flat[$i] - $t0, 60));
				$b = min($n, (int)ceil(($flat[$i + 1] - $t0) / 60));
				for ($m = $a; $m < $b; $m++) {
					if ($prio > $min[$m]) {
						$min[$m] = $prio;
					}
				}
			}
		}
		$seg = [];
		$start = 0;
		for ($m = 1; $m <= $n; $m++) {
			if ($m === $n || $min[$m] !== $min[$start]) {
				if ($min[$start] > 0) {
					$seg[] = [$start, $m - $start, $code[$min[$start]]];
				}
				$start = $m;
			}
		}
		return $seg === [] ? null : (string)json_encode(['t0' => $t0, 'seg' => $seg]);
	}

	private static function modeOf(string $col): string {
		foreach (self::QUANTITY as [$c, $m]) {
			if ($c === $col) {
				return $m;
			}
		}
		return 'sum';
	}

	/** @return list<array> workouts sorted by start, duplicates of several sources collapsed; key = stable id */
	public function workouts(): array {
		$ws = $this->workouts;
		usort($ws, fn ($a, $b) => [$a['start_ts'], Sources::priority($a['source'])] <=> [$b['start_ts'], Sources::priority($b['source'])]);
		$out = [];
		foreach ($ws as $w) {
			$dup = false;
			foreach (array_slice($out, -4, 4, true) as $i => $o) {
				if ($o['activity'] === $w['activity'] && abs($o['start_ts'] - $w['start_ts']) <= 120) {
					$dup = true;
					if (Sources::priority($w['source']) < Sources::priority($o['source'])) {
						$out[$i] = $w;
					}
				}
			}
			if (!$dup) {
				$out[] = $w;
			}
		}
		foreach ($out as &$w) {
			$w['wkey'] = sha1($w['source'] . '|' . $w['start_ts'] . '|' . $w['activity']);
			$w['day'] = $this->dayOfTs($w['start_ts']);
		}
		unset($w);
		return array_values($out);
	}
}
