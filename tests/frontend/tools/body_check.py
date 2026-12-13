#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
"""
Opens tests/frontend/harness-body.html (real scripts and CSS, fake API, SYNTHETIC data from bin/demo-bodymap.php) in a headless Chrome and checks the
body map: 28 clickable areas, keyboard use of the panel, simulated saving, the film, states, languages, reduced motion, phone width, no console errors.
It also writes the screenshots docs/screenshots/body-*.png (retina 2x). No server is started: the fake host http://hc.test is served from the repository.

  php bin/demo-bodymap.php && python3 -I tests/frontend/tools/body_check.py [--out /tmp/hc-body] [--no-shots]
"""
import argparse, mimetypes, os, sys
from playwright.sync_api import sync_playwright

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), '..', '..', '..'))
ap = argparse.ArgumentParser()
ap.add_argument('--out', default='/tmp/hc-body')
ap.add_argument('--no-shots', action='store_true')
a = ap.parse_args()
os.makedirs(a.out, exist_ok=True)
SHOTS = os.path.join(ROOT, 'docs', 'screenshots')
fails, errors = [], []
def ok(c, m):
    print(('ok   ' if c else 'FAIL ') + m)
    if not c: fails.append(m)

def serve(route):
    path = route.request.url.split('hc.test', 1)[1].split('?')[0].split('#')[0]
    fp = os.path.normpath(os.path.join(ROOT, path.lstrip('/')))
    if not fp.startswith(ROOT) or not os.path.isfile(fp):
        return route.fulfill(status=404, body='not found')
    route.fulfill(status=200, body=open(fp, 'rb').read(), content_type=mimetypes.guess_type(fp)[0] or 'application/octet-stream')

