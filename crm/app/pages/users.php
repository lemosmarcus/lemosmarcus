<?php
declare(strict_types=1);
require_once CRM_APP . '/views/layout.php';

$me = require_admin();
$newPassword = null;

function admins_active(): int
{
    return (int) db()->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND active = 1")->fetchColumn();
}

function temp_password(): string
{
    $alphabet = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $s = '';
    for ($i = 0; $i < 12; $i++) {
        $s .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }
    return $s . random_int(10, 99);
}

if (is_post()) {
    csrf_check();
    $act = $_POST['action'] ?? '';
    $id = (int) ($_POST['id'] ?? 0);
    $st = db()->prepare('SELECT * FROM users WHERE id = ?');
    $st->execute([$id]);
    $target = $st->fetch();

    if ($act === 'create') {
        $name = trim((string) ($_POST['name'] ?? ''));
        $email = trim((string) ($_POST['email'] ?? ''));
        $role = ($_POST['role'] ?? '') === 'admin' ? 'admin' : 'comercial';
        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            flash('error', 'Informe nome e e-mail válidos.');
        } else {
            $pw = temp_password();
            try {
                db()->prepare('INSERT INTO users (name, email, password_hash, role, must_change_password, created_at) VALUES (?, ?, ?, ?, 1, ?)')
                    ->execute([$name, $email, hash_password($pw), $role, date('Y-m-d H:i:s')]);
                $_SESSION['show_pw'] = [$email, $pw];
                flash('success', 'Usuário criado.');
            } catch (PDOException $e) {
                flash('error', 'Já existe um usuário com esse e-mail.');
            }
        }
    } elseif ($target) {
        $self = (int) $target['id'] === (int) $me['id'];
        $lastAdmin = $target['role'] === 'admin' && admins_active() <= 1;
        switch ($act) {
            case 'role':
                $role = ($_POST['role'] ?? '') === 'admin' ? 'admin' : 'comercial';
                if ($lastAdmin && $role !== 'admin') {
                    flash('error', 'Precisa existir pelo menos um administrador.');
                } else {
                    db()->prepare('UPDATE users SET role = ? WHERE id = ?')->execute([$role, $id]);
                    flash('success', 'Perfil atualizado.');
                }
                break;
            case 'toggle':
                if ($self || ($lastAdmin && $target['active'])) {
                    flash('error', 'Você não pode desativar este usuário.');
                } else {
                    db()->prepare('UPDATE users SET active = 1 - active WHERE id = ?')->execute([$id]);
                    forget_devices($id);
                    flash('success', $target['active'] ? 'Usuário desativado.' : 'Usuário reativado.');
                }
                break;
            case 'reset_pw':
                $pw = temp_password();
                db()->prepare('UPDATE users SET password_hash = ?, must_change_password = 1 WHERE id = ?')->execute([hash_password($pw), $id]);
                forget_devices($id);
                $_SESSION['show_pw'] = [$target['email'], $pw];
                flash('success', 'Senha redefinida.');
                break;
            case 'reset_2fa':
                db()->prepare('UPDATE users SET totp_secret = NULL, totp_enabled = 0, recovery_codes = NULL WHERE id = ?')->execute([$id]);
                forget_devices($id);
                flash('success', 'Verificação em duas etapas zerada. No próximo login, ' . $target['name'] . ' cadastra o app de novo.');
                break;
        }
    }
    redirect(url('users'));
}

$show = $_SESSION['show_pw'] ?? null;
unset($_SESSION['show_pw']);
$users = db()->query('SELECT * FROM users ORDER BY active DESC, name')->fetchAll();

layout_start('Usuários', ['active' => 'users']);
?>
<h1>Usuários</h1>
<?php if ($show): ?>
  <div class="card highlight">
    <p>Senha provisória de <b><?= e($show[0]) ?></b> (aparece só agora; a pessoa troca no primeiro acesso):</p>
    <p><code class="secret"><?= e($show[1]) ?></code></p>
    <p class="small muted">Endereço de acesso: <?= e(url()) ?></p>
  </div>
<?php endif; ?>

<div class="table-wrap card">
<table class="leads users">
  <thead><tr><th>Nome</th><th>E-mail</th><th>Perfil</th><th>2 etapas</th><th>Último acesso</th><th></th></tr></thead>
  <tbody>
  <?php foreach ($users as $u): ?>
    <tr class="<?= $u['active'] ? '' : 'inactive' ?>">
      <td><?= e($u['name']) ?><?= $u['active'] ? '' : ' <span class="badge s-lost">inativo</span>' ?></td>
      <td><?= e($u['email']) ?></td>
      <td>
        <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="role"><input type="hidden" name="id" value="<?= (int) $u['id'] ?>">
          <select name="role" data-autosubmit aria-label="Perfil"><option value="admin" <?= $u['role'] === 'admin' ? 'selected' : '' ?>>Admin</option><option value="comercial" <?= $u['role'] === 'comercial' ? 'selected' : '' ?>>Comercial</option></select>
        </form>
      </td>
      <td><?= $u['totp_enabled'] ? '✔ ativa' : '<span class="muted">pendente</span>' ?></td>
      <td class="small"><?= $u['last_login'] ? e(date('d/m/Y H:i', strtotime($u['last_login']))) : '—' ?></td>
      <td class="nowrap">
        <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $u['id'] ?>">
          <button class="btn btn-sm" name="action" value="reset_pw" data-confirm="Gerar nova senha provisória?">Nova senha</button>
          <?php if ($u['totp_enabled']): ?><button class="btn btn-sm" name="action" value="reset_2fa" data-confirm="Zerar a verificação em duas etapas deste usuário?">Zerar 2 etapas</button><?php endif; ?>
          <?php if ((int) $u['id'] !== (int) $me['id']): ?><button class="btn btn-sm" name="action" value="toggle"><?= $u['active'] ? 'Desativar' : 'Reativar' ?></button><?php endif; ?>
        </form>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>

<h2 class="section">Novo usuário</h2>
<form method="post" class="card grid3">
  <?= csrf_field() ?><input type="hidden" name="action" value="create">
  <label>Nome<input name="name" required></label>
  <label>E-mail<input type="email" name="email" required></label>
  <label>Perfil<select name="role"><option value="comercial">Comercial (vê e edita leads, envia e-mails e WhatsApp)</option><option value="admin">Admin (também gerencia usuários e configurações)</option></select></label>
  <div><button class="btn btn-primary" type="submit">Criar usuário</button></div>
</form>
<?php
layout_end();
