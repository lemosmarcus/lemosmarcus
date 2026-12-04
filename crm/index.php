<?php
declare(strict_types=1);

require __DIR__ . '/app/bootstrap.php';

send_security_headers();
start_session();
decode_encoded_post();

$page = preg_replace('/[^a-z_]/', '', (string) ($_GET['p'] ?? ''));

$public = ['login', 'twofa', 'setup'];
$routes = [
    'setup', 'login', 'twofa', 'twofa_setup', 'logout',
    'board', 'list', 'lead', 'new', 'email', 'whatsapp',
    'templates', 'users', 'settings', 'account', 'api', 'attachment', 'followups', 'cases', 'auto', 'outbox', 'snippets', 'report', 'script',
];

if (users_count() === 0 && $page !== 'setup') {
    redirect(url('setup'));
}
if ($page === '') {
    $page = current_user() ? 'board' : 'login';
}
if (!in_array($page, $routes, true)) {
    http_response_code(404);
    exit('Página não encontrada.');
}
if (!in_array($page, $public, true)) {
    require_login();
    if ($page !== 'api') {
        maybe_send_due_reminders();
        maybe_process_outbox();
    }
}

try {
    require CRM_APP . '/pages/' . $page . '.php';
} catch (GoogleError $e) {
    if (is_json_request()) {
        json_out(['ok' => false, 'error' => $e->getMessage()], 502);
    }
    require_once CRM_APP . '/views/layout.php';
    layout_start('Erro de conexão');
    echo '<div class="card"><h1>Não foi possível falar com o Google</h1><p>' . e($e->getMessage()) . '</p>'
        . '<p><a class="btn" href="' . e(url('board')) . '">Voltar</a></p></div>';
    layout_end();
}
