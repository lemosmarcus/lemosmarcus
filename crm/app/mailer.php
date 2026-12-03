<?php
declare(strict_types=1);

/** Monta mensagens MIME (texto simples UTF-8 + anexos). */

function mime_header(string $s): string
{
    return preg_match('/[^\x20-\x7e]/', $s) ? '=?UTF-8?B?' . base64_encode($s) . '?=' : $s;
}

function mime_address(string $name, string $email): string
{
    $email = str_replace(["\r", "\n", '<', '>'], '', $email);
    if ($name === '') {
        return $email;
    }
    $n = preg_match('/[^\x20-\x7e]/', $name) ? mime_header($name) : '"' . addcslashes($name, '"\\') . '"';
    return $n . ' <' . $email . '>';
}

/** Converte o corpo em texto para HTML simples: parágrafos, quebras de linha e links clicáveis. */
function text_to_html(string $body): string
{
    $paras = preg_split("/\n\s*\n/", trim($body));
    $html = '';
    foreach ($paras as $p) {
        $p = htmlspecialchars(trim($p), ENT_QUOTES, 'UTF-8');
        $p = preg_replace('~\b(https?://[^\s<]+[^\s<.,;:!?)\]])~u', '<a href="$1">$1</a>', $p);
        $p = preg_replace('~(?<![/\w.@])(www\.[a-z0-9.-]+\.[a-z]{2,}[^\s<]*[^\s<.,;:!?)\]])~iu', '<a href="https://$1">$1</a>', $p);
        $html .= '<p style="margin:0 0 14px 0">' . nl2br($p, false) . "</p>\n";
    }
    return '<!doctype html><html><body><div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.55;color:#222222">'
        . "\n" . $html . '</div></body></html>';
}

/**
 * @param array $attachments lista de linhas da tabela attachments
 * @param array $thread ['in_reply_to' => '<id>', 'references' => '<id>']
 */
function build_mime(string $fromName, string $fromEmail, array $to, string $subject, string $body,
                    array $attachments = [], array $thread = [], array $cc = []): string
{
    $clean = fn($s) => trim(str_replace(["\r", "\n"], ' ', $s));
    $headers = [
        'MIME-Version: 1.0',
        'Date: ' . date('r'),
        'From: ' . mime_address($clean($fromName), $clean($fromEmail)),
        'To: ' . implode(', ', array_map(fn($e) => $clean($e), $to)),
        'Subject: ' . mime_header($clean($subject)),
    ];
    if ($cc) {
        $headers[] = 'Cc: ' . implode(', ', array_map(fn($e) => $clean($e), $cc));
    }
    if (!empty($thread['in_reply_to'])) {
        $headers[] = 'In-Reply-To: ' . $clean($thread['in_reply_to']);
        $headers[] = 'References: ' . $clean($thread['references'] ?? $thread['in_reply_to']);
    }
    $body = str_replace(["\r\n", "\r"], "\n", $body);
    // Texto simples + versão HTML (o Gmail mostra a HTML: fonte normal, parágrafos e links).
    $alt = 'alt' . bin2hex(random_bytes(10));
    $textPart = "Content-Type: multipart/alternative; boundary=\"$alt\"\r\n\r\n"
        . "--$alt\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode(str_replace("\n", "\r\n", $body)))
        . "\r\n--$alt\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode(text_to_html($body)))
        . "\r\n--$alt--\r\n";

    if (!$attachments) {
        return implode("\r\n", $headers) . "\r\n" . $textPart;
    }
    $b = 'mix' . bin2hex(random_bytes(10));
    $headers[] = 'Content-Type: multipart/mixed; boundary="' . $b . '"';
    $out = implode("\r\n", $headers) . "\r\n\r\n--$b\r\n" . $textPart;
    foreach ($attachments as $a) {
        $path = attachments_dir() . '/' . basename($a['stored']);
        if (!is_file($path)) {
            continue;
        }
        $fname = mime_header($clean($a['filename']));
        $out .= "\r\n--$b\r\nContent-Type: " . $a['mime'] . '; name="' . $fname . "\"\r\n"
            . "Content-Disposition: attachment; filename=\"$fname\"\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode((string) file_get_contents($path)));
    }
    return $out . "\r\n--$b--\r\n";
}
