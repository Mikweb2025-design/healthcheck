<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Listener;

use OCA\HealthCheck\Service\EmergencyStore;
use OCA\HealthCheck\Domain\VisitBrief;
use OCA\HealthCheck\Service\MedsStore;
use OCA\HealthCheck\Service\PreventStore;
use OCA\HealthCheck\Service\Settings;
use OCA\HealthCheck\Service\Store;
use OCA\HealthCheck\Service\SymptomsStore;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserDeletedEvent;

/** @template-implements IEventListener<UserDeletedEvent> */
class UserDeletedListener implements IEventListener {
	public function __construct(private Store $store, private MedsStore $meds, private SymptomsStore $symptoms, private EmergencyStore $emergency, private PreventStore $prevent, private Settings $settings) {
	}

	public function handle(Event $event): void {
		if ($event instanceof UserDeletedEvent) {
			$this->store->deleteAll($event->getUser()->getUID());
			$this->meds->deleteAll($event->getUser()->getUID());
			$this->symptoms->deleteAll($event->getUser()->getUID());
			$this->emergency->deleteAll($event->getUser()->getUID());
			$this->prevent->deleteAll($event->getUser()->getUID());
			$this->settings->del($event->getUser()->getUID(), VisitBrief::KEY); // visit brief: dates, reason, questions, notes
		}
	}
}
