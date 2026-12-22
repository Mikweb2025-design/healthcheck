<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Service;

use OCA\HealthCheck\Domain\BodyClock;
use OCA\HealthCheck\Domain\Insights;

/**
 * Body clock ("Innere Uhr") of one user, computed when the view opens from the stored nights, workouts and pushed step samples.
 * Nothing is stored and nothing of it goes to the AI context, summaries, webhooks, Home Assistant, share links or logs.
 */
class ClockService {
	/** step samples read at most (the phone sends 24 to a few hundred a day) */
	private const MAX_STEPS = 60000;

	public function __construct(private Store $store, private ImportService $import, private Settings $settings) {
	}

	public function overview(string $uid): array {
		$today = $this->import->today($uid);
		$tz = $this->settings->tz($uid);
		$from = (new \DateTimeImmutable(Insights::addDays($today, 1 - BodyClock::WINDOW) . ' 00:00:00', new \DateTimeZone($tz)))->getTimestamp();
		return BodyClock::build(
			$this->store->nightRows($uid, Insights::addDays($today, -BodyClock::HISTORY_DAYS)),
			$this->store->workouts($uid, Insights::addDays($today, -BodyClock::WORKOUT_DAYS)),
			$this->store->stepSamples($uid, $from, self::MAX_STEPS),
			$today, $tz);
	}
}
