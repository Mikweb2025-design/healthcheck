<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Tests\Domain;

use OCA\HealthCheck\Domain\Share;
use OCA\HealthCheck\Domain\Symptoms;
use OCA\HealthCheck\Domain\SymptomsBook;
use OCA\HealthCheck\Domain\SymptomsRepository;
use OCA\HealthCheck\Tests\TestCase;

/** Storage in an array, scoped by user like the database store: lets the tests check ownership and the daily limit without Nextcloud. */
class MemSymptomsRepo implements SymptomsRepository {
	/** @var list<array> */
	public array $rows = [];
	private int $next = 1;

	public function entries(string $uid, string $from, string $to): array {
		$r = array_values(array_filter($this->rows, fn ($e) => $e['uid'] === $uid && $e['day'] >= $from && $e['day'] <= $to));
		usort($r, fn ($a, $b) => [$a['day'], $a['id']] <=> [$b['day'], $b['id']]);
		return array_map(fn ($e) => array_diff_key($e, ['uid' => 1, 'created' => 1, 'updated' => 1]), $r);
	}

	public function find(string $uid, int $id): ?array {
		foreach ($this->rows as $e) {
			if ($e['uid'] === $uid && $e['id'] === $id) {
				return array_diff_key($e, ['uid' => 1, 'created' => 1, 'updated' => 1]);
			}
		}
		return null;
	}

	public function exists(string $uid, string $day, string $region): bool {
		foreach ($this->rows as $e) {
			if ($e['uid'] === $uid && $e['day'] === $day && $e['region'] === $region) {
				return true;
			}
		}
		return false;
	}

	public function upsert(string $uid, array $c, int $now): array {
		foreach ($this->rows as &$e) {
			if ($e['uid'] === $uid && $e['day'] === $c['day'] && $e['region'] === $c['region']) {
				$e = array_merge($e, $c, ['updated' => $now]);
				return array_diff_key($e, ['uid' => 1, 'created' => 1, 'updated' => 1]);
			}
		}
		unset($e);
		$row = ['id' => $this->next++, 'uid' => $uid, 'created' => $now, 'updated' => $now] + $c;
		$this->rows[] = $row;
		return array_diff_key($row, ['uid' => 1, 'created' => 1, 'updated' => 1]);
	}

	public function delete(string $uid, int $id): bool {
		foreach ($this->rows as $i => $e) {
			if ($e['uid'] === $uid && $e['id'] === $id) {
				array_splice($this->rows, $i, 1);
				return true;
			}
		}
		return false;
	}

	public function createdSince(string $uid, int $ts): int {
		return count(array_filter($this->rows, fn ($e) => $e['uid'] === $uid && $e['created'] > $ts));
	}

	public function updatedAt(string $uid): int {
		$m = array_column(array_filter($this->rows, fn ($e) => $e['uid'] === $uid), 'updated');
		return $m === [] ? 0 : max($m);
	}
}

class SymptomsTest extends TestCase {
	private const TODAY = '2026-12-13';
	private const NOW = 1_797_163_200; // 2026-12-13 12:00 UTC

	private function err(array $in): string {
		try {
			Symptoms::clean($in, self::TODAY);
		} catch (\InvalidArgumentException $e) {
			return $e->getMessage();
		}
		return '';
	}

	private function e(int $id, string $day, string $region, int $sev): array {
		return ['id' => $id, 'day' => $day, 'region' => $region, 'kind' => 'pain', 'severity' => $sev, 'note' => null];
	}

	public function testRegionsAreTheContract(): void {
		$this->assertCount(28, Symptoms::REGIONS);
		$this->assertSame(Symptoms::REGIONS, array_values(array_unique(Symptoms::REGIONS)));
		foreach (['head', 'neck', 'shoulder_l', 'chest', 'upper_back', 'lower_back', 'abdomen', 'knee_l', 'knee_r', 'foot_r'] as $r) {
			$this->assertContains($r, Symptoms::REGIONS);
		}
		$this->assertSame(['pain', 'tension', 'ache', 'swelling', 'other'], Symptoms::KINDS);
	}

