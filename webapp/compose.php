<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';
require __DIR__ . '/lib_nlp.php';
require __DIR__ . '/nav.php';
require_login_keep('title', 'body', 'tags');

$site = (string)(cfg()['site_name'] ?? 'snippet');
$err = '';
$body_val = '';
$title_val = '';
$tags_val = '';
$client_id = bin2hex(random_bytes(16));   // riconosce lo stesso invio arrivato due volte

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $ajax = ($_POST['ajax'] ?? '') === '1';
  $body_val  = str_replace("\r\n", "\n", (string)($_POST['body'] ?? ''));
  $title_val = trim((string)($_POST['title'] ?? ''));
  $tags_val  = trim((string)($_POST['tags'] ?? ''));

  try {
    if (!csrf_check()) {
      if ($ajax) {
        // token scaduto ma accesso valido: pwa.js riprova con quello nuovo
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'csrf' => csrf_token(), 'error' => 'Pagina scaduta.'], JSON_UNESCAPED_UNICODE);
        exit;
      }
      http_response_code(403);
      throw new RuntimeException(CSRF_RETRY_MSG);
    }
    if (trim($body_val) === '') {
      throw new RuntimeException('Scrivi qualcosa prima di salvare.');
    }
    $tags = [];
    foreach (preg_split('/,/', $tags_val) as $t) {
      $n = nlp_tag_normalize($t);
      if ($n !== '') $tags[] = $n;
    }

    $db = db_rw();
    $res = entry_save($db, [
      'raw'    => $body_val,
      'title'  => $title_val,
      'tags'   => $tags,
      'author' => current_user(),
      'source' => 'web',
      'client_id'  => (string)($_POST['client_id'] ?? ''),
      'created_at' => compose_written_at($_POST['written_at'] ?? null),
    ]);
    // le anteprime dei link citati le chiede entry.php, dopo: scaricarle qui
    // farebbe aspettare il salvataggio anche decine di secondi
    if ($ajax) {
      header('Content-Type: application/json; charset=utf-8');
      echo json_encode(['ok' => true, 'url' => entry_url($res['slug']), 'slug' => $res['slug']], JSON_UNESCAPED_UNICODE);
      exit;
    }
    flash_set('ok', 'Voce salvata: ' . $res['slug']);
    header('Location: ' . entry_url($res['slug']));
    exit;
  } catch (Throwable $e) {
    $err = $e->getMessage();
    if ($ajax) {
      http_response_code(422);
      header('Content-Type: application/json; charset=utf-8');
      echo json_encode(['ok' => false, 'error' => $err], JSON_UNESCAPED_UNICODE);
      exit;
    }
  }
}

/**
 * Istante in cui una bozza offline e' stata scritta (ms dal 1970, dal
 * dispositivo) -> data UTC della voce. '' = adesso, se manca o non e' credibile.
 */
function compose_written_at(mixed $ms): string {
  if (!is_string($ms) || !ctype_digit($ms)) return '';
  $t = intdiv((int)$ms, 1000);
  return ($t > time() - 366 * 86400 && $t <= time() + 300) ? gmdate('Y-m-d H:i:s', min($t, time())) : '';
}

$flash = flash_take();

// Ultime voci, per contesto.
$recent = [];
try {
  $rs = db_ro()->query(
    'SELECT id, slug, title, body, created_at, source
     FROM entries WHERE archived = 0
     ORDER BY created_at DESC LIMIT 8'
  );
  while ($rs && ($r = $rs->fetchArray(SQLITE3_ASSOC))) $recent[] = $r;
} catch (Throwable $e) { /* db vuoto */ }
?>
<!doctype html>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="stylesheet" href="assets/style.css">
<meta name="theme-color" content="#2f6feb">
<link rel="manifest" href="manifest.php">
<link rel="apple-touch-icon" href="assets/icon-192.png">
<script src="assets/pwa.js" defer></script>
<title><?=h($site)?> — Scrivi</title>

<?php render_header('Scrivi', 'compose'); ?>

<div class="wrap">
  <?php if ($flash): ?>
    <div class="card"><b><?= $flash[0] === 'ok' ? 'OK:' : 'Errore:' ?></b> <?=h((string)$flash[1])?></div>
  <?php endif; ?>
  <?php if ($err): ?>
    <div class="card"><b>Errore:</b> <?=h($err)?></div>
  <?php endif; ?>

  <div id="draftBox" class="card" hidden></div>
  <div id="queueBox" class="card" hidden></div>

  <form method="post" class="card compose" id="composeForm" data-draft="compose">
    <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
    <input type="hidden" name="client_id" value="<?=h($client_id)?>">

    <textarea name="body" class="compose-body" autofocus
      placeholder="Un pensiero, una nota al volo, una riflessione…&#10;&#10;Titolo: «Titolo :: resto…» oppure prima riga breve + riga vuota. #tag inline. [[123]] per collegare.&#10;Direttive: !data:01/09/2026  !nolink  !pin  !tag:studio, viaggio"><?=h($body_val)?></textarea>

    <div class="row" style="margin-top:10px">
      <input class="grow" name="title" maxlength="<?=ENTRY_TITLE_MAX?>" value="<?=h($title_val)?>" placeholder="Titolo (facoltativo — se vuoto lo deduco)">
      <input class="grow" name="tags" value="<?=h($tags_val)?>" placeholder="Tag manuali, separati da virgola">
    </div>

    <div class="row" style="margin-top:10px; justify-content:space-between">
      <span class="meta" id="draftState">Le keyword e le correlazioni vengono calcolate al salvataggio.</span>
      <button class="btn" type="submit">Salva</button>
    </div>
  </form>

  <div class="card">
    <b>Ultime voci</b>
    <?php if (!$recent): ?>
      <div class="meta" style="margin-top:8px">Nessuna voce ancora. Questa sara' la prima.</div>
    <?php else: ?>
      <ul class="small" style="margin-top:8px">
        <?php foreach ($recent as $r): ?>
          <li>
            <a href="<?=h(entry_url($r))?>"><b><?=h((string)($r['title'] ?: first_line((string)$r['body'], 70)))?></b></a>
            <span class="badge"><?=h((string)$r['source'])?></span>
            <div class="meta"><?=h(fmt_dt((string)$r['created_at']))?> · <?=h((string)$r['slug'])?></div>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </div>
</div>
