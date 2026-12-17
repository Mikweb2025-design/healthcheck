<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Tests\Domain;

use OCA\HealthCheck\Domain\Emergency;
use OCA\HealthCheck\Domain\EmergencyMessages;
use OCA\HealthCheck\Domain\EmergencyPage;
use OCA\HealthCheck\Tests\TestCase;

class EmergencyTest extends TestCase {
	private const NOW = 1_797_000_000; // 2026-12-11
	private const YEAR = 2026;

	private function err(array $in): string {
		try {
			Emergency::clean($in, self::YEAR);
		} catch (\InvalidArgumentException $e) {
			return $e->getMessage();
		}
		return '';
	}

	public function testTokenFormatAndHash(): void {
		$t = str_repeat('aB3', 10) . 'xy';
		$this->assertTrue(Emergency::validToken($t));
		$this->assertFalse(Emergency::validToken(substr($t, 1)), '31 characters');
		$this->assertFalse(Emergency::validToken($t . 'a'), '33 characters');
		$this->assertFalse(Emergency::validToken(substr($t, 0, 31) . '-'), 'charset');
		$this->assertFalse(Emergency::validToken($t . "\n"), 'trailing newline');
		$this->assertFalse(Emergency::validToken(''), 'empty');
		$this->assertSame(64, strlen(Emergency::tokenHash($t)));
		$this->assertTrue(Emergency::tokenHash($t) !== Emergency::tokenHash($t . 'x'));
		$this->assertTrue(Emergency::tokenHash($t) !== hash('sha256', $t), 'salted with the purpose so it differs from the share link hash');
		$this->assertTrue(Emergency::tokenHash($t) !== \OCA\HealthCheck\Domain\Share::tokenHash($t), 'not interchangeable with share links');
	}

	public function testTextStripsControlAndTags(): void {
		$this->assertSame('Anna', Emergency::text("  Anna\x00\x07 ", 40));
		$this->assertSame('alert(1)', Emergency::text('<script>alert(1)</script>', 40));
		$this->assertSame('a b', Emergency::text("a\n\t b", 40));
		$this->assertSame('ab', Emergency::text("a\u{202E}b", 40) === 'a b' ? 'ab' : 'x', 'bidi override replaced by a space');
		$this->assertSame('', Emergency::text("\x00\x00", 40));
		$this->assertSame(10, mb_strlen(Emergency::text(str_repeat('ä', 500), 10)));
		$this->assertSame('😀 ok', Emergency::text('😀 ok', 40), '4-byte unicode survives');
		$this->assertSame(3, mb_strlen(Emergency::text('😀😀😀😀😀', 3)), 'limit counts characters, not bytes');
		$this->assertTrue(mb_check_encoding(Emergency::text("bad \xC3\x28 bytes", 40), 'UTF-8'), 'invalid UTF-8 repaired');
		$this->assertSame('', Emergency::text(['x'], 40));
		$this->assertSame('', Emergency::text(null, 40));
	}

	public function testPhoneNormalisedAndSafe(): void {
		$this->assertSame(['+39 333 123 4567', '+393331234567'], Emergency::phone('+39 333 123 4567'));
		$this->assertSame(['0049 30 123456', '+4930123456'], Emergency::phone('0049 30 123456'), '00 means +');
		$this->assertSame(['(030) 123-456', '030123456'], Emergency::phone('(030) 123-456'));
		$this->assertNull(Emergency::phone('javascript:alert(1)'));
		$this->assertNull(Emergency::phone('+49 30 123456;ext=5'));
		$this->assertNull(Emergency::phone('112,1'), 'comma is not a phone character');
		$this->assertNull(Emergency::phone('12'), 'too short');
		$this->assertNull(Emergency::phone('+' . str_repeat('1', 16)), 'too long');
		$this->assertNull(Emergency::phone('call me'));
		$this->assertNull(Emergency::phone(''));
		$this->assertNull(Emergency::phone('+49"><script>'));
		$this->assertSame('+4930123456', Emergency::phone("+49\x0030 123456")[1] ?? 'x', 'null byte became a space, digits kept');
	}

