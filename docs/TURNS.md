# Turning points (Svolte / Wendepunkte)

Sustained level shifts ("steps") in your own daily values over up to two years — a new level that lasted for weeks, not a single unusual day.
Neutral, not a diagnosis: a turning point is a statistical observation about your own readings, not a medical finding.

Entry points: a card on **Today** (only when a turning point was dated in the last 45 days), the **More** tab card, and the view `#turns`.
API: `GET /api/turns` (one JSON answer with keys and numbers; the browser words it in en/de/it/es).

## Metrics and protection limits

Readings outside the limits are ignored (never clamped); SpO2 may arrive as a fraction (0.97) or a percent (97) and is always shown in percent.

| Key | What | Plausible range | Minimum shift | Relative threshold |
|---|---|---|---|---|
| `resting_hr` | resting heart rate | 30–110 bpm | 2 bpm | — |
| `hrv` | daily HRV (SDNN) | 5–300 ms | 3 ms | — |
| `sleep_total` | sleep duration per night | 120–720 min | 10 min | — |
| `steps` | steps per day | up to 100,000 | 500 | — |
| `weight` | weight | 30–250 kg | 2 % | 2 % |
| `spo2_avg` | nightly average SpO2 | 70–100 % | 0.5 % | — |

At least 8 plausible daily readings are needed per metric.

## Rules

- **Weeks:** each metric is reduced to ISO-week medians (Monday to Sunday) of its valid daily readings. The current, partial week counts as its own
  week, so a recent shift is dated at its own week and not forced to a boundary eight weeks before the end.
- **Candidate boundary:** between two consecutive weeks. It compares the eight weekly medians before with the following ones (up to eight, at least
  four), with at least 8 raw readings on each side. It needs:
  a) a shift of the segment medians of at least the metric's minimum (a relative shift for weight), and
  b) a two-sided tie-corrected Mann-Whitney U test with `|z| >= 2.5` as confirmation.
- **Ranking:** strongest first by `score = |z| * min(3, shift / threshold)`. Up to three turning points per metric, at least 13 weeks (91 days) apart.
- **Final levels:** the levels before and after each turning point are the medians of the whole final segments, not just the eight-week windows.
- **Dropping:** a boundary whose adjacent final segments no longer differ by the metric's threshold is dropped, so slow drifts that stay within the
  thresholds deliberately produce no turning point.
- **Confidence:** `high` ("Very clear") when `|z| >= 3.5` and the final segment shift is at least 1.5× the threshold, otherwise `clear` ("Clear").
- **Statuses:** `nodata` (fewer than 8 valid readings), `insufficient` (needs 17 weeks of data before any comparison: 8 before + 1 boundary + 8 after),
  `steady` (enough data, no sustained shift) and `turns` (at least one turning point).
- **Window:** the last 730 days (up to two years).

The answer carries the turning points (week date, direction, before/after levels, shift, z, confidence), the metric status, its weekly series for the
step chart, the strongest turning point (`biggest`), the metrics missing data and the number of days with data.

## Privacy

Only your own daily rows, computed on request and never stored, never sent to an AI, a webhook or Home Assistant, with no notifications.
The browser keeps the answer in memory for one minute so Today and the view share one request.

## Tests

`php tests/run.php TurningPoints`, `node tests/frontend/turns.test.js`, and the browser check
`python3 -I tests/frontend/tools/turns_check.py` (synthetic data from `bin/demo-turns.php`, writes `docs/screenshots/turns-*.png`).
