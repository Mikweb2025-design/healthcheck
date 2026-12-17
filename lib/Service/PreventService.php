<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Service;

use OCA\HealthCheck\Domain\Prevention;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * Check-ups and vaccinations of one user: the state for the app, changes, the personal export and the reminders. Works on the data of the given
 * user only. The data never goes to the AI, the chat, webhooks, automation endpoints, the calendar or share links.
 */
class PreventService {
	public function __construct(private PreventStore $store, private ImportService $import, private Settings $settings, private ITimeFactory $time) {
	}

	/** everything the app view needs */
	public function state(string $uid): array {
		return Prevention::state($this->store->load($uid)['items'], $this->import->today($uid), $this->store->prefs($uid));
	}

	/** @throws \InvalidArgumentException|\DomainException */
	public function create(string $uid, array $in): array {
		[$data] = Prevention::create($this->store->load($uid), $in, $this->import->today($uid));
		$this->store->save($uid, $data);
		return $this->state($uid);
	}

	/** @throws \InvalidArgumentException|\DomainException */
	public function update(string $uid, int $id, array $in): array {
		[$data] = Prevention::update($this->store->load($uid), $id, $in, $this->import->today($uid));
		$this->store->save($uid, $data);
		return $this->state($uid);
	}

	public function delete(string $uid, int $id): array {
		$this->store->save($uid, Prevention::remove($this->store->load($uid), $id));
		return $this->state($uid);
	}

	/** @throws \InvalidArgumentException|\DomainException */
	public function markDone(string $uid, int $id, mixed $date, mixed $note): array {
		[$data] = Prevention::markDone($this->store->load($uid), $id, $date, $note, $this->import->today($uid));
		$this->store->save($uid, $data);
		return $this->state($uid);
	}

	/** @throws \DomainException 'not_found' */
	public function removeDone(string $uid, int $id, string $date): array {
		[$data] = Prevention::unmarkDone($this->store->load($uid), $id, $date);
		$this->store->save($uid, $data);
		return $this->state($uid);
	}

	/** @return list<string> invalid fields */
	public function setSettings(string $uid, array $in): array {
		$bad = [];
		if (array_key_exists('remind', $in)) {
			is_bool($in['remind']) || in_array($in['remind'], [0, 1, '0', '1', 'true', 'false'], true) ? $this->store->setRemind($uid, filter_var($in['remind'], FILTER_VALIDATE_BOOLEAN)) : $bad[] = 'remind';
		}
		if (array_key_exists('lead', $in)) {
			$l = Prevention::lead($in['lead']);
			$l === null ? $bad[] = 'lead' : $this->store->setLead($uid, $l);
		}
		return $bad;
	}

	/** part of the personal JSON export */
	public function exportDoc(string $uid): array {
		$p = $this->store->prefs($uid);
		return ['items' => $this->store->load($uid)['items'], 'reminders' => $p['remind'], 'lead_days' => $p['lead']];
	}

	public function deleteAll(string $uid): array {
		return $this->store->deleteAll($uid);
	}

	/**
	 * Reminders that are due now for a user who switched them on: at most one Nextcloud notification that only says how many entries are due (no
	 * names), in the daytime only, and one per entry and due-date episode.
	 *
	 * @return list<array{0:string,1:array,2:string}> subject, parameters, notification object
	 */
	public function pendingNotifications(string $uid): array {
		$p = $this->store->prefs($uid);
		if (!$p['remind']) {
			return [];
		}
		$hour = (int)(new \DateTimeImmutable('@' . $this->time->getTime()))->setTimezone(new \DateTimeZone($this->settings->tz($uid)))->format('G');
		if (!Prevention::reminderHour($hour)) {
			return [];
		}
		$data = $this->store->load($uid);
		[$due, $sent] = Prevention::reminders($data['items'], $this->store->sent($uid), $p['lead'], $this->import->today($uid));
		$this->store->setSent($uid, $sent);
		return $due === [] ? [] : [['prevent_due', ['n' => count($due)], 'prevent']];
	}
}
