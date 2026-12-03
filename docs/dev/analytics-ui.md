# Analytics widgets: HCMoon, HCImpact, HCLoad

Vanilla JS, no build step, no dependencies. Each file is an IIFE that sets `window.HCMoon` / `window.HCImpact` / `window.HCLoad`
and also `module.exports` (pure helpers under `._pure` for node tests). Styles: `css/hc-lab.css`, everything scoped to `.hc-lab` / `.hc-lab-*`.

```html
<link rel="stylesheet" href=".../css/hc-lab.css">
<script src=".../js/hc-moon.js"></script> <script src=".../js/hc-impact.js"></script> <script src=".../js/hc-load.js"></script>
```

## Mounting (all three the same)

```js
var w = HCMoon.mount(containerEl, { t: HC.i18n.t, locale: 'de' });   // -> { set(data), destroy() }
w.set(data);        // (re)renders; call again whenever the data changes, set(null) shows the empty state
w.destroy();        // removes DOM, listeners, observers and animation frames
```

Common options: `t(key, params)` (required in practice: returns the translated text, `{name}` placeholders; if it returns the key itself a readable fallback is used where documented),
`locale` (BCP 47 for number/date formatting, default browser), `reducedMotion` (boolean override; default reads `prefers-reduced-motion`).
Widget specific: HCMoon `fmtDuration(min)`; HCImpact `tagLabel(tag)`, `onSelect(tag, ctx)`, `maxRows` (default 8); HCLoad `fmtDate(iso, long)`, `today` ("YYYY-MM-DD", default = last series day).

Theme: dark mode follows `prefers-color-scheme`; force with class `hc-lab-dark` / `hc-lab-light` on the widget or any ancestor, or `:root[data-theme="dark"]`.
Colours are CSS variables on `.hc-lab` (`--lab-better`, `--lab-worse`, `--lab-fit`, ...) and fall back to the app variables `--fg --mu --line --card`.
Widgets are container-query responsive (tested 390 px to 980 px, no horizontal overflow).

## HCMoon: sleep dial

```js
{ needMin: 450,                       // recommended sleep need, minutes
  debtMin: 80,                        // >0 debt, 0 none, <0 surplus
  debtHistory: [{ date: '2026-11-20', debtMin: 250 }, ...],   // last 14 days, oldest first (more are cut to the last 14)
  bedtimeWindow: { from: 1360, to: 1400 },   // recommended bedtime window; moon travels to its midpoint
  windDown: 1305,                     // when to start winding down
  usualMidpoint: 195,                 // usual mid-sleep (marker)
  lastNight: { start: '2026-12-02T23:48:00+01:00', end: '2026-12-03T06:35:00+01:00', durationMin: 407 },
  chronotype: { key: 'intermediate', midSleepFree: 245 },  // key: early | intermediate | late (any other key is shown prettified)
  socialJetlagMin: 52,  regularitySdMin: 38 }
```
Time fields accept: minutes since local midnight (number, wraps modulo 1440), `"HH:MM"`, or an ISO date-time. For ISO the wall-clock part as written is used (no timezone conversion),
so send the user's local time. Windows may cross midnight (`from: 1380, to: 60`). All fields are optional; missing parts are simply not drawn. Dial: 00:00 at the top, clockwise, noon at the bottom.
Social jet lag levels: <30 low, <60 moderate, >=60 high (chip colour plus icon). Pay-down = share of the peak debt of the last 14 days that is paid back.

## HCImpact: habit lab impact map

`set(findings, extra?)`, `findings` = Habit Lab output:
`{ tag, outcome, nTag, nOther, delta, deltaPct, ci: [lo, hi], p, q, strength: 'clear'|'likely'|'unclear', direction: 'better'|'worse'|'neutral' }`.
`outcome` is one of `sleep, deep, hrv, rhr, steps, energy` (aliases like `resting_hr`, `deep_sleep`, `sleep_duration` are accepted; unknown outcomes get an extra column).
`direction` is already polarity aware (lower resting HR = better): the widget never re-derives it. Bubble size = |deltaPct| (square-root scale, full size at 25 %),
colour blue/orange (colour-blind safe) plus icon (check / cross), fill = confidence (solid clear, light likely, hatched dashed unclear, no icon). Rows sorted by weighted evidence.
Click or Enter on a tag opens the detail panel (CI bars per outcome). `onSelect(tag, { findings, setSeries(outcome, points) })` is called when a tag opens; `points = [{ date, value, tagged }]`
draws the before/after strip chart (also via `set(findings, { series: { tag: { outcome: points } } })`).

