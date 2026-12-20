<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/**
 * "Turning points" (Svolte): sustained level shifts ("steps") in the person's own daily values over up to two years.
 * Pure, computed on request from the daily rows, nothing is stored.
 *
 * Rules (documented in docs/TURNS.md):
 * - Six metrics: resting heart rate, HRV, sleep duration, steps, weight, SpO2. Implausible readings are dropped first (LIMITS) and never
 *   clamped. SpO2 may arrive as fraction (0.97) or percent (97); it is always shown in percent.
 * - Each metric is reduced to ISO-week medians (Monday first) of the valid daily readings in that week.
 * - A candidate turning point is a boundary between two consecutive weeks. It compares the 8 weekly medians before with the weekly medians
 *   after (up to 8, at least MIN_WEEKS_AFTER; at least MIN_VALUES raw readings per side), so a recent shift is dated at its own week and not
 *   forced to a boundary 8 weeks before the end. It needs:
 *     a) a shift of the medians of at least the metric's threshold: absolute (bpm, ms, min, steps, percentage points) or, for weight,
 *        2 % of the previous median;
 *     b) a two-sided Mann-Whitney U test on the raw readings of the two windows, tie-corrected, |z| >= Z_MIN (2.5).
 * - Candidates are taken strongest first (score = |z| * min(3, shift / threshold)) and must be at least MIN_GAP_WEEKS (13 weeks, 91 days)
 *   apart, at most MAX_CHANGES per metric. The final levels are the medians of the whole segments between the chosen boundaries; a boundary
 *   whose neighbouring segments do not differ by the threshold any more (two turns cancelling each other) is dropped.
 * - "high" confidence: |z| >= Z_HIGH and the segment shift is at least 1.5 x the threshold; otherwise "clear".
 * - The answer holds keys and numbers, never translated text: the browser words it. Slow drifts that stay below the thresholds produce no
 *   turning point on purpose.
 */
final class TurningPoints {
	public const MAX_DAYS = 730;
	public const WINDOW_WEEKS = 8;
	public const MIN_WEEKS_AFTER = 4;
	public const MIN_GAP_WEEKS = 13;
	public const MAX_CHANGES = 3;
	public const MIN_VALUES = 8;
	public const Z_MIN = 2.5;
	public const Z_HIGH = 3.5;
	public const HIGH_FACTOR = 1.5;

	/** order in the answer */
	public const METRICS = ['resting_hr', 'hrv', 'sleep_total', 'steps', 'weight', 'spo2_avg'];

	/**
	 * unit: label unit of the values; dec: decimals shown; threshold: minimum shift (abs) or percent (rel); mode: abs | rel;
	 * min/max: protection limits of plausible raw readings (SpO2 in percent).
	 */
	public const CONFIG = [
		'resting_hr' => ['unit' => 'bpm', 'dec' => 0, 'threshold' => 2.0, 'mode' => 'abs', 'min' => 30.0, 'max' => 110.0],
		'hrv' => ['unit' => 'ms', 'dec' => 0, 'threshold' => 3.0, 'mode' => 'abs', 'min' => 5.0, 'max' => 300.0],
		'sleep_total' => ['unit' => 'min', 'dec' => 0, 'threshold' => 10.0, 'mode' => 'abs', 'min' => 120.0, 'max' => 720.0],
		'steps' => ['unit' => 'steps', 'dec' => 0, 'threshold' => 500.0, 'mode' => 'abs', 'min' => 0.0, 'max' => 100000.0],
		'weight' => ['unit' => 'kg', 'dec' => 1, 'threshold' => 2.0, 'mode' => 'rel', 'min' => 30.0, 'max' => 250.0],
		'spo2_avg' => ['unit' => '%', 'dec' => 1, 'threshold' => 0.5, 'mode' => 'abs', 'min' => 70.0, 'max' => 100.0],
	];

