#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Synthetic Apple Health export for demos and tests. Nothing in it comes from a real person.

    bin/demo-export.py [--days 120] [--end 2026-11-28] [--out Export-demo.zip] [--seed 7]

Writes a zip with apple_health_export/Export.xml: steps (watch + phone, hourly), active energy, heart rate, resting
heart rate, SpO2, HRV, VO2max, weight, nights with sleep stages (core/deep/REM/awake + in bed), blood pressure
(correlations, partly also as top-level records like newer exports), blood glucose (mg/dL and mmol/L, with
HKBloodGlucoseMealTime) and a few workouts. The last week has a slightly higher blood pressure so the neutral hint
shows up.
"""
import argparse
import datetime as dt
import io
import random
import zipfile
from xml.sax.saxutils import quoteattr

TZ = '+0100'
WATCH, PHONE, CUFF, METER = 'Demo Watch', 'Demo iPhone', 'Demo Cuff', 'Demo Meter'


def ts(d, minutes):
    t = dt.datetime(d.year, d.month, d.day) + dt.timedelta(minutes=minutes)
    return t.strftime('%Y-%m-%d %H:%M:%S ') + TZ


def rec(typ, src, unit, start, end, value, inner=''):
    u = f' unit={quoteattr(unit)}' if unit else ''
    head = f' <Record type="{typ}" sourceName="{src}"{u} startDate="{start}" endDate="{end}" value="{value}"'
    return head + (f'>\n{inner} </Record>\n' if inner else '/>\n')


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--days', type=int, default=120)
    ap.add_argument('--end', default=(dt.date.today() - dt.timedelta(days=1)).isoformat())
    ap.add_argument('--out', default='Export-demo.zip')
    ap.add_argument('--seed', type=int, default=7)
    a = ap.parse_args()
    rnd = random.Random(a.seed)
    end = dt.date.fromisoformat(a.end)
    out = io.StringIO()
    out.write('<?xml version="1.0" encoding="UTF-8"?>\n<!-- Synthetic demo data, not from a real person. -->\n<HealthData locale="en_GB">\n')
    out.write(f' <ExportDate value="{ts(end + dt.timedelta(days=1), 7 * 60)}"/>\n <Me HKCharacteristicTypeIdentifierBiologicalSex="HKBiologicalSexNotSet"/>\n')
    weight = 82.0
    for i in range(a.days):
        d = end - dt.timedelta(days=a.days - 1 - i)
        last_week = i >= a.days - 7
        # steps per hour 7-21: watch, the phone counts most of it again
        for hr in range(7, 22):
            n = max(0, int(rnd.gauss(650, 300)))
            out.write(rec('HKQuantityTypeIdentifierStepCount', WATCH, 'count', ts(d, hr * 60), ts(d, hr * 60 + 59), n))
            out.write(rec('HKQuantityTypeIdentifierStepCount', PHONE, 'count', ts(d, hr * 60), ts(d, hr * 60 + 59), int(n * 0.85)))
            out.write(rec('HKQuantityTypeIdentifierActiveEnergyBurned', WATCH, 'kcal', ts(d, hr * 60), ts(d, hr * 60 + 59), round(rnd.uniform(12, 40), 1)))
            out.write(rec('HKQuantityTypeIdentifierHeartRate', WATCH, 'count/min', ts(d, hr * 60 + 10), ts(d, hr * 60 + 10), int(rnd.gauss(78, 9))))
        out.write(rec('HKQuantityTypeIdentifierRestingHeartRate', WATCH, 'count/min', ts(d, 8 * 60), ts(d, 8 * 60), int(rnd.gauss(57, 2.5))))
        out.write(rec('HKQuantityTypeIdentifierHeartRateVariabilitySDNN', WATCH, 'ms', ts(d, 3 * 60), ts(d, 3 * 60), round(rnd.gauss(48, 7), 1)))
        for m in (60, 180, 300):
            out.write(rec('HKQuantityTypeIdentifierOxygenSaturation', WATCH, '%', ts(d, m), ts(d, m), round(rnd.uniform(0.94, 0.99), 2)))
        if i % 7 == 0:
            out.write(rec('HKQuantityTypeIdentifierVO2Max', WATCH, 'mL/min·kg', ts(d, 18 * 60), ts(d, 18 * 60), round(rnd.gauss(41, 0.6), 1)))
        if i % 3 == 0:
            weight += rnd.uniform(-0.25, 0.15)
            out.write(rec('HKQuantityTypeIdentifierBodyMass', PHONE, 'kg', ts(d, 7 * 60), ts(d, 7 * 60), round(weight, 1)))
        # the night that ends on this day: in bed 22:50, staged sleep from ~23:05 (minutes from midnight of the day before)
        night = d - dt.timedelta(days=1)
        t = 23 * 60 + 5 + int(rnd.gauss(0, 20))
        out.write(rec('HKCategoryTypeIdentifierSleepAnalysis', WATCH, '', ts(night, t - 15), ts(night, t + 470), 'HKCategoryValueSleepAnalysisInBed'))
        for _cycle in range(5):
            for stage, mean in (('AsleepCore', 35), ('AsleepDeep', 18 if _cycle < 3 else 6), ('AsleepCore', 15), ('AsleepREM', 12 + _cycle * 5)):
                ln = max(3, int(rnd.gauss(mean, mean * 0.25)))
                out.write(rec('HKCategoryTypeIdentifierSleepAnalysis', WATCH, '', ts(night, t), ts(night, t + ln), 'HKCategoryValueSleepAnalysis' + stage))
                t += ln
            if rnd.random() < 0.5:
                ln = rnd.randint(2, 9)
                out.write(rec('HKCategoryTypeIdentifierSleepAnalysis', WATCH, '', ts(night, t), ts(night, t + ln), 'HKCategoryValueSleepAnalysisAwake'))
                t += ln
        # blood pressure morning and evening; newer exports also list the pair as top-level records
        for minute in (7 * 60 + 15, 21 * 60):
            if rnd.random() < 0.15:
                continue
            sys_ = int(rnd.gauss(124 + (17 if last_week else 0), 5))
            dia = int(rnd.gauss(79 + (9 if last_week else 0), 4))
            s = ts(d, minute)
            pair = rec('HKQuantityTypeIdentifierBloodPressureSystolic', CUFF, 'mmHg', s, s, sys_) + rec('HKQuantityTypeIdentifierBloodPressureDiastolic', CUFF, 'mmHg', s, s, dia)
            if i % 2 == 0:
                out.write(pair)
            out.write(f' <Correlation type="HKCorrelationTypeIdentifierBloodPressure" sourceName="{CUFF}" startDate="{s}" endDate="{s}">\n')
            out.write('  <MetadataEntry key="HKWasUserEntered" value="0"/>\n' + ''.join('  ' + x for x in pair.splitlines(True)))
            out.write(' </Correlation>\n')
        # glucose: fasting in the morning (mmol/L on odd days), after lunch on some days
        if rnd.random() < 0.8:
            mg = rnd.gauss(92, 6)
            if i % 2:
                out.write(rec('HKQuantityTypeIdentifierBloodGlucose', METER, 'mmol<180.15588000005408>/L', ts(d, 7 * 60 + 20), ts(d, 7 * 60 + 20), round(mg / 18.0156, 1),
                              '  <MetadataEntry key="HKBloodGlucoseMealTime" value="1"/>\n'))
            else:
                out.write(rec('HKQuantityTypeIdentifierBloodGlucose', METER, 'mg/dL', ts(d, 7 * 60 + 20), ts(d, 7 * 60 + 20), int(mg),
                              '  <MetadataEntry key="HKBloodGlucoseMealTime" value="1"/>\n'))
        if rnd.random() < 0.35:
            out.write(rec('HKQuantityTypeIdentifierBloodGlucose', METER, 'mg/dL', ts(d, 14 * 60), ts(d, 14 * 60), int(rnd.gauss(128, 12)),
                          '  <MetadataEntry key="HKBloodGlucoseMealTime" value="2"/>\n'))
        if i % 3 == 1:
            st, ln = 18 * 60, rnd.randint(30, 60)
            km = round(ln / 6.0, 2)
            out.write(f' <Workout workoutActivityType="HKWorkoutActivityTypeRunning" duration="{ln}" durationUnit="min" totalDistance="{km}" totalDistanceUnit="km" '
                      f'totalEnergyBurned="{ln * 10}" totalEnergyBurnedUnit="kcal" sourceName="{WATCH}" startDate="{ts(d, st)}" endDate="{ts(d, st + ln)}"/>\n')
    out.write('</HealthData>\n')
    with zipfile.ZipFile(a.out, 'w', zipfile.ZIP_DEFLATED) as z:
        z.writestr('apple_health_export/Export.xml', out.getvalue())
    print(a.out)


if __name__ == '__main__':
    main()
