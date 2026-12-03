<?php
declare(strict_types=1);

/**
 * Preenchimento dos [colchetes] dos modelos de e-mail com o Gemini (Google AI
 * Studio, camada gratuita). O CRM envia o prompt do script de tom de voz
 * (seção 6), o modelo escolhido e os dados do lead na planilha; o Gemini
 * devolve o assunto e o corpo com os colchetes preenchidos.
 */

const GEMINI_API = 'https://generativelanguage.googleapis.com/v1beta/';

class AiError extends RuntimeException
{
}

function ai_configured(): bool
{
    return google_mock() || (string) secret_setting('gemini_api_key') !== '';
}

function ai_autofill(): bool
{
    return setting('ai_autofill', '1') === '1';
}

/** Prompt do script (seção 6). Editável em Configurações; o padrão vem de seed/ia_prompt.txt. */
function ai_prompt(): string
{
    $p = (string) setting('ai_prompt', '');
    if (trim($p) !== '') {
        return $p;
    }
    $file = CRM_ROOT . '/seed/ia_prompt.txt';
    if (is_file($file)) {
        return (string) file_get_contents($file);
    }
    return 'Você escreve e-mails de prospecção de palestra em nome de ' . setting('sender_name', '')
        . ', em português do Brasil, em primeira pessoa, com tom cordial, sem jargão comercial e sem pressão.';
}

function gemini_request(string $method, string $path, ?array $body = null): array
{
    $key = (string) secret_setting('gemini_api_key');
    if ($key === '') {
        throw new AiError('Cadastre a chave do Gemini em Configurações.');
    }
    try {
        [$status, $resp] = http_request($method, GEMINI_API . $path,
            ['Content-Type: application/json', 'x-goog-api-key: ' . $key],
            $body === null ? null : json_encode($body, JSON_UNESCAPED_UNICODE));
    } catch (GoogleError $e) {
        throw new AiError('Não foi possível falar com o Gemini: ' . $e->getMessage());
    }
    $data = json_decode($resp, true) ?: [];
    if ($status >= 400) {
        $msg = (string) ($data['error']['message'] ?? $resp);
        throw new AiError(match (true) {
            $status === 429 => 'Limite gratuito do Gemini atingido no momento. Aguarde um minuto e tente de novo.',
            $status === 400 && str_contains($msg, 'API key') => 'A chave do Gemini é inválida. Confira em Configurações.',
            $status === 403 => 'A chave do Gemini não tem permissão (' . $msg . ').',
            default => 'Gemini respondeu erro ' . $status . ': ' . $msg,
        }, $status);
    }
    return $data;
}

/** Escolhe o modelo "flash" estável mais novo disponível para a chave (o nome muda com o tempo). */
function gemini_pick_model(): string
{
    $data = gemini_request('GET', 'models?pageSize=200');
    $best = null;
    $bestScore = -1.0;
    foreach ($data['models'] ?? [] as $m) {
        $name = (string) ($m['name'] ?? '');
        if (!in_array('generateContent', $m['supportedGenerationMethods'] ?? [], true)) {
            continue;
        }
        if (!str_contains($name, 'gemini') || !str_contains($name, 'flash')
            || preg_match('/lite|image|tts|live|audio|thinking|exp|embedding|8b|latest/i', $name)) {
            continue;
        }
        preg_match('/gemini-(\d+(?:\.\d+)?)/', $name, $v);
        $score = (float) ($v[1] ?? 0) * 10 + (str_contains($name, 'preview') ? 0 : 5);
        if ($score > $bestScore) {
            $bestScore = $score;
            $best = $name;
        }
    }
    if (!$best) {
        throw new AiError('Nenhum modelo Gemini Flash disponível para esta chave.');
    }
    return $best;
}

function gemini_model(): string
{
    $m = (string) setting('gemini_model', '');
    if ($m === '') {
        $m = gemini_pick_model();
        set_setting('gemini_model', $m);
    }
    return $m;
}

/** Testa a chave e grava o modelo escolhido. Retorna o nome do modelo. */
function gemini_setup(): string
{
    set_setting('gemini_model', '');
    return gemini_model();
}

function gemini_generate(string $system, string $user): string
{
    $payload = [
        'systemInstruction' => ['parts' => [['text' => $system]]],
        'contents' => [['role' => 'user', 'parts' => [['text' => $user]]]],
        'generationConfig' => ['temperature' => 0.5, 'responseMimeType' => 'application/json'],
    ];
    try {
        $data = gemini_request('POST', gemini_model() . ':generateContent', $payload);
    } catch (AiError $e) {
        if ($e->getCode() !== 404) {
            throw $e;
        }
        set_setting('gemini_model', ''); // o modelo saiu de linha: escolhe outro e tenta de novo
        $data = gemini_request('POST', gemini_model() . ':generateContent', $payload);
    }
    $text = '';
    foreach ($data['candidates'][0]['content']['parts'] ?? [] as $part) {
        if (empty($part['thought'])) {
            $text .= (string) ($part['text'] ?? '');
        }
    }
    if (trim($text) === '') {
        $reason = (string) ($data['candidates'][0]['finishReason'] ?? $data['promptFeedback']['blockReason'] ?? 'resposta vazia');
        throw new AiError('O Gemini não devolveu texto (' . $reason . '). Tente de novo.');
    }
    return $text;
}

