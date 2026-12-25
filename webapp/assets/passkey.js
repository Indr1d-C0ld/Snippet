/* snippet - passkey nella pagina di accesso e in quella di sicurezza. Il
   dialogo con il dispositivo e' tutto del browser: qui passano solo la sfida,
   la firma e la chiave pubblica (passkey.php). */
(() => {
  'use strict';
  const buttons = document.querySelectorAll('[data-passkey]');
  const say = document.querySelector('[data-passkey-say]');
  const tell = (t, bad) => { if (say) { say.textContent = t; say.classList.toggle('male', !!bad); } };
  if (!buttons.length) return;
  if (!window.PublicKeyCredential || !isSecureContext) {
    document.querySelectorAll('[data-passkey-no]').forEach((n) => { n.hidden = false; });
    return;
  }
  document.querySelectorAll('[data-passkey-box]').forEach((n) => { n.hidden = false; });

  const enc = (buf) => btoa(String.fromCharCode(...new Uint8Array(buf))).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  const dec = (s) => Uint8Array.from(atob(s.replace(/-/g, '+').replace(/_/g, '/')), (c) => c.charCodeAt(0));

  async function call(fields) {
    const csrf = document.querySelector('input[name="csrf"]').value;
    const r = await fetch('passkey.php', { method: 'POST', credentials: 'same-origin', body: new URLSearchParams({ csrf, ...fields }) });
    const j = await r.json().catch(() => null);
    if (!j) throw new Error('Il server non ha risposto come previsto.');
    if (!j.ok) throw new Error(j.error);
    return j;
  }

  async function create(o) {
    o.challenge = dec(o.challenge);
    o.user.id = dec(o.user.id);
    o.excludeCredentials.forEach((c) => { c.id = dec(c.id); });
    const c = await navigator.credentials.create({ publicKey: o });
    const key = c.response.getPublicKey?.();
    if (!key) throw new Error('Questo browser è troppo vecchio per le passkey: aggiornalo.');
    return { id: c.id, client: enc(c.response.clientDataJSON), auth: enc(c.response.getAuthenticatorData()), key: enc(key) };
  }

  async function get(o) {
    o.challenge = dec(o.challenge);
    const c = await navigator.credentials.get({ publicKey: o });
    const r = c.response;
    return { id: c.id, client: enc(r.clientDataJSON), auth: enc(r.authenticatorData), sig: enc(r.signature), user: r.userHandle ? enc(r.userHandle) : '' };
  }

  const REASON = {
    NotAllowedError: 'Operazione annullata o scaduta. Riprova quando vuoi.',
    InvalidStateError: 'Questo dispositivo ha già una passkey per snippet.',
    SecurityError: 'Le passkey funzionano solo con un nome di dominio in HTTPS (o su localhost).',
    TypeError: 'Senza connessione: riprova quando torna la rete.',
  };

  buttons.forEach((b) => b.addEventListener('click', async () => {
    const what = b.dataset.passkey;
    buttons.forEach((x) => { x.disabled = true; });
    tell('Segui le indicazioni del dispositivo…');
    try {
      const { options } = await call({ action: 'options', for: what });
      const extra = what === 'register' ? { name: document.getElementById('passkeyName').value }
        : { next: b.dataset.next || '', remember: document.querySelector('input[name="remember"]')?.checked ? '1' : '' };
      const j = await call({ action: what, ...extra, ...(what === 'register' ? await create(options) : await get(options)) });
      if (j.next) location.replace(j.next); else location.replace('security.php');
    } catch (e) {
      tell(REASON[e.name] || e.message, true);
      buttons.forEach((x) => { x.disabled = false; });
    }
  }));
})();

/* codici di recupero appena generati: copia e scarica */
(() => {
  'use strict';
  const list = document.getElementById('codici');
  if (!list) return;
  const text = () => 'Codici di recupero di snippet (' + location.host + ')\nOgni codice vale una volta sola, insieme alla password.\n\n'
    + [...list.querySelectorAll('code')].map((c) => c.textContent).join('\n') + '\n';
  const done = document.getElementById('codiciStato');
  document.getElementById('codiciCopia').addEventListener('click', async () => {
    try { await navigator.clipboard.writeText(text()); done.textContent = 'Copiati.'; }
    catch (e) { done.textContent = 'Il browser non mi lascia copiare: selezionali a mano.'; }
  });
  document.getElementById('codiciScarica').addEventListener('click', () => {
    const a = document.createElement('a');
    a.href = URL.createObjectURL(new Blob([text()], { type: 'text/plain' }));
    a.download = 'snippet-codici-di-recupero.txt';
    a.click();
    setTimeout(() => URL.revokeObjectURL(a.href), 10000);
    done.textContent = 'Scaricati.';
  });
})();
