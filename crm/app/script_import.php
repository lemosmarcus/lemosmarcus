<?php
declare(strict_types=1);

/**
 * Atualiza os modelos (seção 5) e os casos (seção 9) a partir do texto do
 * Script de Tom de Voz copiado do Google Doc (Ctrl+A, Ctrl+C, colar).
 * Cada parágrafo do documento vira uma linha; linhas em branco são ignoradas.
 */

const SCRIPT_TEMPLATE_CODES = ['A', 'B', 'C', 'D', 'E', 'F', 'G'];

function script_lines(string $text): array
{
    $text = str_replace(["\r\n", "\r", "\u{00A0}", "\u{200B}"], ["\n", "\n", ' ', ''], $text);
    $out = [];
    foreach (explode("\n", $text) as $l) {
        $l = trim(preg_replace('/[ \t]+/', ' ', $l));
        if ($l !== '') {
            $out[] = $l;
        }
    }
    return $out;
}

/** Converte o texto de um modelo do script para o formato do CRM ({{Nome}}, {{Empresa}}, {{Assinatura}}). */
function script_to_crm(string $s): string
{
    $s = preg_replace('/^Olá, \[Nome\],/u', 'Olá, {{Nome}},', $s);
    $s = preg_replace('/\[(?:evento ou empresa|empresa ou evento)\]/iu', '{{Empresa}}', $s);
    return $s;
}

function script_parse(string $text): array
{
    $lines = script_lines($text);
    $res = ['templates' => [], 'cases' => [], 'errors' => []];

    // ---- Seção 5: modelos A a G ----
    $start = null;
    $end = count($lines);
    foreach ($lines as $i => $l) {
        if ($start === null && preg_match('/^5\.\s*Modelos/iu', $l)) {
            $start = $i;
        } elseif ($start !== null && preg_match('/^6\.\s/u', $l)) {
            $end = $i;
            break;
        }
    }
    if ($start === null) {
        $res['errors'][] = 'Não encontrei a seção "5. Modelos por situação". Copie o documento inteiro (Ctrl+A, Ctrl+C).';
    } else {
        $cur = null;
        $agency = '';
        $inAgency = false;
        for ($i = $start + 1; $i < $end; $i++) {
            $l = $lines[$i];
            if (preg_match('/^([A-G])\.\s+(.+)$/u', $l, $m)) {
                $cur = $m[1];
                $inAgency = false;
                $res['templates'][$cur] = ['name' => trim(preg_replace('/\s*\(aqui o valor pode aparecer\)\s*$/iu', '', $m[2])), 'subject' => '', 'paras' => []];
                continue;
            }
            if (preg_match('/^Varia[cç][aã]o para ag[eê]ncias/iu', $l)) {
                $cur = null;
                $inAgency = true;
                continue;
            }
            if ($inAgency) {
                $agency .= ' ' . $l;
                continue;
            }
            if ($cur === null) {
                continue;
            }
            $t = &$res['templates'][$cur];
            if ($t['subject'] === '' && preg_match('/^Assunto:\s*(.+)$/u', $l, $m)) {
                $t['subject'] = script_to_crm(trim($m[1]));
                continue;
            }
            $t['paras'][] = $l;
            unset($t);
        }
        foreach ($res['templates'] as $code => $t) {
            $paras = $t['paras'];
            // "Abraço," + "[assinatura]" viram {{Assinatura}}
            $n = count($paras);
            if ($n >= 2 && preg_match('/^Abraço,?$/u', $paras[$n - 2]) && preg_match('/^\[assinatura\]$/iu', $paras[$n - 1])) {
                array_splice($paras, $n - 2, 2, ['{{Assinatura}}']);
            } elseif ($n && preg_match('/^\[assinatura\]$/iu', $paras[$n - 1])) {
                $paras[$n - 1] = '{{Assinatura}}';
            } else {
                $paras[] = '{{Assinatura}}';
            }
            if (!$t['subject'] || count($paras) < 3) {
                $res['errors'][] = 'O modelo ' . $code . ' parece incompleto (sem assunto ou sem texto).';
                unset($res['templates'][$code]);
                continue;
            }
            $res['templates'][$code] = ['name' => $t['name'], 'subject' => $t['subject'], 'body' => script_to_crm(implode("\n\n", $paras))];
        }
        // Variação para agências: modelo A com o parágrafo final trocado
        if (isset($res['templates']['A']) && preg_match('/troque o parágrafo final por:\s*["“](.+?)["”]/u', $agency, $m)) {
            $paras = explode("\n\n", $res['templates']['A']['body']);
            $sig = array_pop($paras);
            array_pop($paras);
            $paras[] = trim($m[1]);
            if (preg_match('/(Cite o evento[^.]*\.)/u', $agency, $c)) {
                $paras[] = '[' . trim($c[1]) . ']';
            }
            $paras[] = $sig;
            $res['templates']['A-AG'] = ['name' => 'Variação para agências e produtoras de palestrantes (modelo A)',
                'subject' => $res['templates']['A']['subject'], 'body' => implode("\n\n", $paras)];
        }
    }

    // ---- Seção 9: casos ----
    $case = null;
    foreach ($lines as $l) {
        if (preg_match('/^Caso\s+(\d+)\s*:\s*(.+)$/u', $l, $m)) {
            $case = $m[1];
            $title = trim($m[2]);
            $res['cases'][$case] = ['title' => mb_strtoupper(mb_substr($title, 0, 1)) . mb_substr($title, 1), 'body' => '', 'link' => ''];
            continue;
        }
        if ($case === null) {
            continue;
        }
        if (preg_match('/^Vers[aã]o para e-mail:\s*(.+)$/u', $l, $m)) {
            $res['cases'][$case]['body'] = trim($m[1]);
        } elseif (preg_match('/^Frase de liga[cç][aã]o(?:\s*\([^)]*\))?:\s*(.+)$/u', $l, $m)) {
            $res['cases'][$case]['link'] = trim($m[1]);
            $case = null;
        } elseif (preg_match('/^(Ganchos|Cuidados)/u', $l)) {
            $case = null;
        }
    }
    foreach ($res['cases'] as $n => $c) {
        if ($c['body'] === '') {
            $res['errors'][] = 'O Caso ' . $n . ' está sem a "Versão para e-mail".';
            unset($res['cases'][$n]);
        }
    }
    if (!$res['templates'] && !$res['cases']) {
        $res['errors'][] = 'Nada foi reconhecido no texto colado.';
    }
    return $res;
}

