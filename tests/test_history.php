<?php
declare(strict_types=1);

/* Tappa "niente si perde": titoli, tag, date, versioni, cestino, doppioni,
   migrazione 8. Ogni gruppo corrisponde a un difetto che perdeva dati. */

/** Voce minima; $in puo' essere il testo o l'array di entry_save(). */
function mk(SQLite3 $db, string|array $in): int {
  return entry_save($db, (is_array($in) ? $in : ['raw' => $in]) + ['author' => 'admin'])['id'];
}
function row(SQLite3 $db, int $id): array {
  return $db->querySingle('SELECT * FROM entries WHERE id = ' . $id, true);
}
function rows(SQLite3 $db, string $sql): array {
  $out = [];
  $r = $db->query($sql);
  while ($x = $r->fetchArray(SQLITE3_ASSOC)) $out[] = $x;
  return $out;
}

group('storia: titoli che sparivano', function () {
  $db = fresh_db();
  $a = mk($db, ['raw' => 'Alle nove, portare le analisi.', 'title' => 'Visita ortopedica']);
  eq(row($db, $a)['title'], 'Visita ortopedica', 'titolo dal campo del modulo');
  eq(row($db, $a)['raw'], "# Visita ortopedica\n\nAlle nove, portare le analisi.", 'il titolo entra nel testo grezzo');
  entry_append($db, $a, 'Rinviata a lunedì.', 'admin');
  eq(row($db, $a)['title'], 'Visita ortopedica', 'resta dopo un\'aggiunta');
  entry_update($db, $a, nlp_merge_tags_into_raw((string)row($db, $a)['raw'], ['salute']), 'admin');
  eq(row($db, $a)['title'], 'Visita ortopedica', 'resta dopo un tag');
  entry_update($db, $a, nlp_strip_tag_from_raw((string)row($db, $a)['raw'], 'salute'), 'admin');
  eq(row($db, $a)['title'], 'Visita ortopedica', 'resta dopo aver tolto il tag');

  $b = mk($db, 'Devo richiamare Paolo domani');
  entry_update($db, $b, nlp_merge_tags_into_raw((string)row($db, $b)['raw'], ['lavoro']), 'admin');
  eq(row($db, $b)['title'], null, 'un tag non trasforma il pensiero in titolo');
  check(str_contains((string)row($db, $b)['body'], 'richiamare Paolo'), 'il pensiero resta nel corpo');
  $c = mk($db, ['raw' => 'Una riga sola', 'tags' => ['idea', 'casa mia']]);
  eq([row($db, $c)['title'], str_starts_with((string)row($db, $c)['body'], 'Una riga sola')], [null, true], 'idem con i tag del modulo');
  entry_append($db, $b, 'fatto', 'admin');
  eq(row($db, $b)['title'], null, 'nemmeno un\'aggiunta datata lo fa diventare titolo');

  $long = str_repeat('parola ', 28);
  $d = mk($db, ['raw' => 'testo', 'title' => $long]);
  eq(row($db, $d)['title'], trim($long), 'titolo lungo quasi 200 caratteri intero');
  entry_append($db, $d, 'altro', 'admin');
  eq(row($db, $d)['title'], trim($long), 'e resta intero dopo una modifica');
});

group('storia: tag con piu\' parole', function () {
  $db = fresh_db();
  $a = mk($db, ['raw' => 'Testo uno', 'tags' => ['casa mia']]);
  $b = mk($db, 'Testo due #casa_mia');
  $c = mk($db, "Testo tre\n!tag: casa mia");
  eq($db->querySingle("SELECT group_concat(name, '|') FROM tags WHERE name LIKE 'casa%'"), 'casa mia', 'un tag solo, qualunque sia la scrittura');
  $t = (int)$db->querySingle("SELECT id FROM tags WHERE name = 'casa mia'");
  eq((int)$db->querySingle("SELECT COUNT(*) FROM entry_tags WHERE tag_id = $t"), 3, 'presente su tutte e tre le voci');
  entry_update($db, $a, nlp_strip_tag_from_raw((string)row($db, $a)['raw'], 'casa mia'), 'admin');
  eq((int)$db->querySingle("SELECT COUNT(*) FROM entry_tags WHERE tag_id = $t AND entry_id = $a"), 0, 'si toglie davvero');
  tag_delete($db, $t, 'admin');
  check(!str_contains((string)row($db, $b)['raw'], '#casa_mia'), 'l\'eliminazione lo toglie anche dal testo');
});

