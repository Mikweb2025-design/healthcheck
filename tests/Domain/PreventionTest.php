<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Tests\Domain;

use OCA\HealthCheck\Domain\PreventMessages;
use OCA\HealthCheck\Domain\Prevention;
use OCA\HealthCheck\Tests\TestCase;

class PreventionTest extends TestCase {
	private const TODAY = '2026-12-17';

	private function item(array $o = []): array {
		return $o + ['id' => 1, 'kind' => 'vaccine', 'preset' => null, 'name' => 'Test', 'interval' => 12, 'next' => null, 'note' => '', 'done' => []];
	}

	private function done(string ...$dates): array {
		rsort($dates);
		return array_map(fn ($d) => ['date' => $d, 'note' => ''], $dates);
	}

	private function bad(array $in, ?array $old = null): string {
		try {
			Prevention::clean($in, self::TODAY, $old);
		} catch (\InvalidArgumentException $e) {
			return $e->getMessage();
		}
		return '';
	}

	// ---- months and days ----

	public function testAddMonthsIsCalendarSafe(): void {
		$this->assertSame('2027-02-28', Prevention::addMonths('2027-01-31', 1));
		$this->assertSame('2028-02-29', Prevention::addMonths('2028-01-31', 1), 'leap year');
		$this->assertSame('2027-02-28', Prevention::addMonths('2026-08-31', 6));
		$this->assertSame('2027-02-28', Prevention::addMonths('2028-02-29', -12));
		$this->assertSame('2025-02-28', Prevention::addMonths('2024-02-29', 12));
		$this->assertSame('2028-02-29', Prevention::addMonths('2024-02-29', 48));
		$this->assertSame('2027-04-30', Prevention::addMonths('2026-10-31', 6));
		$this->assertSame('2027-01-15', Prevention::addMonths('2026-12-15', 1), 'year change');
		$this->assertSame('2036-12-17', Prevention::addMonths('2026-12-17', 120));
		$this->assertSame('2026-12-17', Prevention::addMonths('2026-12-17', 0));
		$this->assertSame('2026-11-30', Prevention::addMonths('2026-12-31', -1));
		$this->assertSame('2025-12-31', Prevention::addMonths('2026-12-31', -12));
	}

	public function testNoDriftWhenAlwaysCountedFromTheDoneDate(): void {
		$d = '2026-01-31';
		$this->assertSame('2026-04-30', Prevention::addMonths($d, 3));
		$this->assertSame('2026-05-31', Prevention::addMonths($d, 4), 'a long month again, not 30th');
	}

	public function testDaysAndDates(): void {
		$this->assertSame(0, Prevention::daysBetween('2026-12-17', '2026-12-17'));
		$this->assertSame(14, Prevention::daysBetween('2026-12-17', '2026-12-31'));
		$this->assertSame(-1, Prevention::daysBetween('2026-12-17', '2026-12-16'));
		$this->assertSame(1, Prevention::daysBetween('2026-03-28', '2026-03-29'), 'DST change day');
		$this->assertSame(2, Prevention::daysBetween('2026-03-28', '2026-03-30'));
		$this->assertSame('2027-01-01', Prevention::addDays('2026-12-31', 1));
		$this->assertSame('2026-02-28', Prevention::addDays('2026-03-01', -1));
		$this->assertSame('2026-12-17', Prevention::validDate('2026-12-17'));
		foreach (['2026-02-30', '2026-13-01', '17.12.2026', '2026-1-1', '', '1899-12-31', '2026-12-17 ', '2026-12-17T00:00', null, 20261217, ['2026-12-17']] as $x) {
			$this->assertNull(Prevention::validDate($x), json_encode($x));
		}
	}

	// ---- due date and status ----

	public function testDueFromLastDatePlusInterval(): void {
		$it = $this->item(['done' => $this->done('2026-03-31'), 'interval' => 6]);
		$this->assertSame(['2026-09-30', 'interval'], Prevention::due($it));
		$it['interval'] = 12;
		$this->assertSame('2027-03-31', Prevention::due($it)[0]);
		$this->assertSame([null, null], Prevention::due($this->item(['interval' => 12])), 'nothing done: no due date');
		$this->assertSame([null, null], Prevention::due($this->item(['interval' => 0, 'done' => $this->done('2026-03-31')])), 'one-time');
	}

	public function testNewestDateCounts(): void {
		$it = $this->item(['interval' => 12, 'done' => $this->done('2020-01-10', '2026-06-01', '2023-05-05')]);
		$this->assertSame('2026-06-01', Prevention::last($it));
		$this->assertSame('2027-06-01', Prevention::due($it)[0]);
	}

