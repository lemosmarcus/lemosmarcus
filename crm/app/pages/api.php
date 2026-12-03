<?php
declare(strict_types=1);

// Endpoints JSON usados pelo JavaScript (Kanban, e-mail, WhatsApp).
if (!is_post()) {
    json_out(['ok' => false, 'error' => 'Método inválido.'], 405);
}
csrf_check();
$in = json_input();
$action = (string) ($in['action'] ?? '');

function api_lead(array $in): array
{
    $tab = (string) ($in['tab'] ?? '');
    if (!in_array($tab, crm_tabs(), true)) {
        json_out(['ok' => false, 'error' => 'Aba inválida.'], 400);
    }
    $lead = lead($tab, (int) ($in['row'] ?? 0));
    $key = (string) ($in['key'] ?? '');
    if (!$lead || $lead['key'] !== $key) {
        // O cache pode estar defasado: procura pelo nome
        $lead = null;
        foreach (leads($tab) as $l) {
            if ($l['key'] === $key) {
                $lead = $l;
                break;
            }
        }
    }
    if (!$lead) {
        json_out(['ok' => false, 'error' => 'Registro não encontrado. Sincronize a planilha.'], 404);
    }
    return $lead;
}

switch ($action) {
    case 'move': {
        $lead = api_lead($in);
        $status = trim((string) ($in['status'] ?? ''));
        $roles = tab_roles($lead['tab']);
        if ($roles['status'] === null) {
            json_out(['ok' => false, 'error' => 'Esta aba não tem coluna Status.'], 400);
        }
        $headers = tab_headers($lead['tab']);
        $updated = update_lead($lead['tab'], $lead['row'], $lead['key'], [$headers[$roles['status']] => $status]);
        log_activity($lead['tab'], $lead['key'], $updated['row'], 'status', 'Status: ' . ($lead['status'] ?: '—') . ' → ' . $status);
        json_out(['ok' => true, 'row' => $updated['row']]);
    }

    case 'email': {
        $lead = api_lead($in);
        $send = ($in['mode'] ?? 'draft') === 'send';
        $to = array_values(array_filter(array_map('trim', preg_split('/[,;]+/', (string) ($in['to'] ?? '')))));
        foreach ($to as $addr) {
            if (!filter_var($addr, FILTER_VALIDATE_EMAIL)) {
                json_out(['ok' => false, 'error' => 'E-mail inválido: ' . $addr], 400);
            }
        }
        $subject = trim((string) ($in['subject'] ?? ''));
        $body = (string) ($in['body'] ?? '');
        if (!$to || $subject === '' || trim($body) === '') {
            json_out(['ok' => false, 'error' => 'Preencha destinatário, assunto e mensagem.'], 400);
        }
        $atts = [];
        foreach ((array) ($in['attachments'] ?? []) as $id) {
            if ($a = attachment((int) $id)) {
                $atts[] = $a;
            }
        }
        $threadId = null;
        $thread = [];
        if (!empty($in['reply']) && ($last = last_email_sent($lead['tab'], $lead['key']))) {
            $threadId = $last['thread_id'] ?? null;
            $h = gmail_message_headers((string) $last['message_id']);
            if (!empty($h['Message-ID'])) {
                $thread = ['in_reply_to' => $h['Message-ID'], 'references' => $h['Message-ID']];
            }
        }
        $from = sender_email();
        if ($from === '') {
            json_out(['ok' => false, 'error' => 'Conta Google não conectada.'], 400);
        }
        $mime = build_mime((string) setting('sender_name', ''), $from, $to, $subject, $body, $atts, $thread);
        $res = gmail_submit($mime, $send, $threadId);
        $tpl = trim((string) ($in['template'] ?? ''));
        $detail = [
            'subject' => $subject, 'to' => $to, 'message_id' => $res['id'], 'thread_id' => $res['threadId'],
            'draft' => !$send, 'template' => $tpl, 'attachments' => array_column($atts, 'filename'),
        ];
        if ($send) {
            $summary = 'E-mail enviado' . ($tpl !== '' ? ' (modelo ' . $tpl . ')' : '') . ' em ' . today_br();
            $updated = record_lead_action($lead, 'email', $summary, trim((string) ($in['status'] ?? '')) ?: null, $detail);
        } else {
            log_activity($lead['tab'], $lead['key'], $lead['row'], 'draft', 'Rascunho criado no Gmail' . ($tpl !== '' ? ' (modelo ' . $tpl . ')' : ''), $detail);
        }
        $saved = false;
        if (!empty($in['save_email']) && !$lead['emails'] && ($cols = tab_roles($lead['tab'])['email'])) {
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
        json_out(['ok' => true, 'sent' => $send, 'saved_email' => $saved]);
    }

    case 'delete_lead': {
        if (!is_admin()) {
            json_out(['ok' => false, 'error' => 'Só administradores podem excluir leads.'], 403);
        }
        $lead = api_lead($in);
        delete_lead($lead);
        json_out(['ok' => true, 'row' => $lead['row']]);
    }

    case 'ai_fill': {
        $lead = api_lead($in);
        @set_time_limit(120);
        session_write_close(); // não trava as outras abas do CRM enquanto a IA escreve
        try {
            $out = ai_fill_email($lead, (string) ($in['template'] ?? ''), (string) ($in['subject'] ?? ''), (string) ($in['body'] ?? ''));
        } catch (AiError $e) {
            json_out(['ok' => false, 'error' => $e->getMessage(), 'retry' => in_array($e->getCode(), [429, 503], true)], 502);
        }
        json_out(['ok' => true] + $out);
    }

    case 'whatsapp': {
        $lead = api_lead($in);
        $tpl = trim((string) ($in['template'] ?? ''));
        $summary = 'WhatsApp enviado' . ($tpl !== '' ? ' (' . $tpl . ')' : '') . ' em ' . today_br();
        record_lead_action($lead, 'whatsapp', $summary, trim((string) ($in['status'] ?? '')) ?: null,
            ['phone' => (string) ($in['phone'] ?? ''), 'text' => mb_substr((string) ($in['text'] ?? ''), 0, 2000)]);
        json_out(['ok' => true]);
    }

    case 'sync': {
        sync_sheet(true);
        json_out(['ok' => true]);
    }
}
json_out(['ok' => false, 'error' => 'Ação desconhecida.'], 400);