	public function testCleanAcceptsAValidEntryAndDefaults(): void {
		$c = Symptoms::clean(['region' => 'knee_l', 'severity' => 6], self::TODAY);
		$this->assertSame(['day' => self::TODAY, 'region' => 'knee_l', 'kind' => 'pain', 'severity' => 6, 'note' => null], $c);
		$c = Symptoms::clean(['day' => '2026-12-01', 'region' => 'head', 'kind' => 'ache', 'severity' => '3', 'note' => '  after coffee  '], self::TODAY);
		$this->assertSame(['2026-12-01', 'head', 'ache', 3, 'after coffee'], [$c['day'], $c['region'], $c['kind'], $c['severity'], $c['note']]);
		$this->assertSame(0, Symptoms::clean(['region' => 'head', 'severity' => 0], self::TODAY)['severity']);
		$this->assertSame(10, Symptoms::clean(['region' => 'head', 'severity' => 10], self::TODAY)['severity']);
		$this->assertSame('2000-01-01', Symptoms::clean(['day' => '2000-01-01', 'region' => 'head', 'severity' => 1], self::TODAY)['day']);
		$this->assertSame(self::TODAY, Symptoms::clean(['day' => '', 'region' => 'head', 'severity' => 1], self::TODAY)['day']);
	}

	public function testCleanRejectsAttacks(): void {
		$ok = ['region' => 'knee_l', 'severity' => 5];
		$this->assertSame('region', $this->err(['region' => 'liver'] + $ok));
		$this->assertSame('region', $this->err(['region' => "knee_l'; DROP TABLE hc_symptoms;--", 'severity' => 5]));
		$this->assertSame('region', $this->err(['region' => ['knee_l'], 'severity' => 5]));
		$this->assertSame('region', $this->err(['severity' => 5]));
		$this->assertSame('region', $this->err(['region' => 'KNEE_L', 'severity' => 5]));
		$this->assertSame('severity', $this->err(['region' => 'knee_l', 'severity' => 11]));
		$this->assertSame('severity', $this->err(['region' => 'knee_l', 'severity' => -1]));
		$this->assertSame('severity', $this->err(['region' => 'knee_l', 'severity' => 5.5]));
		$this->assertSame('severity', $this->err(['region' => 'knee_l', 'severity' => '5.5']));
		$this->assertSame('severity', $this->err(['region' => 'knee_l', 'severity' => 'abc']));
		$this->assertSame('severity', $this->err(['region' => 'knee_l', 'severity' => true]));
		$this->assertSame('severity', $this->err(['region' => 'knee_l', 'severity' => [5]]));
		$this->assertSame('severity', $this->err(['region' => 'knee_l']));
		$this->assertSame('kind', $this->err(['kind' => 'cancer'] + $ok));
		$this->assertSame('kind', $this->err(['kind' => ['pain']] + $ok));
		$this->assertSame('day', $this->err(['day' => '2026-12-14'] + $ok), 'tomorrow');
		$this->assertSame('day', $this->err(['day' => '2027-01-01'] + $ok), 'future');
		$this->assertSame('day', $this->err(['day' => '1999-12-31'] + $ok), 'before 2000');
		$this->assertSame('day', $this->err(['day' => '2026-02-30'] + $ok), 'not a date');
		$this->assertSame('day', $this->err(['day' => '13.12.2026'] + $ok));
		$this->assertSame('day', $this->err(['day' => 20261213] + $ok));
		$this->assertSame('day', $this->err(['day' => '2026-12-13 or 1=1'] + $ok));
	}

	public function testNoteLimitsControlCharactersAndHtml(): void {
		$base = ['region' => 'knee_l', 'severity' => 5];
		$this->assertSame('note', $this->err(['note' => "line\nbreak"] + $base));
		$this->assertSame('note', $this->err(['note' => "tab\there"] + $base));
		$this->assertSame('note', $this->err(['note' => "nul\0byte"] + $base));
		$this->assertSame('note', $this->err(['note' => "esc\x1b[31m"] + $base));
		$this->assertSame('note', $this->err(['note' => ['x']] + $base));
		$this->assertSame('note', $this->err(['note' => "bad utf8 \xC3\x28"] + $base));
		$this->assertSame('note', $this->err(['note' => str_repeat('a', 201)] + $base));
		$this->assertSame('', $this->err(['note' => str_repeat('a', 200)] + $base));
		$this->assertSame('', $this->err(['note' => str_repeat('è', 200)] + $base), '200 characters, not bytes');
		$c = Symptoms::clean(['note' => 'sharp <script>alert(1)</script> when <b>kneeling</b>'] + $base, self::TODAY);
		$this->assertStringNotContainsString('<', (string)$c['note']);
		$this->assertStringNotContainsString('script>', (string)$c['note']);
		$this->assertNull(Symptoms::clean(['note' => '   '] + $base, self::TODAY)['note']);
		$this->assertNull(Symptoms::clean(['note' => '<i></i>'] + $base, self::TODAY)['note']);
	}

