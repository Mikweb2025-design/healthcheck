<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Service;

use OCA\HealthCheck\Domain\SymptomsRepository;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** Database access for the body map (table hc_symptoms). Every query, also the ones by id, is filtered by the user id. */
class SymptomsStore implements SymptomsRepository {
	public const TABLE = 'hc_symptoms';

	public function __construct(private IDBConnection $db) {
	}

	private static function row(array $r): array {
		return ['id' => (int)$r['id'], 'day' => (string)$r['day'], 'region' => (string)$r['region'], 'kind' => (string)$r['kind'],
			'severity' => (int)$r['severity'], 'note' => $r['note'] === null ? null : (string)$r['note']];
	}

	public function entries(string $uid, string $from, string $to): array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from(self::TABLE)->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))
			->andWhere($q->expr()->gte('day', $q->createNamedParameter($from)))->andWhere($q->expr()->lte('day', $q->createNamedParameter($to)))
			->orderBy('day', 'ASC')->addOrderBy('id', 'ASC');
		$res = $q->executeQuery();
		$out = array_map([self::class, 'row'], $res->fetchAll());
		$res->closeCursor();
		return $out;
	}

	/** every entry, for the export */
	public function all(string $uid): array {
		return $this->entries($uid, '0000-01-01', '9999-12-31');
	}

	public function find(string $uid, int $id): ?array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from(self::TABLE)->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->andWhere($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$res = $q->executeQuery();
		$r = $res->fetch();
		$res->closeCursor();
		return $r === false ? null : self::row($r);
	}

	private function findDayRegion(string $uid, string $day, string $region): ?array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from(self::TABLE)->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))
			->andWhere($q->expr()->eq('day', $q->createNamedParameter($day)))->andWhere($q->expr()->eq('region', $q->createNamedParameter($region)));
		$res = $q->executeQuery();
		$r = $res->fetch();
		$res->closeCursor();
		return $r === false ? null : self::row($r);
	}

	public function exists(string $uid, string $day, string $region): bool {
		return $this->findDayRegion($uid, $day, $region) !== null;
	}

	private function update(string $uid, int $id, array $c, int $now): void {
		$q = $this->db->getQueryBuilder();
		$q->update(self::TABLE)->set('kind', $q->createNamedParameter($c['kind']))->set('severity', $q->createNamedParameter($c['severity'], IQueryBuilder::PARAM_INT))
			->set('note', $q->createNamedParameter($c['note'], $c['note'] === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR))
			->set('updated_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->andWhere($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
	}

	public function upsert(string $uid, array $c, int $now): array {
		$old = $this->findDayRegion($uid, $c['day'], $c['region']);
		if ($old === null) {
			$q = $this->db->getQueryBuilder();
			$q->insert(self::TABLE)->values(['uid' => $q->createNamedParameter($uid), 'day' => $q->createNamedParameter($c['day']), 'region' => $q->createNamedParameter($c['region']),
				'kind' => $q->createNamedParameter($c['kind']), 'severity' => $q->createNamedParameter($c['severity'], IQueryBuilder::PARAM_INT),
				'note' => $q->createNamedParameter($c['note'], $c['note'] === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR),
				'created_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT), 'updated_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT)]);
			try {
				$q->executeStatement();
				return $this->findDayRegion($uid, $c['day'], $c['region']) ?? throw new \RuntimeException('symptom insert');
			} catch (DbException $e) {
				if ($e->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
					throw $e;
				}
				$old = $this->findDayRegion($uid, $c['day'], $c['region']); // two requests at the same time: the other one won, replace its entry
				if ($old === null) {
					throw $e;
				}
			}
		}
		$this->update($uid, $old['id'], $c, $now);
		return $this->findDayRegion($uid, $c['day'], $c['region']) ?? throw new \RuntimeException('symptom update');
	}

	public function delete(string $uid, int $id): bool {
		$q = $this->db->getQueryBuilder();
		return $q->delete(self::TABLE)->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->andWhere($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement() > 0;
	}

	public function createdSince(string $uid, int $ts): int {
		$q = $this->db->getQueryBuilder();
		$q->select($q->func()->count('*', 'n'))->from(self::TABLE)->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))
			->andWhere($q->expr()->gt('created_at', $q->createNamedParameter($ts, IQueryBuilder::PARAM_INT)));
		return (int)$q->executeQuery()->fetchOne();
	}

	public function updatedAt(string $uid): int {
		$q = $this->db->getQueryBuilder();
		$q->select($q->func()->max('updated_at'))->from(self::TABLE)->where($q->expr()->eq('uid', $q->createNamedParameter($uid)));
		return (int)$q->executeQuery()->fetchOne();
	}

	public function deleteAll(string $uid): int {
		$q = $this->db->getQueryBuilder();
		return $q->delete(self::TABLE)->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->executeStatement();
	}
}
