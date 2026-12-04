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
    $t = trim(trim((string) $c['body']) . ' ' . trim((string) $c['link']));
    // "[público do evento ou da empresa]" da frase de ligação: no e-mail, "vocês"
    return preg_replace('/\[p[úu]blico[^\]]*\]/iu', 'vocês', $t);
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

/** Aba + colunas do lead, sem e-mails, links, telefones e datas, normalizado para busca de palavras. */
function lead_profile_text(array $lead): string
{
    $parts = [$lead['tab']];
    foreach ($lead['fields'] as $h => $v) {
        $v = (string) $v;
        if ($v === '' || str_contains($v, '@') || preg_match('~https?://~', $v) || preg_match('/^[\d\s()+\/.-]+$/', $v)) {
            continue;
        }
        $parts[] = $v; // só o conteúdo: títulos como "LinkedIn RH/T&D" casavam com todo lead
    }
    return ' ' . norm(implode(' | ', $parts)) . ' ';
}

/**
 * Conta as palavras-chave encontradas no texto. Palavras curtas (RH, IA, CX) só valem
 * inteiras; as longas aceitam variações ("operaç" pega operação e operações).
 * Retorna [ocorrências, palavras encontradas como foram digitadas].
 */
function keyword_hits(string $text, array $keywords): array
{
    $n = 0;
    $hits = [];
    foreach ($keywords as $k => $raw) {
        $q = preg_quote((string) $k, '/');
        $re = mb_strlen((string) $k) <= 4 ? '/(?<![a-z0-9])' . $q . '(?![a-z0-9])/u' : '/(?<![a-z0-9])' . $q . '/u';
        $m = preg_match_all($re, $text);
        if ($m) {
            $n += $m;
            $hits[] = $raw;
        }
    }
    return [$n, $hits];
}

// ---------------------------------------------------------------------------
// Frases prontas (banco de frases por segmento)
// ---------------------------------------------------------------------------

function snippets_all(bool $onlyActive = false): array
{
    return db()->query('SELECT * FROM snippets' . ($onlyActive ? ' WHERE active = 1' : '') . ' ORDER BY priority, title')->fetchAll();
}