	public function testDaysParameters(): void {
		$this->assertSame(90, Symptoms::days(null));
		$this->assertSame(90, Symptoms::days('abc'));
		$this->assertSame(7, Symptoms::days(1));
		$this->assertSame(365, Symptoms::days(5000));
		$this->assertSame(30, Symptoms::days('30'));
		$this->assertSame(30, Symptoms::filmDays(30));
		$this->assertSame(90, Symptoms::filmDays(60));
		$this->assertSame(365, Symptoms::filmDays(9999));
		$this->assertSame(30, Symptoms::filmDays(1));
		$this->assertSame(90, Symptoms::filmDays('x'));
	}

	public function testActiveEpisodes(): void {
		$e = [$this->e(1, '2026-12-08', 'knee_l', 5), $this->e(2, '2026-12-10', 'knee_l', 6), $this->e(3, '2026-12-12', 'knee_l', 4),
			$this->e(4, '2026-12-11', 'head', 3), $this->e(5, '2026-12-12', 'head', 0),
			$this->e(6, '2026-12-09', 'neck', 4), // too old: last entry 4 days ago
			$this->e(7, '2026-12-13', 'foot_r', 2)];
		$a = Symptoms::active($e, self::TODAY);
		$this->assertSame(['knee_l', 'foot_r'], array_column($a, 'region'), 'head is closed by 0, neck is stale; ordered by severity');
		$this->assertSame(['region' => 'knee_l', 'since' => '2026-12-08', 'last' => '2026-12-12', 'severity' => 4, 'peak' => 6, 'days' => 5], $a[0]);
		// a gap of more than 3 days starts a new episode; a 0 in the middle too
		$e = [$this->e(1, '2026-12-01', 'knee_l', 9), $this->e(2, '2026-12-12', 'knee_l', 3), $this->e(3, '2026-12-05', 'hip_l', 7), $this->e(4, '2026-12-08', 'hip_l', 0), $this->e(5, '2026-12-13', 'hip_l', 2)];
		$a = array_column(Symptoms::active($e, self::TODAY), null, 'region');
		$this->assertSame('2026-12-12', $a['knee_l']['since']);
		$this->assertSame(3, $a['knee_l']['peak']);
		$this->assertSame('2026-12-13', $a['hip_l']['since'], 'episode after the 0 marker');
		$this->assertSame([], Symptoms::active([], self::TODAY));
		$this->assertSame([], Symptoms::active([$this->e(1, '2026-12-14', 'head', 5)], self::TODAY), 'nothing from the future');
	}

	public function testSummaryAndTrend(): void {
		$e = [];
		$id = 1;
		foreach ([8, 7, 7, 6, 5, 4, 3, 3, 2, 1] as $i => $s) { // knee: getting better, every 3 days
			$e[] = $this->e($id++, \OCA\HealthCheck\Domain\Insights::addDays('2026-10-01', $i * 3), 'knee_l', $s);
		}
		foreach ([3, 3, 4, 6, 7, 8] as $i => $s) { // back: getting worse
			$e[] = $this->e($id++, \OCA\HealthCheck\Domain\Insights::addDays('2026-11-01', $i * 4), 'lower_back', $s);
		}
		foreach ([5, 5, 5, 5, 5, 5] as $i => $s) {
			$e[] = $this->e($id++, \OCA\HealthCheck\Domain\Insights::addDays('2026-11-01', $i * 4), 'chest', $s); // flat
		}
		$e[] = $this->e($id++, '2026-12-10', 'abdomen', 4); // one day: no trend
		$e[] = $this->e($id++, '2026-12-11', 'abdomen', 0);
		$e[] = $this->e($id++, '2026-01-02', 'hand_l', 9); // outside of the window
		$s = array_column(Symptoms::summary($e, '2026-09-14', self::TODAY), null, 'region');
		$this->assertSame('down', $s['knee_l']['trend']);
		$this->assertSame('up', $s['lower_back']['trend']);
		$this->assertSame('flat', $s['chest']['trend']);
		$this->assertNull($s['abdomen']['trend']);
		$this->assertFalse(isset($s['hand_l']));
		$this->assertSame(10, $s['knee_l']['days']);
		$this->assertSame(4.6, $s['knee_l']['avg']);
		$this->assertSame(8, $s['knee_l']['peak']);
		$this->assertSame(['2026-10-01', '2026-10-28'], [$s['knee_l']['first'], $s['knee_l']['last']]);
		$this->assertSame(1, $s['abdomen']['days'], 'the 0 marker is not a day with a complaint');
	}

