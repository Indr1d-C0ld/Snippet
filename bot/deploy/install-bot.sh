#!/bin/bash
# =============================================================================
# Installa o aggiorna il bot Telegram di snippet in /opt/snippet-bot come
# servizio systemd. Idempotente: il .env gia' presente non viene toccato.
#
#   sudo bash bot/deploy/install-bot.sh
#
# Codice, venv e .env sono di root: il servizio li legge ma non puo' modificarli.
# Scrive solo in /var/lib/snippet-bot (StateDirectory).
#
# Il .env si prende da bot/.env (vedi bot/.env.example) alla prima installazione.
# =============================================================================
set -euo pipefail
umask 022

SRC="$(cd "$(dirname "$0")/.." && pwd)"          # .../bot
OPT="/opt/snippet-bot"
SVCUSER="snippet-bot"
UNIT="/etc/systemd/system/snippet-bot.service"

[ "$(id -u)" -eq 0 ] || { echo "Esegui con sudo."; exit 1; }
[ -f "$SRC/snippet_bot.py" ] || { echo "sorgente non trovata: $SRC"; exit 1; }
[ -f "$OPT/.env" ] || [ -f "$SRC/.env" ] || { echo "manca $SRC/.env: copialo da .env.example e compilalo"; exit 1; }
python3 -c 'import sys; sys.exit(sys.version_info < (3, 11))' || { echo "serve Python 3.11 o successivo"; exit 1; }
python3 -c 'import sys, ast; ast.parse(open(sys.argv[1], encoding="utf-8").read())' "$SRC/snippet_bot.py"

echo "== 1. Utente e file =="
id "$SVCUSER" >/dev/null 2>&1 || useradd -r -s /usr/sbin/nologin -d "$OPT" "$SVCUSER"
install -d -o root -g "$SVCUSER" -m 0750 "$OPT"
if [ -f "$OPT/snippet_bot.py" ] && ! cmp -s "$SRC/snippet_bot.py" "$OPT/snippet_bot.py"; then
  cp -p "$OPT/snippet_bot.py" "$OPT/snippet_bot.py.precedente"
  echo "   versione di prima in $OPT/snippet_bot.py.precedente"
fi
install -o root -g "$SVCUSER" -m 0644 "$SRC/snippet_bot.py" "$SRC/requirements.txt" "$OPT/"

echo "== 2. .env =="
if [ -f "$OPT/.env" ]; then
  echo "   $OPT/.env gia' presente: lasciato invariato"
else
  install -o root -g "$SVCUSER" -m 0640 "$SRC/.env" "$OPT/.env"
  echo "   copiato da $SRC/.env"
fi
chown "root:$SVCUSER" "$OPT/.env"; chmod 0640 "$OPT/.env"

echo "== 3. venv =="
[ -x "$OPT/venv/bin/python" ] || python3 -m venv "$OPT/venv"
"$OPT/venv/bin/pip" -q install -r "$OPT/requirements.txt"
"$OPT/venv/bin/python" -c "import requests" && echo "   dipendenze ok"
chown -Rh "root:$SVCUSER" "$OPT/venv"; chmod -R go-w "$OPT/venv"

echo "== 4. systemd =="
if [ -f "$UNIT" ] && ! cmp -s "$SRC/deploy/snippet-bot.service.sample" "$UNIT"; then
  cp -p "$UNIT" "$UNIT.precedente"
  echo "   unita' di prima in $UNIT.precedente"
fi
install -m 0644 "$SRC/deploy/snippet-bot.service.sample" "$UNIT"
systemctl daemon-reload
systemctl enable snippet-bot.service >/dev/null
SINCE="$(date +%s)"
systemctl restart snippet-bot.service
sleep 3
if journalctl -u snippet-bot --since "@$SINCE" --no-pager 2>/dev/null | grep -q "rifiuta BOT_TOKEN"; then
  echo "Il servizio e' partito, ma Telegram rifiuta BOT_TOKEN: correggilo in $OPT/.env, poi"
  echo "  sudo systemctl restart snippet-bot"; exit 1
elif systemctl is-active --quiet snippet-bot.service; then
  echo "FATTO. Il bot e' in funzione. Log: journalctl -u snippet-bot -f"
else
  echo "Il servizio non e' partito:"; journalctl -u snippet-bot -n 20 --no-pager; exit 1
fi
