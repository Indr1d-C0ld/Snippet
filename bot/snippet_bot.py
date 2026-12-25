#!/usr/bin/env python3
"""
snippet - bot Telegram: interfaccia completa alla piattaforma.

Cattura (qualunque messaggio -> nuova voce, con allegati; i vocali vengono
trascritti in locale) e navigazione/modifica dell'intero archivio: /last
/search /sig /tag /tags /day /random /stats /persone /temi /ricordi /digest,
apertura voce con keyboard inline (correlati, simili, persone, tema, pin,
archivia, modifica, nota, tag, elimina, apri nel web).

Dal 08/10/2026 il bot cerca anche te: ricordi ("un mese fa scrivevi..."),
riepilogo settimanale e un promemoria dopo qualche giorno di silenzio
(/notifiche per regolarli). Rispondere a una scheda aggiunge testo alla voce.

Nessuna dipendenza pesante: long-polling grezzo su `requests`. Tutta la logica
di dati/NLP resta in PHP dietro `api/bot.php` e `api/ingest.php`; la
trascrizione la fa il servizio locale snippet-ml (ml/snippet_ml.py).

Config da ambiente (vedi .env.example):
  BOT_TOKEN       token di @BotFather
  INGEST_TOKEN    = cfg()['ingest_token'] della webapp
  BOT_API_URL     .../snippet/api/bot.php
  INGEST_URL      .../snippet/api/ingest.php
  PUBLIC_BASE_URL https://host/snippet   (link "apri nel web")
  ALLOWED_IDS     lista di ID Telegram ammessi (csv); vuoto = solo il gate lato server
  SNIPPET_PIN / SNIPPET_PIN_TIMEOUT   gate PIN (facoltativo)
  ML_URL / ML_TOKEN                   servizio snippet-ml (facoltativo)
  SNIPPET_TZ      fuso per le notifiche programmate (default Europe/Rome)
  SNIPPET_STATE_DIR   cartella dei messaggi in attesa di consegna (default: quella
                      di systemd, StateDirectory=, altrimenti state/ accanto al bot)

Nessun messaggio si perde: ognuno viene scritto su disco prima di essere
inviato alla webapp e cancellato solo quando la voce e' salvata. Se la webapp,
la rete o Telegram non rispondono, il bot riprova da solo con pause crescenti,
anche dopo un riavvio.

Un album arriva da Telegram come tanti messaggi: qui si raccolgono e diventano
una voce sola. Una modifica fatta in chat a un messaggio gia' salvato viene
riportata nella sua voce.
"""

import os
import re
import sys
import html
import time
import json
import logging
import threading
import itertools
from contextlib import nullcontext
from pathlib import Path
from datetime import datetime
from zoneinfo import ZoneInfo

import requests

BOT_TOKEN = os.environ.get("BOT_TOKEN", "")
INGEST_TOKEN = os.environ.get("INGEST_TOKEN", "")
BOT_API_URL = os.environ.get("BOT_API_URL", "http://127.0.0.1/snippet/api/bot.php")
INGEST_URL = os.environ.get("INGEST_URL", "http://127.0.0.1/snippet/api/ingest.php")
PUBLIC_BASE_URL = os.environ.get("PUBLIC_BASE_URL", "").rstrip("/")
ALLOWED_IDS = {int(x) for x in os.environ.get("ALLOWED_IDS", "").replace(" ", "").split(",") if x}
PIN = os.environ.get("SNIPPET_PIN", "").strip()
PIN_TTL = int(os.environ.get("SNIPPET_PIN_TIMEOUT", "1800") or "1800")  # validità sblocco (s)
ML_URL = os.environ.get("ML_URL", "").rstrip("/")
ML_TOKEN = os.environ.get("ML_TOKEN", "")
TZ = ZoneInfo(os.environ.get("SNIPPET_TZ", "Europe/Rome"))

if not BOT_TOKEN or not INGEST_TOKEN:
    print("BOT_TOKEN / INGEST_TOKEN mancanti (vedi .env.example)", file=sys.stderr)
    sys.exit(1)

TG = "https://api.telegram.org/bot" + BOT_TOKEN
HTTP_T, UPLOAD_T, POLL_T = 30, 120, 25
ALBUM_T = 1.5                # silenzio (s) dopo il quale un album si considera completo
TRANSCRIBE_T = 1800          # un vocale lungo su CPU lenta puo' richiedere minuti

logging.basicConfig(format="%(asctime)s %(levelname)s %(message)s", level=logging.INFO)
log = logging.getLogger("snippet-bot")

STATE: dict = {}        # chat_id -> {"await": str, ...}
LOCKED: dict = {}       # chat_id -> album rifiutato perche' il bot era bloccato
CARD_MSGS: dict = {}    # message_id -> slug  (schede di una voce: rispondere = aggiungere)
CONTENT_MSGS: set = set()   # altri messaggi con contenuto del diario (liste, digest...): /lock li cancella
AUTH: dict = {}         # chat_id -> epoch dello sblocco (finestra fissa PIN_TTL)
PIN_FAIL: dict = {}     # chat_id -> [tentativi_falliti, blocco_fino_a_epoch]
ALBUMS: dict = {}       # (chat_id, media_group_id) -> epoch dell'ultimo pezzo arrivato
QUEUE: dict = {}        # chat_id -> [callable]: contenuti in attesa dello sblocco
HINTS: dict = {}        # token -> dict: bottoni dei suggerimenti (persone/tag)
_TOK = itertools.count(1)

API_DOWN = "snippet non risponde"

_CANCEL_KB = [[{"text": "✕ annulla", "callback_data": "cancel"}]]


# --------------------------------------------------------------------------- PIN

def gate_ok(chat_id):
    """True se il gate è disattivato o la chat è sbloccata e non scaduta.
    La finestra è FISSA: PIN_TTL secondi dallo sblocco, poi serve di nuovo il PIN
    (a prescindere dall'attività). Anche ogni riavvio del servizio ri-blocca,
    perché AUTH sta solo in memoria."""
    if not PIN:
        return True
    return (time.time() - AUTH.get(chat_id, 0)) < PIN_TTL


def gate_try(chat_id, text):
    """Valuta un tentativo di PIN. Ritorna (esito, extra):
       ok / bad (extra = tentativi rimasti) / locked (extra = secondi di blocco)."""
    now = time.time()
    cnt, until = PIN_FAIL.get(chat_id, [0, 0])
    if now < until:
        return "locked", int(until - now)
    if text.strip() == PIN:
        AUTH[chat_id] = now
        PIN_FAIL.pop(chat_id, None)
        return "ok", 0
    cnt += 1
    if cnt >= 5:
        PIN_FAIL[chat_id] = [0, now + 300]      # 5 tentativi -> 5 min di blocco
        return "locked", 300
    PIN_FAIL[chat_id] = [cnt, 0]
    return "bad", 5 - cnt


def deliver(chat_id, fn, notice):
    """Consegna un contenuto del diario che arriva "da solo" (trascrizione
    finita, ricordo, digest). Se il bot è bloccato dal PIN il contenuto NON
    va in chat: si manda solo un avviso senza dati e lo si consegna allo
    sblocco."""
    if gate_ok(chat_id):
        fn()
        return
    q = QUEUE.setdefault(chat_id, [])
    q.append(fn)
    if len(q) == 1 or notice:
        send(chat_id, "🔒 " + notice + " — inviami il PIN per vederlo.")


def flush_queue(chat_id):
    for fn in QUEUE.pop(chat_id, []):
        try:
            fn()
        except Exception:  # noqa: BLE001
            log.exception("consegna in coda")


# Registrati su Telegram: appaiono nel menu "/" e nell'autocompletamento.
BOT_COMMANDS = [
    ("last", "ultime voci  [/last 20]"),
    ("search", "cerca parole  [/search lavoro tag:jamal da:01/09/2026]"),
    ("sig", "cerca per significato  [/sig litigi in ufficio]"),
    ("tag", "voci con un tag  [/tag viaggio]"),
    ("tags", "i tag più usati"),
    ("persone", "le persone del diario  [/p Jamal]"),
    ("temi", "i temi ricorrenti"),
    ("day", "voci di un giorno  [/day 04/09/2026]"),
    ("today", "voci di oggi"),
    ("random", "una voce a caso"),
    ("e", "apri una voce: id, slug o data  [/e 7 • /e 04/09/2026]"),
    ("domanda", "la domanda del giorno"),
    ("modelli", "scrivi seguendo un modello"),
    ("umore", "segna come stai  [/umore bene]"),
    ("ricordi", "cosa scrivevi in questi giorni, mesi e anni fa"),
    ("digest", "riepilogo degli ultimi 7 giorni"),
    ("stats", "numeri e streak"),
    ("saved", "ricerche salvate"),
    ("notifiche", "ricordi, domanda, digest e promemoria"),
    ("cestino", "voci eliminate, da ripristinare"),
    ("rebuild", "ricalcola le correlazioni"),
    ("lock", "blocca il bot (richiede il PIN)"),
    ("help", "guida"),
]

HELP = (
    "<b>snippet</b> — diario con correlazione automatica\n\n"
    "Scrivi un messaggio qualsiasi → diventa una voce. Foto, documenti e note "
    "vocali vengono allegati; <b>i vocali vengono trascritti</b> e il testo "
    "entra nella voce.\n\n"
    "<b>Titolo</b>: <code>Titolo :: resto del pensiero</code> sulla prima riga, "
    "oppure prima riga breve e poi una riga vuota.\n"
    "<b>Direttive</b>: <code>#tag</code> · <code>[[123]]</code> collega · "
    "<code>!data:01/09/2026</code> · <code>!nolink</code> · <code>!pin</code> · "
    "<code>!tag:studio, viaggio</code> · <code>!umore:bene</code> · <code>!luogo:Casa</code>\n"
    "<b>Formattazione</b>: <code>*corsivo*</code> · <code>**grassetto**</code> · "
    "righe che iniziano con <code>- </code> diventano elenchi\n\n"
    "<b>Rispondi a una scheda</b> (o al tuo messaggio originale) per aggiungere "
    "testo a quella voce, o una nota.\n"
    "<b>Modifica un tuo messaggio</b> e la voce si aggiorna. Un album diventa una "
    "voce sola.\n"
    "<b>Manda una posizione</b> per una voce che ricorda il luogo; in risposta a una "
    "scheda, il luogo si aggiunge a quella voce.\n\n"
    "<b>Comandi</b>\n"
    "/last [n] — ultime voci\n"
    "/search &lt;testo&gt; — ricerca per parole (anche /s). Filtri: "
    "<code>tag:x</code> <code>persona:x</code> <code>da:GG/MM/AAAA</code> "
    "<code>a:GG/MM/AAAA</code> <code>tema:n</code> <code>umore:bene</code> <code>luogo:casa</code>\n"
    "/sig &lt;testo&gt; — ricerca per significato\n"
    "/tag &lt;nome&gt; · /tags — tag\n"
    "/persone · /p &lt;nome&gt; — persone e loro cronologia\n"
    "/temi — temi ricorrenti\n"
    "/day [GG/MM/AAAA] · /today · /random (/r)\n"
    "/e &lt;slug|id&gt; — apri una voce\n"
    "/domanda — la domanda del giorno · /modelli — scrivere per passi\n"
    "/umore [bene] — segna come stai\n"
    "/ricordi · /digest — il passato e la settimana\n"
    "/stats · /saved · /notifiche\n"
    "/cestino — voci eliminate, da ripristinare\n"
    "/rebuild — ricalcola le correlazioni\n"
    "/lock — blocca il bot (poi serve il PIN)"
)


# --------------------------------------------------------------------------- IO

def tg_call(method, **params):
    """Chiama l'API di Telegram. Ritorna (risultato, errore): errore e' None se
    e' andata bene, "" se Telegram non ha risposto (si puo' riprovare),
    altrimenti la spiegazione di Telegram."""
    files = params.pop("_files", None)
    # per il long-poll (getUpdates) il read-timeout deve superare `timeout`
    lp = params.get("timeout", 0)
    read_to = (lp + 10) if lp else HTTP_T
    try:
        if files:
            r = requests.post(f"{TG}/{method}", data=params, files=files, timeout=UPLOAD_T)
        else:
            r = requests.post(f"{TG}/{method}", json=params, timeout=read_to)
        d = r.json()
    except Exception as e:  # noqa: BLE001
        # il testo dell'eccezione contiene l'URL, cioe' il token del bot
        log.warning("tg %s: %s", method, str(e).replace(BOT_TOKEN, "***"))
        return None, ""
    if not d.get("ok"):
        why = str(d.get("description") or "errore")
        log.warning("tg %s -> %s", method, why)
        busy = d.get("error_code") == 429 or int(d.get("error_code") or 0) >= 500
        return None, "" if busy else why
    return d.get("result"), None


