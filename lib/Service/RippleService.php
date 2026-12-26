<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Service;

use OCA\HealthCheck\Domain\Insights;
use OCA\HealthCheck\Domain\Ripples;

/**
 * Ripples of one user, computed when the view opens from at most three years of daily values. Nothing is stored and nothing of it
 * goes to the AI context, summaries, webhooks, Home Assistant, share links or logs.
 */
class RippleService {
	public function __construct(private Store $store, private ImportService $import) {
	}

	public function overview(string $uid, ?string $trigger): array {
		$today = $this->import->today($uid);
		$from = Insights::addDays($today, -Ripples::HISTORY);
		return Ripples::build($this->store->metricRows($uid, $from), $this->store->workouts($uid, $from), $this->store->habits($uid, $from), $today, $trigger);
	}
}
