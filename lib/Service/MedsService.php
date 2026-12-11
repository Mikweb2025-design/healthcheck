<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Service;

use OCA\HealthCheck\Domain\Insights;
use OCA\HealthCheck\Domain\Meds;
use OCA\HealthCheck\Domain\MedsImpact;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * Medications and supplements of one user: items, today's doses, adherence, refill, "since I started", the part for the doctor report, the
 * export and the reminders. Every method works on the data of the given user id only; an item id of someone else is "not_found".
 *
 * The most sensitive data of the app: it is never part of a share link, of the AI context or of the daily webhook unless the person
 * chose that explicitly (see reportSection, aiAggregate).
 */
class MedsService {
	public const KEYS = ['meds_report', 'meds_ai', 'meds_quiet_on', 'meds_quiet_from', 'meds_quiet_to', 'meds_names', 'meds_remind', 'meds_sent', 'meds_refill_sent'];

	public function __construct(private MedsStore $store, private Store $data, private Settings $settings, private ImportService $import, private ITimeFactory $time) {
	}

	private function tz(string $uid): \DateTimeZone {
		return new \DateTimeZone($this->settings->tz($uid));
	}

	// ---- preferences --------------------------------------------------------------------------------------------------

	public function prefs(string $uid): array {
		$from = $this->settings->get($uid, 'meds_quiet_from', '22:00');
		$to = $this->settings->get($uid, 'meds_quiet_to', '07:00');
		return [
			'report' => $this->settings->get($uid, 'meds_report') === '1',
			'ai' => $this->settings->get($uid, 'meds_ai') === '1',
			'aiAvailable' => $this->settings->aiConfigured(),
			'names' => $this->settings->get($uid, 'meds_names') === '1',
			'quiet' => ['on' => $this->settings->get($uid, 'meds_quiet_on') === '1', 'from' => Meds::minutes($from) === null ? '22:00' : $from, 'to' => Meds::minutes($to) === null ? '07:00' : $to],
		];
	}

	/** @return list<string> invalid fields */
	public function setPrefs(string $uid, array $in): array {
		$bad = [];
		foreach (['report' => 'meds_report', 'ai' => 'meds_ai', 'names' => 'meds_names'] as $k => $key) {
			if (array_key_exists($k, $in)) {
				$this->settings->set($uid, $key, filter_var($in[$k], FILTER_VALIDATE_BOOLEAN) ? '1' : '0');
			}
		}
		if (array_key_exists('quiet', $in)) {
			$q = is_array($in['quiet']) ? $in['quiet'] : [];
			$from = (string)($q['from'] ?? '22:00');
			$to = (string)($q['to'] ?? '07:00');
			if (Meds::minutes($from) === null || Meds::minutes($to) === null || Meds::minutes($from) === Meds::minutes($to)) {
				$bad[] = 'quiet';
			} else {
				$this->settings->set($uid, 'meds_quiet_on', filter_var($q['on'] ?? false, FILTER_VALIDATE_BOOLEAN) ? '1' : '0');
				$this->settings->set($uid, 'meds_quiet_from', sprintf('%02d:%02d', intdiv((int)Meds::minutes($from), 60), (int)Meds::minutes($from) % 60));
				$this->settings->set($uid, 'meds_quiet_to', sprintf('%02d:%02d', intdiv((int)Meds::minutes($to), 60), (int)Meds::minutes($to) % 60));
			}
		}
		return $bad;
	}

	/** the reminder job only looks at people who have at least one reminder switched on */
	private function syncFlag(string $uid): void {
		$any = false;
		foreach ($this->store->items($uid) as $m) {
			if ($m['remind'] || ($m['stock'] !== null && $m['refillAlert'])) {
				$any = true;
			}
		}
		$any ? $this->settings->set($uid, 'meds_remind', '1') : $this->settings->del($uid, 'meds_remind');
	}

	// ---- overview ------------------------------------------------------------------------------------------------------

	private function itemView(array $m, ?array $refill, array $adh, array $heat, array $streak, string $today): array {
		return $m + ['refill' => $refill, 'adherence' => $adh, 'heat' => $heat, 'streak' => $streak,
			'daysSince' => max(0, (int)((strtotime($today . ' 12:00:00 UTC') - strtotime($m['startDay'] . ' 12:00:00 UTC')) / 86400)),
			'started' => $m['startDay'] <= $today, 'ended' => $m['endDay'] !== null && $m['endDay'] < $today];
	}

