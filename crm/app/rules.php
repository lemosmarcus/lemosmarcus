<?php
declare(strict_types=1);

/**
 * Preenchimento por regras fixas, sem IA (instantâneo e sem depender do Gemini):
 *  - escolhe o caso real da seção 9 pelo perfil do lead (mapa do script) e insere
 *    o texto do caso e a frase de ligação, exatamente como no script;
 *  - tira os colchetes opcionais ("se souber", "se houver", "opcional");
 *  - preenche [mês] e [data] quando a data está na planilha ou no histórico;
 *  - o que só o Marcus sabe (frases sobre a pessoa, valor, indicador) continua
 *    entre colchetes, com a dica do que a planilha diz sobre o lead.
 * Os casos ficam no banco do CRM (tela Casos).
 */

/** Casos da seção 9 cadastrados no CRM (tela Casos). */
function cases_all(bool $onlyActive = false): array
{
    $sql = 'SELECT * FROM cases' . ($onlyActive ? ' WHERE active = 1' : '')
        . " ORDER BY CASE WHEN code GLOB '[0-9]*' THEN CAST(code AS INTEGER) ELSE 1000 END, code, title";
    return db()->query($sql)->fetchAll();
}

function case_get(int $id): ?array
{
    $st = db()->prepare('SELECT * FROM cases WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

function case_label(array $c): string
{
    return ($c['code'] !== null && $c['code'] !== '' ? 'Caso ' . $c['code'] . ': ' : '') . $c['title'];
}

/** Parágrafo que entra no e-mail: texto do caso + frase de ligação. */
function case_paragraph(array $c): string
{
    return trim(trim((string) $c['body']) . ' ' . trim((string) $c['link']));
}

function case_keywords(array $c): array
{
    $out = [];
    foreach (preg_split('/[,;\n]+/', (string) $c['keywords']) as $raw) {
        $raw = trim($raw);
        if ($raw !== '') {
            $out[norm($raw)] = $raw;
        }
    }
    return $out; // normalizada => como foi digitada
}

/** Caso padrão (perfil misto ou desconhecido, e agências). */
function case_default(): ?array
{
    $id = (int) setting('case_default', 0);
    $c = $id ? case_get($id) : null;
    if ($c && (int) $c['active'] === 1) {
        return $c;
    }
    return cases_all(true)[0] ?? null;
}

/**
 * Escolhe o caso pelas palavras-chave de cada caso, comparadas com a aba e as
 * colunas do lead. Empate: menor prioridade. Sem palavra encontrada: caso padrão.
 * Retorna [caso, motivo] ou [null, ''] se não houver casos.
 */
function pick_case(array $lead, string $templateCode): array
{
    $default = case_default();
    if (preg_match('/AG/i', $templateCode)) {
        return [$default, 'caso padrão para agências'];
    }
    $parts = [$lead['tab']];
    foreach ($lead['fields'] as $h => $v) {
        $v = (string) $v;
        if ($v === '' || str_contains($v, '@') || preg_match('~https?://~', $v) || preg_match('/^[\d\s()+\/.-]+$/', $v)) {
            continue; // e-mails, links, telefones e datas não dizem nada do perfil
        }
        $parts[] = $h . ': ' . $v;
    }
    $text = ' ' . norm(implode(' | ', $parts)) . ' ';
    $best = null;
    $bestHits = [];
    $bestN = 0;
    foreach (cases_all(true) as $c) {
        $n = 0;
        $hits = [];
        foreach (case_keywords($c) as $k => $raw) {
            $q = preg_quote($k, '/');
            // palavras curtas (RH, IA, CX) só valem inteiras; as longas aceitam variações (operaç-ões)
            $re = mb_strlen($k) <= 4 ? '/(?<![a-z0-9])' . $q . '(?![a-z0-9])/u' : '/(?<![a-z0-9])' . $q . '/u';
            $m = preg_match_all($re, $text);
            if ($m) {
                $n += $m;
                $hits[] = $raw;
            }
        }
        if ($n > $bestN || ($n === $bestN && $n > 0 && (int) $c['priority'] < (int) $best['priority'])) {
            [$best, $bestN, $bestHits] = [$c, $n, $hits];
        }
    }
    if ($best) {
        return [$best, 'palavras encontradas: ' . implode(', ', array_slice($bestHits, 0, 4))];
    }
    return [$default, 'caso padrão (nenhuma palavra-chave encontrada)'];
}

const PT_MONTHS = ['', 'janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];

/** Última data dd/mm/aaaa encontrada nos campos indicados (ou no histórico do CRM). */
function lead_last_date(array $lead, string $pattern = ''): ?int
{
    $sources = [$lead['last_action'] ?? ''];
    foreach ($lead['fields'] as $h => $v) {
        if (preg_match('/data|envio|ultima|contato/i', norm((string) $h))) {
            $sources[] = (string) $v;
        }
    }
    $best = null;
    foreach ($sources as $s) {
        if ($pattern !== '' && !preg_match($pattern, norm($s))) {
            continue;
        }
        if (preg_match_all('~(\d{1,2})/(\d{1,2})/(\d{4})~', $s, $m, PREG_SET_ORDER)) {
            foreach ($m as $d) {
                if (checkdate((int) $d[2], (int) $d[1], (int) $d[3])) {
                    $ts = mktime(12, 0, 0, (int) $d[2], (int) $d[1], (int) $d[3]);
                    $best = max($best ?? 0, $ts);
                }
            }
        }
    }
    return $best;
}

/**
 * Aplica as regras ao assunto e ao corpo já renderizados.
 * Retorna ['subject' => ..., 'body' => ..., 'note' => texto curto para a tela].
 */
function rules_fill(array $lead, string $templateCode, string $subject, string $body): array
{
    $notes = [];
    $caseId = null;
    $caseText = '';

    // 1. Parágrafos que são só instrução entre colchetes
    $paras = preg_split("/\n[ \t]*\n/", $body);
    $out = [];
    foreach ($paras as $p) {
        $t = trim($p);
        $isInstruction = str_starts_with($t, '[') && str_ends_with($t, ']');
        $n = norm($t);
        if ($isInstruction && str_contains($n, 'caso real') && !str_starts_with($n, '[opcional')) {
            [$case, $why] = pick_case($lead, $templateCode);
            if ($case) {
                $caseId = (int) $case['id'];
                $caseText = case_paragraph($case);
                $out[] = $caseText;
                $notes[] = case_label($case) . ' (' . $why . ')';
                continue;
            }
        }
        if ($isInstruction && str_starts_with($n, '[duas ou tres frases')) {
            $hints = [];
            foreach ($lead['fields'] as $h => $v) {
                if (trim((string) $v) !== '' && preg_match('/gatilho|historico|como abordar|evento|tema|observa|o que fazem|publico/', norm((string) $h))) {
                    $hints[] = trim((string) $v);
                }
            }
            $out[] = '[Escreva 2 ou 3 frases específicas sobre a pessoa ou o evento'
                . ($hints ? '. Da planilha: ' . mb_strimwidth(implode('; ', $hints), 0, 400, '…') : '') . ']';
            continue;
        }
        if ($isInstruction && str_starts_with($n, '[cite o evento ou cliente')) {
            continue; // opcional na variação para agências
        }
        $out[] = $p;
    }
    $body = implode("\n\n", $out);

    // 2. Trechos opcionais dentro do texto
    $body = preg_replace('/[ \t]*\[(?:Se souber|Novidade, se houver|Opcional)[^\]]*\]/u', '', $body);

    // 3. [mês] da conversa anterior e [data] do envio da proposta
    if (str_contains($subject . $body, '[mês]') && ($ts = lead_last_date($lead))) {
        $month = PT_MONTHS[(int) date('n', $ts)] . ((int) date('Y', $ts) !== (int) date('Y') ? ' de ' . date('Y', $ts) : '');
        $subject = str_replace('[mês]', $month, $subject);
        $body = str_replace('[mês]', $month, $body);
    }
    if (str_contains($body, '[data]') && ($ts = lead_last_date($lead, '/proposta/'))) {
        $body = str_replace('[data]', date('d/m', $ts), $body);
    }

    $body = preg_replace("/\n{3,}/", "\n\n", $body);
    return ['subject' => $subject, 'body' => $body, 'note' => implode(' · ', $notes), 'case_id' => $caseId, 'case_text' => $caseText];
}
