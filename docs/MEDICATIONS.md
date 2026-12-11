# Medications and supplements

A personal log of what you take, when, and whether you took it. It is the most sensitive data in Health Check, so it is private by default and stays on your own Nextcloud server.

**What it is not:** there is no drug database, no interaction warnings and no dosing advice. Health Check never tells you what or how much to take. Questions like that belong with your doctor or pharmacist, and the app says so on the screen.

## What you can do

- **Items**: name, medication or supplement, dose and unit, schedule (every day at one or more times, certain weekdays, or as needed), start and optional end date (for a course), private notes, colour and icon, and an optional stock count with the number of units per dose.
- **Today**: every dose with one tap *Taken*, *Skipped* or *Later* (15 / 30 / 60 / 120 minutes), and *Undo*. Doses that were forgotten show up as *Earlier, not logged* for two days and can be logged late or skipped (up to 3 days back). As-needed items have a *Take now* button and count the doses of the day.
- **Adherence**: an animated ring for the day and for the period, per-item rings, a 30 or 90 day heat map (hatched squares are days with a missed dose) and streaks.
- **Reminders**: Nextcloud notifications, opt-in per item. Optional quiet hours (off by default, 22:00 to 07:00 when switched on); a dose that falls due inside the quiet hours is reminded when they end, up to 8 hours late, never later. Item names are not in the notification text unless you switch that on, because notifications can appear on a locked screen.
- **Refill**: when the stock lasts less than N days (per item, default 7) the app shows a banner with a countdown and the day it runs out, and sends one notification per item and run-out day. *Refilled* sets the stock.
- **Since I started**: for any item, your own resting heart rate, HRV, sleep, deep sleep, blood pressure, weight and steps in the 8 weeks before the start day against up to 16 weeks since, with the statistics of the Habit Lab (median difference, bootstrap interval, permutation test, Benjamini-Hochberg across the measures, the same "clear / likely / unclear" labels). At least 8 days with a value are needed on each side. Illness days from the Habit Lab are left out. It says when other items started within two weeks, and when the values were already moving before the start day. It never rates a direction as better or worse. **It is an observation, not proof that the item did anything**: season, training, stress and other changes move these values too.

## How the numbers are defined

- A dose is *due* from 30 minutes before its time until 3 hours after it; after that it is *missed* if nothing was logged. Times are in your own time zone, also on days when the clock changes (a time that does not exist falls due at the first time after the gap; a time that happens twice, the first time).
- **Adherence = taken / (taken + skipped + missed).** Doses still to come do not count. A skipped dose counts as not taken. As-needed items are not part of adherence.
- History is never invented: adherence counts from the day an item was added or its schedule (times, weekdays) last changed. Changing a schedule only affects the days from today on; doses you logged before stay as they were.
- **Streak**: consecutive days on which every dose was taken. Days without doses neither add nor break it, and the open day does not break it.
- **Refill**: the stock is walked through day by day (weekdays and the end date count); items taken as needed use the average of the last 14 days. It is an estimate based on the doses you log.

## Privacy

- All of it is stored in two tables of your Nextcloud database (`hc_med`, `hc_med_log`), keyed by your user, and every query is limited to your user. You cannot see or change anybody else's items, not even by guessing ids (the API answers 404).
- **Doctor report**: an optional section *Current medications and supplements* (name, dose, schedule, period, adherence of the last 30 days; no notes, no stock). Off by default, switch it on in the Meds tab.
- **Share links** never contain medications. They can be added only when you tick *Medications and supplements* for that link.
- **AI**: medications are not part of any AI task or chat unless an AI is set up by the administrator **and** you switched on *Allow the AI to use this list* (off by default). Even then only names, schedule type and adherence are sent, no doses and no notes, with the instruction not to give advice about them.
- Webhooks, the Home Assistant sensor and the Android sync do not carry this data.
- **Export** (`/api/export`) contains a `medications` block. **Delete all my data** and deleting the Nextcloud user remove the items, the dose log and the related settings.

## Setup notes for administrators

- The reminder job (`OCA\HealthCheck\Cron\MedsReminderJob`, every 5 minutes) is registered by the migration of version 0.9.0. Users without any reminder switched on are skipped without a database query. Nextcloud's cron or AJAX background jobs both work.
- Notifications use the existing Health Check notifier set; texts are available in English, German, Italian and Spanish.

## Known limits

- The reminder check runs every 5 minutes, so a reminder can come up to 5 minutes after the time.
- Two items taken together are two lines; there is no "combo" item.
- The stock is a plain counter: it does not know about tablets you split or doses you took without logging them.
