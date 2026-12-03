<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/**
 * Training load: per-workout load, daily load, ACWR, fitness–fatigue–form, monotony/strain and a 0–100 readiness score.
 * Pure, deterministic, no Nextcloud. Orientation for training choices, never medical advice; the person is compared only with
 * their own recent past.
 *
 * Formulas
 *  - Workout load (TRIMP, Banister): load = minutes · HRr · a · e^(b·HRr), HRr = (avgHr − restingHr) / (maxHr − restingHr) clamped 0..1,
 *    a = 0.64, b = 1.92 (default) or a = 0.86, b = 1.67 (opts['sex'] = 'f').
 *    Without HR: HRr is assumed from the type (run .70, cycling .60, walking .40, hiit .85, strength .50, swimming .65, rowing .70, yoga .30,
 *    other .50), scaled by the kcal rate (activeKcal/min against a typical rate of the type) clamped to ×0.6..×1.4; then the same TRIMP formula.
 *  - Max HR: given → max(observed workout max, 220 − age) → observed → 220 − age → 190 (flag max_hr_default). Resting HR: given → median of
 *    the last 60 daily resting HRs → 60.
 *  - Daily load = sum of the day's workouts (several per day add up); days without workout are 0.
 *  - ACWR = acute EWMA (7 d, α = 2/8) / chronic EWMA (28 d, α = 2/29). Bands: < 0.8 under, 0.8–1.3 sweet, 1.3–1.5 elevated, > 1.5 high.
 *    Only given with ≥ 28 days of history.
 *  - Fitness (CTL, τ = 42 d), fatigue (ATL, τ = 7 d): x += (load − x)·(1 − e^(−1/τ)); form = CTL − ATL at the end of the as-of day.
 *  - Monotony (Foster) = mean / SD of the last 7 daily loads (rest days count as 0); strain = 7-day sum · monotony.
 *  - Readiness = weighted mean of: form (0.40; relative form r = form / max(CTL, 30), score = 65 + 110·r), last night vs need (0.25; 100 at ≥ 100 %, 0 at ≤ 60 %),
 *    resting HR (0.175; 100 − 22·max(0, z)), HRV (0.175; 100 − 22·max(0, −z)); z against the robust normal (median, 1.4826·MAD) of the days −60…−4.
 *    Missing parts are dropped and the weights renormalised; at least two parts are needed.
 *    Suggestion: ≥ 75 go_hard, ≥ 55 steady, ≥ 35 easy, else rest; ACWR high caps at easy, ACWR elevated and low confidence cap at steady.
 */
final class TrainingLoad {
	public const TYPE_HRR = ['run' => 0.70, 'cycling' => 0.60, 'walking' => 0.40, 'hiit' => 0.85, 'strength' => 0.50, 'swimming' => 0.65, 'rowing' => 0.70, 'yoga' => 0.30, 'other' => 0.50];
	public const TYPE_KCAL_RATE = ['run' => 11.0, 'cycling' => 8.0, 'walking' => 4.0, 'hiit' => 12.0, 'strength' => 6.0, 'swimming' => 9.0, 'rowing' => 9.0, 'yoga' => 3.0, 'other' => 6.0];

	/** @return 'run'|'cycling'|'walking'|'hiit'|'strength'|'swimming'|'rowing'|'yoga'|'other' */
	public static function normType(?string $t): string {
		$t = strtolower((string)$t);
		foreach ([['hiit', 'hiit'], ['interval', 'hiit'], ['run', 'run'], ['jog', 'run'], ['cycl', 'cycling'], ['bike', 'cycling'], ['walk', 'walking'], ['hik', 'walking'],
			['swim', 'swimming'], ['row', 'rowing'], ['strength', 'strength'], ['weight', 'strength'], ['functional', 'strength'], ['yoga', 'yoga'], ['pilates', 'yoga'], ['stretch', 'yoga']] as [$needle, $type]) {
			if (str_contains($t, $needle)) {
				return $type;
			}
		}
		return 'other';
	}

	/** Banister TRIMP for minutes at a heart-rate-reserve fraction */
	public static function trimp(float $minutes, float $hrr, string $sex = 'm'): float {
		$hrr = max(0.0, min(1.0, $hrr));
		[$a, $b] = $sex === 'f' ? [0.86, 1.67] : [0.64, 1.92];
		return $minutes * $hrr * $a * exp($b * $hrr);
	}

