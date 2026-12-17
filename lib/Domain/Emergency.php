<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/**
 * Emergency pass (Notfallpass): the few facts a paramedic needs, on a public page without login. Pure rules: strict validation
 * of what the user typed (plain text only, length limits, control characters stripped, phone numbers in a tel: safe form), which
 * fields the page may show (every field has its own switch), token format and hash, expiry, language pick and completeness.
 *
 * The token (32 random letters/digits) is shown once; only its sha256 is stored. Nothing here knows the user id, e-mail or name
 * of the account; the page only carries what the user typed into the pass.
 */
final class Emergency {
	public const TOKEN_LEN = 32;
	public const BLOOD = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', '0+', '0-'];
	public const DONOR = ['yes', 'no'];
	public const LANGS = ['en', 'de', 'it'];
	public const MAX_LIST = 20;
	public const MAX_CONTACTS = 3;
	public const MAX_ITEM = 60;
	public const MAX_NAME = 40;
	public const MAX_NOTE = 300;
	public const MAX_LOG = 50;
	public const NOTIFY_EVERY = 3600;
	/** the page can be switched off per field */
	public const SHOW = ['name', 'age', 'blood', 'allergies', 'conditions', 'implants', 'donor', 'meds', 'contacts', 'doctor', 'note'];
	public const NONE = ['allergies', 'conditions', 'meds'];
	public const MAX_EXPIRY_YEARS = 5;

	public static function tokenHash(string $token): string {
		return hash('sha256', 'hc-emergency|' . $token);
	}

	public static function validToken(string $token): bool {
		return (bool)preg_match('/^[A-Za-z0-9]{' . self::TOKEN_LEN . '}$/D', $token);
	}

	public static function blank(): array {
		return [
			'name' => '', 'birthYear' => null, 'blood' => '', 'allergies' => [], 'conditions' => [], 'implants' => [], 'donor' => '',
			'medsLive' => false, 'medsExtra' => [], 'none' => ['allergies' => false, 'conditions' => false, 'meds' => false],
			'contacts' => [], 'doctor' => ['name' => '', 'phone' => ''], 'lang' => 'auto', 'note' => '',
			'show' => array_fill_keys(self::SHOW, true),
		];
	}

	// ---- validation ---------------------------------------------------------------------------------------------------------

	/** plain one-line text: no tags, no control or invisible formatting characters, no invalid UTF-8, collapsed spaces, at most $max characters */
	public static function text(mixed $v, int $max): string {
		if (!is_string($v) && !is_int($v) && !is_float($v)) {
			return '';
		}
		$s = (string)$v;
		$s = (string)mb_convert_encoding($s, 'UTF-8', 'UTF-8'); // invalid byte sequences become "?"
		$s = strip_tags($s);
		// C0/C1 controls, DEL, line/paragraph separators, bidi overrides/isolates, zero width and BOM, interlinear annotations
		$s = (string)preg_replace('/[\x00-\x1F\x7F\x{80}-\x{9F}\x{200B}-\x{200F}\x{2028}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{206F}\x{FEFF}\x{FFF9}-\x{FFFB}]+/u', ' ', $s);
		$s = trim((string)preg_replace('/\s+/u', ' ', $s));
		return mb_substr($s, 0, $max);
	}

	/** multi-line note: line breaks kept (max 5), everything else like text() */
	public static function note(mixed $v): string {
		if (!is_string($v)) {
			return '';
		}
		$s = (string)mb_convert_encoding($v, 'UTF-8', 'UTF-8');
		$s = str_replace(["\r\n", "\r"], "\n", $s);
		$lines = array_slice(array_map(fn ($l) => self::text($l, self::MAX_NOTE), explode("\n", $s)), 0, 12);
		$s = trim((string)preg_replace('/\n{2,}/', "\n", implode("\n", $lines)));
		return mb_substr($s, 0, self::MAX_NOTE);
	}

