<?php
declare(strict_types=1);

/**
 * snippet - importazione di note scritte altrove.
 *
 * Si parte da un archivio ZIP, da una cartella o da singoli file: un vault di
 * Obsidian, il grafo di un'altra app che esporta Markdown, oppure lo ZIP che
 * fa snippet stesso (export.php), che torna com'era grazie a snippet.json.
 *
 *   $src  = import_open([percorsi]);
 *   $plan = import_scan($src);              // legge e decide, non scrive niente
 *   $res  = import_run($db, $plan, $src, $autore);
 *
 * Rifare la stessa importazione non crea doppioni: ogni nota ha una chiave
 * fatta di percorso e contenuto. Le voci entrano tutte insieme o nessuna.
 */

require_once __DIR__ . '/lib_nlp.php';
require_once __DIR__ . '/lib_files.php';

const IMPORT_MAX_FILES = 50000;
const IMPORT_MAX_NOTE  = 2 * 1024 * 1024;      // una nota piu' grande non e' una nota
const IMPORT_MAX_TOTAL = 2 * 1024 * 1024 * 1024;

/* ============================  Sorgenti  ============================ */

/** Percorso relativo pulito, o null se il file non interessa o vuole uscire dalla cartella. */
function import_path(string $p): ?string {
  $p = mb_scrub(str_replace('\\', '/', $p), 'UTF-8');
  $parts = array_values(array_filter(explode('/', $p), static fn($x) => $x !== '' && $x !== '.'));
  foreach ($parts as $x) if ($x === '..' || $x[0] === '.' || $x === '__MACOSX') return null;
  return $parts ? implode('/', $parts) : null;
}

/**
 * Elenco dei file di piu' sorgenti: percorso => ['size', 'mtime', 'get'].
 * 'get'(?string $dest) ritorna il contenuto, oppure lo copia in $dest.
 */
function import_open(array $paths): array {
  $files = [];
  $total = 0;
  $add = static function (string $name, int $size, int $mtime, callable $get) use (&$files, &$total): void {
    $p = import_path($name);
    if ($p === null) return;
    if (count($files) >= IMPORT_MAX_FILES) throw new RuntimeException('Troppi file: il massimo è ' . IMPORT_MAX_FILES . '.');
    if (($total += $size) > IMPORT_MAX_TOTAL) throw new RuntimeException('Contenuto troppo grande: il massimo è ' . fmt_bytes(IMPORT_MAX_TOTAL) . '.');
    $files[$p] = ['size' => $size, 'mtime' => $mtime, 'get' => $get];
  };
  $local = static fn(string $full) => static function (?string $dest = null) use ($full): string {
    if ($dest === null) return (string)file_get_contents($full);
    if (!copy($full, $dest)) throw new RuntimeException('file non copiato: ' . basename($full));
    return $dest;
  };
  foreach ($paths as $name => $path) {
    $name = is_string($name) ? $name : basename($path);
    if (is_dir($path)) {
      $base = rtrim((string)realpath($path), '/');
      $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
      // i collegamenti simbolici potrebbero portare fuori dalla cartella
      foreach ($it as $f) if ($f->isFile() && !$f->isLink()) $add(substr($f->getPathname(), strlen($base) + 1), $f->getSize(), $f->getMTime(), $local($f->getPathname()));
    } elseif (strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'zip') {
      if (!class_exists('ZipArchive')) throw new RuntimeException('Per gli archivi ZIP serve il modulo zip di PHP (php-zip).');
      $zip = new ZipArchive();
      if ($zip->open($path, ZipArchive::RDONLY) !== true) throw new RuntimeException("«{$name}» non è un archivio ZIP leggibile.");
      for ($i = 0; $i < $zip->numFiles; $i++) {
        $s = $zip->statIndex($i);
        if ($s === false || str_ends_with($s['name'], '/')) continue;
        $size = (int)$s['size'];
        $add($s['name'], $size, (int)$s['mtime'], static function (?string $dest = null) use ($zip, $s, $size): string {
          $in = $zip->getStream($s['name']);        // getStreamIndex() c'e' solo da PHP 8.2
          if ($in === false) throw new RuntimeException('archivio protetto da password o danneggiato');
          // non piu' di quanto l'archivio dichiara: una "bomba" si ferma qui
          if ($dest === null) $out = (string)stream_get_contents($in, $size + 1);
          else {
            $o = fopen($dest, 'wb');
            $n = $o === false ? false : stream_copy_to_stream($in, $o, $size + 1);
            if ($o !== false) fclose($o);
            $out = $dest;
          }
          fclose($in);
          if (($dest === null ? strlen($out) : $n) !== $size) throw new RuntimeException('archivio danneggiato');
          return $out;
        });
      }
    } else {
      $add($name, (int)filesize($path), 0, $local($path));      // la data di un file caricato e' quella dell'invio
    }
  }
  ksort($files, SORT_NATURAL);
  return $files;
}