	/**
	 * @param list<array> $rows daily rows from Store::days() (day + metric columns), any order
	 * @return array{today:string,hasData:bool,ready:bool,from:?string,to:?string,daysWithData:int,count:int,biggest:?array,missing:list<string>,metrics:list<array>}
	 */
	public static function build(array $rows, string $today): array {
		$today = preg_match('/^\d{4}-\d{2}-\d{2}$/', $today) === 1 ? $today : gmdate('Y-m-d');
		$cut = Insights::addDays($today, -(self::MAX_DAYS - 1));
		$clean = [];
		foreach ($rows as $r) {
			$d = $r['day'] ?? null;
			if (is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1 && $d <= $today && $d >= $cut) {
				$clean[$d] = $r;
			}
		}
		ksort($clean);
		$rows = array_values($clean);

		$out = [
			'today' => $today, 'hasData' => false, 'ready' => false, 'from' => null, 'to' => null,
			'daysWithData' => 0, 'count' => 0, 'biggest' => null, 'missing' => [], 'metrics' => [],
		];
		$anyDays = [];
		$from = null;
		$to = null;
		$anySteady = false;
		$biggest = null;
		$count = 0;
		foreach (self::METRICS as $key) {
			$m = self::analyse($rows, $key);
			$metricDays = $m['days'];
			unset($m['days']);
			$out['metrics'][] = $m;
			if ($m['status'] === 'nodata') {
				$out['missing'][] = $key;
				continue;
			}
			$out['hasData'] = true;
			$from = $from === null || $m['from'] < $from ? $m['from'] : $from;
			$to = $to === null || $m['to'] > $to ? $m['to'] : $to;
			foreach ($metricDays as $d) {
				$anyDays[$d] = true;
			}
			if ($m['status'] === 'steady' || $m['status'] === 'turns') {
				$anySteady = true;
			}
			foreach ($m['changes'] as $c) {
				$count++;
				if ($biggest === null || $c['score'] > $biggest['score']) {
					$biggest = ['key' => $key, 'unit' => $m['unit'], 'dec' => $m['dec']] + $c;
				}
			}
		}
		$out['ready'] = $anySteady;
		$out['from'] = $from;
		$out['to'] = $to;
		$out['daysWithData'] = count($anyDays);
		$out['count'] = $count;
		$out['biggest'] = $biggest;
		return $out;
	}

	/** raw reading of a metric in a day row, after protection limits (and SpO2 normalised to percent) */
	private static function value(string $key, array $r): ?float {
		if (!isset($r[$key]) || !is_numeric($r[$key])) {
			return null;
		}
		$v = (float)$r[$key];
		if ($key === 'spo2_avg' && $v <= 1.5) {
			$v *= 100.0; // the export stores 0.97, some imports 97
		}
		$cfg = self::CONFIG[$key];
		return $v >= $cfg['min'] && $v <= $cfg['max'] ? $v : null;
	}

	private static function monday(string $day): string {
		$n = (int)(new \DateTimeImmutable($day . ' 12:00:00 UTC'))->format('N');
		return Insights::addDays($day, -($n - 1));
	}

	/** weekly medians of one metric: list of ['day' => Monday, 'med' => float, 'vals' => list<float>] ascending, only weeks with data */
	private static function weeks(array $rows, string $key): array {
		$raw = [];
		foreach ($rows as $r) {
			$v = self::value($key, $r);
			if ($v !== null) {
				$raw[self::monday($r['day'])][] = $v;
			}
		}
		ksort($raw);
		$out = [];
		foreach ($raw as $day => $vals) {
			$out[] = ['day' => (string)$day, 'med' => self::median($vals), 'vals' => $vals];
		}
		return $out;
	}

	/** median of numeric values (average of the two middle ones for an even count); empty = 0.0 */
	public static function median(array $vals): float {
		$n = count($vals);
		if ($n === 0) {
			return 0.0;
		}
		$v = array_values($vals);
		sort($v, SORT_NUMERIC);
		$mid = intdiv($n, 2);
		return $n % 2 === 1 ? (float)$v[$mid] : ((float)$v[$mid - 1] + (float)$v[$mid]) / 2.0;
	}

