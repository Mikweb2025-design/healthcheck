<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Tests\Domain;

use OCA\HealthCheck\Domain\Meds;
use OCA\HealthCheck\Domain\MedsImpact;
use OCA\HealthCheck\Domain\MedsMessages;
use OCA\HealthCheck\Tests\TestCase;

class MedsTest extends TestCase {
	private function item(array $o = []): array {
		return $o + ['id' => 1, 'name' => 'Vitamin D', 'kind' => 'supp', 'dose' => 20.0, 'unit' => 'mcg', 'sched' => 'daily', 'times' => ['08:00'], 'weekdays' => [], 'startDay' => '2026-01-01',
			'endDay' => null, 'schedFrom' => '2026-01-01', 'notes' => null, 'color' => '#7c6cf2', 'icon' => 'pill', 'stock' => null, 'perDose' => 1.0, 'refillDays' => 7, 'remind' => true, 'refillAlert' => true];
	}

	private function tz(string $n = 'Europe/Berlin'): \DateTimeZone {
		return new \DateTimeZone($n);
	}

	private function bad(array $in, string $today = '2026-06-10'): string {
		try {
			Meds::clean($in, $today);
		} catch (\InvalidArgumentException $e) {
			return $e->getMessage();
		}
		return '';
	}

	private function ok(): array {
		return ['name' => 'Ramipril', 'kind' => 'med', 'dose' => '5', 'unit' => 'mg', 'schedule' => 'daily', 'times' => ['08:00', '20:00']];
	}

	// ---- validation ----

	public function testCleanAcceptsAndNormalises(): void {
		$c = Meds::clean(['name' => '  <b>Ramipril</b> ', 'dose' => '2,5', 'unit' => 'mg', 'schedule' => 'daily', 'times' => ['8:00', '20:00', '08:00'], 'stock' => '30', 'notes' => "line\x00x"], '2026-06-10');
		$this->assertSame('Ramipril', $c['name']);
		$this->assertSame(2.5, $c['dose']);
		$this->assertSame(['08:00', '20:00'], $c['times']);
		$this->assertSame('2026-06-10', $c['startDay']);
		$this->assertSame(30.0, $c['stock']);
		$this->assertFalse(str_contains((string)$c['notes'], "\x00"));
	}

	public function testCleanRejectsEveryBadField(): void {
		$ok = $this->ok();
		$this->assertSame('', $this->bad($ok));
		$this->assertSame('name', $this->bad(['name' => '   '] + $ok));
		$this->assertSame(80, mb_strlen(Meds::clean(['name' => str_repeat('x', 200)] + $ok, '2026-06-10')['name'])); // long text is cut, not stored whole
		$this->assertSame('kind', $this->bad(['kind' => 'drug'] + $ok));
		$this->assertSame('dose', $this->bad(['dose' => '-1'] + $ok));
		$this->assertSame('dose', $this->bad(['dose' => 'abc'] + $ok));
		$this->assertSame('dose', $this->bad(['dose' => '1e9'] + $ok));
		$this->assertSame('unit', $this->bad(['unit' => 'kg'] + $ok));
		$this->assertSame('schedule', $this->bad(['schedule' => 'monthly'] + $ok));
		$this->assertSame('times', $this->bad(['times' => []] + $ok));
		$this->assertSame('times', $this->bad(['times' => ['25:00']] + $ok));
		$this->assertSame('times', $this->bad(['times' => ['08:60']] + $ok));
		$this->assertSame('times', $this->bad(['times' => 'x'] + $ok));
		$this->assertSame('times', $this->bad(['times' => ['01:00', '02:00', '03:00', '04:00', '05:00', '06:00', '07:00', '08:00', '09:00']] + $ok));
		$this->assertSame('weekdays', $this->bad(['schedule' => 'weekdays', 'weekdays' => []] + $ok));
		$this->assertSame('weekdays', $this->bad(['schedule' => 'weekdays', 'weekdays' => [0, 8]] + $ok));
		$this->assertSame('startDay', $this->bad(['startDay' => '2026-02-30'] + $ok));
		$this->assertSame('startDay', $this->bad(['startDay' => 'yesterday'] + $ok));
		$this->assertSame('endDay', $this->bad(['startDay' => '2026-06-01', 'endDay' => '2026-05-31'] + $ok));
		$this->assertSame('color', $this->bad(['color' => 'red'] + $ok));
		$this->assertSame('icon', $this->bad(['icon' => '<script>'] + $ok));
		$this->assertSame('stock', $this->bad(['stock' => '-5'] + $ok));
		$this->assertSame('perDose', $this->bad(['perDose' => '0'] + $ok));
		$this->assertSame('refillDays', $this->bad(['refillDays' => 0] + $ok));
		$this->assertSame('refillDays', $this->bad(['refillDays' => 91] + $ok));
	}

