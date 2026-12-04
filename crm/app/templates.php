<?php
declare(strict_types=1);

/** Modelos de e-mail e WhatsApp com variáveis {{Campo}}. */

function templates(string $channel): array
{
    $st = db()->prepare('SELECT * FROM templates WHERE channel = ? ORDER BY sort, id');
    $st->execute([$channel]);
    return $st->fetchAll();
}

function template(int $id): ?array
{
    $st = db()->prepare('SELECT * FROM templates WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/** Primeiro nome de um campo "Contato" como "Wellington Moreira (diretor); Gysele Rogo". */
function first_name(string $contact): string
{
    $c = trim(preg_split('/[;\/,(]| e /u', $contact)[0] ?? '');
    $c = preg_replace('/^(sr\.?|sra\.?|dr\.?|dra\.?)\s+/iu', '', $c);
    $first = preg_split('/\s+/', $c)[0] ?? '';
    return $first;
}

/**
 * Nome da organização como se escreve no e-mail: sem a explicação entre
 * parênteses da planilha. "AGAS (Associação Gaúcha de Supermercados)" vira
 * "AGAS"; quem recebe conhece o próprio nome, e o por extenso soa artificial.
 */
function short_org_name(string $name): string
{
    $short = trim(preg_replace('/\s*\([^()]*\)\s*$/u', '', $name));
    return $short !== '' ? $short : trim($name);
}

/** Variáveis disponíveis para um lead. */
function template_vars(array $lead): array
{
    $vars = [];
    foreach ($lead['fields'] as $h => $v) {
        $vars[$h] = trim((string) $v);
    }
    $vars['Nome'] = first_name($lead['contact']);
    $vars['Contato'] = $lead['contact'];
    $vars['Empresa'] = short_org_name((string) $lead['title']);
    $vars['Evento ou empresa'] = $vars['Empresa'];
    $vars['Assinatura'] = (string) setting('signature', '');
    $vars['Hoje'] = today_br();
    return $vars;
}

/**
 * Substitui {{Campo}}. Variáveis vazias viram [Campo] para ficarem visíveis
 * como pendência de preenchimento.
 */
function render_template(string $text, array $vars): string
{
    $byNorm = [];
    foreach ($vars as $k => $v) {
        $byNorm[norm((string) $k)] = $v;
    }
    return preg_replace_callback('/\{\{\s*([^}]+?)\s*\}\}/u', function ($m) use ($byNorm) {
        $v = $byNorm[norm($m[1])] ?? '';
        return $v !== '' ? $v : '[' . $m[1] . ']';
    }, $text);
}

/** Regras do script de tom de voz, usadas no aviso antes do envio. */
function lint_config(): array
{
    return [
        'banned' => setting_json('banned_words', []),
        'min'    => (int) setting('word_min', '120'),
        'max'    => (int) setting('word_max', '250'),
    ];
}

function attachments_list(): array
{
    return db()->query('SELECT * FROM attachments ORDER BY filename')->fetchAll();
}

function attachment(int $id): ?array
{
    $st = db()->prepare('SELECT * FROM attachments WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

function attachments_dir(): string
{
    $d = cfg('data_dir') . '/attachments';
    if (!is_dir($d)) {
        @mkdir($d, 0700, true);
    }
    return $d;
}
