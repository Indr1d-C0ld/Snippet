<?php
declare(strict_types=1);

/* Umore, luogo, modelli, domanda del giorno, importazione. */

require_once $WEB . '/lib_prompts.php';
require_once $WEB . '/lib_search.php';
require_once $WEB . '/lib_export.php';
require_once $WEB . '/lib_import.php';

/** Cartella temporanea con questi file. */
function tree(array $files): string {
  static $n = 0;
  $d = dirname((string)cfg()['db_path']) . '/albero' . (++$n);
  foreach ($files as $p => $c) {
    if (!is_dir(dirname("$d/$p"))) mkdir(dirname("$d/$p"), 0775, true);
    file_put_contents("$d/$p", $c);
  }
  return $d;
}

function erow(SQLite3 $db, string $where): array {
  return $db->querySingle("SELECT * FROM entries WHERE $where", true) ?: [];
}

const PNG1 = "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89\x00\x00\x00\rIDATx\x9cc\xf8\xcf\xc0\xf0\x1f\x00\x05\x00\x01\xff\x89\x99=\x1d\x00\x00\x00\x00IEND\xaeB`\x82";

group('umore e luogo: lettura', function () {
  foreach (['4' => 4, 'Bene' => 4, 'giu' => 2, "giu'" => 2, 'così così' => 3, 'cosi cosi' => 3, '😄' => 5, '6' => null, 'boh' => null] as $k => $v) {
    eq(mood_parse((string)$k), $v, "umore «{$k}»");
  }
  eq(place_parse('Casa (45.46421, 9.19)'), ['name' => 'Casa', 'lat' => 45.4642, 'lon' => 9.19], 'nome e coordinate');
  eq(place_parse('45.4, -9.1')['lon'], -9.1, 'solo coordinate');
  eq(place_parse('Via Roma, 12')['name'], 'Via Roma, 12', 'un indirizzo non e\' una coordinata');
  eq(place_parse('Bar 200, 300')['lat'], null, 'numeri fuori scala: e\' un nome');
  eq(place_parse('  '), null, 'vuoto');
});

group('umore e luogo: nelle voci', function () {
  $db = fresh_db();
  $a = save($db, 'A pranzo dai miei', ['mood' => '4', 'place' => 'Casa (45.4642, 9.1900)']);
  $e = erow($db, "id=$a");
  eq($e['raw'], "A pranzo dai miei\n\n!umore: bene\n!luogo: Casa (45.4642, 9.1900)", 'stanno nel testo grezzo');
  eq([$e['body'], $e['mood'], $e['place']], ['A pranzo dai miei', 4, 'Casa'], 'e nelle colonne, non nel corpo');
  $b = save($db, 'Di nuovo qui', ['place' => '45.4643, 9.1901']);
  eq(erow($db, "id=$b")['place'], 'Casa', 'luogo riconosciuto dalla vicinanza');
  $c = save($db, '', ['mood' => '2']);
  eq(erow($db, "id=$c")['body'], 'Umore: giù', 'voce di solo umore');
  entry_update($db, $a, raw_put_meta($db, $e['raw'], ['mood' => '']), 'admin');
  $e = erow($db, "id=$a");
  eq([$e['mood'], $e['place'], $e['raw']], [null, 'Casa', "A pranzo dai miei\n\n!luogo: Casa (45.4642, 9.1900)"], 'tolto l\'umore, il luogo resta');
  entry_append($db, $a, 'Aggiunta dopo', 'admin');
  eq(erow($db, "id=$a")['place'], 'Casa', 'il luogo resta anche aggiungendo testo');
  save($db, "In viaggio\n!umore: 5\n!luogo: Mare di Gela");
  $n = static fn(string $q) => search_run($db, $q)["total"];
  eq($n('umore:giù'), 1, 'cerca per umore');
  eq($n('umore:4-5'), 1, 'per intervallo');
  eq($n('luogo:casa'), 2, 'per luogo');
  eq($n('luogo:"mare di"'), 1, 'luogo di piu\' parole');
  try { raw_put_meta($db, 'x', ['mood' => 'boh']); check(false, 'umore sconosciuto rifiutato'); }
  catch (RuntimeException $x) { check(true, 'umore sconosciuto rifiutato'); }
  $md = export_entry_md(array_values(array_filter(export_entries($db), static fn($x) => (int)$x['id'] === $a))[0]);
  check(str_contains($md, 'place:') && str_contains($md, 'location: [45.4642, 9.1900]'), 'esportati nei metadati');
});

