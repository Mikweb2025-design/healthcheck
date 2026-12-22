<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/**
 * Body clock ("Innere Uhr" / "Orologio interno"): the person's own 24-hour rhythm from the stored start and end of every night,
 * plus the hours in which they usually move. Pure, no AI, descriptive only.
 *
 *  - Night: the main sleep block of a daily row. The stored stage segments are split where nothing was slept for more than two hours,
 *    so an afternoon nap that belongs to the same day does not stretch the night; at least 3 h asleep. One night per wake-up day.
 *  - Times are wall-clock minutes of day (0..1439) in the account's time zone with the offset valid at that very moment, so summer
 *    time is right for every night. The offset of the phone is not stored: a trip to another time zone shows up as shifted nights.
 *  - All averages are circular (mean of unit vectors), so 23:50 and 00:10 meet at midnight. Spread = circular standard deviation.
 *  - Window: 28 days, at least MIN_NIGHTS nights. Work days / free days by wake-up day (Sat, Sun = free), like the Sleep Coach.
 *    Social jet lag = middle of sleep on free days minus work days, signed, needs MIN_WORK and MIN_FREE nights.
 *  - Runs of three or more nights in a row at least three hours off the window's circular median (a trip, shifts, holidays) are set
 *    aside from the numbers, but only when they are at most a third of the window; they stay visible and are named.
 *  - A shift against the four weeks before counts only from 20 minutes and beyond twice its standard error.
 */
final class BodyClock {
	public const WINDOW = 28;
	public const MIN_NIGHTS = 14;
	public const MIN_WORK = 5;
	public const MIN_FREE = 3;
	public const FRAMES = 26;
	public const HISTORY_DAYS = 400;
	public const MIN_ASLEEP = 180;
	public const NAP_GAP = 120;
	/** a longer block is a recording error, not a night */
	public const MAX_BLOCK = 18 * 60;
	public const FAR = 180;
	public const MIN_STEP_DAYS = 7;
	public const MIN_WORKOUTS = 5;
	public const WORKOUT_DAYS = 84;
	/** longest step sample that still says something about the hour (daily totals do not) */
	public const MAX_SAMPLE_S = 7200;
	private const DAY = 1440;

	/**
	 * @param list<array> $rows daily rows (day, sleep_total, sleep_start, sleep_end, sleep_seg)
	 * @param list<array> $workouts start_ts, end_ts
	 * @param iterable<array{0:int,1:int,2:float,3:string}> $steps start, end, count, source
	 */
	public static function build(array $rows, array $workouts, iterable $steps, string $today, string $tz): array {
		$zone = self::zone($tz);
		$nights = array_values(array_filter(self::nights($rows, $zone), fn ($n) => $n['d'] <= $today));
		$out = ['today' => $today, 'tz' => $zone->getName(), 'minNights' => self::MIN_NIGHTS, 'minWork' => self::MIN_WORK, 'minFree' => self::MIN_FREE,
			'window' => self::WINDOW, 'status' => 'empty', 'asOf' => null, 'nights' => [], 'frames' => [], 'shift' => null, 'dst' => [], 'runs' => [],
			'finding' => ['key' => 'empty'], 'activity' => self::activity($steps, $workouts, $today, $zone)];
		if ($nights === []) {
			return $out;
		}
		$asOf = $nights[count($nights) - 1]['d'];
		$first = $nights[0]['d'];
		$frames = [];
		for ($k = 0; $k < self::FRAMES; $k++) {
			$to = Insights::addDays($asOf, -7 * $k);
			if ($k > 0 && $to < Insights::addDays($first, self::MIN_NIGHTS - 1)) {
				break;
			}
			$frames[] = self::window($nights, Insights::addDays($to, 1 - self::WINDOW), $to);
		}
		$now = $frames[0];
		$prev = $frames[4] ?? null;
		$prev = $prev !== null && $prev['status'] === 'ok' ? $prev : null;
		$shift = $now['status'] === 'ok' && $prev !== null ? self::shift($prev, $now) : null;
		$oldest = $frames[count($frames) - 1]['from'];
		$out['status'] = $now['status'];
		$out['asOf'] = $asOf;
		$out['shift'] = $shift;
		$out['runs'] = $now['runs'];
		$out['dst'] = self::clockChanges($zone, $prev === null ? $now['from'] : $prev['from'], $now['to']);
		$out['finding'] = self::finding($now, $prev, $shift);
		foreach ($nights as $n) {
			if ($n['d'] >= $oldest) {
				$out['nights'][] = $n;
			}
		}
		foreach (array_reverse($frames) as $f) {
			unset($f['runs']);
			$out['frames'][] = $f;
		}
		return $out;
	}

