<?php
declare(strict_types=1);

/**
 * Autenticação: senha (bcrypt/argon), bloqueio por tentativas,
 * verificação em duas etapas (TOTP) e dispositivos confiáveis.
 */

const LOGIN_MAX_ATTEMPTS = 6;
const LOGIN_WINDOW = 900; // 15 min

function current_user(): ?array
{
    if (isset($GLOBALS['CRM_ACTING_USER'])) {
        return $GLOBALS['CRM_ACTING_USER']; // envios da fila: em nome de quem agendou
    }
    static $user = false;
    if ($user !== false && ($user === null || ($user['id'] ?? 0) === ($_SESSION['uid'] ?? 0))) {
        return $user;
    }
    $uid = $_SESSION['uid'] ?? null;
    if (!$uid) {
        return $user = null;
    }
    $st = db()->prepare('SELECT * FROM users WHERE id = ? AND active = 1');
    $st->execute([$uid]);
    $user = $st->fetch() ?: null;
    if (!$user) {
        unset($_SESSION['uid']);
    }
    return $user;
}

function is_admin(): bool
{
    return (current_user()['role'] ?? '') === 'admin';
}

function require_login(): array
{
    $u = current_user();
    if (!$u) {
        if (is_json_request()) {
            json_out(['ok' => false, 'error' => 'Faça login novamente.'], 401);
        }
        redirect(url('login'));
    }
    if ((int) $u['must_change_password'] === 1 && ($_GET['p'] ?? '') !== 'account' && ($_GET['p'] ?? '') !== 'logout') {
        flash('info', 'Defina uma nova senha para continuar.');
        redirect(url('account'));
    }
    return $u;
}

function require_admin(): array
{
    $u = require_login();
    if ($u['role'] !== 'admin') {
        http_response_code(403);
        if (is_json_request()) {
            json_out(['ok' => false, 'error' => 'Acesso restrito a administradores.'], 403);
        }
        exit('Acesso restrito a administradores.');
    }
    return $u;
}

function users_count(): int
{
    return (int) db()->query('SELECT COUNT(*) FROM users')->fetchColumn();
}

function hash_password(string $pw): string
{
    return password_hash($pw, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT);
}

function password_problem(string $pw): ?string
{
    if (mb_strlen($pw) < 10) {
        return 'A senha precisa ter pelo menos 10 caracteres.';
    }
    if (!preg_match('/[A-Za-z]/', $pw) || !preg_match('/\d/', $pw)) {
        return 'Use letras e números na senha.';
    }
    return null;
}

// ---------------------------------------------------------------------------
// Limite de tentativas
// ---------------------------------------------------------------------------
function throttle_keys(string $email): array
{
    return ['ip:' . client_ip(), 'user:' . mb_strtolower(trim($email))];
}

function is_throttled(string $email): bool
{
    $since = time() - LOGIN_WINDOW;
    db()->prepare('DELETE FROM login_attempts WHERE at < ?')->execute([time() - 86400]);
    $st = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE k = ? AND at >= ?');
    foreach (throttle_keys($email) as $k) {
        $st->execute([$k, $since]);
        if ((int) $st->fetchColumn() >= LOGIN_MAX_ATTEMPTS) {
            return true;
        }
    }
    return false;
}

function record_failure(string $email): void
{
    $st = db()->prepare('INSERT INTO login_attempts (k, at) VALUES (?, ?)');
    foreach (throttle_keys($email) as $k) {
        $st->execute([$k, time()]);
    }
}

function clear_failures(string $email): void
{
    $st = db()->prepare('DELETE FROM login_attempts WHERE k = ?');
    foreach (throttle_keys($email) as $k) {
        $st->execute([$k]);
    }
}