	public function overview(string $uid): array {
		$now = $this->time->getTime();
		$tz = $this->tz($uid);
		$today = $this->import->today($uid);
		$items = $this->store->items($uid);
		$floor = Insights::addDays($today, -(Meds::HISTORY_DAYS - 1));
		$logs = $this->store->logs($uid, $floor, $today);
		$first = $today;
		foreach ($items as $m) {
			$first = min($first, $m['schedFrom'], $m['startDay']);
		}
		foreach ($logs as $byDay) {
			foreach (array_keys($byDay) as $d) {
				$first = min($first, $d);
			}
		}
		$from = max($floor, $first);
		$adh = Meds::adherence($items, $logs, $from, $today, $now, $tz);
		$win = fn (array $days, int $n) => array_filter($days, fn ($d) => $d >= Insights::addDays($today, -($n - 1)), ARRAY_FILTER_USE_KEY);
		$sum = function (array $days): array {
			$t = ['taken' => 0, 'skipped' => 0, 'missed' => 0, 'pending' => 0];
			foreach ($days as $c) {
				foreach ($t as $k => $_) {
					$t[$k] += $c[$k];
				}
			}
			$t['pct'] = Meds::pct($t);
			return $t;
		};
		$heat = function (array $days, int $n) use ($today): array {
			$out = [];
			for ($i = $n - 1; $i >= 0; $i--) {
				$d = Insights::addDays($today, -$i);
				$c = $days[$d] ?? ['taken' => 0, 'skipped' => 0, 'missed' => 0, 'pending' => 0];
				$out[] = [Meds::level($c), $c['taken'], $c['taken'] + $c['skipped'] + $c['missed']];
			}
			return $out;
		};
		$views = [];
		$slots = [];
		$earlier = [];
		$prn = [];
		foreach ($items as $m) {
			$id = $m['id'];
			$its = $adh['items'][$id];
			$a = ['d30' => $sum($win($its['days'], 30)), 'd90' => $sum($win($its['days'], 90))];
			$days = [];
			for ($d = $from; $d <= $today; $d = Insights::addDays($d, 1)) {
				$days[$d] = $its['days'][$d] ?? ['taken' => 0, 'skipped' => 0, 'missed' => 0, 'pending' => 0];
			}
			$refill = Meds::refill($m, $logs[$id] ?? [], $today, $now, $tz);
			$views[] = $this->itemView($m, $refill, $a, $heat($its['days'], 90), $m['sched'] === 'prn' ? ['current' => 0, 'best' => 0] : Meds::streak($days, $today), $today);
			if ($m['sched'] === 'prn') {
				$ev = [];
				foreach ($logs[$id][$today] ?? [] as $slot => $l) {
					if (Meds::isPrnSlot((string)$slot) && $l['status'] === 'taken') {
						$ev[] = ['slot' => (string)$slot, 'at' => $l['at']];
					}
				}
				if (Meds::activeOn($m, $today)) {
					$prn[] = ['medId' => $id, 'count' => count($ev), 'events' => $ev, 'last' => $ev === [] ? null : max(array_column($ev, 'at'))];
				}
				continue;
			}
			foreach (Meds::dayRows($m, $today, $logs[$id][$today] ?? [], $now, $tz) as $r) {
				$slots[] = ['medId' => $id] + $r;
			}
			for ($i = 1; $i <= 2; $i++) {
				$d = Insights::addDays($today, -$i);
				foreach (Meds::dayRows($m, $d, $logs[$id][$d] ?? [], $now, $tz) as $r) {
					if ($r['status'] === 'missed') {
						$earlier[] = ['medId' => $id, 'day' => $d] + $r;
					}
				}
			}
		}
		usort($slots, fn ($a, $b) => [$a['dueAt'], $a['medId']] <=> [$b['dueAt'], $b['medId']]);
		usort($earlier, fn ($a, $b) => [$b['dueAt']] <=> [$a['dueAt']]);
		$overall = [];
		for ($d = $from; $d <= $today; $d = Insights::addDays($d, 1)) {
			$overall[$d] = $adh['days'][$d];
		}
		$todayC = Meds::dayCounts($slots);
		return [
			'today' => $today, 'now' => $now, 'tz' => $tz->getName(), 'items' => $views, 'slots' => $slots, 'earlier' => $earlier, 'prn' => $prn,
			'todayCounts' => $todayC,
			'adherence' => ['d30' => $sum($win($adh['days'], 30)), 'd90' => $sum($win($adh['days'], 90)), 'heat30' => $heat($adh['days'], 30), 'heat90' => $heat($adh['days'], 90)],
			'streak' => Meds::streak($overall, $today),
			'prefs' => $this->prefs($uid),
			'enums' => ['units' => Meds::UNITS, 'icons' => Meds::ICONS, 'colors' => Meds::COLORS, 'later' => Meds::LATER_MIN, 'max' => Meds::MAX_ITEMS, 'maxTimes' => Meds::MAX_TIMES, 'backfillDays' => Meds::BACKFILL_DAYS],
		];
	}

