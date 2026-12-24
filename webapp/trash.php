<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';
require __DIR__ . '/lib_nlp.php';
require __DIR__ . '/nav.php';
require_login();

/** Cestino: voci eliminate negli ultimi trash_days() giorni. */

$site = (string)(cfg()['site_name'] ?? 'snippet');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!csrf_check()) { flash_set('err', 'Pagina scaduta: riprova.'); header('Location: trash.php'); exit; }
  try {
    $dbw = db_rw();
    $id = (int)($_POST['id'] ?? 0);
    switch ((string)($_POST['action'] ?? '')) {
      case 'restore':
        $res = trash_restore($dbw, $id);
        flash_set('ok', 'Voce ripristinata.');
        header('Location: ' . entry_url($res['slug'])); exit;
      case 'purge':
        trash_purge($dbw, $id);
        flash_set('ok', 'Voce eliminata per sempre.');
        break;
      case 'empty':
        $n = 0;
        foreach (trash_list($dbw) as $x) { trash_purge($dbw, (int)$x['id']); $n++; }
        flash_set('ok', "Cestino svuotato ($n voci).");
        break;
    }
  } catch (Throwable $ex) {
    flash_set('err', $ex->getMessage());
  }
  header('Location: trash.php'); exit;
}

$flash = flash_take();
$items = trash_list(db_ro());
?>
<!doctype html>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="stylesheet" href="assets/style.css">
<meta name="theme-color" content="#2f6feb">
<link rel="manifest" href="manifest.php">
<link rel="apple-touch-icon" href="assets/icon-192.png">
<script src="assets/pwa.js" defer></script>
<title><?=h($site)?> — Cestino</title>
<?php render_header('Cestino', 'trash'); ?>

<div class="wrap">
  <?php if ($flash): ?><div class="card"><b><?= $flash[0] === 'ok' ? 'OK:' : 'Errore:' ?></b> <?=h((string)$flash[1])?></div><?php endif; ?>

  <div class="card">
    <div class="meta">Le voci eliminate restano qui <?=trash_days()?> giorni con note, allegati e cronologia, poi spariscono per sempre.</div>
    <?php if (!$items): ?>
      <p>Il cestino è vuoto.</p>
    <?php else: ?>
      <?php foreach ($items as $x): $left = max(0, trash_days() - (int)floor((time() - strtotime($x['deleted_at'] . ' UTC')) / 86400)); ?>
        <div class="feed-entry">
          <b><?=h((string)$x['label'])?></b>
          <div class="meta"><?=h((string)$x['slug'])?> · eliminata il <?=h(fmt_dt((string)$x['deleted_at']))?>
            <?php if ((int)$x['files']): ?> · <?=(int)$x['files']?> allegati<?php endif; ?>
            · <?= $left === 1 ? 'resta 1 giorno' : "restano $left giorni" ?></div>
          <div class="btns" style="margin-top:8px">
            <form method="post">
              <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
              <input type="hidden" name="action" value="restore">
              <input type="hidden" name="id" value="<?=(int)$x['id']?>">
              <button class="btn" type="submit">Ripristina</button>
            </form>
            <form method="post" onsubmit="return confirm('Eliminare per sempre questa voce e i suoi allegati?')">
              <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
              <input type="hidden" name="action" value="purge">
              <input type="hidden" name="id" value="<?=(int)$x['id']?>">
              <button class="btn" type="submit">Elimina per sempre</button>
            </form>
          </div>
        </div>
      <?php endforeach; ?>
      <form method="post" style="margin-top:14px" onsubmit="return confirm('Eliminare per sempre tutte le voci nel cestino?')">
        <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
        <input type="hidden" name="action" value="empty">
        <button class="btn" type="submit">Svuota il cestino</button>
      </form>
    <?php endif; ?>
  </div>
</div>