// ---------------------------------------------------------------------------
// Login
// ---------------------------------------------------------------------------
/** Retorna: 'ok', '2fa', '2fa_setup' ou mensagem de erro. */
function attempt_login(string $email, string $password): string
{
    if (is_throttled($email)) {
        return 'Muitas tentativas. Aguarde 15 minutos e tente de novo.';
    }
    $st = db()->prepare('SELECT * FROM users WHERE email = ?');
    $st->execute([trim($email)]);
    $u = $st->fetch();
    // Compara mesmo sem usuário, para não revelar quais e-mails existem
    $hash = $u['password_hash'] ?? password_hash(random_bytes(8), PASSWORD_DEFAULT);
    $valid = password_verify($password, $hash);
    if (!$u || !$valid || !(int) $u['active']) {
        record_failure($email);
        usleep(random_int(150000, 400000));
        return 'E-mail ou senha incorretos.';
    }
    if (password_needs_rehash($u['password_hash'], defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT)) {
        db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([hash_password($password), $u['id']]);
    }
    clear_failures($email);

    $uid = (int) $u['id'];
    $needs2fa = setting('require_2fa', '1') === '1' || (int) $u['totp_enabled'] === 1;
    if (!$needs2fa || trusted_device_valid($uid)) {
        complete_login($uid);
        return 'ok';
    }
    session_regenerate_id(true);
    $_SESSION['pending_uid'] = $uid;
    $_SESSION['pending_at'] = time();

    // 1ª opção: código por e-mail (enviado pelo Gmail conectado)
    if (send_login_code($u)) {
        return '2fa';
    }
    // 2ª opção: app autenticador, para quem o ativou
    if ((int) $u['totp_enabled']) {
        $_SESSION['twofa_mode'] = 'app';
        return '2fa';
    }
    // Sem como enviar o código: só o administrador entra, para poder
    // conectar (ou reconectar) a conta Google em Configurações.
    if ($u['role'] === 'admin') {
        complete_login($uid);
        flash('error', 'Verificação por e-mail indisponível: a conta Google não está conectada. Conecte em Configurações.');
        return 'ok';
    }
    unset($_SESSION['pending_uid'], $_SESSION['pending_at']);
    return 'Não foi possível enviar o código de acesso por e-mail. Avise o administrador do CRM.';
}

const LOGIN_CODE_TTL = 600;

/** Gera e envia por e-mail um código de 6 dígitos. Retorna false se não deu para enviar. */
function send_login_code(array $u): bool
{
    if (!google_connected() || sender_email() === '') {
        return false;
    }
    $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $body = "Olá, " . first_name((string) $u['name']) . ".\n\n"
        . "Seu código de acesso ao CRM é: $code\n\n"
        . "Ele vale por 10 minutos. Se não foi você que tentou entrar, ignore este e-mail e troque a sua senha.\n\n"
        . "CRM Marcus Lemos";
    try {
        $mime = build_mime('CRM Marcus Lemos', sender_email(), [$u['email']], 'Código de acesso ao CRM: ' . $code, $body);
        gmail_submit($mime, true);
    } catch (Throwable $e) {
        error_log('CRM: falha ao enviar código de acesso: ' . $e->getMessage());
        return false;
    }
    $_SESSION['twofa_mode'] = 'email';
    $_SESSION['login_code'] = [
        'hash'     => password_hash($code, PASSWORD_DEFAULT),
        'expires'  => time() + LOGIN_CODE_TTL,
        'tries'    => 0,
        'sent_at'  => time(),
    ];
    return true;
}

/** Confere o código de e-mail (máx. 5 tentativas por código). */
function verify_login_code(string $code): bool
{
    $c = $_SESSION['login_code'] ?? null;
    if (!$c || time() > $c['expires'] || $c['tries'] >= 5) {
        return false;
    }
    $_SESSION['login_code']['tries']++;
    $code = preg_replace('/\D/', '', $code);
    if (strlen($code) === 6 && password_verify($code, $c['hash'])) {
        unset($_SESSION['login_code']);
        return true;
    }
    return false;
}

function mask_email(string $email): string
{
    [$user, $domain] = array_pad(explode('@', $email, 2), 2, '');
    return mb_substr($user, 0, 2) . str_repeat('•', max(1, mb_strlen($user) - 2)) . '@' . $domain;
}

