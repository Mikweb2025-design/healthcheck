<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/**
 * Sleep coach: personal sleep need, sleep debt, chronotype, social jet lag, regularity and a bedtime suggestion from the
 * person's own nights. Pure, no AI, no diagnoses; every number compares the person only with themselves (and a broad
 * 7–9 h adult prior that is shrunk away as soon as there is own evidence). Time zones: the clock times are used exactly as
 * given (local, naive); unix timestamps are converted with opts['tz'] (default UTC).
 *
 * Formulas
 *  - Night = one sleep window per wake-up day (longest one wins, windows under 180 min are naps and ignored).
 *  - Midpoint = (start+end)/2 as minutes after local midnight of the wake-up day, wrapped into [-8 h, +16 h).
 *  - Need: "good" nights = nights whose wake-up day is in the best 40 % of a day-quality score (mean z of energy↑, HRV↑, resting HR↓
 *    against the own robust normal, MAD-based). need = (n·median(duration of good nights) + 10·prior) / (n + 10), clamped 6.5–9.5 h.
 *    Prior: 480 min (adults 18–64), 450 min (65+), 540 min (under 18). Fewer than 12 scored nights: prior only.
 *  - Debt (14 nights, weights 0.9^age): Σ w·gap, gap = need − duration, a surplus counts half; debt = max(0, sum), in "decayed minutes".
 *    Paydown: give back 50 % of the debt over 1–5 nights, at most +45 min per night, rounded to 5 min.
 *  - Chronotype (last 28 nights, free days = wake-up on Sat/Sun): MSFsc = MSF − ½·(SDf − SDweek) if SDf > SDw (Roenneberg), SDweek = (5·SDw+2·SDf)/7.
 *    Label early ≤ 03:00 < intermediate < 05:00 ≤ late. Not reported when the midpoint SD exceeds 120 min (shift-like pattern) or data are sparse.
 *  - Social jet lag = MSF − MSW (minutes, signed; level from the absolute value).
 *  - Regularity = SD of the midpoint over the last 14 nights (≥ 7 nights): regular ≤ 30, moderate ≤ 60, else irregular.
 *  - Tonight: wake target = median wake time on work days (else all nights) of the last 14 nights; bedtime = wake − (need + paydown) − 15 min latency;
 *    never more than 45 min earlier than the median bedtime of the last 14 nights per step (stepLimited). Window ±15 min, wind-down 60 min before.
 *  - Score 0–100 for the last night: duration vs need 50 %, regularity 25 %, debt 25 % (missing parts are dropped and the rest renormalised).
 */
final class SleepCoach {
	public const MIN_NAP = 180;

	/**
	 * @param list<array{start:string|int,end:string|int,durationMin?:?float,source?:?string}> $nights
	 * @param array $opts birthYear, asOf (Y-m-d wake-up day), tz, checkins list<{day,energy}>, rows list<daily row with day,hrv,resting_hr,energy>,
	 *   needMin (override), freeDays list<string> (override of Sat/Sun)
	 */
	public static function compute(array $nights, array $opts = []): array {
		$tz = (string)($opts['tz'] ?? 'UTC');
		$list = self::normalize($nights, $tz);
		$asOf = (string)($opts['asOf'] ?? ($list === [] ? gmdate('Y-m-d') : $list[count($list) - 1]['day']));
		$list = array_values(array_filter($list, fn ($n) => $n['day'] <= $asOf));
		$year = (int)substr($asOf, 0, 4);
		$age = isset($opts['birthYear']) ? $year - (int)$opts['birthYear'] : null;
		$need = isset($opts['needMin']) ? ['minutes' => (int)$opts['needMin'], 'rawMinutes' => null, 'priorMinutes' => (int)$opts['needMin'], 'goodNights' => 0, 'confidence' => 'given']
			: self::need($list, $asOf, $age, $opts);
		$needMin = (float)$need['minutes'];

		$last14 = array_values(array_filter($list, fn ($n) => $n['day'] >= Insights::addDays($asOf, -13)));
		$last28 = array_values(array_filter($list, fn ($n) => $n['day'] >= Insights::addDays($asOf, -27)));
		$debt = self::debt($list, $asOf, $needMin);
		$reg = self::regularity($last14);
		$free = array_flip($opts['freeDays'] ?? []);
		$chrono = self::chronotype($last28, $free, $reg);
		$tonight = self::tonight($last14, $needMin, $debt['plan']);
		$score = self::score($list, $asOf, $needMin, $debt['minutes'], $reg);
		$confidence = count($last14) >= 10 ? ($need['confidence'] === 'high' || $need['confidence'] === 'given' ? 'high' : 'medium') : (count($last14) >= 5 ? 'medium' : 'low');
		return ['asOf' => $asOf, 'nights' => count($list), 'need' => $need, 'debt' => $debt, 'chronotype' => $chrono['chronotype'],
			'socialJetlag' => $chrono['socialJetlag'], 'regularity' => $reg, 'tonight' => $tonight, 'score' => $score, 'confidence' => $confidence];
	}

