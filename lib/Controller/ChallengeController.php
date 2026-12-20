<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Controller;

use OCA\HealthCheck\AppInfo\Application;
use OCA\HealthCheck\Service\ChallengeService;
use OCA\HealthCheck\Service\Settings;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/** JSON API of the personal challenge. Always the logged-in user's own data. */
class ChallengeController extends Controller {
	public function __construct(IRequest $request, private IUserSession $session, private Settings $settings, private ChallengeService $challenge, private LoggerInterface $logger) {
		parent::__construct(Application::APP_ID, $request);
	}

	private function run(callable $fn): JSONResponse {
		try {
			$u = $this->session->getUser();
			if ($u === null) {
				return new JSONResponse(['error' => 'unauthorized'], Http::STATUS_UNAUTHORIZED);
			}
			if (!$this->settings->userAllowed($u->getUID())) {
				return new JSONResponse(['error' => 'forbidden'], Http::STATUS_FORBIDDEN);
			}
			return new JSONResponse($fn($u->getUID()));
		} catch (\Throwable $e) {
			$this->logger->error('Health Check challenge: ' . get_class($e), ['app' => Application::APP_ID]);
			return new JSONResponse(['error' => 'server_error'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	#[NoAdminRequired]
	public function get(): JSONResponse {
		return $this->run(fn (string $uid) => $this->challenge->overview($uid));
	}

	#[NoAdminRequired]
	public function save(): JSONResponse {
		$p = $this->request->getParams();
		$r = $this->challenge->save($this->session->getUser()?->getUID() ?? '', (string)($p['metric'] ?? ''), $p['target'] ?? null, $p['days'] ?? null);
		return $r === null
			? new JSONResponse(['error' => 'invalid'], Http::STATUS_BAD_REQUEST)
			: new JSONResponse($r);
	}

	#[NoAdminRequired]
	public function clear(): JSONResponse {
		return $this->run(fn (string $uid) => $this->challenge->clear($uid));
	}
}