	public function testCleanPrnNeedsNoTimes(): void {
		$c = Meds::clean(['name' => 'Ibuprofen', 'schedule' => 'prn', 'times' => ['09:00']], '2026-06-10');
		$this->assertSame([], $c['times']);
		$this->assertSame('prn', $c['sched']);
	}

	public function testHtmlIsStrippedFromNotes(): void {
		$c = Meds::clean($this->ok() + ['notes' => '<img src=x onerror=alert(1)>with food'], '2026-06-10');
		$this->assertStringNotContainsString('<', (string)$c['notes']);
	}

	// ---- schedule expansion ----

	public function testSlotsWeekdaysAndEndDate(): void {
		$m = $this->item(['sched' => 'weekdays', 'weekdays' => [1, 3], 'times' => ['07:00', '19:00'], 'endDay' => '2026-06-17']);
		$this->assertSame(['07:00', '19:00'], Meds::slotsOn($m, '2026-06-15')); // Monday
		$this->assertSame([], Meds::slotsOn($m, '2026-06-16')); // Tuesday
		$this->assertSame(['07:00', '19:00'], Meds::slotsOn($m, '2026-06-17')); // Wednesday, last day
		$this->assertSame([], Meds::slotsOn($m, '2026-06-22')); // after the end
		$this->assertSame([], Meds::slotsOn($m, '2025-12-31')); // before the start
	}

	public function testAsNeededHasNoSlots(): void {
		$m = $this->item(['sched' => 'prn', 'times' => []]);
		$this->assertSame([], Meds::slotsOn($m, '2026-06-15'));
		$this->assertSame([], Meds::countedSlots($m, '2026-06-15', []));
	}

	public function testIsoWeekday(): void {
		$this->assertSame(1, Meds::isoWeekday('2026-06-15'));
		$this->assertSame(7, Meds::isoWeekday('2026-06-21'));
	}

	public function testDstSpringForwardSlotsStayOnePerDay(): void {
		$tz = $this->tz();
		// 2026-03-29: 02:00 -> 03:00 in Berlin, 02:30 does not exist
		$m = $this->item(['times' => ['02:30', '08:00']]);
		$rows = Meds::dayRows($m, '2026-03-29', [], (new \DateTimeImmutable('2026-03-29 12:00', $tz))->getTimestamp(), $tz);
		$this->assertCount(2, $rows);
		$this->assertSame(Meds::dueAt('2026-03-29', '02:30', $tz), (new \DateTimeImmutable('2026-03-29 03:30', $tz))->getTimestamp());
		$this->assertTrue($rows[0]['dueAt'] < $rows[1]['dueAt']);
		// the day is 23 hours long, the evening slot still falls where the wall clock says
		$this->assertSame(23 * 3600, Meds::dueAt('2026-03-30', '00:00', $tz) - Meds::dueAt('2026-03-29', '00:00', $tz));
	}

	public function testDstFallBackDayIsTwentyFiveHours(): void {
		$tz = $this->tz();
		$this->assertSame(25 * 3600, Meds::dueAt('2026-10-26', '00:00', $tz) - Meds::dueAt('2026-10-25', '00:00', $tz));
		$m = $this->item(['times' => ['02:30']]); // happens twice: first occurrence counts
		$rows = Meds::dayRows($m, '2026-10-25', [], (new \DateTimeImmutable('2026-10-25 12:00', $tz))->getTimestamp(), $tz);
		$this->assertCount(1, $rows);
		$this->assertSame('missed', $rows[0]['status']);
	}

	public function testDifferentTimeZonesGiveDifferentInstants(): void {
		$a = Meds::dueAt('2026-06-10', '08:00', $this->tz('Europe/Berlin'));
		$b = Meds::dueAt('2026-06-10', '08:00', $this->tz('America/New_York'));
		$this->assertSame(6 * 3600, $b - $a);
	}

	// ---- statuses ----

