#!/bin/bash
# =============================================================================
# Installa o aggiorna la webapp di snippet su Apache + PHP, con i timer
# notturni di manutenzione e copia di sicurezza. Idempotente.
#
#   sudo bash deploy/install.sh
#
#   APP_DIR=/var/www/html/snippet   dove servire la webapp
#   DATA_DIR=/var/lib/snippet       dati, fuori dalla document root (solo alla
#                                   prima installazione: poi vale config.php)
#   WEB_USER=www-data               utente del webserver
#   DESTDIR=/tmp/prova              installa sotto questa cartella, senza root,
#                                   senza systemd e senza cambiare proprietari
#
# Un aggiornamento rispetta le scelte gia' fatte sul server:
#   - prima copia i dati (bin/snippet_backup.sh) e il codice;
#   - i file nuovi prendono proprietario e gruppo di quelli installati, e le
#     cartelle esistenti tengono i loro permessi;
#   - config.php non si tocca; .htaccess si aggiorna solo se e' ancora quello di
#     una versione precedente, senza modifiche;
#   - Apache si configura solo alla prima installazione: /etc/apache2/
#     conf-available/snippet.conf, che gli fa leggere il .htaccess dell'app;
#   - unita' e timer gia' presenti restano come sono: un timer spento resta
#     spento;
#   - nessun file viene cancellato.
# =============================================================================
set -euo pipefail
umask 022

SRC="$(cd "$(dirname "$0")/.." && pwd)"
DESTDIR="${DESTDIR:-}"
WEB_USER="${WEB_USER:-www-data}"
APP="$DESTDIR${APP_DIR:-/var/www/html/snippet}"
DATA="$DESTDIR${DATA_DIR:-/var/lib/snippet}"

if [ -z "$DESTDIR" ]; then
  [ "$(id -u)" -eq 0 ] || { echo "Esegui con sudo."; exit 1; }
  # i comandi lanciati come WEB_USER ereditano la cartella corrente: se e' una
  # home chiusa agli altri utenti, find e altri si fermano
  cd /
  id "$WEB_USER" >/dev/null 2>&1 || { echo "utente $WEB_USER inesistente: imposta WEB_USER"; exit 1; }
fi
as_web() { if [ -z "$DESTDIR" ]; then runuser -u "$WEB_USER" -- "$@"; else "$@"; fi; }
own() { if [ -z "$DESTDIR" ]; then chown "$@"; fi; }
new_dir() { [ -d "$1" ] || { install -d -m "$2" "$1"; own "$3" "$1"; }; }

# a chi appartiene il codice: a chi appartiene gia', altrimenti a root
OWNER="root:root"
[ ! -f "$APP/lib.php" ] || OWNER="$(stat -c '%U:%G' "$APP/lib.php")"
put() { install -m 0644 "$@"; }
[ -n "$DESTDIR" ] || put() { install -o "${OWNER%:*}" -g "${OWNER#*:}" -m 0644 "$@"; }

# deploy/htaccess.sample delle versioni gia' pubblicate (sha256)
HTACCESS_OLD="774a9ea33f12662ec7aa2cfb27d68166097bdc37f8b217fdaa468c451a16a9e2
cc4177395314dd56e282f9b6ecae0e0db25cac027edc9e3fa5d96618894ee4e1
c29eca2ac281181f59fe53606dc93d7062d37341399ceacbb3e0484f9b0baeb6
6ad830e5e1c9445abc6e01c017da12f9895d2972a15193860c5d2ceede4490d3
ef656bde39efe3414701106afff7d5d96b825f219e6a81446ba0a309310cdf00
a0c2ee613c9573fc980a92c343fb2ee5581c2f9d65aeb2c6120dc3569a896e5a
fc612577c438fcf1b551081bcfa60d27891d0be502079c1b7054fee60223fe61"

FIRST=1; [ ! -f "$APP/lib.php" ] || FIRST=

