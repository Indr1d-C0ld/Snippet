<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';
require __DIR__ . '/lib_nlp.php';
require __DIR__ . '/nav.php';
require __DIR__ . '/lib_view.php';
require_login();

/**
 * Il diario da leggere: testo, foto e audio in linea, un titolo per giorno.
 * A fianco (sul telefono: in un riquadro da aprire) calendario e filtri.
 */

$db = db_ro();
$_GET = array_filter($_GET, 'is_string');
$is_day = static fn(string $s) => preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
$today = local_ymd(gmdate('Y-m-d H:i:s'));

$mode = (string)($_GET['range'] ?? 'all');
if (!in_array($mode, ['day', 'week', 'month', 'all'], true)) $mode = 'all';
$day = (string)($_GET['day'] ?? '');
$has_day = $is_day($day);
if (!$has_day) $day = $today;
$tag = nlp_tag_normalize((string)($_GET['tag'] ?? ''));
const FILTERS = [   // parametro => [nome, icona, condizione SQL]
  'pinned'   => ['Fissate',      'spillo',   'e.pinned = 1'],
  'photo'    => ['Con foto',     'foto',     "EXISTS (SELECT 1 FROM attachments a WHERE a.entry_id = e.id AND a.kind = 'photo')"],
  'audio'    => ['Con audio',    'voce',     "EXISTS (SELECT 1 FROM attachments a WHERE a.entry_id = e.id AND a.kind IN ('voice', 'audio'))"],
  'archived' => ['Archiviate',   'archivio', 'e.archived = 1'],
];
$on = array_values(array_filter(array_keys(FILTERS), static fn($k) => ($_GET[$k] ?? '') === '1'));
$page = (isset($_GET['page']) && ctype_digit((string)$_GET['page'])) ? max(1, (int)$_GET['page']) : 1;
$per = 20;

/** Indirizzo di questa pagina con i filtri attivi, cambiati da $over. */
$url = static function (array $over) use ($mode, $day, $has_day, $tag, $on): string {
  $q = ['range' => $mode === 'all' ? '' : $mode, 'day' => $has_day ? $day : '', 'tag' => $tag] + array_fill_keys($on, '1');
  $q = array_filter(array_merge($q, $over), static fn($v) => $v !== '' && $v !== null);
  return 'diary.php' . ($q ? '?' . http_build_query($q) : '');
};

/* filtri, senza il periodo: valgono anche per il calendario */
$where = in_array('archived', $on, true) ? [] : ['e.archived = 0'];
foreach ($on as $k) $where[] = FILTERS[$k][2];
$bind = [];
if ($tag !== '') {
  $where[] = 'EXISTS (SELECT 1 FROM entry_tags et JOIN tags t ON t.id = et.tag_id WHERE et.entry_id = e.id AND t.name = :tag)';
  $bind[':tag'] = $tag;
}
$query = static function (string $select, array $where, array $bind, string $tail = '') use ($db): array {
  $st = $db->prepare("SELECT $select FROM entries e" . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . " $tail");
  foreach ($bind as $k => $v) $st->bindValue($k, $v, is_int($v) ? SQLITE3_INTEGER : SQLITE3_TEXT);
  $out = [];
  $r = $st->execute();
  while ($x = $r->fetchArray(SQLITE3_ASSOC)) $out[] = $x;
  return $out;
};

/* periodo */
$d0 = new DateTime($day, tzobj());
[$from, $to] = match ($mode) {
  'week'  => [(clone $d0)->modify('monday this week')->format('Y-m-d'), (clone $d0)->modify('sunday this week')->format('Y-m-d')],
  'month' => [$d0->format('Y-m-01'), $d0->format('Y-m-t')],
  default => [$day, $day],
};
$w = $where; $b = $bind;
if ($mode !== 'all') {
  $w[] = 'e.created_at BETWEEN :a AND :b';
  [$b[':a'], $b[':b']] = days_utc($from, $to);
}
$total = (int)$query('COUNT(*) AS c', $w, $b)[0]['c'];
$pages = max(1, (int)ceil($total / $per));
$page = min($page, $pages);
$rows = $query('e.*', $w, $b + [':lim' => $per, ':off' => ($page - 1) * $per], 'ORDER BY e.created_at DESC, e.id DESC LIMIT :lim OFFSET :off');
$extra = entries_extra($db, $rows);
$groups = [];
foreach ($rows as $x) $groups[local_ymd((string)$x['created_at'])][] = $x;

