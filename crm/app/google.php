<?php
declare(strict_types=1);

/**
 * Cliente Google mínimo (sem dependências): OAuth 2.0, Sheets API e Gmail API.
 * Em modo de demonstração (config 'mock' => true) usa data/mock.json no lugar
 * da planilha e grava os e-mails em data/outbox/.
 */

const GOOGLE_SCOPES = [
    'https://www.googleapis.com/auth/spreadsheets',
    'https://www.googleapis.com/auth/gmail.compose',
    'https://www.googleapis.com/auth/gmail.metadata',
    'https://www.googleapis.com/auth/documents.readonly',
];

class GoogleError extends RuntimeException
{
}

function google_mock(): bool
{
    return (bool) cfg('mock', false);
}

function google_redirect_uri(): string
{
    // O Google devolve para o localhost (que não abre) e o usuário cola o endereço no CRM.
    // Assim o retorno não passa pelo ModSecurity da hospedagem, que bloqueia URLs nos parâmetros.
    return 'http://localhost';
}

function google_configured(): bool
{
    return google_mock() || (setting('google_client_id') && secret_setting('google_client_secret'));
}

function google_connected(): bool
{
    return google_mock() || (bool) secret_setting('google_refresh_token');
}

function google_auth_url(): string
{
    $state = bin2hex(random_bytes(16));
    $_SESSION['oauth_state'] = $state;
    return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
        'client_id'              => setting('google_client_id'),
        'redirect_uri'           => google_redirect_uri(),
        'response_type'          => 'code',
        'scope'                  => implode(' ', GOOGLE_SCOPES),
        'access_type'            => 'offline',
        'prompt'                 => 'consent',
        'include_granted_scopes' => 'true',
        'state'                  => $state,
    ]);
}

function http_request(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 60): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_HTTPHEADER     => $headers,
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $resp = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($resp === false) {
        throw new GoogleError('Falha de conexão com o Google: ' . $err);
    }
    return [$code, $resp];
}

function google_exchange_code(string $code): void
{
    [$status, $resp] = http_request('POST', 'https://oauth2.googleapis.com/token',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query([
            'code'          => $code,
            'client_id'     => setting('google_client_id'),
            'client_secret' => secret_setting('google_client_secret'),
            'redirect_uri'  => google_redirect_uri(),
            'grant_type'    => 'authorization_code',
        ]));
    $data = json_decode($resp, true) ?: [];
    if ($status !== 200 || empty($data['access_token'])) {
        throw new GoogleError('O Google recusou a conexão: ' . ($data['error_description'] ?? $data['error'] ?? $resp));
    }
    if (!empty($data['refresh_token'])) {
        set_secret_setting('google_refresh_token', $data['refresh_token']);
    }
    store_access_token($data);
    try {
        $profile = google_api('GET', 'https://gmail.googleapis.com/gmail/v1/users/me/profile');
        set_setting('google_account_email', $profile['emailAddress'] ?? '');
    } catch (Throwable $e) {
        set_setting('google_account_email', '');
    }
}

function store_access_token(array $data): void
{
    set_secret_setting('google_access_token', $data['access_token']);
    set_setting('google_access_expires', (string) (time() + (int) ($data['expires_in'] ?? 3600) - 60));
}

function google_access_token(): string
{
    $tok = secret_setting('google_access_token');
    if ($tok && (int) setting('google_access_expires', '0') > time()) {
        return $tok;
    }
    $refresh = secret_setting('google_refresh_token');
    if (!$refresh) {
        throw new GoogleError('Conta Google não conectada. Peça ao administrador para conectar em Configurações.');
    }
    [$status, $resp] = http_request('POST', 'https://oauth2.googleapis.com/token',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query([
            'client_id'     => setting('google_client_id'),
            'client_secret' => secret_setting('google_client_secret'),
            'refresh_token' => $refresh,
            'grant_type'    => 'refresh_token',
        ]));
    $data = json_decode($resp, true) ?: [];
    if ($status !== 200 || empty($data['access_token'])) {
        if (($data['error'] ?? '') === 'invalid_grant') {
            set_secret_setting('google_refresh_token', null);
            throw new GoogleError('A autorização do Google expirou ou foi revogada. Reconecte a conta em Configurações.');
        }
        throw new GoogleError('Não foi possível renovar o acesso ao Google: ' . ($data['error_description'] ?? $resp));
    }
    store_access_token($data);
    return $data['access_token'];
}

/** Chamada autenticada às APIs do Google. Retorna o JSON decodificado. */
function google_api(string $method, string $url, $body = null, string $contentType = 'application/json'): array
{
    $headers = ['Authorization: Bearer ' . google_access_token()];
    $payload = null;
    if ($body !== null) {
        $headers[] = 'Content-Type: ' . $contentType;
        $payload = is_string($body) ? $body : json_encode($body, JSON_UNESCAPED_UNICODE);
    }
    for ($try = 0; $try < 3; $try++) {
        [$status, $resp] = http_request($method, $url, $headers, $payload);
        if ($status === 429 || $status >= 500) {
            usleep((int) (500000 * (2 ** $try)));
            continue;
        }
        break;
    }
    $data = json_decode($resp, true);
    if ($status < 200 || $status >= 300) {
        $msg = $data['error']['message'] ?? $resp;
        if ($status === 403 && str_contains((string) $msg, 'permission')) {
            $msg .= ' (a conta Google conectada precisa ter permissão de edição na planilha)';
        }
        throw new GoogleError('Google API (' . $status . '): ' . $msg);
    }
    return is_array($data) ? $data : [];
}

