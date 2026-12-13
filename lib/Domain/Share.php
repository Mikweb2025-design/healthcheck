<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/**
 * Time-limited, read-only share links (for a doctor or family). Pure rules: validation of what the user chose,
 * expiry, status, token format and hash, and which parts of the data a link may show.
 *
 * The token (32 random letters/digits) is shown once; only its sha256 is stored. A link never carries the user id,
 * name or e-mail; the optional label is the only text the user adds.
 */
final class Share {
	public const SCOPES = ['overview', 'trends', 'vitals', 'weight', 'sleep', 'report', 'labs', 'meds', 'symptoms'];
	public const EXPIRY_DAYS = [1, 7, 30];
	public const MAX_DAYS = 365;
	public const WINDOWS = [30, 90];
	public const MAX_ACTIVE = 20;
	public const TOKEN_LEN = 32;

	public static function tokenHash(string $token): string {
		return hash('sha256', 'hc-share|' . $token);
	}

	public static function validToken(string $token): bool {
		return (bool)preg_match('/^[A-Za-z0-9]{' . self::TOKEN_LEN . '}$/', $token);
	}

	/**
	 * @param array $in label, scopes (list or comma text), expiry (1|7|30|custom), until (YYYY-MM-DD, with custom),
	 *                  days (30|90 of data), lang, password (optional, 6–128 characters)
	 * @return array{label:?string,scopes:list<string>,expires_at:int,days:int,lang:string,password:?string}
	 * @throws \InvalidArgumentException with the name of the invalid field
	 */
	public static function clean(array $in, int $now, string $timezone = 'UTC', string $defaultLang = 'en'): array {
		$label = trim(strip_tags((string)($in['label'] ?? '')));
		$label = $label === '' ? null : mb_substr((string)preg_replace('/[\x00-\x1F\x7F]/u', '', $label), 0, 80);
		$sc = $in['scopes'] ?? [];
		if (is_string($sc)) {
			$sc = explode(',', $sc);
		}
		$scopes = is_array($sc) ? array_values(array_intersect(self::SCOPES, array_map(fn ($x) => trim((string)$x), $sc))) : [];
		if ($scopes === []) {
			throw new \InvalidArgumentException('scopes');
		}
		$exp = (string)($in['expiry'] ?? '7');
		if ($exp === 'custom') {
			$until = (string)($in['until'] ?? '');
			try {
				$tz = new \DateTimeZone($timezone);
			} catch (\Throwable) {
				$tz = new \DateTimeZone('UTC');
			}
			$d = preg_match('/^\d{4}-\d{2}-\d{2}$/', $until) ? \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $until . ' 23:59:59', $tz) : false;
			if ($d === false || $d->getTimestamp() <= $now || $d->getTimestamp() > $now + self::MAX_DAYS * 86400 + 86400) {
				throw new \InvalidArgumentException('until');
			}
			$expires = $d->getTimestamp();
		} elseif (in_array((int)$exp, self::EXPIRY_DAYS, true) && (string)(int)$exp === $exp) {
			$expires = $now + (int)$exp * 86400;
		} else {
			throw new \InvalidArgumentException('expiry');
		}
		$days = (int)($in['days'] ?? 30);
		if (!in_array($days, self::WINDOWS, true)) {
			throw new \InvalidArgumentException('days');
		}
		$lang = in_array((string)($in['lang'] ?? ''), Messages::LANGS, true) ? (string)$in['lang'] : $defaultLang;
		$pw = (string)($in['password'] ?? '');
		if ($pw !== '' && (mb_strlen($pw) < 6 || mb_strlen($pw) > 128)) {
			throw new \InvalidArgumentException('password');
		}
		return ['label' => $label, 'scopes' => $scopes, 'expires_at' => $expires, 'days' => $days, 'lang' => $lang, 'password' => $pw === '' ? null : $pw];
	}

	public static function status(array $share, int $now): string {
		if (($share['revoked_at'] ?? null) !== null) {
			return 'revoked';
		}
		return (int)$share['expires_at'] > $now ? 'active' : 'expired';
	}

	public static function active(array $share, int $now): bool {
		return self::status($share, $now) === 'active';
	}

	public static function hasScope(array $share, string $scope): bool {
		return in_array($scope, $share['scopes'] ?? [], true);
	}

	/** what the owner sees in the list (never the hash or the password hash) */
	public static function view(array $share, int $now): array {
		return [
			'id' => (int)$share['id'], 'label' => $share['label'], 'scopes' => $share['scopes'], 'days' => (int)$share['days'], 'lang' => $share['lang'],
			'createdAt' => (int)$share['created_at'], 'expiresAt' => (int)$share['expires_at'], 'revokedAt' => $share['revoked_at'] === null ? null : (int)$share['revoked_at'],
			'lastAccess' => $share['last_access'] === null ? null : (int)$share['last_access'], 'accessCount' => (int)$share['access_count'],
			'password' => ($share['pw_hash'] ?? null) !== null, 'status' => self::status($share, $now),
		];
	}

	/** keys that could identify a person or device (source names often contain a first name: "Anna's iPhone") */
	public const PRIVATE_KEYS = ['src', 'source', 'weight_src', 'wkey', 'uid', 'report_path', 'reportPath', 'pending', 'imports', 'file', 'model', 'push', 'id'];

	/** removes PRIVATE_KEYS at any depth */
	public static function scrub(array $doc): array {
		$out = [];
		foreach ($doc as $k => $v) {
			if (is_string($k) && in_array($k, self::PRIVATE_KEYS, true)) {
				continue;
			}
			$out[$k] = is_array($v) ? self::scrub($v) : $v;
		}
		return $out;
	}

	/** keeps only the parts of a full data document that the share's scopes allow */
	public static function filter(array $data, array $scopes): array {
		$map = ['overview' => ['rings', 'week', 'warnings'], 'trends' => ['days'], 'vitals' => ['vitals'], 'weight' => ['weight', 'weightTrend'],
			'sleep' => ['sleep', 'nights'], 'report' => ['report'], 'labs' => ['labs'], 'meds' => ['meds'], 'symptoms' => ['symptoms']];
		$out = ['period' => $data['period'] ?? null, 'scopes' => array_values(array_intersect(self::SCOPES, $scopes))];
		foreach ($map as $scope => $keys) {
			if (in_array($scope, $scopes, true)) {
				foreach ($keys as $k) {
					if (array_key_exists($k, $data)) {
						$out[$k] = $data[$k];
					}
				}
			}
		}
		return $out;
	}
}