	/** @return list<string> unique (case-insensitive), at most MAX_LIST items of MAX_ITEM characters; accepts a list or text with one item per line or comma */
	public static function items(mixed $v, int $maxItems = self::MAX_LIST): array {
		if (is_string($v)) {
			$v = preg_split('/[\r\n,;]+/', $v) ?: [];
		}
		if (!is_array($v)) {
			return [];
		}
		$out = [];
		$seen = [];
		foreach ($v as $x) {
			$s = self::text($x, self::MAX_ITEM);
			$k = mb_strtolower($s);
			if ($s === '' || isset($seen[$k])) {
				continue;
			}
			$seen[$k] = true;
			$out[] = $s;
			if (count($out) >= $maxItems) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Phone number in a form that is safe inside a tel: link and for people: optional leading +, digits, and the usual separators for
	 * reading. Returns [display, tel] or null when it is not a phone number. "00" counts as "+".
	 *
	 * @return array{0:string,1:string}|null
	 */
	public static function phone(mixed $v): ?array {
		$s = self::text($v, 40);
		if ($s === '') {
			return null;
		}
		if (!preg_match('/^\+?\(?[0-9][0-9 ()\-.\/]*$/D', $s)) {
			return null;
		}
		$plus = $s[0] === '+';
		$digits = (string)preg_replace('/\D/', '', $s);
		if (!$plus && str_starts_with($digits, '00')) {
			$plus = true;
			$digits = substr($digits, 2);
		}
		if (strlen($digits) < 3 || strlen($digits) > 15) {
			return null;
		}
		$tel = ($plus ? '+' : '') . $digits;
		$display = trim((string)preg_replace('/[ ]{2,}/', ' ', $s));
		return [$display, $tel];
	}

	/**
	 * @param array $in the fields of the pass (anything unknown is ignored)
	 * @throws \InvalidArgumentException with the name of the invalid field
	 */
	public static function clean(array $in, int $year): array {
		$o = self::blank();
		$o['name'] = self::text($in['name'] ?? '', self::MAX_NAME);
		$by = $in['birthYear'] ?? null;
		if ($by !== null && $by !== '') {
			if ((!is_int($by) && !(is_string($by) && preg_match('/^\d{4}$/D', trim($by)))) || (int)$by < 1900 || (int)$by > $year) {
				throw new \InvalidArgumentException('birthYear');
			}
			$o['birthYear'] = (int)$by;
		}
		$blood = strtoupper(trim((string)($in['blood'] ?? '')));
		$blood = str_replace(['O+', 'O-', '−'], ['0+', '0-', '-'], $blood);
		if ($blood !== '' && $blood !== '?' && !in_array($blood, self::BLOOD, true)) {
			throw new \InvalidArgumentException('blood');
		}
		$o['blood'] = $blood === '?' ? '' : $blood;
		foreach (['allergies', 'conditions', 'implants'] as $k) {
			$o[$k] = self::items($in[$k] ?? []);
		}
		$donor = strtolower(trim((string)($in['donor'] ?? '')));
		if ($donor !== '' && !in_array($donor, self::DONOR, true)) {
			throw new \InvalidArgumentException('donor');
		}
		$o['donor'] = $donor;
		$o['medsLive'] = self::flag($in['medsLive'] ?? false);
		$o['medsExtra'] = self::items($in['medsExtra'] ?? [], 10);
		$none = is_array($in['none'] ?? null) ? $in['none'] : [];
		foreach (self::NONE as $k) {
			// "none known" and a list contradict each other: the list wins
			$has = $k === 'meds' ? ($o['medsLive'] || $o['medsExtra'] !== []) : $o[$k] !== [];
			$o['none'][$k] = !$has && self::flag($none[$k] ?? false);
		}
		$contacts = $in['contacts'] ?? [];
		if (!is_array($contacts) || count($contacts) > 20) {
			throw new \InvalidArgumentException('contacts');
		}
		foreach (array_values($contacts) as $c) {
			if (!is_array($c)) {
				continue;
			}
			$name = self::text($c['name'] ?? '', self::MAX_NAME);
			$rel = self::text($c['relation'] ?? '', 30);
			$ph = trim((string)($c['phone'] ?? ''));
			if ($name === '' && $ph === '' && $rel === '') {
				continue;
			}
			if (count($o['contacts']) >= self::MAX_CONTACTS) {
				throw new \InvalidArgumentException('contacts');
			}
			$p = self::phone($ph);
			if ($p === null) {
				throw new \InvalidArgumentException('phone');
			}
			$o['contacts'][] = ['name' => $name, 'relation' => $rel, 'phone' => $p[0]];
		}
		$doc = is_array($in['doctor'] ?? null) ? $in['doctor'] : [];
		$o['doctor']['name'] = self::text($doc['name'] ?? '', self::MAX_NAME);
		$dp = trim((string)($doc['phone'] ?? ''));
		if ($dp !== '') {
			$p = self::phone($dp);
			if ($p === null) {
				throw new \InvalidArgumentException('phone');
			}
			$o['doctor']['phone'] = $p[0];
		}
		$lang = strtolower(trim((string)($in['lang'] ?? 'auto')));
		if ($lang !== 'auto' && !in_array($lang, self::LANGS, true)) {
			throw new \InvalidArgumentException('lang');
		}
		$o['lang'] = $lang;
		$o['note'] = self::note($in['note'] ?? '');
		$show = is_array($in['show'] ?? null) ? $in['show'] : [];
		foreach (self::SHOW as $k) {
			if (array_key_exists($k, $show)) {
				$o['show'][$k] = self::flag($show[$k]);
			} elseif ($k === 'meds') {
				$o['show'][$k] = false; // opt-in
			}
		}
		return $o;
	}

	private static function flag(mixed $v): bool {
		return $v === true || $v === 1 || $v === '1' || $v === 'true' || $v === 'on';
	}

	/** reads a stored document; anything broken falls back to an empty pass (never throws) */
	public static function fromStored(?string $json, int $year): array {
		$j = $json === null || $json === '' ? null : json_decode($json, true);
		if (!is_array($j)) {
			return self::blank();
		}
		try {
			return self::clean($j, $year);
		} catch (\InvalidArgumentException) {
			return self::blank();
		}
	}

	// ---- expiry ---------------------------------------------------------------------------------------------------------------

	/**
	 * @param array $in expiry (never|1y|custom), until (YYYY-MM-DD, with custom)
	 * @return int|null expiry timestamp, null = never
	 * @throws \InvalidArgumentException 'expiry' or 'until'
	 */
	public static function expiry(array $in, int $now, string $timezone = 'UTC'): ?int {
		$e = (string)($in['expiry'] ?? 'never');
		if ($e === 'never') {
			return null;
		}
		if ($e === '1y') {
			return $now + 365 * 86400;
		}
		if ($e !== 'custom') {
			throw new \InvalidArgumentException('expiry');
		}
		$until = (string)($in['until'] ?? '');
		try {
			$tz = new \DateTimeZone($timezone);
		} catch (\Throwable) {
			$tz = new \DateTimeZone('UTC');
		}
		$d = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $until) ? \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $until . ' 23:59:59', $tz) : false;
		if ($d === false || $d->format('Y-m-d') !== $until || $d->getTimestamp() <= $now || $d->getTimestamp() > $now + self::MAX_EXPIRY_YEARS * 366 * 86400) {
			throw new \InvalidArgumentException('until');
		}
		return $d->getTimestamp();
	}