	public function testNextAppointmentWinsWhileItIsAhead(): void {
		$it = $this->item(['interval' => 12, 'done' => $this->done('2026-01-10'), 'next' => '2026-12-30']);
		$this->assertSame(['2026-12-30', 'appointment'], Prevention::due($it), 'the appointment replaces last + interval');
		$it['done'] = $this->done('2026-12-30', '2026-01-10');
		$this->assertSame(['2027-12-30', 'interval'], Prevention::due($it), 'done on the day: the appointment took place, the interval takes over');
		$it['done'] = $this->done('2027-01-02');
		$it['next'] = '2026-12-30';
		$this->assertSame('2028-01-02', Prevention::due($it)[0]);
		$this->assertSame(['2026-12-30', 'appointment'], Prevention::due($this->item(['interval' => 0, 'next' => '2026-12-30'])));
	}

	public function testStatus(): void {
		$t = self::TODAY;
		$this->assertSame('never', Prevention::status($this->item(), $t));
		$this->assertSame('never', Prevention::status($this->item(['interval' => 0]), $t));
		$this->assertSame('done', Prevention::status($this->item(['interval' => 0, 'done' => $this->done('2001-01-01')]), $t));
		$this->assertSame('ok', Prevention::status($this->item(['done' => $this->done('2026-12-17')]), $t));
		// due in exactly 60 days: soon; in 61: ok
		$this->assertSame('soon', Prevention::status($this->item(['interval' => 0, 'done' => $this->done('2026-01-01'), 'next' => '2027-02-15']), $t));
		$this->assertSame('ok', Prevention::status($this->item(['interval' => 0, 'done' => $this->done('2026-01-01'), 'next' => '2027-02-16']), $t));
		$this->assertSame('soon', Prevention::status($this->item(['interval' => 12, 'done' => $this->done('2026-02-15')]), $t), 'due 2027-02-15 = day 60');
		$this->assertSame('ok', Prevention::status($this->item(['interval' => 12, 'done' => $this->done('2026-02-16')]), $t), 'day 61');
		// due today is soon, yesterday is overdue
		$this->assertSame('soon', Prevention::status($this->item(['interval' => 12, 'done' => $this->done('2025-12-17')]), $t));
		$this->assertSame('overdue', Prevention::status($this->item(['interval' => 12, 'done' => $this->done('2025-12-16')]), $t));
		// an appointment in the past that was never done: overdue; ahead but nothing done yet: still "never"
		$this->assertSame('overdue', Prevention::status($this->item(['next' => '2026-12-01']), $t));
		$this->assertSame('never', Prevention::status($this->item(['next' => '2027-01-01']), $t));
	}

	public function testViewCarriesDaysAndLastNote(): void {
		$it = $this->item(['interval' => 12, 'done' => [['date' => '2026-01-01', 'note' => 'left arm'], ['date' => '2025-01-01', 'note' => '']]]);
		$v = Prevention::view($it, self::TODAY);
		$this->assertSame('2026-01-01', $v['last']);
		$this->assertSame('left arm', $v['lastNote']);
		$this->assertSame('2027-01-01', $v['due']);
		$this->assertSame(15, $v['days']);
		$this->assertSame('soon', $v['status']);
		$this->assertNull(Prevention::view($this->item(), self::TODAY)['days']);
	}

	// ---- order and summary ----

	public function testSortedByUrgency(): void {
		$t = self::TODAY;
		$items = [
			$this->item(['id' => 1, 'preset' => 'gp', 'done' => $this->done('2026-12-01')]), // ok
			$this->item(['id' => 2, 'preset' => 'flu', 'done' => $this->done('2025-10-01')]), // overdue (2026-10-01)
			$this->item(['id' => 3, 'preset' => 'tbe', 'interval' => 60]), // never
			$this->item(['id' => 4, 'preset' => 'mmr', 'interval' => 0, 'done' => $this->done('2001-01-01')]), // done
			$this->item(['id' => 5, 'preset' => 'dentist', 'interval' => 6, 'done' => $this->done('2026-06-20')]), // soon (2026-12-20)
			$this->item(['id' => 6, 'preset' => 'covid', 'done' => $this->done('2024-01-01')]), // overdue longer (2025-01-01)
			$this->item(['id' => 7, 'preset' => 'eyes', 'interval' => 24, 'done' => $this->done('2025-01-17')]), // soon (2027-01-17)
			$this->item(['id' => 8, 'preset' => 'skin', 'interval' => 24, 'done' => $this->done('2026-12-10')]), // ok, later
		];
		$ids = array_column(Prevention::sorted($items, $t), 'id');
		$this->assertSame([6, 2, 5, 7, 3, 1, 8, 4], $ids, 'longest overdue, overdue, nearest soon, soon, never, ok (nearest first), done');
		$this->assertSame([6, 2, 5, 7, 3, 1, 8, 4], array_column(Prevention::sorted(array_reverse($items), $t), 'id'), 'independent of the input order');
	}