	/**
	 * @param list<array> $workouts start (local 'Y-m-d H:i' or unix), durationMin, type, avgHr?, maxHr?, activeKcal?, distanceM?
	 *   (aliases of the app's rows: start_ts, duration_min, activity, hr_avg, kcal)
	 * @param array $opts maxHr, age, restingHr, sex, asOf (Y-m-d), tz, rows (daily rows), sleepNeedMin, seriesDays
	 */
	public static function compute(array $workouts, array $opts = []): array {
		$tz = (string)($opts['tz'] ?? 'UTC');
		$rows = $opts['rows'] ?? [];
		$sex = (string)($opts['sex'] ?? 'm');
		$flags = [];
		$items = [];
		foreach ($workouts as $w) {
			$day = self::dayOf($w['start'] ?? $w['start_ts'] ?? null, $tz);
			$dur = $w['durationMin'] ?? $w['duration_min'] ?? null;
			if ($day === null || !is_numeric($dur) || (float)$dur <= 0) {
				continue;
			}
			$items[] = ['day' => $day, 'dur' => (float)$dur, 'type' => self::normType($w['type'] ?? $w['activity'] ?? null),
				'avg' => self::num($w['avgHr'] ?? $w['hr_avg'] ?? null, 40, 230), 'max' => self::num($w['maxHr'] ?? null, 80, 230),
				'kcal' => self::num($w['activeKcal'] ?? $w['kcal'] ?? null, 0, 10000)];
		}
		usort($items, fn ($a, $b) => $a['day'] <=> $b['day']);
		$asOf = (string)($opts['asOf'] ?? ($items === [] ? ($rows === [] ? gmdate('Y-m-d') : $rows[count($rows) - 1]['day']) : $items[count($items) - 1]['day']));
		$items = array_values(array_filter($items, fn ($w) => $w['day'] <= $asOf));

		[$maxHr, $maxSrc] = self::maxHr($items, $opts);
		$rest = self::restingHr($rows, $asOf, $opts);
		if ($maxSrc === 'default') {
			$flags[] = 'max_hr_default';
		}
		if ($maxHr - $rest < 40) {
			$rest = max(30.0, $maxHr - 40);
		}
		$outW = [];
		$daily = [];
		$hrN = 0;
		foreach ($items as $w) {
			if ($w['avg'] !== null) {
				$hrr = ($w['avg'] - $rest) / ($maxHr - $rest);
				$src = 'hr';
				$hrN++;
			} else {
				$hrr = self::TYPE_HRR[$w['type']];
				$src = 'type';
				if ($w['kcal'] !== null) {
					$rate = $w['kcal'] / $w['dur'];
					$hrr *= max(0.6, min(1.4, $rate / self::TYPE_KCAL_RATE[$w['type']]));
					$src = 'kcal';
				}
				$hrr = max(0.15, min(0.95, $hrr));
			}
			$load = self::trimp($w['dur'], $hrr, $sex);
			$outW[] = ['day' => $w['day'], 'type' => $w['type'], 'minutes' => round($w['dur'], 1), 'load' => round($load, 1), 'source' => $src, 'hrr' => round(max(0.0, min(1.0, $hrr)), 2)];
			$daily[$w['day']] = ($daily[$w['day']] ?? 0.0) + $load;
		}
		$nW = count($items);
		if ($nW > 0 && $hrN / $nW < 0.5) {
			$flags[] = 'few_heart_rate';
		}

		$series = [];
		$acwr = null;
		$fit = null;
		$mono = null;
		$history = 0;
		if ($items !== []) {
			$first = $items[0]['day'];
			$history = (int)round((strtotime($asOf . ' UTC') - strtotime($first . ' UTC')) / 86400) + 1;
			$a7 = 2 / 8;
			$a28 = 2 / 29;
			$k42 = 1 - exp(-1 / 42);
			$k7 = 1 - exp(-1 / 7);
			[$acute, $chronic, $ctl, $atl] = [0.0, 0.0, 0.0, 0.0];
			$loads = [];
			for ($i = 0; $i < $history; $i++) {
				$d = Insights::addDays($first, $i);
				$l = $daily[$d] ?? 0.0;
				$loads[] = $l;
				$acute += $a7 * ($l - $acute);
				$chronic += $a28 * ($l - $chronic);
				$ctl += $k42 * ($l - $ctl);
				$atl += $k7 * ($l - $atl);
				$series[] = ['day' => $d, 'load' => round($l, 1), 'acute' => round($acute, 2), 'chronic' => round($chronic, 2),
					'acwr' => ($i >= 27 && $chronic > 1.0) ? round($acute / $chronic, 2) : null, 'ctl' => round($ctl, 2), 'atl' => round($atl, 2), 'form' => round($ctl - $atl, 2)];
			}
			if ($history >= 28 && $chronic > 1.0) {
				$v = $acute / $chronic;
				$acwr = ['value' => round($v, 2), 'band' => $v < 0.8 ? 'under' : ($v <= 1.3 ? 'sweet' : ($v <= 1.5 ? 'elevated' : 'high')),
					'acute' => round($acute, 1), 'chronic' => round($chronic, 1)];
			}
			$fit = ['ctl' => round($ctl, 1), 'atl' => round($atl, 1), 'form' => round($ctl - $atl, 1)];
			$last7 = array_slice($loads, -7);
			while (count($last7) < 7) {
				array_unshift($last7, 0.0);
			}
			$mean = array_sum($last7) / 7;
			$sd = (float)Coach::sd($last7);
			$week = array_sum($last7);
			$m = $week <= 0 ? null : ($sd < 1e-9 ? 10.0 : min(10.0, $mean / $sd));
			$mono = ['value' => $m === null ? null : round($m, 2), 'strain' => $m === null ? null : round($week * $m, 0), 'weekLoad' => round($week, 1)];
		}
		if ($history < 28) {
			$flags[] = 'short_history';
		}
		if ($nW < 6) {
			$flags[] = 'few_workouts';
		}
		$confidence = ($history < 28 || $nW < 6) ? 'low' : (($history < 56 || in_array('few_heart_rate', $flags, true)) ? 'medium' : 'high');
		$readiness = self::readiness($fit, $acwr, $confidence, $rows, $asOf, $opts);
		$keep = max(7, (int)($opts['seriesDays'] ?? 90));
		return ['asOf' => $asOf, 'maxHr' => ['value' => (int)round($maxHr), 'source' => $maxSrc], 'restingHr' => (int)round($rest), 'workouts' => $outW,
			'series' => array_slice($series, -$keep), 'acwr' => $acwr, 'fitness' => $fit, 'monotony' => $mono, 'readiness' => $readiness,
			'confidence' => $confidence, 'flags' => $flags, 'historyDays' => $history];
	}

