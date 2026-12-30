<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Service;

use OCA\HealthCheck\Domain\Constellations;
use OCA\HealthCheck\Domain\Insights;

/**
 * Constellations of one user, computed when the view opens from at most three years of daily values. Nothing is stored and nothing
 * of it goes to the AI context, summaries, webhooks, Home Assistant, share links or logs.
 */
class ConstellationService {
	public function __construct(private Store $store, private ImportService $import) {
	}

	public function overview(string $uid): array {
		$today = $this->import->today($uid);
		$from = Insights::addDays($today, -Constellations::HISTORY);
		return Constellations::build($this->store->metricRows($uid, $from), $this->store->workouts($uid, $from), $this->store->habits($uid, $from), $today);
	}
}
