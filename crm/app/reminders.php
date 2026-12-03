<?php
declare(strict_types=1);

/**
 * Lembretes de follow-up. Ficam no banco local (não mexem na estrutura da
 * planilha). Na data e hora marcadas, o CRM manda um e-mail pelo Gmail
 * conectado para quem deve fazer o follow-up. No celular, o app do Gmail
 * mostra a notificação. O disparo é feito pelo cron.php (Cron Jobs do
 * cPanel) e, como reserva, sempre que alguém abre o CRM.
 */

function reminder_add(array $lead, string $dueAt, string $note, int $userId): int
{
    $u = current_user();
    $st = db()->prepare('INSERT INTO reminders (user_id, created_by, tab, row_key, row_num, title, due_at, note, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $st->execute([$userId, $u['id'] ?? null, $lead['tab'], $lead['key'], $lead['row'], $lead['title'], $dueAt, $note, date('Y-m-d H:i:s')]);
    return (int) db()->lastInsertId();
}

function reminder_get(int $id): ?array
{
    $st = db()->prepare('SELECT r.*, u.name AS user_name, u.email AS user_email FROM reminders r
        LEFT JOIN users u ON u.id = r.user_id WHERE r.id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/** Só o responsável, quem criou ou um admin mexe no lembrete. */
function reminder_can_edit(array $r): bool
{
    $u = current_user();
    return $u && ((int) $r['user_id'] === (int) $u['id'] || (int) $r['created_by'] === (int) $u['id'] || $u['role'] === 'admin');
}

function reminders_for_lead(string $tab, string $key): array
{
    $st = db()->prepare('SELECT r.*, u.name AS user_name FROM reminders r LEFT JOIN users u ON u.id = r.user_id
        WHERE r.tab = ? AND r.row_key = ? ORDER BY r.done_at IS NOT NULL, r.due_at');
    $st->execute([$tab, $key]);
    return $st->fetchAll();
}

/** Mapa row_key => próximo lembrete pendente, para os cartões do Kanban. */
function pending_reminders_by_key(string $tab): array
{
    $st = db()->prepare('SELECT row_key, MIN(due_at) AS due_at FROM reminders WHERE tab = ? AND done_at IS NULL GROUP BY row_key');
    $st->execute([$tab]);
    return array_column($st->fetchAll(), 'due_at', 'row_key');
}

/** Lembretes pendentes já vencidos (até agora) do usuário. */
function reminders_due_count(int $userId): int
{
    $st = db()->prepare('SELECT COUNT(*) FROM reminders WHERE user_id = ? AND done_at IS NULL AND due_at <= ?');
    $st->execute([$userId, date('Y-m-d H:i')]);
    return (int) $st->fetchColumn();
}

function reminders_list(?int $userId, bool $done): array
{
    $sql = 'SELECT r.*, u.name AS user_name FROM reminders r LEFT JOIN users u ON u.id = r.user_id WHERE '
        . ($done ? 'r.done_at IS NOT NULL' : 'r.done_at IS NULL')
        . ($userId ? ' AND r.user_id = ' . (int) $userId : '')
        . ($done ? ' ORDER BY r.done_at DESC LIMIT 30' : ' ORDER BY r.due_at');
    return db()->query($sql)->fetchAll();
}

function reminder_set_done(int $id, bool $done): void
{
    db()->prepare('UPDATE reminders SET done_at = ? WHERE id = ?')->execute([$done ? date('Y-m-d H:i:s') : null, $id]);
}

function reminder_delete(int $id): void
{
    db()->prepare('DELETE FROM reminders WHERE id = ?')->execute([$id]);
}

function format_due(string $dueAt): string
{
    $ts = strtotime($dueAt);
    $day = date('Y-m-d', $ts);
    $label = match ($day) {
        date('Y-m-d') => 'Hoje',
        date('Y-m-d', strtotime('+1 day')) => 'Amanhã',
        date('Y-m-d', strtotime('-1 day')) => 'Ontem',
        default => date('d/m/Y', $ts),
    };
    return $label . ' às ' . date('H:i', $ts);
}

/** Link "Adicionar ao Google Agenda" (gratuito, sem permissão extra): a agenda do celular avisa. */
function reminder_gcal_link(array $r): string
{
    $start = strtotime($r['due_at']);
    $fmt = fn(int $t) => gmdate('Ymd\THis\Z', $t);
    $lead = lead((string) $r['tab'], (int) $r['row_num']);
    $details = trim(($r['note'] ? $r['note'] . "\n\n" : '') . 'Abrir no CRM: ' . url('lead', ['tab' => $r['tab'], 'row' => $r['row_num']]));
    if ($lead && $lead['contact']) {
        $details = 'Contato: ' . $lead['contact'] . "\n" . $details;
    }
    return 'https://calendar.google.com/calendar/render?' . http_build_query([
        'action'  => 'TEMPLATE',
        'text'    => 'Follow-up: ' . $r['title'],
        'dates'   => $fmt($start) . '/' . $fmt($start + 15 * 60),
        'details' => $details,
    ]);
}

/**
 * Envia por e-mail os lembretes vencidos que ainda não foram avisados.
 * Retorna quantos foram enviados.
 */
function send_due_reminders(): int
{
    set_setting('reminders_last_run', (string) time());
    if (!google_connected() || sender_email() === '') {
        return 0;
    }
    $st = db()->prepare('SELECT r.*, u.name AS user_name, u.email AS user_email FROM reminders r
        JOIN users u ON u.id = r.user_id
        WHERE r.done_at IS NULL AND r.notified_at IS NULL AND r.due_at <= ? AND u.active = 1
        ORDER BY r.due_at LIMIT 20');
    $st->execute([date('Y-m-d H:i')]);
    $sent = 0;
    foreach ($st->fetchAll() as $r) {
        // Marca antes de enviar: evita e-mail duplicado se dois disparos coincidirem.
        $mark = db()->prepare('UPDATE reminders SET notified_at = ? WHERE id = ? AND notified_at IS NULL');
        $mark->execute([date('Y-m-d H:i:s'), $r['id']]);
        if ($mark->rowCount() === 0) {
            continue;
        }
        $lead = lead((string) $r['tab'], (int) $r['row_num']);
        if ($lead && $lead['key'] !== $r['row_key']) {
            $lead = null; // a linha mudou de lugar; o link ainda leva à aba
        }
        $lines = ['Olá, ' . first_name((string) $r['user_name']) . '.', '', 'Está na hora do follow-up que você agendou:', ''];
        $lines[] = 'Lead: ' . ($lead['title'] ?? $r['title']) . ' (aba ' . $r['tab'] . ')';
        if ($lead) {
            if ($lead['contact']) {
                $lines[] = 'Contato: ' . $lead['contact'];
            }
            if ($lead['emails']) {
                $lines[] = 'E-mail: ' . implode(', ', $lead['emails']);
            }
            if ($lead['phones']) {
                $lines[] = 'Telefone: ' . implode(' / ', array_column($lead['phones'], 'display'));
            }
            if ($lead['status']) {
                $lines[] = 'Status: ' . $lead['status'];
            }
            if ($lead['last_action']) {
                $lines[] = 'Última ação: ' . $lead['last_action'];
            }
        }
        $lines[] = 'Agendado para: ' . date('d/m/Y H:i', strtotime($r['due_at']));
        if (trim((string) $r['note']) !== '') {
            $lines[] = '';
            $lines[] = 'Anotação: ' . $r['note'];
        }
        $lines[] = '';
        $lines[] = 'Abrir no CRM: ' . ($lead ? url('lead', ['tab' => $r['tab'], 'row' => $lead['row']]) : url('followups'));
        $lines[] = '';
        $lines[] = 'Depois do contato, marque o lembrete como feito em Follow-ups.';
        $lines[] = '';
        $lines[] = 'CRM Marcus Lemos';
        try {
            $mime = build_mime('CRM Marcus Lemos', sender_email(), [(string) $r['user_email']],
                'Lembrete de follow-up: ' . ($lead['title'] ?? $r['title']), implode("\n", $lines));
            gmail_submit($mime, true);
            $sent++;
        } catch (Throwable $e) {
            db()->prepare('UPDATE reminders SET notified_at = NULL WHERE id = ?')->execute([$r['id']]);
            error_log('CRM: falha ao enviar lembrete ' . $r['id'] . ': ' . $e->getMessage());
            break; // tenta de novo no próximo disparo
        }
    }
    return $sent;
}

/** Reserva para quando o Cron Job não estiver configurado: roda no máx. a cada 5 min ao abrir o CRM. */
function maybe_send_due_reminders(): void
{
    if (time() - (int) setting('reminders_last_run', '0') < 300) {
        return;
    }
    try {
        send_due_reminders();
    } catch (Throwable $e) {
        error_log('CRM: lembretes: ' . $e->getMessage());
    }
}
