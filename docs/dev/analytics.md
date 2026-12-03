# Analytics domain classes (HabitLab, SleepCoach, TrainingLoad)

Pure PHP 8.1, namespace `OCA\HealthCheck\Domain`, no Nextcloud or DB dependencies, deterministic (own seeded RNG, no `rand()`).
All of them compare the person **only with their own past**, never diagnose, and return translation keys + params instead of texts.
Tests: `php tests/run.php HabitLab|SleepCoach|TrainingLoad`.

## How to feed the daily rows

Same rows as `Aggregator` produces (key `day` = `Y-m-d`). Used columns:

| column | meaning | used by |
|---|---|---|
| `sleep_total`, `sleep_deep`, `sleep_rem` (min) | the night is stored on the **wake-up day** | HabitLab, TrainingLoad (readiness) |
| `resting_hr`, `hrv` | daily values | all three |
| `steps` | daily steps | HabitLab |
| `energy` (1-5) | merge the check-in of the day into the row (`$row['energy'] = $checkin['energy']`) | HabitLab, SleepCoach |

HabitLab also accepts the aliases `sleepMinutes`, `deepMin`, `remMin`, `restingHr`. Missing values are simply skipped; no imputation.
Pass rows sorted by day, one per day. Workouts: the app's rows work as they are (`start_ts`, `duration_min`, `activity`, `hr_avg`, `kcal`),
the camelCase names `start`, `durationMin`, `type`, `avgHr`, `maxHr`, `activeKcal`, `distanceM` too. Local clock times (`'Y-m-d H:i'`) are used as given;
unix timestamps are converted with `opts['tz']` (default UTC), so pass the user's time zone (the Coach uses Europe/Berlin).

---

## HabitLab - tags -> next-day impact

```php
HabitLab::compute(array $rows, array $events, array $opts = []): array
```

`$events` = `[['date' => '2026-11-20', 'tag' => 'alcohol', 'value' => 2?], ...]`. `value` absent or > 0 = tag day; `0/false/"0"` = explicitly "not today".

Options: `tracked` (tags logged every day: days without event count as "no"), `illnessDays`, `travelDays`, `excludeIllness` (default true),
`excludeAfterTravel` (default true), `outcomes` (subset of `sleep deep rem hrv rhr energy steps steps_same_day`), `permutations` (>= 2000, max 20000),
`bootstrap` (default 500), `seed`, `minTag` (6), `minOther` (12).

**Comparison days.** `tracked` tag: all days without event. Not tracked: only days with an explicit `value 0` or days where the user logged *any* tag
(they were logging that day). Everything else is unknown and ignored. Illness days (day or outcome day) and the travel day plus the day after are dropped.

**Statistics.** Outcome on day + lag (lag 1; `steps_same_day` lag 0), weekday-adjusted (minus the median of the other days of the same weekday, leave-one-out for comparison days).
`delta` = median difference; effect sizes Cliff's delta and Hedges' g; percentile bootstrap CI (95 %) of the delta; two-sided permutation test on rank sums
(seeded xorshift, >= 2000 shuffles) with p = (1 + k)/(B + 1); Benjamini-Hochberg q over all tested pairs.
`clear`: q < 0.05, p < 0.01, |Cliff| >= 0.25, CI excludes 0, change at least half of a "meaningful" step (e.g. 7.5 min sleep).
`likely`: q < 0.20, |Cliff| >= 0.15, CI excludes 0. Else `unclear`. Measured false-positive rate on pure noise (120 days, 6 outcomes): about 4-5 % of datasets show a `clear` finding, ~10 % `clear` or `likely`.
Direction uses polarity per outcome (higher is better except `rhr`); `neutral` when unclear.

