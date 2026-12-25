<?php
declare(strict_types=1);

/**
 * snippet - riparazioni una tantum dei dati, chiamate da migrations.php.
 * Girano dentro la transazione della migrazione, dopo la copia di sicurezza
 * fatta da db_migration_snapshot(). Nessuna cancella testo scritto dall'utente.
 */

/** Migrazione 8 (24/12/2026): vedi migrations.php. */
function repair_v8(SQLite3 $db): void {
  $all = static function (string $sql) use ($db): array {
    $rows = [];
    $r = $db->query($sql);
    while ($r && ($x = $r->fetchArray(SQLITE3_ASSOC))) $rows[] = $x;
    return $rows;
  };

  /* --- 1. titoli e pensieri di una riga ---
     Le voci sono ancora come le ha scritte la versione precedente: le si
     confronta con quello che il testo grezzo produce adesso. */
  $up = $db->prepare('UPDATE entries SET title = :t, body = :b, raw = :r, word_count = :wc, char_count = :cc WHERE id = :i');
  foreach ($all('SELECT id, title, body, raw FROM entries') as $e) {
    $title = trim((string)$e['title']);
    if ($title === '' || trim((string)$e['raw']) === '') continue;
    $raw = (string)$e['raw'];
    $d = nlp_parse_directives($raw);
    if ($d['title'] === $title) continue;
    $body = (string)$e['body'];
    if ($d['title'] === null && str_starts_with(ltrim($d['body']), $title)
        && !nlp_has_own_text(preg_split('/\R/u', $body) ?: [])) {
      // il pensiero era finito nel titolo e nel corpo restavano solo i tag
      $title = null;
      $body = $d['body'];
    } elseif (mb_strlen($title, 'UTF-8') <= ENTRY_TITLE_MAX) {
      // titolo scritto nel campo del modulo web: lo si porta nel testo grezzo
      $raw = nlp_put_title($raw, $title);
    } else {
      continue;
    }
    $up->reset();
    $up->bindValue(':t', $title, $title === null ? SQLITE3_NULL : SQLITE3_TEXT);
    $up->bindValue(':b', $body, SQLITE3_TEXT);
    $up->bindValue(':r', $raw, SQLITE3_TEXT);
    $up->bindValue(':wc', word_count($body), SQLITE3_INTEGER);
    $up->bindValue(':cc', mb_strlen($body, 'UTF-8'), SQLITE3_INTEGER);
    $up->bindValue(':i', (int)$e['id'], SQLITE3_INTEGER);
    $up->execute();
  }

  /* --- 2. tag e alias con "_": stesso tag di quello con lo spazio --- */
  foreach ($all("SELECT id, name, kind FROM tags WHERE instr(name, '_') > 0") as $t) {
    $name = nlp_tag_normalize((string)$t['name']);
    if ($name === '') continue;
    $old = (int)$t['id'];
    $st = $db->prepare('SELECT id FROM tags WHERE name = :n');
    $st->bindValue(':n', $name, SQLITE3_TEXT);
    $into = (int)($st->execute()->fetchArray(SQLITE3_NUM)[0] ?? 0);
    if ($into === 0) {
      $st = $db->prepare('UPDATE tags SET name = :n WHERE id = :i');
      $st->bindValue(':n', $name, SQLITE3_TEXT);
      $st->bindValue(':i', $old, SQLITE3_INTEGER);
      $st->execute();
      continue;
    }
    $db->exec("INSERT INTO entry_tags(entry_id, tag_id, auto, weight)
               SELECT entry_id, $into, auto, weight FROM entry_tags WHERE tag_id = $old
               ON CONFLICT(entry_id, tag_id) DO UPDATE SET auto = MIN(entry_tags.auto, excluded.auto)");
    if ((string)$t['kind'] === 'manual') $db->exec("UPDATE tags SET kind = 'manual' WHERE id = $into");
    $db->exec("UPDATE tag_aliases SET tag_id = $into WHERE tag_id = $old");
    $db->exec("DELETE FROM entry_tags WHERE tag_id = $old");   // qui le chiavi esterne non sono attive
    $db->exec("DELETE FROM tags WHERE id = $old");
  }
  foreach ($all("SELECT alias, tag_id FROM tag_aliases WHERE instr(alias, '_') > 0") as $a) {
    $name = nlp_tag_normalize((string)$a['alias']);
    $same = $db->prepare('SELECT 1 FROM tags WHERE name = :n');
    $same->bindValue(':n', $name, SQLITE3_TEXT);
    if ($name !== '' && !$same->execute()->fetchArray()) {
      $st = $db->prepare('INSERT OR IGNORE INTO tag_aliases(alias, tag_id) VALUES(:a, :t)');
      $st->bindValue(':a', $name, SQLITE3_TEXT);
      $st->bindValue(':t', (int)$a['tag_id'], SQLITE3_INTEGER);
      $st->execute();
    }
    $st = $db->prepare('DELETE FROM tag_aliases WHERE alias = :a');
    $st->bindValue(':a', (string)$a['alias'], SQLITE3_TEXT);
    $st->execute();
  }

  /* --- 3. messaggi originali di voci poi modificate: dal log alla cronologia,
     dove si possono leggere, ripristinare e cancellare --- */
  foreach ($all('SELECT l.id, l.entry_id, l.raw_json, l.received_at, e.raw, e.created_at, e.updated_at
                 FROM ingest_log l JOIN entries e ON e.id = l.entry_id
                 WHERE l.raw_json IS NOT NULL AND e.updated_at IS NOT NULL ORDER BY l.id') as $x) {
    $text = trim((string)(json_decode((string)$x['raw_json'], true)['text'] ?? ''));
    if ($text !== '' && $text !== trim((string)$x['raw'])) {
      $st = $db->prepare("INSERT INTO entry_revisions(entry_id, raw, title, entry_created_at, saved_at, replaced_at, editor, reason)
                          VALUES(:e, :r, :t, :c, :s, :u, '', 'messaggio originale')");
      $st->bindValue(':e', (int)$x['entry_id'], SQLITE3_INTEGER);
      $st->bindValue(':r', $text, SQLITE3_TEXT);
      $title = nlp_parse_directives($text)['title'];
      $st->bindValue(':t', $title, $title === null ? SQLITE3_NULL : SQLITE3_TEXT);
      $st->bindValue(':c', (string)$x['created_at'], SQLITE3_TEXT);
      $st->bindValue(':s', (string)$x['received_at'], SQLITE3_TEXT);
      $st->bindValue(':u', (string)$x['updated_at'], SQLITE3_TEXT);
      $st->execute();
    }
    $db->exec('UPDATE ingest_log SET raw_json = NULL WHERE id = ' . (int)$x['id']);
  }
}

/** Migrazione 9: i messaggi delle voci gia' arrivate da Telegram, col testo che avevano. */
function fill_v9(SQLite3 $db): void {
  $rows = [];
  $r = $db->query("SELECT e.id, e.tg_chat_id, e.tg_message_id,
      COALESCE((SELECT v.raw FROM entry_revisions v WHERE v.entry_id = e.id ORDER BY v.id LIMIT 1), e.raw) AS raw,
      (SELECT a.transcript FROM attachments a WHERE a.entry_id = e.id AND a.transcript IS NOT NULL ORDER BY a.id LIMIT 1) AS transcript
    FROM entries e WHERE e.tg_chat_id IS NOT NULL AND e.tg_message_id IS NOT NULL");
  while ($r && ($x = $r->fetchArray(SQLITE3_ASSOC))) $rows[] = $x;
  foreach ($rows as $x) {
    $raw = tg_text((string)$x['raw']);
    // un vocale senza didascalia: il testo e' la trascrizione, non il messaggio
    if ($raw === ENTRY_PLACEHOLDER || $raw === tg_text((string)$x['transcript'])) $raw = '';
    tg_remember($db, (int)$x['id'], ['chat_id' => $x['tg_chat_id'], 'message_id' => $x['tg_message_id']], $raw);
  }
}
