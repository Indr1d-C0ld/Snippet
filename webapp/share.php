<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';
require __DIR__ . '/nav.php';
require_login_keep('title', 'text', 'url');

/**
 * Destinazione di "Condividi" da un'altra app. Di norma la richiesta non arriva
 * fin qui: la prende sw.js, che porta tutto nel modulo di scrittura. Questa
 * pagina compare se il service worker non e' attivo o non ha potuto salvare.
 */
$text = trim(implode("\n\n", array_filter(array_map(static fn($k) => trim((string)($_POST[$k] ?? '')), ['title', 'text', 'url']))));
page_start('Condivisione non riuscita', 'compose');
?>
  <p>Snippet non ha potuto ricevere quello che hai condiviso. <?= $text !== '' ? 'Il testo è qui sotto: copialo in una voce nuova.' : '' ?>
    Apri una volta Snippet, poi condividi di nuovo; foto e file puoi aggiungerli anche dal modulo di scrittura.</p>
  <?php if ($text !== ''): ?><textarea class="compose-body" aria-label="Testo condiviso" readonly><?=h($text)?></textarea><?php endif; ?>
  <div class="azioni"><a class="btn go" href="compose.php">Scrivi una voce</a></div>
<?php page_end();
