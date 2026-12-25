<?php
declare(strict_types=1);

/**
 * Ingest di una voce dal bot Telegram (o da altri client locali fidati).
 *
 * POST, solo da IP ammesso + `Authorization: Bearer <ingest_token>`.
 * Corpo:
 *   - application/json: { text, from_id, chat_id, message_id, update_id,
 *                         date (unix), source?, attachments?,
 *                         media_group_id?, file_uid?, edit?, title?, place? }
 *   - multipart/form-data: campo `payload` = stesso JSON, piu' file `file0`,
 *     `file1`, ... nell'ordine dell'array `attachments` del payload
 *     (ogni voce: {kind, orig_name, mime, tg_file_id}).
 *
 * I messaggi con lo stesso media_group_id (album) finiscono nella stessa voce,
 * in qualunque ordine e momento arrivino. Con edit = true il file si aggiunge
 * alla voce di quel messaggio, che in chat ha cambiato allegato.
 *
 * Tutta la pipeline (direttive, keyword, tag, correlazioni) e' quella
 * condivisa in lib_nlp.php via entry_save().
 */

require __DIR__ . '/_guard.php';
require __DIR__ . '/../lib_nlp.php';
require __DIR__ . '/../lib_files.php';
require __DIR__ . '/../lib_tg.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
  api_json(['ok' => false, 'error' => 'POST richiesto'], 405);
}

$ctype = (string)($_SERVER['CONTENT_TYPE'] ?? '');
if (stripos($ctype, 'multipart/form-data') !== false) {
  $payload = json_decode((string)($_POST['payload'] ?? ''), true);
} else {
  $payload = json_decode((string)file_get_contents('php://input'), true);
}
if (!is_array($payload)) {
  api_json(['ok' => false, 'error' => 'payload JSON assente o non valido'], 400);
}

$text    = trim((string)($payload['text'] ?? ''));
$from_id = isset($payload['from_id']) ? (int)$payload['from_id'] : 0;
$chat_id = isset($payload['chat_id']) ? (int)$payload['chat_id'] : null;
$msg_id  = isset($payload['message_id']) ? (int)$payload['message_id'] : null;
$upd_id  = isset($payload['update_id']) ? (int)$payload['update_id'] : null;
$date_ux = isset($payload['date']) ? (int)$payload['date'] : 0;
$title   = trim((string)($payload['title'] ?? ''));       // risposta a una domanda
$place   = trim((string)($payload['place'] ?? ''));       // posizione condivisa
$source  = (string)($payload['source'] ?? 'telegram');
if (!in_array($source, ['telegram', 'web', 'import'], true)) $source = 'telegram';
$atts_meta = is_array($payload['attachments'] ?? null) ? array_values($payload['attachments']) : [];
$group = $chat_id !== null && $msg_id !== null && is_scalar($payload['media_group_id'] ?? null)
  ? substr((string)$payload['media_group_id'], 0, 64) : '';
$tg = $chat_id !== null && $msg_id !== null
  ? ['chat_id' => $chat_id, 'message_id' => $msg_id, 'group_id' => $group, 'file_uid' => (string)($payload['file_uid'] ?? '')] : null;

$db = db_rw();

/* ---- log grezzo (sempre) ---- */
$log = $db->prepare(
  'INSERT INTO ingest_log(tg_update_id, tg_message_id, chat_id, from_id, raw_json, status)
   VALUES(:u, :m, :c, :f, :r, :s)'
);
$log->bindValue(':u', $upd_id, $upd_id !== null ? SQLITE3_INTEGER : SQLITE3_NULL);
$log->bindValue(':m', $msg_id, $msg_id !== null ? SQLITE3_INTEGER : SQLITE3_NULL);
$log->bindValue(':c', $chat_id, $chat_id !== null ? SQLITE3_INTEGER : SQLITE3_NULL);
$log->bindValue(':f', $from_id ?: null, $from_id ? SQLITE3_INTEGER : SQLITE3_NULL);
$log->bindValue(':r', json_encode($payload, JSON_UNESCAPED_UNICODE), SQLITE3_TEXT);
$log->bindValue(':s', 'received', SQLITE3_TEXT);
$log->execute();
$log_id = (int)$db->lastInsertRowID();

function ingest_status(SQLite3 $db, int $id, string $s, ?int $eid = null): void {
  $st = $db->prepare('UPDATE ingest_log SET status = :s, entry_id = :e WHERE id = :i');
  $st->bindValue(':s', mb_substr($s, 0, 120, 'UTF-8'), SQLITE3_TEXT);
  $st->bindValue(':e', $eid, $eid !== null ? SQLITE3_INTEGER : SQLITE3_NULL);
  $st->bindValue(':i', $id, SQLITE3_INTEGER);
  $st->execute();
}
/** Collega alla voce i tentativi falliti dello stesso messaggio: il loro testo sparira' con lei. */
function ingest_adopt(SQLite3 $db, int $eid, ?int $chat, ?int $msg): void {
  if ($chat === null || $msg === null) return;
  $db->exec("UPDATE ingest_log SET entry_id = $eid WHERE entry_id IS NULL AND chat_id = $chat AND tg_message_id = $msg");
}

