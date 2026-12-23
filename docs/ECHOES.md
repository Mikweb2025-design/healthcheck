# Echoes

Which past stretches looked like your last days, and what happened after them. Open it from *Today* or *Data* (`#echoes`).
It is a description of your own history, never a forecast and never a diagnosis.

## How it is computed

- Input: daily resting heart rate, HRV, sleep duration, steps and night SpO2 of up to three years. Only complete days (not today).
- Each value is written as `(value − median of the 56 days before the stretch) / spread`, spread = 1.4826 × MAD of the metric over the
  whole history, with a floor (1.5 bpm, 4 ms, 20 min, 1,000 steps, 0.6 points). A baseline needs 14 days.
- Current stretch: the last 3, 7 or 14 days. It needs at least two metrics on half of its days.
- Distance to a past stretch: weighted root mean square of the differences, day by day (steps and SpO2 weigh 0.6). The past stretch
  needs 70 % of the same values, and at least 5 measured days within the 10 days after it, which must end before the current stretch.
- Match = `100 / (1 + distance²)`. Echoes are up to five stretches with distance ≤ 1.5, at least 14 days apart; "close" means ≤ 1.0.
- "Ordinary" stretch: root mean square of the current deviations below 0.75. The app then says that many weeks look the same.
- Fewer than 30 comparable past stretches: "history too short".
- "Back in the usual range from day N": the first of two days in a row within one spread of the baseline of that time.
- The middle line needs at least three echoes with a value on that day.

## API

`GET /api/echoes?window=3|7|14` (logged-in user, own data only). Read only; nothing is stored, and nothing of it is part of AI
requests, webhooks, Home Assistant, share links or logs.

## Demo data

`bin/demo-echoes.py --zip Export.zip` writes a synthetic Apple export with 800 days that contain similar stretches.
