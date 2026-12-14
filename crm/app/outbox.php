<?php
declare(strict_types=1);

/**
 * Envios agendados e automáticos (fila de saída).
 *
 * O Gmail não tem agendamento pela API: o CRM guarda o e-mail pronto na fila
 * e envia na hora marcada, pelo cron do cPanel (a cada 5 minutos) ou enquanto
 * alguém estiver com o CRM aberto.
 *
 * Cuidados para não violar as regras do Gmail/Google Workspace:
 *  - um e-mail por lead, nunca em cópia oculta para vários;
 *  - limite diário (padrão 80, muito abaixo dos 2.000 do Workspace);
 *  - intervalo entre envios da fila (padrão ~2 min, com variação);
 *  - automáticos só em horário comercial (seg a sex, 8h às 18h);
 *  - não repete para quem recebeu e-mail nos últimos dias nem para status bloqueados;
 *  - não manda duas vezes para o mesmo endereço no mesmo lote;
 *  - pausa sozinho se o Google acusar limite de envio (429/cota);
 *  - frase de descadastro opcional nos automáticos.
 */

function outbox_cfg(): array
{
    return [
        'daily_limit'   => max(1, (int) setting('outbox_daily_limit', '80')),
        'interval'      => max(30, (int) setting('outbox_interval', '120')),
        'business'      => setting('outbox_business_hours', '1') === '1',
        'skip_days'     => max(0, (int) setting('outbox_skip_days', '7')),
        'block_status'  => array_values(array_filter(array_map(fn($s) => norm(trim($s)), explode(',', (string) setting('outbox_block_status', 'Não contatar, Descartado, Sem interesse, Perdido'))))),
        'optout'        => (string) setting('outbox_optout', 'Se preferir não receber mais mensagens minhas, é só responder a este e-mail avisando.'),
    ];
}

// ---------------------------------------------------------------------------
// Envio de um e-mail para um lead (usado pelo envio na hora e pela fila)
// ---------------------------------------------------------------------------

/**
 * Envia (ou cria rascunho) e registra no CRM e na planilha.
 * Retorna ['message_id' => ..., 'saved_email' => bool].
 */
function send_lead_email(array $lead, array $to, string $subject, string $body, array $attIds, ?string $status,
    string $tpl, bool $reply, bool $send, bool $saveEmail, string $via = '', array $extra = []): array
{
    $seq = $extra['seq'] ?? [];
    unset($extra['seq']);
    $atts = [];
    foreach ($attIds as $id) {
        if ($a = attachment((int) $id)) {
            $atts[] = $a;
        }
    }
    $threadId = null;
    $thread = [];
    if ($reply && ($last = last_email_sent($lead['tab'], $lead['key']))) {
        $threadId = $last['thread_id'] ?? null;
        $h = gmail_message_headers((string) $last['message_id']);
        if (!empty($h['Message-ID'])) {
            $thread = ['in_reply_to' => $h['Message-ID'], 'references' => $h['Message-ID']];
        }
    }
    $from = sender_email();
    if ($from === '') {
        throw new GoogleError('Conta Google não conectada.');
    }
    $mime = build_mime((string) setting('sender_name', ''), $from, $to, $subject, $body, $atts, $thread);
    $res = gmail_submit($mime, $send, $threadId);
    $detail = [
        'subject' => $subject, 'to' => $to, 'message_id' => $res['id'], 'thread_id' => $res['threadId'],
        'draft' => !$send, 'template' => $tpl, 'attachments' => array_column($atts, 'filename'), 'via' => $via,
    ] + array_filter($extra, fn($v) => $v !== '' && $v !== null);
    if ($send) {
        $summary = 'E-mail ' . (['auto' => 'automático ', 'scheduled' => 'agendado ', 'sequence' => 'de follow-up automático '][$via] ?? '') . 'enviado'
            . ($tpl !== '' ? ' (modelo ' . $tpl . ')' : '') . ' em ' . today_br();
        $lead = record_lead_action($lead, 'email', $summary, $status ?: null, $detail);
        if ($seq) {
            try {
                sequence_next($lead, $seq, $attIds);
            } catch (Throwable $e) {
                log_activity($lead['tab'], $lead['key'], $lead['row'], 'sequence', 'Não deu para agendar o próximo passo da sequência: ' . $e->getMessage());
            }
        }
    } else {
        log_activity($lead['tab'], $lead['key'], $lead['row'], 'draft', 'Rascunho criado no Gmail' . ($tpl !== '' ? ' (modelo ' . $tpl . ')' : ''), $detail);
    }
    $saved = false;
    if ($saveEmail && !$lead['emails'] && ($cols = tab_roles($lead['tab'])['email'])) {
        try {
            $header = tab_headers($lead['tab'])[$cols[0]] ?? null;
            if ($header !== null) {
                update_lead($lead['tab'], (int) $lead['row'], (string) $lead['key'], [$header => implode(', ', $to)]);
                $saved = true;
            }
        } catch (Throwable $ex) {
            // o e-mail já saiu; só não gravou o endereço
        }
    }
    return ['message_id' => $res['id'], 'saved_email' => $saved];
}