## HCLoad: readiness, fitness-fatigue-form, ACWR, weekly load

```js
{ readiness: { score: 78, suggestion: 'train'|'easy'|'rest', drivers: [{ key: 'hrv', delta: 9 }, ...] },   // top 3 by |delta| shown
  series: [{ date: '2026-12-03', load: 72, fitness: 66.8, fatigue: 74.1, form: -7.3 }, ...],               // daily, any order, form optional (= fitness - fatigue)
  acwr: { value: 1.12, band: 'low'|'safe'|'caution'|'high' },      // band optional; bands: <0.8 low, 0.8-1.3 safe, 1.3-1.5 caution, >1.5 high
  weekly: [{ week: '2026-11-30', load: 520 }, ...],                // last 12 shown
  confidence: 0.72 }                                              // 0..1 or 'low'|'medium'|'high' (<0.4 low, <0.7 medium)
```
Readiness bands: <40 low, <60 moderate, <80 good, else peak. Form states in the tooltip: >5 fresh, <-10 tired. Chart: 30/60/90 day buttons, draggable brush (move, resize by the edges, click the track;
arrow keys on the brush), hover/touch crosshair, arrow keys / Home / End on the chart read single days (announced via aria-live).

## Accessibility

Dial, charts and gauges are `role="img"` with text labels; HCMoon adds a visually hidden list with the same facts; HCImpact is a real `role="table"` with one button per cell
(aria-label = the full tooltip sentence, tooltip also on focus, Escape closes); tag rows are buttons with `aria-expanded`. Direction/confidence never rely on colour alone (icons, hatching, dashes, text).
Touch targets >= 36 px. `prefers-reduced-motion`: no animation, final state rendered at once, stars static. Only transform/opacity/stroke-dashoffset are animated; the chart tween redraws three paths per frame.

## CSS classes

`.hc-lab` (root), `.hc-lab-moon|impact|load` (widget hosts), `.hc-lab-card`, `.hc-lab-chip`, `.hc-lab-legend`, `.hc-lab-tip`, `.hc-lab-matrix .hc-lab-mrow .hc-lab-mcell .hc-lab-cellbtn .hc-lab-bubble`,
`.hc-lab-b-{better,worse,neutral}` / `.hc-lab-s-{clear,likely,unclear}`, `.hc-lab-seg`, `.hc-lab-fffsvg`, `.hc-lab-brush`, `.hc-lab-gz-*`, `.hc-lab-in` (entrance state), `.hc-lab-sr` (screen reader only), `.hc-lab-empty`.

## Translation keys (English texts; add de/it to hc-i18n.js)

Placeholders in `{braces}`. `moon_chrono_*`, `load_sugg_*`, `load_drv_*`, `imp_ol_*` are families: unknown suffixes fall back to a prettified key, so adding a new chronotype or driver does not break the UI.

HCMoon:
`moon_title` Sleep dial | `moon_empty_title` No sleep data yet | `moon_empty_text` Wear your watch tonight and the dial fills itself. | `moon_debt` Sleep debt | `moon_surplus` Sleep surplus | `moon_no_debt` No sleep debt |
`moon_paydown` {pct} % paid down in {days} days | `moon_paydown_up` Debt grew over {days} days | `moon_bedtime` Bedtime window | `moon_winddown` Wind down | `moon_usual` Usual midpoint | `moon_last` Last night | `moon_tonight` Tonight |
`moon_chrono_early` Early bird | `moon_chrono_intermediate` In between | `moon_chrono_late` Night owl | `moon_midfree` Mid-sleep on free days {time} | `moon_sjl` Social jet lag | `moon_sjl_low` low | `moon_sjl_mid` moderate | `moon_sjl_high` high | `moon_reg` Regularity |
`moon_sr_window` Recommended bedtime between {from} and {to} | `moon_sr_winddown` Start winding down at {time} | `moon_sr_usual` Your usual sleep midpoint is {time} | `moon_sr_last` Last night you slept {from} to {to}, {dur}