/* calendario: il mese scelto, o quello della prima voce mostrata */
$cal = (string)($_GET['cal'] ?? '');
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $cal)) $cal = substr($mode === 'all' && $rows ? array_key_first($groups) : $day, 0, 7);
$c0 = new DateTime($cal . '-01', tzobj());
[$ca, $cb] = days_utc($c0->format('Y-m-01'), $c0->format('Y-m-t'));
$count = [];
foreach ($query('e.created_at', array_merge($where, ['e.created_at BETWEEN :a AND :b']), $bind + [':a' => $ca, ':b' => $cb]) as $x) {
  $k = local_ymd((string)$x['created_at']);
  $count[$k] = ($count[$k] ?? 0) + 1;
}
$max = $count ? max($count) : 1;
$cal_open = isset($_GET['cal']);

/* tag piu' usati, per filtrare con un tocco */
$top = [];
$r = $db->query('SELECT t.name, COUNT(*) c FROM entry_tags et JOIN tags t ON t.id = et.tag_id JOIN entries e ON e.id = et.entry_id
                 WHERE e.archived = 0 GROUP BY t.id ORDER BY (t.kind = \'manual\') DESC, c DESC, t.name LIMIT 10');
while ($r && ($x = $r->fetchArray(SQLITE3_NUM))) $top[] = (string)$x[0];
if ($tag !== '' && !in_array($tag, $top, true)) array_unshift($top, $tag);

$month_name = static fn(DateTime $d) => MESI[(int)$d->format('n')] . ' ' . $d->format('Y');
$period = match ($mode) {
  'day'   => day_long($day),
  'week'  => 'settimana dal ' . fmt_day($from) . ' al ' . fmt_day($to),
  'month' => $month_name($d0),
  default => '',
};
$step = ['day' => 'day', 'week' => 'week', 'month' => 'month'][$mode] ?? '';
$near = static fn(string $sign) => (new DateTime($step === 'month' ? substr($day, 0, 7) . '-01' : $day, tzobj()))->modify("$sign $step")->format('Y-m-d');

$sub = ($total === 1 ? '1 voce' : "$total voci") . ($period !== '' ? ', ' . $period : '') . ($pages > 1 ? ", pagina $page di $pages" : '');
page_start('Diario', 'diary', ['sub' => $sub, 'margin' => true]);
notice(flash_take());
?>
<div class="diario">
  <details id="filtri"<?= $cal_open ? ' open' : '' ?>>
    <summary><?=icon('oggi')?> Calendario e filtri</summary>
    <div class="cal-nav">
      <a href="<?=h($url(['cal' => (clone $c0)->modify('-1 month')->format('Y-m')]))?>" aria-label="Mese precedente"><?=icon('prima')?></a>
      <h2><a href="<?=h($url(['range' => 'month', 'day' => $cal . '-01']))?>" title="Leggi tutto il mese"><?=h($month_name($c0))?></a></h2>
      <a href="<?=h($url(['cal' => (clone $c0)->modify('+1 month')->format('Y-m')]))?>" aria-label="Mese successivo"><?=icon('dopo')?></a>
    </div>
    <table class="cal" aria-label="Voci di <?=h($month_name($c0))?>">
      <thead><tr><?php for ($i = 1; $i <= 7; $i++): ?><th scope="col" abbr="<?=GIORNI[$i]?>"><?=mb_substr(GIORNI[$i], 0, 1, 'UTF-8')?></th><?php endfor; ?></tr></thead>
      <tbody>
      <?php
        $c = (clone $c0)->modify('monday this week');
        $end = $c0->format('Y-m-t');
        while ($c->format('Y-m-d') <= $end) {
          echo '<tr>';
          for ($i = 0; $i < 7; $i++, $c->modify('+1 day')) {
            $k = $c->format('Y-m-d');
            if (substr($k, 0, 7) !== $cal) { echo '<td></td>'; continue; }
            $n = $count[$k] ?? 0;
            $num = $c->format('j');
            echo '<td' . ($k === $today ? ' class="oggi-g"' : '') . '>' . ($n
              ? '<a href="' . h($url(['range' => 'day', 'day' => $k])) . '"' . ($mode === 'day' && $k === $day ? ' aria-current="date"' : '')
                . ' style="--n:' . (8 + (int)round(22 * $n / $max)) . '%" aria-label="' . h(day_long($k, false)) . ', ' . ($n === 1 ? '1 voce' : "$n voci") . '">' . $num . '</a>'
              : $num) . '</td>';
          }
          echo '</tr>';
        }
      ?>
      </tbody>
    </table>

    <h3>Periodo</h3>
    <div class="scelte">
      <?php foreach (['all' => 'Tutto', 'month' => 'Mese', 'week' => 'Settimana'] as $k => $lab): ?>
        <a class="scelta" href="<?=h($url(['range' => $k === 'all' ? '' : $k, 'day' => $k === 'all' ? '' : $day]))?>"<?= $mode === $k ? ' aria-current="true"' : '' ?>><?=$lab?></a>
      <?php endforeach; ?>
    </div>
    <h3>Mostra solo</h3>
    <div class="scelte">
      <?php foreach (FILTERS as $k => [$lab, $ico]): $act = in_array($k, $on, true); ?>
        <a class="scelta" href="<?=h($url([$k => $act ? '' : '1']))?>"<?= $act ? ' aria-current="true"' : '' ?>><?=icon($ico)?><?=$lab?></a>
      <?php endforeach; ?>
    </div>
    <?php if ($top): ?>
    <h3>Tag</h3>
    <div class="scelte">
      <?php foreach ($top as $t): $act = $t === $tag; ?>
        <a class="scelta" href="<?=h($url(['tag' => $act ? '' : $t]))?>"<?= $act ? ' aria-current="true"' : '' ?>>#<?=h($t)?></a>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
  </details>

  <div class="colonna">
    <?php if ($on || $tag !== '' || $mode !== 'all'): ?>
      <div class="scelte attivi">
        <?php foreach ($on as $k): ?><a class="scelta" href="<?=h($url([$k => '']))?>" aria-label="Togli il filtro <?=h(FILTERS[$k][0])?>"><?=h(FILTERS[$k][0])?> <span aria-hidden="true">×</span></a><?php endforeach; ?>
        <?php if ($tag !== ''): ?><a class="scelta" href="<?=h($url(['tag' => '']))?>" aria-label="Togli il filtro tag <?=h($tag)?>">#<?=h($tag)?> <span aria-hidden="true">×</span></a><?php endif; ?>
        <?php if ($mode !== 'all'): ?><a class="scelta" href="<?=h($url(['range' => '', 'day' => '']))?>" aria-label="Togli il filtro <?=h($period)?>"><?=h($period)?> <span aria-hidden="true">×</span></a><?php endif; ?>
      </div>
    <?php endif; ?>

    <?php if (!$rows): ?>
      <p>Nessuna voce<?= $on || $tag !== '' || $mode !== 'all' ? ' con questi filtri. <a href="diary.php">Mostra tutto il diario</a>' : '. <a href="compose.php">Scrivi la prima</a>' ?>.</p>
    <?php endif; ?>
    <?php foreach ($groups as $d => $items): ?>
      <section aria-label="<?=h(day_long($d))?>">
        <h2 class="giorno"><?=h(day_long($d))?></h2>
        <?php foreach ($items as $x) render_entry($x, $extra, ['tag_url' => static fn(string $n) => $url(['tag' => $n])]); ?>
      </section>
    <?php endforeach; ?>

    <?php if ($pages > 1): ?>
      <nav class="pagine" aria-label="Pagine">
        <?php if ($page > 1): ?><a class="btn" href="<?=h($url(['page' => $page - 1]))?>">Più recenti</a><?php else: ?><span></span><?php endif; ?>
        <span class="meta"><?=$page?> di <?=$pages?></span>
        <?php if ($page < $pages): ?><a class="btn" href="<?=h($url(['page' => $page + 1]))?>">Meno recenti</a><?php else: ?><span></span><?php endif; ?>
      </nav>
    <?php elseif ($step !== ''): $name = ['day' => ['Giorno prima', 'Giorno dopo'], 'week' => ['Settimana prima', 'Settimana dopo'], 'month' => ['Mese prima', 'Mese dopo']][$mode]; ?>
      <nav class="pagine" aria-label="Periodi vicini">
        <a class="btn" href="<?=h($url(['day' => $near('-1')]))?>"><?=$name[0]?></a>
        <?php if ($to < $today): ?><a class="btn" href="<?=h($url(['day' => $near('+1')]))?>"><?=$name[1]?></a><?php endif; ?>
      </nav>
    <?php endif; ?>
    <p class="meta"><a href="trash.php">Cestino</a></p>
  </div>
</div>
<?php page_end(); ?>
