<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/**
 * Habit lab: lifestyle tags (alcohol, late meal, caffeine, ...) against what happens the next day, compared only with the
 * person's own other days. Pure and deterministic (own seeded RNG), no diagnoses, no causal claims: the output says
 * "on days with X, the next night was about N min shorter than on your other days".
 *
 * Method per (tag, outcome) pair:
 *  1. Tag days = days with a tag event (value absent or > 0). Comparison days = days that count as "known without the tag"
 *     (see compute()). Days with illness / right after travel can be excluded.
 *  2. The outcome is read on day + lag (lag 1 = next day; sleep of a night is stored on the wake-up day). Outcome values are
 *     weekday-adjusted: minus the median of the other comparison days with the same weekday of the outcome day (leave-one-out for comparison days; global median if fewer than 3-4 days).
 *  3. delta = median(tag residuals) − median(comparison residuals); Cliff's delta and Hedges' g as effect sizes;
 *     percentile bootstrap CI (500 resamples) of delta.
 *  4. Two-sided permutation test (default 2000 label shuffles, seeded) on the rank-sum of the residuals (= Cliff's delta);
 *     p = (1 + #{|T−E| ≥ |T_obs−E|}) / (B + 1).
 *  5. Minimum samples (6 tag days, 12 other days), Benjamini–Hochberg q over all pairs that passed the minimums.
 *  6. strength: clear = q < 0.05 ∧ p < 0.01 ∧ |Cliff| ≥ 0.25 ∧ CI excludes 0; likely = q < 0.20 ∧ |Cliff| ≥ 0.15 ∧ CI excludes 0; else unclear.
 *     direction = better|worse|neutral from the per-outcome polarity (neutral when unclear).
 */
final class HabitLab {
	public const MIN_TAG = 6;
	public const MIN_OTHER = 12;
	public const PERMUTATIONS = 2000;
	public const BOOTSTRAP = 500;

	/** outcome id => [row columns (first present wins), lag in days, polarity (+1 higher is better), unit, minimal meaningful change] */
	public const OUTCOMES = [
		'sleep' => [['sleep_total', 'sleepMinutes'], 1, 1, 'min', 15.0],
		'deep' => [['sleep_deep', 'deepMin'], 1, 1, 'min', 8.0],
		'rem' => [['sleep_rem', 'remMin'], 1, 1, 'min', 8.0],
		'hrv' => [['hrv'], 1, 1, 'ms', 3.0],
		'rhr' => [['resting_hr', 'restingHr'], 1, -1, 'bpm', 1.0],
		'energy' => [['energy'], 1, 1, 'pt', 0.3],
		'steps' => [['steps'], 1, 1, 'steps', 800.0],
		'steps_same_day' => [['steps'], 0, 1, 'steps', 800.0],
	];

