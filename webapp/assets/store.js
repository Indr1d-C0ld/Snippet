/* snippet - archivio sul dispositivo (IndexedDB), usato dalle pagine e dal
   service worker.
     queue   voci scritte senza rete, in attesa di invio (con i loro allegati)
     files   allegati di un modulo non ancora salvato: { key, files, ts }
     shared  contenuti arrivati da altre app con "Condividi" */
self.snippetStore = (name, mode, fn) => new Promise((res, rej) => {
  const r = indexedDB.open('snippet-drafts', 2);
  r.onupgradeneeded = () => {
    const db = r.result;
    const auto = { keyPath: 'id', autoIncrement: true };
    if (!db.objectStoreNames.contains('queue')) db.createObjectStore('queue', auto);
    if (!db.objectStoreNames.contains('files')) db.createObjectStore('files', { keyPath: 'key' });
    if (!db.objectStoreNames.contains('shared')) db.createObjectStore('shared', auto);
  };
  r.onerror = () => rej(r.error);
  r.onsuccess = () => {
    const db = r.result;
    let q;
    try {
      const tx = db.transaction(name, mode);
      q = fn(tx.objectStore(name));
      tx.oncomplete = () => { db.close(); res(q.result); };
      tx.onerror = tx.onabort = () => { db.close(); rej(tx.error); };
    } catch (e) { db.close(); rej(e); }
  };
});