group('storia: date impossibili', function () {
  $db = fresh_db();
  foreach (['31/02/2026', '2026-13-01', '10/10/2026 25:99'] as $x) {
    $d = nlp_parse_directives("Testo\n!data: $x");
    eq([$d['created_at'], str_contains($d['body'], $x)], [null, true], "$x: la riga resta visibile, la data non cambia");
  }
  eq(nlp_parse_directives("Testo\n!data: 10/10/2026 09:30")['created_at'], '2026-10-10 07:30:00', 'una data vera funziona');
});

group('storia: versioni', function () {
  $db = fresh_db();
  $a = mk($db, ['raw' => 'Prima stesura', 'created_at' => '2026-01-02 10:00:00']);
  entry_update($db, $a, 'Seconda stesura', 'admin');
  entry_update($db, $a, "Terza stesura\n!data: 05/01/2026 12:00", 'admin');
  $v = revisions_for_entry($db, $a);
  eq(array_column($v, 'raw'), ['Seconda stesura', 'Prima stesura'], 'ogni modifica conserva il testo di prima');
  entry_update($db, $a, (string)row($db, $a)['raw'], 'admin');
  eq(count(revisions_for_entry($db, $a)), 2, 'salvare senza cambiare nulla non crea versioni');

  revision_restore($db, $a, (int)$v[1]['id'], 'admin');
  eq([row($db, $a)['raw'], row($db, $a)['created_at']], ['Prima stesura', '2026-01-02 10:00:00'], 'ripristino di testo e data');
  $v = revisions_for_entry($db, $a);
  eq([$v[0]['reason'], str_starts_with((string)$v[0]['raw'], 'Terza')], ['ripristino', true], 'e la versione sostituita non va persa');
  $b = mk($db, 'Altra voce');
  $err = '';
  try { revision_restore($db, $b, (int)$v[0]['id'], 'admin'); } catch (Throwable $e) { $err = $e->getMessage(); }
  eq($err, 'Versione inesistente.', 'non si ripristina la versione di un\'altra voce');
  eq(revision_delete($db, $a, (int)$v[0]['id']), 1, 'si cancella una versione');
  eq([revision_delete($db, $a), count(revisions_for_entry($db, $a))], [2, 0], 'o tutte');

  $c = mk($db, ENTRY_PLACEHOLDER);
  entry_update($db, $c, 'Trascrizione del vocale', 'admin');
  eq(count(revisions_for_entry($db, $c)), 0, 'il segnaposto di un vocale non e\' una versione');
});

group('storia: confronto', function () {
  $join = fn(array $d, string $skip) => implode('', array_map(fn($x) => $x[0] === $skip ? '' : $x[1], $d));
  foreach ([['il gatto nero dorme', 'il cane nero dorme bene'], ['', 'nuovo'], ['uguale', 'uguale'], ["a\nb\nc", "a\nc\nd"],
            [str_repeat("riga di prova x\n", 900), str_repeat("altra riga y\n", 900)]] as $i => [$o, $n]) {
    $d = text_diff($o, $n);
    eq([$join($d, '+') === $o, $join($d, '-') === $n], [true, true], 'caso ' . ($i + 1) . ': i due testi si ricostruiscono');
  }
  eq(text_diff('il gatto nero', 'il cane nero'), [['=', 'il '], ['-', 'gatto'], ['+', 'cane'], ['=', ' nero']], 'parola per parola');
  eq(text_diff_html('<b>', '<i>'), '<del>&lt;b&gt;</del><ins>&lt;i&gt;</ins>', 'HTML sempre neutralizzato');
});

