<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 0.5.0: blood pressure and blood glucose (daily aggregates on hc_day plus every single measurement in hc_measure),
 * the sleep hypnogram of a night (hc_day.sleep_seg, compact JSON) and time spent in bed, and read-only share links
 * (hc_share, token stored only as a hash) with their access log (hc_share_log). Existing rows stay untouched: all new
 * columns are nullable.
 */
class Version0006Date20261129000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$day = $schema->getTable('hc_day');
		foreach (['bp_sys', 'bp_dia', 'glucose_avg', 'glucose_min', 'glucose_max'] as $c) {
			if (!$day->hasColumn($c)) {
				$day->addColumn($c, Types::FLOAT, ['notnull' => false]);
			}
		}
		foreach (['bp_n', 'sleep_inbed'] as $c) {
			if (!$day->hasColumn($c)) {
				$day->addColumn($c, Types::INTEGER, ['notnull' => false]);
			}
		}
		if (!$day->hasColumn('sleep_seg')) {
			$day->addColumn('sleep_seg', Types::TEXT, ['notnull' => false]);
		}

		if (!$schema->hasTable('hc_measure')) {
			$t = $schema->createTable('hc_measure');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 20]);
			$t->setPrimaryKey(['id']);
			$t->addColumn('uid', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('mkey', Types::STRING, ['notnull' => true, 'length' => 40]);
			$t->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('day', Types::STRING, ['notnull' => true, 'length' => 10]);
			$t->addColumn('ts', Types::BIGINT, ['notnull' => true, 'length' => 20]);
			$t->addColumn('sys', Types::FLOAT, ['notnull' => false]);
			$t->addColumn('dia', Types::FLOAT, ['notnull' => false]);
			$t->addColumn('pulse', Types::FLOAT, ['notnull' => false]);
			$t->addColumn('value', Types::FLOAT, ['notnull' => false]);
			$t->addColumn('context', Types::STRING, ['notnull' => false, 'length' => 16]);
			$t->addColumn('source', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('manual', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'length' => 20]);
			$t->addUniqueIndex(['uid', 'mkey'], 'hc_meas_uid_key');
			$t->addIndex(['uid', 'kind', 'day'], 'hc_meas_uid_kind_day');
		}

		if (!$schema->hasTable('hc_share')) {
			$t = $schema->createTable('hc_share');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 20]);
			$t->setPrimaryKey(['id']);
			$t->addColumn('uid', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('token_hash', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('label', Types::STRING, ['notnull' => false, 'length' => 80]);
			$t->addColumn('scopes', Types::STRING, ['notnull' => true, 'length' => 255]);
			$t->addColumn('lang', Types::STRING, ['notnull' => false, 'length' => 8]);
			$t->addColumn('days', Types::INTEGER, ['notnull' => true, 'default' => 30]);
			$t->addColumn('pw_hash', Types::STRING, ['notnull' => false, 'length' => 255]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'length' => 20]);
			$t->addColumn('expires_at', Types::BIGINT, ['notnull' => true, 'length' => 20]);
			$t->addColumn('revoked_at', Types::BIGINT, ['notnull' => false, 'length' => 20]);
			$t->addColumn('last_access', Types::BIGINT, ['notnull' => false, 'length' => 20]);
			$t->addColumn('access_count', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addUniqueIndex(['token_hash'], 'hc_share_token');
			$t->addIndex(['uid'], 'hc_share_uid');
		}

		if (!$schema->hasTable('hc_share_log')) {
			$t = $schema->createTable('hc_share_log');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 20]);
			$t->setPrimaryKey(['id']);
			$t->addColumn('share_id', Types::BIGINT, ['notnull' => true, 'length' => 20]);
			$t->addColumn('uid', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('at', Types::BIGINT, ['notnull' => true, 'length' => 20]);
			$t->addColumn('ok', Types::SMALLINT, ['notnull' => true, 'default' => 1]);
			$t->addIndex(['share_id', 'at'], 'hc_slog_share_at');
			$t->addIndex(['uid'], 'hc_slog_uid');
		}
		return $schema;
	}
}