	public function testSlotStatusTransitions(): void {
		$tz = $this->tz();
		$due = Meds::dueAt('2026-06-10', '08:00', $tz);
		$this->assertSame('upcoming', Meds::slotStatus('2026-06-10', '08:00', null, $due - 31 * 60, $tz)['status']);
		$this->assertSame('due', Meds::slotStatus('2026-06-10', '08:00', null, $due - 29 * 60, $tz)['status']);
		$this->assertSame('due', Meds::slotStatus('2026-06-10', '08:00', null, $due + 179 * 60, $tz)['status']);
		$this->assertSame('missed', Meds::slotStatus('2026-06-10', '08:00', null, $due + 181 * 60, $tz)['status']);
		$this->assertSame('taken', Meds::slotStatus('2026-06-10', '08:00', ['status' => 'taken', 'at' => $due], $due + 999999, $tz)['status']);
		$this->assertSame('skipped', Meds::slotStatus('2026-06-10', '08:00', ['status' => 'skipped', 'at' => $due], $due, $tz)['status']);
		$later = ['status' => 'later', 'at' => $due, 'snoozeUntil' => $due + 3600];
		$this->assertSame('later', Meds::slotStatus('2026-06-10', '08:00', $later, $due + 600, $tz)['status']);
		$this->assertSame('due', Meds::slotStatus('2026-06-10', '08:00', $later, $due + 3700, $tz)['status']);
	}

	// ---- adherence ----

	public function testAdherenceMaths(): void {
		$tz = $this->tz();
		$m = $this->item(['times' => ['08:00', '20:00']]);
		$now = (new \DateTimeImmutable('2026-01-04 12:00', $tz))->getTimestamp();
		// Jan 1: both taken, Jan 2: one taken, one skipped, Jan 3: nothing logged (two missed), Jan 4 08:00 taken, 20:00 still to come
		$logs = [1 => [
			'2026-01-01' => ['08:00' => ['status' => 'taken', 'at' => 1], '20:00' => ['status' => 'taken', 'at' => 1]],
			'2026-01-02' => ['08:00' => ['status' => 'taken', 'at' => 1], '20:00' => ['status' => 'skipped', 'at' => 1]],
			'2026-01-04' => ['08:00' => ['status' => 'taken', 'at' => 1]],
		]];
		$a = Meds::adherence([$m], $logs, '2026-01-01', '2026-01-04', $now, $tz);
		$t = $a['items'][1]['total'];
		$this->assertSame(4, $t['taken']);
		$this->assertSame(1, $t['skipped']);
		$this->assertSame(2, $t['missed']);
		$this->assertSame(1, $t['pending']);
		$this->assertSame(57.1, $a['items'][1]['pct']); // 4 of 7 decided doses, the open one does not count
		$this->assertSame(57.1, $a['total']['pct']);
		$this->assertSame('4', Meds::level($a['items'][1]['days']['2026-01-01']));
		$this->assertSame('2', Meds::level($a['items'][1]['days']['2026-01-02']));
		$this->assertSame('0', Meds::level($a['items'][1]['days']['2026-01-03']));
		$this->assertSame('pending', Meds::level(['taken' => 0, 'skipped' => 0, 'missed' => 0, 'pending' => 2]));
		$this->assertSame('none', Meds::level(['taken' => 0, 'skipped' => 0, 'missed' => 0, 'pending' => 0]));
	}

	public function testAdherenceNeverInventsHistoryBeforeSchedFrom(): void {
		$tz = $this->tz();
		$m = $this->item(['schedFrom' => '2026-01-03']);
		$now = (new \DateTimeImmutable('2026-01-05 23:00', $tz))->getTimestamp();
		$a = Meds::adherence([$m], [], '2026-01-01', '2026-01-05', $now, $tz);
		$this->assertSame(3, $a['items'][1]['total']['missed']); // only Jan 3, 4, 5
		$this->assertFalse(isset($a['items'][1]['days']['2026-01-02']));
	}

	public function testAdherenceKeepsLoggedDosesOfAnEarlierSchedule(): void {
		$tz = $this->tz();
		$m = $this->item(['times' => ['09:00'], 'schedFrom' => '2026-01-03']);
		$now = (new \DateTimeImmutable('2026-01-05 23:00', $tz))->getTimestamp();
		$logs = [1 => ['2026-01-01' => ['08:00' => ['status' => 'taken', 'at' => 1]]]];
		$a = Meds::adherence([$m], $logs, '2026-01-01', '2026-01-02', $now, $tz);
		$this->assertSame(1, $a['items'][1]['total']['taken']);
	}

