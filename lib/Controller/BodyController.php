<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Controller;

use OCA\HealthCheck\AppInfo\Application;
use OCA\HealthCheck\Service\Settings;
use OCA\HealthCheck\Service\SymptomsService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * JSON API of the body map. Every endpoint works on the entries of the logged-in user only (also for administrators): the user id always
 * comes from the session, never from the request. An id of someone else answers 404. Nothing from the request body is ever logged.
 */
class BodyController extends Controller {
	public function __construct(IRequest $request, private IUserSession $session, private Settings $settings, private SymptomsService $body, private LoggerInterface $logger) {
		parent::__construct(Application::APP_ID, $request);
	}

	private function run(callable $fn): JSONResponse {
		try {
			$u = $this->session->getUser();
			if ($u === null) {
				throw new \DomainException('unauthorized');
			}
			if (!$this->settings->userAllowed($u->getUID())) {
				throw new \DomainException('forbidden');
			}
			return new JSONResponse($fn($u->getUID()));
		} catch (\DomainException $e) {
			return new JSONResponse(['error' => $e->getMessage()], match ($e->getMessage()) {
				'unauthorized' => Http::STATUS_UNAUTHORIZED, 'forbidden' => Http::STATUS_FORBIDDEN, 'not_found' => Http::STATUS_NOT_FOUND, 'limit' => Http::STATUS_TOO_MANY_REQUESTS,
				default => Http::STATUS_BAD_REQUEST,
			});
		} catch (\InvalidArgumentException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		} catch (\Throwable $e) {
			$this->logger->error('Health Check body map: ' . get_class($e), ['app' => Application::APP_ID]); // class only: no message, no data
			return new JSONResponse(['error' => 'server_error'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	#[NoAdminRequired]
	public function overview(?string $days = null): JSONResponse {
		return $this->run(fn ($uid) => $this->body->overview($uid, $days));
	}

	#[NoAdminRequired]
	public function save(): JSONResponse {
		$p = $this->request->getParams();
		return $this->run(fn ($uid) => $this->body->save($uid, ['day' => $p['day'] ?? null, 'region' => $p['region'] ?? null, 'kind' => $p['kind'] ?? 'pain', 'severity' => $p['severity'] ?? null, 'note' => $p['note'] ?? null]));
	}

	#[NoAdminRequired]
	public function delete(int $id): JSONResponse {
		return $this->run(fn ($uid) => $this->body->delete($uid, $id));
	}

	#[NoAdminRequired]
	public function film(?string $days = null): JSONResponse {
		return $this->run(fn ($uid) => $this->body->film($uid, $days));
	}

	#[NoAdminRequired]
	public function report(?string $days = null): JSONResponse {
		return $this->run(fn ($uid) => $this->body->report($uid, $days));
	}
}
