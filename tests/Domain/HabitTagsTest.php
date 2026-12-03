<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Tests\Domain;

use OCA\HealthCheck\Domain\DailyHook;
use OCA\HealthCheck\Domain\HabitTags;
use OCA\HealthCheck\Tests\TestCase;

class HabitTagsTest extends TestCase {
	public function testCleanAcceptsPresetsAndOwnLabels(): void {
		$this->assertSame(['alcohol', 'c:Yoga am Abend'], HabitTags::clean(['alcohol', 'c:Yoga am  Abend', 'alcohol'], '2026-12-02', '2026-12-03'));
		$this->assertSame(['none'], HabitTags::clean(['none'], '2026-12-03', '2026-12-03'));
		$this->assertSame(['stress'], HabitTags::clean(['none', 'stress'], '2026-12-03', '2026-12-03'), 'a tag and "nothing special" exclude each other');
		$this->assertSame([], HabitTags::clean([], '2026-12-03', '2026-12-03'));
	}

	public function testCleanRejectsBadInput(): void {
		foreach ([[['nope'], '2026-12-03'], [['c:'], '2026-12-03'], [['c:<script>'], '2026-12-03'], [[str_repeat('x', 5)], '2026-12-03'], [['alcohol'], '2026-12-04'], [['alcohol'], '2026-01-01'], [['alcohol'], 'x']] as [$tags, $day]) {
			try {
				HabitTags::clean($tags, $day, '2026-12-03');
				$this->assertTrue(false, 'accepted ' . json_encode($tags) . $day);
			} catch (\InvalidArgumentException) {
				$this->assertTrue(true);
			}
		}
		try {
			HabitTags::clean('alcohol', '2026-12-03', '2026-12-03');
			$this->assertTrue(false, 'string accepted');
		} catch (\InvalidArgumentException) {
			$this->assertTrue(true);
		}
	}

	public function testEventsTurnNothingSpecialIntoExplicitNo(): void {
		[$ev, $opts] = HabitTags::events([
			'2026-11-01' => ['alcohol', 'illness'], '2026-11-02' => ['none'], '2026-11-03' => ['travel', 'c:Sauna'], '2026-11-04' => ['none'],
		]);
		$this->assertSame(['2026-11-01'], $opts['illnessDays']);
		$this->assertSame(['2026-11-03'], $opts['travelDays']);
		$yes = array_filter($ev, fn ($e) => !isset($e['value']));
		$no = array_filter($ev, fn ($e) => isset($e['value']) && $e['value'] === 0);
		$this->assertSame(2, count($yes));
		$this->assertSame(4, count($no), 'two "nothing special" days x two tags in use');
		$this->assertTrue(!in_array('illness', array_column($ev, 'tag'), true));
	}

	public function testCustomUsedOrderedByUse(): void {
		$this->assertSame(['c:b', 'c:a'], HabitTags::customUsed(['d1' => ['c:a', 'c:b'], 'd2' => ['c:b'], 'd3' => ['alcohol']]));
	}

	public function testDailyHookDue(): void {
		$tz = new \DateTimeZone('Europe/Berlin');
		$at = fn (string $s) => new \DateTimeImmutable($s, $tz);
		$this->assertTrue(DailyHook::due($at('2026-12-03 07:10'), '2026-12-02', 7, '2026-12-02'));
		$this->assertTrue(!DailyHook::due($at('2026-12-03 06:59'), '2026-12-02', 7, '2026-12-02'), 'before the hour');
		$this->assertTrue(!DailyHook::due($at('2026-12-03 09:00'), '2026-12-03', 7, '2026-12-03'), 'already sent today');
		$this->assertTrue(!DailyHook::due($at('2026-12-03 09:00'), null, 7, '2026-11-20'), 'stale data is not announced as a daily summary');
		$this->assertTrue(!DailyHook::due($at('2026-12-03 09:00'), null, 7, null), 'no data');
		$this->assertSame(7, DailyHook::hour('7'));
		$this->assertNull(DailyHook::hour(24));
		$this->assertNull(DailyHook::hour('x'));
	}
}