	public function testAdherenceNullWithoutDecidedDoses(): void {
		$tz = $this->tz();
		$now = (new \DateTimeImmutable('2026-01-01 05:00', $tz))->getTimestamp();
		$a = Meds::adherence([$this->item()], [], '2026-01-01', '2026-01-01', $now, $tz);
		$this->assertNull($a['items'][1]['pct']);
	}

	public function testAsNeededItemsDoNotCountForAdherence(): void {
		$tz = $this->tz();
		$m = $this->item(['sched' => 'prn', 'times' => []]);
		$a = Meds::adherence([$m], [1 => ['2026-01-02' => ['x1' => ['status' => 'taken', 'at' => 1]]]], '2026-01-01', '2026-01-03', time(), $tz);
		$this->assertNull($a['items'][1]['pct']);
	}

	// ---- streaks ----

	public function testStreaks(): void {
		$full = ['taken' => 2, 'skipped' => 0, 'missed' => 0, 'pending' => 0];
		$miss = ['taken' => 1, 'skipped' => 0, 'missed' => 1, 'pending' => 0];
		$none = ['taken' => 0, 'skipped' => 0, 'missed' => 0, 'pending' => 0];
		$open = ['taken' => 1, 'skipped' => 0, 'missed' => 0, 'pending' => 1];
		$days = ['2026-01-01' => $full, '2026-01-02' => $full, '2026-01-03' => $none, '2026-01-04' => $full, '2026-01-05' => $miss, '2026-01-06' => $full, '2026-01-07' => $full, '2026-01-08' => $open];
		$s = Meds::streak($days, '2026-01-08');
		$this->assertSame(2, $s['current']); // the open day neither counts nor breaks
		$this->assertSame(3, $s['best']); // Jan 1, 2, (3 neutral), 4
		$this->assertSame(0, Meds::streak(['2026-01-01' => $miss], '2026-01-01')['current']);
		$this->assertSame(['current' => 0, 'best' => 0], Meds::streak([], '2026-01-01'));
		$sk = ['taken' => 1, 'skipped' => 1, 'missed' => 0, 'pending' => 0];
		$this->assertSame(0, Meds::streak(['2026-01-01' => $sk], '2026-01-01')['current']); // a skipped dose breaks it
	}

	// ---- refill ----

	public function testRefillNullWithoutStock(): void {
		$this->assertNull(Meds::refill($this->item(), [], '2026-06-10', time(), $this->tz()));
	}

	public function testRefillCountsDaysWithOneDoseAWeekdayPlan(): void {
		$tz = $this->tz();
		$now = (new \DateTimeImmutable('2026-06-10 09:00', $tz))->getTimestamp(); // Wednesday, today's dose already past
		$m = $this->item(['stock' => 10.0, 'times' => ['08:00', '20:00'], 'refillDays' => 7]);
		$logs = ['2026-06-10' => ['08:00' => ['status' => 'taken', 'at' => $now]]];
		$r = Meds::refill($m, $logs, '2026-06-10', $now, $tz);
		// 10 units: 20:00 today (1), then 2/day: Jun 11-14 use 8, Jun 15 08:00 uses the 10th, 20:00 is the first without stock
		$this->assertSame('2026-06-15', $r['runsOutDay']);
		$this->assertSame(5, $r['daysLeft']); // today (the 20:00 dose) and Jun 11-14 are covered completely
		$this->assertTrue($r['low']);
		$this->assertFalse($r['empty']);
	}

	public function testRefillRespectsWeekdaysPerDoseAndEndDate(): void {
		$tz = $this->tz();
		$now = (new \DateTimeImmutable('2026-06-10 06:00', $tz))->getTimestamp();
		$m = $this->item(['sched' => 'weekdays', 'weekdays' => [1], 'times' => ['08:00'], 'stock' => 4.0, 'perDose' => 2.0, 'refillDays' => 7]);
		$r = Meds::refill($m, [], '2026-06-10', $now, $tz);
		// Mondays Jun 15 and Jun 22 use 2 each, Jun 29 has no stock
		$this->assertSame('2026-06-29', $r['runsOutDay']);
		$this->assertFalse($r['low']);
		$m['endDay'] = '2026-06-25';
		$r = Meds::refill($m, [], '2026-06-10', $now, $tz);
		$this->assertNull($r['runsOutDay']); // lasts until the course ends
		$this->assertNull($r['daysLeft']);
	}

