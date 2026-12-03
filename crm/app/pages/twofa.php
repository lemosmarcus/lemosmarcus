<?php
declare(strict_types=1);
require_once CRM_APP . '/views/layout.php';

// Segunda etapa do login: código enviado por e-mail (padrão) ou do app autenticador.
$u = pending_user();
if (!$u) {
    redirect(url('login'));
}
$mode = $_SESSION['twofa_mode'] ?? 'email';
$hasApp = (int) $u['totp_enabled'] === 1;
$error = null;

if (is_post()) {
    csrf_check();
    $act = $_POST['action'] ?? 'verify';
    if ($act === 'resend') {
        $last = $_SESSION['login_code']['sent_at'] ?? 0;
        if (time() - $last < 60) {
            $error = 'Aguarde um minuto para pedir outro código.';
        } elseif (send_login_code($u)) {
            flash('success', 'Enviamos um novo código.');
            redirect(url('twofa'));
        } else {
            $error = 'Não foi possível enviar o código agora.';
        }
    } elseif ($act === 'use_app' && $hasApp) {
        $_SESSION['twofa_mode'] = 'app';
        redirect(url('twofa'));
    } elseif ($act === 'use_email') {
        if (send_login_code($u)) {
            redirect(url('twofa'));
        }
        $error = 'Não foi possível enviar o código por e-mail.';
    } else {
        $code = (string) ($_POST['code'] ?? '');
        if (is_throttled($u['email'])) {
            $error = 'Muitas tentativas. Aguarde 15 minutos.';
        } elseif (($mode === 'email' && verify_login_code($code))
            || ($mode !== 'email' && $hasApp && verify_second_factor($u, $code))) {
            clear_failures($u['email']);
            complete_login((int) $u['id']);
            if (!empty($_POST['trust'])) {
                remember_device((int) $u['id']);
            }
            redirect(url('board'));
        } else {
            record_failure($u['email']);
            $error = $mode === 'email'
                ? 'Código inválido ou expirado. Confira o e-mail mais recente ou peça um novo código.'
                : 'Código inválido. Confira o horário do celular e tente de novo.';
        }
    }
}
$days = (int) setting('trust_days', '30');

layout_start('Verificação em duas etapas', ['bare' => true, 'main_class' => 'auth']);
?>
<div class="auth-card">
  <div class="auth-brand"><span class="logo">ML</span><div><b>CRM Marcus Lemos</b><small>Verificação em duas etapas</small></div></div>
  <h1>Digite o código</h1>
  <?php if ($mode === 'email'): ?>
    <p class="muted">Enviamos um código de 6 dígitos para <b><?= e(mask_email($u['email'])) ?></b>. Ele vale por 10 minutos.</p>
  <?php else: ?>
    <p class="muted">Abra o app autenticador no celular e digite o código de 6 dígitos, ou use um código de recuperação.</p>
  <?php endif; ?>
  <?php foreach (take_flashes() as [$type, $msg]): ?><div class="flash flash-<?= e($type) ?>"><?= e($msg) ?></div><?php endforeach; ?>
  <?php if ($error): ?><div class="flash flash-error"><?= e($error) ?></div><?php endif; ?>
  <form method="post" class="stack">
    <?= csrf_field() ?><input type="hidden" name="action" value="verify">
    <label>Código<input name="code" required autofocus inputmode="numeric" autocomplete="one-time-code" maxlength="11" class="code-input"></label>
    <label class="check"><input type="checkbox" name="trust" value="1" checked> Lembrar este dispositivo por <?= $days ?> dias (não pedir o código de novo)</label>
    <button class="btn btn-primary" type="submit">Entrar</button>
  </form>
  <form method="post" class="row-actions">
    <?= csrf_field() ?>
    <?php if ($mode === 'email'): ?>
      <button class="btn btn-sm" name="action" value="resend">Reenviar código</button>
      <?php if ($hasApp): ?><button class="btn btn-sm" name="action" value="use_app">Usar o app autenticador</button><?php endif; ?>
    <?php else: ?>
      <button class="btn btn-sm" name="action" value="use_email">Receber código por e-mail</button>
    <?php endif; ?>
  </form>
  <p class="small"><a href="<?= e(url('login')) ?>">Voltar</a></p>
</div>
<?php layout_end();