	private static function zone(string $tz): \DateTimeZone {
		try {
			return new \DateTimeZone($tz);
		} catch (\Throwable) {
			return new \DateTimeZone('UTC');
		}
	}

	/** @return list<array{d:string,s:int,e:int,m:int,len:int,free:bool}> one night per wake-up day, oldest first */
	public static function nights(array $rows, \DateTimeZone $zone): array {
		$best = [];
		foreach ($rows as $r) {
			$b = self::mainBlock($r);
			if ($b === null) {
				continue;
			}
			[$s, $e, $asleep] = $b;
			$end = (new \DateTimeImmutable('@' . $e))->setTimezone($zone);
			$d = $end->format('Y-m-d');
			if (isset($best[$d]) && $best[$d][0] >= $asleep) {
				continue;
			}
			$best[$d] = [$asleep, ['d' => $d, 's' => self::minuteOfDay($s, $zone), 'e' => self::minuteOfDay($e, $zone),
				'm' => self::minuteOfDay(intdiv($s + $e, 2), $zone), 'len' => intdiv($e - $s, 60), 'free' => (int)$end->format('N') >= 6]];
		}
		ksort($best);
		return array_values(array_column($best, 1));
	}

	/** @return ?array{0:int,1:int,2:int} start, end (unix) and minutes asleep of the longest sleep block */
	public static function mainBlock(array $r): ?array {
		$s = (int)($r['sleep_start'] ?? 0);
		$e = (int)($r['sleep_end'] ?? 0);
		$total = (int)($r['sleep_total'] ?? 0);
		if ($s <= 0 || $e <= $s || $total < self::MIN_ASLEEP) {
			return null;
		}
		$j = is_string($r['sleep_seg'] ?? null) ? json_decode($r['sleep_seg'], true) : null;
		$blocks = [];
		if (is_array($j) && is_array($j['seg'] ?? null) && is_numeric($j['t0'] ?? null)) {
			foreach ($j['seg'] as $g) {
				if (!is_array($g) || count($g) < 3 || $g[2] === 'a') {
					continue;
				}
				$a = (int)$g[0];
				$b = $a + (int)$g[1];
				$i = count($blocks) - 1;
				if ($i >= 0 && $a - $blocks[$i][1] <= self::NAP_GAP) {
					$blocks[$i][1] = max($blocks[$i][1], $b);
					$blocks[$i][2] += (int)$g[1];
				} else {
					$blocks[] = [$a, $b, (int)$g[1]];
				}
			}
		}
		if ($blocks !== []) {
			usort($blocks, fn ($x, $y) => [$y[2], $y[0]] <=> [$x[2], $x[0]]);
			[$a, $b, $asleep] = $blocks[0];
			return $asleep < self::MIN_ASLEEP || $b - $a > self::MAX_BLOCK ? null : [(int)$j['t0'] + $a * 60, (int)$j['t0'] + $b * 60, $asleep];
		}
		// no segments stored (older imports): the window only counts when it cannot hide a nap far away from the night
		return $e - $s > self::MAX_BLOCK * 60 || intdiv($e - $s, 60) - $total > self::NAP_GAP ? null : [$s, $e, $total];
	}

	private static function minuteOfDay(int $ts, \DateTimeZone $zone): int {
		$off = $zone->getOffset(new \DateTimeImmutable('@' . $ts));
		return intdiv(self::mod($ts + $off, 86400), 60);
	}

