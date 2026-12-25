<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';
require __DIR__ . '/lib_prompts.php';
require __DIR__ . '/nav.php';
require_login();

/** Spunti per scrivere: modelli di voce e domanda del giorno. */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!csrf_check()) { http_response_code(403); die('CSRF non valido'); }
  $db = db_rw();
  $id = (int)($_POST['id'] ?? 0);
  $to = 'templates.php';
  try {
    switch ((string)($_POST['action'] ?? '')) {
      case 'save':
        $name = (string)($_POST['name'] ?? '');
        try {
          template_save($db, $id, $name, (string)($_POST['body'] ?? ''));
        } catch (Throwable $e) {      // il testo scritto torna nel modulo
          $_SESSION['template_back'] = ['id' => $id, 'name' => $name, 'body' => (string)($_POST['body'] ?? '')];
          $to = 'templates.php?id=' . $id;
          throw $e;
        }
        flash_set('ok', 'Modello «' . trim($name) . '» salvato.');
        break;
      case 'delete':
        $db->exec('DELETE FROM templates WHERE id = ' . $id);
        flash_set('ok', 'Modello eliminato.');
        break;
      case 'defaults':
        templates_seed($db);
        flash_set('ok', 'I modelli di serie mancanti sono tornati.');
        break;
      case 'question_other':
        question_today($db, true);
        $to = 'today.php';
        break;
      case 'question_add':
        question_add($db, (string)($_POST['text'] ?? ''));
        flash_set('ok', 'Domanda aggiunta.');
        break;
      case 'question_delete':
        $db->exec('DELETE FROM questions WHERE id = ' . $id);
        flash_set('ok', 'Domanda eliminata.');
        break;
      case 'question_settings':
        kv_set($db, 'question.on', isset($_POST['on']) ? '1' : '0');
        kv_set($db, 'question.standard', isset($_POST['standard']) ? '1' : '0');
        flash_set('ok', 'Impostazioni salvate.');
        break;
      default: http_response_code(400); die('Azione non valida.');
    }
  } catch (Throwable $e) { flash_set('err', $e->getMessage()); }
  header('Location: ' . $to);
  exit;
}

$db = db_ro();
$flash = flash_take();
$list = templates_list($db);
$back = $_SESSION['template_back'] ?? null;
unset($_SESSION['template_back']);
$edit = $back ?? ['id' => 0, 'name' => '', 'body' => ''];
if (!$back) foreach ($list as $t) if ((int)$t['id'] === (int)($_GET['id'] ?? 0)) $edit = $t;
$own = questions_own($db);
$n_std = count(require __DIR__ . '/questions.php');
$hidden = static fn(string $action, int $id = 0) => '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="action" value="' . $action . '">'
  . ($id ? '<input type="hidden" name="id" value="' . $id . '">' : '');

page_start('Modelli e domande', 'templates', ['doc' => 'Modelli']);
notice($flash); ?>
<div class="grid">
  <div>
    <div class="card">
      <h2>Modelli</h2>
      <p class="meta">Un testo da completare. Li trovi nella pagina Scrivi e, nel bot, con <code>/modelli</code>.</p>
      <?php if (!$list): ?><p>Nessun modello.</p><?php endif; ?>
      <ul>
        <?php foreach ($list as $t): ?>
          <li class="row">
            <b class="grow"><?=h((string)$t['name'])?></b>
            <a class="btn" href="compose.php?modello=<?=(int)$t['id']?>">Usa</a>
            <a class="btn" href="templates.php?id=<?=(int)$t['id']?>#modello">Modifica</a>
            <form method="post" class="inline" onsubmit="return confirm('Eliminare questo modello? Le voci già scritte restano.')"><?=$hidden('delete', (int)$t['id'])?>
              <button class="btn" type="submit" aria-label="Elimina il modello <?=h((string)$t['name'])?>">Elimina</button></form>
          </li>
        <?php endforeach; ?>
      </ul>
      <?php if (array_udiff(array_keys(TEMPLATES_DEFAULT), array_column($list, 'name'), 'strcasecmp')): ?>
        <form method="post"><?=$hidden('defaults')?><button class="btn" type="submit">Rimetti i modelli di serie</button></form>
      <?php endif; ?>
    </div>
    <form method="post" class="card" id="modello"><?=$hidden('save', (int)$edit['id'])?>
      <h2><?= $edit['id'] ? 'Modifica «' . h((string)$edit['name']) . '»' : 'Nuovo modello' ?></h2>
      <label class="field">Nome<input name="name" maxlength="40" required value="<?=h((string)$edit['name'])?>"></label>
      <label class="field">Testo<textarea name="body" rows="14" required maxlength="<?=TEMPLATE_MAX?>" placeholder="# Titolo&#10;&#10;## Una domanda&#10;&#10;## Un'altra domanda"><?=h((string)$edit['body'])?></textarea></label>
      <p class="meta"><code>{giorno}</code>, <code>{data}</code> e <code>{ora}</code> diventano quelli del momento. Le righe che cominciano con <code>##</code> sono i passi:
        il bot te li chiede uno alla volta. Puoi metterci anche tag e direttive.</p>
      <div class="btns"><button class="btn go" type="submit">Salva modello</button><?php if ($edit['id']): ?><a class="btn" href="templates.php">Annulla</a><?php endif; ?></div>
    </form>
  </div>
  <div>
    <form method="post" class="card"><?=$hidden('question_settings')?>
      <h2>Domanda del giorno</h2>
      <p class="meta">Una al giorno, nella pagina Oggi. Non se ne ripete nessuna finché non le hai viste tutte. Nel bot si accende con <code>/notifiche domanda 18:00</code>.</p>
      <label class="row"><input type="checkbox" name="on"<?= question_enabled($db) ? ' checked' : '' ?>> Mostrala nella pagina Oggi</label>
      <label class="row" style="margin-top:8px"><input type="checkbox" name="standard"<?= kv_get($db, 'question.standard', '1') === '1' ? ' checked' : '' ?>> Usa anche le <?=$n_std?> domande di serie</label>
      <button class="btn" type="submit" style="margin-top:12px">Salva</button>
    </form>
    <div class="card">
      <h2>Le tue domande</h2>
      <form method="post" class="row" style="margin-top:10px"><?=$hidden('question_add')?>
        <input class="grow" name="text" maxlength="<?=QUESTION_MAX?>" required aria-label="Nuova domanda" placeholder="Che cosa vorresti chiederti?">
        <button class="btn" type="submit">Aggiungi</button>
      </form>
      <ul>
        <?php foreach ($own as $x): ?>
          <li class="row"><span class="grow"><?=h((string)$x['text'])?></span>
            <form method="post" class="inline"><?=$hidden('question_delete', (int)$x['id'])?><button class="btn" type="submit" aria-label="Elimina la domanda: <?=h((string)$x['text'])?>">Elimina</button></form></li>
        <?php endforeach; ?>
      </ul>
      <?php if (!$own): ?><p class="meta">Ancora nessuna.</p><?php endif; ?>
    </div>
  </div>
</div>
<?php page_end();
