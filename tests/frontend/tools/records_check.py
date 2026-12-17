#!/usr/bin/env python3
"""Browser check for Personal bests (needs Playwright + Chrome, `python3 -I tests/frontend/tools/records_check.py`).
Serves the repo files at a fake host (http://hc.test), opens tests/frontend/harness-records.html (fake API with the synthetic answer of
bin/demo-records.php) and checks function, keyboard, languages, reduced motion, 375 px, empty and error states and console errors.
Screenshots go to docs/screenshots/records-*.png. Nothing keeps running afterwards."""
import mimetypes, os, sys
from playwright.sync_api import sync_playwright

ROOT = os.path.normpath(os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..', '..'))
SHOTS = os.path.join(ROOT, 'docs', 'screenshots')
BASE = 'http://hc.test/tests/frontend/harness-records.html'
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

        def open_(pg, q='', sel='.hc-rc-grid'):
            pg.goto(BASE + '?' + q)
            pg.wait_for_selector(sel, timeout=8000)
            pg.wait_for_timeout(1900)  # the sparkle runs once, 1.5 s

        # ---- 1. function (light) ----
        pg = page(1100, 900)
        open_(pg, 'theme=light&today=1&more=1')
        n_med = pg.locator('button.hc-rc-medal').count()
        check('13 medals', n_med == 13, n_med)
        check('hero count is a number', pg.locator('.hc-rc-count-n').inner_text().strip().isdigit(), pg.locator('.hc-rc-count-n').inner_text())
        n_new = pg.locator('.hc-rc-medal.is-new').count()
        check('new medals carry the word NEW', n_new >= 3 and pg.locator('.hc-rc-medal.is-new .hc-rc-badge').count() == n_new and all(t.strip().endswith('NEW') for t in pg.locator('.hc-rc-badge').all_inner_texts()), n_new)
        check('new medals have confetti pieces, others none', pg.locator('.hc-rc-medal.is-new .hc-rc-cf').count() > 10 and pg.locator('.hc-rc-medal:not(.is-new) .hc-rc-cf').count() == 0)
        check('weight is a plain fact (no badge, no confetti)', pg.locator('.hc-rc-medal.is-neutral .hc-rc-badge').count() == 0)
        check('today card shows a line', 'New personal best' in pg.locator('.hc-rc-mini.is-new').inner_text())
        check('more card exists', pg.locator('#more a.hc-rc-mini').count() == 1)
        check('milestones: one card, 5 ladders with progressbars', pg.locator('.hc-rc-mscard').count() == 1 and pg.locator('.hc-rc-ms').count() == 5 and pg.locator('.hc-rc-ms [role=progressbar]').count() == 5, pg.locator('.hc-rc-ms [role=progressbar]').count())
        check('milestone eta text', 'average of the last 90 days' in pg.locator('.hc-rc-eta').first.inner_text())
        check('milestone chips with check', pg.locator('.hc-rc-chip .hc-rc-check').count() > 10)
        check('privacy line', 'sent to an AI' in pg.locator('.hc-rc-privacy').inner_text())
        calls = pg.evaluate('window.__calls')
        check('only GET /api/records (and no other request)', [c for c in calls if '/api/' in c] == ['GET /apps/healthcheck/api/records'] or all(c.startswith('GET') and 'records' in c for c in calls if '/api/' in c), calls)
        # no horizontal overflow
        check('no horizontal scroll (desktop)', pg.evaluate('document.documentElement.scrollWidth <= window.innerWidth'))
        # ---- 2. detail via click ----
        pg.locator('button.hc-rc-medal[data-key=rhr_low]').click()
        pg.wait_for_selector('.hc-rc-detail', timeout=4000)
        check('detail title focused', pg.evaluate("document.activeElement && document.activeElement.id") == 'hc-rc-dh')
        check('detail has staircase svg with role img', pg.locator('.hc-rc-detail svg.hc-rc-stair[role=img]').count() == 1)
        check('detail has ten best', pg.locator('.hc-rc-top10 li').count() == 10, pg.locator('.hc-rc-top10 li').count())
        check('detail has rule text', '30 to 110' in pg.locator('.hc-rc-detail').inner_text())
        check('detail shows tie rule', 'earlier day keeps the record' in pg.locator('.hc-rc-detail').inner_text())
        pg.screenshot(path=os.path.join(SHOTS, 'records-detail.png'), full_page=True)
        pg.keyboard.press('Escape')
        pg.wait_for_selector('.hc-rc-grid', timeout=4000)
        check('Escape returns to the board', pg.locator('button.hc-rc-medal').count() == 13)
        pg.screenshot(path=os.path.join(SHOTS, 'records-light.png'), full_page=True)

        # ---- 3. keyboard: Tab to a medal, Enter opens, back button returns ----
        pg.locator('button.hc-rc-medal').first.focus()
        pg.keyboard.press('Tab')
        focused = pg.evaluate("document.activeElement.className")
        check('Tab moves between medals', 'hc-rc-medal' in focused, focused)
        ring = pg.evaluate("getComputedStyle(document.activeElement).outlineStyle")
        check('focus ring visible', ring != 'none', ring)
        pg.keyboard.press('Enter')
        pg.wait_for_selector('.hc-rc-detail', timeout=4000)
        check('Enter opens detail', pg.locator('.hc-rc-detail').count() == 1)
        pg.locator('.hc-rc-back').click()
        pg.wait_for_selector('.hc-rc-grid', timeout=4000)
        check('back button returns, focus on the medal again', pg.evaluate("document.activeElement.classList.contains('hc-rc-medal')"), pg.evaluate("document.activeElement.className"))
        pg.keyboard.press('Space') if False else None
        labels = pg.locator('button.hc-rc-medal').evaluate_all('els => els.map(e => e.getAttribute("aria-label") || "")')
        check('every medal has a full aria-label', all(len(x) > 25 for x in labels))
        check('new medals say so in the label (not only colour)', sum(1 for x in labels if 'New record' in x) == n_new)
        check('progressbars have name and values', pg.locator('[role=progressbar][aria-label][aria-valuenow][aria-valuemin][aria-valuemax]').count() == 5)

        # ---- 4. dark mode ----
        pg = page(1100, 900)
        open_(pg, 'theme=dark')
        bg = pg.evaluate("getComputedStyle(document.body).backgroundColor")
        check('dark background', bg != 'rgb(255, 255, 255)', bg)
        check('badge stays gold with dark ink', pg.evaluate("getComputedStyle(document.querySelector('.hc-rc-badge')).color") == 'rgb(59, 42, 0)')
        pg.screenshot(path=os.path.join(SHOTS, 'records-dark.png'), full_page=True)

        # ---- 5. mobile 375 px dark, whole shell ----
        pg = page(375, 812, 2, is_mobile=True, has_touch=True)
        open_(pg, 'theme=dark&lang=de&shell=1&tab=records')
        check('mobile: no horizontal scroll', pg.evaluate('document.documentElement.scrollWidth <= window.innerWidth + 1'), pg.evaluate('document.documentElement.scrollWidth'))
        check('mobile: two columns', pg.evaluate("(function(){var r=[].map.call(document.querySelectorAll('.hc-rc-cell'),function(e){return Math.round(e.getBoundingClientRect().left)});return new Set(r).size})()") == 2)
        check('mobile: German title', pg.locator('.hc-rc-hero h2').inner_text().strip() == 'Rekorde', pg.locator('.hc-rc-hero h2').inner_text())
        small = pg.evaluate("[].filter.call(document.querySelectorAll('.hc-rc-medal'),function(e){var r=e.getBoundingClientRect();return r.height<44||r.width<44}).length")
        check('mobile: touch targets >= 44 px', small == 0, small)
        pg.screenshot(path=os.path.join(SHOTS, 'records-mobile-dark.png'), full_page=True)
        pg.locator('button.hc-rc-medal[data-key=streak_steps]').scroll_into_view_if_needed()
        pg.locator('button.hc-rc-medal[data-key=streak_steps]').click()
        pg.wait_for_selector('.hc-rc-detail', timeout=4000)
        check('mobile detail: no horizontal scroll', pg.evaluate('document.documentElement.scrollWidth <= window.innerWidth + 1'))

        # ---- 6. languages ----
        for lang, title, new in (('de', 'Rekorde', 'NEU'), ('it', 'Record personali', 'NUOVO'), ('es', 'Récords', 'NUEVO'), ('en', 'Personal bests', 'NEW')):
            pg = page(1100, 900)
            open_(pg, 'lang=' + lang)
            check('lang ' + lang + ' title', pg.locator('.hc-rc-hero h2').inner_text().strip() == title, pg.locator('.hc-rc-hero h2').inner_text())
            check('lang ' + lang + ' badge', any(new in t for t in pg.locator('.hc-rc-badge').all_inner_texts()))
            txt = pg.locator('.hc-rc').inner_text()
            check('lang ' + lang + ' no raw keys / placeholders', 'rc.' not in txt and '{' not in txt and 'undefined' not in txt and 'NaN' not in txt, txt[:120])

        # ---- 7. reduced motion: nothing animated ----
        pg = page(1100, 900, reduced_motion='reduce')
        open_(pg, 'theme=light')
        anim = pg.evaluate("[].filter.call(document.querySelectorAll('.hc-rc *, .hc-rc'),function(e){var s=getComputedStyle(e);var a=s.animationName;return a&&a!=='none'&&s.display!=='none'&&e.offsetParent!==null}).length")
        check('reduced motion: no running animation', anim == 0, anim)
        check('reduced motion: new medals still marked with the word', pg.locator('.hc-rc-medal.is-new .hc-rc-badge').count() >= 3)
        check('reduced motion: no confetti visible', pg.evaluate("[].every.call(document.querySelectorAll('.hc-rc-confetti'),function(e){return getComputedStyle(e).display==='none'})"))
        # with motion: animations are one-shot
        pg = page(1100, 900)
        open_(pg, 'theme=light')
        it = pg.evaluate("[].map.call(document.querySelectorAll('.hc-rc-cf'),function(e){return getComputedStyle(e).animationIterationCount})")
        check('motion: sparkle runs once', len(it) > 0 and set(it) == {'1'}, set(it))

        # ---- 8. states: few data, nothing new, empty, error ----
        pg = page(1100, 900)
        open_(pg, 'v=short')
        t = pg.locator('.hc-rc').inner_text()
        check('short: honest hint with days to go', 'more days with data until records mean something' in t, t[:300])
        check('short: no NEW badge, no confetti', pg.locator('.hc-rc-badge').count() == 0 and pg.locator('.hc-rc-cf').count() == 0)
        pg.screenshot(path=os.path.join(SHOTS, 'records-few-data.png'), full_page=False)
        pg = page(1100, 900)
        open_(pg, 'v=quiet&today=1', sel='.hc-rc-board')
        check('quiet: zero count worded kindly', 'No record fell' in pg.locator('.hc-rc').inner_text())
        check('quiet: Today card absent', pg.locator('#today .hc-rc-mini').count() == 0)
        pg = page(1100, 900)
        open_(pg, 'v=empty&today=1', sel='.hc-rc-hero')
        check('empty: honest empty state', 'As soon as there is data' in pg.locator('.hc-rc').inner_text())
        check('empty: no medals', pg.locator('button.hc-rc-medal').count() == 0 and pg.locator('#today .hc-rc-mini').count() == 0)
        pg = page(1100, 900)
        open_(pg, 'fail=1', sel='button.hc-btn')
        check('error: retry offered, shown in the page', pg.locator('#main button.hc-btn', has_text='Try again').count() == 1, pg.locator('#main').inner_text()[:200])
        pg.locator('#main button.hc-btn').click()
        pg.wait_for_timeout(400)
        check('error: retry asks again', sum(1 for c in pg.evaluate('window.__calls') if 'api/records' in c) == 2)
        b.close()

    real = [e for e in errors if '500' not in e and 'Failed to load resource' not in e]
    check('no console errors', not real, real[:5])
    print('records_check: %d checks, %d failed, %d console errors (%d expected from the error-state test)' % (checks, len(fails), len(real), len(errors) - len(real)))
    return 1 if fails else 0


if __name__ == '__main__':
    sys.exit(main())
