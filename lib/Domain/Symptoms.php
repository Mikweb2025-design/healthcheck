<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/**
 * Body map: a diary of complaints per body region. Pure and deterministic, no database, no clinical text.
 *
 * Rules:
 *  - one entry per (user, day, region); posting again the same day and region replaces it (upsert);
 *  - severity 0 is stored like any other value and means "gone": it closes an episode and is ignored by days/avg/peak;
 *  - "active" = last entry of the region is at most 3 days old (today, yesterday, the day before) and its severity is > 0.
 *    An episode runs back through the region's entries until a severity-0 entry or a gap of more than 3 days;
 *  - nothing here is a diagnosis: only counts, averages and dates.
 *
 * Entry shape used everywhere: ['id'=>int,'day'=>'YYYY-MM-DD','region'=>string,'kind'=>string,'severity'=>int,'note'=>?string].
 */
final class Symptoms {
	public const REGIONS = ['head', 'neck', 'shoulder_l', 'shoulder_r', 'chest', 'upper_back', 'lower_back', 'abdomen', 'upper_arm_l', 'upper_arm_r',
		'elbow_l', 'elbow_r', 'forearm_l', 'forearm_r', 'hand_l', 'hand_r', 'hip_l', 'hip_r', 'thigh_l', 'thigh_r', 'knee_l', 'knee_r',
		'calf_l', 'calf_r', 'ankle_l', 'ankle_r', 'foot_l', 'foot_r'];
	public const KINDS = ['pain', 'tension', 'ache', 'swelling', 'other'];
	public const MIN_DAY = '2000-01-01';
	public const MAX_NOTE = 200;
	/** new entries a user may create per rolling 24 hours (changing an existing entry is not limited) */
	public const MAX_NEW_PER_DAY = 40;
	public const ACTIVE_DAYS = 3;
	public const GAP_DAYS = 3;
	public const FLAG_SEVERITY = 8;
	public const FLAG_REGIONS = ['head', 'chest'];
	public const MIN_DAYS = 7;
	public const MAX_DAYS = 365;
	public const DEFAULT_DAYS = 90;
	public const FILM_DAYS = [30, 90, 180, 365];
	/** a day with at least this severity counts as a "symptom day" for the trigger detective */
	public const SYMPTOM_SEVERITY = 4;

