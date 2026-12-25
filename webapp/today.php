<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';
require __DIR__ . '/lib_nlp.php';
require __DIR__ . '/lib_files.php';
require __DIR__ . '/nav.php';
require __DIR__ . '/lib_view.php';
require __DIR__ . '/lib_prompts.php';
require_login();

/**
 * Oggi: la pagina iniziale. Scrittura rapida, quello che hai gia' scritto
 * oggi, ricordi dello stesso giorno, voci fissate, temi in movimento.
 */

$flash = flash_take();
$db = db_ro();
$today = local_ymd(gmdate('Y-m-d H:i:s'));

$written = entries_between($db, $today, $today, 'DESC');
$memories = array_slice(array_reverse(memories($db)), 0, 3);   // dal piu' lontano
$pinned = [];
$r = $db->query('SELECT * FROM entries WHERE pinned = 1 AND archived = 0 ORDER BY created_at DESC LIMIT 4');
while ($r && ($x = $r->fetchArray(SQLITE3_ASSOC))) $pinned[] = $x;
$more_pinned = count($pinned) > 3;
$pinned = array_slice($pinned, 0, 3);
$themes = themes_moving($db);
$question = question_enabled($db) ? question_today(db_rw()) : '';
$answered = null; $before = [];
foreach ($question !== '' ? question_answers($db, $question, 4) : [] as $x) {
  if (local_ymd((string)$x['created_at']) === $today) $answered ??= $x; else $before[] = $x;
}
$before = array_slice($before, 0, 2);
$total = (int)$db->querySingle('SELECT COUNT(*) FROM entries');

$shown = array_merge($written, $pinned, ...array_map(static fn($m) => array_slice($m['items'], 0, 2), $memories));
$extra = entries_extra($db, $shown);

/** Voce in breve: il giorno esatto sta nel titolo della sezione o qui sotto. */
function today_entry(array $x, array $extra, bool $date): void {
  [$text, $cut] = body_excerpt(body_no_tags((string)$x['body']), 360);
  ?>
  <article class="voce">
    <h3><a href="<?=h(entry_url($x))?>"><?=h(entry_title($x))?></a></h3>
    <?php if (trim((string)$x['title']) !== '' || $cut || str_contains(trim(body_no_tags((string)$x['body'])), "\n")): ?><div class="entry-body"><?=entry_render_body($text)?></div><?php endif; ?>
    <?php render_media($x, $extra['files'][(int)$x['id']] ?? [], 2); ?>
    <p class="meta sotto"><span><?=h($date ? day_long(local_ymd((string)$x['created_at'])) : substr(fmt_dt((string)$x['created_at']), 11, 5))?></span>
      <?=meta_badges($x)?>
      <?php foreach ($extra['tags'][(int)$x['id']] ?? [] as $t): if ((int)$t['auto'] === 1) continue; ?>
        <a class="t" href="tags.php?tag=<?=h(rawurlencode((string)$t['name']))?>">#<?=h((string)$t['name'])?></a>
      <?php endforeach; ?></p>
  </article>
  <?php
}

