<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/**
 * Medications and supplements: validation, schedule expansion, dose status, adherence, streaks and refill countdown. Pure.
 *
 * It is a personal log, nothing more: no drug database, no interaction check, no dosing advice.
 *
 * Model. An item has a schedule (daily at fixed local times, selected weekdays, or "as needed"), a start day and an optional end day.
 * A dose slot is a (day, "HH:MM") pair in the user's own time zone, so a day always has the same slots, also on the days when the
 * clock changes; only the moment a slot falls due is computed through the time zone (see dueAt). A log row says what happened to a slot:
 * taken, skipped or "later" (snoozed). A slot without a row is upcoming, due, or missed, depending on the clock.
 *
 * History is never invented: an item only counts slots from "schedFrom" (the day it was created or its schedule last changed); before
 * that day only doses that were really logged count. Items taken as needed have no schedule and therefore no adherence.
 */
final class Meds {
	public const KINDS = ['med', 'supp'];
	public const UNITS = ['mg', 'mcg', 'g', 'ml', 'iu', 'tablet', 'capsule', 'drop', 'puff', 'patch', 'unit'];
	public const SCHEDULES = ['daily', 'weekdays', 'prn'];
	public const ICONS = ['pill', 'capsule', 'drop', 'syringe', 'leaf', 'heart', 'sun', 'moon', 'bottle', 'patch'];
	public const COLORS = ['#7c6cf2', '#14b8a6', '#2b8fd6', '#e5484d', '#f2994a', '#2bb673', '#d6409f', '#a16207', '#0e7490', '#64748b'];
	public const MAX_ITEMS = 60;
	public const MAX_TIMES = 8;
	/** a dose can be taken this long before its time and still counts as "due" */
	public const EARLY_MIN = 30;
	/** after this long without a log a dose counts as missed (it can still be logged afterwards) */
	public const GRACE_MIN = 180;
	/** doses can be logged for today and this many days back */
	public const BACKFILL_DAYS = 3;
	/** how long "later" postpones a dose */
	public const LATER_MIN = [15, 30, 60, 120];
	public const HISTORY_DAYS = 400;

	// ---- validation ------------------------------------------------------------------------------------------------------

	/** "08:00" -> minutes after midnight, null if not a time */
	public static function minutes(?string $hhmm): ?int {
		if ($hhmm === null || !preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', trim($hhmm), $m)) {
			return null;
		}
		return (int)$m[1] * 60 + (int)$m[2];
	}

