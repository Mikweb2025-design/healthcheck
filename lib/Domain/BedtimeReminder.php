<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/**
 * Evening reminder of the Sleep Coach: one notification per night at the wind-down time (local time of the user), never repeated,
 * skipped while snoozed. Pure rules; the background job feeds it.
 */
final class BedtimeReminder {
	/** the job runs every 15 minutes: a reminder is still sent up to this long after the wind-down time */
	public const GRACE_MIN = 60;
	public const SNOOZE_DAYS = [1, 7];

	/** "22:15" -> minutes after midnight, null if not a time */
	public static function minutes(?string $hhmm): ?int {
		if ($hhmm === null || !preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', trim($hhmm), $m)) {
			return null;
		}
		return (int)$m[1] * 60 + (int)$m[2];
	}

	/** the evening a night belongs to: before the wind-down time of a night that began yesterday evening it is yesterday's date */
	public static function nightKey(\DateTimeImmutable $local, int $windDownMin): string {
		$now = (int)$local->format('G') * 60 + (int)$local->format('i');
		$diff = ($now - $windDownMin + 1440) % 1440;
		return $local->modify('-' . $diff . ' minutes')->format('Y-m-d');
	}

	/**
	 * @param \DateTimeImmutable $local now in the user's time zone
	 * @param ?string $windDown wind-down time of tonight ("22:15"), null when the Sleep Coach has no suggestion
	 * @param ?string $lastKey night key of the last reminder that was sent
	 * @param int $snoozeUntil unix time until which reminders are paused (0 = not snoozed)
	 */
	public static function due(\DateTimeImmutable $local, ?string $windDown, ?string $lastKey, int $snoozeUntil = 0, int $graceMin = self::GRACE_MIN): bool {
		$wd = self::minutes($windDown);
		if ($wd === null || $local->getTimestamp() < $snoozeUntil) {
			return false;
		}
		$now = (int)$local->format('G') * 60 + (int)$local->format('i');
		if (($now - $wd + 1440) % 1440 >= $graceMin) {
			return false;
		}
		return $lastKey !== self::nightKey($local, $wd);
	}

	/** snooze length in days (1 = skip tonight, 7 = a week; 0 clears it) */
	public static function snoozeUntil(int $now, mixed $days): ?int {
		$d = is_numeric($days) ? (int)$days : -1;
		if ($d === 0) {
			return 0;
		}
		return in_array($d, self::SNOOZE_DAYS, true) ? $now + $d * 86400 : null;
	}
}