group('storia: cestino', function () {
  $db = fresh_db();
  $a = mk($db, ['raw' => 'Il mare d\'inverno :: onde alte sul mare #mare', 'tg_chat_id' => 5, 'tg_message_id' => 9]);
  entry_update($db, $a, "Il mare d'inverno :: onde altissime sul mare #mare", 'admin');
  $b = mk($db, "Ne parlavo in [[$a]] qualche giorno fa");
  $db->exec("INSERT INTO notes(entry_id, note, author) VALUES($a, 'nota', 'admin')");
  $dir = cfg()['attachments_dir'] . "/$a";
  mkdir($dir, 0775, true); file_put_contents("$dir/f.txt", 'x');
  $db->exec("INSERT INTO attachments(entry_id, kind, path, transcript) VALUES($a, 'document', '$a/f.txt', 'testo')");
  $old = row($db, $a);

  $r = entry_delete($db, $a, 'admin');
  eq([$r['label'], $r['files'], $r['days']], ['Il mare d\'inverno', 1, 30], 'esito dell\'eliminazione');
  eq((int)$db->querySingle("SELECT COUNT(*) FROM entries_fts WHERE entries_fts MATCH 'altissime'"), 0, 'sparita dalla ricerca');
  eq((int)$db->querySingle("SELECT COUNT(*) FROM links WHERE src_id = $a OR dst_id = $a"), 0, 'e dai collegamenti');
  eq(array_column(trash_list($db), 'entry_id'), [$a], 'elencata nel cestino');

  $res = trash_restore($db, $r['trash_id']);
  $new = row($db, $a);
  unset($old['cluster'], $new['cluster']);
  eq([$res['id'], $new], [$a, $old], 'ripristinata identica, con lo stesso id');
  eq((int)$db->querySingle("SELECT COUNT(*) FROM entries_fts WHERE entries_fts MATCH 'altissime'"), 1, 'di nuovo cercabile');
  eq([(int)$db->querySingle("SELECT COUNT(*) FROM notes WHERE entry_id = $a"),
      $db->querySingle("SELECT transcript FROM attachments WHERE entry_id = $a"),
      count(revisions_for_entry($db, $a))], [1, 'testo', 1], 'con nota, allegato e cronologia');
  eq((int)$db->querySingle("SELECT COUNT(*) FROM links WHERE src_id = $b AND dst_id = $a AND kind = 'manual'"), 1, 'torna il collegamento scritto in un\'altra voce');
  $err = '';
  try { trash_restore($db, $r['trash_id']); } catch (Throwable $e) { $err = $e->getMessage(); }
  eq($err, 'Voce non presente nel cestino.', 'due ripristini: il secondo e\' rifiutato');

  // stesso messaggio risalvato mentre l'originale era nel cestino
  $r = entry_delete($db, $a);
  $dup = mk($db, ['raw' => 'di nuovo', 'tg_chat_id' => 5, 'tg_message_id' => 9]);
  trash_restore($db, $r['trash_id']);
  eq([row($db, $a)['tg_message_id'], (int)row($db, $dup)['tg_message_id']], [null, 9], 'chiave Telegram gia\' presa: il ripristino riesce lo stesso');

  $r = entry_delete($db, $a);
  eq(trash_purge_expired($db), 0, 'non scade subito');
  $db->exec("UPDATE trash SET deleted_at = datetime('now', '-31 days')");
  eq([trash_purge_expired($db), is_dir($dir), count(trash_list($db))], [1, false, 0], 'dopo 30 giorni spariscono voce, file e cartella');
  $x = mk($db, 'voce successiva');
  check($x > $dup, 'il numero di una voce eliminata non viene riusato');

  // un percorso manomesso non deve far cancellare altro
  $out = dirname(cfg()['attachments_dir']) . '/fuori.txt';
  file_put_contents($out, 'x');
  $db->exec("INSERT INTO attachments(entry_id, kind, path) VALUES($x, 'document', '../fuori.txt')");
  $r = entry_delete($db, $x);
  eq([trash_purge($db, $r['trash_id']), is_file($out)], [0, true], 'mai file fuori dalla cartella degli allegati');
});

group('storia: invii ripetuti', function () {
  $db = fresh_db();
  $in = ['raw' => 'Scritta in metro', 'author' => 'admin', 'source' => 'web', 'client_id' => 'abc123def456', 'created_at' => '2026-05-01 08:00:00'];
  $a = entry_save($db, $in);
  $b = entry_save($db, $in);
  eq([$b['id'], $b['duplicate'] ?? false, (int)$db->querySingle('SELECT COUNT(*) FROM entries')], [$a['id'], true, 1], 'lo stesso invio due volte = una voce');
  $c = entry_save($db, ['raw' => 'Testo diverso dalla stessa pagina'] + $in);
  check($c['id'] !== $a['id'], 'un testo diverso non viene scambiato per un doppione');

  $n = (int)$db->querySingle('SELECT COUNT(*) FROM entries');
  try { entry_save($db, ['raw' => 'fallita', 'author' => 'admin'], function () { throw new RuntimeException('allegato'); }); } catch (Throwable $e) { }
  eq((int)$db->querySingle('SELECT COUNT(*) FROM entries'), $n, 'se un allegato fallisce non resta una voce a meta\'');
  eq((int)$db->querySingle("SELECT COUNT(*) FROM entry_terms WHERE entry_id NOT IN (SELECT id FROM entries)"), 0, 'ne\' residui nell\'analisi');
});