/** Compara o que veio do script com o que está no CRM. */
function script_diff(array $parsed, ?PDO $pdo = null): array
{
    $pdo = $pdo ?: db();
    $out = [];
    $st = $pdo->prepare('SELECT id, name, subject, body FROM templates WHERE code = ? ORDER BY id LIMIT 1');
    foreach ($parsed['templates'] as $code => $t) {
        $st->execute([$code]);
        $cur = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        $out[] = ['kind' => 'template', 'key' => (string) $code, 'label' => 'Modelo ' . $code . '. ' . $t['name'], 'new' => $t, 'cur' => $cur,
            'changed' => !$cur || $cur['subject'] !== $t['subject'] || $cur['body'] !== $t['body']];
    }
    $st = $pdo->prepare('SELECT id, title, body, link FROM cases WHERE code = ? ORDER BY id LIMIT 1');
    foreach ($parsed['cases'] as $n => $c) {
        $st->execute([(string) $n]);
        $cur = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        $out[] = ['kind' => 'case', 'key' => (string) $n, 'label' => 'Caso ' . $n . ': ' . $c['title'], 'new' => $c, 'cur' => $cur,
            'changed' => !$cur || $cur['title'] !== $c['title'] || $cur['body'] !== $c['body'] || $cur['link'] !== $c['link']];
    }
    return $out;
}

/**
 * Grava no CRM os itens escolhidos (chaves "template:A", "case:1").
 * O texto anterior fica guardado em settings.script_backup (último por item).
 */
function script_apply(array $parsed, ?array $only = null, ?PDO $pdo = null): int
{
    $pdo = $pdo ?: db();
    $now = date('Y-m-d H:i:s');
    $bk = json_decode((string) ($pdo->query("SELECT v FROM settings WHERE k = 'script_backup'")->fetchColumn() ?: ''), true) ?: [];
    $n = 0;
    foreach (script_diff($parsed, $pdo) as $d) {
        $key = $d['kind'] . ':' . $d['key'];
        if (!$d['changed'] || ($only !== null && !in_array($key, $only, true))) {
            continue;
        }
        if ($d['cur']) {
            $bk[$key] = $d['cur'] + ['saved_at' => $now];
        }
        if ($d['kind'] === 'template') {
            if ($d['cur']) {
                $pdo->prepare('UPDATE templates SET subject = ?, body = ?, updated_at = ? WHERE id = ?')
                    ->execute([$d['new']['subject'], $d['new']['body'], $now, $d['cur']['id']]);
            } else {
                $pdo->prepare("INSERT INTO templates (channel, code, name, subject, body, set_status, reply_in_thread, sort, updated_at) VALUES ('email', ?, ?, ?, ?, NULL, 0, 99, ?)")
                    ->execute([$d['key'], $d['new']['name'], $d['new']['subject'], $d['new']['body'], $now]);
            }
        } else {
            if ($d['cur']) {
                $pdo->prepare('UPDATE cases SET title = ?, body = ?, link = ?, updated_at = ? WHERE id = ?')
                    ->execute([$d['new']['title'], $d['new']['body'], $d['new']['link'], $now, $d['cur']['id']]);
            } else {
                $pdo->prepare('INSERT INTO cases (code, title, body, link, keywords, priority, active, updated_at) VALUES (?, ?, ?, ?, ?, 90, 1, ?)')
                    ->execute([$d['key'], $d['new']['title'], $d['new']['body'], $d['new']['link'], '', $now]);
            }
        }
        $n++;
    }
    $pdo->prepare("INSERT INTO settings (k, v) VALUES ('script_backup', ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v")
        ->execute([json_encode($bk, JSON_UNESCAPED_UNICODE)]);
    return $n;
}

/** Desfaz a última atualização de um item, usando o texto guardado. */
function script_restore(string $key): bool
{
    $bk = setting_json('script_backup', []);
    if (empty($bk[$key])) {
        return false;
    }
    $b = $bk[$key];
    if (str_starts_with($key, 'template:')) {
        db()->prepare('UPDATE templates SET subject = ?, body = ?, updated_at = ? WHERE id = ?')->execute([$b['subject'], $b['body'], date('Y-m-d H:i:s'), $b['id']]);
    } else {
        db()->prepare('UPDATE cases SET title = ?, body = ?, link = ?, updated_at = ? WHERE id = ?')->execute([$b['title'], $b['body'], $b['link'], date('Y-m-d H:i:s'), $b['id']]);
    }
    unset($bk[$key]);
    set_setting('script_backup', json_encode($bk, JSON_UNESCAPED_UNICODE));
    return true;
}
