<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';
require __DIR__ . '/lib_access.php';
require __DIR__ . '/lib_passkey.php';
require __DIR__ . '/nav.php';

// Gia' autenticato.
if (auth_user() !== null) {
  header('Location: today.php');
  exit;
}

$dbw = db_rw();
users_ensure($dbw);
$nUsers = (int)$dbw->querySingle('SELECT COUNT(*) FROM users');
$bootstrap = ($nUsers === 0);

$err  = '';
$next = safe_next((string)($_POST['next'] ?? $_GET['next'] ?? ''));
if (isset($_GET['da-capo'])) unset($_SESSION['step2']);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !csrf_check()) {
  // pagina di accesso rimasta aperta: si ripresenta con un token nuovo
  http_response_code(403);
  $err = 'La pagina era aperta da troppo tempo: ripeti l\'accesso.';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && $bootstrap) {
  $username = trim((string)($_POST['username'] ?? ''));
  $password = (string)($_POST['password'] ?? '');
  if (!preg_match('~^[A-Za-z0-9._-]{2,32}$~', $username)) {
    $err = 'Username non valido (2-32 caratteri: lettere, cifre, . _ -).';
  } elseif (strlen($password) < 8) {
    $err = 'Password troppo corta (minimo 8 caratteri).';
  } elseif ($password !== (string)($_POST['password2'] ?? '')) {
    $err = 'Le due password non coincidono.';
  } else {
    $st = $dbw->prepare(
      "INSERT INTO users(username, password_hash, role, created_by)
       VALUES(:u, :h, 'admin', '(bootstrap)')"
    );
    $st->bindValue(':u', $username, SQLITE3_TEXT);
    $st->bindValue(':h', password_hash($password, PASSWORD_DEFAULT), SQLITE3_TEXT);
    $st->execute();
    access_login($dbw, (int)$dbw->lastInsertRowID(), 'bootstrap', !empty($_POST['remember']));
    header('Location: today.php');
    exit;
  }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($err = access_locked($dbw)) === '') {
  // Oltre LOGIN_MAX_FAIL tentativi falliti l'indirizzo resta bloccato e le
  // credenziali non vengono nemmeno valutate.
  if (isset($_POST['code'])) {
    $s2 = access_step2();
    if (!$s2) {
      $err = 'È passato troppo tempo: ricomincia dalla password.';
    } elseif (recovery_use($dbw, (int)$s2['uid'], (string)$_POST['code'])) {
      $left = recovery_left($dbw, (int)$s2['uid']);
      access_login($dbw, (int)$s2['uid'], 'code', (bool)$s2['remember'], "ne restano $left");
      flash_set('ok', "Codice usato: non vale più. Te ne restano $left.");
      header('Location: security.php');
      exit;
    } else {
      access_fail($dbw, 'code');
      $err = 'Codice non valido, o già usato.';
    }
  } else {
    $row = access_password($dbw, trim((string)($_POST['username'] ?? '')), (string)($_POST['password'] ?? ''));
    if (!$row) {
      access_fail($dbw, 'password');
      $err = 'Credenziali non valide.';
    } elseif (two_step_on($dbw)) {
      access_step2_begin((int)$row['id'], !empty($_POST['remember']));
      header('Location: login.php?next=' . urlencode($next));
      exit;
    } else {
      access_login($dbw, (int)$row['id'], 'password', !empty($_POST['remember']));
      header('Location: ' . $next);
      exit;
    }
  }
}

$step2 = !$bootstrap && access_step2() !== null;
$passkeys = !$bootstrap && passkey_any($dbw);
$site = (string)(cfg()['site_name'] ?? 'snippet');
page_start($bootstrap ? 'Primo accesso' : ($step2 ? 'Ancora un passo' : 'Accesso'), '',
  ['sub' => $bootstrap ? 'Creazione dell\'account' : ($step2 ? 'La password è giusta. Ora serve una passkey o un codice.' : $site)]);
notice($err !== '' ? ['err', $err] : null);
?>
<div class="accesso">
  <?php if ($passkeys): ?>
  <div class="card" data-passkey-box hidden>
    <button class="btn go grande" type="button" data-passkey="login" data-next="<?=h($next)?>"><?=icon('chiave')?> Entra con una passkey</button>
    <p class="meta" data-passkey-say role="status">Con impronta, volto o PIN di questo dispositivo.</p>
  </div>
  <?php endif; ?>

  <?php if ($step2): ?>
  <form method="post" class="card" autocomplete="off">
    <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
    <input type="hidden" name="next" value="<?=h($next)?>">
    <label class="field">Codice di recupero
    <input name="code" required autocapitalize="none" spellcheck="false" placeholder="xxxx-xxxx-xxxx-xxxx"<?= $passkeys ? '' : ' autofocus' ?>></label>
    <p class="meta">Uno di quelli che hai salvato. Vale una volta sola.</p>
    <div class="azioni"><a href="login.php?da-capo">Ricomincia</a><button class="btn go" type="submit">Accedi</button></div>
  </form>
  <?php else: ?>
  <form method="post" class="card">
    <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
    <input type="hidden" name="next" value="<?=h($next)?>">

    <?php if ($bootstrap): ?>
      <p class="meta">Non esiste ancora nessun account. Crea qui il tuo: snippet è mono-utente.</p>
    <?php endif; ?>

    <label class="field">Username
    <input name="username" required autocomplete="username" autocapitalize="none" spellcheck="false"<?= $passkeys ? '' : ' autofocus' ?>
           value="<?=h((string)($_POST['username'] ?? ''))?>"
           <?= $bootstrap ? 'pattern="[A-Za-z0-9._\-]{2,32}"' : '' ?>></label>

    <label class="field">Password<?= $bootstrap ? ' (min 8 caratteri)' : '' ?>
    <input type="password" name="password" required <?= $bootstrap ? 'minlength="8" autocomplete="new-password"' : 'autocomplete="current-password"' ?>></label>

    <?php if ($bootstrap): ?>
      <label class="field">Ripeti password
      <input type="password" name="password2" required minlength="8" autocomplete="new-password"></label>
    <?php endif; ?>

    <label class="ricorda">
      <input type="checkbox" name="remember" value="1" checked>
      Ricordami su questo dispositivo per <?= REMEMBER_DAYS ?> giorni
    </label>

    <div class="azioni"><button class="btn go" type="submit"><?= $bootstrap ? 'Crea account' : 'Accedi' ?></button></div>
  </form>
  <?php endif; ?>
</div>
<?php if ($passkeys): ?><script src="assets/passkey.js" defer></script><?php endif; ?>
<?php page_end(); ?>
