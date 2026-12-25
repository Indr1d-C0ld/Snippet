<?php
declare(strict_types=1);

/**
 * snippet - funzioni condivise.
 * Base ereditata da RSSIntel/webapp/lib.php (sessione, CSRF, utenti, helper
 * data), piu' l'ensure automatico dello schema e alcuni helper propri.
 */

/** Configurazione da config.php (memoizzata per l'intera richiesta). */
function cfg(): array {
  static $c = null;
  if ($c === null) {
    // SNIPPET_CONFIG: file di configurazione alternativo (test automatici,
    // script CLI su un DB di prova). Mai impostata in produzione.
    $env = getenv('SNIPPET_CONFIG');
    $f = ($env !== false && $env !== '') ? $env : dirname(__DIR__) . '/config.php';
    if (!is_file($f)) {
      $f = __DIR__ . '/config.php'; // layout piatto (webapp servita dalla root)
    }
    if (!is_file($f)) {
      http_response_code(500);
      die('config.php mancante: copia config.sample.php in config.php e adatta i valori.');
    }
    $c = require $f;
  }
  return $c;
}

/** Percorso di schema.sql (accanto a config.php o dentro webapp/). */
function schema_path(): ?string {
  foreach ([dirname(__DIR__) . '/schema.sql', __DIR__ . '/schema.sql'] as $p) {
    if (is_file($p)) return $p;
  }
  return null;
}

/**
 * Crea il file DB e applica schema.sql se non esiste ancora. Idempotente e
 * a basso costo (un is_file() per richiesta). Evita il passo manuale
 * "sqlite3 snippet.db < schema.sql" in fase di deploy.
 */
function snippet_db_ensure(): void {
  static $done = false;
  if ($done) return;
  $done = true;

  $path = cfg()['db_path'];
  $fresh = !(is_file($path) && filesize($path) > 0);
  if ($fresh) {
    $dir = dirname($path);
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
  }

  $db = new SQLite3($path, SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);
  $db->busyTimeout(5000);
  $db->enableExceptions(true);
  if ($fresh) {
    $sql = schema_path();
    if ($sql !== null) $db->exec((string)file_get_contents($sql));
  }
  db_migrate($db);
  $db->close();
}

/**
 * Porta lo schema all'ultima versione applicando, in ordine e ognuna nella
 * sua transazione, le migrazioni di migrations.php con numero maggiore di
 * PRAGMA user_version. schema.sql e' la base (versione 1): ogni modifica
 * successiva vive SOLO in migrations.php, cosi' un'installazione nuova e una
 * esistente arrivano allo stesso schema per la stessa strada.
 * Costo a regime: una lettura di user_version per richiesta.
 */
function db_migrate(SQLite3 $db): int {
  $cur = (int)$db->querySingle('PRAGMA user_version');
  $all = require __DIR__ . '/migrations.php';
  $target = $all ? max(array_keys($all)) : 1;
  if ($cur >= $target) return $cur;

  db_migration_snapshot($db, $cur, $target);
  ksort($all);
  foreach ($all as $v => $step) {
    if ($v <= $cur) continue;
    $db->exec('BEGIN IMMEDIATE');
    try {
      // ricontrollo dentro il lock: un'altra richiesta puo' averla appena fatta
      if ((int)$db->querySingle('PRAGMA user_version') >= $v) { $db->exec('COMMIT'); continue; }
      if (is_callable($step)) $step($db); else $db->exec((string)$step);
      $db->exec('PRAGMA user_version = ' . (int)$v);
      $db->exec('COMMIT');
    } catch (Throwable $e) {
      $db->exec('ROLLBACK');
      throw new RuntimeException("migrazione $v fallita: " . $e->getMessage(), 0, $e);
    }
  }
  return (int)$db->querySingle('PRAGMA user_version');
}

/**
 * Copia di sicurezza del database accanto all'originale, prima di applicare
 * migrazioni a un diario che contiene gia' delle voci. Se non riesce, la
 * migrazione non parte: meglio fermarsi che modificare dati senza una copia.
 * Il file si puo' cancellare a mano quando tutto risulta a posto.
 */
