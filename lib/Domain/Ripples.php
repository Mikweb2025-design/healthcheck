<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/**
 * Ripples: how long something stays visible in the daily values. Pure.
 *
 * A "stone" is a kind of day found in the person's own data (a short night, a long workout, a day with many steps) or noted by
 * them (a habit tag). All such days are laid on top of each other with the day itself as day 0, from three days before to seven
 * days after. Every value is read against the median of the four weeks before (days -31 to -4, so the days shown are not part of
 * it). The middle over all events is compared with what the same number of days picked by chance from the same history looks
 * like (seeded resampling, 2.5th to 97.5th percentile): only what lies outside that band, and is large enough to matter, counts.
 * An observation about days that already happened: other things may differ on such days, so it is no proof of cause and never a
 * diagnosis.
 */
final class Ripples {
	public const BEFORE = 3;
	public const AFTER = 7;
	/** days of the baseline, ending the day before the first day shown */
	public const BASELINE = 28;
	public const BASELINE_MIN = 10;
	/** fewer events than this give no curve */
	public const MIN_EVENTS = 5;
	/** values an offset needs for a middle */
	public const MIN_POINT = 4;
	/** events of the same kind closer than this to the previous kept one belong to it */
	public const APART = 4;
	public const MAX_EVENTS = 120;
	/** history read at most, and the shortest history that is worked with */
	public const HISTORY = 1095;
	public const MIN_HISTORY = 42;
	public const DRAWS = 400;
	/** metric => [smallest change that counts, plausible low, plausible high] */
	public const METRICS = [
		'resting_hr' => [1.5, 25, 150],
		'hrv' => [3.0, 3, 300],
		'sleep_total' => [20.0, 60, 960],
		'steps' => [1000.0, 100, 100000],
		'spo2_avg' => [0.5, 70, 100],
	];
	/** stones found in the data; the metric that defines one is no finding on day 0 */
	public const AUTO = ['short_night' => 'sleep_total', 'long_workout' => null, 'many_steps' => 'steps'];

