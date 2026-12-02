<?php
declare(strict_types=1);
require_once CRM_APP . '/views/layout.php';

if (current_user()) {
    redirect(url('board'));
}
$error = null;
if (is_post()) {
    csrf_check();
    $res = attempt_login((string) ($_POST['email'] ?? ''), (string) ($_POST['password'] ?? ''));
    if ($res === 'ok') {
        redirect(url('board'));
    } elseif ($res === '2fa') {
        redirect(url('twofa'));
    } elseif ($res === '2fa_setup') {
        redirect(url('twofa_setup'));
    }
    $error = $res;
}

layout_start('Entrar', ['bare' => true, 'main_class' => 'auth']);
?>
<div class="auth-card">
  <div class="auth-brand"><span class="logo">ML</span><div><b>CRM Marcus Lemos</b><small>Palestras e prospecção</small></div></div>
  <h1>Entrar</h1>
  <?php if ($error): ?><div class="flash flash-error"><?= e($error) ?></div><?php endif; ?>
  <form method="post" class="stack">
    <?= csrf_field() ?>
    <label>E-mail<input type="email" name="email" required autofocus autocomplete="username" value="<?= e($_POST['email'] ?? '') ?>"></label>
    <label>Senha<input type="password" name="password" required autocomplete="current-password"></label>
    <button class="btn btn-primary" type="submit">Entrar</button>
  </form>
</div>
<?php layout_end();
