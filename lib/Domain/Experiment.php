<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/**
 * Coin trial: a randomised self-experiment with one person. Pure.
 *
 * The days are grouped in pairs; for every pair a coin decides which day gets the change (A) and which stays as usual (B).
 * Because chance, not the person, chose the days, a difference between A and B days cannot come from picking the "good" days
 * for the change. The evaluation is the exact randomisation test: all 2^pairs ways the coins could have fallen are computed
 * and the observed difference is placed among them. No distribution is assumed. The result concerns one person, one period
 * and one primary value chosen before the start; it is not a diagnosis.
 */
final class Experiment {
	public const LEVERS = ['alcohol', 'caffeine', 'screen', 'earlier', 'walk', 'custom'];
	public const LENGTHS = [14, 20, 28];
	/** outcome => [days between the instruction and the value, +1 if higher is better, plausible low, plausible high] */
	public const OUTCOMES = [
		'sleep_total' => [1, 1, 30.0, 960.0],
		'sleep_deep' => [1, 1, 1.0, 400.0],
		'hrv' => [1, 1, 3.0, 300.0],
		'resting_hr' => [1, -1, 25.0, 150.0],
		'steps' => [0, 1, 1.0, 100000.0],
	];
	/** fewer complete pairs than this: no verdict */
	public const MIN_PAIRS = 6;
	public const CLEAR = 0.05;
	public const HINT = 0.15;
	public const BINS = 41;
	/** days after the last one after which an incomplete trial may be opened anyway */
	public const GRACE = 14;
	public const LABEL_MAX = 60;
	/** number of earlier day pairs needed to say what a trial could detect */
	private const NOISE_MIN = 10;
	/** pairs => t(0.975, pairs-1) + t(0.80, pairs-1) */
	private const POWER_T = [7 => 3.353, 10 => 3.145, 14 => 3.030];

	/** @return array<string,mixed>|null the checked plan, without start date and coins */
	public static function sanitize(mixed $lever, mixed $label, mixed $outcome, mixed $days): ?array {
		if (!is_string($lever) || !in_array($lever, self::LEVERS, true) || !is_string($outcome) || !isset(self::OUTCOMES[$outcome])) {
			return null;
		}
		if (!is_numeric($days) || !in_array((int)$days, self::LENGTHS, true)) {
			return null;
		}
		$clean = '';
		if ($lever === 'custom') {
			$clean = is_string($label) && mb_check_encoding($label, 'UTF-8') ? trim((string)preg_replace('/[\p{C}\s]+/u', ' ', $label)) : '';
			$clean = mb_substr($clean, 0, self::LABEL_MAX);
			if ($clean === '') {
				return null;
			}
		}
		return ['lever' => $lever, 'label' => $clean, 'outcome' => $outcome, 'days' => (int)$days];
	}

	/** @param callable():int $coin returns 0 or 1 */
	public static function draw(int $days, callable $coin): string {
		$bits = '';
		for ($i = 0; $i < intdiv($days, 2); $i++) {
			$bits .= $coin() === 1 ? '1' : '0';
		}
		return $bits;
	}

	/** side of the day with this index (0 = first day): "A" = the change, "B" = as usual */
	public static function side(string $bits, int $i): string {
		return (($bits[intdiv($i, 2)] === '1') === ($i % 2 === 0)) ? 'A' : 'B';
	}