	private static function validDay(mixed $d): bool {
		if (!is_string($d) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m)) {
			return false;
		}
		return checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
	}

	private static function text(mixed $v, int $max): ?string {
		$s = trim(strip_tags((string)$v));
		$s = trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s));
		$s = (string)preg_replace('/\s+/u', ' ', $s);
		if ($s === '') {
			return null;
		}
		return mb_substr($s, 0, $max);
	}

	private static function number(mixed $v, float $min, float $max, string $field, bool $nullable): ?float {
		if ($v === null || $v === '') {
			if ($nullable) {
				return null;
			}
			throw new \InvalidArgumentException($field);
		}
		if (is_string($v)) {
			$v = str_replace(',', '.', trim($v));
		}
		if (!is_numeric($v) || !is_finite((float)$v)) {
			throw new \InvalidArgumentException($field);
		}
		$f = (float)$v;
		if ($f < $min || $f > $max) {
			throw new \InvalidArgumentException($field);
		}
		return round($f, 3);
	}

	private static function bool(mixed $v): bool {
		return filter_var($v, FILTER_VALIDATE_BOOLEAN);
	}

	/**
	 * Validates and normalises the input of the edit form.
	 *
	 * @param array $in name, kind, dose, unit, schedule, times, weekdays, startDay, endDay, notes, color, icon, stock, perDose, refillDays, remind, refillAlert
	 * @param string $today the user's today (YYYY-MM-DD)
	 * @return array{name:string,kind:string,dose:?float,unit:string,sched:string,times:list<string>,weekdays:list<int>,startDay:string,endDay:?string,notes:?string,color:string,icon:string,stock:?float,perDose:float,refillDays:int,remind:bool,refillAlert:bool}
	 * @throws \InvalidArgumentException with the name of the invalid field
	 */
	public static function clean(array $in, string $today): array {
		$name = self::text($in['name'] ?? '', 80);
		if ($name === null) {
			throw new \InvalidArgumentException('name');
		}
		$kind = (string)($in['kind'] ?? 'med');
		if (!in_array($kind, self::KINDS, true)) {
			throw new \InvalidArgumentException('kind');
		}
		$dose = self::number($in['dose'] ?? null, 0.001, 100000, 'dose', true);
		$unit = (string)($in['unit'] ?? 'mg');
		if (!in_array($unit, self::UNITS, true)) {
			throw new \InvalidArgumentException('unit');
		}
		$sched = (string)($in['schedule'] ?? 'daily');
		if (!in_array($sched, self::SCHEDULES, true)) {
			throw new \InvalidArgumentException('schedule');
		}
		$times = [];
		$weekdays = [];
		if ($sched !== 'prn') {
			$raw = $in['times'] ?? [];
			if (!is_array($raw) || $raw === [] || count($raw) > self::MAX_TIMES) {
				throw new \InvalidArgumentException('times');
			}
			foreach ($raw as $t) {
				$m = self::minutes(is_string($t) ? $t : null);
				if ($m === null) {
					throw new \InvalidArgumentException('times');
				}
				$times[sprintf('%02d:%02d', intdiv($m, 60), $m % 60)] = true;
			}
			$times = array_keys($times);
			sort($times);
		}
		if ($sched === 'weekdays') {
			$raw = $in['weekdays'] ?? [];
			if (!is_array($raw) || $raw === []) {
				throw new \InvalidArgumentException('weekdays');
			}
			foreach ($raw as $d) {
				if (!is_numeric($d) || (int)$d < 1 || (int)$d > 7 || (string)(int)$d !== (string)$d) {
					throw new \InvalidArgumentException('weekdays');
				}
				$weekdays[(int)$d] = true;
			}
			$weekdays = array_keys($weekdays);
			sort($weekdays);
		}
		$start = $in['startDay'] ?? $today;
		$start = ($start === null || $start === '') ? $today : $start;
		if (!self::validDay($start) || $start < Insights::addDays($today, -3650) || $start > Insights::addDays($today, 365)) {
			throw new \InvalidArgumentException('startDay');
		}
		$end = $in['endDay'] ?? null;
		if ($end !== null && $end !== '') {
			if (!self::validDay($end) || $end < $start || $end > Insights::addDays($today, 3650)) {
				throw new \InvalidArgumentException('endDay');
			}
		} else {
			$end = null;
		}
		$color = (string)($in['color'] ?? self::COLORS[0]);
		if (!in_array($color, self::COLORS, true)) {
			throw new \InvalidArgumentException('color');
		}
		$icon = (string)($in['icon'] ?? 'pill');
		if (!in_array($icon, self::ICONS, true)) {
			throw new \InvalidArgumentException('icon');
		}
		$stock = self::number($in['stock'] ?? null, 0, 1000000, 'stock', true);
		$per = self::number($in['perDose'] ?? 1, 0.01, 1000, 'perDose', false);
		$rd = $in['refillDays'] ?? 7;
		if (!is_numeric($rd) || (int)$rd < 1 || (int)$rd > 90 || (string)(int)$rd !== (string)$rd) {
			throw new \InvalidArgumentException('refillDays');
		}
		return [
			'name' => $name, 'kind' => $kind, 'dose' => $dose, 'unit' => $unit, 'sched' => $sched, 'times' => $times, 'weekdays' => $weekdays,
			'startDay' => $start, 'endDay' => $end, 'notes' => self::text($in['notes'] ?? '', 500), 'color' => $color, 'icon' => $icon,
			'stock' => $stock, 'perDose' => (float)$per, 'refillDays' => (int)$rd,
			'remind' => $sched !== 'prn' && self::bool($in['remind'] ?? false), 'refillAlert' => $stock !== null && self::bool($in['refillAlert'] ?? true),
		];
	}

	/** first day whose missing doses count: today for a new item, the day of the change when the schedule changed */
	public static function schedFrom(array $new, ?array $old, string $today): string {
		$floor = max($new['startDay'], $today);
		if ($old === null) {
			return $floor;
		}
		$same = $old['sched'] === $new['sched'] && $old['times'] === $new['times'] && $old['weekdays'] === $new['weekdays'];
		return $same ? max($old['schedFrom'], $new['startDay']) : $floor;
	}

	// ---- schedule expansion ----------------------------------------------------------------------------------------------

	/** ISO weekday 1 (Monday) to 7 (Sunday) of a calendar date; independent of any time zone */
	public static function isoWeekday(string $day): int {
		return (int)(new \DateTimeImmutable($day . ' 12:00:00', new \DateTimeZone('UTC')))->format('N');
	}

	public static function activeOn(array $m, string $day): bool {
		return $day >= $m['startDay'] && ($m['endDay'] === null || $day <= $m['endDay']);
	}

	/** the scheduled slots of an item on a day ("as needed" items have none) */
	public static function slotsOn(array $m, string $day): array {
		if ($m['sched'] === 'prn' || !self::activeOn($m, $day)) {
			return [];
		}
		if ($m['sched'] === 'weekdays' && !in_array(self::isoWeekday($day), $m['weekdays'], true)) {
			return [];
		}
		return $m['times'];
	}

	/**
	 * The moment a slot falls due. A time that does not exist on the day the clock jumps forward (02:30 on a 02:00 -> 03:00 day) falls due
	 * at the same instant as the first time after the gap; a time that happens twice when the clock goes back falls due the first time.
	 */
	public static function dueAt(string $day, string $slot, \DateTimeZone $tz): int {
		return (new \DateTimeImmutable($day . ' ' . $slot . ':00', $tz))->getTimestamp();
	}

	public static function isPrnSlot(string $slot): bool {
		return $slot !== '' && $slot[0] === 'x';
	}

	/** slots that count for a day: the scheduled ones (from schedFrom on) plus slots with a taken/skipped log of an earlier schedule */
	public static function countedSlots(array $m, string $day, array $logsOfDay): array {
		if ($m['sched'] === 'prn') {
			return [];
		}
		$slots = $day >= $m['schedFrom'] ? self::slotsOn($m, $day) : [];
		foreach ($logsOfDay as $slot => $l) {
			$slot = (string)$slot;
			if (!self::isPrnSlot($slot) && in_array($l['status'], ['taken', 'skipped'], true) && !in_array($slot, $slots, true)) {
				$slots[] = $slot;
			}
		}
		sort($slots);
		return $slots;
	}

	/**
	 * Status of one slot: taken, skipped, later (snoozed, still waiting), upcoming, due (from 30 minutes before to 3 hours after) or missed.
	 *
	 * @return array{slot:string,dueAt:int,status:string,at:?int,snoozeUntil:?int}
	 */
	public static function slotStatus(string $day, string $slot, ?array $log, int $now, \DateTimeZone $tz): array {
		$due = self::dueAt($day, $slot, $tz);
		$out = ['slot' => $slot, 'dueAt' => $due, 'status' => 'upcoming', 'at' => $log['at'] ?? null, 'snoozeUntil' => null];
		if ($log !== null && in_array($log['status'], ['taken', 'skipped'], true)) {
			$out['status'] = $log['status'];
			return $out;
		}
		if ($log !== null && $log['status'] === 'later' && ($log['snoozeUntil'] ?? 0) > $now) {
			$out['status'] = 'later';
			$out['snoozeUntil'] = (int)$log['snoozeUntil'];
			return $out;
		}
		$out['at'] = null;
		$out['status'] = $now < $due - self::EARLY_MIN * 60 ? 'upcoming' : ($now <= $due + self::GRACE_MIN * 60 ? 'due' : 'missed');
		return $out;
	}

	/** the slots of one item on a day with their status, in time order */
	public static function dayRows(array $m, string $day, array $logsOfDay, int $now, \DateTimeZone $tz): array {
		$rows = [];
		foreach (self::countedSlots($m, $day, $logsOfDay) as $slot) {
			$rows[] = self::slotStatus($day, $slot, $logsOfDay[$slot] ?? null, $now, $tz);
		}
		return $rows;
	}

	/** counts of a day: taken, skipped, missed (decided) and pending (upcoming, due, later) */
	public static function dayCounts(array $rows): array {
		$c = ['taken' => 0, 'skipped' => 0, 'missed' => 0, 'pending' => 0];
		foreach ($rows as $r) {
			$k = match ($r['status']) { 'taken' => 'taken', 'skipped' => 'skipped', 'missed' => 'missed', default => 'pending' };
			$c[$k]++;
		}
		return $c;
	}

	// ---- adherence, heat map, streaks ------------------------------------------------------------------------------------

	private static function addCounts(array $a, array $b): array {
		foreach ($a as $k => $v) {
			$a[$k] = $v + ($b[$k] ?? 0);
		}
		return $a;
	}

	/**
	 * Per item and overall: counts per day and totals for from..to.
	 * adherence = taken / (taken + skipped + missed): doses that are still to come do not count, a skipped dose counts as not taken.
	 *
	 * @param list<array> $items
	 * @param array<int,array<string,array<string,array>>> $logs med id -> day -> slot -> log {status, at, snoozeUntil}
	 * @return array{items:array<int,array>,days:array<string,array>,total:array}
	 */
	public static function adherence(array $items, array $logs, string $from, string $to, int $now, \DateTimeZone $tz): array {
		$perItem = [];
		$days = [];
		$zero = ['taken' => 0, 'skipped' => 0, 'missed' => 0, 'pending' => 0];
		for ($d = $from; $d <= $to; $d = Insights::addDays($d, 1)) {
			$days[$d] = $zero;
		}
		foreach ($items as $m) {
			$id = (int)$m['id'];
			$it = ['days' => [], 'total' => $zero];
			if ($m['sched'] !== 'prn') {
				foreach ($days as $d => $_) {
					$c = self::dayCounts(self::dayRows($m, $d, $logs[$id][$d] ?? [], $now, $tz));
					if (array_sum($c) > 0) {
						$it['days'][$d] = $c;
						$it['total'] = self::addCounts($it['total'], $c);
						$days[$d] = self::addCounts($days[$d], $c);
					}
				}
			}
			$it['pct'] = self::pct($it['total']);
			$perItem[$id] = $it;
		}
		$total = $zero;
		foreach ($days as $c) {
			$total = self::addCounts($total, $c);
		}
		$total['pct'] = self::pct($total);
		return ['items' => $perItem, 'days' => $days, 'total' => $total];
	}

	/** percent (0-100, one decimal) of the decided doses that were taken; null without decided doses */
	public static function pct(array $c): ?float {
		$n = $c['taken'] + $c['skipped'] + $c['missed'];
		return $n === 0 ? null : round(100 * $c['taken'] / $n, 1);
	}

	/** heat map level of a day: none (nothing scheduled), pending (only doses to come), 0 (nothing taken) to 4 (everything taken) */
	public static function level(array $c): string {
		$n = $c['taken'] + $c['skipped'] + $c['missed'];
		if ($n === 0) {
			return $c['pending'] > 0 ? 'pending' : 'none';
		}
		$p = $c['taken'] / $n;
		return $p >= 1.0 ? '4' : ($p >= 0.75 ? '3' : ($p >= 0.5 ? '2' : ($p > 0 ? '1' : '0')));
	}

	/**
	 * Current and best streak of days on which every scheduled dose was taken. Days without doses neither add nor break;
	 * a day that is still open today does not break the streak (and does not count until it is complete).
	 *
	 * @param array<string,array> $days day -> counts, from the first tracked day to today
	 * @return array{current:int,best:int}
	 */
	public static function streak(array $days, string $today): array {
		ksort($days);
		$cur = 0;
		$best = 0;
		$run = 0;
		foreach ($days as $d => $c) {
			$decided = $c['taken'] + $c['skipped'] + $c['missed'];
			if ($c['missed'] + $c['skipped'] > 0) {
				$run = 0;
			} elseif ($decided > 0 && $c['pending'] === 0) {
				$run++;
				$best = max($best, $run);
			}
		}
		// current: walk back from today
		$keys = array_keys($days);
		for ($i = count($keys) - 1; $i >= 0; $i--) {
			if ($keys[$i] > $today) {
				continue;
			}
			$c = $days[$keys[$i]];
			if ($c['missed'] + $c['skipped'] > 0) {
				break;
			}
			if ($c['taken'] > 0 && $c['pending'] === 0) {
				$cur++;
			}
		}
		return ['current' => $cur, 'best' => $best];
	}

	// ---- stock and refill ------------------------------------------------------------------------------------------------

	/**
	 * How long the stock lasts. Scheduled items are walked through day by day (weekdays and the end date are respected); items taken as
	 * needed use the average of the last 14 days. daysLeft = days that are covered completely; runsOutDay = the first day with a dose
	 * that cannot be taken any more. Null stock: no counting. daysLeft null: the stock lasts to the end date (or there is no use to project).
	 *
	 * @param array<string,array> $logsOfItem day -> slot -> log of this item
	 * @return array{stock:float,daysLeft:?int,runsOutDay:?string,low:bool,empty:bool}|null
	 */
	public static function refill(array $m, array $logsOfItem, string $today, int $now, \DateTimeZone $tz): ?array {
		if ($m['stock'] === null) {
			return null;
		}
		$per = (float)$m['perDose'];
		$stock = (float)$m['stock'];
		$out = ['stock' => $stock, 'daysLeft' => null, 'runsOutDay' => null, 'low' => false, 'empty' => $stock + 1e-9 < $per];
		if ($m['sched'] === 'prn') {
			$n = 0;
			for ($i = 0; $i < 14; $i++) {
				foreach ($logsOfItem[Insights::addDays($today, -$i)] ?? [] as $l) {
					$n += $l['status'] === 'taken' ? 1 : 0;
				}
			}
			if ($n === 0) {
				return $out;
			}
			$left = (int)floor($stock / ($per * $n / 14));
			$out['daysLeft'] = $left;
			$out['runsOutDay'] = Insights::addDays($today, $left);
			$out['low'] = $left <= $m['refillDays'];
			return $out;
		}
		$remaining = $stock;
		$todayPending = false;
		for ($i = 0; $i <= 400; $i++) {
			$day = Insights::addDays($today, $i);
			if ($m['endDay'] !== null && $day > $m['endDay']) {
				return $out; // the supply lasts until the course ends
			}
			foreach (self::slotsOn($m, $day) as $slot) {
				if ($i === 0) {
					$st = self::slotStatus($day, $slot, $logsOfItem[$day][$slot] ?? null, $now, $tz)['status'];
					if (!in_array($st, ['upcoming', 'due', 'later'], true)) {
						continue;
					}
					$todayPending = true;
				}
				if ($remaining + 1e-9 < $per) {
					$out['runsOutDay'] = $day;
					$out['daysLeft'] = $i === 0 ? 0 : max(0, $i - ($todayPending ? 0 : 1));
					$out['low'] = $out['daysLeft'] <= $m['refillDays'];
					return $out;
				}
				$remaining -= $per;
			}
		}
		return $out;
	}

	// ---- time helpers for the reminder job ------------------------------------------------------------------------------

	/** true when the clock minute is inside the quiet hours (which may wrap around midnight, e.g. 22:00-07:00) */
	public static function inQuietHours(\DateTimeImmutable $local, ?string $from, ?string $to): bool {
		$f = self::minutes($from);
		$t = self::minutes($to);
		if ($f === null || $t === null || $f === $t) {
			return false;
		}
		$now = (int)$local->format('G') * 60 + (int)$local->format('i');
		return $f < $t ? ($now >= $f && $now < $t) : ($now >= $f || $now < $t);
	}

	/** how long after its time a reminder can still be sent (a dose held back by quiet hours is sent when they end, within this window) */
	public const NOTIFY_WINDOW_MIN = 480;

	/**
	 * Slots that deserve a reminder right now: scheduled, not logged as taken or skipped, due (or snoozed time over), inside the window,
	 * not reminded yet. The caller sends one notification for the whole list and remembers the keys.
	 *
	 * @param array<int,array<string,array>> $logs med id -> day -> slot -> log (today and yesterday are enough)
	 * @param array<string,mixed> $sent keys of reminders already sent
	 * @return list<array{key:string,medId:int,name:string,day:string,slot:string,dueAt:int}>
	 */
	public static function dueReminders(array $items, array $logs, int $now, \DateTimeZone $tz, array $sent): array {
		$local = (new \DateTimeImmutable('@' . $now))->setTimezone($tz);
		$days = [$local->modify('-1 day')->format('Y-m-d'), $local->format('Y-m-d')];
		$out = [];
		foreach ($items as $m) {
			if (!$m['remind'] || $m['sched'] === 'prn') {
				continue;
			}
			foreach ($days as $day) {
				foreach (self::dayRows($m, $day, $logs[(int)$m['id']][$day] ?? [], $now, $tz) as $r) {
					if (!in_array($r['status'], ['due', 'missed'], true) && !($r['status'] === 'upcoming' && $now >= $r['dueAt'])) {
						continue;
					}
					if ($day < $m['schedFrom'] || $now < $r['dueAt'] || $now > $r['dueAt'] + self::NOTIFY_WINDOW_MIN * 60) {
						continue;
					}
					$log = $logs[(int)$m['id']][$day][$r['slot']] ?? null;
					$key = (int)$m['id'] . '|' . $day . '|' . $r['slot'] . ($log !== null && $log['status'] === 'later' ? '|' . (int)$log['snoozeUntil'] : '');
					if (isset($sent[$key])) {
						continue;
					}
					$out[] = ['key' => $key, 'medId' => (int)$m['id'], 'name' => (string)$m['name'], 'day' => $day, 'slot' => $r['slot'], 'dueAt' => $r['dueAt']];
				}
			}
		}
		usort($out, fn ($a, $b) => [$a['dueAt'], $a['medId']] <=> [$b['dueAt'], $b['medId']]);
		return $out;
	}

	/** keeps only the entries of the last days (the list of sent reminders must not grow forever) */
	public static function pruneSent(array $sent, int $now, int $keepDays = 3): array {
		return array_filter($sent, fn ($ts) => is_numeric($ts) && (int)$ts >= $now - $keepDays * 86400);
	}
}
