<?php
declare(strict_types=1);

/**
 * Banco SQLite local: usuários, sessões confiáveis, modelos, anexos,
 * histórico de ações e cache da planilha. A planilha continua sendo a base
 * principal dos leads; o cache só acelera a leitura.
 */
function db(): PDO
{
    static $pdo = null;
    if ($pdo) {
        return $pdo;
    }
    $path = cfg('data_dir') . '/crm.sqlite';
    $pdo = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    @chmod($path, 0600);
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA busy_timeout = 5000');
    migrate($pdo);
    return $pdo;
}

function migrate(PDO $pdo): void
{
    $version = (int) $pdo->query('PRAGMA user_version')->fetchColumn();
    $migrations = [
        1 => <<<SQL
            CREATE TABLE settings (k TEXT PRIMARY KEY, v TEXT);
            CREATE TABLE users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                email TEXT NOT NULL UNIQUE COLLATE NOCASE,
                password_hash TEXT NOT NULL,
                role TEXT NOT NULL DEFAULT 'comercial',
                totp_secret TEXT,
                totp_enabled INTEGER NOT NULL DEFAULT 0,
                totp_last_step INTEGER NOT NULL DEFAULT 0,
                recovery_codes TEXT,
                active INTEGER NOT NULL DEFAULT 1,
                must_change_password INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL,
                last_login TEXT
            );
            CREATE TABLE trusted_devices (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                token_hash TEXT NOT NULL,
                user_agent TEXT,
                expires_at TEXT NOT NULL,
                created_at TEXT NOT NULL
            );
            CREATE TABLE login_attempts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                k TEXT NOT NULL,
                at INTEGER NOT NULL
            );
            CREATE INDEX idx_login_attempts ON login_attempts(k, at);
            CREATE TABLE templates (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                channel TEXT NOT NULL DEFAULT 'email',
                code TEXT,
                name TEXT NOT NULL,
                subject TEXT,
                body TEXT NOT NULL,
                set_status TEXT,
                attachment_ids TEXT,
                reply_in_thread INTEGER NOT NULL DEFAULT 0,
                sort INTEGER NOT NULL DEFAULT 0,
                updated_at TEXT
            );
            CREATE TABLE attachments (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                filename TEXT NOT NULL,
                stored TEXT NOT NULL,
                mime TEXT NOT NULL,
                size INTEGER NOT NULL,
                created_at TEXT NOT NULL
            );
            CREATE TABLE activity (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER,
                user_name TEXT,
                tab TEXT NOT NULL,
                row_key TEXT NOT NULL,
                row_num INTEGER,
                type TEXT NOT NULL,
                summary TEXT NOT NULL,
                detail TEXT,
                created_at TEXT NOT NULL
            );
            CREATE INDEX idx_activity_lead ON activity(tab, row_key);
            CREATE TABLE sheet_cache (
                tab TEXT NOT NULL,
                row_num INTEGER NOT NULL,
                row_key TEXT NOT NULL,
                data TEXT NOT NULL,
                PRIMARY KEY (tab, row_num)
            );
            CREATE TABLE sheet_headers (
                tab TEXT PRIMARY KEY,
                position INTEGER NOT NULL,
                headers TEXT NOT NULL
            );
        SQL,
        2 => <<<SQL
            CREATE TABLE reminders (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                created_by INTEGER,
                tab TEXT NOT NULL,
                row_key TEXT NOT NULL,
                row_num INTEGER NOT NULL,
                title TEXT NOT NULL,
                due_at TEXT NOT NULL,
                note TEXT,
                notified_at TEXT,
                done_at TEXT,
                created_at TEXT NOT NULL
            );
            CREATE INDEX idx_reminders_due ON reminders(done_at, due_at);
            CREATE INDEX idx_reminders_lead ON reminders(tab, row_key);
        SQL,
        3 => 'SELECT 1;',
    ];
    foreach ($migrations as $v => $sql) {
        if ($v > $version) {
            $pdo->beginTransaction();
            $pdo->exec($sql);
            $pdo->exec('PRAGMA user_version = ' . $v);
            $pdo->commit();
            if ($v === 1) {
                seed_defaults($pdo);
            }
            if ($v === 3) {
                update_script_texts($pdo);
            }
        }
    }
}

