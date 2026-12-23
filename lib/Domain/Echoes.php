<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/**
 * Echoes: which past stretches of days looked like the last few, and what happened after them. Pure.
 *
 * Every day of a stretch is written as its distance from the person's own normal at that time: (value - median of the 56 days
 * before the stretch) / the usual day-to-day spread of that metric over the whole history (1.4826 x MAD, with a floor). Two
 * stretches are compared position by position; the distance is the weighted root mean square of the differences. Only complete
 * days count (today is still running). A past stretch must lie so far back that the days after it do not overlap the current one.
 * The result is a description of what happened then, never a forecast and never a diagnosis.
 */
final class Echoes {
	public const WINDOWS = [3, 7, 14];
	public const HORIZON = 10;
	public const BASELINE = 56;
	public const BASELINE_MIN = 14;
	/** days of history read at most */
	public const HISTORY = 1095;
	public const MAX_ECHOES = 5;
	/** a stretch at most this far from the current one is an echo; up to CLOSE it is called close */
	public const LIMIT = 1.5;
	public const CLOSE = 1.0;
	/** fewer comparable past stretches than this: the history is too short */
	public const MIN_CANDIDATES = 30;
	/** the current stretch is "ordinary" below this root mean square of its own deviations */
	public const ORDINARY = 0.75;
	/** guards against broken values only: clipping low would make an extreme stretch look like a mild one */
	private const CLIP = 30.0;
	/** share of the current day-metric pairs a past stretch must have */
	private const COVERAGE = 0.7;
	/** metric => [weight, floor of the spread, plausible low, plausible high]; spo2_avg is stored as a fraction and compared in percent */
	public const METRICS = [
		'resting_hr' => [1.0, 1.5, 25, 150],
		'hrv' => [1.0, 4.0, 3, 300],
		'sleep_total' => [1.0, 20.0, 60, 960],
		'steps' => [0.6, 1000.0, 100, 100000],
		'spo2_avg' => [0.6, 0.6, 70, 100],
	];

	public static function num(string $day): int {
		return intdiv((int)strtotime($day . ' 00:00:00 UTC'), 86400);
	}

	public static function day(int $n): string {
		return gmdate('Y-m-d', $n * 86400);
	}

	/** closeness 0..100 of a distance: 100 = identical, 50 = one usual spread apart on average */
	public static function score(float $dist): int {
		return (int)round(100 / (1 + $dist * $dist));
	}

