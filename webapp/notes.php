<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';
require __DIR__ . '/lib_nlp.php';
require __DIR__ . '/lib_browse.php';

function out(array $x, int $code = 200): void {
  http_response_code($code);
  header('Content-Type: application/json; charset=utf-8');
  echo json_encode($x, JSON_UNESCAPED_UNICODE);
  exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(['ok' => false, 'error' => 'POST richiesto'], 405);
if (auth_user() === null)                  out(['ok' => false, 'login' => true, 'error' => 'accesso scaduto'], 401);
if (!csrf_check())                         out(['ok' => false, 'csrf' => csrf_token(), 'error' => 'pagina scaduta'], 403);

$action = (string)($_POST['action'] ?? '');
$me = current_user();
$db = db_rw();

if ($action === 'add') {
  $entry_raw = trim((string)($_POST['entry_id'] ?? ''));
  $note = trim((string)($_POST['note'] ?? ''));
  if ($entry_raw === '' || !ctype_digit($entry_raw) || $note === '') {
    out(['ok' => false, 'error' => 'entry_id/note mancanti o non validi'], 400);
  }
  $entry_id = (int)$entry_raw;
  if (!$db->querySingle('SELECT 1 FROM entries WHERE id=' . $entry_id)) {
    out(['ok' => false, 'error' => 'voce non trovata'], 404);
  }
  out(['ok' => true, 'id' => note_add($db, $entry_id, $note, $me)]);
}

if ($action === 'edit') {
  $id = (int)($_POST['id'] ?? 0);
  $note = trim((string)($_POST['note'] ?? ''));
  if ($id <= 0 || $note === '') out(['ok' => false, 'error' => 'id/note non validi'], 400);
  if (!$db->querySingle('SELECT 1 FROM notes WHERE id=' . $id)) {
    out(['ok' => false, 'error' => 'nota non trovata'], 404);
  }
  note_edit($db, $id, $note);
  out(['ok' => true]);
}

if ($action === 'delete') {
  $id = (int)($_POST['id'] ?? 0);
  if ($id <= 0) out(['ok' => false, 'error' => 'id non valido'], 400);
  if (!$db->querySingle('SELECT 1 FROM notes WHERE id=' . $id)) {
    out(['ok' => false, 'error' => 'nota non trovata'], 404);
  }
  $db->exec('DELETE FROM notes WHERE id=' . $id);
  out(['ok' => true]);
}

out(['ok' => false, 'error' => 'action non valida'], 400);
