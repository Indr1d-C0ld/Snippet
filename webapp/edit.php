<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';
require __DIR__ . '/lib_nlp.php';
require __DIR__ . '/nav.php';
require_login_keep('raw');

$site = (string)(cfg()['site_name'] ?? 'snippet');

$ref = trim((string)($_GET['e'] ?? ''));
if ($ref === '') { http_response_code(400); die('Parametro e mancante.'); }

$db = db_ro();
$eid = entry_resolve_ref($db, $ref);
if ($eid === null) { not_found('Voce non trovata'); }

$e = $db->querySingle('SELECT * FROM entries WHERE id=' . $eid, true);
$err = '';
$raw_val = (string)$e['raw'];
$base = hash('sha256', (string)$e['raw']);   // versione da cui parte questa modifica
$changed = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $raw_val = str_replace("\r\n", "\n", (string)($_POST['raw'] ?? ''));
  $ajax = ($_POST['ajax'] ?? '') === '1';
  $code = 422;
  try {
    if (!csrf_check()) { $code = 403; throw new RuntimeException(CSRF_RETRY_MSG); }
    if (trim($raw_val) === '') throw new RuntimeException('Il corpo non può essere vuoto.');
    if (isset($_POST['base']) && !hash_equals($base, (string)$_POST['base'])) {
      $code = 409; $changed = true;
      throw new RuntimeException('Mentre scrivevi, la voce è stata cambiata altrove (per esempio dal bot). '
        . 'Confronta con la versione attuale, in questa pagina: se salvi di nuovo vale la tua, e l\'altra resta nella cronologia.');
    }
    $res = entry_update(db_rw(), $eid, $raw_val, current_user());
    flash_set('ok', 'Voce aggiornata.');
    if ($ajax) {
      header('Content-Type: application/json; charset=utf-8');
      echo json_encode(['ok' => true, 'url' => entry_url($res['slug'])], JSON_UNESCAPED_UNICODE);
      exit;
    }
    header('Location: ' . entry_url($res['slug']));
    exit;
  } catch (Throwable $ex) {
    $err = $ex->getMessage();
    http_response_code($code);
    if ($ajax) {
      header('Content-Type: application/json; charset=utf-8');
      echo json_encode(['ok' => false, 'error' => $err] + ($code === 403 ? ['csrf' => csrf_token()] : [])
        + ($changed ? ['base' => $base, 'current' => (string)$e['raw']] : []), JSON_UNESCAPED_UNICODE);
      exit;
    }
  }
}
?>
<?php page_start('Modifica ' . (string)$e['slug'], 'diary'); ?>
  <?php notice($err !== '' ? ['err', $err] : null); ?>
  <div id="currentBox" class="card"<?= $changed ? '' : ' hidden' ?>>
    <b>Versione attuale della voce</b>
    <div class="small text-scroll" style="margin-top:8px; white-space:pre-wrap"><?= $changed ? h((string)$e['raw']) : '' ?></div>
  </div>
  <div id="draftBox" hidden></div>

  <form method="post" class="compose" id="editForm" data-draft="edit:<?=h((string)$e['slug'])?>">
    <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
    <input type="hidden" name="base" value="<?=h($base)?>">
    <div class="meta">Testo grezzo (direttive, #tag e [[..]] inclusi; umore e luogo sono le righe <code>!umore:</code> e <code>!luogo:</code>). Lo slug <code><?=h((string)$e['slug'])?></code> non cambia.</div>
    <textarea name="raw" class="compose-body" aria-label="Testo grezzo della voce" autofocus><?=h($raw_val)?></textarea>
    <div class="azioni">
      <a class="btn" href="<?=h(entry_url($e))?>" data-discard>Annulla</a>
      <span class="meta" id="draftState" role="status"></span>
      <button class="btn go" type="submit">Salva modifiche</button>
    </div>
  </form>
<?php page_end(); ?>