/* ============================  Metadati  ============================ */

/** Toglie il front matter e lo legge: [campi (minuscoli) => stringa|lista, corpo]. */
function import_front_matter(string $text): array {
  if (!preg_match('/\A---[ \t]*\n(.*?)(?:^|\n)(?:---|\.\.\.)[ \t]*(?:\n|\z)/s', $text, $m)) return [[], $text];
  $val = static function (string $v): string {
    $v = trim($v);
    if (preg_match('/^"((?:[^"\\\\]|\\\\.)*)"/s', $v, $q)) return stripcslashes($q[1]);
    if (preg_match("/^'((?:[^']|'')*)'/s", $v, $q)) return str_replace("''", "'", $q[1]);
    return trim(preg_replace('/\s+#.*$/', '', $v) ?? $v);
  };
  $fm = []; $key = null;
  foreach (explode("\n", $m[1]) as $ln) {
    if (preg_match('/^([^\s:#\-][^:]*):(?:\s+(.*))?$/u', rtrim($ln), $k)) {
      $key = mb_strtolower(trim($k[1], " \"'"), 'UTF-8');
      $v = trim($k[2] ?? '');
      if (preg_match('/^\[(?!\[)(.*)\]$/s', $v, $l)) {
        preg_match_all('/"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\']|\'\')*\'|[^,]+/', $l[1], $it);
        $fm[$key] = array_values(array_filter(array_map($val, $it[0]), static fn($x) => $x !== ''));
      } else $fm[$key] = in_array($v, ['|', '>', '|-', '>-'], true) ? '' : $val($v);
    } elseif ($key !== null && preg_match('/^\s*-\s+(.+)$/u', $ln, $k)) {
      if (!is_array($fm[$key])) $fm[$key] = $fm[$key] === '' ? [] : [$fm[$key]];
      $fm[$key][] = $val($k[1]);
    } elseif ($key !== null && trim($ln) !== '' && preg_match('/^\s/', $ln) && is_string($fm[$key])) {
      $fm[$key] = trim($fm[$key] . ' ' . trim($ln));
    }
  }
  return [$fm, substr($text, strlen($m[0]))];
}

