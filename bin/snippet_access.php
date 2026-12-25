#!/usr/bin/env php
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("solo da riga di comando\n"); }

/**
 * Accesso d'emergenza, per chi ha le chiavi del server ma non riesce piu' a
 * entrare. Va eseguito come l'utente del webserver.
 *
 *   php bin/snippet_access.php --status          passkey, codici, ultimi accessi
 *   php bin/snippet_access.php --password-only   spegne il doppio passo
 *   php bin/snippet_access.php --new-password    chiede una password nuova e
 *                                                chiude tutte le sessioni
 */
define('SNIPPET_NO_SESSION', true);
$app = is_dir(dirname(__DIR__) . '/webapp') ? dirname(__DIR__) . '/webapp' : dirname(__DIR__);
require $app . '/lib.php';
require $app . '/lib_access.php';
require $app . '/lib_passkey.php';

$db = db_rw();
$u = $db->querySingle('SELECT id, username FROM users ORDER BY id LIMIT 1', true);
if (!$u) { fwrite(STDERR, "nessun account: si crea dalla pagina di accesso\n"); exit(1); }
$uid = (int)$u['id'];

switch ($argv[1] ?? '--status') {
  case '--status':
    printf("account: %s\ndoppio passo: %s\ncodici validi: %d\n", $u['username'], two_step_on($db) ? 'acceso' : 'spento', recovery_left($db, $uid));
    foreach (passkey_list($db, $uid) as $k) printf("passkey: %s (%s), creata %s, usata %s\n", $k['name'], $k['rp_id'], fmt_dt($k['created_at']), $k['last_used_at'] ? fmt_dt($k['last_used_at']) : 'mai');
    $r = $db->query('SELECT * FROM access_log ORDER BY id DESC LIMIT 15');
    while ($x = $r->fetchArray(SQLITE3_ASSOC)) printf("%s  %-3s %-15s %s %s\n", fmt_dt($x['at']), (int)$x['ok'] ? 'ok' : 'NO', $x['ip'], ACCESS_EVENTS[$x['event']] ?? $x['event'], $x['detail']);
    break;

  case '--password-only':
    two_step_set($db, false);
    echo "ora basta la password\n";
    break;

  case '--new-password':
    $tty = stream_isatty(STDIN);
    $ask = static function (string $q) use ($tty): string {
      if ($tty) { fwrite(STDERR, $q); shell_exec('stty -echo'); }
      $s = rtrim((string)fgets(STDIN), "\r\n");
      if ($tty) { shell_exec('stty echo'); fwrite(STDERR, "\n"); }
      return $s;
    };
    $p = $ask('Nuova password (min 8 caratteri): ');
    if (strlen($p) < 8) { fwrite(STDERR, "troppo corta\n"); exit(1); }
    if ($p !== $ask('Ripetila: ')) { fwrite(STDERR, "non coincidono\n"); exit(1); }
    access_set_password($db, $uid, $p);
    access_revoke_others($db, $uid);
    access_log($db, 'password_change');
    echo "password cambiata per {$u['username']}; tutte le sessioni sono chiuse\n";
    break;

  default:
    fwrite(STDERR, "uso: --status | --password-only | --new-password\n");
    exit(1);
}
