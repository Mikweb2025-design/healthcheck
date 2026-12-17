<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/**
 * Visit brief (Arzttermin-Brief): one page that picks out of ALL modules of the app what is worth telling the doctor SINCE THE LAST VISIT,
 * sorted by importance, in plain sentences with numbers. Pure and deterministic, free of Nextcloud classes: the service loads the data and passes
 * finished arrays; this class decides what stands out and validates what the person types (dates, reason, questions, notes, source switches).
 *
 * Never a diagnosis: every finding only says "this stood out in your own data". Findings carry i18n keys and parameters, no finished text:
 * the app translates them (title key brief.f.<kind>.t, text key brief.f.<kind>.x).
 *
 * Nothing is invented: without a finding the answer says so (`empty`) together with how many sources and days were checked, and every source
 * respects the minimum amounts of data of the modules it comes from (no finding out of two weigh-ins, no trend out of a few days).
 * Priorities (1-100, see PRIORITY) are fixed numbers, documented in docs/VISIT-BRIEF.md. The result is cut to MAX_FINDINGS, the rest is counted ("more").
 */
final class VisitBrief {
	/** the key of the person's brief data in the user settings (one JSON document) */
	public const KEY = 'brief';
	/** source switches, in the order used for ties and for display */
	public const SOURCES = ['warn', 'labs', 'meds', 'body', 'weight', 'vitals', 'trends', 'bodyage', 'prevention'];
	/** the tab each source opens (hash) */
	public const LINKS = ['warn' => '#warn', 'labs' => '#blood', 'meds' => '#meds', 'body' => '#body', 'weight' => '#today', 'vitals' => '#today', 'trends' => '#trends', 'bodyage' => '#today', 'prevention' => '#prevent'];
	public const MAX_FINDINGS = 12;
	public const MAX_QUESTIONS = 20;
	public const MAX_QUESTION = 160;
	public const MAX_NOTES = 1000;
	public const MAX_REASON = 80;
	public const MAX_NAME = 80;
	public const DEFAULT_DAYS = 90;
	/** periods longer than this are cut (the app keeps three years of data in view) */
	public const MAX_DAYS = 1095;
	public const MIN_DAY = '2000-01-01';
	public const PREVENTION_STATES = ['overdue', 'soon', 'never'];

	/** finding kind => priority (1-100). A value slightly outside the lab range gets SLIGHT_LAB instead of the lab_* number. */
	public const PRIORITY = [
		'lab_high' => 80, 'lab_low' => 80, 'lab_high_prev' => 80, 'lab_low_prev' => 80, 'lab_move' => 46, 'lab_back' => 40,
		'warn_episode' => 75,
		'body_strong' => 70, 'body_ongoing' => 66, 'body_trigger_any' => 45, 'body_trigger_one' => 45,
		'prev_overdue' => 68, 'prev_never' => 58, 'prev_soon' => 52,
		'bp_high' => 66, 'bp_peak' => 62, 'bp_low' => 56, 'bp_elevated' => 50,
		'glucose_high' => 66, 'glucose_low' => 64, 'glucose_elevated' => 50,
		'med_empty' => 62, 'med_start' => 60, 'med_adherence' => 58, 'med_refill' => 54, 'med_end' => 52,
		'weight_up' => 55, 'weight_down' => 55,
		'rhr_up' => 50, 'rhr_down' => 36, 'sleep_down' => 48, 'sleep_up' => 34, 'steps_down' => 44, 'steps_up' => 30,
		'bodyage_up' => 34, 'bodyage_down' => 22,
	];
	public const SLIGHT_LAB = 64;

	// thresholds (documented in docs/VISIT-BRIEF.md)
	public const WEIGHT_KG = 2.0;
	public const WEIGHT_PCT = 3.0;
	public const WEIGHT_MIN_POINTS = 3;
	public const TREND_BASE_DAYS = 90;
	public const TREND_MIN_PERIOD = 7;
	public const TREND_MIN_BASE = 20;
	public const RHR_BPM = 3.0;
	public const SLEEP_MIN = 30.0;
	public const STEPS_PCT = 25.0;
	public const VITALS_MIN_READINGS = 3;
	public const MED_MIN_DOSES = 10;
	public const MED_ADHERENCE_PCT = 80.0;
	public const LAB_MOVE_PCT = 20.0;
	public const BODYAGE_YEARS = 1.0;
	public const BODY_STRONG = 7;
	public const BODY_REGIONS = 3;