echo "== 1. Requisiti =="
command -v php >/dev/null || { echo "manca PHP. Su Debian: sudo apt install apache2 libapache2-mod-php php-sqlite3 php-mbstring php-xml php-curl php-zip"; exit 1; }
# shellcheck disable=SC2016
php -r '
  $miss = array_filter(["sqlite3", "mbstring", "dom", "curl", "openssl"], fn($e) => !extension_loaded($e));
  if (PHP_VERSION_ID < 80100) $miss[] = "PHP 8.1 o successivo";
  if ($miss) {
    fwrite(STDERR, "manca: " . implode(", ", $miss) . "\n");
    fwrite(STDERR, "su Debian: sudo apt install apache2 libapache2-mod-php php-sqlite3 php-mbstring php-xml php-curl php-zip\n");
    exit(1);
  }
  $db = new SQLite3(":memory:");
  if (!@$db->exec("CREATE VIRTUAL TABLE t USING fts5(x)")) { fwrite(STDERR, "SQLite senza FTS5\n"); exit(1); }
  echo "   PHP ", PHP_VERSION, ", SQLite ", SQLite3::version()["versionString"], "\n";'

echo "== 2. Copia di quello che c'e' =="
if [ -f "$APP/lib.php" ]; then
  OLD="$DATA/codice-precedente-$(date +%Y%m%d-%H%M%S).tar.gz"
  new_dir "$DATA" 0750 "$WEB_USER:$WEB_USER"
  (umask 077; tar -C "$APP" -czf "$OLD" .)
  echo "   codice: $OLD"
  # lo script nuovo legge la configurazione con il codice di prima, quindi il
  # database viene copiato senza essere stato ancora migrato
  T="$(mktemp -d)"
  install -m 0644 "$SRC/bin/snippet_backup.sh" "$T/"; chmod 0755 "$T"
  as_web env APP_DIR="$APP" bash "$T/snippet_backup.sh" | sed 's/^/   /'
  rm -rf "$T"
else
  echo "   prima installazione"
fi

echo "== 3. File =="
new_dir "$APP" 0755 "$OWNER"
new_dir "$APP/bin" 0755 "$OWNER"
SAME=--no-same-owner; [ -n "$DESTDIR" ] || SAME=--same-owner
# nell'archivio solo i file: con le cartelle, tar cambierebbe i permessi di
# quelle che ci sono gia'
while IFS= read -r d; do new_dir "$APP/$d" 0755 "$OWNER"; done < <(cd "$SRC/webapp" && find . -mindepth 1 -type d | sort)
(cd "$SRC/webapp" && find . -type f ! -path ./config.php ! -path ./.htaccess -print0 \
  | tar --null -T - --owner="${OWNER%:*}" --group="${OWNER#*:}" -cf -) \
  | tar -C "$APP" "$SAME" --no-same-permissions -xf -
