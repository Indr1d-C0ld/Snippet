#!/usr/bin/env python3
"""
Prove via HTTP su un'istanza temporanea (php -S, database nuovo in una
cartella temporanea): moduli, sessioni scadute, allegati, API locali.

  python3 tests/test_http.py            PHP=/percorso/php per usarne un altro
"""
import base64
import contextlib
import hashlib
import html
import http.client
import http.cookiejar
import http.server
import json
import os
import re
import shutil
import socket
import sqlite3
import subprocess
import sys
import tempfile
import threading
import time
import unittest
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
PHP = os.environ.get("PHP", "php")
TMP = Path(tempfile.mkdtemp(prefix="snippet-http-"))
TOKEN = "gettone-di-prova"
PASSWORD = "password-di-prova"
with socket.socket() as s:
    s.bind(("127.0.0.1", 0))
    PORT = s.getsockname()[1]
BASE = f"http://127.0.0.1:{PORT}/"


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a):
        return None


class Browser:
    def __init__(self, jar=None):
        self.jar = jar if jar is not None else http.cookiejar.CookieJar()
        self.op = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.jar), NoRedirect())

    def __call__(self, path, data=None, headers=None, method=None):
        if isinstance(data, dict):
            data = urllib.parse.urlencode(data).encode()
        req = urllib.request.Request(BASE + path, data=data, headers=headers or {}, method=method)
        try:
            r = self.op.open(req, timeout=30)
        except urllib.error.HTTPError as e:
            r = e
        body = r.read()
        self.headers, self.raw = r.headers, body
        text = body.decode("utf-8", "replace")
        if re.search(r"<b>(Warning|Notice|Deprecated|Fatal error|Parse error)</b>|^PHP (Warning|Fatal)", text, re.M):
            raise AssertionError(f"errore PHP in {path}: {text[:600]}")
        return r.status, text

    def csrf(self, page="compose.php"):
        return re.search(r'name="csrf" value="(\w+)"', self(page)[1]).group(1)

    def login(self, remember=False):
        t = self.csrf("login.php")
        d = {"csrf": t, "username": "admin", "password": PASSWORD, "password2": PASSWORD}
        if remember:
            d["remember"] = "1"
        st, body = self("login.php", d)
        assert st == 302, body
        return self

    def drop(self, name):
        for c in list(self.jar):
            if c.name == name:
                self.jar.clear(c.domain, c.path, c.name)

    def save(self, text, **kw):
        return json.loads(self("compose.php", {"csrf": self.csrf(), "ajax": "1", "body": text, **kw})[1])


def db(sql, *args):
    with contextlib.closing(sqlite3.connect(TMP / "t.db", timeout=20, isolation_level=None)) as c:
        return c.execute(sql, args).fetchall()


def ingest(payload, files=None):
    hdr = {"Authorization": "Bearer " + TOKEN}
    if files is None:
        data = json.dumps(payload).encode()
        hdr["Content-Type"] = "application/json"
    else:
        b = "confine1234"
        data = f'--{b}\r\nContent-Disposition: form-data; name="payload"\r\n\r\n{json.dumps(payload)}\r\n'.encode()
        for i, (name, content) in enumerate(files):
            data += (f'--{b}\r\nContent-Disposition: form-data; name="file{i}"; filename="{name}"\r\n'
                     "Content-Type: application/octet-stream\r\n\r\n").encode() + content + b"\r\n"
        data += f"--{b}--\r\n".encode()
        hdr["Content-Type"] = "multipart/form-data; boundary=" + b
    st, body = Browser()("api/ingest.php", data, hdr)
    return st, json.loads(body)


def bot(cmd, **kw):
    return json.loads(Browser()("api/bot.php", json.dumps({"cmd": cmd, "from_id": 7, **kw}).encode(),
                                {"Authorization": "Bearer " + TOKEN, "Content-Type": "application/json"})[1])


class FintoML(http.server.BaseHTTPRequestHandler):
    """Servizio ML finto: trascrive sempre la stessa frase, non calcola vettori."""
    calls = []
    answer = (200, {"ok": True, "text": "Comprare il pane di segale"})

    def log_message(self, *a):
        pass

    def do_POST(self):
        body = self.rfile.read(int(self.headers["Content-Length"]))
        code, d = 503, {"ok": False, "error": "spento"}
        if self.path == "/transcribe":
            FintoML.calls.append(body)
            code, d = self.answer
        d = json.dumps(d).encode()
        self.send_response(code)
        self.send_header("Content-Length", str(len(d)))
        self.end_headers()
        self.wfile.write(d)


def upload(page, fields, files):
    """Modulo con allegati: files = [(campo, nome, tipo dichiarato, contenuto), ...]"""
    b = "confine5678"
    data = b"".join(f'--{b}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'.encode()
                    for k, v in {"csrf": WEB.csrf(), "ajax": "1", **fields}.items())
    for field, name, mime, content in files:
        data += (f'--{b}\r\nContent-Disposition: form-data; name="{field}[]"; filename="{name}"\r\n'
                 f"Content-Type: {mime}\r\n\r\n").encode() + content + b"\r\n"
    st, body = WEB(page, data + f"--{b}--\r\n".encode(), {"Content-Type": "multipart/form-data; boundary=" + b})
    return st, json.loads(body)


PNG = bytes.fromhex("89504e470d0a1a0a0000000d49484452000000010000000108060000001f15c489"
                    "0000000d49444154789c6360000002000001e221bc330000000049454e44ae426082")
WEBM = bytes.fromhex("1a45dfa39f4286810142f7810142f2810442f381084282847765626d4287810442858102") + b"\0" * 200


def setUpModule():
    global SERVER, WEB, ML
    ML = http.server.ThreadingHTTPServer(("127.0.0.1", 0), FintoML)
    threading.Thread(target=ML.serve_forever, daemon=True).start()
    (TMP / "att").mkdir()
    (TMP / "log").mkdir()
    (TMP / "sess").mkdir()
    (TMP / "config.php").write_text(f"""<?php return ['db_path' => '{TMP}/t.db', 'attachments_dir' => '{TMP}/att',
      'log_dir' => '{TMP}/log', 'ingest_token' => '{TOKEN}', 'ingest_allow_ip' => ['127.0.0.1'],
      'ingest_bootstrap_from' => [7], 'timezone' => 'Europe/Rome', 'site_name' => 'prova', 'ml_url' => 'http://127.0.0.1:{ML.server_port}',
      'link_fetch' => false, 'session_name' => 'SNIPPETSESS', 'session_cookie_path' => '/'];""")
    SERVER = subprocess.Popen(
        [PHP, "-d", "display_errors=1", "-d", "upload_max_filesize=1M", "-d", "post_max_size=3M", "-d", f"session.save_path={TMP}/sess", "-S", f"127.0.0.1:{PORT}", "-t", str(ROOT / "webapp")],
        env={**os.environ, "SNIPPET_CONFIG": str(TMP / "config.php"), "PHP_CLI_SERVER_WORKERS": "4"},
        stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True)
    for _ in range(100):
        try:
            socket.create_connection(("127.0.0.1", PORT), 0.2).close()
            break
        except OSError:
            time.sleep(0.1)
    WEB = Browser().login()


def tearDownModule():
    import signal
    os.killpg(SERVER.pid, signal.SIGTERM)
    SERVER.wait(10)
    ML.shutdown()
    ML.server_close()
    shutil.rmtree(TMP)


class Scrittura(unittest.TestCase):
    def test_salva_una_volta_sola(self):
        a = WEB.save("Pensiero in galleria", client_id="a" * 32)
        b = WEB.save("Pensiero in galleria", client_id="a" * 32)
        self.assertTrue(a["ok"] and b["ok"])
        self.assertEqual(a["url"], b["url"])

    def test_data_di_una_bozza_offline(self):
        j = WEB.save("Scritta ieri offline", written_at=str(int((time.time() - 86400) * 1000)))
        slug = j["url"].split("e=")[1]
        self.assertEqual(db("SELECT date(created_at) = date('now', '-1 day') FROM entries WHERE slug = ?", slug), [(1,)])
        j = WEB.save("Orologio sballato", written_at=str(int((time.time() + 9e6) * 1000)))
        slug = j["url"].split("e=")[1]
        self.assertEqual(db("SELECT date(created_at) >= date('now', '-1 day') AND created_at <= datetime('now') FROM entries WHERE slug = ?", slug), [(1,)])

    def test_token_scaduto(self):
        st, body = WEB("compose.php", {"csrf": "vecchio", "ajax": "1", "body": "testo"})
        j = json.loads(body)
        self.assertEqual((st, j["ok"], j["csrf"]), (403, False, WEB.csrf()))
        st, body = WEB("compose.php", {"csrf": "vecchio", "body": "testo <lungo> da non perdere", "title": "il titolo"})
        self.assertEqual(st, 403)
        self.assertIn("testo &lt;lungo&gt; da non perdere</textarea>", body)
        self.assertIn('value="il titolo"', body)

    def test_accesso_scaduto(self):
        out = Browser()
        st, body = out("compose.php", {"csrf": "x", "body": "testo <lungo>", "title": "titolo"})
        self.assertEqual(st, 401)
        self.assertIn("titolo\n\ntesto &lt;lungo&gt;</textarea>", body)
        st, body = out("compose.php", {"csrf": "x", "ajax": "1", "body": "testo"})
        self.assertEqual((st, json.loads(body)["login"]), (401, True))
        self.assertEqual(out("compose.php")[0], 302)

    def test_stato_della_sessione(self):
        self.assertEqual(json.loads(WEB("session.php")[1]), {"ok": True, "csrf": WEB.csrf()})
        self.assertEqual(json.loads(Browser()("session.php")[1]), {"ok": False, "login": True})

    def test_titolo_troppo_lungo(self):
        self.assertIn("Titolo troppo lungo", WEB.save("testo", title="x" * 201)["error"])


