<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';
require __DIR__ . '/lib_nlp.php';
require __DIR__ . '/lib_files.php';
require __DIR__ . '/nav.php';
require __DIR__ . '/lib_view.php';
require_login();

$site = (string)(cfg()['site_name'] ?? 'snippet');

/* -------- risoluzione voce -------- */
$ref = trim((string)($_GET['e'] ?? ''));
if ($ref === '') { http_response_code(400); die('Parametro e mancante.'); }

$db = db_ro();
$eid = entry_resolve_ref($db, $ref);
if ($eid === null) { not_found('Voce non trovata'); }

/* -------- azioni POST (pin / archivia / elimina) -------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $ajax = ($_POST['ajax'] ?? '') === '1' || upload_overflow();
  $json = static function (array $x, int $code = 200): never {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($x, JSON_UNESCAPED_UNICODE);
    exit;
  };
  if (upload_overflow()) $json(['ok' => false, 'error' => 'insieme sono troppo grandi, il massimo per invio è ' . fmt_bytes(upload_limits()['post'])], 413);
  if (!csrf_check()) {
    if ($ajax) $json(['ok' => false, 'csrf' => csrf_token(), 'error' => 'Pagina scaduta.'], 403);
    http_response_code(403); die('CSRF non valido');
  }
  $action = (string)($_POST['action'] ?? '');
  $dbw = db_rw();
  if ($action === 'pin' || $action === 'unpin') {
    $dbw->exec('UPDATE entries SET pinned=' . ($action === 'pin' ? 1 : 0) . ' WHERE id=' . $eid);
    flash_set('ok', $action === 'pin' ? 'Voce fissata.' : 'Voce non piu\' fissata.');
    header('Location: ' . entry_url($ref)); exit;
  }
  if ($action === 'archive' || $action === 'unarchive') {
    $dbw->exec('UPDATE entries SET archived=' . ($action === 'archive' ? 1 : 0) . ' WHERE id=' . $eid);
    flash_set('ok', $action === 'archive' ? 'Voce archiviata.' : 'Voce ripristinata.');
    header('Location: ' . entry_url($ref)); exit;
  }
  if ($action === 'tag_add') {
    $name = nlp_tag_normalize((string)($_POST['name'] ?? ''));
    if ($name !== '') {
      $raw = (string)$dbw->querySingle('SELECT raw FROM entries WHERE id=' . $eid);
      entry_update($dbw, $eid, nlp_merge_tags_into_raw($raw, [$name]), current_user(), ['reason' => 'tag']);
      flash_set('ok', 'Tag «' . $name . '» aggiunto.');
    }
    header('Location: ' . entry_url($ref)); exit;
  }
  if ($action === 'meta') {
    try {
      $raw = (string)$dbw->querySingle('SELECT raw FROM entries WHERE id=' . $eid);
      $new = raw_put_meta($dbw, $raw, ['mood' => (string)($_POST['mood'] ?? ''), 'place' => (string)($_POST['place'] ?? '')]);
      if (trim($new) === '') throw new RuntimeException('Questa voce contiene solo umore e luogo: per toglierli entrambi, eliminala.');
      if ($new !== $raw) entry_update($dbw, $eid, $new, current_user(), ['reason' => 'umore e luogo']);
      flash_set('ok', 'Umore e luogo aggiornati.');
    } catch (Throwable $ex) { flash_set('err', $ex->getMessage()); }
    header('Location: ' . entry_url($ref)); exit;
  }
  if ($action === 'person_add' || $action === 'person_ignore') {
    $name = trim((string)($_POST['name'] ?? ''));
    if ($name !== '') {
      if ($action === 'person_add') {
        person_add($dbw, $name);
        persons_reindex($dbw);
        graph_rebuild($dbw);
        flash_set('ok', '«' . $name . '» aggiunto alle persone: riconosciuto in tutto il diario.');
      } else {
        person_ignore($dbw, $name);
        flash_set('ok', '«' . $name . '» non verra\' piu\' proposto.');
      }
    }
    header('Location: ' . entry_url($ref)); exit;
  }
  if ($action === 'delete') {
    $res = entry_delete($dbw, $eid, current_user());
    flash_set('ok', "«{$res['label']}» è nel cestino: puoi ripristinarla entro {$res['days']} giorni.");
    header('Location: trash.php'); exit;
  }
  if ($action === 'attach') {
    try {
      $files = uploads_collect();
      if (!$files) throw new RuntimeException('Nessun allegato scelto.');
      // lo stesso invio arrivato due volte (risposta persa per strada) non raddoppia
      $have = [];
      $r = $dbw->query('SELECT path, bytes FROM attachments WHERE entry_id=' . $eid);
      while ($x = $r->fetchArray(SQLITE3_ASSOC)) $have[(int)$x['bytes']][] = (string)$x['path'];
      $files = array_values(array_filter($files, static function ($f) use ($have) {
        foreach ($have[$f['size']] ?? [] as $p) {
          $full = attachment_path($p);
          if ($full !== null && hash_file('sha256', $full) === hash_file('sha256', $f['tmp'])) return false;
        }
        return true;
      }));
      db_tx($dbw, static fn() => files_store($dbw, $eid, $files));
      flash_set('ok', count($files) === 1 ? 'Allegato aggiunto.' : count($files) . ' allegati aggiunti.');
      if ($ajax) $json(['ok' => true]);
    } catch (Throwable $ex) {
      files_undo();
      if ($ajax) $json(['ok' => false, 'error' => $ex->getMessage()], 422);
      flash_set('err', $ex->getMessage());
    }
    header('Location: ' . entry_url($ref)); exit;
  }
  if ($action === 'detach') {
    $name = attachment_delete($dbw, $eid, (int)($_POST['id'] ?? 0));
    flash_set($name !== null ? 'ok' : 'err', $name !== null ? "Allegato «{$name}» eliminato." : 'Allegato non trovato.');
    header('Location: ' . entry_url($ref)); exit;
  }
  if ($action === 'transcribe') {
    // chiesto da questa pagina; prosegue anche se nel frattempo la si chiude
    ignore_user_abort(true);
    set_time_limit(0);
    $user = current_user();
    session_write_close();
    $n = ['done' => 0, 'error' => 0, 'busy' => 0, 'retry' => 0];
    foreach (transcribe_waiting($dbw, $eid) as $id) $n[attachment_transcribe($dbw, $id, $user)]++;
    $json(['ok' => true] + $n);
  }
  if ($action === 'links_fetch') {
    // chiesto da questa pagina dopo il caricamento: il salvataggio non aspetta la rete
    session_write_close();
    $res = links_fetch_pending($dbw, $eid, 3);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => true, 'fetched' => $res['ok'], 'failed' => $res['error']]);
    exit;
  }
  http_response_code(400); die('Azione non valida.');
}

/* -------- caricamento -------- */
$e = $db->querySingle('SELECT * FROM entries WHERE id=' . $eid, true);
if (!$e) { not_found('Voce non trovata'); }

