#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Synthetic daily rows for the Early Warning demo (nothing here comes from a real person).

    bin/demo-warn.py CONTAINER [--user admin] [--days 120] [--end 2026-12-10] [--sick-days 4] [--seed 3]

Writes into a TEST container (SQLite, never production): normal variation around a fictional baseline (resting heart rate, HRV,
SpO2, sleep duration, time in bed, steps), then a simulated "sick episode" in the last --sick-days days (resting heart rate up,
HRV, SpO2, sleep and efficiency down) so Early Warning shows an alert. Existing rows of the user for those days are replaced.
Afterwards mark the user as active so the background job looks at them:  occ user:setting USER healthcheck active 1
"""
import argparse, datetime as dt, json, math, random, subprocess

ap = argparse.ArgumentParser()
ap.add_argument('container'); ap.add_argument('--user', default='admin'); ap.add_argument('--days', type=int, default=120)
ap.add_argument('--end', default=(dt.date.today() - dt.timedelta(days=1)).isoformat()); ap.add_argument('--sick-days', type=int, default=4); ap.add_argument('--seed', type=int, default=3)
a = ap.parse_args()
rnd = random.Random(a.seed)
end = dt.date.fromisoformat(a.end)
rows = []
load = 0.0
for i in range(a.days):
    d = end - dt.timedelta(days=a.days - 1 - i)
    back = a.days - 1 - i
    load = 0.5 * load + math.sqrt(0.75) * rnd.gauss(0, 1)
    sick = back < a.sick_days
    ramp = min(1.0, (a.sick_days - back) / 2.0) if sick else 0.0
    rhr = 56 + 2.0 * (0.5 * load + 0.85 * rnd.gauss(0, 1)) + 7.0 * ramp
    hrv = 52 + 7.0 * (-0.5 * load + 0.85 * rnd.gauss(0, 1)) - 20.0 * ramp
    spo2 = min(0.995, 0.965 + 0.006 * rnd.gauss(0, 1) - 0.014 * ramp)
    sleep = 440 + (25 if d.weekday() >= 5 else 0) + 38 * rnd.gauss(0, 1) - 85 * ramp
    inbed = sleep / min(0.97, max(0.7, 0.92 + 0.025 * rnd.gauss(0, 1) - 0.07 * ramp))
    steps = int(max(1500, 8800 + 2500 * rnd.gauss(0, 1) - 4500 * ramp))
    rows.append(dict(day=d.isoformat(), resting_hr=round(rhr, 1), hrv=round(max(12, hrv), 1), spo2_avg=round(spo2, 4), sleep_total=int(sleep), sleep_inbed=int(inbed), steps=steps))
php = r'''
$f = is_file("/var/www/html/data/nc.db.db") ? "/var/www/html/data/nc.db.db" : "/var/www/html/data/nc.db";
$db = new PDO("sqlite:" . $f);
$rows = json_decode(file_get_contents("php://stdin"), true);
$del = $db->prepare("delete from oc_hc_day where uid=? and day>=? and day<=?");
$del->execute([$argv[1], $rows[0]["day"], end($rows)["day"]]);
$ins = $db->prepare("insert into oc_hc_day (uid, day, resting_hr, hrv, spo2_avg, sleep_total, sleep_inbed, steps, src) values (?,?,?,?,?,?,?,?,?)");
foreach ($rows as $r) { $ins->execute([$argv[1], $r["day"], $r["resting_hr"], $r["hrv"], $r["spo2_avg"], $r["sleep_total"], $r["sleep_inbed"], $r["steps"], "demo"]); }
echo count($rows), " days written\n";
'''
out = subprocess.run(['docker', 'exec', '-i', '-u', 'www-data', a.container, 'php', '-r', php, '--', a.user], input=json.dumps(rows), capture_output=True, text=True)
print(out.stdout.strip() or out.stderr.strip())
