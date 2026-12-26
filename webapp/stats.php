<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';
require __DIR__ . '/lib_nlp.php';
require __DIR__ . '/lib_browse.php';
require __DIR__ . '/nav.php';
require_login();

$site = (string)(cfg()['site_name'] ?? 'snippet');
$db = db_ro();

extract(stats_data($db));
$num = static fn(float $v) => number_format($v, 1, ',', '');

$wdlabels = [1 => 'Lun', 2 => 'Mar', 3 => 'Mer', 4 => 'Gio', 5 => 'Ven', 6 => 'Sab', 7 => 'Dom'];

function bar_row(string $label, int $val, int $max, string $extra = ''): string {
  $pct = $max > 0 && $val > 0 ? max(2, (int)round($val / $max * 100)) : 0;
  return '<div class="row" style="gap:8px;margin:3px 0">'
    . '<span class="meta" style="flex:0 0 130px;text-align:right">' . h($label) . '</span>'
    . '<span style="flex:1;background:var(--bg);border:1px solid var(--border);border-radius:3px;overflow:hidden">'
    . '<span style="display:block;height:14px;width:' . $pct . '%;background:var(--link)"></span></span>'
    . '<span class="meta" style="flex:0 0 60px">' . $val . ' ' . $extra . '</span></div>';
}
?>
<?php page_start('Statistiche', 'stats'); ?>
  <div class="card">
    <h2>Numeri</h2>
    <hr>
    <div class="numeri">
      <div class="meta"><b><?=$tot['entries']?></b>voci</div>
      <div class="meta"><b><?=number_format($tot['words'], 0, ',', '.')?></b>parole</div>
      <div class="meta"><b><?=$avg_words?></b>media parole/voce</div>
      <div class="meta"><b><?=$active_days?></b>giorni attivi</div>
      <div class="meta"><b><?=$current?> giorni</b>serie attuale</div>
      <div class="meta"><b><?=$longest?> giorni</b>serie più lunga</div>
    </div>
    <div class="meta" style="margin-top:10px">
      archiviate <?=$tot['archived']?> · tag <?=$tot['tags_m']?> manuali / <?=$tot['tags_a']?> auto ·
      archi <?=$tot['links']?> · note <?=$tot['notes']?> · allegati <?=$tot['attach']?>
      <?php if ($first_day): ?> · prima voce <?=h(fmt_day($first_day))?><?php endif; ?>
      <?php if ($sources): ?> · fonti:
        <?php foreach ($sources as $s => $c): ?><span class="badge"><?=h($s)?> <?=$c?></span> <?php endforeach; ?>
      <?php endif; ?>
    </div>
  </div>

  <?php
    /* calendario dell'ultimo anno: una colonna per settimana (lun-dom),
       ogni giorno cliccabile (apre le voci di quel giorno) */
    $cal_end = new DateTime('now', tzobj());
    $cal_start = (clone $cal_end)->modify('-364 days')->modify('monday this week');
    $cal_max = $days ? max($days) : 0;
    $cell = 12; $gap = 2;
    $weeks = (int)ceil(((int)$cal_start->diff($cal_end)->format('%a') + 1) / 7);
    $svg_w = 22 + $weeks * ($cell + $gap); $svg_h = 16 + 7 * ($cell + $gap);
    $mesi = ['', 'gen', 'feb', 'mar', 'apr', 'mag', 'giu', 'lug', 'ago', 'set', 'ott', 'nov', 'dic'];
  ?>
  <div class="card">
    <h2>Il tuo anno</h2>
    <div class="meta" style="margin-top:4px">un quadrato per giorno · più scuro = più voci · clicca un giorno per aprirlo</div>
    <div style="overflow-x:auto; margin-top:8px">
      <svg width="<?=$svg_w?>" height="<?=$svg_h?>" role="group" aria-label="Calendario delle voci">
        <?php
          $d = clone $cal_start; $lastm = 0;
          for ($w = 0; $w < $weeks; $w++) {
            for ($wd = 0; $wd < 7; $wd++) {
              if ($d > $cal_end) break 2;
              $k = $d->format('Y-m-d'); $n = $days[$k] ?? 0;
              $x = 22 + $w * ($cell + $gap); $y = 16 + $wd * ($cell + $gap);
              if ($wd === 0 && (int)$d->format('n') !== $lastm) {
                $lastm = (int)$d->format('n');
                echo '<text x="' . $x . '" y="10" font-size="9" fill="var(--fg-muted)">' . $mesi[$lastm] . '</text>';
              }
              $op = $n > 0 && $cal_max > 0 ? round(0.25 + 0.75 * $n / $cal_max, 2) : 1;
              $fill = $n > 0 ? 'var(--link)' : 'var(--bg)';
              $tip = h(fmt_day($k)) . ' — ' . $n . ($n === 1 ? ' voce' : ' voci');
              $rect = '<rect x="' . $x . '" y="' . $y . '" width="' . $cell . '" height="' . $cell . '" rx="2" fill="' . $fill
                    . '" fill-opacity="' . $op . '" stroke="var(--border)" stroke-width="0.5"><title>' . $tip . '</title></rect>';
              echo $n > 0 ? '<a href="diary.php?range=day&amp;day=' . $k . '" aria-label="' . $tip . '">' . $rect . '</a>' : $rect;
              $d->modify('+1 day');
            }
          }
          foreach ([0 => 'lun', 2 => 'mer', 4 => 'ven'] as $wd => $lab) {
            echo '<text x="0" y="' . (16 + $wd * ($cell + $gap) + 10) . '" font-size="9" fill="var(--fg-muted)">' . $lab . '</text>';
          }
        ?>
      </svg>
    </div>
  </div>

  <div class="card">
    <h2>Attività — ultimi 12 mesi</h2>
    <hr>
    <?php foreach ($m12 as $k => $v): ?>
      <?= bar_row(substr($k, 5, 2) . '/' . substr($k, 0, 4), $v, $m12max, 'voci') ?>
    <?php endforeach; ?>
  </div>

  <?php if ($nmood): ?>
  <div class="card">
    <h2>Umore</h2>
    <p class="meta" style="margin-top:4px">Segnato in <?=$nmood === 1 ? 'una voce' : "$nmood voci"?>. In media <?=$num($avgmood)?> su 5.</p>
    <?php foreach (array_reverse(MOODS, true) as $k => $name) echo bar_row($name, $moods[$k], max($moods), 'voci'); ?>
    <?php
      /* media per settimana, ultime 26: un punto per settimana, la linea si
         interrompe dove non c'e' niente */
      $pts = [];
      $mon = (new DateTime('now', tzobj()))->modify('monday this week')->modify('-25 weeks');
      for ($i = 0; $i < 26; $i++, $mon->modify('+1 week')) {
        $k = $mon->format('Y-m-d');
        if (isset($weekm[$k])) $pts[$i] = ['k' => $k, 'a' => $weekm[$k][0] / $weekm[$k][1], 'n' => $weekm[$k][1]];
      }
      if (count($pts) >= 2):
        $X = static fn(int $i) => 76 + $i * 25; $Y = static fn(float $a) => 14 + (5 - $a) * 34;
        $line = ''; $prev = null;
        foreach ($pts as $i => $p) { $line .= ($prev === $i - 1 ? 'L' : 'M') . $X($i) . ' ' . round($Y($p['a']), 1); $prev = $i; } ?>
      <h3 style="margin:22px 0 8px">Settimana per settimana</h3>
      <svg class="andamento" viewBox="0 0 720 184" role="group" aria-label="Umore medio di ogni settimana negli ultimi sei mesi">
        <?php foreach (MOODS as $k => $name): ?>
          <line x1="70" x2="712" y1="<?=$Y($k)?>" y2="<?=$Y($k)?>" stroke="var(--border)"/><text x="62" y="<?=$Y($k) + 4?>" text-anchor="end" fill="var(--fg-muted)"><?=h($name)?></text>
        <?php endforeach; ?>
        <?php $lm = ''; for ($i = 0; $i < 26; $i++): $d = (new DateTime('now', tzobj()))->modify('monday this week')->modify('-' . (25 - $i) . ' weeks');
          if ($d->format('m') !== $lm && $i < 25): $lm = $d->format('m'); if ($i === 0 && $d->modify('+2 weeks')->format('m') !== $lm) continue; ?><text x="<?=$X($i)?>" y="178" fill="var(--fg-muted)"><?=$mesi[(int)$lm]?></text><?php endif; endfor; ?>
        <path d="<?=$line?>" fill="none" stroke="var(--link)" stroke-width="2" stroke-linejoin="round" stroke-linecap="round"/>
        <?php foreach ($pts as $i => $p): $end = (new DateTime($p['k']))->modify('+6 days')->format('Y-m-d');
          $tip = 'Settimana del ' . fmt_day($p['k']) . ': ' . $num($p['a']) . ' su 5, ' . ($p['n'] === 1 ? 'una voce' : $p['n'] . ' voci'); ?>
          <a href="search.php?q=<?=h(rawurlencode('umore:1-5 da:' . $p['k'] . ' a:' . $end))?>" aria-label="<?=h($tip)?>"><title><?=h($tip)?></title>
            <circle cx="<?=$X($i)?>" cy="<?=round($Y($p['a']), 1)?>" r="12" fill="transparent" class="presa"/>
            <circle cx="<?=$X($i)?>" cy="<?=round($Y($p['a']), 1)?>" r="5" fill="var(--link)" stroke="var(--bg)" stroke-width="2"/></a>
        <?php endforeach; ?>
      </svg>
      <details style="margin-top:8px"><summary class="meta">Come tabella</summary>
        <table class="confronto"><tr><th>settimana del</th><th>media</th><th>voci</th></tr>
          <?php foreach ($pts as $p): ?><tr><td><?=h(fmt_day($p['k']))?></td><td><?=$num($p['a'])?></td><td><?=$p['n']?></td></tr><?php endforeach; ?></table></details>
    <?php endif; ?>
    <?php if ($nmood >= 7): ksort($wdm); ?>
      <h3 style="margin:22px 0 8px">Giorno per giorno</h3>
      <table class="confronto"><tr><th>giorno</th><th>media</th><th>voci</th></tr>
        <?php foreach ($wdm as $wd => $p): ?><tr><td><?=$wdlabels[$wd]?></td><td><?=$num($p[0] / $p[1])?></td><td><?=$p[1]?></td></tr><?php endforeach; ?></table>
    <?php endif; ?>
    <?php if ($with): ?>
      <h3 style="margin:22px 0 4px">Quando nella voce c'è…</h3>
      <p class="meta" style="margin:0 0 8px">Solo ciò che compare in almeno tre voci con l'umore. Una media dice che due cose vanno insieme, non che una causa l'altra.</p>
      <table class="confronto"><tr><th></th><th></th><th>media</th><th>voci</th></tr>
        <?php foreach ($with as $x): ?><tr><td><a href="search.php?q=<?=h(rawurlencode($x['kind'] . ':"' . $x['name'] . '"'))?>"><?=h((string)$x['name'])?></a></td><td class="meta"><?=$x['kind']?></td><td><?=$num((float)$x['a'])?></td><td><?=(int)$x['n']?></td></tr><?php endforeach; ?></table>
    <?php endif; ?>
  </div>
  <?php endif; ?>

  <?php if ($places): ?>
  <div class="card">
    <h2>Luoghi</h2>
    <hr>
    <ul class="small">
      <?php foreach ($places as $x): ?>
        <li><a href="search.php?q=<?=h(rawurlencode('luogo:"' . $x['place'] . '"'))?>"><b><?=h((string)$x['place'])?></b></a>
          <span class="meta"><?= (int)$x['n'] === 1 ? 'una voce' : (int)$x['n'] . ' voci' ?>, l'ultima il <?=h(fmt_dt((string)$x['last'], false))?></span></li>
      <?php endforeach; ?>
    </ul>
  </div>
  <?php endif; ?>

  <div class="card">
    <h2>Quando scrivi</h2>
    <div class="meta" style="margin-top:4px">ora locale × giorno della settimana · cella più scura = più voci (max <?=$heatmax?>)</div>
    <div style="overflow-x:auto; margin-top:8px">
      <table style="border-collapse:collapse; font-size:.62rem">
        <tr>
          <td></td>
          <?php for ($hh = 0; $hh < 24; $hh++): ?>
            <td class="meta" style="text-align:center; width:20px"><?= $hh % 2 === 0 ? $hh : '' ?></td>
          <?php endfor; ?>
        </tr>
        <?php for ($wd = 1; $wd <= 7; $wd++): ?>
          <tr>
            <td class="meta" style="padding-right:6px; text-align:right"><?=$wdlabels[$wd]?></td>
            <?php for ($hh = 0; $hh < 24; $hh++): $v = $heat[$wd][$hh];
              $op = $heatmax > 0 && $v > 0 ? max(0.12, $v / $heatmax) : 0; ?>
              <td title="<?=$wdlabels[$wd]?> <?=$hh?>:00 — <?=$v?>"
                  style="width:20px;height:16px;border:1px solid var(--border);<?= $v > 0 ? 'background:var(--link);opacity:' . round($op, 2) : 'background:var(--bg)' ?>"></td>
            <?php endfor; ?>
          </tr>
        <?php endfor; ?>
      </table>
    </div>
  </div>

  <div class="card grid" style="margin-bottom:0">
    <div>
      <b>Tag più usati</b>
      <hr>
      <?php foreach ($toptags as $t): ?>
        <?= bar_row((string)$t['name'], (int)$t['c'], $ttmax, 'voci') ?>
      <?php endforeach; ?>
      <?php if (!$toptags): ?><div class="meta">Nessun tag manuale.</div><?php endif; ?>
    </div>
    <div>
      <b>Voci più connesse (hub)</b>
      <hr>
      <ul class="small">
        <?php foreach ($hubs as $x): ?>
          <li><a href="<?=h(entry_url($x))?>"><?=h((string)($x['title'] ?: first_line((string)$x['body'], 60)))?></a>
            <span class="badge"><?= (int)$x['deg'] ?> archi</span></li>
        <?php endforeach; ?>
        <?php if (!$hubs): ?><li class="meta">Nessun collegamento ancora.</li><?php endif; ?>
      </ul>
    </div>
  </div>

  <div class="card">
    <h2>Voci isolate</h2>
    <span class="meta">(<?=count($orphans)?>) — nessuna correlazione né backlink. Buoni candidati da ricollegare.</span>
    <?php if ($orphans): ?>
      <ul class="small" style="margin-top:8px">
        <?php foreach (array_slice($orphans, 0, 15) as $x): ?>
          <li><a href="<?=h(entry_url($x))?>"><?=h((string)($x['title'] ?: first_line((string)$x['body'], 70)))?></a>
            <span class="meta"><?=h(fmt_dt((string)$x['created_at'], false))?></span></li>
        <?php endforeach; ?>
        <?php if (count($orphans) > 15): ?><li class="meta">… e altre <?=count($orphans) - 15?></li><?php endif; ?>
      </ul>
    <?php endif; ?>
  </div>

  <div class="card">
    <h2>Vocabolario ricorrente</h2>
    <span class="meta">termini più frequenti nel corpo di tutte le voci (stopword escluse)</span>
    <div class="row" style="margin-top:10px">
      <?php foreach ($vocab as $v): $sz = 0.75 + ((int)$v['f'] / $vmax) * 0.9; ?>
        <a href="search.php?q=<?=urlencode((string)$v['term'])?>" class="badge"
           style="font-size:<?=round($sz, 2)?>rem" title="<?= (int)$v['f'] ?> occorrenze in <?= (int)$v['docs'] ?> voci">
          <?=h((string)$v['term'])?>
        </a>
      <?php endforeach; ?>
      <?php if (!$vocab): ?><span class="meta">Ancora niente.</span><?php endif; ?>
    </div>
  </div>
<?php page_end(); ?>
