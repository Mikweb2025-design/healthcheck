#!/usr/bin/env python3
"""Builds shortcuts/Health-Check-Invio.unsigned.shortcut (plist) and signs it with the macOS `shortcuts sign` tool.

The shortcut collects the health samples of the last 2 days per type with "Find Health Samples", reads the details
(value, unit, start, end, source) as lists, joins each list with new lines and POSTs, per type, one flat JSON object
("<type>_values", "<type>_starts", ...) to /apps/healthcheck/api/ingest with the header X-HC-Token.
No loop over single samples (that would take minutes for ~700 heart-rate samples).
One Import Question, asked once when the shortcut is added: the connection line "<address>#<token>". The part after "#" is never sent
as part of a URL; the header carries the whole line and the server picks the token out of it (Ingest::findToken).
Run on a Mac: python3 shortcuts/build_shortcut.py [--plus-only]"""
import plistlib
import subprocess
import sys
import uuid
from pathlib import Path

HERE = Path(__file__).resolve().parent
OBJ = "￼"

# our key -> Health type as named in the Shortcuts filter (English identifiers stored in the file, NOT the label on screen:
# the label "Blood Oxygen" is stored as "Oxygen Saturation"; an unknown name finds nothing and stops the run). All eight were
# checked against iOS 27.3 (enumeration WFHKSampleContentItem.Type) and in a run in the iOS Simulator.
TYPES = [
    # Daily types first: "Find Health Samples" stops the whole shortcut (with an alert) when a type has no sample in
    # the period, so sparse types (HRV, weight, body fat, VO2max, cycling) still come from the weekly export or manual
    # entry. Each type is POSTed right after it was read and the most reliable types come first: if a later type is
    # ever empty, everything before it has already arrived. Blood oxygen is LAST for the same reason (it was dropped
    # in 0.3.1 because an empty week killed the whole run; as the last type an empty result only loses the final
    # notification, and a 30-day window makes empty weeks rare for anyone who wears the watch at night).
    ("steps", "Steps"), ("distance", "Walking + Running Distance"), ("flights", "Flights Climbed"),
    # sleep and resting heart rate before heart rate: heart rate is the biggest list and was the one missing in Health.
    ("sleep", "Sleep"), ("resting_hr", "Resting Heart Rate"), ("heart_rate", "Heart Rate"), ("spo2", "Oxygen Saturation"),
    # Active energy at the very end: on some iPhones (iOS 27) reading its "Value" aborts the shortcut (issue #9). Here it
    # can only take itself and the final notification with it.
    ("active_energy", "Active Calories"),
]
# Blood oxygen: 30 days (the most the server takes from a push), so weeks without the export are caught up and an empty, i.e. blocking, search is rare.
# days read per type: the watch data reaches Apple Health with a delay, a wider window avoids an empty (= blocking) search
DAYS = {"sleep": "3", "resting_hr": "7", "heart_rate": "3", "steps": "3", "active_energy": "3", "distance": "3", "flights": "3", "spo2": "30"}
DETAILS = [("values", "Value"), ("units", "Unit"), ("starts", "Start Date"), ("ends", "End Date"), ("sources", "Source")]


def uid():
    return str(uuid.uuid4()).upper()


def out(u, name):
    return {"OutputUUID": u, "Type": "ActionOutput", "OutputName": name}


def token(u, name):
    """a whole parameter that is just the output of an earlier action"""
    return {"Value": out(u, name), "WFSerializationType": "WFTextTokenAttachment"}


def tstring(text, attach=None):
    """text with an optional variable at the place of OBJ"""
    v = {"string": text, "attachmentsByRange": {}}
    if attach is not None:
        v["attachmentsByRange"] = {"{%d, 1}" % text.index(OBJ): out(*attach)}
    return {"Value": v, "WFSerializationType": "WFTextTokenString"}


def dict_field(items):
    return {"Value": {"WFDictionaryFieldValueItems": [{"WFItemType": 0, "WFKey": tstring(k), "WFValue": v} for k, v in items]},
            "WFSerializationType": "WFDictionaryFieldValue"}


actions = []