	private static function num(mixed $v, float $min, float $max): ?float {
		return ($v !== null && $v !== '' && is_numeric($v) && (float)$v >= $min && (float)$v <= $max && (float)$v > 0) ? (float)$v : null;
	}

	private static function dayOf(mixed $v, string $tz): ?string {
		if ($v === null || $v === '') {
			return null;
		}
		if (is_int($v) || is_float($v) || (is_string($v) && ctype_digit($v))) {
			return (new \DateTimeImmutable('@' . (int)$v))->setTimezone(new \DateTimeZone($tz))->format('Y-m-d');
		}
		return preg_match('/^(\d{4}-\d{2}-\d{2})/', (string)$v, $m) ? $m[1] : null;
	}

	/** @return array{0:float,1:string} */
	private static function maxHr(array $items, array $opts): array {
		if (isset($opts['maxHr']) && is_numeric($opts['maxHr']) && $opts['maxHr'] >= 120 && $opts['maxHr'] <= 230) {
			return [(float)$opts['maxHr'], 'given'];
		}
		$obs = 0.0;
		foreach ($items as $w) {
			$obs = max($obs, $w['max'] ?? 0.0);
		}
		$est = isset($opts['age']) && is_numeric($opts['age']) && $opts['age'] > 5 ? 220.0 - (float)$opts['age'] : null;
		if ($obs >= 120 && $est !== null) {
			return [max($obs, $est), $obs >= $est ? 'observed' : 'age'];
		}
		if ($obs >= 120) {
			return [$obs, 'observed'];
		}
		return $est !== null ? [$est, 'age'] : [190.0, 'default'];
	}

	private static function restingHr(array $rows, string $asOf, array $opts): float {
		if (isset($opts['restingHr']) && is_numeric($opts['restingHr']) && $opts['restingHr'] >= 30 && $opts['restingHr'] <= 100) {
			return (float)$opts['restingHr'];
		}
		$v = [];
		foreach (Insights::range($rows, Insights::addDays($asOf, -59), $asOf) as $r) {
			$x = $r['resting_hr'] ?? $r['restingHr'] ?? null;
			if ($x !== null && is_numeric($x)) {
				$v[] = (float)$x;
			}
		}
		return $v === [] ? 60.0 : (float)Insights::median($v);
	}

