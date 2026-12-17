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
 * Emergency pass: one row per user (hc_emerg: the fields as JSON, the sha256 of the link token, expiry, notification setting, counters) and a
 * short access log (hc_emerg_log: time and coarse device class only). Existing tables stay untouched; running it twice does nothing.
 */
class Version0012Date20261217000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$changed = false;
		if (!$schema->hasTable('hc_emerg')) {
			$t = $schema->createTable('hc_emerg');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 20]);
			$t->setPrimaryKey(['id']);
			$t->addColumn('uid', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('data', Types::TEXT, ['notnull' => false]);
			$t->addColumn('token_hash', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('token_at', Types::BIGINT, ['notnull' => false, 'length' => 20]);
			$t->addColumn('expires_at', Types::BIGINT, ['notnull' => false, 'length' => 20]);
			$t->addColumn('revoked_at', Types::BIGINT, ['notnull' => false, 'length' => 20]);
			$t->addColumn('notify', Types::SMALLINT, ['notnull' => true, 'default' => 1]);
			$t->addColumn('last_notified', Types::BIGINT, ['notnull' => false, 'length' => 20]);
			$t->addColumn('open_count', Types::BIGINT, ['notnull' => true, 'default' => 0, 'length' => 20]);
			$t->addColumn('last_open', Types::BIGINT, ['notnull' => false, 'length' => 20]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'length' => 20]);
			$t->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'length' => 20]);
			$t->addUniqueIndex(['uid'], 'hc_emerg_uid');
			$t->addIndex(['token_hash'], 'hc_emerg_tok');
			$changed = true;
		}
		if (!$schema->hasTable('hc_emerg_log')) {
			$t = $schema->createTable('hc_emerg_log');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 20]);
			$t->setPrimaryKey(['id']);
			$t->addColumn('uid', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('at', Types::BIGINT, ['notnull' => true, 'length' => 20]);
			$t->addColumn('device', Types::STRING, ['notnull' => true, 'length' => 12, 'default' => 'unknown']);
			$t->addIndex(['uid', 'at'], 'hc_emerg_log_uid_at');
			$changed = true;
		}
		return $changed ? $schema : null;
	}
}
