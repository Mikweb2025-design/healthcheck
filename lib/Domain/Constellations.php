<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/**
 * Constellations: which kinds of days a person lives. Pure.
 *
 * Every complete day (all used values present, nothing filled in) is one star. Each value is read against the person's own
 * middle and spread, the days are grouped by k-means (deterministic start, three to five groups, the number with the best
 * silhouette), and the groups are laid on a flat map turned so that they are seen best. The silhouette also says how far apart
 * the groups really are; when they blend into each other the view says so. A way to sort days that already happened: no cause,
 * no judgement, no diagnosis.
 */
final class Constellations {
	public const HISTORY = 1095;
	/** fewer complete days than this give no map */
	public const MIN_DAYS = 45;
	/** a value takes part when it is there on at least this share of the days with any value */
	public const COVERAGE = 0.6;
	public const CLEAR = 0.33;
	public const CLIP = 3.0;
	/** a group trait is named from this many spreads away from the middle */
	public const TRAIT = 0.45;
	public const SAMPLE = 400;
	/** metric => [smallest spread used, plausible low, plausible high] */
	public const METRICS = [
		'sleep_total' => [20.0, 60, 960],
		'resting_hr' => [1.5, 25, 150],
		'hrv' => [3.0, 3, 300],
		'steps' => [800.0, 100, 100000],
	];

