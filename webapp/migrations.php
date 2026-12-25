<?php
declare(strict_types=1);

/**
 * snippet - migrazioni di schema, applicate da db_migrate() (lib.php).
 *
 * Chiave = versione di destinazione (PRAGMA user_version), valore = SQL o
 * callable(SQLite3). Ogni passo gira nella sua transazione e NON va mai
 * modificato dopo il rilascio: le correzioni si fanno con un passo nuovo.
 * schema.sql resta la base (versione 1).
 */

return [

  // 1 - base: schema.sql e' idempotente (CREATE ... IF NOT EXISTS). Sui DB
  //     nati prima delle migrazioni (user_version = 0) crea le tabelle che
  //     all'epoca nascevano "al volo" (login_throttle) e allinea tutto.
  1 => static function (SQLite3 $db): void {
    $p = schema_path();
    if ($p === null) return;
    // schema.sql imposta journal_mode, vietato dentro una transazione
    $sql = preg_replace('/^\s*PRAGMA\s+journal_mode\s*=\s*\w+\s*;\s*$/mi', '', (string)file_get_contents($p));
    $db->exec((string)$sql);
  },

  // 2 - kv: impostazioni e stato persistente (notifiche del bot, ecc.).
  2 => "
    CREATE TABLE IF NOT EXISTS kv (
      key        TEXT PRIMARY KEY,
      value      TEXT NOT NULL,
      updated_at TEXT NOT NULL DEFAULT (datetime('now'))
    );
  ",

  // 3 - analisi del testo: termini stemmizzati (base del TF-IDF), punteggio
  //     delle keyword, persone, temi (cluster), vettori semantici.
  3 => "
    CREATE TABLE IF NOT EXISTS entry_terms (
      entry_id INTEGER NOT NULL REFERENCES entries(id) ON DELETE CASCADE,
      stem     TEXT NOT NULL,
      form     TEXT NOT NULL,              -- forma piu' frequente nella voce
      tf       INTEGER NOT NULL,
      PRIMARY KEY (entry_id, stem)
    ) WITHOUT ROWID;
    CREATE INDEX IF NOT EXISTS idx_entry_terms_stem ON entry_terms(stem);

    ALTER TABLE entry_keywords ADD COLUMN stem  TEXT;
    ALTER TABLE entry_keywords ADD COLUMN score REAL NOT NULL DEFAULT 0;
    CREATE INDEX IF NOT EXISTS idx_kw_stem ON entry_keywords(stem);

    CREATE TABLE IF NOT EXISTS persons (
      id         INTEGER PRIMARY KEY AUTOINCREMENT,
      name       TEXT NOT NULL UNIQUE COLLATE NOCASE,
      aliases    TEXT NOT NULL DEFAULT '',  -- separati da virgola
      note       TEXT,
      created_at TEXT NOT NULL DEFAULT (datetime('now'))
    );
    CREATE TABLE IF NOT EXISTS entry_persons (
      entry_id  INTEGER NOT NULL REFERENCES entries(id) ON DELETE CASCADE,
      person_id INTEGER NOT NULL REFERENCES persons(id) ON DELETE CASCADE,
      mentions  INTEGER NOT NULL DEFAULT 1,
      PRIMARY KEY (entry_id, person_id)
    ) WITHOUT ROWID;
    CREATE INDEX IF NOT EXISTS idx_entry_persons_p ON entry_persons(person_id);
    -- nomi propri candidati scartati dall'utente (non riproporli)
    CREATE TABLE IF NOT EXISTS entity_ignore (
      name     TEXT PRIMARY KEY COLLATE NOCASE,
      added_at TEXT NOT NULL DEFAULT (datetime('now'))
    );

    CREATE TABLE IF NOT EXISTS clusters (
      id         INTEGER PRIMARY KEY,
      label      TEXT NOT NULL,
      size       INTEGER NOT NULL,
      terms      TEXT NOT NULL DEFAULT '',  -- termini caratterizzanti, csv
      updated_at TEXT NOT NULL DEFAULT (datetime('now'))
    );
    ALTER TABLE entries ADD COLUMN cluster INTEGER;

    CREATE TABLE IF NOT EXISTS entry_vectors (
      entry_id   INTEGER PRIMARY KEY REFERENCES entries(id) ON DELETE CASCADE,
      model      TEXT NOT NULL,
      dim        INTEGER NOT NULL,
      vec        BLOB NOT NULL,             -- float32 little-endian, normalizzato
      text_hash  TEXT NOT NULL,             -- per sapere quando ricalcolarlo
      updated_at TEXT NOT NULL DEFAULT (datetime('now'))
    );
  ",

  // 4 - bot: stato della trascrizione dei vocali, anteprime dei link.
  4 => "
    ALTER TABLE attachments ADD COLUMN transcript_status TEXT;  -- pending|done|error
    CREATE TABLE IF NOT EXISTS link_previews (
      id          INTEGER PRIMARY KEY AUTOINCREMENT,
      entry_id    INTEGER NOT NULL REFERENCES entries(id) ON DELETE CASCADE,
      url         TEXT NOT NULL,
      status      TEXT NOT NULL DEFAULT 'pending',  -- pending|ok|error
      title       TEXT,
      description TEXT,
      site        TEXT,
      excerpt     TEXT,                    -- testo principale (copia anti link-rot)
      error       TEXT,
      fetched_at  TEXT,
      UNIQUE(entry_id, url)
    );
    CREATE INDEX IF NOT EXISTS idx_link_previews_status ON link_previews(status);
  ",

  // 5 - web: accesso persistente (\"Ricordami\"). Il cookie porta
  //     selector:validator; nel DB c'e' solo l'hash del validator.
  5 => "
    CREATE TABLE IF NOT EXISTS auth_tokens (
      id             INTEGER PRIMARY KEY AUTOINCREMENT,
      selector       TEXT NOT NULL UNIQUE,
      validator_hash TEXT NOT NULL,
      user_id        INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
      user_agent     TEXT,
      ip             TEXT,
      created_at     TEXT NOT NULL DEFAULT (datetime('now')),
      last_used_at   TEXT,
      expires_at     TEXT NOT NULL
    );
  ",

  // 6 - alias dei tag: un tag fuso in un altro diventa un alias, cosi' ne'
  //     l'auto-tagging ne' un #hashtag scritto a mano lo fanno rinascere.
  6 => "
    CREATE TABLE IF NOT EXISTS tag_aliases (
      alias    TEXT PRIMARY KEY,
      tag_id   INTEGER NOT NULL REFERENCES tags(id) ON DELETE CASCADE,
      added_at TEXT NOT NULL DEFAULT (datetime('now'))
    );
  ",

  // 7 - niente si perde: versioni precedenti di ogni voce, cestino, chiave
  //     anti-doppione degli invii web, tolleranza del \"Ricordami\" per due
  //     schede riaperte insieme.
  7 => "
    CREATE TABLE IF NOT EXISTS entry_revisions (
      id               INTEGER PRIMARY KEY AUTOINCREMENT,
      entry_id         INTEGER NOT NULL REFERENCES entries(id) ON DELETE CASCADE,
      raw              TEXT NOT NULL,        -- testo grezzo com'era
      title            TEXT,
      entry_created_at TEXT NOT NULL,        -- data della voce in quella versione
      saved_at         TEXT NOT NULL,        -- quando quella versione era stata scritta
      replaced_at      TEXT NOT NULL DEFAULT (datetime('now')),
      editor           TEXT,                 -- chi l'ha sostituita
      reason           TEXT                  -- modifica | tag | aggiunta | trascrizione | ...
    );
    CREATE INDEX IF NOT EXISTS idx_revisions_entry ON entry_revisions(entry_id, id DESC);

    CREATE TABLE IF NOT EXISTS trash (
      id         INTEGER PRIMARY KEY AUTOINCREMENT,
      entry_id   INTEGER NOT NULL UNIQUE,
      slug       TEXT NOT NULL,
      label      TEXT NOT NULL,
      data       TEXT NOT NULL,              -- JSON: voce, note, allegati, fonti, versioni
      files      INTEGER NOT NULL DEFAULT 0,
      deleted_by TEXT,
      deleted_at TEXT NOT NULL DEFAULT (datetime('now'))
    );

    ALTER TABLE entries ADD COLUMN client_id TEXT;
    CREATE UNIQUE INDEX IF NOT EXISTS idx_entries_client ON entries(client_id) WHERE client_id IS NOT NULL;

    ALTER TABLE auth_tokens ADD COLUMN prev_hash  TEXT;
    ALTER TABLE auth_tokens ADD COLUMN rotated_at TEXT;
  ",

  // 8 - riparazione dei dati scritti dalle versioni precedenti: titoli che
  //     alla prima modifica sarebbero spariti, pensieri diventati titolo per
  //     colpa di un tag, tag \"alta_velocita'\" separati da \"alta velocita'\",
  //     testi originali rimasti nel log dopo una modifica (ora versioni).
  8 => static function (SQLite3 $db): void {
    require_once __DIR__ . '/lib_nlp.php';
    require_once __DIR__ . '/lib_repair.php';
    repair_v8($db);
  },

  // 9 - messaggi Telegram di ogni voce: un album ne ha piu' d'uno, e una
  //     modifica in chat deve ritrovare il suo pezzo di testo (lib_tg.php).
  9 => static function (SQLite3 $db): void {
    require_once __DIR__ . '/lib_tg.php';
    require_once __DIR__ . '/lib_repair.php';
    $db->exec("
      CREATE TABLE IF NOT EXISTS tg_messages (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        entry_id   INTEGER NOT NULL REFERENCES entries(id) ON DELETE CASCADE,
        chat_id    INTEGER NOT NULL,
        message_id INTEGER NOT NULL,
        group_id   TEXT,                       -- media_group_id dell'album
        file_uid   TEXT,                       -- file_unique_id dell'allegato
        text_hash  TEXT NOT NULL DEFAULT '',   -- SHA-256 del testo arrivato
        text_len   INTEGER NOT NULL DEFAULT 0, -- in byte
        UNIQUE(chat_id, message_id)
      );
      CREATE INDEX IF NOT EXISTS idx_tg_entry ON tg_messages(entry_id);
      CREATE INDEX IF NOT EXISTS idx_tg_group ON tg_messages(chat_id, group_id) WHERE group_id IS NOT NULL;
    ");
    fill_v9($db);
  },

  // 10 - umore e luogo delle voci (lib_meta.php), modelli e domande proprie
  //      (lib_prompts.php).
  10 => static function (SQLite3 $db): void {
    $db->exec("
      ALTER TABLE entries ADD COLUMN mood  INTEGER;    -- 1..5
      ALTER TABLE entries ADD COLUMN place TEXT;
      ALTER TABLE entries ADD COLUMN lat   REAL;
      ALTER TABLE entries ADD COLUMN lon   REAL;
      CREATE INDEX IF NOT EXISTS idx_entries_mood  ON entries(mood)  WHERE mood IS NOT NULL;
      CREATE INDEX IF NOT EXISTS idx_entries_place ON entries(place) WHERE place IS NOT NULL;
      CREATE TABLE IF NOT EXISTS templates (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        name       TEXT NOT NULL UNIQUE COLLATE NOCASE,
        body       TEXT NOT NULL,
        created_at TEXT NOT NULL DEFAULT (datetime('now'))
      );
      CREATE TABLE IF NOT EXISTS questions (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        text       TEXT NOT NULL UNIQUE COLLATE NOCASE,
        created_at TEXT NOT NULL DEFAULT (datetime('now'))
      );
    ");
    require_once __DIR__ . '/lib_prompts.php';
    templates_seed($db);
  },

  // 11 - accesso: passkey, codici di recupero, registro degli accessi
  //      (lib_access.php, lib_passkey.php).
  11 => "
    CREATE TABLE IF NOT EXISTS passkeys (
      id            INTEGER PRIMARY KEY AUTOINCREMENT,
      user_id       INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
      credential_id TEXT NOT NULL UNIQUE,         -- base64url
      public_key    TEXT NOT NULL,                -- SPKI, PEM
      sign_count    INTEGER NOT NULL DEFAULT 0,
      rp_id         TEXT NOT NULL,                -- indirizzo per cui e' stata creata
      synced        INTEGER NOT NULL DEFAULT 0,   -- 1 = copiata anche altrove (Google, iCloud...)
      name          TEXT NOT NULL,
      created_at    TEXT NOT NULL DEFAULT (datetime('now')),
      last_used_at  TEXT
    );
    CREATE TABLE IF NOT EXISTS recovery_codes (
      code_hash  TEXT PRIMARY KEY,                -- SHA-256 di un codice da 79 bit
      user_id    INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
      created_at TEXT NOT NULL DEFAULT (datetime('now')),
      used_at    TEXT
    );
    CREATE TABLE IF NOT EXISTS access_log (
      id         INTEGER PRIMARY KEY AUTOINCREMENT,
      at         TEXT NOT NULL DEFAULT (datetime('now')),
      event      TEXT NOT NULL,
      ok         INTEGER NOT NULL DEFAULT 1,
      ip         TEXT,
      user_agent TEXT,
      detail     TEXT
    );
  ",

  // 12 - app Android: i dispositivi collegati (lib_access.php, app.php).
  12 => "
    CREATE TABLE IF NOT EXISTS app_devices (
      id           INTEGER PRIMARY KEY AUTOINCREMENT,
      user_id      INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
      token_hash   TEXT NOT NULL UNIQUE,           -- SHA-256 di un gettone da 256 bit
      name         TEXT NOT NULL,
      ip           TEXT,
      created_at   TEXT NOT NULL DEFAULT (datetime('now')),
      last_used_at TEXT NOT NULL DEFAULT (datetime('now'))
    );
  ",
];