HCImpact:
`imp_title` What moves my numbers | `imp_o_sleep` Sleep | `imp_o_deep` Deep | `imp_o_hrv` HRV | `imp_o_rhr` RHR | `imp_o_steps` Steps | `imp_o_energy` Energy (short column names) |
`imp_ol_sleep` sleep duration | `imp_ol_deep` deep sleep | `imp_ol_hrv` HRV | `imp_ol_rhr` resting heart rate | `imp_ol_steps` steps | `imp_ol_energy` energy (long, used in sentences) |
`imp_dir_better` Better: {delta} {pct} | `imp_dir_worse` Worse: {delta} {pct} | `imp_dir_neutral` No clear change: {delta} {pct} |
`imp_conf_clear` Clear signal | `imp_conf_likely` Likely, not certain | `imp_conf_unclear` Unclear, too noisy to tell | `imp_tip_title` {tag} and {outcome} | `imp_tip_days` {nTag} days with vs {nOther} days without |
`imp_tip_ci` Plausible range {lo} to {hi} | `imp_tip_obs` Observational, not causal. | `imp_legend_better` Better | `imp_legend_worse` Worse | `imp_legend_unclear` Hatched = unclear | `imp_legend_size` Bigger = larger effect |
`imp_empty_title` Not enough days yet | `imp_empty_text` Tag a few days (coffee late, alcohol, long walk) and the lab shows what really moves your numbers. | `imp_more` Show all {n} habits | `imp_less` Show fewer |
`imp_expand_aria` Show details for {tag} | `imp_n` {n} days | `imp_strip_title` Days with and without {tag} | `imp_strip_with` with | `imp_strip_without` without

HCLoad:
`load_readiness` Readiness | `load_band_low` Low | `load_band_moderate` Moderate | `load_band_good` Good | `load_band_peak` Peak | `load_sugg_train` Good day to train | `load_sugg_easy` Keep it easy | `load_sugg_rest` Rest day |
`load_drv_hrv` HRV | `load_drv_rhr` Resting HR | `load_drv_sleep` Sleep | `load_drv_load` Recent load | `load_drv_aria` {label} {delta} | `load_fff` Fitness, fatigue and form | `load_fitness` Fitness | `load_fatigue` Fatigue | `load_form` Form | `load_load` Load | `load_today` Today |
`load_days` {n} d | `load_range_group` Visible period | `load_range_aria` Show the last {n} days | `load_brush_aria` Visible window, use arrow keys to move | `load_brush_hint` Drag the frame to move, drag its edges to zoom. | `load_chart_kb` Use left and right arrow keys to read single days. |
`load_form_fresh` fresh | `load_form_tired` tired | `load_form_neutral` neutral | `load_acwr` Load balance (ACWR) | `load_acwr_low` Below usual | `load_acwr_safe` Safe zone | `load_acwr_caution` Caution | `load_acwr_high` High |
`load_weekly` Weekly load | `load_conf` Confidence | `load_conf_low` low | `load_conf_medium` medium | `load_conf_high` high | `load_note` Estimates from your watch data, not medical advice. | `load_empty_title` Not enough training data | `load_empty_text` After a couple of weeks of workouts the load chart appears.

The harness (`tests/frontend/harness-lab.html`) contains the complete English dictionary as a working reference.

## Tests and harness

* Pure functions: `node tests/frontend/analytics-widgets.test.js` (not discovered by `tests/frontend/run.js`; add it to `bin/pack.sh` / the test step). Existing suite: `node tests/frontend/run.js`.
* Visual: open `tests/frontend/harness-lab.html` (file:// works). `?theme=dark|light`, `?rm=1`, `?empty=1`. Screenshots live in `docs/dev/shots/` (do not ship).
* The existing security test in `run.js` scans every `js/*.js`: the widgets use no innerHTML/eval, text goes through `textContent`.
