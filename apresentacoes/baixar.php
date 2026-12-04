<?php
/* Entrega de arquivos: área do cliente, compartilhamento rápido (link) ou biblioteca (admin). */
require __DIR__ . '/lib.php';
iniciar_sessao();

$db = base_ler();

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
// Envia um arquivo com suporte a retomada (Range). $contar é chamado quando o
// download começa do zero (não em pedaços de continuação).
function entregar($caminho, $nome, callable $contar = null) {
    if (!is_file($caminho)) { http_response_code(404); exit('Arquivo não encontrado.'); }
    $tam = filesize($caminho);
    $ini = 0; $fim = $tam - 1;
    if (isset($_SERVER['HTTP_RANGE']) && preg_match('/^bytes=(\d*)-(\d*)$/', trim($_SERVER['HTTP_RANGE']), $m) && ($m[1] !== '' || $m[2] !== '')) {
        if ($m[1] === '') { $ini = max(0, $tam - (int)$m[2]); }
        else { $ini = (int)$m[1]; if ($m[2] !== '') $fim = min($fim, (int)$m[2]); }
        if ($ini > $fim || $ini >= $tam) { http_response_code(416); header("Content-Range: bytes */$tam"); exit; }
        http_response_code(206);
        header("Content-Range: bytes $ini-$fim/$tam");
    } elseif ($contar) {
        $contar();
    }
    cabecalho_download($nome, $fim - $ini + 1);
    header('Accept-Ranges: bytes');
    enviar_arquivo($caminho, $ini, $fim);
    exit;
}
function entregar_zip($arquivos, $pasta, $nomeZip, callable $contar = null) {
    if (!class_exists('ZipArchive') || !$arquivos || array_sum(array_column($arquivos, 'tamanho')) > ZIP_MAXIMO) { http_response_code(404); exit('Indisponível.'); }
    $tmp = dir_dados('tmp') . '/' . novo_id() . '.zip';
    $zip = new ZipArchive();
    $zip->open($tmp, ZipArchive::CREATE);
    $usados = [];
    foreach ($arquivos as $f) {
        $origem = $pasta . '/' . $f['id'];
        if (!is_file($origem)) continue;
        $nome = $f['nome']; $i = 2;
        while (isset($usados[mb_strtolower($nome)])) { $nome = pathinfo($f['nome'], PATHINFO_FILENAME) . " ($i)." . extensao($f['nome']); $i++; }
        $usados[mb_strtolower($nome)] = 1;
        $zip->addFile($origem, $nome);
        if (method_exists($zip, 'setCompressionName')) $zip->setCompressionName($nome, ZipArchive::CM_STORE);
    }
    $zip->close();
    if ($contar) $contar();
    cabecalho_download(nome_seguro($nomeZip) . '.zip', filesize($tmp));
    enviar_arquivo($tmp);
    @unlink($tmp);
    exit;
}

/* ---------- Biblioteca (só admin) ---------- */
if (isset($_GET['material'])) {
    if (!admin_logado()) { http_response_code(403); exit('Acesso negado.'); }
    $m = biblioteca_por_id($db, (string)$_GET['material']);
    session_write_close();
    if (!$m) { http_response_code(404); exit('Material não encontrado.'); }
    entregar(dir_dados('biblioteca') . '/' . $m['id'], $m['nome']);
}

/* ---------- Compartilhamento rápido (link, sem login) ---------- */
if (isset($_GET['share'])) {
    $token = (string)$_GET['share'];
    $s = share_por_token($db, $token);
    $admin = !empty($_GET['admin']) && admin_logado();
    if (!$s) { http_response_code(404); exit('Arquivo não encontrado.'); }
    if (!$admin) {
        if (!share_valido($s)) { http_response_code(410); exit('Este link não está mais disponível.'); }
        if (!empty($s['pin']) && empty($_SESSION['share_ok'][$s['token']])) { http_response_code(403); exit('Confirme o PIN.'); }
    }
    $sid = $s['id'];
    $pasta = dir_dados('shares/' . $sid);
    $contar = function ($ids) use ($sid, $admin) {
        if ($admin) return;
        base_alterar(function (&$db) use ($sid, $ids) {
            foreach ($db['shares'] as &$x) if ($x['id'] === $sid) foreach ($x['arquivos'] as &$f) if (in_array($f['id'], $ids, true)) { $f['downloads'] = ($f['downloads'] ?? 0) + 1; $f['ultimo_download'] = agora()->format(DATE_ATOM); }
        });
    };
    session_write_close();
    if (isset($_GET['todos'])) entregar_zip($s['arquivos'] ?? [], $pasta, 'Arquivos - ' . $s['nome'], function () use ($contar, $s) { $contar(array_column($s['arquivos'] ?? [], 'id')); });
    $fid = (string)($_GET['f'] ?? '');
    foreach ($s['arquivos'] ?? [] as $f) if (hash_equals($f['id'], $fid)) entregar($pasta . '/' . $f['id'], $f['nome'], function () use ($contar, $fid) { $contar([$fid]); });
    http_response_code(404); exit('Arquivo não encontrado.');
}

/* ---------- Área do cliente ---------- */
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
session_write_close();
$pasta = dir_dados('arquivos/' . $area['id']);
$contar = function ($ids) use ($area, $admin) {
    if ($admin) return;
    base_alterar(function (&$db) use ($area, $ids) {
        foreach ($db['areas'] as &$a) if ($a['id'] === $area['id']) foreach ($a['arquivos'] as &$f) if (in_array($f['id'], $ids, true)) { $f['downloads'] = ($f['downloads'] ?? 0) + 1; $f['ultimo_download'] = agora()->format(DATE_ATOM); }
    });
};

if (isset($_GET['todos'])) entregar_zip($area['arquivos'] ?? [], $pasta, 'Materiais - ' . $area['evento'], function () use ($contar, $area) { $contar(array_column($area['arquivos'] ?? [], 'id')); });

$fid = (string)($_GET['f'] ?? '');
foreach ($area['arquivos'] ?? [] as $f) if (hash_equals($f['id'], $fid)) entregar($pasta . '/' . $f['id'], $f['nome'], function () use ($contar, $fid) { $contar([$fid]); });
http_response_code(404);
exit('Arquivo não encontrado.');