	/** a stored plan that can be used, or null */
	public static function stored(mixed $p): ?array {
		if (!is_array($p)) {
			return null;
		}
		$c = self::sanitize($p['lever'] ?? null, $p['label'] ?? '', $p['outcome'] ?? null, $p['days'] ?? null);
		if ($c === null || !is_string($p['start'] ?? null) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $p['start'])
			|| !is_string($p['bits'] ?? null) || !preg_match('/^[01]+$/', $p['bits']) || strlen($p['bits']) !== intdiv($c['days'], 2)) {
			return null;
		}
		$c['start'] = $p['start'];
		$c['bits'] = $p['bits'];
		$c['off'] = array_values(array_filter(is_array($p['off'] ?? null) ? $p['off'] : [], 'is_string'));
		return $c;
	}

	public static function lastDay(array $plan): string {
		return Insights::addDays($plan['start'], $plan['days'] - 1);
	}

	/** the day whose end brings the last value */
	public static function sealedUntil(array $plan): string {
		return Insights::addDays(self::lastDay($plan), self::OUTCOMES[$plan['outcome']][0]);
	}

	/**
	 * What the person may see while the trial runs: the envelopes up to today and no measured value at all.
	 * @param list<array> $rows daily rows from the start on
	 */
	public static function progress(array $plan, array $rows, string $today): array {
		$by = self::byDay($rows);
		$out = [];
		for ($i = 0; $i < $plan['days']; $i++) {
			$d = Insights::addDays($plan['start'], $i);
			$open = $d <= $today;
			$out[] = ['day' => $d, 'side' => $open ? self::side($plan['bits'], $i) : null, 'off' => in_array($d, $plan['off'], true),
				'today' => $d === $today, 'future' => !$open];
		}
		$sealed = self::sealedUntil($plan);
		$pairs = count(self::pairs($plan, $by, $plan['outcome'], $today));
		$phase = $today < $plan['start'] ? 'waiting' : ($today <= self::lastDay($plan) ? 'running' : ($today <= $sealed ? 'sealing' : 'ready'));
		return [
			'lever' => $plan['lever'], 'label' => $plan['label'], 'outcome' => $plan['outcome'], 'days' => $plan['days'],
			'start' => $plan['start'], 'end' => self::lastDay($plan), 'unseals' => Insights::addDays($sealed, 1), 'phase' => $phase,
			'dayNo' => max(0, min($plan['days'], self::between($plan['start'], $today) + 1)),
			'envelopes' => $out, 'completePairs' => $pairs, 'pairs' => intdiv($plan['days'], 2), 'minPairs' => self::MIN_PAIRS,
			'canOpen' => $phase === 'ready' && ($pairs >= self::MIN_PAIRS || $today > Insights::addDays($sealed, self::GRACE)),
		];
	}

	/** the opened envelope: computed once and kept as it was */
	public static function evaluate(array $plan, array $rows, string $today): array {
		$by = self::byDay($rows);
		$outcome = $plan['outcome'];
		$pairs = self::pairs($plan, $by, $outcome, $today);
		$r = self::test(array_column($pairs, 'diff'));
		$off = $plan['off'];
		$followed = null;
		if ($off !== []) {
			$kept = array_values(array_filter($pairs, fn ($p) => !in_array($p['a'], $off, true) && !in_array($p['b'], $off, true)));
			$f = self::test(array_column($kept, 'diff'));
			$followed = ['k' => $f['k'], 'effect' => $f['effect'], 'p' => $f['p']];
		}
		$others = [];
		foreach (array_keys(self::OUTCOMES) as $o) {
			if ($o === $outcome) {
				continue;
			}
			$q = self::pairs($plan, $by, $o, $today);
			if (count($q) >= self::MIN_PAIRS) {
				$others[] = ['outcome' => $o, 'k' => count($q), 'a' => self::mean(array_column($q, 'va')), 'b' => self::mean(array_column($q, 'vb')),
					'effect' => self::mean(array_column($q, 'diff'))];
			}
		}
		return [
			'lever' => $plan['lever'], 'label' => $plan['label'], 'outcome' => $outcome, 'days' => $plan['days'],
			'start' => $plan['start'], 'end' => self::lastDay($plan), 'opened' => $today, 'offDays' => count($off),
			'planned' => intdiv($plan['days'], 2),
			'a' => $pairs === [] ? null : self::mean(array_column($pairs, 'va')),
			'b' => $pairs === [] ? null : self::mean(array_column($pairs, 'vb')),
			'list' => array_map(fn ($p) => ['a' => $p['a'], 'b' => $p['b'], 'va' => $p['va'], 'vb' => $p['vb'], 'diff' => round($p['diff'], 2), 'first' => $p['a'] < $p['b'] ? 'A' : 'B'], $pairs),
			'followed' => $followed, 'others' => $others, 'better' => self::OUTCOMES[$outcome][1],
		] + $r;
	}

	/**
	 * Exact randomisation test on the within-pair differences A - B: every pattern of signs is one way the coins could have fallen.
	 * @param list<float> $diffs
	 */
	public static function test(array $diffs): array {
		$k = count($diffs);
		if ($k < self::MIN_PAIRS) {
			return ['k' => $k, 'effect' => $k ? self::mean($diffs) : null, 'p' => null, 'ways' => null, 'extreme' => null, 'max' => null,
				'hist' => [], 'far' => [], 'verdict' => 'short'];
		}
		$sum = array_sum($diffs);
		$max = array_sum(array_map('abs', $diffs)) / $k;
		$hist = array_fill(0, self::BINS, 0);
		$far = array_fill(0, self::BINS, 0);
		$ways = 1 << $k;
		// all signed sums, built by doubling
		$sums = [0.0];
		foreach ($diffs as $d) {
			$next = [];
			foreach ($sums as $s) {
				$next[] = $s + $d;
				$next[] = $s - $d;
			}
			$sums = $next;
		}
		$limit = abs($sum) - 1e-7 * max(1.0, abs($sum));
		$half = intdiv(self::BINS, 2);
		$extreme = 0;
		foreach ($sums as $s) {
			$bin = $max > 0 ? $half + (int)round($s / $k / $max * $half) : $half;
			$bin = max(0, min(self::BINS - 1, $bin));
			$hist[$bin]++;
			if (abs($s) >= $limit) {
				$extreme++;
				$far[$bin]++;
			}
		}
		$p = $extreme / $ways;
		return ['k' => $k, 'effect' => round($sum / $k, 2), 'p' => round($p, 4), 'ways' => $ways, 'extreme' => $extreme, 'max' => round($max, 2),
			'hist' => $hist, 'far' => $far, 'verdict' => $p <= self::CLEAR ? 'clear' : ($p <= self::HINT ? 'hint' : 'open')];
	}

	/**
	 * From the person's own day-to-day noise: the smallest true effect a trial of each length would find four times out of five.
	 * @param list<array> $rows daily rows before today
	 * @return array<int,float|null> days => size in the unit of the outcome
	 */
	public static function detectable(array $rows, string $outcome, string $today): array {
		$from = Insights::addDays($today, -90);
		$by = self::byDay($rows);
		$sq = 0.0;
		$n = 0;
		for ($d = $from; $d < $today; $d = Insights::addDays($d, 2)) {
			$next = Insights::addDays($d, 1);
			$x = self::value($by[$d] ?? null, $outcome);
			$y = $next < $today ? self::value($by[$next] ?? null, $outcome) : null;
			if ($x !== null && $y !== null) {
				$sq += ($x - $y) ** 2;
				$n++;
			}
		}
		$out = [];
		foreach (self::LENGTHS as $len) {
			$k = intdiv($len, 2);
			$out[$len] = $n >= self::NOISE_MIN && $sq > 0 ? round(self::POWER_T[$k] * sqrt($sq / $n) / sqrt($k), 1) : null;
		}
		return $out;
	}

	private static function pairs(array $plan, array $by, string $outcome, string $today): array {
		$lag = self::OUTCOMES[$outcome][0];
		$out = [];
		for ($i = 0; $i < intdiv($plan['days'], 2); $i++) {
			$side = [];
			for ($j = 2 * $i; $j < 2 * $i + 2; $j++) {
				$d = Insights::addDays($plan['start'], $j);
				$at = Insights::addDays($d, $lag);
				$v = $at < $today ? self::value($by[$at] ?? null, $outcome) : null; // today is still running
				if ($v !== null) {
					$side[self::side($plan['bits'], $j)] = [$d, $v];
				}
			}
			if (isset($side['A'], $side['B'])) {
				$out[] = ['a' => $side['A'][0], 'va' => $side['A'][1], 'b' => $side['B'][0], 'vb' => $side['B'][1], 'diff' => $side['A'][1] - $side['B'][1]];
			}
		}
		return $out;
	}

	private static function value(?array $row, string $outcome): ?float {
		$v = $row[$outcome] ?? null;
		[, , $lo, $hi] = self::OUTCOMES[$outcome];
		return is_numeric($v) && (float)$v >= $lo && (float)$v <= $hi ? (float)$v : null;
	}

	private static function byDay(array $rows): array {
		$by = [];
		foreach ($rows as $r) {
			$by[(string)$r['day']] = $r;
		}
		return $by;
	}

	private static function mean(array $v): float {
		return round(array_sum($v) / max(1, count($v)), 2);
	}

	private static function between(string $from, string $to): int {
		$tz = new \DateTimeZone('UTC');
		$d = (new \DateTimeImmutable($from, $tz))->diff(new \DateTimeImmutable($to, $tz));
		return $d->invert ? -$d->days : $d->days;
	}
}
