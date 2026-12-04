<?php
/* Entrega os arquivos somente para quem está logado na área correta. */
require __DIR__ . '/lib.php';
iniciar_sessao();

$db = base_ler();
$admin = false;
if (isset($_GET['previa']) && admin_logado()) {
    $area = area_por_id($db, (string)$_GET['previa']);
    $admin = true;
} else {
    $c = cliente_logado();
    if (!$c) ir('');
    $area = area_por_id($db, $c['area']);
    if (!$area || ($area['versao_acesso'] ?? 1) !== ($c['versao'] ?? 1)) { unset($_SESSION['cliente']); ir(''); }
    if (area_expirada($area)) { unset($_SESSION['cliente']); ir('?expirado=1'); }
}
if (!$area) { http_response_code(404); exit('Arquivo não encontrado.'); }
session_write_close(); // libera a sessão durante downloads longos

$pasta = dir_dados('arquivos/' . $area['id']);

function cabecalho_download($nome, $tamanho) {
    $ascii = preg_replace('/[^A-Za-z0-9._ -]/', '_', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $nome) ?: 'arquivo');
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($nome));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    if ($tamanho !== null) header('Content-Length: ' . $tamanho);
}
function enviar_arquivo($caminho, $inicio = 0, $fim = null) {
    @set_time_limit(0);
    ignore_user_abort(false);
    while (ob_get_level()) ob_end_clean();
    $fim = $fim === null ? filesize($caminho) - 1 : $fim;
    $h = fopen($caminho, 'rb');
    fseek($h, $inicio);
    $resta = $fim - $inicio + 1;
    while ($resta > 0 && !feof($h) && !connection_aborted()) {
        $bloco = fread($h, (int)min(1048576, $resta));
        echo $bloco; flush();
        $resta -= strlen($bloco);
    }
    fclose($h);
}
function contar($area_id, array $ids, $admin) {
    if ($admin) return;
    base_alterar(function (&$db) use ($area_id, $ids) {
        foreach ($db['areas'] as &$a) if ($a['id'] === $area_id) {
            foreach ($a['arquivos'] as &$f) if (in_array($f['id'], $ids, true)) {
                $f['downloads'] = ($f['downloads'] ?? 0) + 1;
                $f['ultimo_download'] = agora()->format(DATE_ATOM);
            }
        }
    });
}

if (isset($_GET['todos'])) {
    if (!class_exists('ZipArchive') || empty($area['arquivos']) || array_sum(array_column($area['arquivos'], 'tamanho')) > ZIP_MAXIMO) { http_response_code(404); exit('Indisponível.'); }
    $tmp = dir_dados('tmp') . '/' . novo_id() . '.zip';
    $zip = new ZipArchive();
    $zip->open($tmp, ZipArchive::CREATE);
    $usados = [];
    foreach ($area['arquivos'] as $f) {
        $origem = $pasta . '/' . $f['id'];
        if (!is_file($origem)) continue;
        $nome = $f['nome']; $i = 2;
        while (isset($usados[mb_strtolower($nome)])) {
            $nome = pathinfo($f['nome'], PATHINFO_FILENAME) . " ($i)." . extensao($f['nome']); $i++;
        }
        $usados[mb_strtolower($nome)] = 1;
        $zip->addFile($origem, $nome);
        if (method_exists($zip, 'setCompressionName')) $zip->setCompressionName($nome, ZipArchive::CM_STORE);
    }
    $zip->close();
    contar($area['id'], array_column($area['arquivos'], 'id'), $admin);
    $nomeZip = nome_seguro('Materiais - ' . $area['evento']) . '.zip';
    cabecalho_download($nomeZip, filesize($tmp));
    enviar_arquivo($tmp);
    @unlink($tmp);
    exit;
}

$id = (string)($_GET['f'] ?? '');
foreach ($area['arquivos'] ?? [] as $f) {
    if (hash_equals($f['id'], $id)) {
        $caminho = $pasta . '/' . $f['id'];
        if (!is_file($caminho)) break;
        $tam = filesize($caminho);
        $ini = 0; $fim = $tam - 1;
        // Downloads retomáveis: o navegador pode continuar de onde parou.
        if (isset($_SERVER['HTTP_RANGE']) && preg_match('/^bytes=(\d*)-(\d*)$/', trim($_SERVER['HTTP_RANGE']), $m) && ($m[1] !== '' || $m[2] !== '')) {
            if ($m[1] === '') { $ini = max(0, $tam - (int)$m[2]); }
            else { $ini = (int)$m[1]; if ($m[2] !== '') $fim = min($fim, (int)$m[2]); }
            if ($ini > $fim || $ini >= $tam) { http_response_code(416); header("Content-Range: bytes */$tam"); exit; }
            http_response_code(206);
            header("Content-Range: bytes $ini-$fim/$tam");
        } else {
            contar($area['id'], [$f['id']], $admin);
        }
        cabecalho_download($f['nome'], $fim - $ini + 1);
        header('Accept-Ranges: bytes');
        enviar_arquivo($caminho, $ini, $fim);
        exit;
    }
}
http_response_code(404);
exit('Arquivo não encontrado.');