	/**
	 * Two-sided Mann-Whitney U z of two independent samples (tie-corrected normal approximation with continuity correction).
	 * Returns the absolute value (0.0 when it cannot be computed).
	 */
	public static function rankZ(array $a, array $b): float {
		$n1 = count($a);
		$n2 = count($b);
		if ($n1 < 1 || $n2 < 1) {
			return 0.0;
		}
		$all = [];
		foreach ($a as $v) {
			$all[] = [(float)$v, 0];
		}
		foreach ($b as $v) {
			$all[] = [(float)$v, 1];
		}
		usort($all, fn ($x, $y) => $x[0] <=> $y[0]);
		$n = $n1 + $n2;
		$sumA = 0.0;
		$tie = 0.0;
		$i = 0;
		while ($i < $n) {
			$j = $i;
			while ($j + 1 < $n && $all[$j + 1][0] == $all[$i][0]) {
				$j++;
			}
			$rank = ($i + $j + 2) / 2.0; // 1-based average rank
			$t = $j - $i + 1;
			if ($t > 1) {
				$tie += $t * $t * $t - $t;
			}
			for ($k = $i; $k <= $j; $k++) {
				if ($all[$k][1] === 0) {
					$sumA += $rank;
				}
			}
			$i = $j + 1;
		}
		$u = $sumA - $n1 * ($n1 + 1) / 2.0;
		$mean = $n1 * $n2 / 2.0;
		$var = $n1 * $n2 / 12.0 * (($n + 1) - $tie / ($n * ($n - 1)));
		if ($var <= 0.0) {
			return 0.0;
		}
		$diff = abs($u - $mean);
		if ($diff <= 0.0) {
			return 0.0;
		}
		$z = ($diff - 0.5) / sqrt($var);
		return $z < 0.0 ? 0.0 : $z;
	}

	/** size of a shift in the metric's own measure: absolute difference, or percent of the previous value for weight */
	private static function effect(array $cfg, float $before, float $after): float {
		if ($cfg['mode'] === 'rel') {
			return $before == 0.0 ? 0.0 : abs($after - $before) / abs($before) * 100.0;
		}
		return abs($after - $before);
	}

	private static function n(float $v, int $dec): int|float {
		return $dec === 0 ? (int)round($v) : round($v, $dec);
	}

	/** segments of the weekly series cut at boundary indexes (boundary = index of the first week of the new segment) */
	private static function segments(array $weeks, array $bounds): array {
		$segs = [];
		$start = 0;
		foreach (array_merge($bounds, [count($weeks)]) as $end) {
			$med = [];
			for ($i = $start; $i < $end; $i++) {
				$med[] = $weeks[$i]['med'];
			}
			$segs[] = ['start' => $start, 'end' => $end - 1, 'from' => $weeks[$start]['day'], 'to' => $weeks[$end - 1]['day'],
				'level' => self::median($med), 'weeks' => $end - $start];
			$start = $end;
		}
		return $segs;
	}

