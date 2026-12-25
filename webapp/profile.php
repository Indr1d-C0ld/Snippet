<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';
require __DIR__ . '/nav.php';

require_login();
$me = auth_user();
page_start('Profilo', 'profile');
?>
  <div class="card">
    <h2>Account</h2>
    <p class="meta">utente: <?=h((string)$me['username'])?> · creato: <?=h(fmt_dt((string)($me['created_at'] ?? '')))?></p>
    <div class="btns"><a class="btn" href="security.php"><?=icon('chiave')?> Accesso e sicurezza</a></div>
    <p class="meta">Passkey, codici di recupero, password, dispositivi collegati e registro degli accessi.</p>
  </div>

  <div class="card"><?php theme_picker('profilo'); ?></div>
  <p class="meta">snippet <?=h(SNIPPET_VERSION)?></p>
<?php page_end(); ?>