/* ---- whitelist mittente (helper condiviso in _guard.php) ---- */
$username = api_sender($db, $from_id);
if ($username === null) {
  ingest_status($db, $log_id, 'denied');
  api_json(['ok' => false, 'error' => 'mittente non autorizzato', 'your_id' => $from_id], 403);
}

/* ---- idempotenza sul messaggio Telegram ---- */
$edit = !empty($payload['edit']);
$ex = $tg ? tg_lookup($db, $chat_id, $msg_id) : null;
if ($edit && !$ex) {
  ingest_status($db, $log_id, 'edit: nessuna voce');
  api_json(['ok' => false, 'error' => 'nessuna voce per quel messaggio'], 400);
}
if ($ex) {
  if (!$edit || $tg['file_uid'] === (string)$ex['file_uid']) {
    ingest_status($db, $log_id, 'duplicate', (int)$ex['entry_id']);
    api_json([
      'ok' => true, 'duplicate' => true,
      'id' => (int)$ex['entry_id'], 'slug' => (string)$ex['slug'],
      'url' => 'entry.php?e=' . rawurlencode((string)$ex['slug']),
    ]);
  }
}

$has_files = !empty($_FILES);
if ($text === '' && !$has_files && $place === '') {
  ingest_status($db, $log_id, 'empty');
  api_json(['ok' => false, 'error' => 'messaggio vuoto'], 400);
}

$created = $date_ux > 0 ? gmdate('Y-m-d H:i:s', $date_ux) : now_utc();

/* ---- allegati: qui tipo e nome li dichiara il bot, client fidato ---- */
function ingest_files(array $meta): array {
  $max = max(1, (int)(cfg()['attach_max_bytes'] ?? 20 * 1024 * 1024));
  $keys = array_keys($_FILES);
  natsort($keys);
  $out = [];
  foreach (array_values($keys) as $i => $k) {
    $f = $_FILES[$k];
    if (!is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) continue;
    if (($f['size'] ?? 0) <= 0 || $f['size'] > $max) continue;
    $m = $meta[$i] ?? [];
    $kind = (string)($m['kind'] ?? 'document');
    if (!in_array($kind, ['photo', 'voice', 'audio', 'document', 'video'], true)) $kind = 'document';
    $out[] = ['tmp' => $f['tmp_name'], 'size' => (int)$f['size'], 'kind' => $kind,
      'name' => (string)($m['orig_name'] ?? $f['name'] ?? ('file' . $i)),
      'mime' => (string)($m['mime'] ?? $f['type'] ?? 'application/octet-stream'),
      'tg_file_id' => (string)($m['tg_file_id'] ?? '')];
  }
  return $out;
}

try {
  $atts = [];
  $join = $edit ? (int)$ex['entry_id'] : ($tg ? tg_album($db, $chat_id, $group) : null);
  if ($join !== null) {
    // un altro pezzo di una voce che c'e' gia'
    $store = static function () use ($db, $join, $edit, $ex, $tg, $text, $atts_meta, &$atts): void {
      $atts = files_store($db, $join, ingest_files($atts_meta));
      if (!$edit) tg_remember($db, $join, $tg, $text);
      elseif ($atts) tg_file_set($db, (int)$ex['id'], $tg['file_uid']);
    };
    if ($text !== '' && !$edit) {
      $raw = (string)$db->querySingle('SELECT raw FROM entries WHERE id = ' . $join);
      $res = entry_update($db, $join, tg_join($raw, tg_text($text)), $username, ['reason' => 'album', 'after' => $store]);
    } else {
      db_tx($db, $store);
      $res = ['id' => $join, 'slug' => (string)$db->querySingle('SELECT slug FROM entries WHERE id = ' . $join)];
    }
  } else $res = entry_save($db, [
    'raw'           => $text !== '' ? tg_text($text) : ($has_files ? ENTRY_PLACEHOLDER : ''),
    'title'         => $title,
    'place'         => $place,
    'author'        => $username,
    'source'        => $source,
    'created_at'    => $created,
    'tg_chat_id'    => $chat_id,
    'tg_message_id' => $msg_id,
    'tg_from_id'    => $from_id,
  ], static function (int $eid) use ($db, $atts_meta, $tg, $text, &$atts): void {
    // nella stessa transazione della voce: o entrambi o nessuno dei due
    $atts = files_store($db, $eid, ingest_files($atts_meta));
    if ($tg) tg_remember($db, $eid, $tg, $text);
  });

  ingest_status($db, $log_id, 'ok', $res['id']);
  ingest_adopt($db, $res['id'], $chat_id, $msg_id);
  api_json([
    'ok'   => true,
    'id'   => $res['id'],
    'slug' => $res['slug'],
    'url'  => 'entry.php?e=' . rawurlencode($res['slug']),
    'attachments' => $atts,
    // nomi propri da confermare come persone, tag esistenti da proporre
    'candidates' => $res['candidates'] ?? [],
    'suggest'    => $res['suggest'] ?? [],
  ]);
} catch (Throwable $e) {
  files_undo();
  ingest_status($db, $log_id, 'error: ' . $e->getMessage());
  api_json(['ok' => false, 'error' => $e->getMessage()], 500);
}
