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
    $textPart = "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode(str_replace("\n", "\r\n", $body)));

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
