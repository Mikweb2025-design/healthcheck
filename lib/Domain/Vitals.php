<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/**
 * Blood pressure and blood glucose: last reading, 7/30-day averages, the personal normal range (own past), neutral
 * hints relative to that past, and clearly labelled general reference categories. Pure.
 *
 * The categories are the general office blood pressure classification of the ESC/ESH guidelines (2018, kept by
 * ESH 2023) and the commonly used fasting / after-meal glucose reference values. They are labels for orientation,
 * never a diagnosis: home and watch readings differ from office readings, and one reading says little.
 */
final class Vitals {
	/** ESC/ESH office classification, ordered */
	public const BP_CATEGORIES = ['optimal', 'normal', 'high_normal', 'grade1', 'grade2', 'grade3'];
	/** [category, systolic from, diastolic from] (the higher category of the two values counts) */
	public const BP_LIMITS = [['grade3', 180, 110], ['grade2', 160, 100], ['grade1', 140, 90], ['high_normal', 130, 85], ['normal', 120, 80]];
	public const GLUCOSE_CONTEXTS = ['fasting', 'before_meal', 'after_meal', 'random'];
	/** general reference values in mg/dL: fasting (and before a meal) and about 2 h after a meal */
	public const GLUCOSE_REF = ['fasting' => ['low' => 70, 'elevated' => 100, 'high' => 126], 'after_meal' => ['low' => 70, 'elevated' => 140, 'high' => 200]];
	public const BASELINE_DAYS = 90;

	public static function bpCategory(float $sys, float $dia): string {
		foreach (self::BP_LIMITS as [$cat, $s, $d]) {
			if ($sys >= $s || $dia >= $d) {
				return $cat;
			}
		}
		return 'optimal';
	}

	/** isolated systolic hypertension pattern (≥ 140 and < 90) as an extra label */
	public static function isolatedSystolic(float $sys, float $dia): bool {
		return $sys >= 140 && $dia < 90;
	}

	/** low / normal / elevated / high; null when no general reference fits (random reading in the normal range) */
	public static function glucoseCategory(float $mgdl, ?string $context): ?string {
		if ($mgdl < 70) {
			return 'low';
		}
		$ref = match ($context) {
			'fasting', 'before_meal' => self::GLUCOSE_REF['fasting'],
			'after_meal' => self::GLUCOSE_REF['after_meal'],
			default => null,
		};
		if ($ref === null) {
			return $mgdl >= 200 ? 'high' : null;
		}
		return $mgdl >= $ref['high'] ? 'high' : ($mgdl >= $ref['elevated'] ? 'elevated' : 'normal');
	}

	public static function toMmol(float $mgdl): float {
		return round($mgdl / Aggregator::MMOL_TO_MGDL, 1);
	}

	public static function toMgdl(float $mmol): float {
		return round($mmol * Aggregator::MMOL_TO_MGDL, 1);
	}

	/** user input with unit => mg/dL (null when implausible) */
	public static function parseGlucose(string $value, string $unit): ?float {
		$v = Ingest::number($value);
		if ($v === null) {
			return null;
		}
		return Aggregator::glucoseMgdl($v, $unit === 'mmol' || $unit === 'mmol/L' ? 'mmol/L' : 'mg/dL');
	}

	/** mean ± sd of the daily values in the BASELINE_DAYS days before the last 7 days */
	private static function normal(array $rows, string $col, string $day): ?array {
		$base = Insights::values(Insights::range($rows, Insights::addDays($day, -6 - self::BASELINE_DAYS), Insights::addDays($day, -7)), $col);
		if (count($base) < 5) {
			return null;
		}
		$m = array_sum($base) / count($base);
		$sd = sqrt(array_sum(array_map(fn ($v) => ($v - $m) ** 2, $base)) / (count($base) - 1));
		return ['mean' => round($m, 1), 'lo' => round($m - $sd, 1), 'hi' => round($m + $sd, 1), 'n' => count($base)];
	}

	private static function avgOver(array $rows, string $col, string $day, int $days): ?array {
		$v = Insights::values(Insights::range($rows, Insights::addDays($day, -($days - 1)), $day), $col);
		return $v === [] ? null : ['avg' => round(array_sum($v) / count($v), 1), 'days' => count($v)];
	}

