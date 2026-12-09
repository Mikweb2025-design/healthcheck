#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Synthetic lab results for demos and tests, in the CSV format of docs/LABS.md. Nothing in it comes from a real person.

    bin/demo-labs.py [--out demo-labs.csv] [--end 2026-11-20]

Four tests (about every 6 months, the last one shortly before --end) with a plausible story: LDL cholesterol and vitamin D move
towards their ranges, HbA1c creeps up a little, the rest stays inside. Import the file under Blood -> Import CSV.
"""
import argparse
import csv
import datetime as dt

# analyte, unit, values for the four tests (oldest first), optional own range (low, high)
ROWS = [
    ('chol_total', 'mg/dL', [221, 209, 198, 190], None), ('ldl', 'mg/dL', [149, 141, 134, 118], None), ('hdl', 'mg/dL', [46, 48, 52, 55], None),
    ('triglycerides', 'mg/dL', [138, 126, 118, 104], None), ('glucose', 'mg/dL', [93, 96, 97, 101], (70, 99)), ('hba1c', '%', [5.3, 5.4, 5.6, 5.8], None),
    ('tsh', 'mIU/L', [2.1, 1.9, 2.4, 2.2], None), ('ft4', 'ng/dL', [1.1, 1.2, 1.1, 1.2], None), ('alt', 'U/L', [28, 31, 26, 24], None), ('ast', 'U/L', [24, 26, 22, 23], None),
    ('ggt', 'U/L', [34, 38, 31, 29], None), ('creatinine', 'mg/dL', [0.92, 0.95, 0.93, 0.94], None), ('egfr', 'mL/min/1.73m²', [98, 96, 97, 96], None),
    ('uric_acid', 'mg/dL', [6.4, 6.1, 5.9, 5.8], None), ('hemoglobin', 'g/dL', [15.1, 14.9, 15.3, 15.0], None), ('wbc', '10⁹/L', [6.1, 5.8, 6.4, 5.9], None),
    ('platelets', '10⁹/L', [231, 245, 238, 242], None), ('ferritin', 'ng/mL', [58, 64, 71, 80], None), ('vit_d', 'ng/mL', [19, 24, 27, 38], None),
    ('b12', 'pg/mL', [410, 455, 480, 520], None), ('crp', 'mg/L', [1.8, 0.9, 2.2, 1.1], None), ('sodium', 'mmol/L', [140, 139, 141, 140], None),
    ('potassium', 'mmol/L', [4.3, 4.5, 4.2, 4.4], None), ('magnesium', 'mg/dL', [2.0, 1.9, 2.1, 2.0], None),
    ('c:Lp(a)', 'mg/dL', [18, None, 19, None], (0, 30)),
]


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--out', default='demo-labs.csv')
    ap.add_argument('--end', default='2025-11-20')
    a = ap.parse_args()
    end = dt.date.fromisoformat(a.end)
    days = [end - dt.timedelta(days=d) for d in (548, 365, 182, 0)]
    with open(a.out, 'w', newline='', encoding='utf-8') as f:
        w = csv.writer(f)
        w.writerow(['date', 'lab', 'analyte', 'value', 'unit', 'ref_low', 'ref_high', 'note'])
        for i, d in enumerate(days):
            for key, unit, vals, rng in ROWS:
                if vals[i] is None:
                    continue
                w.writerow([d.isoformat(), 'Demo Laboratory', key, vals[i], unit, rng[0] if rng else '', rng[1] if rng else '', 'fasting' if i == 3 and key == 'glucose' else ''])


if __name__ == '__main__':
    main()
