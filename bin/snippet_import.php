#!/usr/bin/env php
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("solo da riga di comando\n"); }

/**
 * Importa note Markdown da una cartella, da uno ZIP o da singoli file: serve
 * quando sono troppo grandi per la pagina "Importa".
 *
 *   sudo -u www-data php bin/snippet_import.php <percorso>...           solo l'anteprima
 *   sudo -u www-data php bin/snippet_import.php --yes <percorso>...     importa
 *   ... --author <utente>       di chi sono le voci (predefinito: il primo account)
 */

$app = is_dir(dirname(__DIR__) . '/webapp') ? dirname(__DIR__) . '/webapp' : dirname(__DIR__);
define('SNIPPET_NO_SESSION', true);
require $app . '/lib.php';
require $app . '/lib_import.php';
ini_set('memory_limit', '1G');

$yes = false; $author = ''; $paths = [];
for ($i = 1; $i < $argc; $i++) {
  if ($argv[$i] === '--yes') $yes = true;
  elseif ($argv[$i] === '--author') $author = (string)($argv[++$i] ?? '');
  else $paths[] = $argv[$i];
}
if (!$paths || preg_grep('/^-/', $paths)) { fwrite(STDERR, "uso: snippet_import.php [--yes] [--author utente] <cartella|zip|file>...\n"); exit(1); }

try {
  foreach ($paths as $p) if (!is_readable($p)) throw new RuntimeException("non leggibile: $p");
  $db = db_rw();
  if ($author === '') $author = (string)$db->querySingle('SELECT username FROM users ORDER BY id LIMIT 1');
  if ($author === '') throw new RuntimeException('nessun account: apri prima la pagina di accesso');
  $src = import_open($paths);
  $plan = import_scan($src);
  foreach ($plan['notes'] as $n) {
    printf("%s  %-12s %s%s\n", $n['created'] !== '' ? local_ymd($n['created']) : '(nel testo)', $n['dated'], $n['path'], $n['files'] ? '  [+' . count($n['files']) . ' all.]' : '');
  }
  foreach ($plan['skipped'] as $p => $why) echo "ignorato: $p ($why)\n";
  foreach ($plan['warn'] as $w) echo "nota: $w\n";
  printf("%d note, %d file ignorati.\n", count($plan['notes']), count($plan['skipped']));
  if (!$yes) { echo "Solo anteprima: aggiungi --yes per importare.\n"; exit(0); }
  $res = import_run($db, $plan, $src, $author);
  foreach ($res['warn'] as $w) echo "attenzione: $w\n";
  printf("Importate %d voci e %d allegati; %d c'erano gia'.\n", $res['new'], $res['files'], $res['dup']);
  if (!$res['graph']) echo "Indicizzazione non completata: ci riprova la manutenzione notturna.\n";
} catch (Throwable $e) {
  fwrite(STDERR, 'errore: ' . $e->getMessage() . "\n");
  exit(1);
}
