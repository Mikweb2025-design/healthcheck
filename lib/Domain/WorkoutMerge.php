<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/**
 * A workout that arrives again: is it one we already have, and what has changed? The Android app sends everything since yesterday on
 * every sync, so most workouts come back unchanged, and some come back corrected (a permission granted later, a distance fixed).
 */
final class WorkoutMerge {
	/** the same workout may start this many seconds apart in two sources */
	public const NEAR_S = 120;

	/** @param list<array> $near stored workouts starting within NEAR_S; returns the one with the closest start, the same source first */
	public static function match(array $near, array $w): ?array {
		$best = null;
		$rank = null;
		foreach ($near as $old) {
			$r = [self::sameOrigin((string)($old['source'] ?? ''), (string)$w['source']) ? 0 : 1, abs((int)$old['start_ts'] - (int)$w['start_ts'])];
			if ($rank === null || $r < $rank) {
				$best = $old;
				$rank = $r;
			}
		}
		return $best;
	}

	/** the same source, or two names of the Android app (the phone was renamed or replaced) */
	public static function sameOrigin(string $old, string $new): bool {
		return $old === self::cut($new) || (str_starts_with($old, AndroidSync::SOURCE_PREFIX) && str_starts_with($new, AndroidSync::SOURCE_PREFIX));
	}

	/**
	 * Columns to write so that the stored workout says what the new one says. A value the new one does not have is kept.
	 * The start stays: the key of the workout and its calendar event were made from it.
	 *
	 * @return array<string,string|int|float> empty when nothing changed or the stored workout belongs to another source
	 */
	public static function changes(array $old, array $w): array {
		if (!self::sameOrigin((string)($old['source'] ?? ''), (string)$w['source'])) {
			return [];
		}
		$set = [];
		foreach (['activity', 'source'] as $c) {
			if ((string)($old[$c] ?? '') !== self::cut((string)$w[$c])) {
				$set[$c] = self::cut((string)$w[$c]);
			}
		}
		if ((int)$old['end_ts'] !== (int)$w['end_ts']) {
			$set['end_ts'] = (int)$w['end_ts'];
		}
		if (abs((float)$old['duration_min'] - (float)$w['duration_min']) >= 0.05) {
			$set['duration_min'] = (float)$w['duration_min'];
		}
		foreach (['distance_m', 'kcal', 'hr_avg'] as $c) {
			if (($w[$c] ?? null) !== null && (($old[$c] ?? null) === null || (int)$old[$c] !== (int)$w[$c])) {
				$set[$c] = (int)$w[$c];
			}
		}
		return $set;
	}

	private static function cut(string $s): string {
		return mb_strcut($s, 0, 64, 'UTF-8');
	}
}
