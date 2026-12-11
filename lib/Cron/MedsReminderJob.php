<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Cron;

use OCA\HealthCheck\AppInfo\Application;
use OCA\HealthCheck\Service\MedsService;
use OCA\HealthCheck\Service\Notify;
use OCA\HealthCheck\Service\Settings;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/**
 * Every 5 minutes. People who switched on a reminder for a medication or supplement (per item) get one Nextcloud notification for the doses
 * that are due and one per item whose stock is running low. Never inside the quiet hours, never twice for the same dose.
 */
class MedsReminderJob extends TimedJob {
	public function __construct(ITimeFactory $clock, private Settings $settings, private MedsService $meds, private Notify $notify, private LoggerInterface $logger) {
		parent::__construct($clock);
		$this->setInterval(300);
		$this->setTimeSensitivity(IJob::TIME_SENSITIVE);
	}

	protected function run($argument): void {
		foreach ($this->settings->activeUsers() as $uid) {
			try {
				if ($this->settings->get($uid, 'meds_remind') !== '1') {
					continue;
				}
				foreach ($this->meds->pendingNotifications($uid) as [$subject, $params, $object]) {
					$this->notify->send($uid, $subject, $params, $object, '#meds');
				}
			} catch (\Throwable $e) {
				$this->logger->warning('Health Check medication reminder failed for a user: ' . $e->getMessage(), ['app' => Application::APP_ID]);
			}
		}
	}
}