/** Lista de destinatários validada (vírgula ou ponto e vírgula). Lança InvalidArgumentException. */
function parse_recipients(string $to): array
{
    $list = array_values(array_unique(array_filter(array_map('trim', preg_split('/[,;]+/', $to)))));
    foreach ($list as $addr) {
        if (!filter_var($addr, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('E-mail inválido: ' . $addr);
        }
    }
    return $list;
}

// ---------------------------------------------------------------------------
// Texto automático: regras + exclusão do que ficou entre [colchetes]
// ---------------------------------------------------------------------------

/**
 * Tira do texto o que não foi possível preencher:
 *  - parágrafos que são só instrução entre colchetes saem inteiros;
 *  - "Olá, [Nome], tudo bem?" vira "Olá, tudo bem?";
 *  - colchete no meio do texto: sai a frase inteira, para não ficar frase quebrada.
 * Retorna [texto, lista do que saiu].
 */
function strip_brackets(string $body): array
{
    $removed = [];
    $body = preg_replace('/^((?:Olá|Oi|Bom dia|Boa tarde|Boa noite)),\s*\[[^\]\n]*\]\s*,\s*/mu', '$1, ', $body);
    $out = [];
    foreach (preg_split("/\n[ \t]*\n/", $body) as $p) {
        $t = trim($p);
        if ($t === '' || !str_contains($t, '[')) {
            $out[] = $p;
            continue;
        }
        if (preg_match('/^\[[^\]]*\]$/su', $t)) {
            $removed[] = $t;
            continue;
        }
        // frase a frase, preservando quebras de linha simples (assinatura etc.)
        $lines = [];
        foreach (explode("\n", $p) as $line) {
            if (!str_contains($line, '[')) {
                $lines[] = $line;
                continue;
            }
            $keep = [];
            foreach (preg_split('/(?<=[.!?…])\s+/u', trim($line)) as $s) {
                if (preg_match('/\[[^\]]*\]/u', $s)) {
                    $removed[] = $s;
                } else {
                    $keep[] = $s;
                }
            }
            if ($keep) {
                $lines[] = implode(' ', $keep);
            }
        }
        $joined = trim(implode("\n", $lines));
        if ($joined !== '') {
            $out[] = $joined;
        }
    }
    $body = preg_replace("/\n{3,}/", "\n\n", trim(implode("\n\n", $out)));
    return [$body, $removed];
}

/**
 * Monta o e-mail automático de um lead. Retorna
 * ['subject', 'body', 'removed' => [...], 'skip' => motivo ou null, 'warn' => [...], 'to' => [...]].
 */
function auto_compose(array $lead, array $tpl, bool $sequence = false): array
{
    $cfg = outbox_cfg();
    $vars = template_vars($lead);
    $subject = render_template((string) $tpl['subject'], $vars);
    $body = render_template((string) $tpl['body'], $vars);
    $f = rules_fill($lead, (string) ($tpl['code'] ?? ''), $subject, $body);
    [$subject, $body] = [$f['subject'], $f['body']];

    // assunto: um "| [Algo]" no fim pode sair; colchete no meio do assunto, não
    $subject = trim(preg_replace('/\s*[|\-–:]\s*\[[^\]]*\]\s*$/u', '', $subject));
    [$body, $removed] = strip_brackets($body);
    if ($cfg['optout'] !== '') {
        $body = append_before_signature($body, $cfg['optout']);
    }
    $warn = [];
    $skip = null;
    if (!$lead['emails']) {
        $skip = 'sem e-mail na planilha';
    } elseif (str_contains($subject, '[')) {
        $skip = 'o assunto depende de um dado que a planilha não tem';
    } elseif ($subject === '') {
        $skip = 'assunto vazio';
    }
    if (!$skip && in_array(norm($lead['status']), $cfg['block_status'], true)) {
        $skip = 'status "' . $lead['status'] . '" está na lista de não contatar';
    }
    $lastTs = last_email_ts($lead);
    if (!$skip && $lastTs && ($resp = lead_response_since($lead, $lastTs - 120))) {
        $skip = $resp === 'bounce' ? 'o último e-mail voltou (confira o endereço)' : 'respondeu ao último e-mail';
    }
    if (!$skip && !$sequence && $cfg['skip_days'] > 0 && $lastTs && $lastTs > time() - $cfg['skip_days'] * 86400) {
        $skip = 'recebeu e-mail em ' . date('d/m', $lastTs) . ' (menos de ' . $cfg['skip_days'] . ' dias)';
    }
    if (!$skip && !$sequence && outbox_pending_for($lead)) {
        $skip = 'já tem e-mail na fila de envio';
    }
    $words = count(preg_split('/\s+/u', trim(explode("\nAbraço,", $body)[0])));
    if ($words < 70) {
        $warn[] = 'texto curto depois de tirar os colchetes (' . $words . ' palavras)';
    }
    return ['subject' => $subject, 'body' => $body, 'removed' => $removed, 'skip' => $skip, 'warn' => $warn,
        'to' => $lead['emails'], 'case' => $f['note'], 'case_label' => $f['case_label']];
}

/** Coloca a frase antes da despedida ("Abraço," / "Atenciosamente,"), ou no fim. */
function append_before_signature(string $body, string $line): string
{
    if (preg_match('/\n\n(Abraço|Abraços|Um abraço|Atenciosamente|Obrigado),?\s*\n/u', $body, $m, PREG_OFFSET_CAPTURE)) {
        $pos = $m[0][1];
        return substr($body, 0, $pos) . "\n\n" . $line . substr($body, $pos);
    }
    return rtrim($body) . "\n\n" . $line;
}

/** Data do último e-mail enviado pelo CRM a este lead (ou null). */
function last_email_ts(array $lead): ?int
{
    $st = db()->prepare("SELECT created_at FROM activity WHERE tab = ? AND row_key = ? AND type = 'email' ORDER BY id DESC LIMIT 1");
    $st->execute([$lead['tab'], $lead['key']]);
    $v = $st->fetchColumn();
    return $v ? strtotime((string) $v) : null;
}

// ---------------------------------------------------------------------------
// Fila
// ---------------------------------------------------------------------------

function outbox_pending_for(array $lead): bool
{
    $st = db()->prepare("SELECT COUNT(*) FROM outbox WHERE tab = ? AND row_key = ? AND state IN ('pending', 'sending')");
    $st->execute([$lead['tab'], $lead['key']]);
    return (int) $st->fetchColumn() > 0;
}

/**
 * Coloca um e-mail na fila. $mode: 'scheduled' (hora escolhida) ou 'auto' (lote automático).
 */
function outbox_add(array $lead, array $to, string $subject, string $body, array $attIds, ?string $status, string $tpl,
    bool $reply, string $mode, int $sendAt, string $batch = '', bool $saveEmail = false, array $seq = [], string $caseLabel = ''): int
{
    $u = current_user();
    $st = db()->prepare('INSERT INTO outbox (user_id, batch, mode, tab, row_key, row_num, title, to_addr, subject, body,
        attachments, status_after, template, reply, save_email, send_at, state, attempts, created_at, seq, case_label)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?)');
    $st->execute([
        $u['id'] ?? null, $batch, $mode, $lead['tab'], $lead['key'], $lead['row'], $lead['title'], implode(', ', $to),
        $subject, $body, json_encode(array_map('intval', $attIds)), $status ?: null, $tpl, $reply ? 1 : 0, $saveEmail ? 1 : 0,
        date('Y-m-d H:i:s', $sendAt), 'pending', date('Y-m-d H:i:s'), $seq ? json_encode(array_values($seq)) : null, $caseLabel ?: null,
    ]);
    return (int) db()->lastInsertId();
}

