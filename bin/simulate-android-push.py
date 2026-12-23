#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Pretends to be the Android companion app "Health Check Sync": pushes a synthetic backfill (contract v1,
docs/android-sync-contract.md) to a Health Check server. Nothing in it comes from a real person.

    bin/simulate-android-push.py --server http://localhost:8121 --token hc_... [--days 30] [--gzip]
                                 [--tz Europe/Berlin] [--label "Pixel 8"] [--seed 11] [--check]
                                 [--only recent] [--bad-version] [--bad-token]

Sends the backfill in chunks of 7 days (oldest first) like the app, then, with --check, sends the newest chunk again and
verifies that nothing is stored twice, and that an unsupported version / garbage body get the documented errors.
Only the Python standard library is needed.
"""
import argparse
import datetime as dt
import gzip
import json
import random
import sys
import urllib.error
import urllib.request
from zoneinfo import ZoneInfo


def post(url, token, body, use_gzip=False, ua='HealthCheckSync/0.1.0-sim', method='POST'):
    data = body if isinstance(body, bytes) else json.dumps(body).encode()
    headers = {'Authorization': 'Bearer ' + token, 'Content-Type': 'application/json', 'User-Agent': ua}
    if use_gzip and method == 'POST':
        data = gzip.compress(data)
        headers['Content-Encoding'] = 'gzip'
    req = urllib.request.Request(url, data=data if method == 'POST' else None, headers=headers, method=method)
    try:
        with urllib.request.urlopen(req, timeout=60) as r:
            return r.status, json.loads(r.read() or b'{}')
    except urllib.error.HTTPError as e:
        raw = e.read()
        try:
            return e.code, json.loads(raw or b'{}')
        except ValueError:
            return e.code, {'raw': raw[:200].decode('utf-8', 'replace')}


def iso(t):
    return t.isoformat(timespec='seconds')


def build_chunk(first, last, tz, rnd, label, now, backfill_from):
    """one chunk: local days first..last (dates), everything up to `now`"""
    hourly = {'steps': [], 'distanceM': [], 'activeKcal': [], 'floors': []}
    hr, sleep, bp, glu, wt, workouts, days = [], [], [], [], [], [], []
    d = first
    while d <= last:
        mid = dt.datetime(d.year, d.month, d.day, tzinfo=tz)
        trend = (d - backfill_from).days / 30.0
        # steps by hour (a morning walk, lunch, evening); watch-free phone only
        for h in range(7, 22):
            t = mid + dt.timedelta(hours=h)
            if t > now:
                break
            base = {8: 900, 12: 700, 13: 500, 17: 600, 18: 1100, 19: 800}.get(h, 150)
            steps = max(0, int(rnd.gauss(base * (1 + 0.3 * trend), base * 0.3)))
            if steps:
                hourly['steps'].append({'t': iso(t), 'v': steps})
                hourly['distanceM'].append({'t': iso(t), 'v': round(steps * 0.74, 1)})
                hourly['activeKcal'].append({'t': iso(t), 'v': round(steps * 0.045, 1)})
                if rnd.random() < 0.2:
                    hourly['floors'].append({'t': iso(t), 'v': rnd.randint(1, 4)})
        # heart rate every ~15 minutes (the app thins to one per minute at most)
        for m in range(6 * 60, 23 * 60, 15):
            t = mid + dt.timedelta(minutes=m)
            if t > now:
                break
            hr.append({'t': iso(t), 'bpm': int(rnd.gauss(68 + (14 if 17 * 60 <= m <= 18 * 60 + 30 else 0), 5))})
        # the night that ends this morning: 23:10 -> 06:50 with stages
        wake = mid + dt.timedelta(hours=6, minutes=50)
        if wake <= now:
            t = wake - dt.timedelta(hours=7, minutes=40)
            for st, mins in [('light', 45), ('deep', 55), ('light', 40), ('rem', 25), ('awake', 4), ('light', 60), ('deep', 25), ('rem', 40), ('light', 50), ('rem', 35), ('light', 40), ('awake', 6), ('light', 31)]:
                e = t + dt.timedelta(minutes=mins)
                sleep.append({'start': iso(t), 'end': iso(e), 'stage': st})
                t = e
            days.append({'day': d.isoformat(), 'restingHr': round(rnd.gauss(57 - 3 * trend, 1.2)), 'hrv': round(rnd.gauss(44 + 4 * trend, 3), 1), 'spo2': round(rnd.gauss(96.4, 0.6), 1),
                         'weightKg': round(80.4 - 0.7 * trend + rnd.gauss(0, 0.2), 1)})
            wt.append({'t': iso(mid + dt.timedelta(hours=7)), 'kg': days[-1]['weightKg']})
        if d.weekday() in (1, 3, 5) and mid + dt.timedelta(hours=19) <= now:
            s = mid + dt.timedelta(hours=18)
            workouts.append({'start': iso(s), 'end': iso(s + dt.timedelta(minutes=rnd.randint(30, 55))), 'type': rnd.choice(['RUNNING', 'BIKING', 'STRENGTH_TRAINING']),
                             'distanceM': rnd.randint(4000, 9000), 'kcal': rnd.randint(250, 520), 'hrAvg': rnd.randint(128, 158)})
        if d.weekday() in (0, 4) and mid + dt.timedelta(hours=8) <= now:
            bp.append({'t': iso(mid + dt.timedelta(hours=7, minutes=30)), 'sys': rnd.randint(118, 134), 'dia': rnd.randint(74, 86), 'pulse': rnd.randint(58, 70)})
            glu.append({'t': iso(mid + dt.timedelta(hours=7, minutes=35)), 'mgdl': rnd.randint(86, 104), 'meal': 'fasting'})
        d += dt.timedelta(days=1)
    return {
        'v': 1, 'device': {'label': label, 'model': 'Google Pixel 8 (simulated)', 'os': 'Android 15', 'app': '0.1.0-sim'},
        'since': iso(dt.datetime(first.year, first.month, first.day, tzinfo=tz)), 'until': iso(min(now, dt.datetime(last.year, last.month, last.day, 23, 59, 59, tzinfo=tz))),
        'days': days, 'hourly': hourly, 'samples': {'heartRate': hr, 'sleep': sleep, 'bloodPressure': bp, 'glucose': glu, 'weight': wt, 'workouts': workouts},
    }


def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument('--server', required=True, help='Nextcloud base URL, e.g. http://localhost:8121')
    ap.add_argument('--token', required=True)
    ap.add_argument('--days', type=int, default=30)
    ap.add_argument('--tz', default='Europe/Berlin')
    ap.add_argument('--label', default='Pixel 8')
    ap.add_argument('--seed', type=int, default=11)
    ap.add_argument('--gzip', action='store_true')
    ap.add_argument('--check', action='store_true', help='idempotence and error code checks after the backfill')
    ap.add_argument('--only-recent', action='store_true', help='send only the newest chunk (a periodic sync)')
    ap.add_argument('--bad-version', action='store_true', help='send v=2 and show the error')
    ap.add_argument('--bad-token', action='store_true')
    a = ap.parse_args()
    base = a.server.rstrip('/') + '/index.php/apps/healthcheck/api/ingest'
    token = 'hc_' + 'x' * 45 if a.bad_token else a.token
    tz = ZoneInfo(a.tz)
    now = dt.datetime.now(tz)
    rnd = random.Random(a.seed)
    ok = True

    st, r = post(base + '/ping', token, b'', method='GET')
    print('ping', st, r)
    if st != 200:
        return 2
    if a.bad_version:
        st, r = post(base, token, {'v': 2})
        print('v=2 ->', st, r)
        return 0 if st == 400 and r.get('error') == 'unsupported_version' else 1

    today = now.date()
    start = today - dt.timedelta(days=a.days - 1)
    chunks = []
    d = start
    while d <= today:
        chunks.append((d, min(today, d + dt.timedelta(days=6))))
        d += dt.timedelta(days=7)
    if a.only_recent:
        chunks = chunks[-1:]
    sent = []
    for first, last in chunks:
        body = build_chunk(first, last, tz, rnd, a.label, now, start)
        st, r = post(base, token, body, a.gzip)
        print('chunk %s..%s -> %s received=%s new=%s rejected=%s days=%d workouts=%s' % (first, last, st, r.get('received'), r.get('stored_new'), r.get('rejected'), len(r.get('days', [])), r.get('workouts_added')))
        ok &= st == 200 and r.get('ok') is True
        sent.append(body)

    if a.check and sent:
        st, r = post(base, token, sent[-1], a.gzip)
        print('resend newest chunk ->', st, 'stored_new=%s workouts_added=%s' % (r.get('stored_new'), r.get('workouts_added')))
        idem = st == 200 and r.get('stored_new') == 0 and r.get('workouts_added') == 0 and r.get('workouts_updated') == 0
        print('idempotent:', idem)
        ok &= idem
        for name, body, want_status, want_err in [
            ('unsupported version', {'v': 2}, 400, 'unsupported_version'),
            ('days is not a list', {'v': 1, 'days': 'x'}, 400, 'invalid_payload'),
            ('garbage', b'{not json', 400, 'bad_json'),
        ]:
            st, r = post(base, token, body)
            good = st == want_status and r.get('error') == want_err
            print('%-22s -> %s %s %s' % (name, st, r.get('error'), 'ok' if good else 'UNEXPECTED'))
            ok &= good
        st, r = post(base, 'hc_' + 'y' * 45, {'v': 1})
        good = st == 401 and r.get('error') == 'unauthorized'
        print('%-22s -> %s %s %s' % ('wrong token', st, r.get('error'), 'ok' if good else 'UNEXPECTED'))
        ok &= good
    print('RESULT', 'OK' if ok else 'FAILED')
    return 0 if ok else 1


if __name__ == '__main__':
    sys.exit(main())