	public static function validDay(string $d): bool {
		if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
			return false;
		}
		$x = \DateTimeImmutable::createFromFormat('!Y-m-d', $d, new \DateTimeZone('UTC'));
		return $x !== false && $x->format('Y-m-d') === $d;
	}

	/**
	 * Validates one POSTed entry.
	 * @return array{day:string,region:string,kind:string,severity:int,note:?string}
	 * @throws \InvalidArgumentException message = invalid field: day|region|kind|severity|note
	 */
	public static function clean(array $in, string $today): array {
		$day = $in['day'] ?? null;
		if ($day === null || $day === '') {
			$day = $today;
		}
		if (!is_string($day) || !self::validDay($day) || $day > $today || $day < self::MIN_DAY) {
			throw new \InvalidArgumentException('day');
		}
		$region = $in['region'] ?? null;
		if (!is_string($region) || !in_array($region, self::REGIONS, true)) {
			throw new \InvalidArgumentException('region');
		}
		$kind = $in['kind'] ?? 'pain';
		if (!is_string($kind) || !in_array($kind, self::KINDS, true)) {
			throw new \InvalidArgumentException('kind');
		}
		$sev = $in['severity'] ?? null;
		if (is_string($sev) && preg_match('/^\d{1,2}$/', $sev)) {
			$sev = (int)$sev;
		}
		if (!is_int($sev) || $sev < 0 || $sev > 10) {
			throw new \InvalidArgumentException('severity');
		}
		$note = $in['note'] ?? null;
		if ($note !== null && !is_string($note)) {
			throw new \InvalidArgumentException('note');
		}
		if ($note !== null) {
			if (!mb_check_encoding($note, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/', $note)) {
				throw new \InvalidArgumentException('note'); // control characters (also line breaks) are refused, not silently dropped
			}
			$note = trim(strip_tags($note));
			if (mb_strlen($note) > self::MAX_NOTE) {
				throw new \InvalidArgumentException('note');
			}
			$note = $note === '' ? null : $note;
		}
		return ['day' => $day, 'region' => $region, 'kind' => $kind, 'severity' => $sev, 'note' => $note];
	}

	/** ?days= for overview and report: 7..365, default 90 */
	public static function days(mixed $v): int {
		$n = is_numeric($v) ? (int)$v : self::DEFAULT_DAYS;
		return max(self::MIN_DAYS, min(self::MAX_DAYS, $n));
	}

	/** ?days= for the film: the next allowed value (30, 90, 180, 365); default 90 */
	public static function filmDays(mixed $v): int {
		if (!is_numeric($v)) {
			return self::DEFAULT_DAYS;
		}
		foreach (self::FILM_DAYS as $d) {
			if ((int)$v <= $d) {
				return $d;
			}
		}
		return self::MAX_DAYS;
	}

	public static function diff(string $a, string $b): int {
		return (int)round((strtotime($b . ' 12:00:00 UTC') - strtotime($a . ' 12:00:00 UTC')) / 86400);
	}

	/** @return array<string,list<array>> region => entries oldest first */
	private static function byRegion(array $entries): array {
		$by = [];
		foreach ($entries as $e) {
			$by[$e['region']][] = $e;
		}
		foreach ($by as &$list) {
			usort($list, fn ($a, $b) => [$a['day'], $a['id']] <=> [$b['day'], $b['id']]);
		}
		return $by;
	}

	/** @return list<array{region:string,since:string,last:string,severity:int,peak:int,days:int}> */
	public static function active(array $entries, string $today): array {
		$out = [];
		foreach (self::byRegion($entries) as $region => $list) {
			$list = array_values(array_filter($list, fn ($e) => $e['day'] <= $today));
			if ($list === []) {
				continue;
			}
			$last = $list[count($list) - 1];
			if ($last['severity'] <= 0 || self::diff($last['day'], $today) > self::ACTIVE_DAYS - 1) {
				continue;
			}
			$since = $last['day'];
			$peak = $last['severity'];
			$next = $last['day'];
			for ($i = count($list) - 2; $i >= 0; $i--) {
				$e = $list[$i];
				if ($e['severity'] <= 0 || self::diff($e['day'], $next) > self::GAP_DAYS) {
					break;
				}
				$since = $e['day'];
				$next = $e['day'];
				$peak = max($peak, $e['severity']);
			}
			$out[] = ['region' => $region, 'since' => $since, 'last' => $last['day'], 'severity' => $last['severity'], 'peak' => $peak, 'days' => self::diff($since, $last['day']) + 1];
		}
		usort($out, fn ($a, $b) => [-$a['severity'], $a['region']] <=> [-$b['severity'], $b['region']]);
		return $out;
	}

	/**
	 * Compares the first and the second half of the region's own span (first day with severity > 0 to last entry, severity-0 entries count as 0).
	 * Needs a span of at least 6 days and 2 entries per half; a mean difference of 1.0 or more is up/down, otherwise flat.
	 * @param list<array> $list entries of one region, oldest first, window only
	 */
	private static function trend(array $list): ?string {
		$firstPos = null;
		foreach ($list as $e) {
			if ($e['severity'] > 0) {
				$firstPos = $e['day'];
				break;
			}
		}
		if ($firstPos === null) {
			return null;
		}
		$list = array_values(array_filter($list, fn ($e) => $e['day'] >= $firstPos));
		$span = self::diff($firstPos, $list[count($list) - 1]['day']) + 1;
		if ($span < 6) {
			return null;
		}
		$mid = Insights::addDays($firstPos, intdiv($span, 2));
		$a = [];
		$b = [];
		foreach ($list as $e) {
			if ($e['day'] < $mid) {
				$a[] = $e['severity'];
			} else {
				$b[] = $e['severity'];
			}
		}
		if (count($a) < 2 || count($b) < 2) {
			return null;
		}
		$d = array_sum($b) / count($b) - array_sum($a) / count($a);
		return $d >= 1.0 ? 'up' : ($d <= -1.0 ? 'down' : 'flat');
	}

	/** @return list<array{region:string,days:int,avg:float,peak:int,first:string,last:string,trend:?string}> */
	public static function summary(array $entries, string $from, string $to): array {
		$out = [];
		foreach (self::byRegion($entries) as $region => $list) {
			$list = array_values(array_filter($list, fn ($e) => $e['day'] >= $from && $e['day'] <= $to));
			$pos = array_values(array_filter($list, fn ($e) => $e['severity'] > 0));
			if ($pos === []) {
				continue;
			}
			$sev = array_column($pos, 'severity');
			$out[] = ['region' => $region, 'days' => count($pos), 'avg' => round(array_sum($sev) / count($sev), 1), 'peak' => max($sev),
				'first' => $pos[0]['day'], 'last' => $pos[count($pos) - 1]['day'], 'trend' => self::trend($list)];
		}
		usort($out, fn ($a, $b) => [-$a['days'], -$a['avg'], $a['region']] <=> [-$b['days'], -$b['avg'], $b['region']]);
		return $out;
	}

	/** only entries of today or yesterday (the highest of the two), only head and chest, only severity >= 8: the frontend shows a neutral "call emergency services if sudden or severe" note */
	public static function flags(array $entries, string $today): array {
		$yesterday = Insights::addDays($today, -1);
		$out = [];
		foreach (self::byRegion($entries) as $region => $list) {
			if (!in_array($region, self::FLAG_REGIONS, true)) {
				continue;
			}
			$recent = array_values(array_filter($list, fn ($e) => $e['day'] === $today || $e['day'] === $yesterday));
			if ($recent === []) {
				continue;
			}
			$max = max(array_column($recent, 'severity'));
			if ($max >= self::FLAG_SEVERITY) {
				$out[] = ['region' => $region, 'severity' => $max];
			}
		}
		usort($out, fn ($a, $b) => array_search($a['region'], self::FLAG_REGIONS, true) <=> array_search($b['region'], self::FLAG_REGIONS, true));
		return $out;
	}

	/** the entry as the API shows it */
	public static function view(array $e): array {
		return ['id' => (int)$e['id'], 'day' => (string)$e['day'], 'region' => (string)$e['region'], 'kind' => (string)$e['kind'],
			'severity' => (int)$e['severity'], 'note' => $e['note'] === null ? null : (string)$e['note']];
	}

	/**
	 * GET /api/body
	 * @param list<array> $entries every entry of the trigger window (at least $days days); the list in the answer is cut to $days
	 * @param array $triggers result of SymptomTriggers::compute
	 */
	public static function overview(array $entries, array $triggers, string $today, int $days, int $updatedAt): array {
		$from = Insights::addDays($today, -($days - 1));
		$win = array_values(array_filter($entries, fn ($e) => $e['day'] >= $from && $e['day'] <= $today));
		usort($win, fn ($a, $b) => [$a['day'], $a['id']] <=> [$b['day'], $b['id']]);
		return ['today' => $today, 'regions' => self::REGIONS, 'entries' => array_map([self::class, 'view'], $win),
			'active' => self::active($entries, $today), 'summary' => self::summary($entries, $from, $today), 'triggers' => $triggers,
			'flags' => self::flags($entries, $today), 'updated_at' => $updatedAt];
	}

	/** GET /api/body/film: one row for every day, the severity of the day per region (0 and empty days are left out) */
	public static function film(array $entries, string $today, int $days): array {
		$from = Insights::addDays($today, -($days - 1));
		$by = [];
		foreach ($entries as $e) {
			if ($e['day'] >= $from && $e['day'] <= $today && $e['severity'] > 0) {
				$by[$e['day']][$e['region']] = $e['severity']; // one entry per region and day: the last one wins
			}
		}
		$rows = [];
		for ($i = 0; $i < $days; $i++) {
			$d = Insights::addDays($from, $i);
			$rows[] = ['day' => $d, 'regions' => (object)($by[$d] ?? [])];
		}
		return ['from' => $from, 'to' => $today, 'days' => $rows];
	}

	/** GET /api/body/report: the sheet for the doctor, numbers only */
	public static function report(array $entries, array $triggers, string $today, int $days): array {
		$from = Insights::addDays($today, -($days - 1));
		$active = array_column(self::active($entries, $today), null, 'region');
		$regions = [];
		foreach (self::summary($entries, $from, $today) as $s) {
			$regions[] = ['region' => $s['region'], 'days' => $s['days'], 'avg' => $s['avg'], 'peak' => $s['peak'], 'first' => $s['first'], 'last' => $s['last'],
				'ongoing' => isset($active[$s['region']]), 'trend' => $s['trend']];
		}
		return ['from' => $from, 'to' => $today, 'regions' => $regions, 'triggers' => $triggers, 'disclaimer_key' => 'body.report.disclaimer'];
	}
}