/**
 * Sequência: lê os passos enviados pelo formulário ([['tpl' => id, 'days' => n], ...]),
 * mantendo só modelos que existem e prazos entre 1 e 60 dias.
 */
function parse_sequence($raw): array
{
    $out = [];
    foreach ((array) $raw as $step) {
        $tpl = (int) ($step['tpl'] ?? 0);
        $days = (int) ($step['days'] ?? 0);
        if ($tpl && $days >= 1 && $days <= 60 && template($tpl)) {
            $out[] = ['tpl' => $tpl, 'days' => $days];
        }
    }
    return array_slice($out, 0, 3);
}

/**
 * Depois de um envio, agenda o próximo passo da sequência (ex.: modelo C em 8 dias),
 * já montado pelas regras e sem os [colchetes]. Ele só sai se o lead não responder:
 * a detecção de respostas cancela o que estiver na fila.
 */
function sequence_next(array $lead, array $seq, array $attIds = []): void
{
    $step = array_shift($seq);
    $tpl = $step ? template((int) $step['tpl']) : null;
    if (!$tpl) {
        return;
    }
    $code = (string) ($tpl['code'] ?: $tpl['name']);
    $a = auto_compose($lead, $tpl, true);
    if ($a['skip']) {
        log_activity($lead['tab'], $lead['key'], $lead['row'], 'sequence', 'Sequência parou antes do modelo ' . $code . ': ' . $a['skip']);
        return;
    }
    $reply = (int) $tpl['reply_in_thread'] === 1;
    $subject = $a['subject'];
    if ($reply && ($last = last_email_sent($lead['tab'], $lead['key']))) {
        $subject = 'Re: ' . preg_replace('/^(re:\s*)+/i', '', (string) ($last['subject'] ?? $subject));
    }
    $when = strtotime('+' . (int) $step['days'] . ' days');
    if (outbox_cfg()['business']) {
        $when = next_business_time($when);
    }
    $tplAtt = json_decode((string) $tpl['attachment_ids'], true) ?: [];
    outbox_add($lead, $a['to'], $subject, $a['body'], $tplAtt, $tpl['set_status'] ?: null, $code, $reply, 'sequence', $when,
        'seq-' . $lead['key'], false, $seq, $a['case_label']);
    log_activity($lead['tab'], $lead['key'], $lead['row'], 'scheduled', 'Follow-up automático (modelo ' . $code . ') agendado para '
        . date('d/m/Y H:i', $when) . ', se não houver resposta');
}

