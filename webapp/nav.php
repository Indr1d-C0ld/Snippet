<?php
declare(strict_types=1);
require_once __DIR__ . '/lib_icons.php';

/**
 * Struttura comune a tutte le pagine. Richiede lib.php gia' incluso.
 *   page_start('Diario', 'diary');  ...contenuto...  page_end();
 *
 * Su schermo largo le sezioni stanno in una colonna a sinistra; sul telefono
 * in una barra in basso con le cinque principali, e il resto in more.php.
 */
const SECTIONS = [   // chiave => [pagina, nome, icona]
  'today'   => ['today.php',   'Oggi',        'oggi'],
  'diary'   => ['diary.php',   'Diario',      'diario'],
  'compose' => ['compose.php', 'Scrivi',      'scrivi'],
  'search'  => ['search.php',  'Cerca',       'cerca'],
  'tags'    => ['tags.php',    'Tag',         'tag'],
  'people'  => ['people.php',  'Persone',     'persone'],
  'themes'  => ['themes.php',  'Temi',        'temi'],
  'map'     => ['map.php',     'Mappa',       'mappa'],
  'templates' => ['templates.php', 'Modelli', 'modelli'],
  'stats'   => ['stats.php',   'Statistiche', 'statistiche'],
  'trash'   => ['trash.php',   'Cestino',     'cestino'],
  'import'  => ['import.php',  'Importa',     'importa'],
  'export'  => ['export.php',  'Esporta',     'esporta'],
  'security' => ['security.php', 'Sicurezza', 'chiave'],
  'profile' => ['profile.php', 'Profilo',     'profilo'],
];
const TABS = ['today', 'diary', 'compose', 'search'];

function nav_link(string $key, string $active, int $size = 1): string {
  [$href, $label, $ico] = SECTIONS[$key];
  return '<a href="' . $href . '"' . ($key === $active ? ' aria-current="page"' : '') . '>' . icon($ico, $size) . '<span>' . $label . '</span></a>';
}

/** <head> comune; $doc e' il titolo della scheda del browser. */
function page_head(string $doc): void {
  $site = (string)(cfg()['site_name'] ?? 'snippet');
  ?>
<!doctype html>
<html lang="it">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#fbfcfd">
<title><?=h($doc)?> · <?=h($site)?></title>
<script src="assets/theme.js"></script>
<script src="assets/page.js"></script>
<link rel="stylesheet" href="assets/style.css">
<link rel="manifest" href="manifest.php">
<link rel="apple-touch-icon" href="assets/icon-192.png">
<script src="assets/store.js" defer></script>
<script src="assets/files.js" defer></script>
<script src="assets/pwa.js" defer></script>
<script src="assets/app.js" defer></script>
</head>
  <?php
}

/**
 * $o: 'doc' titolo della scheda se diverso; 'sub' riga sotto il titolo (testo);
 *     'margin' true = pagina di quaderno, con la riga rossa del margine.
 */
function page_start(string $title, string $active = '', array $o = []): void {
  page_head((string)($o['doc'] ?? $title));
  $u = auth_user();
  ?>
<body<?= !empty($o['margin']) ? ' class="margine"' : '' ?>>
<a class="skip" href="#contenuto">Vai al contenuto</a>
<?php if ($u): ?>
<nav class="rail" aria-label="Sezioni">
  <button type="button" class="find" data-quick><?=icon('cerca')?><span>Ricerca rapida</span><kbd>/</kbd></button>
  <?php foreach (array_keys(SECTIONS) as $k): ?>
    <?=nav_link($k, $active)?>
    <?php if ($k === 'search' || $k === 'stats'): ?><hr><?php endif; ?>
  <?php endforeach; ?>
  <a href="logout.php"><?=icon('esci')?><span>Esci</span></a>
  <?php theme_picker('rail'); ?>
</nav>
<?php endif; ?>
<header class="top">
  <h1><?=h($title)?></h1>
  <?php if (!empty($o['sub'])): ?><p class="meta"><?=h((string)$o['sub'])?></p><?php endif; ?>
</header>
<main id="contenuto" tabindex="-1">
  <?php
  $GLOBALS['snippet_tab'] = in_array($active, TABS, true) ? $active : 'more';
}

function page_end(): void {
  $u = auth_user();
  ?>
</main>
<?php if ($u): $tab = (string)($GLOBALS['snippet_tab'] ?? ''); ?>
<nav class="tabs" aria-label="Principale">
  <?php foreach (TABS as $k): ?><?=nav_link($k, $tab, 2)?><?php endforeach; ?>
  <a href="more.php"<?= $tab === 'more' ? ' aria-current="page"' : '' ?>><?=icon('altro', 2)?><span>Altro</span></a>
</nav>
<dialog id="quick" aria-label="Ricerca rapida">
  <form method="get" action="search.php" role="search">
    <input id="quickInput" name="q" type="search" autocomplete="off" aria-label="Cerca nel diario" placeholder="Cerca una voce, un tag, una persona…"
           role="combobox" aria-expanded="true" aria-controls="quickList" aria-autocomplete="list">
    <button type="button" class="btn" data-quick-close>Chiudi</button>
  </form>
  <div id="quickList" role="listbox" aria-label="Risultati"></div>
  <p class="meta" id="quickState" role="status">Frecce per scegliere, Invio per aprire.</p>
</dialog>
<?php endif; ?>
</body>
</html>
  <?php
}

/** Pagina di errore 404, con la navigazione. */
function not_found(string $msg): never {
  http_response_code(404);
  page_start($msg);
  echo '<p>Forse è nel <a href="trash.php">cestino</a>, oppure l\'indirizzo è incompleto. <a href="diary.php">Torna al diario</a></p>';
  page_end();
  exit;
}

/** Scelta del tema: resta su questo dispositivo (assets/theme.js). */
function theme_picker(string $id): void {
  ?>
  <fieldset class="theme" data-theme-picker>
    <legend class="meta">Aspetto</legend>
    <?php foreach (['auto' => 'Auto', 'light' => 'Chiaro', 'dark' => 'Scuro'] as $v => $lab): ?>
      <label><input type="radio" name="theme-<?=$id?>" value="<?=$v?>"<?= $v === 'auto' ? ' checked' : '' ?>><span><?=$lab?></span></label>
    <?php endforeach; ?>
  </fieldset>
  <?php
}

/** Avviso dopo un salvataggio o un errore. $f: [tipo, messaggio] o null. */
function notice(?array $f): void {
  if (!$f) return;
  echo '<p class="notice' . ($f[0] === 'ok' ? '' : ' err') . '" role="' . ($f[0] === 'ok' ? 'status' : 'alert') . '">'
    . ($f[0] === 'ok' ? '' : '<b>Errore:</b> ') . h((string)$f[1]) . '</p>';
}