	/** @return list<array{day:string,startAbs:int,endAbs:int,dur:float,mid:float,wake:int,startMod:int,source:?string}> sorted by wake-up day */
	public static function normalize(array $nights, string $tz = 'UTC'): array {
		$best = [];
		foreach ($nights as $n) {
			$s = self::abs($n['start'] ?? null, $tz);
			$e = self::abs($n['end'] ?? null, $tz);
			if ($s === null || $e === null || $e <= $s) {
				continue;
			}
			$dur = isset($n['durationMin']) && is_numeric($n['durationMin']) ? (float)$n['durationMin'] : (float)($e - $s);
			if ($dur < self::MIN_NAP || $e - $s > 18 * 60) {
				continue;
			}
			$day = gmdate('Y-m-d', $e * 60);
			if (!isset($best[$day]) || $dur > $best[$day]['dur']) {
				$mid = ($s + $e) / 2;
				$m = fmod($mid - intdiv($e, 1440) * 1440, 1440.0);
				$m = $m < -480 ? $m + 1440 : ($m >= 960 ? $m - 1440 : $m);
				$best[$day] = ['day' => $day, 'startAbs' => $s, 'endAbs' => $e, 'dur' => $dur, 'mid' => $m, 'wake' => $e % 1440, 'startMod' => $s % 1440, 'source' => $n['source'] ?? null];
			}
		}
		ksort($best);
		return array_values($best);
	}

	/** minutes since epoch of the local clock reading */
	private static function abs(mixed $v, string $tz): ?int {
		if ($v === null || $v === '') {
			return null;
		}
		if (is_int($v) || is_float($v) || (is_string($v) && ctype_digit($v))) {
			$t = (int)$v;
			$off = (new \DateTimeZone($tz))->getOffset(new \DateTimeImmutable('@' . $t));
			return intdiv($t + $off, 60);
		}
		if (!preg_match('/^(\d{4}-\d{2}-\d{2})[T ](\d{2}):(\d{2})/', (string)$v, $m)) {
			return null;
		}
		return intdiv((int)gmmktime((int)$m[2], (int)$m[3], 0, (int)substr($m[1], 5, 2), (int)substr($m[1], 8, 2), (int)substr($m[1], 0, 4)), 60);
	}

	public static function hhmm(float|int $min): string {
		$m = (int)round($min);
		$m = (($m % 1440) + 1440) % 1440;
		return sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
	}

	private static function sd(array $v): ?float {
		return Coach::sd($v);
	}