	/**
	 * @param list<array> $measures single readings (Store::measures), oldest first
	 */
	public static function stats(array $rows, array $measures, string $today): array {
		$bp = array_values(array_filter($measures, fn ($m) => $m['kind'] === 'bp'));
		$gl = array_values(array_filter($measures, fn ($m) => $m['kind'] === 'glucose'));
		$out = ['bp' => ['has' => false], 'glucose' => ['has' => false]];
		$lastBpRow = Insights::latestWith($rows, ['bp_sys']);
		if ($lastBpRow !== null) {
			$day = $lastBpRow['day'];
			$last = $bp === [] ? null : $bp[count($bp) - 1];
			$s7 = self::avgOver($rows, 'bp_sys', $day, 7);
			$d7 = self::avgOver($rows, 'bp_dia', $day, 7);
			$s30 = self::avgOver($rows, 'bp_sys', $day, 30);
			$d30 = self::avgOver($rows, 'bp_dia', $day, 30);
			$out['bp'] = [
				'has' => true,
				'day' => $day,
				'age_days' => (int)round((strtotime($today . ' 12:00 UTC') - strtotime($day . ' 12:00 UTC')) / 86400),
				'last' => $last === null ? ['day' => $day, 'ts' => null, 'sys' => $lastBpRow['bp_sys'], 'dia' => $lastBpRow['bp_dia'], 'pulse' => null, 'manual' => false,
					'category' => self::bpCategory((float)$lastBpRow['bp_sys'], (float)$lastBpRow['bp_dia'])]
					: $last + ['category' => self::bpCategory((float)$last['sys'], (float)$last['dia'])],
				'avg7' => $s7 === null ? null : ['sys' => $s7['avg'], 'dia' => $d7['avg'] ?? null, 'days' => $s7['days'], 'category' => self::bpCategory($s7['avg'], (float)($d7['avg'] ?? 0))],
				'avg30' => $s30 === null ? null : ['sys' => $s30['avg'], 'dia' => $d30['avg'] ?? null, 'days' => $s30['days'], 'category' => self::bpCategory($s30['avg'], (float)($d30['avg'] ?? 0))],
				'normal' => ['sys' => self::normal($rows, 'bp_sys', $day), 'dia' => self::normal($rows, 'bp_dia', $day)],
				'count' => count($bp),
				'readings' => array_slice(array_reverse($bp), 0, 10),
			];
		}
		$lastGlRow = Insights::latestWith($rows, ['glucose_avg']);
		if ($lastGlRow !== null) {
			$day = $lastGlRow['day'];
			$last = $gl === [] ? null : $gl[count($gl) - 1];
			$a7 = self::avgOver($rows, 'glucose_avg', $day, 7);
			$a30 = self::avgOver($rows, 'glucose_avg', $day, 30);
			$r30 = Insights::range($rows, Insights::addDays($day, -29), $day);
			$mins = Insights::values($r30, 'glucose_min');
			$maxs = Insights::values($r30, 'glucose_max');
			$out['glucose'] = [
				'has' => true,
				'day' => $day,
				'age_days' => (int)round((strtotime($today . ' 12:00 UTC') - strtotime($day . ' 12:00 UTC')) / 86400),
				'last' => $last === null ? ['day' => $day, 'ts' => null, 'value' => $lastGlRow['glucose_avg'], 'context' => null, 'manual' => false, 'category' => self::glucoseCategory((float)$lastGlRow['glucose_avg'], null)]
					: $last + ['category' => self::glucoseCategory((float)$last['value'], $last['context'] ?? null)],
				'avg7' => $a7,
				'avg30' => $a30,
				'range30' => $mins === [] ? null : ['min' => round(min($mins), 1), 'max' => round(max($maxs), 1)],
				'normal' => self::normal($rows, 'glucose_avg', $day),
				'count' => count($gl),
				'readings' => array_slice(array_reverse($gl), 0, 10),
			];
		}
		$out['reference'] = ['bp' => self::BP_LIMITS, 'glucose' => self::GLUCOSE_REF, 'source_bp' => 'ESC/ESH 2018 (ESH 2023)'];
		return $out;
	}

	/**
	 * Neutral hints relative to the own past (never a diagnosis): the last 7 days of blood pressure clearly above the
	 * own normal (systolic +10 or diastolic +6 mmHg against the mean of the 90 days before), or glucose 15 % above it.
	 * @return list<array{key:string,level:string,day:string,params:array}>
	 */
	public static function hints(array $rows, string $day): array {
		$out = [];
		$last = Insights::latestWith($rows, ['bp_sys'], $day);
		if ($last !== null && $last['day'] >= Insights::addDays($day, -3)) {
			$d = $last['day'];
			$s7 = self::avgOver($rows, 'bp_sys', $d, 7);
			$d7 = self::avgOver($rows, 'bp_dia', $d, 7);
			$ns = self::normal($rows, 'bp_sys', $d);
			$nd = self::normal($rows, 'bp_dia', $d);
			if ($s7 !== null && $s7['days'] >= 3 && $ns !== null && $nd !== null && $ns['n'] >= 10
				&& ($s7['avg'] >= $ns['mean'] + 10 || ($d7 !== null && $d7['avg'] >= $nd['mean'] + 6))) {
				$out[] = ['key' => 'bp_up', 'level' => 'hint', 'day' => $d, 'params' => ['sys' => $s7['avg'], 'dia' => $d7['avg'] ?? null,
					'base_sys' => $ns['mean'], 'base_dia' => $nd['mean'], 'days' => $s7['days']]];
			}
		}
		$last = Insights::latestWith($rows, ['glucose_avg'], $day);
		if ($last !== null && $last['day'] >= Insights::addDays($day, -3)) {
			$d = $last['day'];
			$a7 = self::avgOver($rows, 'glucose_avg', $d, 7);
			$n = self::normal($rows, 'glucose_avg', $d);
			if ($a7 !== null && $a7['days'] >= 3 && $n !== null && $n['n'] >= 10 && $a7['avg'] >= $n['mean'] * 1.15) {
				$out[] = ['key' => 'glucose_up', 'level' => 'hint', 'day' => $d, 'params' => ['value' => $a7['avg'], 'base' => $n['mean'], 'days' => $a7['days']]];
			}
		}
		return $out;
	}
}
