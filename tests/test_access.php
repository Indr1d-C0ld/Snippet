<?php
declare(strict_types=1);

/* Accesso: passkey (con un dispositivo finto), codici, doppio passo, registro. */

require_once $WEB . '/lib_access.php';
require_once $WEB . '/lib_passkey.php';

/** Dispositivo finto: crea la chiave e firma come farebbe un telefono. */
final class FintaChiave {
  public string $id;
  public int $count = 0;
  public int $flags = 0x05;      // presente + verificato
  public string $origin = 'https://diario.example';
  public string $rp = 'diario.example';
  private OpenSSLAsymmetricKey $k;

  public function __construct(array $opt = ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']) {
    $this->id = random_bytes(20);
    $this->k = openssl_pkey_new($opt);
  }
  private function auth(bool $create): string {
    return hash('sha256', $this->rp, true) . chr($this->flags | ($create ? 0x40 : 0)) . pack('N', $this->count)
      . ($create ? str_repeat("\0", 16) . pack('n', strlen($this->id)) . $this->id . 'cose' : '');
  }
  private function client(string $type, string $challenge): string {
    return json_encode(['type' => $type, 'challenge' => $challenge, 'origin' => $this->origin, 'crossOrigin' => false], JSON_UNESCAPED_SLASHES);
  }
  public function create(string $challenge): array {
    $pem = openssl_pkey_get_details($this->k)['key'];
    $der = base64_decode(preg_replace('/-----[^-]+-----|\s/', '', $pem));
    return ['id' => b64u($this->id), 'client' => b64u($this->client('webauthn.create', $challenge)), 'auth' => b64u($this->auth(true)), 'key' => b64u($der)];
  }
  public function get(string $challenge, string $type = 'webauthn.get'): array {
    $c = $this->client($type, $challenge);
    $a = $this->auth(false);
    openssl_sign($a . hash('sha256', $c, true), $sig, $this->k, OPENSSL_ALGO_SHA256);
    return ['id' => b64u($this->id), 'client' => b64u($c), 'auth' => b64u($a), 'sig' => b64u($sig), 'user' => ''];
  }
}

function access_db(): SQLite3 {
  $_SESSION = [];
  $_SERVER['HTTP_HOST'] = 'diario.example';
  $_SERVER['HTTPS'] = 'on';
  $_SERVER['REMOTE_ADDR'] = '192.0.2.7';
  $db = fresh_db();
  $db->exec("INSERT INTO users(id, username, password_hash) VALUES(1, 'admin', '" . password_hash('segreta-123', PASSWORD_DEFAULT) . "')");
  return $db;
}

function refused(callable $fn): string {
  try { $fn(); return ''; } catch (RuntimeException $e) { return $e->getMessage(); }
}

group('accesso: passkey', function () {
  $db = access_db();
  $k = new FintaChiave();
  $user = ['id' => 1, 'username' => 'admin'];
  $o = passkey_create_options($db, $user);
  check($o['authenticatorSelection']['userVerification'] === 'required' && $o['rp']['id'] === 'diario.example' && !str_contains(json_encode($o['user']['id']), 'admin'), 'parametri di creazione');
  $p = $k->create($o['challenge']);
  passkey_register($db, 1, $p, '  Telefono ');
  eq(passkey_list($db, 1)[0]['name'], 'Telefono', 'registrata');
  check(refused(fn() => passkey_register($db, 1, $p, 'x')) !== '', 'la stessa risposta non vale due volte');
  eq(count(passkey_create_options($db, $user)['excludeCredentials']), 1, 'lo stesso dispositivo non ne crea un\'altra');

  $ok = $k->get(passkey_get_options('login')['challenge']);
  eq((int)passkey_verify($db, 'login', $ok)['user_id'], 1, 'firma accettata');
  check(refused(fn() => passkey_verify($db, 'login', $ok)) !== '', 'la stessa firma non vale due volte');

  $try = function (string $what, callable $change, string $for = 'login') use ($db, $k): void {
    $c = passkey_get_options($for)['challenge'];
    $n = clone $k;
    $p = $change($n, $c);
    check(refused(fn() => passkey_verify($db, 'login', $p)) !== '', 'rifiutata: ' . $what);
  };
  $try('sfida diversa', fn($n, $c) => $n->get(b64u(random_bytes(32))));
  $try('sfida chiesta per un altro scopo', fn($n, $c) => $n->get($c), 'confirm');
  $try('altro sito', function ($n, $c) { $n->origin = 'https://diario.example.altro.it'; return $n->get($c); });
  $try('dominio diverso nei dati firmati', function ($n, $c) { $n->rp = 'altro.it'; return $n->get($c); });
  $try('identità non verificata', function ($n, $c) { $n->flags = 0x01; return $n->get($c); });
  $try('tipo di operazione sbagliato', fn($n, $c) => $n->get($c, 'webauthn.create'));
  $try('firma di un\'altra chiave', function ($n, $c) { $x = new FintaChiave(); $x->id = $n->id; return $x->get($c); });
  $try('dati firmati alterati', function ($n, $c) { $p = $n->get($c); $a = b64u_dec($p['auth']); $a[36] = "\x09"; $p['auth'] = b64u($a); return $p; });
  $try('passkey sconosciuta', fn($n, $c) => (new FintaChiave())->get($c));
  $try('campi vuoti', fn($n, $c) => []);
  $try('account diverso', fn($n, $c) => ['user' => b64u('altro')] + $n->get($c));

  $c = passkey_get_options('login')['challenge'];
  $_SESSION['passkey']['at'] -= PASSKEY_TTL + 1;
  check(refused(fn() => passkey_verify($db, 'login', $k->get($c))) !== '', 'rifiutata: sfida scaduta');

  $k->count = 5;
  passkey_verify($db, 'login', $k->get(passkey_get_options('login')['challenge']));
  check(str_contains(refused(fn() => passkey_verify($db, 'login', $k->get(passkey_get_options('login')['challenge']))), 'copiata'), 'contatore fermo: possibile copia');

  $_SERVER['HTTP_HOST'] = 'nuovo.example';
  check(!passkey_any($db) && passkey_list($db, 1, true) === [], 'a un altro indirizzo non si propone');
  $_SERVER['HTTP_HOST'] = 'diario.example';
  $db->exec('UPDATE users SET disabled = 1');
  $k->count = 6;
  check(refused(fn() => passkey_verify($db, 'login', $k->get(passkey_get_options('login')['challenge']))) !== '', 'utente disattivato');
});

