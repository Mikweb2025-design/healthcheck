<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Tests\Domain;

use OCA\HealthCheck\Domain\Share;
use OCA\HealthCheck\Tests\TestCase;

class ShareTest extends TestCase {
	private const NOW = 1_795_000_000; // 2026-11-17

	private function err(array $in): string {
		try {
			Share::clean($in, self::NOW, 'Europe/Berlin');
		} catch (\InvalidArgumentException $e) {
			return $e->getMessage();
		}
		return '';
	}

	public function testExpiryPresetsAndCustom(): void {
		$c = Share::clean(['scopes' => ['overview', 'vitals'], 'expiry' => '7'], self::NOW, 'Europe/Berlin');
		$this->assertSame(self::NOW + 7 * 86400, $c['expires_at']);
		$this->assertSame(['overview', 'vitals'], $c['scopes']);
		$this->assertSame(30, $c['days']);
		$this->assertNull($c['password']);
		$this->assertSame(self::NOW + 86400, Share::clean(['scopes' => 'report', 'expiry' => '1'], self::NOW)['expires_at']);
		$c = Share::clean(['scopes' => 'report', 'expiry' => 'custom', 'until' => '2026-12-24'], self::NOW, 'Europe/Berlin');
		$this->assertSame('2026-12-24 23:59:59', (new \DateTimeImmutable('@' . $c['expires_at']))->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('Y-m-d H:i:s'));
		$this->assertSame('until', $this->err(['scopes' => 'report', 'expiry' => 'custom', 'until' => '2026-11-01']), 'in the past');
		$this->assertSame('until', $this->err(['scopes' => 'report', 'expiry' => 'custom', 'until' => '2028-01-01']), 'more than a year');
		$this->assertSame('expiry', $this->err(['scopes' => 'report', 'expiry' => '3']));
		$this->assertSame('expiry', $this->err(['scopes' => 'report', 'expiry' => '7.5']));
	}

	public function testScopesLabelPasswordWindow(): void {
		$this->assertSame('scopes', $this->err(['scopes' => ['nope'], 'expiry' => '7']));
		$this->assertSame('scopes', $this->err(['expiry' => '7']));
		$c = Share::clean(['scopes' => 'sleep,report,evil', 'expiry' => '30', 'label' => "  For Dr. <b>Rossi</b>\n ", 'password' => 'secret12', 'days' => 90, 'lang' => 'it'], self::NOW);
		$this->assertSame(['sleep', 'report'], $c['scopes'], 'ordered like SCOPES, unknown dropped');
		$this->assertSame('For Dr. Rossi', $c['label']);
		$this->assertSame('secret12', $c['password']);
		$this->assertSame(90, $c['days']);
		$this->assertSame('it', $c['lang']);
		$this->assertSame('password', $this->err(['scopes' => 'report', 'expiry' => '7', 'password' => '123']));
		$this->assertSame('days', $this->err(['scopes' => 'report', 'expiry' => '7', 'days' => 365]));
		$this->assertSame('en', Share::clean(['scopes' => 'report', 'lang' => 'fr'], self::NOW)['lang']);
	}

	public function testStatusTokenAndView(): void {
		$s = ['id' => 3, 'uid' => 'u', 'label' => null, 'scopes' => ['report'], 'days' => 30, 'lang' => 'de', 'pw_hash' => 'x', 'created_at' => self::NOW - 10,
			'expires_at' => self::NOW + 100, 'revoked_at' => null, 'last_access' => null, 'access_count' => 2];
		$this->assertSame('active', Share::status($s, self::NOW));
		$this->assertSame('expired', Share::status($s, self::NOW + 100));
		$this->assertSame('revoked', Share::status(['revoked_at' => self::NOW] + $s, self::NOW));
		$v = Share::view($s, self::NOW);
		$this->assertTrue($v['password']);
		$this->assertFalse(array_key_exists('pw_hash', $v));
		$this->assertFalse(array_key_exists('uid', $v));
		$this->assertTrue(Share::validToken(str_repeat('aZ9', 10) . 'ab'));
		$this->assertFalse(Share::validToken('short'));
		$this->assertFalse(Share::validToken(str_repeat('a', 31) . '/'));
		$this->assertSame(64, strlen(Share::tokenHash('abc')));
		$this->assertTrue(Share::tokenHash('abc') !== hash('sha256', 'abc'), 'salted with a prefix');
	}

	public function testFilterAndScrubRemoveEverythingNotChosen(): void {
		$doc = ['period' => ['from' => 'a'], 'rings' => [1], 'week' => [2], 'warnings' => [], 'days' => [['day' => 'd', 'src' => 'Anna’s iPhone', 'steps' => 5, 'weight_src' => 'manual']],
			'vitals' => ['bp' => ['readings' => [['id' => 1, 'sys' => 120.0, 'source' => 'Anna’s Cuff']]]], 'weight' => [], 'weightTrend' => [], 'sleep' => [], 'nights' => [], 'report' => ['x' => 1]];
		$f = Share::filter($doc, ['trends', 'vitals']);
		$this->assertSame(['period', 'scopes', 'days', 'vitals'], array_keys($f));
		$s = Share::scrub($f);
		$this->assertSame(['day' => 'd', 'steps' => 5], $s['days'][0]);
		$this->assertSame(['sys' => 120.0], $s['vitals']['bp']['readings'][0]);
		$this->assertStringNotContainsString('Anna', (string)json_encode($s));
	}

	public function testLabsScopeIsSeparateAndFiltered(): void {
		$c = Share::clean(['scopes' => ['overview', 'labs'], 'expiry' => '7'], self::NOW, 'Europe/Berlin');
		$this->assertSame(['overview', 'labs'], $c['scopes']);
		$data = ['period' => ['days' => 30], 'rings' => [1], 'labs' => ['outside' => []], 'report' => ['x' => 1]];
		$this->assertTrue(array_key_exists('labs', Share::filter($data, ['labs'])));
		$this->assertFalse(array_key_exists('labs', Share::filter($data, ['overview', 'report'])), 'labs only with its own scope');
		$this->assertFalse(array_key_exists('labs', Share::filter($data, ['overview'])));
	}
}