	/**
	 * @param list<array<string,mixed>> $rows day rows (day + the metric columns)
	 * @param list<array{day:string,duration_min:float|int}> $workouts
	 * @param array<string,list<string>> $habits day => tags
	 */
	public static function build(array $rows, array $workouts, array $habits, string $today): array {
		$now = Echoes::num($today);
		$val = [];
		foreach ($rows as $r) {
			$i = Echoes::num((string)$r['day']);
			// today is still running: its steps would make it look like a quiet day
			if ($i >= $now || $i < $now - self::HISTORY) {
				continue;
			}
			foreach (self::METRICS as $m => [, $lo, $hi]) {
				$v = $r[$m] ?? null;
				if ($v !== null && $v >= $lo && $v <= $hi) {
					$val[$i][$m] = (float)$v;
				}
			}
		}
		ksort($val);
		$out = ['today' => $today, 'status' => 'nodata', 'need' => self::MIN_DAYS, 'have' => 0, 'skipped' => 0, 'metrics' => [], 'groups' => [],
			'stars' => [], 'months' => [], 'axes' => [], 'separation' => null, 'clear' => false, 'from' => null, 'to' => null, 'shift' => null];
		if ($val === []) {
			return $out;
		}
		$used = [];
		foreach (array_keys(self::METRICS) as $m) {
			$n = 0;
			foreach ($val as $d) {
				$n += isset($d[$m]) ? 1 : 0;
			}
			if ($n >= self::COVERAGE * count($val)) {
				$used[] = $m;
			}
		}
		$days = [];
		foreach ($val as $i => $d) {
			if (count($used) >= 2 && count(array_intersect_key($d, array_flip($used))) === count($used)) {
				$days[] = $i;
			}
		}
		$out['metrics'] = $used;
		$out['have'] = count($days);
		$out['skipped'] = count($val) - count($days);
		if (count($used) < 2) {
			$out['status'] = 'thin';
			return $out;
		}
		if (count($days) < self::MIN_DAYS) {
			$out['status'] = 'history';
			return $out;
		}

		$mid = [];
		$scale = [];
		foreach ($used as $m) {
			$col = array_map(static fn (int $i): float => $val[$i][$m], $days);
			$mid[$m] = self::median($col);
			$dev = array_map(static fn (float $v): float => abs($v - $mid[$m]), $col);
			$scale[$m] = max(self::METRICS[$m][0], 1.4826 * self::median($dev));
		}
		$pts = [];
		foreach ($days as $i) {
			$p = [];
			foreach ($used as $m) {
				$p[] = max(-self::CLIP, min(self::CLIP, ($val[$i][$m] - $mid[$m]) / $scale[$m]));
			}
			$pts[] = $p;
		}

		$best = null;
		$minSize = max(5, (int)ceil(0.06 * count($pts)));
		$two = null;
		foreach ([2, 3, 4, 5] as $k) {
			[$lab, $cen] = self::kmeans($pts, $k);
			$sizes = array_count_values($lab);
			if (count($sizes) < $k || min($sizes) < $minSize) {
				continue;
			}
			$sil = self::silhouette($pts, $lab, $k);
			$run = ['k' => $k, 'lab' => $lab, 'cen' => $cen, 'sil' => $sil];
			if ($k === 2) {
				$two = $run;
			} elseif ($best === null || $sil > $best['sil'] + 0.01) {
				// a finer split has to earn it
				$best = $run;
			}
		}
		// two groups only tell little: they win when nothing finer holds or when they are far better
		if ($two !== null && ($best === null || $two['sil'] > $best['sil'] + 0.08)) {
			$best = $two;
		}
		if ($best === null) {
			$out['status'] = 'alike';
			return $out;
		}

		// largest group first, so colours and order stay put
		$sizes = array_count_values($best['lab']);
		$order = array_keys($sizes);
		usort($order, static fn (int $a, int $b): int => [$sizes[$b], $a] <=> [$sizes[$a], $b]);
		$rank = array_flip($order);
		$lab = array_map(static fn (int $c): int => $rank[$c], $best['lab']);
		$cen = array_map(static fn (int $c): array => $best['cen'][$c], $order);
		$k = count($cen);

		[$ax, $ay] = self::plane($pts, $cen, array_map(static fn (int $c): int => $sizes[$c], $order));
		$xy = array_map(static fn (array $p): array => [self::dot($p, $ax), self::dot($p, $ay)], $pts);
		$far = 0.001;
		foreach ($xy as [$x, $y]) {
			$far = max($far, abs($x), abs($y));
		}
		foreach ($used as $j => $m) {
			$out['axes'][] = ['m' => $m, 'x' => round($ax[$j], 3), 'y' => round($ay[$j], 3)];
		}

		$workDays = [];
		foreach ($workouts as $w) {
			$workDays[Echoes::num((string)$w['day'])] = true;
		}
		$tagDays = [];
		foreach ($habits as $day => $tags) {
			$i = Echoes::num((string)$day);
			foreach ($tags as $tag) {
				$tagDays[(string)$tag][$i] = true;
			}
		}
		$labelOf = array_combine($days, $lab);
		$total = count($days);
		$weekAll = array_fill(1, 7, 0);
		$workAll = 0;
		foreach ($days as $i) {
			$weekAll[self::weekday($i)]++;
			$workAll += isset($workDays[$i]) ? 1 : 0;
		}

		for ($g = 0; $g < $k; $g++) {
			$mine = array_keys(array_filter($labelOf, static fn (int $c): bool => $c === $g));
			$n = count($mine);
			$values = [];
			foreach ($used as $m) {
				$values[$m] = round(self::median(array_map(static fn (int $i): float => $val[$i][$m], $mine)), 1);
			}
			$traits = [];
			foreach ($used as $j => $m) {
				if (abs($cen[$g][$j]) >= self::TRAIT) {
					$traits[] = [$m, $cen[$g][$j] > 0 ? 1 : -1, abs($cen[$g][$j])];
				}
			}
			usort($traits, static fn (array $a, array $b): int => $b[2] <=> $a[2]);
			$traits = array_map(static fn (array $t): array => [$t[0], $t[1]], array_slice($traits, 0, 2));

			$week = array_fill(1, 7, 0);
			$work = 0;
			$next = array_fill(0, $k, 0);
			foreach ($mine as $i) {
				$week[self::weekday($i)]++;
				$work += isset($workDays[$i]) ? 1 : 0;
				if (isset($labelOf[$i + 1])) {
					$next[$labelOf[$i + 1]]++;
				}
			}
			$weekday = null;
			$lift = 1.5;
			foreach ($week as $wd => $c) {
				$l = $weekAll[$wd] > 0 ? ($c / $n) / ($weekAll[$wd] / $total) : 0;
				if ($c >= 5 && $l >= $lift) {
					$lift = $l;
					$weekday = ['day' => $wd, 'n' => $c, 'of' => $weekAll[$wd]];
				}
			}
			$tags = [];
			foreach ($tagDays as $tag => $set) {
				$all = count(array_intersect_key($set, $labelOf));
				$in = count(array_intersect_key($set, array_flip($mine)));
				if ($in >= 4 && $all > 0 && ($in / $all) >= 1.5 * ($n / $total)) {
					$tags[] = ['tag' => (string)$tag, 'n' => $in, 'of' => $all];
				}
			}
			usort($tags, static fn (array $a, array $b): int => $b['n'] / $b['of'] <=> $a['n'] / $a['of']);
			$out['groups'][] = ['id' => $g, 'n' => $n, 'share' => round($n / $total, 3), 'traits' => $traits, 'values' => $values,
				'weekday' => $weekday, 'tags' => array_slice($tags, 0, 3),
				'workout' => ['in' => round($work / $n, 3), 'all' => round($workAll / $total, 3)],
				'next' => ['n' => array_sum($next), 'to' => $next], 'last' => Echoes::day(max($mine))];
		}

		foreach ($days as $p => $i) {
			$out['stars'][] = [Echoes::day($i), $lab[$p], round($xy[$p][0] / $far, 4), round($xy[$p][1] / $far, 4), array_map(static fn (string $m): float => round($val[$i][$m], 1), $used)];
		}
		$months = [];
		foreach ($days as $p => $i) {
			$mo = substr(Echoes::day($i), 0, 7);
			$months[$mo] ??= array_fill(0, $k, 0);
			$months[$mo][$lab[$p]]++;
		}
		foreach (array_slice($months, -24, null, true) as $mo => $c) {
			$out['months'][] = ['month' => (string)$mo, 'n' => $c];
		}
		$out['shift'] = self::shift($labelOf, $k, $now);
		$out['status'] = 'ok';
		$out['from'] = Echoes::day($days[0]);
		$out['to'] = Echoes::day($days[$total - 1]);
		$out['separation'] = round($best['sil'], 3);
		$out['clear'] = $best['sil'] >= self::CLEAR;
		return $out;
	}