def tg(method, **params):
    return tg_call(method, **params)[0]


def api(cmd, from_id, **kw):
    timeout = kw.pop("_timeout", HTTP_T)       # non va nel JSON
    body = {"cmd": cmd, "from_id": from_id, **kw}
    try:
        r = requests.post(BOT_API_URL, json=body,
                          headers={"Authorization": "Bearer " + INGEST_TOKEN},
                          timeout=timeout)
        return r.json()
    except Exception as e:  # noqa: BLE001
        log.warning("api %s: %s", cmd, e)
        return {"ok": False, "error": API_DOWN, "down": True}


def send(chat_id, text, kb=None, preview=False, reply_to=None, content=False):
    p = {"chat_id": chat_id, "text": text, "parse_mode": "HTML",
         "disable_web_page_preview": not preview}
    if kb is not None:
        p["reply_markup"] = {"inline_keyboard": kb}
    if reply_to:
        p["reply_to_message_id"] = reply_to
    res = tg("sendMessage", **p)
    if res and content:
        CONTENT_MSGS.add((chat_id, res["message_id"]))
    return res


def edit(chat_id, message_id, text, kb=None):
    p = {"chat_id": chat_id, "message_id": message_id, "text": text,
         "parse_mode": "HTML", "disable_web_page_preview": True}
    if kb is not None:
        p["reply_markup"] = {"inline_keyboard": kb}
    return tg("editMessageText", **p)


def answer_cb(cb_id, text=None):
    p = {"callback_query_id": cb_id}
    if text:
        p["text"] = text
    tg("answerCallbackQuery", **p)


def bg(fn, *args):
    """Esegue fn in un thread: lavori lenti (trascrizioni, anteprime) senza
    bloccare la ricezione degli altri messaggi."""
    def run():
        try:
            fn(*args)
        except Exception:  # noqa: BLE001
            log.exception("lavoro in background %s", getattr(fn, "__name__", fn))
    threading.Thread(target=run, daemon=True).start()


# ---------------------------------------------------------------- formattazione

def esc(s):
    return html.escape(str(s or ""))


def md(s):
    """Testo della voce -> HTML di Telegram: escape, poi **grassetto**,
    *corsivo* / _corsivo_ (stesse regole leggere della webapp)."""
    t = esc(s)
    t = re.sub(r"\*\*(\S(?:.*?\S)?)\*\*", r"<b>\1</b>", t)
    t = re.sub(r"(?<![\w*])\*(\S(?:[^*\n]*?\S)?)\*(?![\w*])", r"<i>\1</i>", t)
    t = re.sub(r"(?<![\w_])_(\S(?:[^_\n]*?\S)?)_(?![\w_])", r"<i>\1</i>", t)
    return t


def to_iso_date(s):
    """GG/MM/AAAA (o GG-MM-AAAA, GG.MM.AAAA) -> AAAA-MM-GG. Passa oltre l'ISO. '' se non e' una data."""
    s = (s or "").strip()
    m = re.match(r"^(\d{1,2})[/.\-](\d{1,2})[/.\-](\d{4})$", s)
    if m:
        d, mo, y = m.groups()
        return f"{y}-{int(mo):02d}-{int(d):02d}"
    if re.match(r"^\d{4}-\d{2}-\d{2}$", s):
        return s
    return ""


def from_iso_date(s):
    """AAAA-MM-GG -> GG/MM/AAAA (per la visualizzazione)."""
    p = (s or "").split("-")
    return f"{p[2]}/{p[1]}/{p[0]}" if len(p) == 3 else (s or "")


def it_slug(s):
    """slug AAAA-MM-GG-N -> GG/MM/AAAA-N (solo per mostrarlo)."""
    m = re.match(r"^(\d{4})-(\d{2})-(\d{2})-(\d+)$", s or "")
    return f"{m[3]}/{m[2]}/{m[1]}-{m[4]}" if m else (s or "")


def web_url(slug):
    return f"{PUBLIC_BASE_URL}/entry.php?e={slug}" if PUBLIC_BASE_URL else ""


def entry_text(d):
    e = d["entry"]
    flags = " ".join(x for x in ("📌" if e["pinned"] else "", "🗄" if e["archived"] else "") if x)
    head = f"📝 <b>{esc(e['label'])}</b>  <code>{esc(it_slug(e['slug']))}</code>  <i>#{e['id']}</i>"
    meta = f"{esc(e['created'])} · {esc(e['source'])} · {e['wc']} parole"
    if e["updated"]:
        meta += f" · mod. {esc(e['updated'])}"
    if flags:
        meta += "  " + flags
    if e.get("mood"):
        meta += f"\n{MOODS[e['mood'] - 1]} {esc(e['mood_name'])}"
    if e.get("place"):
        meta += (" · " if e.get("mood") else "\n") + "📍 " + esc(e["place"])
    body = e["body"].strip()
    if len(body) > 1400:
        body = body[:1400].rstrip() + " …"
    parts = [head, f"<i>{meta}</i>", "", md(body)]
    if d.get("persons") or d.get("theme"):
        pl = []
        if d.get("persons"):
            pl.append("👤 " + ", ".join(esc(p["name"]) for p in d["persons"]))
        if d.get("theme"):
            pl.append("🗂 " + esc(d["theme"]["label"]))
        parts += ["", "  ·  ".join(pl)]
    if d["keywords"]:
        parts += ["🔑 " + " · ".join(esc(k["term"]) for k in d["keywords"][:8])]
    tl = []
    if d["tags"]["manual"]:
        tl.append(" ".join("#" + esc(t.replace(" ", "_")) for t in d["tags"]["manual"]))
    if d["tags"]["auto"]:
        tl.append("<i>auto:</i> " + " ".join(esc(t) for t in d["tags"]["auto"][:6]))
    if tl:
        parts += ["🏷 " + "  ".join(tl)]
    if d["related"]:
        parts += ["🔗 " + ", ".join(f"{esc(r['label'])} <i>({r['kind']} {r['score']}%)</i>"
                                    for r in d["related"][:5])]
    if d["mentions_in"] or d["mentions_out"]:
        mi = ", ".join(esc(x["label"]) for x in d["mentions_in"])
        mo = ", ".join(esc(x["label"]) for x in d["mentions_out"])
        if mo:
            parts.append("➡️ menziona: " + mo)
        if mi:
            parts.append("⬅️ citata in: " + mi)
    for ln in d.get("links", [])[:3]:
        if ln["status"] == "ok" and ln["title"]:
            parts.append(f"🌐 <a href=\"{esc(ln['url'])}\">{esc(ln['title'][:90])}</a> <i>— {esc(ln['site'])}</i>")
    if d["attachments"]:
        def att(a):
            t = {"pending": " · 🎙 trascrizione in corso", "done": " · 🎙 trascritto",
                 "error": " · 🎙 non trascritto"}.get(a.get("transcript", ""), "")
            return f"{esc(a['name'])} ({a['kind']}{t})"
        parts.append("📎 " + ", ".join(att(a) for a in d["attachments"]))
    if d["notes"]:
        parts.append("")
        for n in d["notes"][:5]:
            parts.append(f"🗒 <i>{esc(n['created'])}</i> — {esc(n['note'])}")
    return "\n".join(parts)


def entry_kb(d):
    e = d["entry"]
    s = e["slug"]
    rows = []
    nav = []
    if d["nav"]["prev"]:
        nav.append({"text": "◀", "callback_data": f"o:{d['nav']['prev']}"})
    nav.append({"text": "🎲", "callback_data": "rnd"})
    nav.append({"text": "🧭 simili", "callback_data": f"sim:{s}"})
    if d["nav"]["next"]:
        nav.append({"text": "▶", "callback_data": f"o:{d['nav']['next']}"})
    rows.append(nav)
    rows.append([
        {"text": "📌 sfissa" if e["pinned"] else "📌 fissa",
         "callback_data": f"set:{s}:p:{0 if e['pinned'] else 1}"},
        {"text": "🗄 ripristina" if e["archived"] else "🗄 archivia",
         "callback_data": f"set:{s}:a:{0 if e['archived'] else 1}"},
        {"text": "✎ modifica", "callback_data": f"ed:{s}"},
    ])
    rows.append([
        {"text": "🗒 nota", "callback_data": f"nt:{s}"},
        {"text": "🏷 +tag", "callback_data": f"tg:{s}"},
        {"text": "🙂 umore", "callback_data": f"mo:{s}"},
        {"text": "🗑 elimina", "callback_data": f"del:{s}"},
    ])
    extra = [{"text": f"👤 {p['name'][:20]}", "callback_data": f"pp:{p['id']}:1"} for p in d.get("persons", [])[:2]]
    if d.get("theme"):
        extra.append({"text": "🗂 tema", "callback_data": f"th:{d['theme']['id']}"})
    if extra:
        rows.append(extra)
    for r in d["related"][:3]:
        rows.append([{"text": f"🔗 {r['label'][:48]}", "callback_data": f"o:{r['slug']}"}])
    for m in (d["mentions_out"] + d["mentions_in"])[:3]:
        rows.append([{"text": f"↔ {m['label'][:48]}", "callback_data": f"o:{m['slug']}"}])
    if PUBLIC_BASE_URL:
        rows.append([{"text": "🌐 apri nel web", "url": web_url(s)}])
    return rows


def send_entry(chat_id, d, message_id=None):
    txt, kb = entry_text(d), entry_kb(d)
    if message_id:
        res = edit(chat_id, message_id, txt, kb)
        mid = message_id if res else None
    else:
        res = send(chat_id, txt, kb)
        mid = res["message_id"] if res else None
    if mid:
        CARD_MSGS[mid] = d["entry"]["slug"]
        if len(CARD_MSGS) > 400:
            for k in list(CARD_MSGS)[:200]:
                CARD_MSGS.pop(k, None)
    return mid


def list_kb(items, pager=None):
    rows = [[{"text": f"{it['label'][:46]}  ·  {it_slug(it['slug'])}",
             "callback_data": f"o:{it['slug']}"}] for i, it in enumerate(items)]
    if pager:
        kind, page, pages = pager
        nav = []
        if page > 1:
            nav.append({"text": "◀", "callback_data": f"{kind}:{page-1}"})
        nav.append({"text": f"{page}/{pages}", "callback_data": "noop"})
        if page < pages:
            nav.append({"text": "▶", "callback_data": f"{kind}:{page+1}"})
        rows.append(nav)
    return rows


def send_list(chat_id, title, items, pager=None, message_id=None):
    if not items:
        txt = title + "\n\n<i>niente.</i>"
        edit(chat_id, message_id, txt) if message_id else send(chat_id, txt)
        return
    kb = list_kb(items, pager)
    if message_id:
        edit(chat_id, message_id, title, kb)
    else:
        send(chat_id, title, kb, content=True)


# ------------------------------------------------------------------- hints

def hint_token(data):
    t = str(next(_TOK))
    HINTS[t] = data
    if len(HINTS) > 300:
        for k in list(HINTS)[:150]:
            HINTS.pop(k, None)
    return t


def send_hints(chat_id, slug, d):
    """Dopo un salvataggio: nomi propri da confermare come persone e tag che
    usi già altrove. Un tocco e il diario impara."""
    cands = (d or {}).get("candidates") or []
    sugg = (d or {}).get("suggest") or []
    if not cands and not sugg:
        return
    lines, rows = [], []
    for c in cands[:3]:
        t = hint_token({"kind": "person", "name": c, "slug": slug})
        lines.append(f"👤 <b>{esc(c)}</b> è una persona?")
        rows.append([{"text": f"✓ sì, {c[:24]}", "callback_data": f"h:{t}:y"},
                     {"text": "✕ no", "callback_data": f"h:{t}:n"}])
    if sugg:
        lines.append("🏷 Tag che usi già e che si adattano:")
        btn = [{"text": f"+ {s[:20]}", "callback_data": f"h:{hint_token({'kind': 'tag', 'name': s, 'slug': slug})}:y"}
               for s in sugg[:4]]
        rows.append(btn)
    rows.append([{"text": "fatto", "callback_data": "cancel"}])
    send(chat_id, "\n".join(lines), rows)


