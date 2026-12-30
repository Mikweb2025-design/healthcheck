<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Controller;

use OCA\HealthCheck\AppInfo\Application;
use OCA\HealthCheck\Domain\AndroidSync;
use OCA\HealthCheck\Domain\Ingest;
use OCA\HealthCheck\Domain\PushDiag;
use OCA\HealthCheck\Service\AndroidStatus;
use OCA\HealthCheck\Service\IngestService;
use OCA\HealthCheck\Service\LabService;
use OCA\HealthCheck\Service\Settings;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * Push endpoint for the phone. Authenticated only by the personal ingest token (header X-HC-Token or
 * "Authorization: Bearer"), never by a Nextcloud session; brute force protected and rate limited.
 */
class IngestController extends Controller {
	public function __construct(IRequest $request, private IngestService $ingest, private Settings $settings, private AndroidStatus $android, private LabService $lab, private LoggerInterface $logger) {
		parent::__construct(Application::APP_ID, $request);
	}

	/** uid of the pushing user from the token, or an error response */
	private function auth(): string|JSONResponse {
		$token = (string)$this->request->getHeader('X-HC-Token');
		if ($token === '' && preg_match('/^Bearer\s+(\S+)$/i', (string)$this->request->getHeader('Authorization'), $m)) {
			$token = $m[1];
		}
		$client = '';
		if (Ingest::findToken($token) === null && !$this->isAndroid(null) && $this->request->getMethod() === 'POST') {
			// the shortcut sends its line in the body too
			$raw = (string)file_get_contents('php://input', false, null, 0, Ingest::MAX_BYTES + 1);
			$client = Ingest::peek($raw, 'client');
			$token = Ingest::peek($raw, 'token') ?: $token;
		}
		$uid = $token === '' ? null : $this->ingest->userOf($token);
		if ($uid === null) {
			$this->settings->unauthPush(time());
			// the shortcut shows the raw answer: say first what is wrong with the token field (only its form, never whether a token exists)
			$body = $this->isAndroid(null) ? [] : ['notice' => PushDiag::tokenNotice((string)$this->request->getHeader('Accept-Language'), $token, $client)];
			$r = new JSONResponse($body + ['error' => 'unauthorized'], Http::STATUS_UNAUTHORIZED);
			$r->throttle(['action' => 'hc_ingest']);
			return $r;
		}
		if (!$this->settings->adminBool('allow_ingest') || !$this->settings->userAllowed($uid)) {
			// the Android panel shows why the phone gets an error
			return $this->reject($uid, $this->isAndroid(null), null, 'disabled', Http::STATUS_FORBIDDEN);
		}
		return $uid;
	}

	/** the Android companion announces itself with User-Agent HealthCheckSync/<version> and sends "v" in the body */
	private function isAndroid(?array $payload): bool {
		return str_starts_with((string)$this->request->getHeader('User-Agent'), 'HealthCheckSync') || ($payload !== null && AndroidSync::isPayload($payload));
	}

