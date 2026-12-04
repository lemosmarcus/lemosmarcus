<?php
/* Logo do cliente (visível só para o cliente da área e para o administrador). */
require __DIR__ . '/lib.php';
iniciar_sessao();

$id = (string)($_GET['id'] ?? '');
$permitido = admin_logado();
if (!$permitido) {
    $c = cliente_logado();
    $permitido = $c && hash_equals($c['area'], $id);
}
session_write_close();
$area = $permitido ? area_por_id(base_ler(), $id) : null;
if (!$area || empty($area['logo'])) { http_response_code(404); exit; }

$caminho = dir_dados('logos') . '/' . $area['id'];
if (!is_file($caminho)) { http_response_code(404); exit; }
$tipos = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp', 'gif' => 'image/gif', 'svg' => 'image/svg+xml'];
header('Content-Type: ' . ($tipos[$area['logo']['ext']] ?? 'application/octet-stream'));
header('Content-Length: ' . filesize($caminho));
header('Cache-Control: private, max-age=86400');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox");
readfile($caminho);
