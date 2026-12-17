<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/**
 * Check-ups & vaccinations (Vorsorge & Impfpass): a private planner. Pure rules without Nextcloud: strict validation of what the user types,
 * the due date of an entry (last date + interval in calendar-safe months, or a fixed next appointment), the status (never, ok, soon, overdue,
 * done), the order by urgency, the "up to date" share and which reminders are due (one per entry and due-date episode, never twice).
 *
 * Nothing here is medical advice: the presets only carry a typical interval; national recommendations differ.
 * All dates are plain "YYYY-MM-DD" strings in the person's own time zone; "today" always comes from the caller.
 */
final class Prevention {
	public const KINDS = ['vaccine', 'checkup'];
	public const MAX_ITEMS = 80;
	public const MAX_DATES = 40;
	public const MAX_NAME = 60;
	public const MAX_NOTE = 200;
	public const MAX_DATE_NOTE = 120;
	public const MAX_INTERVAL = 600;
	public const SOON_DAYS = 60;
	public const LEADS = [0, 14, 30, 60];
	public const DEFAULT_LEAD = 30;
	public const MIN_DATE = '1900-01-01';
	/** a done date may be tomorrow (time zone skew) but never further ahead */
	public const DONE_FUTURE_DAYS = 1;
	public const NEXT_FUTURE_YEARS = 20;
	public const REMIND_FROM_HOUR = 8;
	public const REMIND_TO_HOUR = 20;
	public const STATUSES = ['overdue', 'soon', 'never', 'ok', 'done'];

	/** key => kind and the typical interval in months (0 = one-time / basic immunisation, no due date). Labels live in the UI (4 languages). */
	public const PRESETS = [
		'tdap' => ['kind' => 'vaccine', 'months' => 120],
		'tbe' => ['kind' => 'vaccine', 'months' => 60],
		'flu' => ['kind' => 'vaccine', 'months' => 12],
		'covid' => ['kind' => 'vaccine', 'months' => 12],
		'mmr' => ['kind' => 'vaccine', 'months' => 0],
		'hepa' => ['kind' => 'vaccine', 'months' => 0],
		'hepb' => ['kind' => 'vaccine', 'months' => 0],
		'hpv' => ['kind' => 'vaccine', 'months' => 0],
		'pneumo' => ['kind' => 'vaccine', 'months' => 0],
		'zoster' => ['kind' => 'vaccine', 'months' => 0],
		'travel' => ['kind' => 'vaccine', 'months' => 0],
		'gp' => ['kind' => 'checkup', 'months' => 24],
		'dentist' => ['kind' => 'checkup', 'months' => 6],
		'skin' => ['kind' => 'checkup', 'months' => 24],
		'eyes' => ['kind' => 'checkup', 'months' => 24],
		'colon' => ['kind' => 'checkup', 'months' => 120],
		'gyn' => ['kind' => 'checkup', 'months' => 12],
		'uro' => ['kind' => 'checkup', 'months' => 12],
	];

	public static function emptyData(): array {
		return ['next' => 1, 'items' => []];
	}

	// ---- dates --------------------------------------------------------------------------------------------------------------

