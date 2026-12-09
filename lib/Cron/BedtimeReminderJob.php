<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Cron;

use OCA\HealthCheck\AppInfo\Application;
use OCA\HealthCheck\Domain\BedtimeReminder;
use OCA\HealthCheck\Service\LabService;
use OCA\HealthCheck\Service\Notify;
use OCA\HealthCheck\Service\Settings;
use OCA\HealthCheck\Service\Store;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/**
 * Every 15 minutes. People who switched on the evening reminder (Sleep Coach) get one notification per night at their wind-down time
 * (their own time zone) with tonight's bedtime window. Snoozed or switched off in the app at any time; never repeated for the same night.
 */
class BedtimeReminderJob extends TimedJob {
	public function __construct(private ITimeFactory $clock, private Settings $settings, private Store $store, private LabService $lab, private Notify $notify, private LoggerInterface $logger) {
		parent::__construct($clock);
		$this->setInterval(900);
		$this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
	}

	protected function run($argument): void {
		foreach ($this->settings->activeUsers() as $uid) {
			try {
				if ($this->settings->get($uid, 'bedtime_remind') !== '1') {
					continue;
				}
				$local = (new \DateTimeImmutable('@' . $this->clock->getTime()))->setTimezone(new \DateTimeZone($this->settings->tz($uid)));
				$last = $this->store->lastDataDay($uid);
				if ($last === null || $last < $local->modify('-3 days')->format('Y-m-d')) {
					continue; // no recent data: the suggestion would be a guess
				}
				$snooze = (int)$this->settings->get($uid, 'bedtime_snooze_until', '0');
				$lastKey = $this->settings->get($uid, 'bedtime_last') ?: null;
				// cheap pre-check without the Sleep Coach computation
				if ($snooze > $local->getTimestamp()) {
					continue;
				}
				$t = $this->lab->tonight($uid);
				$wd = $t['windDown'] ?? null;
				if (!BedtimeReminder::due($local, $wd, $lastKey, $snooze)) {
					continue;
				}
				$this->notify->send($uid, 'bedtime', ['from' => $t['windowFrom'], 'to' => $t['windowTo']], 'bedtime', '#lab');
				$this->settings->set($uid, 'bedtime_last', BedtimeReminder::nightKey($local, (int)BedtimeReminder::minutes($wd)));
			} catch (\Throwable $e) {
				$this->logger->warning('Health Check bedtime reminder failed for a user: ' . $e->getMessage(), ['app' => Application::APP_ID]);
			}
		}
	}
}
