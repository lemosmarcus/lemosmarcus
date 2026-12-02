<?php
declare(strict_types=1);
require_once CRM_APP . '/views/layout.php';

$u = pending_user();
if (!$u || !(int) $u['totp_enabled']) {
    redirect(url('login'));
}
$error = null;
if (is_post()) {
    csrf_check();
    if (is_throttled($u['email'])) {
        $error = 'Muitas tentativas. Aguarde 15 minutos.';
    } elseif (verify_second_factor($u, (string) ($_POST['code'] ?? ''))) {
        clear_failures($u['email']);
        complete_login((int) $u['id']);
        if (!empty($_POST['trust'])) {
            remember_device((int) $u['id']);
        }
        redirect(url('board'));
    } else {
        record_failure($u['email']);
        $error = 'Código inválido. Confira o horário do celular e tente de novo.';
    }
}
$days = (int) setting('trust_days', '30');

layout_start('Verificação em duas etapas', ['bare' => true, 'main_class' => 'auth']);
?>
<div class="auth-card">
  <div class="auth-brand"><span class="logo">ML</span><div><b>CRM Marcus Lemos</b><small>Verificação em duas etapas</small></div></div>
  <h1>Digite o código</h1>
  <p class="muted">Abra o app autenticador no celular e digite o código de 6 dígitos. Sem acesso ao app, use um dos códigos de recuperação.</p>
  <?php if ($error): ?><div class="flash flash-error"><?= e($error) ?></div><?php endif; ?>
  <form method="post" class="stack">
    <?= csrf_field() ?>
    <label>Código<input name="code" required autofocus inputmode="numeric" autocomplete="one-time-code" maxlength="11" class="code-input"></label>
    <label class="check"><input type="checkbox" name="trust" value="1" checked> Confiar neste dispositivo por <?= $days ?> dias (não pedir o código de novo)</label>
    <button class="btn btn-primary" type="submit">Verificar</button>
  </form>
  <p class="small"><a href="<?= e(url('login')) ?>">Voltar</a></p>
</div>
<?php layout_end();