	/** active | expired | revoked | none (no link yet) */
	public static function status(array $row, int $now): string {
		if (($row['token_hash'] ?? null) === null || $row['token_hash'] === '') {
			return ($row['revoked_at'] ?? null) !== null ? 'revoked' : 'none';
		}
		$exp = $row['expires_at'] ?? null;
		return $exp !== null && (int)$exp <= $now ? 'expired' : 'active';
	}

	// ---- language ---------------------------------------------------------------------------------------------------------------

	/** first supported language of an Accept-Language header by quality; "en" when none fits */
	public static function pickLang(string $header, string $forced = 'auto'): string {
		if (in_array($forced, self::LANGS, true)) {
			return $forced;
		}
		$best = 'en';
		$bestQ = -1.0;
		foreach (explode(',', substr($header, 0, 300)) as $i => $part) {
			$bits = explode(';', trim($part));
			$tag = strtolower(substr(trim($bits[0]), 0, 2));
			$q = 1.0;
			foreach (array_slice($bits, 1) as $b) {
				if (preg_match('/^\s*q\s*=\s*([0-9.]+)\s*$/', $b, $m)) {
					$q = (float)$m[1];
				}
			}
			if ($q > 0 && in_array($tag, self::LANGS, true) && $q > $bestQ) {
				$best = $tag;
				$bestQ = $q;
			}
		}
		return $best;
	}

	/** coarse device class of a visit, from the user agent; the user agent itself is never stored */
	public static function deviceClass(string $ua): string {
		$ua = substr($ua, 0, 400);
		if ($ua === '') {
			return 'unknown';
		}
		if (preg_match('/bot|crawl|spider|preview|curl|wget|python|http-client/i', $ua)) {
			return 'bot';
		}
		if (preg_match('/iPad|Tablet/i', $ua) || (preg_match('/Android/i', $ua) && !preg_match('/Mobile/i', $ua))) {
			return 'tablet';
		}
		if (preg_match('/iPhone|iPod|Android|Mobile|Windows Phone/i', $ua)) {
			return 'phone';
		}
		return 'desktop';
	}

	// ---- completeness -------------------------------------------------------------------------------------------------------------

	/** weights of the parts of a complete pass (sum 100) */
	public const WEIGHTS = ['name' => 10, 'age' => 5, 'blood' => 20, 'allergies' => 15, 'conditions' => 10, 'implants' => 5, 'contacts' => 20, 'meds' => 10, 'doctor' => 5];