group('accesso: tipi di chiave', function () {
  $db = access_db();
  $new = static function (array $opt, int $flags = 0x05) use ($db): string {
    $k = new FintaChiave($opt);
    $k->flags = $flags;
    return refused(fn() => passkey_register($db, 1, $k->create(passkey_challenge('register')), ''));
  };
  eq($new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048], 0x1D), '', 'RSA 2048, sincronizzata');
  eq((int)passkey_list($db, 1)[0]['synced'], 1, 'ricorda che è sincronizzata');
  check($new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 1024]) !== '', 'RSA 1024 rifiutata');
  check($new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1']) !== '', 'altra curva rifiutata');
  check($new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'], 0x01) !== '', 'senza verifica dell\'utente rifiutata');
  $k = new FintaChiave();
  $p = $k->create(passkey_challenge('register'));
  $p['id'] = b64u('un-altro-id');
  check(refused(fn() => passkey_register($db, 1, $p, '')) !== '', 'identificativo diverso da quello del dispositivo');
});

group('accesso: codici e doppio passo', function () {
  $db = access_db();
  $a = recovery_generate($db, 1);
  check(count(array_unique($a)) === RECOVERY_CODES && preg_match('/^([a-z2-9]{4}-){3}[a-z2-9]{4}$/', $a[0]) === 1, 'dieci codici diversi');
  check(!str_contains((string)json_encode($db->querySingle('SELECT group_concat(code_hash) FROM recovery_codes')), str_replace('-', '', $a[0])), 'nel database c\'è solo l\'impronta');
  check(recovery_use($db, 1, strtoupper(str_replace('-', ' ', $a[0]))), 'maiuscole e spazi non contano');
  check(!recovery_use($db, 1, $a[0]), 'vale una volta sola');
  check(!recovery_use($db, 1, '') && !recovery_use($db, 1, 'aaaa-aaaa-aaaa-aaaa'), 'vuoto o inventato: no');
  eq(recovery_left($db, 1), RECOVERY_CODES - 1, 'conto dei rimasti');
  recovery_generate($db, 1);
  check(!recovery_use($db, 1, $a[1]), 'i vecchi non valgono più');

  $k = new FintaChiave();
  passkey_register($db, 1, $k->create(passkey_challenge('register')), 'A');
  two_step_set($db, true);
  check(two_step_on($db), 'acceso');
  check(!passkey_delete($db, 2, 1) && count(passkey_list($db, 1)) === 1, 'non si toglie la passkey di un altro');
  passkey_delete($db, 1, (int)passkey_list($db, 1)[0]['id']);
  check(!two_step_on($db), 'senza più passkey si spegne da solo');
});

group('accesso: password e registro', function () {
  $db = access_db();
  check(access_password($db, 'admin', 'segreta-123') !== null, 'password giusta');
  check(access_password($db, 'admin', 'no') === null && access_password($db, 'nessuno', 'nessuno') === null, 'password o nome sbagliati');
  $_SERVER['HTTP_USER_AGENT'] = "Mozilla \xff Android Chrome/1";
  access_log($db, 'password', false);
  eq(ua_label((string)$db->querySingle('SELECT user_agent FROM access_log')), 'Chrome su Android', 'dispositivo leggibile anche con byte non validi');
  $db->exec("INSERT INTO access_log(event, at) VALUES('password', datetime('now', '-400 days'))");
  $db->exec('WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < ' . (ACCESS_LOG_FAIL + 50) . ") INSERT INTO access_log(event, ok) SELECT 'password', 0 FROM n");
  access_log($db, 'passkey');
  access_log($db, 'password', false);
  eq((int)$db->querySingle('SELECT COUNT(*) FROM access_log WHERE ok = 0'), ACCESS_LOG_FAIL, 'i falliti hanno un tetto');
  eq((int)$db->querySingle('SELECT COUNT(*) FROM access_log WHERE ok = 1'), 1, 'i riusciti restano, quelli di oltre un anno no');
  foreach (['compose.php?x=1' => 'compose.php?x=1', 'https://altro.it/a.php' => 'a.php', '//altro.it' => 'today.php', "a.php\r\nX: y" => 'today.php'] as $in => $want) {
    eq(safe_next((string)$in), $want, 'dopo l\'accesso: ' . json_encode($in));
  }
  $_SESSION = [];
});
