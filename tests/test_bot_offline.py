#!/usr/bin/env python3
"""
Il bot quando qualcosa non risponde: nessuna rete, nessuna webapp, nessun
Telegram. Tutte le chiamate HTTP sono finte, quindi non serve alcun server.

  python3 tests/test_bot_offline.py
"""
import atexit
import os
import shutil
import sys
import tempfile
import time
import unittest
from json import loads as json_loads
from pathlib import Path

TMP = tempfile.mkdtemp(prefix="snippet-bot-prova-")
atexit.register(shutil.rmtree, TMP, ignore_errors=True)
os.environ.update(BOT_TOKEN="123:SEGRETO", INGEST_TOKEN="t", ALLOWED_IDS="7", SNIPPET_PIN="", SNIPPET_STATE_DIR=TMP,
                  BOT_API_URL="http://webapp/bot", INGEST_URL="http://webapp/ingest", ML_URL="http://ml", ML_TOKEN="")
sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", "bot"))
import snippet_bot as b  # noqa: E402


class Resp:
    def __init__(self, d, code=200, content=b""):
        self.d, self.status_code, self.content = d, code, content

    def json(self):
        if self.d is None:
            raise ValueError("non e' JSON")
        return self.d

    def raise_for_status(self):
        if self.status_code >= 400:
            raise OSError(self.status_code)


class Net:
    """Telegram, webapp e servizio ML finti, ognuno spegnibile."""

    def __init__(self):
        self.sent, self.ingested, self.calls = [], {}, []
        self.telegram = self.webapp = self.files = self.ml = True
        self.ingest_code = 200
        self.file_error = None
        self.api_reply = None
        self.mid = 1000

    def post(self, url, json=None, data=None, files=None, headers=None, timeout=None):
        self.calls.append(url)
        if "api.telegram.org" in url:
            if not self.telegram:
                raise OSError("rete assente " + url)
            method = url.rsplit("/", 1)[1]
            if method == "getFile":
                if self.file_error:
                    return Resp({"ok": False, "error_code": 400, "description": self.file_error})
                return Resp({"ok": True, "result": {"file_path": "f"}})
            if method == "getUpdates":
                return Resp({"ok": True, "result": []})
            if method in ("sendMessage", "editMessageText"):
                self.sent.append((json or {}).get("text", ""))
            self.mid += 1
            return Resp({"ok": True, "result": {"message_id": self.mid}})
        if url == "http://webapp/ingest":
            if not self.webapp:
                raise OSError("connessione rifiutata")
            if self.ingest_code != 200:
                return Resp({"ok": False, "error": "errore finto"} if self.ingest_code != 502 else None, self.ingest_code)
            p = json or json_loads(data["payload"])
            key = (p["chat_id"], p["message_id"])
            dup = key in self.ingested
            self.ingested.setdefault(key, (p, files))
            return Resp({"ok": True, "slug": "s", "duplicate": dup,
                         "attachments": [] if dup else [{"id": i + 1} for i in range(len(files or {}))]})
        if url == "http://webapp/bot":
            if not self.webapp:
                raise OSError("connessione rifiutata")
            return Resp(self.api_reply or {"ok": False, "error": "finto"})
        if url.startswith("http://ml"):
            if not self.ml:
                raise OSError("ml fermo")
            return Resp({"ok": True, "text": "ciao"})
        raise AssertionError(url)

    def get(self, url, timeout=None, **kw):
        if not self.telegram or not self.files:
            raise OSError("rete assente " + url)
        return Resp({}, content=b"contenuto")


def message(mid=1, text="un pensiero", **extra):
    m = {"message_id": mid, "from": {"id": 7}, "chat": {"id": 7, "type": "private"}, "date": 1700000000}
    if text is not None:
        m["text"] = text
    return m | extra