/** Data scritta in uno dei modi comuni -> UTC, o null. Senza ora: mezzogiorno. */
function import_date(string $v): ?string {
  $v = trim($v, " \t[]\"'");
  if (!preg_match('~^(?:(\d{4})[-/.](\d{1,2})[-/.](\d{1,2})|(\d{1,2})[-/.](\d{1,2})[-/.](\d{4}))(?:[T ,]+(\d{1,2}):(\d{2})(?::(\d{2})(?:[.,]\d+)?)?\s*(Z|[+-]\d{2}:?\d{2})?)?~', $v, $m)) return null;
  [$y, $mo, $d] = $m[1] !== '' ? [(int)$m[1], (int)$m[2], (int)$m[3]] : [(int)$m[6], (int)$m[5], (int)$m[4]];
  $hh = ($m[7] ?? '') !== '';
  if (!checkdate($mo, $d, $y) || $y < 1800 || ($hh && ((int)$m[7] > 23 || (int)$m[8] > 59))) return null;
  $dt = new DateTime(sprintf('%04d-%02d-%02d %02d:%02d:%02d', $y, $mo, $d, $hh ? $m[7] : 12, $hh ? $m[8] : 0, $m[9] ?? 0),
    ($m[10] ?? '') !== '' ? new DateTimeZone($m[10] === 'Z' ? 'UTC' : $m[10]) : tzobj());
  return $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

/** Data nel nome del file ("2024-05-01 Gita", "20240501", "2024/05/01.md"): [UTC, titolo restante] o null. */
function import_name_date(string $path): ?array {
  $name = preg_replace('/\.[^.\/]+$/', '', basename($path)) ?? '';
  $d = null; $rest = $name;
  if (preg_match('/^(\d{4})[-_. ](\d{2})[-_. ](\d{2})(?:[T _-]+(\d{2})[.:\-h]?(\d{2})(?!\d))?(?!\d)(.*)$/u', $name, $m)
      || preg_match('/^((?:19|20)\d{2})(\d{2})(\d{2})(?:[T _-]?(\d{2})(\d{2})(?:\d{2})?)?(?!\d)(.*)$/u', $name, $m)) {
    $d = "$m[1]-$m[2]-$m[3]" . ($m[4] !== '' ? " $m[4]:$m[5]" : '');
    $rest = $m[6];
  } elseif (preg_match('/^(\d{1,2})[-_. ](\d{1,2})[-_. ](\d{4})(?!\d)(.*)$/u', $name, $m)) {
    $d = "$m[1]-$m[2]-$m[3]"; $rest = $m[4];
  } elseif (preg_match('~(?:^|/)(\d{4})/(?:\d{4}-)?(\d{2})[^/]*/(\d{2})(?!\d)([^/]*)$~u', preg_replace('/\.[^.\/]+$/', '', $path) ?? '', $m)) {
    $d = "$m[1]-$m[2]-$m[3]"; $rest = $m[4];
  }
  $utc = $d !== null ? import_date($d) : null;
  return $utc === null ? null : [$utc, trim($rest, " -_.,–—")];
}

/** #lavoro/progetti -> lavoro-progetti: snippet non ha tag annidati. */
function import_tag(string $t): string {
  return nlp_tag_normalize(preg_replace('~\s*/\s*~u', '-', trim($t, " \t#/")) ?? '');
}

/* ============================  Lettura  ============================ */

/**
 * Legge tutto e prepara le voci. Ritorna:
 *   notes: [['path','key','raw','title','tags','created','dated','mood','place',
 *            'pinned','archived','files','links','notes','persons'], ...]
 *   skipped: [percorso => motivo]   warn: [avviso, ...]   own: bool (ZIP di snippet)
 */
function import_scan(array $src): array {
  foreach ($src as $p => $f) {
    if (basename($p) === 'snippet.json') {
      $j = json_decode(($f['get'])(), true);
      if (is_array($j['entries'] ?? null)) return import_scan_own($j['entries'], $src, dirname($p) === '.' ? '' : dirname($p) . '/');
    }
  }
  $plan = ['notes' => [], 'skipped' => [], 'warn' => [], 'own' => false];
  $names = import_index($src);
  $used = $fields = [];
  $nested = $undated = 0;
  foreach ($src as $p => $f) {
    if (!preg_match('/\.(md|markdown|txt)$/i', $p)) continue;
    if ($f['size'] > IMPORT_MAX_NOTE) { $plan['skipped'][$p] = 'più grande di ' . fmt_bytes(IMPORT_MAX_NOTE); continue; }
    $text = ($f['get'])();
    $key = 'imp-' . substr(hash('sha256', $p . "\0" . $text), 0, 40);
    if (!mb_check_encoding($text, 'UTF-8')) $text = (string)mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
    $text = str_replace(["\r\n", "\r"], "\n", preg_replace('/^\x{FEFF}/u', '', $text) ?? $text);
    [$fm, $body] = import_front_matter($text);

    $get = static function (string ...$keys) use (&$fm): string|array {
      $out = '';
      foreach ($keys as $k) {
        if (!isset($fm[$k])) continue;
        if ($out === '' || $out === []) $out = $fm[$k];
        unset($fm[$k]);
      }
      return $out;
    };
    $one = static fn(string|array $v): string => trim(is_array($v) ? (string)($v[0] ?? '') : $v);

    $created = null; $dated = 'metadati';
    foreach (['date', 'data', 'created', 'creation date', 'date created', 'created_at', 'created at', 'giorno', 'day'] as $k) {
      $v = $one($get($k));
      $created ??= $v !== '' ? import_date($v) : null;
    }
    $nd = import_name_date($p);
    if ($created === null && $nd) [$created, $dated] = [$nd[0], 'nome del file'];
    if ($created === null && nlp_parse_directives($body)['created_at'] !== null) [$created, $dated] = ['', 'testo'];
    if ($created === null) {
      $undated++;
      [$created, $dated] = $f['mtime'] > 86400 * 365 * 15 && $f['mtime'] <= time() + 86400
        ? [gmdate('Y-m-d H:i:s', min($f['mtime'], time())), 'data del file'] : [now_utc(), 'oggi'];
    }

    $tags = [];
    foreach (['tags', 'tag', 'keywords'] as $k) {
      $v = $get($k);
      foreach (is_array($v) ? $v : (preg_split(str_contains($v, ',') ? '/,/' : '/\s+/', $v) ?: []) as $t) {
        if (str_contains($t, '/')) $nested++;
        if (($t = import_tag($t)) !== '') $tags[$t] = true;
      }
    }
    $body = preg_replace_callback('~(?<![\w#/&(\[])#([\p{L}\p{N}_\-]+(?:/[\p{L}\p{N}_\-]+)+)~u', static function ($m) use (&$nested) {
      $nested++;
      return '#' . str_replace('/', '-', $m[1]);
    }, $body) ?? $body;

    // riquadri di Obsidian: "> [!note] Titolo" -> "> **Titolo**"
    $body = preg_replace_callback('/^(>\s*)\[!([\w-]+)\][+-]?[ \t]*(.*)$/mu',
      static fn($m) => $m[1] . '**' . (trim($m[3]) !== '' ? trim($m[3]) : ucfirst($m[2])) . '**', $body) ?? $body;

    [$body, $files, $links] = import_links($body, $p, $src, $names);
    foreach ($files as $x) $used[$x] = true;

    // titolo: metadati, "# Titolo" in testa (resta dov'e'), nome del file
    $title = $one($get('title', 'titolo'));
    if ($title === '' && !preg_match('/^\s*#\s+\S/u', $body)) {
      $title = $nd ? $nd[1] : (preg_replace('/\.[^.]+$/', '', basename($p)) ?? '');
    }
    $mood = mood_parse($one($get('mood', 'umore')));
    $place = $one($get('place', 'luogo'));
    $loc = $get('location', 'coordinates', 'coordinate');
    $loc = is_array($loc) ? implode(', ', $loc) : $loc;
    if ($loc !== '' && ($c = place_parse($loc)) !== null) $place = $c['lat'] !== null && $place !== '' ? $place . ' (' . place_coords($c) . ')' : ($place ?: $loc);
    $pinned = in_array(strtolower($one($get('pinned'))), ['true', 'yes', '1'], true);
    $get('aliases', 'alias', 'cssclass', 'cssclasses', 'publish', 'id', 'modified', 'updated');
    foreach ($fm as $k => $v) if ($v !== '' && $v !== []) $fields[$k] = ($fields[$k] ?? 0) + 1;

    if (trim($body) === '' && !$files) { $plan['skipped'][$p] = 'vuota'; continue; }
    $plan['notes'][] = ['path' => $p, 'key' => $key, 'raw' => trim($body), 'title' => mb_substr($title, 0, ENTRY_TITLE_MAX, 'UTF-8'),
      'tags' => array_keys($tags), 'created' => $created, 'dated' => $dated, 'mood' => $mood, 'place' => $place,
      'pinned' => $pinned, 'archived' => false, 'files' => $files, 'links' => $links, 'notes' => [], 'persons' => []];
  }
  foreach ($src as $p => $f) {
    if (!isset($used[$p]) && !isset($plan['skipped'][$p]) && !preg_match('/\.(md|markdown|txt)$/i', $p)) $plan['skipped'][$p] = 'nessuna nota lo usa';
  }
  if ($undated) $plan['warn'][] = ($undated === 1 ? 'Una nota non ha' : "$undated note non hanno") . ' una data nei metadati o nel nome: ' . 'vale quella del file o, se manca, oggi.';
  if ($nested) $plan['warn'][] = 'I tag annidati diventano tag semplici: #lavoro/progetti → #lavoro-progetti.';
  if ($fields) { arsort($fields); $plan['warn'][] = 'Campi che snippet non ha e che non verranno importati: ' . implode(', ', array_slice(array_keys($fields), 0, 12)) . '.'; }
  return $plan;
}

/** File per percorso e per nome, senza distinguere maiuscole: per risolvere i collegamenti. */
function import_index(array $src): array {
  $ix = [];
  foreach (array_keys($src) as $p) {
    $low = mb_strtolower($p, 'UTF-8');
    foreach ([$low, preg_replace('/\.(md|markdown)$/', '', $low)] as $k) {
      while (true) {                                  // a/b/c, b/c, c
        $ix[$k][$p] = true;
        $at = strpos($k, '/');
        if ($at === false) break;
        $k = substr($k, $at + 1);
      }
    }
  }
  return $ix;
}

/** Il file a cui punta un collegamento, visto dalla nota $from. */
function import_resolve(string $target, string $from, array $src, array $ix): ?string {
  $t = trim(preg_replace('/[#^].*$/u', '', $target) ?? '');
  if ($t === '') return null;
  $dir = dirname($from) === '.' ? [] : explode('/', dirname($from));
  $parts = $dir;                                      // prima come percorso relativo
  foreach (explode('/', $t) as $x) {
    if ($x === '..') array_pop($parts); elseif ($x !== '.' && $x !== '') $parts[] = $x;
  }
  $rel = implode('/', $parts);
  foreach ([$rel, "$rel.md"] as $c) if (isset($src[$c])) return $c;
  $hits = array_keys($ix[mb_strtolower(ltrim($t, './'), 'UTF-8')] ?? []);
  if (!$hits) return null;
  $here = implode('/', $dir);
  usort($hits, static fn($a, $b) => [dirname($a) !== $here, substr_count($a, '/'), $a] <=> [dirname($b) !== $here, substr_count($b, '/'), $b]);
  return $hits[0];
}

/**
 * Collegamenti e immagini di una nota. I file citati diventano allegati; dove
 * c'era il collegamento a un'altra nota resta il testo piu' un segnaposto
 * \x02n\x03, che import_run() cambia in [[id]]. Ritorna [testo, file, note collegate].
 */
function import_links(string $body, string $from, array $src, array $ix): array {
  $files = $links = [];
  $is_note = static fn(string $p) => (bool)preg_match('/\.(md|markdown|txt)$/i', $p);
  $note = static function (string $show, string $p) use (&$links): string {
    $links[] = $p;
    return $show . " \x02" . (count($links) - 1) . "\x03";
  };
  $body = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $body) ?? $body;
  // [[Nota]], [[Nota|testo]], ![[immagine.png|300]]
  $body = preg_replace_callback('/(!?)\[\[([^\[\]\n|]+)(?:\|([^\[\]\n]*))?\]\]/u', static function ($m) use ($from, $src, $ix, $is_note, $note, &$files) {
    $p = import_resolve($m[2], $from, $src, $ix);
    $show = trim($m[3] ?? '') !== '' ? trim($m[3]) : trim(basename(str_replace('#', ' › ', trim($m[2], '# '))));
    if ($p !== null && !$is_note($p)) { $files[$p] = true; return $m[1] === '!' ? '' : $show; }
    if ($p === null || $p === $from) return $show;
    return $note($show, $p);
  }, $body) ?? $body;
  // ![testo](foto.jpg), [testo](altra.md)
  $body = preg_replace_callback('/(!?)\[([^\[\]\n]*)\]\(<?([^()\s<>]+(?:\([^()\n]*\)[^()\s<>]*)*|[^<>()\n]+)>?(?:\s+"[^"\n]*")?\)/u', static function ($m) use ($from, $src, $ix, $is_note, $note, &$files) {
    if (preg_match('~^(?:[a-z][a-z0-9+.\-]*:|//|#)~i', $m[3])) return $m[0];
    $p = import_resolve(rawurldecode($m[3]), $from, $src, $ix);
    if ($p === null) return $m[0];
    $show = trim($m[2]);
    if (!$is_note($p)) {
      $files[$p] = true;
      return $m[1] === '!' ? ($show === '' || preg_match('/\.\w{2,5}$/', $show) || is_numeric($show) ? '' : "*$show*") : ($show !== '' ? $show : basename($p));
    }
    return $p === $from ? $show : $note($show !== '' ? $show : basename($p), $p);
  }, $body) ?? $body;
  $body = preg_replace("/\n{4,}/", "\n\n\n", $body) ?? $body;
  return [$body, array_keys($files), $links];
}