function db_migration_snapshot(SQLite3 $db, int $from, int $to): void {
  $path = (string)$db->querySingle("SELECT file FROM pragma_database_list WHERE name = 'main'");
  if ($path === '') return;                                       // database in memoria
  if ((int)$db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'entries'") === 0) return;
  if ((int)$db->querySingle('SELECT COUNT(*) FROM entries') === 0) return;
  $copy = preg_replace('/\.db$/', '', $path) . ".prima-di-v$to.db";
  if (is_file($copy)) return;                                     // gia' fatta (o in corso) da un'altra richiesta
  try {
    $db->exec("VACUUM INTO '" . SQLite3::escapeString($copy) . "'");
    @chmod($copy, 0600);
  } catch (Throwable $e) {
    if (is_file($copy)) return;                                   // creata nel frattempo da un'altra richiesta
    throw new RuntimeException("copia di sicurezza prima della migrazione $from -> $to non riuscita: " . $e->getMessage(), 0, $e);
  }
}

/**
 * Esegue $fn in una transazione: o si scrive tutto o niente. Se una
 * transazione e' gia' aperta usa un SAVEPOINT, quindi si puo' annidare.
 * BEGIN IMMEDIATE prende subito il lock di scrittura: una transazione che
 * parte in lettura e poi scrive fallirebbe con "database is locked" senza
 * attendere il busyTimeout.
 */
function db_tx(SQLite3 $db, callable $fn): mixed {
  static $n = 0;
  $sp = null;
  try {
    $db->exec('BEGIN IMMEDIATE');
  } catch (Throwable $e) {
    if (!str_contains($e->getMessage(), 'within a transaction')) throw $e;
    $sp = 'snippet_sp' . (++$n);
    $db->exec("SAVEPOINT $sp");
  }
  try {
    $res = $fn();
    $db->exec($sp === null ? 'COMMIT' : "RELEASE $sp");
    return $res;
  } catch (Throwable $e) {
    try { $db->exec($sp === null ? 'ROLLBACK' : "ROLLBACK TO $sp; RELEASE $sp"); }
    catch (Throwable $ignored) { /* transazione gia' chiusa da SQLite */ }
    throw $e;
  }
}

/** Valore della tabella kv (impostazioni e stato persistente), o $def. */
function kv_get(SQLite3 $db, string $key, ?string $def = null): ?string {
  $st = $db->prepare('SELECT value FROM kv WHERE key = :k');
  $st->bindValue(':k', $key, SQLITE3_TEXT);
  $r = $st->execute()->fetchArray(SQLITE3_ASSOC);
  return $r ? (string)$r['value'] : $def;
}

function kv_set(SQLite3 $db, string $key, ?string $val): void {
  if ($val === null) {
    $st = $db->prepare('DELETE FROM kv WHERE key = :k');
    $st->bindValue(':k', $key, SQLITE3_TEXT);
  } else {
    $st = $db->prepare("INSERT INTO kv(key, value, updated_at) VALUES(:k, :v, datetime('now'))
                        ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at");
    $st->bindValue(':k', $key, SQLITE3_TEXT);
    $st->bindValue(':v', $val, SQLITE3_TEXT);
  }
  $st->execute();
}

function db_ro(): SQLite3 {
  snippet_db_ensure();
  $db = new SQLite3(cfg()['db_path'], SQLITE3_OPEN_READONLY);
  $db->busyTimeout(3000);
  $db->enableExceptions(true);
  $db->exec('PRAGMA foreign_keys=ON;');
  return $db;
}

function db_rw(): SQLite3 {
  snippet_db_ensure();
  $db = new SQLite3(cfg()['db_path'], SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);
  $db->busyTimeout(5000);
  $db->enableExceptions(true);
  $db->exec('PRAGMA journal_mode=WAL;');
  $db->exec('PRAGMA foreign_keys=ON;');
  return $db;
}

function h(string $s): string {
  return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/* =====================  Data / ora  ===================== */

function tzobj(): DateTimeZone {
  static $tz = null;
  if ($tz === null) {
    try { $tz = new DateTimeZone((string)(cfg()['timezone'] ?? 'UTC')); }
    catch (Throwable $e) { $tz = new DateTimeZone('UTC'); }
  }
  return $tz;
}

/** Timestamp corrente in UTC, formato del DB. */
function now_utc(): string {
  return gmdate('Y-m-d H:i:s');
}

/**
 * Data/ora UTC del DB -> formato italiano nel fuso configurato.
 *   fmt_dt('2026-09-03 21:14:34')        -> '03/09/2026 23:14'
 *   fmt_dt('2026-09-03 21:14:34', false) -> '03/09/2026'
 */
function fmt_dt(?string $s, bool $with_time = true): string {
  $s = trim((string)$s);
  if ($s === '' || str_starts_with($s, '0000-00-00')) return '';
  try {
    $dt = new DateTime($s, new DateTimeZone('UTC'));
    $dt->setTimezone(tzobj());
    return $dt->format($with_time ? 'd/m/Y H:i' : 'd/m/Y');
  } catch (Throwable $e) {
    return $s;
  }
}

/** Giorno di calendario 'AAAA-MM-GG' -> 'GG/MM/AAAA'. */
function fmt_day(string $s): string {
  return preg_match('~^(\d{4})-(\d{2})-(\d{2})~', $s, $m) ? "$m[3]/$m[2]/$m[1]" : $s;
}

/** Data locale 'AAAA-MM-GG' a partire da un timestamp UTC del DB. */
function local_ymd(string $utc): string {
  try {
    $dt = new DateTime($utc, new DateTimeZone('UTC'));
    $dt->setTimezone(tzobj());
    return $dt->format('Y-m-d');
  } catch (Throwable $e) {
    return substr($utc, 0, 10);
  }
}

/* =====================  Sessione + CSRF  ===================== */

/**
 * La sessione e' deliberatamente ISOLATA dalle altre applicazioni ospitate
 * sullo stesso dominio: nome del cookie dedicato e path ristretto alla sola
 * cartella dell'app. Senza questo, due app che usano il default `PHPSESSID`
 * su path `/` condividono lo stesso file di sessione (stesso save_path) e
 * quindi le stesse chiavi (`uid`, `uname`, `role`): autenticarsi su una
 * varrebbe come autenticarsi sull'altra.
 *
 * Gli endpoint in api/ non usano sessioni (autenticano con bearer token):
 * definiscono SNIPPET_NO_SESSION prima di includere questo file, cosi' non
 * si creano file di sessione inutili a ogni messaggio del bot.
 */
if (!defined('SNIPPET_NO_SESSION') && session_status() === PHP_SESSION_NONE) {
  $C = cfg();

  session_name((string)($C['session_name'] ?? 'SNIPPETSESS'));
  session_set_cookie_params([
    'lifetime' => 0,
    'path'     => (string)($C['session_cookie_path'] ?? '/'),
    'httponly' => true,
    'samesite' => 'Lax',
    'secure'   => request_https(),
  ]);
  ini_set('session.use_strict_mode', '1');   // un id di sessione inventato altrove non vale
  session_start();

  if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
  }
}

/** La richiesta e' arrivata in HTTPS? */
function request_https(): bool {
  return (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
      || (int)($_SERVER['SERVER_PORT'] ?? 0) === 443;
}

function csrf_token(): string {
  return (string)($_SESSION['csrf'] ?? '');
}

/** Gettone di «Authorization: Bearer …», o ''. Apache non sempre lo mette in $_SERVER. */
function bearer_token(): string {
  $hdr = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
  if ($hdr === '' && function_exists('apache_request_headers')) {
    foreach (apache_request_headers() as $k => $v) {
      if (strcasecmp((string)$k, 'Authorization') === 0) { $hdr = (string)$v; break; }
    }
  }
  return preg_match('/^Bearer\s+(.+)$/i', trim($hdr), $m) ? trim($m[1]) : '';
}

function csrf_check(): bool {
  $t = (string)($_POST['csrf'] ?? '');
  return $t !== '' && hash_equals((string)($_SESSION['csrf'] ?? ''), $t);
}

/** Avviso mostrato quando un modulo di scrittura arriva con un token scaduto. */
const CSRF_RETRY_MSG = 'La pagina era aperta da troppo tempo e non ho salvato. '
                     . 'Il testo e\' ancora qui sotto: premi di nuovo il pulsante per salvarlo.';

/**
 * Per le pagine in cui si scrive (compose, edit): come require_login(), ma se
 * la sessione e' scaduta mentre si scriveva non butta via il testo inviato
 * nei campi $fields. Con JavaScript ci pensa pwa.js, che ha gia' la bozza sul
 * dispositivo; senza, il testo torna in una pagina da cui si puo' copiare.
 */
function require_login_keep(string ...$fields): void {
  if (auth_user() !== null) return;
  if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') require_login();
  http_response_code(401);
  if (($_POST['ajax'] ?? '') === '1') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'login' => true, 'error' => 'Sessione scaduta: accedi di nuovo.'], JSON_UNESCAPED_UNICODE);
    exit;
  }
  $text = trim(implode("\n\n", array_filter(array_map(static fn($f) => (string)($_POST[$f] ?? ''), $fields))));
  $next = (string)($_SERVER['REQUEST_URI'] ?? '');
  require_once __DIR__ . '/nav.php';
  page_start('Sessione scaduta', '', ['sub' => 'Il testo non è ancora stato salvato']);
  ?>
  <p>Copia il testo da qui, poi accedi di nuovo e incollalo.</p>
  <textarea class="compose-body" aria-label="Testo non salvato" readonly><?=h($text)?></textarea>
  <div class="azioni"><a class="btn go" target="_blank" href="login.php?next=<?=h(urlencode($next))?>">Accedi in un'altra scheda</a></div>
  <?php
  page_end();
  exit;
}