def add(identifier, params, u=None):
    u = u or uid()
    p = {"UUID": u}
    p.update(params)
    actions.append({"WFWorkflowActionIdentifier": identifier, "WFWorkflowActionParameters": p})
    return u


# 0: connection line (filled by the Import Question). Two questions were one too many: the token was easily left empty.
u_url = add("is.workflow.actions.gettext", {"WFTextActionText": "", "CustomOutputName": "Health Check URL"})


def post(items):
    return add("is.workflow.actions.downloadurl", {
        "WFURL": tstring(OBJ, (u_url, "Health Check URL")),
        "WFHTTPMethod": "POST",
        "WFHTTPBodyType": "JSON",
        "ShowHeaders": True,
        "WFHTTPHeaders": dict_field([("X-HC-Token", tstring(OBJ, (u_url, "Health Check URL")))]),
        "WFJSONValues": dict_field(items),
    })


for key, hk in TYPES:
    # no "v": that key marks the Android companion payload (the server now ignores it next to the flat columns, older servers did not)
    # the line goes along in the body too: a request whose header got lost still finds its user
    json_items = [("client", tstring("shortcut-7")), ("token", tstring(OBJ, (u_url, "Health Check URL")))]
    u_find = add("is.workflow.actions.filter.health.quantity", {
        "WFContentItemFilter": {"Value": {"WFActionParameterFilterPrefix": 1, "WFContentPredicateBoundedDate": False, "WFActionParameterFilterTemplates": [
            {"Bounded": True, "Property": "Type", "Operator": 4, "Removable": False,
             "Values": {"Enumeration": {"Value": hk, "WFSerializationType": "WFStringSubstitutableState"}}},
            {"Bounded": True, "Property": "Start Date", "Operator": 1001, "Removable": True, "Values": {"Number": DAYS.get(key, "2"), "Unit": 16}},
        ]}, "WFSerializationType": "WFContentPredicateTableTemplate"},
        "WFContentItemSortProperty": "Start Date", "WFContentItemSortOrder": "Oldest First", "WFContentItemLimitEnabled": False,
        "CustomOutputName": "Samples " + key,
    })
    for field, prop in DETAILS:
        u_det = add("is.workflow.actions.properties.health.quantity", {"WFInput": token(u_find, "Samples " + key), "WFContentItemPropertyName": prop})
        src = (u_det, prop)
        if prop in ("Start Date", "End Date"):
            u_fmt = add("is.workflow.actions.format.date", {"WFDate": tstring(OBJ, src), "WFDateFormatStyle": "ISO 8601", "WFISO8601IncludeTime": True})
            src = (u_fmt, "Formatted Date")
        u_join = add("is.workflow.actions.text.combine", {"text": token(*src), "WFTextSeparator": "New Lines", "CustomOutputName": key + "_" + field})
        json_items.append((key + "_" + field, tstring(OBJ, (u_join, key + "_" + field))))
    u_post = post(json_items)

# the answer to the last request carries the outcome of the whole run ("✓ 1234 samples sent: steps 120, ..." or what to check when
# Health gave the shortcut nothing): show it, so an empty run is no longer silent. Show the raw response text instead of
# extracting the "notice" dictionary entry: when the server answers with a non-JSON page (e.g. the 404 HTML of a wrong,
# pretty-URL-less address) dictionary extraction dies with "No conversion from 'Formatted text' to 'Dictionary'"
# and kills the shortcut at the very last step (issue #5). Plain text always displays.
add_note = lambda u: add("is.workflow.actions.notification", {"WFNotificationActionTitle": "Health Check", "WFNotificationActionBody": tstring("Health Check — risposta server: ￼", (u, "Contents of URL"))})


