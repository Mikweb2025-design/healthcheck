<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** Database access for medications and supplements. Every query is filtered by the user id, also the ones by item id. */
class MedsStore {
	public function __construct(private IDBConnection $db) {
	}

	private static function item(array $r): array {
		return [
			'id' => (int)$r['id'], 'name' => (string)$r['name'], 'kind' => (string)$r['kind'], 'dose' => $r['dose'] === null ? null : (float)$r['dose'], 'unit' => (string)$r['unit'],
			'sched' => (string)$r['sched'], 'times' => $r['times'] === '' ? [] : explode(',', (string)$r['times']),
			'weekdays' => $r['weekdays'] === '' ? [] : array_map('intval', explode(',', (string)$r['weekdays'])),
			'startDay' => (string)$r['start_day'], 'endDay' => $r['end_day'] === null ? null : (string)$r['end_day'], 'schedFrom' => (string)$r['sched_from'],
			'notes' => $r['notes'] === null ? null : (string)$r['notes'], 'color' => (string)$r['color'], 'icon' => (string)$r['icon'],
			'stock' => $r['stock'] === null ? null : (float)$r['stock'], 'perDose' => (float)$r['per_dose'], 'refillDays' => (int)$r['refill_days'],
			'remind' => (int)$r['remind'] === 1, 'refillAlert' => (int)$r['refill_alert'] === 1,
			'createdAt' => (int)$r['created_at'], 'updatedAt' => (int)$r['updated_at'],
		];
	}