	public function testFlagsOnlyHeadAndChestRecentAndSevere(): void {
		$e = [$this->e(1, self::TODAY, 'head', 8), $this->e(2, '2026-12-12', 'chest', 9), $this->e(3, self::TODAY, 'knee_l', 10), $this->e(4, '2026-12-11', 'head', 10)];
		$this->assertSame([['region' => 'head', 'severity' => 8], ['region' => 'chest', 'severity' => 9]], Symptoms::flags($e, self::TODAY));
		$this->assertSame([], Symptoms::flags([$this->e(1, self::TODAY, 'head', 7), $this->e(2, '2026-12-11', 'chest', 10)], self::TODAY));
		$this->assertSame([], Symptoms::flags([$this->e(1, self::TODAY, 'abdomen', 10)], self::TODAY));
		$this->assertSame([['region' => 'head', 'severity' => 9]], Symptoms::flags([$this->e(1, '2026-12-12', 'head', 9), $this->e(2, self::TODAY, 'head', 2)], self::TODAY), 'a severe entry of yesterday still counts, even if today is milder');
	}

	public function testFilmHasOneRowPerDayAndJsonObjects(): void {
		$e = [$this->e(1, '2026-12-13', 'knee_l', 6), $this->e(2, '2026-12-13', 'head', 3), $this->e(3, '2026-12-12', 'head', 0), $this->e(4, '2026-11-14', 'neck', 4), $this->e(5, '2026-11-13', 'neck', 9)];
		$f = Symptoms::film($e, self::TODAY, 30);
		$this->assertSame(['from', 'to', 'days'], array_keys($f));
		$this->assertSame(['2026-11-14', '2026-12-13'], [$f['from'], $f['to']]);
		$this->assertCount(30, $f['days']);
		$this->assertSame(['day', 'regions'], array_keys($f['days'][0]));
		$this->assertSame(['neck' => 4], (array)$f['days'][0]['regions']);
		$this->assertSame(['knee_l' => 6, 'head' => 3], (array)$f['days'][29]['regions']);
		$this->assertSame([], (array)$f['days'][28]['regions'], '0 is left out');
		$this->assertSame('{}', json_encode($f['days'][5]['regions']), 'an empty day is an object, not a list');
		$this->assertCount(365, Symptoms::film([], self::TODAY, 365)['days']);
	}