	public function testCleanFieldsAndLimits(): void {
		$c = Emergency::clean([
			'name' => ' Anna <b>M</b> ', 'birthYear' => '1980', 'blood' => 'ab-', 'allergies' => "Penicillin\npenicillin\n  Nuts ,  ", 'conditions' => ['Asthma'],
			'implants' => 'Pacemaker', 'donor' => 'YES', 'note' => "Line1\r\n\r\n\r\nLine2", 'lang' => 'DE',
			'contacts' => [['name' => 'Marco', 'relation' => 'Husband', 'phone' => '+39 333 1234567'], ['name' => '', 'relation' => '', 'phone' => '']],
			'doctor' => ['name' => 'Dr. Rossi', 'phone' => '0039 06 123456'], 'unknown' => 'x', 'uid' => 'admin',
		], self::YEAR);
		$this->assertSame('Anna M', $c['name']);
		$this->assertSame(1980, $c['birthYear']);
		$this->assertSame('AB-', $c['blood']);
		$this->assertSame(['Penicillin', 'Nuts'], $c['allergies'], 'deduplicated case-insensitively, empty items dropped');
		$this->assertSame('yes', $c['donor']);
		$this->assertSame("Line1\nLine2", $c['note']);
		$this->assertSame('de', $c['lang']);
		$this->assertSame(1, count($c['contacts']), 'the empty contact row is dropped');
		$this->assertTrue(!array_key_exists('uid', $c) && !array_key_exists('unknown', $c));
		$this->assertSame('O+' === 'O+' ? '0+' : '', Emergency::clean(['blood' => 'O+'], self::YEAR)['blood'], 'letter O accepted as zero');
		$this->assertSame('', Emergency::clean(['blood' => '?'], self::YEAR)['blood'], 'unknown blood group');
		$this->assertSame('blood', $this->err(['blood' => 'C+']));
		$this->assertSame('blood', $this->err(['blood' => 'A+; DROP']));
		$this->assertSame('birthYear', $this->err(['birthYear' => 1850]));
		$this->assertSame('birthYear', $this->err(['birthYear' => 2027]));
		$this->assertSame('birthYear', $this->err(['birthYear' => '19x0']));
		$this->assertSame('birthYear', $this->err(['birthYear' => [1980]]));
		$this->assertNull(Emergency::clean(['birthYear' => ''], self::YEAR)['birthYear']);
		$this->assertSame('donor', $this->err(['donor' => 'maybe']));
		$this->assertSame('lang', $this->err(['lang' => 'xx']));
		$this->assertSame('phone', $this->err(['contacts' => [['name' => 'A', 'phone' => 'abc']]]));
		$this->assertSame('phone', $this->err(['doctor' => ['phone' => 'tel:112']]));
		$four = array_fill(0, 4, ['name' => 'N', 'phone' => '112']);
		$this->assertSame('contacts', $this->err(['contacts' => $four]), 'max 3 contacts');
		$this->assertSame('contacts', $this->err(['contacts' => 'x']));
	}

	public function testListLimits(): void {
		$many = array_map(fn ($i) => 'Allergy ' . $i, range(1, 50));
		$c = Emergency::clean(['allergies' => $many, 'conditions' => $many, 'medsExtra' => $many], self::YEAR);
		$this->assertSame(20, count($c['allergies']));
		$this->assertSame(20, count($c['conditions']));
		$this->assertSame(10, count($c['medsExtra']));
		$long = Emergency::clean(['allergies' => [str_repeat('x', 500)]], self::YEAR);
		$this->assertSame(60, mb_strlen($long['allergies'][0]));
		$this->assertSame(300, mb_strlen(Emergency::clean(['note' => str_repeat('n', 5000)], self::YEAR)['note']));
		$this->assertSame(40, mb_strlen(Emergency::clean(['name' => str_repeat('n', 5000)], self::YEAR)['name']));
		$this->assertSame([], Emergency::clean(['allergies' => 42], self::YEAR)['allergies']);
		$this->assertSame([], Emergency::clean(['allergies' => [['a' => 1], null, true]], self::YEAR)['allergies'], 'nested values are not items');
	}

