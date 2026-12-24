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
# config.php e .htaccess gia' presenti non vengono toccati. Prima di un
# aggiornamento si copiano i dati (bin/snippet_backup.sh) e il codice; nessun
# file viene cancellato.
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
  id "$WEB_USER" >/dev/null 2>&1 || { echo "utente $WEB_USER inesistente: imposta WEB_USER"; exit 1; }
fi
as_web() { if [ -z "$DESTDIR" ]; then runuser -u "$WEB_USER" -- "$@"; else "$@"; fi; }
own() { if [ -z "$DESTDIR" ]; then chown "$@"; fi; }

echo "== 1. Requisiti =="
# shellcheck disable=SC2016
php -r '
  $miss = array_filter(["sqlite3", "mbstring", "dom", "curl"], fn($e) => !extension_loaded($e));
  if (PHP_VERSION_ID < 80100) $miss[] = "PHP 8.1 o successivo";
  if ($miss) { fwrite(STDERR, "manca: " . implode(", ", $miss) . "\n"); exit(1); }
  $db = new SQLite3(":memory:");
  if (!@$db->exec("CREATE VIRTUAL TABLE t USING fts5(x)")) { fwrite(STDERR, "SQLite senza FTS5\n"); exit(1); }
  echo "   PHP ", PHP_VERSION, ", SQLite ", SQLite3::version()["versionString"], "\n";'

echo "== 2. Copia di quello che c'e' =="
if [ -f "$APP/lib.php" ]; then
  OLD="$DATA/codice-precedente-$(date +%Y%m%d-%H%M%S).tar.gz"
  install -d -m 0750 "$DATA"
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
install -d -m 0755 "$APP" "$APP/bin"
tar -C "$SRC/webapp" --exclude=config.php --exclude=.htaccess -cf - . | tar -C "$APP" --no-same-owner --no-same-permissions -xf -
install -m 0644 "$SRC/schema.sql" "$APP/schema.sql"
install -m 0644 "$SRC"/bin/*.php "$SRC"/bin/*.sh "$APP/bin/"
if [ ! -f "$APP/.htaccess" ]; then
  install -m 0644 "$SRC/deploy/htaccess.sample" "$APP/.htaccess"
elif ! cmp -s "$SRC/deploy/htaccess.sample" "$APP/.htaccess"; then
  echo "   $APP/.htaccess e' diverso da deploy/htaccess.sample: lasciato com'e', confrontalo"
fi

echo "== 4. Dati e configurazione =="
install -d -m 0750 "$DATA" "$DATA/attachments" "$DATA/logs"
own "$WEB_USER:$WEB_USER" "$DATA" "$DATA/attachments" "$DATA/logs"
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
for u in snippet-maintenance snippet-backup; do
  for k in service timer; do
    to="/etc/systemd/system/$u.$k"
    new="$(sed "s#/var/www/html/snippet#$APP#g; s#^\(User\|Group\)=www-data#\1=$WEB_USER#" "$SRC/deploy/$u.$k.sample")"
    if [ -f "$to" ] && [ "$(cat "$to")" != "$new" ]; then cp -p "$to" "$to.precedente"; echo "   di prima: $to.precedente"; fi
    printf '%s\n' "$new" > "$to"
  done
done
systemctl daemon-reload
systemctl enable --now snippet-maintenance.timer snippet-backup.timer
systemctl list-timers 'snippet-*' --no-pager
echo "FATTO. Apri la pagina di accesso per creare l'account, se e' la prima volta."
