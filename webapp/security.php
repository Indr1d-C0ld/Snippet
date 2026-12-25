<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';
require __DIR__ . '/lib_access.php';
require __DIR__ . '/lib_passkey.php';
require __DIR__ . '/nav.php';
require_login();

/**
 * Accesso e sicurezza: passkey, codici di recupero, doppio passo, dispositivi,
 * password, registro. Per cambiare qualcosa serve aver dimostrato da poco la
 * propria identita' (ACCESS_FRESH): una sessione lasciata aperta non basta.
 * Disconnettere un dispositivo o un'app invece si puo' sempre.
 */
$me = auth_user();
$uid = (int)$me['id'];
$db = db_rw();
$codes = [];      // appena generati: si vedono solo in questa risposta
$pair = '';       // idem, il codice per collegare l'app

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!csrf_check()) { http_response_code(403); die('CSRF non valido'); }
  $a = (string)($_POST['action'] ?? '');
  try {
    if ($a === 'confirm') {
      if (($m = access_locked($db)) !== '') throw new RuntimeException($m);
      $ok = access_password($db, (string)$me['username'], (string)($_POST['current'] ?? '')) !== null
        && (!two_step_on($db) || recovery_use($db, $uid, (string)($_POST['code'] ?? '')));
      if (!$ok) {
        access_fail($db, 'confirm');
        throw new RuntimeException(two_step_on($db) ? 'Password o codice non validi.' : 'Password errata.');
      }
      login_note_ok($db, login_client_ip());
      access_mark_fresh('password');
      access_log($db, 'confirm');
    } elseif ($a === 'revoke') {
      $st = $db->prepare('DELETE FROM auth_tokens WHERE id = :i AND user_id = :u');
      $st->bindValue(':i', (int)($_POST['id'] ?? 0), SQLITE3_INTEGER);
      $st->bindValue(':u', $uid, SQLITE3_INTEGER);
      $st->execute();
      if ($db->changes() === 1) access_log($db, 'revoke');
      flash_set('ok', 'Dispositivo disconnesso.');
    } elseif ($a === 'app_off') {
      if (app_device_del($db, $uid, (int)($_POST['id'] ?? 0))) flash_set('ok', 'App scollegata: da quel telefono non si entra più.');
    } elseif ($a === 'revoke_others') {
      access_revoke_others($db, $uid);
      access_log($db, 'revoke_all');
      flash_set('ok', 'Tutti gli altri dispositivi sono stati disconnessi, app comprese.');
    } elseif (!access_is_fresh()) {
      throw new RuntimeException('È passato troppo tempo: conferma chi sei e riprova.');
    } elseif ($a === 'passkey_del') {
      $was = two_step_on($db);
      if (passkey_delete($db, $uid, (int)($_POST['id'] ?? 0))) {
        flash_set('ok', 'Passkey rimossa. Cancellala anche dal dispositivo: da qui non posso farlo.'
          . ($was && !two_step_on($db) ? ' Era l\'ultima: ho spento il doppio passo, ora basta la password.' : ''));
      }
    } elseif ($a === 'app_pair') {
      $pair = app_pair_new($db, $uid);
    } elseif ($a === 'codes') {
      $codes = recovery_generate($db, $uid);
    } elseif ($a === 'two_step') {
      $on = ($_POST['on'] ?? '') === '1';
      if ($on && (!passkey_list($db, $uid, true) || recovery_left($db, $uid) === 0)) {
        throw new RuntimeException('Prima servono una passkey e i codici di recupero.');
      }
      two_step_set($db, $on);
      flash_set('ok', $on ? 'Doppio passo acceso: d\'ora in poi la sola password non basta.' : 'Doppio passo spento: ora basta la password.');
    } elseif ($a === 'password') {
      $new = (string)($_POST['new'] ?? '');
      if (($_SESSION['auth_how'] ?? '') !== 'passkey'
          && access_password($db, (string)$me['username'], (string)($_POST['current'] ?? '')) === null) {
        access_fail($db, 'password_change');
        throw new RuntimeException('Password attuale errata.');
      }
      if (strlen($new) < 8) throw new RuntimeException('La nuova password deve avere almeno 8 caratteri.');
      if ($new !== (string)($_POST['new2'] ?? '')) throw new RuntimeException('Le due nuove password non coincidono.');
      access_set_password($db, $uid, $new);
      access_revoke_others($db, $uid);
      access_log($db, 'password_change');
      flash_set('ok', 'Password aggiornata. Gli altri dispositivi e l\'app dovranno accedere di nuovo.');
    }
  } catch (RuntimeException $e) {
    flash_set('err', $e->getMessage());
  }
  if (!$codes && $pair === '') { header('Location: security.php'); exit; }
}

