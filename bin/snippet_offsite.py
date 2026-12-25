#!/usr/bin/env python3
"""snippet - copia cifrata dei dati su un altro computer.

Si usa sul computer che riceve la copia, non sul server: entra con SSH, legge
database e allegati e li conserva cifrati. Sul server non installa e non scrive
niente (il database passa dalla RAM) e non serve essere root: basta che l'utente
SSH possa leggere i dati, per esempio perche' sta nel gruppo del webserver.

  snippet_offsite.py prepara --host SERVER --dest CARTELLA   chiave e impostazioni
  snippet_offsite.py copia                                   una copia adesso
  snippet_offsite.py timer                                   una copia ogni notte
  snippet_offsite.py elenco                                  le versioni conservate
  snippet_offsite.py verifica [VERSIONE]                     file integri? (senza chiave)
  snippet_offsite.py prova [VERSIONE]                        decifra e controlla tutto
  snippet_offsite.py ripristina CARTELLA [VERSIONE]          decifra in CARTELLA

La copia notturna usa solo la chiave pubblica. Per rileggere servono la chiave
segreta e la sua frase: SENZA, LE COPIE NON SI RECUPERANO. Tieni un altro
esemplare di tutte e due fuori da questo computer.

Nella cartella di destinazione:
  versioni/AAAAMMGG-HHMMSS/dati.tar.gpg   database, config.php, elenco allegati
  versioni/AAAAMMGG-HHMMSS/indice.json    in chiaro: data, conteggi, impronte
  allegati/<id>.gpg                       ogni allegato una volta sola
Restano le ultime versioni e la prima di ogni mese (vedi "giornaliere" e
"mensili" nelle impostazioni). Servono Python 3.9 e GnuPG.
"""
import argparse
import configparser
import contextlib
import datetime as dt
import fcntl
import hashlib
import io
import json
import os
import pathlib
import re
import shlex
import shutil
import sqlite3
import subprocess
import sys
import tarfile
import tempfile
import time

CONF = pathlib.Path(os.environ.get("SNIPPET_OFFSITE_CONF")
                    or pathlib.Path(os.environ.get("XDG_CONFIG_HOME") or "~/.config").expanduser() / "snippet-offsite")
SSH = shlex.split(os.environ.get("SNIPPET_OFFSITE_SSH", "ssh -o BatchMode=yes -o ConnectTimeout=20 -o ServerAliveInterval=15 -o ServerAliveCountMax=4"))
DEFAULT = {"app": "/var/www/html/snippet", "limite_kib": "0", "giornaliere": "14", "mensili": "6"}
AVVISO_GIORNI = 3       # senza copie buone da tanto: avviso sul desktop
PROVA_GIORNI = 90       # ogni quanto ricordare la prova di ripristino
VERSIONE = re.compile(r"\d{8}-\d{6}")
BLOCCO = 1 << 18

