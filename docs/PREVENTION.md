# Check-ups & vaccinations (`#prevent`)

A private planner for vaccinations and preventive check-ups: what is up to date, what is due soon, what is overdue. Optional reminder as a Nextcloud notification, printable vaccination record. German name: "Vorsorge & Impfpass".

![Light](screenshots/prevent-light.png)

## What it does

- **Entries**: a vaccination or a check-up, either from a preset or free text (max. 60 characters), a history of dates (each with an optional note of up to 120 characters; the newest counts), an interval in months (0 = one-time, no due date), an optional fixed next appointment and a note. Limits: 80 entries, 40 dates per entry.
- **Presets** (typical intervals, labelled in en/de/it/es): tetanus/diphtheria/pertussis, TBE, flu, COVID-19, MMR, hepatitis A/B, HPV, pneumococcal, shingles, travel vaccination; general check-up, dentist, skin screening, eye exam, colorectal screening, gynaecology, urology.
- **Status**: `never` (not done yet), `ok`, `soon` (due within 60 days), `overdue`, `done` (one-time, finished). Due date = last date + interval (calendar-safe: 31 January + 1 month = end of February). An appointment wins while it lies after the last done date. "Up to date" share = (ok + soon + done) / all entries. The list is sorted by urgency; status is always shown as text plus a symbol, never by colour alone.
- **Views**: own view `#prevent` (progress ring, timeline, add, settings), a card on *Today* that only appears when something is overdue or due soon, and a card in the *More* tab.
- **Vaccination record**: print preview (A4) with only vaccinations that have dates, title without a name, and the print date.
- **Reminders** (off by default): one notification per entry and due episode, lead time 0/14/30/60 days, daytime only (08-20 in the user's time zone). The notification only says how many entries, never which ones. Marker per entry and due date prevents repeats.

## API

All routes are user-scoped (the user always comes from the session):

| Method | Path | |
|---|---|---|
| GET | `/api/prevent` | state: entries with status, summary, presets, settings |
| POST | `/api/prevent` | create (`preset` or `kind` + `name`, optional `interval`, `next`, `note`, `done[]`) |
| PUT | `/api/prevent/{id}` | change fields |
| DELETE | `/api/prevent/{id}` | delete entry |
| POST | `/api/prevent/{id}/done` | add a date (`date` default today, `note`) |
| DELETE | `/api/prevent/{id}/done/{date}` | remove a date |
| PUT | `/api/prevent/settings` | `remind`, `lead` |

## Privacy

- Stored as JSON in user values (`prevent_data`, `prevent_remind`, `prevent_lead`, `prevent_sent`); no database table.
- Never sent to the AI assistant, chat, webhooks, Home Assistant, n8n, automation endpoints, calendar or share links.
- Part of the personal JSON export (`prevention`), removed by "Delete all data" and when the account is deleted.

## Limits

This is a personal planner, **not a medical device and not a recommendation**. Intervals are typical values; national recommendations differ (and depend on age, health and risk) - ask your doctor. There is no age-based personalisation.

## Tests

`php tests/run.php` (`tests/Domain/PreventionTest.php`), `node tests/frontend/prevent.test.js`, and the browser check `php bin/demo-prevent.php && python3 -I tests/frontend/tools/prevent_check.py` (synthetic data, fixed date 2026-12-17; writes `docs/screenshots/prevent-*.png`).
