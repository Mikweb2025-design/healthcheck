<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Tests\Domain;

use OCA\HealthCheck\Domain\Ingest;
use OCA\HealthCheck\Domain\PushDiag;
use OCA\HealthCheck\Tests\TestCase;

class PushDiagTest extends TestCase {
	private const NOW = 1797100000; // 2026-12-12

	public function testSilentWhenPushesArriveButNothingElse(): void {
		$h = 3600;
		// last push yesterday night, the last one with samples 9 days ago: the phone reaches us, Health gives nothing
		$r = PushDiag::silent(self::NOW - 14 * $h, self::NOW - 9 * 86400, self::NOW);
		$this->assertSame(9 * 24, $r['hours']);
		// data came in the last day and a half: all fine
		$this->assertNull(PushDiag::silent(self::NOW - $h, self::NOW - 30 * $h, self::NOW));
		// the phone does not push at all (5 days): that is "not pushing", handled by the stale banner, not "pushing empty"
		$this->assertNull(PushDiag::silent(self::NOW - 5 * 86400, self::NOW - 9 * 86400, self::NOW));
		// the last push is the one with data
		$this->assertNull(PushDiag::silent(self::NOW - 100 * $h, self::NOW - 100 * $h, self::NOW));
		// no push yet / unknown data time
		$this->assertNull(PushDiag::silent(null, null, self::NOW));
		$this->assertNull(PushDiag::silent(self::NOW, null, self::NOW));
	}

	public function testCutOnlyWhenHeartRateAndSleepAreReallyMissing(): void {
		$cut = fn (array $types, ?string $vital, ?string $export = null, int $ago = 3600) =>
			PushDiag::cut($types, self::NOW - $ago, self::NOW, $vital, $export, '2026-12-12', 9);
		$steps = ['steps' => 120, 'flights' => 4];
		$this->assertTrue($cut($steps, null), 'steps only, nothing stored');
		$this->assertTrue($cut($steps, '2026-12-09'), 'steps only, the newest heart rate or sleep is 3 days old');
		// issue #7: the same run, but an Export.zip has heart rate and sleep up to yesterday
		$this->assertTrue(!$cut($steps, '2026-12-11', '2026-12-11'), 'the export has the values');
		$this->assertTrue(!$cut($steps, '2026-12-10'), 'values of the last two days, any channel');
		$this->assertTrue(!$cut($steps, '2026-12-06', '2026-12-06'), 'weekly export: no warning between two exports');
		$this->assertTrue($cut($steps, '2026-12-01', '2026-12-11'), 'a fresh export without heart rate and sleep does not hide it');
		$this->assertTrue($cut($steps, '2026-11-20', '2026-11-20'), 'an old export does not hide it');
		foreach (['heart_rate', 'resting_hr', 'sleep'] as $k) {
			$this->assertTrue(!$cut($steps + [$k => 3], null), $k . ' arrived in the run');
		}
		$this->assertTrue(!$cut([], null), 'no steps: not a cut-off run');
		$this->assertTrue(!$cut($steps, null, null, 5 * 86400), 'the shortcut is no longer in use');
		$this->assertTrue(!PushDiag::cut($steps, null, self::NOW, null, null, '2026-12-12', 9), 'never pushed');
	}

	public function testStandInIsTheEndOfTheNewestDay(): void {
		$tz = new \DateTimeZone('Europe/Rome');
		$this->assertSame((new \DateTimeImmutable('2026-12-04 00:00', $tz))->getTimestamp(), PushDiag::standIn('2026-12-03', $tz));
		$this->assertNull(PushDiag::standIn(null, $tz));
		$this->assertNull(PushDiag::standIn('nonsense', $tz));
	}

	public function testNoticeSaysWhatWasSent(): void {
		$n = PushDiag::notice('it', 1234, ['steps' => 120, 'sleep' => 12, 'heart_rate' => 640, 'flights' => 0]);
		$this->assertTrue(str_starts_with($n, '✓ 1234 misure inviate: '));
		$this->assertTrue(str_contains($n, 'passi 120') && str_contains($n, 'sonno 12') && str_contains($n, 'battito 640'));
		$this->assertTrue(!str_contains($n, 'piani'), 'types without samples are not listed');
		$this->assertTrue(str_contains(PushDiag::notice('de', 5, []), '5 Messwerte gesendet'));
		$this->assertSame('✓ 5 samples sent', PushDiag::notice('xx', 5, []), 'unknown language falls back to English');
	}

