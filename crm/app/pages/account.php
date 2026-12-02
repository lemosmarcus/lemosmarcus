<?php
declare(strict_types=1);
require_once CRM_APP . '/views/layout.php';

$u = current_user();
$codes = null;

if (is_post()) {
    csrf_check();
    $act = $_POST['action'] ?? '';
    if ($act === 'password') {
        $cur = (string) ($_POST['current'] ?? '');
        $new = (string) ($_POST['new'] ?? '');
        if (!password_verify($cur, $u['password_hash'])) {
            flash('error', 'Senha atual incorreta.');
        } elseif ($p = password_problem($new)) {
            flash('error', $p);
        } elseif ($new !== ($_POST['new2'] ?? '')) {
            flash('error', 'As senhas não conferem.');
        } else {
            db()->prepare('UPDATE users SET password_hash = ?, must_change_password = 0 WHERE id = ?')->execute([hash_password($new), $u['id']]);
            session_regenerate_id(true);
            flash('success', 'Senha alterada.');
            if ((int) $u['must_change_password'] === 1) {
                redirect(url('board'));
            }
        }
    } elseif ($act === 'codes' && $u['totp_enabled']) {
        $_SESSION['new_codes'] = generate_recovery_codes((int) $u['id']);
    } elseif ($act === 'forget') {
        forget_devices((int) $u['id']);
        flash('success', 'Todos os dispositivos confiáveis foram esquecidos. O código será pedido no próximo login.');
    } elseif ($act === 'disable_2fa' && setting('require_2fa', '1') !== '1') {
        db()->prepare('UPDATE users SET totp_secret = NULL, totp_enabled = 0, recovery_codes = NULL WHERE id = ?')->execute([$u['id']]);
        forget_devices((int) $u['id']);
        flash('success', 'Verificação em duas etapas desativada.');
    }
    redirect(url('account'));
}
$codes = $_SESSION['new_codes'] ?? null;
unset($_SESSION['new_codes']);
$devices = db()->prepare('SELECT * FROM trusted_devices WHERE user_id = ? AND expires_at > ? ORDER BY id DESC');
$devices->execute([$u['id'], date('Y-m-d H:i:s')]);
$devices = $devices->fetchAll();

layout_start('Minha conta', ['active' => 'account']);
?>
<h1>Minha conta</h1>
<p class="muted"><?= e($u['name']) ?> · <?= e($u['email']) ?> · <?= $u['role'] === 'admin' ? 'Admin' : 'Comercial' ?></p>

<section class="card">
  <h2>Senha</h2>
  <form method="post" class="grid3">
    <?= csrf_field() ?><input type="hidden" name="action" value="password">
    <label>Senha atual<input type="password" name="current" required autocomplete="current-password"></label>
    <label>Nova senha<input type="password" name="new" required minlength="10" autocomplete="new-password"></label>
    <label>Repita a nova senha<input type="password" name="new2" required minlength="10" autocomplete="new-password"></label>
    <div><button class="btn btn-primary" type="submit">Alterar senha</button></div>
  </form>
</section>

<section class="card">
  <h2>Verificação em duas etapas</h2>
  <?php if ($u['totp_enabled']): ?>
    <p>✔ Ativa. O código é pedido em dispositivos novos e a cada <?= (int) setting('trust_days', '30') ?> dias.</p>
    <?php if ($codes): ?><p>Novos códigos de recuperação (os anteriores deixaram de valer):</p><div class="codes"><?php foreach ($codes as $c): ?><code><?= e($c) ?></code><?php endforeach; ?></div><?php endif; ?>
    <div class="row-actions">
      <form method="post" class="inline"><?= csrf_field() ?><button class="btn" name="action" value="codes" data-confirm="Gerar novos códigos de recuperação?">Gerar novos códigos de recuperação</button></form>
      <a class="btn" href="<?= e(url('twofa_setup')) ?>">Trocar de celular</a>
      <?php if (setting('require_2fa', '1') !== '1'): ?><form method="post" class="inline"><?= csrf_field() ?><button class="btn btn-danger" name="action" value="disable_2fa">Desativar</button></form><?php endif; ?>
    </div>
  <?php else: ?>
    <p>Desativada.</p><a class="btn btn-primary" href="<?= e(url('twofa_setup')) ?>">Ativar</a>
  <?php endif; ?>
</section>

<section class="card">
  <h2>Dispositivos confiáveis</h2>
  <?php if (!$devices): ?><p class="muted small">Nenhum.</p><?php endif; ?>
  <ul class="att-admin"><?php foreach ($devices as $d): ?><li><?= e(mb_strimwidth((string) $d['user_agent'], 0, 80, '…')) ?> <span class="muted small">até <?= e(date('d/m/Y', strtotime($d['expires_at']))) ?></span></li><?php endforeach; ?></ul>
  <?php if ($devices): ?><form method="post"><?= csrf_field() ?><button class="btn" name="action" value="forget">Esquecer todos</button></form><?php endif; ?>
</section>
<?php
layout_end();
