# Body map (backend API)

A private diary of complaints per body region, a "trigger detective" (which habits come before the days with a complaint) and a day-by-day film.
Numbers only: no diagnosis, no clinical text. Base URL: `/index.php/apps/healthcheck`, authentication as for the rest of the app (session or basic auth with an app password). All endpoints work on the logged-in user's data only.

Regions (fixed keys, `Domain\Symptoms::REGIONS`): `head neck shoulder_l shoulder_r chest upper_back lower_back abdomen upper_arm_l upper_arm_r elbow_l elbow_r forearm_l forearm_r hand_l hand_r hip_l hip_r thigh_l thigh_r knee_l knee_r calf_l calf_r ankle_l ankle_r foot_l foot_r`.
Kinds: `pain tension ache swelling other`.

## Endpoints

| Method and path | Purpose |
|---|---|
| `GET /api/body?days=90` | Everything for the screen: entries, active complaints, per-region summary, triggers, flags. `days` 7..365 (default 90). |
| `POST /api/body` | Add or replace one entry (upsert on user + day + region). |
| `DELETE /api/body/{id}` | Delete an own entry (404 for anything else). |
| `GET /api/body/film?days=90` | One row per day with the severity per region. `days` is rounded up to 30, 90, 180 or 365. |
| `GET /api/body/report?days=90` | Sheet for the doctor (numbers, `disclaimer_key`). |

```bash
B=https://cloud.example.com/index.php/apps/healthcheck
curl -u user:app-password -H 'OCS-APIRequest: true' "$B/api/body?days=90"
curl -u user:app-password -H 'OCS-APIRequest: true' -H 'Content-Type: application/json' \
  -X POST "$B/api/body" -d '{"region":"knee_l","kind":"pain","severity":6,"note":"after the stairs"}'
curl -u user:app-password -H 'OCS-APIRequest: true' -X DELETE "$B/api/body/12"
curl -u user:app-password -H 'OCS-APIRequest: true' "$B/api/body/film?days=30"
curl -u user:app-password -H 'OCS-APIRequest: true' "$B/api/body/report?days=90"
```

`POST` body: `day` (optional `YYYY-MM-DD`, default today, not in the future, not before 2000), `region`, `kind` (default `pain`), `severity` 0..10 (integer), `note` (optional, max 200 characters, no control characters or line breaks; HTML tags are stripped).
Answer: `{"entry":{"id","day","region","kind","severity","note"}}`.
Errors: `400 {"error":"day|region|kind|severity|note"}`, `404 {"error":"not_found"}`, `429 {"error":"limit"}`, `401`, `403`.

## Rules

- One entry per user, day and region. Posting again replaces it (unique index `hc_sym_uid_day_reg`).
- Severity `0` means "gone". It is stored like any other value (and can be deleted), closes an episode, and is ignored by `days`, `avg`, `peak` and the film.
- `active`: regions whose last entry is at most 3 days old (today, yesterday, the day before) with severity > 0. `since` goes back through the entries of the region until a severity-0 entry or a gap of more than 3 days; `days` = `last - since + 1`.
- `summary.trend` (`up`, `down`, `flat`, or `null`): first half against second half of the region's own span; needs a span of 6 days and 2 entries per half; a difference of the mean of at least 1.0 is up/down.
- `flags`: an entry of today or yesterday with severity >= 8 in `head` or `chest` (the highest of the two). The backend sends no text; the frontend shows a neutral note.
- `film.days[].regions` is a JSON object (`{}` on empty days); the severity-0 entries are left out.

## Trigger detective (`Domain\SymptomTriggers`)

Compares days with a complaint (severity >= 4, per region and for `any`) with days without any entry >= 1; days with only mild entries (1-3) and the current day (not logged yet) are not "clean". Analysis starts at the first logged day. The factors look at the night before the day (the sleep of a night is stored on the wake-up day) or at the days before it:

| factor | definition |
|---|---|
| `sleep_short` | sleep under 6 h 30 min, or under the own 25th percentile (never counted below 7 h) |
| `sleep_late` | bedtime later than the own 75th percentile and after 23:00 (needs 14 nights with a start time, else omitted) |
| `rhr_high` | resting heart rate of the day before above own mean + 1 SD (needs 14 values) |
| `load_high` | workout minutes of the 2 days before above the own 75th percentile of that sum and at least 20 min (needs workouts on 5 days) |
| `steps_low` | steps of the day before under the own 25th percentile (needs 14 values) |

`ready` only with at least 8 days with a complaint and 8 clean days (`need` / `have`). Per region and factor: `with` = days where the factor was present (`n`, `rate` = share of those days with a complaint), `without` = the other days, `lift` = rate with / rate without (a zero rate without is counted as 0.5 / (n + 1)). Listed: `lift >= 1.5`, at least 5 days (and 3 complaint days) with the factor and 5 without, best 5 by lift. The window is at least 90 days, also when `days` is smaller. Deterministic, no random numbers, no causal wording.

## Privacy and limits

- Private by default: the data is returned only by these endpoints, by the user's own data export (`symptoms.entries`) and in a share link that has the scope `symptoms` (section `symptoms`, same shape as `/api/body/report`). `symptoms` is never part of a default scope list or of an existing link; the `report` scope does not include it.
- Never sent to the AI, the chat, the daily summary or webhook, the n8n automation endpoints, Home Assistant, the calendar, or the logs (an error logs only the exception class). A test checks that no other class uses the body map services.
- Deleting the Nextcloud user, or `DELETE /api/data`, deletes all entries.
- Limits: 40 new entries per user per rolling 24 hours (changing an existing entry is not limited), note 200 characters, one entry per region and day, at most 28 regions.
- Demo data (synthetic): `php bin/demo-bodymap.php` writes `tests/frontend/bodymap-demo.json` with `{"overview","film","report"}`, the exact answers of the endpoints for `days=90`.