/**
 * Cancela follow-ups automáticos (modo "sequence") ainda na fila e tira a
 * sequência dos e-mails pendentes, para que nenhum follow-up novo seja criado.
 * Com $lead, só os desse lead. Retorna [cancelados, sequências removidas].
 */
function outbox_cancel_followups(?array $lead = null): array
{
    $w = '';
    $args = [];
    if ($lead) {
        $w .= ' AND tab = ? AND row_key = ?';
        $args = [$lead['tab'], $lead['key']];
    }
    if (!is_admin()) {
        $w .= ' AND user_id = ' . (int) current_user()['id'];
    }
    $st = db()->prepare("UPDATE outbox SET state = 'canceled', error = 'Follow-up cancelado manualmente.' WHERE state = 'pending' AND mode = 'sequence'$w");
    $st->execute($args);
    $n = $st->rowCount();
    $st = db()->prepare("UPDATE outbox SET seq = NULL WHERE state IN ('pending', 'sending') AND seq IS NOT NULL AND seq <> ''$w");
    $st->execute($args);
    return [$n, $st->rowCount()];
}

/** E-mails na fila de um lead. */
function outbox_for_lead(array $lead): array
{
    $st = db()->prepare("SELECT * FROM outbox WHERE tab = ? AND row_key = ? AND state IN ('pending', 'sending') ORDER BY send_at, id");
    $st->execute([$lead['tab'], $lead['key']]);
    return $st->fetchAll();
}

