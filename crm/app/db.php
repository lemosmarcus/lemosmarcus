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
        4 => <<<SQL
            CREATE TABLE cases (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                code TEXT,
                title TEXT NOT NULL,
                body TEXT NOT NULL,
                link TEXT,
                keywords TEXT,
                priority INTEGER NOT NULL DEFAULT 50,
                active INTEGER NOT NULL DEFAULT 1,
                updated_at TEXT
            );
        SQL,
        5 => <<<SQL
            CREATE TABLE outbox (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER,
                batch TEXT,
                mode TEXT NOT NULL,
                tab TEXT NOT NULL,
                row_key TEXT NOT NULL,
                row_num INTEGER NOT NULL,
                title TEXT,
                to_addr TEXT NOT NULL,
                subject TEXT NOT NULL,
                body TEXT NOT NULL,
                attachments TEXT,
                status_after TEXT,
                template TEXT,
                reply INTEGER NOT NULL DEFAULT 0,
                save_email INTEGER NOT NULL DEFAULT 0,
                send_at TEXT NOT NULL,
                state TEXT NOT NULL,
                attempts INTEGER NOT NULL DEFAULT 0,
                locked_at TEXT,
                error TEXT,
                sent_at TEXT,
                created_at TEXT NOT NULL
            );
            CREATE INDEX idx_outbox_due ON outbox(state, send_at);
            CREATE INDEX idx_outbox_lead ON outbox(tab, row_key);
        SQL,
        6 => <<<SQL
            CREATE TABLE gmail_seen (
                message_id TEXT PRIMARY KEY,
                thread_id TEXT,
                tab TEXT,
                row_key TEXT,
                row_num INTEGER,
                kind TEXT NOT NULL,
                from_addr TEXT,
                subject TEXT,
                received_at TEXT,
                created_at TEXT NOT NULL
            );
            CREATE INDEX idx_seen_lead ON gmail_seen(tab, row_key, kind);
            CREATE TABLE snippets (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                title TEXT NOT NULL,
                body TEXT NOT NULL,
                keywords TEXT,
                priority INTEGER NOT NULL DEFAULT 50,
                active INTEGER NOT NULL DEFAULT 1,
                updated_at TEXT
            );
            ALTER TABLE outbox ADD COLUMN seq TEXT;
            ALTER TABLE outbox ADD COLUMN case_label TEXT;
        SQL,
        // Sem IA: tira a chave do Gemini e ativa as frases prontas de exemplo.
        7 => <<<SQL
            UPDATE settings SET v = NULL WHERE k IN ('gemini_api_key', 'gemini_model', 'gemini_models');
        SQL,
        // Modelos e casos atualizados pelo script de tom de voz (seed/script.txt, fora do Git).
        8 => 'SELECT 1;',
        // Link do script no Google Docs (seed/ajustes.json, fora do Git)
        9 => 'SELECT 1;',
        // Texto do convite no LinkedIn (seed/ajustes.json, fora do Git)
        10 => 'SELECT 1;',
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
            if ($v === 4) {
                seed_cases($pdo);
            }
            if ($v === 6) {
                seed_snippets($pdo);
            }
            if ($v === 7) {
                activate_seed_snippets($pdo);
            }
            if ($v === 9) {
                $aj = json_decode((string) @file_get_contents(CRM_ROOT . '/seed/ajustes.json'), true) ?: [];
                if (!empty($aj['script_doc_id'])) {
                    $pdo->prepare("INSERT INTO settings (k, v) VALUES ('script_doc_id', ?) ON CONFLICT(k) DO NOTHING")->execute([(string) $aj['script_doc_id']]);
                }
            }
            if ($v === 10) {
                $aj = json_decode((string) @file_get_contents(CRM_ROOT . '/seed/ajustes.json'), true) ?: [];
                if (!empty($aj['linkedin_note'])) {
                    $pdo->prepare("INSERT INTO settings (k, v) VALUES ('linkedin_note', ?) ON CONFLICT(k) DO NOTHING")->execute([(string) $aj['linkedin_note']]);
                }
            }
            if ($v === 8 && is_file(CRM_ROOT . '/seed/script.txt')) {
                require_once CRM_APP . '/script_import.php';
                script_apply(script_parse((string) file_get_contents(CRM_ROOT . '/seed/script.txt')), null, $pdo);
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

/**
 * Casos iniciais da seção 9: textos de seed/casos.json (fora do Git) e
 * palavras-chave do mapa de escolha do script. Depois, tudo se edita na tela Casos.
 */
function seed_cases(PDO $pdo): void
{
    $f = CRM_ROOT . '/seed/casos.json';
    $cases = is_file($f) ? (json_decode((string) file_get_contents($f), true) ?: []) : [];
    $keywords = [
        '1' => 'agência, produtora, palestrantes, liderança, líderes, gestores, convenção, executivos',
        '2' => 'indústria, operações, operação, qualidade, manutenção, logística, FIEP, fábrica, produção, manufatura, SENAI, metalúrgica',
        '3' => 'segurança, saúde, hospital, aviação, aeronáutica, SIPAT, regulador',
        '4' => 'CDL, Sebrae, associação comercial, ACI, ACIC, câmara de dirigentes, Fecomércio, federação do comércio, experiência do cliente, CX, atendimento, varejo, serviços, marketing, tecnologia, IA, inteligência artificial, inovação, supermercado, loja',
        '5' => 'RH, T&D, treinamento, recursos humanos, gente e gestão, gestão de pessoas, cultura organizacional, engajamento, endomarketing, DHO, desenvolvimento humano',
        '7' => 'integração, fusão, fusões, aquisição',
    ];
    // ordem de desempate do mapa: agências/liderança, entidades e CX, RH, indústria, segurança, integração
    $priority = ['1' => 10, '4' => 20, '5' => 30, '2' => 40, '3' => 50, '7' => 60, '6' => 70, '8' => 80];
    $ins = $pdo->prepare('INSERT INTO cases (code, title, body, link, keywords, priority, active, updated_at) VALUES (?, ?, ?, ?, ?, ?, 1, ?)');
    foreach ($cases as $num => $c) {
        $title = preg_replace('/^Caso\s*\d+\s*,\s*/u', '', (string) ($c['titulo'] ?? ''));
        $title = mb_strtoupper(mb_substr($title, 0, 1)) . mb_substr($title, 1);
        $ins->execute([(string) $num, $title ?: 'Caso ' . $num, (string) $c['texto'], (string) ($c['ligacao'] ?? ''),
            $keywords[(string) $num] ?? '', $priority[(string) $num] ?? 90, date('Y-m-d H:i:s')]);
        if ((string) $num === '1') {
            $pdo->prepare('INSERT INTO settings (k, v) VALUES (?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v')
                ->execute(['case_default', (string) $pdo->lastInsertId()]);
        }
    }
}

/** Ativa as frases de exemplo que ainda estão como vieram (não mexe nas editadas). */
function activate_seed_snippets(PDO $pdo): void
{
    $f = CRM_ROOT . '/seed/frases.json';
    $list = is_file($f) ? (json_decode((string) file_get_contents($f), true) ?: []) : [];
    $up = $pdo->prepare('UPDATE snippets SET active = 1 WHERE title = ? AND body = ?');
    foreach ($list as $s) {
        $up->execute([(string) $s['titulo'], (string) $s['texto']]);
    }
}

/** Frases prontas iniciais (seed/frases.json, fora do Git). Entram desativadas, para revisão. */
function seed_snippets(PDO $pdo): void
{
    $f = CRM_ROOT . '/seed/frases.json';
    $list = is_file($f) ? (json_decode((string) file_get_contents($f), true) ?: []) : [];
    $ins = $pdo->prepare('INSERT INTO snippets (title, body, keywords, priority, active, updated_at) VALUES (?, ?, ?, ?, ?, ?)');
    foreach ($list as $i => $s) {
        $ins->execute([(string) $s['titulo'], (string) $s['texto'], (string) ($s['palavras'] ?? ''), 10 * ($i + 1),
            (int) ($s['ativa'] ?? 0), date('Y-m-d H:i:s')]);
    }
}