	private static function need(array $list, string $asOf, ?int $age, array $opts): array {
		$prior = $age === null ? 480 : ($age < 18 ? 540 : ($age >= 65 ? 450 : 480));
		$from = Insights::addDays($asOf, -89);
		$energy = [];
		$hrv = [];
		$rhr = [];
		foreach (($opts['rows'] ?? []) as $r) {
			if (isset($r['energy']) && is_numeric($r['energy'])) {
				$energy[$r['day']] = (float)$r['energy'];
			}
			if (isset($r['hrv']) && is_numeric($r['hrv'])) {
				$hrv[$r['day']] = (float)$r['hrv'];
			}
			$rh = $r['resting_hr'] ?? $r['restingHr'] ?? null;
			if ($rh !== null && is_numeric($rh)) {
				$rhr[$r['day']] = (float)$rh;
			}
		}
		foreach (($opts['checkins'] ?? []) as $c) {
			if (isset($c['day'], $c['energy']) && is_numeric($c['energy'])) {
				$energy[$c['day']] = (float)$c['energy'];
			}
		}
		$sig = [[$energy, 1, 0.3], [$hrv, 1, 4.0], [$rhr, -1, 1.5]];
		$norm = [];
		foreach ($sig as $k => [$vals, $dir, $floor]) {
			$rb = Radar::robust(array_values($vals), $floor);
			if ($rb !== null) {
				$norm[$k] = $rb;
			}
		}
		$scored = [];
		foreach ($list as $n) {
			if ($n['day'] < $from) {
				continue;
			}
			$zs = [];
			foreach ($norm as $k => [$med, $sc]) {
				$v = $sig[$k][0][$n['day']] ?? null;
				if ($v !== null) {
					$zs[] = $sig[$k][1] * ($v - $med) / $sc;
				}
			}
			if ($zs !== []) {
				$scored[] = [array_sum($zs) / count($zs), $n['dur']];
			}
		}
		$n = count($scored);
		if ($n < 12) {
			return ['minutes' => $prior, 'rawMinutes' => null, 'priorMinutes' => $prior, 'goodNights' => 0, 'scoredNights' => $n, 'confidence' => 'prior'];
		}
		$z = array_column($scored, 0);
		sort($z);
		$thr = $z[(int)floor(0.6 * ($n - 1))];
		$good = [];
		foreach ($scored as [$score, $dur]) {
			if ($score >= $thr) {
				$good[] = $dur;
			}
		}
		$raw = (float)Insights::median($good);
		$k = 10;
		$m = (count($good) * $raw + $k * $prior) / (count($good) + $k);
		$m = max(390.0, min(570.0, $m));
		return ['minutes' => (int)round($m), 'rawMinutes' => (int)round($raw), 'priorMinutes' => $prior, 'goodNights' => count($good), 'scoredNights' => $n,
			'confidence' => count($good) >= 25 ? 'high' : (count($good) >= 12 ? 'medium' : 'low')];
	}

	private static function debt(array $list, string $asOf, float $need): array {
		$sum = 0.0;
		$n = 0;
		$from = Insights::addDays($asOf, -13);
		foreach ($list as $night) {
			if ($night['day'] < $from) {
				continue;
			}
			$age = (int)round((strtotime($asOf . ' UTC') - strtotime($night['day'] . ' UTC')) / 86400);
			$gap = $need - $night['dur'];
			$sum += (0.9 ** $age) * ($gap > 0 ? $gap : 0.5 * $gap);
			$n++;
		}
		$debt = max(0.0, $sum);
		$plan = null;
		if ($debt >= 40 && $n >= 5) {
			$back = 0.5 * $debt;
			$nights = max(1, min(5, (int)ceil($back / 45)));
			$extra = (int)min(45, ceil($back / $nights / 5) * 5);
			$plan = ['extraPerNightMin' => $extra, 'nights' => $nights, 'targetBackMin' => (int)round($back)];
		}
		return ['minutes' => (int)round($debt), 'hours' => round($debt / 60, 1), 'nights' => $n, 'window' => 14, 'plan' => $plan,
			'level' => $n < 5 ? 'unknown' : ($debt < 60 ? 'none' : ($debt < 240 ? 'some' : 'high')), 'confidence' => $n >= 10 ? 'high' : ($n >= 5 ? 'medium' : 'low')];
	}

	private static function regularity(array $nights): ?array {
		if (count($nights) < 7) {
			return null;
		}
		$sd = (float)self::sd(array_column($nights, 'mid'));
		return ['sdMin' => (int)round($sd), 'n' => count($nights), 'label' => $sd <= 30 ? 'regular' : ($sd <= 60 ? 'moderate' : 'irregular')];
	}

	/** @return array{chronotype:array,socialJetlag:?array} */
	private static function chronotype(array $nights, array $freeDays, ?array $reg): array {
		$free = [];
		$work = [];
		foreach ($nights as $n) {
			$isFree = $freeDays !== [] ? isset($freeDays[$n['day']]) : ((int)(new \DateTimeImmutable($n['day']))->format('N') >= 6);
			$isFree ? $free[] = $n : $work[] = $n;
		}
		if (count($free) < 2 || count($work) < 4) {
			return ['chronotype' => ['label' => null, 'reason' => 'sparse', 'freeN' => count($free), 'workN' => count($work)], 'socialJetlag' => null];
		}
		$sdOf = fn (array $g) => array_sum(array_column($g, 'dur')) / count($g);
		$msf = array_sum(array_column($free, 'mid')) / count($free);
		$msw = array_sum(array_column($work, 'mid')) / count($work);
		$sdf = $sdOf($free);
		$sdw = $sdOf($work);
		$sdweek = (5 * $sdw + 2 * $sdf) / 7;
		$msfsc = $sdf > $sdw ? $msf - 0.5 * ($sdf - $sdweek) : $msf;
		$sjl = $msf - $msw;
		$sjlAbs = abs($sjl);
		$jet = ['minutes' => (int)round($sjlAbs), 'signed' => (int)round($sjl), 'level' => $sjlAbs < 30 ? 'low' : ($sjlAbs < 60 ? 'mild' : ($sjlAbs < 120 ? 'moderate' : 'high')),
			'freeN' => count($free), 'workN' => count($work)];
		$sdAll = (float)self::sd(array_column($nights, 'mid'));
		if ($sdAll > 120) {
			return ['chronotype' => ['label' => 'irregular', 'reason' => 'shift_like', 'sdMin' => (int)round($sdAll), 'freeN' => count($free), 'workN' => count($work)], 'socialJetlag' => null];
		}
		$label = $msfsc <= 180 ? 'early' : ($msfsc >= 300 ? 'late' : 'intermediate');
		return ['chronotype' => ['label' => $label, 'msfscMin' => (int)round($msfsc), 'msfsc' => self::hhmm($msfsc), 'msf' => self::hhmm($msf), 'msw' => self::hhmm($msw),
			'freeN' => count($free), 'workN' => count($work), 'reason' => null], 'socialJetlag' => $jet];
	}