page_start('Oggi', 'today', ['sub' => day_long($today), 'margin' => true]);
?>
<?php notice($flash); ?>
<div class="oggi">
  <section aria-label="Scrittura rapida">
    <div class="lato"><?=icon('scrivi', 2)?></div>
    <div id="draftBox" hidden></div>
    <div id="queueBox" hidden></div>
    <form method="post" action="compose.php" class="rapida" id="composeForm" enctype="multipart/form-data" data-draft="compose">
      <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
      <input type="hidden" name="client_id" value="<?=bin2hex(random_bytes(12))?>">
      <textarea name="body" aria-label="Scrivi una voce" placeholder="A cosa stai pensando?"></textarea>
      <?php mood_field(); ?>
      <div class="azioni">
        <?php attach_controls(); ?>
        <a href="compose.php">Titolo, tag, luogo e modelli</a>
        <span class="meta" id="draftState" role="status"></span>
        <button class="btn go" type="submit">Salva</button>
      </div>
    </form>
  </section>

  <?php if ($question !== ''): ?>
  <section aria-labelledby="s-domanda">
    <div class="lato"><?=icon('domanda', 2)?></div>
    <h2 id="s-domanda">La domanda di oggi</h2>
    <p class="domanda"><?=h($question)?></p>
    <?php if ($answered): ?>
      <p class="meta">Hai già risposto: <a href="<?=h(entry_url($answered))?>">rileggi la risposta</a>.</p>
    <?php else: ?>
      <form method="post" action="templates.php" class="btns">
        <input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="question_other">
        <a class="btn" href="compose.php?domanda">Rispondi</a>
        <button class="btn" type="submit">Un'altra domanda</button>
      </form>
    <?php endif; ?>
    <?php if ($before): ?>
      <p class="meta" style="margin-top:16px">Che cosa avevi risposto</p>
      <?php foreach ($before as $x): ?><p class="risposta"><?=h(first_line((string)$x['body'], 240))?> <a class="meta" href="<?=h(entry_url($x))?>"><?=h(day_long(local_ymd((string)$x['created_at'])))?></a></p><?php endforeach; ?>
    <?php endif; ?>
  </section>
  <?php endif; ?>

  <?php if ($written): ?>
  <section aria-labelledby="s-oggi">
    <div class="lato"><?=icon('oggi', 2)?></div>
    <h2 id="s-oggi">Oggi hai scritto</h2>
    <?php foreach (array_slice($written, 0, 5) as $x) today_entry($x, $extra, false); ?>
    <?php if (count($written) > 5): ?><p class="altre"><a href="diary.php?range=day&amp;day=<?=$today?>">Tutte le <?=count($written)?> voci di oggi</a></p><?php endif; ?>
  </section>
  <?php endif; ?>

  <?php foreach ($memories as $m): ?>
  <section aria-label="<?=h(ucfirst($m['label']))?>">
    <div class="lato"><?=icon('ricordo', 2)?></div>
    <h2><?=h(ucfirst($m['label']))?></h2>
    <?php foreach (array_slice($m['items'], 0, 2) as $x) today_entry($x, $extra, true); ?>
    <?php if (count($m['items']) > 2): ?><p class="altre"><a href="diary.php?range=day&amp;day=<?=h($m['day'])?>">Tutte le <?=count($m['items'])?> voci di quel giorno</a></p><?php endif; ?>
  </section>
  <?php endforeach; ?>

  <?php if ($pinned): ?>
  <section aria-labelledby="s-fissate">
    <div class="lato"><?=icon('spillo', 2)?></div>
    <h2 id="s-fissate"><?= count($pinned) === 1 ? 'Fissata' : 'Fissate' ?></h2>
    <?php foreach ($pinned as $x) today_entry($x, $extra, true); ?>
    <?php if ($more_pinned): ?><p class="altre"><a href="diary.php?pinned=1">Tutte le voci fissate</a></p><?php endif; ?>
  </section>
  <?php endif; ?>

  <?php if ($themes): ?>
  <section aria-labelledby="s-temi">
    <div class="lato"><?=icon('temi', 2)?></div>
    <h2 id="s-temi">Temi in movimento</h2>
    <?php foreach ($themes as $t): $n = (int)$t['now']; $b = (int)$t['before']; ?>
      <div class="tema-mosso">
        <h3><a href="themes.php?id=<?=(int)$t['id']?>"><?=h((string)$t['label'])?></a></h3>
        <p class="meta"><?= $n === 1 ? '1 voce' : "$n voci" ?> negli ultimi 30 giorni, <?= $b === 0 ? 'nessuna' : $b ?> nei 30 precedenti.
          Ultima: <a href="<?=h(entry_url($t['entry']))?>"><?=h(entry_title($t['entry'], 60))?></a></p>
      </div>
    <?php endforeach; ?>
  </section>
  <?php endif; ?>

  <?php if ($total === 0): ?>
  <section aria-label="Per cominciare">
    <div class="lato"><?=icon('diario', 2)?></div>
    <p>Il diario è vuoto. Scrivi qui sopra la prima voce: ricordi, temi e voci fissate compariranno in questa pagina.</p>
  </section>
  <?php elseif (!$written && !$memories && !$pinned && !$themes): ?>
  <section aria-label="Nessun ricordo">
    <div class="lato"><?=icon('diario', 2)?></div>
    <p>Nessun ricordo per oggi. <a href="diary.php">Apri il diario</a> per rileggere le ultime voci.</p>
  </section>
  <?php endif; ?>
</div>
<?php page_end(); ?>