# ------------------------------------------------------------------- capture

class FileRefused(Exception):
    """Telegram non dara' mai questo file al bot (di solito: oltre 20 MB)."""


def download(file_id):
    """Contenuto di un file di Telegram; None se ora non si riesce (riprovare)."""
    f, err = tg_call("getFile", file_id=file_id)
    if err:
        raise FileRefused(err)
    if not f or "file_path" not in f:
        return None
    try:
        r = requests.get(f"https://api.telegram.org/file/bot{BOT_TOKEN}/{f['file_path']}", timeout=UPLOAD_T)
        r.raise_for_status()
        return r.content
    except Exception as e:  # noqa: BLE001
        log.warning("download: %s", str(e).replace(BOT_TOKEN, "***"))
        return None


def state_dir():
    """Cartella scrivibile per i messaggi in attesa, o None."""
    cands = [os.environ.get("SNIPPET_STATE_DIR"), os.environ.get("STATE_DIRECTORY", "").split(":")[0],
             Path(__file__).resolve().parent / "state"]
    for c in cands:
        if not c:
            continue
        d = Path(c) / "in-attesa"
        try:
            d.mkdir(parents=True, exist_ok=True, mode=0o700)
            probe = d / ".prova"
            probe.write_text("")
            probe.unlink()
            return d
        except OSError:
            continue
    return None


class Outbox:
    """Messaggi ricevuti e non ancora diventati voci. Ognuno e' un file JSON,
    scritto prima del primo tentativo e cancellato quando la voce e' salvata:
    ne' un errore ne' un riavvio lo fanno sparire. L'invio e' ripetibile, la
    webapp riconosce lo stesso messaggio (chat + numero) e non lo duplica.
    Allo stesso modo aspettano le modifiche fatte in chat (chiave con "_m")."""

    GIVE_UP = 7 * 86400        # dopo una settimana si smette e lo si dice

    def __init__(self, folder):
        self.dir = folder
        self.items = {}         # chiave -> dict
        self.busy = set()
        self.lock = threading.Lock()
        self.album_lock = threading.Lock()     # due pezzi di un album insieme farebbero due voci
        if folder is None:
            log.warning("nessuna cartella scrivibile: i messaggi in attesa restano solo in memoria "
                        "(imposta StateDirectory= nell'unita' systemd o SNIPPET_STATE_DIR)")
            return
        for f in sorted(folder.glob("*.json")):
            try:
                self.items[f.stem] = json.loads(f.read_text(encoding="utf-8")) | {"next": 0}
            except (OSError, ValueError) as e:
                log.error("messaggio in attesa illeggibile %s: %s", f.name, e)

    def _write(self, key):
        if self.dir is None:
            return
        tmp = self.dir / (key + ".tmp")
        with open(tmp, "w", encoding="utf-8", opener=lambda p, fl: os.open(p, fl, 0o600)) as f:
            json.dump(self.items[key], f, ensure_ascii=False)
            f.flush()
            os.fsync(f.fileno())
        os.replace(tmp, self.dir / (key + ".json"))

    def _save(self, key):
        try:
            self._write(key)
        except OSError as e:
            log.error("messaggio non scritto su disco: %s", e)

    def add(self, msg, uid, edit=False, wait=0):
        """wait = secondi prima che ci pensi il giro dei tentativi, se nessuno lo consegna."""
        key = f"{msg['chat']['id']}_{msg['message_id']}" + ("_m" if edit else "")
        with self.lock:
            # di piu' modifiche dello stesso messaggio conta l'ultima
            if edit or key not in self.items:
                self.items[key] = {"msg": msg, "uid": uid, "edit": edit, "since": time.time(),
                                   "tries": 0, "next": time.time() + wait if wait else 0, "told": False}
                self._save(key)
        return key

    def amend(self, msg):
        """Modificato in chat prima di essere salvato: si salvera' la versione nuova."""
        key = f"{msg['chat']['id']}_{msg['message_id']}"
        with self.lock:
            if key not in self.items or key in self.busy:
                return False
            if "snippet_title" in self.items[key]["msg"]:       # risponde sempre alla stessa domanda
                msg = msg | {"snippet_title": self.items[key]["msg"]["snippet_title"]}
            self.items[key]["msg"] = msg
            self._save(key)
            return True

    def waiting(self, msg):
        with self.lock:
            return f"{msg['chat']['id']}_{msg['message_id']}" in self.items

    def album(self, group):
        """Chiavi dei pezzi di un album, nell'ordine in cui sono stati mandati."""
        with self.lock:
            ks = [k for k, v in self.items.items() if not v.get("edit") and album_of(v["msg"]) == group]
            return sorted(ks, key=lambda k: self.items[k]["msg"]["message_id"])

    def run(self, *keys):
        """Un tentativo di consegna; piu' chiavi = i pezzi di un album, con una
        sola risposta in chat. Le eccezioni non toccano i messaggi."""
        with self.album_lock if len(keys) > 1 or "media_group_id" in self._peek(keys) else nullcontext():
            self._run(keys)

    def _peek(self, keys):
        with self.lock:
            return (self.items.get(keys[0]) or {}).get("msg") or {} if keys else {}

    def _run(self, keys):
        with self.lock:
            batch = [(k, self.items[k]) for k in keys if k in self.items and k not in self.busy]
            self.busy.update(k for k, _ in batch)
        saved, late, lost = [], [], []
        for key, it in batch:
            try:
                done = deliver_edit(it) if it.get("edit") else deliver_message(it, saved)
            except Exception:  # noqa: BLE001
                log.exception("consegna di %s", key)
                done = False
            with self.lock:
                self.busy.discard(key)
                if self.items.get(key) is not it:       # intanto e' arrivata una modifica piu' recente
                    continue
                if done:
                    self.items.pop(key)
                    if self.dir is not None:
                        (self.dir / (key + ".json")).unlink(missing_ok=True)
                    continue
                if done is None:                        # non e' un errore: tocca prima ad altro
                    it["next"] = time.time() + 10
                    continue
                it["tries"] += 1
                it["next"] = time.time() + min(900, 15 * 2 ** min(it["tries"] - 1, 6))
                if time.time() - it["since"] > self.GIVE_UP:
                    lost.append(it)
                    self.items.pop(key)
                    if self.dir is not None:
                        self._park(key, it)
                else:
                    if not it["told"]:
                        late.append(it)
                    it["told"] = True
                    self._save(key)
        if saved:
            after_save(saved)
        for its, one, many in (
                (lost, "⚠️ Dopo una settimana di tentativi non sono riuscito a salvare questo messaggio. "
                       "Rimandamelo quando snippet funziona.",
                 "⚠️ Dopo una settimana di tentativi non sono riuscito a salvare {n} elementi di questo album. "
                 "Rimandameli quando snippet funziona."),
                (late, "⏳ Ora non riesco a salvarlo. Il messaggio è al sicuro: "
                       "riprovo da solo e ti avviso quando è fatto.",
                 "⏳ Ora non riesco a salvare {n} elementi dell'album. Sono al sicuro: "
                 "riprovo da solo e ti avviso quando è fatto.")):
            if its:
                m = its[0]["msg"]
                if its[0].get("edit"):
                    one = one.replace("salvare questo messaggio", "riportare questa modifica nel diario") \
                             .replace("Rimandamelo", "Rifalla").replace("salvarlo. Il messaggio è al sicuro",
                                                                        "aggiornare la voce. La modifica è al sicuro")
                send(m["chat"]["id"], one if len(its) == 1 else many.format(n=len(its)), reply_to=m["message_id"])

    def _park(self, key, it):
        """Mai cancellare: il file resta, con un altro nome."""
        try:
            (self.dir / (key + ".abbandonato")).write_text(json.dumps(it, ensure_ascii=False), encoding="utf-8")
            (self.dir / (key + ".json")).unlink(missing_ok=True)
        except OSError as e:
            log.error("messaggio abbandonato non spostato: %s", e)

    def retry_due(self):
        now = time.time()
        with self.lock:
            due = [(k, v) for k, v in self.items.items() if v["next"] <= now and k not in self.busy]
        done = set()
        for k, v in due:
            if v.get("edit"):
                if gate_ok(v["msg"]["chat"]["id"]):     # a bot bloccato il diario non si modifica
                    self.run(k)
            elif album_of(v["msg"]):
                if album_of(v["msg"]) not in done:
                    done.add(album_of(v["msg"]))
                    self.run(*self.album(album_of(v["msg"])))
            else:
                self.run(k)

    def worker(self):
        while True:
            time.sleep(10)
            try:
                self.retry_due()
            except Exception:  # noqa: BLE001
                log.exception("messaggi in attesa")


OUTBOX = None


MOODS = ("😞", "🙁", "😐", "🙂", "😄")
MOOD_NAMES = ("pessimo", "giu", "cosi cosi", "bene", "ottimo")
Q_MARK = "💭 "                # comincia cosi' ogni messaggio con una domanda


def capture(msg, uid):
    """Un messaggio diventa una voce: prima al sicuro su disco, poi l'invio."""
    if album_of(msg):
        # gli altri pezzi stanno arrivando: ci pensa flush_albums() (o, se il
        # bot si ferma adesso, il giro dei tentativi)
        outbox().add(msg, uid, wait=10)
        ALBUMS[album_of(msg)] = time.time()
        return
    outbox().run(outbox().add(msg, uid))


def outbox():
    global OUTBOX
    if OUTBOX is None:
        OUTBOX = Outbox(state_dir())
    return OUTBOX


def album_of(msg):
    g = msg.get("media_group_id")
    return (msg["chat"]["id"], str(g)) if g else None


def flush_albums():
    """Consegna gli album di cui non arrivano piu' pezzi."""
    for g, seen in list(ALBUMS.items()):
        if time.time() - seen >= ALBUM_T:
            ALBUMS.pop(g, None)
            outbox().run(*outbox().album(g))


def message_text(msg):
    text = msg.get("text") or msg.get("caption") or ""
    # tolleranza: un "\n" digitato/incollato letteralmente diventa un a-capo vero
    if "\\n" in text or "\\r" in text:
        text = text.replace("\\r\\n", "\n").replace("\\n", "\n").replace("\\r", "\n")
    return text


def message_place(msg):
    """Posizione condivisa o luogo di Telegram, come lo scrive la direttiva !luogo."""
    loc = msg.get("location")
    if not loc:
        return ""
    at = f"({loc['latitude']:.4f}, {loc['longitude']:.4f})"
    name = re.sub(r"\s+", " ", (msg.get("venue") or {}).get("title", "")).strip()
    return f"{name} {at}".strip()


def file_uid(msg):
    """Identificativo stabile dell'allegato (il file_id invece puo' cambiare)."""
    if msg.get("photo"):
        return msg["photo"][-1]["file_unique_id"]
    return next((msg[f]["file_unique_id"] for f in ("voice", "audio", "video", "document") if msg.get(f)), "")


def message_files(msg):
    """Allegati di un messaggio: [(file_id, tipo, nome, mime)]."""
    out = []
    if msg.get("photo"):
        p = msg["photo"][-1]
        out.append((p["file_id"], "photo", f"photo_{p['file_unique_id']}.jpg", "image/jpeg"))
    for field, name, ext, mime in (("voice", "voice", "oga", "audio/ogg"), ("audio", "audio", "mp3", "audio/mpeg"),
                                   ("video", "video", "mp4", "video/mp4"),
                                   ("document", "doc", "bin", "application/octet-stream")):
        if msg.get(field):
            a = msg[field]
            out.append((a["file_id"], field, a.get("file_name") or f"{name}_{a['file_unique_id']}.{ext}",
                        a.get("mime_type") or mime))
    return out


def post_ingest(payload, files):
    """(risposta, codice HTTP); (None, 0) se la webapp non risponde."""
    try:
        hdr = {"Authorization": "Bearer " + INGEST_TOKEN}
        if files:
            r = requests.post(INGEST_URL, data={"payload": json.dumps(payload)}, files=files, headers=hdr, timeout=UPLOAD_T)
        else:
            r = requests.post(INGEST_URL, json=payload, headers=hdr, timeout=HTTP_T)
        return r.json(), r.status_code
    except Exception as e:  # noqa: BLE001
        log.warning("ingest: %s", e)
        return None, 0


def why_refused(e):
    return "supera i 20 MB, il massimo che Telegram passa ai bot" if "too big" in str(e).lower() else str(e)


