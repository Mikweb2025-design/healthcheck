# Body clock (Innere Uhr / Orologio interno / Reloj interno)

Your own 24-hour rhythm on one dial, from the stored start and end of every night. Descriptive only: no diagnosis, no advice.

Entry points: a link card on **Today** and in the **More** tab, a button in the **Sleep Coach**, and the view `#clock`.
API: `GET /api/clock` (keys and numbers; the browser words it in en/de/it/es). Read only, always the data of the logged-in user.

## Which data carries a time of day

| Data | Stored with a time | Used for |
|---|---|---|
| Nights (every import path) | start, end and stage segments | arcs, middle of sleep, everything about sleep |
| Workouts (every import path) | start and end | activity ring when there are no hourly steps |
| Steps from the Android sync or the daily push | hourly or shorter samples | activity ring |
| Steps from a file import (Apple export, Health Connect zip, CSV) | only the daily total | not used: the hour is unknown |

## Rules

- **Night:** the longest sleep block of a daily row. Segments more than two hours apart are separate blocks, so an afternoon nap does not
  stretch the night. 3 to 18 hours, one night per wake-up day. Rows without stored segments count only when their window cannot hide a nap.
- **Window:** 28 days with at least **14 nights**. The slider moves it week by week, up to 26 steps.
- **Averages** are circular means, the spread is the circular standard deviation. When it is larger than about 4.5 hours no usual time is shown.
- **Free days** are nights that end on a Saturday or Sunday. **Social jet lag** = middle of sleep on free days minus work days, from 5 work nights
  and 3 free nights on.
- **Shift** against the four weeks before: named from 20 minutes on and only beyond twice its standard error.
- **Nights in a row far off:** three or more nights at least three hours to the same side of the window's median are named and drawn dashed. They
  are left out of the averages when they are at most a third of the window and 14 other nights remain.
- **Most active:** the three neighbouring hours with the most steps (28 days, at least 7 days with hourly samples, per hour the source with
  the most), or with the most workouts (12 weeks, at least 5).
- **Finding:** the first that applies: shift of 30 minutes or more, social jet lag of 45 minutes or more, smaller clear shift, clear change of the
  spread, steady.

## Time zones

Times are clock times in the time zone of the Nextcloud account, with the offset valid at that moment (summer time is right for every night). The
time zone the phone was in is not stored, so nights on a trip appear shifted; the view says so. A clock change inside the compared weeks is named.

The Sleep Coach uses the whole recorded window of a day; on days with a nap its numbers can differ from the ones here.

## Tests

`php tests/run.php BodyClock`, `node tests/frontend/clock.test.js`. Synthetic data: `bin/demo-clock.py`.
