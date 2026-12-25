<?php
declare(strict_types=1);

/**
 * snippet - accesso: esito dei login, secondo passo, conferma dell'identita',
 * codici di recupero, registro degli accessi. Richiede lib.php.
 *
 * Con almeno una passkey e dei codici si puo' chiedere che la sola password
 * non basti ("due passi"): dopo la password serve una passkey o un codice.
 * Una passkey da sola e' sempre sufficiente: vale il possesso del dispositivo
 * piu' l'impronta, il volto o il PIN che lo sblocca. Se si perde tutto, dal
 * server: php bin/snippet_access.php --password-only
 */

const ACCESS_FRESH    = 900;    // s: per quanto vale una conferma dell'identita'
const ACCESS_STEP2    = 300;    // s: tempo per il secondo passo
const ACCESS_LOG_DAYS = 365;
const ACCESS_LOG_FAIL = 1000;   // tentativi falliti conservati: chi insiste non riempie il disco
const RECOVERY_CODES  = 10;

const ACCESS_EVENTS = [
  'password'        => 'Accesso con password',
  'passkey'         => 'Accesso con passkey',
  'code'            => 'Accesso con password e codice di recupero',
  'remember'        => 'Accesso con «Ricordami»',
  'bootstrap'       => 'Account creato',
  'confirm'         => 'Identità confermata',
  'locked'          => 'Troppi tentativi: indirizzo bloccato',
  'theft'           => 'Cookie «Ricordami» non valido: dispositivo disconnesso',
  'password_change' => 'Password cambiata',
  'passkey_add'     => 'Passkey aggiunta',
  'passkey_del'     => 'Passkey rimossa',
  'codes'           => 'Codici di recupero generati',
  'two_step_on'     => 'Doppio passo acceso',
  'two_step_off'    => 'Doppio passo spento',
  'revoke'          => 'Dispositivo disconnesso',
  'revoke_all'      => 'Altri dispositivi disconnessi',
];

/** Consente solo redirect verso una pagina .php locale (anti open-redirect). */
function safe_next(string $n): string {
  return preg_match('~([A-Za-z0-9_]+\.php(?:\?[^#\s]*)?)$~', trim($n), $m) ? $m[1] : 'today.php';
}

/** Descrizione breve di un user-agent ("Firefox su Android"). */
function ua_label(string $ua): string {
  $b = preg_match('~Firefox/~', $ua) ? 'Firefox' : (preg_match('~Edg/~', $ua) ? 'Edge'
     : (preg_match('~Chrome/~', $ua) ? 'Chrome' : (preg_match('~Safari/~', $ua) ? 'Safari' : 'browser')));
  $o = preg_match('~Android~', $ua) ? 'Android' : (preg_match('~iPhone|iPad~', $ua) ? 'iOS'
     : (preg_match('~Windows~', $ua) ? 'Windows' : (preg_match('~Mac OS~', $ua) ? 'macOS'
     : (preg_match('~Linux~', $ua) ? 'Linux' : ''))));
  return $o === '' ? $b : "$b su $o";
}

/* ------------------------------------------------------------- registro */

/**
 * Registra un evento. Mai il nome utente digitato: capita di scrivere li' la
 * password. Un errore qui non deve impedire di entrare.
 */
