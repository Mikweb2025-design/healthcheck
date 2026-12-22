<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Controller;

use OCA\HealthCheck\AppInfo\Application;
use OCA\HealthCheck\Service\ClockService;
use OCA\HealthCheck\Service\Settings;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * JSON API of the body clock. Read only, and always the data of the logged-in user (also for administrators): the user id
 * comes from the session, never from the request. Nothing from a request is ever logged.
 */
class ClockController extends Controller {
	public function __construct(IRequest $request, private IUserSession $session, private Settings $settings, private ClockService $clock, private LoggerInterface $logger) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	public function get(): JSONResponse {
		try {
			$u = $this->session->getUser();
			if ($u === null) {
				return new JSONResponse(['error' => 'unauthorized'], Http::STATUS_UNAUTHORIZED);
			}
			if (!$this->settings->userAllowed($u->getUID())) {
				return new JSONResponse(['error' => 'forbidden'], Http::STATUS_FORBIDDEN);
			}
			return new JSONResponse($this->clock->overview($u->getUID()));
		} catch (\Throwable $e) {
			$this->logger->error('Health Check body clock: ' . get_class($e), ['app' => Application::APP_ID]); // class only: no message, no data
			return new JSONResponse(['error' => 'server_error'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}
}
