<?php
declare(strict_types=1);

/** Extrai telefones brasileiros de um texto livre ("11 92142-6907 / 11 95078-4510"). */
function extract_phones(string $text): array
{
    $out = [];
    if (!preg_match_all('/(?:\+?\s*55[\s.-]*)?\(?\s*\d{2}\s*\)?[\s.-]*9?\s*\d{4}[\s.-]?\d{4}/', $text, $m)) {
        return $out;
    }
    foreach ($m[0] as $raw) {
        $d = preg_replace('/\D/', '', $raw);
        if (strlen($d) >= 12 && str_starts_with($d, '55')) {
            $d = substr($d, 2);
        }
        if (strlen($d) < 10 || strlen($d) > 11) {
            continue;
        }
        $out[] = [
            'display' => trim($raw),
            'wa'      => '55' . $d,
            'mobile'  => strlen($d) === 11 && $d[2] === '9',
        ];
    }
    return $out;
}

function whatsapp_link(string $wa, string $text): string
{
    return 'https://wa.me/' . $wa . '?text=' . rawurlencode($text);
}
