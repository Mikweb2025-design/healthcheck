# Android: automatic sync, Health Connect and CSV

## 0. Automatic sync with the companion app (recommended, since 0.7)

Health Connect's own "scheduled export" can only write to Google Drive or Dropbox and its file format is undocumented, so
it cannot fill your Nextcloud by itself. The small companion app **Health Check Sync**
([repository](https://github.com/Mikweb2025-design/healthcheck-sync), signed APK: [latest release](https://github.com/Mikweb2025-design/healthcheck-sync/releases/latest)) reads Health Connect with
the official API and pushes to your server every 6 hours with your personal token. No Google account, no third-party cloud.

1. In Health Check open *Data → Android sync* and press **Pair a phone**. A QR code appears (shown for 5 minutes; it
   contains your token: do not show or photograph it).
2. On the phone install the APK (allow installing from this source), open **Health Check Sync**, tap *Scan QR code*.
3. Allow the Health Connect permissions, including *in the background* and *past data*.
4. The first run backfills 30 days, then it syncs every 6 hours (and on demand). The panel shows each run, the device,
   rows received, the last error and the **freshness per metric**. If nothing arrives for 48 hours (configurable, 6 hours to
   30 days, or off) you get a red banner and a Nextcloud notification.

The token is revocable (*End pairing*) and rotating it ends the pairing of the iPhone shortcut too (one token per person).
Re-sending is always safe. Technical contract: [android-sync-contract.md](android-sync-contract.md); a script that
behaves like the app, for tests: `bin/simulate-android-push.py --server https://… --token hc_… --check`.

The other ways below still work and are useful for history older than 45 days.

Health Check started with Apple Health. Since 0.5 it also reads data from Android phones and from any app that can
write a table. Everything ends up in the same daily table: the rings, trends, hints, doctor report and share links work
the same way, whatever the phone.

There are three ways in, all through the folder **`/Health/Import`** of your Nextcloud (or the upload button in the
app under *Data*). The app recognises the file by its content, not by its name.

| File | What it is |
|---|---|
| `Export.zip` / `Export.xml` | Apple Health export (iPhone) |
| `Health Connect.zip` or `*.db` | Android Health Connect export (a SQLite database, zipped) |
| `*.csv` | the generic CSV described below |

Re-importing the same file never creates duplicates.

## 1. Health Connect export (Android 14 and newer)

1. On the phone: **Settings → Security & privacy → Privacy → Health Connect** (the path differs a little between
   manufacturers; searching for "Health Connect" in Settings works everywhere).
2. **Data and access → Export data** (on some phones *Backup and restore → Export*). Choose a one-time export.
3. Save the zip (usually `Health Connect.zip`) with the Nextcloud app into **`Health/Import`**.
4. The import runs within 15 minutes, or press **Import now** in the app (*Data*).

What is read: steps, distance, active calories, floors, heart rate (series), resting heart rate, SpO₂, HRV (RMSSD,
shown in the HRV column), VO₂max, weight, body fat, **blood pressure**, **blood glucose** (with the relation to a meal),
**sleep sessions with stages** (awake, light → core, deep, REM; sessions without stages count as plain sleep, the
session itself is the time in bed) and exercise sessions (as workouts).

Several apps often write the same steps (the watch app and a phone app). As with the iPhone, per hour the source with
the most steps counts, a wearable is preferred over the phone, and one source per night is used for sleep.

> **Experimental:** Google does not document the file format of the Health Connect export. The reader follows the
> table and column names of the Health Connect platform module (AOSP `packages/modules/HealthFitness`, e.g.
> `steps_record_table`, `sleep_stages_table`, `blood_pressure_record_table`, times in epoch milliseconds, energy in
> calories, weight in grams). It was tested with a synthetic database built from that schema, **not yet with a real
> export from a phone**. Every table and column is checked before use, so a missing table is skipped instead of
> failing. If your export imports nothing or wrong values, please open an issue with the *list of table and column
> names* (never the file itself — it contains your health data):
>
> ```bash
> sqlite3 health_connect_export.db ".schema" | grep -o 'CREATE TABLE [a-z_]*'
> ```

A full export (Apple or Health Connect) replaces the days it covers; days and workouts outside of it stay. A file that
covers only a few days therefore never wipes the rest of your history.

## 2. Generic CSV (any phone, any app)

One measurement per line, a header line is required. Separator comma, semicolon or tab. Required columns: `type`,
`value` (or `systolic`/`diastolic`) and `start`.

```csv
type,value,unit,start,end,source,context
steps,812,count,2026-11-28 08:00,2026-11-28 09:00,Pixel Watch,
heart_rate,64,bpm,2026-11-28 08:10,,Pixel Watch,
resting_hr,55,bpm,2026-11-28 06:00,,Pixel Watch,
weight,78.4,kg,2026-11-28 07:00,,Scale,
blood_pressure,128/82,mmHg,2026-11-28 07:30,,Omron,
blood_glucose,5.4,mmol/L,2026-11-28 07:35,,Contour,fasting
blood_glucose,131,mg/dL,2026-11-28 13:30,,Contour,after_meal
sleep,deep,,2026-11-27 23:10,2026-11-28 00:05,Pixel Watch,
sleep,rem,,2026-11-28 00:05,2026-11-28 00:40,Pixel Watch,
workout,Running,,2026-11-28 18:00,2026-11-28 18:40,Strava,
```

* **Types:** `steps`, `distance`, `active_energy`, `flights`, `heart_rate`, `resting_hr`, `hrv`, `spo2`, `weight`,
  `body_fat`, `vo2max`, `sleep`, `blood_pressure` (value `128/82`, or columns `systolic`/`diastolic`),
  `bp_systolic`, `bp_diastolic`, `blood_glucose`, `workout`. HealthKit identifiers (`HKQuantityTypeIdentifierStepCount`),
  Health Connect record names (`StepsRecord`, `BloodPressureRecord`, …) and English/German/Italian/Spanish display names work too.
* **Dates:** ISO 8601 (`2026-11-28T08:00:00+01:00`), `2026-11-28 08:00`, `28.11.2026 08:00`, `28/11/2026 08:00`.
  Without an offset the time zone of your Nextcloud account is used.
* **Numbers:** decimal point or comma; units glued to the value (`62 bpm`) are fine.
* **Glucose:** `mg/dL` or `mmol/L` (without a unit, values below 35 are read as mmol/L). `context`: `fasting`,
  `before_meal`, `after_meal` or `random`.
* **Sleep stages:** `deep`, `rem`, `core`/`light`, `awake`, `asleep`, `in bed`.

A CSV only fills the columns it contains: importing only blood pressure does not touch your steps or sleep. CSV files
are kept in `Import/done` and never replace each other.

## 3. Daily push from Android (Tasker, HTTP Shortcuts …)

The same endpoint as the iPhone shortcut accepts samples from any automation app.

1. In the app: **Data → Automatic push → Create token**. Copy the token (it is shown once) and the address
   (`https://<your-cloud>/apps/healthcheck/api/ingest`; on servers **without pretty URLs** insert `/index.php`
   before `/apps/...` — the app shows you the exact address, and the pairing QR code now contains it).
2. In your automation app create an HTTP request:

   * Method `POST`, URL = the address above
   * Header `Authorization: Bearer <token>` (or `X-HC-Token: <token>`)
   * Header `Content-Type: application/json`
   * Body:

     ```json
     {"samples": [
       {"type": "steps", "value": 6120, "start": "2026-11-28T00:00:00+01:00", "end": "2026-11-28T23:59:00+01:00", "source": "Pixel Watch"},
       {"type": "blood_pressure", "value": "128/82", "start": "2026-11-28T07:30:00+01:00", "source": "Omron"},
       {"type": "blood_glucose", "value": 5.4, "unit": "mmol/L", "start": "2026-11-28T07:35:00+01:00", "context": "fasting"}
     ]}
     ```

   The format `"lines": "type;value;unit;start;end;source\n…"` also works and is easier to build from text variables.
3. Run it once a day, e.g. in the morning (Tasker: profile *Time 07:30* → task *HTTP Request*; HTTP Shortcuts: a
   shortcut with a *scheduled* trigger).

**Tasker with the Health Connect plugin or AutoHealth:** read the values of the last 2 days into variables and put
them into the body above. **HTTP Shortcuts:** a "Regular HTTP Shortcut" with the body as JSON; values can be typed by
hand (e.g. a blood pressure reading after measuring) using a variable of type *Text input*.

The token can only add samples for your account. Re-sending the same samples is harmless: they are stored once
(deduplicated by type, time, value and source). The touched days are recomputed with the same per-hour source logic as
the exports. Answer: `{"ok": true, "received": 3, "stored_new": 3, "rejected": 0, "days": [...]}`; `rejected` counts
samples with an unknown type or an unreadable date.

Test from a computer:

```bash
curl -X POST -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -d '{"samples":[{"type":"blood_pressure","value":"128/82","start":"2026-11-28T07:30:00+01:00","source":"Test"}]}' \
  https://<your-cloud>/apps/healthcheck/api/ingest
# servers without pretty URLs: https://<your-cloud>/index.php/apps/healthcheck/api/ingest
```
