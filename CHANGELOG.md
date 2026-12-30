# Changelog

## 0.22.1 — 2026-12-30

- **"What about workouts?"** *Data → Automatic push* now says plainly that Apple does not hand workouts to Shortcuts, and shows the two ways to get them:
  Export.zip in `/Health/Import` (no app needed) or the shortcut "Health Check Plus" with the free third-party app Pulse Commit.

## 0.22.0 — 2026-12-30

- **Workouts with the shortcut: "Health Check Plus".** Apple Shortcuts cannot read workouts. The new second shortcut does everything "Health Check iPhone" does
  and gets the workouts of the last 7 days (type, times, distance, energy, average heart rate) through the action "Get Health Data" of the free open source app
  Pulse Commit (third party, needed on the iPhone). Setup under *Data → Automatic push*. "Health Check iPhone" stays as it is and needs no app.

## 0.21.1 — 2026-12-30

- **The iPhone shortcut is now called "Health Check iPhone".** Copies with the old name stay on the phone when iOS offers "Replace", and the old one was started
  by mistake. Delete every "Health Check – Invio". If an old shortcut is refused, its notification now says that it is the old one.
- The shortcut sends its connection line in the body as well as in the header, so a lost header no longer loses the push.

## 0.21.0 — 2026-12-30

- **iPhone shortcut: one line to paste instead of two.** The app shows address and token as one line, and the install button right below it. The shortcut asks a
  single question. Before, the token was easily left empty and every push was refused. Installed shortcuts keep working; replacing them is optional if they send data.

## 0.20.3 — 2026-12-30

- **iPhone shortcut: a refused token says why.** The notification used to show only "unauthorized". It now says whether the token field is empty, holds the
  address or the Home Assistant token, is incomplete, or whether the token was replaced. The shortcut itself did not change.
- Spaces, quotes or a label pasted together with the token no longer matter.
- The copy buttons show the text when the browser refuses to copy, instead of doing nothing.

## 0.20.2 — 2026-12-30