	public function testBookSaveUpsertDeleteAndOwnership(): void {
		$repo = new MemSymptomsRepo();
		$book = new SymptomsBook($repo);
		$a = $book->save('anna', ['region' => 'knee_l', 'severity' => 6, 'note' => 'stairs'], self::TODAY, self::NOW)['entry'];
		$this->assertSame(['id', 'day', 'region', 'kind', 'severity', 'note'], array_keys($a));
		$a2 = $book->save('anna', ['region' => 'knee_l', 'severity' => 4, 'kind' => 'ache'], self::TODAY, self::NOW + 60)['entry'];
		$this->assertSame($a['id'], $a2['id'], 'same day and region: replaced');
		$this->assertSame(4, $a2['severity']);
		$this->assertNull($a2['note']);
		$this->assertCount(1, $repo->rows);
		$b = $book->save('bruno', ['region' => 'knee_l', 'severity' => 9], self::TODAY, self::NOW)['entry'];
		$this->assertCount(2, $repo->rows);

		// A does not see B
		$ov = $book->overview('anna', 90, self::TODAY, [], [], 'UTC');
		$this->assertSame([$a['id']], array_column($ov['entries'], 'id'));
		$this->assertSame(4, $ov['active'][0]['severity']);
		$ovB = $book->overview('bruno', 90, self::TODAY, [], [], 'UTC');
		$this->assertSame([$b['id']], array_column($ovB['entries'], 'id'));
		$this->assertSame(1, count((array)$book->film('anna', 30, self::TODAY)['days'][29]['regions']));
		$this->assertSame(4, ((array)$book->film('anna', 30, self::TODAY)['days'][29]['regions'])['knee_l']);
		$this->assertSame(4, $book->report('anna', 90, self::TODAY, [], [], 'UTC')['regions'][0]['peak']);

		// A cannot delete B's entry, not even by guessing the id
		try {
			$book->delete('anna', $b['id']);
			$this->fail('deleted the entry of someone else');
		} catch (\DomainException $e) {
			$this->assertSame('not_found', $e->getMessage());
		}
		$this->assertCount(2, $repo->rows);
		try {
			$book->delete('anna', 9999);
			$this->fail('deleted an entry that does not exist');
		} catch (\DomainException $e) {
			$this->assertSame('not_found', $e->getMessage());
		}
		$this->assertSame(['deleted' => true], $book->delete('anna', $a['id']));
		$this->assertCount(1, $repo->rows);
		$this->assertSame('bruno', $repo->rows[0]['uid']);
	}

	public function testBookDailyLimitAppliesToNewEntriesOnly(): void {
		$repo = new MemSymptomsRepo();
		$book = new SymptomsBook($repo);
		$n = 0;
		foreach (['2026-10-01', '2026-10-02'] as $day) {
			foreach (Symptoms::REGIONS as $r) {
				if ($n < Symptoms::MAX_NEW_PER_DAY) {
					$book->save('anna', ['day' => $day, 'region' => $r, 'severity' => 3], self::TODAY, self::NOW);
					$n++;
				}
			}
		}
		$this->assertSame(40, $n);
		try {
			$book->save('anna', ['day' => '2026-10-03', 'region' => 'head', 'severity' => 3], self::TODAY, self::NOW + 10);
			$this->fail('41st new entry in 24 hours was accepted');
		} catch (\DomainException $e) {
			$this->assertSame('limit', $e->getMessage());
		}
		$book->save('anna', ['day' => '2026-10-01', 'region' => 'head', 'severity' => 7], self::TODAY, self::NOW + 10); // changing an old entry is fine
		$book->save('bruno', ['region' => 'head', 'severity' => 3], self::TODAY, self::NOW + 10); // the limit is per user
		$book->save('anna', ['day' => '2026-10-03', 'region' => 'head', 'severity' => 3], self::TODAY, self::NOW + 90000); // 25 hours later
		$this->assertTrue(true);
	}

	public function testBookRejectsBadInputBeforeTouchingStorage(): void {
		$repo = new MemSymptomsRepo();
		$book = new SymptomsBook($repo);
		foreach ([['region' => 'x', 'severity' => 1], ['region' => 'head', 'severity' => 11], ['region' => 'head', 'severity' => 1, 'day' => '2030-01-01'], ['region' => 'head', 'severity' => 1, 'note' => "a\nb"]] as $in) {
			try {
				$book->save('anna', $in, self::TODAY, self::NOW);
				$this->fail('accepted ' . json_encode($in));
			} catch (\InvalidArgumentException $e) {
				$this->assertTrue(in_array($e->getMessage(), ['region', 'severity', 'day', 'note'], true));
			}
		}
		$this->assertCount(0, $repo->rows);
	}

