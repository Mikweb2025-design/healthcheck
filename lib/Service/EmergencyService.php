<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Service;

use OCA\HealthCheck\Domain\Emergency;
use OCA\HealthCheck\Domain\EmergencyMessages;
use OCA\HealthCheck\Domain\EmergencyPage;
use OCA\HealthCheck\Domain\Messages;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Security\ISecureRandom;
use Psr\Log\LoggerInterface;

/**
 * The emergency pass of a user: fields, link token (only its sha256 is stored), expiry, access log and the notification. The public
 * page resolves a token to exactly one pass, checks expiry, revocation and the administrator's group limit, logs the visit (time and
 * coarse device class only) and renders only the fields the user switched on.
 */
class EmergencyService {
	public function __construct(
		private EmergencyStore $store,
		private MedsStore $meds,
		private Settings $settings,
		private Notify $notify,
		private ISecureRandom $random,
		private ITimeFactory $time,
		private LoggerInterface $logger,
	) {
	}

	private function year(string $uid): int {
		return (int)(new \DateTimeImmutable('@' . $this->time->getTime()))->setTimezone(new \DateTimeZone($this->settings->tz($uid)))->format('Y');
	}

	private function today(string $uid): string {
		return (new \DateTimeImmutable('@' . $this->time->getTime()))->setTimezone(new \DateTimeZone($this->settings->tz($uid)))->format('Y-m-d');
	}

	/** the user's active medications (live view of the Meds feature) */
	private function activeMeds(string $uid): array {
		return Emergency::activeMeds($this->meds->items($uid), $this->today($uid));
	}

	/** everything the app view needs */
	public function state(string $uid): array {
		$now = $this->time->getTime();
		$row = $this->store->find($uid);
		$year = $this->year($uid);
		$data = Emergency::fromStored($row['data'] ?? null, $year);
		$meds = $this->activeMeds($uid);
		$status = $row === null ? 'none' : Emergency::status($row, $now);
		$lang = $data['lang'] !== 'auto' ? $data['lang'] : (in_array($this->settings->lang($uid), Emergency::LANGS, true) ? $this->settings->lang($uid) : 'en');
		return [
			'data' => $data,
			'status' => $status,
			'link' => ['createdAt' => $row['token_at'] ?? null, 'expiresAt' => $row['expires_at'] ?? null, 'revokedAt' => $row['revoked_at'] ?? null],
			'notify' => $row['notify'] ?? true,
			'opens' => ['count' => $row['open_count'] ?? 0, 'last' => $row['last_open'] ?? null, 'log' => $this->store->log($uid)],
			'completeness' => Emergency::completeness($data, count($meds)),
			'activeMeds' => array_map(fn ($m) => $m + ['text' => EmergencyMessages::dose($m['dose'], $m['unit'], $lang)], $meds),
			'view' => Emergency::view($data, $meds, $year, $row['updated_at'] ?? $now),
			'previewLang' => $lang,
			'updatedAt' => $row['updated_at'] ?? null,
		];
	}

	/** @throws \InvalidArgumentException */
	public function save(string $uid, array $in): array {
		$clean = Emergency::clean($in, $this->year($uid));
		$this->store->saveData($uid, $clean, $this->time->getTime());
		return $this->state($uid);
	}

	/** the notification switch is separate from the fields, so a partial request can never blank the pass */
	public function setNotify(string $uid, bool $on): array {
		$this->store->setNotify($uid, $on, $this->time->getTime());
		return $this->state($uid);
	}

	/**
	 * Creates a new link; an existing one stops working at once.
	 *
	 * @return array{token:string,state:array} the token is returned only here
	 * @throws \InvalidArgumentException
	 */
	public function generate(string $uid, array $in): array {
		$now = $this->time->getTime();
		$exp = Emergency::expiry($in, $now, $this->settings->tz($uid));
		$token = $this->random->generate(Emergency::TOKEN_LEN, ISecureRandom::CHAR_ALPHANUMERIC);
		$this->store->setToken($uid, Emergency::tokenHash($token), $exp, $now);
		return ['token' => $token, 'state' => $this->state($uid)];
	}

	public function revoke(string $uid): array {
		if (!$this->store->revoke($uid, $this->time->getTime())) {
			throw new \DomainException('not_found');
		}
		return $this->state($uid);
	}

	/** removes the pass with all its data and its log */
	public function deleteAll(string $uid): array {
		return $this->store->deleteAll($uid);
	}

	/**
	 * Public page. The lookup always runs the same hash and query, whatever the token looks like, so unknown, malformed, revoked and expired
	 * tokens take the same path.
	 *
	 * @return array{status:string,html?:string,lang?:string}
	 */
	public function open(string $token, string $acceptLanguage, string $forcedLang, string $userAgent, bool $record = true): array {
		$now = $this->time->getTime();
		$row = $this->store->byHash(Emergency::tokenHash(substr($token, 0, 200)));
		$ok = Emergency::validToken($token) && $row !== null && Emergency::status($row, $now) === 'active' && $this->settings->userAllowed($row['uid']);
		if (!$ok || $row === null) {
			return ['status' => 'gone'];
		}
		$uid = $row['uid'];
		$year = $this->year($uid);
		$data = Emergency::fromStored($row['data'], $year);
		$lang = Emergency::pickLang($acceptLanguage, in_array($forcedLang, Emergency::LANGS, true) ? $forcedLang : $data['lang']);
		$view = Emergency::view($data, $this->activeMeds($uid), $year, $row['updated_at']);
		$date = Messages::day((new \DateTimeImmutable('@' . $row['updated_at']))->setTimezone(new \DateTimeZone($this->settings->tz($uid)))->format('Y-m-d'), $lang);
		$html = EmergencyPage::html($view, $lang, $date);
		if (!$record) {
			return ['status' => 'ok', 'html' => $html, 'lang' => $lang]; // HEAD requests (link checkers) are neither logged nor announced
		}
		try {
			$this->store->logOpen($uid, $now, Emergency::deviceClass($userAgent));
			if ($this->store->claimNotify($uid, $now)) {
				$this->notify->send($uid, EmergencyMessages::SUBJECT, [], 'emergency', '#emergency');
			}
		} catch (\Throwable $e) {
			$this->logger->warning('Health Check emergency log: ' . get_class($e), ['app' => 'healthcheck']); // class only, never the visit
		}
		return ['status' => 'ok', 'html' => $html, 'lang' => $lang];
	}
}
