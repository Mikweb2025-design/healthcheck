#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
"""
Opens tests/frontend/harness-prevent.html (real scripts and CSS, fake API, SYNTHETIC data from bin/demo-prevent.php, fixed date 2026-12-17) in a headless
Chrome and checks "Check-ups & vaccinations": ring and counters, the timeline, "Done today", date picker, history, edit, delete, add by preset and custom,
reminder settings, the vaccination record (preview, print media, PDF), keyboard use, four languages, reduced motion, phone width, text contrast measured in
the browser (light, dark, phone), the Today/More cards, the app shell and no console errors. It also writes docs/screenshots/prevent-*.png.
No server is started: the fake host http://hc.test is served from the repository.

  php bin/demo-prevent.php && python3 -I tests/frontend/tools/prevent_check.py [--out /tmp/hc-prevent] [--no-shots]
"""
import argparse, mimetypes, os, re, sys
from playwright.sync_api import sync_playwright

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), '..', '..', '..'))
ap = argparse.ArgumentParser()
ap.add_argument('--out', default='/tmp/hc-prevent')
ap.add_argument('--no-shots', action='store_true')
a = ap.parse_args()
os.makedirs(a.out, exist_ok=True)
SHOTS = os.path.join(ROOT, 'docs', 'screenshots')
URL = 'http://hc.test/tests/frontend/harness-prevent.html'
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

# text contrast measured in the page: every visible text node of the view against the colour it really sits on (alpha composited up the tree)
CONTRAST = """() => {
  const parse = (s) => { let m = /^rgba?\\(([^)]+)\\)$/.exec(s); if (m) { const p = m[1].split(/[ ,\\/]+/).filter(Boolean).map(Number); return [p[0], p[1], p[2], p.length > 3 ? p[3] : 1]; }
    m = /^color\\(srgb ([^)]+)\\)$/.exec(s); if (m) { const p = m[1].split(/[ \\/]+/).filter(Boolean).map(Number); return [p[0] * 255, p[1] * 255, p[2] * 255, p.length > 3 ? p[3] : 1]; } return null; };
  const over = (f, b) => [0, 1, 2].map((i) => f[i] * f[3] + b[i] * (1 - f[3]));
  const bgOf = (el) => { const stack = []; for (let e = el; e; e = e.parentElement) { const c = parse(getComputedStyle(e).backgroundColor); if (c && c[3] > 0) { stack.push(c); if (c[3] >= 1) { break; } } }
    let base = [255, 255, 255]; for (let i = stack.length - 1; i >= 0; i--) { base = over(stack[i], base.concat([1])); } return base; };
  const lum = (c) => { const f = c.map((v) => { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); }); return 0.2126 * f[0] + 0.7152 * f[1] + 0.0722 * f[2]; };
  const ratio = (a, b) => { const x = lum(a), y = lum(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); };
  const out = []; const seen = new Set();
  document.querySelectorAll('.hc-pv *').forEach((el) => {
    if (el.closest('svg') && el.tagName !== 'text') { return; }
    const own = [...el.childNodes].filter((n) => n.nodeType === 3 && n.textContent.trim()).length; if (!own) { return; }
    const cs = getComputedStyle(el); if (cs.backgroundImage !== 'none') { return; } if (cs.visibility === 'hidden' || cs.display === 'none' || el.offsetParent === null && el.tagName !== 'text') { return; }
    const col = parse(el.tagName === 'text' ? cs.fill : cs.color); if (!col) { return; }
    const fg = col[3] < 1 ? over(col, bgOf(el).concat([1])) : col.slice(0, 3);
    const r = ratio(fg, bgOf(el)); const big = parseFloat(cs.fontSize) >= 24 || (parseFloat(cs.fontSize) >= 18.66 && parseInt(cs.fontWeight, 10) >= 700);
    const key = el.className + '|' + r.toFixed(2); if (seen.has(key)) { return; } seen.add(key);
    out.push({ cls: String(el.className && el.className.baseVal !== undefined ? el.className.baseVal : el.className).slice(0, 50), text: el.textContent.trim().slice(0, 28), ratio: r, min: big ? 3 : 4.5 });
  });
  return out;
}"""

