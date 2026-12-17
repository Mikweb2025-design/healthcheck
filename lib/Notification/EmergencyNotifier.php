<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Notification;

use OCA\HealthCheck\AppInfo\Application;
use OCA\HealthCheck\Domain\EmergencyMessages;
use OCP\IURLGenerator;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

/** Renders "Your emergency pass was opened" (the other notifications of the app are rendered by Notifier and MedsNotifier). */
class EmergencyNotifier implements INotifier {
	public function __construct(private IURLGenerator $urls) {
	}

	public function getID(): string {
		return Application::APP_ID . '_emergency';
	}

	public function getName(): string {
		return 'Health Check';
	}

	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== Application::APP_ID) {
			throw new UnknownNotificationException();
		}
		$t = EmergencyMessages::notification($notification->getSubject(), strtolower(substr($languageCode, 0, 2)));
		if ($t === null) {
			throw new UnknownNotificationException();
		}
		$notification->setParsedSubject($t[0]);
		$notification->setParsedMessage($t[1]);
		$notification->setIcon($this->urls->getAbsoluteURL($this->urls->imagePath(Application::APP_ID, 'app-dark.svg')));
		return $notification;
	}
}
