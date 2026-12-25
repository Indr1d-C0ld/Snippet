#!/usr/bin/env python3
"""Copia cifrata su un altro computer (bin/snippet_offsite.py).

Il «server» e' un'installazione temporanea in locale: al posto di ssh c'e' uno
script che esegue il comando qui. Le chiavi GnuPG sono vere, in cartelle usa e
getta. Servono php, gpg e GNU tar/find.
"""
import importlib.util
import os
import pathlib
import shutil
import sqlite3
import subprocess
import sys
import tempfile
import time
import unittest

ROOT = pathlib.Path(__file__).resolve().parent.parent
TOOL = ROOT / "bin/snippet_offsite.py"
spec = importlib.util.spec_from_file_location("offsite", TOOL)
sys.dont_write_bytecode = True
off = importlib.util.module_from_spec(spec)
spec.loader.exec_module(off)

SEGRETO = "parola segretissima del diario"


class Regole(unittest.TestCase):
    def test_rotazione(self):
        v = [f"2026{m:02}{g:02}-040000" for m in range(1, 13) for g in range(1, 29)]
        t = off.da_tenere(v, 14, 6)
        self.assertEqual(len(t), 20)       # le ultime 14 e la prima di ognuno degli ultimi 6 mesi
        self.assertIn("20260701-040000", t)
        self.assertNotIn("20260601-040000", t)
        self.assertIn("20261215-040000", t)
        self.assertNotIn("20261214-040000", t)
        self.assertEqual(off.da_tenere(v[:3], 14, 6), set(v[:3]))
        self.assertEqual(off.da_tenere(v, 1, 0), {v[-1]})
        self.assertEqual(off.da_tenere([], 14, 6), set())


