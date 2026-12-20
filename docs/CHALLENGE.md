# Personal challenge

Pick one daily metric and a target for 7, 14 or 30 days (for example 8,000 steps or 7 h 30 of sleep).
The app evaluates the challenge live from your own daily rows: days reached, current and best streak,
today's value and the days left. A finished challenge shows its final result and can be replaced by a new one.

- Pure computation in `lib/Domain/Challenge.php`, evaluated on request from the daily rows; the challenge
  itself (metric, target, days, start) is one small JSON user value.
- Suggested targets come from the median of your last 28 days, rounded up to the next 500 steps or 5 minutes.
- Local only: nothing is sent to an AI, no notification, no judgement — reaching or not reaching a target
  is not a medical statement and never changes any other part of the app.
- API: `GET /api/challenge`, `POST /api/challenge` (`metric`, `target`, `days`), `DELETE /api/challenge`.
- Shown as a card on Today and under More; texts in de/en/it/es.
