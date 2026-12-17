<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Service;

use OCA\HealthCheck\Domain\Insights;
use OCA\HealthCheck\Domain\Meds;
use OCA\HealthCheck\Domain\VisitBrief;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * Visit brief of one user: loads what the modules know (through their own services and stores, only for the sources the person switched on),
 * hands it to the pure Domain\VisitBrief and keeps the person's own part (date of the last visit, reason, questions, notes, source switches)
 * as one JSON document in the user settings.
 *
 * Private by design: the brief is computed when the person opens it and is never stored. It is only returned by its own endpoints and as
 * stored settings in the export of the person's own data. It is never part of the AI context, the chat, the daily summary or webhook,
 * the automation endpoints, the calendar, Home Assistant, share links or the logs.
 */
class BriefService {
	public function __construct(
		private Store $store,
		private Settings $settings,
		private ImportService $import,
		private EarlyWarningService $warn,
		private LabResultsService $labs,
		private MedsStore $meds,
		private PreventService $prevent,
		private SymptomsService $symptoms,
		private ITimeFactory $time,
	) {
	}

	private function data(string $uid): array {
		return VisitBrief::load($this->settings->get($uid, VisitBrief::KEY));
	}

	private function save(string $uid, array $s): array {
		$this->settings->set($uid, VisitBrief::KEY, VisitBrief::encode($s));
		return $s;
	}

	/**
	 * GET /api/brief. $since (optional, only for this answer) replaces the saved date of the last visit; $compute = false answers the settings only
	 * (the small card on "Today" needs nothing else).
	 */
	public function get(string $uid, ?string $since = null, bool $compute = true): array {
		$today = $this->import->today($uid);
		$s = $this->data($uid);
		$out = ['today' => $today, 'settings' => $s, 'sourceKeys' => VisitBrief::SOURCES,
			'limits' => ['questions' => VisitBrief::MAX_QUESTIONS, 'question' => VisitBrief::MAX_QUESTION, 'notes' => VisitBrief::MAX_NOTES, 'reason' => VisitBrief::MAX_REASON, 'findings' => VisitBrief::MAX_FINDINGS]];
		$param = VisitBrief::sinceParam($since, $today);
		if (!$compute) {
			return $out;
		}
		$eff = $param ?? $s['lastVisit'];
		return $out + ['brief' => VisitBrief::build($this->input($uid, $today, $eff, $s['sources'])), 'override' => $param !== null];
	}

	/** loads the data of the enabled sources only */
	private function input(string $uid, string $today, ?string $since, array $enabled): array {
		$p = VisitBrief::period($since, $today);
		$from = $p['from'];
		$on = fn (string $k) => in_array($k, $enabled, true);
		$tz = $this->settings->tz($uid);
		$in = ['today' => $today, 'since' => $since, 'enabled' => $enabled, 'tz' => $tz, 'rows' => [], 'measures' => [], 'profile' => $this->settings->profile($uid),
			'glucoseUnit' => $this->settings->glucoseUnit($uid), 'warn' => null, 'labs' => [], 'meds' => [], 'body' => null, 'prevention' => []];
		if ($on('weight') || $on('vitals') || $on('trends') || $on('bodyage')) {
			// 90 days of normal before the period, 30 for the body age, some more for gaps
			$in['rows'] = $this->store->days($uid, Insights::addDays($from, -(VisitBrief::TREND_BASE_DAYS + 40)), $today);
		}
		if ($on('vitals')) {
			$in['measures'] = $this->store->measures($uid, null, $from, $today);
		}
		if ($on('warn')) {
			$in['warn'] = $this->warn->view($uid);
		}
		if ($on('labs')) {
			$in['labs'] = $this->labs->evaluate($uid)['analytes'];
		}
		if ($on('meds')) {
			$in['meds'] = $this->medsInput($uid, $from, $today, new \DateTimeZone($tz));
		}
		if ($on('body')) {
			$in['body'] = $this->symptoms->report($uid, $p['days']); // at least 7 days (the window of the body map)
		}
		if ($on('prevention')) {
			foreach ($this->prevent->state($uid)['items'] as $it) {
				if (in_array($it['status'], VisitBrief::PREVENTION_STATES, true)) {
					$in['prevention'][] = ['name' => $it['name'], 'preset' => $it['preset'], 'status' => $it['status'], 'due' => $it['due']];
				}
			}
		}
		return $in;
	}

	/** every item with its doses over the period (taken and decided) and how long the stock lasts */
	private function medsInput(string $uid, string $from, string $today, \DateTimeZone $tz): array {
		$items = $this->meds->items($uid);
		if ($items === []) {
			return [];
		}
		$now = $this->time->getTime();
		$logs = $this->meds->logs($uid, min($from, Insights::addDays($today, -14)), $today);
		$adh = Meds::adherence($items, $logs, $from, $today, $now, $tz);
		$out = [];
		foreach ($items as $m) {
			$t = $adh['items'][(int)$m['id']]['total'] ?? ['taken' => 0, 'skipped' => 0, 'missed' => 0];
			$rf = Meds::refill($m, $logs[(int)$m['id']] ?? [], $today, $now, $tz);
			$out[] = ['id' => (int)$m['id'], 'name' => (string)$m['name'], 'sched' => (string)$m['sched'], 'startDay' => (string)$m['startDay'], 'endDay' => $m['endDay'],
				'taken' => (int)$t['taken'], 'decided' => (int)($t['taken'] + $t['skipped'] + $t['missed']),
				'refill' => $rf === null ? null : ['low' => $rf['low'], 'empty' => $rf['empty'], 'daysLeft' => $rf['daysLeft']]];
		}
		return $out;
	}

	/** PUT /api/brief */
	public function saveSettings(string $uid, array $in): array {
		return ['settings' => $this->save($uid, VisitBrief::applyPrefs($this->data($uid), $in, $this->import->today($uid)))];
	}

	public function addQuestion(string $uid, mixed $text): array {
		return ['settings' => $this->save($uid, VisitBrief::addQuestion($this->data($uid), $text))];
	}

	public function updateQuestion(string $uid, int $idx, array $in): array {
		return ['settings' => $this->save($uid, VisitBrief::updateQuestion($this->data($uid), $idx, $in))];
	}

	public function deleteQuestion(string $uid, int $idx): array {
		return ['settings' => $this->save($uid, VisitBrief::deleteQuestion($this->data($uid), $idx))];
	}

	public function saveNotes(string $uid, mixed $notes): array {
		return ['settings' => $this->save($uid, VisitBrief::setNotes($this->data($uid), $notes))];
	}

	/** the person's own part, for the JSON export */
	public function exportDoc(string $uid): array {
		return VisitBrief::exportDoc($this->settings->get($uid, VisitBrief::KEY));
	}

	/** "delete all my data" and account deletion */
	public function forget(string $uid): void {
		$this->settings->del($uid, VisitBrief::KEY);
	}
}
