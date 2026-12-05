<?php
/*
 * Área de Apresentações — funções compartilhadas.
 * Compatível com PHP 7.4 a 8.x, sem banco de dados (arquivos JSON).
 */
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/config.php';
date_default_timezone_set(FUSO);

/* ---------- Endereços ---------- */

// Caminho público desta pasta (ex.: /apresentacoes), funciona com qualquer nome de pasta.
function raiz_url() {
    static $r = null;
    if ($r === null) {
        $s = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/'));
        if (basename($s) === 'admin') $s = dirname($s);
        $r = rtrim(str_replace('\\', '/', $s), '/');
    }
    return $r;
}
function url($caminho = '') { return raiz_url() . '/' . ltrim($caminho, '/'); }
function url_absoluta($caminho = '') {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $host = $_SERVER['HTTP_HOST'] ?? 'www.marcuslemos.com';
    return ($https ? 'https://' : 'http://') . $host . url($caminho);
}
function ir($caminho) { header('Location: ' . url($caminho)); exit; }
function em_https() {
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

/* ---------- Utilidades ---------- */

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function agora() { return new DateTimeImmutable('now', new DateTimeZone(FUSO)); }
function novo_id($bytes = 8) { return bin2hex(random_bytes($bytes)); }
function ip_cliente() { return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'; }

function data_valida($d) {
    $x = DateTimeImmutable::createFromFormat('!Y-m-d', (string)$d, new DateTimeZone(FUSO));
    return $x && $x->format('Y-m-d') === $d;
}
function data_extenso($ymd) {
    if (!data_valida($ymd)) return '';
    $m = ['janeiro','fevereiro','março','abril','maio','junho','julho','agosto','setembro','outubro','novembro','dezembro'];
    list($a, $mes, $d) = explode('-', $ymd);
    return (int)$d . ' de ' . $m[(int)$mes - 1] . ' de ' . $a;
}
function data_br($ymd) {
    if (!data_valida($ymd)) return '';
    list($a, $m, $d) = explode('-', $ymd);
    return "$d/$m/$a";
}
function data_hora_br($iso) {
    if (!$iso) return '—';
    try { return (new DateTimeImmutable($iso))->setTimezone(new DateTimeZone(FUSO))->format('d/m/Y \à\s H\hi'); }
    catch (Exception $e) { return '—'; }
}
function tamanho_legivel($b) {
    $b = (float)$b;
    if ($b < 1024) return number_format($b, 0, ',', '.') . ' B';
    $u = ['KB', 'MB', 'GB'];
    $i = -1;
    do { $b /= 1024; $i++; } while ($b >= 1024 && $i < 2);
    return number_format($b, $b < 10 ? 1 : 0, ',', '.') . ' ' . $u[$i];
}
function extensao($nome) { return strtolower(pathinfo((string)$nome, PATHINFO_EXTENSION)); }
function nome_seguro($nome) {
    $nome = basename(str_replace('\\', '/', (string)$nome));
    $nome = preg_replace('/[\x00-\x1F\x7F"<>:\/\\\\|?*]+/u', '', $nome);
    $nome = trim($nome, " .");
    return $nome === '' ? 'arquivo' : mb_substr($nome, 0, 180);
}
function mascarar_email($e) {
    $p = explode('@', $e, 2);
    if (count($p) < 2) return $e;
    $u = $p[0];
    $vis = mb_substr($u, 0, min(2, mb_strlen($u)));
    return $vis . str_repeat('•', max(3, mb_strlen($u) - 2)) . '@' . $p[1];
}
function limite_upload_bytes() {
    $conv = function ($v) {
        $v = trim((string)$v);
        if ($v === '') return 0;
        $n = (float)$v; $u = strtolower(substr($v, -1));
        if ($u === 'g') $n *= 1024 * 1024 * 1024; elseif ($u === 'm') $n *= 1024 * 1024; elseif ($u === 'k') $n *= 1024;
        return (int)$n;
    };
    $a = $conv(ini_get('upload_max_filesize'));
    $b = $conv(ini_get('post_max_size'));
    if ($b <= 0) return $a;
    return min($a, $b);
}

// Tamanho de cada pedaço no envio em partes: abaixo do limite do servidor, entre 1 e 16 MB.
function tamanho_parte() {
    $lim = limite_upload_bytes();
    if ($lim <= 0) $lim = 2 * 1024 * 1024;
    return (int)max(1024 * 1024, min(16 * 1024 * 1024, $lim - 256 * 1024));
}

/* ---------- Armazenamento (JSON com trava) ---------- */

function dir_dados($sub = '') {
    $d = rtrim(DADOS_DIR, '/') . ($sub !== '' ? '/' . $sub : '');
    if (!is_dir($d)) {
        @mkdir($d, 0755, true);
    }
    // Garante a proteção da pasta de dados mesmo se o .htaccess não foi enviado.
    $ht = rtrim(DADOS_DIR, '/') . '/.htaccess';
    if (!is_file($ht)) {
        @file_put_contents($ht, "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n");
    }
    return $d;
}
function base_padrao() {
    $t = agora()->format(DATE_ATOM);
    return [
        'versao' => 1,
        'admin' => ['senha' => '', 'ultimo_acesso' => ''],
        'palestras' => [
            ['id' => novo_id(4), 'tipo' => 'Palestra', 'titulo' => 'A cultura que move equipes excepcionais',
             'subtitulo' => 'O Jeito Esquadrilha da Fumaça', 'criado_em' => $t],
            ['id' => novo_id(4), 'tipo' => 'Palestra', 'titulo' => 'Seis milhões de peças não se montam sozinhas',
             'subtitulo' => '', 'criado_em' => $t],
        ],
        'areas' => [],
        'biblioteca' => [],
        'shares' => [],
    ];
}
function base_arquivo() { return dir_dados() . '/base.json'; }

function base_ler() {
    $f = base_arquivo();
    $lk = fopen(dir_dados() . '/base.lock', 'c');
    flock($lk, LOCK_SH);
    $db = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
    flock($lk, LOCK_UN); fclose($lk);
    if (!is_array($db)) {
        $db = base_padrao();
        base_alterar(function (&$x) use ($db) { if (!is_array($x) || empty($x['versao'])) $x = $db; });
        return base_ler();
    }
    return $db;
}
// Lê, altera e grava de forma atômica. A função recebe a base por referência.
function base_alterar(callable $fn) {
    $f = base_arquivo();
    $lk = fopen(dir_dados() . '/base.lock', 'c');
    flock($lk, LOCK_EX);
    $db = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
    if (!is_array($db)) $db = base_padrao();
    $ret = $fn($db);
    $tmp = $f . '.' . novo_id(4) . '.tmp';
    file_put_contents($tmp, json_encode($db, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    rename($tmp, $f);
    flock($lk, LOCK_UN); fclose($lk);
    return $ret;
}
function area_por_id($db, $id) {
    foreach ($db['areas'] as $a) if ($a['id'] === $id) return $a;
    return null;
}
function palestra_por_id($db, $id) {
    foreach ($db['palestras'] as $p) if ($p['id'] === $id) return $p;
    return null;
}
// Forma de acesso do cliente à área: 'pin' (padrão) ou 'login' (e-mail+senha+2FA).
function modo_acesso($a) { return ($a['acesso'] ?? 'pin') === 'login' ? 'login' : 'pin'; }
function area_por_token_cliente($db, $token) {
    if (!preg_match('/^[a-f0-9]{24,40}$/', (string)$token)) return null;
    foreach ($db['areas'] as $a) if (!empty($a['acesso_token']) && hash_equals($a['acesso_token'], $token)) return $a;
    return null;
}
function area_link_cliente($a) {
    return !empty($a['acesso_token']) ? url_absoluta('') . '?t=' . $a['acesso_token'] : url_absoluta('');
}
// Título exibido ao cliente: o personalizado, se houver; senão o do catálogo.
function titulo_da_area($db, $a) {
    $p = palestra_por_id($db, $a['palestra_id'] ?? '');
    $tipo = $a['tipo_personalizado'] ?? '';
    return [
        'tipo' => $tipo !== '' ? $tipo : ($p['tipo'] ?? ''),
        'titulo' => ($a['titulo_personalizado'] ?? '') !== '' ? $a['titulo_personalizado'] : ($p['titulo'] ?? ''),
        'subtitulo' => ($a['titulo_personalizado'] ?? '') !== '' ? ($a['subtitulo_personalizado'] ?? '') : ($p['subtitulo'] ?? ''),
    ];
}

function adicionar_arquivo($area_id, $fid, $nome, $tamanho) {
    $novo = ['id' => $fid, 'nome' => $nome, 'tamanho' => $tamanho, 'enviado_em' => agora()->format(DATE_ATOM), 'downloads' => 0];
    base_alterar(function (&$db) use ($area_id, $novo) {
        foreach ($db['areas'] as &$a) if ($a['id'] === $area_id) $a['arquivos'][] = $novo;
    });
}
function responder_json($dados, $status = 200) {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($dados, JSON_UNESCAPED_UNICODE);
    exit;
}
// Recebe um pedaço de um arquivo grande e, no último pedaço, guarda o arquivo em
// $destDir, chamando $aoConcluir($fid, $nome, $total) para registrá-lo.
// A autorização (painel ou link protegido) é feita por quem chama.
function processar_parte($destDir, $aoConcluir) {
    @set_time_limit(0);
    $up = (string)($_POST['upload'] ?? '');
    $nome = nome_seguro($_POST['nome'] ?? '');
    $total = (int)($_POST['tamanho'] ?? -1);
    $inicio = (int)($_POST['inicio'] ?? -1);
    $parte = $_FILES['parte'] ?? null;
    if (!preg_match('/^[a-f0-9]{16,40}$/', $up) || $total < 0 || $inicio < 0) responder_json(['erro' => 'Envio inválido.'], 400);
    if (!in_array(extensao($nome), EXTENSOES_PERMITIDAS, true)) responder_json(['erro' => "“$nome”: tipo de arquivo não permitido."], 400);
    if ($total > TAMANHO_MAXIMO_ARQUIVO) responder_json(['erro' => "“$nome” passa do tamanho máximo (" . tamanho_legivel(TAMANHO_MAXIMO_ARQUIVO) . ').'], 400);
    if (!$parte || $parte['error'] !== UPLOAD_ERR_OK) responder_json(['erro' => 'Um pedaço do arquivo não chegou. Tentando de novo…', 'repetir' => true], 400);

    $tmpdir = dir_dados('tmp');
    foreach (glob($tmpdir . '/*.parte') ?: [] as $velho) if (filemtime($velho) < time() - 86400) @unlink($velho);
    if ($inicio === 0) {
        $livre = @disk_free_space($tmpdir);
        if ($livre !== false && $livre < $total + 50 * 1024 * 1024) responder_json(['erro' => 'Sem espaço suficiente na hospedagem para este arquivo.'], 507);
    }
    $alvo = $tmpdir . '/' . $up . '.parte';
    clearstatcache();
    $atual = is_file($alvo) ? filesize($alvo) : 0;
    $tam = (int)$parte['size'];
    if ($atual === $inicio + $tam && $inicio + $tam < $total) responder_json(['ok' => true, 'recebido' => $atual]); // pedaço repetido
    if ($atual !== $inicio) responder_json(['erro' => 'Fora de ordem.', 'recebido' => $atual], 409);
    $in = fopen($parte['tmp_name'], 'rb');
    $out = fopen($alvo, 'ab');
    stream_copy_to_stream($in, $out);
    fclose($in); fclose($out);
    clearstatcache();
    $atual = filesize($alvo);
    if ($atual < $total) responder_json(['ok' => true, 'recebido' => $atual]);
    if ($atual !== $total) { @unlink($alvo); responder_json(['erro' => "“$nome” chegou com tamanho diferente. Envie de novo."], 400); }
    $fid = novo_id(8);
    if (!is_dir($destDir)) @mkdir($destDir, 0755, true);
    if (!@rename($alvo, $destDir . '/' . $fid)) responder_json(['erro' => "Falha ao salvar “$nome”."], 500);
    $aoConcluir($fid, $nome, $total);
    responder_json(['ok' => true, 'concluido' => true, 'recebido' => $total]);
}

/* ---------- Biblioteca de materiais reutilizáveis ---------- */

function biblioteca_itens($db) { return $db['biblioteca'] ?? []; }
function biblioteca_por_id($db, $id) {
    foreach (biblioteca_itens($db) as $m) if ($m['id'] === $id) return $m;
    return null;
}
// Copia um material da biblioteca para uma pasta de destino, devolvendo os dados do arquivo.
function copiar_material($material, $destDir) {
    $origem = dir_dados('biblioteca') . '/' . $material['id'];
    if (!is_file($origem)) return null;
    if (!is_dir($destDir)) @mkdir($destDir, 0755, true);
    $fid = novo_id(8);
    if (!@copy($origem, $destDir . '/' . $fid)) return null;
    return ['id' => $fid, 'nome' => $material['nome'], 'tamanho' => (int)$material['tamanho'], 'enviado_em' => agora()->format(DATE_ATOM), 'downloads' => 0];
}

/* ---------- Compartilhamento rápido (link de download, sem login) ---------- */

function shares_lista($db) { return $db['shares'] ?? []; }
function share_por_id($db, $id) {
    foreach (shares_lista($db) as $s) if ($s['id'] === $id) return $s;
    return null;
}
function share_por_token($db, $token) {
    if (!preg_match('/^[a-f0-9]{24,40}$/', (string)$token)) return null;
    foreach (shares_lista($db) as $s) if (!empty($s['token']) && hash_equals($s['token'], $token)) return $s;
    return null;
}
function share_url($token) { return url_absoluta('baixar-rapido.php') . '?t=' . $token; }
function share_fim($s) {
    $d = data_valida($s['expira'] ?? '') ? $s['expira'] : '2099-12-31';
    return new DateTimeImmutable($d . ' 23:59:59', new DateTimeZone(FUSO));
}
function share_valido($s) {
    if (empty($s['ativo'])) return false;
    if (($s['expira'] ?? '') === '') return true; // sem validade = não expira
    return agora() <= share_fim($s);
}

/* ---------- Link de envio protegido ---------- */

function link_envio_url($token) { return url_absoluta('enviar.php') . '?t=' . $token; }
function area_por_token($db, $token) {
    if (!preg_match('/^[a-f0-9]{24,40}$/', (string)$token)) return null;
    foreach ($db['areas'] as $a) if (!empty($a['link']['token']) && hash_equals($a['link']['token'], $token)) return $a;
    return null;
}
function link_valido($a) {
    if (empty($a['link']['token'])) return false;
    $d = data_valida($a['link']['expira'] ?? '') ? $a['link']['expira'] : '1970-01-01';
    return agora() <= new DateTimeImmutable($d . ' 23:59:59', new DateTimeZone(FUSO));
}

/* ---------- Expiração ---------- */

function fim_do_acesso($a) {
    $d = data_valida($a['expira'] ?? '') ? $a['expira'] : ($a['data'] ?? '1970-01-01');
    return new DateTimeImmutable($d . ' 23:59:59', new DateTimeZone(FUSO));
}
function area_expirada($a) {
    if (empty($a['ativo'])) return true;
    return agora() > fim_do_acesso($a);
}
function status_area($a) {
    if (empty($a['ativo'])) return ['desativado', 'Desativado'];
    if (area_expirada($a)) return ['expirado', 'Expirado'];
    return ['ativo', 'Ativo até ' . fim_do_acesso($a)->format('d/m')];
}
function mensagem_expirado() {
    return 'Este acesso expirou. Entre em contato com <a href="mailto:' . h(EMAIL_CONTATO) . '">' . h(EMAIL_CONTATO) . '</a> para mais informações.';
}

/* ---------- Sessão e CSRF ---------- */

function iniciar_sessao() {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $dir = dir_dados('sessoes');
    if (is_writable($dir)) session_save_path($dir);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.gc_maxlifetime', '28800');
    session_name('ml_apresentacoes');
    $p = ['lifetime' => 0, 'path' => raiz_url() . '/', 'secure' => em_https(), 'httponly' => true, 'samesite' => 'Lax'];
    if (PHP_VERSION_ID >= 70300) session_set_cookie_params($p);
    else session_set_cookie_params(0, $p['path'] . '; samesite=Lax', '', $p['secure'], true);
    session_start();
    header('Cache-Control: no-store, private');
    header('X-Robots-Tag: noindex, nofollow');
}
function csrf_token() {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = novo_id(16);
    return $_SESSION['csrf'];
}
function csrf_campo() { return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">'; }
function csrf_ok() {
    return isset($_POST['csrf'], $_SESSION['csrf']) && hash_equals($_SESSION['csrf'], (string)$_POST['csrf']);
}
function flash($tipo = null, $msg = null) {
    if ($tipo !== null) { $_SESSION['flash'][] = [$tipo, $msg]; return null; }
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

/* ---------- Proteção contra força bruta ---------- */

function _tentativas_alterar(callable $fn) {
    $f = dir_dados() . '/tentativas.json';
    $h = fopen($f, 'c+');
    flock($h, LOCK_EX);
    $dados = json_decode((string)stream_get_contents($h), true);
    if (!is_array($dados)) $dados = [];
    $limite = time() - 86400;
    foreach ($dados as $k => $v) if (($v['ult'] ?? 0) < $limite) unset($dados[$k]);
    $r = $fn($dados);
    ftruncate($h, 0); rewind($h);
    fwrite($h, json_encode($dados));
    flock($h, LOCK_UN); fclose($h);
    return $r;
}
function chaves_tentativa($email) {
    return ['ip:' . hash('sha256', ip_cliente()), 'em:' . hash('sha256', mb_strtolower(trim($email)))];
}
function bloqueado_ate($email) {
    $ch = chaves_tentativa($email);
    return _tentativas_alterar(function (&$d) use ($ch) {
        $max = 0;
        foreach ($ch as $c) if (!empty($d[$c]['ate']) && $d[$c]['ate'] > time()) $max = max($max, $d[$c]['ate']);
        return $max;
    });
}
function registrar_falha($email) {
    $ch = chaves_tentativa($email);
    _tentativas_alterar(function (&$d) use ($ch) {
        foreach ($ch as $c) {
            $n = ($d[$c]['n'] ?? 0) + 1;
            $d[$c] = ['n' => $n, 'ult' => time(), 'ate' => $n >= LOGIN_MAX_FALHAS ? time() + LOGIN_BLOQUEIO_MIN * 60 : 0];
            if ($n >= LOGIN_MAX_FALHAS) $d[$c]['n'] = 0;
        }
    });
}
function limpar_falhas($email) {
    $ch = chaves_tentativa($email);
    _tentativas_alterar(function (&$d) use ($ch) { foreach ($ch as $c) unset($d[$c]); });
}

/* ---------- Código de verificação (2 fatores) ---------- */

function codigo_criar($tipo, $email, array $extra = []) {
    $codigo = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $sal = novo_id(8);
    $_SESSION['pendente'] = array_merge($extra, [
        'tipo' => $tipo,
        'email' => $email,
        'sal' => $sal,
        'hash' => hash('sha256', $sal . $codigo),
        'expira' => time() + CODIGO_VALIDADE_MIN * 60,
        'tentativas' => 0,
        'enviado' => time(),
    ]);
    return $codigo;
}
function codigo_pendente($tipo) {
    $p = $_SESSION['pendente'] ?? null;
    return ($p && $p['tipo'] === $tipo) ? $p : null;
}
// Retorna 'ok', 'errado', 'expirado' ou 'esgotado'.
function codigo_conferir($tipo, $digitado) {
    $p = codigo_pendente($tipo);
    if (!$p) return 'expirado';
    if (time() > $p['expira']) { unset($_SESSION['pendente']); return 'expirado'; }
    $digitado = preg_replace('/\D/', '', (string)$digitado);
    if (hash_equals($p['hash'], hash('sha256', $p['sal'] . $digitado))) return 'ok';
    $_SESSION['pendente']['tentativas']++;
    if ($_SESSION['pendente']['tentativas'] >= CODIGO_TENTATIVAS) { unset($_SESSION['pendente']); return 'esgotado'; }
    return 'errado';
}

/* ---------- E-mail ---------- */

function enviar_email($para, $assunto, $html, $texto) {
    $limite = 'b_' . novo_id(8);
    $dominio = substr(strrchr(EMAIL_REMETENTE, '@'), 1);
    $cab = [
        'From: ' . '=?UTF-8?B?' . base64_encode(NOME_REMETENTE) . '?= <' . EMAIL_REMETENTE . '>',
        'Reply-To: ' . EMAIL_CONTATO,
        'MIME-Version: 1.0',
        'Content-Type: multipart/alternative; boundary="' . $limite . '"',
        'Message-ID: <' . novo_id(12) . '@' . $dominio . '>',
        'X-Auto-Response-Suppress: All',
    ];
    $corpo = "--$limite\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($texto))
        . "--$limite\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($html))
        . "--$limite--\r\n";
    $assunto = '=?UTF-8?B?' . base64_encode($assunto) . '?=';
    if (defined('EMAIL_SIMULADO') && EMAIL_SIMULADO) { // apenas para testes locais
        file_put_contents(dir_dados() . '/email-simulado.txt', "Para: $para\n$texto\n\n", FILE_APPEND);
        return true;
    }
    return @mail($para, $assunto, $corpo, implode("\r\n", $cab), '-f' . EMAIL_REMETENTE);
}
function enviar_codigo_email($para, $codigo, $contexto) {
    $min = CODIGO_VALIDADE_MIN;
    // Rede de segurança: o código do admin também fica num arquivo protegido
    // (dados/codigo-admin.txt), legível só por quem tem cPanel/FTP. Assim, se o
    // e-mail não chegar, dá para recuperar o acesso sem ficar trancado para fora.
    if ($para === EMAIL_ADMIN) {
        @file_put_contents(dir_dados() . '/codigo-admin.txt',
            "Código de acesso ao painel (admin): $codigo\n"
            . 'Gerado em ' . agora()->format('d/m/Y H:i:s') . " (vale por $min minutos).\n"
            . "Use-o na tela do painel. Este arquivo é só para emergência; pode apagá-lo.\n");
    }
    $texto = "Olá!\n\nSeu código de verificação para acessar $contexto é:\n\n$codigo\n\n"
        . "Ele vale por $min minutos. Se você não tentou entrar, ignore este e-mail.\n\nMarcus Lemos\nwww.marcuslemos.com";
    $hcod = h(implode(' ', str_split($codigo, 3)));
    $hctx = h($contexto);
    $html = <<<HTML
<!DOCTYPE html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>Código de verificação</title></head>
<body style="margin:0;padding:0;background:#f1f1f1;font-family:Montserrat,Arial,Helvetica,sans-serif;color:#000">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f1f1f1"><tr><td align="center" style="padding:32px 12px">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:520px;background:#ffffff">
<tr><td style="background:#000;padding:22px 32px;color:#fff;font:700 24px/1 'Bebas Neue','Arial Narrow',Impact,Arial,sans-serif;letter-spacing:1px;text-transform:uppercase">Marcus Lemos</td></tr>
<tr><td style="height:6px;background:#ffae00;line-height:6px;font-size:0">&nbsp;</td></tr>
<tr><td style="padding:36px 32px 8px;font-size:16px;line-height:1.6">
<p style="margin:0 0 16px">Olá!</p>
<p style="margin:0 0 24px">Use o código abaixo para acessar $hctx.</p>
<div style="background:#f1f1f1;border-left:6px solid #ffae00;padding:22px 24px;text-align:center;font:700 38px/1 'Courier New',monospace;letter-spacing:8px">$hcod</div>
<p style="margin:24px 0 0;font-size:14px;color:#4a4a4a">O código vale por $min minutos. Se você não tentou entrar, ignore este e-mail.</p>
</td></tr>
<tr><td style="padding:28px 32px 32px;font-size:13px;color:#4a4a4a;border-top:1px solid #e5e5e5">
Marcus Lemos · <a href="https://www.marcuslemos.com" style="color:#135fb5">www.marcuslemos.com</a>
</td></tr></table></td></tr></table></body></html>
HTML;
    return enviar_email($para, "Seu código de acesso: $codigo", $html, $texto);
}

/* ---------- Sessões de cliente e administrador ---------- */

function cliente_logado() {
    $c = $_SESSION['cliente'] ?? null;
    if (!$c) return null;
    if (time() - ($c['ult'] ?? 0) > SESSAO_INATIVA_MIN * 60) { unset($_SESSION['cliente']); return null; }
    $_SESSION['cliente']['ult'] = time();
    return $c;
}
function admin_logado() {
    $a = $_SESSION['admin'] ?? null;
    if (!$a) return false;
    if (time() - ($a['ult'] ?? 0) > 8 * 3600) { unset($_SESSION['admin']); return false; }
    $_SESSION['admin']['ult'] = time();
    return true;
}

/* ---------- Layout ---------- */

function topo($titulo, array $o = []) {
    $classe = $o['classe'] ?? '';
    $direita = $o['nav'] ?? '';
    $r = raiz_url();
    ?><!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<meta name="referrer" content="same-origin">
<title><?= h($titulo) ?> | Marcus Lemos</title>
<link rel="icon" href="/favicon.ico" sizes="48x48">
<link rel="icon" href="/favicon.svg" type="image/svg+xml">
<link rel="apple-touch-icon" href="/apple-touch-icon.png">
<link rel="stylesheet" href="/site.css">
<link rel="stylesheet" href="<?= h($r) ?>/estilo.css?v=1">
</head>
<body>
<div class="ml ap <?= h($classe) ?>">
<nav aria-label="Principal">
<div class="w">
<strong><a href="https://www.marcuslemos.com/" class="marca-nav">Marcus Lemos</a></strong>
<div class="nav-dir"><?= $direita ?></div>
</div>
</nav>
<main>
<?php
}
function rodape(array $o = []) {
    ?>
</main>
<footer>
<div class="w">
<div class="legal">
<p>Marcus Lemos, São José dos Campos (SP) · <a href="mailto:<?= h(EMAIL_CONTATO) ?>"><?= h(EMAIL_CONTATO) ?></a></p>
<p>Palestras de caráter independente, sem representação oficial da Força Aérea Brasileira e Embraer.</p>
</div>
</div>
</footer>
</div>
<?= $o['script'] ?? '' ?>
</body>
</html>
<?php
}
function avisos_flash() {
    foreach (flash() as $f) {
        echo '<p class="aviso-box ' . h($f[0]) . '" role="status">' . $f[1] . '</p>';
    }
}
