/* snippet - ricerca rapida da tastiera e piccole comodita' della pagina. */
(() => {
  'use strict';
  const dlg = document.getElementById('quick');

  // calendario del diario: aperto dove c'e' posto, chiuso sul telefono
  const cal = document.getElementById('filtri');
  if (cal && matchMedia('(min-width: 1000px)').matches) cal.open = true;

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
