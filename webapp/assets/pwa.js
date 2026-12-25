/* snippet - scrittura che non perde testo, su ogni pagina.
   1. Bozze: cio' che si scrive in un modulo con data-draft viene salvato sul
      dispositivo (localStorage) mentre si digita, e ritrovato dopo un
      ricaricamento, un accesso scaduto o un browser chiuso.
   2. Invio: i moduli partono con fetch; se il token CSRF e' scaduto se ne
      prende uno nuovo e si riprova, se manca l'accesso la bozza resta qui.
   3. Coda offline (IndexedDB): senza rete la voce va in coda, con i suoi
      allegati, e parte da sola,
      con la data in cui e' stata scritta. client_id fa si' che un invio
      ripetuto non crei doppioni.
   4. Allegati (files.js) e contenuti condivisi da altre app (sw.js). */
(() => {
  'use strict';

  if ('serviceWorker' in navigator) {
    addEventListener('load', () => {
      navigator.serviceWorker.register('sw.js').catch((e) => console.warn('SW non registrato:', e));
    });
  }

  const $ = (id) => document.getElementById(id);
  // tempo massimo di attesa; i browser senza AbortSignal.timeout ne fanno a meno
  const limit = (ms) => (AbortSignal.timeout ? AbortSignal.timeout(ms) : undefined);
  const uid = () => {
    const b = crypto.getRandomValues(new Uint8Array(16));
    return Array.from(b, (x) => x.toString(16).padStart(2, '0')).join('');
  };
  const when = (ts) => new Date(ts).toLocaleString('it-IT', { dateStyle: 'short', timeStyle: 'short' });

  function el(tag, props, ...kids) {
    const n = Object.assign(document.createElement(tag), props || {});
    n.append(...kids);
    return n;
  }

  let toastTimer;
  function toast(msg) {
    let t = $('pwa-toast');
    if (!t) {
      t = el('div', { id: 'pwa-toast' });
      t.setAttribute('role', 'status');
      document.body.append(t);
    }
    t.textContent = msg;
    t.hidden = false;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => { t.hidden = true; }, 6000);
  }

  /* ----------------------------------------------------------- sessione */

  let token = '';
  function setCsrf(t) {
    token = t;
    document.querySelectorAll('input[name="csrf"]').forEach((i) => { i.value = t; });
  }
  /** true = accesso valido e token aggiornato, false = serve il login. Senza rete lancia. */
  async function refreshSession() {
    const r = await fetch('session.php', { cache: 'no-store', credentials: 'same-origin', signal: limit(20000) });
    const j = await r.json();
    if (j.ok) setCsrf(j.csrf);
    return !!j.ok;
  }

  // Pagina lasciata aperta a lungo: al ritorno si rinnova il token di tutti i
  // moduli, cosi' nessun pulsante risponde "CSRF non valido".
  let hiddenAt = 0;
  document.addEventListener('visibilitychange', () => {
    if (document.hidden) { hiddenAt = Date.now(); return; }
    if (hiddenAt && Date.now() - hiddenAt > 5 * 60000 && document.querySelector('input[name="csrf"]')
        && !/login\.php$/.test(location.pathname)) {
      refreshSession().catch(() => {});
    }
  });

  /**
   * POST di un modulo. Risolve sempre con un oggetto {ok, ...}; lancia solo
   * se il server non ha risposto (rete assente, troppo lenta, caduta a meta').
   */
  async function post(url, fields, files = [], retried = false) {
    if (!token) token = document.querySelector('input[name="csrf"]')?.value || '';
    if (files.length) return postFiles(url, fields, files, retried);
    const r = await fetch(url, {
      method: 'POST', credentials: 'same-origin', signal: limit(60000),
      body: new URLSearchParams({ ...fields, csrf: token, ajax: '1' }),
    });
    let j;
    try { j = await r.json(); } catch (e) { j = { ok: false, error: 'il server ha risposto con un errore (' + r.status + ')' }; }
    if (r.status === 403 && j.csrf && !retried) { setCsrf(j.csrf); return post(url, fields, [], true); }
    return j;
  }
  /** Come post(), con allegati: XMLHttpRequest, l'unico che dice a che punto e' l'invio. */
  function postFiles(url, fields, files, retried) {
    const fd = new FormData();
    for (const [k, v] of Object.entries({ ...fields, csrf: token, ajax: '1' })) fd.set(k, v);
    let bytes = 0;
    for (const f of files) { fd.append(f.voice ? 'voice[]' : 'files[]', f.blob, f.name); bytes += f.blob.size; }
    const state = $('attachState') || $('draftState');
    return new Promise((res, rej) => {
      const x = new XMLHttpRequest();
      x.open('POST', url);
      x.timeout = 60000 + bytes / 20;        // almeno 20 KB al secondo
      x.upload.onprogress = (e) => { if (state && e.lengthComputable) state.textContent = 'Invio degli allegati: ' + Math.floor(100 * e.loaded / e.total) + '%'; };
      x.onerror = x.ontimeout = x.onabort = () => { if (state) state.textContent = ''; rej(new Error('rete')); };
      x.onload = () => {
        if (state) state.textContent = '';
        let j;
        try { j = JSON.parse(x.responseText); } catch (e) { j = { ok: false, error: x.status === 413 ? 'allegati troppo grandi per il server' : 'il server ha risposto con un errore (' + x.status + ')' }; }
        if (x.status === 403 && j.csrf && !retried) { setCsrf(j.csrf); post(url, fields, files, true).then(res, rej); return; }
        res(j);
      };
      x.send(fd);
    });
  }

  /* --------------------------------------------------------------- bozze */

  const drafts = {
    get(k) { try { return JSON.parse(localStorage.getItem('snippet-draft:' + k)); } catch (e) { return null; } },
    set(k, v) {
      try { localStorage.setItem('snippet-draft:' + k, JSON.stringify(v)); return true; } catch (e) { return false; }
    },
    del(k) { try { localStorage.removeItem('snippet-draft:' + k); } catch (e) { /* storage negato */ } },
  };

  /** Collega un modulo al salvataggio automatico. main = campo del testo. */
  function bindDraft(form, main, others) {
    const key = form.dataset.draft;
    const box = $('draftBox');
    const state = $('draftState');
    const start = values();
    let timer;

    function values() {
      const v = {};
      for (const f of [main, ...others]) v[f] = form.elements[f] ? form.elements[f].value : '';
      return v;
    }
    const same = (a, b) => [main, ...others].every((f) => (a[f] || '') === (b[f] || ''));
    const empty = (v) => !(v[main] || '').trim() && !others.some((f) => (v[f] || '').trim());

    function save() {
      clearTimeout(timer);
      timer = 0;
      const v = values();
      if (same(v, start) || empty(v)) { drafts.del(key); if (state) state.textContent = ''; return; }
      const ok = drafts.set(key, { ...v, base: form.elements.base?.value || '', ts: Date.now() });
      if (state) {
        state.textContent = ok ? 'Bozza salvata su questo dispositivo alle '
          + new Date().toLocaleTimeString('it-IT', { hour: '2-digit', minute: '2-digit' })
          : 'Bozza non salvabile: la memoria del browser è piena o disattivata';
      }
    }
    form.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(save, 400); });
    addEventListener('pagehide', () => { if (timer) save(); });
    document.addEventListener('visibilitychange', () => { if (document.hidden && timer) save(); });

    function fill(d) {
      for (const f of [main, ...others]) if (form.elements[f]) form.elements[f].value = d[f] || '';
      // si riparte dalla versione su cui la bozza era stata scritta: se nel
      // frattempo la voce e' cambiata, il server chiede conferma
      if (form.elements.base && d.base) form.elements.base.value = d.base;
      save();
    }

    // Bozze lasciate da una visita precedente. Vengono spostate in un elenco a
    // parte: cio' che si scrive adesso non le sovrascrive.
    const oldKey = key + '~';
    let old = drafts.get(oldKey) || [];
    const last = drafts.get(key);
    if (last && !same(last, start) && !empty(last)) {
      if (!old.some((o) => same(o, last))) old.unshift(last);
    }
    drafts.del(key);
    old = old.filter((o) => !same(o, start)).slice(0, 10);

    function store() { if (old.length) drafts.set(oldKey, old); else drafts.del(oldKey); }
    function show() {
      store();
      if (!box) return;
      box.hidden = !old.length;
      box.replaceChildren(el('b', { textContent: old.length === 1 ? 'Testo non salvato' : 'Testi non salvati' }));
      old.forEach((d, i) => {
        const use = el('button', { type: 'button', className: 'btn', textContent: 'Riprendi' });
        const drop = el('button', { type: 'button', className: 'btn', textContent: 'Scarta' });
        use.onclick = () => {
          const now = values();
          old.splice(i, 1);
          if (!same(now, start) && !empty(now)) old.unshift({ ...now, base: form.elements.base?.value || '', ts: Date.now() });
          fill(d); show();
          form.elements[main].focus();
        };
        drop.onclick = () => { if (confirm('Scartare questo testo?')) { old.splice(i, 1); show(); } };
        box.append(el('div', { className: 'draft-item' },
          el('div', { className: 'meta', textContent: when(d.ts) }),
          el('div', { className: 'small', textContent: (d.title ? d.title + ' — ' : '') + (d[main] || '').slice(0, 160) }),
          el('div', { className: 'btns' }, use, drop)));
      });
    }

    if (old.length === 1 && empty(start)) {
      // modulo vuoto e una sola bozza: si riprende da dove si era rimasti
      const d = old.pop();
      fill(d);
      if (state) state.textContent = 'Ho ripreso la bozza del ' + when(d.ts);
    }
    show();

    return {
      save, values,
      clear() { clearTimeout(timer); timer = 0; drafts.del(key); if (state) state.textContent = ''; },
      reset() { for (const f of [main, ...others]) if (form.elements[f]) form.elements[f].value = ''; this.clear(); },
      dirty: () => !same(values(), start),
      fill,
    };
  }

  /* -------------------------------------------------------- coda offline */

  const store = (mode, fn) => self.snippetStore('queue', mode, fn);
  const queue = {
    all: () => store('readonly', (s) => s.getAll()),
    put: (rec) => store('readwrite', (s) => s.put(rec)),
    del: (id) => store('readwrite', (s) => s.delete(id)),
  };

  let compose = null;       // bozza del modulo di scrittura, se la pagina lo ha
  let tray = null;          // e i suoi allegati
  const howMany = (n) => (n === 1 ? '1 allegato' : n + ' allegati');
  let needLogin = false;

  async function showQueue() {
    const box = $('queueBox');
    if (!box) return;
    const items = await queue.all().catch(() => []);
    box.hidden = !items.length;
    box.replaceChildren(el('b', { textContent: 'In attesa di essere inviate (' + items.length + ')' }));
    if (!items.length) return;
    if (needLogin) {
      box.append(el('div', { className: 'meta' }, 'Per inviarle serve l\'accesso: ',
        el('a', { href: 'login.php?next=compose.php', textContent: 'accedi' }), '.'));
    }
    for (const it of items) {
      const use = el('button', { type: 'button', className: 'btn', textContent: 'Riprendi nel modulo' });
      const drop = el('button', { type: 'button', className: 'btn', textContent: 'Elimina' });
      use.onclick = async () => {
        if (compose.dirty() || tray?.count()) { toast('Prima salva o svuota la voce che stai scrivendo.'); return; }
        compose.fill(it);
        if (it.files?.length) await tray?.put(it.files);
        await queue.del(it.id);
        showQueue();
      };
      drop.onclick = async () => {
        if (!confirm('Eliminare questo testo non ancora inviato?')) return;
        await queue.del(it.id);
        showQueue();
      };
      box.append(el('div', { className: 'draft-item' },
        el('div', { className: 'meta', textContent: when(it.ts || Date.now()) + (it.error ? ' · non inviata: ' + it.error : '') }),
        el('div', { className: 'small', textContent: (it.title ? it.title + ' — ' : '') + (it.body || '').slice(0, 160)
          + (it.files?.length ? ' [' + howMany(it.files.length) + ']' : '') }),
        el('div', { className: 'btns' }, compose ? use : '', drop)));
    }
    const go = el('button', { type: 'button', className: 'btn', textContent: 'Invia ora' });
    go.onclick = () => sync(true);
    box.append(go);
  }

  async function drain(verbose) {
    const items = await queue.all().catch(() => []);
    if (!items.length) return;
    let done = 0;
    try {
      needLogin = !(await refreshSession());
      for (const it of needLogin ? [] : items) {
        if (!it.client_id) { it.client_id = uid(); await queue.put(it); }   // bozze di versioni precedenti
        const j = await post('compose.php', {
          body: it.body || '', title: it.title || '', tags: it.tags || '', mood: it.mood || '', place: it.place || '',
          client_id: it.client_id, written_at: String(it.ts || ''),
        }, it.files);
        if (j.ok) { await queue.del(it.id); done++; }
        else if (j.login) { needLogin = true; break; }
        else { it.error = j.error || 'errore imprevisto'; await queue.put(it); }
      }
    } catch (e) {
      if (verbose) toast('Ancora senza connessione: i testi restano qui.');
    }
    if (done) toast(done === 1 ? 'Inviata la voce scritta offline.' : 'Inviate ' + done + ' voci scritte offline.');
    showQueue();
  }
  function sync(verbose) {
    // una scheda alla volta
    if (navigator.locks) return navigator.locks.request('snippet-sync', { ifAvailable: true }, (l) => l && drain(verbose));
    return drain(verbose);
  }
  addEventListener('online', () => sync(false));

  /* -------------------------------------------------------------- moduli */

  function loginNotice(state = $('draftState')) {
    const msg = 'Accesso scaduto. Il testo è al sicuro su questo dispositivo: ';
    if (!state) { toast(msg); return; }
    state.replaceChildren(msg, el('a', { textContent: 'accedi e riprendi',
      href: 'login.php?next=' + encodeURIComponent(location.pathname.split('/').pop() + location.search) }));
  }

  function bindCompose(form) {
    compose = bindDraft(form, 'body', ['title', 'tags', 'mood', 'place']);
    tray = self.snippetTray(form, form.dataset.draft, toast);
    takeShared(form);
    const btn = form.querySelector('button[type="submit"]');
    form.addEventListener('submit', async (ev) => {
      ev.preventDefault();
      if (btn.disabled) return;
      btn.disabled = true;
      const files = tray ? await tray.finish() : [];
      const v = compose.values();
      if (!v.body.trim() && !files.length && !v.mood && !v.place.trim()) { toast('Scrivi qualcosa prima di salvare.'); btn.disabled = false; return; }
      const id = form.elements.client_id;
      const client_id = (id && id.value) || uid();
      compose.save();
      try {
        const j = await post('compose.php', { ...v, client_id }, files);
        if (j.ok) { compose.clear(); await tray?.clear(); location.href = j.url; return; }
        if (j.login) loginNotice(); else toast('Non salvata: ' + (j.error || 'errore imprevisto'));
      } catch (e) {
        try {
          await queue.put({ ...v, files, client_id, ts: Date.now() });
          compose.reset();
          await tray?.clear();
          if (id) id.value = uid();
          toast('Senza connessione: la voce è in attesa e partirà da sola.');
          showQueue();
        } catch (e2) {
          toast('Senza connessione. Il testo resta qui: riprova fra poco.');
        }
      }
      btn.disabled = false;
    });
  }

  /**
   * Contenuti arrivati da un'altra app con "Condividi" (li ha messi da parte
   * sw.js): si aggiungono a quello che c'e' gia' nel modulo, e si salvano solo
   * quando lo decide chi scrive.
   */
  async function takeShared(form) {
    await tray?.ready;
    let got = [];
    try { got = await self.snippetStore('shared', 'readwrite', (s) => { const q = s.getAll(); s.clear(); return q; }); } catch (e) { return; }
    if (!got.length) return;
    const body = form.elements.body;
    const title = form.elements.title;
    for (const g of got) {
      const text = [g.text, g.url].map((x) => (x || '').trim()).filter((x, i, a) => x && !(i === 1 && a[0].includes(x)));
      const t = (g.title || '').trim().slice(0, 200);
      if (t && !text.some((x) => x.includes(t))) {
        if (title && !title.value && !body.value.trim()) title.value = t; else text.unshift(t);
      }
      if (text.length) body.value = [body.value.trimEnd(), text.join('\n')].filter(Boolean).join('\n\n');
    }
    compose.save();
    await tray?.add(got.flatMap((g) => g.files || []), true);
    toast('Aggiunto quello che hai condiviso. Controlla e premi Salva.');
    body.focus();
  }

  function bindAttach(form) {
    const box = self.snippetTray(form, form.dataset.key, toast);
    const btn = form.querySelector('button[type="submit"]');
    const see = () => { btn.hidden = !box.count(); };
    form.addEventListener('allegati', see);
    see();
    form.addEventListener('submit', async (ev) => {
      ev.preventDefault();
      if (btn.disabled) return;
      btn.disabled = true;
      const files = await box.finish();
      try {
        const j = files.length ? await post(location.href, { action: 'attach' }, files) : { ok: false, error: 'nessun allegato scelto' };
        if (j.ok) { await box.clear(); location.reload(); return; }
        if (j.login) loginNotice(form.querySelector('[role="status"]')); else toast('Non aggiunti: ' + (j.error || 'errore imprevisto'));
      } catch (e) {
        toast('Senza connessione: gli allegati restano qui. Premi di nuovo Aggiungi quando torna la rete.');
      }
      btn.disabled = false;
    });
  }

  function bindEdit(form) {
    const draft = bindDraft(form, 'raw', []);
    const btn = form.querySelector('button[type="submit"]');
    form.querySelector('[data-discard]')?.addEventListener('click', (ev) => {
      if (draft.dirty() && !confirm('Scartare le modifiche?')) { ev.preventDefault(); return; }
      draft.clear();
    });
    form.addEventListener('submit', async (ev) => {
      ev.preventDefault();
      draft.save();
      btn.disabled = true;
      try {
        const j = await post(location.href, { raw: form.elements.raw.value, base: form.elements.base.value });
        if (j.ok) { draft.clear(); location.href = j.url; return; }
        if (j.login) loginNotice();
        else if (j.base) {
          form.elements.base.value = j.base;
          const cur = $('currentBox');
          cur.querySelector('.text-scroll').textContent = j.current;
          cur.hidden = false;
          cur.scrollIntoView({ block: 'nearest' });
          draft.save();
          toast(j.error);
        } else toast('Non salvata: ' + (j.error || 'errore imprevisto'));
      } catch (e) {
        toast('Senza connessione: la modifica resta qui come bozza. Premi di nuovo Salva quando torna la rete.');
      }
      btn.disabled = false;
    });
  }

  function bindNote(form) {
    const draft = bindDraft(form, 'note', []);
    const state = $('noteMsg');
    const btn = form.querySelector('button[type="submit"]');
    form.addEventListener('submit', async (ev) => {
      ev.preventDefault();
      if (!form.elements.note.value.trim()) return;
      draft.save();
      btn.disabled = true;
      state.textContent = 'Salvataggio…';
      try {
        const j = await post('notes.php', { action: 'add', entry_id: form.elements.entry_id.value, note: form.elements.note.value });
        if (j.ok) { draft.clear(); location.reload(); return; }
        if (j.login) loginNotice(state); else state.textContent = 'Non salvata: ' + (j.error || 'errore imprevisto');
      } catch (e) {
        state.textContent = 'Senza connessione: la nota resta qui. Riprova quando torna la rete.';
      }
      btn.disabled = false;
    });
  }

  document.addEventListener('DOMContentLoaded', () => {
    if ($('noteForm')) bindNote($('noteForm'));
    if ($('composeForm')) bindCompose($('composeForm'));
    if ($('editForm')) bindEdit($('editForm'));
    if ($('attachForm')) bindAttach($('attachForm'));
    showQueue();
    if (navigator.onLine && !/login\.php$/.test(location.pathname)) sync(false);
  });
})();
