<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Tests\Domain;

use OCA\HealthCheck\Domain\Insights;
use OCA\HealthCheck\Domain\Labs;
use OCA\HealthCheck\Domain\VisitBrief;
use OCA\HealthCheck\Tests\TestCase;

/** Visit brief: every source with made-up inputs, the ranking, the limit, honest "nothing stood out", validation and the privacy rules. */
class VisitBriefTest extends TestCase {
	private const TODAY = '2026-12-17';

	/** daily rows from $from to TODAY; $fn(day index, day) returns the columns */
	private function rows(string $from, callable $fn): array {
		$out = [];
		for ($d = $from, $i = 0; $d <= self::TODAY; $d = Insights::addDays($d, 1), $i++) {
			$out[] = ['day' => $d] + $fn($i, $d);
		}
		return $out;
	}

	/** build() with only one source switched on */
	private function one(string $src, array $in, ?string $since = null): array {
		return VisitBrief::build($in + ['today' => self::TODAY, 'since' => $since, 'enabled' => [$src]]);
	}

	private function kinds(array $b): array {
		return array_column($b['findings'], 'kind');
	}

	private function find(array $b, string $kind): array {
		foreach ($b['findings'] as $f) {
			if ($f['kind'] === $kind) {
				return $f;
			}
		}
		$this->fail('no finding ' . $kind . ' in ' . json_encode($this->kinds($b)));
	}

	// ---- period -------------------------------------------------------------------------------------------------------------

	public function testPeriodDefaultsToNinetyDays(): void {
		$p = VisitBrief::period(null, self::TODAY);
		$this->assertSame('2026-09-19', $p['from']);
		$this->assertSame(90, $p['days']);
		$this->assertTrue($p['default']);
		$this->assertNull($p['since']);
		$p = VisitBrief::period('2026-11-17', self::TODAY);
		$this->assertSame(31, $p['days']);
		$this->assertFalse($p['default']);
		$this->assertSame('2026-11-17', $p['since']);
		$p = VisitBrief::period('2026-12-17', self::TODAY);
		$this->assertSame(1, $p['days']);
	}

	public function testPeriodIsCutAtThreeYears(): void {
		$p = VisitBrief::period('2001-01-01', self::TODAY);
		$this->assertSame(VisitBrief::MAX_DAYS, $p['days']);
		$this->assertTrue($p['clamped']);
		$this->assertFalse(VisitBrief::period('2026-11-01', self::TODAY)['clamped']);
	}

	public function testSinceParameterIsStrict(): void {
		$this->assertNull(VisitBrief::sinceParam(null, self::TODAY));
		$this->assertNull(VisitBrief::sinceParam('', self::TODAY));
		$this->assertSame('2026-10-01', VisitBrief::sinceParam('2026-10-01', self::TODAY));
		foreach (['2026-12-18', '1999-12-31', '2026-02-30', '17.12.2026', '2026-1-1', 'x', '2026-10-01 00:00', ['2026-10-01'], 20261001] as $bad) {
			try {
				VisitBrief::sinceParam($bad, self::TODAY);
				$this->fail('accepted ' . json_encode($bad));
			} catch (\InvalidArgumentException $e) {
				$this->assertSame('since', $e->getMessage());
			}
		}
	}

	// ---- validation and limits ---------------------------------------------------------------------------------------------------

	private function bad(callable $fn, string $field): void {
		try {
			$fn();
		} catch (\InvalidArgumentException $e) {
			$this->assertSame($field, $e->getMessage());
			return;
		}
		$this->fail('accepted invalid ' . $field);
	}

	public function testSettingsValidation(): void {
		$s = VisitBrief::blank();
		$this->assertSame(VisitBrief::SOURCES, $s['sources']);
		$s = VisitBrief::applyPrefs($s, ['lastVisit' => '2026-10-05', 'nextVisit' => '2027-01-12', 'reason' => 'Check-up', 'sources' => ['labs', 'warn']], self::TODAY);
		$this->assertSame(['lastVisit' => '2026-10-05', 'nextVisit' => '2027-01-12', 'reason' => 'Check-up', 'sources' => ['warn', 'labs'], 'questions' => [], 'notes' => ''], $s, 'sources in fixed order');
		// keys that are not sent stay
		$s2 = VisitBrief::applyPrefs($s, ['reason' => 'Follow-up'], self::TODAY);
		$this->assertSame('2026-10-05', $s2['lastVisit']);
		// "" and null clear a date
		$s3 = VisitBrief::applyPrefs($s, ['lastVisit' => '', 'nextVisit' => null], self::TODAY);
		$this->assertNull($s3['lastVisit']);
		$this->assertNull($s3['nextVisit']);
		$this->bad(fn () => VisitBrief::applyPrefs($s, ['lastVisit' => '2026-12-18'], self::TODAY), 'lastVisit'); // not in the future
		$this->bad(fn () => VisitBrief::applyPrefs($s, ['lastVisit' => '1999-01-01'], self::TODAY), 'lastVisit');
		$this->bad(fn () => VisitBrief::applyPrefs($s, ['lastVisit' => '2026-02-29'], self::TODAY), 'lastVisit');
		$this->bad(fn () => VisitBrief::applyPrefs($s, ['lastVisit' => 12345], self::TODAY), 'lastVisit');
		$this->bad(fn () => VisitBrief::applyPrefs($s, ['nextVisit' => 'soon'], self::TODAY), 'nextVisit');
		$this->bad(fn () => VisitBrief::applyPrefs($s, ['nextVisit' => '2031-01-01'], self::TODAY), 'nextVisit'); // more than three years away
		$this->bad(fn () => VisitBrief::applyPrefs($s, ['reason' => str_repeat('a', 81)], self::TODAY), 'reason');
		$this->bad(fn () => VisitBrief::applyPrefs($s, ['reason' => ['x']], self::TODAY), 'reason');
		$this->assertSame(str_repeat('ä', 80), VisitBrief::applyPrefs($s, ['reason' => str_repeat('ä', 80)], self::TODAY)['reason'], '80 characters, counted as characters');
		$this->assertSame('bold text', VisitBrief::applyPrefs($s, ['reason' => "<b>bold</b>\u{202E}\t text"], self::TODAY)['reason'], 'tags, control and bidi characters are removed');
		$this->bad(fn () => VisitBrief::applyPrefs($s, ['sources' => ['labs', 'nope']], self::TODAY), 'sources');
		$this->bad(fn () => VisitBrief::applyPrefs($s, ['sources' => 'labs'], self::TODAY), 'sources');
		$this->bad(fn () => VisitBrief::applyPrefs($s, ['sources' => ['a' => 'labs']], self::TODAY), 'sources');
		$this->assertSame(['labs'], VisitBrief::applyPrefs($s, ['sources' => ['labs', 'labs']], self::TODAY)['sources'], 'no duplicates');
		$this->assertSame([], VisitBrief::applyPrefs($s, ['sources' => []], self::TODAY)['sources'], 'all switched off is allowed');
	}

