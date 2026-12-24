<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';
require __DIR__ . '/lib_nlp.php';
require __DIR__ . '/nav.php';
require_login();

/**
 * Cronologia di una voce: ogni versione precedente, che cosa e' cambiato
 * subito dopo, ripristino e cancellazione definitiva.
 */

$site = (string)(cfg()['site_name'] ?? 'snippet');
$db = db_ro();
$eid = entry_resolve_ref($db, trim((string)($_GET['e'] ?? '')));
if ($eid === null) { http_response_code(404); die('Voce non trovata.'); }
$e = $db->querySingle('SELECT id, slug, title, body, raw, created_at, updated_at FROM entries WHERE id=' . $eid, true);
$self = 'history.php?e=' . rawurlencode((string)$e['slug']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!csrf_check()) { flash_set('err', 'Pagina scaduta: riprova.'); header('Location: ' . $self); exit; }
  try {
    $dbw = db_rw();
    $rid = (int)($_POST['id'] ?? 0);
    switch ((string)($_POST['action'] ?? '')) {
      case 'restore':
        revision_restore($dbw, $eid, $rid, current_user());
        flash_set('ok', 'Versione ripristinata. Quella di prima resta nella cronologia.');
        header('Location: ' . entry_url($e)); exit;
      case 'delete':
        revision_delete($dbw, $eid, $rid);
        flash_set('ok', 'Versione cancellata per sempre.');
        break;
      case 'delete_all':
        $n = revision_delete($dbw, $eid);
        flash_set('ok', "Cronologia cancellata per sempre ($n versioni).");
        break;
    }
  } catch (Throwable $ex) {
    flash_set('err', $ex->getMessage());
  }
  header('Location: ' . $self); exit;
}

$flash = flash_take();
$revs = revisions_for_entry($db, $eid);
$label = (string)($e['title'] ?: first_line((string)$e['body'], 80));
?>
<!doctype html>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="stylesheet" href="assets/style.css">
<meta name="theme-color" content="#2f6feb">
<link rel="manifest" href="manifest.php">
<link rel="apple-touch-icon" href="assets/icon-192.png">
<script src="assets/pwa.js" defer></script>
<title><?=h($site)?> — Cronologia <?=h((string)$e['slug'])?></title>
<?php render_header('Cronologia', ''); ?>

<div class="wrap">
  <?php if ($flash): ?><div class="card"><b><?= $flash[0] === 'ok' ? 'OK:' : 'Errore:' ?></b> <?=h((string)$flash[1])?></div><?php endif; ?>

  <div class="card">
    <b><a href="<?=h(entry_url($e))?>"><?=h($label)?></a></b>
    <div class="meta" style="margin-top:6px">
      Versione attuale del <?=h(fmt_dt((string)($e['updated_at'] ?: $e['created_at'])))?>.
      <?php if (!$revs): ?>Nessuna versione precedente.<?php else: ?>
        In ogni riquadro: il testo che c'era, con <del>ciò che è stato tolto</del> e <ins>ciò che è stato aggiunto</ins> subito dopo.<?php endif; ?>
    </div>
    <?php if ($revs): ?>
    <form method="post" style="margin-top:10px" onsubmit="return confirm('Cancellare per sempre tutte le versioni precedenti? Il testo attuale resta.')">
      <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
      <input type="hidden" name="action" value="delete_all">
      <button class="btn" type="submit">Cancella tutta la cronologia</button>
    </form>
    <?php endif; ?>
  </div>

  <?php $next = (string)$e['raw']; foreach ($revs as $v): ?>
  <div class="card">
    <b><?=h(fmt_dt((string)$v['saved_at']))?></b>
    <div class="meta"><?=h((string)$v['reason'])?> · sostituita il <?=h(fmt_dt((string)$v['replaced_at']))?><?php if ((string)$v['editor'] !== ''): ?> da <?=h((string)$v['editor'])?><?php endif; ?></div>
    <div class="small text-scroll diff" style="margin-top:8px"><?=text_diff_html((string)$v['raw'], $next)?></div>
    <div class="btns" style="margin-top:10px">
      <form method="post">
        <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
        <input type="hidden" name="action" value="restore">
        <input type="hidden" name="id" value="<?=(int)$v['id']?>">
        <button class="btn" type="submit">Ripristina questa versione</button>
      </form>
      <form method="post" onsubmit="return confirm('Cancellare per sempre questa versione?')">
        <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
        <input type="hidden" name="action" value="delete">
        <input type="hidden" name="id" value="<?=(int)$v['id']?>">
        <button class="btn" type="submit">Cancella</button>
      </form>
    </div>
  </div>
  <?php $next = (string)$v['raw']; endforeach; ?>
</div>
