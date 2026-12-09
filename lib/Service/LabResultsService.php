<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Service;

use OCA\HealthCheck\Domain\Insights;
use OCA\HealthCheck\Domain\Labs;
use OCP\AppFramework\Utility\ITimeFactory;

/** Lab results (blood work) of one user: storage, evaluation against reference ranges, CSV, and the parts for the report, share links and the AI. */
class LabResultsService {
	public const MAX_REPORTS = 2000;

	public function __construct(private Store $store, private Settings $settings, private ImportService $import, private ITimeFactory $time) {
	}

	// ---- settings of the labs part --------------------------------------------------------------------------------------

	public function prefs(string $uid): array {
		$pins = json_decode($this->settings->get($uid, 'labs_pins', '[]'), true);
		$iv = json_decode($this->settings->get($uid, 'labs_intervals', '{}'), true);
		return [
			'units' => $this->settings->get($uid, 'labs_units') === 'si' ? 'si' : 'conv',
			'intervals' => Labs::cleanIntervals($iv),
			'remind' => $this->settings->get($uid, 'labs_remind') === '1',
			'pins' => is_array($pins) ? array_values(array_map('strval', $pins)) : [],
			'ai' => $this->settings->get($uid, 'labs_ai') === '1',
			'aiAvailable' => $this->settings->adminBool('ai_labs'),
		];
	}

	/** @return list<string> invalid fields */
	public function setPrefs(string $uid, array $in): array {
		$bad = [];
		if (array_key_exists('units', $in)) {
			in_array((string)$in['units'], ['conv', 'si'], true) ? $this->settings->set($uid, 'labs_units', (string)$in['units']) : $bad[] = 'units';
		}
		if (array_key_exists('intervals', $in)) {
			$this->settings->set($uid, 'labs_intervals', (string)json_encode(Labs::cleanIntervals($in['intervals']), JSON_FORCE_OBJECT));
			$this->settings->del($uid, 'labs_notified');
		}
		foreach (['remind' => 'labs_remind', 'ai' => 'labs_ai'] as $k => $key) {
			if (array_key_exists($k, $in)) {
				$this->settings->set($uid, $key, filter_var($in[$k], FILTER_VALIDATE_BOOLEAN) ? '1' : '0');
			}
		}
		if (array_key_exists('pins', $in) && is_array($in['pins'])) {
			$pins = array_values(array_unique(array_filter(array_map(fn ($x) => mb_substr((string)$x, 0, 40), $in['pins']), fn ($x) => $x !== '')));
			$this->settings->set($uid, 'labs_pins', (string)json_encode(array_slice($pins, 0, 30)));
		}
		return $bad;
	}

	// ---- evaluation -----------------------------------------------------------------------------------------------------

	private function flat(array $reports): array {
		$out = [];
		foreach ($reports as $rep) {
			foreach ($rep['results'] as $r) {
				$out[] = ['day' => $rep['day'], 'analyte' => $r['analyte'], 'value' => $r['value'], 'unit' => $r['unit'], 'refLow' => $r['refLow'], 'refHigh' => $r['refHigh'], 'reportId' => $rep['id'], 'id' => $r['id']];
			}
		}
		return $out;
	}

	public function evaluate(string $uid, ?array $reports = null, ?string $system = null): array {
		$reports ??= $this->store->labReports($uid);
		$p = $this->settings->profile($uid);
		return Labs::evaluate($this->flat($reports), (string)($p['sex'] ?? ''), $p['birthYear'] ?? null, $system ?? $this->prefs($uid)['units'], $this->settings->lang($uid));
	}