	public function testQuestionsAndLimits(): void {
		$s = VisitBrief::blank();
		$s = VisitBrief::addQuestion($s, '  Is  this   normal? ');
		$this->assertSame([['text' => 'Is this normal?', 'asked' => false]], $s['questions']);
		$this->assertSame(160, mb_strlen(VisitBrief::addQuestion(VisitBrief::blank(), str_repeat('é', 160))['questions'][0]['text']));
		$this->bad(fn () => VisitBrief::addQuestion(VisitBrief::blank(), str_repeat('é', 161)), 'text');
		$this->bad(fn () => VisitBrief::addQuestion(VisitBrief::blank(), '   '), 'text');
		$this->bad(fn () => VisitBrief::addQuestion(VisitBrief::blank(), '<i></i>'), 'text');
		$this->bad(fn () => VisitBrief::addQuestion(VisitBrief::blank(), null), 'text');
		$this->bad(fn () => VisitBrief::addQuestion(VisitBrief::blank(), 42), 'text');
		$s = VisitBrief::blank();
		for ($i = 1; $i <= 20; $i++) {
			$s = VisitBrief::addQuestion($s, 'Question ' . $i);
		}
		$this->assertCount(20, $s['questions']);
		try {
			VisitBrief::addQuestion($s, 'one too many');
			$this->fail('21st question accepted');
		} catch (\DomainException $e) {
			$this->assertSame('limit', $e->getMessage());
		}
		// tick, edit, delete
		$s = VisitBrief::updateQuestion($s, 1, ['asked' => true]);
		$this->assertTrue($s['questions'][1]['asked']);
		$this->assertSame('Question 2', $s['questions'][1]['text']);
		$s = VisitBrief::updateQuestion($s, 1, ['asked' => false, 'text' => 'Changed']);
		$this->assertFalse($s['questions'][1]['asked']);
		$this->assertSame('Changed', $s['questions'][1]['text']);
		$this->bad(fn () => VisitBrief::updateQuestion($s, 1, ['asked' => 'yes']), 'asked');
		$this->bad(fn () => VisitBrief::updateQuestion($s, 1, ['asked' => 1]), 'asked');
		$this->bad(fn () => VisitBrief::updateQuestion($s, 1, ['text' => '']), 'text');
		foreach ([20, 99, -1] as $idx) {
			try {
				VisitBrief::updateQuestion($s, $idx, ['asked' => true]);
				$this->fail('idx ' . $idx);
			} catch (\DomainException $e) {
				$this->assertSame('not_found', $e->getMessage());
			}
		}
		$s = VisitBrief::deleteQuestion($s, 0);
		$this->assertCount(19, $s['questions']);
		$this->assertSame('Changed', $s['questions'][0]['text']);
		try {
			VisitBrief::deleteQuestion($s, 19);
			$this->fail('delete beyond the end');
		} catch (\DomainException $e) {
			$this->assertSame('not_found', $e->getMessage());
		}
		$s = VisitBrief::addQuestion($s, 'Room again');
		$this->assertCount(20, $s['questions']);
	}

	public function testNotes(): void {
		$s = VisitBrief::setNotes(VisitBrief::blank(), "Line one\r\n\r\n\r\n\r\nLine <b>two</b>\u{0007}  end\n");
		$this->assertSame("Line one\n\nLine two end", $s['notes'], 'line breaks kept, at most one empty line, control characters and tags removed');
		$this->assertSame(1000, mb_strlen(VisitBrief::setNotes(VisitBrief::blank(), str_repeat('ö', 1000))['notes']));
		$this->bad(fn () => VisitBrief::setNotes(VisitBrief::blank(), str_repeat('ö', 1001)), 'notes');
		$this->bad(fn () => VisitBrief::setNotes(VisitBrief::blank(), ['x']), 'notes');
		$this->bad(fn () => VisitBrief::setNotes(VisitBrief::blank(), 5), 'notes');
		$this->assertSame('', VisitBrief::setNotes($s, null)['notes'], 'null clears');
		$this->assertSame('', VisitBrief::setNotes($s, '')['notes']);
	}

	public function testLoadIsTolerantAndRoundTrips(): void {
		$this->assertSame(VisitBrief::blank(), VisitBrief::load(null));
		$this->assertSame(VisitBrief::blank(), VisitBrief::load(''));
		$this->assertSame(VisitBrief::blank(), VisitBrief::load('{not json'));
		$this->assertSame(VisitBrief::blank(), VisitBrief::load('"text"'));
		$s = VisitBrief::applyPrefs(VisitBrief::blank(), ['lastVisit' => '2026-10-05', 'reason' => 'Äpfel & Birnen', 'sources' => ['meds']], self::TODAY);
		$s = VisitBrief::addQuestion($s, 'Frage 1 – ünïcode');
		$s = VisitBrief::updateQuestion($s, 0, ['asked' => true]);
		$s = VisitBrief::setNotes($s, "a\nb");
		$this->assertSame($s, VisitBrief::load(VisitBrief::encode($s)));
		$this->assertSame($s, VisitBrief::exportDoc(VisitBrief::encode($s)), 'the export carries exactly what is stored');
		// damaged parts fall back one by one, nothing breaks
		$q = array_fill(0, 30, ['text' => 'q', 'asked' => true]);
		$l = VisitBrief::load((string)json_encode(['lastVisit' => '2026-99-99', 'nextVisit' => '2027-01-01', 'reason' => str_repeat('x', 200), 'sources' => ['bogus'], 'questions' => array_merge($q, [['text' => '', 'asked' => false]]), 'notes' => str_repeat('n', 5000)]));
		$this->assertNull($l['lastVisit']);
		$this->assertSame('2027-01-01', $l['nextVisit']);
		$this->assertSame(80, mb_strlen($l['reason']));
		$this->assertSame(VisitBrief::SOURCES, $l['sources']);
		$this->assertCount(20, $l['questions']);
		$this->assertSame(1000, mb_strlen($l['notes']));
		$l = VisitBrief::load((string)json_encode(['questions' => [['text' => 'ok', 'asked' => 'true'], 'junk', ['text' => 7]]]));
		$this->assertSame([['text' => 'ok', 'asked' => false]], $l['questions'], 'asked only counts when it is the boolean true');
	}

	// ---- early warning ------------------------------------------------------------------------------------------------------------