function pending_user(): ?array
{
    $id = $_SESSION['pending_uid'] ?? null;
    if (!$id || time() - ($_SESSION['pending_at'] ?? 0) > 600) {
        unset($_SESSION['pending_uid'], $_SESSION['pending_at']);
        return null;
    }
    $st = db()->prepare('SELECT * FROM users WHERE id = ? AND active = 1');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

function complete_login(int $uid): void
{
    session_regenerate_id(true);
    unset($_SESSION['pending_uid'], $_SESSION['pending_at'], $_SESSION['totp_setup_secret'],
        $_SESSION['login_code'], $_SESSION['twofa_mode']);
    $_SESSION['uid'] = $uid;
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    db()->prepare('UPDATE users SET last_login = ? WHERE id = ?')->execute([date('Y-m-d H:i:s'), $uid]);
}

function logout(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
}

/** Verifica código TOTP ou código de recuperação. */
function verify_second_factor(array $u, string $code): bool
{
    $code = trim($code);
    $step = totp_verify((string) decrypt_secret($u['totp_secret']), $code, (int) $u['totp_last_step']);
    if ($step !== null) {
        db()->prepare('UPDATE users SET totp_last_step = ? WHERE id = ?')->execute([$step, $u['id']]);
        return true;
    }
    // Código de recuperação (uso único)
    $codes = json_decode((string) $u['recovery_codes'], true) ?: [];
    $norm = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code));
    foreach ($codes as $i => $h) {
        if ($norm !== '' && password_verify($norm, $h)) {
            unset($codes[$i]);
            db()->prepare('UPDATE users SET recovery_codes = ? WHERE id = ?')
                ->execute([json_encode(array_values($codes)), $u['id']]);
            return true;
        }
    }
    return false;
}

function generate_recovery_codes(int $uid): array
{
    $plain = [];
    $hashes = [];
    for ($i = 0; $i < 8; $i++) {
        $c = strtoupper(bin2hex(random_bytes(5)));
        $plain[] = substr($c, 0, 5) . '-' . substr($c, 5);
        $hashes[] = password_hash($c, PASSWORD_DEFAULT);
    }
    db()->prepare('UPDATE users SET recovery_codes = ? WHERE id = ?')->execute([json_encode($hashes), $uid]);
    return $plain;
}

// ---------------------------------------------------------------------------
// Dispositivos confiáveis (não pedir o código a cada login)
// ---------------------------------------------------------------------------
function trusted_cookie_name(): string
{
    return 'crm_td';
}

function remember_device(int $uid): void
{
    $days = max(1, (int) setting('trust_days', '30'));
    $token = bin2hex(random_bytes(32));
    $expires = time() + $days * 86400;
    db()->prepare('INSERT INTO trusted_devices (user_id, token_hash, user_agent, expires_at, created_at) VALUES (?, ?, ?, ?, ?)')
        ->execute([$uid, hash('sha256', $token), mb_substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 200), date('Y-m-d H:i:s', $expires), date('Y-m-d H:i:s')]);
    $id = (int) db()->lastInsertId();
    $path = parse_url((string) cfg('base_url'), PHP_URL_PATH) ?: '/';
    setcookie(trusted_cookie_name(), $id . ':' . $token, [
        'expires' => $expires, 'path' => rtrim($path, '/') . '/', 'secure' => is_https(),
        'httponly' => true, 'samesite' => 'Lax',
    ]);
}

function trusted_device_valid(int $uid): bool
{
    $c = $_COOKIE[trusted_cookie_name()] ?? '';
    if (!preg_match('/^(\d+):([a-f0-9]{64})$/', $c, $m)) {
        return false;
    }
    $st = db()->prepare('SELECT * FROM trusted_devices WHERE id = ? AND user_id = ? AND expires_at > ?');
    $st->execute([(int) $m[1], $uid, date('Y-m-d H:i:s')]);
    $row = $st->fetch();
    return $row && hash_equals($row['token_hash'], hash('sha256', $m[2]));
}

function forget_devices(int $uid): void
{
    db()->prepare('DELETE FROM trusted_devices WHERE user_id = ?')->execute([$uid]);
}
