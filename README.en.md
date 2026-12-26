# snippet

[Italiano](README.md) · **English**

A **self-hosted, private** diary for short thoughts that organises itself. Write
from your phone, on Telegram or on the web, or just speak: snippet works out what
you are talking about, whom you mention and which other entries the thought is
connected to, and gives it back to you as a map, themes, memories and searches
"by meaning". All the analysis runs on your own server: no text and no audio is
sent to external services.

Stack: **PHP 8.1+** and **SQLite** (FTS5) for the web app, **Python 3.11+** for the
Telegram bot and the local ML service (optional: ONNX Runtime + whisper.cpp). No
framework, no database server, no build step. Many of its mechanics are inspired
by [RSSIntel](https://github.com/Indr1d-C0ld/RSSIntel).

> **Language.** The interface, the bot and the command-line messages are in
> Italian only, and the text analysis (stemming, stop words) is made for Italian.
> Entries in other languages are saved and searchable, but automatic tags and
> word-based links will be less accurate.

## What it does

**Writing**
- A message to the bot (or the web form) becomes an entry. Photos, documents and
  **voice notes** are attached; voice notes are **transcribed locally**
  (whisper.cpp) and the text joins the entry, searchable and linked like the rest.
- On the web, **photos, files and recordings** can be added to a new or existing
  entry: with the buttons, by pasting or by dragging. Photos over 2560 px are
  scaled down before upload; with «File» they go through untouched.
- **Share** from another Android app (text, links, photos, documents): with
  snippet installed as an app, the content lands in the writing form and is saved
  when you press Save. It works offline too.
- A Telegram **album** becomes a single entry, with all its photos and captions,
  even if a piece arrives late.
- **Editing a message** in the chat corrects the entry. Only the text that came
  from that message changes: transcriptions, additions and tags stay, and the
  previous version goes into the history. If the entry has been rewritten
  elsewhere in the meantime, the bot asks before replacing it.
- **Replying to a card** in the bot adds (dated) text to that entry, or a note:
  you can pick a thought up again over time.
- Light Markdown: `**bold**`, `*italic*`, lists, quotes, links.
- Directives: title `Title :: text`, `#tag`, `[[123]]` to link, `!data:` (date),
  `!pin`, `!nolink`, `!tag:a, b`, `!umore:bene` (mood), `!luogo:Casa` (place).

**Finding a prompt**

![The Today page with the mood picker and the question of the day, on a phone; the mood trend in the statistics, dark theme; preview of an import from Obsidian](docs/img/spunti.png)

- **Mood**, five faces from awful to great: with an entry or on its own, in one
  tap. The statistics show the trend by week and by day, and the average for
  entries with a given tag, place or person.
- **Place**: typed in or taken from the device («Dove sono»), or by sending a
  location to the bot. You name it once: after that snippet recognises the spot
  within 200 metres. Coordinates are not sent to any external service.
- Entry **templates** to fill in (day, dream, meeting, trip…), which you can change
  or add to. The bot offers them one step at a time.
- **Question of the day**: a hundred built in plus your own, none repeated until
  all have come up, with the answers you gave in the past. It can be turned off;
  in the bot it arrives only if you turn it on (`/notifiche domanda 18:00`).

![An entry with two photos and a recording in progress, on a phone; the same entry saved, with the voice note transcribed, on a computer](docs/img/allegati.png)

**Understanding** (a single pipeline in `webapp/lib_nlp.php`)
- Terms reduced to their root by an **Italian stemmer** (Snowball, pure PHP), so
  different forms of a word count as the same term.
- **TF-IDF keywords** over the whole diary: what sets an entry apart weighs more
  than what appears everywhere.
- **Converging auto-tags**: tags you already have (same root) are reused, and new
  ones are created only for repeated, distinctive terms, so the vocabulary does not
  explode. Duplicates get **merge** suggestions (with permanent aliases).
- **People**: proper names are suggested after saving ("Is Nathan a person?");
  once confirmed, the person is recognised throughout the diary (aliases and
  `#hashtags` too) and gets a page with their timeline.
- Combined **links**: same words (TF-IDF cosine), same meaning (local
  multilingual-e5-small embeddings), shared tags and people.
- **Themes**: groups of strongly connected entries, with an automatic label.
- **Previews of the links** you cite: title and excerpt are saved (against link
  rot), with anti-SSRF protections.

**Finding again**
- One search with filters in the text (`tag:` `persona:` person, `da:` from, `a:`
  to, `tema:` theme, `fonte:` source, `umore:` mood, `luogo:` place) and three
  modes: **words** (FTS5), **meaning** (embeddings), **mixed** (the two rankings
  merged).
- Force-directed map (edges coloured by type, nodes by theme), People and Themes
  pages, statistics with a yearly activity calendar.
- The bot **comes to you**: memories ("a month ago / a year ago you wrote…"), a
  weekly summary, a reminder after a few days of silence (`/notifiche`). With the
  PIN on, while the bot is locked you only get notices without content.
- **Export**: a ZIP in Markdown (one file per entry, YAML metadata, attachments,
  full JSON; readable in Obsidian/Logseq), a printable "book" for a period and its
  PDF (headless Chromium).
- **Import** an Obsidian vault, Markdown notes from other apps or snippet's own
  ZIP, with a preview before anything is written. Dates, tags, titles, mood and
  place come from the metadata or the file name; `[[links]]` between notes become
  links between entries, and the files they cite become attachments. Repeating an
  import does not create duplicates.

**Protecting**

![Login page with the passkey button, on a phone; the Access and security page in the dark theme; freshly generated recovery codes](docs/img/accesso.png)

- **Passkeys**: sign in with the device's fingerprint, face or PIN. Verification is
  pure PHP, with no libraries and no external services. The password remains as a
  fallback.
- Optional **second step**: along with the password you also need a passkey or one
  of ten **recovery codes**, each valid only once.
- **[Android app](app-android/README.en.md)** (in Italian): reads and writes,
  with photos and voice notes, even offline, and locks with your fingerprint. It records
  with the screen off, starts from Quick Settings or a widget and, if you like, reminds
  you to write. It searches by words and by meaning, and has the calendar, tags, people,
  topics and statistics; entries can be edited, with history and trash. On a tablet the
  entry opens next to the list. The APK is among the
  [releases](https://github.com/Indr1d-C0ld/Snippet/releases). A phone is connected with a
  single-use code and disconnected from the site.

  ![The Android app: Today, the diary, an entry with two photos, writing with mood and place](app-android/schermate/telefono.webp)

  ![In the app: search, calendar, statistics](app-android/schermate/ritrovare.webp)

  ![The app on a tablet: the diary on the left, the open entry on the right](app-android/schermate/tablet.webp)

- **Access log**, successes and failures, kept for a year; remembered devices can be
  disconnected one by one or all together. Changing passkeys, codes or password
  requires having recently confirmed your identity.
- Single user; session isolated from other apps on the domain; throttled login;
  "Remember me" with rotating tokens (selector/validator, theft detection); CSRF
  protection, a restrictive `.htaccess` and a CSP that allows no inline scripts.
- Bot restricted to the allowed IDs, with a fixed-window PIN gate.
- Bot API reachable only from loopback, with a bearer token; ML service with no network
  access.

**Reading back**

![Diary with calendar and filters on a computer; the Today page and the diary in the dark theme on a phone](docs/img/quaderno.png)

- **Today**, the home page: quick writing, what you have written during the day,
  memories of the same day (from a week to ten years ago), pinned entries, themes
  on the move.
- A **Diary** to read straight through: text, photos and audio inline, with a
  calendar and one-tap filters (period, pinned, with photos, with audio, archived,
  tags).
- **Quick search** from any page with `/` or `Ctrl+K`: entries, tags, people and
  sections as you type. Arrows to choose, Enter to open.
- Light, dark or automatic **theme**, chosen per device.
- **Accessible**: everything can be reached from the keyboard, fields and images
  have names for screen readers, and text contrast is at least 4.5:1.
- On a phone, a bottom bar with Today, Diary, Write, Search, More. Pixel-art icons
  drawn in code (`lib_icons.php`); no external resources.

**Losing nothing**

![A draft saved on the device, the history of an entry and the bin, on a phone](docs/img/niente-si-perde.png)

- **Drafts**: what you write on the web (entries, edits, notes) is saved on the
  device as you type and found again after a reload or an expired login. It stays on
  that device until you save or discard it, even after logging out: on a computer
  that is not yours, discard it.
- **Offline**, the entry waits with its attachments and is sent by itself, with the
  date you wrote it. A repeated submission does not create duplicates.
- **Recordings** are put safely on the device every 10 seconds: if the page closes
  halfway, what had already been said is still there.
- **History** of every entry: previous versions, word-by-word differences, restore.
  Text you removed stays there until you delete that version.
- If an entry changes elsewhere while you are editing it, snippet tells you and
  shows both versions before overwriting.
- **Bin** for 30 days (`trash_days`), from the web and from the bot (`/cestino`),
  with notes, attachments and history; the same permalink works again.
- **Bot**: every message is written to disk before it is sent. If the web app is
  down, the bot tells you, retries by itself (even after a restart) and confirms.
- Daily **backup** of database and attachments, and one before every schema update.
- **Encrypted copy on another computer**, every night, with a restore test and a
  warning if it stops. Whoever finds the copy cannot read it.

## Installation

On **Debian 12 or 13** (or derivatives) with Apache. You need PHP 8.1 or later and
SQLite with FTS5, which Debian's packages already have.

```bash
sudo apt install git apache2 libapache2-mod-php php-sqlite3 php-mbstring php-xml php-curl php-zip
git clone https://github.com/Indr1d-C0ld/Snippet.git snippet && cd snippet
sudo bash deploy/install.sh            # APP_DIR=, DATA_DIR=, WEB_USER= to change the paths
```

Then open `http://server-address/snippet/`: the first time, the page asks you to
create the only account. **Do it right away**: until the account exists, anyone who
can reach the page can create it.

**HTTPS.** Without it, writing and reading work, but the browser does not allow
passkeys, voice recording, location or offline use. With a domain name pointing to
the server:

```bash
sudo apt install certbot python3-certbot-apache
sudo certbot --apache -d diary.example.org
```

**To update**, from the same folder: `git pull`, then `sudo bash deploy/install.sh`
again. It first backs up data and code; it keeps file owners and permissions,
`config.php`, existing systemd units and disabled timers; it updates `.htaccess`
only if you have not modified it. The Apache configuration is written only the
first time (`/etc/apache2/conf-available/snippet.conf`).

<details>
<summary>Manual installation, or another web server</summary>

```bash
# 1. The app: the contents of webapp/, plus bin/ and schema.sql
sudo cp -r webapp /var/www/html/snippet
sudo cp -r bin schema.sql /var/www/html/snippet/

# 2. Configuration: set at least ingest_token
sudo cp config.sample.php /var/www/html/snippet/config.php
sudo chown root:www-data /var/www/html/snippet/config.php && sudo chmod 640 /var/www/html/snippet/config.php
sudo nano /var/www/html/snippet/config.php

# 3. Data folders, outside the document root
sudo install -d -o www-data -g www-data -m 750 /var/lib/snippet /var/lib/snippet/attachments /var/lib/snippet/logs

# 4. Apache: protections and limits live in .htaccess, which Debian ignores by default
sudo cp deploy/htaccess.sample /var/www/html/snippet/.htaccess
printf '<Directory /var/www/html/snippet>\n    AllowOverride All\n</Directory>\n' | sudo tee /etc/apache2/conf-available/snippet.conf
sudo a2enmod headers rewrite && sudo a2enconf snippet && sudo systemctl restart apache2
```

The database is created on the first visit. With PHP-FPM you also need a `.user.ini`
file in the app folder, with `upload_max_filesize = 25M` and `post_max_size = 105M`.
With another web server, translate the rules in `deploy/htaccess.sample`. To check:
`…/snippet/schema.sql` must answer 403.

</details>

### ML service (optional)

Search by meaning, semantic links, voice note transcription.

```bash
sudo apt install ffmpeg curl git cmake g++ make python3-venv
sudo bash ml/deploy/install-ml.sh      # downloads packages and models, builds whisper.cpp
# then in config.php:  'ml_url' => 'http://127.0.0.1:8765', 'ml_token' => '<ML_TOKEN from /opt/snippet-ml/.env>'
```

Models: quantised multilingual-e5-small ONNX (≈135 MB) and Whisper **small**
(488 MB, the default: on a busy i7-4770TE it transcribes 44 s of audio in 37 s).
Turbo (`WHISPER_MODEL=ggml-large-v3-turbo-q5_0.bin`) is more accurate with names but
3–5 times slower; `ml/.env.example` has the measurements. Transcription runs in the
background at low priority either way.

### Telegram bot

1. Create the bot with [@BotFather](https://t.me/BotFather), which gives you the
   `BOT_TOKEN`. [@userinfobot](https://t.me/userinfobot), for example, tells you your
   own numeric ID.
2. Fill in `bot/.env`: `BOT_TOKEN`, `ALLOWED_IDS` (your ID), `INGEST_TOKEN` (the same
   `ingest_token` as in `/var/www/html/snippet/config.php`), `PUBLIC_BASE_URL`;
   optionally `SNIPPET_PIN`, `ML_URL` and `ML_TOKEN`.
3. Install it and tie your ID to the web account:

```bash
sudo apt install python3-venv
cp bot/.env.example bot/.env && nano bot/.env
sudo bash bot/deploy/install-bot.sh                # /opt/snippet-bot + systemd service; also to update
sudo -u www-data php /var/www/html/snippet/bin/snippet_tg.php --allow <tg_user_id> <web_username>
```

Messages waiting for delivery are in `/var/lib/snippet-bot/in-attesa`
(`StateDirectory=` in the systemd unit). An `.abbandonato` file is a message that
could not be delivered for a week: the bot reports it and does not delete it. The
code and `.env` in `/opt/snippet-bot` belong to root: the service can only read them.

When a version changes both the web app and the bot, update the web app first.

### Maintenance and backups

On the first installation `deploy/install.sh` enables two nightly timers:
`snippet-backup` (03:30) and `snippet-maintenance` (04:30). By hand:
`deploy/snippet-*.{service,timer}.sample` into `/etc/systemd/system/`, without
`.sample`. If another system already takes care of backups, run
`sudo systemctl disable --now snippet-backup.timer`: updates do not turn it back on.

Backups are in `backups/` next to the database (`BACKUP_DIR`, `KEEP=14`). To restore
one: stop the bot and the web server, put `snippet.db` and `attachments/` back in
place, remove `snippet.db-wal` and `snippet.db-shm`. They are on the same disk: to
survive a failure you also need the external copy, below. A permanently deleted entry
stays in the backups until they rotate, and in the `snippet.prima-di-v*.db` copy made
before an update, which you can delete once everything is fine.

### Encrypted copy on another computer

`bin/snippet_offsite.py` runs on the computer that **receives** the copy, not on the
server. It connects over SSH, reads the database, the attachments and `config.php`,
and stores them encrypted with GnuPG. It installs nothing on the server and does not
need root there: the SSH user only has to log in without a password and be able to
read the data (for example by being in the `www-data` group). It needs Linux, Python
3.9 and GnuPG.

```bash
python3 bin/snippet_offsite.py prepara --host myserver --dest ~/snippet-copies   # creates the key, asks for a passphrase
python3 bin/snippet_offsite.py copia          # the first copy
python3 bin/snippet_offsite.py prova          # decrypts it and checks it in full
python3 bin/snippet_offsite.py timer          # from now on, every night at 4:00
```

**The key.** The nightly run uses only the public half. Reading the copies back takes
`~/.config/snippet-offsite/chiave-segreta.asc` and its passphrase: if you lose them,
the copies cannot be recovered. Keep another copy of the key away from that computer,
for example in a password manager.

**What is kept.** The last 14 versions and the first of each month for 6 months
(`impostazioni.ini`, in the same folder as the key). Attachments travel and are
stored only once. A permanently deleted entry stays in the copies until they rotate.
`--limite 500` in `prepara` limits the network to 500 KiB/s.

**Checks.** Before accepting a copy it verifies the database. If entries have dropped
by more than half, it warns you and does not delete old versions. On the desktop it
also warns you if no copy has succeeded for 3 days. If there has been no restore test
for 90 days it reminds you, at most once a week. `verifica` checks the files without
needing the key; `elenco` lists the versions. The folder can also be copied to online
storage: only dates, counts and hashes of the encrypted files are in clear.

#### Restoring an external copy

```bash
python3 bin/snippet_offsite.py ripristina ~/restore            # or: ripristina ~/restore 20261225
rsync -a ~/restore/ myserver:restore/
```

Then on the server, with snippet already installed (`deploy/install.sh`):

```bash
sudo systemctl stop snippet-bot apache2
sudo rm -f /var/lib/snippet/snippet.db-wal /var/lib/snippet/snippet.db-shm
sudo install -o www-data -g www-data -m 0640 restore/snippet.db /var/lib/snippet/snippet.db
sudo rsync -a --chown=www-data:www-data restore/attachments/ /var/lib/snippet/attachments/
sudo install -o root -g www-data -m 0640 restore/config.php /var/www/html/snippet/config.php
sudo systemctl start apache2 snippet-bot
```

When you are done, delete both `restore` folders: they contain the diary in clear.
The bot's `.env` file is not in the copy.

### Passkeys, HTTPS and emergency access

Passkeys need HTTPS and PHP's `openssl` module, and are valid only for the domain name
they were created on: if the domain changes, sign in with the password and create new
ones. `deploy/htaccess.sample` contains the HSTS line, commented out: it applies to
the whole domain and all its ports, so enable it only if nothing else there answers
over HTTP.

If you can no longer get in, from the server:

```bash
sudo -u www-data php /var/www/html/snippet/bin/snippet_access.php --status          # passkeys, codes, latest logins
sudo -u www-data php /var/www/html/snippet/bin/snippet_access.php --password-only   # turns the second step off
sudo -u www-data php /var/www/html/snippet/bin/snippet_access.php --new-password    # new password, closes all sessions
```

### Importing a large archive

On the web you can import up to 25 MB per file. Beyond that, from the server:

```bash
sudo -u www-data php /var/www/html/snippet/bin/snippet_import.php /path/to/vault          # preview only
sudo -u www-data php /var/www/html/snippet/bin/snippet_import.php --yes /path/to/vault    # import
```

It accepts folders, ZIPs and single files, readable by the `www-data` user. ZIPs need
PHP's `zip` module. Either all the entries go in or none do. Limits: nested tags become
simple ones (`#a/b` → `#a-b`), and YAML fields snippet does not know are reported and
not imported.

### Tests

```bash
php tests/run.php                  # logic: temporary DB, no real data touched
python3 tests/test_http.py         # pages and API on a temporary instance (php -S)
python3 tests/test_bot_offline.py  # the bot when the network, web app or Telegram do not answer
python3 tests/test_offsite.py      # encrypted copy and restore, with throwaway keys
BOT_API_URL=... INGEST_URL=... INGEST_TOKEN=... python3 tests/bot_harness.py   # against a test instance
```

## Components

| Path | Role |
|---|---|
| `webapp/` | the web app: one file per page (`today.php`, `diary.php`, `compose.php`, `search.php`…), shared code in `lib_*.php` |
| `webapp/lib.php` · `migrations.php` | configuration, database, session, users; numbered migrations (`PRAGMA user_version`) |
| `webapp/lib_nlp.php` · `lib_stem.php` · `lib_search.php` | text analysis pipeline, Italian stemmer, search engine |
| `webapp/lib_access.php` · `lib_passkey.php` · `security.php` | second step, codes, devices, access log; passkeys (WebAuthn) |
| `webapp/assets/` · `sw.js` | look and themes, drafts, offline queue, recorder, on-device storage |
| `webapp/app.php` | API for the Android app, with one token per phone |
| `app-android/` | native Android app (Kotlin, Jetpack Compose) |
| `webapp/api/` | local endpoints (bearer token) for the bot |
| `bot/snippet_bot.py` | Telegram bot: capture, browsing, editing, transcription, notifications |
| `ml/snippet_ml.py` | local service: `/embed` (e5-small ONNX) and `/transcribe` (whisper.cpp) |
| `bin/` | nightly maintenance, backups, encrypted external copy, import, emergency access |
| `deploy/` · `bot/deploy/` · `ml/deploy/` | `.htaccess`, systemd units and timers, installation scripts |
| `tests/` · `.github/workflows/test.yml` | automated tests, also run by GitHub on every push |

The [Italian README](README.md#componenti) lists every file.

## Configuration (`config.php`)

| Key | Meaning |
|---|---|
| `db_path` · `attachments_dir` · `log_dir` | data paths, outside the document root |
| `ingest_token` · `ingest_allow_ip` · `ingest_bootstrap_from` | the bot's access to the local API |
| `session_name` · `session_cookie_path` | isolates the session from other apps on the domain |
| `trash_days` | days in the bin (30) |
| `keywords_per_entry` · `autotags_new_per_entry` | keywords per entry; *new* automatic tags per entry |
| `link_min_score` · `correlate_max_links` | minimum affinity (0–1) and maximum number of automatic links |
| `ml_url` · `ml_token` · `ml_embed_model` | local ML service (empty = off) |
| `semantic_floor` · `semantic_query_k` | thresholds for affinity of meaning between entries and in search |
| `link_fetch` | previews of cited links (`false` = never go online) |
| `chromium_bin` | where to look for Chromium for the book's PDF |
| `timezone` · `site_name` | display time zone (the DB is in UTC), name in the header |

## Licence

GPL-3.0-or-later: see [`LICENSE`](LICENSE).