# Sul server. SQLite non apre mai il database vero: anche solo per leggerlo
# creerebbe li' accanto i file -wal e -shm, intestati all'utente SSH, e il sito
# potrebbe non riuscire piu' a scrivere. Si copiano in RAM database e -wal come
# semplici file; la coppia e' coerente se durante la copia nessuno dei due e'
# cambiato, altrimenti si riprova.
REMOTO = r"""set -euo pipefail; umask 077
export APP=@APP@
[ -f "$APP/lib.php" ] || { echo "webapp non trovata in $APP" >&2; exit 1; }
T="$(mktemp -d -p /dev/shm 2>/dev/null || mktemp -d)"; export T; trap 'rm -rf -- "$T"' EXIT
conf() { php -r 'define("SNIPPET_NO_SESSION", true); require getenv("APP") . "/lib.php"; echo (string)cfg()[$argv[1]];' -- "$1"; }
DB="$(conf db_path)"; ATT="$(conf attachments_dir)"
[ -r "$DB" ] || { echo "$DB non si puo' leggere: l'utente SSH deve stare nel gruppo del webserver" >&2; exit 1; }
stato() { stat -c '%s %.Y' -- "$DB" "$DB-wal" 2>/dev/null || true; }
quieto() { [ "$(find "$DB" "$DB-wal" -newermt '-1 second' 2>/dev/null | wc -l)" -eq 0 ]; }
for n in $(seq 60); do
  prima="$(stato)"
  if quieto; then
    rm -f "$T/o.db" "$T/o.db-wal"; cat -- "$DB" > "$T/o.db"
    [ ! -s "$DB-wal" ] || cat -- "$DB-wal" > "$T/o.db-wal"
    [ "$prima" != "$(stato)" ] || break
  fi
  [ "$n" -lt 60 ] || { echo "il database cambia di continuo: riprovo piu' tardi" >&2; exit 1; }
  sleep 1
done
php -r '
  $s = new SQLite3(getenv("T") . "/o.db"); $s->enableExceptions(true);
  $s->exec("VACUUM INTO \x27" . SQLite3::escapeString(getenv("T") . "/snippet.db") . "\x27");'
rm -f "$T"/o.db*
for c in "$APP/config.php" "$(dirname "$APP")/config.php"; do
  if [ -r "$c" ]; then cat -- "$c" > "$T/config.php"; break; fi
done
printf '%s' "$ATT" > "$T/cartella"
: > "$T/elenco"
[ ! -d "$ATT" ] || find "$ATT" -type f -printf '%s\t%T@\t%P\0' > "$T/elenco"
tar -C "$T" -cf - $(cd "$T" && ls)
"""


class Guasto(Exception):
    """Qualcosa non va: messaggio per chi legge, senza traccia."""


class Sospetto(Guasto):
    """I dati ricevuti non convincono: avvisare subito."""


def di(*a):
    print(*a, flush=True)


# ---- impostazioni ----------------------------------------------------------
def impostazioni():
    c = configparser.ConfigParser(defaults=DEFAULT, interpolation=None)
    if not c.read(CONF / "impostazioni.ini"):
        raise Guasto("prima serve «prepara»: vedi --help")
    return c["copia"]


