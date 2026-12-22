#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Synthetic nights, workouts and hourly steps for the Body clock. Nothing in it comes from a real person.

    bin/demo-clock.py [--variant full|trip|few] [--end 2026-12-22] [--zone Europe/Berlin] --zip Export.zip [--push push.json]

--zip is an Apple Health export (sleep stages, some naps, workouts) for the import folder, --push a body for POST /api/ingest with the
hourly steps of the last 28 days. full: 33 weeks, later on weekends, everything 45 minutes later since five weeks; trip: a week that lies
six hours later; few: nine nights.
"""
import argparse
import datetime as dt
import json
import random
import zipfile
from zoneinfo import ZoneInfo

SRC = 'Demo Watch'


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--variant', choices=['full', 'trip', 'few'], default='full')
    ap.add_argument('--end', default=dt.date.today().isoformat())
    ap.add_argument('--zone', default='Europe/Berlin')
    ap.add_argument('--zip', required=True)
    ap.add_argument('--push')
    a = ap.parse_args()
    rnd, zone, end = random.Random(5), ZoneInfo(a.zone), dt.date.fromisoformat(a.end)
    out = ['<?xml version="1.0" encoding="UTF-8"?>\n<!-- Synthetic demo data, not from a real person. -->\n<HealthData locale="en_GB">\n']

    def at(day, minute):
        return dt.datetime(day.year, day.month, day.day, tzinfo=zone) + dt.timedelta(minutes=minute)

    def rec(stage, day, m0, m1):
        f = '%Y-%m-%d %H:%M:%S %z'
        out.append(f' <Record type="HKCategoryTypeIdentifierSleepAnalysis" sourceName="{SRC}" startDate="{at(day, m0).strftime(f)}" endDate="{at(day, m1).strftime(f)}" '
                   f'value="HKCategoryValueSleepAnalysis{stage}"/>\n')

    n = 9 if a.variant == 'few' else 33 * 7
    for back in range(n - 1, -1, -1):
        day = end - dt.timedelta(days=back)  # wake-up day
        if a.variant != 'few' and back and rnd.random() < 0.05:
            continue  # the watch stayed on the charger
        free = day.weekday() >= 5
        bed = 23 * 60 + 2 + rnd.gauss(0, 15) + (78 + rnd.gauss(0, 16) if free else 0)
        length = 442 + rnd.gauss(0, 17) + (34 if free else 0)
        if a.variant == 'full':
            bed += 45 if back < 29 else 0
            bed -= 18 if 95 < back < 160 else 0
        if a.variant == 'trip' and 6 <= back <= 12:
            bed += 360
        t, stop, eve = int(bed), int(bed + length), day - dt.timedelta(days=1)
        while t < stop:
            for stage, mean in (('AsleepCore', 38), ('AsleepDeep', 20), ('AsleepREM', 24), ('Awake', 3)):
                ln = max(2, int(rnd.gauss(mean, mean / 5)))
                if t < stop:
                    rec(stage, eve, t, min(stop, t + ln))
                t += ln
        if free and rnd.random() < 0.3:
            rec('AsleepCore', day, 15 * 60, 15 * 60 + 40)  # a nap: must not stretch the night
        if back % 7 in (1, 4) and a.variant != 'few':
            f, m = '%Y-%m-%d %H:%M:%S %z', 18 * 60 + int(rnd.gauss(0, 20))
            out.append(f' <Workout workoutActivityType="HKWorkoutActivityTypeRunning" duration="42" durationUnit="min" totalDistance="7" totalDistanceUnit="km" '
                       f'sourceName="{SRC}" startDate="{at(day, m).strftime(f)}" endDate="{at(day, m + 42).strftime(f)}"/>\n')
    out.append('</HealthData>\n')
    with zipfile.ZipFile(a.zip, 'w', zipfile.ZIP_DEFLATED) as z:
        z.writestr('apple_health_export/Export.xml', ''.join(out))
    if a.push:
        shape = {7: 420, 8: 980, 9: 310, 10: 260, 11: 280, 12: 640, 13: 720, 14: 300, 15: 330, 16: 480, 17: 1050, 18: 1620, 19: 1180, 20: 520, 21: 260, 22: 120}
        steps = [{'t': at(end - dt.timedelta(days=b), h * 60).isoformat(), 'v': max(5, int(rnd.gauss(v, v / 5)))} for b in range(27, 0, -1) for h, v in shape.items()]
        with open(a.push, 'w', encoding='utf-8') as f:
            json.dump({'v': 1, 'device': {'label': 'Demo phone', 'model': 'Demo', 'os': 'Android', 'app': 'demo'}, 'since': at(end - dt.timedelta(days=27), 0).isoformat(),
                       'until': at(end, 0).isoformat(), 'days': [], 'hourly': {'steps': steps}, 'samples': {}}, f)


if __name__ == '__main__':
    main()
