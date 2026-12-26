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
 * Letture:        me, today, list, calendar, search, saved, entry, history, trash,
 *                 tags, tag, people, person, themes, stats, places, file
 * Scritture:      save, transcribe, update, meta, flag, tag_add, delete, note_add,
 *                 note_edit, note_delete, version_restore, version_delete,
 *                 trash_restore, trash_delete, saved_put, saved_delete, tag_rename,
 *                 tag_merge, tag_differ, tag_delete, person_add, person_ignore,
 *                 person_update, person_delete, logout
 *
 * Le letture accettano i parametri anche in una POST: quello che si cerca, e i
 * nomi di tag e persone, cosi' non finiscono nei registri del server web.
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
require __DIR__ . '/lib_search.php';
require __DIR__ . '/lib_browse.php';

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

/** La voce aperta: testo grezzo, note, persone, tema, voci vicine. */
function a_entry(SQLite3 $db, int $id): array {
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
    $rel[] = a_ref($o) + ['cited' => (int)$o['cited'] === 1];
  }
  $people = array_map(static fn($p) => ['id' => (int)$p['id'], 'name' => (string)$p['name']],
    a_rows($db->prepare('SELECT p.id, p.name FROM entry_persons ep JOIN persons p ON p.id = ep.person_id WHERE ep.entry_id = ' . $id . ' ORDER BY ep.mentions DESC, p.name')));
  $theme = $x['cluster'] !== null ? $db->querySingle('SELECT id, label FROM clusters WHERE id = ' . (int)$x['cluster'], true) : null;
  return [
    // 'base' va rimandato con update: dice da quale testo si e' partiti
    'entry' => a_entries($db, [$x])[0] + ['raw' => (string)$x['raw'], 'base' => hash('sha256', (string)$x['raw'])],
    'notes' => $notes, 'related' => $rel, 'people' => $people,
    'theme' => $theme ? ['id' => (int)$theme['id'], 'label' => (string)$theme['label']] : null,
    'versions' => (int)$db->querySingle('SELECT COUNT(*) FROM entry_revisions WHERE entry_id = ' . $id),
  ];
}

/** Il minimo per nominare una voce in un elenco. */
function a_ref(array $x): array {
  return ['id' => (int)$x['id'], 'slug' => (string)$x['slug'], 'label' => entry_title($x), 'day' => local_ymd((string)$x['created_at'])];
}

