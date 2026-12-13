<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/**
 * The body map use cases on top of a SymptomsRepository (database in production, an array in the tests): validation, the daily limit,
 * ownership, and the documents of the API. Free of Nextcloud classes. Errors: \InvalidArgumentException(field) for bad input,
 * \DomainException('not_found' | 'limit').
 */
final class SymptomsBook {
	public function __construct(private SymptomsRepository $repo) {
	}

	/** window of entries the trigger detective looks at: at least 90 days */
	private static function triggerDays(int $days): int {
		return max($days, 90);
	}

	/** @return array{entry:array} */
	public function save(string $uid, array $in, string $today, int $now): array {
		$c = Symptoms::clean($in, $today);
		if (!$this->repo->exists($uid, $c['day'], $c['region']) && $this->repo->createdSince($uid, $now - 86400) >= Symptoms::MAX_NEW_PER_DAY) {
			throw new \DomainException('limit');
		}
		return ['entry' => Symptoms::view($this->repo->upsert($uid, $c, $now))];
	}

	/** @return array{deleted:bool} */
	public function delete(string $uid, int $id): array {
		if (!$this->repo->delete($uid, $id)) {
			throw new \DomainException('not_found');
		}
		return ['deleted' => true];
	}

	public function overview(string $uid, int $days, string $today, array $rows, array $workouts, string $tz): array {
		$tw = self::triggerDays($days);
		$from = Insights::addDays($today, -($tw - 1));
		$entries = $this->repo->entries($uid, $from, $today);
		return Symptoms::overview($entries, SymptomTriggers::compute($entries, $rows, $workouts, $from, $today, $tz), $today, $days, $this->repo->updatedAt($uid));
	}

	public function film(string $uid, int $days, string $today): array {
		return Symptoms::film($this->repo->entries($uid, Insights::addDays($today, -($days - 1)), $today), $today, $days);
	}

	public function report(string $uid, int $days, string $today, array $rows, array $workouts, string $tz): array {
		$tw = self::triggerDays($days);
		$from = Insights::addDays($today, -($tw - 1));
		$entries = $this->repo->entries($uid, $from, $today);
		return Symptoms::report($entries, SymptomTriggers::compute($entries, $rows, $workouts, $from, $today, $tz), $today, $days);
	}

	/** how many days of rows and workouts the caller has to load for overview/report (window + the days the factors look back) */
	public static function dataFrom(string $today, int $days): string {
		return Insights::addDays($today, -(self::triggerDays($days) - 1 + 3));
	}
}