	/** the full read model of the Blood work tab */
	public function overview(string $uid): array {
		$prefs = $this->prefs($uid);
		$reports = $this->store->labReports($uid);
		$ev = $this->evaluate($uid, $reports, $prefs['units']);
		$today = $this->import->today($uid);
		$rows = $reports === [] ? [] : $this->store->days($uid, Insights::addDays(reset($reports)['day'], -8));
		$days = [];
		$around = [];
		foreach ($reports as $rep) {
			if (!isset($days[$rep['day']])) {
				$days[$rep['day']] = true;
				$w = Labs::wearable($rows, $rep['day'], $today);
				if ($w !== null) {
					$around[$rep['day']] = $w;
				}
			}
		}
		// the reports as the edit form needs them: values in the unit shown
		$list = [];
		foreach (array_reverse($reports) as $rep) {
			$res = [];
			foreach ($rep['results'] as $r) {
				$res[] = $this->displayResult($r, $prefs['units']);
			}
			$list[] = ['id' => $rep['id'], 'day' => $rep['day'], 'lab' => $rep['lab'], 'note' => $rep['note'], 'results' => $res];
		}
		$lang = $this->settings->lang($uid);
		return $ev + [
			'today' => $today, 'prefs' => ['intervals' => (object)$prefs['intervals']] + $prefs, 'reports' => $list, 'wearable' => (object)$around,
			'catalogue' => Labs::catalogueView($lang), 'panelIds' => Labs::PANELS, 'intervalChoices' => Labs::INTERVALS,
			'due' => Labs::duePanels($ev['analytes'], $prefs['intervals'], $today),
			'profile' => ['sex' => $this->settings->profile($uid)['sex'] ?? '', 'birthYear' => $this->settings->profile($uid)['birthYear'] ?? null],
		];
	}

	private function displayResult(array $r, string $system): array {
		$key = $r['analyte'];
		$custom = Labs::isCustom($key);
		$unit = Labs::displayUnit($key, $system, $r['unit']);
		$conv = fn (?float $v) => $v === null ? null : ($custom ? $v : Labs::show($key, $v, $unit));
		return ['analyte' => $key, 'name' => Labs::name($key, 'en'), 'value' => $conv((float)$r['value']), 'unit' => $unit, 'refLow' => $conv($r['refLow']), 'refHigh' => $conv($r['refHigh'])];
	}

	/** small summary for Today: when something is due (only if the person switched reminders on) */
	public function brief(string $uid): array {
		$prefs = $this->prefs($uid);
		$n = $this->store->labReportCount($uid);
		$due = [];
		$last = null;
		if ($n > 0) {
			$ev = $this->evaluate($uid, null, 'conv');
			$last = $ev['lastDay'];
			if ($prefs['remind']) {
				$due = array_values(array_filter(Labs::duePanels($ev['analytes'], $prefs['intervals'], $this->import->today($uid)), fn ($d) => $d['state'] !== 'ok'));
			}
		}
		return ['count' => $n, 'lastDay' => $last, 'remind' => $prefs['remind'], 'due' => $due];
	}

	// ---- writing --------------------------------------------------------------------------------------------------------

	public function save(string $uid, ?int $id, array $in): array {
		$today = $this->import->today($uid);
		$rep = Labs::cleanReport($in, $today);
		if ($id === null && $this->store->labReportCount($uid) >= self::MAX_REPORTS) {
			throw new \InvalidArgumentException('too_many');
		}
		$now = $this->time->getTime();
		if ($this->store->saveLabReport($uid, $id, $rep, $now) === null) {
			throw new \DomainException('not_found');
		}
		$this->settings->del($uid, 'labs_notified');
		return $this->overview($uid);
	}

	public function delete(string $uid, int $id): array {
		if (!$this->store->deleteLabReport($uid, $id)) {
			throw new \DomainException('not_found');
		}
		return $this->overview($uid);
	}

	/** reads pasted text (one analyte per line) into entry rows, nothing is saved */
	public function parsePaste(string $text): array {
		return ['rows' => Labs::parsePaste($text)];
	}