def deliver_message(it, saved):
    """Prova a trasformare un messaggio in voce. True = finita (salvata, e
    allora si aggiunge a `saved`, o rifiutata per sempre e detto all'utente);
    False = da riprovare."""
    msg, uid = it["msg"], it["uid"]
    chat_id, mid = msg["chat"]["id"], msg["message_id"]
    text = message_text(msg)
    payload = {
        "text": text, "from_id": uid, "chat_id": chat_id,
        "message_id": mid, "update_id": 0,
        "date": msg.get("date", 0), "source": "telegram", "attachments": [],
        "file_uid": file_uid(msg),
    }
    if msg.get("snippet_title"):
        payload["title"] = msg["snippet_title"]
    if message_place(msg):
        payload["place"] = message_place(msg)
    if msg.get("media_group_id"):
        payload["media_group_id"] = str(msg["media_group_id"])
    files = {}
    audio = []          # (indice allegato, bytes) da trascrivere
    missing = []        # allegati che non si possono salvare

    for file_id, kind, name, mime in message_files(msg):
        try:
            blob = download(file_id)
        except FileRefused as e:
            missing.append(f"{name}: {why_refused(e)}")
            continue
        if blob is None:
            if text and it["tries"] >= 8:       # oltre un'ora: intanto si salva il testo
                missing.append(f"{name}: Telegram non lo consegna, rimandalo")
                continue
            return False
        idx = len(payload["attachments"])
        files[f"file{idx}"] = (name, blob, mime)
        payload["attachments"].append({"kind": kind, "orig_name": name, "mime": mime, "tg_file_id": file_id})
        if kind in ("voice", "audio"):
            audio.append((idx, blob))

    if not text and not files and not payload.get("place"):
        if missing:
            send(chat_id, "⚠️ Non salvato. " + esc("; ".join(missing)), reply_to=mid)
        else:
            send(chat_id, "Questo tipo di messaggio non so ancora salvarlo: "
                          "vanno bene testo, foto, vocali, audio, video, documenti e posizioni.", reply_to=mid)
        return True
    d, code = post_ingest(payload, files)
    if d is None:
        return False
    if not d.get("ok"):
        log.warning("ingest -> %s %s", code, d.get("error"))
        if code == 400 or "your_id" in d:      # riprovare non cambierebbe nulla
            extra = f"\nil tuo ID: {d['your_id']}" if "your_id" in d else ""
            send(chat_id, "⚠️ Non salvato: " + esc(d.get("error", "errore")) + extra, reply_to=mid)
            return True
        return False
    if not d.get("duplicate"):
        lost = len(files) - len(d.get("attachments") or [])
        if lost > 0:
            missing.append(f"{lost} allegati rifiutati da snippet (troppo grandi?)")
    saved.append({"it": it, "d": d, "text": text, "audio": audio, "missing": missing})
    return True


def after_save(parts):
    """La voce c'e' (parts: i messaggi salvati, piu' d'uno per un album):
    scheda, suggerimenti, anteprime e trascrizioni. Un errore qui non deve far
    ripetere l'invio."""
    it = parts[0]["it"]
    msg, uid, told = it["msg"], it["uid"], any(p["it"]["told"] for p in parts)
    chat_id, mid = msg["chat"]["id"], msg["message_id"]
    new = [p for p in parts if not p["d"].get("duplicate")]
    d = parts[-1]["d"]
    try:
        missing = [m for p in parts for m in p["missing"]]
        warn = "\n⚠️ Senza allegato: " + esc("; ".join(missing)) if missing else ""
        # un messaggio consegnato in ritardo e' gia' stato salvato, ma chi scrive non lo sa
        dup = " <i>(già presente)</i>" if not new and not told else ""
        if len(new) > 1:
            dup = f" <i>(album di {len(new)})</i>"

        def show():
            full = api("entry", uid, ref=d["slug"])
            if full.get("ok"):
                send(chat_id, f"✓ salvato{dup}{warn}", reply_to=mid)
                send_entry(chat_id, full)
                hints = next((p["d"] for p in reversed(new) if p["d"].get("candidates") or p["d"].get("suggest")), None)
                send_hints(chat_id, d["slug"], hints)
            else:
                send(chat_id, f"✓ salvato{dup}{warn}: {web_url(d['slug'])}", preview=True, reply_to=mid)

        if told:
            deliver(chat_id, show, "un messaggio in attesa è stato salvato")   # il PIN puo' essere scaduto
        else:
            show()
        if any(re.search(r"https?://", p["text"]) for p in new):
            bg(fetch_links, uid, d["slug"])
        for p in new:
            att_ids = [a.get("id") for a in p["d"].get("attachments", [])]
            for idx, blob in p["audio"]:
                aid = att_ids[idx] if idx < len(att_ids) else None
                bg(transcribe_job, chat_id, uid, d["slug"], aid, blob)
    except Exception:  # noqa: BLE001
        log.exception("dopo il salvataggio di %s", d.get("slug"))


def deliver_edit(it, force=False):
    """Riporta nella voce una modifica fatta in chat. True = finita, False = da
    riprovare, None = il messaggio stesso non e' ancora stato salvato."""
    msg, uid = it["msg"], it["uid"]
    chat_id, mid = msg["chat"]["id"], msg["message_id"]
    if outbox().waiting(msg):
        return None
    text = message_text(msg)
    d = api("tg_edit", uid, chat_id=chat_id, message_id=mid, text=text, file_uid=file_uid(msg), force=int(force))
    if d.get("down"):
        return False
    if not d.get("ok"):
        if d.get("why") == "cestino":
            send(chat_id, "🗑 La voce di questo messaggio è nel cestino: la modifica non è stata riportata. "
                          "Se la ripristini (/cestino), modifica di nuovo il messaggio.", reply_to=mid)
        elif d.get("why") != "ignoto":
            send(chat_id, "⚠️ Modifica non riportata nel diario: " + esc(d.get("error", "errore")), reply_to=mid)
        elif text and not text.startswith("/"):
            send(chat_id, "ℹ️ Questo messaggio non è una voce del diario: la modifica resta solo in chat.", reply_to=mid)
        return True
    slug = d["entry"]["slug"]
    notes = []
    if d.get("new_file"):
        added = replace_file(msg, uid)
        if added is None:
            return False
        notes.append(added)
        d = api("entry", uid, ref=slug) | {"text": d["text"]}
    if d["text"] == "conflitto":
        tok = hint_token({"kind": "edit", "msg": msg})
        send(chat_id, "✏️ Nel diario questa voce è stata riscritta, e non trovo più il testo di questo messaggio. "
                      "Non ho cambiato niente." + "".join("\n" + n for n in notes),
             [[{"text": "sostituisci tutto il testo", "callback_data": f"me:{tok}"}],
              [{"text": "📝 apri la voce", "callback_data": f"o:{slug}"}, {"text": "lascia così", "callback_data": "cancel"}]],
             reply_to=mid)
        return True
    if d["text"] == "uguale" and not notes:
        return True                 # Telegram segnala anche cambi che non si vedono
    # la scheda gia' in chat si aggiorna sul posto; altrimenti si offre di aprirla
    card = max((m for m, s in CARD_MSGS.items() if s == slug), default=None)
    fresh = bool(card and d.get("ok") and send_entry(chat_id, d, card))
    send(chat_id, "✏️ voce aggiornata" + "".join("\n" + n for n in notes),
         None if fresh else [[{"text": "📝 apri la voce", "callback_data": f"o:{slug}"}]], reply_to=mid)
    if re.search(r"https?://", text):
        bg(fetch_links, uid, slug)
    return True


def replace_file(msg, uid):
    """In chat l'allegato e' stato sostituito: il nuovo si aggiunge alla voce, il
    vecchio resta (toglierlo sarebbe per sempre). Ritorna cosa dire, o None se
    e' da riprovare."""
    chat_id, mid = msg["chat"]["id"], msg["message_id"]
    file_id, kind, name, mime = message_files(msg)[0]
    try:
        blob = download(file_id)
    except FileRefused as e:
        return f"⚠️ Il nuovo allegato manca: {esc(name)}: {esc(why_refused(e))}"
    if blob is None:
        return None
    d, code = post_ingest({"text": "", "from_id": uid, "chat_id": chat_id, "message_id": mid, "edit": True,
                           "file_uid": file_uid(msg), "source": "telegram",
                           "attachments": [{"kind": kind, "orig_name": name, "mime": mime, "tg_file_id": file_id}]},
                          {"file0": (name, blob, mime)})
    if d is None or (not d.get("ok") and code != 400):
        return None
    if not d.get("ok") or not (d.get("attachments") or d.get("duplicate")):
        return "⚠️ Il nuovo allegato non è stato accettato da snippet."
    if kind in ("voice", "audio") and d.get("attachments"):
        bg(transcribe_job, chat_id, uid, d["slug"], d["attachments"][0]["id"], blob)
    return "Il nuovo allegato è nella voce, insieme al precedente: dal web puoi togliere quello che non serve."


def fetch_links(uid, slug):
    api("links_fetch", uid, ref=slug)


def transcribe_job(chat_id, uid, slug, att_id, blob):
    """Trascrive un vocale col servizio locale e porta il testo nella voce."""
    if not ML_URL:
        return
    note = send(chat_id, "🎙 trascrivo il vocale… <i>(può richiedere qualche minuto)</i>")
    t0 = time.time()
    try:
        hdr = {"Content-Type": "application/octet-stream"}
        if ML_TOKEN:
            hdr["Authorization"] = "Bearer " + ML_TOKEN
        r = requests.post(ML_URL + "/transcribe", data=blob, headers=hdr, timeout=TRANSCRIBE_T)
        res = r.json()
    except Exception as e:  # noqa: BLE001
        # il servizio non risponde: il vocale resta "in attesa" e lo riprende la
        # manutenzione notturna (segnarlo in errore lo escluderebbe per sempre)
        log.warning("trascrizione: %s", e)
        msg = "🎙 il servizio di trascrizione non risponde: il vocale è salvato, riprovo stanotte."
        edit(chat_id, note["message_id"], msg) if note else send(chat_id, msg)
        return
    if not res.get("ok") or not (res.get("text") or "").strip():
        api("transcript", uid, ref=slug, att_id=att_id, error=1)
        msg = "⚠️ trascrizione non riuscita: " + esc(res.get("error") or "nessun parlato riconosciuto")
        edit(chat_id, note["message_id"], msg) if note else send(chat_id, msg)
        return
    d = api("transcript", uid, ref=slug, att_id=att_id, text=res["text"])
    took = int(time.time() - t0)
    if not d.get("ok"):
        msg = "⚠️ trascrizione non salvata: " + esc(d.get("error", "errore")) + ". Riprovo stanotte."
        edit(chat_id, note["message_id"], msg) if note else send(chat_id, msg)
        return
    if note:
        edit(chat_id, note["message_id"],
             f"🎙 trascrizione pronta <i>({int(res.get('seconds', 0))} s di audio, {took} s)</i>")

    def show():
        send_entry(chat_id, d)
        send_hints(chat_id, slug, d.get("hints"))
    deliver(chat_id, show, "la trascrizione del vocale è pronta")


# ------------------------------------------------------------------- comandi

def open_entry(chat_id, uid, ref, message_id=None):
    ref = ref.strip()
    # se è una data "nuda" (GG/MM/AAAA o ISO, senza -N): apri la voce di quel
    # giorno se è una sola, altrimenti mostra l'elenco del giorno.
    iso = to_iso_date(ref)
    if iso:
        d = api("day", uid, date=iso)
        items = d.get("items", []) if d.get("ok") else []
        if len(items) == 1:
            open_entry(chat_id, uid, items[0]["slug"], message_id)
        elif items:
            send_list(chat_id, f"📅 {esc(from_iso_date(iso))} — {len(items)} voci",
                      items, message_id=message_id)
        else:
            send(chat_id, f"Nessuna voce il {esc(from_iso_date(iso))}.")
        return
    d = api("entry", uid, ref=ref)
    if not d.get("ok"):
        send(chat_id, "⚠️ " + esc(d.get("error", "non trovata"))
             + "\n<i>Serve un id (<code>/e 7</code>) o uno slug completo "
               "(<code>/e 04/09/2026-8</code>). Solo la data apre/elenca quel giorno.</i>")
        return
    send_entry(chat_id, d, message_id)