group('modelli', function () {
  $db = fresh_db();
  eq(count(templates_list($db)), count(TEMPLATES_DEFAULT), 'quelli di serie ci sono');
  check(!preg_match('/\{(giorno|data|ora)\}/', template_fill('{giorno} {data} {ora}')), 'segnaposto riempiti');
  $id = template_save($db, 0, 'Mio', "## Uno\n");
  try { template_save($db, 0, 'mio', 'x'); check(false, 'nome doppio rifiutato'); } catch (RuntimeException $e) { check(true, 'nome doppio rifiutato'); }
  template_save($db, $id, 'Mio nuovo', 'testo');
  check(in_array('Mio nuovo', array_column(templates_list($db), 'name'), true), 'rinominato');
  templates_seed($db);
  eq(count(templates_list($db)), count(TEMPLATES_DEFAULT) + 1, 'rimettere quelli di serie non fa doppioni');
});

group('domanda del giorno', function () {
  $db = fresh_db();
  $q = question_today($db);
  eq(question_today($db), $q, 'la stessa per tutto il giorno');
  check(question_today($db, true) !== $q, 'un\'altra a richiesta');
  $all = questions_all($db);
  check(max(array_map(static fn($x) => mb_strlen($x, 'UTF-8'), $all)) <= QUESTION_MAX, 'stanno in un titolo');
  eq(count($all), count(array_unique($all)), 'nessuna ripetuta');
  $seen = [];
  kv_set($db, 'question.used', null); kv_set($db, 'question.today', null);
  for ($i = 0; $i < count($all); $i++) $seen[question_today($db, true)] = 1;
  eq(count($seen), count($all), 'passano tutte prima di ripetersi');
  question_add($db, 'La mia?');
  kv_set($db, 'question.standard', '0');
  eq(questions_all($db), ['La mia?'], 'solo le proprie');
  eq(question_today($db, true), 'La mia?', 'una sola domanda: si ripete');
  save($db, 'Sì', ['title' => 'La mia?']);
  eq(count(question_answers($db, 'La mia?')), 1, 'ritrova le risposte');
});

group('importazione: date e metadati', function () {
  eq(import_date('2024-07-01T10:30:00Z'), '2024-07-01 10:30:00', 'ISO UTC');
  eq(import_date('2024-07-01T10:30:00+02:00'), '2024-07-01 08:30:00', 'con fuso');
  eq(import_date('01/07/2024 10:30'), '2024-07-01 08:30:00', 'italiana, ora di Roma');
  eq(import_date('[[2024-07-01]]'), '2024-07-01 10:00:00', 'senza ora: mezzogiorno');
  eq(import_date('2024-02-31'), null, 'giorno che non esiste');
  eq(import_name_date('Diario/2024-07-01 Gita al lago.md'), ['2024-07-01 10:00:00', 'Gita al lago'], 'data e titolo dal nome');
  eq(import_name_date('20240701.md')[0], '2024-07-01 10:00:00', 'compatta');
  eq(import_name_date('2024/07/01.md')[0], '2024-07-01 10:00:00', 'dalle cartelle');
  eq(import_name_date('Ricetta 12.md'), null, 'nessuna data');
  [$fm, $b] = import_front_matter("---\ntitle: \"Uno: due\"\ntags: [a, \"b c\"]\nalias:\n  - x\n  - y\nvuoto:\n---\nCorpo");
  eq([$fm['title'], $fm['tags'], $fm['alias'], $b], ['Uno: due', ['a', 'b c'], ['x', 'y'], 'Corpo'], 'front matter');
  eq(import_front_matter("Testo\n---\naltro")[0], [], 'una riga di trattini non e\' front matter');
  eq([import_path('a/../../etc/x.md'), import_path('.obsidian/app.json'), import_path('./a//b.md')], [null, null, 'a/b.md'], 'percorsi');
});