	/** @return array full metric answer (keys + numbers) */
	private static function analyse(array $rows, string $key): array {
		$cfg = self::CONFIG[$key];
		$dec = $cfg['dec'];
		$weeks = self::weeks($rows, $key);
		$total = count($weeks);
		$out = [
			'key' => $key, 'unit' => $cfg['unit'], 'dec' => $dec, 'threshold' => $cfg['threshold'], 'mode' => $cfg['mode'],
			'status' => 'nodata', 'from' => null, 'to' => null, 'weeks' => $total, 'values' => 0,
			'changes' => [], 'segments' => [], 'series' => [], 'days' => [],
		];
		if ($total === 0) {
			return $out;
		}
		$out['series'] = array_map(fn ($w) => ['d' => $w['day'], 'v' => self::n($w['med'], $dec)], $weeks);
		$out['from'] = $weeks[0]['day'];
		$out['to'] = $weeks[$total - 1]['day'];
		$out['values'] = array_sum(array_map(fn ($w) => count($w['vals']), $weeks));
		$days = [];
		foreach ($rows as $r) {
			if (self::value($key, $r) !== null) {
				$days[] = $r['day'];
			}
		}
		$out['days'] = $days;

		// not enough history for a window on each side: show the series, no verdict
		if ($total < 2 * self::WINDOW_WEEKS + 1) {
			$out['status'] = 'insufficient';
			$segs = self::segments($weeks, []);
			$out['segments'] = array_map(fn ($s) => ['from' => $s['from'], 'to' => $s['to'], 'level' => self::n($s['level'], $dec)], $segs);
			return $out;
		}

		$cands = [];
		for ($k = self::WINDOW_WEEKS; $k <= $total - self::MIN_WEEKS_AFTER; $k++) {
			$left = array_slice($weeks, $k - self::WINDOW_WEEKS, self::WINDOW_WEEKS);
			$right = array_slice($weeks, $k, self::WINDOW_WEEKS); // the last windows are shorter, never empty
			$rawL = [];
			foreach ($left as $w) {
				foreach ($w['vals'] as $v) {
					$rawL[] = $v;
				}
			}
			$rawR = [];
			foreach ($right as $w) {
				foreach ($w['vals'] as $v) {
					$rawR[] = $v;
				}
			}
			if (count($rawL) < self::MIN_VALUES || count($rawR) < self::MIN_VALUES) {
				continue;
			}
			$medL = self::median(array_column($left, 'med'));
			$medR = self::median(array_column($right, 'med'));
			$eff = self::effect($cfg, $medL, $medR);
			if ($eff + 1e-9 < $cfg['threshold']) {
				continue;
			}
			$z = self::rankZ($rawL, $rawR);
			if ($z < self::Z_MIN) {
				continue;
			}
			$cands[] = ['k' => $k, 'eff' => $eff, 'z' => $z, 'dir' => $medR > $medL ? 'up' : 'down',
				'score' => $z * min(3.0, $eff / $cfg['threshold'])];
		}

		if ($cands === []) {
			$out['status'] = 'steady';
			$segs = self::segments($weeks, []);
			$out['segments'] = array_map(fn ($s) => ['from' => $s['from'], 'to' => $s['to'], 'level' => self::n($s['level'], $dec)], $segs);
			return $out;
		}

		// strongest first, at least MIN_GAP_WEEKS apart, at most MAX_CHANGES
		usort($cands, fn ($a, $b) => ($b['score'] <=> $a['score']) ?: ($b['eff'] <=> $a['eff']) ?: ($a['k'] <=> $b['k']));
		$picked = [];
		foreach ($cands as $c) {
			if (count($picked) >= self::MAX_CHANGES) {
				break;
			}
			$ok = true;
			foreach ($picked as $p) {
				if (abs($p['k'] - $c['k']) < self::MIN_GAP_WEEKS) {
					$ok = false;
					break;
				}
			}
			if ($ok) {
				$picked[] = $c;
			}
		}

		// final levels are the medians of the whole segments between the chosen boundaries; drop a boundary whose two
		// neighbouring segments no longer differ by the metric's threshold (two nearby turns cancelling each other)
		do {
			usort($picked, fn ($a, $b) => $a['k'] <=> $b['k']);
			$bounds = array_column($picked, 'k');
			$segs = self::segments($weeks, $bounds);
			$bad = null;
			foreach ($picked as $i => $c) {
				$eff = self::effect($cfg, $segs[$i]['level'], $segs[$i + 1]['level']);
				if ($eff + 1e-9 < $cfg['threshold'] && ($bad === null || $c['score'] < $picked[$bad]['score'])) {
					$bad = $i;
				}
			}
			if ($bad !== null) {
				array_splice($picked, $bad, 1);
			}
		} while ($bad !== null);

		if ($picked === []) {
			$out['status'] = 'steady';
			$segs = self::segments($weeks, []);
			$out['segments'] = array_map(fn ($s) => ['from' => $s['from'], 'to' => $s['to'], 'level' => self::n($s['level'], $dec)], $segs);
			return $out;
		}

		$out['status'] = 'turns';
		$bounds = array_column($picked, 'k');
		$segs = self::segments($weeks, $bounds);
		$out['segments'] = array_map(fn ($s) => ['from' => $s['from'], 'to' => $s['to'], 'level' => self::n($s['level'], $dec)], $segs);
		foreach ($picked as $i => $c) {
			$left = $segs[$i];
			$right = $segs[$i + 1];
			$before = self::n($left['level'], $dec);
			$after = self::n($right['level'], $dec);
			$eff = self::effect($cfg, $left['level'], $right['level']);
			$delta = $dec === 0 ? (int)$after - (int)$before : round((float)$after - (float)$before, $dec);
			$dir = $after > $before ? 'up' : ($after < $before ? 'down' : $c['dir']);
			$confidence = ($c['z'] >= self::Z_HIGH && $eff + 1e-9 >= $cfg['threshold'] * self::HIGH_FACTOR) ? 'high' : 'clear';
			$out['changes'][] = [
				'day' => $weeks[$c['k']]['day'], 'dir' => $dir, 'before' => $before, 'after' => $after, 'delta' => $delta,
				'confidence' => $confidence, 'z' => round($c['z'], 1), 'score' => round($c['score'], 2),
				'beforeWeeks' => $left['weeks'], 'afterWeeks' => $right['weeks'],
			];
		}
		return $out;
	}
}
