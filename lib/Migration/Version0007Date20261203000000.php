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
 * 0.7.0: Habit Lab. One row per day and lifestyle tag the person logged (alcohol, late caffeine, ...); the tag is a preset
 * id or the person's own short label. Existing tables stay untouched.
 */
class Version0007Date20261203000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('hc_habit')) {
			return null;
		}
		$t = $schema->createTable('hc_habit');
		$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 20]);
		$t->setPrimaryKey(['id']);
		$t->addColumn('uid', Types::STRING, ['notnull' => true, 'length' => 64]);
		$t->addColumn('day', Types::STRING, ['notnull' => true, 'length' => 10]);
		$t->addColumn('tag', Types::STRING, ['notnull' => true, 'length' => 40]);
		$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'length' => 20]);
		$t->addUniqueIndex(['uid', 'day', 'tag'], 'hc_habit_uid_day_tag');
		$t->addIndex(['uid', 'day'], 'hc_habit_uid_day');
		return $schema;
	}
}
