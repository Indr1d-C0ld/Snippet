<?php
declare(strict_types=1);

/**
 * snippet - allegati: da qualunque parte arrivino (moduli web, bot), si
 * salvano e si trascrivono qui.
 */

require_once __DIR__ . '/lib_ml.php';

const FILES_MAX_COUNT = 20;          // allegati per invio (max_file_uploads di PHP)
/** Foto che i browser sanno mostrare; le altre immagini restano documenti. */
const PHOTO_MIME = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif'];

/** "25M" -> byte. 0 = senza limite. */
function ini_bytes(string $v): int {
  $n = (int)$v;
  return match (strtolower(substr(trim($v), -1))) { 'g' => $n << 30, 'm' => $n << 20, 'k' => $n << 10, default => $n };
}

/** Tetti in byte che il server applica davvero: ['file' => uno, 'post' => tutti insieme]. */
function upload_limits(): array {
  $file = max(1, (int)(cfg()['attach_max_bytes'] ?? 20 * 1024 * 1024));
  $u = ini_bytes((string)ini_get('upload_max_filesize'));
  $p = ini_bytes((string)ini_get('post_max_size'));
  if ($u > 0) $file = min($file, $u);
  if ($p > 0) $file = min($file, $p - 65536);   // resta spazio per testo e intestazioni
  return ['file' => $file, 'post' => $p > 0 ? $p - 65536 : PHP_INT_MAX];
}

function fmt_bytes(int $n): string {
  return $n >= 1048576 ? rtrim(rtrim(number_format($n / 1048576, 1, ',', ''), '0'), ',') . ' MB' : max(1, (int)round($n / 1024)) . ' KB';
}

/** Oltre post_max_size PHP butta via l'intera richiesta, token compreso: va detto, non scambiato per una pagina scaduta. */
function upload_overflow(): bool {
  return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !$_POST && !$_FILES
    && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > upload_limits()['post'];
}

/**
 * File inviati da un modulo: campi files[] (scelti) e voice[] (registrati).
 * Ritorna [['tmp','name','size','kind','mime'], ...]. Lancia se uno solo non e'
 * arrivato intero: una voce salvata senza un allegato sembrerebbe a posto.
 */
function uploads_collect(): array {
  $out = [];
  $max = upload_limits()['file'];
  foreach (['files', 'voice'] as $field) {
    $f = $_FILES[$field] ?? null;
    if (!is_array($f) || !is_array($f['name'] ?? null)) continue;
    foreach ($f['name'] as $i => $name) {
      $err = $f['error'][$i] ?? UPLOAD_ERR_NO_FILE;
      if ($err === UPLOAD_ERR_NO_FILE) continue;
      $name = file_clean_name((string)$name);
      $size = (int)($f['size'][$i] ?? 0);
      if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE || $size > $max) {
        throw new RuntimeException("«{$name}» è troppo grande: il massimo è " . fmt_bytes($max) . ' per file.');
      }
      if ($err !== UPLOAD_ERR_OK) throw new RuntimeException("«{$name}» non è arrivato intero: riprova.");
      if ($size === 0) throw new RuntimeException("«{$name}» è vuoto.");
      $tmp = (string)$f['tmp_name'][$i];
      $out[] = ['tmp' => $tmp, 'name' => $name, 'size' => $size]
             + file_kind($tmp, (string)($f['type'][$i] ?? ''), $name, $field === 'voice');
    }
  }
  if (count($out) > FILES_MAX_COUNT) throw new RuntimeException('Troppi allegati insieme: il massimo è ' . FILES_MAX_COUNT . '.');
  return $out;
}

/** Nome da mostrare: senza percorsi ne' caratteri di controllo, non troppo lungo. */
function file_clean_name(string $n): string {
  $n = preg_replace('/[\p{C}\/\\\\]+/u', ' ', mb_scrub($n, 'UTF-8')) ?? '';
  $n = trim($n);
  if (mb_strlen($n, 'UTF-8') > 120) $n = mb_substr($n, 0, 90, 'UTF-8') . '…' . mb_substr($n, -20, null, 'UTF-8');
  return $n !== '' ? $n : 'allegato';
}

/**
 * Tipo di un file inviato dal browser, letto dal contenuto. Il tipo dichiarato
 * serve solo a distinguere audio e video, che usano gli stessi contenitori.
 */
