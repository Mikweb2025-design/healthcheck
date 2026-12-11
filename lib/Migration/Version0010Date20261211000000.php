<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Migration;

use Closure;
use OCA\HealthCheck\Cron\MedsReminderJob;
use OCP\BackgroundJob\IJobList;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 0.9.0: medications and supplements. One row per item (hc_med) and one row per logged dose (hc_med_log: taken, skipped or "later").
 * Existing tables stay untouched. The reminder job is registered here as well, so it also runs where info.xml does not list it.
 */
class Version0010Date20261211000000 extends SimpleMigrationStep {
	public function __construct(private IJobList $jobs) {
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$changed = false;
		if (!$schema->hasTable('hc_med')) {
			$t = $schema->createTable('hc_med');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 20]);
			$t->setPrimaryKey(['id']);
			$t->addColumn('uid', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 80]);
			$t->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 8, 'default' => 'med']);
			$t->addColumn('dose', Types::FLOAT, ['notnull' => false]);
			$t->addColumn('unit', Types::STRING, ['notnull' => true, 'length' => 12, 'default' => 'mg']);
			$t->addColumn('sched', Types::STRING, ['notnull' => true, 'length' => 8, 'default' => 'daily']);
			$t->addColumn('times', Types::STRING, ['notnull' => true, 'length' => 80, 'default' => '']);
			$t->addColumn('weekdays', Types::STRING, ['notnull' => true, 'length' => 14, 'default' => '']);
			$t->addColumn('start_day', Types::STRING, ['notnull' => true, 'length' => 10]);
			$t->addColumn('end_day', Types::STRING, ['notnull' => false, 'length' => 10]);
			$t->addColumn('sched_from', Types::STRING, ['notnull' => true, 'length' => 10]);
			$t->addColumn('notes', Types::STRING, ['notnull' => false, 'length' => 500]);
			$t->addColumn('color', Types::STRING, ['notnull' => true, 'length' => 7, 'default' => '#7c6cf2']);
			$t->addColumn('icon', Types::STRING, ['notnull' => true, 'length' => 12, 'default' => 'pill']);
			$t->addColumn('stock', Types::FLOAT, ['notnull' => false]);
			$t->addColumn('per_dose', Types::FLOAT, ['notnull' => true, 'default' => 1]);
			$t->addColumn('refill_days', Types::INTEGER, ['notnull' => true, 'default' => 7]);
			$t->addColumn('remind', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('refill_alert', Types::SMALLINT, ['notnull' => true, 'default' => 1]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'length' => 20]);
			$t->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'length' => 20]);
			$t->addIndex(['uid'], 'hc_med_uid');
			$changed = true;
		}
		if (!$schema->hasTable('hc_med_log')) {
			$t = $schema->createTable('hc_med_log');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 20]);
			$t->setPrimaryKey(['id']);
			$t->addColumn('uid', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('med_id', Types::BIGINT, ['notnull' => true, 'length' => 20]);
			$t->addColumn('day', Types::STRING, ['notnull' => true, 'length' => 10]);
			$t->addColumn('slot', Types::STRING, ['notnull' => true, 'length' => 8]);
			$t->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 8]);
			$t->addColumn('at', Types::BIGINT, ['notnull' => true, 'length' => 20]);
			$t->addColumn('snooze_until', Types::BIGINT, ['notnull' => false, 'length' => 20]);
			$t->addUniqueIndex(['med_id', 'day', 'slot'], 'hc_medlog_slot');
			$t->addIndex(['uid', 'day'], 'hc_medlog_uid_day');
			$changed = true;
		}
		return $changed ? $schema : null;
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		if (!$this->jobs->has(MedsReminderJob::class, null)) {
			$this->jobs->add(MedsReminderJob::class);
		}
	}
}