/** Horários de envio de um lote: começa em $start e espaça pelo intervalo, com variação de ±25%. */
function outbox_schedule_times(int $start, int $n): array
{
    $int = outbox_cfg()['interval'];
    // não encavala com o que já está na fila
    $last = db()->query("SELECT MAX(send_at) FROM outbox WHERE state = 'pending'")->fetchColumn();
    if ($last && strtotime((string) $last) + $int > $start && strtotime((string) $last) > time()) {
        $start = max($start, strtotime((string) $last) + $int);
    }
    $times = [];
    $t = $start;
    for ($i = 0; $i < $n; $i++) {
        $times[] = $t;
        $t += (int) round($int * (0.75 + mt_rand(0, 50) / 100));
    }
    return $times;
}

function outbox_sent_today(): int
{
    $st = db()->prepare("SELECT COUNT(*) FROM activity WHERE type = 'email' AND created_at >= ?");
    $st->execute([date('Y-m-d 00:00:00')]);
    return (int) $st->fetchColumn();
}

function outbox_pending_count(?int $userId = null): int
{
    $sql = "SELECT COUNT(*) FROM outbox WHERE state IN ('pending', 'sending')" . ($userId ? ' AND user_id = ' . (int) $userId : '');
    return (int) db()->query($sql)->fetchColumn();
}

