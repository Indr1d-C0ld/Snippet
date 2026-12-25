<?php
declare(strict_types=1);

/**
 * snippet - quale messaggio Telegram sta in quale voce (tabella tg_messages).
 * Serve a riunire gli album, che Telegram manda un file per messaggio, e a
 * riportare nella voce le modifiche fatte in chat.
 *
 * Del testo arrivato si conserva solo l'impronta: basta a ritrovarlo nella voce,
 * e non lascia in giro una copia di cio' che dalla voce viene tolto.
 */

require_once __DIR__ . '/lib_nlp.php';

/** Testo come lo si scrive nella voce e come se ne calcola l'impronta. */
function tg_text(string $s): string {
  return trim(str_replace(["\r\n", "\r"], "\n", $s));
}

/** Annota che il messaggio fa parte della voce. $m: chat_id, message_id, group_id?, file_uid? */
function tg_remember(SQLite3 $db, int $eid, array $m, string $text): void {
  $text = tg_text($text);
  $st = $db->prepare('INSERT INTO tg_messages(entry_id, chat_id, message_id, group_id, file_uid, text_hash, text_len)
                      VALUES(:e, :c, :m, :g, :f, :h, :l)');
  $st->bindValue(':e', $eid, SQLITE3_INTEGER);
  $st->bindValue(':c', (int)$m['chat_id'], SQLITE3_INTEGER);
  $st->bindValue(':m', (int)$m['message_id'], SQLITE3_INTEGER);
  foreach ([':g' => 'group_id', ':f' => 'file_uid'] as $k => $f) {
    $v = (string)($m[$f] ?? '');
    $st->bindValue($k, $v === '' ? null : $v, $v === '' ? SQLITE3_NULL : SQLITE3_TEXT);
  }
  $st->bindValue(':h', $text === '' ? '' : hash('sha256', $text), SQLITE3_TEXT);
  $st->bindValue(':l', strlen($text), SQLITE3_INTEGER);
  $st->execute();
}

/** Riga del messaggio, con lo slug della sua voce; null se non sta in nessuna. */
function tg_lookup(SQLite3 $db, int $chat, int $msg): ?array {
  $st = $db->prepare('SELECT t.*, e.slug FROM tg_messages t JOIN entries e ON e.id = t.entry_id
                      WHERE t.chat_id = :c AND t.message_id = :m');
  $st->bindValue(':c', $chat, SQLITE3_INTEGER);
  $st->bindValue(':m', $msg, SQLITE3_INTEGER);
  return $st->execute()->fetchArray(SQLITE3_ASSOC) ?: null;
}

/** Voce nata dallo stesso album, se c'e' gia'. */
function tg_album(SQLite3 $db, int $chat, string $group): ?int {
  if ($group === '') return null;
  $st = $db->prepare('SELECT entry_id FROM tg_messages WHERE chat_id = :c AND group_id = :g ORDER BY id LIMIT 1');
  $st->bindValue(':c', $chat, SQLITE3_INTEGER);
  $st->bindValue(':g', $group, SQLITE3_TEXT);
  $x = $st->execute()->fetchArray(SQLITE3_NUM);
  return $x ? (int)$x[0] : null;
}

/** Il messaggio sta in una voce del cestino? */
function tg_in_trash(SQLite3 $db, int $chat, int $msg): bool {
  $r = $db->query('SELECT data FROM trash');
  while ($r && ($x = $r->fetchArray(SQLITE3_NUM))) {
    $d = json_decode((string)$x[0], true);
    foreach ($d['tg_messages'] ?? [] as $t) if ((int)$t['chat_id'] === $chat && (int)$t['message_id'] === $msg) return true;
    if ((int)($d['entry']['tg_chat_id'] ?? 0) === $chat && (int)($d['entry']['tg_message_id'] ?? 0) === $msg) return true;
  }
  return false;
}

/**
 * Posizione nel testo grezzo del messaggio com'era, dalla sua impronta. Deve
 * occupare righe intere: "ciao" non e' l'inizio di "ciaone". In fondo sono
 * ammessi i #tag aggiunti dopo. null = non c'e' piu' (cambiato altrove).
 */
function tg_find(string $raw, string $hash, int $len): ?int {
  $at = 0;
  while ($len > 0 && $at + $len <= strlen($raw)) {
    if (hash('sha256', substr($raw, $at, $len)) === $hash
        && preg_match('/\G(?:[ \t]+#[^\s#]+)*[ \t]*(?:\n|$)/D', $raw, $m, 0, $at + $len)) return $at;
    $nl = strpos($raw, "\n", $at);
    if ($nl === false) break;
    $at = $nl + 1;
  }
  return null;
}

/** Aggiunge la didascalia di un altro elemento dell'album. */
function tg_join(string $raw, string $text): string {
  $at = strpos($raw, ENTRY_PLACEHOLDER);
  return $at !== false ? substr_replace($raw, $text, $at, strlen(ENTRY_PLACEHOLDER)) : rtrim($raw) . "\n\n" . $text;
}

/**
 * Porta nella voce il nuovo testo di un messaggio modificato in chat. Cambia
 * solo la parte arrivata da quel messaggio: trascrizioni, aggiunte e tag
 * restano. Se quella parte e' stata riscritta altrove non tocca niente, a meno
 * di $force, che sostituisce tutto il testo della voce.
 * Ritorna 'aggiornata' | 'uguale' | 'conflitto'.
 */
function tg_edit(SQLite3 $db, array $row, string $text, string $editor, bool $force = false): string {
  $text = tg_text($text);
  $hash = $text === '' ? '' : hash('sha256', $text);
  if (!$force && $hash === (string)$row['text_hash']) return 'uguale';
  $eid = (int)$row['entry_id'];
  $raw = str_replace("\r\n", "\n", (string)$db->querySingle('SELECT raw FROM entries WHERE id = ' . $eid));

  if ($force) {
    $new = $text;
  } elseif ((int)$row['text_len'] === 0) {           // allegato senza didascalia: ora ce l'ha
    $new = str_contains($raw, ENTRY_PLACEHOLDER) ? tg_join($raw, $text) : $text . "\n\n" . ltrim($raw);
  } else {
    $at = tg_find($raw, (string)$row['text_hash'], (int)$row['text_len']);
    if ($at === null) return 'conflitto';
    $new = substr($raw, 0, $at) . $text . substr($raw, $at + (int)$row['text_len']);
  }
  if (trim($new) === '') $new = ENTRY_PLACEHOLDER;

  entry_update($db, $eid, $new, $editor, ['reason' => 'modifica su Telegram', 'after' => static function () use ($db, $row, $hash, $text): void {
    $st = $db->prepare('UPDATE tg_messages SET text_hash = :h, text_len = :l WHERE id = :i');
    $st->bindValue(':h', $hash, SQLITE3_TEXT);
    $st->bindValue(':l', strlen($text), SQLITE3_INTEGER);
    $st->bindValue(':i', (int)$row['id'], SQLITE3_INTEGER);
    $st->execute();
  }]);
  return 'aggiornata';
}

/** Il file del messaggio e' cambiato. Lo si annota dopo averlo salvato. */
function tg_file_set(SQLite3 $db, int $id, string $uid): void {
  $st = $db->prepare('UPDATE tg_messages SET file_uid = :f WHERE id = :i');
  $st->bindValue(':f', $uid, SQLITE3_TEXT);
  $st->bindValue(':i', $id, SQLITE3_INTEGER);
  $st->execute();
}
