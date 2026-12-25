<?php
declare(strict_types=1);

/**
 * snippet - passkey (WebAuthn livello 2), senza librerie esterne: la firma la
 * verifica l'estensione openssl. Richiede lib.php e lib_access.php.
 *
 * Il dispositivo tiene la chiave privata e firma una sfida monouso; qui c'e'
 * solo la chiave pubblica. Scelte:
 *   - verifica dell'utente (impronta, volto o PIN) sempre richiesta;
 *   - nessuna attestazione: la marca del dispositivo non interessa. Quindi
 *     nella registrazione non c'e' nulla da verificare nella risposta CBOR, e
 *     la chiave si prende gia' decodificata (SPKI) dal browser. Chi la
 *     falsificasse starebbe registrando una chiave propria, cosa che chi ha
 *     gia' confermato la sua identita' puo' fare comunque;
 *   - ES256 e RS256, cioe' quello che usano Android, iOS, macOS, Windows
 *     Hello e le chiavi USB.
 * Una passkey vale per l'indirizzo in cui e' nata (rp_id): se Snippet cambia
 * dominio si entra con la password e se ne crea un'altra.
 */

const PASSKEY_TTL  = 300;            // s: durata di una sfida
const PASSKEY_ALGS = [-7, -257];     // ES256, RS256
const PASSKEY_MAX  = 20;

function b64u(string $b): string {
  return rtrim(strtr(base64_encode($b), '+/', '-_'), '=');
}

function b64u_dec(string $s): string {
  $b = preg_match('~^[A-Za-z0-9_-]+$~', $s) ? base64_decode(strtr($s, '-_', '+/')) : false;
  if ($b === false || $b === '') throw new RuntimeException('Risposta del dispositivo non leggibile.');
  return $b;
}

function passkey_origin(): string {
  return (request_https() ? 'https' : 'http') . '://' . strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
}

/** Nome dell'host senza porta: l'identificativo a cui la passkey e' legata. */
function passkey_rp(): string {
  return (string)preg_replace('~:\d+$~', '', strtolower((string)($_SERVER['HTTP_HOST'] ?? '')));
}

function passkey_supported(): bool {
  return function_exists('openssl_verify');
}

/** Passkey dell'utente; con $here solo quelle valide per questo indirizzo. */
function passkey_list(SQLite3 $db, int $uid, bool $here = false): array {
  $out = [];
  $r = $db->query("SELECT * FROM passkeys WHERE user_id = $uid ORDER BY id");
  while ($x = $r->fetchArray(SQLITE3_ASSOC)) if (!$here || $x['rp_id'] === passkey_rp()) $out[] = $x;
  return $out;
}

/** Ce n'e' almeno una con cui entrare da qui? */
function passkey_any(SQLite3 $db): bool {
  $st = $db->prepare('SELECT 1 FROM passkeys WHERE rp_id = :r LIMIT 1');
  $st->bindValue(':r', passkey_rp(), SQLITE3_TEXT);
  return passkey_supported() && (bool)$st->execute()->fetchArray();
}

/** Identificativo casuale dell'account, senza dati personali. */
function passkey_user_handle(SQLite3 $db): string {
  $h = kv_get($db, 'access.user_handle');
  if ($h === null) kv_set($db, 'access.user_handle', $h = b64u(random_bytes(32)));
  return $h;
}

/** Sfida monouso per $for (login | confirm | register). */
function passkey_challenge(string $for): string {
  $c = b64u(random_bytes(32));
  $_SESSION['passkey'] = ['c' => $c, 'for' => $for, 'at' => time()];
  return $c;
}

function passkey_challenge_take(string $for): string {
  $s = $_SESSION['passkey'] ?? null;
  unset($_SESSION['passkey']);
  if (!is_array($s) || $s['for'] !== $for || time() - (int)$s['at'] > PASSKEY_TTL) {
    throw new RuntimeException('Richiesta scaduta: riprova.');
  }
  return (string)$s['c'];
}

