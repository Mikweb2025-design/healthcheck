<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/** When the daily summary webhook is due, and the checks of its settings. Pure. */
final class DailyHook {
	public const DEFAULT_HOUR = 7;

	/** once per local day, from the chosen hour on, and only when there is data from yesterday or today */
	public static function due(\DateTimeImmutable $local, ?string $lastSentDay, int $hour, ?string $newestDay): bool {
		$today = $local->format('Y-m-d');
		if ($lastSentDay === $today || (int)$local->format('G') < $hour || $newestDay === null) {
			return false;
		}
		return $newestDay >= Insights::addDays($today, -1);
	}

	public static function hour(mixed $v): ?int {
		return is_numeric($v) && (float)$v == (int)$v && (int)$v >= 0 && (int)$v <= 23 ? (int)$v : null;
	}
}
