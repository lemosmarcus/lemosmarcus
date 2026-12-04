<?php
declare(strict_types=1);

// Disparo dos lembretes de follow-up e da fila de e-mails agendados.
// No cPanel > Cron Jobs, a cada 5 minutos:
//   /usr/local/bin/php -q /caminho/para/public_html/crm/cron.php >/dev/null 2>&1
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
require __DIR__ . '/app/bootstrap.php';

set_setting('reminders_cron_at', (string) time());
$n = send_due_reminders();
if ($n > 0) {
    echo "Lembretes enviados: $n\n";
}
// Respostas (cancela follow-ups de quem respondeu), fila de e-mails (por até
// 4 minutos, respeitando o intervalo; o próximo cron continua) e backup semanal.
set_time_limit(300);
$r = run_background_jobs(['replies' => true, 'outbox' => true, 'backup' => backup_due(), 'script' => script_sync_due()], 20, 240);
foreach (['replies' => 'Respostas novas', 'bounces' => 'E-mails que voltaram', 'sent' => 'E-mails da fila enviados'] as $k => $label) {
    if ($r[$k] > 0) {
        echo "$label: {$r[$k]}\n";
    }
}
if ($r['backup'] !== '') {
    echo "Backup enviado para {$r['backup']}\n";
}