	// ---- items ---------------------------------------------------------------------------------------------------------

	public function save(string $uid, ?int $id, array $in): array {
		$today = $this->import->today($uid);
		$c = Meds::clean($in, $today);
		$now = $this->time->getTime();
		if ($id === null) {
			if ($this->store->count($uid) >= Meds::MAX_ITEMS) {
				throw new \InvalidArgumentException('too_many');
			}
			$this->store->insert($uid, $c, Meds::schedFrom($c, null, $today), $now);
		} else {
			$old = $this->store->find($uid, $id);
			if ($old === null) {
				throw new \DomainException('not_found');
			}
			$this->store->update($uid, $id, $c, Meds::schedFrom($c, $old, $today), $now);
		}
		$this->syncFlag($uid);
		return $this->overview($uid);
	}

	public function delete(string $uid, int $id): array {
		if (!$this->store->delete($uid, $id)) {
			throw new \DomainException('not_found');
		}
		$this->syncFlag($uid);
		return $this->overview($uid);
	}

	/** quick "refilled": sets the stock to a new count */
	public function setStock(string $uid, int $id, mixed $stock): array {
		$m = $this->store->find($uid, $id);
		if ($m === null) {
			throw new \DomainException('not_found');
		}
		if (!is_numeric($stock) || (float)$stock < 0 || (float)$stock > 1000000) {
			throw new \InvalidArgumentException('stock');
		}
		$this->store->setStock($uid, $id, round((float)$stock, 3));
		$this->settings->del($uid, 'meds_refill_sent');
		return $this->overview($uid);
	}

	// ---- dose log --------------------------------------------------------------------------------------------------------

	private function checkSlot(string $slot): void {
		if (!preg_match('/^(?:(?:[01]\d|2[0-3]):[0-5]\d|x\d{1,2})$/', $slot)) {
			throw new \InvalidArgumentException('slot');
		}
	}

	private function checkDay(string $uid, mixed $day): string {
		$today = $this->import->today($uid);
		$d = ($day === null || $day === '') ? $today : $day;
		if (!is_string($d) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || $d > $today || $d < Insights::addDays($today, -Meds::BACKFILL_DAYS)) {
			throw new \InvalidArgumentException('day');
		}
		return $d;
	}

	/** marks a dose as taken, skipped or "later"; for "as needed" items every call adds one dose */
	public function log(string $uid, int $id, array $in): array {
		$m = $this->store->find($uid, $id);
		if ($m === null) {
			throw new \DomainException('not_found');
		}
		$status = (string)($in['status'] ?? '');
		if (!in_array($status, ['taken', 'skipped', 'later'], true)) {
			throw new \InvalidArgumentException('status');
		}
		$now = $this->time->getTime();
		$today = $this->import->today($uid);
		$day = $this->checkDay($uid, $in['day'] ?? null);
		$until = null;
		if ($m['sched'] === 'prn') {
			if ($status !== 'taken') {
				throw new \InvalidArgumentException('status');
			}
			$used = array_keys($this->store->logs($uid, $day, $day)[$id][$day] ?? []);
			$n = 0;
			foreach ($used as $s) {
				if (Meds::isPrnSlot((string)$s)) {
					$n = max($n, (int)substr((string)$s, 1));
				}
			}
			if ($n >= 24) {
				throw new \InvalidArgumentException('too_many');
			}
			$slot = 'x' . ($n + 1);
		} else {
			$slot = (string)($in['slot'] ?? '');
			$this->checkSlot($slot);
			$known = Meds::slotsOn($m, $day);
			if (!in_array($slot, $known, true) && $this->store->getLog($uid, $id, $day, $slot) === null) {
				throw new \InvalidArgumentException('slot');
			}
			if ($status === 'later') {
				if ($day !== $today) {
					throw new \InvalidArgumentException('status');
				}
				$min = (int)($in['minutes'] ?? 30);
				if (!in_array($min, Meds::LATER_MIN, true)) {
					throw new \InvalidArgumentException('minutes');
				}
				$until = $now + $min * 60;
			}
		}
		$prev = $this->store->getLog($uid, $id, $day, $slot);
		$this->store->setLog($uid, $id, $day, $slot, $status, $now, $until);
		$this->adjustStock($uid, $m, ($prev['status'] ?? '') === 'taken', $status === 'taken');
		return $this->overview($uid);
	}