put "$SRC/schema.sql" "$APP/schema.sql"
put "$SRC"/bin/*.php "$SRC"/bin/*.sh "$APP/bin/"
echo "   proprietario: $OWNER"
if [ ! -f "$APP/.htaccess" ]; then
  put "$SRC/deploy/htaccess.sample" "$APP/.htaccess"
elif grep -qxF "$(sha256sum < "$APP/.htaccess" | cut -d' ' -f1)" <<< "$HTACCESS_OLD"; then
  put "$SRC/deploy/htaccess.sample" "$APP/.htaccess"
  echo "   .htaccess aggiornato (era quello di una versione precedente, senza modifiche)"
elif ! cmp -s "$SRC/deploy/htaccess.sample" "$APP/.htaccess"; then
  echo "   $APP/.htaccess e' diverso da deploy/htaccess.sample: lasciato com'e', confrontalo"
fi

echo "== 4. Dati e configurazione =="
for d in "$DATA" "$DATA/attachments" "$DATA/logs"; do new_dir "$d" 0750 "$WEB_USER:$WEB_USER"; done
if [ -f "$APP/config.php" ] || [ -f "$(dirname "$APP")/config.php" ]; then
  echo "   config.php gia' presente: lasciato invariato"
else
  sed -e "s#/var/lib/snippet#$DATA#g" \
      -e "s#'CHANGE_ME'#'$(php -r 'echo bin2hex(random_bytes(32));')'#" "$SRC/config.sample.php" > "$APP/config.php"
  chmod 0640 "$APP/config.php"
  own "root:$WEB_USER" "$APP/config.php"
  echo "   creato $APP/config.php (il suo ingest_token va anche nel .env del bot)"
fi

echo "== 5. Database =="
# crea o aggiorna lo schema adesso, non alla prima visita
as_web php "$APP/bin/snippet_maintenance.php" --trash

if [ -n "$DESTDIR" ]; then echo "FATTO (prova in $DESTDIR, senza systemd)."; exit 0; fi

echo "== 6. Timer =="
NEW=()
for u in snippet-maintenance snippet-backup; do
  [ -f "/etc/systemd/system/$u.timer" ] || NEW+=("$u.timer")
  for k in service timer; do
    to="/etc/systemd/system/$u.$k"
    unit="$(sed "s#/var/www/html/snippet#$APP#g; s#^\(User\|Group\)=www-data#\1=$WEB_USER#" "$SRC/deploy/$u.$k.sample")"
    if [ ! -f "$to" ]; then
      printf '%s\n' "$unit" > "$to"
    elif [ "$(cat "$to")" != "$unit" ]; then
      echo "   $to e' diverso dal modello: lasciato com'e'"
    fi
  done
done
systemctl daemon-reload
# si accendono solo i timer appena creati: uno spento a mano resta spento
[ ${#NEW[@]} -eq 0 ] || systemctl enable --now "${NEW[@]}"
for u in snippet-maintenance snippet-backup; do
  echo "   $u.timer: $(systemctl is-enabled "$u.timer" 2>/dev/null || true)"
done
echo "== 7. Apache =="
if ! command -v a2enmod >/dev/null || ! systemctl is-active --quiet apache2; then
  echo "   Apache non e' in funzione qui: configura il webserver come nel README"
else
  CONF=/etc/apache2/conf-available/snippet.conf
  if [ -n "$FIRST" ] && [ ! -e "$CONF" ]; then
    # Debian non legge i .htaccess in /var/www: senza questo le protezioni
    # dell'app e i limiti per gli allegati sarebbero ignorati, in silenzio
    printf '# snippet: scritto da deploy/install.sh\n<Directory "%s">\n    AllowOverride All\n    Require all granted\n</Directory>\n' "$APP" > "$CONF"
    a2enmod -q headers rewrite >/dev/null
    a2enconf -q snippet >/dev/null
    apache2ctl configtest 2>/dev/null || { echo "   la configurazione di Apache ha un errore: apache2ctl configtest"; exit 1; }
    # riavvio e non ricarica: Apache puo' essere partito prima dei moduli di PHP
    systemctl restart apache2
    echo "   .htaccess attivo ($CONF), moduli headers e rewrite accesi"
  fi
  # prova sul campo: un file interno non deve essere raggiungibile
  case "$APP" in /var/www/html/*)
    sleep 1
    # shellcheck disable=SC2016
    if [ "$(php -r '
        $h = @get_headers($argv[1], false, stream_context_create(["http" => ["follow_location" => 0, "timeout" => 5]]));
        echo $h ? substr($h[0], 9, 3) : "";' "http://127.0.0.1/${APP#/var/www/html/}/schema.sql")" = 200 ]; then
      echo "   ATTENZIONE: Apache ignora $APP/.htaccess e i file interni sono pubblici."
      echo "   Servono AllowOverride All per quella cartella e i moduli headers e rewrite (vedi README)."
    fi ;;
  esac
fi
echo "FATTO. Apri la pagina di accesso per creare l'account, se e' la prima volta."