with sync_playwright() as p:
    b = p.chromium.launch(channel='chrome', headless=True)
    def page(w=1280, h=1000, scale=1, **kw):
        ctx = b.new_context(viewport={'width': w, 'height': h}, device_scale_factor=scale, **kw)
        ctx.route('http://hc.test/**', serve)
        pg = ctx.new_page()
        pg.on('console', lambda m: errors.append(m.text) if m.type == 'error' else None)
        pg.on('pageerror', lambda e: errors.append(str(e)))
        pg.dm = {'accept': True, 'msgs': []}
        pg.on('dialog', lambda d: (pg.dm['msgs'].append(d.message), d.accept() if pg.dm['accept'] else d.dismiss()))
        return pg
    def open_(q='', w=1280, h=1000, scale=1, **kw):
        pg = page(w, h, scale, **kw); pg.goto(URL + q); pg.wait_for_selector('.hc-pv-hero, .hc-pv-loading ~ *', timeout=10000); pg.wait_for_selector('.hc-pv-hero', timeout=10000); pg.wait_for_timeout(1200); return pg
    names = lambda pg: pg.locator('.hc-pv-item .hc-pv-name').all_inner_texts()
    item = lambda pg, name: pg.locator('.hc-pv-item', has=pg.locator('.hc-pv-name', has_text=name))
    posts = lambda pg: pg.evaluate('window.__posts')
    shot = lambda target, name, **kw: None if a.no_shots else target.screenshot(path=os.path.join(SHOTS, name), **kw)
    def contrast(pg, label):
        rows = pg.evaluate(CONTRAST)
        low = [r for r in rows if r['ratio'] < r['min']]
        ok(len(rows) > 25 and not low, f"{label}: {len(rows)} text styles measured, all at least AA" + ('' if not low else ': ' + '; '.join(f"{r['cls']} '{r['text']}' {r['ratio']:.2f}" for r in low[:5])))
    def noscroll(pg, what):
        ow = pg.evaluate("() => ({sw: document.documentElement.scrollWidth, cw: document.documentElement.clientWidth})")
        ok(ow['sw'] <= ow['cw'] + 1, f"375 px: no sideways scrolling {what} ({ow['sw']} of {ow['cw']})")

    # ---- ring, counters, order
    pg = open_('?lang=en')
    ok('Check-ups & vaccinations' in pg.locator('.hc-pv-hero h2').inner_text(), 'title in English')
    ok(pg.locator('.hc-pv-ring-svg').get_attribute('aria-label') == '64 percent up to date' and '64 %' in pg.locator('.hc-pv-ring-num').text_content(), 'ring says 64 % (text and aria-label)')
    ok(pg.locator('.hc-pv-ring-sub').text_content() == 'Up to date' and '7 of 11 up to date' in pg.locator('.hc-pv-of').inner_text(), 'ring label and "7 of 11 up to date"')
    ok(pg.locator('.hc-pv-count').all_inner_texts() == ['2\nOverdue', '2\nDue soon', '2\nNot done yet'], 'three counters: ' + str(pg.locator('.hc-pv-count').all_inner_texts()))
    ok(pg.evaluate("() => { const a = document.querySelector('.hc-pv-ring-arc'); return parseFloat(a.getAttribute('stroke-dasharray')) > 150; }"), 'the ring arc has grown to its value')
    ok(names(pg) == ['Influenza (flu)', 'Dentist', 'Eye exam', 'Tick-borne encephalitis (TBE)', 'Skin cancer screening', 'COVID-19', 'General check-up', 'Rabies booster', 'Tetanus, diphtheria, pertussis', 'Hepatitis B', 'Measles, mumps, rubella'], 'timeline sorted by urgency: ' + str(names(pg)))
    badges = pg.locator('.hc-pv-badge').all_inner_texts()
    ok(badges == ['Overdue', 'Overdue', 'Due soon', 'Due soon', 'Not done yet', 'Not done yet', 'Up to date', 'Up to date', 'Up to date', 'Done', 'Done'], 'every entry states its status in words: ' + str(badges))
    ok(pg.evaluate("() => [...document.querySelectorAll('.hc-pv-item')].every(li => li.querySelector('.hc-pv-badge svg') && li.querySelector('.hc-pv-dot svg'))"), 'and with a symbol (badge and dot)')
    icons = pg.evaluate("() => { const o = {}; document.querySelectorAll('.hc-pv-item').forEach(li => { o[li.className.match(/hc-pv-st-(\\w+)/)[1]] = li.querySelector('.hc-pv-dot svg').innerHTML.length; }); return Object.keys(o).length; }")
    ok(icons == 5, 'five statuses, five symbols')
    flu = item(pg, 'Influenza')
    ok('Last: 2025-10-05' in flu.inner_text() and 'Next: 2026-10-05 · overdue for 2 months' in flu.inner_text() and 'Vaccination · every year' in flu.inner_text(), 'influenza lines')
    ok('Appointment: 2027-01-12 · in 26 days' in item(pg, 'Skin cancer').inner_text(), 'appointment with its distance')
    ok('One-time, no repeat' in item(pg, 'Measles').inner_text() and 'Before the next trip' in item(pg, 'Rabies').inner_text() and 'travel clinic' in item(pg, 'Rabies').inner_text(), 'one-time text, notes shown as text')
    ok(pg.locator('.hc-pv-item').first.evaluate("e => getComputedStyle(e.querySelector('.hc-pv-dot')).borderTopStyle") == 'solid' and pg.locator('.hc-pv-item.hc-pv-st-never').first.evaluate("e => getComputedStyle(e.querySelector('.hc-pv-dot')).borderTopStyle") == 'dashed', 'never-done entries have a dashed dot')
    ok(pg.locator('ol.hc-pv-list[aria-label]').count() == 1 and pg.locator('.hc-pv-item h3').count() == 11, 'list semantics: one ol, one h3 per entry')
    ok('Typical intervals only' in pg.locator('.hc-pv-foot').inner_text() and 'doctor' in pg.locator('.hc-pv-foot').inner_text() and 'Never sent to the AI' in pg.locator('.hc-pv-foot').inner_text(), 'disclaimer and privacy note at the bottom')
    ok(pg.locator('.hc-pv-addcard .hc-pv-disc').count() == 1, 'and next to the presets')
    contrast(pg, 'light 1280')

    # ---- "Done today": one tap, focus stays, ring updates
    pg.locator('.hc-pv-item', has_text='Influenza').get_by_role('button', name='Influenza (flu): done today').click(); pg.wait_for_timeout(300)
    ok(posts(pg)[-1] == {} and any('/api/prevent/1/done' in c for c in pg.evaluate('window.__calls')), 'Done today sends POST /api/prevent/1/done with no date (the server takes today)')
    ok(pg.evaluate('window.__toasts')[-1] == 'Marked as done', 'toast')
    ok(pg.evaluate("() => document.activeElement.dataset.fk") == 'i1-done', 'focus stays on the same entry\'s button after the list is redrawn')
    ok('Last: 2026-12-17' in item(pg, 'Influenza').inner_text() and item(pg, 'Influenza').locator('.hc-pv-badge').inner_text() == 'Up to date', 'influenza is up to date now')
    ok('73 %' in pg.locator('.hc-pv-ring-num').text_content() and names(pg)[0] == 'Dentist', 'ring 73 %, the list re-sorted')
    ok(pg.locator('.hc-pv-count').first.inner_text().startswith('1'), 'overdue counter went down')

    # ---- pick a date
    d = item(pg, 'Dentist')
    d.get_by_role('button', name='Dentist: pick a date').click()
    ok(pg.locator('.hc-pv-dateform').count() == 1 and pg.evaluate("() => document.activeElement.type") == 'date', 'date form opens with the date field focused')
    ok(pg.locator('.hc-pv-dateform input[type=date]').input_value() == '2026-12-17' and pg.locator('.hc-pv-dateform input[type=date]').get_attribute('max') == '2026-12-17', 'default today, no later date offered')
    pg.locator('.hc-pv-dateform input[type=date]').fill(''); pg.get_by_role('button', name='Save', exact=True).click()
    ok('not a valid date' in pg.locator('.hc-pv-dateform .hc-pv-err').inner_text(), 'empty date: error text, form stays')
    pg.locator('.hc-pv-dateform input[type=date]').fill('2026-12-01'); pg.locator('.hc-pv-dateform input[type=text]').fill('Dr. Test'); pg.get_by_role('button', name='Save', exact=True).click(); pg.wait_for_timeout(300)
    ok(posts(pg)[-1] == {'date': '2026-12-01', 'note': 'Dr. Test'}, 'POST with date and note')
    dd = item(pg, 'Dentist').inner_text()
    ok('Last: 2026-12-01' in dd and 'Dr. Test' in dd and item(pg, 'Dentist').locator('.hc-pv-badge').inner_text() == 'Up to date', 'dentist: last date, note, up to date (6 months from 2026-12-01)')
    d = item(pg, 'Dentist'); d.get_by_role('button', name='Dentist: pick a date').click(); pg.keyboard.press('Escape')
    ok(pg.locator('.hc-pv-dateform').count() == 0 and pg.evaluate("() => document.activeElement.dataset.fk") == 'i2-date', 'Escape closes the form and returns focus to its button')

    # ---- history: all dates, remove one
    tdap = item(pg, 'Tetanus')
    tdap.locator('summary').click()
    ok(tdap.locator('.hc-pv-hist-list li').count() == 2 and tdap.locator('.hc-pv-hist-list time').first.inner_text() == '2019-04-12', 'history: two dates, newest first')
    tdap.get_by_role('button', name='Remove 2009-03-20 – Tetanus, diphtheria, pertussis').click(); pg.wait_for_timeout(300)
    ok(any(c.startswith('DELETE') and c.endswith('/api/prevent/7/done/2009-03-20') for c in pg.evaluate('window.__calls')) and pg.evaluate('window.__toasts')[-1] == 'Date removed', 'removing a date calls DELETE .../done/2009-03-20')
    ok(item(pg, 'Tetanus').locator('summary').inner_text() == 'Dates (1)', 'one date left')

    # ---- edit (free text entry): validation, save, cancel
    r = item(pg, 'Rabies')
    r.get_by_role('button', name='Edit Rabies booster').click()
    ok(pg.locator('.hc-pv-editform').count() == 1 and pg.evaluate("() => document.activeElement.dataset.f") == 'name', 'edit form opens on the name field')
    ok(pg.locator('.hc-pv-editform [data-f=interval] option').count() == 8 and pg.locator('.hc-pv-editform [data-f=interval]').input_value() == '36', 'interval select with the current value (36)')
    pg.locator('.hc-pv-editform [data-f=name]').fill('  '); pg.get_by_role('button', name='Save', exact=True).click()
    ok('Enter a name' in pg.locator('.hc-pv-editform .hc-pv-err').inner_text(), 'empty name: error text')
    pg.locator('.hc-pv-editform [data-f=name]').fill('Rabies booster 2'); pg.locator('.hc-pv-editform [data-f=interval]').select_option('12'); pg.locator('.hc-pv-editform [data-f=next]').fill('2027-03-01')
    pg.locator('.hc-pv-editform [data-f=kind]').select_option('checkup'); pg.get_by_role('button', name='Save', exact=True).click(); pg.wait_for_timeout(300)
    put = pg.evaluate('window.__puts')[-1]
    ok(put == {'interval': 12, 'next': '2027-03-01', 'note': 'Before the next trip', 'kind': 'checkup', 'name': 'Rabies booster 2'}, f'PUT carries the changed fields: {put}')
    ri = item(pg, 'Rabies booster 2')
    ok('Appointment: 2027-03-01 · in 2 months' in ri.inner_text() and 'Check-up · every year' in ri.inner_text(), 'new appointment and interval shown')
    pe = item(pg, 'Influenza'); pe.get_by_role('button', name='Edit Influenza (flu)').click()
    ok(pg.locator('.hc-pv-editform [data-f=name]').count() == 0 and pg.locator('.hc-pv-editform [data-f=interval]').count() == 1, 'a preset entry has no name or type field')
    pg.keyboard.press('Escape')

    # ---- delete: confirm, cancel
    nd = len(pg.evaluate('window.__deletes')); pg.dm['accept'] = False
    item(pg, 'Hepatitis B').get_by_role('button', name='Delete Hepatitis B').click(); pg.wait_for_timeout(200)
    ok(pg.locator('.hc-pv-item').count() == 11 and len(pg.evaluate('window.__deletes')) == nd, 'dismissing the confirmation deletes nothing')
    pg.dm['accept'] = True
    item(pg, 'Hepatitis B').get_by_role('button', name='Delete Hepatitis B').click(); pg.wait_for_timeout(300)
    ok(pg.locator('.hc-pv-item').count() == 10 and pg.evaluate('window.__deletes')[-1].endswith('/api/prevent/11'), 'confirmed: DELETE and the entry is gone')
    msgs = pg.dm['msgs']
    ok(msgs and 'with all its dates' in msgs[-1] and 'Hepatitis B' in msgs[-1], 'the question names the entry')
    ok(pg.evaluate("() => document.activeElement.classList.contains('hc-pv-list-title')"), 'focus moves to the list heading after a delete')

    # ---- add: presets (two taps), custom
    pa = open_('?lang=en')
    ok(pa.locator('.hc-pv-addchip').count() == 11 and pa.locator('.hc-pv-segb[aria-pressed=true]').inner_text() == 'Vaccinations', 'vaccination presets first (11)')
    ok(pa.locator('.hc-pv-addchip.is-added').count() == 6 and pa.locator('.hc-pv-addchip[data-key=flu]').get_attribute('aria-disabled') == 'true', 'presets already in the list are marked and disabled')
    ok(pa.locator('.hc-pv-addchip[data-key=hpv]').inner_text().replace('\n', ' ') == 'HPV One-time (no repeat)', 'chip shows the typical interval')
    pa.locator('.hc-pv-addchip[data-key=hpv]').click(); pa.wait_for_timeout(300)
    ok(posts(pa)[-1] == {'preset': 'hpv'}, 'one tap on a chip sends {preset} only (two taps from the tab: kind, chip)')
    ok(pa.locator('.hc-pv-addchip[data-key=hpv]').get_attribute('aria-disabled') == 'true' and 'HPV' in ' '.join(names(pa)) and item(pa, 'HPV').locator('.hc-pv-badge').inner_text() == 'Not done yet', 'new entry is in the list as "Not done yet", chip is disabled now')
    n0 = len(posts(pa)); pa.locator('.hc-pv-addchip[data-key=hpv]').click(force=True); pa.wait_for_timeout(200)
    ok(len(posts(pa)) == n0, 'a disabled chip sends nothing')
    pa.get_by_role('button', name='Check-ups', exact=True).click()
    ok(pa.locator('.hc-pv-addchip').count() == 7 and pa.locator('.hc-pv-addchip[data-key=colon]').inner_text().replace('\n', ' ') == 'Colorectal screening every 10 years', 'check-up presets with typical intervals')
    ok(pa.evaluate("() => document.activeElement.dataset.fk") == 'seg-checkup', 'focus stays on the switch')
    pa.locator('.hc-pv-addchip[data-key=colon]').click(); pa.wait_for_timeout(300); ok(posts(pa)[-1] == {'preset': 'colon'}, 'check-up preset')
    pa.locator('.hc-pv-custom summary').click()
    pa.get_by_role('button', name='Add', exact=True).last.click()
    ok('Enter a name' in pa.locator('.hc-pv-customform .hc-pv-err').inner_text(), 'custom: a name is needed')
    pa.locator('.hc-pv-customform [data-f=name]').fill('Physio check'); pa.locator('.hc-pv-customform [data-f=interval]').select_option('6'); pa.locator('.hc-pv-customform [data-f=last]').fill('2026-11-02'); pa.locator('.hc-pv-customform [data-f=note]').fill('knee')
    pa.get_by_role('button', name='Add', exact=True).last.click(); pa.wait_for_timeout(300)
    ok(posts(pa)[-1] == {'kind': 'checkup', 'name': 'Physio check', 'interval': 6, 'note': 'knee', 'done': [{'date': '2026-11-02'}]}, f'custom entry POST: {posts(pa)[-1]}')
    ok('Next: 2027-05-02 · in 4 months' in item(pa, 'Physio check').inner_text(), 'custom entry: due date six months after 2026-11-02')
    ok(pa.locator('.hc-pv-custom').get_attribute('open') is None and pa.evaluate("() => document.activeElement.dataset.fk") == 'custom', 'custom form closes, focus on its summary')
    pf = open_('?failpost=1'); pf.locator('.hc-pv-custom summary').click(); pf.locator('.hc-pv-customform [data-f=name]').fill('Valid name'); pf.get_by_role('button', name='Add', exact=True).last.click(); pf.wait_for_timeout(300)
    ok('Enter a name' in pf.locator('.hc-pv-customform .hc-pv-err').inner_text(), 'a 400 from the server is shown next to the form (field-specific text)')

    # ---- settings
    ps = open_('?lang=en')
    sw = ps.get_by_role('switch', name='Remind me with a Nextcloud notification')
    ok(sw.is_checked() and ps.locator('#hc-pv-lead').input_value() == '30', 'reminder settings from the server (on, 30 days)')
    ok(ps.locator('#hc-pv-lead option').all_inner_texts() == ['on the due date', '14 days before', '30 days before', '60 days before'], 'lead options')
    ps.locator('label.hc-pv-sw').click(); ps.wait_for_timeout(200); ok(ps.evaluate('window.__puts')[-1] == {'remind': False} and ps.evaluate('window.__toasts')[-1] == 'Saved', 'switch sends {remind:false}')
    ps.locator('#hc-pv-lead').select_option('14'); ps.wait_for_timeout(200); ok(ps.evaluate('window.__puts')[-1] == {'lead': 14}, 'lead sends {lead:14}')
    ps.locator('#hc-pv-remind').focus(); ps.keyboard.press('Space'); ps.wait_for_timeout(200); ok(ps.evaluate('window.__puts')[-1] == {'remind': True}, 'switch works with the space key')
    ok('never which' in ps.locator('.hc-pv-settings').inner_text(), 'the note says the notification never names an entry')

    # ---- empty view
    pn = open_('?none=1')
    ok(pn.locator('.hc-pv-empty').is_visible() and 'Nothing tracked yet' in pn.locator('.hc-pv-empty').inner_text() and pn.locator('.hc-pv-item').count() == 0, 'empty view with an invitation')
    ok('–' in pn.locator('.hc-pv-ring-num').text_content() and pn.locator('.hc-pv-ring-svg').get_attribute('aria-label') == 'No entries yet' and pn.locator('.hc-pv-printbtn').is_disabled(), 'ring shows no number, print is off')
    pn.locator('.hc-pv-addchip[data-key=tdap]').click(); pn.wait_for_timeout(300)
    ok(pn.locator('.hc-pv-item').count() == 1 and pn.locator('.hc-pv-empty').count() == 0, 'one tap on a preset leaves the empty view')

    # ---- keyboard: tab to the first "Done today", press Enter
    pk = open_('?lang=en')
    pk.locator('.hc-pv-item .hc-pv-done').first.focus(); pk.keyboard.press('Enter'); pk.wait_for_timeout(300)
    ok(any(c.endswith('/api/prevent/1/done') for c in pk.evaluate('window.__calls')), 'Enter on "Done today" works')
    pk.locator('.hc-pv-item').first.locator('button').nth(1).focus()
    seq = []
    for _ in range(4):
        seq.append(pk.evaluate("() => document.activeElement.tagName + ':' + (document.activeElement.textContent || '').trim().slice(0, 12)")); pk.keyboard.press('Tab')
    ok(all(s.startswith('BUTTON') or s.startswith('SUMMARY') or s.startswith('A') for s in seq[:3]), 'tab order runs through the buttons of an entry: ' + str(seq))
    ok(pk.evaluate("() => [...document.querySelectorAll('.hc-pv button, .hc-pv summary, .hc-pv input, .hc-pv select')].every(e => e.getAttribute('aria-label') || e.textContent.trim() || e.labels && e.labels.length || e.tagName === 'INPUT')"), 'every control has a name')
    ok(pk.evaluate("() => [...document.querySelectorAll('.hc-pv input, .hc-pv select')].every(e => (e.labels && e.labels.length) || e.getAttribute('aria-label') || e.id === 'hc-pv-remind')"), 'every field has a label')

    # ---- vaccination record
    pr = open_('?lang=en')
    pr.get_by_role('button', name='Print vaccination record').click()
    ok(pr.locator('.hc-pv-print-overlay[role=dialog]').is_visible() and pr.evaluate("() => document.activeElement.textContent") == 'Print', 'preview opens as a dialog, focus on Print')
    ok(pr.locator('.hc-pv-sheet h1').inner_text() == 'Vaccination record' and 'Printed on 2026-12-17' in pr.locator('.hc-pv-sheet-head').inner_text(), 'title and print date')
    rows = pr.locator('.hc-pv-sheet-table tbody tr')
    ok(rows.count() == 6 and rows.first.locator('th').inner_text() == 'Hepatitis B' and rows.first.locator('li').count() == 3, 'six vaccinations, hepatitis B with all three dates')
    st = pr.locator('.hc-pv-sheet').inner_text()
    ok('Dentist' not in st and 'COVID' not in st and 'Eye exam' not in st, 'no check-ups, no vaccination without a date')
    ok(not re.search(r'(?i)anna|marco|rossi', st), 'no names on the sheet')
    ok('2011-08-01' in st and 'travel clinic' in st and 'Printed on' in st and 'not an official document' in st, 'dates, notes and the not-official line')
    pr.keyboard.press('Tab'); pr.keyboard.press('Tab'); ok(pr.evaluate("() => document.activeElement.textContent") == 'Print', 'Tab stays inside the dialog')
    pr.keyboard.press('Escape'); ok(pr.locator('.hc-pv-print-overlay').count() == 0 and pr.evaluate("() => document.activeElement.classList.contains('hc-pv-printbtn')"), 'Escape closes the preview and returns focus to the button')
    pr.get_by_role('button', name='Print vaccination record').click(); pr.emulate_media(media='print'); pr.wait_for_timeout(200)
    ok(pr.locator('.hc-pv-sheet').is_visible() and not pr.locator('#hc-root').is_visible() and pr.locator('.hc-pv-print-bar').is_hidden(), 'print media: only the sheet, no app, no buttons')
    ok(pr.evaluate("() => getComputedStyle(document.body).backgroundColor") == 'rgb(255, 255, 255)' and pr.evaluate("() => getComputedStyle(document.querySelector('.hc-pv-sheet')).color") == 'rgb(17, 17, 17)', 'white paper, dark text')
    pdf = pr.pdf(path=f'{a.out}/record.pdf', prefer_css_page_size=True)
    ok(pdf[:4] == b'%PDF' and len(re.findall(rb'/Type\s*/Page[^s]', pdf)) == 1, 'PDF of the record is one page: ' + str(len(re.findall(rb'/Type\s*/Page[^s]', pdf))))
    mb = re.search(rb'/MediaBox\s*\[\s*0 0 ([\d.]+) ([\d.]+)', pdf); ok(mb and abs(float(mb.group(1)) - 595) < 3 and abs(float(mb.group(2)) - 842) < 3, 'A4 page size ' + (mb.group(1).decode() + 'x' + mb.group(2).decode() if mb else '?'))
    pr.emulate_media(media='screen')
    if not a.no_shots:
        pr.locator('.hc-pv-print-scroll').screenshot(path=os.path.join(SHOTS, 'prevent-print.png'))

    # ---- languages
    for lang, title, st, rel, ph in (('de', 'Vorsorge & Impfpass', 'Überfällig', 'seit 2 Monaten überfällig', 'Grippe'), ('it', 'Prevenzione e vaccini', 'Scaduto', 'scaduto da 2 mesi', 'Influenza'), ('es', 'Prevención y vacunas', 'Vencido', 'vencido hace 2 meses', 'Gripe')):
        pl = open_(f'?lang={lang}')
        ok(title in pl.locator('.hc-pv-hero h2').inner_text(), f'{lang}: title "{title}"')
        ok(st in pl.locator('.hc-pv-badge').first.inner_text() and rel in pl.locator('.hc-pv-item').first.inner_text() and ph in names(pl)[0], f'{lang}: status "{st}", "{rel}", preset name "{ph}"')
        ok('{' not in pl.locator('.hc-pv').inner_text() and 'pv.' not in pl.locator('.hc-pv').inner_text(), f'{lang}: no unfilled placeholders or missing keys')
        pl.screenshot(path=f'{a.out}/lang-{lang}.png', full_page=True)
    pl = open_('?lang=de'); pl.get_by_role('button', name='Impfpass drucken').click(); ok('Impfpass' in pl.locator('.hc-pv-sheet h1').inner_text() and 'Gedruckt am 17.12.2026' in pl.locator('.hc-pv-sheet-head').inner_text(), 'de: vaccination record "Impfpass", date 17.12.2026')

    # ---- reduced motion
    pm = open_('?lang=en', reduced_motion='reduce')
    ok(pm.evaluate("() => parseFloat(getComputedStyle(document.querySelector('.hc-pv-ring-arc')).transitionDuration) <= 0.001"), 'reduced motion: the ring does not animate')
    ok(pm.evaluate("() => getComputedStyle(document.querySelector('.hc-pv-item')).animationName") in ('none',) or pm.evaluate("() => parseFloat(getComputedStyle(document.querySelector('.hc-pv-item')).animationDuration) <= 0.001"), 'reduced motion: no entry animation')
    ok(pm.evaluate("() => parseFloat(document.querySelector('.hc-pv-ring-arc').getAttribute('stroke-dasharray')) > 150"), 'reduced motion: ring shows its final value')

    # ---- Today and More cards
    pc = open_('?cards=1&lang=en'); pc.wait_for_selector('.hc-pv-mini-overdue', timeout=5000)
    tc = pc.locator('.hc-pv-mini-overdue')
    ok(tc.get_attribute('href') == '#prevent' and '2 overdue · 2 due soon' in tc.inner_text() and tc.get_attribute('aria-label') == 'Check-ups & vaccinations: 2 overdue · 2 due soon', 'Today card appears with the counts')
    ok(pc.locator('.hc-pv-more').get_attribute('href') == '#prevent' and 'printable vaccination record' in pc.locator('.hc-pv-more').inner_text(), 'More card')
    pcal = open_('?cards=1&calm=1'); pcal.wait_for_timeout(500)
    ok(pcal.locator('.hc-pv-mini-overdue, .hc-pv-mini-soon').count() == 0 and pcal.locator('.hc-pv-todayslot').count() == 0 and pcal.locator('.hc-pv-more').count() == 1, 'nothing overdue or due soon: no Today card at all (More card stays)')
    pcn = open_('?cards=1&none=1'); pcn.wait_for_timeout(300); ok(pcn.locator('.hc-pv-todayslot').count() == 0, 'no entries: no Today card')
    pfl = page(); pfl.goto(URL + '?cards=1&fail=1'); pfl.wait_for_function("() => /Error/.test(document.querySelector('#main').innerText)", timeout=8000)
    ok(pfl.get_by_role('button', name='Try again').count() == 1 and pfl.locator('.hc-pv-todayslot').count() == 0, 'server error: text, retry button, no Today card')

    # ---- the app shell: route, tab highlight
    psh = page(); psh.goto(URL + '?shell=1'); psh.wait_for_selector('.hc-pv-hero', timeout=10000)
    ok(psh.locator('.hc-tab').count() == 10 and psh.locator('.hc-tab[data-tab=more]').get_attribute('aria-selected') == 'true', 'app shell: #prevent is its own view under the More tab')
    ok(psh.locator('.hc-pv-item').count() == 11, 'shell: view rendered through HC.prevent.view')

    # ---- dark mode and contrast
    pd = open_('?lang=en', color_scheme='dark'); contrast(pd, 'dark 1280')
    pd.get_by_role('button', name='Print vaccination record').click(); pd.wait_for_timeout(200)
    ok(pd.evaluate("() => getComputedStyle(document.querySelector('.hc-pv-sheet')).backgroundColor") == 'rgb(255, 255, 255)', 'dark: the paper stays white')
    pd.keyboard.press('Escape')
    pd.locator('.hc-pv-item', has_text='Rabies').get_by_role('button', name='Edit Rabies booster').click(); pd.locator('.hc-pv-custom summary').click(); pd.wait_for_timeout(150)
    contrast(pd, 'dark 1280 with forms open')

    # ---- phone 375
    pp = page(375, 812, 2, is_mobile=True, has_touch=True, color_scheme='dark'); pp.goto(URL + '?shell=1&lang=en'); pp.wait_for_selector('.hc-pv-hero', timeout=10000); pp.wait_for_timeout(1200)
    noscroll(pp, 'on the view')
    ok(pp.evaluate("() => [...document.querySelectorAll('.hc-pv-item .hc-btn')].every(b => b.getBoundingClientRect().height >= 38)"), '375 px: touch targets at least 38 px high')
    ok(pp.evaluate("() => [...document.querySelectorAll('.hc-pv-item')].every(li => li.getBoundingClientRect().right <= document.documentElement.clientWidth)"), '375 px: no entry sticks out')
    pp.locator('.hc-pv-item').nth(1).get_by_role('button', name='Edit Dentist').click(); pp.wait_for_timeout(150); noscroll(pp, 'with an edit form open')
    pp.locator('.hc-pv-custom summary').click(); pp.wait_for_timeout(100); noscroll(pp, 'with the custom form open')
    contrast(pp, 'dark 375')
    pp.get_by_role('button', name='Print vaccination record').click(); pp.wait_for_timeout(200); noscroll(pp, 'with the print preview open')
    ok(pp.evaluate("() => { const t = document.querySelector('.hc-pv-sheet-table'); return t.getBoundingClientRect().right <= document.documentElement.clientWidth; }"), '375 px: the record table fits')
    for lang in ('de', 'it', 'es'):
        pq = page(375, 812, is_mobile=True, has_touch=True); pq.goto(URL + f'?lang={lang}'); pq.wait_for_selector('.hc-pv-hero', timeout=10000); pq.wait_for_timeout(500); noscroll(pq, lang)

    # ---- screenshots for the docs
    if not a.no_shots:
        for name, kw in (('prevent-light.png', {}), ('prevent-dark.png', {'color_scheme': 'dark'})):
            ps = page(1180, 1000, 1, **kw); ps.goto(URL + '?lang=en'); ps.wait_for_selector('.hc-pv-hero', timeout=10000); ps.wait_for_timeout(1500)
            ps.locator('.hc-pv-item', has_text='Tick-borne').locator('summary').click(); ps.wait_for_timeout(150)
            ps.locator('.hc-pv').screenshot(path=os.path.join(SHOTS, name), animations='disabled')
        pm2 = page(375, 812, 2, is_mobile=True, has_touch=True, color_scheme='dark'); pm2.goto(URL + '?shell=1&lang=en'); pm2.wait_for_selector('.hc-pv-hero', timeout=10000); pm2.wait_for_timeout(1500)
        pm2.screenshot(path=os.path.join(SHOTS, 'prevent-mobile-dark.png'), animations='disabled')
    b.close()

real = [e for e in errors if 'Failed to load resource' not in e and 'status of 500' not in e and 'status of 400' not in e and 'status of 409' not in e]
ok(real == [], 'no console errors' + (': ' + '; '.join(real[:3]) if real else ''))
print('\nall ok' if not fails else f'\n{len(fails)} FAILED')
sys.exit(1 if fails else 0)
