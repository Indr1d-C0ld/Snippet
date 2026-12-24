<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';
require __DIR__ . '/nav.php';
require_login();

/** Le sezioni che sul telefono non stanno nella barra in basso. */
page_start('Altro', 'more');
?>
<nav class="sezioni" aria-label="Altre sezioni">
  <?php foreach (SECTIONS as $k => $s): if (in_array($k, TABS, true)) continue; ?>
    <?=nav_link($k, '', 2)?>
  <?php endforeach; ?>
  <a href="logout.php"><?=icon('esci', 2)?><span>Esci</span></a>
</nav>
<?php theme_picker('altro'); ?>
<?php page_end(); ?>
