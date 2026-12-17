<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Controller;

use OCA\HealthCheck\AppInfo\Application;
use OCA\HealthCheck\Service\PreventService;
use OCA\HealthCheck\Service\Settings;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * JSON API of the check-ups and vaccinations planner. Every endpoint works on the entries of the logged-in user only (also for administrators):
 * the user id always comes from the session, never from the request, and an id of someone else answers "not_found". Nothing from the request
 * body is ever logged.
 */
class PreventController extends Controller {
	public function __construct(IRequest $request, private IUserSession $session, private Settings $settings, private PreventService $prevent, private LoggerInterface $logger) {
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
				'unauthorized' => Http::STATUS_UNAUTHORIZED, 'forbidden' => Http::STATUS_FORBIDDEN, 'not_found' => Http::STATUS_NOT_FOUND, default => Http::STATUS_CONFLICT,
			});
		} catch (\InvalidArgumentException $e) {
			return new JSONResponse(['error' => 'validation', 'fields' => [$e->getMessage()]], Http::STATUS_BAD_REQUEST);
		} catch (\Throwable $e) {
			$this->logger->error('Health Check prevention: ' . get_class($e), ['app' => Application::APP_ID]); // class only: no message, no data
			return new JSONResponse(['error' => 'server_error'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	#[NoAdminRequired]
	public function state(): JSONResponse {
		return $this->run(fn ($uid) => $this->prevent->state($uid));
	}

	#[NoAdminRequired]
	public function create(): JSONResponse {
		return $this->run(fn ($uid) => $this->prevent->create($uid, $this->request->getParams()));
	}

	#[NoAdminRequired]
	public function update(int $id): JSONResponse {
		return $this->run(fn ($uid) => $this->prevent->update($uid, $id, $this->request->getParams()));
	}

	#[NoAdminRequired]
	public function delete(int $id): JSONResponse {
		return $this->run(fn ($uid) => $this->prevent->delete($uid, $id));
	}

	#[NoAdminRequired]
	public function done(int $id): JSONResponse {
		return $this->run(fn ($uid) => $this->prevent->markDone($uid, $id, $this->request->getParam('date'), $this->request->getParam('note')));
	}

	#[NoAdminRequired]
	public function removeDone(int $id, string $date): JSONResponse {
		return $this->run(fn ($uid) => $this->prevent->removeDone($uid, $id, $date));
	}

	#[NoAdminRequired]
	public function settings(): JSONResponse {
		return $this->run(function ($uid) {
			$bad = $this->prevent->setSettings($uid, $this->request->getParams());
			if ($bad !== []) {
				throw new \InvalidArgumentException($bad[0]);
			}
			return $this->prevent->state($uid);
		});
	}
}