@contextlib.contextmanager
def blocco(dest):
    dest.mkdir(parents=True, exist_ok=True, mode=0o700)
    with open(dest / ".lock", "w") as f:
        try:
            fcntl.flock(f, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            raise Guasto("un'altra operazione è in corso") from None
        yield


@contextlib.contextmanager
def in_ram():
    """Cartella privata per i dati in chiaro: in RAM dove si può."""
    base = "/dev/shm" if os.access("/dev/shm", os.W_OK) else None
    with tempfile.TemporaryDirectory(prefix="snippet-", dir=base) as t:
        yield pathlib.Path(t)


# ---- cifratura -------------------------------------------------------------
class Gpg:
    """GnuPG con un portachiavi usa e getta: non tocca quello dell'utente."""

    def __init__(self, casa, frase=None, conf=""):
        self.casa = casa / "gpg"
        self.casa.mkdir(mode=0o700)
        (self.casa / "gpg-agent.conf").write_text("default-cache-ttl 28800\nmax-cache-ttl 28800\n" + conf)
        self.base = ["gpg", "--homedir", str(self.casa), "--quiet", "--yes"]
        if frase is not None:
            f = self.casa / "frase"
            f.write_text(frase)
            f.chmod(0o600)
            self.base += ["--batch", "--pinentry-mode", "loopback", "--passphrase-file", str(f)]
        self.env = dict(os.environ)
        with contextlib.suppress(OSError):
            self.env.setdefault("GPG_TTY", os.ttyname(0))

    def __call__(self, *a, **kw):
        r = subprocess.run([*self.base, *a], env=self.env, **kw)
        if r.returncode:
            raise Guasto("GnuPG non è riuscito (frase sbagliata o operazione annullata?)")
        return r

    def chiudi(self):
        subprocess.run(["gpgconf", "--homedir", str(self.casa), "--kill", "all"], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)

    def cifra(self, sorgente, dove):
        """Da un file aperto a <dove>, senza lasciare a metà. Restituisce (byte letti, impronta del cifrato)."""
        tmp = dove.with_name(dove.name + ".parziale")
        p = subprocess.Popen([*self.base, "--batch", "--no-tty", "--recipient-file", str(CONF / "chiave-pubblica.asc"),
                              "-o", str(tmp), "--encrypt"], stdin=subprocess.PIPE, env=self.env)
        n = 0
        try:
            while b := sorgente.read(BLOCCO):
                p.stdin.write(b)
                n += len(b)
            p.stdin.close()
        except BrokenPipeError:
            pass
        except BaseException:
            p.kill()
            p.wait()
            tmp.unlink(missing_ok=True)
            raise
        if p.wait():
            tmp.unlink(missing_ok=True)
            raise Guasto("cifratura non riuscita")
        h = impronta(tmp)
        with open(tmp, "rb") as f:
            os.fsync(f.fileno())
        tmp.replace(dove)
        return n, h

    @contextlib.contextmanager
    def decifra(self, file):
        """Contenuto in chiaro come file. Se il cifrato è alterato, errore all'uscita."""
        p = subprocess.Popen([*self.base, "--decrypt", str(file)], stdout=subprocess.PIPE, stderr=subprocess.PIPE, env=self.env)
        try:
            yield p.stdout
            while p.stdout.read(BLOCCO):
                pass
        except BaseException:
            p.kill()
            p.communicate()
            raise
        err = p.communicate()[1].decode(errors="replace").strip()
        if p.returncode:
            raise Guasto(f"{file.name}: non si decifra (frase sbagliata o file rovinato)\n{err}")


@contextlib.contextmanager
def gpg_segreto(ram, frase_file):
    segreta = CONF / "chiave-segreta.asc"
    if not segreta.exists():
        raise Guasto(f"manca {segreta}: rimettici la copia della chiave segreta che hai conservato")
    # s2k-count basso: riguarda solo il portachiavi temporaneo in RAM. Quello
    # normale rifarebbe mezzo secondo di calcoli sulla frase per ogni allegato.
    g = Gpg(ram, pathlib.Path(frase_file).read_text().rstrip("\n") if frase_file else None, "s2k-count 65536\n")
    try:
        g("--batch", "--import", str(segreta), stderr=subprocess.DEVNULL)
        yield g
    finally:
        g.chiudi()


def impronta(p):
    h = hashlib.sha256()
    with open(p, "rb") as f:
        while b := f.read(BLOCCO):
            h.update(b)
    return h.hexdigest()


# ---- versioni --------------------------------------------------------------
def versioni(dest):
    d = dest / "versioni"
    return sorted(p.name for p in d.iterdir() if VERSIONE.fullmatch(p.name) and (p / "indice.json").exists()) if d.is_dir() else []


def scegli(dest, quale):
    v = [x for x in versioni(dest) if x.startswith(quale or "")]
    if not v:
        raise Guasto(f"nessuna versione {quale or ''} in {dest}")
    return v[-1]


def indice(dest, v):
    return json.loads((dest / "versioni" / v / "indice.json").read_text())


def quando(v):
    return dt.datetime.strptime(v, "%Y%m%d-%H%M%S")


def da_tenere(tutte, giornaliere, mensili):
    """Le ultime <giornaliere> e la prima di ogni mese per <mensili> mesi."""
    prime = {}
    for v in sorted(tutte):
        prime.setdefault(v[:6], v)
    return set(sorted(tutte)[-giornaliere:]) | set(sorted(prime.values())[-mensili:] if mensili else [])


def ruota(dest, c):
    tutte = versioni(dest)
    tieni = da_tenere(tutte, max(1, c.getint("giornaliere")), c.getint("mensili"))
    for v in tutte:
        if v not in tieni:
            shutil.rmtree(dest / "versioni" / v)
            di(f"tolta la versione {v}")
    # allegati che nessuna versione rimasta usa piu'
    usati = {n for v in tieni for n in indice(dest, v)["file"]}
    for p in (dest / "allegati").iterdir():
        if f"allegati/{p.name}" not in usati:
            p.unlink()


# ---- copia -----------------------------------------------------------------
class Lento(io.RawIOBase):
    """Legge al massimo a <limite> KiB/s: il resto lo fa TCP, che rallenta il server."""

    def __init__(self, f, limite):
        self.f, self.limite, self.n, self.t = f, limite * 1024, 0, time.monotonic()

    def read(self, k=-1):
        if self.limite:
            k = min(k, 32768) if k > 0 else 32768
        b = self.f.read(k)
        self.n += len(b)
        if self.limite:
            time.sleep(max(0, self.t + self.n / self.limite - time.monotonic()))
        return b


@contextlib.contextmanager
def dal_server(c, comando, ingresso=None):
    """Archivio tar prodotto da <comando> sul server, letto mentre arriva."""
    with tempfile.TemporaryFile() as inp, tempfile.TemporaryFile() as err:
        inp.write(ingresso or b"")
        inp.seek(0)
        p = subprocess.Popen([*SSH, c["host"], "bash -c " + shlex.quote(comando)], stdin=inp, stdout=subprocess.PIPE, stderr=err)
        guasto = None
        try:
            with tarfile.open(fileobj=Lento(p.stdout, c.getint("limite_kib")), mode="r|", bufsize=BLOCCO) as t:
                yield t
            while p.stdout.read(BLOCCO):
                pass
        except (tarfile.TarError, EOFError) as e:
            guasto = e
        except BaseException:
            p.kill()
            p.wait()
            raise
        p.stdout.close()
        rc = p.wait()
        err.seek(0)
        testo = err.read().decode(errors="replace").strip()
        if rc or guasto:
            raise Guasto(f"il server non ha consegnato i dati: {testo or guasto or rc}")


def leggi_elenco(b):
    """{id: {percorso, byte, mtime}}. L'id cambia se cambia il file: gli allegati di snippet non si riscrivono mai."""
    out = {}
    for r in b.split(b"\0"):
        if r:
            n, t, p = r.split(b"\t", 2)
            out[hashlib.sha256(r).hexdigest()[:40]] = {"percorso": os.fsdecode(p), "byte": int(n), "mtime": float(t)}
    return out


def esamina(db):
    """(voci, schema, percorsi degli allegati) di un database, dopo averlo controllato."""
    try:
        with contextlib.closing(sqlite3.connect(f"file:{db}?mode=ro&immutable=1", uri=True)) as d:
            esito = d.execute("PRAGMA integrity_check").fetchone()[0]
            if esito != "ok":
                raise Sospetto(f"database rovinato: {esito}")
            return (d.execute("SELECT COUNT(*) FROM entries").fetchone()[0], d.execute("PRAGMA user_version").fetchone()[0],
                    [r[0] for r in d.execute("SELECT path FROM attachments")])
    except sqlite3.Error as e:
        raise Sospetto(f"database illeggibile: {e}") from None


def copia(c, _a):
    dest = pathlib.Path(c["dest"])
    with blocco(dest), in_ram() as ram:
        for d in ("versioni", "allegati"):
            (dest / d).mkdir(exist_ok=True, mode=0o700)
        for p in [*(dest / "versioni").glob(".in-corso*"), *(dest / "allegati").glob("*.parziale")]:
            shutil.rmtree(p) if p.is_dir() else p.unlink()
        g = Gpg(ram)

        # 1. database, configurazione ed elenco degli allegati, nella RAM di qui
        with dal_server(c, REMOTO.replace("@APP@", shlex.quote(c["app"]))) as t:
            for m in t:
                if m.isfile() and m.name in ("snippet.db", "config.php", "cartella", "elenco"):
                    with open(ram / m.name, "wb") as f:
                        shutil.copyfileobj(t.extractfile(m), f)
        if not (ram / "snippet.db").exists() or not (ram / "elenco").exists():
            raise Guasto("dal server è arrivato un archivio incompleto")
        voci, schema, _ = esamina(ram / "snippet.db")
        elenco = leggi_elenco((ram / "elenco").read_bytes())

        # 2. solo gli allegati che qui non ci sono, cifrati mentre arrivano
        tutte = versioni(dest)
        noti = {n: h for v in tutte for n, h in indice(dest, v)["file"].items()}
        file, mancano = {}, {}
        for i, x in elenco.items():
            p = dest / "allegati" / f"{i}.gpg"
            if p.exists():
                file[f"allegati/{p.name}"] = noti.get(f"allegati/{p.name}") or impronta(p)
            else:
                mancano[x["percorso"]] = i
        if mancano:
            dove = shlex.quote(os.fsdecode((ram / "cartella").read_bytes()))
            with dal_server(c, f"exec tar -C {dove} --null --verbatim-files-from -T - -cf -", b"\0".join(map(os.fsencode, mancano)) + b"\0") as t:
                for m in t:
                    i = mancano.get(m.name)
                    if i is None or not m.isfile():
                        continue
                    n, h = g.cifra(t.extractfile(m), dest / "allegati" / f"{i}.gpg")
                    if n != elenco[i]["byte"]:
                        (dest / "allegati" / f"{i}.gpg").unlink()
                        raise Guasto(f"allegato cambiato durante la copia: {m.name}")
                    file[f"allegati/{i}.gpg"] = h
            if len(file) != len(elenco):
                raise Guasto(f"{len(elenco) - len(file)} allegati non sono arrivati")

        # 3. la versione
        ora = dt.datetime.now()
        while (v := ora.strftime("%Y%m%d-%H%M%S")) in tutte:
            ora += dt.timedelta(seconds=1)
        nuova = dest / "versioni" / f".in-corso-{v}"
        nuova.mkdir(mode=0o700)
        (ram / "allegati.json").write_text(json.dumps(elenco))
        with tempfile.TemporaryFile(dir=ram) as f:
            with tarfile.open(fileobj=f, mode="w") as t:
                for n in ("snippet.db", "config.php", "allegati.json"):
                    if (ram / n).exists():
                        t.add(ram / n, n)
            f.seek(0)
            file["dati.tar.gpg"] = g.cifra(f, nuova / "dati.tar.gpg")[1]
        (nuova / "indice.json").write_text(json.dumps({
            "versione": v, "voci": voci, "schema": schema, "allegati": len(elenco),
            "byte": sum(x["byte"] for x in elenco.values()), "file": file}, indent=1))
        nuova.rename(dest / "versioni" / v)
        di(f"copia {v}: {voci} voci, {len(elenco)} allegati ({len(mancano)} nuovi)")

        # 4. rotazione, ma non se il diario si e' svuotato di colpo
        prima = indice(dest, tutte[-1])["voci"] if tutte else 0
        if voci * 2 < prima:
            raise Sospetto(f"le voci sono passate da {prima} a {voci}: ho tenuto anche tutte le versioni di prima")
        ruota(dest, c)
        (dest / "ultimo-errore.txt").unlink(missing_ok=True)
        ricorda_prova(dest)


# ---- avvisi ----------------------------------------------------------------
def notifica(titolo, testo, urgenza="critical"):
    """«critical» resta sullo schermo finche' non la si chiude: solo per i guasti."""
    di(f"{titolo}. {testo}")
    if shutil.which("notify-send"):
        subprocess.run(["notify-send", "-u", urgenza, "-a", "snippet", titolo, testo], check=False)


def ricorda_prova(dest):
    """Una volta alla settimana al massimo, e mai nei primi giorni."""
    p, r = dest / "ultima-prova.txt", dest / ".ricordato"
    da = p.stat().st_mtime if p.exists() else quando(versioni(dest)[0]).timestamp()
    limite = PROVA_GIORNI if p.exists() else 7
    if time.time() - da > limite * 86400 and not (r.exists() and time.time() - r.stat().st_mtime < 7 * 86400):
        r.touch()
        notifica("snippet: prova il ripristino delle copie",
                 f"L'ultima prova è di {int((time.time() - da) / 86400)} giorni fa" if p.exists() else "Non l'hai ancora mai fatto", "normal")


def avvisa(c, _a):
    dest = pathlib.Path(c["dest"])
    e = dest / "ultimo-errore.txt"
    perche = e.read_text() if e.exists() else ""
    v = versioni(dest)
    giorni = (dt.datetime.now() - quando(v[-1])).days if v else None
    testo = "Non c'è ancora nessuna copia" if giorni is None else f"L'ultima copia è di {giorni} giorni fa"
    if giorni is None or giorni >= AVVISO_GIORNI or perche.startswith("Sospetto"):
        notifica("snippet: copia esterna non riuscita", f"{testo}. {perche}")
    else:
        di(f"{testo}: nessun avviso.")


# ---- rilettura -------------------------------------------------------------
def elenco(c, _a):
    dest = pathlib.Path(c["dest"])
    for v in versioni(dest):
        i = indice(dest, v)
        di(f"{v}  {i['voci']} voci  {i['allegati']} allegati  schema {i['schema']}")
    p = dest / "ultima-prova.txt"
    di("ultima prova di ripristino:", p.read_text().strip() if p.exists() else "mai")


def verifica(c, a):
    dest = pathlib.Path(c["dest"])
    v = scegli(dest, a.versione)
    file = indice(dest, v)["file"]
    rotti = []
    for n, h in file.items():
        p = dest / n if n.startswith("allegati/") else dest / "versioni" / v / n
        if not p.exists() or impronta(p) != h:
            rotti.append(n)
    if rotti:
        raise Guasto(f"{v}: {len(rotti)} file mancanti o rovinati: {', '.join(rotti[:5])}")
    di(f"{v}: {len(file)} file integri")


def rileggi(dest, v, g, dove, scrivi):
    """Decifra una versione in <dove>. Con scrivi=False gli allegati si leggono soltanto."""
    with g.decifra(dest / "versioni" / v / "dati.tar.gpg") as f:
        with contextlib.suppress(tarfile.ReadError), tarfile.open(fileobj=f, mode="r|") as t:
            for m in t:
                if m.isfile() and m.name in ("snippet.db", "config.php", "allegati.json"):
                    with open(dove / m.name, "wb") as o:
                        shutil.copyfileobj(t.extractfile(m), o)
    voci, schema, percorsi = esamina(dove / "snippet.db")
    allegati = json.loads((dove / "allegati.json").read_text())
    (dove / "allegati.json").unlink()
    radice = (dove / "attachments").resolve()
    for i, x in allegati.items():
        n, out = 0, None
        if scrivi:
            p = (radice / x["percorso"]).resolve()
            if radice not in p.parents:
                raise Guasto(f"percorso non valido: {x['percorso']}")
            p.parent.mkdir(parents=True, exist_ok=True)
            out = open(p, "wb")
        try:
            with g.decifra(dest / "allegati" / f"{i}.gpg") as f:
                while b := f.read(BLOCCO):
                    n += len(b)
                    if out:
                        out.write(b)
        finally:
            if out:
                out.close()
        if n != x["byte"]:
            raise Guasto(f"{x['percorso']}: {n} byte invece di {x['byte']}")
        if out:
            os.utime(p, (x["mtime"], x["mtime"]))
    persi = sorted(set(percorsi) - {x["percorso"] for x in allegati.values()})
    return voci, schema, len(allegati), persi


def esito(v, r):
    voci, schema, n, persi = r
    di(f"{v}: database integro (schema {schema}), {voci} voci, {n} allegati riletti per intero")
    if persi:
        di(f"attenzione: {len(persi)} allegati citati nel diario non c'erano già sul server: {', '.join(persi[:5])}")


def prova(c, a):
    dest = pathlib.Path(c["dest"])
    with blocco(dest), in_ram() as ram, gpg_segreto(ram, a.frase_file) as g:
        v = scegli(dest, a.versione)
        (ram / "dati").mkdir()
        esito(v, rileggi(dest, v, g, ram / "dati", False))
        (dest / "ultima-prova.txt").write_text(f"{dt.datetime.now():%d/%m/%Y %H:%M}, versione {v}\n")
        di("La copia si può ripristinare.")


def ripristina(c, a):
    dest, dove = pathlib.Path(c["dest"]), pathlib.Path(a.cartella)
    with blocco(dest), in_ram() as ram, gpg_segreto(ram, a.frase_file) as g:
        v = scegli(dest, a.versione)
        dove.mkdir(parents=True, exist_ok=True, mode=0o700)
        if any(dove.iterdir()):
            raise Guasto(f"{dove} non è vuota")
        (dove / "attachments").mkdir()
        esito(v, rileggi(dest, v, g, dove, True))
    di(f"In {dove} ci sono i dati IN CHIARO: cancellali quando hai finito.")
    di("Per rimetterli in esercizio vedi «Ripristinare una copia esterna» nel README.")


# ---- preparazione ----------------------------------------------------------
def prepara(_c, a):
    if (CONF / "chiave-segreta.asc").exists() or (CONF / "chiave-pubblica.asc").exists():
        raise Guasto(f"in {CONF} c'è già una chiave: le copie fatte con quella si leggono solo con quella")
    if subprocess.run([*SSH, a.host, "test -r " + shlex.quote(a.app + "/lib.php")], stdin=subprocess.DEVNULL).returncode:
        raise Guasto(f"non riesco a leggere {a.app} su {a.host} con SSH senza password")
    dest = pathlib.Path(a.dest).expanduser().absolute()
    dest.mkdir(parents=True, exist_ok=True, mode=0o700)
    CONF.mkdir(parents=True, exist_ok=True, mode=0o700)
    with in_ram() as ram:
        g = Gpg(ram, pathlib.Path(a.frase_file).read_text().rstrip("\n") if a.frase_file else None)
        try:
            if not a.frase_file:
                di("Scegli una frase per la chiave delle copie: lunga, e scrivila anche altrove.")
            g("--quick-generate-key", "snippet (copie cifrate)", "default", "default", "never", stderr=subprocess.DEVNULL)
            pub = g("--armor", "--export", stdout=subprocess.PIPE).stdout
            seg = g("--armor", "--export-secret-keys", stdout=subprocess.PIPE).stdout
        finally:
            g.chiudi()
    if b"PRIVATE KEY" not in seg or b"PUBLIC KEY" not in pub:
        raise Guasto("chiave non creata")
    for n, b in (("chiave-segreta.asc", seg), ("chiave-pubblica.asc", pub)):
        (CONF / n).touch(mode=0o600)
        (CONF / n).write_bytes(b)
    c = configparser.ConfigParser(interpolation=None)
    c["copia"] = {**DEFAULT, "host": a.host, "app": a.app, "dest": str(dest), "limite_kib": str(a.limite)}
    with open(CONF / "impostazioni.ini", "w") as f:
        c.write(f)
    di(f"Fatto. Chiave e impostazioni: {CONF}")
    di("Adesso copia chiave-segreta.asc FUORI da questo computer (gestore di password, chiavetta), con la frase.")


UNITA = {
    "snippet-offsite.service": """[Unit]
Description=snippet: copia cifrata dei dati dal server
ConditionPathExists={io}
# rete o server fermi: fino a 4 tentativi, uno ogni 10 minuti
StartLimitIntervalSec=2h
StartLimitBurst=4
OnFailure=snippet-offsite-avviso.service

[Service]
Type=oneshot
ExecStart="{py}" "{io}" copia
TimeoutStartSec=6h
Restart=on-failure
RestartSec=10min
# dati sospetti: riprovare non serve
RestartPreventExitStatus=3
Nice=10
IOSchedulingClass=idle
""",
    "snippet-offsite-avviso.service": """[Unit]
Description=snippet: avviso di copia esterna non riuscita

[Service]
Type=oneshot
ExecStart=-"{py}" "{io}" avvisa
""",
    "snippet-offsite.timer": """[Unit]
Description=snippet: copia cifrata ogni notte

[Timer]
OnCalendar=*-*-* {ora}
# computer spento a quell'ora: la copia parte alla prima accensione
Persistent=true
RandomizedDelaySec=2min

[Install]
WantedBy=timers.target
"""}


def timer(_c, a):
    d = pathlib.Path(os.environ.get("XDG_CONFIG_HOME") or "~/.config").expanduser() / "systemd/user"
    d.mkdir(parents=True, exist_ok=True)
    for n, t in UNITA.items():
        (d / n).write_text(t.format(io=pathlib.Path(__file__).resolve(), py=shutil.which("python3") or sys.executable, ora=a.ora))
    if a.solo_file:
        return
    for x in (["daemon-reload"], ["enable", "--now", "snippet-offsite.timer"]):
        subprocess.run(["systemctl", "--user", *x], check=True)
    di(f"Copia ogni notte alle {a.ora}. Esito: journalctl --user -u snippet-offsite")


def main():
    os.umask(0o077)
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    s = ap.add_subparsers(dest="cosa", required=True, metavar="COMANDO")
    p = s.add_parser("prepara")
    p.add_argument("--host", required=True)
    p.add_argument("--dest", required=True)
    p.add_argument("--app", default=DEFAULT["app"])
    p.add_argument("--limite", type=int, default=0, help="KiB al secondo, 0 = nessun limite")
    p.add_argument("--frase-file", help=argparse.SUPPRESS)
    s.add_parser("copia")
    s.add_parser("elenco")
    s.add_parser("avvisa")
    p = s.add_parser("timer")
    p.add_argument("--ora", default="04:00")
    p.add_argument("--solo-file", action="store_true", help="scrive le unità senza accenderle")
    p = s.add_parser("ripristina")
    p.add_argument("cartella")
    p.add_argument("versione", nargs="?")
    p.add_argument("--frase-file", help=argparse.SUPPRESS)
    for n in ("verifica", "prova"):
        p = s.add_parser(n)
        p.add_argument("versione", nargs="?")
        p.add_argument("--frase-file", help=argparse.SUPPRESS)
    a = ap.parse_args()
    c = None
    try:
        c = None if a.cosa in ("prepara", "timer") else impostazioni()
        {"prepara": prepara, "copia": copia, "elenco": elenco, "avvisa": avvisa, "timer": timer,
         "verifica": verifica, "prova": prova, "ripristina": ripristina}[a.cosa](c, a)
    except (Guasto, OSError) as e:
        testo = ("Sospetto: " if isinstance(e, Sospetto) else "") + str(e)
        if a.cosa == "copia" and c is not None:
            with contextlib.suppress(OSError):
                (pathlib.Path(c["dest"]) / "ultimo-errore.txt").write_text(testo)
        print(f"!! {testo}", file=sys.stderr)
        sys.exit(3 if isinstance(e, Sospetto) else 1)


if __name__ == "__main__":
    main()