class Modifica(unittest.TestCase):
    def setUp(self):
        self.slug = WEB.save("Versione uno")["url"].split("e=")[1]
        self.page = "edit.php?e=" + self.slug

    def form(self):
        b = WEB(self.page)[1]
        return {k: re.search(rf'name="{k}" value="(\w+)"', b).group(1) for k in ("csrf", "base")}

    def test_modificata_altrove(self):
        f = self.form()
        bot("update", ref=self.slug, raw="Versione dal bot")
        st, body = WEB(self.page, {**f, "ajax": "1", "raw": "Versione dal web"})
        j = json.loads(body)
        self.assertEqual((st, j["current"]), (409, "Versione dal bot"))
        st, body = WEB(self.page, {**f, "raw": "Versione dal web"})
        self.assertEqual(st, 409)
        self.assertIn("Versione dal web</textarea>", body)
        j = json.loads(WEB(self.page, {**f, "base": j["base"], "ajax": "1", "raw": "Versione dal web"})[1])
        self.assertTrue(j["ok"])
        hist = WEB("history.php?e=" + self.slug)[1]
        self.assertIn("dal bot", re.sub("<[^>]+>", "", hist))

    def test_ritorni_a_capo_del_browser(self):
        f = self.form()
        WEB(self.page, {**f, "raw": "Riga uno\r\nriga due"})
        self.assertEqual(db("SELECT raw FROM entries WHERE slug = ?", self.slug), [("Riga uno\nriga due",)])
        n = db("SELECT COUNT(*) FROM entry_revisions")
        WEB(self.page, {**self.form(), "raw": "Riga uno\r\nriga due"})
        self.assertEqual(db("SELECT COUNT(*) FROM entry_revisions"), n)

    def test_cronologia_e_ripristino(self):
        WEB(self.page, {**self.form(), "raw": "Versione due"})
        page = "history.php?e=" + self.slug
        rid = re.search(r'value="restore">\s*<input type="hidden" name="id" value="(\d+)"', WEB(page)[1]).group(1)
        self.assertEqual(WEB(page, {"csrf": "no", "action": "restore", "id": rid})[0], 302)
        self.assertEqual(db("SELECT raw FROM entries WHERE slug = ?", self.slug), [("Versione due",)])
        WEB(page, {"csrf": WEB.csrf(), "action": "restore", "id": rid})
        self.assertEqual(db("SELECT raw FROM entries WHERE slug = ?", self.slug), [("Versione uno",)])
        self.assertEqual(Browser()(page)[0], 302, "serve l'accesso")

    def test_cestino(self):
        eid = db("SELECT id FROM entries WHERE slug = ?", self.slug)[0][0]
        WEB("entry.php?e=" + self.slug, {"csrf": WEB.csrf(), "action": "delete"})
        self.assertEqual(db("SELECT COUNT(*) FROM entries WHERE id = ?", eid), [(0,)])
        self.assertEqual(WEB("entry.php?e=" + self.slug)[0], 404)
        self.assertIn("Versione uno", WEB("trash.php")[1])
        tid = db("SELECT id FROM trash WHERE entry_id = ?", eid)[0][0]
        self.assertIn(tid, [x["id"] for x in bot("trash")["items"]])
        st, _ = WEB("trash.php", {"csrf": WEB.csrf(), "action": "restore", "id": tid})
        self.assertEqual((st, WEB("entry.php?e=" + self.slug)[0]), (302, 200))
        t = bot("delete", ref=self.slug)
        self.assertEqual(bot("trash_restore", id=t["trash_id"])["entry"]["slug"], self.slug)
        t = bot("delete", ref=self.slug)
        WEB("trash.php", {"csrf": WEB.csrf(), "action": "purge", "id": t["trash_id"]})
        self.assertFalse(bot("trash_restore", id=t["trash_id"])["ok"])


class Ricordami(unittest.TestCase):
    def test_due_richieste_insieme(self):
        w = Browser().login(remember=True)
        old = next(c.value for c in w.jar if c.name == "SNIPPETREM")
        res = []

        def go():
            # come un telefono che riapre piu' schede: stesso cookie, nessuna sessione
            c = http.client.HTTPConnection("127.0.0.1", PORT, timeout=30)
            c.request("GET", "/session.php", headers={"Cookie": "SNIPPETREM=" + old})
            res.append(json.loads(c.getresponse().read())["ok"])
        th = [threading.Thread(target=go) for _ in range(6)]
        [t.start() for t in th]
        [t.join() for t in th]
        self.assertEqual(res, [True] * 6)

        # lo stesso cookie vecchio, fuori dalla finestra di tolleranza, e' un furto
        db("UPDATE auth_tokens SET rotated_at = datetime('now', '-1 hour')")
        go()
        self.assertFalse(res[-1])
        self.assertEqual(db("SELECT COUNT(*) FROM auth_tokens WHERE selector = ?", old.split(":")[0]), [(0,)])


class Allegati(unittest.TestCase):
    def files(self, slug):
        return db("SELECT a.kind, a.mime, a.orig_name, a.transcript_status, a.path FROM attachments a "
                  "JOIN entries e ON e.id = a.entry_id WHERE e.slug = ? ORDER BY a.id", slug)

    def test_tipo_dal_contenuto(self):
        st, j = upload("compose.php", {"body": "tipi", "client_id": "tipi-0001"}, [
            ("files", "a.png", "image/png", PNG),
            ("files", "finta.png", "image/png", b"<html><script>alert(1)</script></html>"),
            ("files", "b.svg", "image/png", b'<svg xmlns="http://www.w3.org/2000/svg"></svg>'),
            ("voice", "../../vocale.webm", "audio/webm", WEBM)])
        self.assertEqual((st, j["ok"]), (200, True), j)
        rows = self.files(j["slug"])
        self.assertEqual([r[0] for r in rows], ["photo", "document", "document", "voice"], rows)
        self.assertEqual((rows[3][1], rows[3][3]), ("audio/webm", "pending"))
        self.assertNotIn("/", rows[3][2])
        for r in rows:
            self.assertTrue((TMP / "att" / r[4]).is_file())
        ids = [x[0] for x in db("SELECT id FROM attachments WHERE orig_name IN ('finta.png', 'b.svg')")]
        for i in ids:
            WEB(f"attachment.php?id={i}")
            self.assertEqual((WEB.headers["Content-Type"], WEB.headers["Content-Disposition"].split(";")[0]),
                             ("application/octet-stream", "attachment"))

    def test_stesso_invio_due_volte(self):
        f = [("files", "a.png", "image/png", PNG)]
        a = upload("compose.php", {"body": "una volta", "client_id": "doppio-0001"}, f)[1]
        b = upload("compose.php", {"body": "una volta", "client_id": "doppio-0001"}, f)[1]
        c = upload("compose.php", {"body": "una volta", "client_id": "doppio-0001"}, f + [("files", "n.txt", "text/plain", b"x")])[1]
        self.assertEqual(a["slug"], b["slug"])
        self.assertEqual(len(self.files(a["slug"])), 1)
        self.assertNotEqual(a["slug"], c["slug"], "allegati diversi: e' un'altra voce, non si perdono")

    def test_troppo_grandi(self):
        n = db("SELECT COUNT(*) FROM entries")
        st, j = upload("compose.php", {"body": "grande"}, [("files", "g.bin", "x/y", b"\1" * 1_200_000)])
        self.assertEqual((st, j["ok"]), (422, False))
        self.assertIn("1 MB per file", j["error"])
        # oltre post_max_size PHP scarta tutto: non va scambiato per una pagina scaduta
        try:
            st, j = upload("compose.php", {"body": "enorme"}, [("files", f"{i}.bin", "x/y", b"\1" * 900_000) for i in range(4)])
            self.assertEqual((st, j["ok"]), (422, False))
            self.assertIn("troppo grandi", j["error"])
        except (AssertionError, ValueError) as e:       # display_errors aggiunge l'avviso di PHP
            self.assertIn("exceeds the limit", str(e) + WEB.raw.decode())
        self.assertEqual(db("SELECT COUNT(*) FROM entries"), n, "niente voce senza i suoi allegati")

    def test_vocale_trascritto(self):
        FintoML.calls.clear()
        j = upload("compose.php", {"body": "", "title": "Spesa"}, [("voice", "v.webm", "audio/webm", WEBM)])[1]
        page = "entry.php?e=" + j["slug"]
        self.assertNotIn("(allegato senza testo)", re.sub(r"(?s)<title>.*?</title>|<h1>.*?</h1>", "", WEB(page)[1]))
        FintoML.answer = (503, {"ok": False, "error": "spento"})
        do = lambda: json.loads(WEB(page, {"csrf": WEB.csrf(), "action": "transcribe"})[1])   # noqa: E731
        self.assertEqual((do()["retry"], self.files(j["slug"])[0][3]), (1, "pending"), "servizio spento: si riprova")
        FintoML.answer = (200, {"ok": True, "text": "Comprare il pane di segale"})
        self.assertEqual(do()["done"], 1)
        self.assertEqual(do(), {"ok": True, "done": 0, "error": 0, "busy": 0, "retry": 0})
        self.assertEqual(FintoML.calls, [WEBM, WEBM])
        self.assertEqual(db("SELECT title, body FROM entries WHERE slug = ?", j["slug"]), [("Spesa", "Comprare il pane di segale")])

    def test_aggiungi_ed_elimina(self):
        j = WEB.save("voce con allegati dopo")
        page = "entry.php?e=" + j["slug"]
        for _ in range(2):       # la seconda e' lo stesso invio ripetuto
            st, a = upload(page, {"action": "attach"}, [("files", "a.png", "image/png", PNG)])
            self.assertEqual((st, a), (200, {"ok": True}))
        (kind, _, _, _, path), = self.files(j["slug"])
        self.assertEqual(kind, "photo")
        aid = db("SELECT id FROM attachments WHERE path = ?", path)[0][0]
        other = WEB.save("un'altra voce")["slug"]
        WEB("entry.php?e=" + other, {"csrf": WEB.csrf(), "action": "detach", "id": aid})
        self.assertEqual(len(self.files(j["slug"])), 1, "solo dalla sua voce")
        WEB(page, {"csrf": WEB.csrf(), "action": "detach", "id": aid})
        self.assertEqual((self.files(j["slug"]), (TMP / "att" / path).exists()), ([], False))

    def test_condivisione(self):
        m = json.loads(WEB("manifest.php")[1])["share_target"]
        self.assertEqual((m["action"], m["method"], m["params"]["files"][0]["name"]), ("share.php", "POST", "files"))
        n = db("SELECT COUNT(*) FROM entries")
        st, body = WEB("share.php", {"title": "T", "text": "<b>ciao</b>", "url": ""})
        self.assertEqual((st, db("SELECT COUNT(*) FROM entries")), (200, n), "non salva da solo")
        self.assertIn("&lt;b&gt;ciao", body)