	public function testSummaryAndQuota(): void {
		$t = self::TODAY;
		$this->assertSame(['total' => 0, 'upToDate' => 0, 'percent' => null, 'overdue' => 0, 'soon' => 0, 'never' => 0, 'ok' => 0, 'done' => 0, 'attention' => 0], Prevention::summary([]));
		$items = [
			$this->item(['id' => 1, 'done' => $this->done('2026-12-01')]), // ok
			$this->item(['id' => 2, 'done' => $this->done('2025-10-01')]), // overdue
			$this->item(['id' => 3]), // never
			$this->item(['id' => 4, 'interval' => 0, 'done' => $this->done('2001-01-01')]), // done
			$this->item(['id' => 5, 'interval' => 6, 'done' => $this->done('2026-06-20')]), // soon
			$this->item(['id' => 6, 'interval' => 6, 'done' => $this->done('2026-06-20')]), // soon
		];
		$s = Prevention::summary(Prevention::sorted($items, $t));
		$this->assertSame(6, $s['total']);
		$this->assertSame(4, $s['upToDate'], 'ok + soon + done');
		$this->assertSame(67, $s['percent']);
		$this->assertSame([1, 2, 1, 1, 1], [$s['overdue'], $s['soon'], $s['never'], $s['ok'], $s['done']]);
		$this->assertSame(3, $s['attention'], 'overdue + soon: what the Today card shows');
		$one = Prevention::summary(Prevention::sorted([$this->item(['done' => $this->done('2026-12-01')])], $t));
		$this->assertSame(100, $one['percent']);
		$this->assertSame(0, $one['attention']);
		$this->assertSame(0, Prevention::summary(Prevention::sorted([$this->item()], $t))['percent']);
	}

	// ---- validation ----

	public function testCleanPresetAndFreeText(): void {
		$c = Prevention::clean(['preset' => 'tdap'], self::TODAY);
		$this->assertSame(['kind' => 'vaccine', 'preset' => 'tdap', 'name' => '', 'interval' => 120, 'next' => null, 'note' => '', 'done' => []], $c);
		$this->assertSame(24, Prevention::clean(['preset' => 'gp'], self::TODAY)['interval']);
		$this->assertSame(36, Prevention::clean(['preset' => 'gp', 'interval' => '36'], self::TODAY)['interval'], 'interval can be changed');
		$this->assertSame('checkup', Prevention::clean(['preset' => 'gp', 'kind' => 'vaccine', 'name' => 'ignored'], self::TODAY)['kind'], 'a preset carries its own kind');
		$this->assertSame('', Prevention::clean(['preset' => 'gp', 'name' => 'ignored'], self::TODAY)['name']);
		$f = Prevention::clean(['kind' => 'checkup', 'name' => '  Physio   check ', 'interval' => 3, 'note' => 'ask about x'], self::TODAY);
		$this->assertSame('Physio check', $f['name']);
		$this->assertNull($f['preset']);
		$this->assertSame(3, $f['interval']);
		$this->assertSame(0, Prevention::clean(['kind' => 'vaccine', 'name' => 'Rabies'], self::TODAY)['interval'], 'free text defaults to one-time');
	}

