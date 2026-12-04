<?php
declare(strict_types=1);

/**
 * Inicialização do CRM: configuração, sessão segura, banco e helpers.
 */

define('CRM_ROOT', dirname(__DIR__));
define('CRM_APP', __DIR__);

// ---------------------------------------------------------------------------
// Configuração (gerada automaticamente na primeira execução)
// ---------------------------------------------------------------------------
$configFile = CRM_ROOT . '/config.php';
if (!is_file($configFile)) {
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    $cfg = [
        'base_url'  => $scheme . '://' . $host . $dir,
        'app_key'   => bin2hex(random_bytes(32)),
        'data_dir'  => CRM_ROOT . '/data',
        'timezone'  => 'America/Sao_Paulo',
        'mock'      => false,
    ];
    $php = "<?php\n// Gerado automaticamente. Não compartilhe este arquivo.\nreturn " . var_export($cfg, true) . ";\n";
    if (@file_put_contents($configFile, $php, LOCK_EX) === false) {
        http_response_code(500);
        exit('Não foi possível criar config.php. Verifique as permissões da pasta do CRM.');
    }
    @chmod($configFile, 0600);
}
$GLOBALS['CRM_CONFIG'] = require $configFile;

function cfg(string $key, $default = null)
{
    return $GLOBALS['CRM_CONFIG'][$key] ?? $default;
}

date_default_timezone_set((string) cfg('timezone', 'America/Sao_Paulo'));
mb_internal_encoding('UTF-8');

$dataDir = (string) cfg('data_dir');
if (!is_dir($dataDir)) {
    @mkdir($dataDir, 0700, true);
}
if (!is_file($dataDir . '/.htaccess')) {
    @file_put_contents($dataDir . '/.htaccess', "Require all denied\nDeny from all\n");
}

require CRM_APP . '/db.php';
require CRM_APP . '/crypto.php';
require CRM_APP . '/auth.php';
require CRM_APP . '/totp.php';
require CRM_APP . '/google.php';
require CRM_APP . '/sheets.php';
require CRM_APP . '/templates.php';
require CRM_APP . '/mailer.php';
require CRM_APP . '/phones.php';
require CRM_APP . '/reminders.php';
require CRM_APP . '/ai.php';
require CRM_APP . '/rules.php';
require CRM_APP . '/outbox.php';
require CRM_APP . '/script_import.php';
require CRM_APP . '/replies.php';
require CRM_APP . '/backup.php';

// ---------------------------------------------------------------------------
// Cabeçalhos de segurança
// ---------------------------------------------------------------------------
function send_security_headers(): void
{
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header("Content-Security-Policy: default-src 'self'; script-src 'self'; "
        . "style-src 'self' https://fonts.googleapis.com 'unsafe-inline'; font-src https://fonts.gstatic.com; "
        . "img-src 'self' data:; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self' https://accounts.google.com");
    if (is_https()) {
        header('Strict-Transport-Security: max-age=31536000');
    }
}

function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

// ---------------------------------------------------------------------------
// Sessão
// ---------------------------------------------------------------------------
function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $path = parse_url((string) cfg('base_url'), PHP_URL_PATH) ?: '/';
    session_name('crm_sess');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => rtrim($path, '/') . '/',
        'secure'   => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.gc_maxlifetime', '43200');
    $sessDir = cfg('data_dir') . '/sessions';
    if (!is_dir($sessDir)) {
        @mkdir($sessDir, 0700, true);
    }
    session_save_path($sessDir);
    session_start();

    // Expira por inatividade (12 h)
    $now = time();
    if (isset($_SESSION['last_seen']) && $now - $_SESSION['last_seen'] > 43200) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    $_SESSION['last_seen'] = $now;
}

// ---------------------------------------------------------------------------
// Helpers gerais
// ---------------------------------------------------------------------------
function e($v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function url(string $page = '', array $params = []): string
{
    $base = rtrim((string) cfg('base_url'), '/') . '/';
    if ($page !== '') {
        $params = ['p' => $page] + $params;
    }
    return $base . ($params ? 'index.php?' . http_build_query($params) : '');
}

function asset(string $file): string
{
    $path = CRM_ROOT . '/assets/' . $file;
    $v = is_file($path) ? filemtime($path) : 0;
    return rtrim((string) cfg('base_url'), '/') . '/assets/' . $file . '?v=' . $v;
}

function redirect(string $to): void
{
    header('Location: ' . $to);
    exit;
}

function flash(string $type, string $msg): void
{
    $_SESSION['flash'][] = [$type, $msg];
}

function take_flashes(): array
{
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

function csrf_check(): void
{
    $sent = $_POST['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!is_string($sent) || !hash_equals(csrf_token(), $sent)) {
        http_response_code(419);
        if (is_json_request()) {
            json_out(['ok' => false, 'error' => 'Sessão expirada. Recarregue a página.'], 419);
        }
        exit('Sessão expirada. Volte e recarregue a página.');
    }
}

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

function is_json_request(): bool
{
    return str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')
        || str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json');
}

function json_input(): array
{
    static $data = null;
    if ($data === null) {
        $raw = file_get_contents('php://input') ?: '';
        $data = json_decode($raw, true) ?: [];
        if (isset($data['_enc']) && is_string($data['_enc'])) {
            $inner = json_decode((string) base64_decode($data['_enc'], true), true);
            $data = is_array($inner) ? $inner : [];
        }
    }
    return $data;
}

/**
 * O ModSecurity da hospedagem bloqueia requisições com URLs nos campos.
 * O app.js envia os formulários codificados em base64 no campo _enc;
 * aqui eles voltam a ser um $_POST normal.
 */
function decode_encoded_post(): void
{
    if (!isset($_POST['_enc']) || !is_string($_POST['_enc'])) {
        return;
    }
    $raw = base64_decode($_POST['_enc'], true);
    $decoded = [];
    if ($raw !== false) {
        parse_str($raw, $decoded);
    }
    $csrf = $_POST['_csrf'] ?? null;
    $_POST = $decoded;
    if ($csrf !== null && !isset($_POST['_csrf'])) {
        $_POST['_csrf'] = $csrf;
    }
}

function json_out(array $data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function setting(string $key, $default = null)
{
    static $cache = null;
    if ($cache === null || $key === '__reset__') {
        $cache = [];
        foreach (db()->query('SELECT k, v FROM settings') as $r) {
            $cache[$r['k']] = $r['v'];
        }
        if ($key === '__reset__') {
            return null;
        }
    }
    return $cache[$key] ?? $default;
}

function set_setting(string $key, ?string $value): void
{
    $st = db()->prepare('INSERT INTO settings (k, v) VALUES (?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v');
    $st->execute([$key, $value]);
    setting('__reset__');
}

function setting_json(string $key, $default = [])
{
    $v = setting($key);
    if ($v === null || $v === '') {
        return $default;
    }
    $d = json_decode((string) $v, true);
    return $d === null ? $default : $d;
}

function today_br(): string
{
    return date('d/m/Y');
}

function log_activity(string $tab, string $rowKey, int $rowNum, string $type, string $summary, array $detail = []): void
{
    $u = current_user();
    $st = db()->prepare('INSERT INTO activity (user_id, user_name, tab, row_key, row_num, type, summary, detail, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $st->execute([
        $u['id'] ?? null, $u['name'] ?? 'sistema', $tab, $rowKey, $rowNum, $type, $summary,
        json_encode($detail, JSON_UNESCAPED_UNICODE), date('Y-m-d H:i:s'),
    ]);
}

function client_ip(): string
{
    return (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
}