	/** strict "YYYY-MM-DD" that exists in the calendar and is not before 1900; null otherwise */
	public static function validDate(mixed $v): ?string {
		if (!is_string($v) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $v, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1]) || $v < self::MIN_DATE) {
			return null;
		}
		return $v;
	}

	public static function addDays(string $date, int $n): string {
		return gmdate('Y-m-d', (int)strtotime($date . ' 12:00:00 UTC') + $n * 86400);
	}

	/** whole days from $a to $b (negative when $b is earlier) */
	public static function daysBetween(string $a, string $b): int {
		return (int)round(((int)strtotime($b . ' 12:00:00 UTC') - (int)strtotime($a . ' 12:00:00 UTC')) / 86400);
	}

	/** calendar-safe: 31 Jan + 1 month = 28/29 Feb, 29 Feb + 12 months = 28 Feb. Always computed from the original date, so nothing drifts. */
	public static function addMonths(string $date, int $months): string {
		[$y, $m, $d] = array_map('intval', explode('-', $date));
		$t = $y * 12 + ($m - 1) + $months;
		$ny = (int)floor($t / 12);
		$nm = $t - $ny * 12 + 1;
		$dim = (int)gmdate('t', (int)gmmktime(12, 0, 0, $nm, 1, $ny));
		return sprintf('%04d-%02d-%02d', $ny, $nm, min($d, $dim));
	}

	// ---- validation ---------------------------------------------------------------------------------------------------------

	/**
	 * Plain one-line text. Strict: no "<" or ">" (no HTML at all), not longer than $max characters. Control and invisible formatting characters
	 * become spaces, spaces are collapsed.
	 *
	 * @throws \InvalidArgumentException with $field
	 */
	public static function text(mixed $v, int $max, string $field, bool $required = false): string {
		if ($v === null) {
			$v = '';
		}
		if (!is_string($v) && !is_int($v) && !is_float($v)) {
			throw new \InvalidArgumentException($field);
		}
		$s = (string)mb_convert_encoding((string)$v, 'UTF-8', 'UTF-8');
		$s = (string)preg_replace('/[\x00-\x1F\x7F\x{80}-\x{9F}\x{200B}-\x{200F}\x{2028}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{206F}\x{FEFF}\x{FFF9}-\x{FFFB}]+/u', ' ', $s);
		$s = trim((string)preg_replace('/\s+/u', ' ', $s));
		if (str_contains($s, '<') || str_contains($s, '>') || mb_strlen($s) > $max || ($required && $s === '')) {
			throw new \InvalidArgumentException($field);
		}
		return $s;
	}

	private static function interval(mixed $v): int {
		if (is_string($v) && preg_match('/^\d{1,3}$/D', trim($v))) {
			$v = (int)trim($v);
		}
		if (!is_int($v) || $v < 0 || $v > self::MAX_INTERVAL) {
			throw new \InvalidArgumentException('interval');
		}
		return $v;
	}

	/**
	 * @param mixed $v list of dates or of {date, note}
	 * @return list<array{date:string,note:string}> newest first, one entry per day (the last one given wins)
	 * @throws \InvalidArgumentException 'done'
	 */
	public static function doneList(mixed $v, string $today): array {
		if (!is_array($v) || count($v) > self::MAX_DATES) {
			throw new \InvalidArgumentException('done');
		}
		$max = self::addDays($today, self::DONE_FUTURE_DAYS);
		$by = [];
		foreach ($v as $x) {
			$date = self::validDate(is_array($x) ? ($x['date'] ?? null) : $x);
			if ($date === null || $date > $max) {
				throw new \InvalidArgumentException('done');
			}
			try {
				$note = is_array($x) ? self::text($x['note'] ?? '', self::MAX_DATE_NOTE, 'done') : '';
			} catch (\InvalidArgumentException) {
				throw new \InvalidArgumentException('done');
			}
			$by[$date] = $note;
		}
		krsort($by, SORT_STRING);
		$out = [];
		foreach ($by as $d => $n) {
			$out[] = ['date' => (string)$d, 'note' => $n];
		}
		return $out;
	}

	/**
	 * Validates the fields of an entry. On creation "preset" (a key of PRESETS) or "kind" + "name" are needed; a preset entry carries its kind and
	 * no name, its interval defaults to the preset's typical one. When changing an entry ($old) only the given fields change; preset and kind of a
	 * preset entry cannot change.
	 *
	 * @return array{kind:string,preset:?string,name:string,interval:int,next:?string,note:string,done:list<array{date:string,note:string}>}
	 * @throws \InvalidArgumentException with the name of the field
	 */
	public static function clean(array $in, string $today, ?array $old = null): array {
		$o = $old === null ? ['kind' => '', 'preset' => null, 'name' => '', 'interval' => 0, 'next' => null, 'note' => '', 'done' => []]
			: array_intersect_key($old, array_flip(['kind', 'preset', 'name', 'interval', 'next', 'note', 'done']));
		$has = static fn (string $k): bool => array_key_exists($k, $in);
		$preset = $in['preset'] ?? null;
		if ($old === null) {
			if ($preset !== null && $preset !== '') {
				if (!is_string($preset) || !isset(self::PRESETS[$preset])) {
					throw new \InvalidArgumentException('preset');
				}
				$o['preset'] = $preset;
				$o['kind'] = self::PRESETS[$preset]['kind'];
				$o['name'] = '';
				$o['interval'] = self::PRESETS[$preset]['months'];
			} else {
				$k = $in['kind'] ?? null;
				if (!is_string($k) || !in_array($k, self::KINDS, true)) {
					throw new \InvalidArgumentException('kind');
				}
				$o['kind'] = $k;
				$o['name'] = self::text($in['name'] ?? '', self::MAX_NAME, 'name', true);
			}
		} elseif ($o['preset'] === null) {
			if ($has('kind')) {
				if (!is_string($in['kind']) || !in_array($in['kind'], self::KINDS, true)) {
					throw new \InvalidArgumentException('kind');
				}
				$o['kind'] = $in['kind'];
			}
			if ($has('name')) {
				$o['name'] = self::text($in['name'], self::MAX_NAME, 'name', true);
			}
		}
		if ($has('interval')) {
			$o['interval'] = self::interval($in['interval']);
		}
		if ($has('next')) {
			$n = $in['next'];
			if ($n === null || $n === '') {
				$o['next'] = null;
			} else {
				$d = self::validDate($n);
				if ($d === null || $d > self::addMonths($today, self::NEXT_FUTURE_YEARS * 12)) {
					throw new \InvalidArgumentException('next');
				}
				$o['next'] = $d;
			}
		}
		if ($has('note')) {
			$o['note'] = self::text($in['note'], self::MAX_NOTE, 'note');
		}
		if ($has('done')) {
			$o['done'] = self::doneList($in['done'], $today);
		}
		return ['kind' => $o['kind'], 'preset' => $o['preset'], 'name' => $o['name'], 'interval' => $o['interval'], 'next' => $o['next'], 'note' => $o['note'], 'done' => $o['done']];
	}

	/** reads the stored JSON back defensively: anything that does not validate is dropped */
	public static function normalize(mixed $stored): array {
		$j = is_string($stored) ? json_decode($stored, true) : $stored;
		if (!is_array($j) || !is_array($j['items'] ?? null)) {
			return self::emptyData();
		}
		$items = [];
		$seen = [];
		foreach (array_slice($j['items'], 0, self::MAX_ITEMS) as $it) {
			if (!is_array($it) || !is_int($it['id'] ?? null) || $it['id'] < 1 || isset($seen[$it['id']])) {
				continue;
			}
			try {
				$c = self::clean($it, '2999-12-31');
			} catch (\InvalidArgumentException) {
				continue;
			}
			$seen[$it['id']] = true;
			$items[] = ['id' => $it['id']] + $c;
		}
		$next = max(1, (int)($j['next'] ?? 1), ($items === [] ? 0 : max(array_column($items, 'id'))) + 1);
		return ['next' => $next, 'items' => $items];
	}

	// ---- operations on the stored data (no storage here) -------------------------------------------------------------------

	/**
	 * @return array{0:array,1:array} data and the new entry
	 * @throws \InvalidArgumentException|\DomainException 'limit' (80 entries), 'duplicate' (the same preset twice)
	 */
	public static function create(array $data, array $in, string $today): array {
		$c = self::clean($in, $today);
		if (count($data['items']) >= self::MAX_ITEMS) {
			throw new \DomainException('limit');
		}
		if ($c['preset'] !== null && in_array($c['preset'], array_column($data['items'], 'preset'), true)) {
			throw new \DomainException('duplicate');
		}
		$item = ['id' => $data['next']] + $c;
		$data['items'][] = $item;
		$data['next']++;
		return [$data, $item];
	}

	private static function index(array $data, int $id): int {
		foreach ($data['items'] as $i => $it) {
			if ($it['id'] === $id) {
				return $i;
			}
		}
		throw new \DomainException('not_found');
	}

	/** @return array{0:array,1:array} */
	public static function update(array $data, int $id, array $in, string $today): array {
		$i = self::index($data, $id);
		$data['items'][$i] = ['id' => $id] + self::clean($in, $today, $data['items'][$i]);
		return [$data, $data['items'][$i]];
	}

	public static function remove(array $data, int $id): array {
		$i = self::index($data, $id);
		array_splice($data['items'], $i, 1);
		return $data;
	}

	/**
	 * Adds a date to the history (default today); the same day twice only changes its note.
	 *
	 * @return array{0:array,1:array}
	 * @throws \InvalidArgumentException 'date' / 'note'; \DomainException 'not_found', 'limit' (40 dates)
	 */
	public static function markDone(array $data, int $id, mixed $date, mixed $note, string $today): array {
		$i = self::index($data, $id);
		$d = ($date === null || $date === '') ? $today : self::validDate($date);
		if ($d === null || $d > self::addDays($today, self::DONE_FUTURE_DAYS)) {
			throw new \InvalidArgumentException('date');
		}
		$n = self::text($note, self::MAX_DATE_NOTE, 'note');
		$done = $data['items'][$i]['done'];
		$found = false;
		foreach ($done as $k => $x) {
			if ($x['date'] === $d) {
				$done[$k]['note'] = $n;
				$found = true;
			}
		}
		if (!$found) {
			if (count($done) >= self::MAX_DATES) {
				throw new \DomainException('limit');
			}
			$done[] = ['date' => $d, 'note' => $n];
		}
		usort($done, static fn ($a, $b) => strcmp($b['date'], $a['date']));
		$data['items'][$i]['done'] = $done;
		return [$data, $data['items'][$i]];
	}

	/** @return array{0:array,1:array} @throws \DomainException 'not_found' */
	public static function unmarkDone(array $data, int $id, mixed $date): array {
		$i = self::index($data, $id);
		$d = self::validDate($date);
		$left = array_values(array_filter($data['items'][$i]['done'], static fn ($x) => $x['date'] !== $d));
		if ($d === null || count($left) === count($data['items'][$i]['done'])) {
			throw new \DomainException('not_found');
		}
		$data['items'][$i]['done'] = $left;
		return [$data, $data['items'][$i]];
	}

	// ---- due date, status, order ------------------------------------------------------------------------------------------

	public static function last(array $item): ?string {
		$dates = array_column($item['done'], 'date');
		return $dates === [] ? null : max($dates);
	}

	/**
	 * The fixed next appointment wins while it is still ahead of the last done date; otherwise last + interval.
	 * (A done date on or after the appointment means the appointment took place, so the interval takes over again.)
	 *
	 * @return array{0:?string,1:?string} due date and its source ('appointment' | 'interval')
	 */
	public static function due(array $item): array {
		$last = self::last($item);
		if ($item['next'] !== null && ($last === null || $item['next'] > $last)) {
			return [$item['next'], 'appointment'];
		}
		if ($item['interval'] > 0 && $last !== null) {
			return [self::addMonths($last, $item['interval']), 'interval'];
		}
		return [null, null];
	}

	/** never (nothing done yet) | ok | soon (due in at most 60 days) | overdue | done (one-time, finished) */
	public static function status(array $item, string $today): string {
		[$due] = self::due($item);
		$last = self::last($item);
		if ($due === null) {
			return $last === null ? 'never' : 'done';
		}
		$days = self::daysBetween($today, $due);
		if ($days < 0) {
			return 'overdue';
		}
		if ($last === null) {
			return 'never';
		}
		return $days <= self::SOON_DAYS ? 'soon' : 'ok';
	}

	public static function view(array $item, string $today): array {
		[$due, $src] = self::due($item);
		$last = self::last($item);
		$lastNote = '';
		foreach ($item['done'] as $x) {
			if ($x['date'] === $last) {
				$lastNote = $x['note'];
			}
		}
		return ['id' => $item['id'], 'kind' => $item['kind'], 'preset' => $item['preset'], 'name' => $item['name'], 'interval' => $item['interval'], 'next' => $item['next'],
			'note' => $item['note'], 'done' => $item['done'], 'last' => $last, 'lastNote' => $lastNote, 'due' => $due, 'dueSource' => $src,
			'days' => $due === null ? null : self::daysBetween($today, $due), 'status' => self::status($item, $today)];
	}

	/** most urgent first: overdue (longest first), soon (nearest first), never, ok (nearest first), done */
	public static function sorted(array $items, string $today): array {
		$views = array_map(static fn ($it) => self::view($it, $today), $items);
		$rank = array_flip(self::STATUSES);
		usort($views, static function ($a, $b) use ($rank) {
			return [$rank[$a['status']], $a['due'] ?? '9999-99-99', mb_strtolower($a['preset'] ?? $a['name']), $a['id']]
				<=> [$rank[$b['status']], $b['due'] ?? '9999-99-99', mb_strtolower($b['preset'] ?? $b['name']), $b['id']];
		});
		return $views;
	}

	/**
	 * "Up to date" = everything that is not overdue and not still open: ok, soon and done count, never and overdue do not. percent is null without entries.
	 *
	 * @param list<array> $views from sorted()
	 */
	public static function summary(array $views): array {
		$c = array_fill_keys(self::STATUSES, 0);
		foreach ($views as $v) {
			$c[$v['status']]++;
		}
		$total = count($views);
		$up = $c['ok'] + $c['soon'] + $c['done'];
		return ['total' => $total, 'upToDate' => $up, 'percent' => $total === 0 ? null : (int)round($up * 100 / $total), 'overdue' => $c['overdue'], 'soon' => $c['soon'],
			'never' => $c['never'], 'ok' => $c['ok'], 'done' => $c['done'], 'attention' => $c['overdue'] + $c['soon']];
	}

	// ---- reminders ----------------------------------------------------------------------------------------------------------

	public static function lead(mixed $v): ?int {
		if (is_string($v) && preg_match('/^\d{1,2}$/D', $v)) {
			$v = (int)$v;
		}
		return is_int($v) && in_array($v, self::LEADS, true) ? $v : null;
	}

	/** reminders are sent in the daytime only (local hour 8 to 20) */
	public static function reminderHour(int $hour): bool {
		return $hour >= self::REMIND_FROM_HOUR && $hour <= self::REMIND_TO_HOUR;
	}

	/**
	 * Which entries need a reminder now: those with a due date that is at most $lead days away (or already passed) and for which no reminder was sent
	 * for this due date yet. One reminder per entry and due-date episode: a new due date (done again, appointment moved) is a new episode.
	 *
	 * @param array<string,string> $sent entry id => due date of the episode that was announced
	 * @return array{0:list<array{id:int,due:string,days:int,overdue:bool}>,1:array<string,string>} reminders and the new marker map
	 */
	public static function reminders(array $items, array $sent, int $lead, string $today): array {
		$out = [];
		$new = [];
		foreach ($items as $it) {
			[$due] = self::due($it);
			$key = (string)$it['id'];
			if ($due === null) {
				continue; // nothing to announce, and the old marker goes
			}
			if (isset($sent[$key])) {
				$new[$key] = (string)$sent[$key];
			}
			$days = self::daysBetween($today, $due);
			if ($days <= $lead && ($sent[$key] ?? '') !== $due) {
				$out[] = ['id' => $it['id'], 'due' => $due, 'days' => $days, 'overdue' => $days < 0];
				$new[$key] = $due;
			}
		}
		return [$out, $new];
	}

	/**
	 * Everything the app view needs, from the stored entries: sorted views, summary, presets, limits and the reminder settings.
	 *
	 * @param array{remind:bool,lead:int} $prefs
	 */
	public static function state(array $items, string $today, array $prefs): array {
		$views = self::sorted($items, $today);
		return ['today' => $today, 'items' => $views, 'summary' => self::summary($views), 'presets' => self::presets(),
			'settings' => ['remind' => $prefs['remind'], 'lead' => $prefs['lead'], 'leads' => self::LEADS],
			'limits' => ['items' => self::MAX_ITEMS, 'dates' => self::MAX_DATES, 'name' => self::MAX_NAME, 'note' => self::MAX_NOTE, 'dateNote' => self::MAX_DATE_NOTE, 'interval' => self::MAX_INTERVAL],
			'soonDays' => self::SOON_DAYS];
	}

	/** the typical-interval presets as the UI needs them */
	public static function presets(): array {
		$o = [];
		foreach (self::PRESETS as $k => $p) {
			$o[] = ['key' => $k, 'kind' => $p['kind'], 'months' => $p['months']];
		}
		return $o;
	}
}
