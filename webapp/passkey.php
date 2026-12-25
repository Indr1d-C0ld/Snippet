<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';
require __DIR__ . '/lib_access.php';
require __DIR__ . '/lib_passkey.php';

/**
 * Dialogo con assets/passkey.js (JSON, solo POST con token CSRF).
 *   options   for=login|confirm|register   parametri con una sfida nuova
 *   login     verifica e apre la sessione, anche come secondo passo
 *   confirm   chi e' gia' dentro dimostra di nuovo la sua identita'
 *   register  aggiunge una passkey (dopo una conferma recente)
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function out(array $d, int $code = 200): never {
  http_response_code($code);
  echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(['ok' => false, 'error' => 'Solo POST.'], 405);
if (!csrf_check()) out(['ok' => false, 'error' => 'La pagina era aperta da troppo tempo: ricaricala.'], 403);
if (!passkey_supported()) out(['ok' => false, 'error' => 'Al server manca l\'estensione openssl di PHP.'], 500);

$db = db_rw();
$me = auth_user();
$action = (string)($_POST['action'] ?? '');
$for = $action === 'options' ? (string)($_POST['for'] ?? '') : $action;
if (!in_array($for, ['login', 'confirm', 'register'], true)) out(['ok' => false, 'error' => 'Richiesta non valida.'], 400);
if ($for !== 'login' && !$me) out(['ok' => false, 'error' => 'Sessione scaduta: accedi di nuovo.'], 401);
if ($for === 'register' && !access_is_fresh()) out(['ok' => false, 'error' => 'È passato troppo tempo: ricarica la pagina e conferma chi sei.'], 403);
if ($for !== 'register' && ($m = access_locked($db)) !== '') out(['ok' => false, 'error' => $m], 429);

if ($action === 'options') {
  out(['ok' => true, 'options' => $for === 'register' ? passkey_create_options($db, $me) : passkey_get_options($for)]);
}

try {
  if ($action === 'register') {
    passkey_register($db, (int)$me['id'], $_POST, (string)($_POST['name'] ?? ''));
    flash_set('ok', 'Passkey aggiunta: la prossima volta puoi entrare con quella.');
    out(['ok' => true]);
  }
  $k = passkey_verify($db, $for, $_POST);
} catch (RuntimeException $e) {
  if ($action !== 'register') access_fail($db, $action === 'login' ? 'passkey' : 'confirm', $e->getMessage());
  out(['ok' => false, 'error' => $e->getMessage()], 400);
}

if ($action === 'confirm') {
  if ((int)$k['user_id'] !== (int)$me['id']) out(['ok' => false, 'error' => 'Passkey di un altro account.'], 400);
  login_note_ok($db, login_client_ip());
  access_mark_fresh('passkey');
  access_log($db, 'confirm', true, (string)$k['name']);
  out(['ok' => true]);
}
$s = access_step2();
access_login($db, (int)$k['user_id'], 'passkey', $s ? (bool)$s['remember'] : !empty($_POST['remember']), (string)$k['name']);
out(['ok' => true, 'next' => safe_next((string)($_POST['next'] ?? ''))]);
