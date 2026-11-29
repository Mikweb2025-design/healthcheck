<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/**
 * Sleep stages of single nights and their averages: minutes and shares of deep, core (light) and REM sleep, time
 * awake, the hypnogram (if the source wrote stages), and 7/30-day averages against the own normal (the 90 nights
 * before the last 7). Works on the stored daily rows, so nights imported before 0.5.0 (totals only) count as well. Pure.
 */
final class SleepStages {
	public const STAGES = ['deep', 'core', 'rem'];
	public const NORMAL_DAYS = 90;

	/** stored hypnogram => ['t0' => int, 'seg' => list<[offset_min, length_min, code]>] or null */
	public static function decode(?string $seg): ?array {
		if ($seg === null || $seg === '') {
			return null;
		}
		$j = json_decode($seg, true);
		if (!is_array($j) || !is_int($j['t0'] ?? null) || !is_array($j['seg'] ?? null)) {
			return null;
		}
		$out = [];
		foreach ($j['seg'] as $s) {
			if (is_array($s) && count($s) === 3 && is_int($s[0]) && is_int($s[1]) && in_array($s[2], Aggregator::SEG_CODE, true)) {
				$out[] = [$s[0], $s[1], $s[2]];
			}
		}
		return $out === [] ? null : ['t0' => $j['t0'], 'seg' => $out];
	}

	/** minutes per stage letter of a hypnogram */
	public static function minutes(array $hyp): array {
		$m = array_fill_keys(array_values(Aggregator::SEG_CODE), 0);
		foreach ($hyp['seg'] as [$o, $l, $c]) {
			$m[$c] += $l;
		}
		return $m;
	}

	/** one night: totals, shares of the time asleep, hypnogram */
	public static function night(?array $row): ?array {
		if ($row === null || (int)($row['sleep_total'] ?? 0) <= 0) {
			return null;
		}
		$tot = (int)$row['sleep_total'];
		$share = [];
		foreach (self::STAGES as $s) {
			$v = $row['sleep_' . $s] ?? null;
			$share[$s] = $v === null ? null : round((int)$v / $tot, 3);
		}
		$hyp = self::decode($row['sleep_seg'] ?? null);
		return [
			'day' => $row['day'], 'start' => $row['sleep_start'] ?? null, 'end' => $row['sleep_end'] ?? null, 'total' => $tot,
			'deep' => $row['sleep_deep'] ?? null, 'core' => $row['sleep_core'] ?? null, 'rem' => $row['sleep_rem'] ?? null,
			'awake' => $row['sleep_awake'] ?? null, 'inbed' => $row['sleep_inbed'] ?? null,
			'share' => $share, 'staged' => $share['deep'] !== null || $share['rem'] !== null,
			'hypnogram' => $hyp, 'wake_ups' => $hyp === null ? null : count(array_filter($hyp['seg'], fn ($s) => $s[2] === 'a' && $s[1] >= 5)),
		];
	}

	/** averages over the nights with stages in [from, to] */
	public static function average(array $rows, string $from, string $to): ?array {
		$n = 0;
		$acc = ['total' => 0, 'deep' => 0, 'core' => 0, 'rem' => 0, 'awake' => 0];
		foreach (Insights::range($rows, $from, $to) as $r) {
			if ((int)($r['sleep_total'] ?? 0) <= 0 || ($r['sleep_deep'] ?? null) === null) {
				continue;
			}
			$n++;
			foreach ($acc as $k => $_) {
				$acc[$k] += (int)($r['sleep_' . $k] ?? 0);
			}
		}
		if ($n === 0) {
			return null;
		}
		$o = ['nights' => $n, 'from' => $from, 'to' => $to];
		foreach ($acc as $k => $v) {
			$o[$k] = (int)round($v / $n);
		}
		foreach (self::STAGES as $s) {
			$o[$s . '_share'] = $acc['total'] > 0 ? round($acc[$s] / $acc['total'], 3) : null;
		}
		return $o;
	}

	/** own normal of each share: median and the middle half (25th–75th percentile) of the nights before the last 7 */
	public static function normal(array $rows, string $day): ?array {
		$shares = array_fill_keys(self::STAGES, []);
		foreach (Insights::range($rows, Insights::addDays($day, -6 - self::NORMAL_DAYS), Insights::addDays($day, -7)) as $r) {
			$t = (int)($r['sleep_total'] ?? 0);
			if ($t <= 0 || ($r['sleep_deep'] ?? null) === null) {
				continue;
			}
			foreach (self::STAGES as $s) {
				$shares[$s][] = (int)($r['sleep_' . $s] ?? 0) / $t;
			}
		}
		if (count($shares['deep']) < 14) {
			return null;
		}
		$o = ['nights' => count($shares['deep'])];
		foreach (self::STAGES as $s) {
			$v = $shares[$s];
			sort($v);
			$q = fn (float $p) => $v[(int)floor($p * (count($v) - 1))];
			$o[$s] = ['median' => round((float)Insights::median($v), 3), 'lo' => round($q(0.25), 3), 'hi' => round($q(0.75), 3)];
		}
		return $o;
	}

	public static function summary(array $rows, ?string $day = null): array {
		$last = Insights::latestWith($rows, ['sleep_total'], $day);
		if ($last === null) {
			return ['has' => false];
		}
		$d = $last['day'];
		return [
			'has' => true,
			'last' => self::night($last),
			'avg7' => self::average($rows, Insights::addDays($d, -6), $d),
			'avg30' => self::average($rows, Insights::addDays($d, -29), $d),
			'normal' => self::normal($rows, $d),
		];
	}

	/** the last $n nights (newest last) with stages and hypnogram, for the per-night chart */
	public static function nights(array $rows, int $n = 7, ?string $day = null): array {
		$out = [];
		foreach (array_reverse($rows) as $r) {
			if ($day !== null && $r['day'] > $day) {
				continue;
			}
			$x = self::night($r);
			if ($x !== null) {
				$out[] = $x;
				if (count($out) >= $n) {
					break;
				}
			}
		}
		return array_reverse($out);
	}
}