class Base(unittest.TestCase):
    def setUp(self):
        self.net = b.requests = Net()
        self.sleeps = []
        self.now = time.time()
        b.time = type("T", (), {"sleep": lambda _, s: self.sleeps.append(s), "time": lambda _: self.now})()
        b.STATE.clear()
        self.dir = Path(tempfile.mkdtemp(dir=TMP))
        b.OUTBOX = b.Outbox(self.dir)

    def tearDown(self):
        b.time = time

    def on_disk(self):
        return sorted(p.name for p in self.dir.glob("*.json"))


class Consegna(Base):
    def test_webapp_ferma(self):
        self.net.webapp = False
        b.handle({"message": message()})
        self.assertEqual(self.on_disk(), ["7_1.json"])
        self.assertIn("al sicuro", self.net.sent[-1])
        n = len(self.net.sent)
        self.now += 20
        b.OUTBOX.retry_due()
        self.assertEqual(len(self.net.sent), n, "l'avviso arriva una volta sola")
        self.net.webapp = True
        self.now += 3600
        b.OUTBOX.retry_due()
        self.assertEqual(self.net.ingested[(7, 1)][0]["text"], "un pensiero")
        self.assertEqual(self.net.ingested[(7, 1)][0]["date"], 1700000000, "conserva la data del messaggio")
        self.assertEqual(self.on_disk(), [])
        self.assertTrue(any("salvato" in t for t in self.net.sent[n:]))

    def test_errori_del_server_si_riprovano(self):
        for code in (500, 502, 401, 403, 413):
            with self.subTest(code=code):
                self.net.ingest_code = code
                b.handle({"message": message(code)})
                self.assertIn(f"7_{code}.json", self.on_disk())

    def test_rifiuto_definitivo(self):
        self.net.ingest_code = 400
        b.handle({"message": message()})
        self.assertEqual(self.on_disk(), [])
        self.assertIn("Non salvato", self.net.sent[-1])

    def test_riavvio(self):
        self.net.webapp = False
        b.handle({"message": message()})
        self.net.webapp = True
        b.OUTBOX = b.Outbox(self.dir)
        self.assertEqual(len(b.OUTBOX.items), 1)
        b.OUTBOX.retry_due()
        self.assertIn((7, 1), self.net.ingested)
        self.assertEqual(self.on_disk(), [])

    def test_permessi_dei_file(self):
        self.net.webapp = False
        b.handle({"message": message()})
        self.assertEqual((self.dir / "7_1.json").stat().st_mode & 0o777, 0o600)

    def test_pausa_crescente(self):
        self.net.webapp = False
        b.handle({"message": message()})
        waits = []
        for _ in range(10):
            it = b.OUTBOX.items["7_1"]
            waits.append(it["next"] - self.now)
            self.now = it["next"]
            b.OUTBOX.retry_due()
        self.assertEqual(waits[:3], [15, 30, 60])
        self.assertEqual(max(waits), 900)

    def test_dopo_una_settimana_il_file_resta(self):
        self.net.webapp = False
        b.handle({"message": message()})
        self.now += 8 * 86400
        b.OUTBOX.retry_due()
        self.assertEqual(self.on_disk(), [])
        self.assertTrue((self.dir / "7_1.abbandonato").exists())
        self.assertIn("una settimana", self.net.sent[-1])

    def test_errore_dopo_il_salvataggio_non_ripete(self):
        old, b.send_entry = b.send_entry, lambda *a, **k: 1 / 0
        try:
            self.net.api_reply = {"ok": True}
            b.handle({"message": message()})
        finally:
            b.send_entry = old
        self.assertEqual(self.on_disk(), [])
        self.assertEqual(len(self.net.ingested), 1)

    def test_disco_non_scrivibile(self):
        b.OUTBOX = b.Outbox(None)
        self.net.webapp = False
        b.handle({"message": message()})
        self.net.webapp = True
        self.now += 60
        b.OUTBOX.retry_due()
        self.assertIn((7, 1), self.net.ingested)

    def test_file_rovinato_non_blocca_l_avvio(self):
        (self.dir / "7_9.json").write_text("{rotto")
        self.assertEqual(b.Outbox(self.dir).items, {})
        self.assertTrue((self.dir / "7_9.json").exists())


