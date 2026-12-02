<?php
declare(strict_types=1);
require_once CRM_APP . '/views/layout.php';

// Primeira execução: cria o administrador. Exige o código gravado em
// data/setup-token.txt, para que ninguém além de quem tem acesso ao servidor
// consiga fazer a instalação.
if (users_count() > 0) {
    redirect(url('login'));
}
$tokenFile = cfg('data_dir') . '/setup-token.txt';
if (!is_file($tokenFile)) {
    file_put_contents($tokenFile, strtoupper(bin2hex(random_bytes(6))) . "\n");
    @chmod($tokenFile, 0600);
}
$token = trim((string) file_get_contents($tokenFile));
$error = null;

if (is_post()) {
    csrf_check();
    $name = trim((string) ($_POST['name'] ?? ''));
    $email = trim((string) ($_POST['email'] ?? ''));
    $pw = (string) ($_POST['password'] ?? '');
    if (!hash_equals($token, strtoupper(trim((string) ($_POST['token'] ?? ''))))) {
        $error = 'Código de instalação incorreto.';
    } elseif ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Informe nome e e-mail válidos.';
    } elseif ($p = password_problem($pw)) {
        $error = $p;
    } elseif ($pw !== ($_POST['password2'] ?? '')) {
        $error = 'As senhas não conferem.';
    } else {
        db()->prepare('INSERT INTO users (name, email, password_hash, role, created_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$name, $email, hash_password($pw), 'admin', date('Y-m-d H:i:s')]);
        @unlink($tokenFile);
        flash('success', 'Administrador criado. Entre com seu e-mail e senha.');
        redirect(url('login'));
    }
}

layout_start('Instalação', ['bare' => true, 'main_class' => 'auth']);
?>
<div class="auth-card">
  <div class="auth-brand"><span class="logo">ML</span><div><b>CRM Marcus Lemos</b><small>Instalação</small></div></div>
  <h1>Criar administrador</h1>
  <p class="muted">O código de instalação está no arquivo <code>data/setup-token.txt</code>, dentro da pasta do CRM no servidor.</p>
  <?php if ($error): ?><div class="flash flash-error"><?= e($error) ?></div><?php endif; ?>
  <form method="post" class="stack">
    <?= csrf_field() ?>
    <label>Código de instalação<input name="token" required autocomplete="off"></label>
    <label>Nome<input name="name" required value="<?= e($_POST['name'] ?? '') ?>"></label>
    <label>E-mail<input type="email" name="email" required value="<?= e($_POST['email'] ?? '') ?>"></label>
    <label>Senha (mín. 10 caracteres, letras e números)<input type="password" name="password" required minlength="10" autocomplete="new-password"></label>
    <label>Repita a senha<input type="password" name="password2" required minlength="10" autocomplete="new-password"></label>
    <button class="btn btn-primary" type="submit">Criar e continuar</button>
  </form>
</div>
<?php layout_end();