	public function testCleanRejectsEveryBadField(): void {
		$ok = ['kind' => 'vaccine', 'name' => 'Rabies'];
		$this->assertSame('', $this->bad($ok));
		$this->assertSame('preset', $this->bad(['preset' => 'nope']));
		$this->assertSame('preset', $this->bad(['preset' => ['tdap']]));
		$this->assertSame('kind', $this->bad(['name' => 'x']));
		$this->assertSame('kind', $this->bad(['kind' => 'drug', 'name' => 'x']));
		$this->assertSame('name', $this->bad(['kind' => 'vaccine', 'name' => '   ']));
		$this->assertSame('name', $this->bad(['kind' => 'vaccine']));
		$this->assertSame('name', $this->bad(['kind' => 'vaccine', 'name' => str_repeat('x', 61)]), 'too long: rejected, not cut');
		$this->assertSame('', $this->bad(['kind' => 'vaccine', 'name' => str_repeat('ä', 60)]), '60 characters (not bytes) are fine');
		$this->assertSame('name', $this->bad(['kind' => 'vaccine', 'name' => '<b>x</b>']));
		$this->assertSame('name', $this->bad(['kind' => 'vaccine', 'name' => 'a > b']));
		$this->assertSame('name', $this->bad(['kind' => 'vaccine', 'name' => ['x']]));
		$this->assertSame('interval', $this->bad($ok + ['interval' => -1]));
		$this->assertSame('interval', $this->bad($ok + ['interval' => 601]));
		$this->assertSame('interval', $this->bad($ok + ['interval' => '12.5']));
		$this->assertSame('interval', $this->bad($ok + ['interval' => 'abc']));
		$this->assertSame('interval', $this->bad($ok + ['interval' => null]));
		$this->assertSame('', $this->bad($ok + ['interval' => 600]));
		$this->assertSame('next', $this->bad($ok + ['next' => '2026-02-30']));
		$this->assertSame('next', $this->bad($ok + ['next' => '2047-12-18']), 'more than 20 years ahead');
		$this->assertSame('', $this->bad($ok + ['next' => '2046-12-17']));
		$this->assertSame('', $this->bad($ok + ['next' => '2020-01-01']), 'a missed appointment in the past is allowed (it shows as overdue)');
		$this->assertSame('', $this->bad($ok + ['next' => null]));
		$this->assertSame('note', $this->bad($ok + ['note' => str_repeat('n', 201)]));
		$this->assertSame('note', $this->bad($ok + ['note' => '<script>']));
		$this->assertSame('', $this->bad($ok + ['note' => str_repeat('n', 200)]));
	}

	public function testTextStripsControlCharactersButNeverHtml(): void {
		$this->assertSame('a b', Prevention::text("a\x00\x07\n\t b", 60, 'name'));
		$this->assertSame('ab', Prevention::text("a\u{200B}b", 60, 'name') === 'a b' ? 'ab' : 'x', 'zero width becomes a space');
		$this->assertSame('', Prevention::text(null, 10, 'note'));
		$this->assertSame('12', Prevention::text(12, 10, 'note'));
		try {
			Prevention::text("x\x00<i>", 10, 'note');
			$this->fail('html must be rejected');
		} catch (\InvalidArgumentException $e) {
			$this->assertSame('note', $e->getMessage());
		}
	}

	public function testDoneListValidation(): void {
		$t = self::TODAY;
		$l = Prevention::doneList(['2020-05-01', ['date' => '2026-12-17', 'note' => ' lot 7 '], '2020-05-01', ['date' => '2024-02-29']], $t);
		$this->assertSame([['date' => '2026-12-17', 'note' => 'lot 7'], ['date' => '2024-02-29', 'note' => ''], ['date' => '2020-05-01', 'note' => '']], $l, 'newest first, one per day');
		$this->assertSame([], Prevention::doneList([], $t));
		$this->assertSame('2026-12-18', Prevention::doneList(['2026-12-18'], $t)[0]['date'], 'tomorrow is tolerated (time zone skew)');
		foreach ([['2026-12-19'], ['2030-01-01'], ['1899-12-31'], ['2026-02-30'], ['x'], [['note' => 'no date']], 'text', null, [['date' => '2026-01-01', 'note' => '<b>']], [['date' => '2026-01-01', 'note' => str_repeat('n', 121)]]] as $bad) {
			try {
				Prevention::doneList($bad, $t);
				$this->fail('must reject ' . json_encode($bad));
			} catch (\InvalidArgumentException $e) {
				$this->assertSame('done', $e->getMessage());
			}
		}
		$many = [];
		for ($i = 0; $i < 41; $i++) {
			$many[] = Prevention::addDays('2020-01-01', $i);
		}
		$this->assertSame(40, count(Prevention::doneList(array_slice($many, 0, 40), $t)));
		try {
			Prevention::doneList($many, $t);
			$this->fail('41 dates');
		} catch (\InvalidArgumentException $e) {
			$this->assertSame('done', $e->getMessage());
		}
	}