/* =====================  Flash (PRG)  ===================== */

function flash_set(string $type, string $msg): void {
  $_SESSION['flash'] = [$type, $msg];
}
/** Ritorna [type, msg] una sola volta, poi la consuma. */
function flash_take(): ?array {
  $f = $_SESSION['flash'] ?? null;
  unset($_SESSION['flash']);
  return is_array($f) ? $f : null;
}

/* =====================  Utenti  ===================== */

function users_schema(): string {
  return "
    CREATE TABLE IF NOT EXISTS users (
      id            INTEGER PRIMARY KEY AUTOINCREMENT,
      username      TEXT NOT NULL UNIQUE,
      password_hash TEXT NOT NULL,
      role          TEXT NOT NULL DEFAULT 'admin',
      disabled      INTEGER NOT NULL DEFAULT 0,
      created_by    TEXT,
      created_at    TEXT NOT NULL DEFAULT (datetime('now')),
      last_login_at TEXT
    );
  ";
}

function users_ensure(SQLite3 $dbw): void {
  $dbw->exec(users_schema());
}

/* ----------------  Throttling dei tentativi di login  ---------------- */

/** La stessa dell'ultima versione numerata in CHANGELOG.md. */
const SNIPPET_VERSION = '1.1.0';

const LOGIN_WINDOW   = 900;   // finestra di conteggio (s)
const LOGIN_MAX_FAIL = 8;     // tentativi falliti tollerati nella finestra
const LOGIN_LOCK     = 900;   // durata del blocco (s)

