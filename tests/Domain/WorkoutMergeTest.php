<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Tests\Domain;

use OCA\HealthCheck\Domain\WorkoutMerge;
use OCA\HealthCheck\Tests\TestCase;

class WorkoutMergeTest extends TestCase {
	private const PIXEL = 'Health Connect · Pixel 8 Phone';

	private function w(array $o = []): array {
		return $o + ['wkey' => 'k1', 'activity' => 'Cycling', 'source' => self::PIXEL, 'start_ts' => 1000, 'end_ts' => 4600, 'duration_min' => 60.0,
			'distance_m' => null, 'kcal' => 300.0, 'hr_avg' => null];
	}

	/** a row as the database returns it */
	private function row(array $o = []): array {
		return $o + ['id' => '7', 'wkey' => 'k1', 'activity' => 'Cycling', 'source' => self::PIXEL, 'start_ts' => '1000', 'end_ts' => '4600', 'duration_min' => '60',
			'distance_m' => null, 'kcal' => '300', 'hr_avg' => null];
	}

	public function testUnchangedWorkoutWritesNothing(): void {
		$this->assertSame([], WorkoutMerge::changes($this->row(), $this->w()));
		$this->assertSame([], WorkoutMerge::changes($this->row(['distance_m' => '46143', 'hr_avg' => '131']), $this->w()), 'missing values are kept');
	}

	public function testCorrectedValuesWin(): void {
		$this->assertSame(['distance_m' => 46143, 'kcal' => 900], WorkoutMerge::changes($this->row(), $this->w(['distance_m' => 46143.0, 'kcal' => 900.0])));
		$this->assertSame(['activity' => 'Running', 'end_ts' => 4900, 'duration_min' => 65.0], WorkoutMerge::changes($this->row(), $this->w(['activity' => 'Running', 'end_ts' => 4900, 'duration_min' => 65.0])));
	}

	public function testOnlyTheSameOriginIsUpdated(): void {
		$new = $this->w(['kcal' => 900.0]);
		$this->assertSame([], WorkoutMerge::changes($this->row(['source' => 'Apple Watch']), $new), 'the Android app does not touch other sources');
		$this->assertSame([], WorkoutMerge::changes($this->row(), $this->w(['source' => 'Apple Watch', 'kcal' => 900.0])), 'and other sources do not touch it');
		$this->assertSame(['source' => 'Health Connect · Pixel 9 Phone'], WorkoutMerge::changes($this->row(), $this->w(['source' => 'Health Connect · Pixel 9 Phone'])), 'a new phone');
		$long = str_repeat('x', 63) . 'é';
		$this->assertTrue(WorkoutMerge::sameOrigin(str_repeat('x', 63), $long), 'the stored source is cut at 64 bytes without breaking a letter');
	}

	public function testMatchPrefersTheSameSourceThenTheClosestStart(): void {
		$this->assertNull(WorkoutMerge::match([], $this->w()));
		$rows = [$this->row(['id' => '1', 'source' => 'Apple Watch']), $this->row(['id' => '2', 'start_ts' => '900']), $this->row(['id' => '3', 'start_ts' => '1010'])];
		$this->assertSame('3', WorkoutMerge::match($rows, $this->w())['id']);
		$this->assertSame('1', WorkoutMerge::match([$rows[0]], $this->w())['id'], 'another source still prevents a duplicate');
	}
}
