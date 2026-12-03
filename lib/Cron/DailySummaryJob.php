<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Cron;

use OCA\HealthCheck\AppInfo\Application;
use OCA\HealthCheck\Domain\DailyHook;
use OCA\HealthCheck\Service\LabService;
use OCA\HealthCheck\Service\Outbound;
use OCA\HealthCheck\Service\Settings;
use OCA\HealthCheck\Service\Store;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/** Hourly. Users who switched it on get their daily summary (readiness, sleep score, radar level, steps; no files, no raw data) sent to their signed webhook once a day. */
class DailySummaryJob extends TimedJob {
	public function __construct(private ITimeFactory $clock, private Settings $settings, private Store $store, private LabService $lab, private Outbound $outbound, private LoggerInterface $logger) {
		parent::__construct($clock);
		$this->setInterval(3600);
		$this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
	}

	protected function run($argument): void {
		if (!$this->settings->adminBool('allow_webhooks')) {
			return;
		}
		foreach ($this->settings->activeUsers() as $uid) {
			try {
				if ($this->settings->get($uid, 'webhook_daily') !== '1' || $this->settings->get($uid, 'webhook_url') === '') {
					continue;
				}
				$local = (new \DateTimeImmutable('@' . $this->clock->getTime()))->setTimezone(new \DateTimeZone($this->settings->tz($uid)));
				$hour = DailyHook::hour($this->settings->get($uid, 'webhook_daily_hour', (string)DailyHook::DEFAULT_HOUR)) ?? DailyHook::DEFAULT_HOUR;
				if (!DailyHook::due($local, $this->settings->get($uid, 'webhook_daily_last') ?: null, $hour, $this->store->lastDataDay($uid))) {
					continue;
				}
				$r = $this->outbound->webhook($uid, 'daily', $this->lab->daily($uid));
				$this->settings->set($uid, 'webhook_daily_last', $local->format('Y-m-d'));
				$this->settings->set($uid, 'webhook_daily_status', $r['ok'] ? 'ok' : (string)($r['error'] ?? 'http_' . $r['status']));
			} catch (\Throwable $e) {
				$this->logger->warning('Health Check daily summary failed for a user: ' . $e->getMessage(), ['app' => Application::APP_ID]);
			}
		}
	}
}