	public function testUpdateChangesOnlyGivenFieldsAndKeepsPresets(): void {
		$old = $this->item(['preset' => 'gp', 'kind' => 'checkup', 'name' => '', 'interval' => 24, 'done' => $this->done('2026-01-01'), 'note' => 'keep']);
		$c = Prevention::clean(['interval' => 12, 'name' => 'hacked', 'kind' => 'vaccine', 'preset' => 'tdap'], self::TODAY, $old);
		$this->assertSame(12, $c['interval']);
		$this->assertSame('gp', $c['preset']);
		$this->assertSame('checkup', $c['kind']);
		$this->assertSame('', $c['name']);
		$this->assertSame('keep', $c['note']);
		$this->assertSame($old['done'], $c['done']);
		$free = $this->item(['name' => 'Rabies']);
		$c = Prevention::clean(['name' => 'Rabies booster', 'kind' => 'checkup', 'next' => '2027-05-05'], self::TODAY, $free);
		$this->assertSame(['Rabies booster', 'checkup', '2027-05-05'], [$c['name'], $c['kind'], $c['next']]);
		$this->assertSame('name', $this->bad(['name' => ''], $free));
		$this->assertSame('', $this->bad(['next' => ''], $free));
		$this->assertNull(Prevention::clean(['next' => ''], self::TODAY, $this->item(['next' => '2027-01-01']))['next'], 'an empty date removes the appointment');
	}

	// ---- operations on the data ----

	public function testCreateUpdateDeleteAndLimits(): void {
		$d = Prevention::emptyData();
		[$d, $a] = Prevention::create($d, ['preset' => 'flu'], self::TODAY);
		[$d, $b] = Prevention::create($d, ['kind' => 'checkup', 'name' => 'Physio'], self::TODAY);
		$this->assertSame([1, 2], [$a['id'], $b['id']]);
		$this->assertSame(3, $d['next']);
		try {
			Prevention::create($d, ['preset' => 'flu'], self::TODAY);
			$this->fail('duplicate preset');
		} catch (\DomainException $e) {
			$this->assertSame('duplicate', $e->getMessage());
		}
		[$d] = Prevention::update($d, 2, ['interval' => 6], self::TODAY);
		$this->assertSame(6, $d['items'][1]['interval']);
		$d = Prevention::remove($d, 1);
		$this->assertSame([2], array_column($d['items'], 'id'));
		[$d, $c] = Prevention::create($d, ['preset' => 'flu'], self::TODAY);
		$this->assertSame(3, $c['id'], 'ids are never reused');
		foreach ([fn () => Prevention::update($d, 99, [], self::TODAY), fn () => Prevention::remove($d, 99), fn () => Prevention::markDone($d, 99, null, '', self::TODAY), fn () => Prevention::unmarkDone($d, 99, '2026-01-01')] as $f) {
			try {
				$f();
				$this->fail('unknown id');
			} catch (\DomainException $e) {
				$this->assertSame('not_found', $e->getMessage());
			}
		}
		$full = Prevention::emptyData();
		for ($i = 1; $i <= Prevention::MAX_ITEMS; $i++) {
			[$full] = Prevention::create($full, ['kind' => 'checkup', 'name' => 'E' . $i], self::TODAY);
		}
		$this->assertSame(80, count($full['items']));
		try {
			Prevention::create($full, ['kind' => 'checkup', 'name' => 'one too many'], self::TODAY);
			$this->fail('81st entry');
		} catch (\DomainException $e) {
			$this->assertSame('limit', $e->getMessage());
		}
	}

