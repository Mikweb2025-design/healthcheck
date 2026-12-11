<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/** Quiet hours of notifications: a local time window that may cross midnight ("22:00" to "08:00"). Pure. */
final class QuietHours {
	public const DEFAULT_FROM = '22:00';
	public const DEFAULT_TO = '08:00';

	/** "22:15" -> minutes after midnight, null if not a time */
	public static function minutes(mixed $hhmm): ?int {
		if (!is_string($hhmm) || !preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', trim($hhmm), $m)) {
			return null;
		}
		return (int)$m[1] * 60 + (int)$m[2];
	}

	/** normalised "HH:MM" or null */
	public static function clean(mixed $hhmm): ?string {
		$m = self::minutes($hhmm);
		return $m === null ? null : sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
	}

	/** equal times mean "no quiet hours" */
	public static function isQuiet(\DateTimeImmutable $local, string $from, string $to): bool {
		$f = self::minutes($from);
		$t = self::minutes($to);
		if ($f === null || $t === null || $f === $t) {
			return false;
		}
		$now = (int)$local->format('G') * 60 + (int)$local->format('i');
		return $f < $t ? ($now >= $f && $now < $t) : ($now >= $f || $now < $t);
	}
}
