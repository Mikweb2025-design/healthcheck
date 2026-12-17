<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Service;

use OCA\HealthCheck\Domain\Records;

/**
 * Personal bests of one user. Computed on request from the person's own daily rows and workouts, never stored, and never part of the AI
 * context, the chat, the daily summary, a webhook, Home Assistant, a share link or the logs.
 */
class RecordsService {
	public function __construct(private Store $store, private Settings $settings, private ImportService $import) {
	}

	public function overview(string $uid): array {
		return Records::build($this->store->days($uid), $this->store->workouts($uid), $this->settings->goals($uid)['steps'], $this->import->today($uid));
	}
}
