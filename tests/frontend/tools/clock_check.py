#!/usr/bin/env python3
"""Browser check for the Body clock (needs Playwright + Chrome): python3 -I tests/frontend/tools/clock_check.py [folder for screenshots]
Serves the repo files at a fake host, opens tests/frontend/harness-clock.html with synthetic answers (tests/frontend/clock-demo.json, made from
bin/demo-clock.py) and checks states, slider, play, table, languages, widths, reduced motion and console errors. Nothing keeps running."""
import mimetypes, os, sys
from playwright.sync_api import sync_playwright

ROOT = os.path.normpath(os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..', '..'))
OUT = sys.argv[1] if len(sys.argv) > 1 else None
fails, errors, checks = [], [], 0


def serve(route):
    fp = os.path.normpath(os.path.join(ROOT, route.request.url.split('hc.test', 1)[1].split('?')[0].split('#')[0].lstrip('/')))
    if not fp.startswith(ROOT) or not os.path.isfile(fp):
        return route.fulfill(status=404, body='not found')
    with open(fp, 'rb') as f:
        route.fulfill(status=200, body=f.read(), content_type=mimetypes.guess_type(fp)[0] or 'application/octet-stream')


def check(name, ok, extra=''):
    global checks
    checks += 1
    if not ok:
        fails.append(name)
        print('FAIL', name, extra)


def main():
    with sync_playwright() as p:
        b = p.chromium.launch(channel='chrome', headless=True)

        def page(q, w=1280, scheme='light', wait=1500, tz='Europe/Berlin', **kw):
            c = b.new_context(viewport={'width': w, 'height': 900}, color_scheme=scheme, device_scale_factor=2 if w < 500 else 1.5, timezone_id=tz, **kw)
            c.route('http://hc.test/**', serve)
            g = c.new_page()
            g.on('console', lambda m: errors.append(m.text) if m.type == 'error' else None)
            g.on('pageerror', lambda e: errors.append(str(e)))
            g.goto('http://hc.test/tests/frontend/harness-clock.html?' + q)
            g.wait_for_selector('.hc-bc, .hc-card .hc-btn')
            g.wait_for_timeout(wait)
            return g

        def shot(g, name):
            if OUT:
                g.screenshot(path=os.path.join(OUT, name + '.png'), full_page=True)

        for v in ('full', 'trip', 'few', 'empty'):
            for w in (1280, 390):
                for scheme, lang in (('light', 'de'), ('dark', 'it'), ('light', 'en'), ('dark', 'es')):
                    g = page('v=%s&lang=%s' % (v, lang), w, scheme, 700)
                    name = '%s-%d-%s-%s' % (v, w, scheme, lang)
                    check(name + ' no sideways scrolling', g.evaluate('document.documentElement.scrollWidth <= innerWidth'))
                    txt = g.locator('.hc-bc').inner_text()
                    check(name + ' no leftovers', not any(x in txt for x in ('clk.', '{', 'undefined', 'NaN')))
                    wide = g.evaluate("""[].map.call(document.querySelectorAll('.hc-bc-c1,.hc-bc-c2,.hc-bc-c3,.hc-bc-c4'), function (e) {
                        var r = e.getBBox(), y = r.y + r.height / 2 - 300; return Math.hypot(Math.max(300 - r.x, r.x + r.width - 300), y); }).filter(function (x) { return x > 122; })""")
                    check(name + ' text fits into the dial', wide == [], wide)
                    shot(g, name)
                    g.context.close()

        g = page('lang=en')
        get = lambda s: g.locator(s).text_content()
        check('finding', get('.hc-bc-find') == 'Your nights have moved 44 min later.', get('.hc-bc-find'))
        check('28 nights drawn', g.locator('.hc-bc-night').count() == 28)
        check('free nights have end points', g.locator('.hc-bc-night.is-free .hc-bc-end').count() == 16)
        label = g.get_attribute('.hc-bc-dial', 'aria-label')
        check('dial has a label', '24-hour dial' in label and '03:55' in label, label)
        g.focus('.hc-bc-range')
        for _ in range(12):
            g.keyboard.press('ArrowLeft')
        g.wait_for_timeout(600)
        check('slider moves the window', get('.hc-bc-ago') == '12 weeks back' and get('.hc-bc-c2') != '00:10–07:41', get('.hc-bc-ago') + get('.hc-bc-c2'))
        check('slider speaks', '2026-' in g.get_attribute('.hc-bc-range', 'aria-valuetext'))
        d = g.evaluate("""(function () { var e = document.querySelector('.hc-bc-range'), r = e.getBoundingClientRect(), x = document.querySelector('.hc-bc-cur').getBoundingClientRect();
            return Math.abs(r.left + 11 + (r.width - 22) * e.value / e.max - x.left - x.width / 2); })()""")
        check('thumb under the cursor', d < 2, d)
        g.click('.hc-bc-details summary')
        g.wait_for_timeout(100)
        check('table lists the nights of the window', g.locator('.hc-bc-table tbody tr').count() == g.locator('.hc-bc-night').count())
        shot(g, 'scrub')
        g.click('.hc-bc-play')
        g.wait_for_timeout(1000)
        check('play runs', g.get_attribute('.hc-bc-play', 'aria-label') == 'Pause')
        g.wait_for_timeout(8500)
        check('play stops at the end', get('.hc-bc-ago') == 'latest' and g.get_attribute('.hc-bc-play', 'aria-label') == 'Play the weeks')
        g.evaluate('HC.clockdial.destroy()')
        check('destroy', g.evaluate('HC.clockdial.S === null'))

        g = page('v=trip&lang=en', reduced_motion='reduce', tz='America/New_York')
        check('trip named and dashed', '7 nights in a row' in get('.hc-bc-notes') and g.locator('.hc-bc-night.is-aside').count() == 7)
        check('other device time named', 'This device is on another time' in get('.hc-bc-notes'))
        check('reduced motion', g.evaluate("document.getAnimations().filter(function (a) { return a.effect.target.closest('.hc-bc'); }).length") == 0)
        g = page('fail=1&lang=en')
        check('error offers a retry', 'Try again' in g.locator('#main').inner_text())
        if OUT:
            c = b.new_context(viewport={'width': 1600, 'height': 900}, color_scheme='dark', timezone_id='Europe/Berlin')
            c.clock.set_fixed_time('2026-12-22T21:40:00+01:00')
            c.route('http://hc.test/**', serve)
            g = c.new_page()
            g.on('pageerror', lambda e: errors.append(str(e)))
            g.goto('http://hc.test/docs/screenshots/src/store-clock.html')
            g.wait_for_selector('body[data-ready]')
            g.wait_for_timeout(1500)
            g.screenshot(path=os.path.join(OUT, 'store-clock.png'))
        b.close()
    check('no console errors', not errors, errors[:4])
    print('clock_check: %d checks, %d failed' % (checks, len(fails)))
    return 1 if fails else 0


if __name__ == '__main__':
    sys.exit(main())
