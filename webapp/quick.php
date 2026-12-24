<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';
require __DIR__ . '/lib_nlp.php';
require __DIR__ . '/lib_search.php';
require __DIR__ . '/nav.php';
require __DIR__ . '/lib_view.php';

/**
 * Risultati della ricerca rapida (assets/app.js), mentre si scrive: sezioni,
 * tag, persone, voci. In POST perche' le parole cercate nel diario non
 * finiscano nei log del webserver. Solo lettura.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (auth_user() === null) { echo json_encode(['ok' => false, 'login' => true, 'items' => []]); exit; }
session_write_close();

$q = mb_substr(trim((string)($_POST['q'] ?? '')), 0, 200, 'UTF-8');
$db = db_ro();
$items = [];
$low = mb_strtolower($q, 'UTF-8');

if ($q === '') {
  $r = $db->query('SELECT * FROM entries WHERE archived = 0 ORDER BY created_at DESC LIMIT 6');
  while ($r && ($x = $r->fetchArray(SQLITE3_ASSOC))) {
    $items[] = ['group' => 'Ultime voci', 'title' => entry_title($x), 'date' => fmt_dt((string)$x['created_at'], false), 'url' => entry_url($x)];
  }
} else {
  foreach (SECTIONS as [$url, $label]) {
    if (mb_strlen($low, 'UTF-8') > 1 && str_starts_with(mb_strtolower($label, 'UTF-8'), $low)) $items[] = ['group' => 'Sezioni', 'title' => $label, 'url' => $url];
  }
  $like = addcslashes(ltrim($low, '#'), '%_\\') . '%';
  $find = static function (string $sql) use ($db, $like): array {
    $st = $db->prepare($sql);
    $st->bindValue(':q', $like, SQLITE3_TEXT);
    $out = [];
    $r = $st->execute();
    while ($x = $r->fetchArray(SQLITE3_ASSOC)) $out[] = $x;
    return $out;
  };
  $n = static fn(int $c) => $c === 1 ? '1 voce' : "$c voci";
  foreach ($find("SELECT t.name, COUNT(*) c FROM tags t JOIN entry_tags et ON et.tag_id = t.id
                  WHERE t.name LIKE :q ESCAPE '\\' GROUP BY t.id ORDER BY c DESC, t.name LIMIT 4") as $x) {
    $items[] = ['group' => 'Tag', 'title' => '#' . $x['name'], 'text' => $n((int)$x['c']), 'url' => 'tags.php?tag=' . rawurlencode((string)$x['name'])];
  }
  foreach ($find("SELECT p.id, p.name, COUNT(ep.entry_id) c FROM persons p LEFT JOIN entry_persons ep ON ep.person_id = p.id
                  WHERE p.name LIKE :q ESCAPE '\\' GROUP BY p.id ORDER BY c DESC, p.name LIMIT 3") as $x) {
    $items[] = ['group' => 'Persone', 'title' => (string)$x['name'], 'text' => $n((int)$x['c']), 'url' => 'people.php?id=' . (int)$x['id']];
  }
  // l'ultima parola e' ancora in corso: si cerca come inizio di parola.
  // Filtri (tag:...) e virgolette passano come nella ricerca completa.
  $words = preg_split('/[^\p{L}\p{N}]+/u', $q, -1, PREG_SPLIT_NO_EMPTY) ?: [];
  $full = preg_match('/[:"*]/', $q) ? $q : ($words ? implode(' ', array_map(static fn($w) => '"' . $w . '"', $words)) . '*' : '');
  if ($full !== '') {
    foreach (search_run($db, $full, 'parole', 1, 8)['items'] as $x) {
      $items[] = ['group' => 'Voci', 'title' => entry_title($x), 'date' => fmt_dt((string)$x['created_at'], false),
                  'text' => trim(preg_replace('/\s+/u', ' ', str_replace(["\x02", "\x03"], '', (string)$x['snip'])) ?? ''), 'url' => entry_url($x)];
    }
  }
}
echo json_encode(['ok' => true, 'items' => $items], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