	private function reject(string $uid, bool $android, ?array $payload, string $code, int $status, string $detail = ''): JSONResponse {
		if ($android) {
			$this->android->failed($uid, $code, $detail, AndroidSync::device(is_array($payload['device'] ?? null) ? $payload['device'] : []), time());
		}
		return new JSONResponse(['error' => $code] + ($detail === '' ? [] : ['detail' => $detail]), $status);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 60, period: 3600)]
	#[BruteForceProtection(action: 'hc_ingest')]
	public function push(): Response {
		$uid = $this->auth();
		if ($uid instanceof Response) {
			return $uid;
		}
		$android = $this->isAndroid(null);
		$body = (string)file_get_contents('php://input', false, null, 0, Ingest::MAX_BYTES + 1);
		if (strtolower(trim((string)$this->request->getHeader('Content-Encoding'))) === 'gzip' && $body !== '') {
			// the limit counts the decompressed size (a gzip bomb is cut at the limit)
			$plain = strlen($body) > Ingest::MAX_BYTES ? false : @gzdecode($body, Ingest::MAX_BYTES + 1);
			if ($plain === false) {
				return $this->reject($uid, $android, null, strlen($body) > Ingest::MAX_BYTES ? 'too_large' : 'bad_encoding', strlen($body) > Ingest::MAX_BYTES ? Http::STATUS_REQUEST_ENTITY_TOO_LARGE : Http::STATUS_BAD_REQUEST);
			}
			$body = $plain;
		}
		if (strlen($body) > Ingest::MAX_BYTES) {
			$r = $this->reject($uid, $android, null, 'too_large', Http::STATUS_REQUEST_ENTITY_TOO_LARGE);
			$r->setData(['error' => 'too_large', 'max_bytes' => Ingest::MAX_BYTES]);
			return $r;
		}
		$payload = json_decode($body, true);
		$jsonFailed = !is_array($payload) && $body !== '' && json_last_error() !== JSON_ERROR_NONE;
		if (!is_array($payload)) {
			// a form post or an already parsed body
			$payload = $this->request->getParams();
			unset($payload['_route']);
		}
		$android = $this->isAndroid(is_array($payload) ? $payload : null);
		if (!is_array($payload) || $payload === []) {
			return $this->reject($uid, $android, null, $jsonFailed ? 'bad_json' : 'empty', Http::STATUS_BAD_REQUEST);
		}
		if ($android && !AndroidSync::isPayload($payload)) {
			return $this->reject($uid, true, null, 'bad_json', Http::STATUS_BAD_REQUEST, 'v');
		}
		try {
			return new JSONResponse($this->ingest->ingest($uid, $payload));
		} catch (\InvalidArgumentException $e) {
			[$code, $detail] = array_pad(explode('|', $e->getMessage(), 2), 2, '');
			if (!in_array($code, ['unsupported_version', 'invalid_payload', 'too_many_items'], true)) {
				throw $e;
			}
			return $this->reject($uid, $android, $payload, $code, $code === 'too_many_items' ? Http::STATUS_REQUEST_ENTITY_TOO_LARGE : Http::STATUS_BAD_REQUEST, $detail);
		} catch (\Throwable $e) {
			$this->logger->error('Health Check ingest failed: ' . $e->getMessage(), ['app' => Application::APP_ID, 'exception' => $e]);
			return $this->reject($uid, $android, $payload, 'server_error', Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/** pairing check of the Android app: valid token, nothing is sent or stored */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 60, period: 3600)]
	#[BruteForceProtection(action: 'hc_ingest')]
	public function ping(): Response {
		$uid = $this->auth();
		if ($uid instanceof Response) {
			return $uid;
		}
		return new JSONResponse(['ok' => true, 'v' => AndroidSync::VERSION, 'server_time' => gmdate('c'), 'user_label' => $uid]);
	}

	/** daily summary for the Home Assistant REST sensor: Authorization: Bearer hcr_... (read-only token), aggregates only */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 120, period: 3600)]
	#[BruteForceProtection(action: 'hc_summary')]
	public function summary(): Response {
		$token = (string)$this->request->getHeader('X-HC-Token');
		if ($token === '' && preg_match('/^Bearer\s+(\S+)$/i', (string)$this->request->getHeader('Authorization'), $m)) {
			$token = $m[1];
		}
		$uid = $token === '' ? null : $this->ingest->summaryUserOf($token);
		if ($uid === null) {
			$r = new JSONResponse(['error' => 'unauthorized'], Http::STATUS_UNAUTHORIZED);
			$r->throttle(['action' => 'hc_summary']);
			return $r;
		}
		if (!$this->settings->adminBool('allow_webhooks') || !$this->settings->userAllowed($uid)) {
			return new JSONResponse(['error' => 'disabled'], Http::STATUS_FORBIDDEN);
		}
		try {
			return new JSONResponse($this->lab->daily($uid));
		} catch (\Throwable $e) {
			$this->logger->error('Health Check summary failed: ' . $e->getMessage(), ['app' => Application::APP_ID, 'exception' => $e]);
			return new JSONResponse(['error' => 'server_error'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/** the signed shortcut file */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function shortcut(string $plus = ''): Response {
		// "Health Check Plus" also sends workouts; it needs the free app Pulse Commit on the iPhone
		$f = dirname(__DIR__, 2) . '/shortcuts/' . ($plus === '1' ? 'Health-Check-Plus' : 'Health-Check-Invio') . '.shortcut';
		if (!is_file($f)) {
			return new JSONResponse(['error' => 'not_found'], Http::STATUS_NOT_FOUND);
		}
		return new DataDownloadResponse((string)file_get_contents($f), $plus === '1' ? 'Health Check Plus.shortcut' : 'Health Check iPhone.shortcut', 'application/octet-stream');
	}
}
