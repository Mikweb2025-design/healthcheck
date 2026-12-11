# Blood work (lab results)

The **Blood** tab keeps the results of your lab reports next to your wearable data. Everything stays in your Nextcloud, per
user. The ranges are for orientation only: the app never diagnoses, and a range your lab prints on the report always wins.

## Add results

*Blood → Add results*: pick the **test date** (and, if you like, the lab and a note), type the values you have and save.
Empty rows are ignored. Typing is meant to be fast: **Enter** jumps to the next value, the groups (blood lipids, blood sugar,
thyroid, liver, kidney, blood count, iron, vitamins, inflammation, electrolytes, hormones) fold open and shut.

* **Units.** Every value has its unit. Choose *conventional* (mg/dL, ng/mL …) or *SI* (mmol/L, nmol/L …) for the whole report;
  rows with several units have a unit selector. Values are stored in the canonical unit of the analyte and shown in the
  system chosen under *Reminders, units and AI*.
* **Your lab's range.** Tick *Enter my lab's reference ranges* and type from/to for the values that have one. This range is
  used for that value and that date (one-sided ranges: leave one field empty).
* **Paste a table.** Paste the lines of a report (`Glucose 5,4 mmol/L (3.9 - 5.6)`); names are recognised in English, German, Italian and
  Spanish (also abbreviations such as LDL, GPT, γ-GT, PCR, Ferritina). Unknown names become your own values. Check the rows, then save.
* **Own values.** *Add own value* for anything that is not in the catalogue (name, unit, value and, if you want a status, the range).
* **Edit / delete.** *Your lab reports* lists every report; *Edit* opens it again, *Delete report* removes it with all its values.

## Reference ranges and status

Without a range from your lab the app uses a **general adult reference** (labelled *General adult reference – your lab's range may
differ*), with sex- and age-aware variants where this is common (for example haemoglobin, HDL, creatinine, uric acid, ALT/AST/GGT,
ferritin, TSH above 70). Sex and birth year come from the optional profile settings; without a sex the widest of the variants is
used, and some values (oestradiol in women) have no general range at all: the app then shows no status.

| Status | Meaning |
|---|---|
| In range | inside the range, limits included |
| Slightly above / below | outside by at most **10 %** of the range width |
| Clearly above / below | outside by more than 10 % of the range width |

For one-sided ranges (LDL below 130, HDL from 40) the width is the limit itself. Status is always shown with a text and a symbol,
not only with a colour.

## Views

* **Latest values**: cards per value with number, unit, a range bar with a marker, status, and the **change since the previous test**
  (absolute, percent, and whether it moved towards or away from the range).
* **What changed since the previous test**: values that left the range, came back into it, moved towards or away from it.
* **Share in range per group** (lipids, thyroid, liver …).
* **Trend** per value (*Details*): chart with the range band, one dot per test with its status, a table of all values.
* **Around your tests (wearable)**: resting heart rate, HRV, sleep and weight averaged over the 14 days around each test (7 days
  before, 6 after, not beyond today; a metric needs at least 5 days with data). Observational: it shows what the watch measured
  then, not why a value is what it is.

## Reminders

Under *Reminders, units and AI*: switch on *Remind me when a test is due* and choose an interval per group (off, 3, 6, 12 or 24
months, default 12). When the newest test of a group is older than its interval you get **one Nextcloud notification per due date**
and a card on *Today* (also 30 days before the date). Off by default.

## Doctor report and share links

The printable doctor report gets a **Lab results** section: the newest values outside their range (never notes or lab names), the
share in range per group and the trends of the values you ticked (*Details → Show the trend in the doctor report*).
A share link shows lab results **only if you tick the scope "Lab results"**; the *Doctor report* scope does not include them.

## AI

Lab results reach the AI (weekly report, "Ask your data") only as **aggregates** and only when **both** the administrator
(*Administration → Health Check → AI*) and you (*Blood → Reminders, units and AI*) allow it; both are off by default. The AI gets the
number of values in range per group and, for values outside their range, the status and the distance, but no values, no dates of single
tests, no notes, no lab names and never the report itself.

## CSV format

*Import CSV* / *Export CSV* use one value per row. Header (required: `date`, `analyte`, `value`):

```
date,lab,analyte,value,unit,ref_low,ref_high,note
2026-11-20,Demo Laboratory,ldl,118,mg/dL,,,
2026-11-20,Demo Laboratory,glucose,5.4,mmol/L,3.9,5.6,fasting
2026-11-20,Demo Laboratory,c:Lp(a),19,mg/dL,0,30,
```

* **date**: `YYYY-MM-DD`, `DD.MM.YYYY` or `DD/MM/YYYY` (day first).
* **analyte**: a catalogue key (`ldl`, `glucose`, `hba1c`, `tsh`, `vit_d`, …) or a name in English, German, Italian or Spanish
  (`LDL-Cholesterin`, `Glicemia a digiuno`, `Colesterol LDL`); anything else is imported as your own value. An own value written as `c:Name` is explicit.
* **value**: a plain number, decimal point or comma. Values such as `<0.5` are rejected (that line is skipped and reported).
* **unit**: one of the units of the analyte (`mg/dL`, `mmol/L`, `µmol/L`, `IU/L` = `U/L` …); empty means the canonical unit. Own values take any text.
* **ref_low / ref_high**: your lab's range, optional, in the same unit as the value.
* Comma, semicolon or tab as separator, a header row, UTF-8 (a BOM is fine), at most 1 MB. Lines of the same date and lab become one report
  and are merged into an existing report with that date and lab (the imported value replaces the same analyte).
* The **export** writes canonical units and prefixes text cells that start with `=`, `+`, `-`, `@`, tab or carriage return with an apostrophe so
  a spreadsheet never runs them as formulas; the import removes that apostrophe again.

`bin/demo-labs.py` writes a **synthetic** example file in this format.

## Catalogue (canonical unit)

Lipids: total cholesterol, LDL, HDL, triglycerides (mg/dL) · Blood sugar: fasting glucose (mg/dL), HbA1c (% or mmol/mol) · Thyroid: TSH
(mIU/L), fT3 (pg/mL), fT4 (ng/dL) · Liver: ALT, AST, GGT, alkaline phosphatase (U/L), bilirubin (mg/dL) · Kidney: creatinine (mg/dL),
eGFR, urea (mg/dL), uric acid (mg/dL) · Blood count: haemoglobin (g/dL), haematocrit (%), red and white cells, platelets, MCV · Iron:
ferritin (ng/mL), iron (µg/dL), transferrin saturation (%), transferrin · Vitamins: vitamin D 25-OH (ng/mL), B12 (pg/mL), folate (ng/mL)
· Inflammation: CRP (mg/L) · Electrolytes: sodium, potassium, calcium, magnesium · Hormones: testosterone (total), oestradiol.

## Data

Two tables (`hc_lab_report`, `hc_lab_result`), per user, deleted with *Delete all my data* and with the Nextcloud user. The JSON export
contains `lab_reports`; *Data → Export → Lab results (CSV)* the CSV above.
