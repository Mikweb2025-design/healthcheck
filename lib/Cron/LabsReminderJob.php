<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Cron;

use OCA\HealthCheck\AppInfo\Application;
use OCA\HealthCheck\Service\LabResultsService;
use OCA\HealthCheck\Service\Notify;
use OCA\HealthCheck\Service\Settings;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/** Every 6 hours. People who switched on lab reminders get one Nextcloud notification per due date (panels whose next test is due or overdue). */
class LabsReminderJob extends TimedJob {
	public function __construct(ITimeFactory $clock, private Settings $settings, private LabResultsService $labs, private Notify $notify, private LoggerInterface $logger) {
		parent::__construct($clock);
		$this->setInterval(6 * 3600);
		$this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
	}

	protected function run($argument): void {
		foreach ($this->settings->activeUsers() as $uid) {
			try {
				if ($this->settings->get($uid, 'labs_remind') !== '1') {
					continue;
				}
				$due = $this->labs->takeDueForNotification($uid);
				if ($due !== []) {
					$this->notify->send($uid, 'labs_due', ['panels' => implode(',', array_column($due, 'panel'))], 'labs_due', '#blood');
				}
			} catch (\Throwable $e) {
				$this->logger->warning('Health Check lab reminder failed for a user: ' . $e->getMessage(), ['app' => Application::APP_ID]);
			}
		}
	}
}