```json
{"tag":"alcohol","outcome":"sleep","lag":1,"unit":"min","nTag":45,"nOther":104,"delta":-41.75,"deltaPct":-9.4,"ci":[-54.15,-27.01],
 "cliff":-0.659,"g":-1.37,"p":0.0005,"q":0.001,"strength":"clear","direction":"worse","textKey":"habit.clear.worse",
 "params":{"tag":"alcohol","outcome":"sleep","delta":-41.75,"deltaPct":-9.4,"unit":"min","nTag":45,"nOther":104,"lag":1}}
```

Return: `{findings: [...sorted clear > likely > unclear, then q], suppressed: [{tag,outcome,nTag,nOther,reason:"too_few_days"}], meta}`. Show `unclear` only in a "no clear pattern" list.

Keys: `habit.{clear|likely|unclear}.{better|worse|neutral}` (the first two never `neutral`).

| key | English |
|---|---|
| `habit.clear.better` | On days with {tag}, your {outcome} the next day was about {delta} {unit} better than on your other days ({nTag} vs {nOther} days). |
| `habit.clear.worse` | On days with {tag}, your {outcome} the next day was about {delta} {unit} worse than on your other days ({nTag} vs {nOther} days). |
| `habit.likely.better` / `.worse` | There are hints that {tag} goes with a slightly better / worse {outcome} the next day ({delta} {unit}). Keep logging to confirm. |
| `habit.unclear.neutral` | No clear difference in {outcome} after {tag} so far. |
| `habit.suppressed` (UI, for `suppressed`) | Not enough days yet ({nTag} tag days, {nOther} other days). |

Outcome labels (`habit.outcome.sleep|deep|rem|hrv|rhr|energy|steps|steps_same_day`): sleep duration, deep sleep, REM sleep, HRV, resting heart rate, energy, steps (next day), steps (same day).

---

## SleepCoach

```php
SleepCoach::compute(array $nights, array $opts = []): array
```

`$nights` = `[['start' => '2026-11-29 23:10', 'end' => '2026-11-30 06:55', 'durationMin' => 440?, 'source' => 'watch'], ...]` (local clock strings or unix + `tz`).
One window per wake-up day (longest wins; < 180 min = nap, ignored). Options: `birthYear`, `asOf` (wake-up day, default last night), `tz`, `checkins` (`[{day,energy}]`),
`rows` (daily rows with `hrv`, `resting_hr`, `energy`), `needMin` (override), `freeDays` (override of Sat/Sun).

Formulas are in the class docblock: need = shrunk median duration of "good" nights (energy up, HRV up, RHR down; prior 480 min, 450 for 65+, 540 for under 18, weight 10 nights, clamp 390-570);
14-night debt with decay 0.9^age (surplus counts half); paydown = give back half over 1-5 nights, max +45 min/night; chronotype = MSFsc (Roenneberg) on free days
(Sat/Sun wake-ups) of the last 28 nights, early <= 03:00 < intermediate < 05:00 <= late; social jet lag = MSF - MSW; regularity = SD of the midpoint (14 nights);
bedtime = median work-day wake time - (need + paydown) - 15 min, never more than 45 min earlier than the usual bedtime per step; score = duration 50 %, regularity 25 %, debt 25 %.

```json
{"asOf":"2026-11-29","nights":28,"need":{"minutes":480,"rawMinutes":null,"priorMinutes":480,"goodNights":0,"confidence":"given"},
 "debt":{"minutes":252,"hours":4.2,"nights":14,"window":14,"plan":{"extraPerNightMin":45,"nights":3,"targetBackMin":126},"level":"high","confidence":"high"},
 "chronotype":{"label":"late","msfscMin":373,"msfsc":"06:13","msf":"06:45","msw":"04:00","freeN":8,"workN":20,"reason":null},
 "socialJetlag":{"minutes":165,"signed":165,"level":"high","freeN":8,"workN":20},
 "regularity":{"sdMin":77,"n":14,"label":"irregular"},
 "tonight":{"wake":"07:30","bedtime":"23:45","windowFrom":"23:30","windowTo":"00:00","windDown":"22:45","sleepTargetMin":525,"stepLimited":true,"usualBedtime":"00:30"},
 "score":{"value":70,"parts":[{"key":"regularity","score":..,"weight":0.25,"state":"low"}],"keys":["sleepcoach.score.regularity.low","sleepcoach.score.debt.low","sleepcoach.score.duration.ok"],"durationMin":510},
 "confidence":"high"}
```

