# Ripples

How long a kind of day stays visible in your values. Open it from *Today* or *Data* (`#ripples`).
It is an observation about days that already happened: no proof of cause and never a diagnosis.

## How it is computed

- Input: daily resting heart rate, HRV, sleep duration, steps and night SpO2 of up to three years, complete days only, plus workouts and
  Habit Lab tags. At least 42 days of values.
- Events: short night (at least 60 min under the median of the 28 days before), long workout day (at or above the 70th percentile of
  your workout days, at least 45 min), big step day (1.5 times and 4,000 more than the median of the 28 days before), or a habit tag (the 12
  most frequent). Events less than 4 days after the previous one of the same kind belong to it. The newest 120 are used, at least 5.
- Each event is shown from day -3 to +7 as the difference to the median of days -31 to -4 (at least 10 values). The line is the median
  over the events (at least 4 values per day).
- Chance band: the same number of anchor days is drawn 400 times from the days that are no event, seeded; 2.5th to 97.5th percentile.
- A day stands out when it is outside the band and at least 1.5 bpm, 3 ms, 20 min, 1,000 steps or 0.5 points.
- A ripple starts on day 0 or 1 and lasts while later days stay outside on the same side (one quiet day in between is allowed). The value
  that defines an event (sleep for short nights, steps for big step days) is no finding on day 0. Days -3 to -1 that already stand out the
  same way are reported.
- The band is per value and day and not corrected for looking at many of them, so a single coloured cell can be chance.

## API

`GET /api/ripples?trigger=short_night|long_workout|many_steps|t:<tag>` (logged-in user, own data only). Read only; nothing is stored, and
nothing of it is part of AI requests, webhooks, Home Assistant, share links or logs.

## Demo data

`php bin/demo-ripples.php` prints 420 synthetic days; `--demo tests/frontend/ripple-demo.json` writes the answers for the test harness.