	public function testHostilePayloadsStayPlainText(): void {
		$p = ['<img src=x onerror=alert(1)>', '"><svg/onload=alert(1)>', "' onmouseover='alert(1)", '{{7*7}}', '${jndi:ldap://x}', '<script>alert(1)</script>Z', "x\x00y", '𝒳😀'];
		$c = Emergency::clean(['name' => $p[0], 'allergies' => $p, 'conditions' => $p, 'implants' => $p, 'medsExtra' => $p, 'note' => implode("\n", $p),
			'doctor' => ['name' => $p[1]], 'contacts' => [['name' => $p[2], 'relation' => $p[3], 'phone' => '112']]], self::YEAR);
		$json = json_encode($c);
		$this->assertTrue(!str_contains($json, '<'), 'no angle bracket survives in any field');
		$this->assertTrue(!str_contains($json, "\\u0000"), 'no null byte survives');
		$view = Emergency::view($c + [], [], self::YEAR, self::NOW);
		$html = EmergencyPage::html($view, 'en', '2026-12-11');
		$this->assertTrue(!str_contains($html, '<script'), 'no script element');
		$this->assertTrue(!str_contains($html, '<img') && !str_contains($html, '<svg/'), 'no injected markup');
		$this->assertTrue(!preg_match('/<[^>]*\son\w+\s*=/i', $html), 'no event handler attribute in any tag');
		// escaping also protects when a stored document was edited behind the application's back
		$raw = Emergency::blank();
		$raw['name'] = '<b>"x"</b>';
		$raw['allergies'] = ['<i>a</i>'];
		$raw['show'] = array_fill_keys(Emergency::SHOW, true);
		$h2 = EmergencyPage::html(Emergency::view($raw, [], self::YEAR, self::NOW), 'en', 'x');
		$this->assertTrue(str_contains($h2, '&lt;b&gt;&quot;x&quot;&lt;/b&gt;') && str_contains($h2, '&lt;i&gt;a&lt;/i&gt;'), 'output escaped');
	}

	public function testNoneFlagsAndLiveMeds(): void {
		$c = Emergency::clean(['allergies' => ['Nuts'], 'none' => ['allergies' => true, 'conditions' => true, 'meds' => true], 'medsLive' => true], self::YEAR);
		$this->assertFalse($c['none']['allergies'], 'a list beats "none known"');
		$this->assertTrue($c['none']['conditions']);
		$this->assertFalse($c['none']['meds'], 'live meds beat "none"');
		$this->assertFalse($c['show']['meds'], 'medications are opt-in');
		$this->assertTrue($c['show']['allergies']);
	}

