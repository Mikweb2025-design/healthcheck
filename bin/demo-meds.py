#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Synthetic medications, supplements and dose history for the demo (nothing here comes from a real person).

    bin/demo-meds.py CONTAINER [--user admin] [--days 150] [--tz Europe/Berlin] [--seed 11] [--keep-days]

Writes into a TEST container (SQLite, never production):
  * daily health rows (resting heart rate, HRV, sleep, blood pressure, weight, steps) for the last --days days, with a small and
    fictional shift after the start day of the "Magnesium" supplement so "Since I started" has something to compare;
  * four items: Magnesium (evening, supplement, started 70 days ago), Ramipril (morning and evening, almost always taken),
    Vitamin D3 (weekdays, stock nearly used up so the refill countdown shows) and Ibuprofen (as needed);
  * a dose log for the past days with realistic gaps (about 85 percent taken, some skipped, some forgotten), and today's doses up to
    now marked as taken.
Existing rows of the user in these tables are replaced. Afterwards the reminder job can be run with
    occ background-job:execute ID    (see docs/MEDICATIONS.md)
"""
import argparse, datetime as dt, json, random, subprocess, zoneinfo

ap = argparse.ArgumentParser()
ap.add_argument('container'); ap.add_argument('--user', default='admin'); ap.add_argument('--days', type=int, default=150)
ap.add_argument('--tz', default='Europe/Berlin'); ap.add_argument('--seed', type=int, default=11); ap.add_argument('--keep-days', action='store_true')
a = ap.parse_args()
rnd = random.Random(a.seed)
tz = zoneinfo.ZoneInfo(a.tz)
now = dt.datetime.now(tz)
today = now.date()
START = today - dt.timedelta(days=70)

# ---- daily rows
rows = []
if not a.keep_days:
    for i in range(a.days, 0, -1):
        d = today - dt.timedelta(days=i)
        after = d >= START
        k = (d - START).days
        ramp = min(1.0, max(0.0, k / 21.0)) if after else 0.0
        trend = 0.012 * (a.days - i)
        rhr = 62.0 - 3.2 * ramp + rnd.gauss(0, 1.3) - trend * 0.3
        hrv = 44.0 + 5.5 * ramp + rnd.gauss(0, 4.0)
        sleep = 418 + 14 * ramp + (22 if d.weekday() >= 5 else 0) + rnd.gauss(0, 28)
        deep = max(25, 62 + 6 * ramp + rnd.gauss(0, 9))
        steps = int(max(1500, 8300 + rnd.gauss(0, 2300)))
        weight = 78.4 - 0.004 * (a.days - i) + rnd.gauss(0, 0.35)
        row = dict(day=d.isoformat(), resting_hr=round(rhr, 1), hrv=round(max(15, hrv), 1), sleep_total=int(sleep), sleep_deep=int(deep), steps=steps, weight=round(weight, 1))
        if rnd.random() < 0.55:
            row['bp_sys'] = int(128 - 2.5 * ramp + rnd.gauss(0, 4)); row['bp_dia'] = int(82 - 1.5 * ramp + rnd.gauss(0, 3))
        rows.append(row)

# ---- items: (key, fields)
def item(name, kind, dose, unit, sched, times, wd, start, stock, per, refill, remind, color, icon, notes=None):
    return dict(name=name, kind=kind, dose=dose, unit=unit, sched=sched, times=times, weekdays=wd, start_day=start.isoformat(), sched_from=start.isoformat(), notes=notes,
                color=color, icon=icon, stock=stock, per_dose=per, refill_days=refill, remind=1 if remind else 0, refill_alert=1)
items = [
    item('Magnesium', 'supp', 300, 'mg', 'daily', ['21:30'], [], START, 38, 1, 7, True, '#7c6cf2', 'moon'),
    item('Ramipril', 'med', 5, 'mg', 'daily', ['07:30', '19:30'], [], today - dt.timedelta(days=120), 90, 1, 10, True, '#e5484d', 'pill', 'Synthetic demo item'),
    item('Vitamin D3', 'supp', 20, 'mcg', 'weekdays', ['08:00'], [1, 2, 3, 4, 5], today - dt.timedelta(days=100), 9, 1, 14, False, '#f2994a', 'sun'),
    item('Ibuprofen', 'med', 400, 'mg', 'prn', [], [], today - dt.timedelta(days=110), 12, 1, 7, False, '#14b8a6', 'capsule'),
]
logs = []
def at(d, hm, extra_min=0):
    h, m = map(int, hm.split(':'))
    return int((dt.datetime(d.year, d.month, d.day, h, m, tzinfo=tz) + dt.timedelta(minutes=extra_min)).timestamp())
quality = {0: 0.90, 1: 0.97, 2: 0.80}
for idx, it in enumerate(items):
    if it['sched'] == 'prn':
        for i in range(60, 0, -1):
            d = today - dt.timedelta(days=i)
            if rnd.random() < 0.10:
                logs.append((idx, d.isoformat(), 'x1', 'taken', at(d, '14:00', rnd.randint(0, 240)), None))
        continue
    start = dt.date.fromisoformat(it['start_day'])
    for i in range(0, 100):
        d = today - dt.timedelta(days=i)
        if d < start or (it['sched'] == 'weekdays' and d.isoweekday() not in it['weekdays']):
            continue
        for slot in it['times']:
            due = at(d, slot)
            if due > int(now.timestamp()):
                continue
            r = rnd.random()
            q = quality[idx]
            if i == 0:
                status = 'taken' if due < int(now.timestamp()) - 25 * 60 else None   # something may be due right now
            elif r < q:
                status = 'taken'
            elif r < q + (1 - q) * 0.35:
                status = 'skipped'
            else:
                status = None                                                    # forgotten, shows as missed
            if status:
                logs.append((idx, d.isoformat(), slot, status, due + rnd.randint(0, 40) * 60 if status == 'taken' else due, None))
php = r'''
$f = is_file("/var/www/html/data/nc.db.db") ? "/var/www/html/data/nc.db.db" : "/var/www/html/data/nc.db";
$db = new PDO("sqlite:" . $f);
$in = json_decode(file_get_contents("php://stdin"), true);
$uid = $argv[1];
if ($in["rows"]) {
  $del = $db->prepare("delete from oc_hc_day where uid=? and day>=? and day<=?");
  $del->execute([$uid, $in["rows"][0]["day"], end($in["rows"])["day"]]);
  $ins = $db->prepare("insert into oc_hc_day (uid, day, resting_hr, hrv, sleep_total, sleep_deep, steps, weight, bp_sys, bp_dia, src) values (?,?,?,?,?,?,?,?,?,?,?)");
  foreach ($in["rows"] as $r) { $ins->execute([$uid, $r["day"], $r["resting_hr"], $r["hrv"], $r["sleep_total"], $r["sleep_deep"], $r["steps"], $r["weight"], $r["bp_sys"] ?? null, $r["bp_dia"] ?? null, "demo"]); }
}
$db->prepare("delete from oc_hc_med where uid=?")->execute([$uid]);
$db->prepare("delete from oc_hc_med_log where uid=?")->execute([$uid]);
$st = $db->prepare("insert into oc_hc_med (uid,name,kind,dose,unit,sched,times,weekdays,start_day,end_day,sched_from,notes,color,icon,stock,per_dose,refill_days,remind,refill_alert,created_at,updated_at) values (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
$ids = [];
foreach ($in["items"] as $i => $m) {
  $st->execute([$uid, $m["name"], $m["kind"], $m["dose"], $m["unit"], $m["sched"], implode(",", $m["times"]), implode(",", $m["weekdays"]), $m["start_day"], null, $m["sched_from"], $m["notes"], $m["color"], $m["icon"], $m["stock"], $m["per_dose"], $m["refill_days"], $m["remind"], $m["refill_alert"], time(), time()]);
  $ids[$i] = (int)$db->lastInsertId();
}
$ls = $db->prepare("insert into oc_hc_med_log (uid, med_id, day, slot, status, at, snooze_until) values (?,?,?,?,?,?,?)");
foreach ($in["logs"] as $l) { $ls->execute([$uid, $ids[$l[0]], $l[1], $l[2], $l[3], $l[4], $l[5]]); }
echo count($in["rows"]), " days, ", count($in["items"]), " items, ", count($in["logs"]), " log rows\n";
'''
payload = json.dumps(dict(rows=rows, items=items, logs=logs))
out = subprocess.run(['docker', 'exec', '-i', '-u', 'www-data', a.container, 'php', '-r', php, '--', a.user], input=payload, capture_output=True, text=True)
print(out.stdout.strip() or out.stderr.strip())