/** Parametri per navigator.credentials.create(); i campi binari sono base64url. */
function passkey_create_options(SQLite3 $db, array $user): array {
  return [
    'challenge' => passkey_challenge('register'),
    'rp' => ['id' => passkey_rp(), 'name' => (string)(cfg()['site_name'] ?? 'snippet')],
    'user' => ['id' => passkey_user_handle($db), 'name' => (string)$user['username'], 'displayName' => (string)$user['username']],
    'pubKeyCredParams' => array_map(static fn($a) => ['type' => 'public-key', 'alg' => $a], PASSKEY_ALGS),
    'authenticatorSelection' => ['residentKey' => 'required', 'requireResidentKey' => true, 'userVerification' => 'required'],
    'excludeCredentials' => array_map(static fn($k) => ['type' => 'public-key', 'id' => $k['credential_id']], passkey_list($db, (int)$user['id'], true)),
    'attestation' => 'none',
    'timeout' => PASSKEY_TTL * 1000,
  ];
}

/** Parametri per navigator.credentials.get(): sceglie il dispositivo. */
function passkey_get_options(string $for): array {
  return ['challenge' => passkey_challenge($for), 'rpId' => passkey_rp(), 'userVerification' => 'required',
          'allowCredentials' => [], 'timeout' => PASSKEY_TTL * 1000];
}

/** Controlla clientDataJSON: tipo di operazione, sfida, indirizzo. */
function passkey_check_client(string $json, string $type, string $challenge): void {
  $d = json_decode($json, true);
  if (!is_array($d) || ($d['type'] ?? '') !== $type
      || !is_string($d['challenge'] ?? null) || !hash_equals($challenge, $d['challenge'])
      || ($d['origin'] ?? '') !== passkey_origin() || !empty($d['crossOrigin'])) {
    throw new RuntimeException('La risposta non corrisponde alla richiesta.');
  }
}

/** Legge authenticatorData e pretende presenza e verifica dell'utente. */
function passkey_auth_data(string $b, string $rp): array {
  if (strlen($b) < 37 || !hash_equals(hash('sha256', $rp, true), substr($b, 0, 32))) {
    throw new RuntimeException('Passkey di un altro indirizzo.');
  }
  $f = ord($b[32]);
  if (($f & 0x01) === 0 || ($f & 0x04) === 0) {
    throw new RuntimeException('Il dispositivo non ha verificato la tua identità.');
  }
  $out = ['count' => unpack('N', substr($b, 33, 4))[1], 'synced' => ($f & 0x10) !== 0, 'id' => ''];
  if (($f & 0x40) !== 0 && strlen($b) >= 55) {   // aaguid (16), lunghezza (2), id
    $n = unpack('n', substr($b, 53, 2))[1];
    if (strlen($b) >= 55 + $n) $out['id'] = substr($b, 55, $n);
  }
  return $out;
}

