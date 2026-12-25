<?php
declare(strict_types=1);

/**
 * snippet - umore e luogo di una voce.
 *
 * Stanno nel testo grezzo, come la data e i tag, in due direttive:
 *   !umore: bene                    1-5, oppure pessimo, giu', cosi' cosi', bene, ottimo
 *   !luogo: Casa (45.4642, 9.1900)  nome, coordinate, o entrambi
 * Le colonne di `entries` ne sono una copia per cercare e contare. Cosi'
 * cronologia, cestino, modifiche dal bot ed esportazione li seguono da soli.
 *
 * Le coordinate non vanno mai a servizi esterni: il nome di un luogo lo si
 * scrive una volta, e da li' in poi snippet lo riconosce dalla vicinanza.
 */

const MOODS = [1 => 'pessimo', 2 => 'giù', 3 => 'così così', 4 => 'bene', 5 => 'ottimo'];
const PLACE_MAX = 80;
const PLACE_NEAR = 200;      // metri entro cui e' lo stesso luogo

/** '4', 'bene', 'cosi cosi', 🙂 -> 1..5, o null. */
function mood_parse(string $v): ?int {
  $v = trim($v);
  if (preg_match('/^[1-5]$/', $v)) return (int)$v;
  $emoji = ['😞' => 1, '🙁' => 2, '😐' => 3, '🙂' => 4, '😄' => 5];
  if (isset($emoji[$v])) return $emoji[$v];
  $plain = static fn(string $s) => trim((string)preg_replace('/[^a-z]+/', ' ',
    strtr(mb_strtolower($s, 'UTF-8'), ['ù' => 'u', 'ú' => 'u', 'ì' => 'i', 'í' => 'i'])));
  foreach (MOODS as $n => $name) if ($plain($name) === $plain($v)) return $n;
  return null;
}

/** 'Casa (45.4642, 9.19)' -> ['name', 'lat', 'lon'], o null se non dice niente. */
function place_parse(string $v): ?array {
  $v = trim(preg_replace('/\s+/u', ' ', $v) ?? $v);
  $lat = $lon = null;
  if (preg_match('/^(.*?)\s*\(?\s*(-?\d{1,2}(?:\.\d+)?)\s*,\s*(-?\d{1,3}(?:\.\d+)?)\s*\)?$/u', $v, $m)
      && abs((float)$m[2]) <= 90 && abs((float)$m[3]) <= 180) {
    // quattro decimali, una decina di metri: basta a riconoscere un luogo
    [$v, $lat, $lon] = [trim($m[1]), round((float)$m[2], 4), round((float)$m[3], 4)];
  }
  $v = mb_substr($v, 0, PLACE_MAX, 'UTF-8');
  return $v === '' && $lat === null ? null : ['name' => $v, 'lat' => $lat, 'lon' => $lon];
}

function place_coords(array $p): string {
  return $p['lat'] === null ? '' : sprintf('%.4F, %.4F', $p['lat'], $p['lon']);
}

/** Come si scrive nella direttiva. */
function place_text(array $p): string {
  $c = place_coords($p);
  return $p['name'] === '' ? $c : $p['name'] . ($c !== '' ? " ($c)" : '');
}

function geo_distance(float $a, float $b, float $c, float $d): float {
  $x = deg2rad($d - $b) * cos(deg2rad(($a + $c) / 2));
  return 6371000 * hypot($x, deg2rad($c - $a));
}

/** Nome del luogo gia' usato piu' vicino a queste coordinate, o null. */
function place_near(SQLite3 $db, float $lat, float $lon): ?string {
  $best = null; $min = PLACE_NEAR;
  $st = $db->prepare("SELECT place, lat, lon FROM entries WHERE lat BETWEEN :a AND :b AND place <> '' GROUP BY place, lat, lon");
  $st->bindValue(':a', $lat - 0.01); $st->bindValue(':b', $lat + 0.01);
  $r = $st->execute();
  while ($x = $r->fetchArray(SQLITE3_ASSOC)) {
    if (preg_match('/^-?\d+\.\d+, -?\d+\.\d+$/', (string)$x['place'])) continue;   // mai battezzato
    $d = geo_distance($lat, $lon, (float)$x['lat'], (float)$x['lon']);
    if ($d <= $min) { $min = $d; $best = (string)$x['place']; }
  }
  return $best;
}

/** Testo scritto a mano o ricevuto -> luogo, col nome riconosciuto dalla vicinanza. */
function place_resolve(SQLite3 $db, string $v): ?array {
  $p = place_parse($v);
  if ($p !== null && $p['name'] === '') $p['name'] = place_near($db, $p['lat'], $p['lon']) ?? '';
  return $p;
}

