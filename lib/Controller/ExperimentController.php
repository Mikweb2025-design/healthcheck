<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Controller;

use OCA\HealthCheck\AppInfo\Application;
use OCA\HealthCheck\Service\ExperimentService;
use OCA\HealthCheck\Service\Settings;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * JSON API of the coin trial. Always the logged-in user's own trial: the user id comes from the session. Changes are POST or
 * DELETE and need the CSRF token.
 */
class ExperimentController extends Controller {
	public function __construct(IRequest $request, private IUserSession $session, private Settings $settings, private ExperimentService $trial, private LoggerInterface $logger) {
		parent::__construct(Application::APP_ID, $request);
	}

	/** @param callable(string):(array|false|null) $fn null = invalid, false = conflict */
	private function run(callable $fn): JSONResponse {
		try {
			$u = $this->session->getUser();
			if ($u === null) {
				return new JSONResponse(['error' => 'unauthorized'], Http::STATUS_UNAUTHORIZED);
			}
			if (!$this->settings->userAllowed($u->getUID())) {
				return new JSONResponse(['error' => 'forbidden'], Http::STATUS_FORBIDDEN);
			}
			$r = $fn($u->getUID());
			if ($r === null) {
				return new JSONResponse(['error' => 'invalid'], Http::STATUS_BAD_REQUEST);
			}
			return $r === false ? new JSONResponse(['error' => 'running'], Http::STATUS_CONFLICT) : new JSONResponse($r);
		} catch (\Throwable $e) {
			$this->logger->error('Health Check coin trial: ' . get_class($e), ['app' => Application::APP_ID]); // class only: no message, no data
			return new JSONResponse(['error' => 'server_error'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	#[NoAdminRequired]
	public function get(): JSONResponse {
		return $this->run(fn (string $uid) => $this->trial->overview($uid));
	}

	#[NoAdminRequired]
	public function start(): JSONResponse {
		$p = $this->request->getParams();
		return $this->run(fn (string $uid) => $this->trial->start($uid, $p['lever'] ?? null, $p['label'] ?? '', $p['outcome'] ?? null, $p['days'] ?? null));
	}

	#[NoAdminRequired]
	public function mark(): JSONResponse {
		$p = $this->request->getParams();
		return $this->run(fn (string $uid) => $this->trial->mark($uid, $p['day'] ?? null, (bool)($p['followed'] ?? true)));
	}

	#[NoAdminRequired]
	public function open(): JSONResponse {
		return $this->run(fn (string $uid) => $this->trial->open($uid));
	}

	#[NoAdminRequired]
	public function cancel(): JSONResponse {
		return $this->run(fn (string $uid) => $this->trial->cancel($uid));
	}
}
