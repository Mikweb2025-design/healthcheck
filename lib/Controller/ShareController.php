<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Controller;

use OCA\HealthCheck\AppInfo\Application;
use OCA\HealthCheck\Service\ShareService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * Data of a public share link (no Nextcloud login). Authenticated only by the link token (and the optional
 * password, sent in the POST body, never in the URL). Unknown, expired and revoked links look the same (404) and
 * count for the brute force protection like wrong passwords; requests are rate limited.
 */
class ShareController extends Controller {
	public function __construct(IRequest $request, private ShareService $shares, private LoggerInterface $logger) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 30, period: 600)]
	#[BruteForceProtection(action: 'hc_share')]
	public function open(string $token, string $password = ''): JSONResponse {
		try {
			$r = $this->shares->open($token, mb_substr($password, 0, 200));
		} catch (\Throwable $e) {
			$this->logger->error('Health Check share: ' . $e->getMessage(), ['app' => Application::APP_ID, 'exception' => $e]);
			return new JSONResponse(['error' => 'server_error'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
		if ($r['status'] === 'ok') {
			$resp = new JSONResponse($r['data']);
			$resp->addHeader('Cache-Control', 'no-store');
			$resp->addHeader('X-Robots-Tag', 'noindex, nofollow');
			return $resp;
		}
		if ($r['status'] === 'password') {
			$resp = new JSONResponse(['error' => $r['wrong'] ? 'wrong_password' : 'password'], Http::STATUS_UNAUTHORIZED);
			if ($r['wrong']) {
				$resp->throttle(['action' => 'hc_share']);
			}
			return $resp;
		}
		$resp = new JSONResponse(['error' => 'gone'], Http::STATUS_NOT_FOUND);
		$resp->throttle(['action' => 'hc_share']);
		return $resp;
	}
}
