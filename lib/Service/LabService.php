<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Service;

use OCA\HealthCheck\Domain\EarlyWarning;
use OCA\HealthCheck\Domain\HabitLab;
use OCA\HealthCheck\Domain\HabitTags;
use OCA\HealthCheck\Domain\Insights;
use OCA\HealthCheck\Domain\Radar;
use OCA\HealthCheck\Domain\SleepCoach;
use OCA\HealthCheck\Domain\TrainingLoad;
use OCP\AppFramework\Utility\ITimeFactory;

/** Habit Lab, Sleep Coach and Training load / readiness for one user: feeds the pure domain classes with the stored data. */
class LabService {
	public function __construct(private Store $store, private Settings $settings, private ImportService $import, private ITimeFactory $time) {
	}

	/** rows with the check-in energy merged in */
	private function rows(string $uid, ?string $from = null): array {
		$rows = $this->store->days($uid, $from);
		$energy = [];
		foreach ($this->store->checkins($uid, $from) as $c) {
			$energy[$c['day']] = $c['energy'];
		}
		foreach ($rows as &$r) {
			$r['energy'] = $energy[$r['day']] ?? null;
		}
		return $rows;
	}

	public function habits(string $uid): array {
		$today = $this->import->today($uid);
		$all = $this->store->habits($uid, Insights::addDays($today, -400));
		return ['today' => $today, 'tags' => $all[$today] ?? [], 'recent' => array_slice($all, -14, null, true), 'presets' => HabitTags::PRESETS, 'custom' => HabitTags::customUsed($all)];
	}

	public function setHabits(string $uid, array $in): array {
		$today = $this->import->today($uid);
		$day = (string)($in['day'] ?? '') ?: $today;
		$tags = HabitTags::clean($in['tags'] ?? [], $day, $today);
		$this->store->setHabits($uid, $day, $tags, $this->time->getTime());
		return $this->habits($uid);
	}

	public function lab(string $uid): array {
		$today = $this->import->today($uid);
		$tz = $this->settings->tz($uid);
		$rows = $this->rows($uid, Insights::addDays($today, -400));
		$asOf = Insights::addDays($today, -1);
		$workouts = $this->store->workouts($uid, Insights::addDays($today, -400));
		$profile = $this->settings->profile($uid);

		$nights = [];
		foreach ($rows as $r) {
			if (($r['sleep_total'] ?? 0) >= 180 && $r['sleep_start'] !== null && $r['sleep_end'] !== null) {
				$nights[] = ['start' => (int)$r['sleep_start'], 'end' => (int)$r['sleep_end'], 'durationMin' => (int)$r['sleep_total']];
			}
		}
		$sleep = $nights === [] ? null : SleepCoach::compute($nights, ['tz' => $tz, 'rows' => $rows, 'birthYear' => $profile['birthYear'] ?? null, 'asOf' => $this->lastNight($rows, $asOf)]);
		$needMin = (int)($sleep['need']['minutes'] ?? 480);
		$load = TrainingLoad::compute($workouts, ['tz' => $tz, 'rows' => $rows, 'asOf' => $asOf, 'sleepNeedMin' => $needMin, 'age' => isset($profile['birthYear']) && $profile['birthYear'] ? (int)gmdate('Y') - (int)$profile['birthYear'] : null,
			'sex' => ($profile['sex'] ?? '') === 'f' ? 'f' : 'm', 'seriesDays' => 90]);

		$habits = $this->store->habits($uid, Insights::addDays($today, -400));
		[$events, $opts] = HabitTags::events($habits);
		$res = $events === [] ? ['findings' => [], 'suppressed' => [], 'meta' => ['events' => 0]] : HabitLab::compute($rows, $events, $opts + ['seed' => 7, 'permutations' => 2000, 'bootstrap' => 300]);
		$lastNight = null;
		foreach (array_reverse($rows) as $r) {
			if (($r['sleep_total'] ?? 0) >= 180 && $r['sleep_start'] !== null && $r['sleep_end'] !== null) {
				$z = new \DateTimeZone($tz);
				$lastNight = ['day' => $r['day'], 'start' => (new \DateTimeImmutable('@' . (int)$r['sleep_start']))->setTimezone($z)->format('H:i'),
					'end' => (new \DateTimeImmutable('@' . (int)$r['sleep_end']))->setTimezone($z)->format('H:i'), 'durationMin' => (int)$r['sleep_total']];
				break;
			}
		}
		return ['today' => $today, 'asOf' => $asOf, 'lastNight' => $lastNight, 'sleep' => $sleep, 'load' => $load, 'habitLab' => $res, 'loggedDays' => count($habits), 'habits' => $this->habits($uid)];
	}

