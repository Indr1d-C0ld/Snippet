<?php
declare(strict_types=1);

/**
 * snippet - ritrovare: filtri del diario, ricerche salvate, tag, persone,
 * temi, note e statistiche. Le usano le pagine del sito e l'app (app.php),
 * cosi' le due danno sempre le stesse risposte.
 */

require_once __DIR__ . '/lib_nlp.php';

/** Filtri del diario. */
const FILTERS = [   // parametro => [nome, icona, condizione SQL]
  'pinned'   => ['Fissate',      'spillo',   'e.pinned = 1'],
  'photo'    => ['Con foto',     'foto',     "EXISTS (SELECT 1 FROM attachments a WHERE a.entry_id = e.id AND a.kind = 'photo')"],
  'audio'    => ['Con audio',    'voce',     "EXISTS (SELECT 1 FROM attachments a WHERE a.entry_id = e.id AND a.kind IN ('voice', 'audio'))"],
  'archived' => ['Archiviate',   'archivio', 'e.archived = 1'],
];

/* ----------------------------  Ricerche salvate  ---------------------------- */

/** Ricerche salvate di un utente. */
function saved_all(SQLite3 $db, string $me): array {
  $st = $db->prepare('SELECT id, name, q FROM saved_searches WHERE owner=:o ORDER BY name COLLATE NOCASE');
  $st->bindValue(':o', $me, SQLITE3_TEXT);
  $out = [];
  $r = $st->execute();
  while ($x = $r->fetchArray(SQLITE3_ASSOC)) $out[] = $x;
  return $out;
}