/** Lo ZIP di snippet: testo grezzo, date, note, allegati e persone com'erano. */
function import_scan_own(array $entries, array $src, string $root): array {
  $plan = ['notes' => [], 'skipped' => [], 'warn' => [], 'own' => true];
  $missing = 0;
  foreach ($entries as $e) {
    if (!is_array($e)) continue;
    $raw = is_string($e['raw'] ?? null) && $e['raw'] !== '' ? $e['raw'] : (string)($e['body'] ?? '');
    $created = import_date((string)($e['created_at_utc'] ?? '') . ' Z');
    $id = (int)($e['id'] ?? 0);
    $name = (string)($e['slug'] ?? "voce $id");
    if (trim($raw) === '' || $created === null) { $plan['skipped'][$name] = 'incompleta'; continue; }
    $files = $info = [];
    foreach ((array)($e['attachments'] ?? []) as $a) {
      $p = import_path($root . (string)($a['file'] ?? ''));
      if ($p === null || !isset($src[$p])) { $missing++; continue; }
      $files[] = $p;
      $info[$p] = ['name' => (string)($a['name'] ?? ''), 'kind' => (string)($a['kind'] ?? ''), 'transcript' => (string)($a['transcript'] ?? '')];
    }
    $plan['notes'][] = ['path' => $name, 'key' => 'imp-' . substr(hash('sha256', $name . "\0" . $created . "\0" . $raw), 0, 40),
      'raw' => $raw, 'title' => '', 'tags' => [], 'created' => $created, 'dated' => 'metadati', 'mood' => null, 'place' => '',
      'pinned' => !empty($e['pinned']), 'archived' => !empty($e['archived']), 'files' => $files, 'links' => [],
      'notes' => array_values(array_filter((array)($e['notes'] ?? []), 'is_array')), 'persons' => array_filter((array)($e['persons'] ?? []), 'is_string'),
      'old' => ['id' => $id, 'slug' => $name], 'info' => $info,
      'source' => in_array($e['source'] ?? '', ['web', 'app', 'telegram', 'import'], true) ? $e['source'] : 'import'];
  }
  if ($missing) $plan['warn'][] = "$missing allegati non sono nell'archivio.";
  return $plan;
}