	/**
	 * Imports a CSV: values of the same date and lab merge into the existing report (same analyte: the imported value replaces it).
	 *
	 * @return array{imported:int,reports:int,errors:list<array>}
	 */
	public function importCsv(string $uid, string $csv): array {
		$today = $this->import->today($uid);
		$p = Labs::parseCsv($csv, $today);
		$existing = $this->store->labReports($uid);
		$room = self::MAX_REPORTS - count($existing);
		$imported = 0;
		$touched = 0;
		$now = $this->time->getTime();
		foreach ($p['reports'] as $rep) {
			$hit = null;
			foreach ($existing as $e) {
				if ($e['day'] === $rep['day'] && (string)($e['lab'] ?? '') === (string)($rep['lab'] ?? '')) {
					$hit = $e;
					break;
				}
			}
			if ($hit === null && $room <= 0) {
				$p['errors'][] = ['line' => 0, 'error' => 'too_many'];
				continue;
			}
			if ($hit !== null) {
				$by = [];
				foreach ($hit['results'] as $r) {
					$by[$r['analyte']] = ['analyte' => $r['analyte'], 'value' => $r['value'], 'unit' => $r['unit'], 'refLow' => $r['refLow'], 'refHigh' => $r['refHigh']];
				}
				foreach ($rep['results'] as $r) {
					$by[$r['analyte']] = $r;
				}
				$rep['results'] = array_slice(array_values($by), 0, Labs::MAX_RESULTS);
				$rep['note'] = $rep['note'] ?? $hit['note'];
				$this->store->saveLabReport($uid, (int)$hit['id'], $rep, $now);
			} else {
				$this->store->saveLabReport($uid, null, $rep, $now);
				$room--;
			}
			$imported += count($rep['results']);
			$touched++;
		}
		$this->settings->del($uid, 'labs_notified');
		return ['imported' => $imported, 'reports' => $touched, 'errors' => $p['errors']];
	}

	public function exportCsv(string $uid): string {
		return Labs::csvExport($this->store->labReports($uid));
	}

	/** everything stored, for the JSON export of the person's data */
	public function exportDoc(string $uid): array {
		return $this->store->labReports($uid);
	}

	// ---- other parts of the app -----------------------------------------------------------------------------------------

	/** doctor report part (no notes, no lab names); null without any result */
	public function reportSection(string $uid, ?string $lang = null): ?array {
		$reports = $this->store->labReports($uid);
		if ($reports === []) {
			return null;
		}
		$p = $this->settings->profile($uid);
		$ev = Labs::evaluate($this->flat($reports), (string)($p['sex'] ?? ''), $p['birthYear'] ?? null, $this->prefs($uid)['units'], $lang ?? $this->settings->lang($uid));
		return Labs::reportView($ev, $this->prefs($uid)['pins']);
	}

	/** aggregates for the AI: only when the administrator allows it AND the person opted in; null otherwise */
	public function aiAggregate(string $uid): ?array {
		$p = $this->prefs($uid);
		if (!$p['aiAvailable'] || !$p['ai']) {
			return null;
		}
		$reports = $this->store->labReports($uid);
		return $reports === [] ? null : Labs::aiAggregate($this->evaluate($uid, $reports, 'conv'));
	}

	/**
	 * Panels that are due (or overdue) and not yet notified for this due date; marks them as notified.
	 *
	 * @return list<array> due entries
	 */
	public function takeDueForNotification(string $uid): array {
		$prefs = $this->prefs($uid);
		if (!$prefs['remind'] || $this->store->labReportCount($uid) === 0) {
			return [];
		}
		$ev = $this->evaluate($uid, null, 'conv');
		$done = json_decode($this->settings->get($uid, 'labs_notified', '{}'), true);
		$done = is_array($done) ? $done : [];
		$new = [];
		foreach (Labs::duePanels($ev['analytes'], $prefs['intervals'], $this->import->today($uid)) as $d) {
			if ($d['state'] !== 'ok' && ($done[$d['panel']] ?? '') !== $d['dueDay']) {
				$new[] = $d;
				$done[$d['panel']] = $d['dueDay'];
			}
		}
		if ($new !== []) {
			$this->settings->set($uid, 'labs_notified', (string)json_encode($done));
		}
		return $new;
	}
}
