/* snippet - allegati di un modulo: foto, file, registrazioni.
   snippetTray(form, key, toast) si aggancia all'elemento [data-tray] del
   modulo. Finche' la voce non e' salvata gli allegati restano sul dispositivo
   (IndexedDB), anche se la pagina si chiude a meta' di una registrazione. */
(() => {
  'use strict';

  const PHOTO_SIDE = 2560;                  // lato lungo delle foto inviate
  const PHOTO_BYTES = 3 * 1024 * 1024;      // sotto questo peso, e entro il lato, la foto non si tocca
  const REC_MAX = 14 * 60 + 50;             // secondi: il servizio di trascrizione si ferma a 15 minuti
  const REC_KEEP = 10000;                   // ogni quanto mettere al sicuro la registrazione

  const size = (n) => (n >= 1048576 ? (n / 1048576).toFixed(1).replace('.', ',').replace(',0', '') + ' MB' : Math.max(1, Math.round(n / 1024)) + ' KB');
  const clock = (s) => Math.floor(s / 60) + ':' + String(Math.floor(s % 60)).padStart(2, '0');
  const isPhoto = (f) => /^image\/(jpeg|png|webp|gif|avif)$/.test(f.type);

  function el(tag, props, ...kids) {
    const n = Object.assign(document.createElement(tag), props || {});
    n.append(...kids);
    return n;
  }
  const toBlob = (c, type, q) => new Promise((r) => { c.toBlob(r, type, q); });

  function draw(img, side) {
    const k = Math.min(1, side / Math.max(img.width, img.height));
    const c = el('canvas', { width: Math.max(1, Math.round(img.width * k)), height: Math.max(1, Math.round(img.height * k)) });
    const g = c.getContext('2d');
    g.fillStyle = '#fff';                   // il JPEG non ha trasparenza
    g.fillRect(0, 0, c.width, c.height);
    g.imageSmoothingQuality = 'high';
    g.drawImage(img, 0, 0, c.width, c.height);
    return c;
  }

  /** Foto troppo grande: ridotta a PHOTO_SIDE. HEIC: convertita, dove il browser sa leggerla. */
  async function shrink(file) {
    const heic = /^image\/hei[cf]/.test(file.type) || /\.hei[cf]$/i.test(file.name);
    if (!heic && !/^image\/(jpeg|png|webp)$/.test(file.type)) return file;
    let img;
    try {
      img = await createImageBitmap(file);
      if (!heic && file.size <= PHOTO_BYTES && Math.max(img.width, img.height) <= PHOTO_SIDE) return file;
      const b = await toBlob(draw(img, PHOTO_SIDE), 'image/jpeg', 0.88);
      if (!b || (!heic && b.size >= file.size)) return file;
      return new File([b], file.name.replace(/\.\w+$/, '') + '.jpg', { type: 'image/jpeg' });
    } catch (e) {
      return file;
    } finally {
      img?.close();
    }
  }
  async function thumb(blob) {
    const img = await createImageBitmap(blob);
    try { return draw(img, 160).toDataURL('image/jpeg', 0.8); } finally { img.close(); }
  }

  function limits(box) {
    // fuori rete (offline.html) valgono gli ultimi limiti detti dal server
    let l = { file: +box.dataset.maxFile, post: +box.dataset.maxPost, count: +box.dataset.maxCount };
    try {
      if (l.file) localStorage.setItem('snippet-limits', JSON.stringify(l));
      else l = JSON.parse(localStorage.getItem('snippet-limits')) || l;
    } catch (e) { /* storage negato */ }
    return { file: l.file || 2e6, post: l.post || 8e6, count: l.count || 20 };
  }

  self.snippetTray = (form, key, toast) => {
    const box = form.querySelector('[data-tray]');
    if (!box) return null;
    const max = limits(box);
    const list = el('ul', { className: 'allegati', hidden: true });
    let items = [];                          // { blob, name, type, voice, secs }
    let work = Promise.resolve();            // aggiunte in corso, una dopo l'altra
    let rec = null;

    if (!box.childElementCount) {            // pagina offline: pulsanti senza icone
      const pick = (label, accept) => el('label', { className: 'btn scegli' },
        el('input', { type: 'file', name: 'files[]', multiple: true, accept }), label);
      box.append(pick('Foto', 'image/*'), el('button', { type: 'button', className: 'btn', hidden: true, textContent: 'Registra' }), pick('File', ''));
      box.querySelector('button').dataset.rec = '';
    }
    (box.closest('.azioni') || box).before(list);

    const all = (extra) => [...items, ...(extra ? [extra] : [])];
    const total = () => items.reduce((n, i) => n + i.blob.size, 0);

    let keeping = Promise.resolve();
    /** Scrive gli allegati sul dispositivo; extra = registrazione ancora in corso. */
    function keep(extra) {
      const files = all(extra);
      keeping = keeping.then(() => (files.length
        ? self.snippetStore('files', 'readwrite', (s) => s.put({ key, files, ts: Date.now() }))
        : self.snippetStore('files', 'readwrite', (s) => s.delete(key)))).catch(() => {
        if (files.length) toast('Allegati non salvabili su questo dispositivo: non chiudere la pagina prima di aver salvato la voce.');
      });
      return keeping;
    }

    function show() {
      list.hidden = !items.length;
      list.replaceChildren(...items.map((it) => {
        const li = el('li');
        if (it.thumb) li.append(el('img', { src: it.thumb, alt: '' }));
        const info = el('div', { className: 'nome' }, el('b', { textContent: it.name }),
          el('span', { className: 'meta', textContent: (it.secs ? clock(it.secs) + ' · ' : '') + size(it.blob.size) }));
        li.append(info);
        if (it.type.startsWith('audio/')) {
          const a = el('audio', { controls: true, preload: 'metadata', src: it.url || (it.url = URL.createObjectURL(it.blob)) });
          a.setAttribute('aria-label', 'Riascolta ' + it.name);
          a.onerror = () => a.remove();      // formato o regole del sito: si invia lo stesso
          info.append(a);
        }
        const x = el('button', { type: 'button', className: 'btn togli', textContent: '×' });
        x.setAttribute('aria-label', 'Togli ' + it.name);
        x.onclick = () => {
          if (it.voice && !confirm('Eliminare questa registrazione?')) return;
          drop(it);
          (list.querySelector('.togli') || box.querySelector('input,button')).focus();
        };
        li.append(x);
        return li;
      }));
      form.dispatchEvent(new CustomEvent('allegati'));
    }
    function drop(it) {
      if (it.url) URL.revokeObjectURL(it.url);
      items = items.filter((o) => o !== it);
      show();
      keep();
    }

    async function push(it) {
      if (!it.blob.size) { toast('«' + it.name + '» è vuoto.'); return false; }
      if (it.blob.size > max.file) { toast('«' + it.name + '» pesa ' + size(it.blob.size) + ': il massimo è ' + size(max.file) + '.'); return false; }
      if (items.length >= max.count) { toast('Al massimo ' + max.count + ' allegati per voce.'); return false; }
      if (total() + it.blob.size > max.post) { toast('Con «' + it.name + '» gli allegati superano ' + size(max.post) + ' in tutto.'); return false; }
      if (isPhoto(it.blob) || /^image\//.test(it.type)) { try { it.thumb = await thumb(it.blob); } catch (e) { /* senza anteprima */ } }
      items.push(it);
      return true;
    }
    /** photos: le foto grandi vengono ridotte; dal pulsante File passano intatte. */
    function add(files, photos) {
      const l = [...files];
      if (!l.length) return work;
      box.setAttribute('aria-busy', 'true');
      work = work.then(async () => {
        for (const f of l) {
          const b = photos ? await shrink(f) : f;
          await push({ blob: b, name: b.name || f.name || 'allegato', type: b.type || '' });
        }
        show();
        await keep();
      }).catch((e) => toast('Allegato non aggiunto: ' + e.message)).finally(() => box.removeAttribute('aria-busy'));
      return work;
    }
    /** Allegati che erano gia' stati accettati (bozza, coda, condivisione). */
    function put(saved) {
      work = work.then(async () => {
        for (const s of saved) if (!items.some((i) => i.blob === s.blob)) await push({ blob: s.blob, name: s.name, type: s.type || '', voice: s.voice, secs: s.secs });
        show();
        await keep();
      });
      return work;
    }

    box.querySelectorAll('input[type="file"]').forEach((i) => {
      i.addEventListener('change', () => { add(i.files, i.accept === 'image/*'); i.value = ''; });
    });
    form.addEventListener('paste', (ev) => {
      const f = ev.clipboardData?.files;
      if (f?.length) { ev.preventDefault(); add(f, true); }
    });
    form.addEventListener('dragover', (ev) => { if (ev.dataTransfer?.types.includes('Files')) { ev.preventDefault(); form.classList.add('trascina'); } });
    form.addEventListener('dragleave', (ev) => { if (!form.contains(ev.relatedTarget)) form.classList.remove('trascina'); });
    form.addEventListener('drop', (ev) => {
      if (!ev.dataTransfer?.files.length) return;
      ev.preventDefault();
      form.classList.remove('trascina');
      add(ev.dataTransfer.files, true);
    });

    /* ------------------------------------------------- registrazione */

    const btn = box.querySelector('[data-rec]');
    const mime = self.MediaRecorder && ['audio/webm;codecs=opus', 'audio/mp4', 'audio/ogg;codecs=opus'].find((m) => MediaRecorder.isTypeSupported(m));
    if (btn && mime && navigator.mediaDevices?.getUserMedia) {
      btn.hidden = false;
      btn.onclick = start;
    }

    async function start() {
      if (rec) return;
      btn.disabled = true;
      let stream;
      try {
        stream = await navigator.mediaDevices.getUserMedia({ audio: true });
      } catch (e) {
        toast(e.name === 'NotFoundError' ? 'Nessun microfono trovato.'
          : e.name === 'NotAllowedError' ? 'Microfono non consentito: abilitalo per questo sito nelle impostazioni del browser.'
            : 'Il microfono non è disponibile: ' + e.message);
        btn.disabled = false;
        return;
      }
      const type = mime.split(';')[0];
      const day = new Date().toLocaleString('sv-SE').slice(0, 16).replace(' ', ' ore ').replace(':', '.');
      const name = 'vocale ' + day + { 'audio/webm': '.webm', 'audio/mp4': '.m4a', 'audio/ogg': '.ogg' }[type];
      const parts = [];
      const from = performance.now();
      const secs = () => (performance.now() - from) / 1000;
      const item = () => ({ blob: new Blob(parts, { type }), name, type, voice: true, secs: Math.round(secs()) });

      const time = el('span', { className: 'tempo', textContent: '0:00' });
      const stop = el('button', { type: 'button', className: 'btn go', textContent: 'Ferma' });
      const undo = el('button', { type: 'button', className: 'btn', textContent: 'Annulla' });
      const bar = el('div', { className: 'registra' }, el('span', { className: 'punto' }), 'Registrazione', time, el('div', { className: 'btns' }, undo, stop));
      bar.setAttribute('role', 'group');
      bar.setAttribute('aria-label', 'Registrazione in corso');
      (box.closest('.azioni') || box).before(bar);
      stop.focus();

      const mr = new MediaRecorder(stream, { mimeType: mime, audioBitsPerSecond: 48000 });
      let lock;
      navigator.wakeLock?.request('screen').then((l) => { if (rec) lock = l; else l.release(); }).catch(() => {});
      const tick = setInterval(() => {
        time.textContent = clock(secs());
        if (secs() >= REC_MAX && rec) { rec.end(true); toast('Quindici minuti: registrazione conclusa. Puoi farne un\'altra.'); }
      }, 250);
      mr.ondataavailable = (ev) => {
        if (!ev.data.size) return;
        parts.push(ev.data);
        if (rec && mr.state === 'recording') keep(item());
      };
      const over = new Promise((res) => { mr.onstop = res; });
      rec = {
        /** good=false butta via. Si puo' chiamare piu' volte: vale la prima. */
        end(good) {
          rec.end = () => rec.done;
          const length = Math.round(secs());
          rec.done = (async () => {
            if (mr.state !== 'inactive') mr.stop();
            await over;
            clearInterval(tick);
            stream.getTracks().forEach((t) => t.stop());
            lock?.release().catch(() => {});
            rec = null;
            bar.remove();
            btn.disabled = false;
            const it = { ...item(), secs: length };
            if (good && !(await push(it)) && it.blob.size) {
              // non ci sta fra gli allegati: non si butta, si offre da salvare
              const a = el('a', { href: URL.createObjectURL(it.blob), download: it.name, className: 'btn', textContent: 'Scarica la registrazione' });
              list.after(a);
            }
            show();
            await keep();
            btn.focus();
          })();
          return rec.done;
        },
      };
      stop.onclick = () => rec?.end(true);
      undo.onclick = () => { if (secs() < 3 || confirm('Buttare via questa registrazione?')) rec?.end(false); };
      // microfono scollegato o permesso tolto: si tiene quello che c'e'
      stream.getAudioTracks()[0].onended = () => rec?.end(true);
      mr.start(REC_KEEP);
    }

    const ready = self.snippetStore('files', 'readonly', (s) => s.get(key))
      .then((r) => (r ? put(r.files) : null)).catch(() => {});

    return {
      ready, add, put,
      count: () => items.length + (rec ? 1 : 0),
      size: total,
      /** Conclude registrazione e aggiunte in corso e ritorna gli allegati. */
      async finish() {
        await ready;
        if (rec) await rec.end(true);
        await work;
        return items.map(({ blob, name, type, voice, secs }) => ({ blob, name, type, voice, secs }));
      },
      async clear() {
        items.forEach((i) => i.url && URL.revokeObjectURL(i.url));
        items = [];
        show();
        await keep();
      },
    };
  };
})();
