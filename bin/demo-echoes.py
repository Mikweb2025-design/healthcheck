#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Synthetic daily values for Echoes: 800 days with a handful of similar "heavy weeks". Nothing in it comes from a real person.

    bin/demo-echoes.py [--end 2026-12-22] [--days 800] --zip Export.zip [--rows rows.json]

--zip is an Apple Health export (resting heart rate, HRV, SpO2, steps, sleep) for the import folder; --rows writes the same values as
day rows (used to make tests/frontend/echo-demo.json). The last week is heavy: resting heart rate and short nights up, HRV down.
Earlier stretches of the same shape, each a bit different, fade out over the following days at their own pace.
"""
import argparse
import datetime as dt
import json
import random
import zipfile
from zoneinfo import ZoneInfo

SRC = 'Demo Watch'
RISE = [0.35, 0.6, 0.85, 1.0, 1.0, 0.95, 0.9]


def series(end, days):
    rnd = random.Random(11)
    strain = [0.0] * days  # index = days before $end
    # (days before end the heavy week ended, strength, how fast it fades afterwards)
    for at, k, fade in [(0, 1.0, []), (74, 1.08, [0.8, 0.5, 0.2]), (168, 0.9, [0.6, 0.25]), (297, 1.0, [1.0, 0.85, 0.6, 0.45, 0.2]),
                        (431, 0.95, [0.55, 0.3, 0.1]), (566, 1.1, [0.75, 0.55, 0.35, 0.1]), (690, 0.5, [0.2])]:
        for i, v in enumerate(reversed(RISE)):
            if at + i < days:
                strain[at + i] = v * k
        for i, v in enumerate(fade):
            if 0 <= at - 1 - i < days:
                strain[at - 1 - i] = v * k
    out = []
    for back in range(days - 1, -1, -1):
        day = end - dt.timedelta(days=back)
        s, free = strain[back], day.weekday() >= 5
        out.append({'day': day.isoformat(),
                    'resting_hr': round(54 + rnd.gauss(0, 0.9) + 7 * s, 1),
                    'hrv': round(58 + rnd.gauss(0, 3.2) - 17 * s, 1),
                    'sleep_total': int(438 + rnd.gauss(0, 17) + (30 if free else 0) - 70 * s),
                    'steps': int(max(900, 8300 + rnd.gauss(0, 900) - (900 if free else 0) - 2600 * s)),
                    'spo2_avg': round((96.4 + rnd.gauss(0, 0.25) - 0.9 * s) / 100, 4)})
    return out


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--end', default=(dt.date.today() - dt.timedelta(days=1)).isoformat())
    ap.add_argument('--days', type=int, default=800)
    ap.add_argument('--zone', default='Europe/Berlin')
    ap.add_argument('--zip')
    ap.add_argument('--rows')
    a = ap.parse_args()
    zone, rows = ZoneInfo(a.zone), series(dt.date.fromisoformat(a.end), a.days)
    if a.rows:
        with open(a.rows, 'w', encoding='utf-8') as f:
            json.dump(rows, f)
    if not a.zip:
        return
    fmt = '%Y-%m-%d %H:%M:%S %z'
    out = ['<?xml version="1.0" encoding="UTF-8"?>\n<!-- Synthetic demo data, not from a real person. -->\n<HealthData locale="en_GB">\n']

    def rec(kind, start, stop, value, unit=''):
        u = f' unit="{unit}"' if unit else ''
        out.append(f' <Record type="{kind}" sourceName="{SRC}"{u} startDate="{start.strftime(fmt)}" endDate="{stop.strftime(fmt)}" value="{value}"/>\n')

    for r in rows:
        d = dt.date.fromisoformat(r['day'])
        noon = dt.datetime(d.year, d.month, d.day, 12, tzinfo=zone)
        rec('HKQuantityTypeIdentifierRestingHeartRate', noon, noon, r['resting_hr'], 'count/min')
        rec('HKQuantityTypeIdentifierHeartRateVariabilitySDNN', noon, noon, r['hrv'], 'ms')
        rec('HKQuantityTypeIdentifierOxygenSaturation', noon, noon, r['spo2_avg'], '%')
        rec('HKQuantityTypeIdentifierStepCount', noon, noon + dt.timedelta(minutes=30), r['steps'], 'count')
        wake = dt.datetime(d.year, d.month, d.day, 7, tzinfo=zone)
        rec('HKCategoryTypeIdentifierSleepAnalysis', wake - dt.timedelta(minutes=r['sleep_total']), wake, 'HKCategoryValueSleepAnalysisAsleepCore')
    out.append('</HealthData>\n')
    with zipfile.ZipFile(a.zip, 'w', zipfile.ZIP_DEFLATED) as z:
        z.writestr('apple_health_export/Export.xml', ''.join(out))


if __name__ == '__main__':
    main()