class Ingest(unittest.TestCase):
    mid = 5000

    def payload(self, text="", files=()):
        Ingest.mid += 1
        return {"text": text, "from_id": 7, "chat_id": 7, "message_id": Ingest.mid, "date": 1760000000,
                "attachments": [{"kind": "document", "orig_name": n} for n in files]}

    def test_allegato_e_voce_insieme(self):
        p = self.payload("con foto", ["a.txt"])
        n = db("SELECT COUNT(*) FROM entries")
        os.chmod(TMP / "att", 0o500)
        try:
            if os.access(TMP / "att", os.W_OK):
                self.skipTest("root ignora i permessi")
            # errore di scrittura: niente voce senza il suo allegato
            st, j = self.raw_ingest(p, [("a.txt", b"ciao")])
            self.assertEqual((st, db("SELECT COUNT(*) FROM entries")), (500, n))
        finally:
            os.chmod(TMP / "att", 0o700)
        st, j = ingest(p, [("a.txt", b"ciao")])
        self.assertEqual((st, j["ok"], len(j["attachments"])), (200, True, 1))
        st, again = ingest(p, [("a.txt", b"ciao")])
        self.assertTrue(again["duplicate"])
        bot("delete", ref=j["slug"])
        self.assertEqual(db("SELECT COUNT(*) FROM ingest_log WHERE tg_message_id = ? AND raw_json IS NOT NULL", p["message_id"]),
                         [(0,)], "eliminata la voce, il testo sparisce anche dal log dei tentativi")

    def piece(self, group, text="", name="foto.png", **kw):
        p = self.payload(text, [name] if name else []) | {"media_group_id": group, "file_uid": f"u{Ingest.mid}"} | kw
        return p, [(name, PNG + name.encode())] if name else None

    def entry(self, slug):
        raw, eid = db("SELECT raw, id FROM entries WHERE slug = ?", slug)[0]
        return raw, db("SELECT COUNT(*) FROM attachments WHERE entry_id = ?", eid)[0][0]

    def edit(self, p, text, **kw):
        return bot("tg_edit", chat_id=7, message_id=p["message_id"], text=text, **kw)

    def test_album_in_una_voce(self):
        a, b, c = self.piece("g1", name="1.png"), self.piece("g1", "In cima", "2.png"), self.piece("g1", "e al lago", "3.png")
        slugs = {ingest(*x)[1]["slug"] for x in (a, b, c)}
        self.assertEqual(len(slugs), 1)
        slug = slugs.pop()
        self.assertEqual(self.entry(slug), ("In cima\n\ne al lago", 3))
        self.assertTrue(ingest(*b)[1]["duplicate"], "lo stesso pezzo due volte")
        self.assertEqual(self.entry(slug)[1], 3)
        self.assertNotEqual(ingest(*self.piece("g2"))[1]["slug"], slug)
        for x in (a, b, c):
            self.assertEqual(bot("by_tg", chat_id=7, message_id=x[0]["message_id"])["slug"], slug)
        # ogni didascalia si modifica per conto suo
        self.assertEqual(self.edit(b[0], "In vetta")["text"], "aggiornata")
        self.assertEqual(self.edit(a[0], "Partenza")["text"], "aggiornata")
        self.assertEqual(self.entry(slug)[0], "Partenza\n\nIn vetta\n\ne al lago")

    def test_modifica_solo_il_suo_pezzo(self):
        p = self.payload("Andato a coresa :: poi doccia")
        slug = ingest(p)[1]["slug"]
        reply = {"chat_id": 7, "message_id": p["message_id"] + 90000}
        bot("append", ref=slug, text="e cena", **reply)
        bot("tag_add", ref=slug, name="sport")
        self.assertEqual(self.edit(p, "Andato a corsa :: poi doccia")["text"], "aggiornata")
        self.assertEqual(self.edit(p, "Andato a corsa :: poi doccia")["text"], "uguale")
        self.assertEqual(self.edit(reply, "e cena fuori")["text"], "aggiornata")
        raw = self.entry(slug)[0]
        self.assertTrue(raw.startswith("Andato a corsa :: poi doccia\n") and "\ne cena fuori\n" in raw and raw.endswith("#sport"), raw)
        self.assertEqual(db("SELECT title FROM entries WHERE slug = ?", slug), [("Andato a corsa",)])
        self.assertIn("modifica su Telegram", WEB("history.php?e=" + slug)[1])
        self.assertEqual(db("SELECT COUNT(*) FROM ingest_log WHERE raw_json LIKE '%coresa%'"), [(0,)])

    def test_modifica_in_conflitto(self):
        p = self.payload("prima stesura")
        slug = ingest(p)[1]["slug"]
        bot("update", ref=slug, raw="riscritta nel web")
        self.assertEqual(self.edit(p, "seconda stesura")["text"], "conflitto")
        self.assertEqual(self.entry(slug)[0], "riscritta nel web")
        self.assertEqual(self.edit(p, "seconda stesura", force=1)["text"], "aggiornata")
        self.assertEqual(self.entry(slug)[0], "seconda stesura")

    def test_modifica_e_cestino(self):
        p = self.payload("da buttare")
        slug = ingest(p)[1]["slug"]
        tid = bot("delete", ref=slug)["trash_id"]
        self.assertEqual(self.edit(p, "altro")["why"], "cestino")
        bot("trash_restore", id=tid)
        self.assertEqual(self.edit(p, "altro")["text"], "aggiornata")
        self.assertEqual(bot("tg_edit", chat_id=7, message_id=1, text="x")["why"], "ignoto")

    def test_didascalia_tolta_e_file_sostituito(self):
        p, f = self.piece("", "didascalia")
        slug = ingest(p, f)[1]["slug"]
        self.assertFalse(self.edit(p, "", file_uid=p["file_uid"])["new_file"])
        self.assertEqual(self.entry(slug), ("(allegato senza testo)", 1))
        self.assertTrue(self.edit(p, "", file_uid="nuovo")["new_file"])
        for dup in (None, True):
            j = ingest(p | {"text": "", "edit": True, "file_uid": "nuovo"}, [("b.png", PNG)])[1]
            self.assertEqual((j["slug"], j.get("duplicate")), (slug, dup))
        self.assertEqual(self.entry(slug)[1], 2, "il vecchio resta")
        self.assertFalse(self.edit(p, "", file_uid="nuovo")["new_file"])

    def raw_ingest(self, p, files):
        try:
            return ingest(p, files)
        except (AssertionError, ValueError):      # display_errors aggiunge l'avviso di PHP
            return 500, None

    def test_intervalli_di_un_allegato(self):
        data = bytes(range(256)) * 40
        _, j = ingest(self.payload("audio", ["a.bin"]), [("a.bin", data)])
        url = f"attachment.php?id={j['attachments'][0]['id']}"
        for rng, want, cr in [("bytes=0-1", data[:2], "0-1"), ("bytes=100-", data[100:], f"100-{len(data) - 1}"),
                              ("bytes=-10", data[-10:], f"{len(data) - 10}-{len(data) - 1}"),
                              ("bytes=5-999999", data[5:], f"5-{len(data) - 1}")]:
            st, _ = WEB(url, headers={"Range": rng})
            self.assertEqual((st, WEB.raw == want, WEB.headers["Content-Range"], WEB.headers["Content-Length"]),
                             (206, True, f"bytes {cr}/{len(data)}", str(len(want))), rng)
        for rng in ("bytes=999999-", "bytes=9-3", "bytes=-0"):
            self.assertEqual(WEB(url, headers={"Range": rng})[0], 416, rng)
        for hdr in ({}, {"Range": "bytes=0-1,4-5"}, {"Range": "righe=1-2"}, {"Range": "bytes=0-1", "If-Range": '"altro"'}):
            self.assertEqual((WEB(url, headers=hdr)[0], WEB.raw == data), (200, True), hdr)
        self.assertEqual((WEB(url, method="HEAD")[0], WEB.headers["Content-Length"], WEB.raw), (200, str(len(data)), b""))
        self.assertEqual(Browser()(url)[0], 302)


