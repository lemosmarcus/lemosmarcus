<?php
declare(strict_types=1);

/** Criptografia simétrica (AES-256-GCM) para segredos guardados no banco. */
function app_key(): string
{
    return hash('sha256', 'crm-enc:' . cfg('app_key'), true);
}

function encrypt_secret(string $plain): string
{
    $iv = random_bytes(12);
    $tag = '';
    $ct = openssl_encrypt($plain, 'aes-256-gcm', app_key(), OPENSSL_RAW_DATA, $iv, $tag);
    return 'v1:' . base64_encode($iv . $tag . $ct);
}

function decrypt_secret(?string $enc): ?string
{
    if (!$enc || !str_starts_with($enc, 'v1:')) {
        return null;
    }
    $raw = base64_decode(substr($enc, 3), true);
    if ($raw === false || strlen($raw) < 28) {
        return null;
    }
    $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', app_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $plain === false ? null : $plain;
}

function secret_setting(string $key): ?string
{
    return decrypt_secret(setting($key));
}

function set_secret_setting(string $key, ?string $plain): void
{
    set_setting($key, $plain === null || $plain === '' ? null : encrypt_secret($plain));
}