	public function testViewHonoursSwitches(): void {
		$d = Emergency::clean([
			'name' => 'Anna', 'birthYear' => 1980, 'blood' => 'A+', 'allergies' => ['Nuts'], 'conditions' => ['Asthma'], 'implants' => ['Pacemaker'], 'donor' => 'yes',
			'medsLive' => true, 'medsExtra' => ['Aspirin'], 'note' => 'Hi', 'contacts' => [['name' => 'M', 'phone' => '112']], 'doctor' => ['name' => 'Dr', 'phone' => '110'],
			'show' => ['name' => true, 'age' => true, 'blood' => true, 'allergies' => true, 'conditions' => false, 'implants' => true, 'donor' => false, 'meds' => true,
				'contacts' => false, 'doctor' => false, 'note' => false],
		], self::YEAR);
		$meds = [['name' => 'Ramipril', 'dose' => 5.0, 'unit' => 'mg']];
		$v = Emergency::view($d, $meds, self::YEAR, self::NOW);
		$this->assertSame(46, $v['age']);
		$this->assertSame('A+', $v['blood']);
		$this->assertTrue(isset($v['allergies']) && isset($v['implants']) && isset($v['meds']));
		$this->assertSame(2, count($v['meds']), 'live medication plus the extra line');
		$this->assertTrue(!isset($v['conditions']) && !isset($v['donor']) && !isset($v['contacts']) && !isset($v['doctor']) && !isset($v['note']), 'switched off fields are absent');
		$this->assertTrue(!str_contains(json_encode($v), 'Asthma') && !str_contains(json_encode($v), '112') && !str_contains(json_encode($v), 'Dr'), 'and their content never reaches the view');
		$d['show']['meds'] = false;
		$this->assertTrue(!isset(Emergency::view($d, $meds, self::YEAR, self::NOW)['meds']), 'meds off');
		$d['show']['meds'] = true;
		$d['medsLive'] = false;
		$this->assertSame(1, count(Emergency::view($d, $meds, self::YEAR, self::NOW)['meds']), 'live view off: extra line only');
		$cv = Emergency::view(Emergency::clean(['contacts' => [['name' => 'M', 'phone' => '+49 30 1']], 'show' => ['contacts' => true]], self::YEAR), [], self::YEAR, self::NOW);
		$this->assertSame('+49301', $cv['contacts'][0]['tel'] ?? '', 'the tel: form of a contact (3 digits minimum)') ;
	}

	public function testActiveMedsOnlyMedsInPeriod(): void {
		$items = [
			['kind' => 'med', 'name' => 'A', 'dose' => 5.0, 'unit' => 'mg', 'startDay' => '2026-01-01', 'endDay' => null],
			['kind' => 'med', 'name' => 'Ended', 'dose' => null, 'unit' => 'mg', 'startDay' => '2025-01-01', 'endDay' => '2026-06-01'],
			['kind' => 'med', 'name' => 'Future', 'dose' => null, 'unit' => 'mg', 'startDay' => '2027-01-01', 'endDay' => null],
			['kind' => 'supp', 'name' => 'Vitamin D', 'dose' => 1000.0, 'unit' => 'iu', 'startDay' => '2026-01-01', 'endDay' => null],
		];
		$a = Emergency::activeMeds($items, '2026-12-11');
		$this->assertSame(['A'], array_column($a, 'name'));
	}

	public function testExpiry(): void {
		$this->assertNull(Emergency::expiry([], self::NOW));
		$this->assertNull(Emergency::expiry(['expiry' => 'never'], self::NOW));
		$this->assertSame(self::NOW + 365 * 86400, Emergency::expiry(['expiry' => '1y'], self::NOW));
		$e = Emergency::expiry(['expiry' => 'custom', 'until' => '2027-03-01'], self::NOW, 'Europe/Berlin');
		$this->assertSame('2027-03-01 23:59:59', (new \DateTimeImmutable('@' . $e))->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('Y-m-d H:i:s'));
		foreach ([['custom', '2026-12-01'], ['custom', '2040-01-01'], ['custom', '2027-02-30'], ['custom', 'tomorrow'], ['custom', ''], ['7', ''], ['1Y', ''], ['', '']] as [$ex, $un]) {
			$r = '';
			try {
				Emergency::expiry(['expiry' => $ex, 'until' => $un], self::NOW);
			} catch (\InvalidArgumentException $x) {
				$r = $x->getMessage();
			}
			$this->assertTrue(in_array($r, ['until', 'expiry'], true), "rejects $ex/$un");
		}
	}

	public function testStatus(): void {
		$base = ['token_hash' => 'h', 'expires_at' => null, 'revoked_at' => null];
		$this->assertSame('active', Emergency::status($base, self::NOW));
		$this->assertSame('active', Emergency::status(['expires_at' => self::NOW + 1] + $base, self::NOW));
		$this->assertSame('expired', Emergency::status(['expires_at' => self::NOW] + $base, self::NOW), 'at the second it ends');
		$this->assertSame('expired', Emergency::status(['expires_at' => self::NOW - 5] + $base, self::NOW));
		$this->assertSame('revoked', Emergency::status(['token_hash' => null, 'revoked_at' => self::NOW - 5], self::NOW));
		$this->assertSame('none', Emergency::status(['token_hash' => null, 'revoked_at' => null], self::NOW));
	}

