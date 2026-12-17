<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Cron;

use OCA\HealthCheck\AppInfo\Application;
use OCA\HealthCheck\Service\Notify;
use OCA\HealthCheck\Service\PreventService;
use OCA\HealthCheck\Service\Settings;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/**
 * Every hour. People who switched on the reminders for check-ups and vaccinations get one Nextcloud notification when something is due within
 * their lead time or overdue: once per entry and due date, in the daytime only. The notification only says how many entries, never which.
 */
class PreventReminderJob extends TimedJob {
	public function __construct(ITimeFactory $clock, private Settings $settings, private PreventService $prevent, private Notify $notify, private LoggerInterface $logger) {
		parent::__construct($clock);
		$this->setInterval(3600);
	}

	protected function run($argument): void {
		foreach ($this->settings->activeUsers() as $uid) {
			try {
				foreach ($this->prevent->pendingNotifications($uid) as [$subject, $params, $object]) {
					$this->notify->send($uid, $subject, $params, $object, '#prevent');
				}
			} catch (\Throwable $e) {
				$this->logger->warning('Health Check prevention reminder failed for a user: ' . get_class($e), ['app' => Application::APP_ID]);
			}
		}
	}
}