	/**
	 * @param list<array<string,mixed>> $rows day rows (day + the metric columns)
	 * @param list<array{day:string,duration_min:float|int}> $workouts
	 * @param array<string,list<string>> $habits day => tags
	 */
	public static function build(array $rows, array $workouts, array $habits, string $today, ?string $trigger = null): array {
		$now = Echoes::num($today);
		$val = [];
		$first = null;
		$end = null;
		foreach ($rows as $r) {
			$i = Echoes::num((string)$r['day']);
			if ($i >= $now || $i < $now - self::HISTORY) {
				continue;
			}
			foreach (self::METRICS as $m => [, $lo, $hi]) {
				$v = $r[$m] ?? null;
				if ($v !== null && $m === 'spo2_avg' && $v <= 1.5) {
					$v *= 100;
				}
				if ($v !== null && $v >= $lo && $v <= $hi) {
					$val[$m][$i] = (float)$v;
					$first = $first === null ? $i : min($first, $i);
					$end = $end === null ? $i : max($end, $i);
				}
			}
		}
		$out = ['today' => $today, 'status' => 'nodata', 'before' => self::BEFORE, 'after' => self::AFTER, 'min' => self::MIN_EVENTS,
			'from' => null, 'to' => null, 'have' => 0, 'need' => self::MIN_HISTORY, 'triggers' => [], 'trigger' => null, 'rule' => null,
			'metrics' => [], 'events' => [], 'count' => 0, 'lead' => null];
		if ($end === null) {
			return $out;
		}
		$out['from'] = Echoes::day($first);
		$out['to'] = Echoes::day($end);
		$out['have'] = $end - $first + 1;
		if ($out['have'] < self::MIN_HISTORY) {
			$out['status'] = 'history';
			return $out;
		}

		$found = self::stones($val, $workouts, $habits, $first, $now);
		foreach ($found as $id => [$days, $rule]) {
			$out['triggers'][] = ['id' => $id, 'n' => count($days), 'rule' => $rule];
		}
		$ids = array_keys($found);
		if ($trigger === null || !isset($found[$trigger])) {
			$trigger = null;
			foreach ($ids as $id) {
				if (count($found[$id][0]) >= self::MIN_EVENTS) {
					$trigger = $id;
					break;
				}
			}
			if ($trigger === null) {
				$out['status'] = 'noevents';
				return $out;
			}
		}
		[$events, $rule] = $found[$trigger];
		$out['trigger'] = $trigger;
		$out['rule'] = $rule;
		$out['count'] = count($events);
		if (count($events) < self::MIN_EVENTS) {
			$out['status'] = 'few';
			$out['events'] = array_map(static fn (int $i): array => ['d' => Echoes::day($i)], array_reverse($events));
			return $out;
		}

		$own = self::AUTO[$trigger] ?? null;
		$isEvent = array_flip($events);
		$anchors = [];
		for ($i = $first; $i <= $end; $i++) {
			if (!isset($isEvent[$i])) {
				$anchors[] = $i;
			}
		}
		$rows = [];
		$lead = null;
		foreach (self::METRICS as $m => [$minChange]) {
			if (!isset($val[$m])) {
				continue;
			}
			$series = $val[$m];
			$cache = [];
			$rel = static function (int $i) use ($series, &$cache): ?array {
				if (!array_key_exists($i, $cache)) {
					$cache[$i] = self::relative($series, $i);
				}
				return $cache[$i];
			};
			$lines = [];
			foreach ($events as $e) {
				if (($l = $rel($e)) !== null) {
					$lines[$e] = $l;
				}
			}
			if (count($lines) < self::MIN_EVENTS) {
				continue;
			}
			$pool = [];
			foreach ($anchors as $a) {
				if (($l = $rel($a)) !== null) {
					$pool[] = $l[1];
				}
			}
			if (count($pool) < 20) {
				continue;
			}
			$mid = [];
			$n = [];
			for ($k = 0; $k <= self::BEFORE + self::AFTER; $k++) {
				$col = [];
				foreach ($lines as $l) {
					if ($l[1][$k] !== null) {
						$col[] = $l[1][$k];
					}
				}
				$n[] = count($col);
				$mid[] = count($col) >= self::MIN_POINT ? (float)Insights::median($col) : null;
			}
			[$lo, $hi] = self::chance($pool, count($lines), crc32($trigger . '|' . $m . '|' . $end));
			$row = ['id' => $m, 'n' => count($lines), 'own' => $own === $m, 'mid' => [], 'lo' => [], 'hi' => [], 'count' => $n, 'out' => []];
			for ($k = 0; $k <= self::BEFORE + self::AFTER; $k++) {
				$v = $mid[$k];
				$row['mid'][] = $v === null ? null : round($v, 2);
				$row['lo'][] = $lo[$k] === null ? null : round($lo[$k], 2);
				$row['hi'][] = $hi[$k] === null ? null : round($hi[$k], 2);
				$row['out'][] = $v !== null && $lo[$k] !== null && abs($v) >= $minChange && ($v > $hi[$k] || $v < $lo[$k]) ? ($v > 0 ? 1 : -1) : 0;
			}
			$row += self::reading($row, $minChange);
			$row['lines'] = [];
			foreach ($lines as $e => $l) {
				$row['lines'][] = ['d' => Echoes::day($e), 'base' => round($l[0], 2), 'v' => array_map(static fn (?float $x): ?float => $x === null ? null : round($x, 2), $l[1])];
			}
			$rows[] = $row;
			if ($row['peak'] !== null && ($lead === null || $row['strength'] > $lead['strength'])) {
				$lead = ['metric' => $m, 'strength' => $row['strength']];
			}
		}
		if ($rows === []) {
			$out['status'] = 'few';
			$out['events'] = array_map(static fn (int $i): array => ['d' => Echoes::day($i)], array_reverse($events));
			return $out;
		}
		$out['status'] = 'ok';
		$out['metrics'] = $rows;
		$out['lead'] = $lead['metric'] ?? null;
		$out['events'] = array_map(static fn (int $i): array => ['d' => Echoes::day($i)], array_reverse($events));
		return $out;
	}

	/** [baseline, differences for days -BEFORE..AFTER] of one anchor day, null without a baseline or any value after it */
	private static function relative(array $series, int $i): ?array {
		$b = [];
		for ($d = $i - self::BEFORE - self::BASELINE; $d < $i - self::BEFORE; $d++) {
			if (isset($series[$d])) {
				$b[] = $series[$d];
			}
		}
		if (count($b) < self::BASELINE_MIN) {
			return null;
		}
		$base = (float)Insights::median($b);
		$v = [];
		$any = false;
		for ($k = -self::BEFORE; $k <= self::AFTER; $k++) {
			$x = isset($series[$i + $k]) ? $series[$i + $k] - $base : null;
			$any = $any || ($x !== null && $k >= 0);
			$v[] = $x;
		}
		return $any ? [$base, $v] : null;
	}

	/** the 2.5th and 97.5th percentile of the middle of $n days picked by chance, per offset. Seeded: same data, same band. */
	private static function chance(array $pool, int $n, int $seed): array {
		mt_srand($seed);
		$max = count($pool) - 1;
		$width = self::BEFORE + self::AFTER;
		$mids = array_fill(0, $width + 1, []);
		for ($r = 0; $r < self::DRAWS; $r++) {
			$pick = [];
			for ($j = 0; $j < $n; $j++) {
				$pick[] = $pool[mt_rand(0, $max)];
			}
			for ($k = 0; $k <= $width; $k++) {
				$col = [];
				foreach ($pick as $p) {
					if ($p[$k] !== null) {
						$col[] = $p[$k];
					}
				}
				if (($c = count($col)) >= self::MIN_POINT) {
					sort($col);
					$h = $c >> 1;
					$mids[$k][] = $c % 2 ? $col[$h] : ($col[$h - 1] + $col[$h]) / 2;
				}
			}
		}
		mt_srand();
		$lo = [];
		$hi = [];
		foreach ($mids as $k => $a) {
			if (count($a) < self::DRAWS / 2) {
				$lo[$k] = $hi[$k] = null;
				continue;
			}
			sort($a);
			$lo[$k] = $a[(int)floor(0.025 * (count($a) - 1))];
			$hi[$k] = $a[(int)ceil(0.975 * (count($a) - 1))];
		}
		return [$lo, $hi];
	}