	/**
	 * @param list<array<string,mixed>> $rows day rows (day + the metric columns)
	 * @param list<array{day:string}> $workouts
	 * @param array<string,list<string>> $habits day => tags
	 */
	public static function build(array $rows, array $workouts, array $habits, string $today, int $window = 7): array {
		$w = in_array($window, self::WINDOWS, true) ? $window : 7;
		$h = self::HORIZON;
		$now = self::num($today);
		$val = [];
		$end = null;
		foreach ($rows as $r) {
			$i = self::num((string)$r['day']);
			if ($i >= $now || $i < $now - self::HISTORY) {
				continue;
			}
			foreach (self::METRICS as $m => [, , $lo, $hi]) {
				$v = $r[$m] ?? null;
				if ($v !== null && $m === 'spo2_avg') {
					$v *= 100;
				}
				if ($v !== null && $v >= $lo && $v <= $hi) {
					$val[$m][$i] = (float)$v;
					$end = $end === null ? $i : max($end, $i);
				}
			}
		}
		$out = ['today' => $today, 'window' => $w, 'horizon' => $h, 'status' => 'nodata', 'end' => null, 'from' => null, 'age' => null,
			'metrics' => [], 'lead' => null, 'level' => null, 'ordinary' => false, 'candidates' => 0, 'matching' => 0, 'span' => 0,
			'scale' => [], 'base' => [], 'now' => [], 'days' => [], 'echoes' => [], 'closest' => null, 'sky' => [],
			'need' => $w + $h + self::BASELINE_MIN + self::MIN_CANDIDATES, 'have' => 0];
		if ($end === null) {
			return $out;
		}
		$first = $end;
		$scale = [];
		foreach ($val as $m => $series) {
			$first = min($first, min(array_keys($series)));
			$med = (float)Insights::median(array_values($series));
			$mad = (float)Insights::median(array_map(static fn (float $v): float => abs($v - $med), array_values($series)));
			$scale[$m] = max(1.4826 * $mad, self::METRICS[$m][1]);
		}
		$out['end'] = self::day($end);
		$out['from'] = self::day($end - $w + 1);
		$out['age'] = $now - $end;
		$out['have'] = $end - $first + 1;
		$out['span'] = $end - $first + 1;
		$out['status'] = 'few';

		$cache = [];
		$base = static function (string $m, int $start) use (&$cache, $val): ?float {
			$k = $m . $start;
			if (!array_key_exists($k, $cache)) {
				$v = [];
				for ($i = $start - self::BASELINE; $i < $start; $i++) {
					if (isset($val[$m][$i])) {
						$v[] = $val[$m][$i];
					}
				}
				$cache[$k] = count($v) >= self::BASELINE_MIN ? (float)Insights::median($v) : null;
			}
			return $cache[$k];
		};
		$z = static function (string $m, int $i, float $b) use ($val, $scale): ?float {
			return isset($val[$m][$i]) ? max(-self::CLIP, min(self::CLIP, ($val[$m][$i] - $b) / $scale[$m])) : null;
		};

		// the current stretch
		$cur = [];
		$curBase = [];
		$min = intdiv($w + 1, 2);
		$sq = 0.0;
		$wsum = 0.0;
		foreach (array_keys(self::METRICS) as $m) {
			if (!isset($val[$m]) || ($b = $base($m, $end - $w + 1)) === null) {
				continue;
			}
			$vec = [];
			for ($k = 0; $k < $w; $k++) {
				$x = $z($m, $end - $w + 1 + $k, $b);
				if ($x !== null) {
					$vec[$k] = $x;
				}
			}
			if (count($vec) < $min) {
				continue;
			}
			$cur[$m] = $vec;
			$curBase[$m] = $b;
			foreach ($vec as $x) {
				$sq += self::METRICS[$m][0] * $x * $x;
				$wsum += self::METRICS[$m][0];
			}
		}
		if (count($cur) < 2) {
			return $out;
		}
		$out['metrics'] = array_keys($cur);
		foreach ($cur as $m => $vec) {
			$out['scale'][$m] = round($scale[$m], 3);
			$out['base'][$m] = round($curBase[$m], 2);
		}
		$out['level'] = round(sqrt($sq / $wsum), 2);
		$out['ordinary'] = $out['level'] < self::ORDINARY;
		$lead = null;
		foreach ($cur as $m => $vec) {
			$mean = array_sum($vec) / count($vec);
			if ($lead === null || abs($mean) > abs($lead[1])) {
				$delta = 0.0;
				foreach (array_keys($vec) as $k) {
					$delta += $val[$m][$end - $w + 1 + $k] - $curBase[$m];
				}
				$lead = [$m, $mean, $delta / count($vec)];
			}
		}
		$out['lead'] = ['metric' => $lead[0], 'z' => round($lead[1], 2), 'delta' => round($lead[2], 2)];
		$out['now'] = self::deltas($val, array_keys($cur), $curBase, $end - $w + 1, $w);
		$out['days'] = self::values($val, array_keys($cur), $end - $w + 1, $w, $end);

		// every past stretch whose following days end before the current one starts
		$cands = [];
		for ($e = $end - $w - $h; $e >= $first + self::BASELINE_MIN + $w - 1; $e--) {
			$start = $e - $w + 1;
			$sum = 0.0;
			$have = 0.0;
			$used = 0;
			foreach ($cur as $m => $vec) {
				if (($b = $base($m, $start)) === null) {
					continue;
				}
				$common = 0;
				foreach ($vec as $k => $x) {
					$y = $z($m, $start + $k, $b);
					if ($y !== null) {
						$sum += self::METRICS[$m][0] * ($x - $y) * ($x - $y);
						$have += self::METRICS[$m][0];
						$common++;
					}
				}
				$used += $common >= $min ? 1 : 0;
			}
			if ($used < 2 || $have / $wsum < self::COVERAGE) {
				continue;
			}
			// a stretch nothing is known after cannot say what happened next
			$after = 0;
			for ($i = $e + 1; $i <= $e + $h; $i++) {
				foreach ($cur as $m => $vec) {
					if (isset($val[$m][$i])) {
						$after++;
						break;
					}
				}
			}
			if ($after < intdiv($h, 2)) {
				continue;
			}
			$cands[$e] = sqrt($sum / $have);
		}
		$out['candidates'] = count($cands);
		foreach ($cands as $e => $d) {
			$out['sky'][] = [$end - $e, round($d, 2)];
		}
		if (count($cands) < self::MIN_CANDIDATES) {
			$out['status'] = 'history';
			return $out;
		}
		asort($cands);
		$out['matching'] = count(array_filter($cands, static fn (float $d): bool => $d <= self::LIMIT));
		$gap = max($w, 14);
		$picked = [];
		foreach ($cands as $e => $d) {
			if ($d > self::LIMIT || count($picked) >= self::MAX_ECHOES) {
				break;
			}
			foreach ($picked as $p => $x) {
				if (abs($p - $e) < $gap) {
					continue 2;
				}
			}
			$picked[$e] = $d;
		}
		$e = array_key_first($cands);
		$out['closest'] = ['from' => self::day($e - $w + 1), 'to' => self::day($e), 'dist' => round($cands[$e], 2), 'score' => self::score($cands[$e])];
		$out['status'] = $picked === [] ? 'noecho' : 'ok';
		$wdays = [];
		foreach ($workouts as $wo) {
			$i = self::num((string)$wo['day']);
			$wdays[$i] = ($wdays[$i] ?? 0) + 1;
		}
		foreach ($picked as $e => $d) {
			$start = $e - $w + 1;
			$bases = [];
			foreach (array_keys($cur) as $m) {
				if (($b = $base($m, $start)) !== null) {
					$bases[$m] = $b;
				}
			}
			$next = self::deltas($val, array_keys($bases), $bases, $e + 1, $h);
			$back = [];
			$avg = [];
			foreach ($bases as $m => $b) {
				$back[$m] = self::backAfter($next[$m], $scale[$m]);
				$week = array_values(array_filter(array_slice($next[$m], 0, 7), static fn ($x): bool => $x !== null));
				$avg[$m] = count($week) >= 3 ? round(array_sum($week) / count($week), 2) : null;
			}
			$tags = [[], []];
			$sport = [0, 0];
			for ($i = $start; $i <= $e + $h; $i++) {
				$side = $i > $e ? 1 : 0;
				foreach ($habits[self::day($i)] ?? [] as $t) {
					if ($t !== HabitTags::NONE) {
						$tags[$side][$t] = ($tags[$side][$t] ?? 0) + 1;
					}
				}
				$sport[$side] += $wdays[$i] ?? 0;
			}
			$out['echoes'][] = [
				'from' => self::day($start), 'to' => self::day($e), 'ago' => $end - $e, 'dist' => round($d, 2), 'score' => self::score($d),
				'close' => $d <= self::CLOSE, 'past' => self::deltas($val, array_keys($bases), $bases, $start, $w), 'next' => $next,
				'back' => $back, 'week' => $avg, 'tags' => $tags[0] ?: null, 'tagsNext' => $tags[1] ?: null,
				'workouts' => $sport[0], 'workoutsNext' => $sport[1],
				'days' => self::values($val, array_keys($cur), $start, $w + $h, $e),
			];
		}
		return $out;
	}

