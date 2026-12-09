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
 * 0.8.0: lab results. One report per test date (hc_lab_report) with one row per analyte (hc_lab_result, value in the canonical unit
 * of the analyte). Existing tables stay untouched.
 */
class Version0008Date20261209000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$changed = false;
		if (!$schema->hasTable('hc_lab_report')) {
			$t = $schema->createTable('hc_lab_report');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 20]);
			$t->setPrimaryKey(['id']);
			$t->addColumn('uid', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('day', Types::STRING, ['notnull' => true, 'length' => 10]);
			$t->addColumn('lab', Types::STRING, ['notnull' => false, 'length' => 80]);
			$t->addColumn('note', Types::STRING, ['notnull' => false, 'length' => 500]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'length' => 20]);
			$t->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'length' => 20]);
			$t->addIndex(['uid', 'day'], 'hc_labrep_uid_day');
			$changed = true;
		}
		if (!$schema->hasTable('hc_lab_result')) {
			$t = $schema->createTable('hc_lab_result');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 20]);
			$t->setPrimaryKey(['id']);
			$t->addColumn('uid', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('report_id', Types::BIGINT, ['notnull' => true, 'length' => 20]);
			$t->addColumn('day', Types::STRING, ['notnull' => true, 'length' => 10]);
			$t->addColumn('analyte', Types::STRING, ['notnull' => true, 'length' => 40]);
			$t->addColumn('value', Types::FLOAT, ['notnull' => true]);
			$t->addColumn('unit', Types::STRING, ['notnull' => true, 'length' => 20, 'default' => '']);
			$t->addColumn('ref_low', Types::FLOAT, ['notnull' => false]);
			$t->addColumn('ref_high', Types::FLOAT, ['notnull' => false]);
			$t->addUniqueIndex(['report_id', 'analyte'], 'hc_labres_rep_an');
			$t->addIndex(['uid', 'analyte', 'day'], 'hc_labres_uid_an_day');
			$changed = true;
		}
		return $changed ? $schema : null;
	}
}