	private static function mod(int $a, int $n): int {
		return (($a % $n) + $n) % $n;
	}

	/* ---------- circular statistics on minutes of the day ---------- */

	/** signed way from $a to $b on the clock, -720..719 */
	public static function diff(float $a, float $b): float {
		$d = fmod($b - $a, self::DAY);
		return $d < -720 ? $d + self::DAY : ($d >= 720 ? $d - self::DAY : $d);
	}

	/** @param list<int|float> $v @return ?array{0:float,1:float} mean (0..1440) and resultant length R (0 scattered .. 1 identical) */
	public static function circMean(array $v): ?array {
		if ($v === []) {
			return null;
		}
		$x = $y = 0.0;
		foreach ($v as $m) {
			$a = $m / self::DAY * 2 * M_PI;
			$x += cos($a);
			$y += sin($a);
		}
		$n = count($v);
		$mean = atan2($y, $x) / (2 * M_PI) * self::DAY;
		return [$mean < 0 ? $mean + self::DAY : $mean, min(1.0, sqrt($x * $x + $y * $y) / $n)];
	}

	/** circular standard deviation in minutes */
	public static function circSd(float $r): float {
		return $r >= 1.0 ? 0.0 : sqrt(-2 * log(max($r, 1e-9))) * self::DAY / (2 * M_PI);
	}

	/** the reading with the smallest summed distance to all others */
	public static function circMedian(array $v): float {
		$best = 0.0;
		$sum = INF;
		foreach ($v as $a) {
			$s = 0.0;
			foreach ($v as $b) {
				$s += abs(self::diff($a, $b));
			}
			if ($s < $sum) {
				$sum = $s;
				$best = (float)$a;
			}
		}
		return $best;
	}

	private static function clock(float $m): int {
		return self::mod((int)round($m), self::DAY);
	}

	/* ---------- windows ---------- */

	/** @param list<array> $nights */
	public static function window(array $nights, string $from, string $to): array {
		$in = array_values(array_filter($nights, fn ($n) => $n['d'] >= $from && $n['d'] <= $to));
		$runs = self::runs($in);
		$aside = array_merge([], ...array_column($runs, 'days'));
		$setAside = $aside !== [] && count($aside) * 3 <= count($in) && count($in) - count($aside) >= self::MIN_NIGHTS;
		$used = $setAside ? array_values(array_filter($in, fn ($n) => !in_array($n['d'], $aside, true))) : $in;
		$f = ['from' => $from, 'to' => $to, 'n' => count($in), 'used' => count($used), 'status' => 'few', 'start' => null, 'end' => null, 'mid' => null, 'sd' => null,
			'work' => ['n' => 0, 'mid' => null], 'free' => ['n' => 0, 'mid' => null], 'jetlag' => null,
			'runs' => array_map(fn ($r) => ['from' => $r['days'][0], 'to' => $r['days'][count($r['days']) - 1], 'n' => count($r['days']), 'off' => $r['off'], 'setAside' => $setAside], $runs),
			'aside' => $setAside ? $aside : []];
		$groups = ['work' => [], 'free' => []];
		foreach ($used as $n) {
			$groups[$n['free'] ? 'free' : 'work'][] = $n['m'];
		}
		$f['work']['n'] = count($groups['work']);
		$f['free']['n'] = count($groups['free']);
		if (count($used) < self::MIN_NIGHTS) {
			return $f;
		}
		[$mid, $r] = self::circMean(array_column($used, 'm'));
		$sd = self::circSd($r);
		$f['sd'] = (int)round($sd);
		if ($r < 0.5) { // spread of about four and a half hours and more: an average time would describe no real night
			$f['status'] = 'scattered';
			return $f;
		}
		$f['status'] = 'ok';
		$f['mid'] = self::clock($mid);
		$f['start'] = self::clock(self::circMean(array_column($used, 's'))[0]);
		$f['end'] = self::clock(self::circMean(array_column($used, 'e'))[0]);
		if (count($groups['work']) >= self::MIN_WORK && count($groups['free']) >= self::MIN_FREE) {
			$w = self::circMean($groups['work'])[0];
			$h = self::circMean($groups['free'])[0];
			$f['work']['mid'] = self::clock($w);
			$f['free']['mid'] = self::clock($h);
			$f['jetlag'] = (int)round(self::diff($w, $h));
		}
		return $f;
	}