function snippet_get(int $id): ?array
{
    $st = db()->prepare('SELECT * FROM snippets WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/** Frase com mais palavras-chave no perfil do lead (ou null). Retorna [frase, palavras encontradas]. */
function pick_snippet(array $lead): array
{
    $text = lead_profile_text($lead);
    $best = null;
    $bestN = 0;
    $bestHits = [];
    foreach (snippets_all(true) as $s) {
        [$n, $hits] = keyword_hits($text, case_keywords($s));
        if ($n > $bestN || ($n === $bestN && $n > 0 && (int) $s['priority'] < (int) $best['priority'])) {
            [$best, $bestN, $bestHits] = [$s, $n, $hits];
        }
    }
    return [$best, $bestHits];
}

/** Texto da frase com as variáveis do lead ({{Empresa}}, colunas da planilha). */
function snippet_text(array $s, array $lead): string
{
    return trim(render_template((string) $s['body'], template_vars($lead)));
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
    $text = lead_profile_text($lead);
    $best = null;
    $bestHits = [];
    $bestN = 0;
    foreach (cases_all(true) as $c) {
        [$n, $hits] = keyword_hits($text, case_keywords($c));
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
    $caseLabel = '';
    $snippetId = null;
    $ev = null;

    // 1. Parágrafos que são só instrução entre colchetes
    $paras = preg_split("/\n[ \t]*\n/", $body);
    $out = [];
    foreach ($paras as $p) {
        $t = trim($p);
        $isInstruction = str_starts_with($t, '[') && str_ends_with($t, ']');
        $n = norm($t);
        // [Contexto do evento ou da empresa...]: frase pronta do segmento ou dica da planilha.
        // No modelo G, o mesmo colchete pede depois o caso real: os dois entram.
        $ctxCase = $isInstruction && str_starts_with($n, '[contexto') && str_contains($n, 'caso real');
        if ($isInstruction && (str_starts_with($n, '[duas ou tres frases') || str_starts_with($n, '[contexto'))) {
            [$snip, $snipHits] = pick_snippet($lead);
            $ev = lead_event_sentence($lead);
            if ($ev) {
                $out[] = $ev['text'];
                $notes[] = 'Evento citado: ' . $ev['event'] . ' (próxima edição)';
            } elseif ($snip) {
                $snippetId = (int) $snip['id'];
                $out[] = snippet_text($snip, $lead);
                $notes[] = 'Frase pronta: ' . $snip['title'] . ' (' . implode(', ', array_slice($snipHits, 0, 3)) . ')';
            } else {
                $hints = [];
                foreach ($lead['fields'] as $h => $v) {
                    if (trim((string) $v) !== '' && preg_match('/gatilho|historico|como abordar|evento|tema|observa|o que fazem|publico|sobre a empresa|assuntos|programas|clientes|curadoria|ultima edicao/', norm((string) $h))) {
                        $hints[] = trim((string) $v);
                    }
                }
                $out[] = '[Contexto do evento ou da empresa: escreva 1 ou 2 frases verdadeiras e específicas ou apague este parágrafo'
                    . ($hints ? '. Da planilha: ' . mb_strimwidth(implode('; ', $hints), 0, 500, '…') : '') . ']';
            }
            if (!$ctxCase) {
                continue;
            }
        }
        if ($isInstruction && str_contains($n, 'caso real') && !str_starts_with($n, '[opcional')) {
            [$case, $why] = pick_case($lead, $templateCode);
            if ($case) {
                $caseId = (int) $case['id'];
                $caseText = case_paragraph($case);
                $caseLabel = case_label($case);
                $out[] = $caseText;
                $notes[] = case_label($case) . ' (' . $why . ')';
                continue;
            }
        }
        if ($isInstruction && str_starts_with($n, '[cite o evento ou cliente')) {
            continue; // opcional na variação para agências
        }
        $out[] = $p;
    }
    $body = implode("\n\n", $out);
    if (!empty($ev)) {
        // convite sem pressão para a próxima edição, no lugar da frase da conversa
        $body = preg_replace('/Se fizer sentido, posso me apresentar[^.]*\./u', EVENT_INVITE, $body, 1);
    }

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
    return ['subject' => $subject, 'body' => $body, 'note' => implode(' · ', $notes), 'case_id' => $caseId, 'case_text' => $caseText,
        'case_label' => $caseLabel, 'snippet_id' => $snippetId];
}

/**
 * Informações do lead para consulta na hora de escrever: todas as colunas
 * preenchidas da planilha (inclusive as que forem criadas depois), na ordem
 * mais útil, sem os dados de contato que já aparecem no e-mail.
 */
function lead_context(array $lead): array
{
    $skip = '/^(e-?mail|celular|telefone|whatsapp|fonte|incluido em|encontrado em|data do envio|origem na lista|como obter o contato|buscar pessoa)/';
    $order = ['sobre a empresa', 'o que fazem', 'tipo', 'evento', 'inicio', 'fim', 'situacao da data', 'ultima edicao', 'local',
        'publico', 'assuntos', 'programas', 'clientes', 'curadoria', 'organizador', 'gatilho', 'situacao', 'como abordar',
        'como oferecer', 'observa', 'area', 'cargo', 'cidade', 'uf', 'linkedin'];
    $rank = function (string $h) use ($order): int {
        $n = norm($h);
        foreach ($order as $i => $p) {
            if (str_starts_with($n, $p)) {
                return $i;
            }
        }
        return 50; // colunas novas e desconhecidas: antes de cidade e LinkedIn
    };
    $out = [];
    foreach (['Contato' => $lead['contact'] ?? '', 'Status' => $lead['status'] ?? '', 'Última ação' => $lead['last_action'] ?? ''] as $k => $v) {
        if (trim((string) $v) !== '') {
            $out[$k] = trim((string) $v);
        }
    }
    $rest = [];
    $first = true;
    foreach ($lead['fields'] as $h => $v) {
        $v = trim((string) $v);
        if ($first) { $first = false; continue; } // 1ª coluna = nome, já está no título
        if ($v === '' || isset($out[$h]) || in_array($v, $out, true) || preg_match($skip, norm((string) $h))) {
            continue;
        }
        $rest[] = [$rank((string) $h), count($rest), (string) $h, $v];
    }
    usort($rest, fn($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
    foreach ($rest as $r) {
        $out[$r[2]] = $r[3];
    }
    return $out;
}

/** Texto com quebras de linha e links clicáveis (já escapado). */
function linkify_text(string $v): string
{
    $html = nl2br(e($v));
    return preg_replace_callback('~(?:https?://|\bwww\.)[^\s<]+~', function ($m) {
        $url = as_url(html_entity_decode(rtrim($m[0], '.,;)'), ENT_QUOTES, 'UTF-8'));
        $label = mb_strimwidth(preg_replace('~^https?://(www\.)?~', '', $url), 0, 48, '…');
        return '<a href="' . e($url) . '" target="_blank" rel="noopener">' . e($label) . '</a>';
    }, $html);
}

/**
 * Frase sobre o evento que o prospect realizou ou de que participou, ligada à
 * oportunidade de estar na próxima edição (regra do script). Usa as colunas
 * "Evento…", "Início", "Público do evento" e "Observações" da planilha.
 * Retorna null se não houver evento claro.
 */
const EVENT_INVITE = 'Se for possível e interessar a vocês, posso me apresentar em uma conversa breve, de 20 a 30 minutos, e mostrar o meu conteúdo. Se ele estiver alinhado ao que buscam, fico à disposição para a próxima edição.';

function lead_event_sentence(array $lead): ?array
{
    $f = [];
    foreach ($lead['fields'] as $h => $v) {
        $v = trim((string) $v);
        if ($v !== '') {
            $f[norm((string) $h)] = $v;
        }
    }
    $pick = function (string $re) use ($f): string {
        foreach ($f as $h => $v) {
            if (preg_match($re, $h)) {
                return $v;
            }
        }
        return '';
    };
    $bad = fn(string $s) => preg_match('/n[ãa]o (encontrad|informad|definid)|^-+$|^\?$/iu', $s);
    // Sem pressão: só mostra que o tema conversa com o público. O convite para a
    // próxima edição vai no último parágrafo (EVENT_INVITE), no lugar da frase da conversa.
    $close = ' Acredito que o tema da palestra conversa com o perfil ';

    // 1. Coluna do evento (aba Prospecção ou Eventos gratuitos)
    $raw = $pick('/^evento\b/');
    $name = '';
    if ($raw !== '' && !$bad($raw)) {
        $name = trim(preg_split('/\s*(?:[,;(\n]| - | – | em \d)/u', $raw)[0]);
        if (mb_strlen($name) < 3 || mb_strlen($name) > 80 || preg_match('/^\d+(?![ªº°\d])/u', $name)) {
            $name = '';
        }
    }
    if ($name !== '') {
        $first = norm(explode(' ', preg_replace('/^\d+[ªº°]\s*/u', '', $name))[0]);
        if (in_array($first, ['convencao', 'semana', 'feira', 'conferencia', 'jornada', 'mostra', 'reuniao', 'imersao'], true)) {
            $ref = 'a ' . $name;
        } elseif (in_array($first, ['encontro', 'congresso', 'forum', 'seminario', 'simposio', 'evento', 'workshop', 'summit', 'festival'], true)) {
            $ref = 'o ' . $name;
        } else {
            $ref = 'o evento ' . $name;
        }
        $when = $pick('/^inicio\b|^data\b/') ?: $raw;
        $future = false;
        if (preg_match('~(\d{1,2})/(\d{1,2})/(\d{4})~', $when, $m)) {
            $future = mktime(0, 0, 0, (int) $m[2], (int) $m[1], (int) $m[3]) >= strtotime('today');
        }
        $pub = trim(preg_split('/\s*(?:[;(\n]| - | – )/u', $pick('/publico/'))[0]);
        if ($pub !== '' && ($bad($pub) || mb_strlen($pub) > 90)) {
            $pub = '';
        }
        if ($pub !== '' && !preg_match('/^\p{Lu}{2}/u', $pub)) {
            $pub = mb_strtolower(mb_substr($pub, 0, 1)) . mb_substr($pub, 1);
        }
        $pub = rtrim($pub, '. ');
        $s = 'Vi que vocês ' . ($future ? 'vão realizar ' : 'realizaram ') . $ref
            . ($pub !== '' ? ', que ' . ($future ? 'vai reunir ' : 'reuniu ') . $pub : '') . '.'
            . $close . ($pub !== '' ? 'desse público e pode acrescentar ao conteúdo das próximas edições.' : 'do público de vocês e pode acrescentar ao conteúdo das próximas edições.');
        $hook = 'Vi que vocês ' . ($future ? 'vão realizar ' : 'realizaram ') . $ref . '.';
        return ['text' => $s, 'event' => $name, 'hook' => $hook];
    }

    // 2. Observações do tipo "Promove o encontro Gente & Gestão"
    $obs = $pick('/^observa|gatilho|historico/');
    if ($obs !== '' && preg_match('/\b(promove|realiza|organiza)\s+(o|a|os|as)\s+([^.;\n(]{3,70})/iu', $obs, $m)) {
        $verb = ['promove' => 'promovem', 'realiza' => 'realizam', 'organiza' => 'organizam'][mb_strtolower($m[1])];
        $ev = trim($m[3]);
        $hook = 'Vi que vocês ' . $verb . ' ' . mb_strtolower($m[2]) . ' ' . $ev . '.';
        return ['text' => $hook . $close . 'do público de vocês e pode acrescentar ao conteúdo das próximas edições.', 'event' => $ev, 'hook' => $hook];
    }
    return null;
}

// ---------------------------------------------------------------------------
// LinkedIn das pessoas indicadas na planilha
// ---------------------------------------------------------------------------

/** Nome da organização para a busca: sem parênteses nem siglas de estado no fim ("Sicredi Norte SC" vira "Sicredi Norte"). */
function linkedin_org(array $lead): string
{
    $org = short_org_name((string) ($lead['fields']['Entidade'] ?? '') ?: (string) $lead['title']);
    $org = preg_replace('/\s+(?:[A-Z]{2}(?:\/[A-Z]{2})*)$/u', '', $org);
    return trim(preg_replace('/\s*\/.*$/u', '', $org));
}

/** Parece nome de pessoa: 2 a 6 palavras com inicial maiúscula, sem palavras de área. */
function looks_like_person(string $s): bool
{
    $s = trim($s);
    if ($s === '' || preg_match('/\d|@|https?:/', $s)) {
        return false;
    }
    $n = ' ' . norm($s) . ' ';
    foreach (['rh', 'eventos', 'pessoas', 'gestao', 'seguranca', 'comunicacao', 'marketing', 'equipe', 'cultura', 'diretoria', 'trabalho', 'nao encontrado', 'curadoria', 'intermediario', 'via '] as $w) {
        if (str_contains($n, ' ' . $w . ' ') || str_contains($n, ' ' . $w)) {
            return false;
        }
    }
    $words = preg_split('/\s+/u', $s);
    $caps = 0;
    foreach ($words as $w) {
        if (preg_match('/^\p{Lu}/u', $w)) {
            $caps++;
        } elseif (!in_array(mb_strtolower($w), ['de', 'da', 'do', 'dos', 'das', 'e'], true)) {
            return false;
        }
    }
    return $caps >= 2 && count($words) <= 6;
}

/**
 * Pessoas indicadas no lead, com link para o LinkedIn. Quando a planilha não
 * traz o perfil, o link é uma busca por nome + organização, para o homônimo
 * certo aparecer primeiro. Perfis da planilha cujo endereço não tem o nome da
 * pessoa ficam marcados para conferir.
 */
function lead_linkedin_people(array $lead): array
{
    $org = linkedin_org($lead);
    $search = fn(string $q) => 'https://www.linkedin.com/search/results/people/?keywords=' . rawurlencode($q);
    $out = [];
    $seen = [];
    $add = function (string $name, string $role, ?string $url = null) use (&$out, &$seen, $org, $search) {
        $name = trim($name, " \t-–,;.");
        $key = norm($name);
        if ($key === '' || isset($seen[$key])) {
            return;
        }
        $seen[$key] = true;
        $person = looks_like_person($name);
        $check = false;
        if ($url !== null && preg_match('~linkedin\.com/in/([^/?#]+)~i', $url, $m)) {
            $slug = norm(str_replace(['-', '_'], ' ', rawurldecode($m[1])));
            $hit = false;
            foreach (preg_split('/\s+/', norm($name)) as $t) {
                if (mb_strlen($t) >= 3 && str_contains(str_replace(' ', '', $slug), $t)) {
                    $hit = true;
                }
            }
            $check = !$hit;
        } else {
            $url = $search($person ? $name . ' ' . $org : trim($name . (stripos($name, $org) === false ? ' ' . $org : '')));
        }
        $out[] = ['name' => $name, 'role' => trim($role), 'url' => $url, 'profile' => str_contains($url, '/in/'), 'person' => $person, 'check' => $check];
    };

    $f = $lead['fields'];
    // 1. Colunas de LinkedIn ("Nome, cargo" por linha, ou link direto)
    foreach ($f as $h => $v) {
        if (!str_contains(norm((string) $h), 'linkedin') || trim((string) $v) === '') {
            continue;
        }
        foreach (preg_split('/\n|;/', (string) $v) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (preg_match('~https?://\S*linkedin\.com/in/\S+~i', $line, $m)) {
                $name = trim(str_replace($m[0], '', $line), " ,-–:");
                if ($name === '') { // só o link: a pessoa é a primeira do Contato (ou da coluna Organizador)
                    $who = (string) ($f['Nome'] ?? '') ?: (string) $lead['contact'];
                    foreach ($f as $hh => $vv) {
                        if ($who === '' && preg_match('/organiza|pessoas/', norm((string) $hh))) {
                            $who = (string) $vv;
                        }
                    }
                    $name = trim(preg_split('/[;(\/]/u', $who)[0]);
                }
                $add($name, '', $m[0]);
            } elseif (!preg_match('~https?://~', $line)) {
                [$name, $role] = array_pad(preg_split('/\s*,\s*/', $line, 2), 2, '');
                $add($name, $role);
            }
        }
    }
    // 2. Aba de contatos de eventos: Nome + Cargo
    if (!empty($f['Nome']) && looks_like_person((string) $f['Nome'])) {
        $add((string) $f['Nome'], (string) ($f['Cargo / papel'] ?? ''));
    }
    // 3. Sem coluna de LinkedIn: pessoas do campo Contato ("Nome (cargo); Nome")
    if (!$out) {
        foreach (preg_split('/\s*(?:;|\/|\be\b(?=\s+\p{Lu}))\s*/u', (string) $lead['contact']) as $part) {
            if (preg_match('/^([^()]+?)\s*(?:\(([^)]*)\))?$/u', trim($part), $m) && looks_like_person($m[1])) {
                $add($m[1], $m[2] ?? '');
            }
        }
    }
    return $out;
}


// ---------------------------------------------------------------------------
// Site e Instagram da organização
// ---------------------------------------------------------------------------

const FREE_MAIL = ['gmail.com', 'hotmail.com', 'outlook.com', 'yahoo.com', 'yahoo.com.br', 'uol.com.br', 'bol.com.br', 'terra.com.br',
    'icloud.com', 'live.com', 'msn.com', 'ig.com.br', 'globo.com', 'sicredi.com.br', 'sicoob.com.br'];

/** Endereço clicável a partir de "www.x.com.br", "x.com.br" ou "https://…". */
function as_url(string $v): string
{
    $v = trim($v, " \t\n.,;");
    return preg_match('~^https?://~i', $v) ? $v : 'https://' . $v;
}

/**
 * Site e Instagram do lead. Ordem: colunas "Site" e "Instagram" da planilha;
 * para o site, um link de página inicial em outra coluna ou o domínio do
 * e-mail (fora os gratuitos e os nacionais, como sicredi.com.br). Sem isso,
 * fica um link de busca no Google, marcado como busca.
 */
function lead_org_links(array $lead): array
{
    $org = short_org_name((string) ($lead['fields']['Entidade'] ?? '') ?: (string) $lead['title']);
    $site = null;
    $insta = null;
    foreach ($lead['fields'] as $h => $v) {
        $h = norm((string) $h);
        $v = trim((string) $v);
        if ($v === '' || preg_match('/n[ãa]o (encontrad|publicad)/iu', $v)) {
            continue;
        }
        if (!$insta && str_contains($h, 'instagram')) {
            if (preg_match('~instagram\.com/([A-Za-z0-9._]+)~i', $v, $m) || preg_match('/@([A-Za-z0-9._]{2,30})/', $v, $m) || preg_match('/^([A-Za-z0-9._]{2,30})$/', $v, $m)) {
                $insta = ['url' => 'https://www.instagram.com/' . $m[1] . '/', 'label' => '@' . $m[1], 'search' => false];
            }
        }
        if (!$site && preg_match('/^(site|website|pagina)/', $h) && preg_match('~(https?://)?(www\.)?[a-z0-9.-]+\.[a-z]{2,}(/\S*)?~i', $v, $m)) {
            $site = ['url' => as_url($m[0]), 'label' => preg_replace('~^https?://(www\.)?~', '', rtrim($m[0], '/')), 'search' => false];
        }
    }
    if (!$site) { // página inicial citada em outra coluna (Fonte, Como abordar…)
        foreach ($lead['fields'] as $h => $v) {
            if (preg_match_all('~(?:https?://)?(?:www\.)[a-z0-9-]+(?:\.[a-z0-9-]+)+/?(?=[\s,;)]|$)|https?://[a-z0-9-]+(?:\.[a-z0-9-]+)+/?(?=[\s,;)]|$)~i', (string) $v, $mm)) {
                foreach ($mm[0] as $u) {
                    if (!preg_match('~linkedin|instagram|facebook|youtube|google|wa\.me~i', $u)) {
                        $site = ['url' => as_url($u), 'label' => preg_replace('~^https?://(www\.)?~', '', rtrim($u, '/')), 'search' => false];
                        break 2;
                    }
                }
            }
        }
    }
    if (!$site) { // domínio do e-mail da organização
        foreach ((array) ($lead['emails'] ?? []) as $em) {
            $dom = strtolower(substr(strrchr((string) $em, '@') ?: '', 1));
            if ($dom !== '' && !in_array($dom, FREE_MAIL, true)) {
                $site = ['url' => 'https://' . $dom, 'label' => $dom, 'search' => false];
                break;
            }
        }
    }
    $g = fn(string $q) => 'https://www.google.com/search?q=' . rawurlencode($q);
    $site = $site ?: ['url' => $g($org . ' site oficial'), 'label' => 'procurar no Google', 'search' => true];
    $insta = $insta ?: ['url' => $g($org . ' instagram'), 'label' => 'procurar no Google', 'search' => true];
    return ['org' => $org, 'site' => $site, 'instagram' => $insta];
}

/**
 * Nota do convite de conexão no LinkedIn. O texto vem de Modelos > Convite no
 * LinkedIn ({{Nome}} = primeiro nome, {{Gancho}} = frase sobre o evento ou a
 * organização, {{Empresa}}). O LinkedIn aceita até 200 caracteres na conta
 * gratuita; se passar, a nota sai sem o gancho.
 */
const LINKEDIN_NOTE_LIMIT = 200;
const LINKEDIN_NOTE_DEFAULT = 'Olá, {{Nome}}, tudo bem? {{Gancho}} Será um prazer me conectar com você.';

function linkedin_note(array $lead, string $person): string
{
    $tpl = (string) setting('linkedin_note', '') ?: LINKEDIN_NOTE_DEFAULT;
    $first = explode(' ', trim($person))[0] ?? '';
    $org = short_org_name((string) ($lead['fields']['Entidade'] ?? '') ?: (string) $lead['title']);
    $ev = lead_event_sentence($lead);
    $hook = $ev['hook'] ?? ($org !== '' ? 'Encontrei o seu perfil ao pesquisar sobre ' . $org . '.' : '');
    $fill = function (string $hook) use ($tpl, $first, $org): string {
        $t = strtr($tpl, ['{{Nome}}' => $first, '{{Gancho}}' => $hook, '{{Empresa}}' => $org]);
        return trim(preg_replace('/ {2,}/', ' ', $t));
    };
    $note = $fill($hook);
    if (mb_strlen($note) > LINKEDIN_NOTE_LIMIT && $hook !== '') {
        $short = $fill('');
        $note = mb_strlen($short) <= LINKEDIN_NOTE_LIMIT ? $short : $note;
    }
    return $note;
}

/** Bloco "Organização" (site, Instagram, dados) e "Pessoas no LinkedIn" para o card do lead e a tela do e-mail. */
function lead_org_html(array $lead, bool $compact = false): string
{
    $o = lead_org_links($lead);
    $f = $lead['fields'];
    $about = [];
    foreach ($f as $h => $v) {
        $v = trim((string) $v);
        if ($v !== '' && preg_match('/^(sobre a empresa|o que fazem|tipo|clientes atendidos|programas e temas)/', norm((string) $h)) && !preg_match('/n[ãa]o encontrad/iu', $v)) {
            $about[] = '<dt>' . e((string) $h) . '</dt><dd>' . linkify_text($v) . '</dd>';
        }
    }
    $place = trim(implode(' / ', array_filter([trim((string) ($f['Cidade'] ?? '')), trim((string) ($f['UF'] ?? ''))])));
    $link = fn(array $l, string $icon) => '<a href="' . e($l['url']) . '" target="_blank" rel="noopener"' . ($l['search'] ? ' class="muted"' : '') . '>' . $icon . ' ' . e($l['label']) . ' ↗</a>';
    $h = '<div class="org-box">';
    if (!$compact) {
        $h .= '<h3>' . e($o['org']) . '</h3>';
    }
    $h .= '<p class="org-links">' . $link($o['site'], '🌐 Site:') . '<br>' . $link($o['instagram'], '📷 Instagram:') . '</p>';
    if (!$compact) {
        if ($place !== '' && !preg_match('/n[ãa]o encontrad/iu', $place)) {
            $about[] = '<dt>Cidade</dt><dd>' . e($place) . '</dd>';
        }
        if ($about) {
            $h .= '<dl class="org-about">' . implode('', $about) . '</dl>';
        }
    }
    $people = lead_linkedin_people($lead);
    if ($people) {
        $h .= '<p class="small muted org-sub">Pessoas no LinkedIn</p><ul class="li-people">';
        foreach ($people as $p) {
            $h .= '<li><a href="' . e($p['url']) . '" target="_blank" rel="noopener">' . e($p['name']) . ' ↗</a>'
                . ($p['role'] !== '' ? ' <span class="muted small">· ' . e($p['role']) . '</span>' : '')
                . ($p['check'] ? ' <span class="warn-text small">⚠ o endereço do perfil não tem esse nome: confira</span>' : '')
                . (!$p['profile'] ? ' <span class="muted small">(busca por nome e ' . ($p['person'] ? 'organização' : 'área') . ')</span>' : '')
                . ($p['person'] ? ' <button type="button" class="btn btn-sm" data-li-invite data-url="' . e($p['url']) . '" data-name="' . e($p['name']) . '" data-note="' . e(linkedin_note($lead, $p['name'])) . '"'
                    . ' data-tab="' . e((string) $lead['tab']) . '" data-row="' . (int) $lead['row'] . '" data-key="' . e((string) $lead['key']) . '">🤝 Convidar</button>' : '')
                . '</li>';
        }
        $h .= '</ul>';
    }
    return $h . '</div>';
}
