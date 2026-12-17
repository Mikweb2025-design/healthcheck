<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Notification;

use OCA\HealthCheck\AppInfo\Application;
use OCA\HealthCheck\Domain\Messages;
use OCA\HealthCheck\Domain\PreventMessages;
use OCP\IURLGenerator;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

/** Renders the reminder for check-ups and vaccinations (the other notifications of the app are rendered by Notifier, MedsNotifier and EmergencyNotifier). */
class PreventNotifier implements INotifier {
	public function __construct(private IURLGenerator $urls) {
	}

	public function getID(): string {
		return Application::APP_ID . '_prevent';
	}

	public function getName(): string {
		return 'Health Check';
	}

	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== Application::APP_ID) {
			throw new UnknownNotificationException();
		}
		$t = PreventMessages::notification($notification->getSubject(), $notification->getSubjectParameters(), Messages::lang($languageCode));
		if ($t === null) {
			throw new UnknownNotificationException();
		}
		$notification->setParsedSubject($t[0]);
		$notification->setParsedMessage($t[1]);
		$notification->setIcon($this->urls->getAbsoluteURL($this->urls->imagePath(Application::APP_ID, 'app-dark.svg')));
		return $notification;
	}
}