/** Con un nome gia' usato, sostituisce. */
function saved_put(SQLite3 $db, string $me, string $name, string $q): void {
  $name = trim($name); $q = trim($q);
  if ($name === '' || $q === '') throw new RuntimeException('Nome e query sono obbligatori.');
  if (mb_strlen($name, 'UTF-8') > 80) throw new RuntimeException('Nome troppo lungo (max 80).');
  $st = $db->prepare("INSERT INTO saved_searches(owner, name, q) VALUES(:o,:n,:q)
                      ON CONFLICT(owner, name) DO UPDATE SET q = excluded.q, created_at = datetime('now')");
  $st->bindValue(':o', $me, SQLITE3_TEXT);
  $st->bindValue(':n', $name, SQLITE3_TEXT);
  $st->bindValue(':q', $q, SQLITE3_TEXT);
  $st->execute();
}

function saved_delete(SQLite3 $db, string $me, int $id): void {
  $st = $db->prepare('DELETE FROM saved_searches WHERE id=:i AND owner=:o');
  $st->bindValue(':i', $id, SQLITE3_INTEGER);
  $st->bindValue(':o', $me, SQLITE3_TEXT);
  $st->execute();
}

/* ----------------------------  Tag  ---------------------------- */

/** Tutti i tag, con quante voci e l'ultimo uso. */
function tags_all(SQLite3 $db, bool $by_name = false): array {
  $order = $by_name ? 't.name COLLATE NOCASE ASC' : 'c DESC, t.name COLLATE NOCASE ASC';

  $tags = [];
  $r = $db->query("
    SELECT t.id, t.name, t.kind,
           COUNT(DISTINCT et.entry_id) AS c,
           MAX(e.created_at) AS last_used
    FROM tags t
    LEFT JOIN entry_tags et ON et.tag_id = t.id
    LEFT JOIN entries e ON e.id = et.entry_id
    GROUP BY t.id
    ORDER BY $order
  ");
  while ($r && ($x = $r->fetchArray(SQLITE3_ASSOC))) $tags[] = $x;
  return $tags;
}

/** I tag che compaiono insieme a uno. */
function tag_with(SQLite3 $db, int $tid): array {
  $cooc = [];
  $r = $db->query("
    SELECT t2.name, COUNT(*) AS c
    FROM entry_tags et1
    JOIN entry_tags et2 ON et2.entry_id = et1.entry_id AND et2.tag_id <> et1.tag_id
    JOIN tags t2 ON t2.id = et2.tag_id
    WHERE et1.tag_id = $tid
    GROUP BY t2.name ORDER BY c DESC, t2.name LIMIT 25
  ");
  while ($r && ($x = $r->fetchArray(SQLITE3_ASSOC))) $cooc[] = $x;
  return $cooc;
}

/**
 * Rinominare = fondere nel nome nuovo (creato se serve): cosi' anche gli
 * #hashtag nel testo vengono riscritti e il vecchio nome diventa alias.
 * Ritorna ['id', 'name', 'merged' (esisteva gia'), 'n' (voci; null: niente da fare)].
 */
function tag_rename(SQLite3 $db, int $id, string $name, string $editor): array {
  $new = nlp_tag_normalize($name);
  $kind = (string)$db->querySingle('SELECT kind FROM tags WHERE id=' . $id);
  if ($kind === '' || $new === '') throw new RuntimeException('Il nuovo nome non è valido.');
  $target = (int)$db->querySingle("SELECT id FROM tags WHERE name='" . SQLite3::escapeString($new) . "'");
  $merged = $target > 0;
  if ($target === $id) return ['id' => $id, 'name' => $new, 'merged' => false, 'n' => null];
  if (!$merged) $target = nlp_tag_id($db, $new, $kind === 'auto' ? 'auto' : 'manual');
  $n = db_tx($db, static fn() => tag_merge($db, $id, $target, $editor));
  return ['id' => $target, 'name' => $new, 'merged' => $merged, 'n' => $n];
}

/** Due tag che non sono la stessa cosa ($pair: 'uno|altro'): non si propongono piu'. */
function tag_merge_dismiss(SQLite3 $db, string $pair): void {
  $list = json_decode((string)kv_get($db, 'tag_merge_dismissed', '[]'), true) ?: [];
  if ($pair !== '' && !in_array($pair, $list, true)) $list[] = $pair;
  kv_set($db, 'tag_merge_dismissed', json_encode(array_values($list), JSON_UNESCAPED_UNICODE));
}

/* ----------------------------  Persone  ---------------------------- */

/** Le persone, prima quelle che compaiono di piu'. */
function persons_all(SQLite3 $db): array {
  $people = [];
  $r = $db->query("SELECT p.id, p.name, p.aliases, COUNT(ep.entry_id) n, MAX(e.created_at) last
                   FROM persons p LEFT JOIN entry_persons ep ON ep.person_id = p.id
                   LEFT JOIN entries e ON e.id = ep.entry_id
                   GROUP BY p.id ORDER BY n DESC, p.name COLLATE NOCASE");
  while ($r && ($x = $r->fetchArray(SQLITE3_ASSOC))) $people[] = $x;
  return $people;
}

/** Nomi propri da confermare in tutto il diario: ['likely' => [nome => voci], 'other' => ...]. */
function person_candidates_all(SQLite3 $db): array {
  $persons = nlp_persons($db);
  $cand = [];
  $r = $db->query('SELECT id, title, body FROM entries');
  while ($r && ($x = $r->fetchArray(SQLITE3_ASSOC))) {
    foreach (nlp_person_candidates($db, (string)$x['title'] . "\n" . (string)$x['body'], $persons, 12) as $c) {
      $cand[$c] = ($cand[$c] ?? 0) + 1;
    }
  }
  $likely = $other = [];
  foreach ($cand as $c => $n) {
    if (nlp_is_likely_person((string)$c)) $likely[(string)$c] = $n; else $other[(string)$c] = $n;
  }
  arsort($likely); arsort($other);
  return ['likely' => $likely, 'other' => $other];
}

/** Con chi compare una persona, e di che cosa si parla: ['with' => ..., 'tags' => ...]. */
function person_detail(SQLite3 $db, int $pid): array {
  $with = [];
  $r = $db->query("SELECT p2.id, p2.name, COUNT(*) c FROM entry_persons a
                   JOIN entry_persons b ON b.entry_id = a.entry_id AND b.person_id <> a.person_id
                   JOIN persons p2 ON p2.id = b.person_id
                   WHERE a.person_id = $pid GROUP BY p2.id ORDER BY c DESC LIMIT 10");
  while ($r && ($x = $r->fetchArray(SQLITE3_ASSOC))) $with[] = $x;
  $tags = [];
  $r = $db->query("SELECT t.name, COUNT(*) c FROM entry_persons ep
                   JOIN entry_tags et ON et.entry_id = ep.entry_id JOIN tags t ON t.id = et.tag_id
                   WHERE ep.person_id = $pid GROUP BY t.id ORDER BY c DESC, t.name LIMIT 15");
  while ($r && ($x = $r->fetchArray(SQLITE3_ASSOC))) $tags[] = $x;
  return ['with' => $with, 'tags' => $tags];
}

/** Dopo, persons_reindex() e graph_rebuild(). */
function person_update(SQLite3 $db, int $id, string $name, string $aliases, string $note): void {
  $name = trim($name);
  if ($name === '') throw new RuntimeException('Il nome non può essere vuoto.');
  $q = $db->prepare('SELECT 1 FROM persons WHERE name = :n COLLATE NOCASE AND id <> :i');
  $q->bindValue(':n', $name, SQLITE3_TEXT); $q->bindValue(':i', $id, SQLITE3_INTEGER);
  if ($q->execute()->fetchArray()) throw new RuntimeException('C\'è già una persona con questo nome.');
  $st = $db->prepare('UPDATE persons SET name=:n, aliases=:a, note=:o WHERE id=:i');
  $st->bindValue(':n', $name, SQLITE3_TEXT);
  $st->bindValue(':a', implode(', ', array_filter(array_map('trim', explode(',', $aliases)))), SQLITE3_TEXT);
  $st->bindValue(':o', trim($note) ?: null, SQLITE3_TEXT);
  $st->bindValue(':i', $id, SQLITE3_INTEGER);
  $st->execute();
}

/** Toglie una persona e non la ripropone piu'; le voci restano. Ritorna il nome. */
function person_remove(SQLite3 $db, int $id): string {
  $n = (string)$db->querySingle('SELECT name FROM persons WHERE id=' . $id);
  $db->exec('DELETE FROM persons WHERE id=' . $id);
  if ($n !== '') person_ignore($db, $n);
  return $n;
}

/* ----------------------------  Temi  ---------------------------- */

/** I temi, prima quelli con voci recenti: [id => riga]. */
function themes_all(SQLite3 $db): array {
  $themes = [];
  $r = $db->query("SELECT c.id, c.label, c.size, c.terms, MIN(e.created_at) first, MAX(e.created_at) last,
                     SUM(e.created_at >= datetime('now', '-14 days')) recent
                   FROM clusters c JOIN entries e ON e.cluster = c.id
                   GROUP BY c.id ORDER BY recent DESC, c.size DESC, last DESC");
  while ($r && ($x = $r->fetchArray(SQLITE3_ASSOC))) $themes[(int)$x['id']] = $x;
  return $themes;
}

function theme_detail(SQLite3 $db, int $tid): array {
  $out = ['entries' => [], 'persons' => [], 'tags' => []];
  $r = $db->query("SELECT id, slug, title, body, created_at FROM entries WHERE cluster = $tid ORDER BY created_at DESC");
  while ($r && ($x = $r->fetchArray(SQLITE3_ASSOC))) $out['entries'][] = $x;
  $r = $db->query("SELECT p.id, p.name, COUNT(*) c FROM entry_persons ep JOIN persons p ON p.id = ep.person_id
                   JOIN entries e ON e.id = ep.entry_id WHERE e.cluster = $tid GROUP BY p.id ORDER BY c DESC");
  while ($r && ($x = $r->fetchArray(SQLITE3_ASSOC))) $out['persons'][] = $x;
  $r = $db->query("SELECT t.name, COUNT(*) c FROM entry_tags et JOIN tags t ON t.id = et.tag_id
                   JOIN entries e ON e.id = et.entry_id WHERE e.cluster = $tid
                   GROUP BY t.id HAVING c >= 2 ORDER BY c DESC, t.name LIMIT 15");
  while ($r && ($x = $r->fetchArray(SQLITE3_ASSOC))) $out['tags'][] = $x;
  return $out;
}

/* ----------------------------  Note  ---------------------------- */

function note_add(SQLite3 $db, int $entry_id, string $note, string $author): int {
  $st = $db->prepare('INSERT INTO notes(entry_id, note, author) VALUES(:e,:n,:a)');
  $st->bindValue(':e', $entry_id, SQLITE3_INTEGER);
  $st->bindValue(':n', $note, SQLITE3_TEXT);
  $st->bindValue(':a', $author, SQLITE3_TEXT);
  $st->execute();
  return (int)$db->lastInsertRowID();
}

function note_edit(SQLite3 $db, int $id, string $note): void {
  $st = $db->prepare("UPDATE notes SET note=:n, updated_at=datetime('now') WHERE id=:id");
  $st->bindValue(':n', $note, SQLITE3_TEXT);
  $st->bindValue(':id', $id, SQLITE3_INTEGER);
  $st->execute();
}

/* ----------------------------  Statistiche  ---------------------------- */

/** I numeri della pagina Statistiche. */
function stats_data(SQLite3 $db): array {
  /* ---------- totali ---------- */
  $tot = [
    'entries'   => (int)$db->querySingle('SELECT COUNT(*) FROM entries WHERE archived=0'),
    'archived'  => (int)$db->querySingle('SELECT COUNT(*) FROM entries WHERE archived=1'),
    'words'     => (int)$db->querySingle('SELECT COALESCE(SUM(word_count),0) FROM entries WHERE archived=0'),
    'chars'     => (int)$db->querySingle('SELECT COALESCE(SUM(char_count),0) FROM entries WHERE archived=0'),
    'tags_m'    => (int)$db->querySingle("SELECT COUNT(*) FROM tags WHERE kind='manual'"),
    'tags_a'    => (int)$db->querySingle("SELECT COUNT(*) FROM tags WHERE kind='auto'"),
    'links'     => (int)$db->querySingle('SELECT COUNT(*) FROM links'),
    'notes'     => (int)$db->querySingle('SELECT COUNT(*) FROM notes'),
    'attach'    => (int)$db->querySingle('SELECT COUNT(*) FROM attachments'),
  ];
  $avg_words = $tot['entries'] > 0 ? round($tot['words'] / $tot['entries'], 1) : 0;

  $sources = [];
  $r = $db->query("SELECT source, COUNT(*) c FROM entries WHERE archived=0 GROUP BY source ORDER BY c DESC");
  while ($r && ($x = $r->fetchArray(SQLITE3_ASSOC))) $sources[(string)$x['source']] = (int)$x['c'];

  /* ---------- serie temporale (aggregata in PHP nel fuso locale) ---------- */
  $days = [];      // 'Y-m-d' locale => n
  $months = [];    // 'Y-m' locale => n
  $heat = array_fill(1, 7, array_fill(0, 24, 0)); // [weekday 1..7][hour 0..23]
  $r = $db->query('SELECT created_at FROM entries WHERE archived=0');
  while ($r && ($x = $r->fetchArray(SQLITE3_ASSOC))) {
    try {
      $dt = new DateTime((string)$x['created_at'], new DateTimeZone('UTC'));
      $dt->setTimezone(tzobj());
    } catch (Throwable $e) { continue; }
    $d = $dt->format('Y-m-d');
    $days[$d] = ($days[$d] ?? 0) + 1;
    $m = $dt->format('Y-m');
    $months[$m] = ($months[$m] ?? 0) + 1;
    $heat[(int)$dt->format('N')][(int)$dt->format('G')]++;
  }
  ksort($days);
  ksort($months);

  /* streak sui giorni locali con almeno una voce */
  $dset = array_keys($days);
  $active_days = count($dset);
  $first_day = $dset[0] ?? null;
  $today = (new DateTime('now', tzobj()))->format('Y-m-d');
  $yest  = (new DateTime('now', tzobj()))->modify('-1 day')->format('Y-m-d');

  $longest = 0; $run = 0; $prev = null;
  foreach ($dset as $d) {
    if ($prev !== null && (new DateTime($prev))->modify('+1 day')->format('Y-m-d') === $d) {
      $run++;
    } else {
      $run = 1;
    }
    if ($run > $longest) $longest = $run;
    $prev = $d;
  }
  $current = 0;
  if ($dset) {
    $last = end($dset);
    if ($last === $today || $last === $yest) {
      $current = 1;
      $cursor = $last;
      while (true) {
        $p = (new DateTime($cursor))->modify('-1 day')->format('Y-m-d');
        if (isset($days[$p])) { $current++; $cursor = $p; } else break;
      }
    }
  }

  /* ---------- ultimi 12 mesi ---------- */
  $m12 = [];
  $cur = new DateTime('first day of this month', tzobj());
  for ($i = 11; $i >= 0; $i--) {
    $k = (clone $cur)->modify("-$i month")->format('Y-m');
    $m12[$k] = $months[$k] ?? 0;
  }
  $m12max = max(1, ...array_values($m12));

  /* ---------- top tag manuali ---------- */
  $toptags = [];
  $r = $db->query("
    SELECT t.name, COUNT(DISTINCT et.entry_id) c
    FROM tags t JOIN entry_tags et ON et.tag_id = t.id
    WHERE t.kind='manual'
    GROUP BY t.id ORDER BY c DESC, t.name LIMIT 15
  ");
  while ($r && ($x = $r->fetchArray(SQLITE3_ASSOC))) $toptags[] = $x;
  $ttmax = $toptags ? max(1, ...array_map(fn($t) => (int)$t['c'], $toptags)) : 1;

  /* ---------- hub (grado piu' alto) ---------- */
  $hubs = [];
  $r = $db->query("
    SELECT e.id, e.slug, e.title, e.body, COUNT(*) deg
    FROM (SELECT src_id id FROM links UNION ALL SELECT dst_id FROM links) l
    JOIN entries e ON e.id = l.id
    WHERE e.archived=0
    GROUP BY e.id ORDER BY deg DESC, e.created_at DESC LIMIT 10
  ");
  while ($r && ($x = $r->fetchArray(SQLITE3_ASSOC))) $hubs[] = $x;

  /* ---------- orfane (nessun arco) ---------- */
  $r = $db->query("
    SELECT e.id, e.slug, e.title, e.body, e.created_at
    FROM entries e
    WHERE e.archived=0
      AND e.id NOT IN (SELECT src_id FROM links UNION SELECT dst_id FROM links)
    ORDER BY e.created_at DESC
  ");
  $orphans = [];
  while ($r && ($x = $r->fetchArray(SQLITE3_ASSOC))) $orphans[] = $x;

  /* ---------- vocabolario ---------- */
  $vocab = [];
  $r = $db->query('SELECT term, SUM(freq) f, COUNT(*) docs FROM entry_keywords GROUP BY term ORDER BY f DESC, docs DESC LIMIT 40');
  while ($r && ($x = $r->fetchArray(SQLITE3_ASSOC))) $vocab[] = $x;
  $vmax = $vocab ? max(1, ...array_map(fn($v) => (int)$v['f'], $vocab)) : 1;

  /* ---------- umore e luoghi ---------- */
  $moods = array_fill(1, 5, 0);
  $weekm = $wdm = [];         // lunedi' della settimana => [somma, n]; giorno 1..7 => [somma, n]
  $r = $db->query('SELECT mood, created_at FROM entries WHERE archived = 0 AND mood IS NOT NULL');
  while ($x = $r->fetchArray(SQLITE3_ASSOC)) {
    $m = (int)$x['mood'];
    $moods[$m]++;
    $d = new DateTime(local_ymd((string)$x['created_at']));
    $wd = (int)$d->format('N');
    $wk = $d->modify('monday this week')->format('Y-m-d');
    $weekm[$wk] = [($weekm[$wk][0] ?? 0) + $m, ($weekm[$wk][1] ?? 0) + 1];
    $wdm[$wd] = [($wdm[$wd][0] ?? 0) + $m, ($wdm[$wd][1] ?? 0) + 1];
  }
  $nmood = array_sum($moods);
  $avgmood = $nmood ? array_sum(array_map(static fn($k, $n) => $k * $n, array_keys($moods), $moods)) / $nmood : 0;
  $with = [];                 // tag, persone e luoghi in almeno tre voci con l'umore
  foreach (['tag' => 'SELECT t.name, e.mood FROM entries e JOIN entry_tags x ON x.entry_id = e.id AND x.auto = 0 JOIN tags t ON t.id = x.tag_id',
            'persona' => 'SELECT p.name, e.mood FROM entries e JOIN entry_persons x ON x.entry_id = e.id JOIN persons p ON p.id = x.person_id',
            'luogo' => "SELECT e.place AS name, e.mood FROM entries e"] as $k => $sql) {
    $r = $db->query("SELECT name, COUNT(*) n, AVG(mood) a FROM ($sql WHERE e.archived = 0 AND e.mood IS NOT NULL) WHERE name <> '' GROUP BY name HAVING n >= 3");
    while ($x = $r->fetchArray(SQLITE3_ASSOC)) $with[] = $x + ['kind' => $k];
  }
  usort($with, static fn($a, $b) => $b['a'] <=> $a['a'] ?: $b['n'] <=> $a['n']);
  if (count($with) > 12) $with = array_merge(array_slice($with, 0, 6), array_slice($with, -6));
  $places = places_list($db, 15);
  $heatmax = 0;
  foreach ($heat as $row) foreach ($row as $v) if ($v > $heatmax) $heatmax = $v;
  return compact('tot', 'avg_words', 'sources', 'days', 'heat', 'heatmax', 'active_days', 'first_day', 'longest', 'current', 'm12', 'm12max',
                 'toptags', 'ttmax', 'hubs', 'orphans', 'vocab', 'vmax', 'moods', 'weekm', 'wdm', 'nmood', 'avgmood', 'with', 'places');
}