function seed_defaults(PDO $pdo): void
{
    $defaults = [
        'stages' => json_encode([
            'A contatar', 'Contato enviado', 'Follow-up realizado', 'Em conversa',
            'Proposta enviada', 'Fechado', 'Sem interesse',
        ], JSON_UNESCAPED_UNICODE),
        'require_2fa' => '1',
        'trust_days' => '30',
        'sender_name' => 'Marcus Lemos',
        'signature' => "Abraço,\n\nMarcus Lemos\nwww.marcuslemos.com",
        'banned_words' => json_encode([
            'sinergia', 'agregar valor', 'solução', 'jornada', 'alavancar', 'impactar', 'transformar',
            'networking', 'disruptivo', 'case de sucesso', 'venho por meio deste', 'prezados', 'cordialmente',
            'tenho certeza de que', 'gostaria de me apresentar', 'espero que este e-mail encontre você bem',
            'aguardo retorno', 'conforme alinhado', 'no mundo atual', 'nos dias de hoje', 'experiência única',
            'palestra transformadora', 'última chance', 'vagas limitadas', 'preciso de uma resposta até',
            'time de elite', '—',
        ], JSON_UNESCAPED_UNICODE),
        'word_min' => '120',
        'word_max' => '250',
    ];
    // Ajustes locais (fora do Git), ex.: assinatura com telefone
    $local = CRM_ROOT . '/seed/ajustes.json';
    if (is_file($local)) {
        foreach ((json_decode((string) file_get_contents($local), true) ?: []) as $k => $v) {
            $defaults[$k] = is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : (string) $v;
        }
    }
    $st = $pdo->prepare('INSERT OR IGNORE INTO settings (k, v) VALUES (?, ?)');
    foreach ($defaults as $k => $v) {
        $st->execute([$k, $v]);
    }

    // Modelos iniciais: o arquivo seed/modelos.json (fora do Git) traz os
    // modelos do script de tom de voz. Sem ele, entra só um exemplo genérico.
    $seedFile = CRM_ROOT . '/seed/modelos.json';
    $templates = is_file($seedFile) ? (json_decode((string) file_get_contents($seedFile), true) ?: []) : [];
    if (!$templates) {
        $templates = [[
            'channel' => 'email', 'code' => 'EX', 'name' => 'Exemplo',
            'subject' => 'Contato | {{Empresa}}',
            'body' => "Olá, {{Nome}}, tudo bem?\n\n[Escreva aqui]\n\n{{Assinatura}}",
            'set_status' => 'Contato enviado',
        ]];
    }
    $ins = $pdo->prepare('INSERT INTO templates (channel, code, name, subject, body, set_status, reply_in_thread, sort, updated_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
    foreach ($templates as $i => $t) {
        $ins->execute([
            $t['channel'] ?? 'email', $t['code'] ?? null, $t['name'], $t['subject'] ?? null, $t['body'],
            $t['set_status'] ?? null, (int) ($t['reply_in_thread'] ?? 0), $i, date('Y-m-d H:i:s'),
        ]);
    }
}

/**
 * Atualiza modelos e prompt já instalados com o texto novo do script
 * (abertura em dois parágrafos e Caso 1 revisado). Só troca trechos que
 * ainda estão exatamente como no original, preservando edições feitas no CRM.
 */
function update_script_texts(PDO $pdo): void
{
    $f = CRM_ROOT . '/seed/atualizacoes.json'; // fora do Git
    $all = is_file($f) ? (json_decode((string) file_get_contents($f), true) ?: []) : [];
    $pairs = $all['v3'] ?? [];
    if (!$pairs) {
        return;
    }
    $up = $pdo->prepare('UPDATE templates SET body = ? WHERE id = ?');
    foreach ($pdo->query('SELECT id, body FROM templates')->fetchAll() as $t) {
        $body = strtr((string) $t['body'], $pairs);
        if ($body !== $t['body']) {
            $up->execute([$body, $t['id']]);
        }
    }
    $prompt = $pdo->query("SELECT v FROM settings WHERE k = 'ai_prompt'")->fetchColumn();
    if (is_string($prompt) && $prompt !== '') {
        $new = strtr($prompt, $pairs);
        if ($new !== $prompt) {
            $pdo->prepare("UPDATE settings SET v = ? WHERE k = 'ai_prompt'")->execute([$new]);
        }
    }
}