	private static function z(array $rows, string $asOf, array $cols, float $floor): ?array {
		$today = null;
		$base = [];
		foreach ($rows as $r) {
			$x = null;
			foreach ($cols as $c) {
				if (isset($r[$c]) && is_numeric($r[$c])) {
					$x = (float)$r[$c];
					break;
				}
			}
			if ($x === null) {
				continue;
			}
			if ($r['day'] === $asOf) {
				$today = $x;
			} elseif ($r['day'] >= Insights::addDays($asOf, -60) && $r['day'] <= Insights::addDays($asOf, -4)) {
				$base[] = $x;
			}
		}
		$rb = $today === null ? null : Radar::robust($base, $floor);
		return $rb === null ? null : ['z' => ($today - $rb[0]) / $rb[1], 'value' => $today, 'median' => $rb[0]];
	}

	private static function readiness(?array $fit, ?array $acwr, string $conf, array $rows, string $asOf, array $opts): ?array {
		$parts = [];
		if ($fit !== null) {
			$r = max(-0.6, min(0.3, $fit['form'] / max($fit['ctl'], 30.0)));
			$parts['form'] = [0.40, max(0.0, min(100.0, 65 + 110 * $r)), ['form' => $fit['form'], 'ctl' => $fit['ctl'], 'atl' => $fit['atl']]];
		}
		$need = (float)($opts['sleepNeedMin'] ?? 480);
		foreach ($rows as $r) {
			if ($r['day'] === $asOf && isset($r['sleep_total']) && is_numeric($r['sleep_total']) && $r['sleep_total'] > 0) {
				$q = (float)$r['sleep_total'] / $need;
				$parts['sleep'] = [0.25, max(0.0, min(100.0, 100 * ($q - 0.6) / 0.4)), ['sleepMin' => (int)$r['sleep_total'], 'needMin' => (int)$need]];
			}
		}
		$zr = self::z($rows, $asOf, ['resting_hr', 'restingHr'], 1.5);
		if ($zr !== null) {
			$parts['rhr'] = [0.175, max(0.0, 100 - 22 * max(0.0, $zr['z'])), ['value' => round($zr['value'], 1), 'median' => round($zr['median'], 1), 'z' => round($zr['z'], 2)]];
		}
		$zh = self::z($rows, $asOf, ['hrv'], 4.0);
		if ($zh !== null) {
			$parts['hrv'] = [0.175, max(0.0, 100 - 22 * max(0.0, -$zh['z'])), ['value' => round($zh['value'], 1), 'median' => round($zh['median'], 1), 'z' => round($zh['z'], 2)]];
		}
		if (count($parts) < 2) {
			return null;
		}
		$w = array_sum(array_column($parts, 0));
		$score = 0.0;
		$drivers = [];
		$comps = [];
		foreach ($parts as $k => [$wt, $s, $params]) {
			$score += $s * $wt / $w;
			$impact = ($s - 70) * $wt / $w;
			$drivers[] = ['key' => 'readiness.driver.' . $k . '.' . ($s >= 70 ? 'good' : 'bad'), 'impact' => round($impact, 1), 'params' => $params];
			$comps[$k] = ['score' => (int)round($s), 'weight' => round($wt / $w, 3)];
		}
		if ($acwr !== null && in_array($acwr['band'], ['elevated', 'high'], true)) {
			$drivers[] = ['key' => 'readiness.driver.acwr.' . $acwr['band'], 'impact' => $acwr['band'] === 'high' ? -25.0 : -12.0, 'params' => ['acwr' => $acwr['value']]];
		}
		usort($drivers, fn ($a, $b) => abs($b['impact']) <=> abs($a['impact']));
		$drivers = array_slice($drivers, 0, 3);
		$val = (int)round($score);
		$sug = $val >= 75 ? 'go_hard' : ($val >= 55 ? 'steady' : ($val >= 35 ? 'easy' : 'rest'));
		$order = ['rest' => 0, 'easy' => 1, 'steady' => 2, 'go_hard' => 3];
		$cap = null;
		if ($acwr !== null && $acwr['band'] === 'high') {
			$cap = 'easy';
		} elseif (($acwr !== null && $acwr['band'] === 'elevated') || $conf === 'low') {
			$cap = 'steady';
		}
		if ($cap !== null && $order[$sug] > $order[$cap]) {
			$sug = $cap;
		}
		return ['score' => $val, 'suggestion' => $sug, 'suggestionKey' => 'readiness.suggestion.' . $sug, 'drivers' => $drivers, 'components' => $comps,
			'confidence' => count($parts) >= 3 && $conf !== 'low' ? 'high' : (count($parts) >= 3 || $conf !== 'low' ? 'medium' : 'low')];
	}
}