	/** takes a log away again (undo); a taken dose gives its units back to the stock */
	public function undo(string $uid, int $id, array $in): array {
		$m = $this->store->find($uid, $id);
		if ($m === null) {
			throw new \DomainException('not_found');
		}
		$day = $this->checkDay($uid, $in['day'] ?? null);
		$slot = (string)($in['slot'] ?? '');
		$this->checkSlot($slot);
		$prev = $this->store->getLog($uid, $id, $day, $slot);
		if ($prev === null) {
			throw new \DomainException('not_found');
		}
		$this->store->deleteLog($uid, $id, $day, $slot);
		$this->adjustStock($uid, $m, $prev['status'] === 'taken', false);
		return $this->overview($uid);
	}

	private function adjustStock(string $uid, array $m, bool $wasTaken, bool $isTaken): void {
		if ($m['stock'] === null || $wasTaken === $isTaken) {
			return;
		}
		$fresh = $this->store->find($uid, $m['id']);
		$stock = (float)($fresh['stock'] ?? 0);
		$stock = $isTaken ? max(0.0, $stock - $m['perDose']) : $stock + $m['perDose'];
		$this->store->setStock($uid, $m['id'], round($stock, 3));
	}

	// ---- since I started -------------------------------------------------------------------------------------------------

	public function impact(string $uid, int $id): array {
		$m = $this->store->find($uid, $id);
		if ($m === null) {
			throw new \DomainException('not_found');
		}
		$today = $this->import->today($uid);
		$from = Insights::addDays($m['startDay'], -(MedsImpact::BEFORE_DAYS + 7));
		$rows = $this->data->days($uid, $from);
		$ill = [];
		foreach ($this->data->habits($uid, $from) as $d => $tags) {
			if (in_array('illness', $tags, true)) {
				$ill[] = (string)$d;
			}
		}
		$near = 0;
		foreach ($this->store->items($uid) as $o) {
			if ($o['id'] !== $id && abs((strtotime($o['startDay'] . ' 12:00:00 UTC') - strtotime($m['startDay'] . ' 12:00:00 UTC')) / 86400) <= 14) {
				$near++;
			}
		}
		$res = $m['startDay'] > $today ? ['startDay' => $m['startDay'], 'daysSince' => 0, 'before' => null, 'after' => null, 'metrics' => [], 'tested' => 0] : MedsImpact::compute($rows, $m['startDay'], $today, $ill);
		return $res + ['id' => $id, 'name' => $m['name'], 'future' => $m['startDay'] > $today, 'illnessDaysLeftOut' => count($ill), 'otherStartsNearby' => $near,
			'minDays' => MedsImpact::MIN_N, 'beforeDays' => MedsImpact::BEFORE_DAYS, 'afterDays' => MedsImpact::AFTER_DAYS];
	}

	// ---- other parts of the app ------------------------------------------------------------------------------------------

	/**
	 * The part of the doctor report: what the person takes now (no notes, no stock). Null unless the person switched the section on
	 * (or $force: the person picked it for a share link) and has items.
	 */
	public function reportSection(string $uid, bool $force = false): ?array {
		if (!$force && !$this->prefs($uid)['report']) {
			return null;
		}
		$today = $this->import->today($uid);
		$items = array_values(array_filter($this->store->items($uid), fn ($m) => $m['startDay'] <= $today && ($m['endDay'] === null || $m['endDay'] >= Insights::addDays($today, -90))));
		if ($items === []) {
			return null;
		}
		$now = $this->time->getTime();
		$tz = $this->tz($uid);
		$logs = $this->store->logs($uid, Insights::addDays($today, -29), $today);
		$adh = Meds::adherence($items, $logs, Insights::addDays($today, -29), $today, $now, $tz);
		$out = [];
		foreach ($items as $m) {
			$out[] = ['name' => $m['name'], 'kind' => $m['kind'], 'dose' => $m['dose'], 'unit' => $m['unit'], 'sched' => $m['sched'], 'times' => $m['times'], 'weekdays' => $m['weekdays'],
				'startDay' => $m['startDay'], 'endDay' => $m['endDay'], 'ended' => $m['endDay'] !== null && $m['endDay'] < $today, 'adherence30' => $m['sched'] === 'prn' ? null : $adh['items'][$m['id']]['pct']];
		}
		return ['today' => $today, 'items' => $out];
	}