def do_search(chat_id, uid, q, page=1, message_id=None):
    STATE.setdefault(chat_id, {})["q"] = q
    d = api("search", uid, q=q, page=page, per=8)
    if not d.get("ok"):
        send(chat_id, "⚠️ " + esc(d.get("error", "errore")))
        return
    title = f"🔎 <b>{esc(q)}</b> — {d['total']} risultati"
    if d.get("filters"):
        title += "\n<i>" + esc(d["filters"]) + "</i>"
    send_list(chat_id, title, d["items"], ("s", d["page"], d["pages"]), message_id)


def do_semantic(chat_id, uid, q):
    d = api("semantic", uid, q=q, n=8, _timeout=60)
    if not d.get("ok"):
        send(chat_id, "⚠️ " + esc(d.get("error", "errore")))
        return
    send_list(chat_id, f"🧭 <b>{esc(q)}</b> — le voci più vicine per significato", d["items"])


def do_tag(chat_id, uid, name, page=1, message_id=None):
    d = api("tag", uid, name=name, page=page, per=8)
    if not d.get("ok"):
        send(chat_id, "⚠️ " + esc(d.get("error", "errore")))
        return
    title = f"🏷 <b>{esc(d['name'])}</b> — {d['total']} voci"
    if d.get("cooc"):
        title += "\n<i>con:</i> " + " ".join(esc(c["name"]) for c in d["cooc"])
    send_list(chat_id, title, d["items"], (f"t~{name}", d["page"], d["pages"]), message_id)


def do_person(chat_id, uid, name=None, pid=None, page=1, message_id=None):
    d = api("person", uid, name=name or "", id=pid or 0, page=page, per=8)
    if not d.get("ok"):
        send(chat_id, "⚠️ " + esc(d.get("error", "errore")) + "\n<i>/persone per l'elenco.</i>")
        return
    title = f"👤 <b>{esc(d['name'])}</b> — {d['total']} voci"
    if d.get("aliases"):
        title += f"  <i>(alias: {esc(d['aliases'])})</i>"
    if d.get("with"):
        title += "\n<i>con:</i> " + ", ".join(esc(w) for w in d["with"])
    send_list(chat_id, title, d["items"], (f"pp:{d['id']}", d["page"], d["pages"]), message_id)


def do_persons(chat_id, uid):
    d = api("persons", uid)
    rows = d.get("persons", []) if d.get("ok") else []
    if not rows:
        send(chat_id, "Nessuna persona ancora. Quando scrivi un nome, te lo propongo io "
                      "dopo il salvataggio; oppure <code>/p Nome</code> dopo averla aggiunta dal web.")
        return
    kb = [[{"text": f"👤 {p['name']} · {p['count']}", "callback_data": f"pp:{p['id']}:1"}] for p in rows[:20]]
    send(chat_id, f"👤 <b>Persone</b> ({len(rows)})", kb, content=True)


def do_themes(chat_id, uid):
    d = api("themes", uid)
    rows = d.get("themes", []) if d.get("ok") else []
    if not rows:
        send(chat_id, "Ancora nessun tema: servono almeno due voci ben collegate fra loro.")
        return
    kb = [[{"text": f"🗂 {t['label']} · {t['size']}" + (" ✦" if t["recent"] else ""),
            "callback_data": f"th:{t['id']}"}] for t in rows[:15]]
    send(chat_id, "🗂 <b>Temi</b>  <i>(✦ = voci nelle ultime 2 settimane)</i>", kb, content=True)


def do_stats(chat_id, uid):
    d = api("stats", uid)
    if not d.get("ok"):
        send(chat_id, "⚠️ " + esc(d.get("error", "errore")))
        return
    lines = [
        "📊 <b>snippet</b>",
        f"voci <b>{d['entries']}</b> · parole <b>{d['words']}</b> (media {d['avg']})",
        f"giorni attivi <b>{d['active_days']}</b> · streak <b>{d['streak']}</b> gg",
        f"archi <b>{d['links']}</b> · note <b>{d['notes']}</b> · "
        f"tag {d['tags_m']}/{d['tags_a']} · isolate <b>{d['orphans']}</b>",
    ]
    if d["top_tags"]:
        lines.append("🏷 " + " · ".join(f"{esc(t['name'])} {t['count']}" for t in d["top_tags"]))
    kb = [[{"text": f"🔗 {h['label'][:50]} ({h['deg']})", "callback_data": f"o:{h['slug']}"}]
          for h in d["hubs"]]
    send(chat_id, "\n".join(lines), kb or None, content=True)


def do_saved(chat_id, uid, message_id=None):
    d = api("saved_list", uid)
    items = d.get("items", []) if d.get("ok") else []
    if not items:
        send(chat_id, "Nessuna ricerca salvata. Cerca con /search, poi la salvi dai risultati.")
        return
    kb = [[{"text": f"🔎 {s['name']}", "callback_data": f"run:{s['id']}"},
           {"text": "🗑", "callback_data": f"sdel:{s['id']}"}] for s in items]
    ttl = "<b>Ricerche salvate</b>"
    edit(chat_id, message_id, ttl, kb) if message_id else send(chat_id, ttl, kb)


def memories_message(chat_id, uid, quiet=False):
    """Ricordi: cosa scrivevi una settimana, un mese, un anno fa (oggi)."""
    d = api("memories", uid)
    groups = d.get("groups", []) if d.get("ok") else []
    if not groups:
        if not quiet:
            send(chat_id, "Nessun ricordo per oggi: in queste date passate non avevi scritto.")
        return False

    def show():
        lines = ["🕰 <b>Ricordi di oggi</b>"]
        items = []
        for g in groups:
            lines.append(f"\n<b>{esc(g['label'])}</b> <i>({esc(g['date'])})</i>")
            for it in g["items"][:3]:
                lines.append(f"• {esc(it['label'])}")
                items.append(it)
        send(chat_id, "\n".join(lines), list_kb(items[:8]), content=True)
    deliver(chat_id, show, "hai dei ricordi di oggi")
    return True


def digest_message(chat_id, uid, quiet=False):
    d = api("digest", uid, days=7)
    if not d.get("ok") or (not d.get("count") and quiet):
        return False
    if not d.get("count"):
        send(chat_id, "Negli ultimi 7 giorni non hai scritto nulla. Va bene così — quando vuoi, sono qui.")
        return True

    def show():
        lines = [f"🗓 <b>La tua settimana</b> — {d['count']} voci, {d['words']} parole"]
        if d["themes"]:
            lines.append("🗂 " + " · ".join(f"{esc(t['label'])} ({t['week']})" for t in d["themes"]))
        if d["persons"]:
            lines.append("👤 " + ", ".join(f"{esc(p['name'])} ({p['count']})" for p in d["persons"]))
        if d["tags"]:
            lines.append("🏷 " + " ".join(esc(t["name"]) for t in d["tags"]))
        if d.get("echo"):
            lines.append(f"\n🔁 <i>Dal passato, la voce più affine a questa settimana:</i>\n"
                         f"<b>{esc(d['echo']['label'])}</b> ({esc(d['echo']['day'])})")
        items = d["items"][-6:] + ([d["echo"]] if d.get("echo") else [])
        send(chat_id, "\n".join(lines), list_kb(items), content=True)
    deliver(chat_id, show, "il riepilogo della settimana è pronto")
    return True


def question_message(chat_id, uid, other=False, quiet=False):
    """La domanda del giorno: si risponde rispondendo al messaggio. Il titolo
    della voce si legge da li', quindi vale anche dopo un riavvio."""
    d = api("question", uid, other=int(other))
    if not d.get("ok"):
        if not quiet:
            send(chat_id, "⚠️ " + esc(d.get("error", "errore")))
        return False
    if quiet and d.get("answered"):
        return False

    def show():
        lines = [f"{Q_MARK}<b>{esc(d['text'])}</b>", ""]
        kb = [[{"text": "↻ un'altra", "callback_data": "qo"}]]
        if d.get("answered"):
            lines.append("<i>Oggi hai già risposto.</i>")
            kb[0].insert(0, {"text": "📝 la risposta", "callback_data": f"o:{d['answered']}"})
        else:
            lines.append("<i>Rispondi a questo messaggio, anche con un vocale.</i>")
        for x in d.get("before", []):
            kb.append([{"text": f"🕰 {x['day']}", "callback_data": f"o:{x['slug']}"}])
        send(chat_id, "\n".join(lines), kb, content=True)
    deliver(chat_id, show, "c'è la domanda del giorno")
    return True


def do_templates(chat_id, uid):
    d = api("templates", uid)
    if not d.get("ok"):
        send(chat_id, "⚠️ " + esc(d.get("error", "errore")))
    elif not d["items"]:
        send(chat_id, "Nessun modello: si creano dal web, nella pagina Modelli.")
    else:
        kb = [[{"text": t["name"], "callback_data": f"tp:{t['id']}"} for t in d["items"][i:i + 2]]
              for i in range(0, len(d["items"]), 2)]
        send(chat_id, "📋 <b>Modelli</b> — te lo chiedo un passo alla volta.", kb)


def template_start(chat_id, uid, tid):
    d = api("templates", uid, id=tid)
    t = next((x for x in d.get("items", []) if x["id"] == tid), None)
    if not t or "body" not in t:
        send(chat_id, "⚠️ " + esc(d.get("error", "il modello non c'è più")))
        return
    # testa, poi un passo per ogni "## titolo"; dopo l'ultimo passo, le righe di soli tag e direttive
    head, *steps = re.split(r"^(?=## )", t["body"], flags=re.M)
    tail = ""
    if steps:
        m = re.search(r"\n+((?:(?:#[^\s#]\S*[ \t]*)+|![a-z]+.*)(?:\n(?:(?:#[^\s#]\S*[ \t]*)+|![a-z]+.*))*)\s*$", steps[-1])
        if m:
            tail, steps[-1] = m.group(1), steps[-1][:m.start()]
    STATE[chat_id] = {"await": "template", "name": t["name"], "head": head.rstrip(),
                      "steps": [s.rstrip() for s in steps] or [""], "tail": tail, "done": []}
    template_ask(chat_id)


def template_ask(chat_id):
    st = STATE[chat_id]
    i, n = len(st["done"]), len(st["steps"])
    step = st["steps"][i]
    title, _, hint = step.partition("\n")
    title = title.lstrip("# ").strip() or st["name"]
    hint = "\n".join(ln for ln in hint.split("\n") if ln.strip(" -[]"))
    kb = [[{"text": "salta ▸", "callback_data": f"tk:{i}"}]] if n > 1 else []
    if any(st["done"]) and i < n:
        kb.append([{"text": "✓ basta così, salva", "callback_data": "tk:end"}])
    res = send(chat_id, f"📋 <b>{esc(title)}</b>" + (f"  <i>{i + 1} di {n}</i>" if n > 1 else "")
               + (f"\n<i>{esc(hint)}</i>" if hint else ""), kb + _CANCEL_KB)
    if res:
        st.setdefault("mid", res["message_id"])


def template_step(chat_id, uid, st, text, msg=None):
    """Una risposta (o un passo saltato). All'ultima il testo diventa una voce."""
    st["done"].append(text)
    if msg:
        st["msg"] = msg
    if len(st["done"]) < len(st["steps"]):
        STATE[chat_id] = st
        template_ask(chat_id)
    else:
        template_save(chat_id, uid, st)


def template_save(chat_id, uid, st):
    if not any(st["done"]):
        send(chat_id, "Hai saltato tutto: non ho salvato niente.")
        return
    parts = [st["head"]] if st["head"] else []
    for step, answer in zip(st["steps"], st["done"]):
        if answer:                                  # un passo saltato non lascia titoli vuoti
            parts.append((step.split("\n", 1)[0] + "\n" + answer) if step else answer)
    if st["tail"]:
        parts.append(st["tail"])
    # va in coda come un messaggio qualsiasi: se la webapp e' ferma, aspetta
    # La voce appartiene alla prima domanda, non all'ultima risposta: altrimenti
    # correggere quella in chat sostituirebbe il testo di tutte.
    capture({"chat": st["msg"]["chat"], "message_id": st.get("mid", st["msg"]["message_id"]),
             "date": st["msg"].get("date", 0), "text": "\n\n".join(parts)}, uid)


def mood_number(s):
    """'giù', "giu'", '2', 🙁 -> 2; 0 se non e' un umore."""
    s = s.strip()
    if s in MOODS:
        return MOODS.index(s) + 1
    s = re.sub(r"[^a-z1-5]+", " ", s.lower().replace("ù", "u").replace("ì", "i")).strip()
    return MOOD_NAMES.index(s) + 1 if s in MOOD_NAMES else int(s) if re.fullmatch(r"[1-5]", s) else 0


