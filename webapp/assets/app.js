/* snippet - ricerca rapida da tastiera e piccole comodita' della pagina:
   modelli di voce, posizione del dispositivo, calendario. */
(() => {
  'use strict';
  const dlg = document.getElementById('quick');

  // calendario del diario: aperto dove c'e' posto, chiuso sul telefono
  const cal = document.getElementById('filtri');
  if (cal && matchMedia('(min-width: 1000px)').matches) cal.open = true;

  // un modello si aggiunge a quello che c'e' gia', senza cambiare pagina
  document.querySelectorAll('[data-modello]').forEach((a) => a.addEventListener('click', (ev) => {
    const t = document.querySelector('#composeForm textarea[name="body"]');
    if (!t || ev.ctrlKey || ev.metaKey || ev.shiftKey) return;
    ev.preventDefault();
    const old = t.value.trimEnd();
    t.value = (old ? old + '\n\n' : '') + a.dataset.modello;
    a.closest('details').open = false;
    t.focus();
    // il cursore dove si comincia a scrivere: sotto il primo passo
    const from = old ? old.length + 2 : 0;
    const step = /^##[^\n]*\n/m.exec(a.dataset.modello);
    t.setSelectionRange(...Array(2).fill(step ? from + step.index + step[0].length : t.value.length));
    t.dispatchEvent(new Event('input', { bubbles: true }));
  }));

  // "Dove sono": le coordinate restano fra questo dispositivo e il diario
  document.querySelectorAll('[data-geo]').forEach((b) => {
    if (!navigator.geolocation || !isSecureContext) return;
    b.hidden = false;
    const field = b.parentElement.querySelector('input[name="place"]');
    const say = document.createElement('span');
    say.className = 'meta';
    say.setAttribute('role', 'status');
    b.after(say);
    b.addEventListener('click', () => {
      b.disabled = true;
      say.textContent = 'Cerco la posizione…';
      navigator.geolocation.getCurrentPosition(async (pos) => {
        const at = pos.coords.latitude.toFixed(4) + ', ' + pos.coords.longitude.toFixed(4);
        const name = field.value.replace(/\s*\(?-?\d+\.\d+,\s*-?\d+\.\d+\)?\s*$/, '').trim();
        field.value = name ? name + ' (' + at + ')' : '(' + at + ')';
        say.textContent = 'Posizione aggiunta.';
        if (!name) {
          let known = false;
          try {
            const r = await fetch('place.php', { method: 'POST', credentials: 'same-origin', body: new URLSearchParams({ at }) });
            const j = await r.json();
            if (j.known) { known = true; field.value = j.text; say.textContent = 'Riconosciuto: ' + j.text.replace(/ \(.*$/, '') + '.'; }
          } catch (e) { /* senza rete restano le coordinate */ }
          if (!known) {
            say.textContent = 'Scrivi un nome davanti alle coordinate: la prossima volta lo riconosco.';
            field.value = ' ' + field.value;
            field.focus();
            field.setSelectionRange(0, 0);
          }
        }
        field.dispatchEvent(new Event('input', { bubbles: true }));
        b.disabled = false;
      }, (e) => {
        say.textContent = e.code === 1 ? 'Il browser non mi permette di leggere la posizione.' : 'Posizione non trovata: scrivi il luogo a mano.';
        b.disabled = false;
      }, { enableHighAccuracy: true, timeout: 20000, maximumAge: 60000 });
    });
  });

  // PHP ignora in silenzio i file oltre il suo limite
  const many = document.querySelector('input[type="file"][data-max]');
  many?.addEventListener('change', () => many.setCustomValidity(many.files.length > Number(many.dataset.max)
    ? 'Hai scelto ' + many.files.length + ' file: il massimo è ' + many.dataset.max + '. Mettili in uno ZIP.' : ''));

  if (!dlg || !dlg.showModal) return;
  const input = document.getElementById('quickInput');
  const list = document.getElementById('quickList');
  const state = document.getElementById('quickState');
  const HELP = state.textContent;
  let sel = -1, timer = 0, ctrl = null;

  const el = (tag, props, ...kids) => { const n = Object.assign(document.createElement(tag), props); n.append(...kids); return n; };
  const options = () => [...list.querySelectorAll('[role="option"]')];

  function pick(i) {
    const o = options();
    sel = o.length ? (i + o.length) % o.length : -1;
    o.forEach((x, k) => x.setAttribute('aria-selected', String(k === sel)));
    if (sel >= 0) { input.setAttribute('aria-activedescendant', o[sel].id); o[sel].scrollIntoView({ block: 'nearest' }); }
    else input.removeAttribute('aria-activedescendant');
  }

  function show(items) {
    let group = '';
    list.replaceChildren();
    items.forEach((it, i) => {
      if (it.group !== group) { group = it.group; list.append(el('div', { className: 'g', textContent: group })); }
      const a = el('a', { href: it.url, id: 'q' + i }, el('b', { textContent: it.title }));
      if (it.text) a.append(el('span', { textContent: it.text }));
      if (it.date) a.append(el('time', { textContent: it.date }));
      a.setAttribute('role', 'option');
      a.tabIndex = -1;
      list.append(a);
    });
    pick(items.length ? 0 : -1);
  }

  async function search() {
    const q = input.value.trim();
    ctrl?.abort();
    ctrl = new AbortController();
    const mine = ctrl;
    try {
      const r = await fetch('quick.php', { method: 'POST', credentials: 'same-origin', body: new URLSearchParams({ q }), signal: mine.signal });
      const j = await r.json();
      if (mine !== ctrl) return;
      if (j.login) { location.href = 'login.php?next=search.php'; return; }
      show(j.items);
      state.textContent = !q ? HELP : j.items.length ? HELP : 'Nessun risultato per «' + q + '».';
    } catch (e) {
      if (e.name !== 'AbortError') state.textContent = 'Senza connessione: la ricerca riprende quando torna la rete.';
    }
  }

  function open() {
    if (dlg.open) return;
    dlg.showModal();
    input.select();
    search();
  }

  document.querySelectorAll('[data-quick]').forEach((b) => b.addEventListener('click', open));
  dlg.querySelector('[data-quick-close]').addEventListener('click', () => dlg.close());
  dlg.addEventListener('click', (ev) => { if (ev.target === dlg) dlg.close(); });
  input.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(search, 140); });
  input.addEventListener('keydown', (ev) => {
    if (ev.key === 'ArrowDown') { ev.preventDefault(); pick(sel + 1); }
    else if (ev.key === 'ArrowUp') { ev.preventDefault(); pick(sel - 1); }
    else if (ev.key === 'Enter' && !ev.isComposing) {
      const o = options()[sel];
      if (o) { ev.preventDefault(); location.href = o.href; }   // senza risultati: la ricerca completa
    }
  });

  document.addEventListener('keydown', (ev) => {
    if (ev.isComposing || ev.altKey) return;
    if ((ev.ctrlKey || ev.metaKey) && ev.key.toLowerCase() === 'k') { ev.preventDefault(); open(); return; }
    if (ev.ctrlKey || ev.metaKey || ev.target.closest('input, textarea, select, [contenteditable]') || dlg.open) return;
    if (ev.key === '/') { ev.preventDefault(); open(); }
  });
})();
