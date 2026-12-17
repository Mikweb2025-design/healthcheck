<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Controller;

use OCA\HealthCheck\AppInfo\Application;
use OCA\HealthCheck\Domain\EmergencyPage;
use OCA\HealthCheck\Http\EmergencyPageResponse;
use OCA\HealthCheck\Service\EmergencyService;
use OCA\HealthCheck\Service\Settings;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * Emergency pass. The JSON API works on the pass of the logged-in user only (also for administrators): the user id always comes from
 * the session, never from the request, and there is no id in any route. The public page /e/{token} needs no login; it is authenticated by
 * the link token alone. Unknown, malformed, revoked and expired tokens give the same 404 and count for the brute force protection;
 * requests are rate limited. Nothing from a request body or a visit is ever logged.
 */
class EmergencyController extends Controller {
	public function __construct(
		IRequest $request,
		private IUserSession $session,
		private Settings $settings,
		private EmergencyService $pass,
		private IURLGenerator $urls,
		private LoggerInterface $logger,
	) {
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
			$r = new JSONResponse($fn($u->getUID()));
			$r->addHeader('Cache-Control', 'no-store');
			return $r;
		} catch (\DomainException $e) {
			return new JSONResponse(['error' => $e->getMessage()], match ($e->getMessage()) {
				'unauthorized' => Http::STATUS_UNAUTHORIZED, 'forbidden' => Http::STATUS_FORBIDDEN, 'not_found' => Http::STATUS_NOT_FOUND,
				default => Http::STATUS_BAD_REQUEST,
			});
		} catch (\InvalidArgumentException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		} catch (\Throwable $e) {
			$this->logger->error('Health Check emergency pass: ' . get_class($e), ['app' => Application::APP_ID]); // class only: no message, no data
			return new JSONResponse(['error' => 'server_error'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	#[NoAdminRequired]
	public function get(): JSONResponse {
		return $this->run(fn ($uid) => $this->pass->state($uid));
	}

	#[NoAdminRequired]
	public function save(): JSONResponse {
		$p = $this->request->getParams();
		unset($p['_route'], $p['uid'], $p['user'], $p['userId']);
		return $this->run(fn ($uid) => $this->pass->save($uid, $p));
	}

	#[NoAdminRequired]
	public function settings(): JSONResponse {
		$on = $this->request->getParam('notify');
		return $this->run(fn ($uid) => $this->pass->setNotify($uid, $on === true || $on === 1 || $on === '1' || $on === 'true'));
	}

	#[NoAdminRequired]
	public function generate(): JSONResponse {
		$p = $this->request->getParams();
		return $this->run(function ($uid) use ($p) {
			$r = $this->pass->generate($uid, ['expiry' => $p['expiry'] ?? 'never', 'until' => $p['until'] ?? '']);
			return ['url' => $this->urls->linkToRouteAbsolute('healthcheck.emergency.page', ['token' => $r['token']]), 'token' => $r['token'], 'state' => $r['state']];
		});
	}

	#[NoAdminRequired]
	public function revoke(): JSONResponse {
		return $this->run(fn ($uid) => $this->pass->revoke($uid));
	}

	#[NoAdminRequired]
	public function delete(): JSONResponse {
		return $this->run(fn ($uid) => ['deleted' => $this->pass->deleteAll($uid)]);
	}

	/** the public page; only the (validated) token and the optional language switch are read from the request */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 60, period: 600)]
	#[BruteForceProtection(action: 'hc_emergency')]
	public function page(string $token, string $lang = ''): EmergencyPageResponse {
		try {
			$r = $this->pass->open($token, substr((string)$this->request->getHeader('Accept-Language'), 0, 300), strtolower(substr($lang, 0, 2)), substr((string)$this->request->getHeader('User-Agent'), 0, 400), $this->request->getMethod() !== 'HEAD');
		} catch (\Throwable $e) {
			$this->logger->error('Health Check emergency page: ' . get_class($e), ['app' => Application::APP_ID]);
			$r = ['status' => 'gone'];
		}
		if ($r['status'] === 'ok') {
			return new EmergencyPageResponse((string)$r['html']);
		}
		$resp = new EmergencyPageResponse(EmergencyPage::notFound(), Http::STATUS_NOT_FOUND);
		$resp->throttle(['action' => 'hc_emergency']);
		return $resp;
	}
}