def mood_message(msg):
    """'/umore bene' + eventuale testo sotto -> il messaggio da salvare, o None."""
    first, _, rest = message_text(msg).partition("\n")
    n = mood_number(first.partition(" ")[2])
    rest = rest.strip()
    return n and {k: v for k, v in msg.items() if k != "entities"} | {"text": (rest + "\n\n" if rest else "") + f"!umore: {n}"}


def mood_kb(prefix):
    return [[{"text": m, "callback_data": f"{prefix}:{i}"} for i, m in enumerate(MOODS, 1)]]


def do_trash(chat_id, uid):
    d = api("trash", uid)
    if not d.get("ok"):
        send(chat_id, "⚠️ " + esc(d.get("error", "errore")))
        return
    if not d["items"]:
        send(chat_id, "🗑 Il cestino è vuoto.")
        return
    kb = [[{"text": f"↩ {x['label'][:40]} · {x['deleted'][:5]}", "callback_data": f"tr:{x['id']}"}] for x in d["items"]]
    more = f"\n<i>Mostro le ultime {len(d['items'])}: le altre sono nel cestino sul web.</i>" if d["total"] > len(d["items"]) else ""
    send(chat_id, f"🗑 <b>Cestino</b> ({d['total']}) — un tocco per ripristinare. "
                  f"Le voci restano {d['days']} giorni.{more}", kb, content=True)


DAYS_IT = ["", "lunedì", "martedì", "mercoledì", "giovedì", "venerdì", "sabato", "domenica"]


def settings_view(chat_id, uid, message_id=None):
    d = api("settings_get", uid)
    if not d.get("ok"):
        send(chat_id, "⚠️ " + esc(d.get("error", "errore")))
        return
    s = d["settings"]
    dd, dt = s["digest_at"].split(" ")
    on = lambda k: "🟢" if s[k] == "1" else "⚪"  # noqa: E731
    txt = ("🔔 <b>Notifiche</b>\n\n"
           f"{on('memories')} <b>Ricordi</b> — ogni giorno alle {esc(s['memories_at'])}, se una settimana, "
           "un mese o un anno fa avevi scritto\n"
           f"{on('question')} <b>Domanda</b> — la domanda del giorno alle {esc(s['question_at'])}, se non hai già risposto\n"
           f"{on('digest')} <b>Riepilogo</b> — ogni {DAYS_IT[int(dd)]} alle {esc(dt)}\n"
           f"{on('nudge')} <b>Promemoria</b> — dopo {esc(s['nudge_days'])} giorni senza scrivere, alle {esc(s['nudge_at'])}\n\n"
           "<i>Per cambiare gli orari: </i><code>/notifiche ricordi 08:30</code> · "
           "<code>/notifiche domanda 18:00</code> · "
           "<code>/notifiche riepilogo 7 20:00</code> <i>(giorno 1–7, 7 = domenica)</i> · "
           "<code>/notifiche promemoria 3 21:30</code>\n"
           "<i>Con il PIN attivo, finché il bot è bloccato ricevi solo un avviso senza contenuti.</i>")
    kb = [[{"text": f"{on('memories')} ricordi", "callback_data": "ns:memories"},
           {"text": f"{on('question')} domanda", "callback_data": "ns:question"}],
          [{"text": f"{on('digest')} riepilogo", "callback_data": "ns:digest"},
           {"text": f"{on('nudge')} promemoria", "callback_data": "ns:nudge"}]]
    edit(chat_id, message_id, txt, kb) if message_id else send(chat_id, txt, kb)


def settings_cmd(chat_id, uid, arg):
    if not arg:
        settings_view(chat_id, uid)
        return
    p = arg.lower().split()
    sets = {}
    if p[0] in ("ricordi", "memories") and len(p) == 2:
        sets = {"memories_at": p[1], "memories": "1"}
    elif p[0] in ("domanda", "question") and len(p) == 2:
        sets = {"question_at": p[1], "question": "1"}
    elif p[0] in ("riepilogo", "digest") and len(p) == 3:
        sets = {"digest_at": f"{p[1]} {p[2]}", "digest": "1"}
    elif p[0] in ("promemoria", "nudge") and len(p) == 3:
        sets = {"nudge_days": p[1], "nudge_at": p[2], "nudge": "1"}
    if not sets:
        send(chat_id, "Uso: <code>/notifiche ricordi 08:30</code> · <code>/notifiche domanda 18:00</code> · <code>/notifiche riepilogo 7 20:00</code> · "
                      "<code>/notifiche promemoria 3 21:30</code>")
        return
    d = api("settings_set", uid, set=sets)
    if d.get("ok"):
        SCHED["settings_at"] = 0       # ricarica subito
        settings_view(chat_id, uid)
    else:
        send(chat_id, "⚠️ " + esc(d.get("error", "errore")))


def handle_command(chat_id, uid, text, msg=None):
    parts = text.strip().split(maxsplit=1)
    cmd = parts[0].lower().lstrip("/").split("@")[0]
    arg = parts[1].strip() if len(parts) > 1 else ""

    if cmd in ("start", "help"):
        send(chat_id, HELP if cmd == "help" else
             f"snippet attivo. Il tuo ID: <code>{uid}</code>\n\n" + HELP)
    elif cmd == "last":
        n = int(arg) if arg.isdigit() else 10
        d = api("recent", uid, n=n)
        send_list(chat_id, f"🕑 ultime {n}", d.get("items", []))
    elif cmd in ("search", "s", "find", "cerca"):
        if not arg:
            STATE[chat_id] = {"await": "search"}
            send(chat_id, "Cosa cerco? <i>(puoi aggiungere filtri: tag:x persona:x da:GG/MM/AAAA)</i>", _CANCEL_KB)
        else:
            do_search(chat_id, uid, arg)
    elif cmd in ("sig", "significato", "semantic"):
        if not arg:
            STATE[chat_id] = {"await": "semantic"}
            send(chat_id, "Descrivi cosa cerchi, a parole tue.", _CANCEL_KB)
        else:
            do_semantic(chat_id, uid, arg)
    elif cmd == "tag":
        if not arg:
            send(chat_id, "Uso: /tag &lt;nome&gt;")
        else:
            do_tag(chat_id, uid, arg)
    elif cmd == "tags":
        d = api("tags", uid, limit=40)
        rows = d.get("tags", [])
        txt = "🏷 <b>tag</b>\n" + "  ".join(
            f"{esc(t['name'])}<i>·{t['count']}</i>" for t in rows) if rows else "Nessun tag."
        kb = [[{"text": f"{t['name']} ({t['count']})", "callback_data": f"t~{t['name']}:1"}]
              for t in rows[:12]]
        send(chat_id, txt, kb or None)
    elif cmd in ("persone", "people"):
        do_persons(chat_id, uid)
    elif cmd in ("p", "persona"):
        if not arg:
            do_persons(chat_id, uid)
        else:
            do_person(chat_id, uid, name=arg)
    elif cmd in ("temi", "themes"):
        do_themes(chat_id, uid)
    elif cmd in ("day", "today"):
        if cmd == "today":
            date = ""
        else:
            date = to_iso_date(arg)
            if arg and not date:
                send(chat_id, "Data non valida. Usa <code>GG/MM/AAAA</code>, es. 03/09/2026.")
                return
        d = api("day", uid, date=date)
        send_list(chat_id, f"📅 {esc(from_iso_date(d.get('date', '')))}", d.get("items", []))
    elif cmd in ("random", "r"):
        d = api("random", uid)
        if d.get("ok"):
            send_entry(chat_id, d)
        else:
            send(chat_id, "⚠️ " + esc(d.get("error", "vuoto")))
    elif cmd in ("e", "open", "voce"):
        if not arg:
            send(chat_id, "Apre una voce. Puoi passarle:\n"
                          "• l'id → <code>/e 7</code>\n"
                          "• lo slug → <code>/e 04/09/2026-8</code> (o <code>/e 2026-09-04-8</code>)\n"
                          "• solo una data → <code>/e 04/09/2026</code>: apre la voce di quel "
                          "giorno se è una sola, altrimenti le elenca.\n"
                          "id e slug sono sotto il titolo di ogni scheda.")
        else:
            open_entry(chat_id, uid, arg)
    elif cmd in ("domanda", "question"):
        question_message(chat_id, uid)
    elif cmd in ("modelli", "modello", "templates"):
        do_templates(chat_id, uid)
    elif cmd in ("umore", "mood"):
        if arg and msg:
            m = mood_message(msg)
            if m:
                capture(m, uid)
            else:
                send(chat_id, "Non conosco questo umore: scegline uno qui.", mood_kb("mq") + _CANCEL_KB)
        else:
            send(chat_id, "Come stai?", mood_kb("mq") + _CANCEL_KB)
    elif cmd in ("ricordi", "memories"):
        memories_message(chat_id, uid)
    elif cmd in ("digest", "settimana", "riepilogo"):
        digest_message(chat_id, uid)
    elif cmd == "stats":
        do_stats(chat_id, uid)
    elif cmd == "saved":
        do_saved(chat_id, uid)
    elif cmd in ("cestino", "trash"):
        do_trash(chat_id, uid)
    elif cmd in ("notifiche", "notify"):
        settings_cmd(chat_id, uid, arg)
    elif cmd == "rebuild":
        send(chat_id, "Ricalcolo keyword, tag, persone, archi e temi di tutte le voci?",
             [[{"text": "Sì, ricalcola", "callback_data": "rebuildok"},
               {"text": "✕ annulla", "callback_data": "cancel"}]])
    elif cmd in ("annulla", "cancel"):
        STATE.pop(chat_id, None)
        send(chat_id, "Ok, annullato.")
    elif cmd == "lock":
        if not PIN:
            send(chat_id, "Gate PIN non attivo (SNIPPET_PIN non impostato).")
        else:
            AUTH.pop(chat_id, None)
            STATE.pop(chat_id, None)
            removed = 0
            for m in list(CARD_MSGS.keys()):
                if tg("deleteMessage", chat_id=chat_id, message_id=m):
                    removed += 1
                CARD_MSGS.pop(m, None)
            for (c, m) in list(CONTENT_MSGS):
                if c == chat_id and tg("deleteMessage", chat_id=chat_id, message_id=m):
                    removed += 1
                CONTENT_MSGS.discard((c, m))
            send(chat_id, f"🔒 bloccato. Rimossi {removed} messaggi con contenuti dalla chat "
                          "(solo quelli < 48 h). Inviami il PIN per rientrare.")
    elif cmd == "whoami":
        d = api("whoami", uid)
        send(chat_id, f"ID <code>{uid}</code> → utente <b>{esc(d.get('username','?'))}</b>"
             if d.get("ok") else f"ID <code>{uid}</code> — non autorizzato lato server")
    else:
        send(chat_id, "Comando sconosciuto. /help")


# ------------------------------------------------------------------- prompt/stato

def handle_awaited(chat_id, uid, st, text):
    what = st.get("await")
    STATE.pop(chat_id, None)
    if what == "search":
        do_search(chat_id, uid, text)
    elif what == "semantic":
        do_semantic(chat_id, uid, text)
    elif what == "edit":
        d = api("update", uid, ref=st["ref"], raw=text)
        if d.get("down"):
            offer_retry(chat_id, st, text)
            return
        if d.get("ok"):
            send(chat_id, "✓ aggiornata")
            send_entry(chat_id, d)
            if re.search(r"https?://", text):
                bg(fetch_links, uid, st["ref"])
        else:
            send(chat_id, "⚠️ " + esc(d.get("error", "errore")))
    elif what == "note":
        d = api("note_add", uid, ref=st["ref"], text=text)
        if d.get("down"):
            offer_retry(chat_id, st, text)
            return
        _after_mut(chat_id, d, "✓ nota aggiunta")
    elif what == "append":
        d = api("append", uid, ref=st["ref"], text=text, **st.get("tg", {}))
        if d.get("down"):
            offer_retry(chat_id, st, text)
            return
        _after_mut(chat_id, d, "✓ aggiunto alla voce")
    elif what == "tag":
        d = api("tag_add", uid, ref=st["ref"], name=text)
        _after_mut(chat_id, d, "✓ tag aggiunto")
    elif what == "savename":
        d = api("saved_add", uid, name=text, q=st["q"])
        send(chat_id, "✓ ricerca salvata" if d.get("ok") else "⚠️ " + esc(d.get("error", "errore")))
    else:
        send(chat_id, "…ok")


