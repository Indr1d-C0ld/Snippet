<?php
declare(strict_types=1);

/**
 * API dell'app Android.
 *
 *   app.php?a=<azione>     JSON: {ok: true, ...} oppure {ok: false, code, error}
 *
 * Si entra con a=pair (codice preso da «Accesso e sicurezza») o a=login (utente
 * e password; col doppio passo acceso, anche un codice di recupero). Si riceve
 * un gettone per quel dispositivo, da mandare in «Authorization: Bearer …»
 * (lib_access.php). Stessi limiti ai tentativi e stesso registro del sito.
 *
 * Senza gettone:  info, pair, login
 * Letture (GET):  me, today, list, entry, file, places
 * Scritture:      save, transcribe, logout
 *
 * Niente sessione PHP ne' cookie: un gettone in un'intestazione non parte da
 * solo da un'altra pagina, quindi il CSRF non serve. Le POST vogliono comunque
 * X-Snippet-App, che un modulo HTML di un altro sito non puo' mettere.
 *
 * Le date sono secondi Unix; i giorni sono di calendario nel fuso di snippet.
 * Regole e limiti sono quelli delle pagine: qui non se ne scrivono di nuove.
 */

const APP_API      = 1;
const APP_LIST     = 30;
const APP_LIST_MAX = 100;

define('SNIPPET_NO_SESSION', true);
ini_set('display_errors', '0');
$_SESSION = [];

function out(array $x, int $http = 200): never {
  http_response_code($http);
  header('Content-Type: application/json; charset=utf-8');
  header('X-Content-Type-Options: nosniff');
  header('Cache-Control: no-store');
  header('Vary: Accept-Encoding');
  $j = (string)json_encode($x, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
  // mod_deflate, di serie, il JSON non lo comprime: in rete mobile conta
  if (strlen($j) > 1024 && str_contains((string)($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''), 'gzip')) {
    $j = (string)gzencode($j, 5);
    header('Content-Encoding: gzip');
  }
  header('Content-Length: ' . strlen($j));
  if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'HEAD') echo $j;
  exit;
}

function ok(array $x = []): never { out(['ok' => true] + $x); }

function fail(string $code, string $msg, int $http = 400): never {
  out(['ok' => false, 'code' => $code, 'error' => $msg], $http);
}