	public function testRefillEmptyAndAsNeeded(): void {
		$tz = $this->tz();
		$now = (new \DateTimeImmutable('2026-06-10 06:00', $tz))->getTimestamp();
		$r = Meds::refill($this->item(['stock' => 0.0]), [], '2026-06-10', $now, $tz);
		$this->assertTrue($r['empty']);
		$this->assertSame(0, $r['daysLeft']);
		// as needed: 14 doses in the last 14 days = 1/day, 5 on hand -> 5 days
		$logs = [];
		for ($i = 0; $i < 14; $i++) {
			$logs[date('Y-m-d', strtotime("2026-06-10 -$i day"))] = ['x1' => ['status' => 'taken', 'at' => 1]];
		}
		$p = $this->item(['sched' => 'prn', 'times' => [], 'stock' => 5.0]);
		$r = Meds::refill($p, $logs, '2026-06-10', $now, $tz);
		$this->assertSame(5, $r['daysLeft']);
		$this->assertSame('2026-06-15', $r['runsOutDay']);
		$this->assertNull(Meds::refill($p, [], '2026-06-10', $now, $tz)['daysLeft']); // no use, no projection
	}

	// ---- quiet hours and reminders ----

	public function testQuietHoursWrapAroundMidnight(): void {
		$at = fn (string $t) => new \DateTimeImmutable('2026-06-10 ' . $t, $this->tz());
		$this->assertTrue(Meds::inQuietHours($at('23:30'), '22:00', '07:00'));
		$this->assertTrue(Meds::inQuietHours($at('03:00'), '22:00', '07:00'));
		$this->assertFalse(Meds::inQuietHours($at('07:00'), '22:00', '07:00'));
		$this->assertFalse(Meds::inQuietHours($at('12:00'), '22:00', '07:00'));
		$this->assertTrue(Meds::inQuietHours($at('13:00'), '12:00', '14:00'));
		$this->assertFalse(Meds::inQuietHours($at('13:00'), '12:00', '12:00'));
		$this->assertFalse(Meds::inQuietHours($at('13:00'), null, null));
	}

	public function testDueRemindersOncePerSlotOnlyWhenOptedIn(): void {
		$tz = $this->tz();
		$m = $this->item(['times' => ['08:00', '20:00']]);
		$now = (new \DateTimeImmutable('2026-06-10 08:05', $tz))->getTimestamp();
		$r = Meds::dueReminders([$m], [], $now, $tz, []);
		$this->assertCount(1, $r);
		$this->assertSame('08:00', $r[0]['slot']);
		$this->assertCount(0, Meds::dueReminders([$m], [], $now, $tz, [$r[0]['key'] => $now])); // already sent
		$this->assertCount(0, Meds::dueReminders([$m], [1 => ['2026-06-10' => ['08:00' => ['status' => 'taken', 'at' => $now]]]], $now, $tz, []));
		$this->assertCount(0, Meds::dueReminders([$this->item(['remind' => false])], [], $now, $tz, []));
		$this->assertCount(0, Meds::dueReminders([$this->item(['sched' => 'prn', 'times' => []])], [], $now, $tz, []));
		$early = (new \DateTimeImmutable('2026-06-10 07:50', $tz))->getTimestamp();
		$this->assertCount(0, Meds::dueReminders([$m], [], $early, $tz, [])); // not due yet
		$late = (new \DateTimeImmutable('2026-06-10 17:00', $tz))->getTimestamp();
		$this->assertCount(0, Meds::dueReminders([$this->item(['times' => ['08:00']])], [], $late, $tz, [])); // beyond the 8 h window
	}

	public function testReminderHeldByQuietHoursIsStillSentWhenTheyEnd(): void {
		$tz = $this->tz();
		$m = $this->item(['times' => ['06:00']]);
		$end = (new \DateTimeImmutable('2026-06-10 07:00', $tz))->getTimestamp();
		$this->assertCount(1, Meds::dueReminders([$m], [], $end, $tz, []));
	}

