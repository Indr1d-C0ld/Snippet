<?php
declare(strict_types=1);

/**
 * snippet - cronologia delle versioni e cestino.
 *
 * Una modifica non cancella mai il testo di prima: entry_update() lo mette in
 * entry_revisions, da cui si puo' rileggere, confrontare e ripristinare
 * (history.php). Un'eliminazione sposta la voce nel cestino (trash.php, tasto
 * "ripristina" nel bot) per cfg()['trash_days'] giorni; poi, o quando lo si
 * chiede, sparisce davvero, file allegati compresi.
 *
 * Il cestino e' una tabella a parte e non un flag su `entries`: una voce
 * eliminata non puo' cosi' ricomparire in ricerche, mappa, statistiche,
 * esportazioni o ricordi per una condizione dimenticata.
 */

require_once __DIR__ . '/lib.php';

/* ============================  Versioni  ============================ */

/** Salva come versione precedente lo stato attuale di una voce ($cur: riga di entries). */
function revision_add(SQLite3 $db, int $id, array $cur, string $editor, string $reason): void {
  $st = $db->prepare('INSERT INTO entry_revisions(entry_id, raw, title, entry_created_at, saved_at, replaced_at, editor, reason)
                      VALUES(:e, :r, :t, :c, :s, :now, :ed, :re)');
  $st->bindValue(':e', $id, SQLITE3_INTEGER);
  $st->bindValue(':r', (string)$cur['raw'], SQLITE3_TEXT);
  $st->bindValue(':t', $cur['title'], $cur['title'] === null ? SQLITE3_NULL : SQLITE3_TEXT);
  $st->bindValue(':c', (string)$cur['created_at'], SQLITE3_TEXT);
  $st->bindValue(':s', (string)($cur['updated_at'] ?? $cur['created_at']), SQLITE3_TEXT);
  $st->bindValue(':now', now_utc(), SQLITE3_TEXT);
  $st->bindValue(':ed', $editor, SQLITE3_TEXT);
  $st->bindValue(':re', $reason, SQLITE3_TEXT);
  $st->execute();
}

/** Versioni precedenti di una voce, dalla piu' recente. */
function revisions_for_entry(SQLite3 $db, int $id): array {
  $out = [];
  $r = $db->query('SELECT * FROM entry_revisions WHERE entry_id = ' . $id . ' ORDER BY id DESC');
  while ($r && ($x = $r->fetchArray(SQLITE3_ASSOC))) $out[] = $x;
  return $out;
}

/** Riporta una voce a una versione precedente (quella attuale finisce a sua volta nella cronologia). */
function revision_restore(SQLite3 $db, int $entry_id, int $rev_id, string $editor): array {
  $v = $db->querySingle("SELECT * FROM entry_revisions WHERE id = $rev_id AND entry_id = $entry_id", true);
  if (!$v) throw new RuntimeException('Versione inesistente.');
  return entry_update($db, $entry_id, (string)$v['raw'], $editor,
                      ['reason' => 'ripristino', 'created_at' => (string)$v['entry_created_at']]);
}

/** Cancella per sempre una versione, o tutte ($rev_id null). Ritorna quante. */
function revision_delete(SQLite3 $db, int $entry_id, ?int $rev_id = null): int {
  $db->exec('DELETE FROM entry_revisions WHERE entry_id = ' . $entry_id . ($rev_id !== null ? ' AND id = ' . $rev_id : ''));
  return $db->changes();
}

/**
 * Differenze fra due testi, parola per parola: [['=', testo], ['-', tolto],
 * ['+', aggiunto], ...]. Per testi enormi e molto diversi confronta le righe.
 */
function text_diff(string $old, string $new): array {
  $split = static fn(string $s, string $re) => preg_split($re, $s, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];
  $trim = static function (array $a, array $b): array {
    $p = 0; $n = min(count($a), count($b));
    while ($p < $n && $a[$p] === $b[$p]) $p++;
    $q = 0;
    while ($q < $n - $p && $a[count($a) - 1 - $q] === $b[count($b) - 1 - $q]) $q++;
    return [array_slice($a, 0, $p), array_slice($a, $p, count($a) - $p - $q),
            array_slice($b, $p, count($b) - $p - $q), $q > 0 ? array_slice($a, -$q) : []];
  };
  foreach (['/(\s+)/u', '/(\n)/'] as $re) {
    [$head, $a, $b, $tail] = $trim($split($old, $re), $split($new, $re));
    if (count($a) * count($b) <= 1_500_000) break;
  }
  $out = [];
  $put = static function (string $op, string $t) use (&$out): void {
    if ($t === '') return;
    $i = count($out) - 1;
    if ($i >= 0 && $out[$i][0] === $op) $out[$i][1] .= $t; else $out[] = [$op, $t];
  };
  $put('=', implode('', $head));
  $n = count($a); $m = count($b);
  if ($n * $m > 1_500_000) {            // nemmeno a righe: tutto il blocco tolto e rimesso
    $put('-', implode('', $a)); $put('+', implode('', $b));
  } else {
    // sottosequenza comune piu' lunga (righe della tabella in SplFixedArray: meno memoria)
    $L = [new SplFixedArray($m + 1)];
    for ($j = 0; $j <= $m; $j++) $L[0][$j] = 0;
    for ($i = 1; $i <= $n; $i++) {
      $L[$i] = new SplFixedArray($m + 1);
      $L[$i][0] = 0;
      for ($j = 1; $j <= $m; $j++) {
        $L[$i][$j] = $a[$n - $i] === $b[$m - $j] ? $L[$i - 1][$j - 1] + 1 : max($L[$i - 1][$j], $L[$i][$j - 1]);
      }
    }
    $i = $n; $j = $m;
    while ($i > 0 || $j > 0) {
      if ($i > 0 && $j > 0 && $a[$n - $i] === $b[$m - $j]) { $put('=', $a[$n - $i]); $i--; $j--; }
      elseif ($i > 0 && ($j === 0 || $L[$i - 1][$j] >= $L[$i][$j - 1])) { $put('-', $a[$n - $i]); $i--; }
      else { $put('+', $b[$m - $j]); $j--; }
    }
  }
  $put('=', implode('', $tail));
  return $out;
}

/** Differenze come HTML sicuro (<del> / <ins>). */
function text_diff_html(string $old, string $new): string {
  $h = '';
  foreach (text_diff($old, $new) as [$op, $t]) {
    $h .= $op === '=' ? h($t) : ($op === '-' ? '<del>' . h($t) . '</del>' : '<ins>' . h($t) . '</ins>');
  }
  return nl2br($h);
}

/* ============================  Cestino  ============================ */

function trash_days(): int {
  return max(1, (int)(cfg()['trash_days'] ?? 30));
}

/** Tabelle figlie conservate insieme alla voce. */
const TRASH_TABLES = ['notes', 'attachments', 'link_previews', 'entry_revisions', 'tg_messages'];

/**
 * Elimina una voce: la sposta nel cestino con note, allegati, fonti e
 * versioni. I file restano al loro posto ma non sono piu' raggiungibili.
 * Ritorna ['label', 'files', 'trash_id', 'days'].
 */
function entry_delete(SQLite3 $db, int $id, string $editor = ''): array {
  $res = db_tx($db, static function () use ($db, $id, $editor): array {
    $row = $db->querySingle('SELECT * FROM entries WHERE id = ' . $id, true);
    if (!$row) throw new RuntimeException('Voce inesistente.');
    $label = trim((string)($row['title'] ?? ''));
    if ($label === '') $label = first_line((string)($row['body'] ?? ''), 70);
    if ($label === '') $label = 'voce ' . $id;

    $data = ['entry' => $row];
    foreach (TRASH_TABLES as $t) {
      $data[$t] = [];
      $r = $db->query("SELECT * FROM $t WHERE entry_id = $id ORDER BY id");
      while ($r && ($x = $r->fetchArray(SQLITE3_ASSOC))) $data[$t][] = $x;
    }
    $files = count($data['attachments']);

    $st = $db->prepare('INSERT INTO trash(entry_id, slug, label, data, files, deleted_by, deleted_at)
                        VALUES(:e, :s, :l, :d, :f, :b, :now)');
    $st->bindValue(':e', $id, SQLITE3_INTEGER);
    $st->bindValue(':s', (string)$row['slug'], SQLITE3_TEXT);
    $st->bindValue(':l', $label, SQLITE3_TEXT);
    $st->bindValue(':d', json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), SQLITE3_TEXT);
    $st->bindValue(':f', $files, SQLITE3_INTEGER);
    $st->bindValue(':b', $editor, SQLITE3_TEXT);
    $st->bindValue(':now', now_utc(), SQLITE3_TEXT);
    $st->execute();
    $tid = (int)$db->lastInsertRowID();

    // note, allegati, tag, archi e versioni seguono per ON DELETE CASCADE
    $db->exec('DELETE FROM entries WHERE id = ' . $id);
    return ['label' => $label, 'files' => $files, 'trash_id' => $tid, 'days' => trash_days()];
  });
  trash_purge_expired($db);
  return $res;
}

/** Voci nel cestino, dalla piu' recente (senza il contenuto). */
function trash_list(SQLite3 $db): array {
  $out = [];
  $r = $db->query('SELECT id, entry_id, slug, label, files, deleted_by, deleted_at FROM trash ORDER BY deleted_at DESC, id DESC');
  while ($r && ($x = $r->fetchArray(SQLITE3_ASSOC))) $out[] = $x;
  return $out;
}

/**
 * Rimette al suo posto una voce del cestino: stesso id, stesso permalink,
 * stessi allegati; ricalcola l'analisi e i collegamenti delle altre voci
 * verso di lei. Ritorna ['id', 'slug'].
 */
function trash_restore(SQLite3 $db, int $trash_id): array {
  $data = json_decode((string)$db->querySingle('SELECT data FROM trash WHERE id = ' . $trash_id), true);
  if (!is_array($data) || !isset($data['entry']['id'])) throw new RuntimeException('Voce non presente nel cestino.');
  $e = $data['entry'];
  $id = (int)$e['id'];
  $vec = entry_embed_prepare(null, $e['title'], (string)$e['body']);

  return db_tx($db, static function () use ($db, $trash_id, $data, $e, $id, $vec): array {
    $db->exec('DELETE FROM trash WHERE id = ' . $trash_id);
    if ($db->changes() !== 1) throw new RuntimeException('Voce non presente nel cestino.');

    // se nel frattempo lo stesso messaggio o lo stesso invio ha gia' creato
    // un'altra voce, le chiavi uniche restano a quella
    $q = $db->prepare('SELECT 1 FROM entries WHERE tg_chat_id = :c AND tg_message_id = :m');
    $q->bindValue(':c', $e['tg_chat_id']); $q->bindValue(':m', $e['tg_message_id']);
    if ($q->execute()->fetchArray()) $e['tg_message_id'] = null;
    $q = $db->prepare('SELECT 1 FROM entries WHERE client_id = :c');
    $q->bindValue(':c', $e['client_id'] ?? null);
    if ($q->execute()->fetchArray()) $e['client_id'] = null;
    $e['cluster'] = null;

    trash_insert($db, 'entries', $e);
    foreach (TRASH_TABLES as $t) {
      foreach ($data[$t] ?? [] as $row) {
        if ($t === 'tg_messages' && $db->querySingle('SELECT 1 FROM tg_messages WHERE chat_id = ' . (int)$row['chat_id']
            . ' AND message_id = ' . (int)$row['message_id'])) continue;
        trash_insert($db, $t, $row);
      }
    }

    $d = nlp_parse_directives((string)$e['raw']);
    entry_reindex($db, $id, (string)$e['body'], $d['tags'], $d['mentions'], !$d['nolink'], ['vec' => $vec]);

    // [[..]] scritti in altre voci: l'arco era sparito con la voce
    $r = $db->query("SELECT id, raw FROM entries WHERE id <> $id AND raw LIKE '%[[%'");
    $src = [];
    while ($r && ($x = $r->fetchArray(SQLITE3_ASSOC))) {
      foreach (nlp_parse_directives((string)$x['raw'])['mentions'] as $ref) {
        if (entry_resolve_ref($db, (string)$ref) === $id) { $src[] = (int)$x['id']; break; }
      }
    }
    foreach ($src as $o) $db->exec("INSERT OR IGNORE INTO links(src_id, dst_id, kind, score) VALUES($o, $id, 'manual', 1)");
    return ['id' => $id, 'slug' => (string)$e['slug']];
  });
}

/** Reinserisce una riga, limitandosi alle colonne che la tabella ha oggi. */
function trash_insert(SQLite3 $db, string $table, array $row): void {
  $cols = [];
  $r = $db->query("SELECT name FROM pragma_table_info('$table')");
  while ($x = $r->fetchArray(SQLITE3_NUM)) if (array_key_exists((string)$x[0], $row)) $cols[] = (string)$x[0];
  $st = $db->prepare("INSERT INTO $table(" . implode(', ', $cols) . ') VALUES(' . implode(', ', array_fill(0, count($cols), '?')) . ')');
  foreach ($cols as $i => $c) $st->bindValue($i + 1, $row[$c]);
  $st->execute();
}

/** Elimina per sempre una voce del cestino e i file dei suoi allegati. Ritorna i file rimossi. */
function trash_purge(SQLite3 $db, int $trash_id): int {
  $data = json_decode((string)$db->querySingle('SELECT data FROM trash WHERE id = ' . $trash_id), true);
  $db->exec('DELETE FROM trash WHERE id = ' . $trash_id);
  if (!is_array($data)) return 0;

  $removed = 0;
  $base = realpath((string)cfg()['attachments_dir']);
  if ($base === false) return 0;
  foreach ($data['attachments'] ?? [] as $a) {
    $full = realpath($base . '/' . (string)$a['path']);
    // stesso prefix-check di attachment.php: mai uscire da attachments_dir
    if ($full !== false && str_starts_with($full, $base . DIRECTORY_SEPARATOR) && is_file($full) && @unlink($full)) $removed++;
  }
  $dir = $base . '/' . (int)($data['entry']['id'] ?? 0);
  if (is_dir($dir)) @rmdir($dir);   // solo se vuota
  return $removed;
}

/** Elimina per sempre cio' che e' nel cestino da piu' di trash_days() giorni. */
function trash_purge_expired(SQLite3 $db): int {
  $ids = [];
  $r = $db->query("SELECT id FROM trash WHERE deleted_at < datetime('now', '-" . trash_days() . " days')");
  while ($r && ($x = $r->fetchArray(SQLITE3_NUM))) $ids[] = (int)$x[0];
  foreach ($ids as $i) trash_purge($db, $i);
  return count($ids);
}
