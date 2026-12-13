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
 * Body map: one row per user, day and body region (hc_symptoms). Existing tables stay untouched.
 */
class Version0011Date20261213000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('hc_symptoms')) {
			return null;
		}
		$t = $schema->createTable('hc_symptoms');
		$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 20]);
		$t->setPrimaryKey(['id']);
		$t->addColumn('uid', Types::STRING, ['notnull' => true, 'length' => 64]);
		$t->addColumn('day', Types::STRING, ['notnull' => true, 'length' => 10]);
		$t->addColumn('region', Types::STRING, ['notnull' => true, 'length' => 16]);
		$t->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 8, 'default' => 'pain']);
		$t->addColumn('severity', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
		$t->addColumn('note', Types::STRING, ['notnull' => false, 'length' => 200]);
		$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'length' => 20]);
		$t->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'length' => 20]);
		$t->addUniqueIndex(['uid', 'day', 'region'], 'hc_sym_uid_day_reg');
		$t->addIndex(['uid', 'day'], 'hc_sym_uid_day');
		return $schema;
	}
}
