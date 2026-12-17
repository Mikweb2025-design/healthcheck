# Personal bests (Rekorde)

A hall of fame computed from your own daily data: your best days ever, when a record last fell, and the milestones you have passed.
Motivating, not medical: a record that has stood for a long time simply "holds".

Entry points: the **More** tab card, a card on **Today** (only when a record fell in the last 7 days) and the view `#records`.
API: `GET /api/records` (one JSON answer with keys and numbers; the browser words it in en/de/it/es).

## Records

| Key | What | Protection limits (values outside are ignored, not clamped) |
|---|---|---|
| `steps_day` | most steps in a day | up to 100,000 |
| `sleep_night` | longest night of sleep (day of waking up) | 2 h to 12 h |
| `rhr_low` | lowest resting heart rate of a day | 30 to 110 bpm |
| `hrv_high` | highest daily HRV (SDNN) | 5 to 250 ms |
| `vo2_high` | highest VO2max estimate | 10 to 90 ml/kg/min |
| `kcal_day` | most active energy in a day | up to 8,000 kcal |
| `workout_long` | longest single workout | 1 min to 24 h |
| `run_far` / `ride_far` | longest run / bike ride by distance | average speed 3 to 25 / 5 to 70 km/h |
| `week_steps` | best ISO week (Mon-Sun) for steps | week is over and has steps on at least 6 days |
| `streak_steps` | longest streak of days reaching the step goal | goal from the user's settings (default 8000); a day without data ends the streak; today only counts once the goal is reached and never ends a running streak |
| `streak_sleep` | longest streak of nights of 7 h or more | a night without data ends the streak |
| `weight_low` | lowest recorded weight | shown only with at least 2 weigh-ins, as a plain fact: never "new", no previous record or comparison |

Each record carries: value, date, previous record (value and date), improvement, `isNew`, days it has held, a monthly-best sparkline (12 months),
the full history of the record (staircase) and the ten best days.

## Rules

- **Ties:** the earlier day keeps the record. Only a strictly better value breaks it. Values are compared rounded to the precision shown
  (whole numbers; one decimal for VO2max, km and kg).
- **New:** the record was reached in the last 7 days, an earlier record existed, and there are at least 30 days with data.
  With less data every day would be a "record", so the page says how many days are still missing instead of showing NEW marks.
- **Count:** "N records in the last 30 days" counts record-breaking events (not weight), 0 while there is too little data.
- **Gaps and nulls:** missing values are skipped; one data day or no data gives an honest empty state.

## Milestones

Lifetime sums over all days: steps (1M, 2.5M, 5M, 10M, 20M, 50M, ...), kilometres on foot (with neutral comparisons: a marathon,
Berlin to Rome, London to Moscow, around the Earth), workouts (50 ... 1000), days with data (100, 365, 1000, ...), nights of 7 h or more.
Each ladder lists the date every step was reached and the next one with a progress bar. A forecast ("in about n months") appears only when the
average of the last 90 days has at least 14 data days, is above zero and the result is within ten years.

## Privacy

Only aggregates of your own data. The answer is computed on request and never stored; nothing is sent to an AI, a webhook or Home Assistant,
and there is no notification (deliberately, to avoid spam). The browser keeps the answer in memory for one minute so Today and the view share one request.

## Tests

`php tests/run.php Records`, `node tests/frontend/records.test.js`, and the browser check `php bin/demo-records.php && python3 -I tests/frontend/tools/records_check.py`
(synthetic data, writes `docs/screenshots/records-*.png`).
