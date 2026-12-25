/* snippet - pagina di una voce: eliminazione delle note e, in sottofondo,
   trascrizione dei vocali appena caricati e anteprime dei link appena citati
   (data-todo sul tag script dice che cosa c'e' in sospeso). */
(() => {
  'use strict';
  const todo = document.currentScript.dataset.todo.split(' ');
  const nf = document.getElementById('noteForm');

  const post = async (url, fields) => {
    const fd = new FormData();
    fd.set('csrf', nf.elements.csrf.value);   // pwa.js lo tiene aggiornato
    Object.entries(fields).forEach(([k, v]) => fd.set(k, v));
    return (await fetch(url, { method: 'POST', body: fd })).json();
  };
  const writing = () => nf.querySelector('textarea').value.trim() !== '';

  document.querySelectorAll('[data-note-del]').forEach((b) => b.addEventListener('click', async () => {
    const id = b.dataset.noteDel;
    if (!confirm('Eliminare la nota #' + id + '?')) return;
    const j = await post('notes.php', { action: 'delete', id }).catch(() => null);
    if (!j || !j.ok) { alert('Errore: ' + (j?.error || 'imprevisto')); return; }
    location.reload();
  }));

  async function transcribe() {
    const j = await post(location.href, { action: 'transcribe' });
    const busy = writing() || document.querySelector('.allegati:not([hidden]), .registra')
      || [...document.querySelectorAll('audio')].some((a) => !a.paused);
    if (j.done + j.error > 0 && !busy) { location.reload(); return; }
    const say = j.done ? 'trascritto: ricarica la pagina per leggerlo' : j.error ? 'non trascritto' : j.retry ? 'trascrizione rimandata a stanotte' : '';
    if (say) document.querySelectorAll('[data-stato="pending"]').forEach((s) => { s.textContent = s.matches('p') ? say[0].toUpperCase() + say.slice(1) + '.' : ' · ' + say; });
  }

  async function links() {
    const j = await post(location.href, { action: 'links_fetch' });
    if (j.ok && j.fetched + j.failed > 0 && !writing() && !(document.querySelector('audio')?.currentTime > 0)) location.reload();
  }

  // se qualcosa va storto ci pensa la manutenzione notturna
  if (todo.includes('transcribe')) transcribe().catch(() => {});
  if (todo.includes('links')) links().catch(() => {});
})();