	/** nights in a row (gaps of one missing night allowed) that lie FAR or more to the same side of the window's median */
	private static function runs(array $in): array {
		if (count($in) < self::MIN_NIGHTS) {
			return [];
		}
		$med = self::circMedian(array_column($in, 'm'));
		$out = [];
		$cur = null;
		foreach ($in as $n) {
			$off = self::diff($med, $n['m']);
			$side = abs($off) >= self::FAR ? ($off > 0 ? 1 : -1) : 0;
			if ($cur !== null && $side === $cur['side'] && $n['d'] <= Insights::addDays($cur['days'][count($cur['days']) - 1], 2)) {
				$cur['days'][] = $n['d'];
				$cur['offs'][] = $off;
				continue;
			}
			if ($cur !== null && count($cur['days']) >= 3) {
				$out[] = $cur;
			}
			$cur = $side === 0 ? null : ['side' => $side, 'days' => [$n['d']], 'offs' => [$off]];
		}
		if ($cur !== null && count($cur['days']) >= 3) {
			$out[] = $cur;
		}
		return array_map(fn ($c) => ['days' => $c['days'], 'off' => (int)round(array_sum($c['offs']) / count($c['offs']))], $out);
	}

	/** @return array{min:int,clear:bool,sd:int} movement of the middle of sleep from $a to $b, and the change of the spread */
	public static function shift(array $a, array $b): array {
		$d = self::diff($a['mid'], $b['mid']);
		$se = sqrt($a['sd'] ** 2 / $a['used'] + $b['sd'] ** 2 / $b['used']);
		return ['min' => (int)round($d), 'clear' => abs($d) >= 20 && abs($d) >= 2 * $se, 'sd' => $b['sd'] - $a['sd']];
	}

	/** the one sentence at the top: a key and its numbers, worded by the browser */
	public static function finding(array $now, ?array $prev, ?array $shift): array {
		if ($now['status'] === 'few') {
			return ['key' => 'few', 'n' => $now['used']];
		}
		if ($now['status'] === 'scattered') {
			return ['key' => 'scattered', 'sd' => $now['sd']];
		}
		$moved = $shift !== null && $shift['clear'] ? ['key' => $shift['min'] > 0 ? 'later' : 'earlier', 'min' => abs($shift['min'])] : null;
		if ($moved !== null && $moved['min'] >= 30) {
			return $moved;
		}
		if ($now['jetlag'] !== null && abs($now['jetlag']) >= 45) {
			return ['key' => $now['jetlag'] > 0 ? 'jetlag' : 'jetlag_rev', 'min' => abs($now['jetlag'])];
		}
		if ($moved !== null) {
			return $moved;
		}
		if ($shift !== null && $prev !== null && abs($shift['sd']) >= 15 && max($now['sd'], $prev['sd']) >= 1.3 * min($now['sd'], $prev['sd'])) {
			return ['key' => $shift['sd'] > 0 ? 'looser' : 'steadier', 'sd' => $now['sd'], 'before' => $prev['sd']];
		}
		return ['key' => $prev === null ? 'alone' : 'steady', 'sd' => $now['sd']];
	}

	/** @return list<array{d:string,min:int}> changes of the clock (summer / winter time) between two days */
	public static function clockChanges(\DateTimeZone $zone, string $from, string $to): array {
		$a = (new \DateTimeImmutable($from . ' 00:00:00', $zone))->getTimestamp();
		$b = (new \DateTimeImmutable($to . ' 23:59:59', $zone))->getTimestamp();
		$tr = $zone->getTransitions($a, $b) ?: [];
		$out = [];
		for ($i = 1, $n = count($tr); $i < $n; $i++) { // the first entry is the state at $a
			$d = $tr[$i]['offset'] - $tr[$i - 1]['offset'];
			if ($d !== 0) {
				$out[] = ['d' => (new \DateTimeImmutable('@' . $tr[$i]['ts']))->setTimezone($zone)->format('Y-m-d'), 'min' => intdiv($d, 60)];
			}
		}
		return $out;
	}