$flash = flash_take();

$keywords = [];
$rs = $db->query('SELECT term, freq FROM entry_keywords WHERE entry_id=' . $eid . ' ORDER BY rank ASC');
while ($rs && ($r = $rs->fetchArray(SQLITE3_ASSOC))) $keywords[] = $r;

$tags_manual = $tags_auto = [];
$rs = $db->query(
  'SELECT t.name, et.auto FROM entry_tags et JOIN tags t ON t.id = et.tag_id
   WHERE et.entry_id=' . $eid . ' ORDER BY et.auto ASC, t.name ASC'
);
while ($rs && ($r = $rs->fetchArray(SQLITE3_ASSOC))) {
  if ((int)$r['auto'] === 1) $tags_auto[] = (string)$r['name'];
  else $tags_manual[] = (string)$r['name'];
}

/* correlati: archi in entrambe le direzioni, deduplicati sull'altra voce */
$related = []; // other_id => ['kind'=>, 'score'=>, row...]
$st = $db->prepare("
  SELECT CASE WHEN l.src_id = :id THEN l.dst_id ELSE l.src_id END AS other,
         l.kind, l.score
  FROM links l
  WHERE (l.src_id = :id OR l.dst_id = :id) AND l.kind NOT IN ('manual', 'temporal')
");
$st->bindValue(':id', $eid, SQLITE3_INTEGER);
$r = $st->execute();
while ($row = $r->fetchArray(SQLITE3_ASSOC)) {
  $o = (int)$row['other'];
  if (!isset($related[$o]) || $row['score'] > $related[$o]['score']) {
    $related[$o] = ['kind' => (string)$row['kind'], 'score' => (float)$row['score']];
  }
}

/* backlink manuali: chi menziona questa voce / chi e' menzionato da questa */
$mentions_out = $mentions_in = [];
$st = $db->prepare("SELECT dst_id FROM links WHERE src_id = :id AND kind = 'manual'");
$st->bindValue(':id', $eid, SQLITE3_INTEGER);
$r = $st->execute();
while ($row = $r->fetchArray(SQLITE3_ASSOC)) $mentions_out[] = (int)$row['dst_id'];
$st = $db->prepare("SELECT src_id FROM links WHERE dst_id = :id AND kind = 'manual'");
$st->bindValue(':id', $eid, SQLITE3_INTEGER);
$r = $st->execute();
while ($row = $r->fetchArray(SQLITE3_ASSOC)) $mentions_in[] = (int)$row['src_id'];

/* riepilogo (titolo/slug/data) per un insieme di id */
function entries_brief(SQLite3 $db, array $ids): array {
  $ids = array_values(array_unique(array_map('intval', $ids)));
  if (!$ids) return [];
  $in = implode(',', array_fill(0, count($ids), '?'));
  $st = $db->prepare("SELECT id, slug, title, body, created_at FROM entries WHERE id IN ($in)");
  $i = 1;
  foreach ($ids as $x) $st->bindValue($i++, $x, SQLITE3_INTEGER);
  $out = [];
  $r = $st->execute();
  while ($row = $r->fetchArray(SQLITE3_ASSOC)) $out[(int)$row['id']] = $row;
  return $out;
}
/* persone, tema, voci vicine per significato, suggerimenti */
$persons = [];
$rs = $db->query('SELECT p.id, p.name, ep.mentions FROM entry_persons ep JOIN persons p ON p.id = ep.person_id
                  WHERE ep.entry_id=' . $eid . ' ORDER BY ep.mentions DESC, p.name');
while ($rs && ($r = $rs->fetchArray(SQLITE3_ASSOC))) $persons[] = $r;
$theme = $e['cluster'] !== null
  ? $db->querySingle('SELECT id, label, size FROM clusters WHERE id=' . (int)$e['cluster'], true) : null;
$skipn = $related + array_fill_keys(array_merge($mentions_out, $mentions_in), true);
$neighbors = entry_semantic_neighbors($db, $eid, 5, $skipn);
$suggest = nlp_suggest_tags($db, $eid, 6);
$candidates = nlp_person_candidates($db, (string)$e['title'] . "\n" . (string)$e['body'], nlp_persons($db), 4);

$brief = entries_brief($db, array_merge(array_keys($related), $mentions_out, $mentions_in, array_keys($neighbors)));

$links = links_for_entry($db, $eid);
$links_pending = (cfg()['link_fetch'] ?? true) !== false
  && in_array('pending', array_column($links, 'status'), true);
$versions = (int)$db->querySingle('SELECT COUNT(*) FROM entry_revisions WHERE entry_id=' . $eid);
$attachments = [];
$rs = $db->query('SELECT id, kind, orig_name, mime, bytes, transcript, transcript_status FROM attachments WHERE entry_id=' . $eid . ' ORDER BY id ASC');
while ($rs && ($r = $rs->fetchArray(SQLITE3_ASSOC))) $attachments[] = $r;

// i vocali di Telegram li trascrive il bot, che risponde in chat
$transcribe = ml_enabled() && transcribe_waiting($db, $eid) !== [];

$notes = [];
$rs = $db->query('SELECT id, note, author, created_at, updated_at FROM notes WHERE entry_id=' . $eid . ' ORDER BY created_at DESC');
while ($rs && ($r = $rs->fetchArray(SQLITE3_ASSOC))) $notes[] = $r;

$disp_title = (string)($e['title'] ?: first_line((string)$e['body'], 90) ?: ('Voce ' . $eid));

function brief_label(?array $b): string {
  if (!$b) return '(voce assente)';
  $t = (string)($b['title'] ?: first_line((string)$b['body'], 70));
  return $t !== '' ? $t : ('voce ' . (string)$b['id']);
}
?>
<?php page_start($disp_title, 'diary'); ?>
<div class="grid">
  <div>
    <div class="card">
      <div class="row" style="justify-content:space-between">
        <span class="meta"><?=h(day_long(local_ymd((string)$e['created_at'])))?>, <?=h(substr(fmt_dt((string)$e['created_at']), 11, 5))?></span>
        <span class="meta"><?=h((string)$e['slug'])?></span>
      </div>
      <div class="meta" style="margin-top:6px">
        <?= ['web' => 'scritta dal web', 'telegram' => 'da Telegram', 'import' => 'importata'][(string)$e['source']] ?? h((string)$e['source']) ?>
        <?php if (!empty($e['updated_at'])): ?> · modificata <?=h(fmt_dt((string)$e['updated_at']))?><?php endif; ?>
        <?php if (!empty($e['lang'])): ?> · <?=h((string)$e['lang'])?><?php endif; ?>
        · <?= (int)$e['word_count'] ?> parole
        <?php if ((int)$e['pinned'] === 1): ?> · <?=icon('spillo')?> fissata<?php endif; ?>
        <?php if ((int)$e['archived'] === 1): ?> · <?=icon('archivio')?> archiviata<?php endif; ?>
      </div>

      <?php if ($e['mood'] !== null || (string)$e['place'] !== ''): ?>
        <p class="meta sotto" style="margin:6px 0 0"><?=meta_badges($e)?></p>
      <?php endif; ?>

      <?php if ($flash): ?>
        <div class="meta" style="margin-top:8px"><b><?= $flash[0] === 'ok' ? 'OK:' : 'Errore:' ?></b> <?=h((string)$flash[1])?></div>
      <?php endif; ?>

      <div style="height:20px"></div>
      <div class="entry-body lungo"><?= entry_render_body((string)$e['body']) ?></div>
      <?php render_media($e, $attachments); ?>
      <?php if (in_array('pending', array_column($attachments, 'transcript_status'), true)): ?>
        <p class="meta" role="status" data-stato="pending" style="margin-top:8px">Trascrizione in corso: il testo comparirà qui.</p>
      <?php endif; ?>

      <hr>
      <div class="btns">
        <a class="btn" href="edit.php?e=<?=rawurlencode((string)$e['slug'])?>">Modifica</a>
        <?php if ($versions): ?><a class="btn" href="history.php?e=<?=rawurlencode((string)$e['slug'])?>">Cronologia (<?=$versions?>)</a><?php endif; ?>
        <form method="post" style="display:inline">
          <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
          <input type="hidden" name="action" value="<?= (int)$e['pinned'] === 1 ? 'unpin' : 'pin' ?>">
          <button class="btn" type="submit"><?= (int)$e['pinned'] === 1 ? 'Non fissare più' : 'Fissa' ?></button>
        </form>
        <form method="post" style="display:inline">
          <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
          <input type="hidden" name="action" value="<?= (int)$e['archived'] === 1 ? 'unarchive' : 'archive' ?>">
          <button class="btn" type="submit"><?= (int)$e['archived'] === 1 ? 'Ripristina' : 'Archivia' ?></button>
        </form>
        <form method="post" style="display:inline" onsubmit="return confirm('Spostare questa voce nel cestino? Potrai ripristinarla entro <?=trash_days()?> giorni.')">
          <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
          <input type="hidden" name="action" value="delete">
          <button class="btn" type="submit">Elimina</button>
        </form>
      </div>
    </div>

    <details class="card">
      <summary><?=icon('luogo')?> <?= $e['mood'] !== null || (string)$e['place'] !== '' ? 'Cambia umore e luogo' : 'Aggiungi umore e luogo' ?></summary>
      <form method="post" class="intorno row" style="margin-top:12px">
        <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
        <input type="hidden" name="action" value="meta">
        <?php mood_field((int)$e['mood']);
          place_field($db, (string)$e['place'] === '' ? '' : ($e['lat'] !== null && !preg_match('/^-?\d+\.\d+, /', (string)$e['place'])
            ? place_text(['name' => (string)$e['place'], 'lat' => (float)$e['lat'], 'lon' => (float)$e['lon']]) : (string)$e['place'])); ?>
        <button class="btn" type="submit">Salva</button>
      </form>
    </details>

    <div class="card">
      <h2>Note (<?=count($notes)?>)</h2>
      <form id="noteForm" data-draft="note:<?=h((string)$e['slug'])?>" style="margin-top:8px">
        <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
        <input type="hidden" name="action" value="add">
        <input type="hidden" name="entry_id" value="<?=$eid?>">
        <textarea name="note" aria-label="Nota su questa voce" placeholder="Nota su questa voce…" required></textarea>
        <button class="btn" type="submit">Aggiungi nota</button>
        <span id="noteMsg" class="meta" role="status"></span>
      </form>

      <?php foreach ($notes as $n): ?>
        <div class="card" style="margin-top:10px">
          <div class="meta"><b><?=h((string)$n['author'])?></b> · <?=h(fmt_dt((string)$n['created_at']))?>
            <?php if (!empty($n['updated_at'])): ?> · agg. <?=h(fmt_dt((string)$n['updated_at']))?><?php endif; ?></div>
          <div style="margin-top:6px"><?= nl2br(h((string)$n['note'])) ?></div>
          <div style="margin-top:6px">
            <button class="btn" type="button" onclick="delNote(<?= (int)$n['id'] ?>)">Elimina</button>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  </div>

  <div>
    <div class="card">
      <h2>Parole chiave</h2>
      <?php if (!$keywords): ?>
        <div class="meta" style="margin-top:6px">Nessuna (testo troppo breve).</div>
      <?php else: ?>
        <div class="row" style="margin-top:8px">
          <?php foreach ($keywords as $k): ?>
            <a class="badge" href="search.php?q=<?=urlencode((string)$k['term'])?>"><?=h((string)$k['term'])?> <span class="meta">(<?= (int)$k['freq'] ?>)</span></a>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>

      <hr>
      <h2>Tag</h2>
      <?php if (!$tags_manual && !$tags_auto): ?>
        <div class="meta" style="margin-top:6px">Nessun tag.</div>
      <?php else: ?>
        <div class="row" style="margin-top:8px">
          <?php foreach ($tags_manual as $t): ?>
            <a class="badge red-stamp" href="tags.php?tag=<?=urlencode($t)?>"><?=h($t)?></a>
          <?php endforeach; ?>
          <?php foreach ($tags_auto as $t): ?>
            <a class="badge" href="tags.php?tag=<?=urlencode($t)?>" title="tag automatico"><?=h($t)?> <span class="meta">·auto</span></a>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>

      <?php if ($suggest): ?>
        <div class="meta" style="margin-top:10px">Tag che usi altrove e che si adattano a questa voce:</div>
        <div class="row" style="margin-top:6px">
          <?php foreach ($suggest as $t): ?>
            <form method="post" style="display:inline">
              <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
              <input type="hidden" name="action" value="tag_add">
              <input type="hidden" name="name" value="<?=h($t)?>">
              <button class="badge" type="submit" title="aggiungi il tag">+ <?=h($t)?></button>
            </form>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>

    <?php if ($persons || $candidates || $theme): ?>
    <div class="card">
      <?php if ($theme): ?>
        <h2>Tema</h2>
        <div style="margin-top:6px"><a class="badge red-stamp" href="themes.php?id=<?= (int)$theme['id'] ?>"><?=h((string)$theme['label'])?></a>
          <span class="meta"><?= (int)$theme['size'] ?> voci</span></div>
        <?php if ($persons || $candidates): ?><hr><?php endif; ?>
      <?php endif; ?>
      <?php if ($persons): ?>
        <h2>Persone</h2>
        <div class="row" style="margin-top:8px">
          <?php foreach ($persons as $p): ?>
            <a class="badge red-stamp" href="people.php?id=<?= (int)$p['id'] ?>"><?=icon('persone')?> <?=h((string)$p['name'])?></a>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
      <?php if ($candidates): ?>
        <div class="meta" style="margin-top:10px">Nomi propri non ancora riconosciuti — sono persone?</div>
        <?php foreach ($candidates as $c): ?>
          <div class="row" style="margin-top:6px; gap:6px">
            <span class="small"><?=h($c)?></span>
            <form method="post" style="display:inline">
              <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
              <input type="hidden" name="action" value="person_add">
              <input type="hidden" name="name" value="<?=h($c)?>">
              <button class="badge" type="submit">Sì</button>
            </form>
            <form method="post" style="display:inline">
              <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
              <input type="hidden" name="action" value="person_ignore">
              <input type="hidden" name="name" value="<?=h($c)?>">
              <button class="badge" type="submit">No</button>
            </form>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>
    <?php endif; ?>

    <div class="card">
      <h2>Correlati</h2>
      <?php if (!$related): ?>
        <div class="meta" style="margin-top:6px">Nessuna correlazione automatica.</div>
      <?php else: ?>
        <?php
          uasort($related, static fn($a, $b) => $b['score'] <=> $a['score']);
        ?>
        <ul class="small" style="margin-top:8px">
          <?php foreach ($related as $oid => $meta): $b = $brief[$oid] ?? null; ?>
            <li>
              <a href="entry.php?e=<?=rawurlencode((string)($b['slug'] ?? $oid))?>"><?=h(brief_label($b))?></a>
              <span class="badge" title="affinità complessiva, componente prevalente"><?=h(link_kind_label($meta['kind']))?> · <?= (int)round($meta['score'] * 100) ?>%</span>
              <?php if ($b): ?><div class="meta"><?=h(fmt_dt((string)$b['created_at']))?></div><?php endif; ?>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
      <?php if ($neighbors): ?>
        <div class="meta" style="margin-top:10px">Vicine per significato:</div>
        <ul class="small">
          <?php foreach ($neighbors as $oid => $cos): $b = $brief[$oid] ?? null; ?>
            <li><a href="entry.php?e=<?=rawurlencode((string)($b['slug'] ?? $oid))?>"><?=h(brief_label($b))?></a>
              <span class="meta"><?=h(fmt_dt((string)($b['created_at'] ?? ''), false))?></span></li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </div>

    <?php if ($mentions_out || $mentions_in): ?>
    <div class="card">
      <h2>Collegamenti espliciti</h2>
      <?php if ($mentions_out): ?>
        <div class="meta" style="margin-top:8px">Questa voce menziona:</div>
        <ul class="small">
          <?php foreach ($mentions_out as $oid): $b = $brief[$oid] ?? null; ?>
            <li><a href="entry.php?e=<?=rawurlencode((string)($b['slug'] ?? $oid))?>"><?=h(brief_label($b))?></a></li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
      <?php if ($mentions_in): ?>
        <div class="meta" style="margin-top:8px">Menzionata in:</div>
        <ul class="small">
          <?php foreach ($mentions_in as $oid): $b = $brief[$oid] ?? null; ?>
            <li><a href="entry.php?e=<?=rawurlencode((string)($b['slug'] ?? $oid))?>"><?=h(brief_label($b))?></a></li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if ($links): ?>
    <div class="card">
      <h2>Fonti citate</h2>
      <?php foreach ($links as $l): ?>
        <div style="margin-top:10px">
          <a href="<?=h((string)$l['url'])?>" target="_blank" rel="noopener noreferrer nofollow"><b><?=h((string)($l['title'] ?: $l['url']))?></b></a>
          <div class="meta"><?=h((string)($l['site'] ?: parse_url((string)$l['url'], PHP_URL_HOST)))?>
            <?php if ($l['status'] === 'ok' && $l['fetched_at']): ?> · salvata il <?=h(fmt_dt((string)$l['fetched_at'], false))?><?php endif; ?>
            <?php if ($l['status'] === 'pending'): ?> · anteprima in arrivo<?php endif; ?>
            <?php if ($l['status'] === 'error'): ?> · non raggiungibile<?php endif; ?></div>
          <?php if (!empty($l['description'])): ?><div class="small" style="margin-top:4px"><?=h((string)$l['description'])?></div><?php endif; ?>
          <?php if (!empty($l['excerpt'])): ?>
            <details style="margin-top:4px"><summary class="meta">testo salvato (resta anche se la pagina sparisce)</summary>
              <div class="small text-scroll" style="margin-top:6px"><?=nl2br(h((string)$l['excerpt']))?></div></details>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <div class="card">
      <h2>Allegati</h2>
      <?php if ($attachments): ?>
      <ul class="small" style="margin-top:8px">
        <?php foreach ($attachments as $a): ?>
          <li>
            <a href="attachment.php?id=<?= (int)$a['id'] ?>"><?=h((string)($a['orig_name'] ?: $a['kind']))?></a>
            <span class="meta"><?=h(['photo' => 'foto', 'voice' => 'vocale', 'audio' => 'audio', 'video' => 'video'][(string)$a['kind']] ?? 'documento')?><?php if (!empty($a['bytes'])): ?> · <?=h(fmt_bytes((int)$a['bytes']))?><?php endif; ?><span data-stato="<?=h((string)$a['transcript_status'])?>"><?= ['pending' => ' · trascrizione in corso', 'done' => ' · trascritto', 'error' => ' · non trascritto'][(string)($a['transcript_status'] ?? '')] ?? '' ?></span></span>
            <form method="post" class="inline" onsubmit="return confirm('Eliminare per sempre questo allegato? Il testo della voce resta.')">
              <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
              <input type="hidden" name="action" value="detach">
              <input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
              <button class="btn togli" type="submit" aria-label="Elimina l'allegato <?=h((string)($a['orig_name'] ?: $a['kind']))?>">×</button>
            </form>
          </li>
        <?php endforeach; ?>
      </ul>
      <?php endif; ?>
      <form method="post" enctype="multipart/form-data" id="attachForm" data-key="attach:<?=$eid?>">
        <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
        <input type="hidden" name="action" value="attach">
        <?php attach_controls(); ?>
        <div class="azioni"><span class="meta" id="attachState" role="status"></span><button class="btn go" type="submit">Aggiungi alla voce</button></div>
      </form>
    </div>
  </div>
</div>

<script>
<?php if ($transcribe): ?>
(async () => {   // vocali appena caricati
  const fd = new FormData();
  fd.set('csrf', '<?=h(csrf_token())?>');
  fd.set('action', 'transcribe');
  try {
    const j = await (await fetch(location.href, { method: 'POST', body: fd })).json();
    const busy = document.querySelector('#noteForm textarea').value.trim() !== '' || document.querySelector('.allegati:not([hidden]), .registra')
      || [...document.querySelectorAll('audio')].some((a) => !a.paused);
    if (j.done + j.error > 0 && !busy) { location.reload(); return; }
    const say = j.done ? 'trascritto: ricarica la pagina per leggerlo' : j.error ? 'non trascritto' : j.retry ? 'trascrizione rimandata a stanotte' : '';
    if (say) document.querySelectorAll('[data-stato="pending"]').forEach((s) => { s.textContent = s.matches('p') ? say[0].toUpperCase() + say.slice(1) + '.' : ' · ' + say; });
  } catch (e) { /* ci pensa la manutenzione notturna */ }
})();
<?php endif; ?>
<?php if ($links_pending): ?>
(async () => {   // anteprime dei link appena citati
  const fd = new FormData();
  fd.set('csrf', '<?=h(csrf_token())?>');
  fd.set('action', 'links_fetch');
  try {
    const r = await fetch(location.href, { method: 'POST', body: fd });
    const j = await r.json();
    const busy = document.querySelector('#noteForm textarea').value.trim() !== '' || document.querySelector('audio')?.currentTime > 0;
    if (j.ok && j.fetched + j.failed > 0 && !busy) location.reload();
  } catch (e) { /* ci pensa la manutenzione notturna */ }
})();
<?php endif; ?>
const nf = document.getElementById('noteForm');
async function delNote(id) {
  if (!confirm('Eliminare la nota #' + id + '?')) return;
  const fd = new FormData();
  fd.set('csrf', nf.elements.csrf.value);   // pwa.js lo tiene aggiornato
  fd.set('action', 'delete');
  fd.set('id', String(id));
  const r = await fetch('notes.php', { method: 'POST', body: fd });
  const j = await r.json().catch(() => null);
  if (!j || !j.ok) { alert('Errore: ' + (j?.error || 'imprevisto')); return; }
  location.reload();
}
</script>
<?php page_end(); ?>
