#!/usr/bin/env python3
"""Browser check for Turning points (needs Playwright + Chrome, `python3 -I tests/frontend/tools/turns_check.py`).
Serves the repo files at a fake host (http://hc.test), opens tests/frontend/harness-turns.html (fake API with the synthetic answer of
bin/demo-turns.php) and checks function, keyboard, languages, reduced motion, 375 px, steady / few data / empty / error states and console
errors. Screenshots go to docs/screenshots/turns-*.png. Nothing keeps running afterwards."""
import mimetypes, os, sys
from playwright.sync_api import sync_playwright

ROOT = os.path.normpath(os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..', '..'))
SHOTS = os.path.join(ROOT, 'docs', 'screenshots')
BASE = 'http://hc.test/tests/frontend/harness-turns.html'
fails, errors = [], []
checks = 0


def serve(route):
    path = route.request.url.split('hc.test', 1)[1].split('?')[0].split('#')[0]
    fp = os.path.normpath(os.path.join(ROOT, path.lstrip('/')))
    if not fp.startswith(ROOT) or not os.path.isfile(fp):
        return route.fulfill(status=404, body='not found')
    with open(fp, 'rb') as f:
        route.fulfill(status=200, body=f.read(), content_type=mimetypes.guess_type(fp)[0] or 'application/octet-stream')


def check(name, ok, extra=''):
    global checks
    checks += 1
    if not ok:
        fails.append(name + (' :: ' + str(extra) if extra else ''))
        print('FAIL', name, extra)


def main():
    os.makedirs(SHOTS, exist_ok=True)
    with sync_playwright() as p:
        b = p.chromium.launch(channel='chrome', headless=True)

        def page(w=1100, h=900, scale=1, **kw):
            ctx = b.new_context(viewport={'width': w, 'height': h}, device_scale_factor=scale, **kw)
            ctx.route('http://hc.test/**', serve)
            pg = ctx.new_page()
            pg.on('console', lambda m: errors.append(m.text) if m.type == 'error' else None)
            pg.on('pageerror', lambda e: errors.append(str(e)))
            return pg

        def open_(pg, q='', sel='.hc-tp-chart', wait=1200):
            pg.goto(BASE + '?' + q)
            pg.wait_for_selector(sel, timeout=8000)
            pg.wait_for_timeout(wait)

        # ---- 1. function (light) ----
        pg = page(1100, 900)
        open_(pg, 'theme=light')
        check('hero title', pg.locator('.hc-tp-hero h2').inner_text().strip() == 'Turning points', pg.locator('.hc-tp-hero h2').inner_text())
        check('hero count is 11', pg.locator('.hc-tp-count-n').inner_text().strip() == '11', pg.locator('.hc-tp-count-n').inner_text())
        check('count word matches', 'turning points found' in pg.locator('.hc-tp-count').inner_text())
        check('spotlight card present with delta', pg.locator('.hc-tp-spot').count() == 1 and pg.locator('.hc-tp-spot-delta').inner_text().startswith('+47 min'), pg.locator('.hc-tp-spot-delta').inner_text())
        check('spotlight chart has step line and one marker', pg.locator('.hc-tp-spot .hc-tp-step-line').count() == 1 and pg.locator('.hc-tp-spot .hc-tp-marker').count() == 1)
        check('spotlight confidence chip', pg.locator('.hc-tp-spot .hc-tp-conf').inner_text().strip() == 'Very clear')
        check('explorer has 6 metric chips', pg.locator('.hc-tp-explorer button.hc-tp-chip').count() == 6, pg.locator('.hc-tp-explorer button.hc-tp-chip').count())
        check('first chip pressed', pg.locator('.hc-tp-chip[aria-pressed=true]').count() == 1)
        check('explorer chart has role img + label', pg.locator('.hc-tp-exp svg.hc-tp-chart[role=img]').count() == 1 and len(pg.locator('.hc-tp-exp svg.hc-tp-chart').get_attribute('aria-label') or '') > 30)
        check('changes list rendered', pg.locator('.hc-tp-changes .hc-tp-ch').count() >= 1)
        check('method card with privacy line', pg.locator('.hc-tp-method').count() == 1 and 'sent to no AI' in pg.locator('.hc-tp-method').inner_text())
        check('no horizontal scroll (desktop)', pg.evaluate('document.documentElement.scrollWidth <= window.innerWidth'))
        calls = pg.evaluate('window.__calls')
        check('only GET /api/turns', [c for c in calls if '/api/' in c] == ['GET /apps/healthcheck/api/turns'], calls)
        pg.screenshot(path=os.path.join(SHOTS, 'turns-light.png'), full_page=True)

        # ---- 2. pick another metric (hrv: 3 turning points) ----
        pg.locator('button.hc-tp-chip[data-key=hrv]').click()
        pg.wait_for_timeout(700)
        check('hrv selected', pg.locator('button.hc-tp-chip[data-key=hrv]').get_attribute('aria-pressed') == 'true')
        check('focus stays on chosen chip', pg.evaluate("document.activeElement && document.activeElement.getAttribute('data-key')") == 'hrv')
        check('hrv chart has 3 markers', pg.locator('.hc-tp-exp .hc-tp-marker').count() == 3, pg.locator('.hc-tp-exp .hc-tp-marker').count())
        check('hrv changes list has 3 items', pg.locator('.hc-tp-changes .hc-tp-ch').count() == 3)
        check('hrv stats: 3 turning points', '3' in pg.locator('.hc-tp-stats').inner_text())
        check('changes list newest first', '2026-11-16' in pg.locator('.hc-tp-changes li').first.inner_text(), pg.locator('.hc-tp-changes li').first.inner_text()[:80])
        txt = pg.locator('.hc-tp').inner_text()
        check('no raw keys / undefined / NaN', 'tp.' not in txt and '{' not in txt and 'undefined' not in txt and 'NaN' not in txt)
        pg.screenshot(path=os.path.join(SHOTS, 'turns-detail.png'), full_page=True)

        # keyboard: Tab moves between chips with a visible ring, Space picks one
        pg.locator('button.hc-tp-chip[data-key=hrv]').focus()
        pg.keyboard.press('Tab')
        ring = pg.evaluate("getComputedStyle(document.activeElement).outlineStyle")
        check('focus ring visible on next chip', 'hc-tp-chip' in pg.evaluate("document.activeElement.className") and ring != 'none', ring)
        pg.keyboard.press('Tab')
        pg.keyboard.press('Tab')
        check('Tab reaches weight chip', pg.evaluate("document.activeElement.getAttribute('data-key')") == 'weight', pg.evaluate("document.activeElement.getAttribute('data-key')"))
        pg.keyboard.press('Space')
        pg.wait_for_timeout(500)
        check('Space activates chip', pg.locator('button.hc-tp-chip[data-key=weight]').get_attribute('aria-pressed') == 'true')
        check('weight list shows percent change', '% change' in pg.locator('.hc-tp-changes').inner_text(), pg.locator('.hc-tp-changes').inner_text()[:120])

        # ---- 3. entry cards Today + More ----
        pg = page(1100, 900)
        open_(pg, 'theme=light&today=1&more=1')
        check('Today card shows recent turning point', pg.locator('#today a.hc-tp-mini.is-recent').count() == 1 and 'Recent turning point' in pg.locator('#today').inner_text(), pg.locator('#today').inner_text())
        check('Today card links to #turns', pg.locator('#today a.hc-tp-mini').get_attribute('href') == '#turns')
        check('Today card names the metric and delta', 'Heart rate variability: +14 ms' in pg.locator('#today').inner_text(), pg.locator('#today').inner_text())
        check('Today card says +1 more', '+1 more in the last 45 days' in pg.locator('#today').inner_text(), pg.locator('#today').inner_text())
        check('More card exists', pg.locator('#more a.hc-tp-mini.hc-tp-more').count() == 1 and 'Turning points' in pg.locator('#more').inner_text())

        # ---- 4. dark mode ----
        pg = page(1100, 900)
        open_(pg, 'theme=dark')
        bg = pg.evaluate("getComputedStyle(document.body).backgroundColor")
        check('dark background', bg != 'rgb(255, 255, 255)', bg)
        pg.screenshot(path=os.path.join(SHOTS, 'turns-dark.png'), full_page=True)

        # ---- 5. mobile 375 px dark, whole shell ----
        pg = page(375, 812, 2, is_mobile=True, has_touch=True)
        open_(pg, 'theme=dark&lang=de&shell=1&tab=turns')
        check('mobile shell: no horizontal scroll', pg.evaluate('document.documentElement.scrollWidth <= window.innerWidth + 1'), pg.evaluate('document.documentElement.scrollWidth'))
        check('mobile shell: German title', pg.locator('.hc-tp-hero h2').inner_text().strip() == 'Wendepunkte', pg.locator('.hc-tp-hero h2').inner_text())
        small = pg.evaluate("[].filter.call(document.querySelectorAll('.hc-tp-chip'),function(e){var r=e.getBoundingClientRect();return r.height<44||r.width<44}).length")
        check('mobile: chips >= 44 px', small == 0, small)
        pg.screenshot(path=os.path.join(SHOTS, 'turns-mobile-dark.png'), full_page=True)

        # ---- 6. languages ----
        for lang, title in (('de', 'Wendepunkte'), ('en', 'Turning points'), ('it', 'Svolte'), ('es', 'Puntos de inflexión')):
            pg = page(1100, 900)
            open_(pg, 'lang=' + lang)
            check('lang ' + lang + ' title', pg.locator('.hc-tp-hero h2').inner_text().strip() == title, pg.locator('.hc-tp-hero h2').inner_text())
            txt = pg.locator('.hc-tp').inner_text()
            check('lang ' + lang + ' no raw keys / placeholders', 'tp.' not in txt and '{' not in txt and 'undefined' not in txt and 'NaN' not in txt, txt[:120])
            if lang == 'it':
                pg.screenshot(path=os.path.join(SHOTS, 'turns-it.png'), full_page=True)

        # ---- 7. reduced motion: nothing animated ----
        pg = page(1100, 900, reduced_motion='reduce')
        open_(pg, 'theme=light')
        anim = pg.evaluate("[].filter.call(document.querySelectorAll('.hc-tp *, .hc-tp'),function(e){var s=getComputedStyle(e);var a=s.animationName;return a&&a!=='none'&&s.display!=='none'&&e.offsetParent!==null}).length")
        check('reduced motion: no running animation', anim == 0, anim)
        check('reduced motion: step line still drawn', pg.locator('.hc-tp-step-line').count() >= 1)
        # with motion: one-shot animations
        pg = page(1100, 900)
        open_(pg, 'theme=light')
        it = pg.evaluate("[].map.call(document.querySelectorAll('.hc-tp-step-anim, .hc-tp-marker-in'),function(e){return getComputedStyle(e).animationIterationCount})")
        check('motion: animations run once', len(it) > 0 and set(it) == {'1'}, set(it))

        # ---- 8. states: steady, few data, empty, error ----
        pg = page(1100, 900)
        open_(pg, 'v=steady')
        t = pg.locator('.hc-tp').inner_text()
        check('steady: zero turning points worded neutrally', 'No sustained change' in t, t[:200])
        check('steady: no spotlight', pg.locator('.hc-tp-spot').count() == 0)
        check('steady: chips say Steady', pg.locator('.hc-tp-chip').all_inner_texts() and all('Steady' in x for x in pg.locator('.hc-tp-chip').all_inner_texts()), pg.locator('.hc-tp-chip').all_inner_texts())
        check('steady: explorer note', 'No sustained shift' in pg.locator('.hc-tp-exp').inner_text())
        check('steady: no markers', pg.locator('.hc-tp-marker').count() == 0)
        pg.screenshot(path=os.path.join(SHOTS, 'turns-steady.png'), full_page=True)

        pg = page(1100, 900)
        open_(pg, 'v=short')
        t = pg.locator('.hc-tp-hero').inner_text()
        check('short: honest wait text', 'more weeks of data' in t and '17' in t, t[:240])
        check('short: no spotlight, no markers', pg.locator('.hc-tp-spot').count() == 0 and pg.locator('.hc-tp-marker').count() == 0)
        check('short: explorer says how many weeks so far', 'Only 14 weeks of data so far' in pg.locator('.hc-tp-exp').inner_text(), pg.locator('.hc-tp-exp').inner_text()[:160])
        pg.screenshot(path=os.path.join(SHOTS, 'turns-few-data.png'), full_page=True)

        pg = page(1100, 900)
        open_(pg, 'v=empty&today=1&more=1', sel='.hc-tp-hero')
        pg.wait_for_timeout(500)
        t = pg.locator('.hc-tp').inner_text()
        check('empty: honest empty state', 'As soon as your daily data arrives' in t, t[:160])
        check('empty: method card still shown', pg.locator('.hc-tp-method').count() == 1)
        check('empty: no chart, no explorer, no spotlight, no Today card', pg.locator('.hc-tp-chart').count() == 0 and pg.locator('.hc-tp-explorer').count() == 0 and pg.locator('.hc-tp-spot').count() == 0 and pg.locator('#today .hc-tp-mini').count() == 0)
        check('empty: More card still there', pg.locator('#more a.hc-tp-mini').count() == 1)

        pg = page(1100, 900)
        open_(pg, 'v=partial')
        check('partial: missing metric listed', 'No data yet for: Heart rate variability' in pg.locator('.hc-tp-missing').inner_text(), pg.locator('.hc-tp-missing').inner_text())
        check('partial: hrv chip says No data', 'No data' in pg.locator('button.hc-tp-chip[data-key=hrv]').inner_text())
        pg.locator('button.hc-tp-chip[data-key=hrv]').click()
        pg.wait_for_timeout(300)
        check('partial: hrv explorer has no chart, honest note', pg.locator('.hc-tp-exp .hc-tp-chart').count() == 0 and 'No usable readings' in pg.locator('.hc-tp-exp').inner_text(), pg.locator('.hc-tp-exp').inner_text()[:160])
        pg.screenshot(path=os.path.join(SHOTS, 'turns-partial.png'), full_page=True)

        pg = page(1100, 900)
        open_(pg, 'fail=1&today=1', sel='button.hc-btn')
        check('error: retry offered in the page', pg.locator('#main .hc-tp-err button.hc-btn', has_text='Try again').count() == 1, pg.locator('#main').inner_text()[:160])
        check('error: Today card dropped silently', pg.locator('#today .hc-tp-mini').count() == 0)
        pg.locator('#main .hc-tp-err button.hc-btn').click()
        pg.wait_for_selector('#main .hc-tp-err button.hc-btn', timeout=4000)
        check('error: retry asks again', sum(1 for c in pg.evaluate('window.__calls') if 'api/turns' in c) == 3, pg.evaluate('window.__calls'))
        b.close()

    real = [e for e in errors if '500' not in e and 'Failed to load resource' not in e]
    check('no console errors', not real, real[:5])
    print('turns_check: %d checks, %d failed, %d console errors (%d expected from the error-state test)' % (checks, len(fails), len(real), len(errors) - len(real)))
    return 1 if fails else 0


if __name__ == '__main__':
    sys.exit(main())