	public function testMarkDoneAndRemove(): void {
		[$d] = Prevention::create(Prevention::emptyData(), ['preset' => 'flu'], self::TODAY);
		[$d, $it] = Prevention::markDone($d, 1, null, '', self::TODAY);
		$this->assertSame([['date' => '2026-12-17', 'note' => '']], $it['done'], 'default: today');
		[$d, $it] = Prevention::markDone($d, 1, '2025-11-02', ' left arm ', self::TODAY);
		$this->assertSame(['2026-12-17', '2025-11-02'], array_column($it['done'], 'date'));
		[$d, $it] = Prevention::markDone($d, 1, '2025-11-02', 'right arm', self::TODAY);
		$this->assertSame(2, count($it['done']), 'same day twice: only the note changes');
		$this->assertSame('right arm', $it['done'][1]['note']);
		foreach (['2026-12-19', '2026-02-30', 'abc', 5] as $bad) {
			try {
				Prevention::markDone($d, 1, $bad, '', self::TODAY);
				$this->fail('date ' . json_encode($bad));
			} catch (\InvalidArgumentException $e) {
				$this->assertSame('date', $e->getMessage());
			}
		}
		try {
			Prevention::markDone($d, 1, '2026-01-01', '<b>', self::TODAY);
			$this->fail('html in a note');
		} catch (\InvalidArgumentException $e) {
			$this->assertSame('note', $e->getMessage());
		}
		[$d, $it] = Prevention::unmarkDone($d, 1, '2026-12-17');
		$this->assertSame(['2025-11-02'], array_column($it['done'], 'date'));
		try {
			Prevention::unmarkDone($d, 1, '2026-12-17');
			$this->fail('already removed');
		} catch (\DomainException $e) {
			$this->assertSame('not_found', $e->getMessage());
		}
		// 40 dates at most
		$full = $d;
		for ($i = 0; $i < 39; $i++) {
			[$full] = Prevention::markDone($full, 1, Prevention::addDays('2020-01-01', $i), '', self::TODAY);
		}
		$this->assertSame(40, count($full['items'][0]['done']));
		try {
			Prevention::markDone($full, 1, '2021-01-01', '', self::TODAY);
			$this->fail('41st date');
		} catch (\DomainException $e) {
			$this->assertSame('limit', $e->getMessage());
		}
		[, $same] = Prevention::markDone($full, 1, '2020-01-01', 'edit', self::TODAY);
		$this->assertSame(40, count($same['done']), 'changing the note of an existing date is still allowed at the limit');
	}

	public function testDoneEarlyClearsNothingButIntervalTakesOverAfterTheAppointment(): void {
		[$d] = Prevention::create(Prevention::emptyData(), ['preset' => 'tdap', 'next' => '2027-02-01'], self::TODAY);
		$v = Prevention::view($d['items'][0], self::TODAY);
		$this->assertSame(['never', '2027-02-01', 'appointment'], [$v['status'], $v['due'], $v['dueSource']]);
		[$d] = Prevention::markDone($d, 1, '2027-02-01', '', '2027-02-01');
		$v = Prevention::view($d['items'][0], '2027-02-01');
		$this->assertSame(['ok', '2037-02-01', 'interval'], [$v['status'], $v['due'], $v['dueSource']]);
		[$d] = Prevention::unmarkDone($d, 1, '2027-02-01');
		$this->assertSame('2027-02-01', Prevention::view($d['items'][0], '2027-02-01')['due'], 'removing the date brings the appointment back');
	}

	public function testNormalizeIsDefensive(): void {
		$this->assertSame(Prevention::emptyData(), Prevention::normalize(''));
		$this->assertSame(Prevention::emptyData(), Prevention::normalize('{broken'));
		$this->assertSame(Prevention::emptyData(), Prevention::normalize('"text"'));
		$this->assertSame(Prevention::emptyData(), Prevention::normalize('{"items":"x"}'));
		$stored = json_encode(['next' => 3, 'items' => [
			['id' => 1, 'kind' => 'vaccine', 'preset' => 'flu', 'name' => '', 'interval' => 12, 'next' => null, 'note' => '', 'done' => [['date' => '2026-01-01', 'note' => '']]],
			['id' => 1, 'kind' => 'vaccine', 'preset' => 'gp', 'name' => '', 'interval' => 12, 'next' => null, 'note' => '', 'done' => []], // duplicate id
			['id' => 2, 'kind' => 'bogus', 'name' => 'x'], // invalid kind
			['id' => 'x', 'kind' => 'vaccine', 'name' => 'x'],
			['id' => 4, 'kind' => 'checkup', 'preset' => null, 'name' => '<b>bad</b>', 'interval' => 1, 'done' => []],
			'string',
		]]);
		$n = Prevention::normalize($stored);
		$this->assertSame([1], array_column($n['items'], 'id'));
		$this->assertSame(3, $n['next'], 'the stored counter is kept (and is always above the kept ids)');
	}

	// ---- reminders ----

	public function testReminderLeadAndHours(): void {
		foreach ([0, 14, 30, 60, '14', '60'] as $ok) {
			$this->assertTrue(Prevention::lead($ok) !== null, (string)$ok);
		}
		foreach ([1, 15, 90, -1, '', 'x', null, 30.5, true] as $bad) {
			$this->assertNull(Prevention::lead($bad), json_encode($bad));
		}
		$this->assertSame(30, Prevention::DEFAULT_LEAD);
		$this->assertFalse(Prevention::reminderHour(7));
		$this->assertTrue(Prevention::reminderHour(8));
		$this->assertTrue(Prevention::reminderHour(20));
		$this->assertFalse(Prevention::reminderHour(21));
		$this->assertFalse(Prevention::reminderHour(0));
	}

