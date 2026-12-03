<?php
declare(strict_types=1);

// Disparo dos lembretes de follow-up por e-mail.
// No cPanel > Cron Jobs, a cada 15 minutos:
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