	/** @return list<array> oldest first */
	public function items(string $uid): array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from('hc_med')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->orderBy('id', 'ASC');
		return array_map([self::class, 'item'], $q->executeQuery()->fetchAll());
	}

	public function find(string $uid, int $id): ?array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from('hc_med')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->andWhere($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$r = $q->executeQuery()->fetch();
		return $r === false ? null : self::item($r);
	}

	public function count(string $uid): int {
		$q = $this->db->getQueryBuilder();
		$q->select($q->func()->count('*', 'n'))->from('hc_med')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)));
		return (int)$q->executeQuery()->fetchOne();
	}

	private function bind(IQueryBuilder $q, array $c): array {
		$str = fn ($v) => $q->createNamedParameter($v, $v === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR);
		$flt = fn (?float $v) => $q->createNamedParameter($v === null ? null : (string)$v, $v === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR);
		return [
			'name' => $str($c['name']), 'kind' => $str($c['kind']), 'dose' => $flt($c['dose']), 'unit' => $str($c['unit']), 'sched' => $str($c['sched']),
			'times' => $str(implode(',', $c['times'])), 'weekdays' => $str(implode(',', $c['weekdays'])), 'start_day' => $str($c['startDay']), 'end_day' => $str($c['endDay']),
			'notes' => $str($c['notes']), 'color' => $str($c['color']), 'icon' => $str($c['icon']), 'stock' => $flt($c['stock']), 'per_dose' => $flt($c['perDose']),
			'refill_days' => $q->createNamedParameter($c['refillDays'], IQueryBuilder::PARAM_INT), 'remind' => $q->createNamedParameter($c['remind'] ? 1 : 0, IQueryBuilder::PARAM_INT),
			'refill_alert' => $q->createNamedParameter($c['refillAlert'] ? 1 : 0, IQueryBuilder::PARAM_INT),
		];
	}

	public function insert(string $uid, array $c, string $schedFrom, int $now): int {
		$q = $this->db->getQueryBuilder();
		$q->insert('hc_med')->values($this->bind($q, $c) + ['uid' => $q->createNamedParameter($uid), 'sched_from' => $q->createNamedParameter($schedFrom),
			'created_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT), 'updated_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT)])->executeStatement();
		return (int)$q->getLastInsertId();
	}

	public function update(string $uid, int $id, array $c, string $schedFrom, int $now): bool {
		$q = $this->db->getQueryBuilder();
		$q->update('hc_med');
		foreach ($this->bind($q, $c) + ['sched_from' => $q->createNamedParameter($schedFrom), 'updated_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT)] as $col => $param) {
			$q->set($col, $param);
		}
		$q->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->andWhere($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return $q->executeStatement() > 0;
	}

	public function setStock(string $uid, int $id, ?float $stock): void {
		$q = $this->db->getQueryBuilder();
		$q->update('hc_med')->set('stock', $q->createNamedParameter($stock === null ? null : (string)$stock, $stock === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR))
			->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->andWhere($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
	}

	public function delete(string $uid, int $id): bool {
		$q = $this->db->getQueryBuilder();
		$n = $q->delete('hc_med')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->andWhere($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
		$d = $this->db->getQueryBuilder();
		$d->delete('hc_med_log')->where($d->expr()->eq('uid', $d->createNamedParameter($uid)))->andWhere($d->expr()->eq('med_id', $d->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
		return $n > 0;
	}

	// ---- dose log -------------------------------------------------------------------------------------------------------

	private static function log(array $r): array {
		return ['status' => (string)$r['status'], 'at' => (int)$r['at'], 'snoozeUntil' => $r['snooze_until'] === null ? null : (int)$r['snooze_until']];
	}

	/** @return array<int,array<string,array<string,array>>> med id -> day -> slot -> log */
	public function logs(string $uid, string $from, string $to): array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from('hc_med_log')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))
			->andWhere($q->expr()->gte('day', $q->createNamedParameter($from)))->andWhere($q->expr()->lte('day', $q->createNamedParameter($to)))->orderBy('day', 'ASC')->addOrderBy('id', 'ASC');
		$out = [];
		foreach ($q->executeQuery()->fetchAll() as $r) {
			$out[(int)$r['med_id']][(string)$r['day']][(string)$r['slot']] = self::log($r);
		}
		return $out;
	}

	public function getLog(string $uid, int $medId, string $day, string $slot): ?array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from('hc_med_log')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->andWhere($q->expr()->eq('med_id', $q->createNamedParameter($medId, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('day', $q->createNamedParameter($day)))->andWhere($q->expr()->eq('slot', $q->createNamedParameter($slot)));
		$r = $q->executeQuery()->fetch();
		return $r === false ? null : self::log($r);
	}

	public function setLog(string $uid, int $medId, string $day, string $slot, string $status, int $now, ?int $snoozeUntil): void {
		if ($this->getLog($uid, $medId, $day, $slot) !== null) {
			$q = $this->db->getQueryBuilder();
			$q->update('hc_med_log')->set('status', $q->createNamedParameter($status))->set('at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
				->set('snooze_until', $q->createNamedParameter($snoozeUntil, $snoozeUntil === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT))
				->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->andWhere($q->expr()->eq('med_id', $q->createNamedParameter($medId, IQueryBuilder::PARAM_INT)))
				->andWhere($q->expr()->eq('day', $q->createNamedParameter($day)))->andWhere($q->expr()->eq('slot', $q->createNamedParameter($slot)))->executeStatement();
			return;
		}
		$q = $this->db->getQueryBuilder();
		$q->insert('hc_med_log')->values(['uid' => $q->createNamedParameter($uid), 'med_id' => $q->createNamedParameter($medId, IQueryBuilder::PARAM_INT), 'day' => $q->createNamedParameter($day),
			'slot' => $q->createNamedParameter($slot), 'status' => $q->createNamedParameter($status), 'at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			'snooze_until' => $q->createNamedParameter($snoozeUntil, $snoozeUntil === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT)])->executeStatement();
	}

	public function deleteLog(string $uid, int $medId, string $day, string $slot): bool {
		$q = $this->db->getQueryBuilder();
		return $q->delete('hc_med_log')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->andWhere($q->expr()->eq('med_id', $q->createNamedParameter($medId, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('day', $q->createNamedParameter($day)))->andWhere($q->expr()->eq('slot', $q->createNamedParameter($slot)))->executeStatement() > 0;
	}

	/** every dose log, for the export */
	public function allLogs(string $uid): array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from('hc_med_log')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->orderBy('day', 'ASC')->addOrderBy('slot', 'ASC');
		return array_map(fn ($r) => ['medId' => (int)$r['med_id'], 'day' => (string)$r['day'], 'slot' => (string)$r['slot']] + self::log($r), $q->executeQuery()->fetchAll());
	}

	public function deleteAll(string $uid): array {
		$out = [];
		foreach (['hc_med', 'hc_med_log'] as $t) {
			$q = $this->db->getQueryBuilder();
			$out[$t] = $q->delete($t)->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->executeStatement();
		}
		return $out;
	}
}