group('storia: temi con numero stabile', function () {
  $db = fresh_db();
  foreach (['cucina ricetta pasta forno', 'montagna sentiero rifugio zaino'] as $words) {
    foreach (['bella', 'nuova', 'ultima'] as $k) mk($db, "$words $words $k #" . strtok($words, ' '));
  }
  graph_rebuild($db);
  $ids = fn() => array_map('intval', array_column(rows($db, 'SELECT id FROM clusters ORDER BY id'), 'id'));
  $of = fn() => array_column(rows($db, 'SELECT id, cluster FROM entries WHERE cluster IS NOT NULL ORDER BY id'), 'cluster', 'id');
  $before = $of();
  check(count($ids()) >= 2, 'due temi');
  for ($i = 0; $i < 3; $i++) mk($db, "montagna sentiero rifugio zaino montagna sentiero rifugio zaino altro$i #montagna");
  graph_rebuild($db);
  $after = $of();
  eq(array_intersect_key($after, $before), $before, 'le voci restano nello stesso tema anche se la classifica cambia');
});

group('storia: migrazione 8 su dati della versione precedente', function () {
  $db = fresh_db();
  $ids = [];
  foreach (['Devo richiamare Paolo domani', 'Testo con titolo a parte', 'Voce normale'] as $x) $ids[] = mk($db, $x);
  // stato lasciato dalla versione precedente
  $db->exec("UPDATE entries SET raw = 'Devo richiamare Paolo domani' || char(10,10) || '#casa_mia', title = 'Devo richiamare Paolo domani', body = '#casa_mia' WHERE id = {$ids[0]}");
  $db->exec("UPDATE entries SET title = 'Dal campo web' WHERE id = {$ids[1]}");
  $db->exec("UPDATE entries SET updated_at = datetime('now') WHERE id = {$ids[2]}");
  $db->exec("INSERT INTO ingest_log(raw_json, entry_id, status) VALUES('{\"text\":\"Voce originale\"}', {$ids[2]}, 'ok')");
  $db->exec("INSERT INTO tags(name, kind) VALUES('casa_mia', 'manual'), ('casa mia', 'auto'), ('solo_uno', 'manual')");
  $t = fn(string $n) => (int)$db->querySingle("SELECT id FROM tags WHERE name = '$n'");
  [$u, $s] = [$t('casa_mia'), $t('casa mia')];
  $db->exec("INSERT INTO entry_tags(entry_id, tag_id, auto) VALUES({$ids[0]}, $u, 0), ({$ids[1]}, $s, 1), ({$ids[1]}, $u, 0)");
  $db->exec("INSERT INTO tag_aliases(alias, tag_id) VALUES('la_casa', $u)");
  $db->exec('PRAGMA foreign_keys = OFF');
  repair_v8($db);
  $db->exec('PRAGMA foreign_keys = ON');

  $e = row($db, $ids[0]);
  eq([$e['title'], $e['body']], [null, "Devo richiamare Paolo domani\n\n#casa_mia"], 'il pensiero torna nel corpo');
  eq([row($db, $ids[1])['title'], row($db, $ids[1])['raw']], ['Dal campo web', "# Dal campo web\n\nTesto con titolo a parte"], 'il titolo del modulo entra nel testo grezzo');
  eq([$t('casa_mia'), $t('solo_uno'), $t('solo uno') > 0], [0, 0, true], 'tag con "_" uniti o rinominati');
  eq((int)$db->querySingle("SELECT COUNT(*) FROM entry_tags WHERE tag_id = $s AND auto = 0"), 2, 'nessuna associazione persa');
  eq((int)$db->querySingle("SELECT tag_id FROM tag_aliases WHERE alias = 'la casa'"), $s, 'alias conservato');
  eq([count(revisions_for_entry($db, $ids[2])), $db->querySingle('SELECT raw_json FROM ingest_log')], [1, null], 'il messaggio originale passa nella cronologia');
  $before = rows($db, 'SELECT title, body, raw FROM entries');
  repair_v8($db);
  eq(rows($db, 'SELECT title, body, raw FROM entries'), $before, 'ripeterla non cambia nulla');
  eq($db->querySingle('PRAGMA foreign_key_check'), null, 'relazioni integre');
});