def b64u(b):
    return base64.urlsafe_b64encode(b).decode().rstrip("=")


class Telefono:
    """Dispositivo con una passkey: la chiave e le firme le fa il comando openssl."""

    def __init__(self):
        self.key = TMP / f"chiave-{os.urandom(4).hex()}.pem"
        self.id = os.urandom(16)
        subprocess.run(["openssl", "ecparam", "-name", "prime256v1", "-genkey", "-noout", "-out", self.key], check=True, capture_output=True)

    def _ssl(self, *a, data=b""):
        return subprocess.run(["openssl", *a], input=data, check=True, capture_output=True).stdout

    def answer(self, kind, challenge):
        c = json.dumps({"type": "webauthn." + kind, "challenge": challenge, "origin": BASE.rstrip("/"), "crossOrigin": False}).encode()
        a = hashlib.sha256(b"127.0.0.1").digest() + bytes([0x45 if kind == "create" else 0x05]) + bytes(4)
        if kind == "create":
            a += bytes(16) + len(self.id).to_bytes(2, "big") + self.id
            extra = {"key": b64u(self._ssl("ec", "-in", self.key, "-pubout", "-outform", "DER"))}
        else:
            extra = {"sig": b64u(self._ssl("dgst", "-sha256", "-sign", self.key, data=a + hashlib.sha256(c).digest()))}
        return {"id": b64u(self.id), "client": b64u(c), "auth": b64u(a), **extra}

    def use(self, w, what, page, **kw):
        t = w.csrf(page)
        o = json.loads(w("passkey.php", {"csrf": t, "action": "options", "for": what})[1])
        if not o["ok"]:
            return o
        p = self.answer("create" if what == "register" else "get", o["options"]["challenge"])
        return json.loads(w("passkey.php", {"csrf": t, "action": what, **p, **kw})[1])


class Accesso(unittest.TestCase):
    def tearDown(self):
        db("DELETE FROM login_throttle")
        db("DELETE FROM passkeys")
        db("DELETE FROM recovery_codes")
        db("DELETE FROM kv WHERE key = 'access.two_step'")

    def act(self, w, action, **kw):
        st, body = w("security.php", {"csrf": w.csrf("security.php"), "action": action, **kw})
        return body if st == 200 else w("security.php")[1]

    def ok(self, w):
        return json.loads(w("session.php")[1])["ok"]

    def password(self, w, pw=PASSWORD):
        return w("login.php", {"csrf": w.csrf("login.php"), "next": "stats.php", "username": "admin", "password": pw})

    def test_passkey(self):
        w, tel = Browser().login(), Telefono()
        self.assertTrue(tel.use(w, "register", "security.php", name="Telefono di prova")["ok"])
        self.assertIn("Telefono di prova", w("security.php")[1])
        n = Browser()
        self.assertIn('data-passkey="login"', n("login.php")[1])
        r = tel.use(n, "login", "login.php", next="https://altro.it/diary.php", remember="1")
        self.assertEqual((r["ok"], r["next"], self.ok(n)), (True, "diary.php", True))
        self.assertIn("SNIPPETREM", [c.name for c in n.jar])
        altro = Browser()
        self.assertFalse(Telefono().use(altro, "login", "login.php")["ok"])
        self.assertFalse(self.ok(altro))
        self.assertIn("Fallito", w("security.php")[1])

    def test_passkey_richiede_token_e_accesso(self):
        self.assertEqual(Browser()("passkey.php", {"action": "options", "for": "login"})[0], 403)
        self.assertEqual(Browser()("passkey.php")[0], 405)
        n = Browser()
        self.assertEqual(n("passkey.php", {"csrf": n.csrf("login.php"), "action": "options", "for": "register"})[0], 401)

    def test_doppio_passo(self):
        w, tel = Browser().login(), Telefono()
        self.assertIn("Prima servono", self.act(w, "two_step", on="1"))
        tel.use(w, "register", "security.php")
        codes = re.findall(r"<code>([\w-]{19})</code>", self.act(w, "codes"))
        self.assertEqual(len(codes), 10)
        self.assertNotIn(codes[0], w("security.php")[1])
        self.assertIn("acceso", self.act(w, "two_step", on="1"))

        n = Browser()
        self.password(n)
        self.assertFalse(self.ok(n), "la sola password non basta")
        self.assertEqual(n("diary.php")[0], 302)
        st, body = n("login.php", {"csrf": n.csrf("login.php"), "code": "aaaa-aaaa-aaaa-aaaa"})
        self.assertIn("Codice non valido", body)
        self.assertEqual(n("login.php", {"csrf": n.csrf("login.php"), "code": codes[0]})[0], 302)
        self.assertTrue(self.ok(n))

        n = Browser()
        self.assertIn("ricomincia", n("login.php", {"csrf": n.csrf("login.php"), "code": codes[1]})[1], "un codice senza password non vale")
        self.password(n)
        n("login.php", {"csrf": n.csrf("login.php"), "code": codes[0]})
        self.assertFalse(self.ok(n), "codice già usato")
        self.assertTrue(tel.use(n, "login", "login.php")["ok"])
        self.assertTrue(self.ok(n))

    def test_serve_una_conferma_recente(self):
        w = Browser().login(remember=True)
        w.drop("SNIPPETSESS")            # rientra con "Ricordami"
        self.assertTrue(self.ok(w))
        self.assertIn("Conferma chi sei", w("security.php")[1])
        self.assertIn("conferma chi sei e riprova", self.act(w, "codes"))
        t = w.csrf("security.php")
        self.assertEqual(w("passkey.php", {"csrf": t, "action": "options", "for": "register"})[0], 403)
        self.assertIn("Password errata", self.act(w, "confirm", current="sbagliata"))
        self.assertNotIn("Conferma chi sei", self.act(w, "confirm", current=PASSWORD))
        self.assertIn("<code>", self.act(w, "codes"))

    def test_disconnettere(self):
        a, b, c = Browser().login(), Browser().login(), Browser().login(remember=True)
        sel = next(x.value for x in c.jar if x.name == "SNIPPETREM").split("%3A")[0]
        rid = db("SELECT id FROM auth_tokens WHERE selector = ?", sel)[0][0]
        self.act(a, "revoke", id=rid)
        self.assertEqual([self.ok(x) for x in (a, b, c)], [True, True, False])
        self.act(a, "revoke_others")
        self.assertEqual([self.ok(x) for x in (a, b)], [True, False])
        global WEB
        WEB = Browser().login()

    def test_cambio_password(self):
        a = Browser().login(remember=True)
        self.assertIn("Password attuale errata", self.act(a, "password", current="no", new="nuova-password", new2="nuova-password"))
        self.assertIn("Password aggiornata", self.act(a, "password", current=PASSWORD, new="nuova-password", new2="nuova-password"))
        self.assertTrue(self.ok(a))
        a.drop("SNIPPETSESS")
        self.assertTrue(self.ok(a), "questo dispositivo resta ricordato")
        self.assertEqual(self.password(Browser())[0], 200)
        env = {**os.environ, "SNIPPET_CONFIG": str(TMP / "config.php")}
        r = subprocess.run([PHP, str(ROOT / "bin/snippet_access.php"), "--new-password"], input=f"{PASSWORD}\n{PASSWORD}\n", text=True, env=env, capture_output=True)
        self.assertEqual(r.returncode, 0, r.stderr)
        self.assertFalse(self.ok(a), "dal server si chiudono tutte le sessioni")
        global WEB
        WEB = Browser().login()

    def test_blocco(self):
        for _ in range(8):
            self.password(Browser(), "sbagliata")
        self.assertIn("Troppi tentativi", self.password(Browser())[1])
        n = Browser()
        self.assertEqual(n("passkey.php", {"csrf": n.csrf("login.php"), "action": "options", "for": "login"})[0], 429)