	public function testEarlyWarningEpisodes(): void {
		$w = ['newestDay' => self::TODAY, 'episodes' => ['count' => 3, 'list' => [['from' => '2026-08-01', 'to' => '2026-08-05', 'peak' => 2.0], ['from' => '2026-11-20', 'to' => '2026-11-23', 'peak' => 2.1], ['from' => '2026-12-10', 'to' => '2026-12-14', 'peak' => 2.4]]]];
		$b = $this->one('warn', ['warn' => $w], '2026-11-01');
		$f = $this->find($b, 'warn_episode');
		$this->assertSame(75, $f['priority']);
		$this->assertSame(2, $f['params']['n'], 'only the two episodes inside the period');
		$this->assertSame('2026-12-10', $f['params']['from']);
		$this->assertSame('2026-12-14', $f['params']['to']);
		$this->assertSame(5, $f['params']['days']);
		$this->assertSame('#warn', $f['link']);
		$this->assertSame('brief.f.warn_episode.t', $f['title']);
		$this->assertSame('brief.f.warn_episode.x', $f['text']);
		// a period that starts after the last episode: nothing, but checked
		$b = $this->one('warn', ['warn' => $w], '2026-12-15');
		$this->assertTrue($b['empty']);
		$this->assertSame(1, $b['checked']['sources']);
		// no data at all: not checked
		$this->assertSame(0, $this->one('warn', ['warn' => null])['checked']['sources']);
		$this->assertSame(0, $this->one('warn', ['warn' => ['newestDay' => null, 'episodes' => ['list' => []]]])['checked']['sources']);
	}

	// ---- blood work ---------------------------------------------------------------------------------------------------------------

	private function labs(array $res, string $sex = 'm'): array {
		$flat = [];
		$id = 1;
		foreach ($res as [$day, $analyte, $value]) {
			$flat[] = ['day' => $day, 'analyte' => $analyte, 'value' => (float)$value, 'unit' => Labs::catalogue()[$analyte]['canonical'], 'refLow' => null, 'refHigh' => null, 'id' => $id++];
		}
		return Labs::evaluate($flat, $sex, 1980, 'conv', 'en')['analytes'];
	}

	public function testLabsRanking(): void {
		$an = $this->labs([['2026-03-01', 'ldl', 120], ['2026-12-01', 'ldl', 160], ['2026-12-01', 'tsh', 4.2], ['2026-06-01', 'glucose', 110], ['2026-12-01', 'glucose', 92], ['2026-06-01', 'hdl', 50], ['2026-12-01', 'hdl', 70]]);
		$b = $this->one('labs', ['labs' => $an], '2026-10-01');
		$by = [];
		foreach ($b['findings'] as $f) {
			$by[$f['kind']] = $f;
		}
		$this->assertSame(80, $by['lab_high_prev']['priority']);
		$this->assertSame(64, $by['lab_high']['priority'], 'slightly outside the range');
		$this->assertSame(46, $by['lab_move']['priority']);
		$this->assertSame(40, $by['lab_back']['priority']);
		$p = array_column($b['findings'], 'priority');
		$sorted = $p;
		rsort($sorted);
		$this->assertSame($sorted, $p, 'sorted by priority');
		$ldl = $by['lab_high_prev'];
		$this->assertSame(160.0, $ldl['params']['value']);
		$this->assertSame(120.0, $ldl['params']['prev']);
		$this->assertSame('2026-03-01', $ldl['params']['prevDay']);
		$this->assertSame('mg/dL', $ldl['params']['unit']);
		$this->assertSame(130.0, $ldl['params']['high']);
		$this->assertNull($ldl['params']['low']);
		$this->assertSame('labs:ldl', $ldl['id']);
		$this->assertSame('#blood', $ldl['link']);
		$this->assertNull($by['lab_high']['params']['prev'], 'first value of tsh: no previous');
		$this->assertSame(40.0, $by['lab_move']['params']['pct']);
		$this->assertSame(0, $b['more']);
	}

	public function testLabsSkipValuesBeforeThePeriodAndInRangeSteadyValues(): void {
		$an = $this->labs([['2026-01-10', 'crp', 9.0], ['2026-06-01', 'hba1c', 5.1], ['2026-12-01', 'hba1c', 5.2], ['2026-12-01', 'ferritin', 100]]);
		$b = $this->one('labs', ['labs' => $an], '2026-10-01');
		$this->assertSame([], $b['findings']);
		$this->assertTrue($b['empty']);
		$this->assertSame(1, $b['checked']['sources'], 'there were results, so the source was checked');
		$b = $this->one('labs', ['labs' => $an], '2025-12-01');
		$this->assertSame(['lab_high'], $this->kinds($b), 'with a longer period the old high crp counts');
		$this->assertSame(0, $this->one('labs', ['labs' => []])['checked']['sources']);
	}

	public function testLabsLowAndOwnReference(): void {
		$flat = [['day' => '2026-12-05', 'analyte' => 'ferritin', 'value' => 12.0, 'unit' => 'ng/mL', 'refLow' => 30.0, 'refHigh' => 200.0, 'id' => 1]];
		$an = Labs::evaluate($flat, '', null, 'conv', 'en')['analytes'];
		$b = $this->one('labs', ['labs' => $an], '2026-12-01');
		$f = $this->find($b, 'lab_low');
		$this->assertSame(80, $f['priority']);
		$this->assertSame(30.0, $f['params']['low']);
		// custom analyte without any reference: no finding out of nothing
		$flat = [['day' => '2026-12-05', 'analyte' => 'c:Zinc', 'value' => 99.0, 'unit' => 'µg/dL', 'refLow' => null, 'refHigh' => null, 'id' => 2]];
		$this->assertSame([], $this->one('labs', ['labs' => Labs::evaluate($flat, '', null, 'conv', 'en')['analytes']], '2026-12-01')['findings']);
	}

	// ---- medications ------------------------------------------------------------------------------------------------------------------

	private function med(array $o = []): array {
		return $o + ['id' => 1, 'name' => 'Alpha', 'sched' => 'daily', 'startDay' => '2025-01-01', 'endDay' => null, 'taken' => 0, 'decided' => 0, 'refill' => null];
	}