	private static function tonight(array $nights, float $need, ?array $plan): ?array {
		if (count($nights) < 5) {
			return null;
		}
		$work = array_values(array_filter($nights, fn ($n) => (int)(new \DateTimeImmutable($n['day']))->format('N') < 6));
		$src = count($work) >= 3 ? $work : $nights;
		$wake = self::circMedian(array_column($src, 'wake'));
		$sleepTarget = $need + ($plan['extraPerNightMin'] ?? 0);
		$bed = $wake - $sleepTarget - 15;
		$medBed = self::circMedian(array_column($nights, 'startMod'));
		$delta = fmod($bed - $medBed + 720 + 1440 * 10, 1440) - 720;
		$limited = false;
		if ($delta < -45) {
			$bed = $medBed - 45;
			$limited = true;
		}
		return ['wake' => self::hhmm($wake), 'bedtime' => self::hhmm($bed), 'windowFrom' => self::hhmm($bed - 15), 'windowTo' => self::hhmm($bed + 15),
			'windDown' => self::hhmm($bed - 60), 'sleepTargetMin' => (int)round($sleepTarget), 'stepLimited' => $limited,
			'usualBedtime' => self::hhmm($medBed)];
	}

	/** median of minute-of-day values, unwrapped around the plain median so that 23:50 and 00:10 stay close */
	private static function circMedian(array $v): float {
		$ref = (float)Insights::median($v);
		$u = array_map(fn ($x) => $x + 1440 * round(($ref - $x) / 1440), $v);
		$m = (float)Insights::median($u);
		return $m;
	}

	private static function score(array $list, string $asOf, float $need, int $debt, ?array $reg): ?array {
		$last = null;
		foreach ($list as $n) {
			if ($n['day'] === $asOf) {
				$last = $n;
			}
		}
		if ($last === null) {
			return null;
		}
		$q = $last['dur'] / $need;
		$dur = $q >= 0.97 ? ($q > 1.25 ? 85.0 : 100.0) : max(0.0, 100 * ($q - 0.5) / 0.47);
		$parts = [['key' => 'duration', 'score' => $dur, 'weight' => 0.5, 'state' => $q >= 0.97 ? 'ok' : 'low']];
		if ($reg !== null) {
			$parts[] = ['key' => 'regularity', 'score' => max(0.0, min(100.0, 100 * (90 - $reg['sdMin']) / 70)), 'weight' => 0.25, 'state' => $reg['sdMin'] <= 45 ? 'ok' : 'low'];
		}
		$parts[] = ['key' => 'debt', 'score' => max(0.0, min(100.0, 100 * (600 - $debt) / 570)), 'weight' => 0.25, 'state' => $debt <= 120 ? 'ok' : 'low'];
		$w = array_sum(array_column($parts, 'weight'));
		$val = 0.0;
		foreach ($parts as &$p) {
			$val += $p['score'] * $p['weight'] / $w;
			$p['score'] = (int)round($p['score']);
		}
		unset($p);
		usort($parts, fn ($a, $b) => $a['score'] * $a['weight'] <=> $b['score'] * $b['weight']);
		return ['value' => (int)round($val), 'parts' => $parts, 'keys' => array_map(fn ($p) => 'sleepcoach.score.' . $p['key'] . '.' . $p['state'], $parts),
			'durationMin' => (int)round($last['dur'])];
	}
}