class Pagine(unittest.TestCase):
    def test_niente_script_in_linea(self):
        slug = WEB.save("Una voce con una nota")["url"]
        for p in ("today.php", "more.php", "compose.php", "diary.php", "search.php?q=voce", "tags.php", "people.php", "themes.php", "map.php", "stats.php", "export.php",
                  "export.php?fmt=book", "import.php", "templates.php", "profile.php", "security.php", "trash.php", "offline.html", slug, slug.replace("entry.php", "edit.php"), slug.replace("entry.php", "history.php")):
            with self.subTest(p):
                b = WEB(p)[1]
                self.assertNotRegex(b, r"<script(?![^>]*\ssrc=)")
                self.assertNotRegex(b, r"<[a-z][^>]*\son[a-z]+=")
                self.assertNotIn("javascript:", b)
        self.assertNotRegex(Browser()("login.php")[1], r"<script(?![^>]*\ssrc=)")

    def test_tutte_si_aprono(self):
        for p in ("today", "more", "compose", "diary", "search", "tags", "people", "themes", "map", "map_data", "stats", "export", "import", "templates", "profile", "security", "trash", "manifest"):
            with self.subTest(p):
                self.assertEqual(WEB(p + ".php")[0], 200)

    def test_umore_luogo_e_statistiche(self):
        for i in range(8):
            day = time.strftime("%d/%m/%Y", time.localtime(time.time() - 86400 * 6 * i))
            st, j = WEB.save(f"Giro numero {i} #passeggiata\n!data: {day} 12:00", mood=str(1 + i % 5), place="Parco (45.1, 9.1)"), None
            self.assertTrue(st["ok"], st)
        page = WEB("stats.php")[1]
        for s in ("Settimana per settimana", "Giorno per giorno", "luogo%3A%22Parco%22", "<h2>Luoghi</h2>"):
            self.assertIn(s, page)
        self.assertIn("Giro numero", WEB("search.php?q=umore:1+luogo:parco")[1])
        solo = WEB.save("", mood="4")
        self.assertTrue(solo["ok"], solo)
        self.assertFalse(WEB.save("")["ok"])
        st, body = WEB("place.php", {"at": "45.1001, 9.1001"})
        self.assertEqual((st, json.loads(body)["known"], json.loads(body)["text"]), (200, True, "Parco (45.1001, 9.1001)"))
        self.assertEqual((WEB("place.php")[0], Browser()("place.php", {"at": "1.0, 1.0"})[0]), (400, 401))
        eid, slug = db("SELECT id, slug FROM entries WHERE raw = '!umore: bene'")[0]
        csrf = WEB.csrf()
        WEB(f"entry.php?e={slug}", {"csrf": csrf, "action": "meta", "mood": "", "place": ""})
        self.assertEqual(db("SELECT mood FROM entries WHERE id = ?", eid), [(4,)], "una voce non resta vuota")
        WEB(f"entry.php?e={slug}", {"csrf": csrf, "action": "meta", "mood": "2", "place": "Parco"})
        self.assertEqual(db("SELECT mood, place FROM entries WHERE id = ?", eid), [(2, "Parco")])

    def test_modelli_e_domanda(self):
        csrf = WEB.csrf()
        WEB("templates.php", {"csrf": csrf, "action": "save", "name": "Prova <b>", "body": "Sono le {ora}"})
        tid = db("SELECT id FROM templates WHERE name = 'Prova <b>'")[0][0]
        page = WEB(f"compose.php?modello={tid}")[1]
        self.assertRegex(page, r"Sono le \d\d:\d\d</textarea>")
        self.assertNotIn("Prova <b>", page)
        WEB("templates.php", {"csrf": csrf, "action": "delete", "id": tid})
        self.assertEqual(WEB("templates.php", {"action": "delete", "id": 1})[0], 403)
        q = bot("question")["text"]
        self.assertIn(html.escape(q, quote=True).replace("&#x27;", "&#039;"), WEB("compose.php?domanda")[1])
        st, j = ingest({"text": "Risposta", "title": q, "from_id": 7, "chat_id": 7, "message_id": 99001, "date": int(time.time()), "attachments": []})
        self.assertEqual(bot("question")["answered"], j["slug"])
        self.assertIn("Hai già risposto", WEB("today.php")[1])
        self.assertTrue(bot("settings_set", set={"question": "1", "question_at": "19:30"})["ok"])
        self.assertEqual(bot("meta", ref=j["slug"], mood="5", place="45.1, 9.1")["entry"]["mood"], 5)
        self.assertIn("body", bot("templates", id=bot("templates")["items"][0]["id"])["items"][0])

    def test_importa(self):
        def send(files, **fields):
            b = "confine99"
            data = "".join(f'--{b}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n' for k, v in {"csrf": WEB.csrf(), **fields}.items())
            data += "".join(f'--{b}\r\nContent-Disposition: form-data; name="files[]"; filename="{n}"\r\n\r\n{c}\r\n' for n, c in files)
            return WEB("import.php", (data + f"--{b}--\r\n").encode(), {"Content-Type": "multipart/form-data; boundary=" + b})
        n = db("SELECT COUNT(*) FROM entries")[0][0]
        st, page = send([("2020-02-03 Neve <i>.md", "Fiocchi, vedi [[Altra]]"), ("Altra.md", "Testo altrove")])
        self.assertIn("Importa 2 voci", page)
        self.assertNotIn("Neve <i>", page)
        self.assertEqual(db("SELECT COUNT(*) FROM entries")[0][0], n)
        token = re.search(r'name="token" value="(\w+)"', page).group(1)
        st, body = WEB("import.php", {"csrf": WEB.csrf(), "token": token, "action": "run"})
        self.assertEqual((st, db("SELECT COUNT(*) FROM entries")[0][0]), (302, n + 2), body[:500])
        self.assertIn("2 voci importate", WEB("search.php?q=fonte:import")[1])
        self.assertEqual(list((TMP / "import").iterdir()), [], "nessun file lasciato indietro")
        self.assertIn("scaduta", WEB("import.php", {"csrf": WEB.csrf(), "token": "../../att", "action": "run"})[1])
        self.assertIn("non è un archivio", send([("x.zip", "finto")])[1])

    def test_pagina_oggi(self):
        now = time.localtime()
        if now.tm_mon == 2 and now.tm_mday > 27:
            self.skipTest("fine febbraio: due anni fa il giorno puo' mancare")
        for y, title in ((2, "Due anni esatti"), (3, "Altro giorno")):
            d = f"{now.tm_mday:02d}/{now.tm_mon:02d}" if y == 2 else ("02/01" if now.tm_mon == 1 and now.tm_mday == 1 else "01/01")
            self.assertTrue(WEB.save(f"# {title}\n\nTesto di allora.\n\n#ricordo\n!data: {d}/{now.tm_year - y} 12:00")["ok"])
        page = WEB("today.php")[1]
        self.assertIn("2 anni fa", page)
        self.assertIn("Due anni esatti", page)
        self.assertNotIn("Altro giorno", page)
        self.assertIn('id="composeForm"', page)
        self.assertIn("Due anni esatti", [i["label"] for g in bot("memories")["groups"] for i in g["items"]])

    def test_diario_filtri(self):
        a = WEB.save("# Voce fissata\n\nTesto <b>intero</b> da leggere.\n\n#filtro\n!pin\n!data: 05/03/2024 10:00")
        b = WEB.save("# Voce comune\n\nAltro testo.\n\n#filtro\n!data: 06/03/2024 10:00")
        self.assertTrue(a["ok"] and b["ok"])
        page = WEB("diary.php?tag=filtro")[1]
        self.assertIn("Testo &lt;b&gt;intero&lt;/b&gt; da leggere.", page)
        self.assertIn("mercoledì 6 marzo 2024", page)
        self.assertIn('aria-label="martedì 5 marzo, 1 voce"', page)
        only = WEB("diary.php?tag=filtro&pinned=1")[1]
        self.assertIn("Voce fissata", only)
        self.assertNotIn("Voce comune", only)
        day = WEB("diary.php?range=day&day=2024-03-06")[1]
        self.assertIn("Voce comune", day)
        self.assertNotIn("Voce fissata", day)
        for q in ("day=2024-02-31&range=day", "cal=2024-13", "cal[]=1", "tag[]=x", "page=999", "photo=1&audio=1&archived=1"):
            self.assertEqual(WEB("diary.php?" + q)[0], 200, q)

    def test_ricerca_rapida(self):
        WEB.save("# Lampada verde\n\nDa riparare in officina.\n\n#officina")
        items = lambda q: json.loads(WEB("quick.php", {"q": q})[1])["items"]
        self.assertIn("Lampada verde", [i["title"] for i in items("lamp")])
        self.assertIn("#officina", [i["title"] for i in items("offi")])
        self.assertIn("diary.php", [i["url"] for i in items("dia")])
        self.assertTrue(items(""))
        WEB.save("# Misure\n\nLa parete misura **2,42 m** e _forse_ basta.\n- file_di_prova\n> 3 * 4 = 12")
        self.assertEqual(items("parete")[0]["text"], "La parete misura 2,42 m e forse basta. file_di_prova 3 * 4 = 12")
        for q in ('"', "l'(", "tag:", "%", "* AND", "NEAR("):
            self.assertIsInstance(items(q), list, q)
        self.assertEqual(json.loads(Browser()("quick.php", {"q": "lamp"})[1]), {"ok": False, "login": True, "items": []})

    def test_struttura_comune(self):
        for p in ("today", "diary", "search", "people", "map", "entry.php?e=inesistente"):
            with self.subTest(p):
                st, page = WEB(p if ".php" in p else p + ".php")[:2]
                self.assertEqual(st, 404 if "inesistente" in p else 200)
                for once in ('<html lang="it">', "<main ", "<h1>", 'class="tabs"', 'id="quick"', "</html>"):
                    self.assertEqual(page.count(once), 1, once)
        self.assertNotIn('class="tabs"', Browser()("login.php")[1])

    def test_tag_di_piu_parole(self):
        slug = WEB.save("Il treno corre", tags="alta velocità")["url"].split("e=")[1]
        for q in ('tag:"alta velocità"', "tag:alta_velocità"):
            self.assertIn(slug, WEB("search.php?" + urllib.parse.urlencode({"q": q}))[1], q)
        entry = WEB("entry.php?e=" + slug)[1]
        links = set(re.findall(r'href="((?:tags|diary)\.php\?[^"]*velocit[^"]*)"', entry))
        self.assertTrue(links)
        for u in links:
            self.assertIn(slug, WEB(html.unescape(u))[1], u)

    def test_filtri_della_mappa(self):
        a = WEB.save("Prima tappa del viaggio in Norvegia, fiordi e pioggia #norvegia")["url"].split("e=")[1]
        WEB.save(f"Seconda tappa del viaggio in Norvegia, ancora fiordi e pioggia #norvegia [[{a}]]")
        def kinds(query):
            url = html.unescape(re.search(r'data-url="(.*?)"', WEB("map.php?" + query)[1]).group(1))
            return {e["kind"] for e in json.loads(WEB(url)[1])["edges"]}
        self.assertEqual(kinds("limit=200&kinds[]=manual"), {"manual"})
        self.assertGreater(len(kinds("limit=200&kinds[]=manual&kinds[]=tag&kinds[]=keyword")), 1)

    def test_indirizzo_della_mappa(self):
        b = WEB("map.php?" + urllib.parse.urlencode({"tag": "a</script><b>'\"&c", "q": "x&y"}))[1]
        url = html.unescape(re.search(r'data-url="(.*?)"', b).group(1))
        self.assertTrue(url.startswith("map_data.php?"))
        self.assertNotRegex(url, "[<>\"' ]")
        self.assertEqual(WEB(url)[0], 200)