class Copia(unittest.TestCase):
    def setUp(self):
        self.t = pathlib.Path(tempfile.mkdtemp(prefix="off-"))
        self.addCleanup(shutil.rmtree, self.t, True)
        self.app, self.att, self.dest = self.t / "sito con spazi", self.t / "alle gati", self.t / "copie"
        shutil.copytree(ROOT / "webapp", self.app)
        shutil.copy(ROOT / "schema.sql", self.app)
        (self.att / "2026/12").mkdir(parents=True)
        (self.app / "config.php").write_text(f"<?php return ['db_path' => '{self.t}/s.db', 'attachments_dir' => '{self.att}', 'log_dir' => '{self.t}', 'ingest_token' => 'gettone', 'timezone' => 'Europe/Rome'];")
        subprocess.run(["php", "-r", 'define("SNIPPET_NO_SESSION",true);require $argv[1]."/lib.php";db_rw();', "--", str(self.app)], check=True, env={**os.environ, "SNIPPET_CONFIG": str(self.app / "config.php")})
        self.voce(SEGRETO)
        self.allega("2026/12/foto uno.jpg", os.urandom(700_000))
        self.allega("2026/12/-à strano\n.txt", b"ciao")
        ssh = self.t / "ssh"
        ssh.write_text('#!/bin/bash\nshift; [ ! -e "%s/rete-giu" ] || { echo "rete giu" >&2; exit 255; }\nexec sh -c "$*"\n' % self.t)
        ssh.chmod(0o755)
        (self.t / "frase").write_text("frase di prova\n")
        (self.t / "bin").mkdir()
        n = self.t / "bin/notify-send"
        n.write_text(f'#!/bin/sh\necho "$@" >> "{self.t}/avvisi"\n')
        n.chmod(0o755)
        self.env = {**os.environ, "SNIPPET_OFFSITE_CONF": str(self.t / "conf"), "SNIPPET_OFFSITE_SSH": str(ssh),
                    "PATH": f"{self.t}/bin:{os.environ['PATH']}", "XDG_CONFIG_HOME": str(self.t / "xdg")}
        self.env.pop("SNIPPET_CONFIG", None)
        self.ok("prepara", "--host", "finto", "--app", str(self.app), "--dest", str(self.dest), "--frase-file", str(self.t / "frase"))

    def sql(self, q, *a):
        db = sqlite3.connect(self.t / "s.db")
        with db:
            db.execute(q, a)
        db.close()

    def voce(self, testo):
        self.sql("INSERT INTO entries(slug, body, author) VALUES(?, ?, 'prova')", os.urandom(5).hex(), testo)

    def allega(self, nome, dati):
        (self.att / nome).write_bytes(dati)
        self.sql("INSERT INTO attachments(entry_id, kind, path) VALUES((SELECT MIN(id) FROM entries), 'document', ?)", nome)

    def run_(self, *a):
        return subprocess.run([sys.executable, str(TOOL), *a], env=self.env, capture_output=True, text=True, stdin=subprocess.DEVNULL)

    def ok(self, *a):
        r = self.run_(*a)
        self.assertEqual(r.returncode, 0, r.stdout + r.stderr)
        return r.stdout

    def no(self, *a, rc=1):
        r = self.run_(*a)
        self.assertEqual(r.returncode, rc, r.stdout + r.stderr)
        self.assertNotIn("Traceback", r.stderr)
        return r.stderr

    def frase(self):
        return ("--frase-file", str(self.t / "frase"))

    def test_andata_e_ritorno(self):
        self.assertIn("1 voci, 2 allegati (2 nuovi)", self.ok("copia"))
        self.assertEqual([p.name for p in self.t.glob("s.db*")], ["s.db"], "sul server non resta niente")
        self.assertIn("integri", self.ok("verifica"))
        self.assertIn("si può ripristinare", self.ok("prova", *self.frase()))
        self.ok("ripristina", str(self.t / "fuori"), *self.frase())
        for p in ("2026/12/foto uno.jpg", "2026/12/-à strano\n.txt"):
            self.assertEqual((self.t / "fuori/attachments" / p).read_bytes(), (self.att / p).read_bytes())
            self.assertAlmostEqual((self.t / "fuori/attachments" / p).stat().st_mtime, (self.att / p).stat().st_mtime, 3)
        db = sqlite3.connect(self.t / "fuori/snippet.db")
        self.assertEqual(db.execute("SELECT body FROM entries").fetchall(), [(SEGRETO,)])
        db.close()
        self.assertIn("gettone", (self.t / "fuori/config.php").read_text())
        self.assertIn("non è vuota", self.no("ripristina", str(self.t / "fuori"), *self.frase()))

    def test_mentre_il_server_scrive(self):
        db = sqlite3.connect(self.t / "s.db", isolation_level=None)
        db.execute("PRAGMA wal_autocheckpoint = 0")
        db.execute("INSERT INTO entries(slug, body, author) VALUES('w', 'ancora nel wal', 'p')")
        db.execute("BEGIN IMMEDIATE")
        db.execute("INSERT INTO entries(slug, body, author) VALUES('x', 'non confermata', 'p')")
        self.assertIn("2 voci", self.ok("copia"))
        db.execute("COMMIT")
        self.assertIn("3 voci", self.ok("copia"))
        db.close()

    def test_utente_che_legge_soltanto(self):
        if os.geteuid() == 0:
            self.skipTest("da root si scrive ovunque")
        for con_wal in (False, True):
            d = self.t / "dati"
            d.mkdir(exist_ok=True)
            db = None
            if not con_wal:
                (self.t / "s.db").rename(d / "s.db")
                c = self.app / "config.php"
                c.write_text(c.read_text().replace(f"{self.t}/s.db", f"{d}/s.db"))
            else:
                db = sqlite3.connect(d / "s.db", isolation_level=None)
                db.execute("INSERT INTO entries(slug, body, author) VALUES('z', 'nel wal', 'p')")
            prima = {p.name: p.stat().st_mtime_ns for p in d.iterdir()}
            for p in d.iterdir():
                p.chmod(0o440)
            d.chmod(0o550)
            try:
                self.assertIn(f"{1 + con_wal} voci", self.ok("copia"))
            finally:
                d.chmod(0o750)
                for p in d.iterdir():
                    p.chmod(0o640)
            self.assertEqual({p.name: p.stat().st_mtime_ns for p in d.iterdir()}, prima)
            if db:
                db.close()

    def test_niente_in_chiaro(self):
        self.ok("copia")
        for p in self.dest.rglob("*"):
            self.assertEqual(p.stat().st_mode & 0o077, 0, p)
            if p.is_file():
                b = p.read_bytes()
                for s in (SEGRETO, "gettone", "SQLite format", "foto uno"):
                    self.assertNotIn(s.encode(), b, p)
        self.assertEqual((self.t / "conf/chiave-segreta.asc").stat().st_mode & 0o777, 0o600)
        self.assertEqual([p for p in pathlib.Path("/dev/shm").glob("snippet-*") if p.owner() == self.t.owner()], [])

    def test_solo_i_nuovi_e_rotazione(self):
        self.ok("copia")
        prima = {p.name: p.stat().st_mtime_ns for p in (self.dest / "allegati").iterdir()}
        self.allega("terzo.bin", b"x" * 300_000)
        self.assertIn("3 allegati (1 nuovi)", self.ok("copia"))
        dopo = {p.name: p.stat().st_mtime_ns for p in (self.dest / "allegati").iterdir()}
        self.assertEqual({k: dopo[k] for k in prima}, prima)
        ini = self.t / "conf/impostazioni.ini"
        ini.write_text(ini.read_text().replace("giornaliere = 14", "giornaliere = 1").replace("mensili = 6", "mensili = 0"))
        (self.att / "terzo.bin").unlink()
        self.ok("copia")
        self.assertEqual(len(off.versioni(self.dest)), 1)
        self.assertEqual(len(list((self.dest / "allegati").iterdir())), 2, "l'allegato tolto se ne va con l'ultima versione che lo usava")
        self.assertIn("non c'erano già sul server: terzo.bin", self.ok("prova", *self.frase()))

    def test_file_rovinati_e_frase_sbagliata(self):
        self.ok("copia")
        (self.t / "sbagliata").write_text("altra")
        self.assertIn("frase sbagliata", self.no("prova", "--frase-file", str(self.t / "sbagliata")))
        p = max((self.dest / "allegati").iterdir(), key=lambda x: x.stat().st_size)
        b = bytearray(p.read_bytes())
        b[len(b) // 2] ^= 1
        p.write_bytes(b)
        self.assertIn("1 file mancanti o rovinati", self.no("verifica"))
        self.assertIn("non si decifra", self.no("prova", *self.frase()))
        self.assertFalse((self.dest / "ultima-prova.txt").exists())
        p.unlink()
        self.no("verifica")
        self.ok("copia")
        self.ok("verifica")

    def test_server_fermo_e_avvisi(self):
        (self.t / "rete-giu").touch()
        self.assertIn("rete giu", self.no("copia"))
        self.ok("avvisa")
        self.assertIn("nessuna copia", (self.t / "avvisi").read_text())
        (self.t / "rete-giu").unlink()
        self.ok("copia")
        self.assertFalse((self.dest / "ultimo-errore.txt").exists())
        (self.t / "rete-giu").touch()
        self.no("copia")
        self.assertIn("nessun avviso", self.ok("avvisa"))
        self.assertEqual(len(off.versioni(self.dest)), 1)

    def test_promemoria_della_prova(self):
        avvisi, giorno = self.t / "avvisi", 86400
        self.ok("copia")
        self.assertFalse(avvisi.exists(), "nessun promemoria appena cominciato")
        v = self.dest / "versioni"
        (v / off.versioni(self.dest)[0]).rename(v / time.strftime("%Y%m%d-%H%M%S", time.localtime(time.time() - 8 * giorno)))
        self.ok("copia")
        self.ok("copia")
        self.assertEqual(len(avvisi.read_text().splitlines()), 1, "una volta alla settimana")
        self.assertIn("-u normal", avvisi.read_text())
        self.ok("prova", *self.frase())
        for giorni, attesi in ((89, 1), (91, 2)):
            for n, g in (("ultima-prova.txt", giorni), (".ricordato", 8)):
                os.utime(self.dest / n, (time.time() - g * giorno,) * 2)
            self.ok("copia")
            self.assertEqual(len(avvisi.read_text().splitlines()), attesi, giorni)

    def test_diario_svuotato(self):
        for i in range(5):
            self.voce(f"voce {i}")
        ini = self.t / "conf/impostazioni.ini"
        ini.write_text(ini.read_text().replace("giornaliere = 14", "giornaliere = 1").replace("mensili = 6", "mensili = 0"))
        self.ok("copia")
        self.sql("DELETE FROM entries")
        self.assertIn("da 6 a 0", self.no("copia", rc=3))
        self.assertEqual(len(off.versioni(self.dest)), 2, "la versione piena resta")
        self.ok("avvisa")
        self.assertIn("Sospetto", (self.t / "avvisi").read_text())

    def test_allegato_illeggibile(self):
        if os.geteuid() == 0:
            self.skipTest("da root si legge tutto")
        (self.att / "2026/12/foto uno.jpg").chmod(0)
        self.no("copia")
        self.assertEqual(off.versioni(self.dest), [])
        (self.att / "2026/12/foto uno.jpg").chmod(0o600)
        self.assertIn("2 allegati (1 nuovi)", self.ok("copia"), "riprende da dove si era fermata")

    def test_limite_di_velocita(self):
        ini = self.t / "conf/impostazioni.ini"
        ini.write_text(ini.read_text().replace("limite_kib = 0", "limite_kib = 600"))
        t = time.monotonic()
        self.ok("copia")
        self.assertGreater(time.monotonic() - t, 1.5)

    def test_chiave_e_timer(self):
        self.assertIn("c'è già una chiave", self.no("prepara", "--host", "x", "--dest", str(self.dest)))
        self.ok("timer", "--solo-file", "--ora", "04:20")
        d = self.t / "xdg/systemd/user"
        self.assertIn("*-*-* 04:20", (d / "snippet-offsite.timer").read_text())
        self.assertIn(str(TOOL), (d / "snippet-offsite.service").read_text())
        self.ok("copia")
        self.assertRegex(self.ok("elenco"), r"^\d{8}-\d{6}  1 voci  2 allegati  schema \d+\nultima prova di ripristino: mai")


if __name__ == "__main__":
    unittest.main()
