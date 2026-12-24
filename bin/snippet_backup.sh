#!/bin/bash
# =============================================================================
# snippet - copia di sicurezza locale di database e allegati.
#
#   bash bin/snippet_backup.sh            (come l'utente del webserver)
#
# Ogni esecuzione crea <BACKUP_DIR>/AAAA-MM-GG_HHMMSS/ con:
#   snippet.db      copia coerente (VACUUM INTO da una connessione in sola
#                   lettura, che vede anche le scritture ancora nel WAL),
#                   riaperta e controllata prima di tenerla
#   attachments/    gli allegati; quelli gia' presenti nella copia precedente
#                   sono hard link, quindi non occupano altro spazio
# e tiene le ultime KEEP. Una copia non riuscita non tocca quelle vecchie.
#
#   APP_DIR      cartella della webapp (default: quella che contiene bin/)
#   BACKUP_DIR   default: cartella "backups" accanto al database
#   KEEP         quante copie tenere (default 14)
#
# Per ripristinare: fermare bot e webserver, copiare snippet.db e attachments/
# al loro posto, togliere gli eventuali snippet.db-wal e snippet.db-shm.
# Protegge da errori e guasti del software, non dalla rottura del disco: per
# quella la cartella va copiata anche altrove.
# =============================================================================
set -euo pipefail
umask 077

HERE="$(cd "$(dirname "$0")/.." && pwd)"
APP="${APP_DIR:-$HERE}"; [ -f "$APP/webapp/lib.php" ] && APP="$APP/webapp"
[ -f "$APP/lib.php" ] || { echo "webapp non trovata in $APP: imposta APP_DIR" >&2; exit 1; }
export APP
# shellcheck disable=SC2016
conf() {  # conf <chiave>: valore da config.php, letto come lo legge la webapp
  php -r 'define("SNIPPET_NO_SESSION", true); require getenv("APP") . "/lib.php"; echo (string)(cfg()[$argv[1]] ?? "");' -- "$1"
}

DB="$(conf db_path)"
ATT="$(conf attachments_dir)"
[ -f "$DB" ] || { echo "database non trovato: $DB" >&2; exit 1; }
BACKUP_DIR="${BACKUP_DIR:-$(dirname "$DB")/backups}"
KEEP="${KEEP:-14}"
[[ "$KEEP" =~ ^[1-9][0-9]*$ ]] || { echo "KEEP non valido: $KEEP" >&2; exit 1; }
mkdir -p "$BACKUP_DIR"
# da qui in poi si lavora dentro: la cartella da cui lo script e' stato lanciato
# puo' essere chiusa a questo utente, e find si fermerebbe
cd "$BACKUP_DIR"; BACKUP_DIR="$PWD"

NAME="$(date +%Y-%m-%d_%H%M%S)"
[ ! -e "$BACKUP_DIR/$NAME" ] || { sleep 1; NAME="$(date +%Y-%m-%d_%H%M%S)"; }
TMP="$BACKUP_DIR/.incompleta-$NAME"
PREV="$(find "$BACKUP_DIR" -mindepth 1 -maxdepth 1 -type d -name '20??-??-??_??????' | sort | tail -n 1)"
trap 'rm -rf -- "$TMP"' EXIT
mkdir "$TMP"

# --- database ---
# shellcheck disable=SC2016
SRC="$DB" DST="$TMP/snippet.db" php -r '
  $s = new SQLite3(getenv("SRC"), SQLITE3_OPEN_READONLY);
  $s->enableExceptions(true); $s->busyTimeout(30000);
  $n = (int)$s->querySingle("SELECT COUNT(*) FROM entries");
  $s->exec("VACUUM INTO \x27" . SQLite3::escapeString(getenv("DST")) . "\x27");
  $c = new SQLite3(getenv("DST"), SQLITE3_OPEN_READONLY);
  $c->enableExceptions(true);
  $ok = (string)$c->querySingle("PRAGMA integrity_check");
  $m = (int)$c->querySingle("SELECT COUNT(*) FROM entries");
  if ($ok !== "ok" || $m < $n) { fwrite(STDERR, "copia del database non valida: $ok, $m voci su $n\n"); exit(1); }
  echo "database: $m voci\n";'

# --- allegati --- (dopo il database: un file in piu' non fa danni, uno in meno si')
mkdir "$TMP/attachments"
if [ -d "$ATT" ]; then
  if command -v rsync >/dev/null; then
    LINK=(); [ -n "$PREV" ] && LINK=(--link-dest="$PREV/attachments/")
    rsync -a "${LINK[@]}" "$ATT/" "$TMP/attachments/"
  else
    cp -a "$ATT/." "$TMP/attachments/"
  fi
fi
echo "allegati: $(find "$TMP/attachments" -type f | wc -l) file"

mv -T "$TMP" "$BACKUP_DIR/$NAME"
trap - EXIT

# --- rotazione --- (solo cartelle con il nome che questo script assegna)
find "$BACKUP_DIR" -mindepth 1 -maxdepth 1 -type d -name '20??-??-??_??????' | sort | head -n -"$KEEP" \
  | while IFS= read -r old; do rm -rf -- "$old"; echo "rimossa la copia $(basename "$old")"; done
echo "copia pronta: $BACKUP_DIR/$NAME ($(du -sh "$BACKUP_DIR/$NAME" | cut -f1))"
