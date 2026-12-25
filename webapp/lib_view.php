<?php
declare(strict_types=1);

/**
 * Come si mostrano le voci da leggere (today.php, diary.php), e i dati della
 * pagina Oggi. I ricordi li usa anche il bot (api/bot.php).
 */

const MESI = ['', 'gennaio', 'febbraio', 'marzo', 'aprile', 'maggio', 'giugno', 'luglio', 'agosto', 'settembre', 'ottobre', 'novembre', 'dicembre'];
const GIORNI = ['', 'lunedì', 'martedì', 'mercoledì', 'giovedì', 'venerdì', 'sabato', 'domenica'];

/** '2026-12-24' -> 'giovedì 24 dicembre 2026' */
function day_long(string $ymd, bool $year = true): string {
  $d = new DateTime($ymd, tzobj());
  return GIORNI[(int)$d->format('N')] . ' ' . $d->format('j') . ' ' . MESI[(int)$d->format('n')] . ($year ? ' ' . $d->format('Y') : '');
}

/** Giorni locali [da, a] -> estremi UTC, nel formato del database. */
function days_utc(string $from, string $to): array {
  $f = static fn(string $s) => (new DateTime($s, tzobj()))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
  return [$f($from . ' 00:00:00'), $f($to . ' 23:59:59')];
}

/** Righe di entries fra due giorni locali, senza le archiviate. */
function entries_between(SQLite3 $db, string $from, string $to, string $order = 'ASC'): array {
  [$a, $b] = days_utc($from, $to);
  $st = $db->prepare('SELECT * FROM entries WHERE archived = 0 AND created_at BETWEEN :a AND :b ORDER BY created_at ' . ($order === 'DESC' ? 'DESC' : 'ASC'));
  $st->bindValue(':a', $a, SQLITE3_TEXT);
  $st->bindValue(':b', $b, SQLITE3_TEXT);
  $out = [];
  $r = $st->execute();
  while ($x = $r->fetchArray(SQLITE3_ASSOC)) $out[] = $x;
  return $out;
}

/** Che cosa scrivevi una settimana, un mese, un anno fa. */
function memories(SQLite3 $db, ?DateTime $today = null): array {
  $today ??= new DateTime('now', tzobj());
  $periods = ['una settimana fa' => '-7 days', 'un mese fa' => '-1 month', 'tre mesi fa' => '-3 months',
              'sei mesi fa' => '-6 months', 'un anno fa' => '-1 year'];
  for ($y = 2; $y <= 10; $y++) $periods["$y anni fa"] = "-$y years";
  $out = [];
  foreach ($periods as $label => $mod) {
    $d = (clone $today)->modify($mod)->format('Y-m-d');
    $items = entries_between($db, $d, $d);
    if ($items) $out[] = ['label' => $label, 'day' => $d, 'items' => $items];
  }
  return $out;
}

/**
 * Temi in movimento: quelli con voci negli ultimi 30 giorni, con il confronto
 * sui 30 precedenti e la voce piu' recente.
 */