/**
 * Preenche os [colchetes] de um e-mail. Retorna ['subject' => ..., 'body' => ...].
 */
function ai_fill_email(array $lead, string $templateCode, string $subject, string $body): array
{
    $data = [];
    foreach ($lead['fields'] as $k => $v) {
        if (trim((string) $v) !== '') {
            $data[] = '- ' . $k . ': ' . trim((string) $v);
        }
    }
    $history = [];
    foreach (array_slice(lead_activity($lead['tab'], $lead['key']), 0, 8) as $a) {
        $history[] = '- ' . date('d/m/Y', strtotime($a['created_at'])) . ': ' . $a['summary'];
    }
    if ($last = last_email_sent($lead['tab'], $lead['key'])) {
        $history[] = '- Assunto do último e-mail enviado pelo CRM: ' . ($last['subject'] ?? '');
    }

    $user = "Hoje é " . date('d/m/Y') . ".\n\n"
        . "TAREFA\nComplete o e-mail abaixo, que segue o modelo " . ($templateCode ?: '(sem código)') . " do script. "
        . "Substitua cada trecho entre [colchetes] pelo texto final, seguindo a instrução que está dentro dele e as regras do script, "
        . "com base nos dados do lead. Quando o colchete pedir um caso real, escolha um único caso pelo mapa, conforme o perfil do evento e do cliente, "
        . "copie a versão para e-mail do caso sem alterar nenhum detalhe e escreva a frase que liga o caso à realidade da empresa. "
        . "Quando pedir frases específicas sobre a pessoa ou o evento, use só fatos que estejam nos dados abaixo, sem inventar.\n\n"
        . "REGRAS DESTA TAREFA (valem mais que as instruções gerais)\n"
        . "1. Mantenha todo o texto que está fora dos colchetes exatamente como está, incluindo a saudação, os parágrafos fixos e a assinatura. "
        . "Só ajuste uma palavra fora dos colchetes se for indispensável para a concordância.\n"
        . "2. Não acrescente parágrafos, não pergunte nada e não explique nada.\n"
        . "3. Se um colchete pede uma informação que não está nos dados (por exemplo valor, data da proposta, nome de quem indicou, mês da conversa anterior), "
        . "deixe esse colchete exatamente como está, para o Marcus completar.\n"
        . "4. Colchetes marcados como opcionais ou \"se souber\" / \"se houver\": preencha se os dados permitirem; se não, remova o colchete inteiro sem deixar espaço sobrando.\n"
        . "5. O texto final, sem a assinatura, deve ficar entre 120 e 250 palavras quando o modelo for de primeiro contato, retomada ou indicação.\n\n"
        . "DADOS DO LEAD (aba \"" . $lead['tab'] . "\" da planilha)\n" . implode("\n", $data) . "\n\n"
        . ($history ? "HISTÓRICO NO CRM\n" . implode("\n", $history) . "\n\n" : '')
        . "E-MAIL A COMPLETAR\nAssunto: " . $subject . "\n\nCorpo:\n" . $body . "\n\n"
        . "SAÍDA\nResponda apenas com um JSON no formato {\"subject\": \"...\", \"body\": \"...\"}, com o corpo completo, incluindo a assinatura, e quebras de linha como \\n.";

    if (google_mock()) {
        $fill = fn(string $s) => preg_replace('/\[[^\]\n]{1,1500}\]/u', 'Texto escrito pela IA para ' . $lead['title'] . '.', $s);
        return ['subject' => $fill($subject), 'body' => $fill($body)];
    }

    $raw = gemini_generate(ai_prompt(), $user);
    $raw = trim(preg_replace('/^```(?:json)?\s*|\s*```$/', '', trim($raw)));
    $out = json_decode($raw, true);
    if (!is_array($out) || !is_string($out['body'] ?? null) || trim($out['body']) === '') {
        throw new AiError('O Gemini devolveu um formato inesperado. Tente de novo.');
    }
    $outSubject = trim((string) ($out['subject'] ?? '')) ?: $subject;
    return [
        'subject' => str_replace(["\r", "\n"], ' ', $outSubject),
        'body'    => str_replace("\r\n", "\n", (string) $out['body']),
    ];
}