	public function testOneReminderPerEpisode(): void {
		$t = '2026-12-17';
		$flu = $this->item(['id' => 1, 'interval' => 12, 'done' => $this->done('2026-01-10')]); // due 2027-01-10, 24 days ahead
		[$r, $sent] = Prevention::reminders([$flu], [], 30, $t);
		$this->assertSame([['id' => 1, 'due' => '2027-01-10', 'days' => 24, 'overdue' => false]], $r);
		$this->assertSame(['1' => '2027-01-10'], $sent);
		[$r, $sent2] = Prevention::reminders([$flu], $sent, 30, $t);
		$this->assertSame([], $r, 'the same episode is announced only once');
		$this->assertSame($sent, $sent2);
		[$r] = Prevention::reminders([$flu], $sent, 30, '2027-01-11');
		$this->assertSame([], $r, 'and not again when it becomes overdue');
		// done again: a new due date is a new episode
		$flu['done'] = $this->done('2027-01-12', '2026-01-10');
		[$r] = Prevention::reminders([$flu], $sent, 30, '2027-01-12');
		$this->assertSame([], $r, 'next due 2028-01-12 is far away');
		[$r, $s3] = Prevention::reminders([$flu], $sent, 30, '2027-12-20');
		$this->assertSame('2028-01-12', $r[0]['due']);
		$this->assertSame(['1' => '2028-01-12'], $s3);
	}

	public function testReminderLeadTimeAndOverdue(): void {
		$t = '2026-12-17';
		$it = $this->item(['id' => 2, 'interval' => 12, 'done' => $this->done('2026-02-17')]); // due 2027-02-17: 62 days ahead
		foreach ([[0, false], [14, false], [30, false], [60, false]] as [$lead, $exp]) {
			$this->assertSame($exp, Prevention::reminders([$it], [], $lead, $t)[0] !== [], 'lead ' . $lead);
		}
		$it2 = $this->item(['id' => 2, 'interval' => 12, 'done' => $this->done('2026-01-17')]); // due 2027-01-17: 31 days ahead
		$this->assertSame([false, false, false, true], array_map(fn ($l) => Prevention::reminders([$it2], [], $l, $t)[0] !== [], [0, 14, 30, 60]));
		$over = $this->item(['id' => 3, 'interval' => 12, 'done' => $this->done('2025-01-01')]);
		[$r] = Prevention::reminders([$over], [], 0, $t);
		$this->assertTrue($r[0]['overdue']);
		$this->assertSame(-350, $r[0]['days']);
		$due0 = $this->item(['id' => 4, 'interval' => 12, 'done' => $this->done('2025-12-17')]);
		$this->assertSame(1, count(Prevention::reminders([$due0], [], 0, $t)[0]), 'lead 0: on the due date');
	}

	public function testReminderMarkersAreTidy(): void {
		$t = '2026-12-17';
		$a = $this->item(['id' => 1, 'interval' => 12, 'done' => $this->done('2025-01-01')]);
		$never = $this->item(['id' => 2, 'interval' => 12]);
		$one = $this->item(['id' => 3, 'interval' => 0, 'done' => $this->done('2001-01-01')]);
		[$r, $s] = Prevention::reminders([$a, $never, $one], ['1' => '2025-06-01', '2' => '2000-01-01', '3' => '2000-01-01', '9' => '2000-01-01'], 30, $t);
		$this->assertSame([1], array_column($r, 'id'), 'the old episode of entry 1 is replaced by the new due date');
		$this->assertSame(['1' => '2026-01-01'], $s, 'markers of entries without a due date or that no longer exist are dropped');
		// an appointment is announced too, once
		$ap = $this->item(['id' => 5, 'interval' => 0, 'next' => '2026-12-30']);
		[$r, $s] = Prevention::reminders([$ap], [], 14, $t);
		$this->assertSame(13, $r[0]['days']);
		$this->assertSame([], Prevention::reminders([$ap], $s, 14, $t)[0]);
		$ap['next'] = '2027-01-02';
		$this->assertSame(1, count(Prevention::reminders([$ap], $s, 30, $t)[0]), 'a moved appointment is a new episode');
	}

	// ---- presets and texts ----