Nulls: `chronotype.label = null, reason = "sparse"` (< 2 free or < 4 work nights); `label = "irregular", reason = "shift_like"` (midpoint SD > 120 min, then `socialJetlag = null`);
`regularity`/`tonight` null with < 7 / < 5 nights; `score` null if there is no night on `asOf`. `need.confidence`: `given|prior|low|medium|high`.

| key | English |
|---|---|
| `sleepcoach.need` | Your own sleep need looks like about {hours} h (based on {goodNights} nights followed by a good day; broad adult range 7-9 h). |
| `sleepcoach.need.prior` | Not enough data yet - using the typical range for your age ({hours} h). |
| `sleepcoach.debt.none` / `.some` / `.high` | No sleep debt in the last 14 nights. / Some sleep debt ({hours} h). / A fair sleep debt ({hours} h); {extra} min extra for {nights} nights would pay back half. |
| `sleepcoach.chrono.early` / `.intermediate` / `.late` | Your sleep midpoint on free days (corrected for sleep debt) is {msfsc}: more of a morning / in-between / evening type. |
| `sleepcoach.chrono.irregular` | Your sleep times vary a lot (shift-like), so no chronotype is shown. |
| `sleepcoach.chrono.sparse` | Not enough free-day and work-day nights yet. |
| `sleepcoach.sjl.low` / `.mild` / `.moderate` / `.high` | Your sleep midpoint differs by {minutes} min between work and free days. |
| `sleepcoach.regularity.regular` / `.moderate` / `.irregular` | Your sleep midpoint varies by about {sdMin} min from night to night. |
| `sleepcoach.tonight` | Tonight: bed around {bedtime} (window {windowFrom}-{windowTo}), start winding down at {windDown}. |
| `sleepcoach.tonight.stepped` | Moved in a step of at most 45 min from your usual {usualBedtime}. |
| `sleepcoach.score.duration.ok` / `.low` | Last night's length was near / below your need. |
| `sleepcoach.score.regularity.ok` / `.low` | Your sleep times were steady / varied. |
| `sleepcoach.score.debt.ok` / `.low` | Little / noticeable sleep debt. |

---

## TrainingLoad

```php
TrainingLoad::compute(array $workouts, array $opts = []): array
```