	/** which group gained or lost the most: the last 30 calendar days against the 90 before; null when too thin or too small */
	public static function shift(array $labelOf, int $k, int $now): ?array {
		$a = array_fill(0, $k, 0);
		$b = array_fill(0, $k, 0);
		foreach ($labelOf as $i => $g) {
			if ($i >= $now - 30 && $i < $now) {
				$a[$g]++;
			} elseif ($i >= $now - 120 && $i < $now - 30) {
				$b[$g]++;
			}
		}
		$na = array_sum($a);
		$nb = array_sum($b);
		if ($na < 15 || $nb < 30) {
			return null;
		}
		$pick = null;
		for ($g = 0; $g < $k; $g++) {
			$d = $a[$g] / $na - $b[$g] / $nb;
			if (abs($d) >= 0.15 && ($pick === null || abs($d) > abs($pick['d']))) {
				$pick = ['group' => $g, 'd' => $d, 'now' => $a[$g], 'nowOf' => $na, 'before' => $b[$g], 'beforeOf' => $nb];
			}
		}
		if ($pick !== null) {
			$pick['d'] = round($pick['d'], 3);
		}
		return $pick;
	}

	public static function weekday(int $n): int {
		return (int)gmdate('N', strtotime(Echoes::day($n) . ' 12:00 UTC'));
	}

	public static function median(array $v): float {
		if ($v === []) {
			return 0.0;
		}
		sort($v);
		$n = count($v);
		return $n % 2 ? (float)$v[intdiv($n, 2)] : ($v[$n / 2 - 1] + $v[$n / 2]) / 2;
	}

	private static function dot(array $a, array $b): float {
		$s = 0.0;
		foreach ($a as $i => $v) {
			$s += $v * $b[$i];
		}
		return $s;
	}

	private static function dist2(array $a, array $b): float {
		$s = 0.0;
		foreach ($a as $i => $v) {
			$d = $v - $b[$i];
			$s += $d * $d;
		}
		return $s;
	}

	/** best of a few runs with seeded k-means++ starts: the same days always give the same groups. @return array{0:list<int>,1:list<list<float>>} */
	public static function kmeans(array $pts, int $k): array {
		$n = count($pts);
		$dim = count($pts[0]);
		// PHP 8.1: no Randomizer yet; the seed is released again below
		mt_srand(20261230);
		$best = null;
		for ($run = 0; $run < 6; $run++) {
			$cen = [$pts[mt_rand(0, $n - 1)]];
			while (count($cen) < $k) {
				$d = array_map(static fn (array $p): float => min(array_map(static fn (array $c): float => self::dist2($p, $c), $cen)), $pts);
				$pick = mt_rand(0, 1000000) / 1000000 * array_sum($d);
				$at = 0;
				foreach ($d as $i => $v) {
					$pick -= $v;
					$at = $i;
					if ($pick <= 0 && $v > 0) {
						break;
					}
				}
				$cen[] = $pts[$at];
			}
			$lab = [];
			for ($it = 0; $it < 40; $it++) {
				$new = [];
				foreach ($pts as $p) {
					$g = 0;
					$min = INF;
					foreach ($cen as $c => $q) {
						$d = self::dist2($p, $q);
						if ($d < $min) {
							$min = $d;
							$g = $c;
						}
					}
					$new[] = $g;
				}
				if ($new === $lab) {
					break;
				}
				$lab = $new;
				$sum = array_fill(0, $k, array_fill(0, $dim, 0.0));
				$cnt = array_fill(0, $k, 0);
				foreach ($pts as $i => $p) {
					$cnt[$lab[$i]]++;
					foreach ($p as $j => $v) {
						$sum[$lab[$i]][$j] += $v;
					}
				}
				foreach ($cen as $c => $_) {
					if ($cnt[$c] > 0) {
						$cen[$c] = array_map(static fn (float $s): float => $s / $cnt[$c], $sum[$c]);
					}
				}
			}
			$cost = 0.0;
			foreach ($pts as $i => $p) {
				$cost += self::dist2($p, $cen[$lab[$i]]);
			}
			if ($best === null || $cost < $best[0] - 1e-9) {
				$best = [$cost, $lab, $cen];
			}
		}
		mt_srand();
		return [$best[1], $best[2]];
	}

