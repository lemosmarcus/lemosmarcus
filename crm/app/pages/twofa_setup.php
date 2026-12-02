<?php
declare(strict_types=1);
require_once CRM_APP . '/views/layout.php';

// Ativação do 2FA: no primeiro login (usuário pendente) ou pela página Minha conta.
$u = current_user() ?: pending_user();
if (!$u) {
    redirect(url('login'));
}
$fromAccount = (bool) current_user();
if (empty($_SESSION['totp_setup_secret'])) {
    $_SESSION['totp_setup_secret'] = totp_new_secret();
}
$secret = $_SESSION['totp_setup_secret'];
$error = null;
$codes = null;

if (is_post()) {
    csrf_check();
    $step = totp_verify($secret, (string) ($_POST['code'] ?? ''));
    if ($step === null) {
        $error = 'Código inválido. Confira se o horário do celular está automático e tente de novo.';
    } else {
        db()->prepare('UPDATE users SET totp_secret = ?, totp_enabled = 1, totp_last_step = ? WHERE id = ?')
            ->execute([encrypt_secret($secret), $step, $u['id']]);
        forget_devices((int) $u['id']);
        unset($_SESSION['totp_setup_secret']);
        $codes = generate_recovery_codes((int) $u['id']);
        if (!$fromAccount) {
            complete_login((int) $u['id']);
        }
        if (!empty($_POST['trust'])) {
            remember_device((int) $u['id']);
        }
    }
}

layout_start('Ativar verificação em duas etapas', ['bare' => !$fromAccount, 'main_class' => $fromAccount ? 'container' : 'auth']);
?>
<div class="auth-card wide">
  <?php if ($codes): ?>
    <h1>Pronto, verificação ativada</h1>
    <p>Guarde estes <b>códigos de recuperação</b> num lugar seguro (por exemplo, no gerenciador de senhas). Cada um funciona uma vez, caso você perca o celular.</p>
    <div class="codes"><?php foreach ($codes as $c): ?><code><?= e($c) ?></code><?php endforeach; ?></div>
    <p><a class="btn btn-primary" href="<?= e(url('board')) ?>">Continuar para o CRM</a></p>
  <?php else: ?>
    <h1>Ative a verificação em duas etapas</h1>
    <ol class="steps">
      <li>Instale um app autenticador no celular (Google Authenticator, Microsoft Authenticator, Authy ou 1Password).</li>
      <li>No app, toque em <b>adicionar</b> e leia o QR code abaixo. Se preferir, digite a chave manualmente.</li>
      <li>Digite o código de 6 dígitos que aparecer no app.</li>
    </ol>
    <div class="qr-wrap">
      <div id="qrcode" data-qr="<?= e(totp_uri($secret, $u['email'])) ?>" aria-label="QR code para o app autenticador"></div>
      <div><small class="muted">Chave manual</small><code class="secret"><?= e(trim(chunk_split($secret, 4, ' '))) ?></code></div>
    </div>
    <?php if ($error): ?><div class="flash flash-error"><?= e($error) ?></div><?php endif; ?>
    <form method="post" class="stack">
      <?= csrf_field() ?>
      <label>Código de 6 dígitos<input name="code" required inputmode="numeric" autocomplete="one-time-code" maxlength="7" class="code-input"></label>
      <label class="check"><input type="checkbox" name="trust" value="1" checked> Confiar neste dispositivo por <?= (int) setting('trust_days', '30') ?> dias</label>
      <button class="btn btn-primary" type="submit">Ativar</button>
    </form>
  <?php endif; ?>
</div>
<?php layout_end([asset('vendor/qrcode-generator-1.4.4.js')]);