function themes_moving(SQLite3 $db, int $max = 4): array {
  $a = gmdate('Y-m-d H:i:s', time() - 30 * 86400);
  $b = gmdate('Y-m-d H:i:s', time() - 60 * 86400);
  $r = $db->query("SELECT c.id, c.label, c.size, SUM(e.created_at >= '$a') now, SUM(e.created_at < '$a') before, MAX(e.created_at) last
                   FROM clusters c JOIN entries e ON e.cluster = c.id
                   WHERE e.archived = 0 AND e.created_at >= '$b'
                   GROUP BY c.id HAVING now > 0 ORDER BY now DESC, last DESC LIMIT " . $max);
  $out = [];
  while ($r && ($x = $r->fetchArray(SQLITE3_ASSOC))) {
    $x['entry'] = $db->querySingle('SELECT id, slug, title, body, created_at FROM entries WHERE archived = 0 AND cluster = ' . (int)$x['id'] . ' ORDER BY created_at DESC LIMIT 1', true);
    $out[] = $x;
  }
  return $out;
}

/** Tag e allegati di piu' voci in due query: ['tags' => [id => ...], 'files' => [id => ...]]. */
function entries_extra(SQLite3 $db, array $rows): array {
  $x = ['tags' => [], 'files' => []];
  $in = implode(',', array_map(static fn($r) => (int)$r['id'], $rows));
  if ($in === '') return $x;
  $r = $db->query("SELECT et.entry_id, t.name, et.auto FROM entry_tags et JOIN tags t ON t.id = et.tag_id
                   WHERE et.entry_id IN ($in) ORDER BY et.auto, t.name");
  while ($r && ($t = $r->fetchArray(SQLITE3_ASSOC))) $x['tags'][(int)$t['entry_id']][] = $t;
  $r = $db->query("SELECT id, entry_id, kind, orig_name FROM attachments WHERE entry_id IN ($in) ORDER BY id");
  while ($r && ($f = $r->fetchArray(SQLITE3_ASSOC))) $x['files'][(int)$f['entry_id']][] = $f;
  return $x;
}

function entry_title(array $x, int $max = 90): string {
  return (string)($x['title'] ?? '') !== '' ? (string)$x['title'] : (first_line((string)$x['body'], $max) ?: 'Voce ' . (int)$x['id']);
}

/** Primi $max caratteri, tagliati a fine riga o a fine parola. Ritorna [testo, tagliato]. */
function body_excerpt(string $body, int $max): array {
  if (mb_strlen($body, 'UTF-8') <= $max * 1.25) return [$body, false];
  $s = mb_substr($body, 0, $max, 'UTF-8');
  $cut = max((int)strrpos($s, "\n"), 0);
  if ($cut < strlen($s) * 0.6) $cut = (int)strrpos($s, ' ') ?: strlen($s);
  return [rtrim(substr($s, 0, $cut)) . ' …', true];
}

/** Foto, audio e video di una voce, in linea. $max: foto mostrate al massimo. */
function render_media(array $x, array $files, int $max = 60): void {
  $photos = array_values(array_filter($files, static fn($f) => $f['kind'] === 'photo'));
  $name = h(entry_title($x, 50));
  if ($photos): ?>
    <div class="foto n<?=min(3, count($photos))?>">
      <?php foreach (array_slice($photos, 0, $max) as $i => $f): ?>
        <a href="attachment.php?id=<?=(int)$f['id']?>"><img src="attachment.php?id=<?=(int)$f['id']?>" alt="Foto <?=$i + 1?> di «<?=$name?>»" loading="lazy" decoding="async"></a>
      <?php endforeach; ?>
    </div>
    <?php if (count($photos) > $max): ?><p class="meta"><a href="<?=h(entry_url($x))?>">Altre <?=count($photos) - $max?> foto</a></p><?php endif; ?>
  <?php endif;
  foreach ($files as $f) if (in_array($f['kind'], ['voice', 'audio'], true)): ?>
    <audio controls preload="none" src="attachment.php?id=<?=(int)$f['id']?>" aria-label="Audio di «<?=$name?>»"></audio>
  <?php elseif ($f['kind'] === 'video'): ?>
    <video controls preload="metadata" playsinline src="attachment.php?id=<?=(int)$f['id']?>" aria-label="Video di «<?=$name?>»"></video>
  <?php endif;
}

/** Un estratto su una riga sola, senza i segni di formattazione (vedi entry_render_body). */
function plain_line(string $s): string {
  $s = preg_replace('/^\s*(?:[-*•]|\d{1,3}[.)]|>|#{1,4})\s+/mu', '', $s) ?? $s;
  // anche spaiati: un estratto puo' cominciare o finire a meta' di un grassetto
  $s = preg_replace('/\*\*|`|(?<![\p{L}\p{N}_*])[*_](?=\S)|(?<=\S)[*_](?![\p{L}\p{N}_*])/u', '', $s) ?? $s;
  return trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
}

/**
 * Testo senza le ultime righe fatte solo di #tag: gli stessi tag stanno gia'
 * sotto la voce. Un testo di soli tag resta com'e'.
 */
function body_no_tags(string $body): string {
  $s = rtrim(preg_replace('/(?:\R[ \t]*(?:#[\p{L}\p{N}][\p{L}\p{N}_\-]*[ \t]*)+)+\s*$/u', '', $body) ?? $body);
  return $s !== '' ? $s : $body;
}

/**
 * Una voce da leggere: titolo, testo, foto, audio, tag; nel margine l'ora.
 * $extra: entries_extra(). $o: 'max' caratteri mostrati, 'level' livello del
 * titolo, 'tag_url' funzione nome del tag -> indirizzo.
 */
function render_entry(array $x, array $extra, array $o = []): void {
  $url = entry_url($x);
  [$text, $cut] = body_excerpt(body_no_tags((string)$x['body']), (int)($o['max'] ?? 1200));
  $title = trim((string)($x['title'] ?? ''));
  $H = 'h' . (int)($o['level'] ?? 3);
  $files = $extra['files'][(int)$x['id']] ?? [];
  $others = count(array_filter($files, static fn($f) => !in_array($f['kind'], ['photo', 'voice', 'audio', 'video'], true)));
  $time = substr(fmt_dt((string)$x['created_at']), 11, 5);
  $tag_url = $o['tag_url'] ?? static fn(string $n) => 'tags.php?tag=' . rawurlencode($n);
  ?>
  <article class="voce">
    <<?=$H?>><a href="<?=h($url)?>"><?= $title !== '' ? h($title) : 'Pensiero delle ' . h($time) ?></a></<?=$H?>>
    <div class="lato"><time datetime="<?=h(str_replace(' ', 'T', (string)$x['created_at']))?>Z"><?=h($time)?></time>
      <?php if ((int)$x['pinned'] === 1) echo icon('spillo'); ?></div>
    <div class="entry-body"><?=entry_render_body($text)?></div>
    <?php if ($cut): ?><p><a href="<?=h($url)?>" aria-label="Continua a leggere: <?=h(entry_title($x))?>">Continua a leggere</a></p><?php endif; ?>
    <?php render_media($x, $files, 6); ?>
    <p class="meta sotto">
      <?php if ((int)$x['pinned'] === 1): ?><span>Fissata</span><?php endif; ?>
      <?php if ((int)$x['archived'] === 1): ?><span>Archiviata</span><?php endif; ?>
      <?php if ((string)$x['source'] === 'telegram'): ?><span>da Telegram</span><?php endif; ?>
      <?=meta_badges($x)?>
      <?php if ($others): ?><a href="<?=h($url)?>"><?=icon('allegato')?> <?= $others === 1 ? '1 file' : "$others file" ?></a><?php endif; ?>
      <?php foreach ($extra['tags'][(int)$x['id']] ?? [] as $t): ?>
        <a class="t<?= (int)$t['auto'] === 1 ? ' auto' : '' ?>" href="<?=h($tag_url((string)$t['name']))?>">#<?=h((string)$t['name'])?></a>
      <?php endforeach; ?>
    </p>
  </article>
  <?php
}
