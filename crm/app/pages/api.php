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

    case 'email':
    case 'schedule_email': {
        $lead = api_lead($in);
        try {
            $to = parse_recipients((string) ($in['to'] ?? ''));
        } catch (InvalidArgumentException $e) {
            json_out(['ok' => false, 'error' => $e->getMessage()], 400);
        }
        $subject = trim((string) ($in['subject'] ?? ''));
        $body = (string) ($in['body'] ?? '');
        if (!$to || $subject === '' || trim($body) === '') {
            json_out(['ok' => false, 'error' => 'Preencha destinatário, assunto e mensagem.'], 400);
        }
        $attIds = array_map('intval', (array) ($in['attachments'] ?? []));
        $status = trim((string) ($in['status'] ?? '')) ?: null;
        $tpl = trim((string) ($in['template'] ?? ''));
        $seq = parse_sequence($in['seq'] ?? []);
        $caseLabel = mb_substr(trim((string) ($in['case_label'] ?? '')), 0, 200);
        if ($action === 'schedule_email') {
            $at = strtotime((string) ($in['send_at'] ?? ''));
            if (!$at || $at < time() - 300) {
                json_out(['ok' => false, 'error' => 'Escolha uma data e hora no futuro.'], 400);
            }
            if (outbox_pending_for($lead)) {
                json_out(['ok' => false, 'error' => 'Este lead já tem um e-mail na fila. Cancele o anterior em Envios se quiser trocar.'], 409);
            }
            // lote: cada e-mail sai depois do anterior, com o intervalo de segurança
            // ("pos" é a posição no lote; "seq" é a sequência de follow-up)
            $pos = max(0, (int) ($in['pos'] ?? 0));
            $at += (int) round($pos * outbox_cfg()['interval'] * (0.75 + mt_rand(0, 50) / 100));
            outbox_add($lead, $to, $subject, $body, $attIds, $status, $tpl, !empty($in['reply']), 'scheduled', max($at, time()),
                (string) ($in['batch'] ?? ''), !empty($in['save_email']), $seq, $caseLabel);
            log_activity($lead['tab'], $lead['key'], $lead['row'], 'scheduled', 'Agendou e-mail para ' . date('d/m/Y H:i', $at) . ': ' . $subject);
            json_out(['ok' => true, 'send_at' => date('d/m H:i', $at)]);
        }
        $send = ($in['mode'] ?? 'draft') === 'send';
        $res = send_lead_email($lead, $to, $subject, $body, $attIds, $status, $tpl, !empty($in['reply']), $send, !empty($in['save_email']),
            '', ['case' => $caseLabel, 'seq' => $send ? $seq : []]);
        json_out(['ok' => true, 'sent' => $send, 'saved_email' => $res['saved_email']]);
    }

    case 'outbox_tick': {
        session_write_close();
        set_time_limit(120);
        $n = outbox_process(1);
        $due = db()->prepare("SELECT COUNT(*) FROM outbox WHERE state = 'pending' AND send_at <= ?");
        $due->execute([date('Y-m-d H:i:s')]);
        json_out(['ok' => true, 'sent' => $n, 'due' => (int) $due->fetchColumn(), 'pending' => outbox_pending_count()]);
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

    case 'linkedin': {
        $lead = api_lead($in);
        $name = trim((string) ($in['name'] ?? ''));
        record_lead_action($lead, 'linkedin', 'Convite no LinkedIn enviado' . ($name !== '' ? ' a ' . $name : '') . ' em ' . today_br(), null,
            ['name' => $name, 'text' => mb_substr((string) ($in['text'] ?? ''), 0, 1000)]);
        json_out(['ok' => true]);
    }

    case 'sync': {
        sync_sheet(true);
        json_out(['ok' => true]);
    }
}
json_out(['ok' => false, 'error' => 'Ação desconhecida.'], 400);
