<?php
declare(strict_types=1);

/**
 * Detecção de respostas e de e-mails que voltaram (endereço inválido).
 *
 * Usa só a permissão gmail.metadata (cabeçalhos, sem ler o conteúdo): lista as
 * mensagens mais recentes da caixa e olha apenas as que pertencem a conversas
 * iniciadas por e-mails enviados pelo CRM. Quando alguém responde:
 *  - registra no histórico e na planilha ("Respondeu em dd/mm");
 *  - muda o status para a etapa configurada (padrão "Em conversa"), só avançando;
 *  - cancela os envios da fila e as sequências daquele lead.
 */

/** Mensagens recentes: [['id' => ..., 'threadId' => ...], ...] (as mais novas primeiro). */
function gmail_recent_ids(int $max = 200): array
{
    if (google_mock()) {
        $f = cfg('data_dir') . '/mock_inbox.json';
        $list = is_file($f) ? (json_decode((string) file_get_contents($f), true) ?: []) : [];
        return array_map(fn($m) => ['id' => $m['id'], 'threadId' => $m['threadId']], $list);
    }
    $out = [];
    $token = null;
    do {
        $q = ['maxResults' => min(100, $max - count($out)), 'includeSpamTrash' => 'false'];
        if ($token) {
            $q['pageToken'] = $token;
        }
        $r = google_api('GET', 'https://gmail.googleapis.com/gmail/v1/users/me/messages?' . http_build_query($q));
        foreach ($r['messages'] ?? [] as $m) {
            $out[] = ['id' => $m['id'], 'threadId' => $m['threadId']];
        }
        $token = $r['nextPageToken'] ?? null;
    } while ($token && count($out) < $max);
    return $out;
}

/** Cabeçalhos e rótulos de uma mensagem: ['from', 'subject', 'labels', 'ts']. */
function gmail_message_meta(string $id): array
{
    if (google_mock()) {
        $f = cfg('data_dir') . '/mock_inbox.json';
        foreach ((is_file($f) ? (json_decode((string) file_get_contents($f), true) ?: []) : []) as $m) {
            if ($m['id'] === $id) {
                return ['from' => $m['from'], 'subject' => $m['subject'] ?? '', 'labels' => $m['labels'] ?? ['INBOX'],
                    'ts' => (int) ($m['ts'] ?? time())];
            }
        }
        return ['from' => '', 'subject' => '', 'labels' => [], 'ts' => 0];
    }
    $r = google_api('GET', 'https://gmail.googleapis.com/gmail/v1/users/me/messages/' . rawurlencode($id)
        . '?format=metadata&metadataHeaders=From&metadataHeaders=Subject');
    $h = [];
    foreach ($r['payload']['headers'] ?? [] as $x) {
        $h[strtolower($x['name'])] = $x['value'];
    }
    return ['from' => (string) ($h['from'] ?? ''), 'subject' => (string) ($h['subject'] ?? ''),
        'labels' => $r['labelIds'] ?? [], 'ts' => (int) floor(((int) ($r['internalDate'] ?? 0)) / 1000)];
}

/** Conversas abertas pelo CRM nos últimos $days dias: thread_id => [tab, key, row, ts, message_ids]. */
function crm_sent_threads(int $days = 60): array
{
    $st = db()->prepare("SELECT tab, row_key, row_num, detail, created_at FROM activity WHERE type = 'email' AND created_at >= ? ORDER BY id");
    $st->execute([date('Y-m-d H:i:s', time() - $days * 86400)]);
    $map = [];
    foreach ($st as $a) {
        $d = json_decode((string) $a['detail'], true) ?: [];
        if (empty($d['thread_id']) || !empty($d['draft'])) {
            continue;
        }
        $t = (string) $d['thread_id'];
        $map[$t] = $map[$t] ?? ['tab' => $a['tab'], 'key' => $a['row_key'], 'row' => (int) $a['row_num'], 'ts' => strtotime((string) $a['created_at']), 'own' => []];
        $map[$t]['own'][] = (string) ($d['message_id'] ?? '');
    }
    return $map;
}

/**
 * Procura respostas e devoluções. Retorna ['replies' => n, 'bounces' => n].
 */