group('importazione: vault di Obsidian', function () {
  $db = fresh_db();
  $d = tree([
    '.obsidian/app.json' => '{}',
    'Diario/2024-07-01.md' => "---\ntags: [estate, viaggi/lago]\nmood: bene\nplace: Lago\nlocation: [45.9, 9.3]\nmeteo: sole\n---\n# Gita\n\nCon ![[foto.png|300]] e poi [[Idee|una idea]].\n- [ ] tornare\n",
    'Idee.md' => "Torna a [la gita](Diario/2024-07-01.md), vedi [[Mai scritta]] e [sito](https://example.org/a). #lavoro/progetti",
    'Vuota.md' => "\n",
    'img/foto.png' => PNG1,
    'img/inutile.png' => PNG1,
  ]);
  touch("$d/Idee.md", gmmktime(9, 0, 0, 3, 2, 2023));
  $src = import_open([$d]);
  $plan = import_scan($src);
  eq(count($plan['notes']), 2, 'due note');
  eq(array_keys($plan['skipped']), ['Vuota.md', 'img/inutile.png'], 'e i file ignorati');
  eq((int)$db->querySingle('SELECT COUNT(*) FROM entries'), 0, 'l\'anteprima non scrive niente');
  $r = import_run($db, $plan, $src, 'admin');
  eq([$r['new'], $r['dup'], $r['files'], $r['warn']], [2, 0, 1, []], 'importate');
  $g = erow($db, "title='Gita'"); $i = erow($db, "title='Idee'");
  eq([$g['created_at'], $g['mood'], $g['place'], $g['source']], ['2024-07-01 10:00:00', 4, 'Lago', 'import'], 'data, umore e luogo');
  eq($i['created_at'], '2023-03-02 09:00:00', 'data dal file');
  check(str_contains($g['raw'], "una idea [[{$i['id']}]]"), 'collegamento con testo');
  check(str_contains($i['raw'], "la gita [[{$g['id']}]]") && str_contains($i['raw'], 'vedi Mai scritta e [sito](https://example.org/a)'), 'collegamento relativo; quelli senza meta restano testo');
  eq((int)$db->querySingle("SELECT COUNT(*) FROM links WHERE kind='manual'"), 2, 'collegamenti nella mappa');
  $tags = static function (int $id) use ($db): array { $o = []; $q = $db->query("SELECT name FROM tags t JOIN entry_tags x ON x.tag_id=t.id AND x.auto=0 WHERE x.entry_id=$id ORDER BY name"); while ($x = $q->fetchArray()) $o[] = $x[0]; return $o; };
  eq([$tags((int)$g['id']), $tags((int)$i['id'])], [['estate', 'viaggi-lago'], ['lavoro-progetti']], 'tag, anche annidati');
  $a = $db->querySingle('SELECT * FROM attachments', true);
  eq([$a['entry_id'], $a['kind']], [$g['id'], 'photo'], 'immagine allegata');
  eq(file_get_contents(cfg()['attachments_dir'] . '/' . $a['path']), PNG1, 'e intera');
  check(!preg_match('/[\x02\x03]/', $g['raw'] . $i['raw']), 'nessun segnaposto rimasto');
  $r = import_run($db, import_scan($src), $src, 'admin');
  eq([$r['new'], $r['dup'], (int)$db->querySingle('SELECT COUNT(*) FROM attachments')], [0, 2, 1], 'una seconda volta: nessun doppione');
});

