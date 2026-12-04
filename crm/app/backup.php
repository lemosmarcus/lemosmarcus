<?php
declare(strict_types=1);

/**
 * Backup do banco do CRM (usuários, histórico, casos, frases, fila e configurações).
 * Os leads em si ficam na planilha do Google, que já tem histórico de versões.
 * Toda semana, uma cópia compactada vai por e-mail para a conta do CRM.
 */

/** Gera uma cópia consistente do banco, compactada (.gz). Retorna o caminho do arquivo temporário. */
function backup_make(): string
{
    $dir = cfg('data_dir') . '/backup';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    foreach (glob($dir . '/*') ?: [] as $old) {
        if (filemtime($old) < time() - 3600) {
            @unlink($old);
        }
    }
    $tmp = $dir . '/crm-' . bin2hex(random_bytes(6)) . '.sqlite';
    try {
        db()->exec('VACUUM INTO ' . db()->quote($tmp));
    } catch (Throwable $e) {
        // SQLite antigo: força o checkpoint e copia o arquivo
        db()->exec('PRAGMA wal_checkpoint(TRUNCATE)');
        copy(cfg('data_dir') . '/crm.sqlite', $tmp);
    }
    $gz = $tmp . '.gz';
    file_put_contents($gz, gzencode((string) file_get_contents($tmp), 9));
    @unlink($tmp);
    @chmod($gz, 0600);
    return $gz;
}

function backup_filename(): string
{
    return 'crm-backup-' . date('Y-m-d') . '.sqlite.gz';
}

/** Envia o backup por e-mail para a conta do CRM. */
function backup_send(): string
{
    $to = trim((string) setting('backup_to', '')) ?: sender_email();
    if ($to === '' || !google_connected()) {
        throw new RuntimeException('Conta Google não conectada.');
    }
    $file = backup_make();
    try {
        // build_mime lê anexos da pasta de anexos: põe uma cópia temporária lá
        $stored = 'backup-' . bin2hex(random_bytes(6)) . '.gz';
        copy($file, attachments_dir() . '/' . $stored);
        $att = ['stored' => $stored, 'filename' => backup_filename(), 'mime' => 'application/gzip'];
        $body = "Backup semanal do CRM, gerado em " . date('d/m/Y H:i') . ".\n\n"
            . "Guarde este e-mail. Para restaurar, descompacte o arquivo e coloque-o no servidor como crm/data/crm.sqlite "
            . "(veja o LEIA-ME). Os leads ficam na planilha do Google; aqui estão usuários, histórico, casos, frases, fila e configurações.";
        $mime = build_mime('CRM Marcus Lemos', sender_email(), [$to], 'Backup do CRM ' . date('d/m/Y'), $body, [$att]);
        gmail_submit($mime, true);
        set_setting('backup_last', (string) time());
        return $to;
    } finally {
        @unlink(attachments_dir() . '/' . ($stored ?? ''));
        @unlink($file);
    }
}

function backup_due(): bool
{
    return setting('backup_weekly', '1') === '1' && google_connected()
        && time() - (int) setting('backup_last', '0') > 7 * 86400;
}