	// ---- stored data ------------------------------------------------------------------------------------------------------------

	public static function blank(): array {
		return ['lastVisit' => null, 'nextVisit' => null, 'reason' => '', 'sources' => self::SOURCES, 'questions' => [], 'notes' => ''];
	}

	/** valid calendar day YYYY-MM-DD */
	public static function validDay(mixed $d): bool {
		if (!is_string($d) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $d)) {
			return false;
		}
		$x = \DateTimeImmutable::createFromFormat('!Y-m-d', $d);
		return $x !== false && $x->format('Y-m-d') === $d;
	}

	public static function diff(string $a, string $b): int {
		return (int)round((strtotime($b . ' 12:00:00 UTC') - strtotime($a . ' 12:00:00 UTC')) / 86400);
	}

	/** plain one-line text: no tags, no control or invisible formatting characters, collapsed spaces (not shortened) */
	public static function line(mixed $v): ?string {
		if (!is_string($v)) {
			return null;
		}
		$s = (string)mb_convert_encoding($v, 'UTF-8', 'UTF-8');
		$s = strip_tags($s);
		$s = (string)preg_replace('/[\x00-\x1F\x7F\x{80}-\x{9F}\x{200B}-\x{200F}\x{2028}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{206F}\x{FEFF}\x{FFF9}-\x{FFFB}]+/u', ' ', $s);
		return trim((string)preg_replace('/\s+/u', ' ', $s));
	}

	/** multi-line text: line breaks kept (at most one empty line in a row), otherwise like line() */
	public static function block(mixed $v): ?string {
		if (!is_string($v)) {
			return null;
		}
		$s = str_replace(["\r\n", "\r"], "\n", (string)mb_convert_encoding($v, 'UTF-8', 'UTF-8'));
		$lines = array_map(fn ($l) => (string)self::line($l), explode("\n", $s));
		return trim((string)preg_replace('/\n{3,}/', "\n\n", implode("\n", $lines)));
	}

	/** @throws \InvalidArgumentException with the field name */
	private static function day(mixed $v, string $field, string $min, string $max): ?string {
		if ($v === null || $v === '') {
			return null;
		}
		if (!self::validDay($v) || $v < $min || $v > $max) {
			throw new \InvalidArgumentException($field);
		}
		return $v;
	}

	/** @throws \InvalidArgumentException */
	private static function oneLine(mixed $v, string $field, int $max): string {
		if ($v === null) {
			return '';
		}
		$s = self::line($v);
		if ($s === null || mb_strlen($s) > $max) {
			throw new \InvalidArgumentException($field);
		}
		return $s;
	}

	/** @throws \InvalidArgumentException sources */
	public static function cleanSources(mixed $v): array {
		if (!is_array($v) || !array_is_list($v)) {
			throw new \InvalidArgumentException('sources');
		}
		foreach ($v as $s) {
			if (!is_string($s) || !in_array($s, self::SOURCES, true)) {
				throw new \InvalidArgumentException('sources');
			}
		}
		return array_values(array_intersect(self::SOURCES, $v)); // fixed order, no duplicates
	}

	/** the stored JSON, read leniently: anything invalid falls back to its default (the settings are only ever written by this class) */
	public static function load(?string $json): array {
		$out = self::blank();
		$j = $json === null || $json === '' ? null : json_decode($json, true);
		if (!is_array($j)) {
			return $out;
		}
		foreach (['lastVisit', 'nextVisit'] as $k) {
			$out[$k] = self::validDay($j[$k] ?? null) ? $j[$k] : null;
		}
		$r = self::line($j['reason'] ?? '');
		$out['reason'] = $r === null ? '' : mb_substr($r, 0, self::MAX_REASON);
		try {
			$out['sources'] = self::cleanSources($j['sources'] ?? null);
		} catch (\InvalidArgumentException) {
			$out['sources'] = self::SOURCES;
		}
		foreach (array_slice(is_array($j['questions'] ?? null) ? $j['questions'] : [], 0, self::MAX_QUESTIONS) as $q) {
			$t = is_array($q) ? self::line($q['text'] ?? null) : null;
			if ($t !== null && $t !== '') {
				$out['questions'][] = ['text' => mb_substr($t, 0, self::MAX_QUESTION), 'asked' => ($q['asked'] ?? false) === true];
			}
		}
		$n = self::block($j['notes'] ?? '');
		$out['notes'] = $n === null ? '' : mb_substr($n, 0, self::MAX_NOTES);
		return $out;
	}

	public static function encode(array $s): string {
		return (string)json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	}

	/**
	 * PUT /api/brief: lastVisit, nextVisit (null or "" clears), reason, sources. Keys that are not present stay as they are.
	 * @throws \InvalidArgumentException with the name of the invalid field
	 */
	public static function applyPrefs(array $s, array $in, string $today): array {
		if (array_key_exists('lastVisit', $in)) {
			$s['lastVisit'] = self::day($in['lastVisit'], 'lastVisit', self::MIN_DAY, $today);
		}
		if (array_key_exists('nextVisit', $in)) {
			$s['nextVisit'] = self::day($in['nextVisit'], 'nextVisit', self::MIN_DAY, Insights::addDays($today, 1095));
		}
		if (array_key_exists('reason', $in)) {
			$s['reason'] = self::oneLine($in['reason'], 'reason', self::MAX_REASON);
		}
		if (array_key_exists('sources', $in)) {
			$s['sources'] = self::cleanSources($in['sources']);
		}
		return $s;
	}

	/** @throws \InvalidArgumentException text  @throws \DomainException limit */
	public static function addQuestion(array $s, mixed $text): array {
		$t = self::line($text);
		if ($t === null || $t === '' || mb_strlen($t) > self::MAX_QUESTION) {
			throw new \InvalidArgumentException('text');
		}
		if (count($s['questions']) >= self::MAX_QUESTIONS) {
			throw new \DomainException('limit');
		}
		$s['questions'][] = ['text' => $t, 'asked' => false];
		return $s;
	}

	/** @param array $in text and / or asked (true|false) @throws \InvalidArgumentException @throws \DomainException not_found */
	public static function updateQuestion(array $s, int $idx, array $in): array {
		if ($idx < 0 || !isset($s['questions'][$idx])) {
			throw new \DomainException('not_found');
		}
		if (array_key_exists('text', $in)) {
			$t = self::line($in['text']);
			if ($t === null || $t === '' || mb_strlen($t) > self::MAX_QUESTION) {
				throw new \InvalidArgumentException('text');
			}
			$s['questions'][$idx]['text'] = $t;
		}
		if (array_key_exists('asked', $in)) {
			if (!is_bool($in['asked'])) {
				throw new \InvalidArgumentException('asked');
			}
			$s['questions'][$idx]['asked'] = $in['asked'];
		}
		return $s;
	}

	/** @throws \DomainException not_found */
	public static function deleteQuestion(array $s, int $idx): array {
		if ($idx < 0 || !isset($s['questions'][$idx])) {
			throw new \DomainException('not_found');
		}
		array_splice($s['questions'], $idx, 1);
		return $s;
	}

	/** @throws \InvalidArgumentException notes */
	public static function setNotes(array $s, mixed $notes): array {
		$n = $notes === null ? '' : self::block($notes);
		if ($n === null || mb_strlen($n) > self::MAX_NOTES) {
			throw new \InvalidArgumentException('notes');
		}
		$s['notes'] = $n;
		return $s;
	}

	/** the ?since= parameter: null when absent @throws \InvalidArgumentException since */
	public static function sinceParam(mixed $v, string $today): ?string {
		return self::day($v, 'since', self::MIN_DAY, $today);
	}

	/** the document of the JSON export of the person's data: what is stored, nothing computed */
	public static function exportDoc(?string $json): array {
		return self::load($json);
	}

	/**
	 * The period of the brief: from the last visit (or the last 90 days) up to today.
	 * @return array{from:string,to:string,days:int,since:?string,default:bool,clamped:bool}
	 */
	public static function period(?string $since, string $today): array {
		$default = $since === null || $since > $today;
		$from = $default ? Insights::addDays($today, -(self::DEFAULT_DAYS - 1)) : $since;
		$clamped = false;
		$limit = Insights::addDays($today, -(self::MAX_DAYS - 1));
		if ($from < $limit) {
			$from = $limit;
			$clamped = true;
		}
		return ['from' => $from, 'to' => $today, 'days' => self::diff($from, $today) + 1, 'since' => $default ? null : $since, 'default' => $default, 'clamped' => $clamped];
	}

	// ---- the brief ------------------------------------------------------------------------------------------------------------------

	/**
	 * @param array $in today (YYYY-MM-DD), since (?string), enabled (list of source keys), rows (daily rows ascending, from about 130 days before
	 *   the period), measures (single readings, kind bp|glucose), profile (birthYear, sex), tz, glucoseUnit (mgdl|mmol),
	 *   warn (?array: EarlyWarningService::view), labs (list of analytes: Labs::evaluate()['analytes']),
	 *   meds (list of {id,name,sched,startDay,endDay,taken,decided,refill}), body (?array: Symptoms::report), prevention (list of {name,status,due}).
	 * @return array{period:array,findings:list<array>,total:int,more:int,empty:bool,checked:array,sources:list<array>}
	 */
	public static function build(array $in): array {
		$today = (string)$in['today'];
		$p = self::period($in['since'] ?? null, $today);
		$from = $p['from'];
		$enabled = array_values(array_intersect(self::SOURCES, is_array($in['enabled'] ?? null) ? $in['enabled'] : self::SOURCES));
		$rows = is_array($in['rows'] ?? null) ? $in['rows'] : [];
		$all = [];
		$has = [];
		foreach ($enabled as $src) {
			[$list, $has[$src]] = match ($src) {
				'warn' => self::warn($in['warn'] ?? null, $from, $today),
				'labs' => self::labs((array)($in['labs'] ?? []), $from),
				'meds' => self::meds((array)($in['meds'] ?? []), $from, $today),
				'body' => self::body($in['body'] ?? null),
				'weight' => self::weight($rows, $from),
				'vitals' => self::vitals($rows, (array)($in['measures'] ?? []), $from, $today, (string)($in['glucoseUnit'] ?? 'mgdl')),
				'trends' => self::trends($rows, $from, $today),
				'bodyage' => self::bodyAge($rows, (array)($in['profile'] ?? ['birthYear' => null, 'sex' => '']), $from, (string)($in['tz'] ?? 'UTC')),
				'prevention' => self::prevention((array)($in['prevention'] ?? [])),
			};
			$all = array_merge($all, $list);
		}
		$order = array_flip(self::SOURCES);
		usort($all, fn ($a, $b) => [-$a['priority'], $order[$a['source']], $a['id']] <=> [-$b['priority'], $order[$b['source']], $b['id']]);
		$count = array_count_values(array_column($all, 'source'));
		$sources = [];
		foreach (self::SOURCES as $k) {
			$sources[] = ['key' => $k, 'on' => in_array($k, $enabled, true), 'has' => $has[$k] ?? false, 'count' => $count[$k] ?? 0, 'link' => self::LINKS[$k]];
		}
		return [
			'period' => $p,
			'findings' => array_slice($all, 0, self::MAX_FINDINGS),
			'total' => count($all),
			'more' => max(0, count($all) - self::MAX_FINDINGS),
			'empty' => $all === [],
			'checked' => ['sources' => count(array_filter($has)), 'enabled' => count($enabled), 'days' => $p['days']],
			'sources' => $sources,
		];
	}

	private static function f(string $source, string $kind, string $id, array $params, ?int $priority = null): array {
		return ['id' => $source . ':' . $id, 'source' => $source, 'kind' => $kind, 'priority' => $priority ?? self::PRIORITY[$kind],
			'title' => 'brief.f.' . $kind . '.t', 'text' => 'brief.f.' . $kind . '.x', 'params' => $params, 'link' => self::LINKS[$source]];
	}

	// ---- early warning ----------------------------------------------------------------------------------------------------

	/** @param ?array $w EarlyWarningService::view (needs newestDay and episodes.list) */
	private static function warn(?array $w, string $from, string $today): array {
		if ($w === null || ($w['newestDay'] ?? null) === null) {
			return [[], false];
		}
		$list = array_values(array_filter((array)($w['episodes']['list'] ?? []), fn ($e) => $e['to'] >= $from && $e['from'] <= $today));
		if ($list === []) {
			return [[], true];
		}
		$last = $list[count($list) - 1];
		return [[self::f('warn', 'warn_episode', 'episodes', ['n' => count($list), 'from' => $last['from'], 'to' => $last['to'], 'days' => self::diff($last['from'], $last['to']) + 1])], true];
	}

	// ---- blood work ---------------------------------------------------------------------------------------------------------

	/** @param list<array> $analytes Labs::evaluate()['analytes'] (display units, latest, points, delta) */
	private static function labs(array $analytes, string $from): array {
		$out = [];
		foreach ($analytes as $a) {
			$l = $a['latest'];
			if ($l['day'] < $from) {
				continue; // measured before the period: the doctor knows it from the last visit
			}
			$dec = (int)($a['decimals'] ?? 1);
			$r = fn ($v) => $v === null ? null : round((float)$v, $dec);
			$n = count($a['points']);
			$prev = $n > 1 ? $a['points'][$n - 2] : null;
			$base = ['name' => (string)$a['name'], 'value' => $r($l['value']), 'unit' => (string)$a['unit'], 'day' => $l['day'], 'low' => $r($l['low']), 'high' => $r($l['high']),
				'prev' => $prev === null ? null : $r($prev['value']), 'prevDay' => $prev === null ? null : $prev['day']];
			if (in_array($l['state'], ['slight', 'out'], true) && in_array($l['dir'], ['low', 'high'], true)) {
				$kind = 'lab_' . $l['dir'] . ($prev === null ? '' : '_prev');
				$out[] = self::f('labs', $kind, (string)$a['key'], $base, $l['state'] === 'slight' ? self::SLIGHT_LAB : null);
				continue;
			}
			$d = $a['delta'] ?? null;
			if ($d === null || $prev === null) {
				continue;
			}
			if ($l['state'] === 'in' && in_array($d['prevState'] ?? '', ['slight', 'out'], true)) {
				$out[] = self::f('labs', 'lab_back', (string)$a['key'], $base);
			} elseif ($l['state'] === 'in' && $d['pct'] !== null && abs((float)$d['pct']) >= self::LAB_MOVE_PCT) {
				$out[] = self::f('labs', 'lab_move', (string)$a['key'], $base + ['pct' => (float)$d['pct']]);
			}
		}
		return [$out, $analytes !== []];
	}

	// ---- medications ----------------------------------------------------------------------------------------------------

	/** @param list<array> $items {id,name,sched,startDay,endDay,taken,decided,refill:?{low,empty,daysLeft}} */
	private static function meds(array $items, string $from, string $today): array {
		$out = [];
		foreach ($items as $m) {
			$id = (string)($m['id'] ?? $m['name']);
			$name = (string)$m['name'];
			$start = (string)$m['startDay'];
			$end = $m['endDay'] ?? null;
			if ($start > $today) {
				continue;
			}
			$active = $end === null || $end >= $today;
			if ($start >= $from) {
				$out[] = self::f('meds', 'med_start', 'start:' . $id, ['name' => $name, 'day' => $start]);
			}
			if ($end !== null && $end >= $from && $end < $today) {
				$out[] = self::f('meds', 'med_end', 'end:' . $id, ['name' => $name, 'day' => $end]);
			}
			$decided = (int)($m['decided'] ?? 0);
			$taken = (int)($m['taken'] ?? 0);
			if (($m['sched'] ?? '') !== 'prn' && $decided >= self::MED_MIN_DOSES && ($end === null || $end >= $from) && 100.0 * $taken / $decided < self::MED_ADHERENCE_PCT) {
				$out[] = self::f('meds', 'med_adherence', 'adherence:' . $id, ['name' => $name, 'pct' => (int)round(100.0 * $taken / $decided), 'taken' => $taken, 'total' => $decided]);
			}
			$rf = $m['refill'] ?? null;
			if ($active && is_array($rf)) {
				if (!empty($rf['empty'])) {
					$out[] = self::f('meds', 'med_empty', 'refill:' . $id, ['name' => $name]);
				} elseif (!empty($rf['low']) && ($rf['daysLeft'] ?? null) !== null) {
					$out[] = self::f('meds', 'med_refill', 'refill:' . $id, ['name' => $name, 'days' => (int)$rf['daysLeft']]);
				}
			}
		}
		return [$out, $items !== []];
	}

	// ---- body map -------------------------------------------------------------------------------------------------------------

	/** @param ?array $r Symptoms::report (regions, triggers) */
	private static function body(?array $r): array {
		if ($r === null) {
			return [[], false];
		}
		$regions = (array)($r['regions'] ?? []);
		$trig = (array)($r['triggers'] ?? []);
		$out = [];
		$cands = [];
		foreach ($regions as $g) {
			$kind = null;
			if ($g['peak'] >= self::BODY_STRONG && $g['days'] >= 2) {
				$kind = 'body_strong';
			} elseif (!empty($g['ongoing']) && $g['days'] >= 3) {
				$kind = 'body_ongoing';
			}
			if ($kind !== null) {
				$cands[] = [$kind, $g];
			}
		}
		usort($cands, fn ($a, $b) => [-self::PRIORITY[$a[0]], -$a[1]['days'], -$a[1]['avg'], $a[1]['region']] <=> [-self::PRIORITY[$b[0]], -$b[1]['days'], -$b[1]['avg'], $b[1]['region']]);
		foreach (array_slice($cands, 0, self::BODY_REGIONS) as [$kind, $g]) {
			$out[] = self::f('body', $kind, $kind . ':' . $g['region'], ['region' => (string)$g['region'], 'days' => (int)$g['days'], 'avg' => round((float)$g['avg'], 1), 'peak' => (int)$g['peak'],
				'first' => (string)$g['first'], 'last' => (string)$g['last']]);
		}
		if (!empty($trig['ready'])) {
			foreach (array_slice((array)($trig['items'] ?? []), 0, 2) as $t) {
				$any = ($t['region'] ?? 'any') === 'any';
				$w = $t['with'];
				$o = $t['without'];
				$out[] = self::f('body', $any ? 'body_trigger_any' : 'body_trigger_one', 'trigger:' . $t['region'] . ':' . $t['factor'],
					['factor' => (string)$t['factor'], 'region' => (string)$t['region'], 'a' => (int)round($w['rate'] * $w['n']), 'b' => (int)$w['n'], 'c' => (int)round($o['rate'] * $o['n']), 'd' => (int)$o['n']]);
			}
		}
		return [$out, $regions !== [] || !empty($trig['ready'])];
	}

	// ---- weight ---------------------------------------------------------------------------------------------------------------

	private static function weight(array $rows, string $from): array {
		$pts = array_values(array_filter(Weight::points($rows), fn ($p) => $p['day'] >= $from));
		$n = count($pts);
		if ($n < self::WEIGHT_MIN_POINTS) {
			return [[], $n > 0];
		}
		$k = $n >= 4 ? 2 : 1; // the average of the first and of the last weigh-ins, so one odd reading does not make a finding
		$avg = fn (array $l) => array_sum(array_column($l, 'weight')) / count($l);
		$start = $avg(array_slice($pts, 0, $k));
		$end = $avg(array_slice($pts, -$k));
		$kg = $end - $start;
		$pct = $start > 0 ? 100.0 * $kg / $start : 0.0;
		if (abs($kg) < self::WEIGHT_KG && abs($pct) < self::WEIGHT_PCT) {
			return [[], true];
		}
		return [[self::f('weight', $kg > 0 ? 'weight_up' : 'weight_down', 'change', ['kg' => round($kg, 1), 'pct' => round($pct, 1), 'start' => round($start, 1), 'end' => round($end, 1),
			'from' => $pts[0]['day'], 'to' => $pts[$n - 1]['day'], 'n' => $n])], true];
	}

	// ---- blood pressure and glucose ---------------------------------------------------------------------------------------------

	private static function vitals(array $rows, array $measures, string $from, string $today, string $unit): array {
		$out = [];
		$mm = array_values(array_filter($measures, fn ($m) => $m['day'] >= $from && $m['day'] <= $today));
		// blood pressure: the single readings; without enough of them the daily values of the wearable / cuff import
		$bpm = [];
		foreach ($mm as $m) {
			if ($m['kind'] === 'bp' && $m['sys'] !== null && $m['dia'] !== null) {
				$bpm[] = ['day' => $m['day'], 'sys' => (float)$m['sys'], 'dia' => (float)$m['dia']];
			}
		}
		$bpd = [];
		foreach (Insights::range($rows, $from, $today) as $r) {
			if (($r['bp_sys'] ?? null) !== null && ($r['bp_dia'] ?? null) !== null) {
				$bpd[] = ['day' => $r['day'], 'sys' => (float)$r['bp_sys'], 'dia' => (float)$r['bp_dia']];
			}
		}
		$hasBp = $bpm !== [] || $bpd !== [];
		$bp = count($bpm) >= self::VITALS_MIN_READINGS ? $bpm : $bpd;
		if (count($bp) >= self::VITALS_MIN_READINGS) {
			$n = count($bp);
			$sys = array_sum(array_column($bp, 'sys')) / $n;
			$dia = array_sum(array_column($bp, 'dia')) / $n;
			$cat = Vitals::bpCategory($sys, $dia);
			$ci = array_search($cat, Vitals::BP_CATEGORIES, true);
			$base = ['sys' => (int)round($sys), 'dia' => (int)round($dia), 'n' => $n, 'cat' => $cat];
			if ($ci >= 3) {
				$out[] = self::f('vitals', 'bp_high', 'bp_avg', $base);
			} elseif ($cat === 'high_normal') {
				$out[] = self::f('vitals', 'bp_elevated', 'bp_avg', $base);
			}
			$peaks = array_values(array_filter($bp, fn ($x) => $x['sys'] >= 160 || $x['dia'] >= 100));
			if ($peaks !== []) {
				usort($peaks, fn ($a, $b) => [-$a['sys'], -$a['dia'], $a['day']] <=> [-$b['sys'], -$b['dia'], $b['day']]);
				$out[] = self::f('vitals', 'bp_peak', 'bp_peak', ['count' => count($peaks), 'n' => $n, 'sys' => (int)$peaks[0]['sys'], 'dia' => (int)$peaks[0]['dia'], 'day' => $peaks[0]['day']]);
			}
			$lows = array_values(array_filter($bp, fn ($x) => $x['sys'] < 90 || $x['dia'] < 50));
			if ($lows !== []) {
				usort($lows, fn ($a, $b) => [$a['sys'], $a['dia'], $a['day']] <=> [$b['sys'], $b['dia'], $b['day']]);
				$out[] = self::f('vitals', 'bp_low', 'bp_low', ['count' => count($lows), 'n' => $n, 'sys' => (int)$lows[0]['sys'], 'dia' => (int)$lows[0]['dia'], 'day' => $lows[0]['day']]);
			}
		}
		// glucose (mg/dL in storage; the unit of the person in the finding)
		$glm = [];
		foreach ($mm as $m) {
			if ($m['kind'] === 'glucose' && $m['value'] !== null) {
				$glm[] = ['day' => $m['day'], 'v' => (float)$m['value'], 'ctx' => $m['context'] ?? null];
			}
		}
		$gld = [];
		foreach (Insights::range($rows, $from, $today) as $r) {
			if (($r['glucose_avg'] ?? null) !== null) {
				$gld[] = ['day' => $r['day'], 'v' => (float)$r['glucose_avg'], 'ctx' => null];
			}
		}
		$hasGl = $glm !== [] || $gld !== [];
		$gl = count($glm) >= self::VITALS_MIN_READINGS ? $glm : $gld;
		if (count($gl) >= self::VITALS_MIN_READINGS) {
			$n = count($gl);
			$cat = fn ($x) => Vitals::glucoseCategory($x['v'], $x['ctx']);
			$disp = fn (float $mg) => $unit === 'mmol' ? Vitals::toMmol($mg) : round($mg, 0);
			$u = $unit === 'mmol' ? 'mmol/L' : 'mg/dL';
			$hi = array_values(array_filter($gl, fn ($x) => $cat($x) === 'high'));
			$lo = array_values(array_filter($gl, fn ($x) => $cat($x) === 'low'));
			$el = array_values(array_filter($gl, fn ($x) => $cat($x) === 'elevated'));
			if ($hi !== []) {
				usort($hi, fn ($a, $b) => [-$a['v'], $a['day']] <=> [-$b['v'], $b['day']]);
				$out[] = self::f('vitals', 'glucose_high', 'glucose_high', ['count' => count($hi), 'n' => $n, 'value' => $disp($hi[0]['v']), 'unit' => $u, 'day' => $hi[0]['day']]);
			}
			if ($lo !== []) {
				usort($lo, fn ($a, $b) => [$a['v'], $a['day']] <=> [$b['v'], $b['day']]);
				$out[] = self::f('vitals', 'glucose_low', 'glucose_low', ['count' => count($lo), 'n' => $n, 'value' => $disp($lo[0]['v']), 'unit' => $u, 'day' => $lo[0]['day']]);
			}
			if (count($el) >= 2 && count($el) / $n >= 0.25) {
				$out[] = self::f('vitals', 'glucose_elevated', 'glucose_elevated', ['count' => count($el), 'n' => $n]);
			}
		}
		return [$out, $hasBp || $hasGl];
	}

	// ---- resting heart rate, sleep, steps against the own normal --------------------------------------------------------------------

	private static function trends(array $rows, string $from, string $today): array {
		$out = [];
		$has = false;
		$baseFrom = Insights::addDays($from, -self::TREND_BASE_DAYS);
		$baseTo = Insights::addDays($from, -1);
		$spec = [
			'rhr' => ['resting_hr', $today, fn ($v) => $v > 0],
			'sleep' => ['sleep_total', $today, fn ($v) => $v >= 120 && $v <= 900],
			'steps' => ['steps', Insights::addDays($today, -1), fn ($v) => $v >= 0], // today is cut off, so left out
		];
		foreach ($spec as $key => [$col, $to, $ok]) {
			$cur = array_values(array_filter(Insights::values(Insights::range($rows, $from, $to), $col), $ok));
			$base = array_values(array_filter(Insights::values(Insights::range($rows, $baseFrom, $baseTo), $col), $ok));
			$has = $has || $cur !== [];
			if (count($cur) < self::TREND_MIN_PERIOD || count($base) < self::TREND_MIN_BASE) {
				continue;
			}
			$now = array_sum($cur) / count($cur);
			$norm = array_sum($base) / count($base);
			$d = $now - $norm;
			$params = ['now' => round($now, 1), 'base' => round($norm, 1), 'diff' => round($d, 1), 'days' => count($cur), 'baseDays' => count($base)];
			if ($key === 'rhr' && abs($d) >= self::RHR_BPM) {
				$out[] = self::f('trends', $d > 0 ? 'rhr_up' : 'rhr_down', 'rhr', $params);
			} elseif ($key === 'sleep' && abs($d) >= self::SLEEP_MIN) {
				$out[] = self::f('trends', $d > 0 ? 'sleep_up' : 'sleep_down', 'sleep', $params);
			} elseif ($key === 'steps' && $norm > 0 && abs(100.0 * $d / $norm) >= self::STEPS_PCT) {
				$out[] = self::f('trends', $d > 0 ? 'steps_up' : 'steps_down', 'steps', $params + ['pct' => round(100.0 * $d / $norm, 0)]);
			}
		}
		return [$out, $has];
	}

	// ---- body age ---------------------------------------------------------------------------------------------------------------

	private static function bodyAge(array $rows, array $profile, string $from, string $tz): array {
		if ($rows === []) {
			return [[], false];
		}
		try {
			$now = BodyAge::compute($rows, $profile, null, $tz);
			$then = BodyAge::compute($rows, $profile, Insights::addDays($from, -1), $tz);
		} catch (\Throwable) {
			return [[], false];
		}
		if ($now === null || $then === null || $now['bodyAge'] === null || $then['bodyAge'] === null) {
			return [[], $now !== null && $now['bodyAge'] !== null];
		}
		$d = round($now['bodyAge'] - $then['bodyAge'], 1);
		if (abs($d) < self::BODYAGE_YEARS) {
			return [[], true];
		}
		return [[self::f('bodyage', $d > 0 ? 'bodyage_up' : 'bodyage_down', 'bodyage', ['diff' => $d, 'now' => $now['bodyAge'], 'then' => $then['bodyAge'], 'from' => $then['day'], 'to' => $now['day']])], true];
	}

	// ---- prevention (optional input from the prevention module) ------------------------------------------------------------------------

	/** @param list<array> $list {name, status: overdue|soon|never, due: ?string}; entries that do not fit are ignored */
	private static function prevention(array $list): array {
		$out = [];
		foreach ($list as $e) {
			if (!is_array($e) || !in_array($e['status'] ?? null, self::PREVENTION_STATES, true)) {
				continue;
			}
			$preset = is_string($e['preset'] ?? null) && preg_match('/^[a-z]{2,12}$/', $e['preset']) === 1 ? $e['preset'] : null;
			$name = self::line($e['name'] ?? null);
			if (($name === null || $name === '') && $preset !== null) {
				$name = $preset; // a preset entry has no free name: the app shows the translated preset label
			}
			if ($name === null || $name === '') {
				continue;
			}
			$due = self::validDay($e['due'] ?? null) ? $e['due'] : null;
			$params = ['name' => mb_substr($name, 0, self::MAX_NAME), 'due' => $due];
			if ($preset !== null) {
				$params['preset'] = $preset;
			}
			$out[] = self::f('prevention', 'prev_' . $e['status'], substr(sha1(mb_strtolower($preset ?? $name)), 0, 10), $params);
		}
		return [$out, $list !== []];
	}
}
