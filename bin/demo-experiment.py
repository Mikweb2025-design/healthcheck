#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Synthetic data for the coin trial: 200 days in which two fixed coin schedules really lengthen the nights. Not from a real person.

    bin/demo-experiment.py --zip Export.zip [--today 2026-12-23]

Import the zip, then store the two printed user values (the opened one is evaluated with "Open the sealed result"):

    occ user:setting <user> healthcheck experiment '<json>'
"""
import argparse
import datetime as dt
import importlib.util
import json
import pathlib
import sys

spec = importlib.util.spec_from_file_location('echoes', pathlib.Path(__file__).with_name('demo-echoes.py'))
echoes = importlib.util.module_from_spec(spec)
spec.loader.exec_module(echoes)


def side(bits, i):
    return 'A' if (bits[i // 2] == '1') == (i % 2 == 0) else 'B'


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--zip', required=True)
    ap.add_argument('--today', default=dt.date.today().isoformat())
    a = ap.parse_args()
    today = dt.date.fromisoformat(a.today)
    finished = {'lever': 'alcohol', 'label': '', 'outcome': 'sleep_total', 'days': 28, 'start': (today - dt.timedelta(days=45)).isoformat(), 'bits': '10110010111000', 'off': []}
    running = {'lever': 'screen', 'label': '', 'outcome': 'sleep_total', 'days': 14, 'start': (today - dt.timedelta(days=8)).isoformat(), 'bits': '0110100', 'off': []}
    rows = {r['day']: r for r in echoes.series(today - dt.timedelta(days=1), 200)}
    for plan, gain in ((finished, 24), (running, 18)):
        first = dt.date.fromisoformat(plan['start'])
        for i in range(plan['days']):
            night = (first + dt.timedelta(days=i + 1)).isoformat()
            if night in rows and side(plan['bits'], i) == 'A':
                rows[night]['sleep_total'] += gain
                rows[night]['hrv'] = round(rows[night]['hrv'] + 2.5, 1)
    echoes.series = lambda end, days: list(rows.values())
    sys.argv = ['demo-echoes', '--end', (today - dt.timedelta(days=1)).isoformat(), '--days', '200', '--zip', a.zip]
    echoes.main()
    print('finished', json.dumps(finished))
    print('running', json.dumps(running))


if __name__ == '__main__':
    main()
