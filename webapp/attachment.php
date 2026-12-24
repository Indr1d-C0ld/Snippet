<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';
require_login();

$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) { http_response_code(400); die('id mancante'); }

$db = db_ro();
$st = $db->prepare('SELECT entry_id, kind, path, mime, orig_name FROM attachments WHERE id = :i');
$st->bindValue(':i', $id, SQLITE3_INTEGER);
$a = $st->execute()->fetchArray(SQLITE3_ASSOC);
if (!$a) { http_response_code(404); die('allegato non trovato'); }

$base = realpath((string)cfg()['attachments_dir']);
$full = $base !== false ? realpath($base . '/' . (string)$a['path']) : false;
if ($base === false || $full === false || !str_starts_with($full, $base . DIRECTORY_SEPARATOR)) {
  http_response_code(404); die('file non disponibile');
}

/**
 * Il MIME arriva dal client di ingest (Telegram) ed e' quindi dato non fidato:
 * non lo si rimanda mai tale e quale. Solo i tipi in whitelist vengono serviti
 * con il loro Content-Type e mostrati inline; tutto il resto diventa un
 * download opaco. In particolare image/svg+xml NON e' in whitelist: un SVG
 * servito inline sulla stessa origine puo' eseguire script (la CSP del portale
 * consente 'unsafe-inline').
 */
const ATT_INLINE_MIME = [
  'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif', 'image/heic',
  'audio/ogg', 'audio/mpeg', 'audio/mp4', 'audio/aac', 'audio/wav', 'audio/webm',
  'video/mp4', 'video/webm', 'video/quicktime',
  'application/pdf',
];

$declared = strtolower(trim(explode(';', (string)($a['mime'] ?: ''))[0]));
$inline   = in_array($declared, ATT_INLINE_MIME, true);
$mime     = $inline ? $declared : 'application/octet-stream';
$name = preg_replace('/[^\w.\- ]+/u', '_', (string)($a['orig_name'] ?: ('allegato-' . $id)));

$size = (int)filesize($full);
$etag = '"' . $id . '-' . $size . '-' . (int)filemtime($full) . '"';

session_write_close();   // un video in riproduzione non deve bloccare le altre pagine
header('Content-Type: ' . $mime);
header('X-Content-Type-Options: nosniff');
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $name . '"');
header('Cache-Control: private, max-age=86400');
header('Accept-Ranges: bytes');
header('ETag: ' . $etag);

/* Richieste parziali (RFC 9110): servono per saltare avanti in un audio o in
   un video, e Safari su iPhone senza di esse non li riproduce affatto. Un
   intervallo per volta; se la richiesta non e' chiara si manda tutto il file. */
[$from, $to] = [0, $size - 1];
$range = (string)($_SERVER['HTTP_RANGE'] ?? '');
$if_range = trim((string)($_SERVER['HTTP_IF_RANGE'] ?? ''));
if (preg_match('/^bytes=(\d{0,18})-(\d{0,18})$/', trim($range), $m) && ($m[1] !== '' || $m[2] !== '')
    && ($if_range === '' || $if_range === $etag)) {
  if ($m[1] === '') { $from = max(0, $size - (int)$m[2]); if ((int)$m[2] === 0) $from = $size; }   // ultimi N byte
  else { $from = (int)$m[1]; if ($m[2] !== '') $to = min($to, (int)$m[2]); }
  if ($from >= $size || $from > $to) {
    http_response_code(416);
    header('Content-Range: bytes */' . $size);
    exit;
  }
  http_response_code(206);
  header("Content-Range: bytes $from-$to/$size");
}
$left = $size > 0 ? $to - $from + 1 : 0;
header('Content-Length: ' . $left);
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'HEAD') exit;

while (ob_get_level() > 0) ob_end_clean();
$fh = fopen($full, 'rb');
if ($fh === false) exit;
fseek($fh, $from);
while ($left > 0 && !connection_aborted()) {
  $chunk = fread($fh, min(262144, $left));
  if ($chunk === false || $chunk === '') break;
  echo $chunk;
  flush();
  $left -= strlen($chunk);
}
fclose($fh);