	/**
	 * @param list<array> $rows daily rows (day, sleep_total|sleepMinutes, sleep_deep|deepMin, sleep_rem|remMin, hrv, resting_hr|restingHr, steps, energy 1-5 ...)
	 * @param list<array{date:string,tag:string,value?:mixed}> $events tag events; value 0/false/"0" = explicitly "not today"
	 * @param array $opts tracked: list<string> tags logged every day (days without event are known "no");
	 *   illnessDays / travelDays: list<string>; excludeIllness (bool, default true); excludeAfterTravel (bool, default true);
	 *   outcomes: list<string> ids of OUTCOMES; permutations; bootstrap; seed; minTag; minOther
	 * @return array{findings:list<array>,suppressed:list<array>,meta:array}
	 */
	public static function compute(array $rows, array $events, array $opts = []): array {
		$permutations = max(self::PERMUTATIONS, (int)($opts['permutations'] ?? self::PERMUTATIONS));
		$permutations = min($permutations, 20000);
		$boot = max(0, min(2000, (int)($opts['bootstrap'] ?? self::BOOTSTRAP)));
		$seed = (int)($opts['seed'] ?? 20261203);
		$minTag = max(3, (int)($opts['minTag'] ?? self::MIN_TAG));
		$minOther = max(6, (int)($opts['minOther'] ?? self::MIN_OTHER));
		$outcomeIds = array_values(array_filter($opts['outcomes'] ?? array_keys(self::OUTCOMES), fn ($o) => isset(self::OUTCOMES[$o])));
		$tracked = array_flip(array_map('strval', $opts['tracked'] ?? []));
		$illness = array_flip($opts['illnessDays'] ?? []);
		$travel = array_flip($opts['travelDays'] ?? []);
		$exIll = (bool)($opts['excludeIllness'] ?? true);
		$exTravel = (bool)($opts['excludeAfterTravel'] ?? true);

		$by = [];
		foreach ($rows as $r) {
			if (isset($r['day'])) {
				$by[(string)$r['day']] = $r;
			}
		}
		ksort($by);
		$allDays = array_keys($by);

		// events: tag => day => present?
		$tagDays = [];
		$explicitNo = [];
		$loggedDay = [];
		foreach ($events as $e) {
			$day = (string)($e['date'] ?? $e['day'] ?? '');
			$tag = trim((string)($e['tag'] ?? ''));
			if ($tag === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
				continue;
			}
			$loggedDay[$day] = true;
			$v = $e['value'] ?? null;
			$present = !($v === 0 || $v === false || $v === '0' || $v === 0.0 || (is_numeric($v) && (float)$v <= 0));
			if ($present) {
				$tagDays[$tag][$day] = true;
			} else {
				$explicitNo[$tag][$day] = true;
			}
		}

		$excluded = static function (string $d, int $lag) use ($exIll, $exTravel, $illness, $travel): bool {
			$o = Insights::addDays($d, $lag);
			if ($exIll && (isset($illness[$d]) || isset($illness[$o]))) {
				return true;
			}
			if ($exTravel) {
				foreach ([0, 1, $lag] as $k) {
					if (isset($travel[Insights::addDays($d, -$k)]) || isset($travel[Insights::addDays($o, -$k)])) {
						return true;
					}
				}
			}
			return false;
		};

		$tested = [];
		$suppressed = [];
		ksort($tagDays);
		foreach ($tagDays as $tag => $tdays) {
			foreach ($outcomeIds as $oid) {
				[$cols, $lag, $pol, $unit, $minDelta] = self::OUTCOMES[$oid];
				$tagRes = [];
				$otherRes = [];
				$tagRaw = [];
				$otherRaw = [];
				$otherByWd = [];
				$tagVals = [];
				$otherVals = [];
				foreach ($allDays as $d) {
					if ($excluded($d, $lag)) {
						continue;
					}
					$od = Insights::addDays($d, $lag);
					$y = self::val($by[$od] ?? null, $cols);
					if ($y === null) {
						continue;
					}
					$wd = (int)(new \DateTimeImmutable($od))->format('N');
					if (isset($tdays[$d])) {
						$tagVals[] = [$wd, $y];
					} elseif (isset($tracked[$tag]) || isset($explicitNo[$tag][$d]) || isset($loggedDay[$d])) {
						$otherVals[] = [$wd, $y];
						$otherByWd[$wd][] = $y;
					}
				}
				$nTag = count($tagVals);
				$nOther = count($otherVals);
				if ($nTag < $minTag || $nOther < $minOther) {
					$suppressed[] = ['tag' => $tag, 'outcome' => $oid, 'nTag' => $nTag, 'nOther' => $nOther, 'reason' => 'too_few_days'];
					continue;
				}
				$globalMed = (float)Insights::median(array_column($otherVals, 1));
				$ref = [];
				for ($w = 1; $w <= 7; $w++) {
					$ref[$w] = count($otherByWd[$w] ?? []) >= 3 ? (float)Insights::median($otherByWd[$w]) : $globalMed;
				}
				foreach ($tagVals as [$wd, $y]) {
					$tagRes[] = $y - $ref[$wd];
					$tagRaw[] = $y;
				}
				foreach ($otherVals as [$wd, $y]) {
					$grp = $otherByWd[$wd] ?? [];
					if (count($grp) >= 4) {
						// leave-one-out reference: a day must not be part of its own reference, else the comparison days look less noisy than the tag days
						$k = array_search($y, $grp, true);
						unset($grp[$k]);
						$r = (float)Insights::median($grp);
						$otherRes[] = $y - $r;
					} else {
						$otherRes[] = $y - $ref[$wd];
					}
					$otherRaw[] = $y;
				}
				$s = crc32($tag . '|' . $oid) ^ ($seed & 0x7fffffff);
				$tested[] = self::pair($tag, $oid, $unit, $pol, $minDelta, $lag, $tagRes, $otherRes, $tagRaw, $otherRaw, $permutations, $boot, $s);
			}
		}

		// Benjamini–Hochberg
		$m = count($tested);
		$order = array_keys($tested);
		usort($order, fn ($a, $b) => $tested[$a]['p'] <=> $tested[$b]['p']);
		$q = array_fill(0, $m, 1.0);
		$prev = 1.0;
		for ($k = $m; $k >= 1; $k--) {
			$i = $order[$k - 1];
			$prev = min($prev, $tested[$i]['p'] * $m / $k);
			$q[$i] = min(1.0, $prev);
		}
		$findings = [];
		foreach ($tested as $i => $f) {
			$f['q'] = round($q[$i], 4);
			$f['p'] = round($f['p'], 4);
			$f = self::classify($f);
			unset($f['_minDelta'], $f['_pol']);
			$findings[] = $f;
		}
		$rank = ['clear' => 0, 'likely' => 1, 'unclear' => 2];
		usort($findings, fn ($a, $b) => [$rank[$a['strength']], $a['q'], -abs($a['cliff']), $a['tag'], $a['outcome']] <=> [$rank[$b['strength']], $b['q'], -abs($b['cliff']), $b['tag'], $b['outcome']]);
		return ['findings' => $findings, 'suppressed' => $suppressed,
			'meta' => ['tests' => $m, 'permutations' => $permutations, 'bootstrap' => $boot, 'seed' => $seed, 'minTag' => $minTag, 'minOther' => $minOther]];
	}