	/**
	 * @param int $activeMeds number of active medications in the Meds feature (counts when the live view is on)
	 * @return array{score:int,hints:list<string>,parts:array<string,bool>}
	 */
	public static function completeness(array $d, int $activeMeds = 0): array {
		$show = $d['show'] ?? [];
		$on = fn (string $k) => ($show[$k] ?? true) === true;
		$parts = [
			'name' => $d['name'] !== '' && $on('name'),
			'age' => $d['birthYear'] !== null && $on('age'),
			'blood' => $d['blood'] !== '' && $on('blood'),
			'allergies' => ($d['allergies'] !== [] || ($d['none']['allergies'] ?? false)) && $on('allergies'),
			'conditions' => ($d['conditions'] !== [] || ($d['none']['conditions'] ?? false)) && $on('conditions'),
			'implants' => ($d['implants'] !== [] || $d['donor'] !== '') && ($on('implants') || $on('donor')),
			'contacts' => false,
			'meds' => (($d['medsLive'] && $activeMeds > 0) || $d['medsExtra'] !== [] || ($d['none']['meds'] ?? false)) && $on('meds'),
			'doctor' => ($d['doctor']['name'] !== '' || $d['doctor']['phone'] !== '') && $on('doctor'),
		];
		$score = 0;
		foreach ($parts as $k => $ok) {
			if ($ok) {
				$score += self::WEIGHTS[$k];
			}
		}
		if ($on('contacts')) {
			$n = count($d['contacts']);
			$parts['contacts'] = $n >= 1;
			$score += $n >= 1 ? 15 : 0;
			$score += $n >= 2 ? 5 : 0;
		}
		$hints = [];
		foreach (['contacts', 'blood', 'allergies', 'conditions', 'meds', 'name', 'age', 'implants', 'doctor'] as $k) {
			if (!$parts[$k]) {
				$hints[] = $k;
			}
		}
		if ($parts['contacts'] && count($d['contacts']) < 2 && $on('contacts')) {
			$hints[] = 'contact2';
		}
		return ['score' => $score, 'hints' => $hints, 'parts' => $parts];
	}

	// ---- the view model of the page -----------------------------------------------------------------------------------------------------

	/**
	 * What the page may show: only fields whose switch is on and that have content.
	 *
	 * @param list<array{name:string,dose:?float,unit:string}> $activeMeds the user's active medications (live view)
	 * @return array<string,mixed>
	 */
	public static function view(array $d, array $activeMeds, int $year, int $updatedAt): array {
		$show = $d['show'];
		$on = fn (string $k) => ($show[$k] ?? false) === true;
		$v = ['updatedAt' => $updatedAt];
		if ($on('name') && $d['name'] !== '') {
			$v['name'] = $d['name'];
		}
		if ($on('age') && $d['birthYear'] !== null) {
			$v['age'] = max(0, $year - (int)$d['birthYear']);
		}
		if ($on('blood') && $d['blood'] !== '') {
			$v['blood'] = $d['blood'];
		}
		foreach (['allergies', 'conditions', 'implants'] as $k) {
			if ($on($k)) {
				if ($d[$k] !== []) {
					$v[$k] = $d[$k];
				} elseif ($k !== 'implants' && ($d['none'][$k] ?? false)) {
					$v[$k . 'None'] = true;
				}
			}
		}
		if ($on('donor') && $d['donor'] !== '') {
			$v['donor'] = $d['donor'];
		}
		if ($on('meds')) {
			$m = [];
			if ($d['medsLive']) {
				foreach ($activeMeds as $a) {
					$m[] = ['name' => $a['name'], 'dose' => $a['dose'], 'unit' => $a['unit']];
				}
			}
			foreach ($d['medsExtra'] as $x) {
				$m[] = ['name' => $x, 'dose' => null, 'unit' => ''];
			}
			if ($m !== []) {
				$v['meds'] = $m;
			} elseif ($d['none']['meds'] ?? false) {
				$v['medsNone'] = true;
			}
		}
		if ($on('contacts') && $d['contacts'] !== []) {
			$v['contacts'] = array_map(fn ($c) => $c + ['tel' => (self::phone($c['phone']) ?? ['', ''])[1]], $d['contacts']);
		}
		if ($on('doctor') && ($d['doctor']['name'] !== '' || $d['doctor']['phone'] !== '')) {
			$v['doctor'] = $d['doctor'] + ['tel' => (self::phone($d['doctor']['phone']) ?? ['', ''])[1]];
		}
		if ($on('note') && $d['note'] !== '') {
			$v['note'] = $d['note'];
		}
		return $v;
	}

	/** active medications (not supplements) on a day, newest first is not needed: oldest first like the Meds list */
	public static function activeMeds(array $items, string $today): array {
		$out = [];
		foreach ($items as $m) {
			if (($m['kind'] ?? 'med') === 'med' && Meds::activeOn($m, $today)) {
				$out[] = ['name' => (string)$m['name'], 'dose' => $m['dose'], 'unit' => (string)$m['unit']];
			}
		}
		return $out;
	}
}