	public function testMedications(): void {
		$items = [
			$this->med(['id' => 1, 'name' => 'Started', 'startDay' => '2026-11-20']),
			$this->med(['id' => 2, 'name' => 'Ended', 'endDay' => '2026-12-01']),
			$this->med(['id' => 3, 'name' => 'Skipper', 'taken' => 14, 'decided' => 30]),
			$this->med(['id' => 4, 'name' => 'Steady', 'taken' => 29, 'decided' => 30]),
			$this->med(['id' => 5, 'name' => 'Few doses', 'taken' => 2, 'decided' => 9]),
			$this->med(['id' => 6, 'name' => 'Low stock', 'refill' => ['low' => true, 'empty' => false, 'daysLeft' => 4]]),
			$this->med(['id' => 7, 'name' => 'No stock', 'refill' => ['low' => true, 'empty' => true, 'daysLeft' => 0]]),
			$this->med(['id' => 8, 'name' => 'Old', 'startDay' => '2024-01-01', 'endDay' => '2025-05-01']),
			$this->med(['id' => 9, 'name' => 'Future', 'startDay' => '2027-01-01']),
			$this->med(['id' => 10, 'name' => 'As needed', 'sched' => 'prn', 'taken' => 3, 'decided' => 20]),
			$this->med(['id' => 11, 'name' => 'Ended stock', 'endDay' => '2026-12-01', 'refill' => ['low' => true, 'empty' => true, 'daysLeft' => 0]]),
		];
		$b = $this->one('meds', ['meds' => $items], '2026-11-01');
		$by = [];
		foreach ($b['findings'] as $f) {
			$by[$f['id']] = $f;
		}
		$this->assertSame(['meds:adherence:3', 'meds:end:11', 'meds:end:2', 'meds:refill:6', 'meds:refill:7', 'meds:start:1'], array_keys($by) === [] ? [] : (function () use ($by) {
			$k = array_keys($by);
			sort($k);
			return $k;
		})(), 'one finding per fact, nothing for steady, few doses, old, future, as needed or an ended course with stock');
		$this->assertSame('med_start', $by['meds:start:1']['kind']);
		$this->assertSame(60, $by['meds:start:1']['priority']);
		$this->assertSame(['name' => 'Started', 'day' => '2026-11-20'], $by['meds:start:1']['params']);
		$this->assertSame('med_end', $by['meds:end:2']['kind']);
		$this->assertSame(52, $by['meds:end:2']['priority']);
		$this->assertSame(['name' => 'Skipper', 'pct' => 47, 'taken' => 14, 'total' => 30], $by['meds:adherence:3']['params']);
		$this->assertSame(58, $by['meds:adherence:3']['priority']);
		$this->assertSame('med_refill', $by['meds:refill:6']['kind']);
		$this->assertSame(4, $by['meds:refill:6']['params']['days']);
		$this->assertSame('med_empty', $by['meds:refill:7']['kind']);
		$this->assertSame(62, $by['meds:refill:7']['priority']);
		$this->assertSame('#meds', $by['meds:start:1']['link']);
		$this->assertSame(1, $b['checked']['sources']);
		$this->assertSame(0, $this->one('meds', ['meds' => []])['checked']['sources']);
	}

	// ---- body map --------------------------------------------------------------------------------------------------------------------

	private function region(string $r, int $days, float $avg, int $peak, bool $ongoing): array {
		return ['region' => $r, 'days' => $days, 'avg' => $avg, 'peak' => $peak, 'first' => '2026-11-10', 'last' => '2026-12-16', 'ongoing' => $ongoing, 'trend' => null];
	}

	public function testBodyMap(): void {
		$report = ['regions' => [
			$this->region('lower_back', 20, 5.5, 8, true), $this->region('neck', 12, 3.0, 4, true), $this->region('knee_l', 2, 2.0, 3, true), $this->region('head', 3, 6.0, 7, false),
			$this->region('hand_r', 1, 8.0, 8, false), $this->region('chest', 5, 4.0, 5, false),
		], 'triggers' => ['ready' => false, 'items' => []]];
		$b = $this->one('body', ['body' => $report]);
		$ids = array_column($b['findings'], 'id');
		$this->assertSame(['body:body_strong:head', 'body:body_strong:lower_back', 'body:body_ongoing:neck'], $ids, 'strong (70) before ongoing (66), equal priorities by id; one day of 8 is no finding; capped at 3 areas');
		$f = $b['findings'][1];
		$this->assertSame(70, $f['priority']);
		$this->assertSame(['region' => 'lower_back', 'days' => 20, 'avg' => 5.5, 'peak' => 8, 'first' => '2026-11-10', 'last' => '2026-12-16'], $f['params']);
		$this->assertSame('#body', $f['link']);
		$this->assertSame(66, $b['findings'][2]['priority']);
	}

	public function testBodyTriggersOnlyWhenReady(): void {
		$items = [
			['region' => 'any', 'factor' => 'sleep_short', 'with' => ['n' => 10, 'rate' => 0.6], 'without' => ['n' => 20, 'rate' => 0.15], 'lift' => 4.0],
			['region' => 'neck', 'factor' => 'load_high', 'with' => ['n' => 8, 'rate' => 0.5], 'without' => ['n' => 22, 'rate' => 0.18], 'lift' => 2.7],
			['region' => 'head', 'factor' => 'rhr_high', 'with' => ['n' => 6, 'rate' => 0.5], 'without' => ['n' => 24, 'rate' => 0.2], 'lift' => 2.5],
		];
		$b = $this->one('body', ['body' => ['regions' => [], 'triggers' => ['ready' => false, 'items' => $items]]]);
		$this->assertSame([], $b['findings'], 'not ready: nothing, whatever the items say');
		$this->assertSame(0, $b['checked']['sources']);
		$b = $this->one('body', ['body' => ['regions' => [], 'triggers' => ['ready' => true, 'items' => $items]]]);
		$this->assertSame(['body_trigger_any', 'body_trigger_one'], $this->kinds($b), 'at most the two strongest patterns');
		$this->assertSame(['factor' => 'sleep_short', 'region' => 'any', 'a' => 6, 'b' => 10, 'c' => 3, 'd' => 20], $b['findings'][0]['params']);
		$this->assertSame(45, $b['findings'][0]['priority']);
		$this->assertSame(1, $b['checked']['sources']);
		$this->assertSame(0, $this->one('body', ['body' => null])['checked']['sources']);
	}

	// ---- weight ----------------------------------------------------------------------------------------------------------------------

