<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Cron;

use OCA\HealthCheck\AppInfo\Application;
use OCA\HealthCheck\Service\EarlyWarningService;
use OCA\HealthCheck\Service\Settings;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/**
 * Every 30 minutes. People who switched on the Early Warning notification (and/or the webhook event) get ONE notification per episode
 * (not daily), never inside their quiet hours; the check itself is cheap for everybody else (no setting, no work).
 */
class EarlyWarningJob extends TimedJob {
	public function __construct(ITimeFactory $clock, private Settings $settings, private EarlyWarningService $warn, private LoggerInterface $logger) {
		parent::__construct($clock);
		$this->setInterval(1800);
		$this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
	}

	protected function run($argument): void {
		foreach ($this->settings->activeUsers() as $uid) {
			try {
				$this->warn->check($uid);
			} catch (\Throwable $e) {
				$this->logger->warning('Health Check early warning failed for a user: ' . $e->getMessage(), ['app' => Application::APP_ID]);
			}
		}
	}
}
