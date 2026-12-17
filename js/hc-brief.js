/* Health Check – "Visit brief" (Arzttermin-Brief / Scheda per la visita / Ficha para la consulta): one page that picks, from all parts of the app, the things worth telling
 * the doctor since the last visit, most important first, in plain sentences with numbers. Plus a list of own questions, notes after the visit and a clean A4 printout.
 * The server (Domain/VisitBrief.php, Service/BriefService.php) works the findings out and sends KEYS and PARAMETERS (brief.f.<kind>.t / .x); this file makes the words:
 * numbers, dates, minutes and labels are formatted here, the texts come from js/hc-i18n-brief.js. Never a diagnosis, only "this stood out in your own data".
 * Which findings go on the printout is only a tick in this page (nothing about it is stored). The brief itself is never stored.
 * Plain DOM, no dependencies, text only through textContent. Pure helpers are exported (HC.brief._pure) for node tests. */
(function (root) {
  'use strict';
  var HC = root.HC = root.HC || {}, h = HC.h;
  var t = function (k, p) { return HC.i18n.t(k, p); };
  var doc = root.document;
  var NS = 'http://www.w3.org/2000/svg';
  var B = HC.brief = { S: null };

  /* ====================================================== pure helpers ====================================================== */
  var SOURCES = ['warn', 'labs', 'meds', 'body', 'weight', 'vitals', 'trends', 'bodyage', 'prevention'];
  var QUICK = [30, 90, 180];
  var TODAY_DAYS = 14;
  var DATE_KEYS = ['day', 'from', 'to', 'first', 'last', 'prevDay', 'due'];
  var HIGH = 66, MID = 50;

  function isDay(v) { return typeof v === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(v); }
  function dayDiff(a, b) { return Math.round((Date.parse(b + 'T12:00:00Z') - Date.parse(a + 'T12:00:00Z')) / 86400000); }
  /* the tier of a priority: stripe colour AND a word, so it never relies on colour alone */
  function tier(priority) { return priority >= HIGH ? 'high' : priority >= MID ? 'mid' : 'low'; }
  /* a number without needless decimals, at most `max` */
  function nice(v, max) {
    if (v === null || v === undefined || isNaN(v)) { return '–'; }
    var d = 0; max = max === undefined ? 2 : max;
    while (d < max && Math.abs(Number(v) * Math.pow(10, d) - Math.round(Number(v) * Math.pow(10, d))) > 1e-9) { d++; }
    return HC.num(Number(v), d);
  }
  function rangeText(low, high) {
    if (low !== null && low !== undefined && high !== null && high !== undefined) { return t('brief.range.both', { low: nice(low), high: nice(high) }); }
    if (high !== null && high !== undefined) { return t('brief.range.max', { high: nice(high) }); }
    if (low !== null && low !== undefined) { return t('brief.range.min', { low: nice(low) }); }
    return '–';
  }
  /* the parameters of a finding as ready-to-insert strings: dates, numbers, minutes and labels in the person's language */
  function prep(kind, p) {
    p = p || {};
    var o = {};
    Object.keys(p).forEach(function (k) {
      var v = p[k];
      o[k] = v === null || v === undefined ? '–' : typeof v === 'string' ? (DATE_KEYS.indexOf(k) >= 0 && isDay(v) ? HC.day(v) : v) : nice(v);
    });
    if (/^prev_/.test(kind) && p.preset) { o.name = t('pv.p.' + p.preset); }
    if (/^lab_/.test(kind)) {
      o.range = rangeText(p.low, p.high);
      if (kind === 'lab_move') { o.pct = HC.signed(p.pct, 0, '%'); }
    } else if (/^weight_/.test(kind)) {
      o.kg = HC.signed(p.kg, 1, 'kg'); o.pct = HC.signed(p.pct, 1, '%'); o.start = nice(p.start, 1); o.end = nice(p.end, 1);
    } else if (/^rhr_/.test(kind)) {
      o.now = nice(p.now, 1); o.base = nice(p.base, 1); o.diff = HC.signed(p.diff, 1, 'bpm');
    } else if (/^sleep_/.test(kind)) {
      o.now = HC.hm(p.now); o.base = HC.hm(p.base); o.diff = HC.signed(p.diff, 0, 'min');
    } else if (/^steps_/.test(kind)) {
      o.now = nice(p.now, 0); o.base = nice(p.base, 0); o.pct = HC.signed(p.pct, 0, '%');
    } else if (/^bodyage_/.test(kind)) {
      o.now = nice(p.now, 1); o.then = nice(p.then, 1); o.diff = HC.signed(p.diff, 1, '');
    } else if (/^bp_/.test(kind)) {
      o.cat = t('bpc_' + p.cat);
    } else if (/^body_/.test(kind)) {
      if (p.region && p.region !== 'any') { o.region = t('body.reg.' + p.region); }
      if (p.factor) { o.when = t('body.trig.when.' + p.factor); }
      if (p.avg !== undefined) { o.avg = nice(p.avg, 1); }
    } else if (/^glucose_/.test(kind)) {
      if (p.value !== undefined) { o.value = nice(p.value, 1); }
    }
    return o;
  }
  /* the sentence parts of a finding (the server sends the keys in title and text) */
  function words(f) {
    var p = prep(f.kind, f.params);
    return { title: t(f.title, p), text: t(f.text, p), source: t('brief.src.' + f.source), tier: tier(f.priority), where: t('brief.src.' + f.source) };
  }
  /* the appointment note of the Today card: days until nextVisit when it is today or within the next 14 days, else null */
  function untilVisit(nextVisit, today) {
    if (!isDay(nextVisit) || !isDay(today)) { return null; }
    var n = dayDiff(today, nextVisit);
    return n >= 0 && n <= TODAY_DAYS ? n : null;
  }
  function untilText(n) { return n === 0 ? t('brief.today.now') : n === 1 ? t('brief.today.tomorrow') : t('brief.today.days', { n: n }); }
  /* what goes on the printout: the findings that are ticked (default: all) and the questions not asked yet */
  function printable(findings, off, questions) {
    return {
      findings: (findings || []).filter(function (f) { return !off[f.id]; }),
      questions: (questions || []).filter(function (q) { return !q.asked; }).map(function (q) { return q.text; })
    };
  }
  /* which sentence the list shows when there is nothing to list: 'nosources' | 'nodata' | 'empty' | 'empty_default' | null */
  function emptyKind(brief) {
    if (brief.findings.length) { return null; }
    if (!brief.checked.enabled) { return 'nosources'; }
    if (!brief.checked.sources) { return 'nodata'; }
    return brief.period.default ? 'empty_default' : 'empty';
  }
  function sourceState(s) { return !s.on ? 'off' : !s.has ? 'nodata' : s.count ? 'found' : 'none'; }
  function hintKind(brief, override) {
    return brief.period.clamped ? 'clamped' : override ? 'temp' : brief.period.default ? 'default' : 'saved';
  }

  /* ====================================================== small DOM helpers ====================================================== */
  function errMsg(ui, e) {
    var k = 'brief.err.' + (e && e.code), b = 'brief.bad.' + (e && e.code);
    return HC.i18n.t(k) !== k ? t(k) : HC.i18n.t(b) !== b ? t(b) : ui.errText(e);
  }
  function icon() {
    var s = doc.createElementNS(NS, 'svg');
    s.setAttribute('viewBox', '0 0 24 24'); s.setAttribute('class', 'hc-br-ico-svg'); s.setAttribute('aria-hidden', 'true'); s.setAttribute('focusable', 'false');
    ['M7 3.5h10a1.5 1.5 0 0 1 1.5 1.5v15A1.5 1.5 0 0 1 17 21.5H7A1.5 1.5 0 0 1 5.5 20V5A1.5 1.5 0 0 1 7 3.5z', 'M9 8h6', 'M9 12h6', 'M9 16h3.5'].forEach(function (d) {
      var p = doc.createElementNS(NS, 'path'); p.setAttribute('d', d); p.setAttribute('fill', 'none'); p.setAttribute('stroke', 'currentColor'); p.setAttribute('stroke-width', '1.8'); p.setAttribute('stroke-linecap', 'round'); p.setAttribute('stroke-linejoin', 'round'); s.appendChild(p);
    });
    return s;
  }
  var uid = 0;
  function nextId(p) { uid++; return 'hc-br-' + p + '-' + uid; }
  function moreTab() {
    Array.prototype.forEach.call(doc.querySelectorAll('.hc-tab'), function (a) { a.setAttribute('aria-selected', a.getAttribute('data-tab') === 'more' ? 'true' : 'false'); });
  }

  /* ====================================================== print sheet ====================================================== */
  function paper(S) {
    var br = S.data.brief, st = S.data.settings, pr = printable(br.findings, S.off, st.questions);
    var kids = [h('h1', { class: 'hc-br-p-title', text: t('brief.print.title') }),
      h('p', { class: 'hc-br-p-meta', text: t('brief.print.period', { from: HC.day(br.period.from), to: HC.day(br.period.to) }) })];
    if (st.reason) { kids.push(h('p', { class: 'hc-br-p-meta', text: t('brief.print.reason', { reason: st.reason }) })); }
    if (st.nextVisit) { kids.push(h('p', { class: 'hc-br-p-meta', text: t('brief.print.next', { day: HC.day(st.nextVisit) }) })); }
    kids.push(h('h2', { class: 'hc-br-p-h', text: t('brief.print.findings') }));
    if (pr.findings.length) {
      kids.push(h('ol', { class: 'hc-br-p-list' }, pr.findings.map(function (f) {
        var w = words(f);
        return h('li', {}, [h('strong', { text: w.title }), h('span', { class: 'hc-br-p-src', text: ' · ' + w.source }), h('div', { text: w.text })]);
      })));
    } else { kids.push(h('p', { class: 'hc-br-p-none', text: t('brief.print.none') })); }
    if (pr.questions.length) {
      kids.push(h('h2', { class: 'hc-br-p-h', text: t('brief.print.questions') }));
      kids.push(h('ul', { class: 'hc-br-p-q' }, pr.questions.map(function (q) { return h('li', {}, [h('span', { class: 'hc-br-p-box', 'aria-hidden': 'true' }), h('span', { text: q })]); })));
    }
    kids.push(h('p', { class: 'hc-br-p-note', text: t('brief.print.note') }));
    kids.push(h('p', { class: 'hc-br-p-note', text: t('brief.print.created', { day: HC.day(S.data.today) }) }));
    return h('div', { class: 'hc-br-paper' }, kids);
  }
  function openPrint(S, ui, opener) {
    closePrint();
    var pap = paper(S);
    var wrap_ = h('div', { class: 'hc-br-sheet-wrap' }, [pap]);
    var bar = h('div', { class: 'hc-br-print-bar' }, [h('strong', { text: t('brief.print.title') }), h('span', { class: 'hc-muted hc-small', text: t('brief.print.hint') }),
      ui.btn(t('brief.print.go'), function () { root.print(); }, 'hc-btn-primary'), ui.btn(t('brief.print.close'), closePrint)]);
    var ov = h('div', { class: 'hc-br-print-overlay', role: 'dialog', 'aria-modal': 'true', 'aria-label': t('brief.print.aria') }, [bar, h('div', { class: 'hc-br-print-scroll' }, [wrap_])]);
    doc.body.appendChild(ov); doc.body.classList.add('hc-br-printing');
    // on a narrow screen the A4 page is shown scaled down (printing always uses the real size)
    var px = 210 * 96 / 25.4, sc = Math.min(1, (root.innerWidth - 28) / px);
    wrap_.style.width = Math.round(px * sc) + 'px'; wrap_.style.margin = '0 auto';
    pap.style.transform = 'scale(' + sc + ')'; pap.style.transformOrigin = '0 0';
    wrap_.style.height = Math.round(pap.offsetHeight * sc) + 'px';
    S.printEl = ov; S.opener = opener || null;
    var first = bar.querySelector('button'); if (first) { first.focus(); }
    B._key = function (e) {
      if (e.key === 'Escape') { e.preventDefault(); closePrint(); return; }
      if (e.key !== 'Tab') { return; }
      var f = ov.querySelectorAll('button'); if (!f.length) { return; }
      var a = f[0], z = f[f.length - 1];
      if (e.shiftKey && doc.activeElement === a) { e.preventDefault(); z.focus(); } else if (!e.shiftKey && doc.activeElement === z) { e.preventDefault(); a.focus(); }
    };
    doc.addEventListener('keydown', B._key);
  }
  function closePrint() {
    var S = B.S;
    if (S && S.printEl && S.printEl.parentNode) { S.printEl.parentNode.removeChild(S.printEl); }
    var back = S && S.opener; if (S) { S.printEl = null; S.opener = null; }
    doc.body.classList.remove('hc-br-printing');
    if (B._key) { doc.removeEventListener('keydown', B._key); B._key = null; }
    if (back && back.isConnected) { back.focus(); }
  }

  /* ====================================================== the view ====================================================== */
  B.destroy = function () {
    closePrint();
    if (B.S) { B.S.alive = false; }
    B.S = null;
  };

  B.view = function (main, ui) {
    B.destroy();
    moreTab();
    var S = B.S = { alive: true, data: null, since: null, off: {}, focus: null };
    HC.clear(main).appendChild(h('div', { class: 'hc-card hc-br-loading', 'aria-busy': 'true', text: t('brief.loading') }));
    reload(main, ui, S);
  };

  function reload(main, ui, S, focusId) {
    return HC.api('GET', '/api/brief', undefined, { since: S.since }).then(function (d) {
      if (!S.alive) { return; }
      S.data = d; S.override = !!d.override;
      build(main, ui, S);
      if (focusId) { var el = main.querySelector('[data-fid="' + focusId + '"]'); if (el) { el.focus(); } }
    }, function (e) {
      if (!S.alive) { return; }
      HC.clear(main).appendChild(ui.card(t('brief.title'), [h('p', { text: errMsg(ui, e) }), ui.btn(t('brief.retry'), function () { B.view(main, ui); })]));
    });
  }

  /* saves a part of the settings, then runs `done` with the new answer */
  function save(ui, S, body, done) {
    return HC.api('PUT', '/api/brief', body).then(function (r) {
      if (!S.alive) { return; }
      S.data.settings = r.settings; ui.toast(t('brief.saved')); if (done) { done(); }
    }, function (e) { if (S.alive) { ui.toast(errMsg(ui, e), true); } });
  }

  function build(main, ui, S) {
    HC.clear(main);
    var d = S.data, st = d.settings, br = d.brief, root_ = h('div', { class: 'hc-br' });
    main.appendChild(root_);
    var again = function (fid) { reload(main, ui, S, fid); };

    /* ---- head: period, reason, next appointment ---- */
    var dateId = nextId('date'), reasonId = nextId('reason'), nextId_ = nextId('next');
    var dateIn = h('input', { type: 'date', id: dateId, 'data-fid': 'date', min: '2000-01-01', max: d.today, value: st.lastVisit || '' });
    dateIn.addEventListener('change', function () {
      var v = dateIn.value;
      if (v && (v > d.today || v < '2000-01-01')) { ui.toast(t('brief.bad.lastVisit'), true); dateIn.value = st.lastVisit || ''; return; }
      S.since = null;
      save(ui, S, { lastVisit: v || null }, function () { again('date'); });
    });
    var quick = QUICK.map(function (n) {
      var since = HC.addDays(d.today, -n), on = S.since === since;
      var b = ui.btn(t('brief.since.d', { n: n }), function () { S.since = since; again('q' + n); }, 'hc-btn-small hc-br-quick' + (on ? ' hc-chip-on' : ''));
      b.setAttribute('aria-pressed', on ? 'true' : 'false'); b.setAttribute('data-fid', 'q' + n);
      return b;
    });
    var clear = st.lastVisit ? ui.btn(t('brief.since.clear'), function () { S.since = null; save(ui, S, { lastVisit: null }, function () { again('date'); }); }, 'hc-btn-small') : null;
    var reasonIn = h('input', { type: 'text', id: reasonId, maxlength: String(d.limits.reason), placeholder: t('brief.reason.ph'), value: st.reason || '' });
    reasonIn.addEventListener('change', function () { save(ui, S, { reason: reasonIn.value.trim() }, function () { reasonIn.value = S.data.settings.reason; }); });
    var nextIn = h('input', { type: 'date', id: nextId_, min: d.today, value: st.nextVisit || '' });
    nextIn.addEventListener('change', function () { save(ui, S, { nextVisit: nextIn.value || null }); });
    var hk = hintKind(br, S.override);
    var hint = t('brief.since.hint_' + hk, { from: HC.day(br.period.from), to: HC.day(br.period.to), n: br.period.days });
    var printBtn = ui.btn(t('brief.print.button'), function () { openPrint(S, ui, printBtn); }, 'hc-btn-primary');
    root_.appendChild(h('section', { class: 'hc-card hc-br-head' }, [
      h('div', { class: 'hc-br-headrow' }, [h('span', { class: 'hc-br-ico', 'aria-hidden': 'true' }, [icon()]), h('div', {}, [h('h2', { text: t('brief.title') }), h('p', { class: 'hc-muted hc-br-intro', text: t('brief.intro') })])]),
      h('h3', { class: 'hc-br-h3', text: t('brief.since.title') }),
      h('div', { class: 'hc-br-grid' }, [
        h('div', { class: 'hc-field' }, [h('label', { for: dateId }, [h('span', { text: t('brief.since.label') })]), dateIn]),
        h('div', { class: 'hc-field' }, [h('label', { for: nextId_ }, [h('span', { text: t('brief.next.label') })]), nextIn])]),
      h('div', { class: 'hc-row hc-br-quickrow', role: 'group', 'aria-label': t('brief.since.quick') }, quick.concat(clear ? [clear] : [])),
      h('p', { class: 'hc-muted hc-small hc-br-hint', role: 'status', text: hint }),
      h('div', { class: 'hc-field' }, [h('label', { for: reasonId }, [h('span', { text: t('brief.reason.label') })]), reasonIn]),
      h('div', { class: 'hc-row' }, [printBtn])]));

    /* ---- findings ---- */
    var list = h('ol', { class: 'hc-br-list', 'aria-label': t('brief.find.title') });
    br.findings.forEach(function (f) {
      var w = words(f), cid = nextId('f');
      var cb = h('input', { type: 'checkbox', id: cid, 'aria-label': t('brief.find.print_aria', { title: w.title }) });
      cb.checked = !S.off[f.id];
      cb.addEventListener('change', function () { if (cb.checked) { delete S.off[f.id]; } else { S.off[f.id] = true; } });
      list.appendChild(h('li', { class: 'hc-br-f hc-br-t-' + w.tier, 'data-source': f.source, 'data-kind': f.kind }, [
        h('div', { class: 'hc-br-f-top' }, [h('span', { class: 'hc-br-badge hc-br-badge-src', text: w.source }), h('span', { class: 'hc-br-badge hc-br-badge-' + w.tier, title: t('brief.prio.num', { n: f.priority }), text: t('brief.prio.' + w.tier) })]),
        h('h3', { class: 'hc-br-f-title', text: w.title }),
        h('p', { class: 'hc-br-f-text', text: w.text }),
        h('div', { class: 'hc-br-f-foot' }, [
          h('label', { class: 'hc-br-check', for: cid }, [cb, h('span', { text: t('brief.find.print') })]),
          h('a', { class: 'hc-br-go', href: f.link, text: t('brief.open', { where: w.where }) })])]));
    });
    var ek = emptyKind(br), body = [h('p', { class: 'hc-muted hc-small', text: t('brief.find.intro') })];
    if (ek) {
      body.push(h('p', { class: 'hc-br-empty', role: 'status', text: t('brief.' + ek, { day: HC.day(br.period.from), sources: br.checked.sources, days: br.checked.days }) }));
    } else {
      body.push(list);
      if (br.more > 0) { body.push(h('p', { class: 'hc-muted hc-small hc-br-more', text: t('brief.more', { n: br.more }) })); }
    }
    root_.appendChild(h('section', { class: 'hc-card hc-br-findings' }, [h('h2', { text: t('brief.find.title') })].concat(body)));

    /* ---- sources ---- */
    var srcList = h('ul', { class: 'hc-br-srcs' });
    br.sources.forEach(function (s) {
      var sid = nextId('s'), cb = h('input', { type: 'checkbox', id: sid, 'data-fid': 's-' + s.key });
      cb.checked = s.on;
      cb.addEventListener('change', function () {
        var keys = (d.sourceKeys || SOURCES).filter(function (k) { return k === s.key ? cb.checked : st.sources.indexOf(k) >= 0; });
        save(ui, S, { sources: keys }, function () { again('s-' + s.key); });
      });
      var state = sourceState(s);
      var stText = state === 'found' ? t('brief.src.found', { n: s.count }) : state === 'none' ? t('brief.src.none') : state === 'nodata' ? t('brief.src.nodata') : '';
      srcList.appendChild(h('li', { class: 'hc-br-src' + (s.on ? '' : ' is-off') }, [h('label', { for: sid }, [cb, h('span', { class: 'hc-br-src-name', text: t('brief.src.' + s.key) })]),
        stText ? h('span', { class: 'hc-br-src-state hc-br-src-' + state, text: stText }) : null]));
    });
    root_.appendChild(h('section', { class: 'hc-card hc-br-sources' }, [h('h2', { text: t('brief.src.title') }), h('p', { class: 'hc-muted hc-small', text: t('brief.src.intro') }), srcList,
      h('p', { class: 'hc-muted hc-small', text: t('brief.src.private') })]));

    /* ---- questions ---- */
    root_.appendChild(questions(main, ui, S));

    /* ---- notes ---- */
    var nid = nextId('notes'), ta = h('textarea', { id: nid, rows: '5', maxlength: String(d.limits.notes), class: 'hc-input hc-br-notes' });
    ta.value = st.notes || '';
    var cnt = h('span', { class: 'hc-muted hc-small hc-br-count', text: t('brief.notes.count', { n: ta.value.length, max: d.limits.notes }) });
    ta.addEventListener('input', function () { cnt.textContent = t('brief.notes.count', { n: ta.value.length, max: d.limits.notes }); });
    root_.appendChild(h('section', { class: 'hc-card hc-br-notesbox' }, [h('h2', { text: t('brief.notes.title') }), h('p', { class: 'hc-muted hc-small', text: t('brief.notes.intro') }),
      h('div', { class: 'hc-field' }, [h('label', { for: nid }, [h('span', { text: t('brief.notes.label') })]), ta]),
      h('div', { class: 'hc-row' }, [ui.btn(t('brief.notes.save'), function () {
        HC.api('PUT', '/api/brief/notes', { notes: ta.value }).then(function (r) { S.data.settings = r.settings; ui.toast(t('brief.saved')); }, function (e) { ui.toast(errMsg(ui, e), true); });
      }), cnt])]));
  }

  function questions(main, ui, S) {
    var d = S.data, box = h('section', { class: 'hc-card hc-br-questions' });
    var inId = nextId('q');
    function render(focusAdd) {
      HC.clear(box);
      var qs = S.data.settings.questions, full = qs.length >= d.limits.questions;
      var ul = h('ul', { class: 'hc-br-qlist' });
      qs.forEach(function (q, i) {
        var cid = nextId('qc'), cb = h('input', { type: 'checkbox', id: cid, 'aria-label': t('brief.q.asked', { q: q.text }) });
        cb.checked = !!q.asked;
        var li = h('li', { class: 'hc-br-q' + (q.asked ? ' is-asked' : '') }, [
          h('label', { class: 'hc-br-qlabel', for: cid }, [cb, h('span', { class: 'hc-br-qtext', text: q.text })]),
          ui.btn(t('brief.q.del'), function () {
            HC.api('DELETE', '/api/brief/questions/' + i).then(function (r) { S.data.settings = r.settings; render(true); }, function (e) { ui.toast(errMsg(ui, e), true); });
          }, 'hc-btn-small hc-br-del')]);
        li.lastChild.setAttribute('aria-label', t('brief.q.del_aria', { q: q.text }));
        cb.addEventListener('change', function () {
          HC.api('PUT', '/api/brief/questions/' + i, { asked: cb.checked }).then(function (r) { S.data.settings = r.settings; li.classList.toggle('is-asked', cb.checked); },
            function (e) { cb.checked = !cb.checked; ui.toast(errMsg(ui, e), true); });
        });
        ul.appendChild(li);
      });
      var input = h('input', { type: 'text', id: inId, 'data-fid': 'q-add', maxlength: String(d.limits.question), placeholder: t('brief.q.ph'), disabled: full ? 'disabled' : null });
      var add = function () {
        var v = input.value.trim();
        if (!v) { input.focus(); return; }
        HC.api('POST', '/api/brief/questions', { text: v }).then(function (r) { S.data.settings = r.settings; render(true); }, function (e) { ui.toast(errMsg(ui, e), true); });
      };
      var addBtn = ui.btn(t('brief.q.add'), add, 'hc-btn-primary'); if (full) { addBtn.disabled = true; }
      input.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); add(); } });
      box.appendChild(h('h2', { text: t('brief.q.title') }));
      box.appendChild(h('p', { class: 'hc-muted hc-small', text: t('brief.q.intro') }));
      box.appendChild(qs.length ? ul : h('p', { class: 'hc-muted hc-br-qempty', text: t('brief.q.empty') }));
      box.appendChild(h('div', { class: 'hc-br-qadd' }, [h('label', { class: 'hc-br-sr', for: inId, text: t('brief.q.label') }), input, addBtn]));
      box.appendChild(h('p', { class: 'hc-muted hc-small', text: full ? t('brief.q.full', { max: d.limits.questions }) : t('brief.q.count', { n: qs.length, max: d.limits.questions }) }));
      if (focusAdd && !full) { input.focus(); }
    }
    render(false);
    return box;
  }

  /* ====================================================== entry cards (Today, More) ====================================================== */
  B.todayCard = function (ui) {
    var slot = h('div', { class: 'hc-br-todayslot' });
    HC.api('GET', '/api/brief', undefined, { brief: '0' }).then(function (d) {
      var n = untilVisit(d.settings && d.settings.nextVisit, d.today);
      if (n === null) { slot.remove(); return; }
      slot.appendChild(h('a', { class: 'hc-card hc-br-mini hc-br-soon', href: '#brief' }, [
        h('span', { class: 'hc-br-ico', 'aria-hidden': 'true' }, [icon()]),
        h('div', { class: 'hc-br-mini-main' }, [h('div', { class: 'hc-br-mini-title', text: untilText(n) }), h('div', { class: 'hc-muted hc-small', text: t('brief.title') })]),
        h('span', { class: 'hc-br-go-arrow', 'aria-hidden': 'true', text: '›' })]));
    }, function () { slot.remove(); });
    return slot;
  };
  B.moreCard = function (ui) {
    return h('a', { class: 'hc-card hc-br-mini hc-br-more-card', href: '#brief' }, [
      h('span', { class: 'hc-br-ico', 'aria-hidden': 'true' }, [icon()]),
      h('div', { class: 'hc-br-mini-main' }, [h('div', { class: 'hc-br-mini-title', text: t('brief.title') }), h('div', { class: 'hc-muted hc-small', text: t('brief.more.text') })]),
      h('span', { class: 'hc-br-go-arrow', 'aria-hidden': 'true', text: '›' })]);
  };

  B._pure = { SOURCES: SOURCES, QUICK: QUICK, TODAY_DAYS: TODAY_DAYS, isDay: isDay, dayDiff: dayDiff, tier: tier, nice: nice, rangeText: rangeText, prep: prep, untilVisit: untilVisit,
    printable: printable, emptyKind: emptyKind, sourceState: sourceState, hintKind: hintKind };
  if (typeof module === 'object' && module.exports) { module.exports = B; }
})(typeof self !== 'undefined' ? self : this);
