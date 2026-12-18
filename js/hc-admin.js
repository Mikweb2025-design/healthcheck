/* SPDX-License-Identifier: AGPL-3.0-or-later
 * Administration settings of Health Check. Draws the form from /api/admin/settings; the API key is write-only. */
(function () {
  'use strict';
  var root = document.getElementById('hc-admin');
  if (!root) { return; }
  var L = ((document.documentElement.lang || 'en').slice(0, 2));
  if (['de', 'it', 'es'].indexOf(L) < 0) { L = 'en'; }
  var T = {
    en: { title: 'Health Check', intro: 'App-wide settings. Health data stays per user; administrators cannot read it here.', access: 'Access', groups: 'Limit to groups', groups_hint: 'Nobody ticked = every user of this Nextcloud can use the app. (Nextcloud’s own “enable for specific groups” in Apps works too.)',
      ai: 'AI', ai_on: 'Enable AI features', gemini_note: 'Gemini: a free key from Google AI Studio is for your own use only. Everything the AI sees (health values) is sent to Google, and on the free tier Google staff may read it. If other people use this server, Google’s terms require the paid tier (in the EU, Switzerland and the UK).', provider: 'Provider', url: 'Endpoint (OpenAI-compatible chat completions)', model: 'Model', key: 'API key', key_set: 'A key is saved. Leave empty to keep it.', key_none: 'No key saved', key_clear: 'Remove saved key', key_hint: 'Stored as a sensitive value. Not needed for a local model such as Ollama.',
      chat: 'Allow the “Ask your data” chat', tasks: 'Allow AI check-up, explanations and doctor questions', labs: 'Let people share lab result aggregates with the AI (each person must also switch it on; never raw reports)', per_hour: 'Requests per user and hour', per_day: 'Requests per user and day', tokens: 'Maximum answer length (tokens)', timeout: 'Timeout (seconds)',
      test: 'Test connection', testing: 'Testing…', test_ok: 'Works', test_fail: 'Failed',
      reports: 'Weekly report', mode: 'Who writes the weekly report', m_n8n: 'An automation (n8n webhook of each user)', m_builtin: 'This server, with the AI above (Monday morning, no automation needed)',
      integ: 'Integrations', ingest: 'Allow the daily push from the phone (iPhone Shortcuts, Android automation apps)', webhooks: 'Allow users to set a webhook to an automation', sharing: 'Allow time-limited read-only share links (public pages without login, e.g. for a doctor)',
      defaults: 'Defaults for users', dlang: 'App language when the Nextcloud language is not supported', rlang: 'Doctor report language (empty = same as the app)', same: 'same as the app',
      stats: 'Usage', users: 'Users of the app', calls: 'AI requests in the last 24 hours', save: 'Save', saved: 'Saved', err: 'Could not save: ', ai_ready: 'AI is ready', ai_off: 'AI is not usable yet (switched off, or endpoint, model or key missing)', local_hint: 'A local address needs allow_local_remote_servers in config.php.' },
    de: { title: 'Gesundheits-Check', intro: 'App-weite Einstellungen. Gesundheitsdaten bleiben pro Person; Administratoren sehen sie hier nicht.', access: 'Zugriff', groups: 'Auf Gruppen beschränken', groups_hint: 'Nichts angehakt = alle Nutzer dieser Nextcloud dürfen die App nutzen. (Auch „für bestimmte Gruppen aktivieren“ unter Apps funktioniert.)',
      ai: 'KI', ai_on: 'KI-Funktionen aktivieren', gemini_note: 'Gemini: Ein kostenloser Schlüssel aus Google AI Studio ist nur für den eigenen Gebrauch gedacht. Alles, was die KI sieht (Gesundheitswerte), geht an Google, und im kostenlosen Tarif können Google-Mitarbeitende es lesen. Nutzen weitere Personen diesen Server, verlangen die Google-Bedingungen den bezahlten Tarif (in der EU, der Schweiz und Großbritannien).', provider: 'Anbieter', url: 'Endpunkt (OpenAI-kompatibel, Chat Completions)', model: 'Modell', key: 'API-Schlüssel', key_set: 'Ein Schlüssel ist gespeichert. Leer lassen, um ihn zu behalten.', key_none: 'Kein Schlüssel gespeichert', key_clear: 'Gespeicherten Schlüssel entfernen', key_hint: 'Wird als sensibler Wert gespeichert. Für ein lokales Modell wie Ollama nicht nötig.',
      chat: 'Chat „Frag deine Daten“ erlauben', tasks: 'KI-Check-up, Erklärungen und Arztfragen erlauben', labs: 'Personen dürfen Aggregate ihrer Laborwerte an die KI geben (jede Person muss es zusätzlich einschalten; nie Rohberichte)', per_hour: 'Anfragen pro Person und Stunde', per_day: 'Anfragen pro Person und Tag', tokens: 'Maximale Antwortlänge (Tokens)', timeout: 'Zeitlimit (Sekunden)',
      test: 'Verbindung testen', testing: 'Teste…', test_ok: 'Funktioniert', test_fail: 'Fehlgeschlagen',
      reports: 'Wochenbericht', mode: 'Wer schreibt den Wochenbericht', m_n8n: 'Eine Automatisierung (n8n-Webhook jeder Person)', m_builtin: 'Dieser Server mit der KI oben (Montagmorgen, keine Automatisierung nötig)',
      integ: 'Integrationen', ingest: 'Täglichen Push vom Handy erlauben (iPhone-Kurzbefehle, Android-Automatisierungs-Apps)', webhooks: 'Webhook zu einer Automatisierung erlauben', sharing: 'Zeitlich begrenzte Freigabelinks erlauben (öffentliche Seiten ohne Anmeldung, nur lesen, z. B. für die Ärztin)',
      defaults: 'Standardwerte für Nutzer', dlang: 'App-Sprache, wenn die Nextcloud-Sprache nicht unterstützt wird', rlang: 'Sprache des Arztberichts (leer = wie die App)', same: 'wie die App',
      stats: 'Nutzung', users: 'Nutzer der App', calls: 'KI-Anfragen in den letzten 24 Stunden', save: 'Speichern', saved: 'Gespeichert', err: 'Speichern fehlgeschlagen: ', ai_ready: 'KI ist bereit', ai_off: 'KI ist noch nicht nutzbar (aus, oder Endpunkt, Modell oder Schlüssel fehlt)', local_hint: 'Eine lokale Adresse braucht allow_local_remote_servers in der config.php.' },
    it: { title: 'Health Check', intro: 'Impostazioni valide per tutta l’app. I dati di salute restano per utente; gli amministratori qui non li vedono.', access: 'Accesso', groups: 'Limita a gruppi', groups_hint: 'Nessuno selezionato = tutti gli utenti di questo Nextcloud possono usare l’app. (Funziona anche «abilita per gruppi specifici» in App.)',
      ai: 'IA', ai_on: 'Attiva le funzioni IA', gemini_note: 'Gemini: una chiave gratuita di Google AI Studio è solo per uso personale. Tutto ciò che l’IA vede (valori di salute) viene inviato a Google e nel piano gratuito il personale di Google può leggerlo. Se altre persone usano questo server, i termini di Google richiedono il piano a pagamento (nell’UE, in Svizzera e nel Regno Unito).', provider: 'Provider', url: 'Endpoint (compatibile OpenAI, chat completions)', model: 'Modello', key: 'Chiave API', key_set: 'Una chiave è salvata. Lascia vuoto per tenerla.', key_none: 'Nessuna chiave salvata', key_clear: 'Rimuovi la chiave salvata', key_hint: 'Salvata come valore sensibile. Non serve per un modello locale come Ollama.',
      chat: 'Consenti la chat «Chiedi ai tuoi dati»', tasks: 'Consenti check-up IA, spiegazioni e domande per il medico', labs: 'Consenti di dare all’IA aggregati degli esami del sangue (ogni persona deve attivarlo; mai i referti)', per_hour: 'Richieste per utente e ora', per_day: 'Richieste per utente e giorno', tokens: 'Lunghezza massima della risposta (token)', timeout: 'Timeout (secondi)',
      test: 'Prova la connessione', testing: 'Provo…', test_ok: 'Funziona', test_fail: 'Non riuscito',
      reports: 'Report settimanale', mode: 'Chi scrive il report settimanale', m_n8n: 'Un’automazione (webhook n8n di ogni utente)', m_builtin: 'Questo server, con l’IA sopra (lunedì mattina, nessuna automazione necessaria)',
      integ: 'Integrazioni', ingest: 'Consenti l’invio giornaliero dal telefono (Comandi rapidi iPhone, app di automazione Android)', webhooks: 'Consenti agli utenti un webhook verso un’automazione', sharing: 'Consenti link di condivisione a tempo (pagine pubbliche senza accesso, sola lettura, ad es. per il medico)',
      defaults: 'Valori predefiniti per gli utenti', dlang: 'Lingua dell’app se la lingua di Nextcloud non è supportata', rlang: 'Lingua del referto per il medico (vuoto = come l’app)', same: 'come l’app',
      stats: 'Utilizzo', users: 'Utenti dell’app', calls: 'Richieste IA nelle ultime 24 ore', save: 'Salva', saved: 'Salvato', err: 'Salvataggio non riuscito: ', ai_ready: 'L’IA è pronta', ai_off: 'L’IA non è ancora utilizzabile (spenta, oppure mancano endpoint, modello o chiave)', local_hint: 'Un indirizzo locale richiede allow_local_remote_servers in config.php.' },
    es: { title: 'Health Check', intro: 'Ajustes de toda la app. Los datos de salud se guardan por persona; los administradores no pueden leerlos aquí.', access: 'Acceso', groups: 'Limitar a grupos', groups_hint: 'Si no marcas ninguno, cualquier usuario de este Nextcloud puede usar la app. (También funciona “activar para grupos específicos” en Apps de Nextcloud.)',
      ai: 'IA', ai_on: 'Activar las funciones de IA', gemini_note: 'Gemini: una clave gratuita de Google AI Studio es solo para uso personal. Todo lo que ve la IA (valores de salud) se envía a Google y, en el plan gratuito, el personal de Google puede leerlo. Si otras personas usan este servidor, los términos de Google exigen el plan de pago (en la UE, Suiza y el Reino Unido).', provider: 'Proveedor', url: 'Endpoint (chat completions compatible con OpenAI)', model: 'Modelo', key: 'Clave de API', key_set: 'Hay una clave guardada. Déjalo vacío para conservarla.', key_none: 'No hay ninguna clave guardada', key_clear: 'Eliminar la clave guardada', key_hint: 'Se guarda como valor sensible. No hace falta para un modelo local como Ollama.',
      chat: 'Permitir el chat “Pregunta a tus datos”', tasks: 'Permitir el chequeo con IA, las explicaciones y las preguntas para el médico', labs: 'Permitir que las personas compartan con la IA datos agregados de sus análisis de sangre (cada persona también debe activarlo; nunca los informes originales)', per_hour: 'Solicitudes por persona y hora', per_day: 'Solicitudes por persona y día', tokens: 'Longitud máxima de la respuesta (tokens)', timeout: 'Tiempo de espera (segundos)',
      test: 'Probar la conexión', testing: 'Probando…', test_ok: 'Funciona', test_fail: 'Ha fallado',
      reports: 'Informe semanal', mode: 'Quién escribe el informe semanal', m_n8n: 'Una automatización (webhook de n8n de cada persona)', m_builtin: 'Este servidor, con la IA de arriba (lunes por la mañana, sin necesidad de automatización)',
      integ: 'Integraciones', ingest: 'Permitir el envío diario desde el teléfono (Atajos del iPhone, apps de automatización de Android)', webhooks: 'Permitir que los usuarios configuren un webhook hacia una automatización', sharing: 'Permitir enlaces de solo lectura con caducidad (páginas públicas sin inicio de sesión, p. ej. para un médico)',
      defaults: 'Valores predeterminados para los usuarios', dlang: 'Idioma de la app cuando no se admite el idioma de Nextcloud', rlang: 'Idioma del informe para el médico (vacío = el mismo que el de la app)', same: 'el mismo que el de la app',
      stats: 'Uso', users: 'Usuarios de la app', calls: 'Solicitudes de IA en las últimas 24 horas', save: 'Guardar', saved: 'Guardado', err: 'No se pudo guardar: ', ai_ready: 'La IA está lista', ai_off: 'La IA aún no se puede usar (desactivada, o falta el endpoint, el modelo o la clave)', local_hint: 'Una dirección local requiere allow_local_remote_servers en config.php.' }
  }[L];
  var PROV = { ionos: 'IONOS AI Model Hub', openai: 'OpenAI', anthropic: 'Claude (Anthropic API)', mistral: 'Mistral', opencode: 'OpenCode (on this server, via bridge)', openrouter: 'OpenRouter', gemini: 'Google Gemini', ollama: 'Ollama (local)', custom: 'Custom' };
  var LANGS = { de: 'Deutsch', en: 'English', it: 'Italiano', es: 'Español' };

  function url(p) { return (window.OC && OC.generateUrl) ? OC.generateUrl('/apps/healthcheck' + p) : '/index.php/apps/healthcheck' + p; }
  function tok() { return (window.OC && OC.requestToken) || (document.head && document.head.getAttribute('data-requesttoken')) || ''; }
  function api(method, p, body) {
    return fetch(url(p), { method: method, headers: { 'Content-Type': 'application/json', requesttoken: tok(), 'OCS-APIREQUEST': 'true' }, body: body ? JSON.stringify(body) : undefined, credentials: 'same-origin' })
      .then(function (r) { return r.json().then(function (j) { if (!r.ok) { throw j; } return j; }); });
  }
  function h(tag, attrs, kids) {
    var e = document.createElement(tag), k;
    for (k in (attrs || {})) { if (k === 'text') { e.textContent = attrs[k]; } else if (k === 'class') { e.className = attrs[k]; } else { e.setAttribute(k, attrs[k]); } }
    (kids || []).forEach(function (c) { if (c) { e.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); } });
    return e;
  }
  var uid = 0;
  function field(label, input, hint) { var id = 'hca' + (++uid); input.id = id; return h('div', { class: 'hc-adm-row' }, [h('label', { for: id, text: label }), input, hint ? h('p', { class: 'hc-adm-muted', text: hint }) : null]); }
  function check(label, on) { var i = h('input', { type: 'checkbox', class: 'checkbox' }); i.checked = !!on; var id = 'hca' + (++uid); i.id = id; return { el: h('div', { class: 'hc-adm-row hc-adm-check' }, [i, h('label', { for: id, text: label })]), input: i }; }
  function sel(opts, val) { var s = h('select'); Object.keys(opts).forEach(function (k) { var o = h('option', { value: k, text: opts[k] }); if (k === val) { o.selected = true; } s.appendChild(o); }); return s; }
  function num(v, lo, hi) { var i = h('input', { type: 'number', min: lo, max: hi }); i.value = v; return i; }
  function section(title, kids) { return h('div', { class: 'hc-adm-card' }, [h('h3', { text: title })].concat(kids)); }

  function draw(d) {
    var f = h('form', { class: 'hc-adm' });
    var status = h('p', { class: 'hc-adm-status ' + (d.ai_ready ? 'ok' : 'warn'), text: d.ai_ready ? T.ai_ready : T.ai_off });
    var gBox = h('div', { class: 'hc-adm-groups' });
    var gIn = {};
    d.groups.concat(d.allowed_groups.filter(function (g) { return d.groups.indexOf(g) < 0; })).forEach(function (g) {
      var c = check(g, d.allowed_groups.indexOf(g) >= 0); gIn[g] = c.input; gBox.appendChild(c.el);
    });
    var aiOn = check(T.ai_on, d.ai_enabled), chat = check(T.chat, d.ai_chat), tasks = check(T.tasks, d.ai_tasks), labsAi = check(T.labs, d.ai_labs);
    var prov = sel(PROV, d.ai_provider), urlI = h('input', { type: 'url' }), modelI = h('input', { type: 'text' }), keyI = h('input', { type: 'password', autocomplete: 'new-password' });
    urlI.value = d.ai_url; modelI.value = d.ai_model; keyI.placeholder = d.ai_key_set ? '••••••••' : '';
    var keyClear = check(T.key_clear, false);
    var gemNote = h('p', { class: 'hc-adm-status warn hc-adm-note', text: T.gemini_note });
    var showGem = function () { gemNote.hidden = prov.value !== 'gemini'; };
    showGem();
    prov.addEventListener('change', function () { showGem(); var p = d.providers[prov.value]; if (p && prov.value !== 'custom') { urlI.value = p.url; modelI.value = p.model; } });
    var perH = num(d.ai_per_hour, 1, 200), perD = num(d.ai_per_day, 1, 2000), tokI = num(d.ai_max_tokens, 200, 16000), toI = num(d.ai_timeout, 10, 600);
    var testOut = h('span', { class: 'hc-adm-muted' }), testBtn = h('button', { type: 'button', text: T.test });
    testBtn.addEventListener('click', function () {
      testBtn.disabled = true; testOut.textContent = T.testing; testOut.className = 'hc-adm-muted';
      api('POST', '/api/admin/test', { ai_url: urlI.value, ai_model: modelI.value, ai_api_key: keyI.value }).then(function (r) {
        testOut.textContent = r.ok ? T.test_ok + ' · ' + r.model + ' · ' + r.ms + ' ms' : T.test_fail + ': ' + r.error + ((/request_failed/.test(r.error) && /^https?:\/\/(localhost|127\.|10\.|192\.168\.|172\.)/.test(urlI.value)) ? ' (' + T.local_hint + ')' : '');
        testOut.className = r.ok ? 'hc-adm-ok' : 'hc-adm-bad';
      }, function (e) { testOut.textContent = T.test_fail + ': ' + (e && e.error || ''); testOut.className = 'hc-adm-bad'; }).then(function () { testBtn.disabled = false; });
    });
    var mode = sel({ n8n: T.m_n8n, builtin: T.m_builtin }, d.report_mode);
    var ingest = check(T.ingest, d.allow_ingest), hooks = check(T.webhooks, d.allow_webhooks), sharing = check(T.sharing, d.allow_sharing);
    var dl = sel(LANGS, d.default_lang), rl = sel(Object.assign({ '': T.same }, LANGS), d.default_report_lang);
    var msg = h('span', { class: 'hc-adm-muted' }), save = h('button', { type: 'submit', class: 'primary', text: T.save });

    f.appendChild(section(T.access, [h('p', { class: 'hc-adm-muted', text: T.groups_hint }), h('strong', { text: T.groups }), gBox]));
    f.appendChild(section(T.ai, [status, aiOn.el, field(T.provider, prov), gemNote, field(T.url, urlI), field(T.model, modelI),
      field(T.key, keyI, (d.ai_key_set ? T.key_set : T.key_none) + ' ' + T.key_hint), d.ai_key_set ? keyClear.el : null,
      chat.el, tasks.el, labsAi.el, field(T.per_hour, perH), field(T.per_day, perD), field(T.tokens, tokI), field(T.timeout, toI), h('div', { class: 'hc-adm-row' }, [testBtn, ' ', testOut])]));
    f.appendChild(section(T.reports, [field(T.mode, mode)]));
    f.appendChild(section(T.integ, [ingest.el, hooks.el, sharing.el]));
    f.appendChild(section(T.defaults, [field(T.dlang, dl), field(T.rlang, rl)]));
    f.appendChild(section(T.stats, [h('p', { text: T.users + ': ' + d.stats.users }), h('p', { text: T.calls + ': ' + d.stats.ai_calls_24h })]));
    f.appendChild(h('div', { class: 'hc-adm-row' }, [save, ' ', msg]));
    f.addEventListener('submit', function (ev) {
      ev.preventDefault(); save.disabled = true; msg.textContent = '';
      var body = {
        ai_enabled: aiOn.input.checked, ai_chat: chat.input.checked, ai_tasks: tasks.input.checked, ai_labs: labsAi.input.checked, ai_provider: prov.value, ai_url: urlI.value, ai_model: modelI.value,
        ai_per_hour: perH.value, ai_per_day: perD.value, ai_max_tokens: tokI.value, ai_timeout: toI.value, report_mode: mode.value, allow_ingest: ingest.input.checked, allow_webhooks: hooks.input.checked, allow_sharing: sharing.input.checked,
        default_lang: dl.value, default_report_lang: rl.value, allowed_groups: Object.keys(gIn).filter(function (g) { return gIn[g].checked; })
      };
      if (keyI.value.trim() !== '') { body.ai_api_key = keyI.value.trim(); }
      if (keyClear.input.checked) { body.ai_api_key_clear = true; }
      api('PUT', '/api/admin/settings', body).then(function (r) { root.textContent = ''; draw(r); var m = root.querySelector('.hc-adm-status'); if (m) { m.insertAdjacentText('afterend', ''); } flash(T.saved); },
        function (e) { msg.textContent = T.err + ((e && e.fields) ? e.fields.join(', ') : (e && e.error) || ''); msg.className = 'hc-adm-bad'; save.disabled = false; });
    });
    root.appendChild(h('h2', { text: T.title })); root.appendChild(h('p', { class: 'hc-adm-muted', text: T.intro })); root.appendChild(f);
  }
  function flash(t) { var m = root.querySelector('.hc-adm .hc-adm-row:last-child span'); if (m) { m.textContent = t; m.className = 'hc-adm-ok'; } }

  api('GET', '/api/admin/settings').then(function (d) { root.textContent = ''; draw(d); }, function () { root.textContent = 'Health Check: could not load the settings.'; });
})();
