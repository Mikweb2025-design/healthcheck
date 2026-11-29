<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/**
 * Generic CSV import (any phone, any app that can write a table), one measurement per line:
 *
 *   type,value,unit,start,end,source,context
 *   steps,812,count,2026-11-28 08:00,2026-11-28 09:00,Pixel Watch,
 *   blood_pressure,128/82,mmHg,2026-11-28 07:30,,Omron,
 *   blood_glucose,5.4,mmol/L,2026-11-28 07:35,,Contour,fasting
 *   sleep,deep,,2026-11-27 23:10,2026-11-28 00:05,Pixel Watch,
 *   workout,Running,,2026-11-28 18:00,2026-11-28 18:40,Strava,
 *
 * The header is required (any order; separator comma, semicolon or tab; columns type, value and start are needed).
 * Aliases: date/time/timestamp/start_time/startDate for start, end_time/endDate for end, app/device for source.
 * Types, numbers, units, dates and sleep stages are read exactly like the daily push (Ingest): our keys, HealthKit
 * identifiers, Health Connect record names or display names in en/de/it. Rows are fed into the Aggregator in chunks.
 */
final class CsvImport {
	public const CHUNK = 20000;
	private const ALIASES = [
		'type' => ['type', 'typ', 'tipo', 'metric', 'data_type', 'record_type'],
		'value' => ['value', 'wert', 'valore', 'amount', 'count', 'qty'],
		'unit' => ['unit', 'units', 'einheit', 'unità', 'unita'],
		'start' => ['start', 'start_time', 'startdate', 'start_date', 'date', 'datum', 'data', 'time', 'timestamp', 'from', 'begin'],
		'end' => ['end', 'end_time', 'enddate', 'end_date', 'to', 'until', 'ende', 'fine'],
		'source' => ['source', 'sourcename', 'source_name', 'app', 'device', 'quelle', 'fonte'],
		'context' => ['context', 'meal', 'relation_to_meal', 'kontext', 'contesto'],
		'systolic' => ['systolic', 'sys', 'systolisch', 'sistolica'],
		'diastolic' => ['diastolic', 'dia', 'diastolisch', 'diastolica'],
	];

	/** first line of a file => column map, or null when it is not our CSV */
	public static function header(string $line): ?array {
		$line = ltrim($line, "\xEF\xBB\xBF");
		$sep = self::separator($line);
		$cols = array_map(fn ($c) => mb_strtolower(trim((string)$c, " \t\"'")), str_getcsv($line, $sep, '"', ''));
		$map = [];
		foreach (self::ALIASES as $key => $names) {
			foreach ($cols as $i => $c) {
				if (in_array($c, $names, true) && !in_array($i, $map, true)) {
					$map[$key] = $i;
					break;
				}
			}
		}
		if (!isset($map['type'], $map['start']) || (!isset($map['value']) && !isset($map['systolic']))) {
			return null;
		}
		return ['sep' => $sep, 'cols' => $map];
	}

	public static function separator(string $line): string {
		$best = ',';
		$n = -1;
		foreach ([',', ';', "\t"] as $s) {
			$c = substr_count($line, $s);
			if ($c > $n) {
				$n = $c;
				$best = $s;
			}
		}
		return $best;
	}

	public static function looksLikeCsv(string $path): bool {
		$h = @fopen($path, 'rb');
		if ($h === false) {
			return false;
		}
		$line = (string)fgets($h, 4096);
		fclose($h);
		return self::header($line) !== null;
	}

	/**
	 * @return array{rows:int,samples:int,rejected:int,workouts:int}
	 */
	public static function parse(string $path, Aggregator $agg, string $timezone): array {
		$h = @fopen($path, 'rb');
		if ($h === false) {
			throw new \RuntimeException('cannot_open');
		}
		$hd = self::header((string)fgets($h, 65536));
		if ($hd === null) {
			fclose($h);
			throw new \RuntimeException('not_csv');
		}
		try {
			$tz = new \DateTimeZone($timezone);
		} catch (\Throwable) {
			$tz = new \DateTimeZone('UTC');
		}
		$stat = ['rows' => 0, 'samples' => 0, 'rejected' => 0, 'workouts' => 0];
		$chunk = [];
		$flush = function () use (&$chunk, &$stat, $agg, $tz): void {
			if ($chunk === []) {
				return;
			}
			$samples = [];
			$workouts = [];
			foreach ($chunk as $r) {
				$t = mb_strtolower(trim((string)$r['type']));
				if (in_array($t, ['workout', 'exercise', 'training', 'allenamento', 'exercisesessionrecord'], true)) {
					$workouts[] = ['type' => $r['value'] ?? '', 'start' => $r['start'] ?? '', 'end' => $r['end'] ?? '', 'duration' => '', 'source' => $r['source'] ?? ''];
				} else {
					$samples[] = $r;
				}
			}
			$p = Ingest::parse(['samples' => $samples, 'workouts' => $workouts], $tz);
			foreach ($p['samples'] as $s) {
				$agg->record($s['hk'], $s['source'], $s['unit'], Ingest::appleDate($s['start'], $tz), Ingest::appleDate($s['end'], $tz), $s['value'], $s['context'] ?? null);
			}
			foreach ($p['workouts'] as $w) {
				$agg->workout(['activity' => $w['activity'], 'source' => $w['source'], 'start' => Ingest::appleDate($w['start_ts'], $tz), 'end' => Ingest::appleDate($w['end_ts'], $tz),
					'duration_min' => $w['duration_min'], 'distance_m' => $w['distance_m'], 'kcal' => $w['kcal'], 'hr_avg' => null]);
			}
			$stat['samples'] += count($p['samples']);
			$stat['rejected'] += $p['rejected'];
			$stat['workouts'] += count($p['workouts']);
			$chunk = [];
		};
		while (($line = fgets($h, 65536)) !== false) {
			if (trim($line) === '') {
				continue;
			}
			$c = str_getcsv(rtrim($line, "\r\n"), $hd['sep'], '"', '');
			$r = [];
			foreach ($hd['cols'] as $k => $i) {
				$v = trim((string)($c[$i] ?? ''));
				if ($v !== '') {
					$r[$k] = $v;
				}
			}
			if (!isset($r['type'])) {
				$stat['rejected']++;
				continue;
			}
			$r['source'] ??= 'CSV';
			$stat['rows']++;
			$chunk[] = $r;
			if (count($chunk) >= self::CHUNK) {
				$flush();
			}
		}
		fclose($h);
		$flush();
		return $stat;
	}
}