/* ============================  Scrittura  ============================ */

/** Voce gia' presente: importata prima, o la stessa (data e testo) scritta qui. */
function import_existing(SQLite3 $db, array $n): ?array {
  $st = $db->prepare('SELECT id, slug FROM entries WHERE client_id = :k OR (raw = :r AND created_at = :c) LIMIT 1');
  $st->bindValue(':k', $n['key'], SQLITE3_TEXT);
  $st->bindValue(':r', $n['raw'], SQLITE3_TEXT);
  $st->bindValue(':c', $n['created'], SQLITE3_TEXT);
  return $st->execute()->fetchArray(SQLITE3_ASSOC) ?: null;
}

/**
 * Scrive le voci del piano. Ritorna ['new', 'dup', 'files', 'warn' => [...],
 * 'first' => slug, 'graph' => bool].
 */
function import_run(SQLite3 $db, array $plan, array $src, string $author): array {
  $res = ['new' => 0, 'dup' => 0, 'files' => 0, 'warn' => [], 'first' => null, 'graph' => true];
  $max = max(1, (int)(cfg()['attach_max_bytes'] ?? 20 * 1024 * 1024));
  $tmp = [];
  try {
    db_tx($db, static function () use ($db, $plan, $src, $author, $max, &$tmp, &$res): void {
      $ids = $slugs = $todo = [];
      foreach ($plan['notes'] as $i => $n) {
        $old = import_existing($db, $n);
        if ($old) {
          $res['dup']++;
          $ids[$i] = (int)$old['id']; $slugs[$i] = (string)$old['slug'];
          continue;
        }
        $x = entry_save($db, ['raw' => preg_replace('/ ?\x02\d+\x03/', '', $n['raw']) ?: ENTRY_PLACEHOLDER, 'title' => $n['title'], 'tags' => $n['tags'],
          'mood' => $n['mood'] ?? '', 'place' => $n['place'], 'created_at' => $n['created'], 'pinned' => $n['pinned'],
          'author' => $author, 'source' => $n['source'] ?? 'import', 'bulk' => true]);
        $id = $x['id'];
        $st = $db->prepare('UPDATE entries SET client_id = :k, archived = :a WHERE id = :i');
        $st->bindValue(':k', $n['key'], SQLITE3_TEXT);
        $st->bindValue(':a', (int)$n['archived'], SQLITE3_INTEGER);
        $st->bindValue(':i', $id, SQLITE3_INTEGER);
        $st->execute();
        $ids[$i] = $id; $slugs[$i] = $x['slug']; $todo[] = $i;
        $res['new']++;
        $res['first'] ??= $x['slug'];

        foreach ($n['files'] as $p) {
          $info = $n['info'][$p] ?? [];
          if ($src[$p]['size'] > $max) { $res['warn'][] = "$p: allegato più grande di " . fmt_bytes($max) . ', non importato'; continue; }
          if ($src[$p]['size'] === 0) continue;
          $t = tempnam(sys_get_temp_dir(), 'snippet-imp-');
          $tmp[] = $t;
          ($src[$p]['get'])($t);
          $name = file_clean_name(($info['name'] ?? '') !== '' ? $info['name'] : basename($p));
          $k = file_kind($t, preg_match('/\.(ogg|oga|opus|m4a|mp3|wav|webm)$/i', $p) ? 'audio/x' : '', $name, ($info['kind'] ?? '') === 'voice');
          $a = files_store($db, $id, [['tmp' => $t, 'local' => true, 'name' => $name, 'size' => $src[$p]['size']] + $k]);
          $res['files']++;
          if ($info) {      // copia di snippet: se c'era una trascrizione e' gia' nel testo
            $st = $db->prepare('UPDATE attachments SET transcript = :t, transcript_status = :s WHERE id = :i');
            $has = $info['transcript'] !== '';
            $st->bindValue(':t', $has ? $info['transcript'] : null, $has ? SQLITE3_TEXT : SQLITE3_NULL);
            $st->bindValue(':s', $has ? 'done' : null, $has ? SQLITE3_TEXT : SQLITE3_NULL);
            $st->bindValue(':i', $a[0]['id'], SQLITE3_INTEGER);
            $st->execute();
          }
        }
        foreach ($n['notes'] as $o) {
          $st = $db->prepare('INSERT INTO notes(entry_id, note, author, created_at) VALUES(:e, :n, :a, :c)');
          $st->bindValue(':e', $id, SQLITE3_INTEGER);
          $st->bindValue(':n', (string)($o['note'] ?? ''), SQLITE3_TEXT);
          $st->bindValue(':a', $author, SQLITE3_TEXT);
          $st->bindValue(':c', import_date((string)($o['created_at'] ?? '') . ' Z') ?? $n['created'], SQLITE3_TEXT);
          $st->execute();
        }
        foreach ($n['persons'] as $who) person_add($db, $who);
      }

      // ora che ogni nota ha un numero, i collegamenti
      $by_path = $by_old = [];
      foreach ($plan['notes'] as $i => $n) {
        $by_path[$n['path']] = $i;
        if (isset($n['old'])) { $by_old[(string)$n['old']['id']] = $i; $by_old[$n['old']['slug']] = $i; }
      }
      foreach ($todo as $i) {
        $n = $plan['notes'][$i];
        $raw = (string)$db->querySingle('SELECT raw FROM entries WHERE id = ' . $ids[$i]);
        if ($n['links']) {
          $new = preg_replace_callback('/ ?\x02(\d+)\x03/', static function ($m) use ($n, $by_path, $ids) {
            $to = $by_path[$n['links'][(int)$m[1]]] ?? null;
            return $to === null ? '' : ' [[' . $ids[$to] . ']]';
          }, $n['raw']) ?? $n['raw'];
          // titolo, tag, umore e luogo sono gia' in $raw, attorno allo stesso testo
          $plain = preg_replace('/ ?\x02\d+\x03/', '', $n['raw']) ?? $n['raw'];
          $at = strpos($raw, $plain);
          $new = $at === false ? $raw : substr_replace($raw, $new, $at, strlen($plain));
        } else {
          $new = !$by_old ? $raw : (preg_replace_callback('~\[\[\s*(\d{1,9}|\d{4}-\d{2}-\d{2}-\d+|(\d{1,2})/(\d{1,2})/(\d{4})-(\d+))\s*\]\]~u', static function ($m) use ($by_old, $ids, $slugs) {
            $ref = isset($m[2]) ? sprintf('%04d-%02d-%02d-%d', $m[4], $m[3], $m[2], $m[5]) : $m[1];
            $to = $by_old[$ref] ?? null;
            // una voce che non c'era nell'archivio: il numero ora sarebbe di un'altra
            return $to === null ? "voce $ref" : '[[' . (ctype_digit($ref) ? $ids[$to] : $slugs[$to]) . ']]';
          }, $raw) ?? $raw);
        }
        if ($new !== $raw) entry_update($db, $ids[$i], $new, $author, ['bulk' => true]);
      }
    });
  } catch (Throwable $e) {
    files_undo();
    throw $e;
  } finally {
    foreach ($tmp as $t) @unlink($t);
  }
  if ($res['new']) {
    try { graph_rebuild($db); }
    catch (Throwable $e) {       // le voci ci sono: tag e collegamenti li rifa' la manutenzione notturna
      error_log('snippet: indicizzazione dopo l\'importazione: ' . $e->getMessage());
      $res['graph'] = false;
    }
  }
  return $res;
}

/* ============================  Dal web  ============================ */

/** Cartella d'appoggio fra anteprima e conferma. Le vecchie si tolgono da sole dopo un giorno. */
function import_stage(?string $token = null): string {
  $base = dirname((string)cfg()['db_path']) . '/import';
  if (!is_dir($base) && !@mkdir($base, 0770, true)) throw new RuntimeException('Non posso creare la cartella d\'appoggio per l\'importazione.');
  foreach (glob("$base/*", GLOB_ONLYDIR) ?: [] as $d) if (filemtime($d) < time() - 86400) import_unstage($d);
  if ($token === null) {
    $dir = $base . '/' . bin2hex(random_bytes(12));
    mkdir($dir, 0770);
    return $dir;
  }
  $dir = $base . '/' . $token;
  if (!preg_match('/^[a-f0-9]{24}$/', $token) || !is_dir($dir)) throw new RuntimeException('L\'anteprima è scaduta: scegli di nuovo i file.');
  return $dir;
}

function import_unstage(string $dir): void {
  foreach (glob("$dir/*") ?: [] as $f) @unlink($f);
  @rmdir($dir);
}
