<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Service;

use OCA\HealthCheck\Domain\Emergency;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** Database access for the emergency pass. Everything is filtered by the user id except the one lookup by token hash (public page). */
class EmergencyStore {
	public function __construct(private IDBConnection $db) {
	}

	private static function row(array $r): array {
		$n = fn ($k) => $r[$k] === null ? null : (int)$r[$k];
		return ['id' => (int)$r['id'], 'uid' => (string)$r['uid'], 'data' => $r['data'] === null ? null : (string)$r['data'],
			'token_hash' => $r['token_hash'] === null || $r['token_hash'] === '' ? null : (string)$r['token_hash'], 'token_at' => $n('token_at'),
			'expires_at' => $n('expires_at'), 'revoked_at' => $n('revoked_at'), 'notify' => (int)$r['notify'] === 1, 'last_notified' => $n('last_notified'),
			'open_count' => (int)$r['open_count'], 'last_open' => $n('last_open'), 'created_at' => (int)$r['created_at'], 'updated_at' => (int)$r['updated_at']];
	}

	public function find(string $uid): ?array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from('hc_emerg')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->setMaxResults(1);
		$r = $q->executeQuery()->fetch();
		return $r === false ? null : self::row($r);
	}

	/** the only lookup without a user id: by the hash of a token from a public link */
	public function byHash(string $hash): ?array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from('hc_emerg')->where($q->expr()->eq('token_hash', $q->createNamedParameter($hash)))->setMaxResults(1);
		$r = $q->executeQuery()->fetch();
		return $r === false ? null : self::row($r);
	}

	/** creates the row of a user if it does not exist yet */
	public function ensure(string $uid, int $now): array {
		$row = $this->find($uid);
		if ($row !== null) {
			return $row;
		}
		try {
			$q = $this->db->getQueryBuilder();
			$q->insert('hc_emerg')->values(['uid' => $q->createNamedParameter($uid), 'notify' => $q->createNamedParameter(1, IQueryBuilder::PARAM_INT),
				'open_count' => $q->createNamedParameter(0, IQueryBuilder::PARAM_INT), 'created_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT),
				'updated_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT)])->executeStatement();
		} catch (\Throwable) {
			// a parallel request created it first (unique index on uid)
		}
		return $this->find($uid) ?? throw new \RuntimeException('emergency row');
	}

	/** the fields are stored as JSON with escaped non-ASCII characters, so it is safe on every database and character set */
	public function saveData(string $uid, array $data, int $now): void {
		$this->ensure($uid, $now);
		$q = $this->db->getQueryBuilder();
		$q->update('hc_emerg')->set('data', $q->createNamedParameter(json_encode($data, JSON_THROW_ON_ERROR)))
			->set('updated_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->executeStatement();
	}

	public function setNotify(string $uid, bool $on, int $now): void {
		$this->ensure($uid, $now);
		$q = $this->db->getQueryBuilder();
		$q->update('hc_emerg')->set('notify', $q->createNamedParameter($on ? 1 : 0, IQueryBuilder::PARAM_INT))
			->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->executeStatement();
	}

	/** a new token replaces the old one at once (the old hash is gone) */
	public function setToken(string $uid, string $hash, ?int $expiresAt, int $now): void {
		$this->ensure($uid, $now);
		$q = $this->db->getQueryBuilder();
		$q->update('hc_emerg')->set('token_hash', $q->createNamedParameter($hash))->set('token_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->set('expires_at', $q->createNamedParameter($expiresAt, $expiresAt === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT))
			->set('revoked_at', $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
			->set('updated_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->executeStatement();
	}

	public function revoke(string $uid, int $now): bool {
		$q = $this->db->getQueryBuilder();
		return $q->update('hc_emerg')->set('token_hash', $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
			->set('revoked_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))->set('updated_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->andWhere($q->expr()->isNotNull('token_hash'))->executeStatement() > 0;
	}

	/** one successful open: counters, the log (newest MAX_LOG kept) */
	public function logOpen(string $uid, int $now, string $device): void {
		$q = $this->db->getQueryBuilder();
		$q->insert('hc_emerg_log')->values(['uid' => $q->createNamedParameter($uid), 'at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			'device' => $q->createNamedParameter($device)])->executeStatement();
		$u = $this->db->getQueryBuilder();
		$u->update('hc_emerg')->set('last_open', $u->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->set('open_count', $u->func()->add('open_count', $u->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
			->where($u->expr()->eq('uid', $u->createNamedParameter($uid)))->executeStatement();
		$c = $this->db->getQueryBuilder();
		$c->select('id')->from('hc_emerg_log')->where($c->expr()->eq('uid', $c->createNamedParameter($uid)))
			->orderBy('id', 'DESC')->setFirstResult(Emergency::MAX_LOG)->setMaxResults(1);
		$cut = $c->executeQuery()->fetchOne();
		if ($cut !== false && $cut !== null) {
			$d = $this->db->getQueryBuilder();
			$d->delete('hc_emerg_log')->where($d->expr()->eq('uid', $d->createNamedParameter($uid)))
				->andWhere($d->expr()->lte('id', $d->createNamedParameter((int)$cut, IQueryBuilder::PARAM_INT)))->executeStatement();
		}
	}

	/** @return list<array{at:int,device:string}> newest first */
	public function log(string $uid): array {
		$q = $this->db->getQueryBuilder();
		$q->select('at', 'device')->from('hc_emerg_log')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->orderBy('id', 'DESC')->setMaxResults(Emergency::MAX_LOG);
		return array_map(fn ($r) => ['at' => (int)$r['at'], 'device' => (string)$r['device']], $q->executeQuery()->fetchAll());
	}

	/** true for exactly one of several parallel opens: at most one notification per hour and user */
	public function claimNotify(string $uid, int $now): bool {
		$q = $this->db->getQueryBuilder();
		return $q->update('hc_emerg')->set('last_notified', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->andWhere($q->expr()->eq('notify', $q->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->orX($q->expr()->isNull('last_notified'), $q->expr()->lte('last_notified', $q->createNamedParameter($now - Emergency::NOTIFY_EVERY, IQueryBuilder::PARAM_INT))))
			->executeStatement() > 0;
	}

	public function deleteAll(string $uid): array {
		$out = [];
		foreach (['hc_emerg', 'hc_emerg_log'] as $t) {
			$q = $this->db->getQueryBuilder();
			$out[$t] = $q->delete($t)->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->executeStatement();
		}
		return $out;
	}
}