- **iPhone shortcut: blood oxygen really arrives.** The shortcut asked Health for "Blood Oxygen", a name iOS does not know (it is stored as "Oxygen
  Saturation"). The search found nothing and stopped the run, so active energy was lost too. This affected 0.20.1 and earlier versions with blood oxygen.
  Now checked with a run in the iOS 27.3 Simulator. **Delete the old shortcut and install it again.**
- **Active energy in joules is converted.** Shortcuts can hand out plain joules; the server took them for kilocalories. Days already stored are not changed.
- The guide suggests 7:30 and 11:00 for the daily automations; the second run catches what was missing at the first.

## 0.20.1 — 2026-12-30

- **iPhone shortcut: blood oxygen of the last 30 days.** Each run reads 30 days instead of 7, so gaps since the last export fill up. Repeated values are
  recognised. **Delete the old shortcut and install it again** (an installed shortcut never updates itself).
- The notification after a run lists blood oxygen and says so when the installed shortcut is an old one.
- Docs: workouts do not come with the shortcut, Apple's "Find Health Samples" is not known to offer them. They arrive with the Health export.

## 0.20.0 — 2026-12-30

- **Constellations (Sternbilder / Costellazioni / Constelaciones).** Every complete day is a star, and days that look alike gather into the
  kinds of days you live, named by what sets them apart. An animated sky map with a compass for its directions; for each constellation the
  typical sleep, resting pulse, HRV and steps, what kind of day usually follows, the weekday, workouts and habit tags that stand out, every
  day with its values, and how the mix moved month by month. It says when the groups blend into each other, when there are too few days and
  when the days are too alike to sort. A way to sort days, not a diagnosis. Open it from Today or Data. No database change, computed when
  you open it, never sent to an AI ([docs](docs/CONSTELLATIONS.md)).

## 0.19.2 — 2026-12-28

- **iPhone shortcut: active energy is read last (#9, thanks to @hansano and @pulsaris-bit).** On some iPhones the shortcut aborts while reading active
  energy, and took everything after it along (distance, floors, sleep, heart rate, blood oxygen). Those now arrive first. The abort itself can still happen;
  then there is no final notification. **Delete the old shortcut and install it again.**

## 0.19.1 — 2026-12-28

- **Body age says what it compares with (#10, thanks to @pulsaris-bit).** VO₂max now shows the typical value for your age next to yours, and steps are
  labelled as the daily average with the number of days, not the steps of one workout. The calculation is unchanged.

## 0.19.0 — 2026-12-26

- **Ripples (Nachwirkung / Onda lunga / Estela).** How long does a short night stay with you? The app lays every short night, long workout, big step
  day or evening you tagged on top of each other and shows what resting heart rate, HRV, sleep, steps and blood oxygen did in the seven days after.
  A pond with one ring per day colours only what stands out from days picked by chance, a chart shows every single time, their middle and the chance
  band from three days before, and each time is listed with its measured values. It says so when something was already different before, when nothing
  is to be seen and when there are too few times. An observation, not a proof of cause and not a diagnosis. Open it from Today or Data. No database
  change, computed when you open it, never sent to an AI ([docs](docs/RIPPLES.md)).

## 0.18.2 — 2026-12-23

- **Android sync: a corrected workout now updates the stored one (#6, thanks to @Hayqe).** A workout that was sent again, for example after the
  calories permission was granted or a distance was fixed, used to be skipped. Activity, end, duration, distance, calories and heart rate now follow the
  newer version, and so does the calendar event. A value the phone no longer sends is kept. Unchanged workouts are left alone, workouts from an iPhone or an import are
  never overwritten by the Android app, and two phone apps that recorded the same workout do not overwrite each other.
- `/api/ingest` returns `workouts_updated`.

## 0.18.1 — 2026-12-23

- **Fixed: "Heart rate and sleep are not arriving" although both are on the dashboard (#7).** The warning looked only at the last run of the
  iPhone shortcut. It now also looks at the stored values: no warning when heart rate, resting heart rate or sleep are there from an Export.zip,
  the Android sync or an earlier run, when the shortcut is no longer in use, or after an Android sync that carried only steps.
- The text no longer assumes a Huawei watch and says where to allow the shortcut to read Health. English, German, Italian and Spanish.

## 0.18.0 — 2026-12-23

- **Experiment (Selbstversuch / Esperimento / Experimento).** A real randomised experiment on yourself. Pick a change (no alcohol, no late
  caffeine, no screens, earlier to bed, a walk, or your own), one value that decides (sleep, deep sleep, HRV, resting heart rate or steps)
  and 14, 20 or 28 days; the setup says from your own day-to-day swings how large an effect each length can find. For every pair of days a
  coin on your server chooses which one gets the change. Each day opens one envelope, the future ones stay sealed and no measured value is
  shown until the end. Opening the result runs an exact randomisation test: a chart of every way the coins could have fallen with yours
  marked, the difference pair by pair, the measured days, the other values labelled as not asked for, and what you marked as not followed.
  Up to twelve results are kept. Open it from Today or Data. No database change, never sent to an AI. A statement about you and this period,
  not a diagnosis; never for changing medication.

## 0.17.0 — 2026-12-23

- **Echoes (Echos / Echi / Ecos).** Your last days have happened before. The app compares the last 3, 7 or 14 complete days (resting heart rate,
  HRV, sleep, steps, blood oxygen, each against your own normal of the 56 days before) with every past stretch of up to three years. A spiral holds
  all of them, light arcs join today to the closest five, and a chart lays your days over each echo and lets the ten days that followed run out to
  the right, with their middle and your usual range. It says in plain words in how many echoes the value that stands out was back in its usual range,
  shows the habit tags and workouts of those days, and every line can be checked in a table of measured values. Honest states for ordinary weeks,
  no match, short history and gaps. A look back, not a forecast or a diagnosis. Open it from Today or More. No database change, computed when you
  open it, never sent to an AI ([docs](docs/ECHOES.md)).

## 0.16.0 — 2026-12-22

- **Body clock (Innere Uhr / Orologio interno / Reloj interno).** Your own rhythm on a glowing 24-hour dial: every night of the last four
  weeks is a fine arc, free days have another colour and round ends, the usual sleep window glows behind them, the outer ring shows the hours
  with the most steps (or workouts), and a hand shows now. Beside it the middle of sleep on work days and free days, the social jet lag, the
  spread from night to night and the comparison with the four weeks before; one plain sentence on top says what stands out, with its numbers.
  A slider and a play button move the four weeks through up to six months. All averages are circular (23:50 and 00:10 meet at midnight), summer
  time is handled per night, a week that lies hours off (a trip, shifts) is named and set aside, and at least 14 nights are needed. Open it from
  Today, More or the Sleep Coach. No database change, computed when you open it, never sent to an AI ([docs](docs/CLOCK.md)).

## 0.15.0 — 2026-12-20

- **Personal challenge (Sfida personale).** Pick a daily target — steps or sleep duration — for 7, 14 or 30 days and follow it on Today and under More: progress bar, days reached, current and best streak, today's value and days left. The target suggestion comes from the median of your last 28 days (rounded up to the next 500 steps or 5 minutes); a finished challenge shows its result and can be replaced with one click. Evaluated live from your own daily rows, local only, never sent to an AI, never a judgement ([docs](docs/CHALLENGE.md)).

## 0.14.1 — 2026-12-20

- **New store pictures.** A headline image that says what Health Check does at a glance ("Your body. Your server."),
  a strain radar with a heartbeat line and cards for body age, a turning point, sleep and a lab value, plus a fresh set of
  screenshots. No code changes. Source in `docs/screenshots/src/store-hero.html`.

## 0.14.0 — 2026-12-20

- **Turning points (Svolte / Wendepunkte).** A new view and a card on Today that find sustained level shifts in your own daily
  values over up to two years — a new level that lasted for weeks, not a single unusual day. Six metrics (resting heart rate,
  HRV, sleep, steps, weight, SpO2), weekly medians, an eight-week window on each side with a rank test as confirmation, at most
  three turning points per metric at least 13 weeks apart, slow drifts below the thresholds deliberately produce none. Animated
  step chart timeline, the strongest shift as spotlight, honest states while there are fewer than 17 weeks of data, and the
  answer is computed on request, never stored and never sent to an AI ([docs](docs/TURNS.md)).

## 0.13.7 — 2026-12-19

- **Pairing works on servers without pretty URLs (issue #4).** The pairing QR code now carries the exact,
  absolute ingest URL (including `/index.php` when pretty URLs are off) as `ingest=…`, and the token endpoint
  returns it as `ingestUrl` — clients no longer rebuild a pretty URL that 404s. Thanks to @Hayqe for the
  diagnosis and the matching fallback in the Android sync app.
- **Shortcut: blood oxygen is back.** SpO2 is collected again as the last type (7-day window), so an empty
  week can no longer block the daily types that were sent before it.
- **Shortcut no longer dies at the last step (issue #5).** The final notification now shows the raw server
  response text instead of extracting a dictionary entry, which failed with "No conversion from 'Formatted
  text' to 'Dictionary'" whenever the server answered with a non-JSON page (e.g. a 404 HTML page). The import
  prompt now also shows the `/index.php` URL form. Re-download the shortcut after updating.

## 0.13.6 — 2026-12-18

- **Google Gemini as an AI provider.** The administrator can pick "Google Gemini"
  in the AI settings (it uses Gemini's OpenAI-compatible endpoint, default model
  `gemini-3.8-flash`) and paste an API key from Google AI Studio. The settings
  show a note in all four languages: a free key is for your own use only,
  everything the AI sees goes to Google, and for other users Google's terms
  require the paid tier in the EU, Switzerland and the UK. Signing in with a
  Google account is not used: the free allowance belongs to an API key.

## 0.13.5 — 2026-12-18

- **"No data yet" with a working Android sync (issue #3).** The Today tab showed
  the welcome banner ("No data yet. Put Export.zip into /Health/Import") whenever
  there was no Export.zip import, even when the Android sync or the daily push
  was delivering data every day. Data from any channel now counts. "Last import"
  in the Data tab shows the newest delivery of the Android sync (or the daily
  push) when there is no zip import, and the dashboard widget names the newest
  day instead of a dash.

## 0.13.4

- App Store page: the animated tour has a new file name so the store fetches it again. No change to the app itself.

## 0.13.3

- App Store page: the animated tour is smaller (under 1 MB, the store refuses larger pictures) and the visit brief picture is a compact crop. No change to the app itself.

## 0.13.2

- **Fix: wrong BMI next to the current weight** ([#2](https://github.com/Mikweb2025-design/healthcheck/issues/2)). The BMI shown in the weight card was the
  last BMI value imported from Apple Health, which is only a snapshot of the day it was recorded, so after losing weight it still showed the old
  value (for example 27.1 "overweight" next to 80 kg at 1.83 m, instead of 23.9). The BMI is now calculated for your newest weight: from the new
  **Height** field in the settings (Profile), or, if you left it empty, from the height implied by an imported BMI and the weight of the same day.
  An imported BMI that cannot be matched with a weight is hidden instead of shown wrongly. The card says which height and weight it used.

## 0.13.1

- App Store page: an animated tour of the three new views (visit brief, check-ups & vaccinations, personal bests) as the first picture, and a tidier set of screenshots. No change to the app itself.

## 0.13.0

- **Visit brief (new view `#brief`, plus a card on Today before an appointment).** Open it before you see your doctor: it looks at everything the app
  knows since your last visit and lists, most important first, what is worth saying out loud, in plain sentences with numbers: early-warning
  episodes, blood values out of range or moved, medications started, stopped or running low, ongoing complaints from the Body map, weight, blood
  pressure and glucose, resting heart rate, sleep and steps against your own normal, body age, and check-ups or vaccinations that are due. Tick what goes on
  the one-page printout, add your own questions (tick them off when answered) and notes after the visit. It never invents a finding: when
  nothing stood out it says so, and every source has its own switch. Calculated when you open it, never stored, never sent to the AI. No diagnosis ([docs](docs/VISIT-BRIEF.md)).
- **Check-ups & vaccinations (new view `#prevent`, plus cards on Today and More).** A private planner and vaccination record: pick from 18 typical
  presets (tetanus, TBE, flu, hepatitis, dentist, skin screening, colon screening, ...) or write your own, add the dates with one tap, and see at a
  glance what is up to date, due soon or overdue, with a progress ring. Optional Nextcloud reminder (off by default, 0 to 60 days ahead, one
  bundled notification, only during the day). Print the vaccination record on one A4 page. Typical intervals only, no medical advice
  ([docs](docs/PREVENTION.md)).
- **Personal bests (new view `#records`, plus a card on Today when a record just fell).** A hall of fame computed from all your days: most steps,
  longest night, lowest resting heart rate, highest HRV and VO2max, best week, longest workout, run and ride, longest streaks, lowest weight,
  each with the date, the previous record, how long it has stood and a small history. Milestones (lifetime steps, distance as marathons or Berlin to Rome,
  workouts, nights of 7 hours) with a forecast at your recent pace. Ties keep the earlier day; implausible values are ignored; nothing is stored
  ([docs](docs/RECORDS.md)).
- Everything in English, German, Italian and Spanish. The data of the three views is part of your personal JSON export and is deleted with your
  data and your account. No database migration.
- Tested on a real Nextcloud 35 (endpoints with demo data, export, delete, user deletion) and in the browser (light, dark, phone, print).

## 0.12.0

- **Emergency pass (new view, plus a card on Today).** A card for paramedics: blood group, allergies, conditions, implants, organ donor,
  your active medications (a live view of the Medications tab), up to three emergency contacts and your family doctor. Every field has its own
  switch "show in an emergency". Anyone who scans the QR (or opens the link) sees a big, high-contrast page without logging in, in
  English, German or Italian, with tap-to-call buttons. The page has no scripts and makes no requests to other sites.
- **Take it with you.** The card flips in 3D (front: name, age, blood group, key allergies; back: the QR). Print it as a credit-card sized
  pass (two copies per A4, with cut marks) or export a lock-screen picture (1170 x 2532) that shows only the fields you tick. The picture and
  the print carry the key facts as plain text too, so they work without a network.
- **You stay in control.** The link is shown once (only its hash is stored); regenerate it and the old one dies at once, or revoke it.
  Optional expiry. Every opening is counted (only the time and a coarse device class, no IP, no browser string) and you can get a
  Nextcloud notification, at most one per hour. Unknown, expired and revoked links give the same neutral 404, with rate limit and brute-force
  protection. Everything is deleted when the account is deleted. It is not a medical device.
- **Polish across the app.** One set of design tokens (spacing, radius, elevation, type, easing); light-mode text colours now meet WCAG AA
  (they were 2.2 to 3.9:1 for green, red, orange, amber and brand); one visible focus ring and no double ring on inputs; ring numbers on
  Today count up; charts draw in once per tab instead of on every range switch; the same shimmer loading on every tab; clickable cards
  lift on hover; the doctor report prints on 8 pages instead of 9 with no orphan headings.
- **Fixes.** The body-age values on the dark Today card were black and unreadable; the tab-bar glow sat under a backdrop filter (the pattern
  that renders black in Firefox) and is replaced by a simple indicator bar; the chart range pills were cut off at 375 px; and a link checker
  that sent a HEAD request to the emergency page is no longer counted as an opening.

## 0.11.0

- **Body map (new tab, plus a card on Today).** Tap the body where something hurts: 28 regions, front and back, a type (pain, tension,
  ache, swelling, other), a strength from 0 to 10, a day (today or one of the last 14) and a short note. Regions with complaints glow
  on the map (colour and number follow the strength, strong ones breathe slowly), for today, 7, 30 or 90 days.
- **Body film.** Play the last 30, 90, 180 or 365 days like the Time machine: the body lights up day by day, with a ribbon of days
  to jump to, pause, speed 1x to 4x and arrow keys.
- **Trigger detective.** Compares the days with a complaint (strength 4 or more) with the days without, looking at the day before:
  short sleep, late sleep, high resting heart rate, a lot of training, few steps. It speaks in plain numbers ("after short nights the
  lower back hurt on 5 of 8 days, against 1 of 14 otherwise"), only with enough days to compare (8 with and 8 without), and always
  says it is a pattern in your own data and not a diagnosis.
- **Doctor sheet** per region (first and last day, days, average, peak, trend, ongoing) to print or copy, and a new share scope
  `symptoms` that is never ticked by default and never part of existing links.
- **A strong complaint in the head or the chest** shows a neutral note to call the emergency number or a doctor if it is sudden or
  worrying. The app makes no diagnosis.
- **Private by design.** The diary never goes to the AI, the n8n report, the webhook or Home Assistant, is part of your personal
  JSON export and is deleted with your data or your account. Limits: 40 new entries a day, notes up to 200 characters.
- New API: `GET/POST /api/body`, `DELETE /api/body/{id}`, `GET /api/body/film`, `GET /api/body/report` ([docs](docs/BODYMAP.md)).
- Texts in English, German, Italian and Spanish. Needs a database migration (new table `hc_symptoms`, created on upgrade).

## 0.10.2

- **Fix: daily pushes from the iPhone were stored as 0 samples.** The generated shortcut sent `"v": 1`, which marks the Android companion
  payload, so the server read the push with the Android reader, found no Android fields and answered `ok` with 0 samples. A
  payload with a `v` next to flat `<type>_values` columns (or `client: shortcut…`) is now read as a shortcut push, so shortcuts
  that are already installed work again without being replaced; the new shortcut no longer sends `v`.
- **"The iPhone sends, but no data arrives" is now said out loud.** When pushes keep coming but carry no samples for 36 hours
  (Apple Health gives the shortcut nothing: a Health category was never granted, or the phone was locked), the *Today* tab and
  *Data → Automatic push* show what to do (Settings → Health → Data Access & Devices → Shortcuts) instead of the misleading
  "upload a new export".
- **Shortcut v3 shows the outcome of every run** as a notification: how many samples arrived per type, or what to check when
  nothing was read. The answer of the server has two new fields: `notice` (in the user's language) and `run_samples`.
- **The signed shortcut file ships with the app again** (the *Install shortcut* button returned 404 because the file was not part of the repository).
  It reads 3 days instead of 2 for the daily types, so a late watch sync no longer leaves a gap.
- `GET /api/status` → `push.silent` (`{hours}` or null) and `push.dataAt`.

## 0.10.1

- **Time machine: now always visible.** In 0.10.0 the card was hidden in the *Warning* tab whenever the newest data was older than a few days ("not enough data
  since …"), which is exactly when the history is still worth a look. It is shown again, with the film ending on the newest day.
- **New entry on the Today tab**: a small card with the last 30 days as a coloured ribbon opens the Time machine in one tap (hidden until there is data).
- New browser checks for old data and the Today entry (`tests/frontend/tools/replay_check.py`).

## 0.10.0

- **Time machine (new card in the *Warning* tab).** Play the last 30 days, 90 days, 6 months or a year back like a film. The deviation radar grows and
  shrinks day by day (the colour follows the level, a faint afterimage shows the six days before), three ring gauges follow sleep, recovery and movement, and
  the day's own numbers, workouts and "what was away from your normal" are written next to it. Below, a ribbon with one bar per day (coloured by level,
  workouts marked on top) can be tapped, dragged or moved with the arrow keys; the future part is veiled so the film reveals itself. Three speeds, step by
  day, and **moments worth a look** to jump to: the longest alert period, the day furthest from your normal, the best recovery, the best sleep and the
  longest workout. It uses exactly the rules of Early Warning (same z-scores, same levels), so the film never disagrees with the alerts. Runs on your server,
  nothing leaves it; with *reduce motion* it steps from day to day instead of gliding; the level is always also written as text. New endpoint
  `GET /api/warn/replay?days=14..365` (see `docs/API.md`). Spanish, German, Italian and English.
- Under the hood: `EarlyWarning` builds its day series in one place that the replay reuses; new tests (PHP, node and a headless-browser check with synthetic data).

## 0.9.0

- **Spanish (Español) is now a full fourth language**: the whole app, the doctor report, notifications, the admin page, the 35 lab values (with Spanish names and aliases, so `Colesterol LDL` or `Glucosa 5,4 mmol/L` can be pasted) and the weekly n8n report. Numbers and dates follow es-ES; Nextcloud users set to `es_MX`, `es_AR` and similar get Spanish automatically. Thanks to protogen1955 for asking; native-speaker corrections are very welcome.
- **Early Warning (new tab *Warning* and a card on Today).** Notices when your body drifts from your own normal, often before you feel it. It compares resting heart rate, HRV, SpO2, sleep duration and sleep efficiency (and respiratory rate and temperature when your data has them) with your last 28 days, shows each signal on an animated baseline band, a live deviation radar and a 30-day timeline, and explains in plain words what contributed. It never diagnoses: it says what deviates and suggests rest, fluids and seeing a doctor if you have symptoms or it persists. Choose low, normal or high sensitivity (in simulation: about 4 % of 90-day runs with a false alert at normal, 76 % of a moderate simulated illness detected). Optionally get one Nextcloud notification per episode (with quiet hours) and a Home Assistant `early_warning` event. Everything is computed on your own server.
- **Medications and supplements (new tab *Meds*).** A private log of what you take: dose, schedule (daily, certain weekdays or as needed), course dates and an optional stock count. Mark each dose Taken, Skipped or Later with one tap and undo it. Animated adherence rings, a 30/90-day heat map and streaks show how you are doing. Optional Nextcloud reminders respect quiet hours, and a refill countdown warns before your stock runs out. "Since I started" compares your own resting heart rate, HRV, sleep, blood pressure, weight and steps before and after an item's start date, as an observation and not as proof. It stays on your server and is left out of share links and the AI unless you choose otherwise; an optional doctor-report section is off by default. There is no drug database, no interaction check and no dosing advice.
- Export and "delete my data" now include medications and the early-warning settings.

## 0.8.1

* App Store listing: the Italian summary was too long for the store (max 128 characters); shortened. No functional changes.

## 0.8.0

- **Blood work (new tab *Blood*).** Keep the results of your lab reports next to your wearable data. Add a report by date (and lab):
  type the values, paste a table from the report, or import a CSV. A catalogue of about 40 common values (cholesterol, LDL, HDL,
  triglycerides, glucose, HbA1c, thyroid, liver, kidney, blood count, iron, vitamins, CRP, electrolytes, hormones …) plus your own values;
  units convert (mg/dL ↔ mmol/L, ng/mL ↔ nmol/L, % ↔ mmol/mol …) and you choose conventional or SI display.
  Every value shows a range bar with a marker, a status (in range / slightly / clearly outside, as a share of the range width), and the
  change since the previous test. Your lab's own range always wins; otherwise a general adult reference is used (sex and age aware where
  usual, clearly labelled, never a diagnosis). Also: trend per value with the range band, "what changed since the last test", the share in
  range per group, and the **wearable averages (resting heart rate, HRV, sleep, weight) around each test date** (observational only).
- **Lab results in the doctor report** (values outside their range, trends you picked); share links show them only with the new scope
  "Lab results". Optional **reminder for the next test** per group (Nextcloud notification and a card on *Today*, off by default).
  The AI (weekly report, chat) sees lab results only as aggregates and only if the administrator **and** you allow it (both off by default).
  CSV import and export are documented in `docs/LABS.md`; lab results are part of the JSON export and are deleted with your data.
- **Evening sleep reminder** (promised in 0.7): switch it on in the Sleep Coach card of the *Lab* tab. One Nextcloud notification per
  evening at your wind-down time (in your own time zone) with tonight's bedtime window; skip tonight, pause for 7 days or switch off at any time.
- **Android sync checked against a real Nextcloud 35** with the app on an emulator (pairing, sync, idempotent re-sync, rotated and
  revoked token, stale alert). Fixes: the "Android is no longer sending data" notification now disappears as soon as data arrives again,
  and a push refused because the administrator switched pushes off is now shown in the Android panel. The download link in the guide
  always points to the latest app release.
- Polish: 7 tabs fit on phones, the doctor report follows the report language for lab names, panel in-range bars animate (respecting
  reduced motion), new screenshots. Tested on Nextcloud 32 and 35, upgrade from 0.7.0 keeps all data.

## 0.7.0

- **Automatic Android sync.** The new companion app **Health Check Sync** reads Health Connect with the official API and
  pushes to your Nextcloud every 6 hours (first run: 30 days back). Pairing by **QR code** in *Data → Android sync*, no
  typing of tokens. The panel shows the connection status, device, rows received, the last error, a log of the recent
  pushes and the **freshness of every metric** (steps, heart rate, sleep, blood pressure …). If nothing arrives for 48 hours
  (6 hours to 30 days, or off) there is a red banner on *Today* and a Nextcloud notification. The token can be rotated or
  revoked. The push is idempotent (re-sends never duplicate) and merged per hour and source like the zip import. Versioned
  JSON contract in `docs/android-sync-contract.md`; `/api/ingest` also accepts gzip, answers with documented error codes and
  has a `GET /api/ingest/ping`. Workouts pushed by the phone now keep their average heart rate.
- **Habit Lab** (new tab *Lab*): log lifestyle tags in two taps (alcohol, late caffeine, late meal, screen late, stress,
  medication, travel, illness, hard workout, nap, sauna/cold, and your own). The app compares the next day's sleep, deep and
  REM sleep, HRV, resting heart rate, steps and energy on tag days with your other days (permutation test, bootstrap
  interval, false discovery control, minimum sample sizes, weekday adjustment, illness and travel days left out) and shows an
  animated impact map. Observational: it shows patterns in your own data, never causes.
- **Sleep Coach**: your estimated sleep need, sleep debt of the last 14 nights with a pay-back plan, chronotype from your
  free days, social jet lag, regularity, tonight's bedtime window and wind-down time on an animated moon dial.
- **Training load and readiness**: acute/chronic load ratio, fitness-fatigue-form curves from your workouts (heart rate when
  known, else an estimate), a daily readiness score from load, sleep, resting heart rate and HRV against your own normal, and
  a suggestion (go hard / steady / easy / rest) with the reasons and a confidence flag.
- **Home Assistant and webhook**: optional signed daily summary (readiness, sleep score, radar level, steps) to your
  webhook, and a read-only token for a Home Assistant REST sensor; ready configuration in `docs/HOME-ASSISTANT.md`.
- New API documentation `docs/API.md`; `bin/simulate-android-push.py` behaves like the app for tests; `bin/demo-habits.py`
  adds synthetic tags to the demo data.

## 0.6.0

- **Body age** (*Today*, doctor report): an estimate in years from six factors of the last 30 days – VO₂max as fitness
  age (population norms by age and sex), resting heart rate, HRV against an age-typical value, sleep duration, sleep
  regularity (spread of the sleep midpoint) and steps. A dial, the factors as "younger / older" bars, a 0–100 score and
  the monthly history of the last 12 months. Optional birth year and VO₂max reference (women / men / average) in the
  settings; without a birth year only the score is shown. Never in share links or sent to the AI with the age.
- **Body radar** (*Today*, doctor report): one daily strain signal from resting heart rate, HRV, night SpO₂ and sleep,
  each compared with your robust normal (median and MAD of days −60…−4). Only deviations towards strain count; levels
  calm / watch / strained (two days in a row), 21-day strip, spider chart of today's deviations, the signals that
  deviate and the strained periods of the last year. The weekly AI report receives level and drivers as aggregates.
- **Your year**: an animated year-in-review story (steps, distance in marathons, sleep and typical bedtime, workouts
  by sport, resting heart rate and VO₂max change, most active month and weekday, body age change, radar episodes).
  Tap / arrow keys to navigate, hold to pause, Esc to close. New endpoint `GET /api/wrapped?year=`.
- **New look**: tab bar with icons (a native-style bottom bar on phones), frosted sticky header, softer cards with
  staggered entrance, gradient hero card, focus rings, shimmering skeletons while loading, illustrated empty states,
  consistent colours in dark mode (theme variables instead of fixed blues / ambers), count-up numbers.
- Demo export (`bin/demo-export.py`): walking distance, cycling and yoga workouts, slow fitness progress and two
  synthetic strain episodes so body age and radar can be shown with fictional data.
- New screenshots.

## 0.5.1

0.5.0 shipped the server part of the four features below without their screens; 0.5.1 completes them.

- **Sleep stages** on *Today*: hypnogram of each of the last 7 nights (core/deep/REM/awake, time in bed, wake-ups),
  minutes and shares, 7/30-day averages against your own normal (middle half of the 90 nights before). Also in the
  doctor report.
- **Blood pressure and glucose** card on *Today*: last reading with its general reference category (ESC/ESH; never a
  diagnosis), 7/30-day averages, personal normal range, manual entry (blood pressure with pulse, glucose with meal
  relation, date and time) with a live reference label, last readings with delete. Trend charts (blood pressure as
  range bars with your normal band and 140/90 lines, glucose with your normal band), a section in the doctor report,
  glucose unit mg/dL or mmol/L in the settings, CSV download of all readings.
- **Share links** under *Data*: create (1/7/30 days or a date, parts to show, 30/90 days, optional password), copy once,
  list with status, views and access log, revoke and delete. The public page without login shows only the chosen parts
  (password form, "link not available" for expired, revoked or switched-off links).
- **Android**: import guide in the app and [docs/ANDROID.md](docs/ANDROID.md) (Health Connect export, CSV format,
  Tasker / HTTP Shortcuts push); the upload button accepts zip, xml, db and csv and keeps the file type.
- Apple export: the meal relation of glucose readings (`HKBloodGlucoseMealTime`) is read.
- Fix: a full import (e.g. a Health Connect file covering a few days) deleted all workouts after its first workout;
  now only the workouts of the days the file covers are replaced.
- Fix: the daily blood pressure / glucose value is the mean of all readings of the day (export, CSV, push and manual),
  not only of the first source that wrote the day.
- Fix: Health Connect exercise types used wrong numbers (e.g. running was read as "guided breathing").
- Fix: elements hidden by the app (e.g. AI buttons when AI is off) stayed visible.
- Fix: the doctor report table no longer makes the page wider than a phone screen.
- Server (0.5.0): blood pressure / glucose parsing and storage, Health Connect and CSV import, share links with hashed
  tokens, rate limit and brute force protection, admin switch, hints, AI and automation aggregates.

## 0.4.6

- Steps, distance, calories and floors: per hour the source with the most, summed over the day. A watch that has not synced the rest of the day no longer hides the phone's steps (today stuck at the early-morning value).

## 0.4.5

- Warning on the overview when the phone pushed with a wrong or old token (rejected with 401) after the last good push.

## 0.4.4

- Warning on the overview when the shortcut stopped before heart rate (Apple Health had no heart rate for the last 2 days, so heart rate, sleep and resting heart rate were not sent).
- Shortcut: sleep and resting heart rate are read before heart rate, with a wider window (3/7/3 days), so a late watch sync no longer blocks them.
- Setup guide: automations at 07:00 and 23:00 (Time of Day) instead of the alarm.

## 0.4.3

- "Latest data" uses the newest day stored (it showed the day of the last request of a push, one day behind).

## 0.4.2

- Charts and cards reload when you return to the app (after 2 minutes), so a push or import shows up without closing the app.

## 0.4.1

- Data tab: "Latest data" now shows the newest day from the zip export *or* the daily push (it showed only the export).
- Daily push: a run (one request per type) is counted as one, with the number of samples per type (steps, kcal, HR, sleep…).

## 0.4.0 – 2026-11-20

* **Tips for this week** on "Today": up to three plain tips computed from your own data, without AI (rule-based,
  neutral, no diagnoses): enough sleep versus your goal, steadiness of bedtime, weekend shift ("social jet lag"),
  steps versus goal, and load versus recovery (a heavy week with a resting heart rate above your normal suggests an easy
  day). Together with three numbers: sleep rhythm (±min), weekend shift and load.

## 0.3.1 – 2026-11-20

* Shortcut no longer stops on an empty type ("No measurements found … Blood Oxygen"): blood oxygen is not read any more
  (it comes with the weekly export) and every type is POSTed right after it was read, most reliable types first, so an
  empty type can never block the data before it. A notification confirms a complete run.

## 0.3.0 – 2026-11-20

* **Daily check-in**: one tap for energy (1–5) with an optional short note on "Today"; last 14 days as bars, 7-day
  average; after about ten check-ins with sleep data a neutral line shows whether your energy differs after nights with
  at least 7 h of sleep (a pattern in your own data, never a diagnosis). Stored per user, deleted with "Delete all my data"
  and with the account.
* **Take my data with me**: download everything the app stored (days, workouts, weight, check-ins, AI reports) as JSON, or
  the daily table as CSV, from Data
* New app icons: three rings around a heart with a pulse line; sharper navigation icon (also for the dashboard widget)

## 0.2.2 – 2026-11-20

* OpenCode as a provider through a small bridge (`bridge/`): an OpenAI-compatible service on the Docker host that runs
  `opencode run`, so the OpenCode models that only answer inside OpenCode (free Zen models) can be used from the
  Nextcloud container. Bearer token, listens only on the Docker gateway, only `opencode/*` models, every call runs in an
  empty directory with a config that denies edit, bash and web fetch. Replaces the direct OpenCode Zen preset of 0.2.1.

## 0.2.1 – 2026-11-20

* Claude (Anthropic API) as an AI provider in the administration page, using the native Messages API
  (`x-api-key`, system prompt as its own field, no `temperature`, which newer Claude models reject). It needs an API key
  from the Claude Console: a Claude.ai / Claude Code subscription login cannot be used by other applications.
  Any other endpoint keeps the OpenAI-compatible format.
* OpenCode Zen as a provider preset (OpenAI-compatible, needs a Zen API key; the free models only answer inside
  OpenCode itself, so they cannot be used here)

## 0.2.0 – 2026-11-20

* **Administration settings** (Settings → Administration → Health Check), also in German and Italian:
  AI on/off, provider presets (IONOS, OpenAI, Mistral, OpenRouter, Ollama, custom OpenAI-compatible endpoint), model,
  write-only API key stored as a sensitive value, "Test connection", separate switches for the chat and for the
  check-up / explanations / doctor questions, requests per user per hour and day, maximum answer length and timeout
* Who writes the weekly report: an automation (n8n, as before) or this server with the configured AI (Monday morning,
  user time, no automation needed)
* Access: limit the app to groups (empty = every user); switches for the phone push and the user webhook; defaults for
  the app language (when the Nextcloud language is not supported) and the doctor report language; usage counters
  (users, AI requests in 24 h; counts only, never health data)
* User interface hides the AI buttons, the webhook and the push card when the administrator switched them off
* Ollama and other keyless endpoints work (no Authorization header without a key)
* Packaging now includes `templates/`

## 0.1.5 – 2026-11-20

* Weekly n8n report: goal comparisons are computed in code (`goal_check` in `/api/automation/summary` with verdicts
  met / close / below / above and, for a target weight, over/under target) and put into the prompt as ready-made status
  text in the report language; the raw goals are no longer passed to the model
* The prompt forbids comparing values with goals and mentioning technical names; correlation names and hint texts are
  translated in the workflow (de/it/en) before they reach the model

## 0.1.4 – 2026-11-20
- AI check-up: goal comparisons are now computed in code (`goal_check`: goal, period value, verdict met/close/below).
  The model no longer receives raw goals (such as `sleep_min: 450`), so it cannot compare them wrongly or mention field names.
- Shortcut: Health types use the iOS picker format; only daily types are sent (an empty type stops Find Health Samples).
- Public repository, English docs, screenshots from a synthetic demo dataset.

## 0.1.3 – 2026-11-20

* Daily push from the iPhone via Apple Shortcuts: `POST /api/ingest` with a personal ingest token (`X-HC-Token` or
  Bearer; only its sha256 is stored; create / rotate / revoke in Data → Settings, shown once), public endpoint with brute
  force protection, 60 requests per hour, 3 MB limit, samples at most 30 days old
* Tolerant parser for what Shortcuts produces: flat newline-separated columns, sample lists or `;` lines; localized
  type names and sleep stages (it/de/en), ISO and localized dates, decimal commas and thousands dots, units glued to values
* Raw samples are stored deduplicated (idempotent) and the touched days are re-aggregated with the same aggregator as
  the zip import; days from a zip are only completed, days from the phone are replaced; zip imports still correct
  everything; manual weigh-ins still win; workouts are added unless one starts within 2 minutes
* Signed shortcut "Health Check – Invio" (generated by `shortcuts/build_shortcut.py`, signed with `shortcuts sign
  --mode anyone`), downloadable in the app; step-by-step manual build and the morning automation in the app (it/de/en)
* Data status shows the last automatic push; the "data too old" reminder uses the newest day of both channels

## 0.1.2 – 2026-11-20

* Weight as a first-class metric: card on "Today" (current value, change 7/30/90 days, BMI with WHO category, body fat,
  rate per week, ETA to the target weight, chart with 7-day moving average), in trends, agent, doctor report, infographic
  and weekly n8n report
* Manual weigh-ins ("weight today", optional body fat), stored separately, never overwritten by imports, deletable;
  weigh-in reminder after 7 days when a target weight is set
* Import ignores implausible scale values (≤ 20 kg, > 300 kg, BMI outside 10–80), converts lb/g/st
* Charts: smooth lines with 7-day moving average, personal normal range (mean ± 1 SD) band, anomaly marks, workout
  markers, tap/hover tooltips with exact values, sleep window chart (bedtime → wake-up with stage shares), weekday bars,
  nicer empty states, narrower drawing canvas on phones (verified at 375 px)
* AI functions (aggregates only, rate limited, stored): check-up for 30/90/365 days (good / watch / 3 actions / when
  to see a doctor), "Why?" explanation for each early hint, questions for the doctor in the report language
* Correlations computed in code (Pearson r with n, minimum 20 pairs; weekly workout minutes vs weight change; weekday
  means); the AI only narrates them
* Weekly n8n report: weight section and the computed correlations of the last 90 days
* Deploy script runs the Nextcloud update step right after replacing the app

## 0.1.1 – 2026-11-20

* Own language for the doctor report (`report_lang`, setting next to the app language); language switch IT/DE/EN on the
  report page for printing
* Weekly n8n report: summary, tips and plan in the app language, doctor paragraph in the doctor report language; extra
  files `Arztbericht-YYYY-WW.<lang>.md/.html`; durations always as "h min" (formatted before the prompt, safety net after)
* Calendar titles follow the app language: events whose text changed are rewritten (same UIDs, no duplicates)

## 0.1.0 – 2026-11-19

First version.

* Streaming import of Apple Health exports (Export.zip / Export.xml) with XMLReader, background job every 15 minutes,
  "import now" and upload in the app, archive of the last zip, import log with duration and peak memory
* Daily rows with source preference (watch over phone), sleep stages per wake-up day, workouts with deduplication
* Rings (sleep, recovery, movement) with transparent formulas, early hints against the 28-day baseline, data status with
  reminder after 8 days
* Trends (7/30/90/365 days, all), doctor report (30/90 days, print/PDF), infographic (week/month/year, heatmap, records,
  streaks, consistency, PNG export)
* Agent: goals, adaptive weekly targets, streaks, weekly plan from the AI with evaluation, rule based nudges
* Ask your data (aggregates only, rate limited)
* n8n workflow "Health Check – Wochenbericht" (weekly and after import, HMAC-signed webhook), report files in /Health/Reports
* Personal calendar "Sport & Gesundheit" with one event per workout, optional daily summary events
* Dashboard widget, notifications, PWA (manifest, icons, service worker for static files only), de/en/it