	public function testWeight(): void {
		$rows = $this->rows('2026-09-01', fn ($i) => $i % 10 === 0 ? ['weight' => 80.0 + $i * 0.04] : ['weight' => null]); // 80.0 ... +3.5 kg over 88 days
		$b = $this->one('weight', ['rows' => $rows]);
		$f = $this->find($b, 'weight_up');
		$this->assertSame(55, $f['priority']);
		$this->assertTrue($f['params']['kg'] >= 2.0 && $f['params']['kg'] <= 3.6, 'kg ' . $f['params']['kg']);
		$this->assertSame('#today', $f['link']);
		// loss as a percentage: 55 kg -> 53.2 = -1.8 kg but -3.3 %
		$rows = $this->rows('2026-10-01', fn ($i, $d) => in_array($d, ['2026-10-01', '2026-10-15', '2026-11-20', '2026-12-10'], true) ? ['weight' => $d < '2026-11-01' ? 55.0 : 53.2] : ['weight' => null]);
		$f = $this->find($this->one('weight', ['rows' => $rows]), 'weight_down');
		$this->assertTrue($f['params']['pct'] <= -3.0 && $f['params']['kg'] > -2.0);
		// below both thresholds: nothing
		$rows = $this->rows('2026-10-01', fn ($i, $d) => in_array($d, ['2026-10-01', '2026-11-10', '2026-12-10'], true) ? ['weight' => $d < '2026-11-01' ? 70.0 : 71.5] : ['weight' => null]);
		$b = $this->one('weight', ['rows' => $rows]);
		$this->assertSame([], $b['findings']);
		$this->assertSame(1, $b['checked']['sources']);
	}

	public function testWeightNeedsThreeWeighIns(): void {
		$rows = $this->rows('2026-10-01', fn ($i, $d) => in_array($d, ['2026-10-01', '2026-12-10'], true) ? ['weight' => $d < '2026-11-01' ? 70.0 : 78.0] : ['weight' => null]);
		$b = $this->one('weight', ['rows' => $rows]);
		$this->assertSame([], $b['findings'], 'two weigh-ins say nothing, however far apart');
		$this->assertSame(1, $b['checked']['sources']);
		// weigh-ins before the period do not count
		$rows = $this->rows('2026-06-01', fn ($i, $d) => in_array($d, ['2026-06-01', '2026-06-10', '2026-06-20', '2026-12-10', '2026-12-12'], true) ? ['weight' => $d < '2026-07-01' ? 70.0 : 78.0] : ['weight' => null]);
		$this->assertSame([], $this->one('weight', ['rows' => $rows], '2026-12-01')['findings']);
		$this->assertSame(0, $this->one('weight', ['rows' => $this->rows('2026-12-01', fn () => ['weight' => null])])['checked']['sources']);
	}

	// ---- blood pressure and glucose -------------------------------------------------------------------------------------------------

	private function bp(string $day, float $sys, float $dia): array {
		return ['id' => 1, 'kind' => 'bp', 'day' => $day, 'ts' => 1, 'sys' => $sys, 'dia' => $dia, 'pulse' => null, 'value' => null, 'context' => null, 'source' => null, 'manual' => true];
	}

	private function gl(string $day, float $mg, ?string $ctx = null): array {
		return ['id' => 1, 'kind' => 'glucose', 'day' => $day, 'ts' => 1, 'sys' => null, 'dia' => null, 'pulse' => null, 'value' => $mg, 'context' => $ctx, 'source' => null, 'manual' => true];
	}

	public function testBloodPressure(): void {
		$m = [$this->bp('2026-12-01', 150, 95), $this->bp('2026-12-05', 148, 92), $this->bp('2026-12-09', 172, 104), $this->bp('2026-12-12', 144, 90), $this->bp('2026-06-01', 190, 120)];
		$b = $this->one('vitals', ['measures' => $m], '2026-11-20');
		$this->assertSame(['bp_high', 'bp_peak'], $this->kinds($b));
		$h = $this->find($b, 'bp_high');
		$this->assertSame(['sys' => 154, 'dia' => 95, 'n' => 4, 'cat' => 'grade1'], $h['params'], 'the reading from June is outside the period');
		$p = $this->find($b, 'bp_peak');
		$this->assertSame(['count' => 1, 'n' => 4, 'sys' => 172, 'dia' => 104, 'day' => '2026-12-09'], $p['params']);
		$this->assertSame(66, $h['priority']);
		$this->assertSame(62, $p['priority']);
		// high normal on average
		$b = $this->one('vitals', ['measures' => [$this->bp('2026-12-01', 132, 84), $this->bp('2026-12-05', 134, 86), $this->bp('2026-12-09', 136, 84)]], '2026-11-20');
		$this->assertSame(['bp_elevated'], $this->kinds($b));
		$this->assertSame(50, $b['findings'][0]['priority']);
		// low readings
		$b = $this->one('vitals', ['measures' => [$this->bp('2026-12-01', 118, 76), $this->bp('2026-12-05', 86, 52), $this->bp('2026-12-09', 117, 75)]], '2026-11-20');
		$this->assertSame(['bp_low'], $this->kinds($b));
		// a normal average with nothing standing out: no finding
		$b = $this->one('vitals', ['measures' => [$this->bp('2026-12-01', 118, 76), $this->bp('2026-12-05', 122, 78), $this->bp('2026-12-09', 117, 75)]], '2026-11-20');
		$this->assertSame([], $b['findings']);
		$this->assertTrue($b['empty']);
		$this->assertSame(1, $b['checked']['sources']);
	}

	public function testVitalsNeedThreeReadings(): void {
		$b = $this->one('vitals', ['measures' => [$this->bp('2026-12-01', 190, 120), $this->bp('2026-12-05', 185, 115), $this->gl('2026-12-02', 260), $this->gl('2026-12-03', 55)]], '2026-11-20');
		$this->assertSame([], $b['findings'], 'two readings are not enough, however extreme');
		$this->assertSame(1, $b['checked']['sources'], 'but there was something to look at');
		$this->assertSame(0, $this->one('vitals', ['measures' => [], 'rows' => []])['checked']['sources']);
	}

	public function testBloodPressureFromDailyValuesWhenThereAreFewReadings(): void {
		$rows = $this->rows('2026-11-25', fn ($i) => ['bp_sys' => 146.0, 'bp_dia' => 92.0]);
		$b = $this->one('vitals', ['rows' => $rows, 'measures' => [$this->bp('2026-12-01', 120, 80)]], '2026-11-25');
		$this->assertSame(['bp_high'], $this->kinds($b));
		$this->assertSame(23, $b['findings'][0]['params']['n']);
	}