	/* ---------- when the person moves ---------- */

	/**
	 * Average steps per clock hour of the last 28 days (per hour the source with the most, like the daily totals), or, without
	 * hourly steps, how many workouts of the last 12 weeks touched each hour. Peak = the three neighbouring hours with the most.
	 */
	public static function activity(iterable $steps, array $workouts, string $today, \DateTimeZone $zone): array {
		$from = Insights::addDays($today, 1 - self::WINDOW);
		$acc = [];
		$offsets = [];
		foreach ($steps as [$s, $e, $v, $src]) {
			$len = $e - $s;
			if ($v <= 0 || $len < 0 || $len > self::MAX_SAMPLE_S) {
				continue;
			}
			$t = $s;
			do {
				$q = intdiv($t, 900);
				$off = $offsets[$q] ??= $zone->getOffset(new \DateTimeImmutable('@' . $t));
				$local = $t + $off;
				$next = min($e, $t + 3600 - self::mod($local, 3600));
				$day = gmdate('Y-m-d', $local);
				if ($day >= $from && $day <= $today) {
					$h = intdiv(self::mod($local, 86400), 3600);
					$acc[$day][$h][$src] = ($acc[$day][$h][$src] ?? 0.0) + ($len === 0 ? $v : $v * ($next - $t) / $len);
				}
				$t = $next;
			} while ($t < $e);
		}
		if (count($acc) >= self::MIN_STEP_DAYS) {
			$hours = array_fill(0, 24, 0.0);
			foreach ($acc as $byHour) {
				foreach ($byHour as $h => $bySrc) {
					$hours[$h] += max($bySrc);
				}
			}
			return self::peak('steps', array_map(fn ($x) => (int)round($x / count($acc)), $hours), count($acc));
		}
		$since = Insights::addDays($today, 1 - self::WORKOUT_DAYS);
		$hours = array_fill(0, 24, 0);
		$n = 0;
		foreach ($workouts as $w) {
			$s = (int)$w['start_ts'];
			$e = min(max($s, (int)$w['end_ts'] - 1), $s + 86399);
			$day = (new \DateTimeImmutable('@' . $s))->setTimezone($zone)->format('Y-m-d');
			if ($day < $since || $day > $today) {
				continue;
			}
			$n++;
			$a = intdiv(self::minuteOfDay($s, $zone), 60);
			$b = intdiv(self::minuteOfDay($e, $zone), 60);
			for ($h = $a; ; $h = ($h + 1) % 24) {
				$hours[$h]++;
				if ($h === $b) {
					break;
				}
			}
		}
		if ($n >= self::MIN_WORKOUTS) {
			return self::peak('workouts', $hours, $n);
		}
		return ['kind' => 'none', 'hours' => [], 'n' => $n, 'days' => count($acc), 'peakFrom' => null, 'peakTo' => null];
	}

	private static function peak(string $kind, array $hours, int $n): array {
		$best = 0;
		$max = -1;
		for ($h = 0; $h < 24; $h++) {
			$s = $hours[$h] + $hours[($h + 1) % 24] + $hours[($h + 2) % 24];
			if ($s > $max) {
				$max = $s;
				$best = $h;
			}
		}
		return $max <= 0 ? ['kind' => 'none', 'hours' => [], 'n' => $n, 'days' => 0, 'peakFrom' => null, 'peakTo' => null]
			: ['kind' => $kind, 'hours' => array_values($hours), 'n' => $n, 'days' => $kind === 'steps' ? $n : 0, 'peakFrom' => $best * 60, 'peakTo' => (($best + 3) % 24) * 60];
	}
}
