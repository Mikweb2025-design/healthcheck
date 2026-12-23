<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Service;

use OCA\HealthCheck\Domain\Echoes;
use OCA\HealthCheck\Domain\Insights;

/**
 * Echoes of one user, computed when the view opens from at most three years of daily values. Nothing is stored and nothing of it
 * goes to the AI context, summaries, webhooks, Home Assistant, share links or logs.
 */
class EchoService {
	public function __construct(private Store $store, private ImportService $import) {
	}

	public function overview(string $uid, int $window): array {
		$today = $this->import->today($uid);
		$from = Insights::addDays($today, -Echoes::HISTORY);
		return Echoes::build($this->store->metricRows($uid, $from), $this->store->workouts($uid, $from), $this->store->habits($uid, $from), $today, $window);
	}
}
