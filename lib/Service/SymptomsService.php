<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Service;

use OCA\HealthCheck\Domain\Symptoms;
use OCA\HealthCheck\Domain\SymptomsBook;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * Body map of one user (complaints per body region, trigger detective, film). Works on the data of the given user id only.
 *
 * Private by design: this data is only returned by its own endpoints, by the export of the person's own data, and in a share link that
 * has the "symptoms" scope. It is never part of the AI context, the chat, the daily summary or webhook, the automation endpoints, the
 * calendar, Home Assistant or the logs.
 */
class SymptomsService {
	private SymptomsBook $book;

	public function __construct(private SymptomsStore $store, private Store $data, private Settings $settings, private ImportService $import, private ITimeFactory $time) {
		$this->book = new SymptomsBook($store);
	}

	private function load(string $uid, int $days, string $today): array {
		$from = SymptomsBook::dataFrom($today, $days);
		return [$this->data->days($uid, $from, $today), $this->data->workouts($uid, $from, $today)];
	}

	public function overview(string $uid, mixed $days = null): array {
		$d = Symptoms::days($days);
		$today = $this->import->today($uid);
		[$rows, $workouts] = $this->load($uid, $d, $today);
		return $this->book->overview($uid, $d, $today, $rows, $workouts, $this->settings->tz($uid));
	}

	public function save(string $uid, array $in): array {
		return $this->book->save($uid, $in, $this->import->today($uid), $this->time->getTime());
	}

	public function delete(string $uid, int $id): array {
		return $this->book->delete($uid, $id);
	}

	public function film(string $uid, mixed $days = null): array {
		return $this->book->film($uid, Symptoms::filmDays($days), $this->import->today($uid));
	}

	public function report(string $uid, mixed $days = null): array {
		$d = Symptoms::days($days);
		$today = $this->import->today($uid);
		[$rows, $workouts] = $this->load($uid, $d, $today);
		return $this->book->report($uid, $d, $today, $rows, $workouts, $this->settings->tz($uid));
	}

	/** the section of a share link: only called when the person gave the "symptoms" scope to that link */
	public function shareSection(string $uid, int $days): array {
		return $this->report($uid, $days);
	}

	public function exportDoc(string $uid): array {
		return ['entries' => $this->store->all($uid)];
	}

	public function deleteAll(string $uid): array {
		return ['hc_symptoms' => $this->store->deleteAll($uid)];
	}
}
