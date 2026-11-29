<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Service;

use OCA\HealthCheck\Domain\Share;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Security\IHasher;
use OCP\Security\ISecureRandom;

/**
 * Time-limited read-only share links. The owner creates, lists, revokes and deletes them; the public page resolves a
 * token (only its sha256 is stored), checks expiry, revocation, the administrator switch and the optional password,
 * logs the access and returns only the parts of the data the owner selected, without source or device names.
 */
class ShareService {
	public function __construct(
		private Store $store,
		private Settings $settings,
		private DataService $data,
		private ISecureRandom $random,
		private IHasher $hasher,
		private ITimeFactory $time,
	) {
	}

	public function enabled(): bool {
		return $this->settings->adminBool('allow_sharing');
	}

	/** @return array{token:string,share:array} the token is returned only here */
	public function create(string $uid, array $in): array {
		if (!$this->enabled()) {
			throw new \DomainException('sharing_disabled');
		}
		$now = $this->time->getTime();
		$active = array_filter($this->store->shares($uid), fn ($s) => Share::active($s, $now));
		if (count($active) >= Share::MAX_ACTIVE) {
			throw new \DomainException('too_many_shares');
		}
		$c = Share::clean($in, $now, $this->settings->tz($uid), $this->settings->reportLang($uid));
		$token = $this->random->generate(Share::TOKEN_LEN, ISecureRandom::CHAR_ALPHANUMERIC);
		$id = $this->store->createShare($uid, Share::tokenHash($token), $c, $c['password'] === null ? null : $this->hasher->hash($c['password']), $now);
		$share = null;
		foreach ($this->store->shares($uid) as $s) {
			if ($s['id'] === $id) {
				$share = $s;
			}
		}
		return ['token' => $token, 'share' => Share::view((array)$share, $now) + ['log' => []]];
	}

	public function list(string $uid): array {
		$now = $this->time->getTime();
		return ['enabled' => $this->enabled(), 'scopes' => Share::SCOPES, 'shares' => array_map(fn ($s) => Share::view($s, $now) + ['log' => $this->store->shareLog($uid, $s['id'], 20)], $this->store->shares($uid))];
	}

	public function revoke(string $uid, int $id): array {
		if (!$this->store->revokeShare($uid, $id, $this->time->getTime())) {
			throw new \DomainException('not_found');
		}
		return $this->list($uid);
	}

	public function delete(string $uid, int $id): array {
		$now = $this->time->getTime();
		foreach ($this->store->shares($uid) as $s) {
			if ($s['id'] === $id) {
				if (Share::active($s, $now)) {
					throw new \DomainException('still_active');
				}
				$this->store->deleteShare($uid, $id);
				return $this->list($uid);
			}
		}
		throw new \DomainException('not_found');
	}

	/** the share of a public token if it may be shown now, else null (unknown, expired, revoked, switched off) */
	public function resolve(string $token): ?array {
		if (!$this->enabled() || !Share::validToken($token)) {
			return null;
		}
		$s = $this->store->shareByHash(Share::tokenHash($token));
		if ($s === null || !Share::active($s, $this->time->getTime()) || !$this->settings->userAllowed($s['uid'])) {
			return null;
		}
		return $s;
	}

	/**
	 * @return array{status:string,data?:array} status ok | password (needed or wrong) | gone
	 */
	public function open(string $token, string $password): array {
		$s = $this->resolve($token);
		if ($s === null) {
			return ['status' => 'gone'];
		}
		$now = $this->time->getTime();
		if ($s['pw_hash'] !== null) {
			if ($password === '') {
				return ['status' => 'password', 'wrong' => false];
			}
			if (!$this->hasher->verify($password, $s['pw_hash'])) {
				$this->store->logShareAccess($s, $now, false);
				return ['status' => 'password', 'wrong' => true];
			}
		}
		$this->store->logShareAccess($s, $now, true);
		$doc = Share::filter($this->data->shareData($s['uid'], $s['days'], $s['scopes']), $s['scopes']);
		return ['status' => 'ok', 'data' => Share::scrub($doc) + ['label' => $s['label'], 'lang' => $s['lang'], 'expiresAt' => $s['expires_at'],
			'glucoseUnit' => $this->settings->glucoseUnit($s['uid'])]];
	}
}