/** Un giorno 'AAAA-MM-GG' che esiste, o un errore. */
function a_day(string $s, string $name): string {
  if (!preg_match('/^(\d{4})-(\d\d)-(\d\d)$/', $s, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) fail('bad', "Parametro $name non valido.");
  return $s;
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
$writes = ['pair', 'login', 'save', 'transcribe', 'logout', 'update', 'meta', 'flag', 'tag_add', 'delete',
           'note_add', 'note_edit', 'note_delete', 'version_restore', 'version_delete', 'trash_restore', 'trash_delete',
           'saved_put', 'saved_delete', 'tag_rename', 'tag_merge', 'tag_differ', 'tag_delete',
           'person_add', 'person_ignore', 'person_update', 'person_delete'];
if ($post || in_array($a, $writes, true)) {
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

$user = (string)$me['username'];
$in = static fn(string $k): string => is_string($_POST[$k] ?? null) ? $_POST[$k] : (is_string($_GET[$k] ?? null) ? $_GET[$k] : '');
$num = static fn(string $k): int => ctype_digit($in($k)) ? (int)$in($k) : 0;
$entry = static fn(): int => entry_resolve_ref($db, $in('e')) ?? fail('missing', 'Voce non trovata.', 404);
/** Una riga che deve esistere: ritorna il suo id. */
$row = static function (string $table, string $what) use ($db, $num): int {
  $id = $num('id');
  return $db->querySingle("SELECT 1 FROM $table WHERE id = $id") ? $id : fail('missing', $what, 404);
};
/** Le regole delle pagine rifiutano con un'eccezione: l'app ne mostra il motivo. */
$do = static function (callable $f): mixed {
  try { return $f(); } catch (RuntimeException $e) { fail('refused', $e->getMessage(), 422); }
};
$people_changed = static function () use ($db): void { persons_reindex($db); graph_rebuild($db); };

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
  // Filtri: from e to (giorni, compresi), tag (nome), person, theme (id),
  // pinned, photo, audio; archived: 1 solo quelle, all tutte.
  case 'list': {
    $n = max(1, min(APP_LIST_MAX, $in('limit') === '' ? APP_LIST : $num('limit')));
    $arch = $in('archived');
    $where = $arch === 'all' ? ['1'] : ['e.archived = ' . ($arch === '1' ? 1 : 0)];
    $bind = [];
    foreach (['pinned', 'photo', 'audio'] as $k) if ($in($k) === '1') $where[] = FILTERS[$k][2];
    if ($in('tag') !== '') {
      $where[] = 'e.id IN (SELECT et.entry_id FROM entry_tags et JOIN tags t ON t.id = et.tag_id WHERE t.name = :t)';
      $bind[':t'] = nlp_tag_normalize($in('tag'));
    }
    if ($in('person') !== '') $where[] = 'e.id IN (SELECT entry_id FROM entry_persons WHERE person_id = ' . $num('person') . ')';
    if ($in('theme') !== '') $where[] = 'e.cluster = ' . $num('theme');
    if ($in('from') !== '') {
      $where[] = 'e.created_at >= :f';
      $day = a_day($in('from'), 'from'); $bind[':f'] = days_utc($day, $day)[0];
    }
    if ($in('to') !== '') {
      $where[] = 'e.created_at <= :o';
      $day = a_day($in('to'), 'to'); $bind[':o'] = days_utc($day, $day)[1];
    }
    $run = static function (string $sql) use ($db, &$bind): array {
      $st = $db->prepare($sql);
      foreach ($bind as $k => $v) $st->bindValue($k, $v, is_int($v) ? SQLITE3_INTEGER : SQLITE3_TEXT);
      return a_rows($st);
    };
    $total = null;
    if (($after = $in('after')) !== '') {
      if (!preg_match('/^(\d{1,12})-(\d{1,12})$/', $after, $m)) fail('bad', 'Parametro after non valido.');
      $where[] = '(e.created_at, e.id) < (:c, :i)';
      $bind += [':c' => gmdate('Y-m-d H:i:s', (int)$m[1]), ':i' => (int)$m[2]];
    } else {
      $total = (int)$run('SELECT COUNT(*) AS c FROM entries e WHERE ' . implode(' AND ', $where))[0]['c'];
    }
    $rows = $run('SELECT e.* FROM entries e WHERE ' . implode(' AND ', $where) . ' ORDER BY e.created_at DESC, e.id DESC LIMIT ' . ($n + 1));
    $more = count($rows) > $n;
    $rows = array_slice($rows, 0, $n);
    $last = $rows ? end($rows) : null;
    ok(['entries' => a_entries($db, $rows), 'next' => $more ? a_time((string)$last['created_at']) . '-' . $last['id'] : null]
       + ($total === null ? [] : ['total' => $total]));
  }

  // Quante voci in ogni giorno di un mese (month=AAAA-MM), e il primo mese scritto.
  case 'calendar': {
    $from = a_day($in('month') . '-01', 'month');
    [$x, $y] = days_utc($from, (new DateTime($from, tzobj()))->format('Y-m-t'));
    $days = [];
    foreach (a_rows($db->prepare("SELECT created_at FROM entries WHERE archived = 0 AND created_at BETWEEN '$x' AND '$y'")) as $o) {
      $k = local_ymd((string)$o['created_at']);
      $days[$k] = ($days[$k] ?? 0) + 1;
    }
    $first = $db->querySingle('SELECT MIN(created_at) FROM entries WHERE archived = 0');
    ok(['days' => (object)$days, 'first' => $first ? substr(local_ymd((string)$first), 0, 7) : null]);
  }

  // Come search.php: q coi filtri scritti nel testo, mode, sort, archived, page.
  // In 'snip' le parole trovate stanno fra \x02 e \x03.
  case 'search': {
    $q = trim($in('q'));
    if ($q === '') fail('empty', 'Scrivi che cosa cercare.', 422);
    $page = max(1, $num('page'));
    $r = search_run($db, $q, $in('mode') ?: 'auto', $page, 25, $in('archived') === '1', $in('sort') === 'date' ? 'date' : 'rel');
    $out = a_entries($db, $r['items']);
    foreach ($r['items'] as $i => $x) $out[$i] += ['snip' => (string)$x['snip'], 'sim' => $x['sim'] === null ? null : (int)round($x['sim'] * 100)];
    ok(['entries' => $out, 'total' => $r['total'], 'more' => $page * 25 < $r['total'],
        'mode' => $r['mode'], 'filters' => $r['parsed']['desc'], 'note' => $r['note']]);
  }

  case 'saved':
    ok(['saved' => saved_all($db, $user)]);
  case 'saved_put':
    $do(static fn() => saved_put($db, $user, $in('name'), $in('q')));
    ok(['saved' => saved_all($db, $user)]);
  case 'saved_delete':
    saved_delete($db, $user, $num('id'));
    ok(['saved' => saved_all($db, $user)]);

  case 'entry':
    ok(a_entry($db, $entry()));

  /* ---- sulla voce: rispondono con la voce aggiornata ---- */

  // Come edit.php. 'base' e' quello ricevuto con la voce: se nel frattempo il
  // testo e' cambiato altrove non si sovrascrive, e si manda quello di adesso.
  case 'update': {
    $id = $entry();
    $raw = str_replace("\r\n", "\n", $in('raw'));
    if (trim($raw) === '') fail('empty', 'Il corpo non può essere vuoto.', 422);
    $cur = (string)$db->querySingle('SELECT raw FROM entries WHERE id = ' . $id);
    $base = hash('sha256', $cur);
    if (!hash_equals($base, $in('base'))) {
      out(['ok' => false, 'code' => 'changed', 'error' => 'Mentre scrivevi, la voce è stata cambiata altrove.', 'base' => $base, 'raw' => $cur], 409);
    }
    if ($raw !== $cur) $do(static fn() => entry_update($db, $id, $raw, $user));
    ok(a_entry($db, $id));
  }

  case 'meta': {   // mood e place: chi manca non si tocca, vuoto si toglie
    $id = $entry();
    $do(static function () use ($db, $id, $in, $user): void {
      $raw = (string)$db->querySingle('SELECT raw FROM entries WHERE id = ' . $id);
      $new = raw_put_meta($db, $raw, array_filter(['mood' => $_POST['mood'] ?? null, 'place' => $_POST['place'] ?? null], 'is_string'));
      if (trim($new) === '') throw new RuntimeException('Questa voce contiene solo umore e luogo: per toglierli entrambi, eliminala.');
      if ($new !== $raw) entry_update($db, $id, $new, $user, ['reason' => 'umore e luogo']);
    });
    ok(a_entry($db, $id));
  }

  case 'flag': {
    $id = $entry();
    foreach (['pinned', 'archived'] as $k) {
      if (in_array($in($k), ['0', '1'], true)) $db->exec("UPDATE entries SET $k = " . $in($k) . ' WHERE id = ' . $id);
    }
    ok(a_entry($db, $id));
  }

  case 'tag_add': {
    $id = $entry();
    $name = nlp_tag_normalize($in('name'));
    if ($name === '') fail('refused', 'Il nome del tag non è valido.', 422);
    $raw = (string)$db->querySingle('SELECT raw FROM entries WHERE id = ' . $id);
    $do(static fn() => entry_update($db, $id, nlp_merge_tags_into_raw($raw, [$name]), $user, ['reason' => 'tag']));
    ok(a_entry($db, $id));
  }

  case 'note_add': {
    $id = $entry();
    if (trim($in('note')) === '') fail('empty', 'La nota è vuota.', 422);
    note_add($db, $id, trim($in('note')), $user);
    ok(a_entry($db, $id));
  }
  case 'note_edit':
  case 'note_delete': {
    $n = $row('notes', 'Nota non trovata.');
    $id = (int)$db->querySingle('SELECT entry_id FROM notes WHERE id = ' . $n);
    if ($a === 'note_delete') $db->exec('DELETE FROM notes WHERE id = ' . $n);
    elseif (trim($in('note')) === '') fail('empty', 'La nota è vuota.', 422);
    else note_edit($db, $n, trim($in('note')));
    ok(a_entry($db, $id));
  }

  /* ---- cronologia e cestino ---- */

  // Le versioni di prima, con che cosa e' cambiato subito dopo: [['=' | '-' | '+', testo], ...].
  case 'history': {
    $id = $entry();
    $next = (string)$db->querySingle('SELECT raw FROM entries WHERE id = ' . $id);
    $out = [];
    foreach (revisions_for_entry($db, $id) as $v) {
      $out[] = ['id' => (int)$v['id'], 'saved' => a_time((string)$v['saved_at']), 'replaced' => a_time((string)$v['replaced_at']),
                'editor' => (string)$v['editor'], 'reason' => (string)$v['reason'], 'diff' => text_diff((string)$v['raw'], $next)];
      $next = (string)$v['raw'];
    }
    ok(['versions' => $out]);
  }
  case 'version_restore': {
    $id = $entry();
    $do(static fn() => revision_restore($db, $id, $num('id'), $user));
    ok(a_entry($db, $id));
  }
  case 'version_delete':   // id, oppure all=1
    if ($in('all') !== '1' && $num('id') === 0) fail('bad', 'Quale versione?');
    ok(['deleted' => revision_delete($db, $entry(), $in('all') === '1' ? null : $num('id'))]);

  case 'delete': {
    $r = entry_delete($db, $entry(), $user);
    ok(['trash_id' => $r['trash_id'], 'days' => $r['days']]);
  }
  case 'trash':
    ok(['days' => trash_days(), 'items' => array_map(static fn($x) => [
      'id' => (int)$x['id'], 'label' => (string)$x['label'], 'files' => (int)$x['files'], 'deleted' => a_time((string)$x['deleted_at']),
      'left' => max(0, trash_days() - (int)floor((time() - a_time((string)$x['deleted_at'])) / 86400)),
    ], trash_list($db))]);
  case 'trash_restore':
    ok($do(static fn() => trash_restore($db, $num('id'))));
  case 'trash_delete':   // per sempre: id, oppure all=1
    if ($in('all') === '1') foreach (trash_list($db) as $x) trash_purge($db, (int)$x['id']);
    else trash_purge($db, $row('trash', 'Voce non presente nel cestino.'));
    ok();

  /* ---- tag, persone, temi ---- */

  case 'tags':
    ok(['tags' => array_map(static fn($t) => ['id' => (int)$t['id'], 'name' => (string)$t['name'], 'auto' => $t['kind'] === 'auto',
                                              'n' => (int)$t['c'], 'last' => a_time($t['last_used'])], tags_all($db)),
        'similar' => array_map(static fn($m) => ['from_id' => (int)$m['from_id'], 'from' => (string)$m['from'], 'into_id' => (int)$m['into_id'],
                                                 'into' => (string)$m['into'], 'reason' => (string)$m['reason'], 'n' => (int)$m['uses']], nlp_tag_merge_candidates($db, 20))]);
  case 'tag': {
    $st = $db->prepare('SELECT id, name, kind FROM tags WHERE name = :n');
    $st->bindValue(':n', nlp_tag_normalize($in('name')), SQLITE3_TEXT);
    $t = a_rows($st)[0] ?? fail('missing', 'Tag non trovato.', 404);
    ok(['id' => (int)$t['id'], 'name' => (string)$t['name'], 'auto' => $t['kind'] === 'auto',
        'with' => array_map(static fn($x) => ['name' => (string)$x['name'], 'n' => (int)$x['c']], array_slice(tag_with($db, (int)$t['id']), 0, 12))]);
  }
  case 'tag_rename': {
    $id = $row('tags', 'Tag non trovato.');
    $r = $do(static fn() => tag_rename($db, $id, $in('name'), $user));
    ok(['name' => $r['name'], 'merged' => $r['merged'], 'n' => (int)$r['n']]);
  }
  case 'tag_merge':
    ok(['n' => $do(static fn() => db_tx($db, static fn() => tag_merge($db, $num('from'), $num('into'), $user)))]);
  case 'tag_differ':
    tag_merge_dismiss($db, $in('from') . '|' . $in('into'));
    ok();
  case 'tag_delete': {
    $id = $row('tags', 'Tag non trovato.');
    ok(['n' => $do(static fn() => db_tx($db, static fn() => tag_delete($db, $id, $user)))]);
  }

  case 'people': {
    $c = person_candidates_all($db);
    $names = static fn(array $l) => array_map(static fn($k, $n) => ['name' => (string)$k, 'n' => (int)$n], array_keys($l), $l);
    ok(['people' => array_map(static fn($p) => ['id' => (int)$p['id'], 'name' => (string)$p['name'], 'aliases' => (string)$p['aliases'],
                                                'n' => (int)$p['n'], 'last' => a_time($p['last'])], persons_all($db)),
        'likely' => $names($c['likely']), 'other' => $names(array_slice($c['other'], 0, 50, true))]);
  }
  case 'person': {
    $id = $row('persons', 'Persona non trovata.');
    $p = $db->querySingle('SELECT * FROM persons WHERE id = ' . $id, true);
    $d = person_detail($db, $id);
    ok(['id' => $id, 'name' => (string)$p['name'], 'aliases' => (string)$p['aliases'], 'note' => (string)($p['note'] ?? ''),
        'with' => array_map(static fn($x) => ['id' => (int)$x['id'], 'name' => (string)$x['name'], 'n' => (int)$x['c']], $d['with']),
        'tags' => array_map(static fn($x) => ['name' => (string)$x['name'], 'n' => (int)$x['c']], $d['tags'])]);
  }
  case 'person_add': {
    if (trim($in('name')) === '') fail('refused', 'Il nome non può essere vuoto.', 422);
    $id = $do(static fn() => person_add($db, trim($in('name')), $in('aliases')));
    $people_changed();
    ok(['id' => $id]);
  }
  case 'person_ignore':
    if (trim($in('name')) !== '') person_ignore($db, trim($in('name')));
    ok();
  case 'person_update': {
    $id = $row('persons', 'Persona non trovata.');
    $do(static fn() => person_update($db, $id, $in('name'), $in('aliases'), $in('note')));
    $people_changed();
    ok();
  }
  case 'person_delete':
    person_remove($db, $row('persons', 'Persona non trovata.'));
    $people_changed();
    ok();

  case 'themes':
    ok(['themes' => array_map(static function ($t) use ($db) {
      $d = theme_detail($db, (int)$t['id']);
      return ['id' => (int)$t['id'], 'label' => (string)$t['label'], 'n' => (int)$t['size'], 'recent' => (int)$t['recent'],
              'first' => a_time((string)$t['first']), 'last' => a_time((string)$t['last']),
              'people' => array_map(static fn($p) => ['id' => (int)$p['id'], 'name' => (string)$p['name']], $d['persons'])];
    }, array_values(themes_all($db)))]);

  case 'stats': {
    $s = stats_data($db);
    $from = (new DateTime('now', tzobj()))->modify('-370 days')->format('Y-m-d');
    $refs = static fn(array $l, int $n) => array_map(static fn($x) => ['slug' => (string)$x['slug'], 'label' => entry_title($x)] + (isset($x['deg']) ? ['n' => (int)$x['deg']] : []), array_slice($l, 0, $n));
    $avg = static fn(array $x) => round($x[0] / $x[1], 2);
    ksort($s['weekm']); ksort($s['wdm']);
    ok([
      'entries' => $s['tot']['entries'], 'archived' => $s['tot']['archived'], 'words' => $s['tot']['words'], 'notes' => $s['tot']['notes'],
      'attachments' => $s['tot']['attach'], 'tags' => $s['tot']['tags_m'] + $s['tot']['tags_a'], 'links' => $s['tot']['links'],
      'average' => $s['avg_words'], 'active' => $s['active_days'], 'streak' => $s['current'], 'longest' => $s['longest'], 'first' => $s['first_day'],
      'days' => (object)array_filter($s['days'], static fn($d) => $d >= $from, ARRAY_FILTER_USE_KEY),
      'months' => (object)$s['m12'], 'hours' => array_values($s['heat']),
      'top_tags' => array_map(static fn($t) => ['name' => (string)$t['name'], 'n' => (int)$t['c']], $s['toptags']),
      'moods' => array_values($s['moods']), 'mood_average' => $s['nmood'] ? round($s['avgmood'], 2) : null,
      'mood_weeks' => (object)array_map($avg, array_slice($s['weekm'], -26, null, true)),
      'mood_weekdays' => (object)array_map($avg, $s['wdm']),
      'mood_with' => array_map(static fn($x) => ['kind' => $x['kind'], 'name' => (string)$x['name'], 'n' => (int)$x['n'], 'average' => round((float)$x['a'], 2)], $s['with']),
      'places' => array_map(static fn($p) => ['name' => (string)$p['place'], 'n' => (int)$p['n']], $s['places']),
      'hubs' => $refs($s['hubs'], 10), 'isolated' => $refs($s['orphans'], 15), 'isolated_total' => count($s['orphans']),
      'words_top' => array_map(static fn($v) => ['name' => (string)$v['term'], 'n' => (int)$v['f']], $s['vocab']),
    ]);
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
    $id = $entry();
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
