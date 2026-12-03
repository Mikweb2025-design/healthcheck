<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Cron;

use OCA\HealthCheck\AppInfo\Application;
use OCA\HealthCheck\Service\AndroidStatus;
use OCA\HealthCheck\Service\Notify;
use OCA\HealthCheck\Service\Settings;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/**
 * Hourly. A paired Android phone that has not pushed for longer than the user's limit (default 48 hours) gets one
 * notification (once per silent period, dismissed again when data arrives).
 */
class AndroidStaleJob extends TimedJob {
	public function __construct(ITimeFactory $time, private Settings $settings, private AndroidStatus $android, private Notify $notify, private LoggerInterface $logger) {
		parent::__construct($time);
		$this->setInterval(3600);
		$this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
	}

	protected function run($argument): void {
		foreach ($this->settings->activeUsers() as $uid) {
			try {
				$s = $this->android->status($uid);
				$marker = (string)($s['lastAt'] ?? 0);
				$notified = $this->settings->get($uid, 'android_stale_notified');
				if ($s['stale'] && $s['notify'] && $notified !== $marker) {
					$this->notify->send($uid, 'android_stale', ['hours' => (string)$s['hoursSince'], 'limit' => (string)$s['staleHours']], 'android', '#more');
					$this->settings->set($uid, 'android_stale_notified', $marker);
				} elseif (!$s['stale'] && $notified !== '') {
					$this->notify->dismiss($uid, 'android');
					$this->settings->del($uid, 'android_stale_notified');
				}
			} catch (\Throwable $e) {
				$this->logger->warning('Health Check Android stale check failed: ' . $e->getMessage(), ['app' => Application::APP_ID]);
			}
		}
	}
}