	public function testLanguagePick(): void {
		$this->assertSame('de', Emergency::pickLang('de-DE,de;q=0.9,en;q=0.8'));
		$this->assertSame('it', Emergency::pickLang('fr-FR,fr;q=0.9,it;q=0.7,en;q=0.5'));
		$this->assertSame('en', Emergency::pickLang('fr,es;q=0.8'), 'unsupported: English');
		$this->assertSame('en', Emergency::pickLang(''));
		$this->assertSame('en', Emergency::pickLang('de;q=0'), 'q=0 means not acceptable');
		$this->assertSame('en', Emergency::pickLang('de;q=0.5,en;q=0.9'), 'quality wins over order');
		$this->assertSame('it', Emergency::pickLang('de', 'it'), 'the forced language wins');
		$this->assertSame('de', Emergency::pickLang('de', 'xx'), 'an invalid forced value is ignored');
		$this->assertSame('en', Emergency::pickLang(str_repeat('x,', 5000) . 'de'), 'long header is cut');
	}

	public function testDeviceClassIsCoarse(): void {
		$this->assertSame('phone', Emergency::deviceClass('Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605 Mobile/15E148 Safari/604.1'));
		$this->assertSame('phone', Emergency::deviceClass('Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537 Chrome/120 Mobile Safari/537'));
		$this->assertSame('tablet', Emergency::deviceClass('Mozilla/5.0 (iPad; CPU OS 17_0 like Mac OS X)'));
		$this->assertSame('desktop', Emergency::deviceClass('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537 Chrome/120 Safari/537'));
		$this->assertSame('bot', Emergency::deviceClass('Googlebot/2.1'));
		$this->assertSame('unknown', Emergency::deviceClass(''));
		$all = ['phone', 'tablet', 'desktop', 'bot', 'unknown'];
		$this->assertTrue(in_array(Emergency::deviceClass(str_repeat('A', 9000)), $all, true));
	}

	public function testCompleteness(): void {
		$e = Emergency::blank();
		$s = Emergency::completeness($e);
		$this->assertSame(0, $s['score']);
		$this->assertSame('contacts', $s['hints'][0], 'the most important hint first');
		$this->assertSame(100, array_sum(Emergency::WEIGHTS), 'weights make 100');
		$full = Emergency::clean([
			'name' => 'A', 'birthYear' => 1980, 'blood' => 'A+', 'allergies' => ['x'], 'conditions' => ['y'], 'donor' => 'no', 'medsExtra' => ['z'],
			'contacts' => [['name' => 'M', 'phone' => '112'], ['name' => 'N', 'phone' => '110']], 'doctor' => ['name' => 'Dr', 'phone' => ''], 'show' => ['meds' => true],
		], self::YEAR);
		$f = Emergency::completeness($full);
		$this->assertSame(100, $f['score']);
		$this->assertSame([], $f['hints']);
		$full['contacts'] = [$full['contacts'][0]];
		$g = Emergency::completeness($full);
		$this->assertSame(95, $g['score']);
		$this->assertSame(['contact2'], $g['hints']);
		$full['show']['blood'] = false;
		$this->assertSame(75, Emergency::completeness($full)['score'], 'a hidden field does not count');
		$none = Emergency::clean(['none' => ['allergies' => true, 'conditions' => true, 'meds' => true], 'show' => ['meds' => true]], self::YEAR);
		$this->assertSame(35, Emergency::completeness($none)['score'], '"none known" counts as answered');
		$live = Emergency::clean(['medsLive' => true, 'show' => ['meds' => true]], self::YEAR);
		$this->assertSame(0, Emergency::completeness($live, 0)['score'], 'live view without active medication counts nothing');
		$this->assertSame(10, Emergency::completeness($live, 2)['score']);
	}

