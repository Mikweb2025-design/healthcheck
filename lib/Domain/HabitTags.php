<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/** Lifestyle tags of the Habit Lab: presets, the person's own labels ("c:" + text), validation, events for HabitLab. Pure. */
final class HabitTags {
	public const PRESETS = ['alcohol', 'late_caffeine', 'late_meal', 'screen_late', 'stress', 'medication', 'travel', 'illness', 'hard_workout', 'nap', 'sauna_cold'];
	/** logged days without any tag ("nothing special") */
	public const NONE = 'none';
	public const MAX_PER_DAY = 12;
	public const MAX_CUSTOM = 12;
	/** tags that describe the context and are not tested as habits */
	public const CONTEXT = ['travel', 'illness'];

	/** @return list<string> */
	public static function clean(mixed $tags, string $day, string $today): array {
		if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) || $day > $today || $day < Insights::addDays($today, -60)) {
			throw new \InvalidArgumentException('day');
		}
		if (!is_array($tags) || count($tags) > self::MAX_PER_DAY + 1) {
			throw new \InvalidArgumentException('tags');
		}
		$out = [];
		foreach ($tags as $t) {
			$t = trim((string)$t);
			if ($t === self::NONE || in_array($t, self::PRESETS, true)) {
				$out[$t] = true;
				continue;
			}
			if (str_starts_with($t, 'c:')) {
				$label = trim((string)preg_replace('/\s+/u', ' ', mb_substr($t, 2)));
				if ($label === '' || mb_strlen($label) > 30 || !preg_match('/^[\pL\pN][\pL\pN _\-]*$/u', $label)) {
					throw new \InvalidArgumentException('tags');
				}
				$out['c:' . $label] = true;
				continue;
			}
			throw new \InvalidArgumentException('tags');
		}
		$out = array_keys($out);
		if (in_array(self::NONE, $out, true) && count($out) > 1) {
			$out = array_values(array_diff($out, [self::NONE])); // "nothing special" and a tag exclude each other
		}
		return $out;
	}

	/** @param array<string,list<string>> $byDay @return list<string> own labels in use */
	public static function customUsed(array $byDay): array {
		$c = [];
		foreach ($byDay as $tags) {
			foreach ($tags as $t) {
				if (str_starts_with($t, 'c:')) {
					$c[$t] = ($c[$t] ?? 0) + 1;
				}
			}
		}
		arsort($c);
		return array_slice(array_keys($c), 0, self::MAX_CUSTOM);
	}

	/**
	 * HabitLab events and options from the logged days. A day with only "nothing special" counts as an explicit "no" for every
	 * tag in use; illness and travel days are passed as context (excluded), not tested.
	 *
	 * @param array<string,list<string>> $byDay
	 * @return array{0:list<array>,1:array}
	 */
	public static function events(array $byDay): array {
		$used = [];
		foreach ($byDay as $tags) {
			foreach ($tags as $t) {
				if ($t !== self::NONE && !in_array($t, self::CONTEXT, true)) {
					$used[$t] = true;
				}
			}
		}
		$events = [];
		$ill = [];
		$trav = [];
		foreach ($byDay as $day => $tags) {
			foreach ($tags as $t) {
				if ($t === 'illness') {
					$ill[] = $day;
				} elseif ($t === 'travel') {
					$trav[] = $day;
				} elseif ($t !== self::NONE) {
					$events[] = ['date' => $day, 'tag' => $t];
				}
			}
			if ($tags === [self::NONE]) {
				foreach (array_keys($used) as $t) {
					$events[] = ['date' => $day, 'tag' => $t, 'value' => 0];
				}
			}
		}
		return [$events, ['illnessDays' => $ill, 'travelDays' => $trav]];
	}
}