function access_log(SQLite3 $db, string $event, bool $ok = true, string $detail = ''): void {
  try {
    $st = $db->prepare('INSERT INTO access_log(event, ok, ip, user_agent, detail) VALUES(:e, :o, :i, :a, :d)');
    $st->bindValue(':e', $event, SQLITE3_TEXT);
    $st->bindValue(':o', $ok ? 1 : 0, SQLITE3_INTEGER);
    $st->bindValue(':i', PHP_SAPI === 'cli' ? 'server' : login_client_ip(), SQLITE3_TEXT);
    $st->bindValue(':a', mb_substr(mb_scrub((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 'UTF-8'), 0, 200, 'UTF-8'), SQLITE3_TEXT);
    $st->bindValue(':d', $detail, SQLITE3_TEXT);
    $st->execute();
    $db->exec("DELETE FROM access_log WHERE at < datetime('now', '-" . ACCESS_LOG_DAYS . " days')");
    if (!$ok) {
      $db->exec('DELETE FROM access_log WHERE ok = 0 AND id <= (SELECT id FROM access_log WHERE ok = 0 ORDER BY id DESC LIMIT 1 OFFSET ' . ACCESS_LOG_FAIL . ')');
    }
  } catch (Throwable $e) {
    error_log('snippet: registro accessi: ' . $e->getMessage());
  }
}

/** Tentativo fallito: conta per il blocco dell'indirizzo e finisce nel registro. */
function access_fail(SQLite3 $db, string $event, string $detail = ''): void {
  $ip = login_client_ip();
  login_note_fail($db, $ip);
  access_log($db, $event, false, $detail);
  if (login_locked_for($db, $ip) > 0) access_log($db, 'locked', false);
  usleep(300000);
}

/** Messaggio se l'indirizzo e' bloccato, altrimenti ''. */
function access_locked(SQLite3 $db): string {
  $w = login_locked_for($db, login_client_ip());
  return $w > 0 ? 'Troppi tentativi falliti. Riprova fra ' . (int)ceil($w / 60) . ' minuti.' : '';
}

/* ------------------------------------------------------------- sessione */

/** Accesso riuscito: apre la sessione. $event e' il modo in cui e' avvenuto. */
function access_login(SQLite3 $db, int $uid, string $event, bool $remember, string $detail = ''): void {
  login_note_ok($db, login_client_ip());
  session_regenerate_id(true);
  unset($_SESSION['step2'], $_SESSION['sel']);
  $_SESSION['uid'] = $uid;
  $_SESSION['epoch'] = access_epoch($db);
  access_mark_fresh($event);
  $db->exec("UPDATE users SET last_login_at = datetime('now') WHERE id = $uid");
  access_log($db, $event, true, $detail);
  if ($remember) remember_issue($db, $uid);
}

/** L'identita' e' stata appena dimostrata (non basta un cookie "Ricordami"). */
function access_mark_fresh(string $how): void {
  $_SESSION['auth_at'] = time();
  $_SESSION['auth_how'] = $how;
}

function access_is_fresh(): bool {
  $t = (int)($_SESSION['auth_at'] ?? 0);
  return $t > 0 && time() - $t < ACCESS_FRESH;
}

/** Password giusta ma serve il secondo passo: lo si ricorda per pochi minuti. */
function access_step2_begin(int $uid, bool $remember): void {
  session_regenerate_id(true);
  $_SESSION['step2'] = ['uid' => $uid, 'at' => time(), 'remember' => $remember];
}

/** Secondo passo in corso, o null. */
function access_step2(): ?array {
  $s = $_SESSION['step2'] ?? null;
  if (is_array($s) && time() - (int)$s['at'] < ACCESS_STEP2) return $s;
  unset($_SESSION['step2']);
  return null;
}

/**
 * Chiude tutte le sessioni e i "Ricordami", tranne quelli di questo
 * dispositivo.
 */
function access_revoke_others(SQLite3 $db, int $uid): void {
  $n = access_epoch($db) + 1;
  kv_set($db, 'access.epoch', (string)$n);
  $_SESSION['epoch'] = $n;
  $st = $db->prepare('DELETE FROM auth_tokens WHERE user_id = :u AND selector <> :s');
  $st->bindValue(':u', $uid, SQLITE3_INTEGER);
  $st->bindValue(':s', (string)($_SESSION['sel'] ?? ''), SQLITE3_TEXT);
  $st->execute();
}

/** Riga dell'utente attivo con quel nome, se la password e' giusta. */
function access_password(SQLite3 $db, string $username, string $password): ?array {
  $st = $db->prepare('SELECT id, username, password_hash FROM users WHERE username = :u AND disabled = 0');
  $st->bindValue(':u', $username, SQLITE3_TEXT);
  $row = $st->execute()->fetchArray(SQLITE3_ASSOC);
  // anche senza utente si calcola un hash: il tempo di risposta non deve dire
  // se il nome esiste
  static $dummy = null;
  $hash = $row ? (string)$row['password_hash'] : ($dummy ??= password_hash('nessuno', PASSWORD_DEFAULT));
  if (!password_verify($password, $hash) || !$row) return null;
  if (password_needs_rehash($hash, PASSWORD_DEFAULT)) access_set_password($db, (int)$row['id'], $password);
  return $row;
}

function access_set_password(SQLite3 $db, int $uid, string $password): void {
  $st = $db->prepare('UPDATE users SET password_hash = :h WHERE id = :i');
  $st->bindValue(':h', password_hash($password, PASSWORD_DEFAULT), SQLITE3_TEXT);
  $st->bindValue(':i', $uid, SQLITE3_INTEGER);
  $st->execute();
}

/* ----------------------------------------------- due passi e codici */

function two_step_on(SQLite3 $db): bool {
  return kv_get($db, 'access.two_step', '0') === '1';
}

function two_step_set(SQLite3 $db, bool $on): void {
  if (two_step_on($db) === $on) return;
  kv_set($db, 'access.two_step', $on ? '1' : null);
  access_log($db, $on ? 'two_step_on' : 'two_step_off');
}

function recovery_hash(string $code): string {
  return hash('sha256', preg_replace('/[^a-z0-9]/', '', strtolower($code)) ?? '');
}

/**
 * Codici nuovi: i precedenti smettono di valere. Si vedono solo adesso, nel
 * database resta l'impronta. 16 caratteri su 31 sono 79 bit: per un segreto
 * casuale cosi' lungo basta SHA-256, non serve un hash lento.
 * @return list<string>
 */
function recovery_generate(SQLite3 $db, int $uid): array {
  $abc = 'abcdefghjkmnpqrstuvwxyz23456789';   // senza i, l, o, 0, 1
  $codes = [];
  for ($i = 0; $i < RECOVERY_CODES; $i++) {
    $c = '';
    for ($k = 0; $k < 16; $k++) $c .= $abc[random_int(0, strlen($abc) - 1)];
    $codes[] = implode('-', str_split($c, 4));
  }
  db_tx($db, static function () use ($db, $uid, $codes): void {
    $db->exec("DELETE FROM recovery_codes WHERE user_id = $uid");
    $st = $db->prepare('INSERT INTO recovery_codes(code_hash, user_id) VALUES(:h, :u)');
    foreach ($codes as $c) {
      $st->bindValue(':h', recovery_hash($c), SQLITE3_TEXT);
      $st->bindValue(':u', $uid, SQLITE3_INTEGER);
      $st->execute();
      $st->reset();
    }
  });
  access_log($db, 'codes');
  return $codes;
}

function recovery_left(SQLite3 $db, int $uid): int {
  return (int)$db->querySingle("SELECT COUNT(*) FROM recovery_codes WHERE user_id = $uid AND used_at IS NULL");
}

/** Consuma un codice: vale una volta sola, anche con due richieste insieme. */
function recovery_use(SQLite3 $db, int $uid, string $code): bool {
  $st = $db->prepare("UPDATE recovery_codes SET used_at = datetime('now')
                      WHERE code_hash = :h AND user_id = :u AND used_at IS NULL");
  $st->bindValue(':h', recovery_hash($code), SQLITE3_TEXT);
  $st->bindValue(':u', $uid, SQLITE3_INTEGER);
  $st->execute();
  return $db->changes() === 1;
}