function login_throttle_ensure(SQLite3 $db): void {
  $db->exec("CREATE TABLE IF NOT EXISTS login_throttle (
    ip TEXT PRIMARY KEY, fails INTEGER NOT NULL DEFAULT 0,
    first_at TEXT NOT NULL DEFAULT (datetime('now')), locked_until TEXT);");
}

function login_client_ip(): string {
  // Solo REMOTE_ADDR: gli header tipo X-Forwarded-For sono falsificabili.
  return (string)($_SERVER['REMOTE_ADDR'] ?? '?');
}

/** Secondi di blocco ancora da scontare per questo IP (0 = puo' tentare). */
function login_locked_for(SQLite3 $db, string $ip): int {
  login_throttle_ensure($db);
  $st = $db->prepare('SELECT locked_until FROM login_throttle WHERE ip = :i');
  $st->bindValue(':i', $ip, SQLITE3_TEXT);
  $r = $st->execute()->fetchArray(SQLITE3_ASSOC);
  if (!$r || empty($r['locked_until'])) return 0;
  $left = strtotime((string)$r['locked_until'] . ' UTC') - time();
  return $left > 0 ? $left : 0;
}

/** Registra un tentativo fallito; blocca l'IP oltre LOGIN_MAX_FAIL. */
function login_note_fail(SQLite3 $db, string $ip): void {
  login_throttle_ensure($db);
  $st = $db->prepare('SELECT fails, first_at FROM login_throttle WHERE ip = :i');
  $st->bindValue(':i', $ip, SQLITE3_TEXT);
  $r = $st->execute()->fetchArray(SQLITE3_ASSOC);

  $fails = 1;
  if ($r && (time() - strtotime((string)$r['first_at'] . ' UTC')) < LOGIN_WINDOW) {
    $fails = (int)$r['fails'] + 1;   // ancora dentro la finestra: si accumula
  }
  $locked = $fails >= LOGIN_MAX_FAIL ? gmdate('Y-m-d H:i:s', time() + LOGIN_LOCK) : null;
  if ($locked !== null) $fails = 0;  // il blocco azzera il contatore

  $st = $db->prepare("INSERT INTO login_throttle(ip, fails, first_at, locked_until)
                      VALUES(:i, :f, :now, :lu)
                      ON CONFLICT(ip) DO UPDATE SET
                        fails = excluded.fails,
                        first_at = CASE WHEN excluded.fails <= 1 THEN excluded.first_at
                                        ELSE login_throttle.first_at END,
                        locked_until = excluded.locked_until");
  $st->bindValue(':i', $ip, SQLITE3_TEXT);
  $st->bindValue(':f', $fails, SQLITE3_INTEGER);
  $st->bindValue(':now', now_utc(), SQLITE3_TEXT);
  $st->bindValue(':lu', $locked, $locked === null ? SQLITE3_NULL : SQLITE3_TEXT);
  $st->execute();
}

/** Login riuscito: azzera il conteggio per quell'IP. */
function login_note_ok(SQLite3 $db, string $ip): void {
  login_throttle_ensure($db);
  $st = $db->prepare('DELETE FROM login_throttle WHERE ip = :i');
  $st->bindValue(':i', $ip, SQLITE3_TEXT);
  $st->execute();
}

/* ----------------  Accesso persistente ("Ricordami")  ----------------
 *
 * Il cookie SNIPPETREM porta "selector:validator". Nel DB (auth_tokens) c'e'
 * solo lo SHA-256 del validator: chi legge il database non puo' rifabbricare
 * il cookie. A ogni uso il validator ruota (un cookie rubato e gia' usato
 * dal legittimo proprietario smette di valere); un selector valido con un
 * validator sbagliato e' un indizio di furto e invalida quel dispositivo.
 * Eccezione: per REMEMBER_GRACE secondi dopo una rotazione vale ancora il
 * validator precedente. Quando il telefono riapre due schede insieme, la
 * seconda richiesta parte con il cookie vecchio: non e' un furto.
 * Durata: REMEMBER_DAYS dall'ultimo utilizzo. Revocabile da security.php.
 */

const REMEMBER_COOKIE = 'SNIPPETREM';
const REMEMBER_DAYS = 30;
const REMEMBER_GRACE = 120;   // secondi

function remember_set_cookie(string $value, int $expires): void {
  if (headers_sent()) return;
  setcookie(REMEMBER_COOKIE, $value, [
    'expires' => $expires, 'path' => (string)(cfg()['session_cookie_path'] ?? '/'),
    'httponly' => true, 'secure' => request_https(), 'samesite' => 'Lax',
  ]);
}

/** Emette un token per questo dispositivo e imposta il cookie. */
function remember_issue(SQLite3 $db, int $uid): void {
  $sel = bin2hex(random_bytes(9));
  $val = bin2hex(random_bytes(32));
  $exp = time() + REMEMBER_DAYS * 86400;
  $st = $db->prepare('INSERT INTO auth_tokens(selector, validator_hash, user_id, user_agent, ip, expires_at, last_used_at)
                      VALUES(:s, :h, :u, :a, :i, :e, datetime(\'now\'))');
  $st->bindValue(':s', $sel, SQLITE3_TEXT);
  $st->bindValue(':h', hash('sha256', $val), SQLITE3_TEXT);
  $st->bindValue(':u', $uid, SQLITE3_INTEGER);
  $st->bindValue(':a', mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200, 'UTF-8'), SQLITE3_TEXT);
  $st->bindValue(':i', login_client_ip(), SQLITE3_TEXT);
  $st->bindValue(':e', gmdate('Y-m-d H:i:s', $exp), SQLITE3_TEXT);
  $st->execute();
  remember_set_cookie($sel . ':' . $val, $exp);
  $_SESSION['sel'] = $sel;   // revocando il dispositivo finisce anche questa sessione
}

/** Selector del cookie di questo dispositivo ('' se assente/malformato). */
function remember_selector(): string {
  $c = (string)($_COOKIE[REMEMBER_COOKIE] ?? '');
  return preg_match('/^([a-f0-9]{18}):[a-f0-9]{64}$/', $c, $m) ? $m[1] : '';
}

/**
 * Prova a ricostruire la sessione dal cookie. Ritorna l'id utente o 0.
 * Ruota il validator a ogni uso riuscito.
 */
function remember_login(): int {
  $c = (string)($_COOKIE[REMEMBER_COOKIE] ?? '');
  if (!preg_match('/^([a-f0-9]{18}):([a-f0-9]{64})$/', $c, $m)) return 0;
  try {
    $db = db_rw();
    // lettura e rotazione nello stesso lock: due richieste contemporanee non
    // possono ruotare entrambe lo stesso validator
    [$uid, $cookie, $exp] = db_tx($db, static function () use ($db, $m): array {
      $gone = [0, '', time() - 3600];
      $st = $db->prepare('SELECT id, user_id, validator_hash, prev_hash, rotated_at, expires_at
                          FROM auth_tokens WHERE selector = :s');
      $st->bindValue(':s', $m[1], SQLITE3_TEXT);
      $t = $st->execute()->fetchArray(SQLITE3_ASSOC);
      if (!$t) return $gone;
      $hash = hash('sha256', $m[2]);
      if (strtotime($t['expires_at'] . ' UTC') >= time()) {
        if (hash_equals((string)$t['validator_hash'], $hash)) {
          $val = bin2hex(random_bytes(32));
          $exp = time() + REMEMBER_DAYS * 86400;
          $st = $db->prepare("UPDATE auth_tokens SET prev_hash = validator_hash, rotated_at = datetime('now'),
                                validator_hash = :h, expires_at = :e, last_used_at = datetime('now'), ip = :i
                              WHERE id = :id");
          $st->bindValue(':h', hash('sha256', $val), SQLITE3_TEXT);
          $st->bindValue(':e', gmdate('Y-m-d H:i:s', $exp), SQLITE3_TEXT);
          $st->bindValue(':i', login_client_ip(), SQLITE3_TEXT);
          $st->bindValue(':id', (int)$t['id'], SQLITE3_INTEGER);
          $st->execute();
          return [(int)$t['user_id'], $m[1] . ':' . $val, $exp];
        }
        $age = $t['rotated_at'] !== null ? time() - strtotime($t['rotated_at'] . ' UTC') : PHP_INT_MAX;
        if ($t['prev_hash'] !== null && $age <= REMEMBER_GRACE && hash_equals((string)$t['prev_hash'], $hash)) {
          return [(int)$t['user_id'], null, 0];   // il cookie nuovo l'ha gia' mandato l'altra risposta
        }
      }
      $db->exec('DELETE FROM auth_tokens WHERE id = ' . (int)$t['id']);   // scaduto, o possibile furto
      if (strtotime($t['expires_at'] . ' UTC') >= time()) $gone[0] = -1;
      return $gone;
    });
    require_once __DIR__ . '/lib_access.php';
    if ($uid < 0) { access_log($db, 'theft', false); $uid = 0; }
    elseif ($uid > 0) access_log($db, 'remember');
    if ($cookie !== null) remember_set_cookie($cookie, $exp);
    return $uid;
  } catch (Throwable $e) {
    return 0;
  }
}

/** Revoca il token di questo dispositivo (logout). */
function remember_forget(): void {
  $sel = remember_selector();
  if ($sel !== '') {
    try {
      $st = db_rw()->prepare('DELETE FROM auth_tokens WHERE selector = :s');
      $st->bindValue(':s', $sel, SQLITE3_TEXT);
      $st->execute();
    } catch (Throwable $e) { /* niente */ }
  }
  remember_set_cookie('', time() - 3600);
}

/**
 * Riga dell'utente autenticato (id, username, role, disabled) o null.
 * Riallinea la sessione a ogni richiesta e la invalida se l'utente e' stato
 * disabilitato o rimosso, o se da un altro dispositivo e' stata chiusa questa
 * sessione. Senza sessione, prova il cookie "Ricordami".
 */
function auth_user(): ?array {
  static $cache = null;
  if ($cache !== null) return $cache ?: null;

  if (empty($_SESSION['uid']) && session_status() === PHP_SESSION_ACTIVE) {
    $uid = remember_login();
    if ($uid > 0) {
      session_regenerate_id(true);
      $_SESSION['uid'] = $uid;
      $_SESSION['sel'] = remember_selector();
      $_SESSION['epoch'] = access_epoch(db_ro());
    }
  }
  if (empty($_SESSION['uid'])) { $cache = false; return null; }
  try {
    $db = db_ro();
    $st = $db->prepare('SELECT id, username, role, disabled, created_at, last_login_at FROM users WHERE id = :id');
    $st->bindValue(':id', (int)$_SESSION['uid'], SQLITE3_INTEGER);
    $r = $st->execute()->fetchArray(SQLITE3_ASSOC);
    if ((int)($_SESSION['epoch'] ?? 0) !== access_epoch($db)) $r = false;
    if ($r && !empty($_SESSION['sel'])) {
      $st = $db->prepare('SELECT 1 FROM auth_tokens WHERE selector = :s');
      $st->bindValue(':s', (string)$_SESSION['sel'], SQLITE3_TEXT);
      if (!$st->execute()->fetchArray()) $r = false;
    }
  } catch (Throwable $e) {
    $r = false;
  }
  if (!$r || (int)$r['disabled'] === 1) {
    $_SESSION = ['csrf' => bin2hex(random_bytes(16))];
    $cache = false;
    return null;
  }
  $_SESSION['uname'] = $r['username'];
  $_SESSION['role']  = $r['role'];
  $cache = $r;
  return $r;
}

/** Cresce quando si chiudono tutte le sessioni: quelle con un numero vecchio non valgono. */
function access_epoch(SQLite3 $db): int {
  return (int)kv_get($db, 'access.epoch', '0');
}

function current_user(): string { return (string)($_SESSION['uname'] ?? ''); }
function current_role(): string { return (string)($_SESSION['role'] ?? ''); }

/** snippet e' mono-utente: l'unico account e' admin. */
function is_admin(string $u = ''): bool { return current_role() === 'admin'; }
/** Sempre vero per l'utente autenticato (nessun ruolo di sola lettura). */
function can_annotate(): bool { return auth_user() !== null; }

/** Redirige a login.php se non autenticato. */
function require_login(): void {
  if (auth_user() === null) {
    $next = (string)($_SERVER['REQUEST_URI'] ?? '');
    header('Location: login.php' . ($next !== '' ? '?next=' . urlencode($next) : ''));
    exit;
  }
}

/** Compat con RSSIntel: mono-utente -> equivale a require_login(). */
function require_role(string ...$roles): void {
  require_login();
}

/* =====================  Helper voci  ===================== */

/** URL della pagina dettaglio di una voce (accetta riga o slug/id). */
function entry_url(array|string|int $e): string {
  if (is_array($e)) {
    $ref = (string)($e['slug'] ?? '') !== '' ? (string)$e['slug'] : (string)($e['id'] ?? '');
  } else {
    $ref = (string)$e;
  }
  return 'entry.php?e=' . rawurlencode($ref);
}

/** Conta parole "vere" (sequenze di lettere/cifre). */
function word_count(string $s): int {
  $parts = preg_split('/[^\p{L}\p{N}]+/u', $s, -1, PREG_SPLIT_NO_EMPTY);
  return $parts ? count($parts) : 0;
}

/** Prima riga non vuota, troncata, per usarla come "titolo di ripiego". */
function first_line(string $s, int $max = 90): string {
  foreach (preg_split('/\R/u', $s) as $ln) {
    $ln = trim($ln);
    if ($ln !== '') {
      return mb_strlen($ln, 'UTF-8') > $max
        ? mb_substr($ln, 0, $max - 1, 'UTF-8') . '…'
        : $ln;
    }
  }
  return '';
}