	/** mean silhouette of an evenly spaced sample against the whole sample; 1 = far apart, 0 = overlapping */
	public static function silhouette(array $pts, array $lab, int $k): float {
		$n = count($pts);
		$m = min($n, self::SAMPLE);
		$idx = [];
		for ($i = 0; $i < $m; $i++) {
			$idx[] = intdiv($i * $n, $m);
		}
		$total = 0.0;
		foreach ($idx as $i) {
			$sum = array_fill(0, $k, 0.0);
			$cnt = array_fill(0, $k, 0);
			foreach ($idx as $j) {
				if ($i !== $j) {
					$sum[$lab[$j]] += sqrt(self::dist2($pts[$i], $pts[$j]));
					$cnt[$lab[$j]]++;
				}
			}
			if ($cnt[$lab[$i]] === 0) {
				continue;
			}
			$a = $sum[$lab[$i]] / $cnt[$lab[$i]];
			$b = INF;
			for ($g = 0; $g < $k; $g++) {
				if ($g !== $lab[$i] && $cnt[$g] > 0) {
					$b = min($b, $sum[$g] / $cnt[$g]);
				}
			}
			if ($b !== INF && max($a, $b) > 0) {
				$total += ($b - $a) / max($a, $b);
			}
		}
		return $total / $m;
	}

	/**
	 * Two directions for the flat map: first those that keep the group middles apart, then (with only two groups or middles
	 * on one line) the widest spread of the days that is left.
	 * @return array{0:list<float>,1:list<float>}
	 */
	public static function plane(array $pts, array $cen, array $sizes): array {
		$dim = count($pts[0]);
		$cov = static function (array $vecs, array $w) use ($dim): array {
			$m = array_fill(0, $dim, array_fill(0, $dim, 0.0));
			$mean = array_fill(0, $dim, 0.0);
			$sw = array_sum($w);
			foreach ($vecs as $i => $v) {
				for ($a = 0; $a < $dim; $a++) {
					$mean[$a] += $w[$i] * $v[$a] / $sw;
				}
			}
			foreach ($vecs as $i => $v) {
				for ($a = 0; $a < $dim; $a++) {
					for ($b = 0; $b < $dim; $b++) {
						$m[$a][$b] += $w[$i] * ($v[$a] - $mean[$a]) * ($v[$b] - $mean[$b]) / $sw;
					}
				}
			}
			return $m;
		};
		$between = $cov($cen, $sizes);
		$spread = $cov($pts, array_fill(0, count($pts), 1));
		$axis = static function (array $m, ?array $not) use ($dim): ?array {
			$v = [];
			for ($a = 0; $a < $dim; $a++) {
				$v[] = 1.0 / ($a + 1.3);
			}
			for ($it = 0; $it < 200; $it++) {
				if ($not !== null) {
					$d = self::dot($v, $not);
					foreach ($v as $a => $x) {
						$v[$a] = $x - $d * $not[$a];
					}
				}
				$len = sqrt(self::dot($v, $v));
				if ($len < 1e-9) {
					return null;
				}
				$v = array_map(static fn (float $x): float => $x / $len, $v);
				if ($it < 199) {
					$v = array_map(static fn (array $row): float => self::dot($row, $v), $m);
				}
			}
			return $v;
		};
		$unit = static fn (int $j): array => array_map(static fn (int $a): float => $a === $j ? 1.0 : 0.0, range(0, $dim - 1));
		$x = $axis($between, null) ?? $axis($spread, null) ?? $unit(0);
		$y = $axis($between, $x) ?? $axis($spread, $x) ?? $unit(1);
		return [$x, $y];
	}
}
