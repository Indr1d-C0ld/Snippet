<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';
require __DIR__ . '/lib_nlp.php';
require __DIR__ . '/lib_files.php';
require __DIR__ . '/lib_prompts.php';
require __DIR__ . '/nav.php';
require_login_keep('title', 'body', 'tags');

$site = (string)(cfg()['site_name'] ?? 'snippet');
$err = '';
$body_val = '';
$title_val = '';
$tags_val = '';
$mood_val = $place_val = '';
$client_id = bin2hex(random_bytes(16));   // riconosce lo stesso invio arrivato due volte

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $ajax = ($_POST['ajax'] ?? '') === '1' || upload_overflow();
  $body_val  = str_replace("\r\n", "\n", (string)($_POST['body'] ?? ''));
  $title_val = trim((string)($_POST['title'] ?? ''));
  $tags_val  = trim((string)($_POST['tags'] ?? ''));
  $mood_val  = trim((string)($_POST['mood'] ?? ''));
  $place_val = trim((string)($_POST['place'] ?? ''));

  try {
    if (upload_overflow()) throw new RuntimeException('Gli allegati insieme sono troppo grandi: il massimo per invio è ' . fmt_bytes(upload_limits()['post']) . '.');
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
    $files = uploads_collect();
    $only_meta = trim($body_val) === '' && !$files && ($mood_val !== '' || $place_val !== '');
    if (trim($body_val) === '' && !$files && !$only_meta) {
      throw new RuntimeException('Scrivi qualcosa prima di salvare.');
    }
    $tags = [];
    foreach (preg_split('/,/', $tags_val) as $t) {
      $n = nlp_tag_normalize($t);
      if ($n !== '') $tags[] = $n;
    }

    $db = db_rw();
    $res = entry_save($db, [
      'raw'    => trim($body_val) !== '' ? $body_val : ($only_meta ? '' : ENTRY_PLACEHOLDER),
      'mood'   => $mood_val,
      'place'  => $place_val,
      'title'  => $title_val,
      'tags'   => $tags,
      'author' => current_user(),
      'source' => 'web',
      'client_id'  => (string)($_POST['client_id'] ?? ''),
      'created_at' => compose_written_at($_POST['written_at'] ?? null),
      'files_key'  => files_key($files),
    ], static function (int $eid) use ($db, $files): void {
      files_store($db, $eid, $files);   // nella stessa transazione della voce
    });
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
    files_undo();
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
$db = db_ro();
$templates = templates_list($db);

// aperta da un modello (?modello=3) o dalla domanda del giorno (?domanda)
$asked = '';
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
  foreach ($templates as $t) if ((string)$t['id'] === (string)($_GET['modello'] ?? '')) $body_val = template_fill((string)$t['body']);
  if (isset($_GET['domanda']) && question_enabled($db)) $title_val = $asked = question_today(db_rw());
}

// Ultime voci, per contesto.
$recent = [];
try {
  $rs = $db->query(
    'SELECT id, slug, title, body, created_at, source
     FROM entries WHERE archived = 0
     ORDER BY created_at DESC LIMIT 8'
  );
  while ($rs && ($r = $rs->fetchArray(SQLITE3_ASSOC))) $recent[] = $r;
} catch (Throwable $e) { /* db vuoto */ }
?>
<?php page_start($asked !== '' ? $asked : 'Scrivi', 'compose', ['doc' => 'Scrivi', 'sub' => $asked !== '' ? 'La domanda di oggi' : '']); ?>
  <?php notice($flash); ?>
  <?php notice($err !== '' ? ['err', $err] : null); ?>

  <div id="draftBox" hidden></div>
  <div id="queueBox" hidden></div>

  <form method="post" class="compose" id="composeForm" enctype="multipart/form-data" data-draft="compose">
    <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
    <input type="hidden" name="client_id" value="<?=h($client_id)?>">

    <?php if ($templates): ?>
    <details class="modelli">
      <summary><?=icon('modelli')?> Parti da un modello</summary>
      <div class="scelte">
        <?php foreach ($templates as $t): ?><a class="scelta" href="compose.php?modello=<?=(int)$t['id']?>" data-modello="<?=h(template_fill((string)$t['body']))?>"><?=h((string)$t['name'])?></a><?php endforeach; ?>
        <a href="templates.php" class="meta">Cambia i modelli</a>
      </div>
    </details>
    <?php endif; ?>
    <textarea name="body" class="compose-body" aria-label="Testo della voce" autofocus
      placeholder="Un pensiero, una nota al volo, una riflessione…&#10;&#10;Titolo: «Titolo :: resto…» oppure prima riga breve + riga vuota. #tag inline. [[123]] per collegare.&#10;Direttive: !data:01/09/2026  !nolink  !pin  !tag:studio, viaggio  !umore:bene  !luogo:Casa"><?=h($body_val)?></textarea>

    <div class="row" style="margin-top:10px">
      <input class="grow" name="title" aria-label="Titolo" maxlength="<?=ENTRY_TITLE_MAX?>" value="<?=h($title_val)?>" placeholder="Titolo (facoltativo — se vuoto lo deduco)">
      <input class="grow" name="tags" aria-label="Tag" value="<?=h($tags_val)?>" placeholder="Tag manuali, separati da virgola">
    </div>
    <div class="row intorno">
      <?php mood_field((int)$mood_val); place_field($db, $place_val); ?>
    </div>

    <div class="azioni">
      <?php attach_controls(); ?>
      <span class="meta" id="draftState" role="status">Le keyword e le correlazioni vengono calcolate al salvataggio.</span>
      <button class="btn go" type="submit">Salva</button>
    </div>
  </form>

  <div class="card" style="margin-top:28px">
    <h2>Ultime voci</h2>
    <?php if (!$recent): ?>
      <div class="meta" style="margin-top:8px">Nessuna voce ancora. Questa sarà la prima.</div>
    <?php else: ?>
      <ul class="small" style="margin-top:8px">
        <?php foreach ($recent as $r): ?>
          <li>
            <a href="<?=h(entry_url($r))?>"><b><?=h((string)($r['title'] ?: first_line((string)$r['body'], 70)))?></b></a>
            <div class="meta"><?=h(fmt_dt((string)$r['created_at']))?></div>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </div>
<?php page_end(); ?>
