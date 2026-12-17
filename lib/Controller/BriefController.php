<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Controller;

use OCA\HealthCheck\AppInfo\Application;
use OCA\HealthCheck\Service\BriefService;
use OCA\HealthCheck\Service\Settings;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * JSON API of the visit brief. Every endpoint works on the data of the logged-in user only (also for administrators): the user id always comes
 * from the session, never from the request. Nothing from the request body is ever logged (only the class name of an unexpected error).
 */
class BriefController extends Controller {
	public function __construct(IRequest $request, private IUserSession $session, private Settings $settings, private BriefService $brief, private LoggerInterface $logger) {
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
			$this->logger->error('Health Check visit brief: ' . get_class($e), ['app' => Application::APP_ID]); // class only: no message, no data
			return new JSONResponse(['error' => 'server_error'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/** the brief; ?since=YYYY-MM-DD only for this answer; ?brief=0 answers the settings only (the card on "Today") */
	#[NoAdminRequired]
	public function get(?string $since = null, ?string $brief = null): JSONResponse {
		return $this->run(fn ($uid) => $this->brief->get($uid, $since === '' ? null : $since, $brief !== '0'));
	}

	#[NoAdminRequired]
	public function save(): JSONResponse {
		$p = $this->request->getParams();
		return $this->run(fn ($uid) => $this->brief->saveSettings($uid, array_intersect_key($p, array_flip(['lastVisit', 'nextVisit', 'reason', 'sources']))));
	}

	#[NoAdminRequired]
	public function addQuestion(): JSONResponse {
		$p = $this->request->getParams();
		return $this->run(fn ($uid) => $this->brief->addQuestion($uid, $p['text'] ?? null));
	}

	#[NoAdminRequired]
	public function updateQuestion(int $idx): JSONResponse {
		$p = $this->request->getParams();
		return $this->run(fn ($uid) => $this->brief->updateQuestion($uid, $idx, array_intersect_key($p, array_flip(['text', 'asked']))));
	}

	#[NoAdminRequired]
	public function deleteQuestion(int $idx): JSONResponse {
		return $this->run(fn ($uid) => $this->brief->deleteQuestion($uid, $idx));
	}

	#[NoAdminRequired]
	public function notes(): JSONResponse {
		$p = $this->request->getParams();
		return $this->run(fn ($uid) => $this->brief->saveNotes($uid, $p['notes'] ?? null));
	}
}
