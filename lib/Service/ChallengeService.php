<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Service;

use OCA\HealthCheck\Domain\Challenge;
use OCA\HealthCheck\Domain\Insights;

/** Personal challenge of one user, stored as a small JSON user value and evaluated live from the daily rows. */
class ChallengeService {
	public function __construct(private Store $store, private Settings $settings, private ImportService $import) {
	}

	/** @return array<string,mixed> */
	public function overview(string $uid): array {
		$today = $this->import->today($uid);
		$rows = $this->store->days($uid, Insights::addDays($today, -45), $today);
		$raw = $this->settings->get($uid, 'challenge', '');
		$saved = json_decode($raw, true);
		$challenge = null;
		if (is_array($saved) && isset($saved['metric'], $saved['target'], $saved['days'], $saved['start'])) {
			$clean = Challenge::sanitize((string)$saved['metric'], $saved['target'], $saved['days']);
			if ($clean !== null) {
				$clean['start'] = (string)$saved['start'];
				$challenge = Challenge::build($rows, $clean, $today);
			}
		}
		return ['today' => $today, 'challenge' => $challenge, 'suggest' => Challenge::suggest($rows, $today),
			'metrics' => Challenge::METRICS, 'lengths' => Challenge::LENGTHS];
	}

	public function save(string $uid, string $metric, mixed $target, mixed $days): ?array {
		$clean = Challenge::sanitize($metric, $target, $days);
		if ($clean === null) {
			return null;
		}
		$clean['start'] = $this->import->today($uid);
		$this->settings->set($uid, 'challenge', json_encode($clean));
		return $this->overview($uid);
	}

	public function clear(string $uid): array {
		$this->settings->del($uid, 'challenge');
		return $this->overview($uid);
	}
}
