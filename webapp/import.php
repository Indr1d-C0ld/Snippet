<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';
require __DIR__ . '/lib_import.php';
require __DIR__ . '/lib_view.php';
require __DIR__ . '/nav.php';
require_login();

/** Importa: si scelgono i file, si guarda l'anteprima, si conferma. */

$plan = null; $err = null; $token = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  ignore_user_abort(true);
  set_time_limit(0);
  $dir = null;
  try {
    if (upload_overflow()) throw new RuntimeException('I file insieme sono troppo grandi: il massimo per invio è ' . fmt_bytes(upload_limits()['post']) . '. Per un archivio più grande c\'è il comando qui sotto.');
    if (!csrf_check()) throw new RuntimeException('La pagina era aperta da troppo tempo. Riprova.');
    $token = (string)($_POST['token'] ?? '');
    if ($token === '') {
      $f = $_FILES['files'] ?? ['name' => []];
      $dir = import_stage();
      $paths = [];
      foreach ((array)$f['name'] as $i => $name) {
        if ($f['error'][$i] === UPLOAD_ERR_NO_FILE) continue;
        $name = file_clean_name((string)$name);
        if ($f['error'][$i] !== UPLOAD_ERR_OK) throw new RuntimeException("«{$name}» " . (in_array($f['error'][$i], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
          ? 'è troppo grande: il massimo è ' . (string)ini_get('upload_max_filesize') . 'B per file.' : 'non è arrivato intero: riprova.'));
        if (!move_uploaded_file($f['tmp_name'][$i], $dir . '/' . $i)) throw new RuntimeException('file non salvato su disco');
        $paths[$i] = $name;
      }
      if (!$paths) throw new RuntimeException('Scegli almeno un file.');
      if (count($paths) !== count(array_unique($paths))) throw new RuntimeException('Due file hanno lo stesso nome: mettili in uno ZIP.');
      file_put_contents("$dir/nomi.json", json_encode($paths, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
      $token = basename($dir);
    } else {
      $dir = import_stage($token);
      if (($_POST['action'] ?? '') === 'cancel') { import_unstage($dir); header('Location: import.php'); exit; }
      $paths = json_decode((string)file_get_contents("$dir/nomi.json"), true, 4, JSON_THROW_ON_ERROR);
    }
    $list = [];
    foreach ($paths as $i => $name) $list[$name] = "$dir/$i";
    $src = import_open($list);
    $plan = import_scan($src);
    if (!$plan['notes']) throw new RuntimeException('Qui dentro non ho trovato note: cerco file .md, .markdown e .txt.');
    if (($_POST['action'] ?? '') === 'run') {
      $user = current_user();
      session_write_close();           // l'indicizzazione puo' durare: il resto del sito non aspetta
      $res = import_run(db_rw(), $plan, $src, $user);
      session_start();
      import_unstage($dir);
      $msg = $res['new'] === 1 ? '1 voce importata' : $res['new'] . ' voci importate';
      if ($res['files']) $msg .= ', con ' . ($res['files'] === 1 ? '1 allegato' : $res['files'] . ' allegati');
      if ($res['dup']) $msg .= '; ' . ($res['dup'] === 1 ? '1 c\'era' : $res['dup'] . ' c\'erano') . ' già';
      if (!$res['graph']) $msg .= '. Tag automatici e collegamenti arriveranno con la manutenzione notturna';
      if ($res['warn']) $msg .= '. ' . implode('; ', array_slice($res['warn'], 0, 5)) . (count($res['warn']) > 5 ? '; e altri ' . (count($res['warn']) - 5) : '');
      flash_set('ok', $msg . '.');
      header('Location: ' . ($res['new'] ? 'search.php?q=' . rawurlencode('fonte:import') : 'import.php'));
      exit;
    }
  } catch (Throwable $e) {
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    if ($dir !== null) import_unstage($dir);
    $plan = null;
    $err = ['err', $e->getMessage()];
  }
}

$flash = $err ?? flash_take();
page_start('Importa', 'import');
notice($flash);

if ($plan):
  $db = db_ro();
  $dup = $files = 0; $days = $how = [];
  foreach ($plan['notes'] as $i => $n) {
    $files += count($n['files']);
    if ($n['created'] !== '') $days[] = local_ymd($n['created']);
    $how[$n['dated']] = ($how[$n['dated']] ?? 0) + 1;
    if (import_existing($db, $n)) { $dup++; $plan['notes'][$i]['dup'] = true; }
  }
  sort($days);
  $new = count($plan['notes']) - $dup; ?>
  <div class="card">
    <h2>Anteprima</h2>
    <p class="meta">Non ho ancora scritto niente.<?= $plan['own'] ? ' È un archivio di snippet: testi, date, note e allegati torneranno com\'erano.' : '' ?></p>
    <div class="numeri">
      <div class="meta"><b><?=$new?></b><?= $new === 1 ? 'voce nuova' : 'voci nuove' ?></div>
      <?php if ($dup): ?><div class="meta"><b><?=$dup?></b>già nel diario</div><?php endif; ?>
      <div class="meta"><b><?=$files?></b><?= $files === 1 ? 'allegato' : 'allegati' ?></div>
      <?php if ($plan['skipped']): ?><div class="meta"><b><?=count($plan['skipped'])?></b><?= count($plan['skipped']) === 1 ? 'file ignorato' : 'file ignorati' ?></div><?php endif; ?>
    </div>
    <?php if ($days): ?><p>Dal <?=h(day_long($days[0]))?> al <?=h(day_long(end($days)))?>.</p><?php endif; ?>
    <?php foreach ($plan['warn'] as $w): ?><p class="meta"><?=h($w)?></p><?php endforeach; ?>
    <form method="post" class="btns">
      <input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="token" value="<?=h($token)?>">
      <?php if ($new): ?><button class="btn go" type="submit" name="action" value="run">Importa <?= $new === 1 ? 'la voce' : "$new voci" ?></button><?php endif; ?>
      <button class="btn" type="submit" name="action" value="cancel">Annulla</button>
    </form>
  </div>
  <div class="card">
    <h2>Le voci</h2>
    <ul>
      <?php foreach (array_slice($plan['notes'], 0, 60) as $n): $d = nlp_parse_directives(preg_replace('/ ?\x02\d+\x03/', '', $n['raw']) ?? ''); ?>
        <li><b><?=h($n['title'] !== '' ? $n['title'] : ((string)$d['title'] ?: first_line($d['body'], 80) ?: 'Senza testo'))?></b><?= !empty($n['dup']) ? ' <span class="meta">(c\'è già)</span>' : '' ?>
          <div class="meta"><?=h($n['created'] !== '' ? fmt_dt($n['created']) : 'data scritta nel testo')?><?= $plan['own'] ? '' : ' · ' . h($n['dated']) ?>
            <?= $n['files'] ? ' · ' . count($n['files']) . ' all.' : '' ?><?= $n['tags'] ? ' · #' . h(implode(' #', array_slice($n['tags'], 0, 6))) : '' ?></div></li>
      <?php endforeach; ?>
      <?php if (count($plan['notes']) > 60): ?><li class="meta">… e altre <?=count($plan['notes']) - 60?>.</li><?php endif; ?>
    </ul>
  </div>
  <?php if ($plan['skipped']): ?>
  <details class="card">
    <summary>File ignorati (<?=count($plan['skipped'])?>)</summary>
    <ul class="small"><?php foreach (array_slice($plan['skipped'], 0, 200, true) as $p => $why): ?><li><?=h((string)$p)?> <span class="meta">— <?=h($why)?></span></li><?php endforeach; ?></ul>
  </details>
  <?php endif; ?>
<?php else: $l = upload_limits(); ?>
  <form method="post" enctype="multipart/form-data" class="card">
    <h2>Scegli i file</h2>
    <p>Uno ZIP, oppure uno o più file Markdown o di testo. Prima di scrivere qualcosa ti mostro che cosa ho trovato.</p>
    <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
    <input type="file" name="files[]" multiple required accept=".zip,.md,.markdown,.txt" aria-label="File da importare" data-max="<?=max(1, (int)ini_get('max_file_uploads'))?>">
    <p class="meta">Al massimo <?=(int)ini_get('max_file_uploads')?> file e <?=h(fmt_bytes($l['post']))?> per volta, <?=h((string)ini_get('upload_max_filesize'))?>B per file. Una cartella intera va in uno ZIP.</p>
    <button class="btn go" type="submit">Mostra l'anteprima</button>
  </form>
  <div class="card">
    <h2>Che cosa so leggere</h2>
    <ul>
      <li><b>Obsidian</b>: comprimi la cartella del vault. I <code>[[collegamenti]]</code> fra note diventano collegamenti fra voci, le immagini e i file citati diventano allegati, i tag restano.</li>
      <li><b>Markdown di altre app</b>: titolo, data, tag, umore e luogo si leggono dai metadati in testa al file.</li>
      <li><b>Lo ZIP di <a href="export.php">Esporta</a></b>: le voci tornano com'erano, con note e allegati.</li>
    </ul>
    <p class="meta">La data viene dai metadati, poi dal nome del file (<code>2026-05-01 Gita.md</code>), infine dalla data del file. Ripetere la stessa importazione non crea doppioni.</p>
    <p class="meta">Per un archivio più grande, dal server: <code>sudo -u www-data php bin/snippet_import.php percorso</code>. Senza <code>--yes</code> mostra solo l'anteprima.</p>
  </div>
<?php endif;
page_end();
