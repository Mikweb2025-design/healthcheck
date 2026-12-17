<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Service;

use OCA\HealthCheck\Domain\Prevention;

/**
 * Storage of the check-ups and vaccinations of one user: a JSON document in the user's own app value (no table, no migration), the reminder
 * settings and the markers of the reminders already sent. Small by design (80 entries with 40 dates each at most).
 */
class PreventStore {
	public const KEYS = ['prevent_data', 'prevent_remind', 'prevent_lead', 'prevent_sent'];

	public function __construct(private Settings $settings) {
	}

	public function load(string $uid): array {
		return Prevention::normalize($this->settings->get($uid, 'prevent_data', ''));
	}

	public function save(string $uid, array $data): void {
		$this->settings->set($uid, 'prevent_data', (string)json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
	}

	/** @return array{remind:bool,lead:int} */
	public function prefs(string $uid): array {
		return ['remind' => $this->settings->get($uid, 'prevent_remind') === '1', 'lead' => Prevention::lead($this->settings->get($uid, 'prevent_lead', (string)Prevention::DEFAULT_LEAD)) ?? Prevention::DEFAULT_LEAD];
	}

	public function setRemind(string $uid, bool $on): void {
		$this->settings->set($uid, 'prevent_remind', $on ? '1' : '0');
	}

	public function setLead(string $uid, int $lead): void {
		$this->settings->set($uid, 'prevent_lead', (string)$lead);
	}

	/** @return array<string,string> entry id => due date of the announced episode */
	public function sent(string $uid): array {
		$j = json_decode($this->settings->get($uid, 'prevent_sent', '{}'), true);
		$out = [];
		foreach (is_array($j) ? $j : [] as $k => $v) {
			if (is_string($v) && Prevention::validDate($v) !== null) {
				$out[(string)$k] = $v;
			}
		}
		return $out;
	}

	public function setSent(string $uid, array $sent): void {
		$this->settings->set($uid, 'prevent_sent', (string)json_encode((object)$sent));
	}

	/** removes everything of this feature for the user; returns how many entries were deleted */
	public function deleteAll(string $uid): array {
		$n = count($this->load($uid)['items']);
		foreach (self::KEYS as $k) {
			$this->settings->del($uid, $k);
		}
		return ['hc_prevent' => $n];
	}
}
