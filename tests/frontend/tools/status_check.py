#!/usr/bin/env python3
"""Browser check for the data status (issues #3 and #7): `python3 -I tests/frontend/tools/status_check.py` (needs Playwright + Chrome).
Opens tests/frontend/harness-records.html as the whole app shell with a fake overview. Data that arrives only through the Android sync
(no Export.zip import) must not show the "Welcome! No data yet" banner, "Last import" must name the sync, and a user without any
data still gets the welcome banner."""
import mimetypes, os, sys
from playwright.sync_api import sync_playwright

ROOT = os.path.normpath(os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..', '..'))
fails = []


def serve(route):
    path = route.request.url.split('hc.test', 1)[1].split('?')[0].split('#')[0]
    fp = os.path.normpath(os.path.join(ROOT, path.lstrip('/')))
    if not fp.startswith(ROOT) or not os.path.isfile(fp):
        return route.fulfill(status=404, body='not found')
    with open(fp, 'rb') as f:
        route.fulfill(status=200, body=f.read(), content_type=mimetypes.guess_type(fp)[0] or 'application/octet-stream')


def text(b, status, tab):
    ctx = b.new_context(viewport={'width': 1000, 'height': 900})
    ctx.route('http://hc.test/**', serve)
    pg = ctx.new_page()
    pg.goto('http://hc.test/tests/frontend/harness-records.html?shell=1&tab=%s&status=%s' % (tab, status))
    pg.wait_for_timeout(1500)
    out = pg.inner_text('#hc-main')
    ctx.close()
    return out


def check(name, ok):
    if not ok:
        fails.append(name)
        print('FAIL', name)


with sync_playwright() as p:
    b = p.chromium.launch(channel='chrome', headless=True)
    check('sync only: no welcome banner on Today', 'Welcome!' not in text(b, 'sync', 'today'))
    more = text(b, 'sync', 'more')
    check('sync only: "Last import" names the Android sync', 'via Android sync' in more)
    check('no data at all: welcome banner', 'Welcome!' in text(b, 'none', 'today'))
    cut = text(b, 'cut', 'today')
    check('steps-only shortcut: banner without a watch brand', 'not sending heart rate or sleep' in cut and 'Huawei' not in cut)
    check('steps-only shortcut, values from the export: no banner', 'not sending heart rate or sleep' not in text(b, 'export', 'today'))
    b.close()
print('status check:', 'OK' if not fails else '%d failed' % len(fails))
sys.exit(1 if fails else 0)
