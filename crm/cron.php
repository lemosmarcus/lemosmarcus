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
// Fila de e-mails agendados e automáticos: envia o que venceu, respeitando o
// intervalo entre envios, por até 4 minutos (o próximo cron continua).
set_time_limit(300);
$m = outbox_process(20, 240);
if ($m > 0) {
    echo "E-mails da fila enviados: $m\n";
}