	public function testGlucose(): void {
		$m = [$this->gl('2026-12-01', 135, 'fasting'), $this->gl('2026-12-04', 118, 'fasting'), $this->gl('2026-12-07', 128, 'fasting'), $this->gl('2026-12-09', 95, 'fasting'), $this->gl('2026-12-10', 66, null)];
		$b = $this->one('vitals', ['measures' => $m, 'glucoseUnit' => 'mgdl'], '2026-11-20');
		$this->assertSame(['glucose_high', 'glucose_low'], $this->kinds($b), '66 mg/dL is low; 135 and 128 are high (126+); a single elevated reading (118) is not enough');
		$this->assertSame(['count' => 2, 'n' => 5, 'value' => 135.0, 'unit' => 'mg/dL', 'day' => '2026-12-01'], $this->find($b, 'glucose_high')['params']);
		$this->assertSame(66.0, $this->find($b, 'glucose_low')['params']['value']);
		$m = [$this->gl('2026-12-01', 108, 'fasting'), $this->gl('2026-12-04', 118, 'fasting'), $this->gl('2026-12-07', 101, 'before_meal'), $this->gl('2026-12-09', 90, 'fasting')];
		$b = $this->one('vitals', ['measures' => $m, 'glucoseUnit' => 'mgdl'], '2026-11-20');
		$this->assertSame(['glucose_elevated'], $this->kinds($b));
		$this->assertSame(['count' => 3, 'n' => 4], $b['findings'][0]['params']);
		// the unit of the person
		$b = $this->one('vitals', ['measures' => [$this->gl('2026-12-01', 135, 'fasting'), $this->gl('2026-12-02', 90, 'fasting'), $this->gl('2026-12-03', 91, 'fasting')], 'glucoseUnit' => 'mmol'], '2026-11-20');
		$this->assertSame(['count' => 1, 'n' => 3, 'value' => 7.5, 'unit' => 'mmol/L', 'day' => '2026-12-01'], $this->find($b, 'glucose_high')['params']);
	}

	// ---- trends ----------------------------------------------------------------------------------------------------------------------

	public function testTrendsAgainstTheOwnNormal(): void {
		// 100 days before the period at the usual level, 41 days of period (since 2026-11-07) with a higher resting heart rate, shorter sleep, fewer steps
		$rows = $this->rows('2026-07-01', fn ($i, $d) => $d < '2026-11-07'
			? ['resting_hr' => 58.0 + $i % 2, 'sleep_total' => 440 + ($i % 3) * 5, 'steps' => 9000 + ($i % 4) * 100]
			: ['resting_hr' => 64.0 + $i % 2, 'sleep_total' => 380 + ($i % 3) * 5, 'steps' => 5500 + ($i % 4) * 100]);
		$b = $this->one('trends', ['rows' => $rows], '2026-11-07');
		$this->assertSame(['rhr_up', 'sleep_down', 'steps_down'], $this->kinds($b));
		$this->assertSame([50, 48, 44], array_column($b['findings'], 'priority'));
		$r = $this->find($b, 'rhr_up');
		$this->assertTrue($r['params']['diff'] >= 5.5 && $r['params']['diff'] <= 6.5 && $r['params']['base'] > 58 && $r['params']['base'] < 59, json_encode($r['params']));
		$this->assertTrue($this->find($b, 'steps_down')['params']['pct'] <= -25.0);
		$this->assertSame('#trends', $r['link']);
		// today is cut off: a quiet today does not move the steps
		$last = count($rows) - 1;
		$rows2 = $rows;
		$rows2[$last]['steps'] = 0;
		$this->assertSame($this->find($b, 'steps_down')['params'], $this->find($this->one('trends', ['rows' => $rows2], '2026-11-07'), 'steps_down')['params']);
	}

	public function testTrendsNeedEnoughData(): void {
		$base = fn ($d) => $d < '2026-12-10' ? ['resting_hr' => 58.0, 'sleep_total' => 440, 'steps' => 9000] : ['resting_hr' => 70.0, 'sleep_total' => 300, 'steps' => 2000];
		// only 7 days in the period but only 10 days of normal: too little to know the normal
		$rows = $this->rows('2026-11-30', fn ($i, $d) => $base($d));
		$b = $this->one('trends', ['rows' => $rows], '2026-12-10');
		$this->assertSame([], $b['findings']);
		$this->assertSame(1, $b['checked']['sources']);
		// enough normal, but a period of five days
		$rows = $this->rows('2026-08-01', fn ($i, $d) => $base($d));
		$this->assertSame([], $this->one('trends', ['rows' => $rows], '2026-12-13')['findings'], 'five days are not a trend');
		$this->assertSame(['rhr_up', 'sleep_down', 'steps_down'], $this->kinds($this->one('trends', ['rows' => $rows], '2026-12-10')), 'eight days are');
		// small differences stay quiet
		$rows = $this->rows('2026-08-01', fn ($i, $d) => $d < '2026-11-01' ? ['resting_hr' => 58.0, 'sleep_total' => 440, 'steps' => 9000] : ['resting_hr' => 59.5, 'sleep_total' => 425, 'steps' => 8200]);
		$this->assertSame([], $this->one('trends', ['rows' => $rows], '2026-11-01')['findings']);
		$this->assertSame(0, $this->one('trends', ['rows' => []])['checked']['sources']);
	}

	// ---- body age ----------------------------------------------------------------------------------------------------------------------

	public function testBodyAgeChange(): void {
		$rows = $this->rows('2026-06-01', fn ($i, $d) => $d < '2026-11-16'
			? ['resting_hr' => 70.0, 'hrv' => 25.0, 'steps' => 3500, 'sleep_total' => 330]
			: ['resting_hr' => 54.0, 'hrv' => 60.0, 'steps' => 11000, 'sleep_total' => 450]);
		$b = $this->one('bodyage', ['rows' => $rows, 'profile' => ['birthYear' => 1980, 'sex' => 'm'], 'tz' => 'Europe/Berlin'], '2026-11-15');
		$f = $this->find($b, 'bodyage_down');
		$this->assertSame(22, $f['priority']);
		$this->assertTrue($f['params']['diff'] <= -1.0, json_encode($f['params']));
		$this->assertSame('#today', $f['link']);
		$this->assertTrue($f['params']['then'] > $f['params']['now']);
		// the other way round
		$rows = $this->rows('2026-06-01', fn ($i, $d) => $d < '2026-11-16'
			? ['resting_hr' => 54.0, 'hrv' => 60.0, 'steps' => 11000, 'sleep_total' => 450]
			: ['resting_hr' => 70.0, 'hrv' => 25.0, 'steps' => 3500, 'sleep_total' => 330]);
		$f = $this->find($this->one('bodyage', ['rows' => $rows, 'profile' => ['birthYear' => 1980, 'sex' => 'm'], 'tz' => 'Europe/Berlin'], '2026-11-15'), 'bodyage_up');
		$this->assertSame(34, $f['priority']);
		// without a birth year there is no body age and so no change
		$b = $this->one('bodyage', ['rows' => $rows, 'profile' => ['birthYear' => null, 'sex' => ''], 'tz' => 'Europe/Berlin'], '2026-11-15');
		$this->assertSame([], $b['findings']);
		$this->assertSame(0, $b['checked']['sources']);
		// steady values: nothing
		$rows = $this->rows('2026-06-01', fn () => ['resting_hr' => 60.0, 'hrv' => 45.0, 'steps' => 8000, 'sleep_total' => 420]);
		$b = $this->one('bodyage', ['rows' => $rows, 'profile' => ['birthYear' => 1980, 'sex' => 'f'], 'tz' => 'Europe/Berlin'], '2026-11-15');
		$this->assertSame([], $b['findings']);
		$this->assertSame(1, $b['checked']['sources']);
	}