	private static function val(?array $row, array $cols): ?float {
		if ($row === null) {
			return null;
		}
		foreach ($cols as $c) {
			if (isset($row[$c]) && $row[$c] !== '' && is_numeric($row[$c])) {
				return (float)$row[$c];
			}
		}
		return null;
	}

	private static function pair(string $tag, string $oid, string $unit, int $pol, float $minDelta, int $lag, array $t, array $o, array $tRaw, array $oRaw, int $perms, int $boot, int $seed): array {
		$nT = count($t);
		$nO = count($o);
		$delta = (float)Insights::median($t) - (float)Insights::median($o);
		$base = (float)Insights::median($oRaw);
		$cliff = self::cliff($t, $o);
		$g = self::hedges($t, $o);

		// permutation test on rank sums (ties get average ranks), partial Fisher–Yates for the tag group
		$all = array_merge($t, $o);
		$ranks = self::ranks($all);
		$n = $nT + $nO;
		$obs = array_sum(array_slice($ranks, 0, $nT));
		$exp = $nT * ($n + 1) / 2;
		$dev = abs($obs - $exp) - 1e-9;
		$rng = new class($seed) {
			private int $s;
			public function __construct(int $seed) {
				$this->s = ($seed & 0xffffffff) ?: 0x9e3779b9;
			}
			public function next(): int {
				$x = $this->s;
				$x ^= ($x << 13) & 0xffffffff;
				$x ^= $x >> 17;
				$x ^= ($x << 5) & 0xffffffff;
				return $this->s = $x & 0xffffffff;
			}
			public function below(int $n): int {
				return $this->next() % $n;
			}
		};
		for ($w = 0; $w < 8; $w++) {
			$rng->next();
		}
		$ge = 0;
		$idx = range(0, $n - 1);
		for ($b = 0; $b < $perms; $b++) {
			$sum = 0.0;
			for ($i = 0; $i < $nT; $i++) {
				$j = $i + $rng->below($n - $i);
				$tmp = $idx[$i];
				$idx[$i] = $idx[$j];
				$idx[$j] = $tmp;
				$sum += $ranks[$idx[$i]];
			}
			if (abs($sum - $exp) >= $dev) {
				$ge++;
			}
		}
		$p = ($ge + 1) / ($perms + 1);

		// bootstrap CI of the median difference
		$lo = $delta;
		$hi = $delta;
		if ($boot > 0) {
			$ds = [];
			for ($b = 0; $b < $boot; $b++) {
				$bt = [];
				for ($i = 0; $i < $nT; $i++) {
					$bt[] = $t[$rng->below($nT)];
				}
				$bo = [];
				for ($i = 0; $i < $nO; $i++) {
					$bo[] = $o[$rng->below($nO)];
				}
				$ds[] = (float)Insights::median($bt) - (float)Insights::median($bo);
			}
			sort($ds);
			$lo = $ds[(int)floor(0.025 * ($boot - 1))];
			$hi = $ds[(int)ceil(0.975 * ($boot - 1))];
		}
		return ['tag' => $tag, 'outcome' => $oid, 'lag' => $lag, 'unit' => $unit, 'nTag' => $nT, 'nOther' => $nO,
			'delta' => round($delta, 2), 'deltaPct' => abs($base) > 1e-9 ? round(100 * $delta / abs($base), 1) : null,
			'ci' => [round($lo, 2), round($hi, 2)], 'cliff' => round($cliff, 3), 'g' => $g === null ? null : round($g, 2),
			'p' => $p, '_minDelta' => $minDelta, '_pol' => $pol];
	}