	public function testStoredDocumentIsRevalidated(): void {
		$this->assertSame(Emergency::blank(), Emergency::fromStored(null, self::YEAR));
		$this->assertSame(Emergency::blank(), Emergency::fromStored('{broken', self::YEAR));
		$this->assertSame(Emergency::blank(), Emergency::fromStored('"string"', self::YEAR));
		$this->assertSame(Emergency::blank(), Emergency::fromStored(json_encode(['blood' => 'ZZ']), self::YEAR), 'an invalid stored value falls back to an empty pass');
		$d = Emergency::clean(['name' => 'Zoë 😀', 'allergies' => ['Nüsse']], self::YEAR);
		$json = json_encode($d);
		$this->assertTrue(mb_check_encoding($json, 'ASCII'), 'stored as ASCII JSON: safe on any database character set');
		$this->assertSame($d, Emergency::fromStored($json, self::YEAR));
	}

	public function testPageIsSelfContained(): void {
		$v = Emergency::view(Emergency::clean(['name' => 'Anna', 'blood' => '0-', 'allergies' => ['Penicillin'], 'contacts' => [['name' => 'M', 'relation' => 'Wife', 'phone' => '+49 30 123456']], 'implants' => ['Pacemaker']], self::YEAR), [], self::YEAR, self::NOW);
		foreach (Emergency::LANGS as $l) {
			$h = EmergencyPage::html($v, $l, '2026-12-11');
			$this->assertTrue(!preg_match('~(src|href)\s*=\s*["\']?\s*(https?:)?//~i', $h), "$l: no external reference");
			$this->assertTrue(!preg_match('~<script|<link|<iframe|@import|url\(~i', $h), "$l: no script, link, iframe, import or url()");
			$this->assertTrue(str_contains($h, 'href="tel:+4930123456"'), "$l: tel link");
			$this->assertTrue(str_contains($h, '>0-<'), "$l: blood group");
			$this->assertTrue(str_contains($h, 'Penicillin') && str_contains($h, 'Pacemaker'));
			$this->assertTrue(str_contains($h, 'noindex'));
			$this->assertTrue(!str_contains($h, 'admin') && !preg_match('/[\w.]+@[\w.]+/', $h), "$l: no account data");
		}
		$this->assertTrue(str_contains(EmergencyPage::html($v, 'de', 'x'), 'Blutgruppe') && str_contains(EmergencyPage::html($v, 'it', 'x'), 'Gruppo sanguigno'));
		$this->assertTrue(str_contains(EmergencyPage::csp(), "default-src 'none'") && !str_contains(EmergencyPage::csp(), 'script-src'));
		$nf = EmergencyPage::notFound();
		$this->assertSame($nf, EmergencyPage::notFound(), 'the neutral 404 is one fixed document');
		$this->assertTrue(!str_contains($nf, 'Anna'));
	}

	public function testMessagesCompleteAndDose(): void {
		foreach (EmergencyMessages::keys() as $k) {
			$this->assertSame(Emergency::LANGS, EmergencyMessages::languages($k), $k);
		}
		$this->assertSame('10 mg', EmergencyMessages::dose(10.0, 'mg', 'en'));
		$this->assertSame('0,5 g', EmergencyMessages::dose(0.5, 'g', 'de'));
		$this->assertSame('1 Tablette', EmergencyMessages::dose(1.0, 'tablet', 'de'));
		$this->assertSame('1000 IU', EmergencyMessages::dose(1000.0, 'iu', 'en'));
		$this->assertSame('', EmergencyMessages::dose(null, 'mg', 'en'));
		$this->assertNull(EmergencyMessages::notification('meds_due', 'en'));
		$this->assertSame('Dein Notfallpass wurde geöffnet', EmergencyMessages::notification('emergency_opened', 'de')[0]);
		$this->assertSame('Your emergency pass was opened', EmergencyMessages::notification('emergency_opened', 'es')[0], 'unsupported language: English');
	}
}