class Allegati(Base):
    PHOTO = [{"file_id": "a", "file_unique_id": "u"}]

    def test_file_non_scaricabile_adesso(self):
        self.net.files = False
        b.handle({"message": message(text=None, caption="didascalia", photo=self.PHOTO)})
        self.assertEqual(self.net.ingested, {}, "non salva la voce senza la foto")
        self.net.files = True
        self.now += 60
        b.OUTBOX.retry_due()
        p, files = self.net.ingested[(7, 1)]
        self.assertEqual((p["text"], files["file0"][1]), ("didascalia", b"contenuto"))

    def test_file_troppo_grande(self):
        self.net.file_error = "Bad Request: file is too big"
        b.handle({"message": message(text=None, caption="didascalia", document={"file_id": "d", "file_unique_id": "u", "file_name": "film.mkv"})})
        self.assertEqual(self.net.ingested[(7, 1)][0]["text"], "didascalia")
        self.assertTrue(any("film.mkv" in t and "20 MB" in t for t in self.net.sent), "dice che l'allegato manca")

    def test_file_troppo_grande_senza_testo(self):
        self.net.file_error = "Bad Request: file is too big"
        b.handle({"message": message(text=None, video={"file_id": "d", "file_unique_id": "u"})})
        self.assertEqual((self.net.ingested, self.on_disk()), ({}, []))
        self.assertIn("20 MB", self.net.sent[-1])

    def test_tipo_sconosciuto(self):
        b.handle({"message": message(text=None, location={"latitude": 1, "longitude": 2})})
        self.assertEqual(self.net.ingested, {})
        self.assertIn("non so ancora salvarlo", self.net.sent[-1])


class Rete(Base):
    def test_telegram_irraggiungibile(self):
        self.net.telegram = False
        off, fails = 5, 0
        for _ in range(8):
            off, fails = b.poll(off, fails)
        self.assertEqual(self.sleeps, [2, 4, 8, 16, 32, 60, 60, 60])
        self.assertEqual(off, 5)
        self.net.telegram = True
        self.assertEqual(b.poll(off, fails), (5, 0))

    def test_il_token_non_finisce_nei_log(self):
        self.net.telegram = False
        with self.assertLogs(b.log, "WARNING") as cm:
            b.tg("getMe")
            b.download("x")
        self.assertNotIn("SEGRETO", " ".join(cm.output))

    def test_un_errore_interno_si_dice(self):
        old, b.handle = b.handle, lambda u: 1 / 0
        orig_tg, b.tg = b.tg, lambda m, **p: [{"update_id": 9, "message": message()}] if m == "getUpdates" else orig_tg(m, **p)
        try:
            self.assertEqual(b.poll(None, 0), (10, 0))
        finally:
            b.handle, b.tg = old, orig_tg
        self.assertIn("Errore interno", self.net.sent[-1])

    def test_modifica_con_webapp_ferma(self):
        b.STATE[7] = {"await": "edit", "ref": "s"}
        self.net.webapp = False
        b.handle({"message": message(text="testo nuovo")})
        self.assertEqual(b.STATE[7]["retry"]["text"], "testo nuovo")
        seen = []
        old, b.api = b.api, lambda cmd, uid, **k: seen.append((cmd, k)) or {"ok": False, "error": "x"}
        try:
            b.handle({"callback_query": {"id": "c", "from": {"id": 7}, "data": "retry", "message": {"message_id": 3, "chat": {"id": 7}}}})
        finally:
            b.api = old
        self.assertEqual(seen[0], ("update", {"ref": "s", "raw": "testo nuovo"}))

    def test_trascrizione_ferma_non_segna_errore(self):
        self.net.ml = False
        seen = []
        old, b.api = b.api, lambda cmd, uid, **k: seen.append(cmd) or {"ok": True}
        try:
            b.transcribe_job(7, 7, "s", 1, b"x")
        finally:
            b.api = old
        self.assertNotIn("transcript", seen)
        self.assertTrue(any("stanotte" in t for t in self.net.sent))


if __name__ == "__main__":
    unittest.main(verbosity=1)