	// ---- prevention (input of the prevention module) ----------------------------------------------------------------------------------------

	public function testPreventionInput(): void {
		$list = [
			['name' => 'Tetanus booster', 'status' => 'overdue', 'due' => '2026-09-01'],
			['name' => 'Skin check', 'status' => 'soon', 'due' => '2027-01-05'],
			['name' => 'Hepatitis B', 'status' => 'never', 'due' => null],
			['name' => '<b>Flu shot</b>', 'status' => 'overdue', 'due' => 'someday'],
			['name' => 'Bad status', 'status' => 'fine', 'due' => null],
			['name' => '   ', 'status' => 'overdue', 'due' => null],
			['status' => 'overdue'],
			'junk',
		];
		$b = $this->one('prevention', ['prevention' => $list]);
		$this->assertSame(['prev_overdue', 'prev_overdue', 'prev_never', 'prev_soon'], $this->kinds($b));
		$this->assertSame([68, 68, 58, 52], array_column($b['findings'], 'priority'));
		$by = [];
		foreach ($b['findings'] as $f) {
			$by[$f['params']['name']] = $f;
		}
		$this->assertSame('2026-09-01', $by['Tetanus booster']['params']['due']);
		$this->assertNull($by['Flu shot']['params']['due'], 'a date that is not a date is dropped');
		$this->assertNull($by['Hepatitis B']['params']['due']);
		$this->assertSame('#prevent', $by['Skin check']['link']);
		$this->assertSame(1, $b['checked']['sources']);
		$this->assertSame(0, $this->one('prevention', ['prevention' => []])['checked']['sources'], 'the service passes [] for now: nothing checked, nothing found');
		$this->assertSame([], $this->one('prevention', [])['findings']);
	}

	// ---- ranking, limit, empty brief -------------------------------------------------------------------------------------------------------------

	public function testRankingAcrossSourcesIsDeterministic(): void {
		$in = [
			'today' => self::TODAY, 'since' => '2026-11-01',
			'warn' => ['newestDay' => self::TODAY, 'episodes' => ['list' => [['from' => '2026-12-10', 'to' => '2026-12-14', 'peak' => 2.4]]]],
			'labs' => $this->labs([['2026-12-01', 'ldl', 160]]),
			'meds' => [$this->med(['id' => 1, 'name' => 'Started', 'startDay' => '2026-11-20'])],
			'body' => ['regions' => [$this->region('lower_back', 20, 5.5, 8, true)], 'triggers' => ['ready' => false, 'items' => []]],
			'prevention' => [['name' => 'Tetanus', 'status' => 'overdue', 'due' => null], ['name' => 'Alpha', 'status' => 'overdue', 'due' => null], ['name' => 'Beta', 'status' => 'overdue', 'due' => null]],
		];
		$b = VisitBrief::build($in + ['enabled' => VisitBrief::SOURCES]);
		$this->assertSame([80, 75, 70, 68, 68, 68, 60], array_column($b['findings'], 'priority'));
		$this->assertSame(['labs', 'warn', 'body', 'prevention', 'prevention', 'prevention', 'meds'], array_column($b['findings'], 'source'));
		$ids = array_column($b['findings'], 'id');
		$this->assertSame($ids, array_column(VisitBrief::build($in + ['enabled' => array_reverse(VisitBrief::SOURCES)])['findings'], 'id'), 'the order does not depend on the order of the switches');
		$pr = array_values(array_filter($b['findings'], fn ($f) => $f['source'] === 'prevention'));
		$sorted = array_column($pr, 'id');
		$s2 = $sorted;
		sort($s2);
		$this->assertSame($s2, $sorted, 'ties: by source, then by id');
		foreach ($b['findings'] as $f) {
			$this->assertTrue($f['priority'] >= 1 && $f['priority'] <= 100);
			$this->assertTrue(in_array($f['link'], VisitBrief::LINKS, true));
			$this->assertSame(['id', 'source', 'kind', 'priority', 'title', 'text', 'params', 'link'], array_keys($f));
		}
	}

	public function testPresetEntriesCarryTheirKeyForTranslation(): void {
		$b = $this->one('prevention', ['prevention' => [['name' => '', 'preset' => 'tdap', 'status' => 'overdue', 'due' => '2026-10-01'], ['name' => '', 'preset' => 'Bad Key!', 'status' => 'soon', 'due' => null]]]);
		$this->assertCount(1, $b['findings'], 'an entry without a name and without a valid preset key is ignored');
		$this->assertSame('tdap', $b['findings'][0]['params']['preset']);
		$this->assertSame('prev_overdue', $b['findings'][0]['kind']);
	}

	public function testAtMostTwelveFindingsThenMore(): void {
		$list = [];
		for ($i = 1; $i <= 15; $i++) {
			$list[] = ['name' => sprintf('Item %02d', $i), 'status' => 'overdue', 'due' => null];
		}
		$b = $this->one('prevention', ['prevention' => $list]);
		$this->assertCount(12, $b['findings']);
		$this->assertSame(15, $b['total']);
		$this->assertSame(3, $b['more']);
		$this->assertFalse($b['empty']);
		$this->assertSame(15, $b['sources'][array_search('prevention', VisitBrief::SOURCES, true)]['count'], 'the source count is the real number, not the cut one');
		$b = $this->one('prevention', ['prevention' => array_slice($list, 0, 12)]);
		$this->assertSame(0, $b['more']);
		// the lowest priorities are the ones that fall off
		$many = array_merge($list, [['name' => 'Soon one', 'status' => 'soon', 'due' => null]]);
		$names = array_column(array_column($this->one('prevention', ['prevention' => $many])['findings'], 'params'), 'name');
		$this->assertNotContains('Soon one', $names);
	}

