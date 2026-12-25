<?php
declare(strict_types=1);

/**
 * snippet - spunti per scrivere: modelli di voce e domanda del giorno.
 *
 * Un modello e' un testo da completare, con {giorno}, {data} e {ora} al posto
 * dei valori del momento. La risposta a una domanda e' una voce qualsiasi che
 * ha la domanda per titolo: cosi' si ritrovano le risposte date in passato.
 */

require_once __DIR__ . '/lib_nlp.php';
require_once __DIR__ . '/lib_view.php';

/* ============================  Modelli  ============================ */

const TEMPLATE_MAX = 10000;

const TEMPLATES_DEFAULT = [
  'Giornata' => "# Giornata di {giorno}\n\n## Com'è andata\n\n\n## Una cosa bella\n\n\n## Una cosa da migliorare\n\n",
  'Gratitudine' => "# Tre cose buone, {data}\n\n## La prima\n\n\n## La seconda\n\n\n## La terza\n\n\n#gratitudine",
  'Sogno' => "# Sogno del {data}\n\n## Che cosa succedeva\n\n\n## Chi c'era\n\n\n## Che cosa mi ha lasciato\n\n\n#sogni",
  'Libro o film' => "# Titolo\n\n## Di che cosa parla\n\n\n## Che cosa mi è rimasto\n\n\n## A chi lo consiglierei\n\n\n#letture",
  'Riunione' => "# Riunione del {data}\n\n## Chi c'era\n\n\n## Che cosa si è deciso\n\n\n## Da fare\n\n- [ ] \n\n#lavoro",
  'Viaggio' => "# Tappa del {data}\n\n## Dove\n\n\n## Che cosa ho visto\n\n\n## Un incontro, un sapore, un dettaglio\n\n\n#viaggi",
];

function templates_seed(SQLite3 $db): void {
  $st = $db->prepare('INSERT OR IGNORE INTO templates(name, body) VALUES(:n, :b)');
  foreach (TEMPLATES_DEFAULT as $n => $b) {
    $st->reset();
    $st->bindValue(':n', $n, SQLITE3_TEXT);
    $st->bindValue(':b', $b, SQLITE3_TEXT);
    $st->execute();
  }
}

function templates_list(SQLite3 $db): array {
  $out = [];
  $r = $db->query('SELECT id, name, body FROM templates ORDER BY name COLLATE NOCASE');
  while ($x = $r->fetchArray(SQLITE3_ASSOC)) $out[] = $x;
  return $out;
}

/** Crea ($id 0) o cambia un modello. Ritorna l'id. */
function template_save(SQLite3 $db, int $id, string $name, string $body): int {
  $name = trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
  $body = trim(str_replace("\r\n", "\n", $body), "\n");
  if ($name === '' || trim($body) === '') throw new RuntimeException('Servono un nome e un testo.');
  if (mb_strlen($name, 'UTF-8') > 40) throw new RuntimeException('Il nome può avere al massimo 40 caratteri.');
  if (strlen($body) > TEMPLATE_MAX) throw new RuntimeException('Il modello è troppo lungo.');
  $st = $db->prepare('SELECT id FROM templates WHERE name = :n AND id <> :i');
  $st->bindValue(':n', $name, SQLITE3_TEXT);
  $st->bindValue(':i', $id, SQLITE3_INTEGER);
  if ($st->execute()->fetchArray()) throw new RuntimeException("C'è già un modello che si chiama «{$name}».");
  $st = $db->prepare($id > 0 ? 'UPDATE templates SET name = :n, body = :b WHERE id = :i' : 'INSERT INTO templates(name, body) VALUES(:n, :b)');
  $st->bindValue(':n', $name, SQLITE3_TEXT);
  $st->bindValue(':b', $body, SQLITE3_TEXT);
  if ($id > 0) $st->bindValue(':i', $id, SQLITE3_INTEGER);
  $st->execute();
  if ($id > 0 && $db->changes() !== 1) throw new RuntimeException('Il modello non esiste più.');
  return $id > 0 ? $id : (int)$db->lastInsertRowID();
}

/** {giorno}, {data} e {ora} -> valori di adesso. */
function template_fill(string $body): string {
  $now = new DateTime('now', tzobj());
  return strtr($body, ['{giorno}' => day_long($now->format('Y-m-d')), '{data}' => $now->format('d/m/Y'), '{ora}' => $now->format('H:i')]);
}

/* ============================  Domande  ============================ */

const QUESTION_MAX = 200;      // sta nel titolo di una voce

function questions_own(SQLite3 $db): array {
  $out = [];
  $r = $db->query('SELECT id, text FROM questions ORDER BY id DESC');
  while ($x = $r->fetchArray(SQLITE3_ASSOC)) $out[] = $x;
  return $out;
}

function question_add(SQLite3 $db, string $text): void {
  $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
  if ($text === '') throw new RuntimeException('Scrivi la domanda.');
  if (mb_strlen($text, 'UTF-8') > QUESTION_MAX) throw new RuntimeException('La domanda può avere al massimo ' . QUESTION_MAX . ' caratteri.');
  $st = $db->prepare('INSERT OR IGNORE INTO questions(text) VALUES(:t)');
  $st->bindValue(':t', $text, SQLITE3_TEXT);
  $st->execute();
}

function question_enabled(SQLite3 $db): bool { return kv_get($db, 'question.on', '1') === '1'; }

/** Tutte le domande in uso: le proprie e, se non sono escluse, quelle di serie. */
function questions_all(SQLite3 $db): array {
  $own = array_column(questions_own($db), 'text');
  $std = kv_get($db, 'question.standard', '1') === '1' || !$own ? require __DIR__ . '/questions.php' : [];
  return array_values(array_unique(array_merge($own, $std)));
}

/**
 * La domanda di oggi: una sola per tutto il giorno, sul web e nel bot. Si
 * passano tutte, in ordine sparso, prima di ripeterne una. $other = un'altra.
 */
function question_today(SQLite3 $db, bool $other = false): string {
  $day = local_ymd(now_utc());
  [$saved, $text] = explode('|', (string)kv_get($db, 'question.today', '|'), 2) + ['', ''];
  if ($saved === $day && $text !== '' && !$other) return $text;
  $all = questions_all($db);
  $used = json_decode((string)kv_get($db, 'question.used', '[]'), true) ?: [];
  $left = array_values(array_diff($all, $used, [$text]));
  if (!$left) { $used = []; $left = array_values(array_diff($all, [$text])) ?: $all; }
  $q = $left[random_int(0, count($left) - 1)];
  db_tx($db, static function () use ($db, $day, $q, $used): void {
    kv_set($db, 'question.today', "$day|$q");
    kv_set($db, 'question.used', json_encode([...$used, $q], JSON_UNESCAPED_UNICODE));
  });
  return $q;
}

/** Voci che rispondono a una domanda, dalla piu' recente. */
function question_answers(SQLite3 $db, string $q, int $max = 10): array {
  $st = $db->prepare('SELECT * FROM entries WHERE title = :t AND archived = 0 ORDER BY created_at DESC LIMIT ' . $max);
  $st->bindValue(':t', $q, SQLITE3_TEXT);
  $out = [];
  $r = $st->execute();
  while ($x = $r->fetchArray(SQLITE3_ASSOC)) $out[] = $x;
  return $out;
}
