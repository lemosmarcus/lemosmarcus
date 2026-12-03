<?php
declare(strict_types=1);

/**
 * Camada de leads sobre a planilha do Google.
 * A planilha é a fonte da verdade; aqui ficam um cache local (para a tela
 * abrir rápido) e a lógica que acha a linha certa antes de gravar, mesmo que
 * alguém tenha inserido ou reordenado linhas direto na planilha.
 */

const SYNC_TTL = 60; // segundos

function norm(string $s): string
{
    $s = mb_strtolower(trim($s));
    $s = strtr($s, ['á' => 'a', 'à' => 'a', 'ã' => 'a', 'â' => 'a', 'é' => 'e', 'ê' => 'e', 'í' => 'i',
        'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ú' => 'u', 'ç' => 'c']);
    return preg_replace('/\s+/', ' ', $s);
}

/** Abas que o CRM exibe (padrão: todas). */
function crm_tabs(): array
{
    $tabs = [];
    foreach (db()->query('SELECT tab FROM sheet_headers ORDER BY position') as $r) {
        $tabs[] = $r['tab'];
    }
    $hidden = setting_json('hidden_tabs', []);
    return array_values(array_diff($tabs, $hidden));
}

function tab_headers(string $tab): array
{
    $st = db()->prepare('SELECT headers FROM sheet_headers WHERE tab = ?');
    $st->execute([$tab]);
    return json_decode((string) $st->fetchColumn(), true) ?: [];
}

/** Identifica o papel de cada coluna pelo nome do cabeçalho. */
function tab_roles(string $tab): array
{
    static $cache = [];
    if (isset($cache[$tab])) {
        return $cache[$tab];
    }
    $h = tab_headers($tab);
    $roles = ['title' => 0, 'status' => null, 'contact' => null, 'email' => [], 'phones' => [], 'last_action' => null,
        'sent_date' => null, 'city' => null, 'uf' => null, 'added' => null, 'start' => null, 'situation' => null];
    foreach ($h as $i => $name) {
        $n = norm((string) $name);
        if ($n === 'status') {
            $roles['status'] = $i;
        } elseif ($roles['contact'] === null && in_array($n, ['contato', 'nome', 'organizador / pessoas', 'organizador'], true)) {
            $roles['contact'] = $i;
        } elseif (str_contains($n, 'e-mail') || $n === 'email') {
            $roles['email'][] = $i;
        } elseif (preg_match('/celular|whatsapp|telefone/', $n)) {
            $roles['phones'][] = $i;
        } elseif ($n === 'ultima acao') {
            $roles['last_action'] = $i;
        } elseif ($n === 'data do envio') {
            $roles['sent_date'] = $i;
        } elseif ($n === 'cidade') {
            $roles['city'] = $i;
        } elseif ($n === 'uf') {
            $roles['uf'] = $i;
        } elseif (in_array($n, ['incluido em', 'encontrado em'], true)) {
            $roles['added'] = $i;
        } elseif ($n === 'inicio') {
            $roles['start'] = $i;
        } elseif ($n === 'situacao') {
            $roles['situation'] = $i;
        }
    }
    return $cache[$tab] = $roles;
}

function last_sync_at(): int
{
    return (int) setting('last_sync', '0');
}