function file_kind(string $path, string $declared, string $name, bool $voice): array {
  $declared = strtolower(trim(explode(';', $declared)[0]));
  $mime = function_exists('mime_content_type') ? (string)@mime_content_type($path) : $declared;
  $alias = ['audio/x-wav' => 'audio/wav', 'audio/x-m4a' => 'audio/mp4', 'audio/m4a' => 'audio/mp4', 'audio/x-hx-aac-adts' => 'audio/aac',
            'application/ogg' => 'audio/ogg', 'audio/mp3' => 'audio/mpeg'];
  $mime = $alias[$mime] ?? $mime;
  if (in_array($mime, ['video/webm', 'video/mp4', 'video/x-matroska', 'video/3gpp', 'video/ogg'], true)
      && ($voice || str_starts_with($declared, 'audio/'))) {
    $mime = ['video/x-matroska' => 'audio/webm', 'video/3gpp' => 'audio/mp4'][$mime] ?? 'audio/' . substr($mime, 6);
  }
  // MP3 senza etichette: libmagic a volte non lo riconosce
  if ($mime === 'application/octet-stream' && $declared === 'audio/mpeg') $mime = 'audio/mpeg';
  $kind = match (true) {
    in_array($mime, PHOTO_MIME, true) => 'photo',
    str_starts_with($mime, 'audio/')  => $voice ? 'voice' : 'audio',
    str_starts_with($mime, 'video/')  => 'video',
    default => 'document',
  };
  return ['kind' => $kind, 'mime' => $mime !== '' ? $mime : 'application/octet-stream'];
}

/** Impronta degli allegati di un invio: con testo e client_id riconosce lo stesso invio arrivato due volte. */
function files_key(array $files): string {
  return $files ? hash('sha256', implode("\n", array_map(static fn($f) => (string)hash_file('sha256', $f['tmp']), $files))) : '';
}

/**
 * Salva file gia' ricevuti come allegati della voce. Va chiamata dentro la
 * transazione della voce; se questa fallisce, files_undo() toglie i file.
 * $files: [['tmp','name','size','kind','mime','tg_file_id'?,'local'?], ...]
 */