$flash = flash_take();
$fresh = access_is_fresh();
$keys = passkey_list($db, $uid);
$here = array_filter($keys, static fn($k) => $k['rp_id'] === passkey_rp());
$left = recovery_left($db, $uid);
$two = two_step_on($db);
$bypass = $fresh && ($_SESSION['auth_how'] ?? '') === 'passkey';

$devices = [];
$r = $db->query("SELECT id, selector, user_agent, ip, created_at, last_used_at FROM auth_tokens
                 WHERE user_id = $uid AND expires_at > datetime('now') ORDER BY last_used_at DESC");
while ($x = $r->fetchArray(SQLITE3_ASSOC)) $devices[] = $x;
$apps = app_devices($db, $uid);
$log = [];
$r = $db->query('SELECT * FROM access_log ORDER BY id DESC LIMIT 40');
while ($x = $r->fetchArray(SQLITE3_ASSOC)) $log[] = $x;

$hidden = static fn(string $a, ?int $id = null): string => '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">'
  . '<input type="hidden" name="action" value="' . $a . '">' . ($id !== null ? '<input type="hidden" name="id" value="' . $id . '">' : '');

page_start('Accesso e sicurezza', 'security');
notice($flash);
?>
<?php if ($codes): ?>
  <div class="card risalto">
    <h2>I tuoi codici di recupero</h2>
    <p>Salvali adesso, fuori da questo dispositivo: <b>non li rivedrai più</b>. Quelli di prima non valgono più.</p>
    <ul class="codici" id="codici"><?php foreach ($codes as $c): ?><li><code><?=h($c)?></code></li><?php endforeach; ?></ul>
    <div class="btns">
      <button class="btn" type="button" id="codiciCopia">Copia</button>
      <button class="btn" type="button" id="codiciScarica">Scarica</button>
      <a class="btn go" href="security.php">Li ho salvati</a>
      <span class="meta" id="codiciStato" role="status"></span>
    </div>
  </div>
<?php endif; ?>

<?php if ($pair !== ''): ?>
  <div class="card risalto">
    <h2>Collega l'app</h2>
    <p>Sul telefono, scrivi nell'app questo indirizzo e questo codice.</p>
    <p>Indirizzo<br><code><?=h((request_https() ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? '') . rtrim(dirname((string)$_SERVER['SCRIPT_NAME']), '/'))?></code></p>
    <p>Codice<br><code><?=h($pair)?></code></p>
    <p class="meta">Il codice vale <?= intdiv(APP_PAIR_TTL, 60) ?> minuti e una volta sola. Non darlo a nessuno: chi lo usa legge il diario.</p>
    <div class="btns"><a class="btn go" href="security.php">Fatto</a></div>
  </div>
<?php endif; ?>

<?php if (!$fresh): ?>
  <div class="card risalto">
    <h2>Conferma chi sei</h2>
    <p class="meta">Per cambiare passkey, codici o password, o per collegare l'app. La conferma vale <?= intdiv(ACCESS_FRESH, 60) ?> minuti.</p>
    <?php if ($here): ?>
      <div data-passkey-box hidden>
        <button class="btn go" type="button" data-passkey="confirm"><?=icon('chiave')?> Conferma con una passkey</button>
        <p class="meta" data-passkey-say role="status"></p>
      </div>
    <?php endif; ?>
    <form method="post">
      <?=$hidden('confirm')?>
      <label class="field">Password
      <input type="password" name="current" autocomplete="current-password" required></label>
      <?php if ($two): ?>
        <label class="field">Codice di recupero
        <input name="code" required autocomplete="off" autocapitalize="none" spellcheck="false"></label>
      <?php endif; ?>
      <div class="azioni"><button class="btn" type="submit">Conferma</button></div>
    </form>
  </div>
<?php endif; ?>

  <div class="card">
    <h2>Passkey</h2>
    <p class="meta">Entri con l'impronta, il volto o il PIN del dispositivo, senza scrivere la password. La chiave resta sul dispositivo: qui c'è solo la sua metà pubblica.</p>
    <?php if ($keys): ?>
    <ul class="lista">
      <?php foreach ($keys as $k): ?>
      <li>
        <span><b><?=h((string)$k['name'])?></b>
          <span class="meta">creata il <?=h(fmt_dt((string)$k['created_at'], false))?> · <?= $k['last_used_at'] ? 'usata il ' . h(fmt_dt((string)$k['last_used_at'])) : 'mai usata' ?> ·
          <?= $k['rp_id'] !== passkey_rp() ? 'vale solo per ' . h((string)$k['rp_id']) : ((int)$k['synced'] ? 'sincronizzata con il tuo account' : 'solo su quel dispositivo') ?></span></span>
        <?php if ($fresh): ?>
        <form method="post" class="inline" data-confirm="Rimuovere la passkey «<?=h((string)$k['name'])?>»?"><?=$hidden('passkey_del', (int)$k['id'])?><button class="badge" type="submit">rimuovi</button></form>
        <?php endif; ?>
      </li>
      <?php endforeach; ?>
    </ul>
    <?php else: ?><p>Nessuna ancora.</p><?php endif; ?>
    <?php if ($fresh): ?>
    <div data-passkey-box hidden>
      <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
      <label class="field">Nome della nuova passkey
      <input id="passkeyName" maxlength="60" value="<?=h(ua_label((string)($_SERVER['HTTP_USER_AGENT'] ?? '')))?>"></label>
      <div class="azioni"><span class="meta" data-passkey-say role="status"></span><button class="btn go" type="button" data-passkey="register"><?=icon('chiave')?> Aggiungi una passkey</button></div>
    </div>
    <p class="meta" data-passkey-no hidden>Questo browser non può creare passkey qui: serve HTTPS (o localhost) e una versione recente.</p>
    <?php endif; ?>
  </div>

  <div class="card">
    <h2>Codici di recupero</h2>
    <p class="meta">Se perdi il dispositivo, un codice prende il posto della passkey nel doppio passo, insieme alla password. Ognuno vale una volta sola.</p>
    <p<?= $two && $left < 3 ? ' class="male"' : '' ?>><?= $left === 0 ? 'Nessun codice valido.' : ($left === 1 ? 'Ne resta uno solo.' : "Ne restano $left.") ?></p>
    <?php if ($fresh): ?>
    <form method="post"<?= $left ? ' data-confirm="Generare codici nuovi? Quelli che hai adesso smettono di valere."' : '' ?>><?=$hidden('codes')?><button class="btn" type="submit"><?= $left ? 'Genera codici nuovi' : 'Genera i codici' ?></button></form>
    <?php endif; ?>
  </div>

  <div class="card">
    <h2>Doppio passo</h2>
    <p class="meta">Quando è acceso, conoscere la password non basta per entrare: serve anche una passkey o un codice. Con la passkey continui a entrare in un colpo solo.</p>
    <p>È <b><?= $two ? 'acceso' : 'spento' ?></b>.<?php if (!$two && (!$here || !$left)): ?> Per accenderlo <?= !$here && !$left ? 'servono una passkey e i codici di recupero' : (!$here ? 'serve una passkey' : 'servono i codici di recupero') ?>.<?php endif; ?></p>
    <?php if ($fresh && ($two || ($here && $left))): ?>
    <form method="post"<?= $two ? ' data-confirm="Spegnere il doppio passo? Per entrare basterà la password."' : '' ?>><?=$hidden('two_step')?><input type="hidden" name="on" value="<?= $two ? '0' : '1' ?>"><button class="btn<?= $two ? '' : ' go' ?>" type="submit"><?= $two ? 'Spegni' : 'Accendi' ?></button></form>
    <?php endif; ?>
  </div>

  <div class="card">
    <h2>Dispositivi ricordati</h2>
    <p class="meta">Accessi con «Ricordami»: restano validi <?= REMEMBER_DAYS ?> giorni dall'ultimo uso.</p>
    <?php if (!$devices): ?><p>Nessuno.</p><?php else: ?>
    <ul class="lista">
      <?php foreach ($devices as $d): ?>
      <li>
        <span><b><?=h(ua_label((string)$d['user_agent']))?></b><?= $d['selector'] === ($_SESSION['sel'] ?? '') ? ' (questo)' : '' ?>
          <span class="meta">ultimo uso <?=h(fmt_dt((string)($d['last_used_at'] ?? $d['created_at'])))?> · da <?=h((string)$d['ip'])?></span></span>
        <form method="post" class="inline"><?=$hidden('revoke', (int)$d['id'])?><button class="badge" type="submit">disconnetti</button></form>
      </li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>
    <form method="post" data-confirm="Chiudere l'accesso su tutti gli altri dispositivi e scollegare l'app?"><?=$hidden('revoke_others')?><button class="btn" type="submit">Disconnetti tutti gli altri</button></form>
  </div>

  <div class="card">
    <h2>App Android</h2>
    <p class="meta">Telefoni collegati. Restano validi <?= APP_DAYS ?> giorni dall'ultimo uso. Se ne perdi uno, scollegalo da qui.</p>
    <?php if (!$apps): ?><p>Nessuno.</p><?php else: ?>
    <ul class="lista">
      <?php foreach ($apps as $d): ?>
      <li>
        <span><b><?=h((string)$d['name'])?></b>
          <span class="meta">collegato il <?=h(fmt_dt((string)$d['created_at'], false))?> · ultimo uso <?=h(fmt_dt((string)$d['last_used_at']))?> · da <?=h((string)$d['ip'])?></span></span>
        <form method="post" class="inline" data-confirm="Scollegare «<?=h((string)$d['name'])?>»?"><?=$hidden('app_off', (int)$d['id'])?><button class="badge" type="submit">scollega</button></form>
      </li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>
    <?php if ($fresh): ?><form method="post"><?=$hidden('app_pair')?><button class="btn" type="submit">Collega un telefono</button></form><?php endif; ?>
  </div>

  <?php if ($fresh): ?>
  <div class="card">
    <h2>Cambia password</h2>
    <form method="post">
      <?=$hidden('password')?>
      <input type="hidden" name="username" autocomplete="username" value="<?=h((string)$me['username'])?>">
      <?php if (!$bypass): ?>
      <label class="field">Password attuale
      <input type="password" name="current" autocomplete="current-password" required></label>
      <?php endif; ?>
      <label class="field">Nuova password (min 8 caratteri)
      <input type="password" name="new" autocomplete="new-password" minlength="8" required></label>
      <label class="field">Ripeti nuova password
      <input type="password" name="new2" autocomplete="new-password" minlength="8" required></label>
      <div class="azioni"><button class="btn" type="submit">Aggiorna</button></div>
    </form>
  </div>
  <?php endif; ?>

  <div class="card">
    <h2>Registro degli accessi</h2>
    <p class="meta">Gli ultimi <?= count($log) ?> eventi. Se qualcosa non ti torna, disconnetti gli altri dispositivi e cambia la password.</p>
    <ul class="lista registro">
      <?php foreach ($log as $x): ?>
      <li<?= (int)$x['ok'] ? '' : ' class="no"' ?>>
        <time><?=h(fmt_dt((string)$x['at']))?></time>
        <span><?= (int)$x['ok'] || in_array($x['event'], ['locked', 'theft'], true) ? '' : '<b>Fallito:</b> ' ?><?=h(ACCESS_EVENTS[$x['event']] ?? (string)$x['event'])?><?= (string)$x['detail'] !== '' ? ' — ' . h((string)$x['detail']) : '' ?>
          <span class="meta"><?=h((string)$x['ip'])?><?= (string)$x['user_agent'] !== '' ? ' · ' . h(ua_label((string)$x['user_agent'])) : '' ?></span></span>
      </li>
      <?php endforeach; ?>
    </ul>
  </div>
<script src="assets/passkey.js" defer></script>
<?php page_end(); ?>