	/** context for the AI: only with the person's own opt-in for this data and a configured AI; names and adherence, no doses, no notes */
	public function aiAggregate(string $uid): ?array {
		if (!$this->settings->aiConfigured() || !$this->prefs($uid)['ai']) {
			return null;
		}
		$s = $this->reportSection($uid, true);
		if ($s === null) {
			return null;
		}
		$list = [];
		foreach ($s['items'] as $i) {
			$list[] = ['name' => $i['name'], 'type' => $i['kind'] === 'supp' ? 'supplement' : 'medication',
				'schedule' => $i['sched'] === 'prn' ? 'as needed' : count($i['times']) . ' time(s) per day' . ($i['sched'] === 'weekdays' ? ' on ' . count($i['weekdays']) . ' weekdays' : ''),
				'started' => $i['startDay'], 'ended' => $i['endDay'], 'doses_taken_last_30_days_percent' => $i['adherence30']];
		}
		return ['note' => 'Logged by the person themselves. Context only: never give advice about taking, stopping, changing or combining any of these.', 'items' => $list];
	}

	/** everything stored, for the JSON export of the person's data */
	public function exportDoc(string $uid): array {
		return ['items' => $this->store->items($uid), 'log' => $this->store->allLogs($uid), 'settings' => $this->prefs($uid)];
	}

	public function deleteAll(string $uid): array {
		$out = $this->store->deleteAll($uid);
		foreach (self::KEYS as $k) {
			$this->settings->del($uid, $k);
		}
		return $out;
	}

	// ---- reminders ---------------------------------------------------------------------------------------------------------

	private function jsonMap(string $uid, string $key): array {
		$j = json_decode($this->settings->get($uid, $key, '{}'), true);
		return is_array($j) ? $j : [];
	}

	/**
	 * Notifications to send now for one user (the reminder job sends them): one for all doses that are due, one per item whose stock
	 * is running low. Nothing inside quiet hours: doses held back are sent when the quiet hours end (within 8 hours of their time).
	 * What was sent is remembered, so nothing is sent twice.
	 *
	 * @return list<array{0:string,1:array,2:string}> subject, parameters, notification object
	 */
	public function pendingNotifications(string $uid): array {
		$now = $this->time->getTime();
		$tz = $this->tz($uid);
		$items = $this->store->items($uid);
		if ($items === []) {
			return [];
		}
		$p = $this->prefs($uid);
		$local = (new \DateTimeImmutable('@' . $now))->setTimezone($tz);
		if ($p['quiet']['on'] && Meds::inQuietHours($local, $p['quiet']['from'], $p['quiet']['to'])) {
			return [];
		}
		$out = [];
		$today = $local->format('Y-m-d');
		$logs = $this->store->logs($uid, Insights::addDays($today, -14), $today);
		$sent = Meds::pruneSent($this->jsonMap($uid, 'meds_sent'), $now);
		$due = Meds::dueReminders($items, $logs, $now, $tz, $sent);
		if ($due !== []) {
			$names = '';
			if ($p['names']) {
				$n = array_values(array_unique(array_column($due, 'name')));
				$names = implode(', ', array_slice($n, 0, 4)) . (count($n) > 4 ? ' …' : '');
			}
			$out[] = ['meds_due', ['n' => count($due), 'names' => $names], 'meds_due'];
			foreach ($due as $d) {
				$sent[$d['key']] = $now;
			}
		}
		$this->settings->set($uid, 'meds_sent', (string)json_encode((object)$sent));
		$rs = $this->jsonMap($uid, 'meds_refill_sent');
		foreach ($items as $m) {
			$id = (string)$m['id'];
			$r = $m['refillAlert'] ? Meds::refill($m, $logs[$m['id']] ?? [], $today, $now, $tz) : null;
			$low = $r !== null && ($r['low'] || $r['empty']);
			if ($low && !isset($rs[$id])) {
				$out[] = ['meds_refill', ['name' => $p['names'] ? $m['name'] : '', 'days' => $r['daysLeft'] ?? 0, 'day' => $r['runsOutDay'] ?? $today], 'meds_refill_' . $id];
				$rs[$id] = $now;
			} elseif (!$low && isset($rs[$id])) {
				unset($rs[$id]);
			}
		}
		$known = array_map(fn ($m) => (string)$m['id'], $items);
		$rs = array_intersect_key($rs, array_flip($known));
		$this->settings->set($uid, 'meds_refill_sent', (string)json_encode((object)$rs));
		return $out;
	}
}