	public function testSnoozeCreatesANewReminderKey(): void {
		$tz = $this->tz();
		$m = $this->item();
		$due = Meds::dueAt('2026-06-10', '08:00', $tz);
		$logs = [1 => ['2026-06-10' => ['08:00' => ['status' => 'later', 'at' => $due, 'snoozeUntil' => $due + 1800]]]];
		$this->assertCount(0, Meds::dueReminders([$m], $logs, $due + 600, $tz, [])); // still snoozed
		$r = Meds::dueReminders([$m], $logs, $due + 1900, $tz, []);
		$this->assertCount(1, $r);
		$this->assertStringContainsString('|' . ($due + 1800), $r[0]['key']);
	}

	public function testPruneSent(): void {
		$p = Meds::pruneSent(['a' => 100, 'b' => 1000000, 'c' => 'x'], 1000000 + 10);
		$this->assertSame(['b' => 1000000], $p);
	}

	// ---- schedFrom ----

	public function testSchedFromMovesOnlyWhenTheScheduleChanges(): void {
		$old = $this->item(['schedFrom' => '2026-01-05']);
		$same = Meds::clean(['name' => 'Vitamin D', 'dose' => 20, 'unit' => 'mcg', 'schedule' => 'daily', 'times' => ['08:00'], 'startDay' => '2026-01-01'], '2026-06-10');
		$this->assertSame('2026-01-05', Meds::schedFrom($same, $old, '2026-06-10'));
		$changed = $same;
		$changed['times'] = ['09:00'];
		$this->assertSame('2026-06-10', Meds::schedFrom($changed, $old, '2026-06-10'));
		$this->assertSame('2026-06-10', Meds::schedFrom($same, null, '2026-06-10'));
		$future = $same;
		$future['startDay'] = '2026-07-01';
		$this->assertSame('2026-07-01', Meds::schedFrom($future, null, '2026-06-10'));
	}

	// ---- messages (server texts) ----

	public function testNotificationTextsInAllLanguages(): void {
		foreach (['en', 'de', 'it', 'es'] as $l) {
			foreach (['meds_due', 'meds_refill'] as $s) {
				$plain = MedsMessages::notification($s, ['n' => 2, 'days' => 3, 'day' => '2026-06-15'], $l);
				$named = MedsMessages::notification($s, ['n' => 2, 'days' => 3, 'names' => 'Aspirin', 'name' => 'Aspirin', 'day' => '2026-06-15'], $l);
				$this->assertTrue($plain !== null && $plain[0] !== '' && $plain[1] !== '', "$s $l");
				$this->assertStringNotContainsString('{', $plain[1], "$s $l placeholder");
				$this->assertStringNotContainsString('Aspirin', $plain[1], "$s $l must not leak names unless asked");
				$this->assertStringContainsString('Aspirin', $named[1], "$s $l named");
				$this->assertStringNotContainsString('{', $named[1], "$s $l placeholder named");
			}
		}
		$this->assertNull(MedsMessages::notification('unknown', [], 'en'));
		foreach (MedsMessages::keys() as $k) {
			$this->assertSame(['de', 'en', 'es', 'it'], (function () use ($k) { $l = MedsMessages::languages($k); sort($l); return $l; })(), $k);
		}
	}

	// ---- authorization and privacy, checked on the source ----

	public function testEveryMedsRouteGoesToTheOwnerOnlyController(): void {
		$routes = require __DIR__ . '/../../appinfo/routes.php';
		$n = 0;
		foreach ($routes['routes'] as $r) {
			if (str_starts_with($r['name'], 'meds#')) {
				$n++;
				$this->assertTrue(str_starts_with($r['url'], '/api/meds'), $r['name']);
				if (isset($r['requirements']['id'])) {
					$this->assertSame('\d+', $r['requirements']['id']);
				}
			}
		}
		$this->assertTrue($n >= 9, 'routes found: ' . $n);
		$src = (string)file_get_contents(__DIR__ . '/../../lib/Controller/MedsController.php');
		$this->assertSame(substr_count($src, '#[NoAdminRequired]'), preg_match_all('/public function (overview|create|update|delete|stock|log|undo|impact|settings)\(/', $src));
		$this->assertTrue(str_contains($src, 'getUser()'), 'uid comes from the session');
		$this->assertFalse(str_contains($src, "getParam('uid')") || str_contains($src, '$this->request->getParam(\'user'), 'no uid from the request');
		$this->assertFalse(str_contains($src, '#[PublicPage]') || str_contains($src, '#[NoCSRFRequired]'));
	}