	/** first following day (1-based) from which the value stays within one usual spread for two days; null = not seen */
	public static function backAfter(array $deltas, float $scale): ?int {
		for ($k = 0; $k + 1 < count($deltas); $k++) {
			if ($deltas[$k] !== null && $deltas[$k + 1] !== null && abs($deltas[$k]) <= $scale && abs($deltas[$k + 1]) <= $scale) {
				return $k + 1;
			}
		}
		return null;
	}

	/** metric => list of (value - baseline) for $n days from $start */
	private static function deltas(array $val, array $metrics, array $base, int $start, int $n): array {
		$out = [];
		foreach ($metrics as $m) {
			$out[$m] = [];
			for ($i = $start; $i < $start + $n; $i++) {
				$out[$m][] = isset($val[$m][$i]) ? round($val[$m][$i] - $base[$m], 2) : null;
			}
		}
		return $out;
	}

	/** the measured values themselves, so every line of the chart can be checked: rel <= 0 inside the stretch, > 0 after it */
	private static function values(array $val, array $metrics, int $start, int $n, int $end): array {
		$out = [];
		for ($i = $start; $i < $start + $n; $i++) {
			$v = [];
			foreach ($metrics as $m) {
				$v[$m] = isset($val[$m][$i]) ? round($val[$m][$i], 1) : null;
			}
			$out[] = ['d' => self::day($i), 'rel' => $i - $end, 'v' => $v];
		}
		return $out;
	}
}