Options: `maxHr`, `age`, `restingHr`, `sex` (`m` default, `f` changes the TRIMP constants), `asOf`, `tz`, `rows` (daily rows for resting HR, HRV, sleep), `sleepNeedMin` (default 480; pass `SleepCoach` need), `seriesDays` (default 90).
Use `asOf` = the last completed day for a morning readiness (the as-of day's workouts are included).

Formulas are in the class docblock: TRIMP = min * HRr * 0.64 * e^(1.92*HRr) (e.g. 60 min at HRr 0.6 = 72.9); without HR the HRr is assumed from the workout type and scaled by the kcal rate;
ACWR = EWMA7 / EWMA28 (bands < 0.8 under, <= 1.3 sweet, <= 1.5 elevated, > 1.5 high; needs 28 days of history); CTL 42 d / ATL 7 d, form = CTL - ATL;
monotony = mean / SD of the last 7 daily loads, strain = week load * monotony (monotony capped at 10); readiness = weighted mean of form 0.40, sleep vs need 0.25, resting HR 0.175, HRV 0.175
(z against the robust own normal, days -60...-4), parts that are missing are dropped (min. 2); suggestion by score (>= 75 `go_hard`, >= 55 `steady`, >= 35 `easy`, else `rest`),
capped to `easy` when ACWR is high and to `steady` when ACWR is elevated or confidence is low.

(Illustrative: the ACWR/readiness parts are shortened and not from one real run.)

```json
{"asOf":"2026-11-30","maxHr":{"value":190,"source":"given"},"restingHr":50,
 "workouts":[{"day":"2026-11-29","type":"run","minutes":60,"load":108.1,"source":"hr","hrr":0.71}],
 "series":[{"day":"2026-11-30","load":0,"acute":24.59,"chronic":9.77,"acwr":null,"ctl":3.65,"atl":16.59,"form":-12.93}],
 "acwr":{"value":1.62,"band":"high","acute":88.0,"chronic":54.3},
 "fitness":{"ctl":3.7,"atl":16.6,"form":-12.9},"monotony":{"value":0.55,"strain":89,"weekLoad":162.8},
 "readiness":{"score":41,"suggestion":"easy","suggestionKey":"readiness.suggestion.easy",
   "drivers":[{"key":"readiness.driver.acwr.high","impact":-25.0,"params":{"acwr":1.62}},{"key":"readiness.driver.form.bad","impact":-12.0,"params":{"form":-12.9,"ctl":3.7,"atl":16.6}}],
   "components":{"form":{"score":35,"weight":0.5},"sleep":{"score":90,"weight":0.5}},"confidence":"medium"},
 "confidence":"low","flags":["short_history","few_workouts"],"historyDays":5}
```

`source` per workout: `hr | kcal | type`. `maxHr.source`: `given | observed | age | default` (flag `max_hr_default`). Flags: `short_history`, `few_workouts`, `few_heart_rate`.
`confidence`: `low` (< 28 days history or < 6 workouts), `medium` (< 56 days or mostly without HR), else `high`. `readiness` is `null` with fewer than two usable parts.

| key | English |
|---|---|
| `readiness.suggestion.go_hard` | Your numbers look good for a hard session today. |
| `readiness.suggestion.steady` | A steady, moderate session fits today. |
| `readiness.suggestion.easy` | An easy session or active recovery fits today. |
| `readiness.suggestion.rest` | A rest day looks sensible today. |
| `readiness.driver.form.good` / `.bad` | Fresh: fitness is above recent fatigue. / Tired: recent load is above your fitness. |
| `readiness.driver.sleep.good` / `.bad` | You slept {sleepMin} min, near / below your need of {needMin} min. |
| `readiness.driver.rhr.good` / `.bad` | Resting heart rate {value} is in / above your usual range ({median}). |
| `readiness.driver.hrv.good` / `.bad` | HRV {value} is in / below your usual range ({median}). |
| `readiness.driver.acwr.elevated` / `.high` | Load of the last week is clearly above your 4-week average (ratio {acwr}). |
| `trainingload.acwr.under` / `.sweet` / `.elevated` / `.high` | Load is below / in line with / above / well above your usual level. |
| `trainingload.confidence.low` | Too little history for reliable load numbers yet. |

---

## Limitations

- Observational, from the person's own logs: associations, not causes. Unlogged factors (stress, illness, alcohol dose, caffeine timing) are not controlled; only illness and travel days can be excluded when the owner passes them.
- Not medical advice and not a diagnosis. Wording must stay neutral ("on your days with X ...", never "X causes ...", no thresholds called healthy/unhealthy).
- HabitLab needs weeks of data (default minimum 6 tag days and 12 other days per pair) and still produces about 1 in 20 spurious `clear` findings on pure noise; `likely` is a hint only.
- Sleep need is an estimate shrunk toward a broad prior; it is not a measured requirement. Chronotype assumes free days are Sat/Sun without alarm; shift work is detected only by high midpoint spread.
- Time zones are not corrected: travel across zones shows as irregularity.
- TRIMP with assumed HRr (no HR) is a rough proxy; 220 - age is a coarse estimate. ACWR is a descriptive load ratio, not an injury predictor. Wearable resting HR/HRV differ by device, so only changes against the own baseline are used.
- Everything is computed per user on request; nothing is stored by these classes.