	private static function classify(array $f): array {
		$excl0 = $f['ci'][0] > 0 || $f['ci'][1] < 0;
		$meaningful = abs($f['delta']) >= $f['_minDelta'] * 0.5;
		if ($f['q'] < 0.05 && $f['p'] < 0.01 && abs($f['cliff']) >= 0.25 && $excl0 && $meaningful) {
			$s = 'clear';
		} elseif ($meaningful && $f['q'] < 0.20 && $excl0 && abs($f['cliff']) >= 0.15) {
			$s = 'likely';
		} else {
			$s = 'unclear';
		}
		$dir = 'neutral';
		if ($s !== 'unclear' && $f['delta'] != 0.0) {
			$dir = ($f['delta'] * $f['_pol']) > 0 ? 'better' : 'worse';
		}
		$f['strength'] = $s;
		$f['direction'] = $dir;
		$f['textKey'] = 'habit.' . $s . '.' . $dir;
		$f['params'] = ['tag' => $f['tag'], 'outcome' => $f['outcome'], 'delta' => $f['delta'], 'deltaPct' => $f['deltaPct'], 'unit' => $f['unit'],
			'nTag' => $f['nTag'], 'nOther' => $f['nOther'], 'lag' => $f['lag']];
		return $f;
	}

	/** Cliff's delta P(t>o) − P(t<o) */
	public static function cliff(array $t, array $o): float {
		$gt = 0;
		$lt = 0;
		foreach ($t as $a) {
			foreach ($o as $b) {
				if ($a > $b) {
					$gt++;
				} elseif ($a < $b) {
					$lt++;
				}
			}
		}
		return ($gt - $lt) / (count($t) * count($o));
	}

	/** Hedges' g (small-sample corrected standardised mean difference), null if no spread */
	public static function hedges(array $t, array $o): ?float {
		$nt = count($t);
		$no = count($o);
		if ($nt < 2 || $no < 2) {
			return null;
		}
		$mt = array_sum($t) / $nt;
		$mo = array_sum($o) / $no;
		$vt = array_sum(array_map(fn ($x) => ($x - $mt) ** 2, $t)) / ($nt - 1);
		$vo = array_sum(array_map(fn ($x) => ($x - $mo) ** 2, $o)) / ($no - 1);
		$sp = sqrt((($nt - 1) * $vt + ($no - 1) * $vo) / ($nt + $no - 2));
		if ($sp < 1e-12) {
			return null;
		}
		return (1 - 3 / (4 * ($nt + $no) - 9)) * ($mt - $mo) / $sp;
	}

	/** average ranks (1-based), same order as input */
	public static function ranks(array $v): array {
		$idx = array_keys($v);
		usort($idx, fn ($a, $b) => $v[$a] <=> $v[$b]);
		$r = [];
		$n = count($idx);
		for ($i = 0; $i < $n;) {
			$j = $i;
			while ($j + 1 < $n && $v[$idx[$j + 1]] == $v[$idx[$i]]) {
				$j++;
			}
			$avg = ($i + $j) / 2 + 1;
			for ($k = $i; $k <= $j; $k++) {
				$r[$idx[$k]] = $avg;
			}
			$i = $j + 1;
		}
		ksort($r);
		return array_values($r);
	}
}
