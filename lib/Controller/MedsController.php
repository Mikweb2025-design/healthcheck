<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Controller;

use OCA\HealthCheck\AppInfo\Application;
use OCA\HealthCheck\Service\MedsService;
use OCA\HealthCheck\Service\Settings;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * JSON API for medications and supplements. Every endpoint works on the items of the logged-in user only (also for administrators):
 * the user id always comes from the session, never from the request, and an item id that belongs to someone else answers "not_found".
 */
class MedsController extends Controller {
	public function __construct(IRequest $request, private IUserSession $session, private Settings $settings, private MedsService $meds, private LoggerInterface $logger) {
		parent::__construct(Application::APP_ID, $request);
	}

	private function uid(): string {
		$u = $this->session->getUser();
		if ($u === null) {
			throw new \DomainException('unauthorized');
		}
		if (!$this->settings->userAllowed($u->getUID())) {
			throw new \DomainException('forbidden');
		}
		return $u->getUID();
	}

	private function run(callable $fn): JSONResponse {
		try {
			return new JSONResponse($fn($this->uid()));
		} catch (\DomainException $e) {
			return new JSONResponse(['error' => $e->getMessage()], match ($e->getMessage()) { 'unauthorized' => Http::STATUS_UNAUTHORIZED, 'forbidden' => Http::STATUS_FORBIDDEN, 'not_found' => Http::STATUS_NOT_FOUND, default => Http::STATUS_CONFLICT });
		} catch (\InvalidArgumentException $e) {
			return new JSONResponse(['error' => 'validation', 'fields' => [$e->getMessage()]], Http::STATUS_BAD_REQUEST);
		} catch (\Throwable $e) {
			$this->logger->error('Health Check meds: ' . $e->getMessage(), ['app' => Application::APP_ID, 'exception' => $e]);
			return new JSONResponse(['error' => 'server_error'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	#[NoAdminRequired]
	public function overview(): JSONResponse {
		return $this->run(fn ($uid) => $this->meds->overview($uid));
	}

	#[NoAdminRequired]
	public function create(): JSONResponse {
		return $this->run(fn ($uid) => $this->meds->save($uid, null, $this->request->getParams()));
	}

	#[NoAdminRequired]
	public function update(int $id): JSONResponse {
		return $this->run(fn ($uid) => $this->meds->save($uid, $id, $this->request->getParams()));
	}

	#[NoAdminRequired]
	public function delete(int $id): JSONResponse {
		return $this->run(fn ($uid) => $this->meds->delete($uid, $id));
	}

	#[NoAdminRequired]
	public function stock(int $id): JSONResponse {
		return $this->run(fn ($uid) => $this->meds->setStock($uid, $id, $this->request->getParam('stock')));
	}

	#[NoAdminRequired]
	public function log(int $id): JSONResponse {
		return $this->run(fn ($uid) => $this->meds->log($uid, $id, $this->request->getParams()));
	}

	#[NoAdminRequired]
	public function undo(int $id): JSONResponse {
		return $this->run(fn ($uid) => $this->meds->undo($uid, $id, $this->request->getParams()));
	}

	#[NoAdminRequired]
	public function impact(int $id): JSONResponse {
		return $this->run(fn ($uid) => $this->meds->impact($uid, $id));
	}

	#[NoAdminRequired]
	public function settings(): JSONResponse {
		return $this->run(function ($uid) {
			$bad = $this->meds->setPrefs($uid, $this->request->getParams());
			if ($bad !== []) {
				throw new \InvalidArgumentException($bad[0]);
			}
			return $this->meds->overview($uid);
		});
	}
}