group('importazione: tutto o niente', function () {
  $db = fresh_db();
  $src = import_open([tree(['a.md' => 'Prima ![x](f.png)', 'f.png' => PNG1, 'b.md' => 'Seconda'])]);
  $plan = import_scan($src);
  $src['f.png']['get'] = static function () { throw new RuntimeException('disco'); };
  try { import_run($db, $plan, $src, 'admin'); check(false, 'errore segnalato'); } catch (RuntimeException $e) { eq($e->getMessage(), 'disco', 'errore segnalato'); }
  eq((int)$db->querySingle('SELECT COUNT(*) FROM entries'), 0, 'nessuna voce a meta\'');
});

if (class_exists('ZipArchive')) group('importazione: nomi accentati negli ZIP', function () {
  $p = dirname((string)cfg()['db_path']) . '/nomi.zip';
  $z = new ZipArchive();
  $z->open($p, ZipArchive::CREATE);
  $z->addFromString('Città/Perché no.md', 'uno');
  $z->addFromString('x.md', 'due');
  $z->close();
  // "\x82.md": nome in CP437, come negli ZIP fatti da Windows
  $b = str_replace('x.md', "\x82.md", (string)file_get_contents($p));
  file_put_contents($p, $b);
  $got = array_map(static fn($f) => ($f['get'])(), import_open([$p]));
  ksort($got);
  eq($got, ['Città/Perché no.md' => 'uno', 'é.md' => 'due'], 'letti tutti, UTF-8 e CP437');
});

if (class_exists('ZipArchive')) group('importazione: andata e ritorno con lo ZIP di snippet', function () {
  $db = fresh_db();
  save($db, 'da cancellare');                            // cosi' i numeri non coincidono
  $a = save($db, "Prima :: testo #mare", ['created_at' => '2024-01-02 03:04:05', 'pinned' => true, 'mood' => '5', 'place' => 'Casa (45.4642, 9.1900)']);
  $b = save($db, "Seconda, vedi [[$a]] e [[999]]", ['created_at' => '2024-02-02 03:04:05']);
  $t = tempnam(sys_get_temp_dir(), 'png'); file_put_contents($t, PNG1);
  files_store($db, $a, [['tmp' => $t, 'local' => true, 'name' => 'mare.png', 'size' => strlen(PNG1)] + file_kind($t, "", "mare.png", false)]);
  unlink($t);
  $db->exec("INSERT INTO notes(entry_id, note, author, created_at) VALUES($a, 'una nota', 'admin', '2024-05-05 05:05:05'); UPDATE entries SET archived=1 WHERE id=$b");
  person_add($db, 'Ada Prova');
  $zip = dirname((string)cfg()['db_path']) . '/copia.zip';
  rename(export_zip($db), $zip);
  $db->close();

  $db = fresh_db();
  $src = import_open([$zip]);
  $plan = import_scan($src);
  eq($plan['own'], true, 'riconosciuto');
  $r = import_run($db, $plan, $src, 'admin');
  eq([$r['new'], $r['files']], [3, 1], 'voci e allegati');
  $x = erow($db, "title='Prima'"); $y = erow($db, "raw LIKE 'Seconda%'");
  eq([$x['created_at'], $x['pinned'], $x['mood'], $x['place'], $x['lat']], ['2024-01-02 03:04:05', 1, 5, 'Casa', 45.4642], 'voce com\'era');
  eq([$y['archived'], $y['raw']], [1, "Seconda, vedi [[{$x['id']}]] e voce 999"], 'archiviata, col collegamento al numero nuovo');
  eq($db->querySingle("SELECT note || created_at FROM notes WHERE entry_id={$x['id']}"), 'una nota2024-05-05 05:05:05', 'note');
  $r = import_run($db, import_scan($src), $src, 'admin');
  eq([$r['new'], $r['dup']], [0, 3], 'ripetuta: nessun doppione');
});
