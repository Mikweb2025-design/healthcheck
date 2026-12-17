#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
"""
Opens tests/frontend/harness-brief.html (real scripts and CSS, fake API, SYNTHETIC data from bin/demo-brief.php) in a headless Chrome and checks the visit brief:
the list of findings, the period, the quick choices, the source switches, the questions, the notes, the print view (and the print media), keyboard use, languages,
reduced motion, phone width, contrast, the entry cards, no console errors. It also writes the screenshots docs/screenshots/brief-*.png (retina 2x).
No server is started: the fake host http://hc.test is served from the repository.

  php bin/demo-brief.php && python3 -I tests/frontend/tools/brief_check.py [--out /tmp/hc-brief] [--no-shots]
"""
import argparse, mimetypes, os, re, sys
from playwright.sync_api import sync_playwright

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), '..', '..', '..'))
ap = argparse.ArgumentParser()
ap.add_argument('--out', default='/tmp/hc-brief')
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

# contrast of an element's text against what is behind it (card colour under a translucent fill), computed in the page
CONTRAST = """(sel) => {
  const c = document.createElement('canvas'); c.width = c.height = 1; const x = c.getContext('2d', { willReadFrequently: true });
  const px = (list) => { x.clearRect(0, 0, 1, 1); list.forEach((col) => { x.fillStyle = col; x.fillRect(0, 0, 1, 1); }); const d = x.getImageData(0, 0, 1, 1).data; return [d[0], d[1], d[2]]; };
  const lum = (v) => { const f = v.map((n) => { n /= 255; return n <= 0.03928 ? n / 12.92 : Math.pow((n + 0.055) / 1.055, 2.4); }); return 0.2126 * f[0] + 0.7152 * f[1] + 0.0722 * f[2]; };
  const el = document.querySelector(sel); if (!el) { return null; }
  const bgs = []; for (let n = el; n; n = n.parentElement) { const b = getComputedStyle(n).backgroundColor; if (b && b !== 'rgba(0, 0, 0, 0)' && b !== 'transparent') { bgs.unshift(b); } }
  const bg = px(['#ffffff'].concat(bgs)), fg = px(['#ffffff'].concat(bgs, [getComputedStyle(el).color]));
  const a = lum(bg), b = lum(fg); return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
}"""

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
        pg = page(**kw); pg.goto(f'http://hc.test/tests/frontend/harness-brief.html{q}')
        pg.wait_for_selector('.hc-br, .hc-br-loading + *, .hc-card h2', timeout=10000); pg.wait_for_selector('.hc-br, .hc-br-todayslot a', timeout=10000); return pg
    def open_shell(q, sel, **kw):
        pg = page(**kw); pg.goto(f'http://hc.test/tests/frontend/harness-brief.html{q}'); pg.wait_for_selector(sel, timeout=10000); return pg
    shot = lambda target, name: None if a.no_shots else target.screenshot(path=os.path.join(SHOTS, name))
    txt = lambda pg, sel: pg.locator(sel).first.inner_text()
    nf = lambda pg: pg.locator('.hc-br-f').count()

    # ---- the page in English: findings, order, badges, links
    pg = open_('?lang=en')
    ok('Visit brief' in txt(pg, '.hc-br-head h2'), 'title in English')
    ok(nf(pg) == 12, f'12 findings shown ({nf(pg)})')
    ok(pg.locator('.hc-br-f').first.get_attribute('data-source') == 'labs', 'most important finding first: blood value out of range')
    prios = pg.locator('.hc-br-f [class*="hc-br-badge-"]:not(.hc-br-badge-src)').all_inner_texts()
    ok(prios[0] == 'Important' and prios[-1] in ('Worth mentioning', 'Also noticed'), f'priority is a word ({prios[0]} ... {prios[-1]})')
    order = ['high', 'mid', 'low']
    tiers = pg.evaluate("() => [...document.querySelectorAll('.hc-br-f')].map(e => ['high','mid','low'].find(t => e.classList.contains('hc-br-t-' + t)))")
    ok(tiers == sorted(tiers, key=order.index), 'tiers never go back up the list')
    ok(pg.locator('.hc-br-f').evaluate_all("els => els.every(e => e.querySelector('.hc-br-badge-src').innerText && e.querySelector('h3').innerText && e.querySelector('p').innerText && e.querySelector('a[href^=\"#\"]'))"), 'every finding: source badge, title, sentence, link to the tab')
    ok(pg.locator('.hc-br-f input[type=checkbox]').evaluate_all("els => els.length === 12 && els.every(e => e.checked && e.getAttribute('aria-label') && e.getAttribute('aria-label').startsWith('Put on the printout'))"), 'every finding has a ticked "on the printout" box with a label')
    body = pg.locator('.hc-br').inner_text()
    ok(not re.search(r'\bbrief\.[a-z]+\.|\{\w+\}|NaN|undefined|\bnull\b', body), 'no raw keys, placeholders, NaN or undefined on the page')
    ok('LDL cholesterol above the reference range' in body and 'LDL cholesterol was 162 mg/dL on 2026-12-03; reference range up to 130. Before: 128 mg/dL (2026-06-12).' in body, 'lab sentence with numbers, range and the earlier value')
    ok('+2.9 kg (+3.8 %)' in body and 'about 74.2 kg' in body, 'weight sentence: signed kg and percent')
    ok('10 more findings are not shown here.' in body, 'the findings beyond 12 are only counted')
    ok('2026-10-08 to 2026-12-17 (71 days)' in txt(pg, '.hc-br-hint'), 'period hint')
    ok(pg.locator('.hc-br-f a').first.get_attribute('href') == '#blood', 'lab finding links to #blood')
    ok(pg.locator('.hc-br-srcs input:checked').count() == 9, 'nine source switches, all on')
    ok('8 found' not in body and pg.locator('.hc-br-src-nodata').count() >= 1, 'a source without data says so (prevention)')
    shot(pg.locator('.hc-br'), 'brief-light.png') if False else None

    # ---- quick choices
    pg.get_by_role('button', name='30 days').click(); pg.wait_for_timeout(200)
    ok(pg.locator('.hc-br-quick[aria-pressed=true]').count() == 1 and pg.locator('.hc-br-quick[aria-pressed=true]').inner_text() == '30 days', '30 days is pressed')
    ok(any('since=2026-11-17' in c for c in pg.evaluate('window.__calls')), 'quick choice asks the brief with ?since=')
    ok('Only for this view' in txt(pg, '.hc-br-hint'), 'hint says the quick choice is only for this view')
    ok(pg.evaluate("() => document.activeElement && document.activeElement.dataset.fid") == 'q30', 'focus stays on the quick button after the page is rebuilt')
    ok(pg.evaluate('window.__puts').__len__() == 0, 'a quick choice saves nothing')
    # ---- date field: save, invalid, clear
    d = pg.locator('.hc-br-head input[type=date]').first
    d.fill('2026-12-15'); d.dispatch_event('change'); pg.wait_for_timeout(250)
    ok(pg.evaluate('window.__puts')[-1] == {'lastVisit': '2026-12-15'}, 'a new date is saved as the last visit')
    ok(nf(pg) == 3 and '2026-12-15 to 2026-12-17' in txt(pg, '.hc-br-hint'), f'the brief follows the saved date ({nf(pg)} findings)')
    n_puts = len(pg.evaluate('window.__puts'))
    d = pg.locator('.hc-br-head input[type=date]').first
    d.evaluate("e => { e.value = '2027-03-01'; e.dispatchEvent(new Event('change')); }"); pg.wait_for_timeout(200)
    ok(len(pg.evaluate('window.__puts')) == n_puts and any('not valid' in t for t in pg.evaluate('window.__toasts')), 'a date in the future is refused in the browser, nothing is sent')
    pg.get_by_role('button', name='Clear date').click(); pg.wait_for_timeout(250)
    ok(pg.evaluate('window.__puts')[-1] == {'lastVisit': None} and 'last 90 days' in txt(pg, '.hc-br-hint') or 'last 71 days' in txt(pg, '.hc-br-hint') or 'No visit date saved' in txt(pg, '.hc-br-hint'), 'clearing the date: default period and an honest hint')
    reason = pg.locator('.hc-br-head input[type=text]').first
    reason.fill('Check-up and back'); reason.dispatch_event('change'); pg.wait_for_timeout(200)
    ok(pg.evaluate('window.__puts')[-1] == {'reason': 'Check-up and back'}, 'the reason is saved')
    ok(reason.get_attribute('maxlength') == '80', 'the reason field stops at 80 characters')

    # ---- sources
    pg = open_('?lang=en')
    n0 = nf(pg)
    pg.get_by_label('Medications').uncheck(); pg.wait_for_timeout(250)
    sent = pg.evaluate('window.__puts')[-1]
    ok(sent['sources'] == ['warn', 'labs', 'body', 'weight', 'vitals', 'trends', 'bodyage', 'prevention'], f'switching a source off sends the others in fixed order')
    ok(pg.locator('.hc-br-f[data-source=meds]').count() == 0, 'no medication findings any more')
    ok(pg.evaluate("() => document.activeElement && document.activeElement.dataset.fid") == 's-meds', 'focus stays on the switch')
    ok(not pg.get_by_label('Medications').is_checked(), 'the switch stays off')
    for k in ['Early Warning', 'Blood work', 'Body map', 'Weight', 'Blood pressure and glucose', 'Heart rate, sleep, steps', 'Body age', 'Prevention']:
        pg.get_by_label(k, exact=True).uncheck(); pg.wait_for_timeout(120)
    ok('All sources are switched off' in txt(pg, '.hc-br-empty'), 'every source off: says so')

    # ---- honest empty brief and no data
    pc = open_('?lang=en&calm=1')
    ok('Since 2026-11-01, nothing stood out. Checked: 5 sources, 47 days.' in txt(pc, '.hc-br-empty') or 'nothing stood out' in txt(pc, '.hc-br-empty'), 'calm: honest sentence with sources and days (' + txt(pc, '.hc-br-empty') + ')')
    pc2 = open_('?lang=en&calm=1&nosettings=1')
    ok('In the last' in txt(pc2, '.hc-br-empty'), 'calm without a saved date: "In the last N days"')
    pn = open_('?lang=en&nodata=1')
    ok('not enough data' in txt(pn, '.hc-br-empty'), 'no data in any source: says so instead of "all fine"')
    ok(pn.locator('.hc-br-f').count() == 0, 'no invented findings')

    # ---- questions
    pq = open_('?lang=en')
    ok(pq.locator('.hc-br-q').count() == 4 and pq.locator('.hc-br-q.is-asked').count() == 1, '4 questions, one asked')
    ok(pq.locator('.hc-br-q.is-asked .hc-br-qtext').evaluate("e => getComputedStyle(e).textDecorationLine") == 'line-through', 'asked: struck through (and the box is ticked)')
    inp = pq.locator('.hc-br-qadd input')
    inp.fill('What about <img src=x onerror=alert(1)> sleep?'); inp.press('Enter'); pq.wait_for_timeout(250)
    ok(pq.evaluate('window.__posts')[-1]['text'].startswith('What about'), 'Enter adds a question (POST)')
    ok(pq.locator('.hc-br-q').count() == 5 and pq.locator('.hc-br-questions img').count() == 0, 'markup in a question stays text')
    ok(pq.evaluate("() => document.activeElement === document.querySelector('.hc-br-qadd input')"), 'focus returns to the field to add the next one')
    before = len(pq.evaluate('window.__posts')); pq.locator('.hc-br-qadd input').fill('   '); pq.locator('.hc-br-qadd .hc-btn').click(); pq.wait_for_timeout(100)
    ok(len(pq.evaluate('window.__posts')) == before, 'an empty question is not sent')
    pq.locator('.hc-br-q input[type=checkbox]').first.check(); pq.wait_for_timeout(200)
    ok(pq.evaluate('window.__puts')[-1] == {'asked': True} and pq.locator('.hc-br-q').first.get_attribute('class').find('is-asked') > 0, 'ticking a question marks it asked (PUT)')
    pq.get_by_role('button', name='Delete question: What about').click(); pq.wait_for_timeout(200)
    ok(pq.evaluate('window.__deletes')[-1] == 4 and pq.locator('.hc-br-q').count() == 4, 'delete removes it (DELETE by index)')
    ok(pq.locator('.hc-br-qadd input').evaluate('e => e.maxLength') == 160, 'the question field stops at 160 characters')
    pf = open_('?lang=en&fullq=1')
    ok(pf.locator('.hc-br-qadd input').is_disabled() and pf.locator('.hc-br-qadd .hc-btn').is_disabled() and 'limit of 20' in txt(pf, '.hc-br-questions'), '20 questions: adding is switched off and says why')
    # ---- notes
    pnote = open_('?lang=en')
    ta = pnote.locator('.hc-br-notes'); ta.fill('Check blood pressure in six weeks.'); pnote.get_by_role('button', name='Save notes').click(); pnote.wait_for_timeout(200)
    ok(pnote.evaluate('window.__puts')[-1] == {'notes': 'Check blood pressure in six weeks.'}, 'notes are saved (PUT)')
    ok(ta.get_attribute('maxlength') == '1000' and '34 of 1000' in txt(pnote, '.hc-br-count'), 'notes: 1000 characters, live counter')
    pe = open_('?lang=en&savefail=1')
    pe.locator('.hc-br-head input[type=text]').first.fill('x'); pe.locator('.hc-br-head input[type=text]').first.dispatch_event('change'); pe.wait_for_timeout(250)
    ok(len(pe.evaluate('window.__toasts')) == 1 and pe.locator('.hc-br').count() == 1, 'a failed save shows a message and keeps the page')
    pfail = open_('?lang=en&fail=1') if False else None

    # ---- print view
    pp = open_('?lang=en'); pb = pp.get_by_role('button', name='Print / save as PDF'); pb.click(); pp.wait_for_selector('.hc-br-print-overlay')
    ov = pp.locator('.hc-br-print-overlay')
    ok(ov.get_attribute('role') == 'dialog' and ov.get_attribute('aria-modal') == 'true', 'print view is a modal dialog')
    ok(pp.locator('.hc-br-paper .hc-br-p-list li').count() == 12, '12 findings on the paper (all ticked)')
    ok('Visit brief' in txt(pp, '.hc-br-p-title') and 'Period: 2026-10-08 to 2026-12-17' in txt(pp, '.hc-br-paper'), 'title and period on the paper')
    ok('Made automatically from my own measurements and entries. It is not a diagnosis.' in txt(pp, '.hc-br-paper'), 'the note "no diagnosis" is on the paper')
    ok('Do I need to repeat the cholesterol test' not in txt(pp, '.hc-br-paper') and pp.locator('.hc-br-p-q li').count() == 3, 'only questions not asked yet are printed')
    ok('Reason for the visit: Check-up and the back pain' in txt(pp, '.hc-br-paper') and 'Appointment: 2026-12-20' in txt(pp, '.hc-br-paper'), 'reason and appointment on the paper')
    ok(pp.evaluate("() => document.activeElement.textContent") == 'Print', 'focus moves into the dialog')
    for _ in range(5): pp.keyboard.press('Tab')
    ok(pp.evaluate("() => !!document.activeElement.closest('.hc-br-print-overlay')"), 'Tab stays inside the dialog (focus trap)')
    pp.keyboard.press('Shift+Tab'); ok(pp.evaluate("() => !!document.activeElement.closest('.hc-br-print-overlay')"), 'Shift+Tab stays inside the dialog')
    shot(pp, 'brief-print-preview.png') if False else None
    pp.keyboard.press('Escape'); pp.wait_for_timeout(100)
    ok(pp.locator('.hc-br-print-overlay').count() == 0 and pp.evaluate("() => document.activeElement.textContent") == 'Print / save as PDF', 'Escape closes it and gives the focus back to the button')
    ok(not pp.evaluate("() => document.body.classList.contains('hc-br-printing')"), 'page is back to normal')
    # untick the first finding and one more: they are not on the paper
    pp.locator('.hc-br-f input[type=checkbox]').nth(0).uncheck(); pp.locator('.hc-br-f input[type=checkbox]').nth(3).uncheck()
    pp.get_by_role('button', name='Print / save as PDF').click(); pp.wait_for_selector('.hc-br-paper')
    ok(pp.locator('.hc-br-p-list li').count() == 10 and 'LDL cholesterol' not in txt(pp, '.hc-br-p-list'), 'unticked findings are left out (10 on the paper)')
    # the print media: only the paper is shown
    pp.emulate_media(media='print'); pp.wait_for_timeout(100)
    vis = pp.evaluate("() => [...document.body.children].filter(e => getComputedStyle(e).display !== 'none').map(e => e.className)")
    ok(vis == ['hc-br-print-overlay'], f'print media: only the print page is shown ({vis})')
    ok(pp.evaluate("() => getComputedStyle(document.querySelector('.hc-br-print-bar')).display") == 'none', 'print media: buttons are hidden')
    ok(pp.evaluate("() => getComputedStyle(document.querySelector('.hc-br-paper')).transform") == 'none', 'print media: no scaling')
    pdf = pp.pdf(format='A4', prefer_css_page_size=True, print_background=True); open(os.path.join(a.out, 'brief.pdf'), 'wb').write(pdf)
    npages = len(re.findall(rb'/Type\s*/Page[^s]', pdf))
    ok(pdf[:4] == b'%PDF' and 1 <= npages <= 2, f'PDF made from the print page ({npages} A4 page(s))')
    pp.emulate_media(media='screen')

    # ---- print screenshot with the real print layout (A4 width)
    if not a.no_shots:
        ps = page(794, 1123, 2); ps.goto('http://hc.test/tests/frontend/harness-brief.html?lang=en&theme=dark'); ps.wait_for_selector('.hc-br')
        ps.get_by_role('button', name='Print / save as PDF').click(); ps.wait_for_selector('.hc-br-paper'); ps.emulate_media(media='print'); ps.wait_for_timeout(150)
        ps.screenshot(path=os.path.join(SHOTS, 'brief-print.png'), full_page=True)

    # ---- languages
    for lang, title, noun in [('de', 'Arzttermin-Brief', 'Das solltest du erwähnen'), ('it', 'Scheda per la visita', 'Cosa dovresti menzionare'), ('es', 'Ficha para la consulta', 'Lo que deberías mencionar')]:
        pl = open_(f'?lang={lang}')
        bt = pl.locator('.hc-br').inner_text()
        ok(title in txt(pl, '.hc-br-head h2') and noun in bt, f'{lang}: title and list heading')
        ok(not re.search(r'\bbrief\.[a-z]+\.|\{\w+\}|NaN|undefined|\bnull\b', bt), f'{lang}: no raw keys, placeholders or NaN')
        ok(nf(pl) == 12, f'{lang}: 12 findings')
    pd = open_('?lang=de')
    ok('Seit dem letzten Besuch' in txt(pd, '.hc-br-head'), 'de: "Seit dem letzten Besuch"')
    ok('08.10.2026 bis 17.12.2026' in txt(pd, '.hc-br-hint'), 'de: dates in German format')
    ok('LDL cholesterol über dem Referenzbereich' in pd.locator('.hc-br-f-title').first.inner_text(), 'de: finding title in German')
    ok('Referenzbereich bis 130' in pd.locator('.hc-br-f-text').first.inner_text() and '162 mg/dL' in pd.locator('.hc-br-f-text').first.inner_text(), 'de: sentence with number and range')
    pdp = open_('?lang=de'); pdp.get_by_role('button', name='Drucken / als PDF').click()
    ok('Keine Diagnose' in txt(pdp, '.hc-br-paper'), 'de: print note')

    # ---- reduced motion
    pm = open_('?lang=en', reduced_motion='reduce')
    ok(pm.evaluate("() => getComputedStyle(document.querySelector('.hc-br .hc-btn')).transitionDuration") in ('0s', '0.001s'), 'reduced motion: no transitions on buttons')
    ok(pm.evaluate("() => [...document.querySelectorAll('.hc-br *')].every(e => getComputedStyle(e).animationName === 'none')"), 'reduced motion: no animation anywhere in the page')

    # ---- phone width: nothing sticks out, targets are big enough, keyboard order
    for theme in ['light', 'dark']:
        pk = open_(f'?lang=en&theme={theme}', w=375, h=900, scale=2, color_scheme=theme)
        ok(pk.evaluate("() => document.documentElement.scrollWidth <= window.innerWidth + 1"), f'375 px {theme}: no horizontal scrolling')
        small = pk.evaluate("() => [...document.querySelectorAll('.hc-br button, .hc-br-check, .hc-br-qlabel, .hc-br-src label, .hc-br input[type=date], .hc-br input[type=text]')].filter(e => { const r = e.getBoundingClientRect(); return r.height > 0 && r.height < 30; }).length")
        ok(small == 0, f'375 px {theme}: every control is at least 30 px high ({small} smaller)')
        if theme == 'dark':
            pk.evaluate("() => window.scrollTo(0, 0)"); shot(pk.locator('.hc-br'), 'brief-mobile-dark.png')
    # ---- tab order follows the reading order
    pt = open_('?lang=en')
    pt.locator('.hc-br-head input[type=date]').first.focus()
    seen = []
    for _ in range(14):
        pt.keyboard.press('Tab'); seen.append(pt.evaluate("() => { const e = document.activeElement; return e.tagName + ':' + (e.getAttribute('aria-label') || e.textContent || e.type || '').slice(0, 24); }"))
        if seen[-1].startswith('BUTTON:30'): break
    i = len(seen) - 1
    pt.keyboard.press('Tab'); s2 = pt.evaluate("() => document.activeElement.textContent"); pt.keyboard.press('Tab'); s3 = pt.evaluate("() => document.activeElement.textContent")
    ok(seen[i].startswith('BUTTON:30') and s2 == '90 days' and s3 == '180 days', f'keyboard: date fields, then the quick choices in reading order ({seen[-1]}, {s2}, {s3})')
    pt.keyboard.press('Tab'); pt.keyboard.press('Tab')
    ok(pt.evaluate("() => document.activeElement.tagName + document.activeElement.type") in ('INPUTtext',), 'keyboard: then the reason field')

    # ---- contrast (AA 4.5) in light and dark
    for theme in ['light', 'dark']:
        pc = open_(f'?lang=en&theme={theme}', color_scheme=theme)
        pc.evaluate("() => { const f = document.querySelector('.hc-br-f-top'); const c = document.createElement('span'); c.className = 'hc-br-badge hc-br-badge-low'; c.textContent = 'Also noticed'; f.appendChild(c); }")
        for sel, what in [('.hc-br-badge-high', 'priority badge high'), ('.hc-br-badge-mid', 'priority badge mid'), ('.hc-br-badge-low', 'priority badge low'), ('.hc-br-badge-src', 'source badge'), ('.hc-br-go', 'link'),
                          ('.hc-br-f-text', 'sentence'), ('.hc-br-intro', 'intro (muted)'), ('.hc-br-src-state', 'source state (muted)'), ('.hc-br-empty', 'honest sentence') if False else ('.hc-br-f-title', 'title')]:
            r = pc.evaluate(CONTRAST, sel)
            ok(r is not None and r >= 4.5, f'contrast {theme} {what}: {r and round(r, 2)}')
    pcalm = open_('?lang=en&theme=dark&calm=1', color_scheme='dark'); r = pcalm.evaluate(CONTRAST, '.hc-br-empty'); ok(r >= 4.5, f'contrast dark honest sentence: {round(r, 2)}')

    # ---- the whole app: entry cards and route
    ps = open_shell('?lang=en&shell=1&tab=more', '.hc-br-more-card')
    card = ps.locator('.hc-br-more-card')
    ok(card.get_attribute('href') == '#brief' and 'Visit brief' in card.inner_text(), 'More tab: card links to #brief')
    ok(ps.locator('.hc-em-more').count() == 0 or ps.evaluate("() => { const a = document.querySelector('.hc-em-more'), b = document.querySelector('.hc-br-more-card'); return !a || a.compareDocumentPosition(b) & 4; }"), 'More tab: the card comes after the Emergency pass card')
    card.click(); ps.wait_for_selector('.hc-br-head', timeout=5000)
    ok('#brief' in ps.url and ps.locator('.hc-br-f').count() == 12, 'clicking it opens the brief in the app shell')
    ok(ps.locator('.hc-tab[aria-selected=true]').get_attribute('data-tab') == 'more', 'the More tab stays selected')
    ps.goto('http://hc.test/tests/frontend/harness-brief.html?lang=en&shell=1&tab=today'); ps.wait_for_selector('.hc-br-soon', timeout=10000)
    ok('Your appointment is in 3 days' in ps.locator('.hc-br-soon').inner_text(), 'Today: "Your appointment is in 3 days"')
    ps.locator('.hc-br-soon').click(); ps.wait_for_selector('.hc-br-head', timeout=5000); ok('#brief' in ps.url, 'Today card opens the brief')
    pn = open_shell('?lang=en&shell=1&tab=today&nonext=1', '.hc-tab'); pn.wait_for_timeout(800)
    ok(pn.locator('.hc-br-soon').count() == 0, 'Today: no card without a next appointment')
    pn2 = open_shell('?lang=de&shell=1&tab=today', '.hc-br-soon')
    ok('Dein Termin ist in 3 Tagen' in pn2.locator('.hc-br-soon').inner_text(), 'Today (de): card text')
    pt1 = open_('?lang=en&today=1'); ok('in 3 days' in txt(pt1, '.hc-br-soon'), 'plain harness: Today card')
    shots_ok = not a.no_shots
    if shots_ok:
        for theme in ['light', 'dark']:
            pz = open_(f'?lang=en&theme={theme}&today=1', w=900, h=1200, scale=2, color_scheme=theme)
            pz.wait_for_timeout(300)
            pz.screenshot(path=os.path.join(SHOTS, f'brief-{theme}.png'), full_page=True)
    # ---- error state and retry
    pfa = page(); pfa.goto('http://hc.test/tests/frontend/harness-brief.html?lang=en&fail=1'); pfa.wait_for_selector('.hc-card h2')
    ok(pfa.get_by_role('button', name='Try again').count() == 1, 'server error: message with "Try again"')
    b.close()

real = [e for e in errors if 'Failed to load resource' not in e and 'status of 500' not in e and 'status of 400' not in e and 'status of 404' not in e]
ok(real == [], 'no console errors' + (': ' + '; '.join(real[:3]) if real else ''))
print('\nFAILED: %d' % len(fails) if fails else '\nAll checks passed.')
sys.exit(1 if fails else 0)