	/**
	 * What one curve says. The ripple starts on day 0 or 1 (a later first excursion is not tied to the stone and is not reported),
	 * lasts while the following days stay outside the chance band on the same side (one quiet day in between is allowed), and
	 * "back" is the first day after it.
	 */
	private static function reading(array $row, float $minChange): array {
		$o = self::BEFORE;
		$none = ['peak' => null, 'peakDay' => null, 'first' => null, 'last' => null, 'back' => null, 'dir' => 0, 'strength' => 0.0, 'already' => false];
		$start = null;
		foreach ($row['own'] ? [1] : [0, 1] as $k) {
			if ($row['out'][$o + $k] !== 0) {
				$start = $k;
				break;
			}
		}
		if ($start === null) {
			return $none;
		}
		$dir = $row['out'][$o + $start];
		$last = $start;
		for ($k = $start + 1; $k <= self::AFTER; $k++) {
			if ($row['out'][$o + $k] === $dir) {
				if ($k - $last > 2) {
					break;
				}
				$last = $k;
			}
		}
		$peak = 0.0;
		$peakDay = $start;
		for ($k = $start; $k <= $last; $k++) {
			$v = $row['mid'][$o + $k];
			if ($v !== null && $v * $dir > abs($peak)) {
				$peak = $v;
				$peakDay = $k;
			}
		}
		$already = false;
		for ($k = -self::BEFORE; $k < 0; $k++) {
			$already = $already || $row['out'][$o + $k] === $dir;
		}
		return ['peak' => $peak, 'peakDay' => $peakDay, 'first' => $start, 'last' => $last, 'back' => $last < self::AFTER ? $last + 1 : null,
			'dir' => $dir, 'strength' => round(abs($peak) / $minChange * (1 + 0.25 * ($last - $start)), 3), 'already' => $already];
	}

	/** of days that follow each other only the first counts */
	private static function apart(array $days): array {
		sort($days);
		$out = [];
		$prev = null;
		foreach ($days as $d) {
			if ($prev === null || $d - $prev >= self::APART) {
				$out[] = $d;
			}
			$prev = $d;
		}
		return array_slice($out, -self::MAX_EVENTS);
	}

	/** @return array<string,array{0:list<int>,1:array<string,float|int>}> id => [event days, the rule that found them] */
	private static function stones(array $val, array $workouts, array $habits, int $first, int $now): array {
		$found = [];
		$unusual = static function (string $m, callable $is) use ($val): array {
			$days = [];
			foreach ($val[$m] ?? [] as $i => $v) {
				$b = [];
				for ($d = $i - self::BASELINE; $d < $i; $d++) {
					if (isset($val[$m][$d])) {
						$b[] = $val[$m][$d];
					}
				}
				if (count($b) >= self::BASELINE_MIN && $is($v, (float)Insights::median($b))) {
					$days[] = $i;
				}
			}
			return $days;
		};
		if (isset($val['sleep_total'])) {
			$found['short_night'] = [self::apart($unusual('sleep_total', static fn (float $v, float $b): bool => $v <= $b - 60)), ['minutes' => 60]];
		}
		$min = [];
		foreach ($workouts as $w) {
			$i = Echoes::num((string)$w['day']);
			if ($i >= $first && $i < $now) {
				$min[$i] = ($min[$i] ?? 0) + (float)$w['duration_min'];
			}
		}
		if ($min !== []) {
			$sorted = array_values($min);
			sort($sorted);
			$limit = max(45, (int)round($sorted[(int)floor(0.7 * (count($sorted) - 1))]));
			$found['long_workout'] = [self::apart(array_keys(array_filter($min, static fn (float $v): bool => $v >= $limit))), ['minutes' => $limit]];
		}
		if (isset($val['steps'])) {
			$found['many_steps'] = [self::apart($unusual('steps', static fn (float $v, float $b): bool => $v >= max($b * 1.5, $b + 4000))), ['factor' => 1.5]];
		}
		$tags = [];
		foreach ($habits as $day => $list) {
			$i = Echoes::num((string)$day);
			if ($i < $first || $i >= $now) {
				continue;
			}
			foreach ($list as $tag) {
				if ($tag !== HabitTags::NONE) {
					$tags[$tag][] = $i;
				}
			}
		}
		uasort($tags, static fn (array $a, array $b): int => count($b) <=> count($a));
		foreach (array_slice($tags, 0, 12, true) as $tag => $days) {
			$found['t:' . $tag] = [self::apart($days), []];
		}
		return $found;
	}
}