/** Registra la passkey appena creata. $p: campi inviati da assets/passkey.js. */
function passkey_register(SQLite3 $db, int $uid, array $p, string $name): void {
  $challenge = passkey_challenge_take('register');
  passkey_check_client(b64u_dec((string)($p['client'] ?? '')), 'webauthn.create', $challenge);
  $a = passkey_auth_data(b64u_dec((string)($p['auth'] ?? '')), passkey_rp());
  $id = (string)($p['id'] ?? '');
  if ($a['id'] === '' || strlen($a['id']) > 1023 || !hash_equals(b64u($a['id']), $id)) {
    throw new RuntimeException('Risposta del dispositivo incompleta.');
  }
  $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode(b64u_dec((string)($p['key'] ?? ''))), 64, "\n") . "-----END PUBLIC KEY-----\n";
  $k = openssl_pkey_get_public($pem);
  $d = $k ? openssl_pkey_get_details($k) : false;
  $ok = $d && (($d['type'] === OPENSSL_KEYTYPE_EC && ($d['ec']['curve_name'] ?? '') === 'prime256v1')
            || ($d['type'] === OPENSSL_KEYTYPE_RSA && $d['bits'] >= 2048));
  if (!$ok) throw new RuntimeException('Tipo di chiave non supportato.');
  if (count(passkey_list($db, $uid)) >= PASSKEY_MAX) throw new RuntimeException('Hai già ' . PASSKEY_MAX . ' passkey: togline una.');

  $name = mb_substr(trim(preg_replace('/\s+/u', ' ', $name) ?? ''), 0, 60, 'UTF-8');
  if ($name === '') $name = ua_label((string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
  $st = $db->prepare('INSERT INTO passkeys(user_id, credential_id, public_key, sign_count, rp_id, synced, name)
                      VALUES(:u, :c, :k, :n, :r, :s, :l) ON CONFLICT(credential_id) DO NOTHING');
  $st->bindValue(':u', $uid, SQLITE3_INTEGER);
  $st->bindValue(':c', $id, SQLITE3_TEXT);
  $st->bindValue(':k', $pem, SQLITE3_TEXT);
  $st->bindValue(':n', $a['count'], SQLITE3_INTEGER);
  $st->bindValue(':r', passkey_rp(), SQLITE3_TEXT);
  $st->bindValue(':s', $a['synced'] ? 1 : 0, SQLITE3_INTEGER);
  $st->bindValue(':l', $name, SQLITE3_TEXT);
  $st->execute();
  if ($db->changes() !== 1) throw new RuntimeException('Questa passkey è già registrata.');
  access_log($db, 'passkey_add', true, $name);
}

/** Verifica una firma e restituisce la passkey usata; altrimenti eccezione. */
function passkey_verify(SQLite3 $db, string $for, array $p): array {
  $challenge = passkey_challenge_take($for);
  $client = b64u_dec((string)($p['client'] ?? ''));
  $auth = b64u_dec((string)($p['auth'] ?? ''));
  passkey_check_client($client, 'webauthn.get', $challenge);

  $st = $db->prepare('SELECT p.* FROM passkeys p JOIN users u ON u.id = p.user_id AND u.disabled = 0
                      WHERE p.credential_id = :c AND p.rp_id = :r');
  $st->bindValue(':c', (string)($p['id'] ?? ''), SQLITE3_TEXT);
  $st->bindValue(':r', passkey_rp(), SQLITE3_TEXT);
  $k = $st->execute()->fetchArray(SQLITE3_ASSOC);
  if (!$k) throw new RuntimeException('Questa passkey non è registrata qui: forse è stata rimossa.');

  $a = passkey_auth_data($auth, (string)$k['rp_id']);
  $user = (string)($p['user'] ?? '');
  if ($user !== '' && !hash_equals(passkey_user_handle($db), $user)) throw new RuntimeException('Passkey di un altro account.');
  if (openssl_verify($auth . hash('sha256', $client, true), b64u_dec((string)($p['sig'] ?? '')), (string)$k['public_key'], OPENSSL_ALGO_SHA256) !== 1) {
    throw new RuntimeException('Firma non valida.');
  }
  // Il contatore cresce a ogni uso; se torna indietro, la chiave e' stata
  // copiata. Quelle sincronizzate non lo usano: resta 0.
  $st = $db->prepare("UPDATE passkeys SET sign_count = :n, synced = :s, last_used_at = datetime('now')
                      WHERE id = :i AND (sign_count < :n OR (sign_count = 0 AND :n = 0))");
  $st->bindValue(':n', $a['count'], SQLITE3_INTEGER);
  $st->bindValue(':s', $a['synced'] ? 1 : 0, SQLITE3_INTEGER);
  $st->bindValue(':i', (int)$k['id'], SQLITE3_INTEGER);
  $st->execute();
  if ($db->changes() !== 1) {
    throw new RuntimeException('Il contatore di questa passkey è tornato indietro: potrebbe essere stata copiata. Entra in un altro modo e rimuovila.');
  }
  return $k;
}

/** Toglie una passkey; senza piu' passkey il doppio passo si spegne. */
function passkey_delete(SQLite3 $db, int $uid, int $id): bool {
  $name = $db->querySingle("SELECT name FROM passkeys WHERE id = $id AND user_id = $uid");
  if ($name === null) return false;
  $db->exec("DELETE FROM passkeys WHERE id = $id");
  access_log($db, 'passkey_del', true, (string)$name);
  if (!passkey_list($db, $uid, true)) two_step_set($db, false);
  return true;
}