	/**
	 * Tonight's Sleep Coach suggestion only (wind-down time and bedtime window), without the heavy Habit Lab and training load computation.
	 *
	 * @return array{windDown:?string,windowFrom:?string,windowTo:?string}
	 */
	public function tonight(string $uid): array {
		$today = $this->import->today($uid);
		$tz = $this->settings->tz($uid);
		$rows = $this->rows($uid, Insights::addDays($today, -400));
		$nights = [];
		foreach ($rows as $r) {
			if (($r['sleep_total'] ?? 0) >= 180 && $r['sleep_start'] !== null && $r['sleep_end'] !== null) {
				$nights[] = ['start' => (int)$r['sleep_start'], 'end' => (int)$r['sleep_end'], 'durationMin' => (int)$r['sleep_total']];
			}
		}
		if ($nights === []) {
			return ['windDown' => null, 'windowFrom' => null, 'windowTo' => null];
		}
		$profile = $this->settings->profile($uid);
		$sleep = SleepCoach::compute($nights, ['tz' => $tz, 'rows' => $rows, 'birthYear' => $profile['birthYear'] ?? null, 'asOf' => $this->lastNight($rows, Insights::addDays($today, -1))]);
		$t = $sleep['tonight'] ?? null;
		return ['windDown' => $t['windDown'] ?? null, 'windowFrom' => $t['windowFrom'] ?? null, 'windowTo' => $t['windowTo'] ?? null];
	}

	/** last wake-up day with a night, up to $asOf (today's night belongs to today) */
	private function lastNight(array $rows, string $asOf): string {
		$best = $asOf;
		foreach ($rows as $r) {
			if ($r['day'] <= Insights::addDays($asOf, 1) && ($r['sleep_total'] ?? 0) >= 180) {
				$best = $r['day'];
			}
		}
		return $best;
	}

	/** the small summary for the webhook and the Home Assistant sensor: aggregates only */
	public function daily(string $uid): array {
		$lab = $this->lab($uid);
		$rows = $this->store->days($uid, Insights::addDays($lab['today'], -75));
		$radar = Radar::compute($rows);
		$last = $rows === [] ? null : $rows[count($rows) - 1];
		$sleepRow = null;
		foreach (array_reverse($rows) as $r) {
			if (($r['sleep_total'] ?? null) !== null) {
				$sleepRow = $r;
				break;
			}
		}
		return [
			'app' => 'healthcheck', 'v' => 1, 'day' => $lab['today'], 'newest_day' => $last['day'] ?? null,
			'readiness' => $lab['load']['readiness']['score'] ?? null, 'readiness_suggestion' => $lab['load']['readiness']['suggestion'] ?? null,
			'sleep_score' => $lab['sleep']['score']['value'] ?? null, 'sleep_minutes' => $sleepRow['sleep_total'] ?? null, 'sleep_debt_min' => $lab['sleep']['debt']['minutes'] ?? null,
			'bedtime' => $lab['sleep']['tonight']['bedtime'] ?? null,
			'radar_level' => $radar['level'] ?? null, 'early_warning_level' => EarlyWarning::compute($rows)['level'] ?? null, 'steps' => $last['steps'] ?? null, 'resting_hr' => $last['resting_hr'] ?? null,
			'acwr' => $lab['load']['acwr']['value'] ?? null, 'form' => $lab['load']['fitness']['form'] ?? null,
		];
	}
}
