<?php
declare(strict_types=1);

// Endereço antigo de retorno do Google. A conexão agora é concluída em Configurações
// (o Google devolve para http://localhost e o endereço é colado no CRM).
require __DIR__ . '/app/bootstrap.php';

send_security_headers();
start_session();
redirect(url('settings'));