set_exception_handler(static function (Throwable $e): void {
  error_log('snippet app: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
  fail('server', 'Errore del server.', 500);
});

require __DIR__ . '/lib.php';
require __DIR__ . '/lib_access.php';
require __DIR__ . '/lib_nlp.php';
require __DIR__ . '/lib_files.php';
require __DIR__ . '/lib_view.php';
require __DIR__ . '/lib_prompts.php';

/* ------------------------------------------------------------- forme */

function a_time(?string $utc): ?int {
  $t = $utc !== null && $utc !== '' ? strtotime($utc . ' UTC') : false;
  return $t === false ? null : $t;
}

/** Voci pronte da mostrare, con tag e allegati. */
function a_entries(SQLite3 $db, array $rows): array {
  if (!$rows) return [];
  $tags = entries_extra($db, $rows)['tags'];
  $files = [];
  $r = $db->query('SELECT id, entry_id, kind, orig_name, mime, bytes, transcript_status FROM attachments
                   WHERE entry_id IN (' . implode(',', array_map(static fn($x) => (int)$x['id'], $rows)) . ') ORDER BY id');
  while ($f = $r->fetchArray(SQLITE3_ASSOC)) {
    $files[(int)$f['entry_id']][] = [
      'id' => (int)$f['id'], 'kind' => (string)$f['kind'], 'name' => (string)($f['orig_name'] ?: $f['kind']),
      'mime' => (string)$f['mime'], 'bytes' => (int)$f['bytes'], 'transcript' => (string)($f['transcript_status'] ?? ''),
    ];
  }
  return array_map(static fn($x) => [
    'id' => (int)$x['id'], 'slug' => (string)$x['slug'],
    'title' => (string)($x['title'] ?? ''), 'label' => entry_title($x),
    'text' => body_no_tags((string)$x['body']),   // i tag in coda sono gia' in 'tags'
    'day' => local_ymd((string)$x['created_at']),
    'created' => a_time((string)$x['created_at']), 'updated' => a_time($x['updated_at']),
    'source' => (string)$x['source'],
    'pinned' => (int)$x['pinned'] === 1, 'archived' => (int)$x['archived'] === 1,
    'mood' => (int)($x['mood'] ?? 0), 'place' => (string)($x['place'] ?? ''),
    'tags' => array_map(static fn($t) => ['name' => (string)$t['name'], 'auto' => (int)$t['auto'] === 1], $tags[(int)$x['id']] ?? []),
    'files' => $files[(int)$x['id']] ?? [],
  ], $rows);
}

function a_rows(SQLite3Stmt $st): array {
  $out = [];
  $r = $st->execute();
  while ($x = $r->fetchArray(SQLITE3_ASSOC)) $out[] = $x;
  return $out;
}

/** Che cosa sa fare questo server: l'app non deve indovinare i limiti. */
function a_me(SQLite3 $db, array $me): array {
  $l = upload_limits();
  return [
    'user' => (string)$me['username'], 'device' => (string)$me['name'],
    'site' => (string)(cfg()['site_name'] ?? 'snippet'), 'timezone' => tzobj()->getName(),
    'limits' => ['file' => $l['file'], 'post' => $l['post'], 'count' => FILES_MAX_COUNT],
    'transcribe' => ml_enabled(), 'question' => question_enabled($db),
    'moods' => array_values(MOODS),
    'entries' => (int)$db->querySingle('SELECT COUNT(*) FROM entries'),
  ];
}

/* ------------------------------------------------------------ accesso */

$a = (string)($_GET['a'] ?? '');
$post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$writes = ['pair', 'login', 'save', 'transcribe', 'logout'];
if (in_array($a, $writes, true)) {
  if (!$post) fail('method', 'Serve una richiesta POST.', 405);
  if (($_SERVER['HTTP_X_SNIPPET_APP'] ?? '') === '') fail('app', 'Manca X-Snippet-App.', 403);
}

if ($a === 'info') ok(['app' => 'snippet', 'api' => APP_API, 'version' => SNIPPET_VERSION]);

$db = db_rw();

if ($a === 'pair' || $a === 'login') {
  if ((int)$db->querySingle('SELECT COUNT(*) FROM users') === 0) fail('setup', 'Prima crea l\'account dal sito.', 409);
  if (($m = access_locked($db)) !== '') fail('locked', $m, 429);
  $p = static fn(string $k): string => is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
  if ($a === 'pair') {
    $uid = app_pair_use($db, $p('code'));
    if ($uid === 0) {
      access_fail($db, 'app', 'codice di collegamento');
      fail('bad_code', 'Codice non valido o scaduto. Creane uno nuovo dal sito.', 401);
    }
    $how = 'con un codice di collegamento';
  } else {
    $u = access_password($db, trim($p('username')), $p('password'));
    if (!$u) {
      access_fail($db, 'app', 'password');
      fail('bad_login', 'Credenziali non valide.', 401);
    }
    $uid = (int)$u['id'];
    $how = 'con la password';
    if (two_step_on($db)) {
      if (trim($p('recovery')) === '') fail('two_step', 'Il doppio passo è acceso: serve anche un codice di recupero, oppure un codice di collegamento dal sito.', 401);
      if (!recovery_use($db, $uid, $p('recovery'))) {
        access_fail($db, 'app', 'codice di recupero');
        fail('bad_recovery', 'Codice di recupero non valido, o già usato.', 401);
      }
      $how = 'con la password e un codice di recupero, ne restano ' . recovery_left($db, $uid);
    }
  }
  $token = app_device_add($db, $uid, $p('device'), $how);
  ok(['token' => $token] + a_me($db, app_device_auth($db, $token) ?? fail('disabled', 'Account disabilitato.', 403)));
}

$me = app_device_auth($db, bearer_token());
if ($me === null) fail('auth', 'Questo dispositivo non è più collegato.', 401);

/* ------------------------------------------------------------- azioni */

switch ($a) {
  case 'me':
    ok(a_me($db, $me));

  case 'today': {
    $today = local_ymd(now_utc());
    $r = a_rows($db->prepare('SELECT * FROM entries WHERE pinned = 1 AND archived = 0 ORDER BY created_at DESC LIMIT 4'));
    $q = question_enabled($db) ? question_today($db) : '';
    $answered = false;
    foreach ($q !== '' ? question_answers($db, $q, 4) : [] as $x) $answered = $answered || local_ymd((string)$x['created_at']) === $today;
    ok([
      'day' => $today,
      'written' => a_entries($db, entries_between($db, $today, $today, 'DESC')),
      'memories' => array_map(static fn($m) => ['label' => $m['label'], 'day' => $m['day'], 'entries' => a_entries($db, array_slice($m['items'], 0, 2))],
                              array_slice(array_reverse(memories($db)), 0, 3)),
      'pinned' => a_entries($db, array_slice($r, 0, 3)), 'more_pinned' => count($r) > 3,
      'question' => $q === '' ? null : ['text' => $q, 'answered' => $answered],
    ]);
  }

  // Il diario, dalla voce piu' recente. 'next' va rimandato in 'after' per
  // continuare; una voce scritta nel frattempo non sposta quelle dopo.
  case 'list': {
    $n = max(1, min(APP_LIST_MAX, (int)($_GET['limit'] ?? APP_LIST)));
    $where = ['archived = ' . (($_GET['archived'] ?? '') === '1' ? 1 : 0)];
    $bind = [];
    if (($after = (string)($_GET['after'] ?? '')) !== '') {
      if (!preg_match('/^(\d{1,12})-(\d{1,12})$/', $after, $m)) fail('bad', 'Parametro after non valido.');
      $where[] = '(created_at, id) < (:c, :i)';
      $bind += [':c' => gmdate('Y-m-d H:i:s', (int)$m[1]), ':i' => (int)$m[2]];
    }
    if (($from = (string)($_GET['from'] ?? '')) !== '') {   // giorno piu' vecchio, compreso
      if (!preg_match('/^(\d{4})-(\d\d)-(\d\d)$/', $from, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) fail('bad', 'Parametro from non valido.');
      $where[] = 'created_at >= :f';
      $bind[':f'] = days_utc($from, $from)[0];
    }
    $st = $db->prepare('SELECT * FROM entries WHERE ' . implode(' AND ', $where) . ' ORDER BY created_at DESC, id DESC LIMIT ' . ($n + 1));
    foreach ($bind as $k => $v) $st->bindValue($k, $v, is_int($v) ? SQLITE3_INTEGER : SQLITE3_TEXT);
    $rows = a_rows($st);
    $more = count($rows) > $n;
    $rows = array_slice($rows, 0, $n);
    $last = $rows ? end($rows) : null;
    ok(['entries' => a_entries($db, $rows), 'next' => $more ? a_time((string)$last['created_at']) . '-' . $last['id'] : null]);
  }

  case 'entry': {
    $id = entry_resolve_ref($db, (string)($_GET['e'] ?? ''));
    if ($id === null) fail('missing', 'Voce non trovata.', 404);
    $x = $db->querySingle('SELECT * FROM entries WHERE id = ' . $id, true);
    $notes = [];
    foreach (a_rows($db->prepare('SELECT id, note, created_at FROM notes WHERE entry_id = ' . $id . ' ORDER BY created_at, id')) as $o) {
      $notes[] = ['id' => (int)$o['id'], 'text' => (string)$o['note'], 'created' => a_time((string)$o['created_at'])];
    }
    $rel = [];
    foreach (a_rows($db->prepare("SELECT e.id, e.slug, e.title, e.body, e.created_at, MAX(l.kind = 'manual') AS cited, MAX(l.score) AS s
        FROM links l JOIN entries e ON e.id = CASE WHEN l.src_id = $id THEN l.dst_id ELSE l.src_id END
        WHERE (l.src_id = $id OR l.dst_id = $id) AND l.kind <> 'temporal' AND e.id <> $id AND e.archived = 0
        GROUP BY e.id ORDER BY cited DESC, s DESC LIMIT 8")) as $o) {
      $rel[] = ['id' => (int)$o['id'], 'slug' => (string)$o['slug'], 'label' => entry_title($o),
                'day' => local_ymd((string)$o['created_at']), 'cited' => (int)$o['cited'] === 1];
    }
    ok(['entry' => a_entries($db, [$x])[0] + ['raw' => (string)$x['raw']], 'notes' => $notes, 'related' => $rel]);
  }

  // I luoghi gia' usati, coi punti in cui lo sono stati: a riconoscere dove si e'
  // ci pensa il telefono, senza mandare qui la posizione prima di salvare.
  case 'places': {
    $pts = [];
    $r = $db->query("SELECT place, lat, lon FROM entries WHERE place <> '' AND lat IS NOT NULL AND archived = 0
                     GROUP BY place COLLATE NOCASE, lat, lon ORDER BY MAX(created_at) DESC LIMIT 1000");
    while ($x = $r->fetchArray(SQLITE3_ASSOC)) {
      $k = mb_strtolower((string)$x['place'], 'UTF-8');
      if (count($pts[$k] ?? []) < 20) $pts[$k][] = [(float)$x['lat'], (float)$x['lon']];
    }
    $out = [];
    foreach (places_list($db) as $p) {
      if (preg_match('/^-?\d+\.\d+, -?\d+\.\d+$/', (string)$p['place'])) continue;   // solo coordinate: non e' un nome
      $out[] = ['name' => (string)$p['place'], 'n' => (int)$p['n'], 'at' => $pts[mb_strtolower((string)$p['place'], 'UTF-8')] ?? []];
    }
    ok(['near' => PLACE_NEAR, 'places' => $out]);
  }

  case 'file':
    attachment_send($db, (int)($_GET['id'] ?? 0));

  // Come compose.php. client_id e' obbligatorio: l'app ritenta da sola, e lo
  // stesso invio arrivato due volte deve restare una voce sola.
  case 'save': {
    if (upload_overflow()) fail('too_big', 'Gli allegati insieme sono troppo grandi: il massimo per invio è ' . fmt_bytes(upload_limits()['post']) . '.', 413);
    $p = static fn(string $k): string => is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
    if (!preg_match('/^[A-Za-z0-9\-]{8,64}$/', $p('client_id'))) fail('bad', 'Manca client_id.');
    try {
      $files = uploads_collect();
      $body = str_replace("\r\n", "\n", $p('body'));
      $only_meta = trim($body) === '' && !$files && (trim($p('mood')) !== '' || trim($p('place')) !== '');
      if (trim($body) === '' && !$files && !$only_meta) fail('empty', 'Scrivi qualcosa prima di salvare.', 422);
      $res = entry_save($db, [
        'raw' => trim($body) !== '' ? $body : ($only_meta ? '' : ENTRY_PLACEHOLDER),
        'mood' => trim($p('mood')), 'place' => trim($p('place')), 'title' => trim($p('title')),
        'tags' => array_values(array_filter(array_map(static fn($t) => nlp_tag_normalize($t), explode(',', $p('tags'))), static fn($t) => $t !== '')),
        'author' => (string)$me['username'], 'source' => 'app',
        'client_id' => $p('client_id'), 'created_at' => written_at($_POST['written_at'] ?? null), 'files_key' => files_key($files),
      ], static function (int $eid) use ($db, $files): void { files_store($db, $eid, $files); });
    } catch (RuntimeException $e) {
      files_undo();
      fail('refused', $e->getMessage(), 422);   // l'app la tiene e mostra il motivo
    } catch (Throwable $e) {
      files_undo();
      throw $e;
    }
    $x = $db->querySingle('SELECT * FROM entries WHERE id = ' . (int)$res['id'], true);
    ok(['entry' => a_entries($db, [$x])[0], 'duplicate' => !empty($res['duplicate']), 'to_transcribe' => transcribe_waiting($db, (int)$res['id']) !== []]);
  }

  // Lunga: prosegue anche se il telefono chiude la richiesta.
  case 'transcribe': {
    $id = entry_resolve_ref($db, is_string($_POST['e'] ?? null) ? $_POST['e'] : '');
    if ($id === null) fail('missing', 'Voce non trovata.', 404);
    ignore_user_abort(true);
    set_time_limit(0);
    $n = ['done' => 0, 'error' => 0, 'busy' => 0, 'retry' => 0];
    foreach (transcribe_waiting($db, $id) as $f) $n[attachment_transcribe($db, $f, (string)$me['username'])]++;
    ok($n);
  }

  case 'logout':
    app_device_del($db, (int)$me['user_id'], (int)$me['id']);
    ok();
}
fail('unknown', 'Azione sconosciuta.', 404);