	public function testNoticeTellsToReplaceAnOldShortcut(): void {
		$types = ['steps' => 5, 'spo2' => 3];
		$this->assertTrue(str_contains(PushDiag::notice('it', 8, $types, 'shortcut-3'), 'Comando vecchio'));
		$this->assertTrue(str_contains(PushDiag::notice('it', 8, $types, 'shortcut-3'), 'ossigeno 3'));
		foreach (['shortcut-' . PushDiag::SHORTCUT_VERSION, 'shortcut-99', '', 'tasker'] as $c) {
			$this->assertSame('✓ 8 samples sent: steps 5, blood oxygen 3', PushDiag::notice('en', 8, $types, $c), $c);
		}
		$py = (string)file_get_contents(dirname(__DIR__, 2) . '/shortcuts/build_shortcut.py');
		$this->assertTrue(str_contains($py, 'tstring("shortcut-' . PushDiag::SHORTCUT_VERSION . '")'), 'the shipped shortcut is the current one');
		// the name iOS stores, not the label on screen: "Blood Oxygen" finds nothing and stops the run
		$this->assertTrue(str_contains($py, '("spo2", "Oxygen Saturation")'), 'blood oxygen is asked for by its stored name');
	}

	public function testNoticeForAnEmptyRunExplainsTheFix(): void {
		foreach (['de' => 'Kurzbefehle', 'en' => 'Shortcuts', 'it' => 'Comandi rapidi', 'es' => 'Atajos'] as $lang => $word) {
			$n = PushDiag::notice($lang, 0, []);
			$this->assertTrue(str_contains($n, $word), $lang . ' names the place in the settings');
			$this->assertTrue(!str_starts_with($n, '✓'), $lang . ' is not a success message');
		}
	}

	public function testRefusedTokenSaysWhy(): void {
		$t = 'hc_' . str_repeat('aB3', 15);
		foreach ([$t, " $t\n", "«{$t}»", "Token: $t", "https://x.org/apps/healthcheck/api/ingest$t", $t . $t] as $raw) {
			$this->assertSame($t, Ingest::findToken($raw), $raw);
		}
		foreach (['', $t . 'x', substr($t, 0, -1), 'hcr_' . str_repeat('aB3', 15), 'https://x.org/hc_abc'] as $raw) {
			$this->assertNull(Ingest::findToken($raw), $raw);
		}
		foreach (['' => 'empty', 'https://x.org/api/ingest' => 'address', 'hcr_' . str_repeat('aB3', 15) => 'readonly', 'hc_abc' => 'form', $t => 'unknown'] as $raw => $want) {
			$this->assertSame($want, PushDiag::tokenProblem((string)$raw));
			foreach (['de-DE,de;q=0.9', 'en', 'it-IT', 'es', 'fr', ''] as $lang) {
				$n = PushDiag::tokenNotice($lang, (string)$raw);
				$this->assertTrue(mb_strlen($n) > 20 && mb_strlen($n) < 90, 'fits the notification: ' . $n);
				$this->assertStringNotContainsString($t, $n, 'never echoes the token');
			}
		}
		$this->assertStringContainsString('6 Zeichen', PushDiag::tokenNotice('de-DE', 'hc_abc'));
	}

	public function testOldShortcutIsNamedAndTheBodyCarriesTheLine(): void {
		$t = 'hc_' . str_repeat('aB3', 15);
		$body = json_encode(['steps_values' => "1\n2", 'token' => 'https://x.org/apps/healthcheck/api/ingest#' . $t, 'client' => 'shortcut-7']);
		$this->assertSame($t, Ingest::findToken(Ingest::peek($body, 'token')));
		$this->assertSame('shortcut-7', Ingest::peek($body, 'client'));
		$this->assertSame('', Ingest::peek('{"client":7}', 'client'));
		foreach (['de', 'en', 'it', 'es'] as $l) {
			$this->assertStringContainsString('Health Check iPhone', PushDiag::tokenNotice($l, '', 'shortcut-5'));
			$this->assertStringNotContainsString('Health Check iPhone', PushDiag::tokenNotice($l, '', 'shortcut-7'));
		}
	}
}
