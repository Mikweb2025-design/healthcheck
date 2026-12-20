<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Service;

use OCA\HealthCheck\Domain\TurningPoints;

/**
 * Turning points ("Svolte") of one user: sustained level shifts in the person's own daily values, computed on request from the
 * daily rows, nothing stored and (like Personal bests) never part of the AI context, chats, summaries, webhooks, Home Assistant,
 * share links or logs.
 */
class TurnsService {
	public function __construct(private Store $store, private ImportService $import) {
	}

	public function overview(string $uid): array {
		return TurningPoints::build($this->store->days($uid), $this->import->today($uid));
	}
}