	public function testEveryStoreQueryIsScopedToTheUser(): void {
		$src = (string)file_get_contents(__DIR__ . '/../../lib/Service/MedsStore.php');
		preg_match_all('/public function (\w+)\(([^)]*)\)[^{]*\{(.*?)\n\t\}/s', $src, $mm, PREG_SET_ORDER);
		$this->assertTrue(count($mm) >= 8, 'methods found: ' . count($mm));
		foreach ($mm as $m) {
			if (!str_contains($m[3], 'getQueryBuilder')) {
				continue;
			}
			$this->assertTrue(str_contains($m[3], "'uid'") && str_contains($m[2], '$uid'), 'MedsStore::' . $m[1] . ' must filter by uid');
		}
	}

	public function testErasureAndExportAreWired(): void {
		$root = __DIR__ . '/../../lib/';
		$l = (string)file_get_contents($root . 'Listener/UserDeletedListener.php');
		$this->assertTrue(str_contains($l, 'meds->deleteAll'), 'user deletion removes medication data');
		$d = (string)file_get_contents($root . 'Service/DataService.php');
		$this->assertTrue(str_contains($d, 'meds->deleteAll') && str_contains($d, "'medications' => \$this->meds->exportDoc"), 'erase-all and export include medications');
		$this->assertTrue(str_contains($d, "unset(\$rep['meds'])"), 'the public report scope never carries medications');
		$s = (string)file_get_contents($root . 'Service/MedsService.php');
		$this->assertTrue(str_contains($s, 'aiConfigured()') && str_contains($s, "['ai']"), 'AI needs a configured AI and the opt-in');
		$this->assertTrue(str_contains($s, "'meds_ai'") && str_contains($s, "'meds_report'"));
		$store = (string)file_get_contents($root . 'Service/MedsStore.php');
		$this->assertTrue(str_contains($store, 'hc_med_log') && str_contains($store, 'hc_med'));
	}

	// ---- since I started ----

	private function rows(int $before, int $after, float $b, float $a): array {
		$rows = [];
		$start = '2026-04-01';
		for ($i = $before; $i >= 1; $i--) {
			$rows[] = ['day' => date('Y-m-d', strtotime("$start -$i day")), 'resting_hr' => $b + (($i * 7) % 3 - 1) * 0.5];
		}
		for ($i = 0; $i < $after; $i++) {
			$rows[] = ['day' => date('Y-m-d', strtotime("$start +$i day")), 'resting_hr' => $a + (($i * 5) % 3 - 1) * 0.5];
		}
		return $rows;
	}

	public function testImpactFindsAClearShiftAndStaysNeutral(): void {
		$r = MedsImpact::compute($this->rows(40, 40, 62.0, 58.0), '2026-04-01', '2026-05-10');
		$m = null;
		foreach ($r['metrics'] as $x) {
			if ($x['key'] === 'rhr') {
				$m = $x;
			}
		}
		$this->assertTrue($m !== null && $m['enough']);
		$this->assertSame('down', $m['direction']);
		$this->assertSame('clear', $m['strength']);
		$this->assertTrue(abs($m['delta'] + 4.0) < 0.6, 'delta ' . $m['delta']);
		$this->assertFalse(isset($m['better']) || isset($m['worse']));
		$this->assertSame(MedsImpact::compute($this->rows(40, 40, 62.0, 58.0), '2026-04-01', '2026-05-10'), $r); // deterministic
	}

	public function testImpactNeedsEnoughDaysOnBothSides(): void {
		$r = MedsImpact::compute($this->rows(40, 4, 62.0, 58.0), '2026-04-01', '2026-04-04');
		foreach ($r['metrics'] as $x) {
			if ($x['key'] === 'rhr') {
				$this->assertFalse($x['enough']);
			}
		}
		$flat = MedsImpact::compute($this->rows(40, 40, 60.0, 60.0), '2026-04-01', '2026-05-10');
		foreach ($flat['metrics'] as $x) {
			if ($x['key'] === 'rhr') {
				$this->assertTrue($x['direction'] === 'flat' || $x['strength'] === 'unclear');
			}
		}
	}

	public function testImpactLeavesOutExcludedDays(): void {
		$rows = $this->rows(40, 40, 62.0, 58.0);
		$ex = array_slice(array_column($rows, 'day'), 0, 20);
		$r = MedsImpact::compute($rows, '2026-04-01', '2026-05-10', $ex);
		foreach ($r['metrics'] as $x) {
			if ($x['key'] === 'rhr') {
				$this->assertSame(20, $x['nBefore']);
			}
		}
	}
}
