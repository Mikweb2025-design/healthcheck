# Visit brief (Arzttermin-Brief)

One page for the next doctor's appointment. The doctor report is a data dump over 30 or 90 days; the visit brief is the opposite: it picks, from all parts of the app, the few things worth saying **since the last visit**, most important first, in plain sentences with numbers. It adds a list of your own questions and notes for after the visit, and prints as a clean A4 page.

It never diagnoses. Every sentence says what stood out in your own data and nothing more. If nothing stood out, it says so ("Since 2026-11-01, nothing stood out. Checked: 5 sources, 47 days.") and does not invent findings. If the chosen sources do not hold enough data yet, it says that instead.

Names: Visit brief, Arzttermin-Brief, Scheda per la visita, Ficha para la consulta. View `#brief` (More tab card; on Today a card appears when the next appointment is within 14 days).

## Period

From the saved date of the last visit up to today. No date saved: the last 90 days. Periods are limited to three years. The quick choices 30, 90 and 180 days change only the current view (`?since=`); changing the date field saves it as the last visit.

## Sources and priorities

Each source has a switch (stored). A switched-off source is not even loaded. Findings are sorted by priority (higher first), then source order, then id, so the same data always gives the same page. At most 12 are shown; the rest are only counted ("10 more findings are not shown here").

| Source | Finding (kind) | Priority | Needs |
| --- | --- | --- | --- |
| Blood work | value outside the reference range (`lab_high`, `lab_low`, with `_prev` when an earlier value exists) | 80 (64 when only slightly outside) | latest result in the period |
| Early Warning | radar episode in the period (`warn_episode`) | 75 | an episode in the period |
| Body map | strong complaints: average 7 of 10 or more (`body_strong`) | 70 | complaint days in the period |
| Body map | ongoing complaints (`body_ongoing`) | 66 | still present, enough days |
| Prevention | overdue / never recorded / due soon (`prev_overdue`, `prev_never`, `prev_soon`) | 68 / 58 / 52 | list passed in (see below) |
| Blood pressure | average in the Hypertension grade 1+ range (`bp_high`) | 66 | at least 3 readings |
| Blood glucose | high / low / often elevated readings (`glucose_high`, `glucose_low`, `glucose_elevated`) | 66 / 64 / 50 | at least 3 readings |
| Blood pressure | peaks of 160/100 or more (`bp_peak`) | 62 | at least 3 readings |
| Medications | supply used up / running low (`med_empty`, `med_refill`) | 62 / 54 | stock tracked |
| Medications | started in the period (`med_start`) | 60 | start date in the period |
| Medications | taken less than 80 % of planned doses (`med_adherence`) | 58 | at least 10 decided doses |
| Blood pressure | low readings (`bp_low`) | 56 | at least 3 readings |
| Weight | change of 2 kg or 3 % or more (`weight_up`, `weight_down`) | 55 | at least 3 weigh-ins |
| Medications | ended in the period (`med_end`) | 52 | end date in the period |
| Blood pressure | average in the high-normal range (`bp_elevated`) | 50 | at least 3 readings |
| Resting heart rate | 3 bpm or more higher / lower than your own normal (`rhr_up`, `rhr_down`) | 50 / 36 | 7 days in the period, 20 in the 3 months before |
| Sleep | 30 minutes or more shorter / longer (`sleep_down`, `sleep_up`) | 48 / 34 | as above |
| Blood work | moved by 20 % or more but still in range (`lab_move`) / back in range (`lab_back`) | 46 / 40 | an earlier value |
| Body map | pattern from the trigger detective (`body_trigger_any`, `body_trigger_one`) | 45 | the detective has enough days |
| Steps | 25 % or more fewer / more steps (`steps_down`, `steps_up`) | 44 / 30 | as for the heart rate |
| Body age | estimate changed by 1 year or more (`bodyage_up`, `bodyage_down`) | 34 / 22 | estimate at both ends of the period |

No finding is made from fewer data points than the module itself needs (the minimums in the last column; the numbers are constants in `lib/Domain/VisitBrief.php`).

The server sends each finding as `{id, source, kind, priority, title, text, params, link}` where `title` and `text` are translation **keys** (`brief.f.<kind>.t`, `brief.f.<kind>.x`) and `params` are raw values. The browser formats numbers, dates and labels and does the translation (en, de, it, es), exactly like the Early Warning texts.

## Questions and notes

Up to 20 questions of at most 160 characters, each with an "asked" tick; the reason for the visit (80 characters) and the notes after the visit (1000 characters). All plain text (tags, control and invisible characters removed). Which findings go on the printout is a tick in the page only; nothing about it is stored.

## Printout

"Print / save as PDF" opens an A4 preview: title, period, reason, appointment, the ticked findings, the questions not asked yet, and the line "Made automatically from my own measurements and entries. It is not a diagnosis." The notes are not printed. Use the browser's print dialog to print or save as PDF.

## Endpoints

`GET /api/brief[?since=YYYY-MM-DD][&brief=0]`, `PUT /api/brief` (`lastVisit`, `nextVisit`, `reason`, `sources`), `POST /api/brief/questions`, `PUT /api/brief/questions/{idx}` (`text`, `asked`), `DELETE /api/brief/questions/{idx}`, `PUT /api/brief/notes`. Logged-in user only; validation errors return 400 with the field name, the 21st question returns 429 `limit`.

## Privacy

* The stored settings, questions and notes are one JSON user value (`brief`). No database migration.
* They are part of the personal JSON export (`visit_brief`) and are removed by "Delete all data" and when the account is deleted.
* The brief is computed when the page is opened and is never stored.
* Nothing of this goes to the AI assistant, chat, webhooks, Home Assistant, n8n, the automation endpoints, share links or calendars. A test checks that only the five brief files and the export/delete code mention it.
* Medications and the body map are private: each source has a switch, and nothing is printed unless it is ticked.
* The page keeps nothing in the browser (no local storage).

## Prevention input

`VisitBrief::build()` accepts `prevention`: a list of `{name, status: overdue|soon|never, due: ?string}` (`due` is a `YYYY-MM-DD` date or null). `BriefService` passes an empty list until the prevention module feeds it, so the source shows "no data". Findings link to `#prevent`.

## Limits

* It is a reading aid made from your own entries and measurements, not a medical device and not a diagnosis. Home measurements can differ from the doctor's.
* Reference ranges and categories are the general ones of the app; they are not individual targets.
* Only data in the app can show up. Whatever you did not record cannot be mentioned.
* Only the 12 most important findings are listed; the rest is counted.
