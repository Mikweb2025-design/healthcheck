# Constellations

Which kinds of days you live. Open it from *Today* or *Data* (`#constellations`). A way to sort days that already happened: no
cause, no judgement and never a diagnosis.

## How it is computed

- Input: daily sleep duration, resting heart rate, HRV and steps of up to three years. Today is left out. A value takes part when it
  is there on at least 60 % of the days; at least two values are needed. A star is a day that has all of them (nothing is filled in),
  and at least 45 such days are needed.
- Each value is read against your own median and spread (1.4826 times the median absolute deviation, with a floor per value,
  clipped at 3).
- k-means with a seeded start (the same days always give the same sky) for two to five groups. A group needs at least 6 % of the days.
  The number with the best mean silhouette wins; two groups only when nothing finer holds or when they are far better.
  A silhouette of 0.33 or more is worded as "clearly apart", anything below as "blend into each other".
- Names: up to two values whose group centre lies at least 0.45 spreads from your middle.
- Map: the plane that keeps the group centres apart best. It favours the separation, so read the sentence about how far apart they are.
- "The day after" needs 5 pairs of neighbouring days; a weekday, tag or workout share is named only when it clearly differs.

Limits: groups are a summary, not states of the body; with a new value or a lot of new days the groups and their names can change.
Computed on your server on request, not stored, never sent to an AI, not part of share links.