	public function testOverviewShapeMatchesTheContract(): void {
		$repo = new MemSymptomsRepo();
		$book = new SymptomsBook($repo);
		$book->save('anna', ['region' => 'head', 'severity' => 8], self::TODAY, self::NOW);
		$ov = $book->overview('anna', 90, self::TODAY, [], [], 'UTC');
		$this->assertSame(['today', 'regions', 'entries', 'active', 'summary', 'triggers', 'flags', 'updated_at'], array_keys($ov));
		$this->assertSame(Symptoms::REGIONS, $ov['regions']);
		$this->assertSame(['ready', 'need', 'have', 'items'], array_keys($ov['triggers']));
		$this->assertFalse($ov['triggers']['ready']);
		$this->assertSame([['region' => 'head', 'severity' => 8]], $ov['flags']);
		$this->assertSame(self::NOW, $ov['updated_at']);
		$this->assertSame(['region', 'since', 'last', 'severity', 'peak', 'days'], array_keys($ov['active'][0]));
		$this->assertSame(['region', 'days', 'avg', 'peak', 'first', 'last', 'trend'], array_keys($ov['summary'][0]));
		$rep = $book->report('anna', 90, self::TODAY, [], [], 'UTC');
		$this->assertSame(['from', 'to', 'regions', 'triggers', 'disclaimer_key'], array_keys($rep));
		$this->assertSame('body.report.disclaimer', $rep['disclaimer_key']);
		$this->assertSame(['region', 'days', 'avg', 'peak', 'first', 'last', 'ongoing', 'trend'], array_keys($rep['regions'][0]));
		$this->assertTrue($rep['regions'][0]['ongoing']);
		// the window is cut to ?days= while the entries before it still count for episodes
		$book->save('anna', ['day' => '2026-09-01', 'region' => 'neck', 'severity' => 4], self::TODAY, self::NOW);
		$this->assertSame(['head'], array_column($book->overview('anna', 7, self::TODAY, [], [], 'UTC')['entries'], 'region'));
		$this->assertSame(['neck', 'head'], array_column($book->overview('anna', 120, self::TODAY, [], [], 'UTC')['entries'], 'region'));
	}

	public function testShareScopeSymptomsIsOptInOnly(): void {
		$this->assertContains('symptoms', Share::SCOPES);
		$data = ['period' => ['days' => 30], 'rings' => [1], 'symptoms' => ['regions' => []], 'report' => ['x' => 1], 'labs' => ['y' => 1], 'meds' => ['z' => 1]];
		$this->assertTrue(array_key_exists('symptoms', Share::filter($data, ['symptoms'])));
		foreach ([['overview', 'report', 'labs', 'meds'], ['overview'], ['report']] as $scopes) {
			$this->assertFalse(array_key_exists('symptoms', Share::filter($data, $scopes)), 'only with its own scope: ' . implode(',', $scopes));
		}
		$c = Share::clean(['scopes' => ['overview', 'symptoms'], 'expiry' => '7'], 1_795_000_000);
		$this->assertSame(['overview', 'symptoms'], $c['scopes']);
		// default share creation without scopes stays impossible: nothing is included implicitly
		try {
			Share::clean(['expiry' => '7'], 1_795_000_000);
			$this->fail('a link without scopes was accepted');
		} catch (\InvalidArgumentException $e) {
			$this->assertSame('scopes', $e->getMessage());
		}
	}

	public function testNothingOfTheDiaryReachesOtherChannelsInTheCode(): void {
		// static guard: the body map services are only referenced by their own controller, the data service (export, share, delete), the listener and the visit brief service (the person's own brief, never sent anywhere)
		$root = dirname(__DIR__, 2) . '/lib';
		$allowed = ['Controller/BodyController.php', 'Service/DataService.php', 'Listener/UserDeletedListener.php', 'Service/SymptomsService.php', 'Service/SymptomsStore.php', 'Domain/SymptomsBook.php', 'Domain/SymptomsRepository.php', 'Service/BriefService.php'];
		$it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
		foreach ($it as $f) {
			if ($f->getExtension() !== 'php') {
				continue;
			}
			$rel = substr($f->getPathname(), strlen($root) + 1);
			$src = (string)file_get_contents($f->getPathname());
			if (!in_array($rel, $allowed, true) && !str_starts_with($rel, 'Migration/') && (str_contains($src, 'SymptomsService') || str_contains($src, 'SymptomsStore') || str_contains($src, 'SymptomsBook'))) {
				$this->fail($rel . ' uses the body map');
			}
		}
		$data = (string)file_get_contents($root . '/Service/DataService.php');
		$this->assertSame(3, substr_count($data, '$this->symptoms->'), 'share section, export, delete: nothing else (no AI context, summary, webhook)');
		$this->assertTrue(true);
	}
}