function check_replies(int $scan = 200): array
{
    $result = ['replies' => 0, 'bounces' => 0];
    if (!google_connected()) {
        return $result;
    }
    set_setting('replies_last_run', (string) time());
    $threads = crm_sent_threads();
    if (!$threads) {
        return $result;
    }
    $me = strtolower(sender_email());
    $seenQ = db()->prepare('SELECT 1 FROM gmail_seen WHERE message_id = ?');
    $ins = db()->prepare('INSERT OR IGNORE INTO gmail_seen (message_id, thread_id, tab, row_key, row_num, kind, from_addr, subject, received_at, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    foreach (gmail_recent_ids($scan) as $m) {
        $t = $threads[$m['threadId']] ?? null;
        if (!$t || in_array($m['id'], $t['own'], true)) {
            continue;
        }
        $seenQ->execute([$m['id']]);
        if ($seenQ->fetchColumn()) {
            continue;
        }
        $meta = gmail_message_meta($m['id']);
        $from = $meta['from'];
        $isMine = in_array('SENT', $meta['labels'], true) || ($me !== '' && str_contains(strtolower($from), $me));
        $kind = 'own';
        if (!$isMine && $meta['ts'] >= $t['ts'] - 120) {
            $bounce = preg_match('/mailer-daemon|postmaster/i', $from)
                || preg_match('/delivery status notification|undeliverable|undelivered|não foi entregue|nao foi entregue|mail delivery|returned mail|falha na entrega/i', $meta['subject']);
            $kind = $bounce ? 'bounce' : 'reply';
        }
        $ins->execute([$m['id'], $m['threadId'], $t['tab'], $t['key'], $t['row'], $kind, mb_substr($from, 0, 200),
            mb_substr($meta['subject'], 0, 250), date('Y-m-d H:i:s', $meta['ts'] ?: time()), date('Y-m-d H:i:s')]);
        if ($kind === 'own') {
            continue;
        }
        $lead = lead_by_key((string) $t['tab'], (string) $t['key'], (int) $t['row']);
        $cancel = db()->prepare("UPDATE outbox SET state = 'canceled', error = ? WHERE tab = ? AND row_key = ? AND state = 'pending'");
        if ($kind === 'reply') {
            $result['replies']++;
            $who = trim(preg_replace('/\s*<[^>]+>/', '', $from), " \"'") ?: $from;
            $summary = 'Respondeu ao e-mail em ' . date('d/m/Y', $meta['ts'] ?: time()) . ' (' . mb_strimwidth($who, 0, 60, '…') . ')';
            $cancel->execute(['Cancelado: o lead respondeu.', $t['tab'], $t['key']]);
            if ($lead) {
                try {
                    record_lead_action($lead, 'reply', $summary, reply_status($lead), ['from' => $from, 'subject' => $meta['subject'], 'thread_id' => $m['threadId']]);
                } catch (Throwable $e) {
                    log_activity($t['tab'], $t['key'], $t['row'], 'reply', $summary, ['from' => $from]);
                }
            } else {
                log_activity($t['tab'], $t['key'], $t['row'], 'reply', $summary, ['from' => $from]);
            }
        } else {
            $result['bounces']++;
            $cancel->execute(['Cancelado: o último e-mail voltou (endereço pode estar errado).', $t['tab'], $t['key']]);
            log_activity($t['tab'], $t['key'], $t['row'], 'bounce', 'O e-mail voltou sem ser entregue: confira o endereço', ['from' => $from, 'subject' => $meta['subject']]);
        }
    }
    return $result;
}

/** Etapa para quem respondeu (Configurações). Vazia = não mexe no status. */
function reply_status(array $lead): ?string
{
    $s = trim((string) setting('reply_status', 'Em conversa'));
    return $s !== '' && in_array($s, stages(), true) ? $s : null;
}

/** O lead respondeu (ou o e-mail voltou) depois de $ts? Retorna 'reply', 'bounce' ou null. */
function lead_response_since(array $lead, int $ts): ?string
{
    $st = db()->prepare("SELECT kind FROM gmail_seen WHERE tab = ? AND row_key = ? AND kind IN ('reply', 'bounce') AND received_at >= ? ORDER BY received_at DESC LIMIT 1");
    $st->execute([$lead['tab'], $lead['key'], date('Y-m-d H:i:s', $ts)]);
    $k = $st->fetchColumn();
    return $k ? (string) $k : null;
}

/** Respostas recentes (para a página Envios e o relatório). */
function recent_responses(int $days = 14, int $limit = 30): array
{
    $st = db()->prepare("SELECT * FROM gmail_seen WHERE kind IN ('reply', 'bounce') AND received_at >= ? ORDER BY received_at DESC LIMIT " . (int) $limit);
    $st->execute([date('Y-m-d H:i:s', time() - $days * 86400)]);
    return $st->fetchAll();
}