/** Luoghi usati, dal piu' frequente. */
function places_list(SQLite3 $db, int $max = 200): array {
  $out = [];
  $r = $db->query("SELECT place, COUNT(*) n, MAX(created_at) last FROM entries
                   WHERE place <> '' AND archived = 0 GROUP BY place COLLATE NOCASE ORDER BY n DESC, last DESC LIMIT $max");
  while ($x = $r->fetchArray(SQLITE3_ASSOC)) $out[] = $x;
  return $out;
}

/**
 * Scrive, cambia o toglie ($value null) una direttiva del testo grezzo:
 * una sola per tipo, in fondo.
 */
function raw_directive(string $raw, string $key, ?string $value): string {
  $re = '/^[ \t]*!' . preg_quote($key, '/') . ':[^\n]*(?:\n|$)/miu';
  if ($value !== null && preg_match_all($re, $raw, $m) === 1
      && trim((string)preg_replace('/^[^:]*:/', '', $m[0][0])) === $value) return $raw;
  $out = preg_replace($re, '', str_replace("\r\n", "\n", $raw)) ?? $raw;
  if ($out !== $raw) $out = rtrim($out);
  if ($value === null) return $out;
  $last = strrchr("\n" . rtrim($out), "\n");
  return trim($out) === '' ? "!$key: $value"
    : rtrim($out) . (preg_match('/^\n!(umore|luogo):/u', (string)$last) ? "\n" : "\n\n") . "!$key: $value";
}

/** Umore e luogo nel testo grezzo. Chiavi assenti in $meta: non si toccano; '' = si tolgono. */
function raw_put_meta(SQLite3 $db, string $raw, array $meta): string {
  if (isset($meta['mood'])) {
    $n = mood_parse((string)$meta['mood']);
    if ($n === null && trim((string)$meta['mood']) !== '') throw new RuntimeException('Umore non riconosciuto: ' . $meta['mood']);
    $raw = raw_directive($raw, 'umore', $n === null ? null : MOODS[$n]);
  }
  if (isset($meta['place'])) {
    $p = place_resolve($db, (string)$meta['place']);
    $raw = raw_directive($raw, 'luogo', $p === null ? null : place_text($p));
  }
  return $raw;
}

/** Testo della voce: quello vero o, se ci sono solo umore e luogo, una riga che lo dice. */
function entry_body(array $d, string $raw): string {
  if ($d['body'] !== '') return $d['body'];
  $x = [];
  if ($d['mood'] !== null) $x[] = 'Umore: ' . MOODS[$d['mood']];
  if ($d['place'] !== null) $x[] = 'Luogo: ' . ($d['place']['name'] !== '' ? $d['place']['name'] : place_coords($d['place']));
  return $x ? implode("\n", $x) : trim($raw);
}

/** Scelta dell'umore: cinque facce e "non indicato". */
function mood_field(int $value = 0): void { ?>
  <fieldset class="umore">
    <legend class="meta">Umore</legend>
    <label title="non indicato"><input type="radio" name="mood" value=""<?= $value ? '' : ' checked' ?>><span><b aria-hidden="true">–</b><i>non indicato</i></span></label>
    <?php foreach (MOODS as $n => $name): ?>
      <label title="<?=h($name)?>"><input type="radio" name="mood" value="<?=$n?>"<?= $value === $n ? ' checked' : '' ?>><span><?=icon('umore' . $n, 2)?><i><?=h($name)?></i></span></label>
    <?php endforeach; ?>
  </fieldset>
<?php }

/** Campo del luogo, con quelli gia' usati e il pulsante della posizione (assets/app.js). */
function place_field(SQLite3 $db, string $value = ''): void { ?>
  <div class="luogo">
    <input name="place" aria-label="Luogo" maxlength="140" value="<?=h($value)?>" list="luoghi" autocomplete="off" placeholder="Luogo">
    <button type="button" class="btn" data-geo hidden><?=icon('luogo')?> Dove sono</button>
    <datalist id="luoghi"><?php foreach (places_list($db) as $p): ?><option value="<?=h((string)$p['place'])?>"><?php endforeach; ?></datalist>
  </div>
<?php }

/** Umore e luogo accanto ai dati di una voce. $x: riga di entries. */
function meta_badges(array $x): string {
  $s = '';
  if (!empty($x['mood'])) {
    $m = MOODS[(int)$x['mood']];
    $s .= ' <a href="search.php?q=' . h(rawurlencode('umore:' . (int)$x['mood'])) . '" title="umore: ' . h($m) . '">' . icon('umore' . (int)$x['mood']) . ' ' . h($m) . '</a>';
  }
  if ((string)($x['place'] ?? '') !== '') {
    $s .= ' <a href="search.php?q=' . h(rawurlencode('luogo:"' . $x['place'] . '"')) . '">' . icon('luogo') . ' ' . h((string)$x['place']) . '</a>';
  }
  return $s;
}
