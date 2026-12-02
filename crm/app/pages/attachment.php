<?php
declare(strict_types=1);

$a = attachment((int) ($_GET['id'] ?? 0));
$path = $a ? attachments_dir() . '/' . basename($a['stored']) : '';
if (!$a || !is_file($path)) {
    http_response_code(404);
    exit('Anexo não encontrado.');
}
header('Content-Type: ' . $a['mime']);
header('Content-Length: ' . filesize($path));
header('Content-Disposition: inline; filename="' . rawurlencode($a['filename']) . '"; filename*=UTF-8\'\'' . rawurlencode($a['filename']));
readfile($path);