def workouts():
    """Health Check Plus: Shortcuts has no action that reads workouts, so the free open source app Pulse Commit (github.com/gaiverrr/pulsecommit)
    hands them over, one day per call. Everything goes into ONE request (the server allows 60 per hour). Last on purpose: without the app or
    its consent the run stops here, after everything else has been sent."""
    group = uid()
    add("is.workflow.actions.repeat.count", {"GroupingIdentifier": group, "WFControlFlowMode": 0, "WFRepeatCount": 7})
    var = {"Value": {"Type": "Variable", "VariableName": "Repeat Index"}, "WFSerializationType": "WFTextTokenAttachment"}
    u_n = add("is.workflow.actions.math", {"WFInput": var, "WFMathOperation": "-", "WFMathOperand": 1})
    now = {"Value": {"string": OBJ, "attachmentsByRange": {"{0, 1}": {"Type": "CurrentDate"}}}, "WFSerializationType": "WFTextTokenString"}
    u_day = add("is.workflow.actions.adjustdate", {"WFDate": now, "WFAdjustOperation": "Subtract",
                "WFDuration": {"Value": {"Unit": "days", "Magnitude": out(u_n, "Calculation Result")}, "WFSerializationType": "WFQuantityFieldValue"}})
    # the date must be a text token: as a plain attachment it arrives empty (checked on iOS 27.3)
    add("app.pulsecommit.GetHealthDataIntent", {
        "AppIntentDescriptor": {"TeamIdentifier": "BDV4JKBRYU", "BundleIdentifier": "app.pulsecommit", "Name": "Pulse Commit", "AppIntentIdentifier": "GetHealthDataIntent"},
        "day": "date", "date": tstring(OBJ, (u_day, "Adjusted Date")), "output": "summaryJSON"})
    u_all = add("is.workflow.actions.repeat.count", {"GroupingIdentifier": group, "WFControlFlowMode": 2})
    u_txt = add("is.workflow.actions.text.combine", {"text": token(u_all, "Repeat Results"), "WFTextSeparator": "New Lines", "CustomOutputName": "workout_days"})
    return post([("client", tstring("shortcut-7")), ("token", tstring(OBJ, (u_url, "Health Check URL"))), ("workout_days", tstring(OBJ, (u_txt, "workout_days")))])


def workflow(acts):
    return {
        "WFWorkflowClientVersion": "2607.0.2",
        "WFWorkflowMinimumClientVersion": 900,
        "WFWorkflowMinimumClientVersionString": "900",
        "WFWorkflowIcon": {"WFWorkflowIconStartColor": 4282601983, "WFWorkflowIconGlyphNumber": 59511},
        "WFWorkflowImportQuestions": [
            {"ActionIndex": 0, "Category": "Parameter", "ParameterKey": "WFTextActionText", "DefaultValue": "",
             "Text": "Health Check: paste the copied line here / kopierte Zeile hier einfügen / incolla qui la riga copiata / pega aquí la línea copiada (https://…#hc_…)"},
        ],
        "WFWorkflowTypes": [],
        "WFWorkflowInputContentItemClasses": [],
        "WFWorkflowHasShortcutInputVariables": False,
        "WFWorkflowHasOutputFallback": False,
        "WFWorkflowOutputContentItemClasses": [],
        "WFQuickActionSurfaces": [],
        "WFWorkflowActions": acts,
    }


def build(name, acts):
    unsigned = HERE / (name + ".unsigned.shortcut")
    signed = HERE / (name + ".shortcut")
    with open(unsigned, "wb") as f:
        plistlib.dump(workflow(acts), f, fmt=plistlib.FMT_BINARY)
    print(len(acts), "actions ->", unsigned)
    # `shortcuts sign` fails with "The file doesn't exist" when the output is already there: sign next to it, then replace
    fresh = HERE / "fresh.shortcut"
    fresh.unlink(missing_ok=True)
    r = subprocess.run(["shortcuts", "sign", "--mode", "anyone", "--input", str(unsigned), "--output", str(fresh)], capture_output=True, text=True)
    print("sign:", r.returncode, r.stdout.strip(), r.stderr.strip()[:500])
    if r.returncode == 0:
        fresh.chmod(0o644)
        fresh.replace(signed)
        unsigned.unlink()
        print(signed, signed.stat().st_size, "bytes")


common = list(actions)
if "--plus-only" not in sys.argv:
    add_note(u_post)
    build("Health-Check-Invio", actions)
    actions[:] = common
add_note(workouts())
build("Health-Check-Plus", actions)
