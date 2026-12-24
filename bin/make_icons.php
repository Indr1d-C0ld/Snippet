#!/usr/bin/env php
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("solo da riga di comando\n"); }

/**
 * Genera le icone PWA di snippet in webapp/assets/, dal quaderno in pixel art
 * di webapp/lib_icons.php. Non servono estensioni oltre a zlib.
 *   php bin/make_icons.php
 */

require (is_dir(dirname(__DIR__) . '/webapp') ? dirname(__DIR__) . '/webapp' : dirname(__DIR__)) . '/lib_icons.php';
$OUT = dirname((new ReflectionFunction('icon'))->getFileName()) . '/assets';

/** PNG quadrato: il disegno, ingrandito $scale volte, al centro della carta. */
function icon_png(string $name, int $size, int $scale): string {
  $rgb = ['.' => "\xfb\xfc\xfd", '#' => "\x1a\x23\x50", '+' => "\xc4\x21\x3d", 'o' => "\xa6\xb4\xd4"];
  $pad = intdiv($size - 16 * $scale, 2);
  $blank = "\0" . str_repeat($rgb['.'], $size);
  $img = str_repeat($blank, $pad);
  foreach (ICONS[$name] as $row) {
    $line = "\0" . str_repeat($rgb['.'], $pad);
    foreach (str_split($row) as $c) $line .= str_repeat($rgb[$c], $scale);
    $img .= str_repeat($line . str_repeat($rgb['.'], $size - $pad - 16 * $scale), $scale);
  }
  $img .= str_repeat($blank, $size - $pad - 16 * $scale);
  $chunk = static fn(string $t, string $d) => pack('N', strlen($d)) . $t . $d . pack('N', crc32($t . $d));
  return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $size, $size, 8, 2, 0, 0, 0))
    . $chunk('IDAT', gzcompress($img, 9)) . $chunk('IEND', '');
}

foreach (['icon-512' => [512, 26], 'icon-192' => [192, 10], 'icon-maskable-512' => [512, 18]] as $file => [$size, $scale]) {
  if (file_put_contents("$OUT/$file.png", icon_png('diario', $size, $scale)) === false) { fwrite(STDERR, "scrittura fallita: $OUT/$file.png\n"); exit(1); }
  echo "  $OUT/$file.png\n";
}