function outbox_get(int $id): ?array
{
    $st = db()->prepare('SELECT * FROM outbox WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

function outbox_can_edit(array $o): bool
{
    return is_admin() || (int) $o['user_id'] === (int) (current_user()['id'] ?? 0);
}

/** Próximo horário comercial a partir de $ts (seg a sex, 8h às 18h). */
function next_business_time(int $ts): int
{
    for ($i = 0; $i < 14; $i++) {
        $dow = (int) date('N', $ts);
        $h = (int) date('G', $ts);
        if ($dow <= 5 && $h >= 8 && $h < 18) {
            return $ts;
        }
        if ($dow <= 5 && $h < 8) {
            return strtotime(date('Y-m-d 08:00:00', $ts)) + mt_rand(0, 900);
        }
        $ts = strtotime(date('Y-m-d 08:00:00', $ts + 86400)) + mt_rand(0, 900);
    }
    return $ts;
}

function lead_by_key(string $tab, string $key, int $row): ?array
{
    if (!in_array($tab, crm_tabs(), true)) {
        return null;
    }
    $l = lead($tab, $row);
    if ($l && $l['key'] === $key) {
        return $l;
    }
    foreach (leads($tab) as $l) {
        if ($l['key'] === $key) {
            return $l;
        }
    }
    return null;
}

function outbox_set(int $id, array $fields): void
{
    $sets = implode(', ', array_map(fn($k) => "$k = ?", array_keys($fields)));
    db()->prepare("UPDATE outbox SET $sets WHERE id = ?")->execute([...array_values($fields), $id]);
}

/**
 * Envia o que já venceu. $max = quantos no máximo; $maxSeconds = tempo total
 * (no cron, espera o intervalo entre um e outro). Retorna quantos foram enviados.
 */
function outbox_process(int $max = 1, int $maxSeconds = 0): int
{
    $lockFile = cfg('data_dir') . '/outbox.lock';
    $fp = @fopen($lockFile, 'c');
    if (!$fp || !flock($fp, LOCK_EX | LOCK_NB)) {
        return 0; // outro processo já está enviando
    }
    $started = time();
    $sent = 0;
    try {
        $cfg = outbox_cfg();
        // destrava itens que ficaram "enviando" por queda do processo
        db()->prepare("UPDATE outbox SET state = 'pending' WHERE state = 'sending' AND locked_at < ?")
            ->execute([date('Y-m-d H:i:s', time() - 600)]);
        while ($sent < $max) {
            if ((int) setting('outbox_paused_until', '0') > time()) {
                break;
            }
            $wait = (int) setting('outbox_last_sent', '0') + (int) round($cfg['interval'] * 0.75) - time();
            if ($wait > 0) {
                if ($maxSeconds && time() - $started + $wait < $maxSeconds) {
                    sleep($wait);
                } else {
                    break;
                }
            }
            $st = db()->prepare("SELECT * FROM outbox WHERE state = 'pending' AND send_at <= ? ORDER BY send_at, id LIMIT 1");
            $st->execute([date('Y-m-d H:i:s')]);
            $o = $st->fetch();
            if (!$o) {
                break;
            }
            if (outbox_sent_today() >= $cfg['daily_limit']) {
                set_setting('outbox_note', 'Limite diário de ' . $cfg['daily_limit'] . ' e-mails atingido; a fila continua amanhã.');
                break;
            }
            if (in_array($o['mode'], ['auto', 'sequence'], true) && $cfg['business']) {
                $next = next_business_time(time());
                if ($next > time() + 60) {
                    // fora do horário comercial: empurra o lote inteiro, mantendo o espaçamento
                    $delta = $next - strtotime((string) $o['send_at']);
                    db()->prepare("UPDATE outbox SET send_at = datetime(send_at, '+' || ? || ' seconds') WHERE state = 'pending' AND mode IN ('auto', 'sequence') AND send_at <= ?")
                        ->execute([$delta, date('Y-m-d H:i:s', $next)]);
                    continue;
                }
            }
            $claim = db()->prepare("UPDATE outbox SET state = 'sending', locked_at = ?, attempts = attempts + 1 WHERE id = ? AND state = 'pending'");
            $claim->execute([date('Y-m-d H:i:s'), $o['id']]);
            if ($claim->rowCount() !== 1) {
                continue;
            }
            $result = outbox_send_one($o);
            if ($result === 'sent') {
                $sent++;
                set_setting('outbox_last_sent', (string) time());
            } elseif ($result === 'paused') {
                break;
            }
            if ($maxSeconds && time() - $started > $maxSeconds - 10) {
                break;
            }
        }
    } finally {
        flock($fp, LOCK_UN);
        fclose($fp);
    }
    return $sent;
}

/** Envia um item já reservado. Retorna 'sent', 'skipped', 'failed' ou 'paused'. */
function outbox_send_one(array $o): string
{
    $id = (int) $o['id'];
    $cfg = outbox_cfg();
    $lead = lead_by_key((string) $o['tab'], (string) $o['row_key'], (int) $o['row_num']);
    if (!$lead) {
        outbox_set($id, ['state' => 'failed', 'error' => 'Lead não encontrado na planilha (apagado ou renomeado).']);
        return 'failed';
    }
    if ($resp = lead_response_since($lead, strtotime((string) $o['created_at']) - 120)) {
        outbox_set($id, ['state' => 'skipped', 'error' => $resp === 'bounce' ? 'O e-mail anterior voltou (endereço inválido?).' : 'O lead respondeu.']);
        return 'skipped';
    }
    if (in_array($o['mode'], ['auto', 'sequence'], true)) {
        if (in_array(norm($lead['status']), $cfg['block_status'], true)) {
            outbox_set($id, ['state' => 'skipped', 'error' => 'Status mudou para "' . $lead['status'] . '".']);
            return 'skipped';
        }
        $ts = last_email_ts($lead);
        if ($ts && $ts > strtotime((string) $o['created_at'])) {
            outbox_set($id, ['state' => 'skipped', 'error' => 'O lead recebeu outro e-mail depois do agendamento.']);
            return 'skipped';
        }
    }
    // age em nome de quem agendou (histórico e planilha mostram o nome certo)
    $u = null;
    if ($o['user_id']) {
        $q = db()->prepare('SELECT * FROM users WHERE id = ?');
        $q->execute([$o['user_id']]);
        $u = $q->fetch() ?: null;
    }
    $prev = $GLOBALS['CRM_ACTING_USER'] ?? null;
    $GLOBALS['CRM_ACTING_USER'] = $u ?: ['id' => null, 'name' => 'sistema', 'role' => 'admin'];
    try {
        $to = parse_recipients((string) $o['to_addr']);
        send_lead_email($lead, $to, (string) $o['subject'], (string) $o['body'], json_decode((string) $o['attachments'], true) ?: [],
            $o['status_after'], (string) $o['template'], (bool) $o['reply'], true, (bool) $o['save_email'], (string) $o['mode'],
            ['case' => (string) $o['case_label'], 'seq' => json_decode((string) $o['seq'], true) ?: []]);
        outbox_set($id, ['state' => 'sent', 'sent_at' => date('Y-m-d H:i:s'), 'error' => null]);
        return 'sent';
    } catch (Throwable $e) {
        $msg = $e->getMessage();
        if (preg_match('/\((429|403)\)|quota|rate ?limit|limit exceeded|too many/i', $msg)) {
            // limite do Google: pausa a fila por 1 hora e devolve o item
            set_setting('outbox_paused_until', (string) (time() + 3600));
            set_setting('outbox_note', 'O Google pediu uma pausa nos envios (' . mb_strimwidth($msg, 0, 120, '…') . '). A fila volta em 1 hora.');
            outbox_set($id, ['state' => 'pending', 'send_at' => date('Y-m-d H:i:s', time() + 3600), 'error' => $msg]);
            return 'paused';
        }
        if ((int) $o['attempts'] < 3 && preg_match('/\((5\d\d|408)\)|timed? ?out|connection/i', $msg)) {
            outbox_set($id, ['state' => 'pending', 'send_at' => date('Y-m-d H:i:s', time() + 600), 'error' => $msg]);
            return 'failed';
        }
        outbox_set($id, ['state' => 'failed', 'error' => $msg]);
        return 'failed';
    } finally {
        $GLOBALS['CRM_ACTING_USER'] = $prev;
    }
}

/**
 * Chamado nas páginas (para quem ainda não tem o cron): no fim da requisição,
 * procura respostas (a cada 10 min), envia no máximo um item vencido da fila
 * e faz o backup semanal.
 */
function maybe_process_outbox(): void
{
    if (time() - (int) setting('outbox_tick', '0') < 60) {
        return;
    }
    set_setting('outbox_tick', (string) time());
    $due = db()->prepare("SELECT COUNT(*) FROM outbox WHERE state = 'pending' AND send_at <= ?");
    $due->execute([date('Y-m-d H:i:s')]);
    $jobs = [
        'replies' => time() - (int) setting('replies_last_run', '0') > 600,
        'outbox'  => (int) $due->fetchColumn() > 0,
        'backup'  => backup_due(),
        'script'  => script_sync_due(),
    ];
    if (!array_filter($jobs)) {
        return;
    }
    register_shutdown_function(function () use ($jobs) {
        if (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        }
        run_background_jobs($jobs, 1);
    });
}

/** Respostas primeiro (para não mandar follow-up a quem acabou de responder), depois a fila e o backup. */
function run_background_jobs(array $jobs, int $maxSend, int $maxSeconds = 0): array
{
    $out = ['replies' => 0, 'bounces' => 0, 'sent' => 0, 'backup' => '', 'script' => 0];
    if ($jobs['replies'] ?? false) {
        try {
            $r = check_replies();
            $out['replies'] = $r['replies'];
            $out['bounces'] = $r['bounces'];
        } catch (Throwable $e) {
            error_log('CRM: respostas: ' . $e->getMessage());
        }
    }
    if ($jobs['outbox'] ?? false) {
        try {
            $out['sent'] = outbox_process($maxSend, $maxSeconds);
        } catch (Throwable $e) {
            error_log('CRM: fila de e-mails: ' . $e->getMessage());
        }
    }
    if ($jobs['backup'] ?? false) {
        try {
            $out['backup'] = backup_send();
        } catch (Throwable $e) {
            error_log('CRM: backup: ' . $e->getMessage());
        }
    }
    if ($jobs['script'] ?? false) {
        try {
            $out['script'] = script_sync();
        } catch (Throwable $e) {
            set_setting('script_last_check', (string) time());
            set_setting('script_last_error', $e->getMessage());
            error_log('CRM: script: ' . $e->getMessage());
        }
    }
    return $out;
}

function outbox_state_label(string $s): string
{
    return ['pending' => 'Na fila', 'sending' => 'Enviando', 'sent' => 'Enviado', 'failed' => 'Falhou',
        'sequence' => 'Sequência',
        'canceled' => 'Cancelado', 'skipped' => 'Pulado'][$s] ?? $s;
}

/**
 * Campos "Se não responder, enviar o modelo X depois de N dias" (até 2 passos).
 * Sugestão: depois de A, A-AG, B ou G, o modelo C em 8 dias.
 */
function sequence_fields(?array $tpl): string
{
    $tpls = templates('email');
    $byCode = [];
    foreach ($tpls as $t) {
        $byCode[(string) $t['code']] = (int) $t['id'];
    }
    $first = $tpl && preg_match('/^(A|A-AG|B|G)$/i', (string) $tpl['code']) && isset($byCode['C']) ? $byCode['C'] : 0;
    $sel = function (int $i, int $chosen) use ($tpls): string {
        $h = '<select name="seq[' . $i . '][tpl]" data-seq-tpl="' . $i . '"><option value="">(nenhum)</option>';
        foreach ($tpls as $t) {
            $h .= '<option value="' . (int) $t['id'] . '"' . ((int) $t['id'] === $chosen ? ' selected' : '') . '>'
                . e(($t['code'] ? $t['code'] . '. ' : '') . $t['name']) . '</option>';
        }
        return $h . '</select>';
    };
    return '<fieldset class="seq"><legend>Se não responder (sequência automática)</legend>'
        . '<div class="seq-step"><span>Enviar</span>' . $sel(0, $first) . '<span>depois de</span><input type="number" min="1" max="60" name="seq[0][days]" data-seq-days="0" value="8"><span>dias</span></div>'
        . '<div class="seq-step"><span>Depois,</span>' . $sel(1, 0) . '<span>mais</span><input type="number" min="1" max="60" name="seq[1][days]" data-seq-days="1" value="10"><span>dias depois</span></div>'
        . '<p class="small muted">O próximo e-mail entra na fila já montado pelas regras (sem os [colchetes]) e sai na mesma conversa, se o modelo for de responder na conversa. Se a pessoa responder, ou o e-mail voltar, a sequência para sozinha. Vale para “Enviar” e “Agendar”, não para rascunhos.</p>'
        . '</fieldset>';
}