	public function testPresetsAreCompleteAndSane(): void {
		$p = Prevention::PRESETS;
		$this->assertTrue(count($p) >= 14 && count($p) <= 20, 'a short, neutral set');
		foreach ($p as $key => $x) {
			$this->assertTrue((bool)preg_match('/^[a-z]+$/D', (string)$key), 'key ' . $key);
			$this->assertContains($x['kind'], Prevention::KINDS);
			$this->assertTrue(is_int($x['months']) && $x['months'] >= 0 && $x['months'] <= Prevention::MAX_INTERVAL, $key);
			$this->assertSame($x['months'], Prevention::clean(['preset' => $key], self::TODAY)['interval'], $key);
		}
		$this->assertSame([120, 60, 12, 12, 0, 0, 0, 0, 0, 0], array_map(fn ($k) => $p[$k]['months'], ['tdap', 'tbe', 'flu', 'covid', 'mmr', 'hepa', 'hepb', 'hpv', 'pneumo', 'zoster']));
		$this->assertSame([24, 6, 24, 24, 120], array_map(fn ($k) => $p[$k]['months'], ['gp', 'dentist', 'skin', 'eyes', 'colon']));
		$this->assertTrue(count(array_filter($p, fn ($x) => $x['kind'] === 'vaccine')) >= 5 && count(array_filter($p, fn ($x) => $x['kind'] === 'checkup')) >= 5);
		$this->assertCount(count($p), Prevention::presets());
		$this->assertSame(['key' => 'tdap', 'kind' => 'vaccine', 'months' => 120], Prevention::presets()[0]);
	}

	public function testNotificationTextsInEveryLanguage(): void {
		$this->assertNull(PreventMessages::notification('meds_due', [], 'en'));
		foreach (PreventMessages::keys() as $k) {
			$this->assertSame(['de', 'en', 'it', 'es'], PreventMessages::languages($k), $k);
		}
		foreach (['de', 'en', 'it', 'es'] as $l) {
			$t = PreventMessages::notification('prevent_due', ['n' => 3], $l);
			$this->assertTrue($t !== null && $t[0] !== '' && str_contains($t[1], '3'), $l);
			$this->assertStringNotContainsString('{n}', $t[1]);
		}
		$this->assertStringContainsString('Impfung', PreventMessages::notification('prevent_due', ['n' => 1], 'de')[1]);
		$this->assertStringContainsString('vacun', PreventMessages::notification('prevent_due', ['n' => 1], 'es')[1]);
		$this->assertStringContainsString('vaccin', PreventMessages::notification('prevent_due', ['n' => 1], 'it')[1]);
		$this->assertStringContainsString('Check-ups', PreventMessages::notification('prevent_due', ['n' => 1], 'fr')[0], 'unknown language: English');
	}

	public function testPrivacyWiring(): void {
		$root = dirname(__DIR__, 2);
		$read = fn (string $f) => (string)file_get_contents($root . '/' . $f);
		$this->assertStringContainsString('prevent->exportDoc', $read('lib/Service/DataService.php'), 'part of the personal export');
		$this->assertStringContainsString('prevent->deleteAll', $read('lib/Service/DataService.php'), 'deleted with "delete all data"');
		$this->assertStringContainsString('prevent->deleteAll', $read('lib/Listener/UserDeletedListener.php'), 'deleted with the account');
		// the planner stays out of every outbound path: AI, chat, share links, webhooks, automation, calendar, home assistant
		foreach (['lib/Service/ShareService.php', 'lib/Service/Outbound.php', 'lib/Service/Calendar.php', 'lib/Domain/Chat.php', 'lib/Domain/Agent.php', 'lib/Domain/AiTasks.php', 'lib/Controller/ApiController.php', 'lib/Controller/ShareController.php', 'lib/Controller/IngestController.php'] as $f) {
			$s = strtolower($read($f));
			$this->assertFalse(str_contains($s, 'prevent') || str_contains($s, 'vaccin'), $f . ' must not know the planner');
		}
		$this->assertStringContainsString("'prevent#state'", $read('appinfo/routes.php'));
		$this->assertStringContainsString('PreventReminderJob', $read('appinfo/info.xml'));
		$this->assertStringContainsString('PreventNotifier', $read('lib/AppInfo/Application.php'));
		$this->assertStringContainsString("'prevent_data'", $read('lib/Service/PreventStore.php'));
		foreach (['lib/Controller/PreventController.php', 'lib/Cron/PreventReminderJob.php'] as $f) {
			$this->assertFalse((bool)preg_match('/logger->\w+\([^;]*getMessage/', $read($f)), $f . ': only the class of an error is logged, never its message');
		}
	}
}
