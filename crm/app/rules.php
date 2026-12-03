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
 * Os casos ficam em seed/casos.json (fora do Git).
 */

function script_cases(): array
{
    static $cases = null;
    if ($cases === null) {
        $f = CRM_ROOT . '/seed/casos.json';
        $cases = is_file($f) ? (json_decode((string) file_get_contents($f), true) ?: []) : [];
    }
    return $cases;
}

/**
 * Escolhe o caso pelo mapa da seção 9. Retorna [número do caso, perfil identificado].
 */
function pick_case(array $lead, string $templateCode): array
{
    if (preg_match('/AG/i', $templateCode)) {
        return ['1', 'agências e produtoras de palestrantes'];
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
    $profiles = [
        // [caso, rótulo, padrão] — na ordem de desempate
        ['1', 'agências e produtoras de palestrantes', '/agencia|produtora|palestrantes\b/'],
        ['4', 'associações comerciais e entidades (CDL, Sebrae)', '/\bcdl\b|sebrae|associacao comercial|\bacic?\b|camara de dirigentes|fecomercio|federacao do comercio/'],
        ['5', 'RH, T&D, cultura e engajamento', '/\brh\b|t ?& ?d|treinamento|recursos humanos|gente e gestao|gestao de pessoas|cultura organizacional|engajamento|endomarketing|\bdho\b|desenvolvimento humano/'],
        ['4', 'experiência do cliente, varejo, serviços, marketing, tecnologia', '/experiencia do cliente|\bcx\b|atendimento|varejo|servicos|marketing|tecnologia|\bia\b|inteligencia artificial|inovacao|supermercad|loja/'],
        ['2', 'indústria, operações, qualidade e logística', '/industria|operac|qualidade|manutencao|logistica|\bfiep\b|fabrica|producao|manufatura|\bsenai\b|metalurg/'],
        ['3', 'segurança, saúde, aviação e times interdependentes', '/seguranca|saude|hospital|aviacao|aeronaut|\bsipat\b|regulad/'],
        ['7', 'integração entre áreas e fusões', '/integracao|fusao|fusoes|aquisic/'],
        ['1', 'liderança e gestores', '/lideranca|lideres|gestores|convencao|executiv/'],
    ];
    $best = null;
    $bestN = 0;
    foreach ($profiles as $p) {
        $n = preg_match_all($p[2], $text);
        if ($n > $bestN) {
            $best = $p;
            $bestN = $n;
        }
    }
    return $best ? [$best[0], $best[1]] : ['1', 'perfil misto ou desconhecido'];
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
    $cases = script_cases();

    // 1. Parágrafos que são só instrução entre colchetes
    $paras = preg_split("/\n[ \t]*\n/", $body);
    $out = [];
    foreach ($paras as $p) {
        $t = trim($p);
        $isInstruction = str_starts_with($t, '[') && str_ends_with($t, ']');
        $n = norm($t);
        if ($isInstruction && str_contains($n, 'caso real') && !str_starts_with($n, '[opcional')) {
            [$num, $profile] = pick_case($lead, $templateCode);
            if (isset($cases[$num])) {
                $out[] = $cases[$num]['texto'] . ' ' . $cases[$num]['ligacao'];
                $notes[] = 'Caso ' . $num . ' escolhido pelo perfil: ' . $profile;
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
    return ['subject' => $subject, 'body' => $body, 'note' => implode(' · ', $notes)];
}