// ---------------------------------------------------------------------------
// Sheets
// ---------------------------------------------------------------------------
function spreadsheet_id(): string
{
    $id = (string) setting('spreadsheet_id', '');
    if (preg_match('~/spreadsheets/d/([a-zA-Z0-9_-]+)~', $id, $m)) {
        $id = $m[1];
    }
    return $id;
}

function a1_tab(string $tab): string
{
    return "'" . str_replace("'", "''", $tab) . "'";
}

function col_letter(int $index): string
{
    $s = '';
    $n = $index + 1;
    while ($n > 0) {
        $m = ($n - 1) % 26;
        $s = chr(65 + $m) . $s;
        $n = intdiv($n - 1, 26);
    }
    return $s;
}

function mock_path(): string
{
    return cfg('data_dir') . '/mock.json';
}

function mock_load(): array
{
    $d = json_decode((string) @file_get_contents(mock_path()), true);
    return is_array($d) ? $d : ['tabs' => []];
}

function mock_save(array $d): void
{
    file_put_contents(mock_path(), json_encode($d, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
}

/** Lista as abas da planilha, na ordem. */
function sheets_list_tabs(): array
{
    if (google_mock()) {
        return array_keys(mock_load()['tabs']);
    }
    $d = google_api('GET', 'https://sheets.googleapis.com/v4/spreadsheets/' . rawurlencode(spreadsheet_id())
        . '?fields=sheets.properties(title,index)');
    $tabs = [];
    foreach ($d['sheets'] ?? [] as $s) {
        $tabs[] = $s['properties']['title'];
    }
    return $tabs;
}

/** Lê todas as abas indicadas. Retorna [tab => [[células], ...]] (linha 1 = cabeçalho). */
function sheets_read_tabs(array $tabs): array
{
    if (google_mock()) {
        $all = mock_load()['tabs'];
        return array_intersect_key($all, array_flip($tabs));
    }
    $qs = [];
    foreach ($tabs as $t) {
        $qs[] = 'ranges=' . rawurlencode(a1_tab($t));
    }
    $d = google_api('GET', 'https://sheets.googleapis.com/v4/spreadsheets/' . rawurlencode(spreadsheet_id())
        . '/values:batchGet?' . implode('&', $qs) . '&majorDimension=ROWS&valueRenderOption=FORMATTED_VALUE');
    $out = [];
    foreach ($d['valueRanges'] ?? [] as $i => $vr) {
        $out[$tabs[$i]] = $vr['values'] ?? [];
    }
    return $out;
}

/** Lê um intervalo A1 de uma aba (ex.: "A12:B12"). */
function sheets_read_range(string $tab, string $range): array
{
    if (google_mock()) {
        $rows = mock_load()['tabs'][$tab] ?? [];
        if (preg_match('/^([A-Z]+)(\d+):([A-Z]+)(\d+)$/', $range, $m)) {
            $out = [];
            for ($r = (int) $m[2]; $r <= (int) $m[4]; $r++) {
                $out[] = $rows[$r - 1] ?? [];
            }
            return $out;
        }
        if (preg_match('/^A:A$/', $range)) {
            return array_map(fn($r) => [$r[0] ?? ''], $rows);
        }
        return [];
    }
    $d = google_api('GET', 'https://sheets.googleapis.com/v4/spreadsheets/' . rawurlencode(spreadsheet_id())
        . '/values/' . rawurlencode(a1_tab($tab) . '!' . $range));
    return $d['values'] ?? [];
}

/** Grava várias células: [[rowNum, colIndex, value], ...]. Gravação RAW (sem fórmulas). */
function sheets_write_cells(string $tab, array $cells): void
{
    if (!$cells) {
        return;
    }
    if (google_mock()) {
        $d = mock_load();
        foreach ($cells as [$row, $col, $val]) {
            $r = $d['tabs'][$tab][$row - 1] ?? [];
            for ($i = count($r); $i < $col; $i++) {
                $r[$i] = '';
            }
            $r[$col] = (string) $val;
            $d['tabs'][$tab][$row - 1] = $r;
        }
        mock_save($d);
        return;
    }
    $data = [];
    foreach ($cells as [$row, $col, $val]) {
        $data[] = ['range' => a1_tab($tab) . '!' . col_letter($col) . $row, 'values' => [[(string) $val]]];
    }
    google_api('POST', 'https://sheets.googleapis.com/v4/spreadsheets/' . rawurlencode(spreadsheet_id()) . '/values:batchUpdate',
        ['valueInputOption' => 'RAW', 'data' => $data]);
}

/** ID numérico (gid) de uma aba, necessário para apagar linhas. */
function sheets_tab_id(string $tab): int
{
    $d = google_api('GET', 'https://sheets.googleapis.com/v4/spreadsheets/' . rawurlencode(spreadsheet_id())
        . '?fields=sheets.properties(sheetId,title)');
    foreach ($d['sheets'] ?? [] as $s) {
        if (($s['properties']['title'] ?? '') === $tab) {
            return (int) $s['properties']['sheetId'];
        }
    }
    throw new GoogleError('Aba "' . $tab . '" não encontrada na planilha.');
}

/** Apaga a linha inteira (as de baixo sobem). $row começa em 1 (linha 1 = cabeçalho). */
function sheets_delete_row(string $tab, int $row): void
{
    if ($row < 2) {
        throw new GoogleError('Não é possível apagar a linha de cabeçalho.');
    }
    if (google_mock()) {
        $d = mock_load();
        array_splice($d['tabs'][$tab], $row - 1, 1);
        mock_save($d);
        return;
    }
    google_api('POST', 'https://sheets.googleapis.com/v4/spreadsheets/' . rawurlencode(spreadsheet_id()) . ':batchUpdate', [
        'requests' => [['deleteDimension' => ['range' => [
            'sheetId' => sheets_tab_id($tab), 'dimension' => 'ROWS', 'startIndex' => $row - 1, 'endIndex' => $row,
        ]]]],
    ]);
}

/** Acrescenta uma linha ao final da aba. Retorna o número da nova linha. */
function sheets_append_row(string $tab, array $values): int
{
    if (google_mock()) {
        $d = mock_load();
        $d['tabs'][$tab][] = array_map('strval', $values);
        mock_save($d);
        return count($d['tabs'][$tab]);
    }
    $res = google_api('POST', 'https://sheets.googleapis.com/v4/spreadsheets/' . rawurlencode(spreadsheet_id())
        . '/values/' . rawurlencode(a1_tab($tab) . '!A1') . ':append?valueInputOption=RAW&insertDataOption=INSERT_ROWS',
        ['values' => [array_map('strval', $values)]]);
    $range = $res['updates']['updatedRange'] ?? '';
    if (preg_match('/!A(\d+)/', $range, $m)) {
        return (int) $m[1];
    }
    throw new GoogleError('Linha incluída, mas não foi possível identificar a posição. Sincronize a planilha.');
}

// ---------------------------------------------------------------------------
// Gmail
// ---------------------------------------------------------------------------
/** Envia (send=true) ou cria rascunho de uma mensagem MIME. Retorna ['id','threadId']. */
function gmail_submit(string $mime, bool $send, ?string $threadId = null): array
{
    if (google_mock()) {
        $dir = cfg('data_dir') . '/outbox';
        @mkdir($dir, 0700, true);
        $id = ($send ? 'sent-' : 'draft-') . date('Ymd-His') . '-' . bin2hex(random_bytes(3));
        file_put_contents($dir . '/' . $id . '.eml', $mime);
        return ['id' => $id, 'threadId' => $threadId ?: 'thread-' . $id];
    }
    // Upload multipart: aceita mensagens com anexos de até 35 MB
    $meta = $send ? ($threadId ? ['threadId' => $threadId] : new stdClass())
                  : ['message' => $threadId ? ['threadId' => $threadId] : new stdClass()];
    $boundary = 'crm' . bin2hex(random_bytes(12));
    $body = "--$boundary\r\nContent-Type: application/json; charset=UTF-8\r\n\r\n"
        . json_encode($meta) . "\r\n--$boundary\r\nContent-Type: message/rfc822\r\n\r\n"
        . $mime . "\r\n--$boundary--";
    $endpoint = $send ? 'messages/send' : 'drafts';
    $r = google_api('POST', 'https://gmail.googleapis.com/upload/gmail/v1/users/me/' . $endpoint . '?uploadType=multipart',
        $body, 'multipart/related; boundary=' . $boundary);
    if ($send) {
        return ['id' => $r['id'] ?? '', 'threadId' => $r['threadId'] ?? ''];
    }
    return ['id' => $r['message']['id'] ?? '', 'threadId' => $r['message']['threadId'] ?? '', 'draftId' => $r['id'] ?? ''];
}

/** Busca o cabeçalho Message-ID e o assunto de uma mensagem (para responder na mesma conversa). */
function gmail_message_headers(string $messageId): array
{
    if (google_mock()) {
        return ['Message-ID' => '<' . $messageId . '@mock>', 'Subject' => ''];
    }
    $r = google_api('GET', 'https://gmail.googleapis.com/gmail/v1/users/me/messages/' . rawurlencode($messageId)
        . '?format=metadata&metadataHeaders=Message-ID&metadataHeaders=Subject');
    $out = [];
    foreach ($r['payload']['headers'] ?? [] as $h) {
        $out[$h['name'] === 'Message-Id' ? 'Message-ID' : $h['name']] = $h['value'];
    }
    return $out;
}

function sender_email(): string
{
    return google_mock() ? 'falecomigo@exemplo.com' : (string) setting('google_account_email', '');
}