class Cellulare:
    """L'app Android: niente cookie, un gettone nell'intestazione."""
    def __init__(self, token=""):
        self.token, self.b = token, Browser()

    def __call__(self, a, post=None, files=None, hdr=None, **q):
        h = {"X-Snippet-App": "1", "User-Agent": "Snippet-Android/1.0"}
        if self.token:
            h["Authorization"] = "Bearer " + self.token
        h.update(hdr or {})
        if files is not None:
            b = "confine9"
            data = "".join(f'--{b}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n' for k, v in post.items()).encode()
            for field, name, mime, content in files:
                data += (f'--{b}\r\nContent-Disposition: form-data; name="{field}[]"; filename="{name}"\r\n'
                         f"Content-Type: {mime}\r\n\r\n").encode() + content + b"\r\n"
            post, h["Content-Type"] = data + f"--{b}--\r\n".encode(), "multipart/form-data; boundary=" + b
        elif post == {}:
            post = b""
        st, body = self.b("app.php?" + urllib.parse.urlencode({"a": a, **q}), post, h)
        return st, json.loads(body) if (self.b.headers["Content-Type"] or "").startswith("application/json") else body


class App(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        st, j = Cellulare()("login", {"username": "admin", "password": PASSWORD, "device": "Prova\n  di classe"})
        assert st == 200, j
        cls.tel = Cellulare(j["token"])
        cls.me = j

    def setUp(self):
        db("DELETE FROM login_throttle")

    def code(self):
        st, body = WEB("security.php", {"csrf": WEB.csrf("security.php"), "action": "app_pair"})
        self.assertEqual(st, 200)
        return re.search(r"Codice<br><code>([a-z2-9]{4}-[a-z2-9]{4})</code>", body).group(1)

    def test_info_senza_accesso(self):
        st, j = Cellulare()("info")
        self.assertEqual((st, j["ok"], j["app"], j["api"]), (200, True, "snippet", 1))
        self.assertNotIn("user", j)

    def test_tutto_il_resto_vuole_il_gettone(self):
        for t in (Cellulare(), Cellulare("0" * 64), Cellulare(TOKEN), Cellulare("x' OR 1=1 --")):
            for a in ("me", "today", "list", "entry", "file", "boh"):
                st, j = t(a, e="1", id="1")
                self.assertEqual((st, j["code"]), (401, "auth"), a)
            for a in ("save", "transcribe", "logout"):
                self.assertEqual(t(a, {"client_id": "a" * 16, "body": "intruso"})[0], 401)
        self.assertEqual(db("SELECT COUNT(*) FROM entries WHERE raw = 'intruso'"), [(0,)])

    def test_la_sessione_del_sito_non_vale_qui(self):
        self.assertEqual(WEB("app.php?a=me")[0], 401)

    def test_un_modulo_di_un_altro_sito_non_entra(self):
        st, body = Browser()("app.php?a=login", {"username": "admin", "password": PASSWORD})
        self.assertEqual((st, json.loads(body)["code"]), (403, "app"))
        self.assertEqual(self.tel("save", hdr={})[0], 405)   # GET

    def test_accesso_con_password(self):
        self.assertEqual((self.me["user"], self.me["device"]), ("admin", "Prova di classe"))
        self.assertRegex(self.me["token"], r"^[0-9a-f]{64}$")
        self.assertEqual(db("SELECT COUNT(*) FROM app_devices WHERE token_hash = ?", self.me["token"]), [(0,)])
        st, j = Cellulare()("login", {"username": "admin", "password": "sbagliata"})
        self.assertEqual((st, j["code"]), (401, "bad_login"))
        self.assertEqual(db("SELECT event, ok, detail FROM access_log ORDER BY id DESC LIMIT 1"), [("app", 0, "password")])

    def test_codice_di_collegamento(self):
        c = self.code()
        st, j = Cellulare()("pair", {"code": c.upper().replace("-", " "), "device": "Telefono nuovo"})
        self.assertEqual((st, j["device"]), (200, "Telefono nuovo"))
        self.assertEqual(Cellulare(j["token"])("me")[0], 200)
        st, j = Cellulare()("pair", {"code": c})
        self.assertEqual((st, j["code"]), (401, "bad_code"))                 # una volta sola
        a, b = self.code(), self.code()
        self.assertEqual(Cellulare()("pair", {"code": a})[0], 401)            # vale solo l'ultimo
        v = json.loads(db("SELECT value FROM kv WHERE key = 'app.pair'")[0][0])
        self.assertNotIn(b, json.dumps(v))
        db("UPDATE kv SET value = ? WHERE key = 'app.pair'", json.dumps({**v, "until": 1}))
        self.assertEqual(Cellulare()("pair", {"code": b})[0], 401)            # scaduto
        self.assertEqual(Cellulare()("pair", {"code": ""})[0], 401)

    def test_il_codice_vuole_una_conferma_recente(self):
        b = Browser().login(remember=True)
        b.drop("SNIPPETSESS")                                                # rientra col «Ricordami»
        self.assertEqual(b("security.php", {"csrf": b.csrf("security.php"), "action": "app_pair"})[0], 302)
        self.assertNotIn("Collega un telefono", b("security.php")[1])

    def test_doppio_passo(self):
        _, body = WEB("security.php", {"csrf": WEB.csrf("security.php"), "action": "codes"})
        rec = re.findall(r"<code>((?:[a-z2-9]{4}-){3}[a-z2-9]{4})</code>", body)
        db("INSERT OR REPLACE INTO kv(key, value) VALUES('access.two_step', '1')")
        try:
            d = {"username": "admin", "password": PASSWORD}
            self.assertEqual(Cellulare()("login", d)[1]["code"], "two_step")
            self.assertEqual(Cellulare()("login", {**d, "recovery": "aaaa-aaaa-aaaa-aaaa"})[1]["code"], "bad_recovery")
            self.assertEqual(Cellulare()("login", {**d, "password": "no", "recovery": rec[0]})[1]["code"], "bad_login")
            self.assertEqual(Cellulare()("login", {**d, "recovery": rec[0]})[0], 200)
            self.assertEqual(Cellulare()("login", {**d, "recovery": rec[0]})[1]["code"], "bad_recovery")
            self.assertEqual(Cellulare()("pair", {"code": self.code()})[0], 200)
        finally:
            db("DELETE FROM kv WHERE key = 'access.two_step'")

    def test_troppi_tentativi(self):
        for _ in range(8):
            Cellulare()("pair", {"code": "aaaa-aaaa"})
        self.assertEqual(Cellulare()("login", {"username": "admin", "password": PASSWORD})[1]["code"], "locked")
        self.assertEqual(self.tel("me")[0], 200)                             # chi e' gia' dentro resta dentro

    def test_scollegare(self):
        def nuovo(nome):
            return Cellulare(Cellulare()("login", {"username": "admin", "password": PASSWORD, "device": nome})[1]["token"])
        a, b, c = nuovo("Uno"), nuovo("Due"), nuovo("Tre")
        self.assertIn("<b>Uno</b>", WEB("security.php")[1])
        i = db("SELECT id FROM app_devices WHERE name = 'Uno'")[0][0]
        WEB("security.php", {"csrf": WEB.csrf("security.php"), "action": "app_off", "id": i})
        self.assertEqual((a("me")[0], b("me")[0]), (401, 200))
        self.assertEqual((b("logout", {})[0], b("me")[0]), (200, 401))
        db("UPDATE app_devices SET last_used_at = datetime('now', '-91 days') WHERE name = 'Tre'")
        self.assertEqual(c("me")[0], 401)

    def test_disconnetti_tutti_scollega_le_app(self):
        t = Cellulare(Cellulare()("login", {"username": "admin", "password": PASSWORD})[1]["token"])
        keep = db("SELECT user_id, token_hash, name FROM app_devices WHERE name = 'Prova di classe'")[0]
        WEB("security.php", {"csrf": WEB.csrf("security.php"), "action": "revoke_others"})
        self.assertEqual((t("me")[0], self.tel("me")[0]), (401, 401))
        db("INSERT INTO app_devices(user_id, token_hash, name) VALUES(?, ?, ?)", *keep)

    def test_salva_con_allegato_una_volta_sola(self):
        d = {"client_id": "app-" + "b" * 20, "body": "Dal telefono, sul molo #mare", "title": "Molo", "mood": "4",
             "place": "Porto", "tags": "vento, sale", "written_at": str(int((time.time() - 7200) * 1000))}
        f = [("files", "molo.png", "image/png", PNG)]
        st, j = self.tel("save", d, f)
        self.assertEqual(st, 200, j)
        e = j["entry"]
        self.assertEqual((e["title"], e["mood"], e["place"], e["source"]), ("Molo", 4, "Porto", "app"))
        self.assertLessEqual({"mare", "vento", "sale"}, {t["name"] for t in e["tags"] if not t["auto"]})
        self.assertAlmostEqual(e["created"], time.time() - 7200, delta=60)
        st, k = self.tel("save", d, f)
        self.assertEqual((k["duplicate"], k["entry"]["id"]), (True, e["id"]))
        self.assertEqual(len(k["entry"]["files"]), 1)
        fid = e["files"][0]["id"]
        self.assertEqual(self.tel("file", id=fid)[0], 200)
        self.assertEqual(self.tel.b.raw, PNG)
        self.assertEqual(self.tel("file", id=fid, hdr={"Range": "bytes=0-3"})[0], 206)
        self.assertEqual(self.tel.b.raw, PNG[:4])
        self.assertIn("scritta dall&#039;app" if "&#039;" in WEB("entry.php?e=" + e["slug"])[1] else "scritta dall'app", WEB("entry.php?e=" + e["slug"])[1])
        self.assertIn(e["slug"], WEB("search.php?q=" + urllib.parse.quote("fonte:app"))[1])

    def test_salvataggi_rifiutati(self):
        n = db("SELECT COUNT(*) FROM entries")
        for d, code in (({"body": "senza chiave"}, "bad"), ({"client_id": "c" * 16, "body": "  "}, "empty")):
            self.assertEqual(self.tel("save", d)[1]["code"], code)
        st, j = self.tel("save", {"client_id": "c" * 16, "body": "x"}, [("files", "g.bin", "x/y", b"0" * 1500000)])
        self.assertEqual((st, j["code"]), (422, "refused"))
        st, j = self.tel("save", {"client_id": "c" * 16, "body": "x"}, [("files", "g.bin", "x/y", b"0" * 3500000)])
        self.assertEqual((st, j["code"]), (413, "too_big"))
        self.assertEqual(db("SELECT COUNT(*) FROM entries"), n)

    def test_vocale_trascritto(self):
        st, j = self.tel("save", {"client_id": "voce" + "d" * 12, "body": ""}, [("voice", "v.webm", "audio/webm", WEBM)])
        self.assertTrue(j["to_transcribe"], j)
        self.assertEqual(self.tel("transcribe", {"e": j["entry"]["slug"]})[1]["done"], 1)
        e = self.tel("entry", e=j["entry"]["slug"])[1]["entry"]
        self.assertIn("pane di segale", e["text"])
        self.assertEqual(e["files"][0]["transcript"], "done")

    def test_umore_e_luoghi(self):
        j = self.tel("save", {"client_id": "luogo-1-xxxx", "body": "", "mood": "4", "place": "Baita (46.1234, 11.5678)"})[1]
        self.assertEqual((j["entry"]["mood"], j["entry"]["place"]), (4, "Baita"), j)
        # solo le coordinate, li' vicino: il nome lo riconosce il server
        j = self.tel("save", {"client_id": "luogo-2-xxxx", "body": "Di nuovo qui", "place": "46.1235, 11.5679"})[1]
        self.assertEqual(j["entry"]["place"], "Baita")
        self.tel("save", {"client_id": "luogo-3-xxxx", "body": "Lontano", "place": "10.0000, 10.0000"})
        r = self.tel("places")[1]
        b = [p for p in r["places"] if p["name"] == "Baita"]
        self.assertEqual(len(b), 1)
        self.assertEqual((b[0]["n"], sorted(b[0]["at"])), (2, [[46.1234, 11.5678], [46.1235, 11.5679]]))
        self.assertFalse([p for p in r["places"] if p["name"].startswith("10.0")])
        self.assertEqual(r["near"], 200)
        self.assertEqual(WEB("app.php?a=places")[0], 401)

    def test_diario_a_pagine(self):
        for i in range(5):                                                   # stesso istante: conta anche l'id
            self.tel("save", {"client_id": f"pagina-{i}-xxxx", "body": f"Pagina numero {i}", "written_at": "%d000" % (time.time() - 3600)})
        want = [r[0] for r in db("SELECT id FROM entries WHERE archived = 0 ORDER BY created_at DESC, id DESC")]
        got, after = [], ""
        while after is not None:
            j = self.tel("list", limit=2, after=after)[1]
            got += [e["id"] for e in j["entries"]]
            after = j["next"]
        self.assertEqual(got, want)
        self.assertEqual(self.tel("list", **{"from": "2999-01-01"})[1]["entries"], [])
        for q in ({"after": "x"}, {"from": "2026-02-31"}, {"from": "ieri"}):
            self.assertEqual(self.tel("list", **q)[1]["code"], "bad")

    def test_oggi_e_voce(self):
        a = self.tel("save", {"client_id": "oggi" + "e" * 12, "body": "Una voce di oggi"})[1]["entry"]
        b = self.tel("save", {"client_id": "oggi" + "f" * 12, "body": f"La riprendo [[{a['id']}]]"})[1]["entry"]
        t = self.tel("today")[1]
        self.assertIn(b["id"], [e["id"] for e in t["written"]])
        self.assertTrue(t["question"]["text"])
        d = self.tel("entry", e=a["slug"])[1]
        self.assertEqual(d["entry"]["raw"], "Una voce di oggi")
        self.assertIn((b["id"], True), [(r["id"], r["cited"]) for r in d["related"]])
        self.assertEqual(self.tel("entry", e="999999")[1]["code"], "missing")

    def nuova(self, k, body, **d):
        st, j = self.tel("save", {"client_id": k.ljust(16, "-"), "body": body, **d})
        self.assertEqual(st, 200, j)
        return j["entry"]

    def test_diario_coi_filtri(self):
        a = self.nuova("filtro-a", "Una frittata #filtrouno")
        db("UPDATE entries SET created_at = '2023-11-14 22:13:20' WHERE id = ?", a["id"])
        a["day"] = "2023-11-14"
        b = self.nuova("filtro-b", "Un risotto #filtrouno")
        self.tel("flag", {"e": b["slug"], "pinned": "1", "archived": "1"})
        ids = lambda **q: [e["id"] for e in self.tel("list", q)[1]["entries"]]
        self.assertEqual(ids(tag="filtrouno"), [a["id"]])
        self.assertEqual(ids(tag="filtrouno", archived="all"), [b["id"], a["id"]])
        self.assertEqual(ids(tag="filtrouno", archived="1", pinned="1"), [b["id"]])
        self.assertEqual(ids(tag="filtrouno", photo="1"), [])
        self.assertEqual(ids(**{"from": a["day"], "to": a["day"]}), [a["id"]])
        self.assertEqual(self.tel("list", {"tag": "filtrouno", "archived": "all", "limit": "1"})[1]["total"], 2)
        self.assertEqual(self.tel("list", {"to": "2026-13-01"})[1]["code"], "bad")
        c = self.tel("calendar", {"month": a["day"][:7]})[1]
        self.assertEqual((c["days"], c["first"] <= a["day"][:7]), ({a["day"]: 1}, True))
        self.assertEqual(self.tel("calendar", {"month": "2026-14"})[1]["code"], "bad")

    def test_cerca(self):
        a = self.nuova("cerca-a", "Il traghetto per Procida #isole", mood="5")
        self.nuova("cerca-b", "Procida di nuovo", mood="1")
        j = self.tel("search", {"q": "traghetto", "mode": "parole"})[1]
        self.assertEqual(([e["id"] for e in j["entries"]], j["total"], j["more"]), ([a["id"]], 1, False))
        self.assertIn("\x02traghetto\x03", j["entries"][0]["snip"])
        j = self.tel("search", {"q": "Procida umore:ottimo boh", "mode": "parole"})[1]
        self.assertEqual((j["total"], j["filters"]), (0, "umore ottimo"))
        self.assertEqual(self.tel("search", {"q": " "})[1]["code"], "empty")
        s = self.tel("saved_put", {"name": "Isole", "q": "tag:isole"})[1]["saved"]
        self.assertEqual([(x["name"], x["q"]) for x in s], [("Isole", "tag:isole")])
        self.assertIn("tag:isole", WEB("search.php")[1])
        self.assertEqual(self.tel("saved_put", {"name": "x" * 81, "q": "a"})[1]["code"], "refused")
        self.assertEqual(self.tel("saved_delete", {"id": s[0]["id"]})[1]["saved"], [])

    def test_modifica_e_cronologia(self):
        e = self.nuova("modifica", "Prima stesura")
        d = self.tel("entry", e=e["slug"])[1]
        j = self.tel("update", {"e": e["slug"], "raw": "Seconda stesura", "base": d["entry"]["base"]})[1]
        self.assertEqual((j["entry"]["text"], j["versions"]), ("Seconda stesura", 1))
        st, k = self.tel("update", {"e": e["slug"], "raw": "Terza", "base": d["entry"]["base"]})
        self.assertEqual((st, k["code"], k["raw"], k["base"]), (409, "changed", "Seconda stesura", j["entry"]["base"]))
        self.assertEqual(self.tel("update", {"e": e["slug"], "raw": " ", "base": k["base"]})[1]["code"], "empty")
        v = self.tel("history", {"e": e["slug"]})[1]["versions"]
        self.assertEqual((v[0]["editor"], v[0]["diff"][0]), ("admin", ["-", "Prima"]))
        j = self.tel("version_restore", {"e": e["slug"], "id": v[0]["id"]})[1]
        self.assertEqual((j["entry"]["text"], j["versions"]), ("Prima stesura", 2))
        self.assertEqual(self.tel("version_delete", {"e": e["slug"]})[1]["code"], "bad")
        self.assertEqual(self.tel("version_delete", {"e": e["slug"], "all": "1"})[1]["deleted"], 2)

    def test_azioni_sulla_voce(self):
        e = self.nuova("azioni", "Da sistemare", place="Rifugio (46.5000, 11.5000)")["slug"]
        j = self.tel("meta", {"e": e, "mood": "2"})[1]
        self.assertEqual((j["entry"]["mood"], j["entry"]["place"]), (2, "Rifugio"))      # il luogo non si tocca
        self.assertIn("46.5", j["entry"]["raw"])
        self.assertEqual(self.tel("meta", {"e": e, "mood": "", "place": ""})[1]["entry"]["raw"], "Da sistemare")
        j = self.tel("tag_add", {"e": e, "name": "Da Fare"})[1]
        self.assertIn("da fare", [t["name"] for t in j["entry"]["tags"]])
        n = self.tel("note_add", {"e": e, "note": "Un appunto"})[1]["notes"]
        self.assertEqual(self.tel("note_edit", {"id": n[0]["id"], "note": "Corretto"})[1]["notes"][0]["text"], "Corretto")
        self.assertEqual(self.tel("note_delete", {"id": n[0]["id"]})[1]["notes"], [])
        self.assertEqual(self.tel("note_delete", {"id": n[0]["id"]})[1]["code"], "missing")
        self.assertEqual(self.tel("flag", {"e": e, "pinned": "1"})[1]["entry"]["pinned"], True)

    def test_cestino(self):
        e = self.nuova("cestino", "Da buttare")["slug"]
        t = self.tel("delete", {"e": e})[1]["trash_id"]
        self.assertEqual(self.tel("entry", e=e)[1]["code"], "missing")
        x = [i for i in self.tel("trash")[1]["items"] if i["id"] == t][0]
        self.assertEqual((x["label"], x["left"]), ("Da buttare", 30))
        self.assertEqual(self.tel("trash_restore", {"id": t})[1]["slug"], e)
        self.assertEqual(self.tel("trash_restore", {"id": t})[1]["code"], "refused")
        t = self.tel("delete", {"e": e})[1]["trash_id"]
        self.assertEqual(self.tel("trash_delete", {"id": t})[0], 200)
        self.assertEqual(self.tel("trash_delete", {"id": t})[1]["code"], "missing")

    def test_tag_persone_temi_e_numeri(self):
        a = self.nuova("etichette", "Con Ermenegilda al cinema #cinemma #sera")
        T = lambda: {t["name"]: t for t in self.tel("tags")[1]["tags"]}
        r = self.tel("tag_rename", {"id": T()["cinemma"]["id"], "name": "cinema"})[1]
        self.assertEqual((r["name"], r["merged"], r["n"]), ("cinema", False, 1))
        self.assertIn("#cinema", self.tel("entry", e=a["slug"])[1]["entry"]["raw"])
        self.assertIn("sera", [x["name"] for x in self.tel("tag", {"name": "cinema"})[1]["with"]])
        self.assertEqual(self.tel("tag_merge", {"from": T()["sera"]["id"], "into": T()["cinema"]["id"]})[0], 200)
        self.assertEqual(self.tel("tag_delete", {"id": T()["cinema"]["id"]})[0], 200)
        self.assertEqual(self.tel("tag", {"name": "cinema"})[1]["code"], "missing")
        i = self.tel("person_add", {"name": "Ermenegilda"})[1]["id"]
        self.assertEqual([x["id"] for x in self.tel("list", {"person": i})[1]["entries"]], [a["id"]])
        self.assertEqual([p["id"] for p in self.tel("entry", e=a["slug"])[1]["people"]], [i])
        self.tel("person_update", {"id": i, "name": "Ermenegilda", "aliases": "Gilda, ", "note": "zia"})
        p = self.tel("person", {"id": i})[1]
        self.assertEqual((p["aliases"], p["note"]), ("Gilda", "zia"))
        self.assertIn(i, [p["id"] for p in self.tel("people")[1]["people"]])
        self.tel("person_delete", {"id": i})
        self.assertEqual(self.tel("person", {"id": i})[1]["code"], "missing")
        self.assertIsInstance(self.tel("themes")[1]["themes"], list)
        s = self.tel("stats")[1]
        self.assertEqual(s["entries"], db("SELECT COUNT(*) FROM entries WHERE archived = 0")[0][0])
        self.assertEqual((len(s["months"]), len(s["hours"]), len(s["hours"][0]), len(s["moods"])), (12, 7, 24, 5))

    def test_le_scritture_vogliono_post_e_intestazione(self):
        for a in ("update", "delete", "trash_delete", "tag_delete", "person_delete", "version_delete", "saved_put"):
            self.assertEqual(self.tel(a, e="1", id="1")[0], 405, a)
        h = {"Authorization": "Bearer " + self.tel.token}
        self.assertEqual(Browser()("app.php?a=search", {"q": "x"}, h)[0], 403)

    def test_leggere_non_scrive(self):
        self.tel("today")
        v = db("PRAGMA data_version")
        with contextlib.closing(sqlite3.connect(TMP / "t.db")) as c:
            v = c.execute("PRAGMA data_version").fetchone()
            for a in ("me", "today", "list", "places", "tags", "people", "themes", "stats", "trash", "saved"):
                self.tel(a)
            self.assertEqual(c.execute("PRAGMA data_version").fetchone(), v)

    def test_risposta_compressa(self):
        for i in range(4):
            self.tel("save", {"client_id": f"gzip-{i}-xxxxx", "body": "Parole da comprimere " * 30 + str(i)})
        import gzip
        self.tel.b("app.php?a=list", None, {"Authorization": "Bearer " + self.tel.token, "Accept-Encoding": "gzip"})
        self.assertEqual(self.tel.b.headers["Content-Encoding"], "gzip")
        self.assertTrue(json.loads(gzip.decompress(self.tel.b.raw))["ok"])


if __name__ == "__main__":
    if not shutil.which(PHP):
        sys.exit("php non trovato: imposta PHP=")
    unittest.main(verbosity=1)
