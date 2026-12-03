#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Synthetic Habit Lab tags for the demo dataset (nothing here comes from a real person).

    bin/demo-habits.py CONTAINER [--user admin] [--days 100]

Reads the demo sleep and heart data already imported into a TEST container (SQLite, never production) and logs tags so that
the Habit Lab has something to show: "alcohol" and "late caffeine" are logged more often before short nights, "hard
workout" before higher resting heart rate, "screen late" and "nap" at random (no effect). Most other days get the
"nothing special" marker so the comparison days exist.
"""
import argparse, datetime as dt, json, random, subprocess, sys

ap = argparse.ArgumentParser()
ap.add_argument('container'); ap.add_argument('--user', default='admin'); ap.add_argument('--days', type=int, default=100); ap.add_argument('--seed', type=int, default=5)
a = ap.parse_args()
php = r'''
$db = new PDO("sqlite:/var/www/html/data/nc.db");
$days = $db->query("select day, sleep_total, resting_hr from oc_hc_day where uid='%s' order by day desc limit %d")->fetchAll(PDO::FETCH_ASSOC);
echo json_encode($days);
''' % (a.user, a.days + 2)
out = subprocess.run(['docker', 'exec', '-u', 'www-data', a.container, 'php', '-r', php], capture_output=True, text=True, check=True).stdout
rows = {r['day']: r for r in json.loads(out)}
rnd = random.Random(a.seed)
sleeps = [float(r['sleep_total']) for r in rows.values() if r['sleep_total'] is not None]
med = sorted(sleeps)[len(sleeps) // 2]
rhrs = [float(r['resting_hr']) for r in rows.values() if r['resting_hr'] is not None]
rmed = sorted(rhrs)[len(rhrs) // 2]
ins = []
for day in sorted(rows):
    d = dt.date.fromisoformat(day)
    nxt = rows.get((d + dt.timedelta(days=1)).isoformat())
    if nxt is None:
        continue
    short = nxt['sleep_total'] is not None and float(nxt['sleep_total']) < med - 10
    high_rhr = nxt['resting_hr'] is not None and float(nxt['resting_hr']) > rmed
    tags = []
    if rnd.random() < (0.55 if short else 0.08): tags.append('alcohol')
    if rnd.random() < (0.4 if short else 0.1): tags.append('late_caffeine')
    if rnd.random() < (0.45 if high_rhr else 0.12): tags.append('hard_workout')
    if rnd.random() < 0.25: tags.append('screen_late')
    if rnd.random() < 0.15: tags.append('nap')
    if rnd.random() < 0.18: tags.append('stress')
    if not tags and rnd.random() < 0.85: tags = ['none']
    for t in tags:
        ins.append((day, t))
php = r'''
$db = new PDO("sqlite:/var/www/html/data/nc.db");
$db->exec("delete from oc_hc_habit where uid='%s'");
$st = $db->prepare("insert into oc_hc_habit (uid, day, tag, created_at) values (?,?,?,?)");
foreach (json_decode('%s', true) as $r) { $st->execute([%s, $r[0], $r[1], time()]); }
echo count(json_decode('%s', true));
''' % (a.user, json.dumps(ins), json.dumps(a.user), json.dumps(ins))
print(subprocess.run(['docker', 'exec', '-u', 'www-data', a.container, 'php', '-r', php], capture_output=True, text=True, check=True).stdout, 'tag rows')