	public function testNothingStoodOutIsSaidHonestly(): void {
		$rows = $this->rows('2026-06-01', fn () => ['resting_hr' => 60.0, 'sleep_total' => 430, 'steps' => 8000, 'weight' => 72.0]);
		$in = ['rows' => $rows, 'since' => '2026-11-15', 'profile' => ['birthYear' => 1980, 'sex' => 'm'], 'tz' => 'Europe/Berlin',
			'warn' => ['newestDay' => self::TODAY, 'episodes' => ['list' => []]], 'labs' => $this->labs([['2026-12-01', 'hba1c', 5.2]]),
			'meds' => [$this->med(['taken' => 29, 'decided' => 30])], 'body' => ['regions' => [], 'triggers' => ['ready' => false, 'items' => []]], 'measures' => []];
		$b = VisitBrief::build($in + ['today' => self::TODAY, 'enabled' => VisitBrief::SOURCES]);
		$this->assertTrue($b['empty']);
		$this->assertSame([], $b['findings']);
		$this->assertSame(0, $b['total']);
		$this->assertSame(0, $b['more']);
		$this->assertSame(33, $b['checked']['days']);
		$this->assertSame($b['period']['days'], $b['checked']['days']);
		$this->assertSame(9, $b['checked']['enabled']);
		$this->assertTrue($b['checked']['sources'] >= 5 && $b['checked']['sources'] <= 8, 'sources with data: ' . $b['checked']['sources']);
		// no data at all: empty, and nothing was checked
		$b = VisitBrief::build(['today' => self::TODAY, 'since' => null, 'enabled' => VisitBrief::SOURCES]);
		$this->assertTrue($b['empty']);
		$this->assertSame(0, $b['checked']['sources']);
		$this->assertSame(90, $b['checked']['days']);
		$this->assertSame(9, $b['checked']['enabled']);
	}

	public function testSourceSwitches(): void {
		$in = ['today' => self::TODAY, 'since' => '2026-11-01', 'warn' => ['newestDay' => self::TODAY, 'episodes' => ['list' => [['from' => '2026-12-10', 'to' => '2026-12-14', 'peak' => 2.4]]]],
			'meds' => [$this->med(['id' => 1, 'name' => 'Started', 'startDay' => '2026-11-20'])]];
		$all = VisitBrief::build($in + ['enabled' => VisitBrief::SOURCES]);
		$this->assertSame(['warn', 'meds'], array_column($all['findings'], 'source'));
		$noMeds = VisitBrief::build($in + ['enabled' => ['warn', 'labs']]);
		$this->assertSame(['warn'], array_column($noMeds['findings'], 'source'), 'a switched-off source adds nothing');
		$this->assertSame(2, $noMeds['checked']['enabled']);
		$st = array_column($noMeds['sources'], null, 'key');
		$this->assertSame(array_keys($st), VisitBrief::SOURCES);
		$this->assertTrue($st['warn']['on'] && $st['warn']['has'] && $st['warn']['count'] === 1);
		$this->assertFalse($st['meds']['on']);
		$this->assertFalse($st['meds']['has'], 'switched off sources are not looked at');
		$this->assertTrue($st['labs']['on'] && !$st['labs']['has']);
		$none = VisitBrief::build($in + ['enabled' => []]);
		$this->assertTrue($none['empty']);
		$this->assertSame(0, $none['checked']['enabled']);
		$this->assertSame($st['warn']['link'], '#warn');
	}

	// ---- keys, texts, privacy ---------------------------------------------------------------------------------------------------------------

	public function testEveryFindingKindHasTextsInTheApp(): void {
		$js = (string)file_get_contents(dirname(__DIR__, 2) . '/js/hc-i18n-brief.js');
		foreach (array_keys(VisitBrief::PRIORITY) as $kind) {
			$this->assertStringContainsString('"brief.f.' . $kind . '.t"', $js, $kind);
			$this->assertStringContainsString('"brief.f.' . $kind . '.x"', $js, $kind);
		}
		foreach (VisitBrief::PRIORITY as $kind => $p) {
			$this->assertTrue($p >= 1 && $p <= 100, $kind);
		}
		foreach (VisitBrief::SOURCES as $s) {
			$this->assertStringContainsString('"brief.src.' . $s . '"', $js, $s);
			$this->assertTrue(isset(VisitBrief::LINKS[$s]), $s);
		}
	}

	public function testNothingOfTheBriefLeavesTheBriefEndpoints(): void {
		// the brief (and its settings) may only be touched by its own service/controller, the export of the person's own data and the deletion paths
		$allowed = ['Domain/VisitBrief.php', 'Service/BriefService.php', 'Controller/BriefController.php', 'Service/DataService.php', 'Listener/UserDeletedListener.php'];
		$lib = dirname(__DIR__, 2) . '/lib';
		$it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($lib, \FilesystemIterator::SKIP_DOTS));
		$seen = 0;
		foreach ($it as $f) {
			if (!str_ends_with($f->getFilename(), '.php')) {
				continue;
			}
			$rel = substr($f->getPathname(), strlen($lib) + 1);
			$src = (string)file_get_contents($f->getPathname());
			if (in_array($rel, $allowed, true)) {
				$seen++;
				continue;
			}
			$this->assertFalse(str_contains($src, 'VisitBrief') || str_contains($src, 'BriefService') || str_contains($src, 'BriefController'), 'brief referenced in ' . $rel);
		}
		$this->assertSame(5, $seen);
		// DataService: only export and deleteAll, never the summaries for the AI, the automation, the share links or the report
		$ds = (string)file_get_contents($lib . '/Service/DataService.php');
		$this->assertSame(4, substr_count($ds, 'VisitBrief'), 'use, export (class and key), deleteAll');
		$this->assertSame(0, substr_count($ds, 'BriefService'));
		$this->assertTrue(preg_match('/function export\(.*?\n\t\}/s', $ds, $m) === 1 && str_contains($m[0], 'VisitBrief::exportDoc'));
		$this->assertTrue(preg_match('/function deleteAll\(.*?\n\t\}/s', $ds, $m) === 1 && str_contains($m[0], 'VisitBrief::KEY'));
		// the service never logs
		$svc = (string)file_get_contents($lib . '/Service/BriefService.php') . (string)file_get_contents($lib . '/Domain/VisitBrief.php');
		$this->assertFalse(str_contains($svc, 'LoggerInterface') || str_contains($svc, 'error_log') || str_contains($svc, 'Outbound') || str_contains($svc, 'Notify'));
		// the controller logs only the class name
		$c = (string)file_get_contents($lib . '/Controller/BriefController.php');
		$this->assertSame(1, substr_count($c, '$this->logger->'));
		$this->assertStringContainsString("get_class(\$e), ['app'", $c);
		// every route of the brief is its own controller, and the brief has no public (no-login) endpoint
		$routes = (string)file_get_contents(dirname(__DIR__, 2) . '/appinfo/routes.php');
		$this->assertSame(6, substr_count($routes, "'brief#"));
		$this->assertSame(6, substr_count($c, '#[NoAdminRequired]'));
		$this->assertFalse(str_contains($c, 'PublicPage') || str_contains($c, 'NoCSRFRequired'));
		// no share scope, no automation endpoint
		$share = (string)file_get_contents($lib . '/Domain/Share.php');
		$this->assertFalse(stripos($share, 'brief') !== false);
	}
}