def offer_retry(chat_id, st, text):
    """La webapp non risponde mentre si modifica o si annota: il testo resta
    pronto e basta un tocco per riprovare."""
    STATE[chat_id] = {"retry": {"st": st, "text": text}}
    send(chat_id, f"⚠️ {API_DOWN}. Il tuo testo è ancora qui.",
         [[{"text": "🔁 riprova", "callback_data": "retry"}, {"text": "✕ annulla", "callback_data": "cancel"}]])


def _after_mut(chat_id, d, okmsg):
    if d.get("ok"):
        send(chat_id, okmsg)
        if "entry" in d:
            send_entry(chat_id, d)
    else:
        send(chat_id, "⚠️ " + esc(d.get("error", "errore")))


def reply_target(chat_id, uid, rep):
    """Voce a cui si riferisce il messaggio a cui l'utente ha risposto:
    una scheda del bot (anche dopo un riavvio: l'#id è nel testo) o il
    messaggio originale con cui l'utente aveva creato la voce."""
    mid = rep.get("message_id")
    if mid in CARD_MSGS:
        return CARD_MSGS[mid]
    if rep.get("from", {}).get("is_bot"):
        first = (rep.get("text") or "").split("\n", 1)[0]
        if first.startswith("📝"):
            m = re.search(r"\s#(\d+)\s*$", first)
            if m:
                return m.group(1)
        return None
    d = api("by_tg", uid, chat_id=chat_id, message_id=mid)
    return d.get("slug") if d.get("ok") else None


# ------------------------------------------------------------------- callback

def on_callback(cq, uid):
    data = cq.get("data", "")
    msg = cq["message"]
    chat_id = msg["chat"]["id"]
    mid = msg["message_id"]
    cb_id = cq["id"]

    if data == "noop":
        answer_cb(cb_id)
        return
    if data == "cancel":
        STATE.pop(chat_id, None)
        answer_cb(cb_id, "Ok")
        tg("deleteMessage", chat_id=chat_id, message_id=mid)
        return
    if data == "rnd":
        answer_cb(cb_id)
        d = api("random", uid)
        if d.get("ok"):
            send_entry(chat_id, d, mid)
        return
    if data == "rebuildok":
        answer_cb(cb_id, "in corso…")
        tg("deleteMessage", chat_id=chat_id, message_id=mid)
        d = api("rebuild", uid, _timeout=300)
        send(chat_id, f"✓ {d.get('entries','?')} voci, {d.get('edges','?')} archi, {d.get('clusters','?')} temi"
             if d.get("ok") else "⚠️ " + esc(d.get("error", "errore")))
        return

    if data.startswith("o:"):
        answer_cb(cb_id)
        open_entry(chat_id, uid, data[2:], mid)
        return
    if data.startswith("s:"):
        answer_cb(cb_id)
        q = STATE.get(chat_id, {}).get("q", "")
        if q:
            do_search(chat_id, uid, q, int(data[2:]), mid)
        return
    if data.startswith("t~"):
        answer_cb(cb_id)
        rest = data[2:]
        name, _, page = rest.rpartition(":")
        do_tag(chat_id, uid, name, int(page) if page.isdigit() else 1, mid)
        return
    if data.startswith("pp:"):
        answer_cb(cb_id)
        _, pid, page = (data.split(":") + ["1"])[:3]
        is_list = msg.get("text", "").startswith("👤") and " voci" in msg.get("text", "").split("\n")[0]
        do_person(chat_id, uid, pid=int(pid), page=int(page) if page.isdigit() else 1,
                  message_id=mid if is_list else None)
        return
    if data.startswith("th:"):
        answer_cb(cb_id)
        d = api("theme", uid, id=int(data[3:]))
        if d.get("ok"):
            send_list(chat_id, f"🗂 <b>{esc(d['label'])}</b> — {len(d['items'])} voci", d["items"])
        else:
            send(chat_id, "⚠️ " + esc(d.get("error", "errore")))
        return
    if data.startswith("sim:"):
        answer_cb(cb_id)
        d = api("similar", uid, ref=data[4:])
        items = d.get("items", []) if d.get("ok") else []
        send_list(chat_id, "🧭 <b>Voci vicine per significato</b>" if items else
                  "🧭 Nessuna voce abbastanza vicina per significato (o vettori non ancora calcolati).", items)
        return
    if data.startswith("h:"):
        _, tok, yn = data.split(":")
        h = HINTS.pop(tok, None)
        if not h:
            answer_cb(cb_id, "suggerimento scaduto")
            return
        if h["kind"] == "person":
            if yn == "y":
                answer_cb(cb_id, "riconosco la persona in tutto il diario…")
                d = api("person_add", uid, name=h["name"], _timeout=300)
                send(chat_id, f"👤 <b>{esc(h['name'])}</b> aggiunto: compare in {d.get('entries', '?')} voci."
                     if d.get("ok") else "⚠️ " + esc(d.get("error", "errore")))
            else:
                api("person_ignore", uid, name=h["name"])
                answer_cb(cb_id, f"ok, {h['name']} non è una persona")
        elif h["kind"] == "tag":
            d = api("tag_add", uid, ref=h["slug"], name=h["name"])
            answer_cb(cb_id, f"+ {h['name']}" if d.get("ok") else d.get("error", "errore"))
        # togli il bottone usato dal messaggio dei suggerimenti
        kb = (msg.get("reply_markup") or {}).get("inline_keyboard") or []
        kb = [[b for b in row if not b.get("callback_data", "").startswith(f"h:{tok}:")] for row in kb]
        kb = [row for row in kb if row]
        if len(kb) <= 1:
            tg("deleteMessage", chat_id=chat_id, message_id=mid)
        else:
            tg("editMessageReplyMarkup", chat_id=chat_id, message_id=mid, reply_markup={"inline_keyboard": kb})
        return
    if data.startswith("me:"):
        h = HINTS.pop(data[3:], None)
        answer_cb(cb_id, None if h else "scaduto: modifica di nuovo il messaggio")
        tg("deleteMessage", chat_id=chat_id, message_id=mid)
        if h and deliver_edit({"msg": h["msg"], "uid": uid}, force=True) is not True:
            outbox().add(h["msg"], uid, edit=True)
            send(chat_id, f"⚠️ {API_DOWN}. Riprovo più tardi e te lo chiedo di nuovo.")
        return
    if data == "retry":
        pend = (STATE.pop(chat_id, None) or {}).get("retry")
        answer_cb(cb_id, None if pend else "scaduto")
        tg("deleteMessage", chat_id=chat_id, message_id=mid)
        if pend:
            handle_awaited(chat_id, uid, pend["st"], pend["text"])
        return
    if data.startswith("rp:"):
        st = STATE.pop(chat_id, None) or {}
        pend = st.get("reply")
        if not pend:
            answer_cb(cb_id, "scaduto")
            tg("deleteMessage", chat_id=chat_id, message_id=mid)
            return
        answer_cb(cb_id)
        tg("deleteMessage", chat_id=chat_id, message_id=mid)
        how = data[3:]
        if how == "a":
            src = {"chat_id": chat_id, "message_id": pend["msg"]["message_id"]}
            d = api("append", uid, ref=pend["ref"], text=pend["text"], **src)
            if d.get("down"):
                offer_retry(chat_id, {"await": "append", "ref": pend["ref"], "tg": src}, pend["text"])
                return
            _after_mut(chat_id, d, "✓ aggiunto alla voce")
            if d.get("ok"):
                send_hints(chat_id, d["entry"]["slug"], d.get("hints"))
        elif how == "n":
            handle_awaited(chat_id, uid, {"await": "note", "ref": pend["ref"]}, pend["text"])
        elif how == "v":
            capture(pend["msg"], uid)
        return
    if data.startswith("ns:"):
        key = data[3:]
        cur = api("settings_get", uid).get("settings", {})
        d = api("settings_set", uid, set={key: "0" if cur.get(key) == "1" else "1"})
        SCHED["settings_at"] = 0
        answer_cb(cb_id, "fatto" if d.get("ok") else "errore")
        settings_view(chat_id, uid, mid)
        return
    if data.startswith("set:"):
        _, slug, field, val = data.split(":")
        kw = {"pinned" if field == "p" else "archived": int(val)}
        d = api("set", uid, ref=slug, **kw)
        answer_cb(cb_id, "fatto" if d.get("ok") else d.get("error", "errore"))
        if d.get("ok"):
            send_entry(chat_id, d, mid)
        return
    if data.startswith("ed:"):
        STATE[chat_id] = {"await": "edit", "ref": data[3:]}
        answer_cb(cb_id)
        cur = api("entry", uid, ref=data[3:])
        raw = cur.get("entry", {}).get("raw", "") if cur.get("ok") else ""
        if not cur.get("ok"):
            STATE.pop(chat_id, None)
            send(chat_id, "⚠️ " + esc(cur.get("error", "errore")))
            return
        kb = _CANCEL_KB
        cut = ""
        if len(raw) > 3000:
            # chi copia, corregge e rimanda perderebbe il resto
            cut = (f"\n⚠️ <b>Il testo è lungo {len(raw)} caratteri e qui ne vedi 3000</b>: "
                   "il tuo messaggio lo sostituirà tutto. Conviene modificarlo dal web.")
            if PUBLIC_BASE_URL:
                kb = [[{"text": "🌐 modifica nel web", "url": f"{PUBLIC_BASE_URL}/edit.php?e={data[3:]}"}]] + _CANCEL_KB
        send(chat_id, f"Invia il nuovo testo della voce.{cut}\n<i>Testo attuale:</i>\n<pre>"
             + esc(raw[:3000]) + "</pre>", kb)
        return
    if data == "qo":
        answer_cb(cb_id)
        tg("deleteMessage", chat_id=chat_id, message_id=mid)
        question_message(chat_id, uid, other=True)
        return
    if data.startswith("tp:"):
        answer_cb(cb_id)
        template_start(chat_id, uid, int(data[3:]))
        return
    if data.startswith("tk:"):
        answer_cb(cb_id)
        st = STATE.get(chat_id) or {}
        tg("deleteMessage", chat_id=chat_id, message_id=mid)
        if st.get("await") != "template" or data[3:] not in ("end", str(len(st["done"]))):
            return                              # pulsante di un passo gia' fatto
        STATE.pop(chat_id, None)
        if data == "tk:end":
            template_save(chat_id, uid, st)
        else:
            template_step(chat_id, uid, st, "")
        return
    if data.startswith("mo:"):
        answer_cb(cb_id)
        slug = data[3:]
        send(chat_id, f"Umore della voce <code>{esc(it_slug(slug))}</code>:",
             mood_kb(f"mm:{slug}") + [[{"text": "togli", "callback_data": f"mm:{slug}:"}] + _CANCEL_KB[0]])
        return
    if data.startswith("mm:"):
        _, slug, n = data.split(":")
        d = api("meta", uid, ref=slug, mood=n)
        answer_cb(cb_id, "fatto" if d.get("ok") else "errore")
        if not d.get("ok"):
            send(chat_id, "⚠️ " + esc(d.get("error", "errore")))
            return
        tg("deleteMessage", chat_id=chat_id, message_id=mid)
        card = max((m for m, s in CARD_MSGS.items() if s == slug), default=None)
        if not (card and send_entry(chat_id, d, card)):
            send_entry(chat_id, d)
        return
    if data.startswith("mq:"):
        answer_cb(cb_id)
        tg("deleteMessage", chat_id=chat_id, message_id=mid)
        capture({"chat": msg["chat"], "message_id": mid, "date": int(time.time()), "text": f"!umore: {data[3:]}"}, uid)
        return
    if data.startswith("nt:"):
        STATE[chat_id] = {"await": "note", "ref": data[3:]}
        answer_cb(cb_id)
        send(chat_id, "Scrivi la nota.", _CANCEL_KB)
        return
    if data.startswith("tg:"):
        STATE[chat_id] = {"await": "tag", "ref": data[3:]}
        answer_cb(cb_id)
        send(chat_id, "Nome del tag da aggiungere.", _CANCEL_KB)
        return
    if data.startswith("del:"):
        slug = data[4:]
        answer_cb(cb_id)
        send(chat_id, f"Spostare nel cestino la voce <code>{esc(it_slug(slug))}</code>?",
             [[{"text": "🗑 sì, elimina", "callback_data": f"delok:{slug}"},
               {"text": "✕ annulla", "callback_data": "cancel"}]])
        return
    if data.startswith("delok:"):
        d = api("delete", uid, ref=data[6:])
        answer_cb(cb_id, "eliminata" if d.get("ok") else "errore")
        tg("deleteMessage", chat_id=chat_id, message_id=mid)
        if d.get("ok"):
            send(chat_id, f"🗑 nel cestino: <b>{esc(d.get('deleted', ''))}</b>\n"
                          f"<i>Si può ripristinare entro {d.get('days', 30)} giorni (/cestino).</i>",
                 [[{"text": "↩ ripristina", "callback_data": f"tr:{d['trash_id']}"}]], content=True)
        else:
            send(chat_id, "⚠️ " + esc(d.get("error", "errore")))
        return
    if data.startswith("tr:"):
        d = api("trash_restore", uid, id=int(data[3:]))
        answer_cb(cb_id, "ripristinata" if d.get("ok") else "errore")
        if d.get("ok"):
            send(chat_id, "↩ voce ripristinata")
            send_entry(chat_id, d)
        else:
            send(chat_id, "⚠️ " + esc(d.get("error", "errore")))
        return
    if data.startswith("run:"):
        answer_cb(cb_id)
        sid = int(data[4:])
        lst = api("saved_list", uid)
        for s in lst.get("items", []):
            if s["id"] == sid:
                do_search(chat_id, uid, s["q"])
                return
        return
    if data.startswith("sdel:"):
        api("saved_del", uid, id=int(data[5:]))
        answer_cb(cb_id, "rimossa")
        do_saved(chat_id, uid, mid)
        return
    answer_cb(cb_id)


