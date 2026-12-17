<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Http;

use OCA\HealthCheck\Domain\EmergencyPage;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\EmptyContentSecurityPolicy;
use OCP\AppFramework\Http\EmptyFeaturePolicy;
use OCP\AppFramework\Http\Response;

/**
 * The public emergency page: a complete HTML document without the Nextcloud layout, never cached, never indexed, no referrer, and a
 * policy that allows nothing but its own inline style. The found page and the neutral 404 carry exactly the same headers.
 */
class EmergencyPageResponse extends Response {
	public function __construct(private string $html, int $status = Http::STATUS_OK) {
		parent::__construct($status);
		$this->setContentSecurityPolicy(new EmptyContentSecurityPolicy());
		$this->setFeaturePolicy(new EmptyFeaturePolicy());
		$this->addHeader('Content-Type', 'text/html; charset=utf-8');
		$this->addHeader('Content-Security-Policy', EmergencyPage::csp());
		$this->addHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=()');
		$this->addHeader('Referrer-Policy', 'no-referrer');
		$this->addHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');
		$this->addHeader('X-Content-Type-Options', 'nosniff');
		$this->addHeader('Cache-Control', 'no-store');
		$this->addHeader('Vary', 'Accept-Language');
	}

	public function render(): string {
		return $this->html;
	}
}