function files_store(SQLite3 $db, int $eid, array $files): array {
  $dir = rtrim((string)cfg()['attachments_dir'], '/') . '/' . $eid;
  $out = [];
  foreach ($files as $f) {
    $ext = strtolower((string)pathinfo($f['name'], PATHINFO_EXTENSION));
    $ext = substr(preg_replace('/[^a-z0-9]/', '', $ext) ?: 'bin', 0, 8);
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $fname = bin2hex(random_bytes(8)) . '.' . $ext;
    // 'local': file preparato da snippet stesso (importazione), non caricato
    if (!(!empty($f['local']) ? copy($f['tmp'], "$dir/$fname") : move_uploaded_file($f['tmp'], "$dir/$fname"))) {
      // disco pieno o permessi: meglio nessuna voce che una senza allegato
      throw new RuntimeException('allegato non salvato su disco');
    }
    $GLOBALS['files_moved'][] = "$dir/$fname";

    // audio: trascrizione in attesa (la fa il bot per i suoi, la pagina della
    // voce per quelli caricati dal web, la manutenzione per quelli rimasti)
    $wait = in_array($f['kind'], ['voice', 'audio'], true) && ml_enabled();
    $st = $db->prepare('INSERT INTO attachments(entry_id, kind, path, mime, bytes, orig_name, tg_file_id, transcript_status)
                        VALUES(:e, :k, :p, :mi, :b, :o, :t, :w)');
    $st->bindValue(':e', $eid, SQLITE3_INTEGER);
    $st->bindValue(':k', $f['kind'], SQLITE3_TEXT);
    $st->bindValue(':p', $eid . '/' . $fname, SQLITE3_TEXT);
    $st->bindValue(':mi', $f['mime'], SQLITE3_TEXT);
    $st->bindValue(':b', (int)$f['size'], SQLITE3_INTEGER);
    $st->bindValue(':o', $f['name'], SQLITE3_TEXT);
    $st->bindValue(':t', (string)($f['tg_file_id'] ?? ''), SQLITE3_TEXT);
    $st->bindValue(':w', $wait ? 'pending' : null, $wait ? SQLITE3_TEXT : SQLITE3_NULL);
    $st->execute();
    $out[] = ['id' => (int)$db->lastInsertRowID(), 'kind' => $f['kind'], 'orig_name' => $f['name'], 'bytes' => (int)$f['size']];
  }
  return $out;
}

/** La voce non e' stata salvata: via anche i file gia' spostati. */
function files_undo(): void {
  foreach ($GLOBALS['files_moved'] ?? [] as $f) { @unlink($f); @rmdir(dirname($f)); }
  $GLOBALS['files_moved'] = [];
}

/** Percorso reale di un allegato, solo se sta dentro attachments_dir. */
function attachment_path(string $path): ?string {
  $base = realpath((string)cfg()['attachments_dir']);
  $full = $base !== false ? realpath($base . '/' . $path) : false;
  return $full !== false && is_file($full) && str_starts_with($full, $base . DIRECTORY_SEPARATOR) ? $full : null;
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

/** Manda un allegato al browser o all'app, anche a pezzi (Range), e chiude. */
function attachment_send(SQLite3 $db, int $id): never {
  $st = $db->prepare('SELECT entry_id, kind, path, mime, orig_name FROM attachments WHERE id = :i');
  $st->bindValue(':i', $id, SQLITE3_INTEGER);
  $a = $st->execute()->fetchArray(SQLITE3_ASSOC);
  if (!$a) { http_response_code(404); die('allegato non trovato'); }

  $full = attachment_path((string)$a['path']);
  if ($full === null) { http_response_code(404); die('file non disponibile'); }

  $declared = strtolower(trim(explode(';', (string)($a['mime'] ?: ''))[0]));
  $inline   = in_array($declared, ATT_INLINE_MIME, true);
  $mime     = $inline ? $declared : 'application/octet-stream';
  $name = preg_replace('/[^\w.\- ]+/u', '_', (string)($a['orig_name'] ?: ('allegato-' . $id)));

  $size = (int)filesize($full);
  $etag = '"' . $id . '-' . $size . '-' . (int)filemtime($full) . '"';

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
  exit;
}

/** Toglie per sempre un allegato da una voce. Il testo, trascrizione compresa, resta. */
function attachment_delete(SQLite3 $db, int $eid, int $id): ?string {
  $a = $db->querySingle("SELECT path, orig_name, kind FROM attachments WHERE id = $id AND entry_id = $eid", true);
  if (!$a) return null;
  $db->exec('DELETE FROM attachments WHERE id = ' . $id);
  $full = attachment_path((string)$a['path']);
  if ($full !== null) { @unlink($full); @rmdir(dirname($full)); }
  return (string)($a['orig_name'] ?: $a['kind']);
}

/**
 * Trascrive un audio in attesa con il servizio ML e porta il testo nella voce.
 * 'done' | 'error' (audio illeggibile) | 'busy' (lo sta gia' facendo qualcun
 * altro) | 'retry' (servizio spento o lento: ci riprova la manutenzione).
 */
function attachment_transcribe(SQLite3 $db, int $id, string $editor): string {
  if (!ml_enabled()) return 'retry';
  $fail = static function () use ($db, $id): string {
    $db->exec("UPDATE attachments SET transcript_status = 'error' WHERE id = $id AND transcript_status = 'pending'");
    return 'error';
  };
  $full = attachment_path((string)$db->querySingle('SELECT path FROM attachments WHERE id = ' . $id));
  if ($full === null) return $fail();
  $fh = fopen($full, 'rb');
  // il blocco sparisce da solo se questo processo muore a meta'
  if ($fh === false || !flock($fh, LOCK_EX | LOCK_NB)) return 'busy';
  if ($db->querySingle('SELECT transcript_status FROM attachments WHERE id = ' . $id) !== 'pending') return 'busy';

  $hdr = ['Content-Type: application/octet-stream'];
  if ((string)(cfg()['ml_token'] ?? '') !== '') $hdr[] = 'Authorization: Bearer ' . cfg()['ml_token'];
  $ch = curl_init(rtrim((string)cfg()['ml_url'], '/') . '/transcribe');
  curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => (string)stream_get_contents($fh),
    CURLOPT_HTTPHEADER => $hdr, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 3600]);
  $res = json_decode((string)curl_exec($ch), true);
  $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
  unset($ch);
  if (!is_array($res) || in_array($code, [401, 503, 504], true)) return 'retry';
  if (empty($res['ok']) || trim((string)($res['text'] ?? '')) === '') return $fail();   // illeggibile o muto
  attachment_transcript($db, $id, (string)$res['text'], $editor);
  return 'done';
}

/** Audio caricati dal web ancora da trascrivere (quelli di Telegram li fa il bot). */
function transcribe_waiting(SQLite3 $db, int $eid): array {
  $out = [];
  $r = $db->query("SELECT id FROM attachments WHERE entry_id = $eid AND transcript_status = 'pending' AND COALESCE(tg_file_id, '') = '' ORDER BY id");
  while ($r && ($x = $r->fetchArray(SQLITE3_NUM))) $out[] = (int)$x[0];
  return $out;
}

/** Pulsanti Foto, Registra, File di un modulo; li anima assets/files.js. */
function attach_controls(): void {
  $l = upload_limits(); ?>
  <div class="allega" data-tray data-max-file="<?=$l['file']?>" data-max-post="<?=$l['post']?>" data-max-count="<?=FILES_MAX_COUNT?>">
    <label class="btn scegli"><input type="file" name="files[]" accept="image/*" multiple><?=icon('foto')?> Foto</label>
    <button type="button" class="btn" data-rec hidden><?=icon('voce')?> Registra</button>
    <label class="btn scegli"><input type="file" name="files[]" multiple><?=icon('allegato')?> File</label>
  </div>
<?php }
