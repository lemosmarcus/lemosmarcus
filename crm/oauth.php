<?php
declare(strict_types=1);

// Retorno da autorização do Google (URI de redirecionamento cadastrada no Google Cloud)
require __DIR__ . '/app/bootstrap.php';

send_security_headers();
start_session();
require_admin();

$state = (string) ($_GET['state'] ?? '');
if ($state === '' || !hash_equals((string) ($_SESSION['oauth_state'] ?? ''), $state)) {
    flash('error', 'Falha de segurança na autorização do Google (state inválido). Tente de novo.');
    redirect(url('settings'));
}
unset($_SESSION['oauth_state']);

if (!empty($_GET['error'])) {
    flash('error', 'Autorização cancelada no Google: ' . (string) $_GET['error']);
    redirect(url('settings'));
}

try {
    google_exchange_code((string) ($_GET['code'] ?? ''));
    set_setting('last_sync', '0');
    flash('success', 'Conta Google conectada' . (setting('google_account_email') ? ': ' . setting('google_account_email') : '') . '.');
} catch (GoogleError $e) {
    flash('error', $e->getMessage());
}
redirect(url('settings'));