with sync_playwright() as p:
    b = p.chromium.launch(channel='chrome', headless=True)
    def page(w=1280, h=1000, scale=1, **kw):
        ctx = b.new_context(viewport={'width': w, 'height': h}, device_scale_factor=scale, **kw)
        ctx.route('http://hc.test/**', serve)
        pg = ctx.new_page()
        pg.on('console', lambda m: errors.append(m.text) if m.type == 'error' else None)
        pg.on('pageerror', lambda e: errors.append(str(e)))
        return pg
    def open_(q='', **kw):
        pg = page(**kw); pg.goto(f'http://hc.test/tests/frontend/harness-body.html{q}'); pg.wait_for_selector('.hc-bd-stage', timeout=10000)
        pg.wait_for_selector('.hc-bd-fslider, .hc-bd-filmempty', timeout=10000); return pg
    idx = lambda pg: int(pg.locator('.hc-bd-fslider').input_value())
    shot = lambda target, name: None if a.no_shots else target.screenshot(path=os.path.join(SHOTS, name))

    # ---- the body: 28 areas, both views, buttons with names
    pg = open_('?lang=en')
    ok('Body map' in pg.locator('.hc-bd-map h2').inner_text(), 'title in English')
    regs = pg.evaluate("() => [...new Set([...document.querySelectorAll('.hc-bd-map [data-region]')].map(e => e.dataset.region))]")
    ok(len(regs) == 28, f'28 different areas in the body ({len(regs)})')
    vis = lambda: pg.evaluate("() => [...document.querySelectorAll('.hc-bd-map .hc-bd-r')].filter(e => getComputedStyle(e).visibility !== 'hidden').length")
    ok(vis() == 26, f'front view: 26 areas reachable ({vis()})')
    ok(pg.locator('.hc-bd-map .hc-bd-r[role=button][tabindex="0"]').count() == 52, 'every area is a button with tabindex (2 views x 26)')
    ok(pg.locator('.hc-bd-map .hc-bd-r').evaluate_all("els => els.every(e => e.getAttribute('aria-label'))"), 'every area has an aria-label')
    ok(pg.locator('[data-region=knee_l]').first.get_attribute('aria-label').startswith('Left knee'), 'knee_l is "Left knee"')
    kx = pg.evaluate("() => { const r = document.querySelector('.hc-bd-map .hc-bd-v-front [data-region=knee_l]').getBoundingClientRect(), s = document.querySelector('.hc-bd-map .hc-bd-svg').getBoundingClientRect(); return (r.left + r.width / 2) > (s.left + s.width / 2); }")
    ok(kx, "front view: the person's left knee is on the right of the screen")
    pg.get_by_role('button', name='Back', exact=True).first.click(); pg.wait_for_timeout(500)
    ok(vis() == 26 and pg.evaluate("() => document.querySelector('.hc-bd-map .hc-bd-svg').dataset.view") == 'back', 'back view: 26 areas reachable')
    kb = pg.evaluate("() => { const r = document.querySelector('.hc-bd-map .hc-bd-v-back [data-region=knee_l]').getBoundingClientRect(), s = document.querySelector('.hc-bd-map .hc-bd-svg').getBoundingClientRect(); return (r.left + r.width / 2) < (s.left + s.width / 2); }")
    ok(kb, "back view: the person's left knee is on the left of the screen")
    pg.get_by_role('button', name='Front', exact=True).first.click(); pg.wait_for_timeout(500)

    # ---- heat: glow, number, severity 9 pulses; periods
    ok(pg.locator('.hc-bd-map .hc-bd-v-front [data-region=head].is-hot').count() == 1, 'head is lit (7 days)')
    ok(pg.locator('.hc-bd-map .hc-bd-v-front [data-region=head]').first.get_attribute('aria-label') == 'Head, 8 out of 10', 'lit area says its number in the label')
    ok(pg.locator('.hc-bd-hi').count() >= 1 and pg.evaluate("() => getComputedStyle(document.querySelector('.hc-bd-hi')).animationName") == 'hc-bd-breathe', 'strong areas breathe')
    ok(pg.locator('.hc-bd-map .hc-bd-v-front .hc-bd-badge[visibility=visible]').count() == 1, 'only the lit area shows a number (7 days: head)')
    pg.get_by_role('button', name='90 days', exact=True).first.click(); pg.wait_for_timeout(300)
    ok(pg.locator('.hc-bd-map .hc-bd-v-front .hc-bd-badge[visibility=visible]').count() >= 3, '90 days: more areas lit')
    pg.get_by_role('button', name='Today', exact=True).first.click(); pg.wait_for_timeout(200)
    ok('level logged for today' in pg.locator('.hc-bd-legnote').inner_text(), 'Today: the legend says the number is today\'s level')
    pg.get_by_role('button', name='90 days', exact=True).first.click()

    # ---- keyboard: open the panel, close it, focus comes back
    pg.locator('.hc-bd-map .hc-bd-v-front [data-region=knee_l]').focus(); pg.keyboard.press('Enter'); pg.wait_for_timeout(200)
    ok(pg.locator('.hc-bd-panel[role=dialog]').is_visible() and pg.locator('.hc-bd-ptitle').inner_text() == 'Left knee', 'Enter on an area opens the panel')
    ok(pg.evaluate("() => document.activeElement.classList.contains('hc-bd-ptitle')"), 'focus moves into the panel')
    ok(pg.locator('.hc-bd-hist').count() == 1 and pg.locator('.hc-bd-panel .hc-bd-hb').count() >= 1, f"history bars of the area (30 days): {pg.locator('.hc-bd-panel .hc-bd-hb').count()}")
    ok(pg.locator('.hc-bd-numb').count() == 10 and pg.locator('.hc-bd-kind').count() == 5, '10 strength numbers and 5 types')
    pg.keyboard.press('Escape'); pg.wait_for_timeout(200)
    ok(pg.locator('.hc-bd-panel').count() == 0 and pg.evaluate("() => document.activeElement.dataset.region") == 'knee_l', 'Escape closes, focus returns to the area')
    pg.locator('.hc-bd-map .hc-bd-v-front [data-region=knee_r]').focus(); pg.keyboard.press('Space'); pg.wait_for_timeout(150)
    ok(pg.locator('.hc-bd-ptitle').inner_text() == 'Right knee', 'Space opens too (right knee)')

    # ---- simulated saving (today, no day sent), kinds, strength, note
    pg.get_by_role('radio', name='Tension').click(); pg.locator('.hc-bd-numb').nth(5).click()
    ok(pg.locator('.hc-bd-range').input_value() == '6' and pg.locator('.hc-bd-bignum').inner_text() == '6', 'tapping a number moves the slider and the big number')
    pg.locator('.hc-bd-note').fill('after the stairs'); pg.get_by_role('button', name='Save', exact=True).click(); pg.wait_for_timeout(600)
    posts = pg.evaluate('window.__posts')
    ok(len(posts) == 1 and posts[0] == {'region': 'knee_r', 'kind': 'tension', 'severity': 6, 'note': 'after the stairs'}, f'POST sent as in the contract: {posts}')
    ok(pg.locator('.hc-bd-panel').count() == 0 and pg.evaluate('window.__toasts') == ['Saved'], 'panel closed, toast shown')
    pg.get_by_role('button', name='7 days', exact=True).first.click(); pg.wait_for_timeout(200)
    ok(pg.locator('.hc-bd-map .hc-bd-v-front [data-region=knee_r]').first.get_attribute('aria-label') == 'Right knee, 6 out of 10', 'the map shows the saved entry')
    ok(pg.locator('.hc-bd-wbtn', has_text='Right knee').count() == 1, 'and the list under it')
    # an earlier day and "it is over"
    pg.locator('.hc-bd-wbtn', has_text='Right knee').click(); pg.wait_for_timeout(150)
    ok(pg.locator('.hc-bd-range').input_value() == '6' and pg.locator('.hc-bd-note').input_value() == 'after the stairs' and pg.locator('.hc-bd-kind[aria-checked=true]').inner_text() == 'Tension', 'reopening fills the form from the entry')
    ok(pg.locator('.hc-bd-day option').count() == 14, 'day picker: last 14 days')
    pg.get_by_role('button', name='It is over').click(); pg.wait_for_timeout(500)
    ok(pg.evaluate('window.__posts')[-1]['severity'] == 0, '"It is over" sends severity 0')
    pg.locator('.hc-bd-map .hc-bd-v-front [data-region=neck]').click(); pg.wait_for_timeout(100)
    ok(pg.locator('.hc-bd-actions .hc-btn-danger').count() == 1 and pg.locator('.hc-bd-actions .hc-btn-danger').is_hidden(), 'no delete button without an entry')
    pg.locator('.hc-bd-day').select_option(index=2); pg.get_by_role('button', name='Save', exact=True).click(); pg.wait_for_timeout(500)
    ok('day' in pg.evaluate('window.__posts')[-1], 'an earlier day is sent as "day"')
    pg.locator('.hc-bd-map .hc-bd-v-front [data-region=head]').click(); pg.wait_for_timeout(100)
    ok(pg.locator('.hc-bd-ongoing').is_visible(), 'an ongoing area says since when')
    pg.get_by_role('button', name='Delete entry').click(); pg.wait_for_timeout(500)
    ok(len(pg.evaluate('window.__deletes')) == 1, 'delete calls DELETE /api/body/{id}')

    # ---- the film
    pg = open_('?lang=en')
    n = int(pg.locator('.hc-bd-fslider').get_attribute('max')) + 1
    ok(n == 90 and pg.locator('.hc-bd-tlb').count() == 90, 'film: 90 days, one ribbon bar per day')
    pg.locator('.hc-bd-fslider').fill('0'); pg.wait_for_timeout(100)
    d0 = pg.locator('.hc-bd-fdate').inner_text()
    pg.locator('.hc-bd-play').click(); pg.wait_for_timeout(1500)
    ok(idx(pg) >= 3, f'play advances ({idx(pg)} days in 1.5 s)')
    ok(pg.locator('.hc-bd-play').get_attribute('aria-label') == 'Pause' and pg.locator('.hc-bd-fdate').inner_text() != d0, 'button turns to Pause, the date changes')
    pg.locator('.hc-bd-play').click(); at = idx(pg); pg.wait_for_timeout(500)
    ok(idx(pg) == at, 'pause holds the day')
    pg.locator('.hc-bd-filmfig [data-region].is-hot').count()
    pg.get_by_role('button', name='Next day').click(); ok(idx(pg) == at + 1, 'next day')
    pg.get_by_role('button', name='Previous day').click(); pg.get_by_role('button', name='Previous day').click(); ok(idx(pg) == at - 1, 'previous day')
    pg.locator('.hc-bd-filmtop').focus(); pg.locator('.hc-bd-play').focus(); pg.keyboard.press('ArrowRight'); ok(idx(pg) == at, 'arrow right steps a day')
    pg.keyboard.press('ArrowLeft'); ok(idx(pg) == at - 1, 'arrow left steps back')
    box = pg.locator('.hc-bd-ribbon').bounding_box()
    pg.mouse.click(box['x'] + box['width'] * 0.5, box['y'] + 30); pg.wait_for_timeout(120)
    ok(abs(idx(pg) - 45) <= 1, f'click on the ribbon jumps to the middle ({idx(pg)})')
    pg.mouse.move(box['x'] + 4, box['y'] + 30); pg.mouse.down(); pg.mouse.move(box['x'] + box['width'] * 0.25, box['y'] + 30, steps=6); pg.mouse.up(); pg.wait_for_timeout(100)
    ok(abs(idx(pg) - 22) <= 2, f'dragging scrubs ({idx(pg)})')
    pg.locator('.hc-bd-fslider').fill('0'); pg.wait_for_timeout(100)
    ok('left knee 8/10' in pg.locator('.hc-bd-fcap').inner_text(), 'first day in words: ' + pg.locator('.hc-bd-fcap').inner_text())
    ok(pg.locator('.hc-bd-filmfig .hc-bd-view.is-on .hc-bd-badge[visibility=visible]').count() >= 1 and pg.locator('.hc-bd-filmfig .hc-bd-svg').count() == 2, 'the film shows front and back and lights up an area')
    pg.get_by_role('button', name='30 days', exact=True).last.click(); pg.wait_for_function("() => document.querySelector('.hc-bd-fslider') && document.querySelector('.hc-bd-fslider').max === '29'", timeout=6000)
    ok(pg.locator('.hc-bd-play').get_attribute('aria-label') == 'Pause', 'changing the period starts the film')
    pg.get_by_role('button', name='1 year').click(); pg.wait_for_function("() => document.querySelector('.hc-bd-fslider') && document.querySelector('.hc-bd-fslider').max === '364'", timeout=6000)
    ok(pg.locator('.hc-bd-tlb').count() == 365, 'one year: 365 bars')
    pg.locator('.hc-bd-play').click(); pg.wait_for_timeout(200)
    # timers stop when the tab is left
    pg.evaluate('HC.body.destroy()'); i1 = idx(pg); pg.wait_for_timeout(700)
    ok(idx(pg) == i1, 'leaving the tab stops the film (no timers left)')

    # ---- states
    pe = open_('?none=1&notready=0')
    ok(pe.locator('.hc-bd-empty').is_visible() and 'still empty' in pe.locator('.hc-bd-empty').inner_text(), 'empty map: friendly invitation')
    ok(pe.locator('.hc-bd-flags').count() == 0, 'no flags without data')
    ok(pe.locator('.hc-bd-progbar').count() == 1 and 'more days with discomfort and 8 without' in pe.locator('.hc-bd-progtext').inner_text(), 'trigger detective collecting: progress text ' + pe.locator('.hc-bd-progtext').inner_text())
    ok(pe.locator('.hc-bd-filmempty').is_visible(), 'film: empty text')
    pe.get_by_role('button', name='Summary for the doctor').click(); pe.wait_for_selector('.hc-bd-report', timeout=5000)
    ok('Nothing logged' in pe.locator('.hc-bd-report').inner_text(), 'summary without data')
    pn = open_('?notready=1')
    ok(pn.locator('.hc-bd-progbar').get_attribute('aria-valuenow') == '81' and 'Fixed' or 'not a diagnosis' in pn.locator('.hc-bd-fixed').inner_text(), 'progress bar with a value + the fixed line')
    ok('A pattern in your data, not a diagnosis.' in pn.locator('.hc-bd-fixed').inner_text(), 'fixed line "not a diagnosis"')
    ok('3 more days with discomfort' in pn.locator('.hc-bd-progtext').inner_text(), 'only the missing kind of days is named')
    pt = open_('?lang=en')
    ok(pt.locator('.hc-bd-tr').count() == 4 and 'showed up on 16 of 22 days, against 2 of 68' in pt.locator('.hc-bd-tr').first.inner_text(), 'trigger sentences from the data')
    ok('A pattern in your data, not a diagnosis.' in pt.locator('.hc-bd-fixed').inner_text(), 'fixed line below the findings')
    ok(pt.locator('.hc-bd-flags').count() == 1 and 'does not diagnose' in pt.locator('.hc-bd-flags').inner_text(), 'strong head discomfort: neutral band with emergency advice')
    pf = open_('?flags=0'); ok(pf.locator('.hc-bd-flags').count() == 0, 'no band without flags')
    pf = page(); pf.goto('http://hc.test/tests/frontend/harness-body.html?fail=1'); pf.wait_for_function("() => /Error/.test(document.querySelector('#main').innerText)", timeout=8000)
    ok(pf.get_by_role('button', name='Try again').count() == 1, 'server error: text and retry button')
    ps = open_('?savefail=1'); ps.locator('.hc-bd-map .hc-bd-v-front [data-region=neck]').click(); ps.get_by_role('button', name='Save', exact=True).click(); ps.wait_for_timeout(400)
    ok('Pick a strength' in ps.locator('.hc-bd-err').inner_text() and ps.locator('.hc-bd-panel').is_visible(), 'a 400 answer is shown in the panel, the panel stays open')

    # ---- summary for the doctor
    pr = open_('?lang=en'); pr.get_by_role('button', name='Summary for the doctor').click(); pr.wait_for_selector('.hc-bd-table', timeout=5000)
    ok(pr.locator('.hc-bd-table tbody tr').count() == 4 and 'Left knee' in pr.locator('.hc-bd-table').inner_text(), 'report table: one row per area')
    ok('not a medical record or a diagnosis' in pr.locator('.hc-disclaimer').inner_text(), 'report disclaimer')
    pr.emulate_media(media='print'); pr.wait_for_timeout(100)
    ok(pr.locator('.hc-bd-map').is_hidden() and pr.locator('.hc-bd-film').is_hidden() and pr.locator('.hc-bd-report').is_visible() and pr.locator('.hc-bd-repbtn').is_hidden(), 'print: only the summary')
    pr.emulate_media(media='screen')

    # ---- languages
    for lang, title, aria in (('de', 'Körperkarte', 'Knie links'), ('it', 'Mappa del corpo', 'Ginocchio sinistro'), ('es', 'Mapa corporal', 'Rodilla izquierda')):
        pl = open_(f'?lang={lang}')
        ok(title in pl.locator('.hc-bd-map h2').inner_text(), f'{lang}: title "{title}"')
        ok(pl.locator('[data-region=knee_l]').first.get_attribute('aria-label').startswith(aria), f'{lang}: area label "{aria}"')
        ok('{' not in pl.locator('body').inner_text(), f'{lang}: no unfilled placeholders')
        pl.screenshot(path=f'{a.out}/lang-{lang}.png', full_page=True)

    # ---- the Today card
    pc = open_('?today=1&lang=en'); pc.wait_for_selector('.hc-bd-todaycard')
    pc.wait_for_function("() => document.querySelectorAll('.hc-bd-chip').length === 3 && document.querySelector('.hc-bd-chip').textContent === 'Lower back'", timeout=5000)
    ok(pc.locator('.hc-bd-todaycard h2').inner_text() == 'Anything hurting today?', 'Today card title')
    ok([c for c in pc.locator('.hc-bd-chip').all_inner_texts()] == ['Lower back', 'Head', 'Left knee'], 'three chips: the active areas first, then the default knee')
    pc.screenshot(path=f'{a.out}/today-card.png', clip={'x': 0, 'y': 0, 'width': 1280, 'height': 260})
    pc.locator('.hc-bd-chip').first.click(); ok(pc.evaluate('location.hash') == '#body', 'chip opens the Body tab')
    po = open_('?open=knee_l'); ok(po.locator('.hc-bd-ptitle').inner_text() == 'Left knee', 'tab opens with the area already chosen')

    # ---- the real app shell: the tab is registered
    psh = open_('?shell=1&tab=body'.replace('open_', ''), w=1280) if False else None
    psh = page(); psh.goto('http://hc.test/tests/frontend/harness-body.html?shell=1'); psh.wait_for_selector('.hc-bd-stage', timeout=10000)
    ok(psh.locator('.hc-tab').count() == 10 and psh.locator('.hc-tab[data-tab=body]').get_attribute('aria-selected') == 'true', 'app shell: 10 tabs, Body selected')
    ok(psh.locator('.hc-tab[data-tab=body] span').inner_text() == 'Body', 'tab label')

    # ---- reduced motion
    pm = open_('?lang=en', reduced_motion='reduce')
    ok(pm.evaluate("() => getComputedStyle(document.querySelector('.hc-bd-hi')).animationName") == 'none', 'reduced motion: nothing pulses')
    pm.get_by_role('button', name='Back', exact=True).first.click(); pm.wait_for_timeout(100)
    ok(pm.evaluate("() => getComputedStyle(document.querySelector('.hc-bd-v-back')).opacity") == '1', 'reduced motion: the flip is an instant change')
    pm.locator('.hc-bd-fslider').fill('0'); pm.locator('.hc-bd-play').click(); pm.wait_for_timeout(1500); ok(idx(pm) >= 1, 'reduced motion: the film still steps day by day')

    # ---- phone width 375
    def noscroll(pg, what):
        ow = pg.evaluate("() => ({sw: document.documentElement.scrollWidth, cw: document.documentElement.clientWidth})")
        ok(ow['sw'] <= ow['cw'] + 1, f"375 px: no sideways scrolling {what} ({ow['sw']} of {ow['cw']})")
    pp = page(375, 812, 2, is_mobile=True, has_touch=True); pp.goto('http://hc.test/tests/frontend/harness-body.html?shell=1&lang=en'); pp.wait_for_selector('.hc-bd-fslider', timeout=10000); pp.wait_for_timeout(500)
    noscroll(pp, 'on the tab')
    LABELS = "() => { const r = [...document.querySelectorAll('.hc-tab span')].map(s => { const g = document.createRange(); g.selectNodeContents(s); return g.getBoundingClientRect(); }); return r.every((x, i) => (i === 0 || r[i - 1].right <= x.left) && x.left >= 0 && x.right <= innerWidth); }"
    ok(pp.evaluate(LABELS), 'bottom tab bar: ten labels, none cut off, none touching its neighbour')
    pp.screenshot(path=f'{a.out}/mobile-tab.png', full_page=True)
    pp.locator('.hc-bd-map .hc-bd-v-front [data-region=head]').tap(); pp.wait_for_timeout(500)
    sheet = pp.locator('.hc-bd-panel').bounding_box()
    ok(sheet['y'] + sheet['height'] >= 805 and sheet['width'] >= 374, 'panel is a bottom sheet on a phone')
    ok(pp.locator('.hc-bd-backdrop').is_visible(), 'with a backdrop')
    noscroll(pp, 'with the sheet open')
    pp.keyboard.press('Escape'); pp.wait_for_timeout(300)
    pp.get_by_role('button', name='Summary for the doctor').click(); pp.wait_for_selector('.hc-bd-table'); pp.wait_for_timeout(300); noscroll(pp, 'with the summary open')
    ok(pp.evaluate("() => document.querySelector('.hc-bd-tablewrap').scrollWidth <= document.querySelector('.hc-bd-tablewrap').clientWidth + 1"), 'summary table is stacked, not scrolling, on a phone')
    for lang in ('de', 'it', 'es'):
        pq = page(375, 812, is_mobile=True, has_touch=True); pq.goto(f'http://hc.test/tests/frontend/harness-body.html?shell=1&lang={lang}'); pq.wait_for_selector('.hc-bd-fslider', timeout=10000)
        ok(pq.evaluate(LABELS), f'{lang}: tab labels do not touch at 375 px'); noscroll(pq, lang)

    # ---- screenshots for the docs (retina, clean crops)
    if not a.no_shots:
        pg = page(1280, 1100, 2); pg.goto('http://hc.test/tests/frontend/harness-body.html?lang=en'); pg.wait_for_selector('.hc-bd-fslider', timeout=10000)
        pg.get_by_role('button', name='90 days', exact=True).first.click(); pg.wait_for_timeout(300)
        pg.locator('.hc-bd-map .hc-bd-v-front [data-region=knee_l]').click(); pg.wait_for_timeout(500)
        pg.locator('.hc-bd-numb').nth(5).click(); pg.locator('.hc-bd-note').fill('after the fall on the stairs'); pg.wait_for_timeout(300)
        pg.wait_for_timeout(600); pg.locator('.hc-bd-map').screenshot(path=os.path.join(SHOTS, 'body-map.png'), animations='disabled')
        # film while playing, on a busy day
        busy = pg.evaluate("() => { const d = [...document.querySelectorAll('.hc-bd-tlb')]; return 0; }")
        pg.locator('.hc-bd-fslider').fill('50'); pg.locator('.hc-bd-play').click(); pg.wait_for_timeout(150)
        pg.locator('.hc-bd-play').click(); pg.wait_for_timeout(50)  # settle on the frame, then resume
        pg.get_by_role('button', name='1×').click(); pg.locator('.hc-bd-play').click(); pg.wait_for_timeout(120)
        ok(pg.locator('.hc-bd-play').get_attribute('aria-label') == 'Pause', 'screenshot of the film is taken while it plays')
        pg.locator('.hc-bd-film').screenshot(path=os.path.join(SHOTS, 'body-film.png')); pg.locator('.hc-bd-play').click()
        # trigger card + report (fresh page: nothing else open)
        pg = page(1280, 1100, 2); pg.goto('http://hc.test/tests/frontend/harness-body.html?lang=en'); pg.wait_for_selector('.hc-bd-fslider', timeout=10000)
        pg.get_by_role('button', name='Summary for the doctor').click(); pg.wait_for_selector('.hc-bd-table'); pg.wait_for_timeout(600)
        r = pg.evaluate("() => { const a = document.querySelector('.hc-bd-trig').getBoundingClientRect(), b = document.querySelector('.hc-bd-rep').getBoundingClientRect(); return {x: a.left + scrollX, y: a.top + scrollY, w: a.width, h: b.bottom - a.top}; }")
        pg.screenshot(path=os.path.join(SHOTS, 'body-triggers.png'), clip={'x': r['x'], 'y': r['y'], 'width': r['w'], 'height': r['h']}, full_page=True, animations='disabled')
        pm = page(375, 812, 2, is_mobile=True, has_touch=True); pm.goto('http://hc.test/tests/frontend/harness-body.html?shell=1&lang=en'); pm.wait_for_selector('.hc-bd-fslider', timeout=10000)
        pm.get_by_role('button', name='90 days', exact=True).first.click(); pm.wait_for_timeout(300)
        pm.locator('.hc-bd-map .hc-bd-v-front [data-region=knee_l]').tap(); pm.wait_for_timeout(600)
        pm.wait_for_timeout(500); pm.screenshot(path=os.path.join(SHOTS, 'body-mobile.png'), animations='disabled')
        pd = page(1280, 1100, 1); pd.goto('http://hc.test/tests/frontend/harness-body.html?theme=dark&lang=de'); pd.wait_for_selector('.hc-bd-fslider', timeout=10000)
        pd.get_by_role('button', name='90 Tage', exact=True).first.click(); pd.locator('.hc-bd-map .hc-bd-v-front [data-region=knee_l]').click(); pd.wait_for_timeout(500)
        pd.screenshot(path=f'{a.out}/dark.png', full_page=True)
    b.close()

real = [e for e in errors if 'Failed to load resource' not in e and 'status of 500' not in e and 'status of 400' not in e]
ok(real == [], 'no console errors' + (': ' + '; '.join(real[:3]) if real else ''))
print('\nall ok' if not fails else f'\n{len(fails)} FAILED')
sys.exit(1 if fails else 0)
