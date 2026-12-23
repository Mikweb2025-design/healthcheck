<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Service;

use OCA\HealthCheck\Domain\Experiment;
use OCA\HealthCheck\Domain\Insights;

/**
 * The coin trial of one user: the running plan and the opened results are two small JSON user values. The coins stay on the
 * server until their day has come. Nothing of it goes to the AI, summaries, webhooks, share links or logs.
 */
class ExperimentService {
	public const KEY = 'experiment';
	public const LOG = 'experiment_log';
	private const KEEP = 12;

	public function __construct(private Store $store, private Settings $settings, private ImportService $import) {
	}

	public function overview(string $uid): array {
		$today = $this->import->today($uid);
		$plan = $this->plan($uid);
		$out = ['today' => $today, 'current' => null, 'results' => $this->results($uid)];
		if ($plan !== null) {
			$out['current'] = Experiment::progress($plan, $this->store->days($uid, $plan['start'], $today), $today);
			return $out;
		}
		$rows = $this->store->days($uid, Insights::addDays($today, -90), $today);
		$detect = [];
		foreach (array_keys(Experiment::OUTCOMES) as $o) {
			$detect[$o] = Experiment::detectable($rows, $o, $today);
		}
		return $out + ['setup' => ['levers' => Experiment::LEVERS, 'outcomes' => array_keys(Experiment::OUTCOMES), 'lengths' => Experiment::LENGTHS,
			'detectable' => $detect, 'start' => Insights::addDays($today, 1)]];
	}

	/** null: the plan is not valid; false: a trial is already running */
	public function start(string $uid, mixed $lever, mixed $label, mixed $outcome, mixed $days): array|false|null {
		$clean = Experiment::sanitize($lever, $label, $outcome, $days);
		if ($clean === null) {
			return null;
		}
		if ($this->plan($uid) !== null) {
			return false;
		}
		$clean['start'] = Insights::addDays($this->import->today($uid), 1);
		$clean['bits'] = Experiment::draw($clean['days'], fn () => random_int(0, 1));
		$clean['off'] = [];
		$this->settings->set($uid, self::KEY, json_encode($clean, JSON_UNESCAPED_UNICODE));
		return $this->overview($uid);
	}

	/** the person says whether a past or current day went as its envelope asked */
	public function mark(string $uid, mixed $day, bool $followed): ?array {
		$plan = $this->plan($uid);
		if ($plan === null || !is_string($day) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) || $day < $plan['start']
			|| $day > Experiment::lastDay($plan) || $day > $this->import->today($uid)) {
			return null;
		}
		$off = array_values(array_diff($plan['off'], [$day]));
		if (!$followed) {
			$off[] = $day;
		}
		sort($off);
		$plan['off'] = $off;
		$this->settings->set($uid, self::KEY, json_encode($plan, JSON_UNESCAPED_UNICODE));
		return $this->overview($uid);
	}

	public function open(string $uid): ?array {
		$plan = $this->plan($uid);
		if ($plan === null) {
			return null;
		}
		$today = $this->import->today($uid);
		$rows = $this->store->days($uid, $plan['start'], $today);
		if (!Experiment::progress($plan, $rows, $today)['canOpen']) {
			return null;
		}
		$log = $this->results($uid);
		array_unshift($log, Experiment::evaluate($plan, $rows, $today));
		$this->settings->set($uid, self::LOG, json_encode(array_slice($log, 0, self::KEEP), JSON_UNESCAPED_UNICODE));
		$this->settings->del($uid, self::KEY);
		return $this->overview($uid);
	}

	/** stops the running trial without looking into it */
	public function cancel(string $uid): array {
		$this->settings->del($uid, self::KEY);
		return $this->overview($uid);
	}

	public function exportDoc(string $uid): array {
		return ['running' => $this->plan($uid) !== null ? array_diff_key($this->plan($uid), ['bits' => 1]) : null, 'results' => $this->results($uid)];
	}

	private function plan(string $uid): ?array {
		return Experiment::stored(json_decode($this->settings->get($uid, self::KEY), true));
	}

	private function results(string $uid): array {
		$j = json_decode($this->settings->get($uid, self::LOG), true);
		return is_array($j) ? array_values($j) : [];
	}
}