# ------------------------------------------------------------------- dispatch

def on_message(msg):
    if "from" not in msg or "chat" not in msg:
        return
    uid = msg["from"]["id"]
    chat_id = msg["chat"]["id"]
    if not ALLOWED_IDS or uid not in ALLOWED_IDS:
        log.info("ignoro messaggio da id non autorizzato: %s (chat %s)", uid, chat_id)
        return

    text = msg.get("text", "")

    # --- gate PIN: finché bloccato, nessun contenuto/comando; ogni messaggio
    #     è un tentativo di PIN e viene subito cancellato dalla chat ---
    if PIN and not gate_ok(chat_id):
        # Un messaggio NON testuale (foto, vocale, documento) non puo' essere un
        # PIN: non lo si cancella (si perderebbe il contenuto) e non consuma un
        # tentativo. Si avvisa soltanto.
        if not text.strip():
            if album_of(msg) and LOCKED.get(chat_id) == album_of(msg):
                return                          # un avviso solo per tutto l'album
            LOCKED[chat_id] = album_of(msg)
            send(chat_id, "🔒 <b>snippet è bloccato</b> — il contenuto non è stato "
                          "salvato. Inviami il PIN, poi rimandalo.")
            return
        # Il testo invece va rimosso subito: potrebbe essere il PIN.
        tg("deleteMessage", chat_id=chat_id, message_id=msg["message_id"])
        low = text.strip().lower().split("@")[0]
        if low in ("/start", "/help", "/lock"):
            send(chat_id, "🔒 <b>snippet è bloccato.</b> Inviami il PIN per sbloccare.")
            return
        res, extra = gate_try(chat_id, text)
        if res == "ok":
            send(chat_id, f"🔓 sbloccato — vale {PIN_TTL // 60} min, poi serve di nuovo "
                          "il PIN. <code>/lock</code> per bloccare subito.")
            flush_queue(chat_id)
            outbox().retry_due()                # modifiche arrivate a bot bloccato
        elif res == "locked":
            send(chat_id, f"🔒 troppi tentativi: riprova tra {extra}s.")
        else:
            send(chat_id, f"🔒 PIN errato. Tentativi rimasti: {extra}.")
        return

    # risposta a una scheda (o al messaggio che ha creato una voce):
    # si chiede se aggiungere il testo alla voce, farne una nota o una voce nuova
    rep = msg.get("reply_to_message")
    if (rep and rep.get("from", {}).get("is_bot") and (rep.get("text") or "").startswith(Q_MARK)
            and not text.startswith("/") and not msg.get("location")):
        q = rep["text"].split("\n", 1)[0][len(Q_MARK):].strip()
        capture(msg | {"snippet_title": q}, uid)
        return
    if rep and msg.get("location"):
        ref = reply_target(chat_id, uid, rep)
        if ref:
            d = api("meta", uid, ref=ref, place=message_place(msg))
            if not d.get("down"):
                _after_mut(chat_id, d, "✓ luogo aggiunto")
                return
            # snippet non risponde: meglio una voce col luogo, piu' tardi, che niente
    if rep and text and not text.startswith("/"):
        ref = reply_target(chat_id, uid, rep)
        if ref:
            STATE[chat_id] = {"reply": {"ref": ref, "text": text, "msg": msg}}
            send(chat_id, "Questo testo è il seguito della voce?",
                 [[{"text": "➕ aggiungi al testo", "callback_data": "rp:a"},
                   {"text": "🗒 come nota", "callback_data": "rp:n"}],
                  [{"text": "🆕 voce nuova", "callback_data": "rp:v"},
                   {"text": "✕ annulla", "callback_data": "cancel"}]],
                 reply_to=msg["message_id"])
            return

    if text.startswith("/"):
        STATE.pop(chat_id, None)
        handle_command(chat_id, uid, text, msg)
        return

    st = STATE.get(chat_id)
    if st and st.get("await") == "template" and text:
        STATE.pop(chat_id, None)
        template_step(chat_id, uid, st, text, msg)
        return
    if st and st.get("await") and text:
        handle_awaited(chat_id, uid, st, text)
        return

    capture(msg, uid)


def on_edited(msg):
    """Un messaggio gia' mandato e' stato modificato in chat."""
    uid, chat_id = msg.get("from", {}).get("id"), msg["chat"]["id"]
    if uid not in ALLOWED_IDS:
        return
    if msg.get("location") or (not message_text(msg) and not message_files(msg)):
        return                                  # posizione in diretta, sondaggi...
    if re.match(r"/(umore|mood)\b", message_text(msg)):
        msg = mood_message(msg)                  # "/umore bene" corretto in "/umore ottimo"
        if not msg:
            return
    pend = (STATE.get(chat_id) or {}).get("reply")
    if pend and pend["msg"]["message_id"] == msg["message_id"]:
        pend["text"], pend["msg"] = msg.get("text", ""), msg
        return                                  # non ha ancora detto cosa farne
    if outbox().amend(msg):
        return
    locked = not gate_ok(chat_id)
    known = f"{chat_id}_{msg['message_id']}_m" in outbox().items
    key = outbox().add(msg, uid, edit=True)
    if not locked:
        outbox().run(key)
    elif not known:
        send(chat_id, "🔒 <b>snippet è bloccato</b> — la modifica è al sicuro e arriverà nel diario "
                      "quando mi mandi il PIN.")


def handle(update):
    if "callback_query" in update:
        cq = update["callback_query"]
        uid = cq["from"]["id"]
        if not ALLOWED_IDS or uid not in ALLOWED_IDS:
            answer_cb(cq["id"])          # chiude lo spinner, nessun messaggio
            return
        if PIN and not gate_ok(cq["message"]["chat"]["id"]):
            answer_cb(cq["id"], "🔒 bloccato — invia il PIN in chat")
            return
        on_callback(cq, uid)
    elif "message" in update:
        on_message(update["message"])
    elif "edited_message" in update:
        on_edited(update["edited_message"])


# ------------------------------------------------------------------- notifiche

SCHED = {"settings": None, "settings_at": 0}


def _hm(s):
    h, m = s.split(":")
    return int(h) * 60 + int(m)


def scheduler():
    """Ogni minuto: ricordi, riepilogo settimanale, promemoria. I segnalibri
    di invio stanno nel DB (kv), cosi' un riavvio non fa doppioni."""
    time.sleep(20)
    while True:
        try:
            tick()
        except Exception:  # noqa: BLE001
            log.exception("scheduler")
        time.sleep(60)


def tick():
    if not ALLOWED_IDS:
        return
    uid = min(ALLOWED_IDS)
    chat_id = uid                      # chat privata: id chat = id utente
    now = datetime.now(TZ)
    if SCHED["settings"] is None or time.time() - SCHED["settings_at"] > 300:
        d = api("settings_get", uid)
        if not d.get("ok"):
            return
        SCHED["settings"], SCHED["state"], SCHED["settings_at"] = d["settings"], d["state"], time.time()
    s, st = SCHED["settings"], SCHED["state"]
    today = now.strftime("%Y-%m-%d")
    minute = now.hour * 60 + now.minute

    def mark(key, val):
        st[key] = val
        api("settings_set", uid, set={f"sent.{key}": val})

    if s["memories"] == "1" and minute >= _hm(s["memories_at"]) and st.get("memories") != today:
        mark("memories", today)
        memories_message(chat_id, uid, quiet=True)

    if s.get("question") == "1" and minute >= _hm(s["question_at"]) and st.get("question") != today:
        mark("question", today)
        question_message(chat_id, uid, quiet=True)

    dday, dtime = s["digest_at"].split(" ")
    week = now.strftime("%G-W%V")
    if (s["digest"] == "1" and now.isoweekday() == int(dday) and minute >= _hm(dtime)
            and st.get("digest") != week):
        mark("digest", week)
        digest_message(chat_id, uid, quiet=True)

    if s["nudge"] == "1" and minute >= _hm(s["nudge_at"]) and st.get("nudge") != today:
        last = st.get("nudge") or ""
        days_since_nudge = (now.date() - datetime.strptime(last, "%Y-%m-%d").date()).days if last else 999
        if days_since_nudge >= int(s["nudge_days"]):
            d = api("idle", uid)
            if d.get("ok") and d["days"] >= int(s["nudge_days"]):
                mark("nudge", today)
                # nessun contenuto del diario: si puo' mandare anche col bot bloccato
                send(chat_id, f"✍️ Sono {d['days']} giorni che non scrivi. Com'è andata oggi?\n"
                              "<i>Anche due righe, o un vocale.</i>")


def poll(offset, fails):
    """Un giro di getUpdates. Ritorna (offset, fallimenti di fila): se Telegram
    non risponde aspetta 2, 4, 8... fino a 60 secondi, invece di ritentare
    subito all'infinito."""
    ups = tg("getUpdates", offset=offset, timeout=1 if ALBUMS else POLL_T,
             allowed_updates=["message", "edited_message", "callback_query"])
    if ups is None:
        time.sleep(min(60, 2 ** min(fails + 1, 6)))
        return offset, fails + 1
    if fails:
        log.info("Telegram risponde di nuovo (dopo %d tentativi)", fails)
    for u in ups:
        offset = u["update_id"] + 1
        try:
            handle(u)
        except Exception:  # noqa: BLE001
            log.exception("handle update %s", u.get("update_id"))
            m = u.get("message") or u.get("edited_message") or {}
            if m.get("from", {}).get("id") in ALLOWED_IDS:
                send(m["chat"]["id"], "⚠️ Errore interno: non so se questo messaggio è stato elaborato. "
                                      "Controlla con /last.", reply_to=m.get("message_id"))
    flush_albums()
    return offset, 0


def main():
    global OUTBOX
    me, why = tg_call("getMe")
    if why:
        log.error("Telegram rifiuta BOT_TOKEN (%s): controllalo nel .env, poi riavvia il servizio", why)
    tg("setMyCommands", commands=[{"command": c, "description": d} for c, d in BOT_COMMANDS])
    if not ALLOWED_IDS:
        log.warning("ALLOWED_IDS vuoto: il bot ignora tutti fuorche' quanto ammesso lato server")
    else:
        log.info("ID Telegram ammessi: %s", sorted(ALLOWED_IDS))
    log.info("gate PIN: %s", ("attivo, finestra %d min" % (PIN_TTL // 60)) if PIN else "non attivo")
    log.info("trascrizione vocali: %s", ML_URL or "non configurata (ML_URL)")
    log.info("snippet-bot avviato come @%s (api: %s)", (me or {}).get("username", "?"), BOT_API_URL)
    OUTBOX = Outbox(state_dir())
    if OUTBOX.items:
        log.info("messaggi in attesa dalla volta scorsa: %d", len(OUTBOX.items))
    threading.Thread(target=OUTBOX.worker, daemon=True).start()
    threading.Thread(target=scheduler, daemon=True).start()
    offset, fails = None, 0
    while True:
        offset, fails = poll(offset, fails)


if __name__ == "__main__":
    main()