/** Sincroniza o cache com a planilha. */
function sync_sheet(bool $force = false): void
{
    if (!$force && time() - last_sync_at() < SYNC_TTL) {
        return;
    }
    if (!google_connected() || (!google_mock() && spreadsheet_id() === '')) {
        return;
    }
    $tabs = sheets_list_tabs();
    $data = sheets_read_tabs($tabs);
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $pdo->exec('DELETE FROM sheet_headers');
        $pdo->exec('DELETE FROM sheet_cache');
        $insH = $pdo->prepare('INSERT INTO sheet_headers (tab, position, headers) VALUES (?, ?, ?)');
        $insR = $pdo->prepare('INSERT INTO sheet_cache (tab, row_num, row_key, data) VALUES (?, ?, ?, ?)');
        foreach ($tabs as $pos => $tab) {
            $rows = $data[$tab] ?? [];
            $headers = array_map('strval', $rows[0] ?? []);
            $insH->execute([$tab, $pos, json_encode($headers, JSON_UNESCAPED_UNICODE)]);
            for ($i = 1, $n = count($rows); $i < $n; $i++) {
                $cells = array_map('strval', $rows[$i]);
                if (trim(implode('', $cells)) === '') {
                    continue;
                }
                $insR->execute([$tab, $i + 1, trim($cells[0] ?? ''), json_encode($cells, JSON_UNESCAPED_UNICODE)]);
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    set_setting('last_sync', (string) time());
}

/** Converte a linha crua em lead com acesso por cabeçalho. */
function make_lead(string $tab, int $row, string $key, array $cells): array
{
    $headers = tab_headers($tab);
    $fields = [];
    foreach ($headers as $i => $h) {
        $fields[$h !== '' ? $h : col_letter($i)] = $cells[$i] ?? '';
    }
    // Colunas sem cabeçalho com conteúdo também aparecem, para não perder nada
    for ($i = count($headers); $i < count($cells); $i++) {
        if (trim($cells[$i]) !== '') {
            $fields['Coluna ' . col_letter($i)] = $cells[$i];
        }
    }
    $r = tab_roles($tab);
    $get = fn($idx) => $idx === null ? '' : trim((string) ($cells[$idx] ?? ''));
    $emails = [];
    foreach ($r['email'] as $i) {
        foreach (preg_split('/[\s,;\/]+/', $get($i)) as $em) {
            if (filter_var($em, FILTER_VALIDATE_EMAIL)) {
                $emails[] = $em;
            }
        }
    }
    $phones = [];
    foreach ($r['phones'] as $i) {
        foreach (extract_phones($get($i)) as $p) {
            $phones[$p['wa']] = $p;
        }
    }
    return [
        'tab'     => $tab,
        'row'     => $row,
        'key'     => $key,
        'cells'   => $cells,
        'fields'  => $fields,
        'title'   => $get($r['title']) ?: '(sem nome)',
        'status'  => $get($r['status']),
        'contact' => $get($r['contact']),
        'emails'  => array_values(array_unique($emails)),
        'phones'  => array_values($phones),
        'last_action' => $get($r['last_action']) ?: $get($r['sent_date']),
        'city'    => trim($get($r['city']) . ($get($r['uf']) ? ' / ' . $get($r['uf']) : ''), ' /'),
        'start'   => $get($r['start']),
    ];
}

function leads(string $tab): array
{
    $st = db()->prepare('SELECT * FROM sheet_cache WHERE tab = ? ORDER BY row_num');
    $st->execute([$tab]);
    $out = [];
    foreach ($st as $r) {
        $out[] = make_lead($tab, (int) $r['row_num'], $r['row_key'], json_decode($r['data'], true) ?: []);
    }
    return $out;
}

function lead(string $tab, int $row): ?array
{
    $st = db()->prepare('SELECT * FROM sheet_cache WHERE tab = ? AND row_num = ?');
    $st->execute([$tab, $row]);
    $r = $st->fetch();
    return $r ? make_lead($tab, (int) $r['row_num'], $r['row_key'], json_decode($r['data'], true) ?: []) : null;
}

/**
 * Confirma em que linha o lead está agora na planilha.
 * Se a linha mudou (alguém inseriu/ordenou), procura pelo valor da 1ª coluna.
 */
function locate_row(string $tab, int $row, string $key): int
{
    $cur = sheets_read_range($tab, 'A' . $row . ':A' . $row);
    if (trim((string) ($cur[0][0] ?? '')) === $key) {
        return $row;
    }
    $col = sheets_read_range($tab, 'A:A');
    $found = [];
    foreach ($col as $i => $c) {
        if ($i > 0 && trim((string) ($c[0] ?? '')) === $key) {
            $found[] = $i + 1;
        }
    }
    if (!$found) {
        throw new GoogleError('Não encontrei "' . $key . '" na aba ' . $tab . '. A linha pode ter sido apagada ou renomeada na planilha. Sincronize e tente de novo.');
    }
    usort($found, fn($a, $b) => abs($a - $row) <=> abs($b - $row));
    return $found[0];
}

/**
 * Atualiza campos de um lead na planilha. $changes = [cabeçalho => valor].
 * Retorna o lead atualizado.
 */
function update_lead(string $tab, int $row, string $key, array $changes): array
{
    $headers = tab_headers($tab);
    $real = locate_row($tab, $row, $key);
    $cells = [];
    foreach ($changes as $h => $val) {
        $idx = array_search($h, $headers, true);
        if ($idx === false && preg_match('/^Coluna ([A-Z]+)$/', (string) $h, $m)) {
            $idx = col_index($m[1]);
        }
        if ($idx === false) {
            continue;
        }
        $cells[] = [$real, (int) $idx, (string) $val];
    }
    sheets_write_cells($tab, $cells);

    // Atualiza o cache sem esperar a próxima sincronização
    $st = db()->prepare('SELECT data FROM sheet_cache WHERE tab = ? AND row_num = ?');
    $st->execute([$tab, $real]);
    $data = json_decode((string) $st->fetchColumn(), true);
    if (!is_array($data)) {
        $data = sheets_read_range($tab, 'A' . $real . ':' . col_letter(max(count($headers) - 1, 0)) . $real)[0] ?? [];
    }
    foreach ($cells as [, $col, $val]) {
        for ($i = count($data); $i < $col; $i++) {
            $data[$i] = '';
        }
        $data[$col] = $val;
    }
    if ($real !== $row) {
        // A planilha mudou de ordem: melhor ressincronizar tudo
        set_setting('last_sync', '0');
    }
    db()->prepare('INSERT OR REPLACE INTO sheet_cache (tab, row_num, row_key, data) VALUES (?, ?, ?, ?)')
        ->execute([$tab, $real, trim((string) ($data[0] ?? '')), json_encode($data, JSON_UNESCAPED_UNICODE)]);
    return make_lead($tab, $real, trim((string) ($data[0] ?? '')), $data);
}

/** Exclui o lead: apaga a linha na planilha e os lembretes dele. O histórico do CRM fica guardado. */
function delete_lead(array $lead): void
{
    $real = locate_row($lead['tab'], $lead['row'], $lead['key']);
    sheets_delete_row($lead['tab'], $real);
    db()->prepare('DELETE FROM reminders WHERE tab = ? AND row_key = ?')->execute([$lead['tab'], $lead['key']]);
    log_activity($lead['tab'], $lead['key'], $real, 'delete', 'Excluiu o lead "' . $lead['title'] . '" (linha ' . $real . ' da planilha)',
        ['cells' => $lead['cells']]);
    sync_sheet(true);
}

function col_index(string $letters): int
{
    $n = 0;
    foreach (str_split($letters) as $c) {
        $n = $n * 26 + (ord($c) - 64);
    }
    return $n - 1;
}

/** Inclui um lead novo no fim da aba. $values = [cabeçalho => valor]. */
function add_lead(string $tab, array $values): array
{
    $headers = tab_headers($tab);
    $r = tab_roles($tab);
    if ($r['added'] !== null && trim((string) ($values[$headers[$r['added']]] ?? '')) === '') {
        $values[$headers[$r['added']]] = today_br();
    }
    if ($r['status'] !== null && trim((string) ($values[$headers[$r['status']]] ?? '')) === '') {
        $values[$headers[$r['status']]] = stages()[0] ?? 'A contatar';
    }
    $row = [];
    foreach ($headers as $i => $h) {
        $row[$i] = (string) ($values[$h] ?? '');
    }
    $num = sheets_append_row($tab, $row);
    db()->prepare('INSERT OR REPLACE INTO sheet_cache (tab, row_num, row_key, data) VALUES (?, ?, ?, ?)')
        ->execute([$tab, $num, trim($row[0] ?? ''), json_encode($row, JSON_UNESCAPED_UNICODE)]);
    return make_lead($tab, $num, trim($row[0] ?? ''), $row);
}

function stages(): array
{
    return setting_json('stages', ['A contatar']);
}

/** Etapas do Kanban de uma aba: as configuradas + qualquer status novo vindo da planilha. */
function tab_stages(array $leads): array
{
    $st = stages();
    foreach ($leads as $l) {
        if ($l['status'] !== '' && !in_array($l['status'], $st, true)) {
            $st[] = $l['status'];
        }
    }
    return $st;
}

/** Registra uma ação no lead: atualiza status, "Última ação"/"Data do envio" e o histórico. */
function record_lead_action(array $lead, string $type, string $summary, ?string $newStatus, array $detail = []): array
{
    $headers = tab_headers($lead['tab']);
    $r = tab_roles($lead['tab']);
    $changes = [];
    // Envios só fazem o lead avançar no funil, nunca voltar etapa
    $order = stages();
    $cur = array_search($lead['status'], $order, true);
    $nxt = $newStatus ? array_search($newStatus, $order, true) : false;
    if ($cur !== false && $nxt !== false && $nxt < $cur) {
        $newStatus = null;
    }
    if ($newStatus && $r['status'] !== null) {
        $changes[$headers[$r['status']]] = $newStatus;
    }
    if ($r['last_action'] !== null) {
        $changes[$headers[$r['last_action']]] = $summary;
    }
    if ($r['sent_date'] !== null && in_array($type, ['email', 'whatsapp'], true)) {
        $changes[$headers[$r['sent_date']]] = today_br();
    }
    $updated = $changes ? update_lead($lead['tab'], $lead['row'], $lead['key'], $changes) : $lead;
    log_activity($lead['tab'], $lead['key'], $updated['row'], $type, $summary, $detail);
    return $updated;
}

function lead_activity(string $tab, string $key): array
{
    $st = db()->prepare('SELECT * FROM activity WHERE tab = ? AND row_key = ? ORDER BY id DESC LIMIT 100');
    $st->execute([$tab, $key]);
    return $st->fetchAll();
}

/** Último e-mail enviado ao lead (para responder na mesma conversa). */
function last_email_sent(string $tab, string $key): ?array
{
    $st = db()->prepare("SELECT * FROM activity WHERE tab = ? AND row_key = ? AND type = 'email' ORDER BY id DESC LIMIT 1");
    $st->execute([$tab, $key]);
    $r = $st->fetch();
    if (!$r) {
        return null;
    }
    $d = json_decode((string) $r['detail'], true) ?: [];
    return !empty($d['message_id']) && empty($d['draft']) ? $d : null;
}
