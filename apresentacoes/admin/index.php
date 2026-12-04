<?php
/* Painel do administrador: criar áreas, enviar arquivos, reativar acessos e gerenciar palestras. */
require dirname(__DIR__) . '/lib.php';
iniciar_sessao();

$db = base_ler();
$p = $_GET['p'] ?? 'painel';
$erro = '';
$configurado = !empty($db['admin']['senha']);

/* ============ Acesso do administrador (senha + código por e-mail) ============ */

if (!admin_logado()) {
    $modo = (!$configurado || $p === 'redefinir') ? 'definir' : 'entrar';
    $pend = codigo_pendente('admin');
    if (isset($_GET['cancelar'])) { unset($_SESSION['pendente']); header('Location: ./'); exit; }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!csrf_ok()) {
            $erro = 'A página ficou aberta por muito tempo. Tente novamente.';
        } elseif (($_POST['acao'] ?? '') === 'senha') {
            $ate = bloqueado_ate('admin');
            $s1 = (string)($_POST['senha'] ?? '');
            if ($ate) {
                $erro = 'Muitas tentativas. Aguarde ' . max(1, (int)ceil(($ate - time()) / 60)) . ' minuto(s).';
            } elseif ($modo === 'definir') {
                if (mb_strlen($s1) < 10) $erro = 'A senha precisa ter pelo menos 10 caracteres.';
                elseif ($s1 !== (string)($_POST['senha2'] ?? '')) $erro = 'As senhas não conferem.';
                else {
                    $codigo = codigo_criar('admin', EMAIL_ADMIN, ['nova_senha' => password_hash($s1, PASSWORD_DEFAULT)]);
                    if (enviar_codigo_email(EMAIL_ADMIN, $codigo, 'o painel da Área de Apresentações')) { header('Location: ./' . ($p === 'redefinir' ? '?p=redefinir' : '')); exit; }
                    unset($_SESSION['pendente']);
                    $erro = 'Não foi possível enviar o e-mail. Verifique o remetente em config.php.';
                }
            } else {
                if (password_verify($s1, $db['admin']['senha'])) {
                    limpar_falhas('admin');
                    $codigo = codigo_criar('admin', EMAIL_ADMIN);
                    if (enviar_codigo_email(EMAIL_ADMIN, $codigo, 'o painel da Área de Apresentações')) { header('Location: ./'); exit; }
                    unset($_SESSION['pendente']);
                    $erro = 'Não foi possível enviar o e-mail com o código.';
                } else {
                    registrar_falha('admin');
                    $erro = 'Senha incorreta.';
                }
            }
        } elseif (($_POST['acao'] ?? '') === 'codigo') {
            $pend = codigo_pendente('admin');
            $r = codigo_conferir('admin', $_POST['codigo'] ?? '');
            if ($r === 'ok') {
                if (!empty($pend['nova_senha'])) {
                    base_alterar(function (&$db) use ($pend) { $db['admin']['senha'] = $pend['nova_senha']; });
                }
                unset($_SESSION['pendente']);
                session_regenerate_id(true);
                $_SESSION['admin'] = ['ult' => time()];
                base_alterar(function (&$db) { $db['admin']['ultimo_acesso'] = agora()->format(DATE_ATOM); });
                header('Location: ./'); exit;
            }
            $erro = $r === 'errado' ? 'Código incorreto.' : 'Código expirado ou com tentativas esgotadas. Comece de novo.';
        }
    }
    $pend = codigo_pendente('admin');
    if ($pend && time() > $pend['expira']) { unset($_SESSION['pendente']); $pend = null; }

    topo('Painel', ['classe' => 'admin entrada']);
    ?>
    <section class="noite entrada-sec">
    <div class="w entrada-grade">
      <div class="entrada-txt">
        <p class="sobretitulo">Painel do administrador</p>
        <h1>Área de apresentações</h1>
        <p class="lead">Crie áreas de download para cada cliente e evento.</p>
      </div>
      <div class="cartao">
      <?php if ($erro): ?><p class="aviso-box erro" role="alert"><?= h($erro) ?></p><?php endif; ?>
      <?php if ($pend): ?>
        <h2>Código de verificação</h2>
        <p class="passo">Enviamos um código para <b><?= h(mascarar_email(EMAIL_ADMIN)) ?></b>.</p>
        <form method="post" class="form">
          <?= csrf_campo() ?><input type="hidden" name="acao" value="codigo">
          <label for="codigo">Código</label>
          <input class="campo codigo" id="codigo" name="codigo" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required autofocus placeholder="000000">
          <button class="btn escuro" type="submit">Confirmar</button>
        </form>
        <p class="dica"><a class="link" href="?cancelar=1">Recomeçar</a></p>
      <?php elseif ($modo === 'definir'): ?>
        <h2><?= $configurado ? 'Redefinir senha' : 'Primeiro acesso' ?></h2>
        <p class="passo">Crie a senha do painel. Para confirmar, enviaremos um código para <b><?= h(mascarar_email(EMAIL_ADMIN)) ?></b>.</p>
        <form method="post" class="form">
          <?= csrf_campo() ?><input type="hidden" name="acao" value="senha">
          <label for="senha">Nova senha (mínimo 10 caracteres)</label>
          <input class="campo" id="senha" name="senha" type="password" autocomplete="new-password" minlength="10" required>
          <label for="senha2">Repita a senha</label>
          <input class="campo" id="senha2" name="senha2" type="password" autocomplete="new-password" minlength="10" required>
          <button class="btn escuro" type="submit">Enviar código</button>
        </form>
        <?php if ($configurado): ?><p class="dica"><a class="link" href="./">Voltar</a></p><?php endif; ?>
      <?php else: ?>
        <h2>Entrar</h2>
        <form method="post" class="form">
          <?= csrf_campo() ?><input type="hidden" name="acao" value="senha">
          <label for="senha">Senha do painel</label>
          <input class="campo" id="senha" name="senha" type="password" autocomplete="current-password" required autofocus>
          <button class="btn escuro" type="submit">Continuar</button>
        </form>
        <p class="dica"><a class="link" href="?p=redefinir">Esqueci a senha</a></p>
      <?php endif; ?>
      </div>
    </div>
    </section>
    <?php
    rodape();
    exit;
}

/* ============ Ações (administrador logado) ============ */

function mover_logo($area_id, $arq, &$erro) {
    if (empty($arq) || ($arq['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return null;
    if ($arq['error'] !== UPLOAD_ERR_OK) { $erro = 'Não foi possível receber o logo.'; return null; }
    $ext = extensao($arq['name']);
    if ($ext === 'jpeg') $ext = 'jpg';
    if (!in_array($ext, ['png', 'jpg', 'webp', 'gif', 'svg'], true)) { $erro = 'O logo deve ser PNG, JPG, WEBP, GIF ou SVG.'; return null; }
    if ($arq['size'] > 5 * 1024 * 1024) { $erro = 'O logo deve ter no máximo 5 MB.'; return null; }
    if ($ext === 'svg') {
        $c = (string)file_get_contents($arq['tmp_name']);
        if (stripos($c, '<svg') === false || preg_match('/<script|on\w+\s*=|javascript:/i', $c)) { $erro = 'SVG inválido.'; return null; }
    } elseif (!@getimagesize($arq['tmp_name'])) { $erro = 'O arquivo do logo não é uma imagem válida.'; return null; }
    move_uploaded_file($arq['tmp_name'], dir_dados('logos') . '/' . $area_id);
    return ['ext' => $ext, 'v' => novo_id(3)];
}
function erro_upload($cod, $nome) {
    $lim = tamanho_legivel(limite_upload_bytes());
    switch ($cod) {
        case UPLOAD_ERR_INI_SIZE: case UPLOAD_ERR_FORM_SIZE: return "“$nome” é maior que o limite do servidor ($lim).";
        case UPLOAD_ERR_PARTIAL: return "“$nome” chegou incompleto. Tente de novo.";
        default: return "Não foi possível receber “$nome” (erro $cod).";
    }
}
function apagar_pasta($d) {
    if (!is_dir($d)) return;
    foreach (scandir($d) as $f) if ($f !== '.' && $f !== '..') { is_dir("$d/$f") ? apagar_pasta("$d/$f") : @unlink("$d/$f"); }
    @rmdir($d);
}
function voltar_area($id, $ancora = '') {
    $destino = '?p=area&id=' . rawurlencode($id) . $ancora;
    // Envio com barra de progresso (XHR): devolve o endereço sem seguir o redirecionamento,
    // para não consumir os avisos antes da página recarregar.
    if (($_SERVER['HTTP_X_ENVIO'] ?? '') === '1') { header('Content-Type: text/plain'); echo $destino; exit; }
    header('Location: ' . $destino); exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Envio maior que post_max_size chega vazio.
    if (empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        flash('erro', 'O envio passou do limite do servidor (' . h(tamanho_legivel(limite_upload_bytes())) . '). Envie menos arquivos por vez ou aumente o limite (veja o LEIA-ME).');
        $volta = $_SERVER['REQUEST_URI'] ?? './';
        if (($_SERVER['HTTP_X_ENVIO'] ?? '') === '1') { echo ''; exit; }
        header('Location: ' . $volta); exit;
    }
    if (!csrf_ok()) { flash('erro', 'Sessão expirada. Tente novamente.'); header('Location: ./'); exit; }
    $acao = $_POST['acao'] ?? '';
    $id = (string)($_POST['id'] ?? '');

    if ($acao === 'parte') {
        $area = area_por_id($db, $id);
        if (!$area) responder_json(['erro' => 'Área não encontrada.'], 404);
        session_write_close();
        processar_parte($area);
    }

    if ($acao === 'importar') {
        $area = area_por_id($db, $id);
        $nome = nome_seguro($_POST['arquivo'] ?? '');
        $origem = dir_dados('entrada') . '/' . $nome;
        if (!$area || !is_file($origem)) { flash('erro', 'Arquivo não encontrado na pasta de entrada.'); voltar_area($id, '#arquivos'); }
        if (!in_array(extensao($nome), EXTENSOES_PERMITIDAS, true)) { flash('erro', '“' . h($nome) . '”: tipo de arquivo não permitido.'); voltar_area($id, '#arquivos'); }
        $fid = novo_id(8);
        $destino = dir_dados('arquivos/' . $id) . '/' . $fid;
        if (!@rename($origem, $destino)) { flash('erro', 'Não foi possível mover “' . h($nome) . '”.'); voltar_area($id, '#arquivos'); }
        adicionar_arquivo($id, $fid, $nome, filesize($destino));
        flash('ok', '“' . h($nome) . '” adicionado à área.');
        voltar_area($id, '#arquivos');
    }

    if ($acao === 'criar_link') {
        $area = area_por_id($db, $id);
        if (!$area) { flash('erro', 'Área não encontrada.'); header('Location: ./'); exit; }
        $pin = preg_replace('/\D/', '', (string)($_POST['pin'] ?? ''));
        $ate = (string)($_POST['ate'] ?? '');
        if (!data_valida($ate) || $ate < agora()->format('Y-m-d')) $ate = agora()->modify('+' . LINK_VALIDADE_DIAS . ' days')->format('Y-m-d');
        $manter = !empty($_POST['manter_token']) && !empty($area['link']['token']);
        if (!$manter && ($pin === '' || strlen($pin) < 4)) { flash('erro', 'Defina um PIN de 4 a 8 dígitos para proteger o link.'); voltar_area($id, '#link'); }
        base_alterar(function (&$db) use ($id, $pin, $ate, $manter) {
            foreach ($db['areas'] as &$a) if ($a['id'] === $id) {
                $token = ($manter && !empty($a['link']['token'])) ? $a['link']['token'] : novo_id(16);
                $pinHash = $a['link']['pin'] ?? '';
                if ($pin !== '') $pinHash = password_hash($pin, PASSWORD_DEFAULT);
                $a['link'] = ['token' => $token, 'pin' => $pinHash, 'expira' => $ate, 'criado_em' => agora()->format(DATE_ATOM), 'envios' => $a['link']['envios'] ?? 0];
            }
        });
        if ($pin !== '') $_SESSION['pin_mostrar'][$id] = $pin;
        flash('ok', $manter ? 'Link atualizado.' : 'Link de envio criado.');
        voltar_area($id, '#link');
    }

    if ($acao === 'revogar_link') {
        base_alterar(function (&$db) use ($id) { foreach ($db['areas'] as &$a) if ($a['id'] === $id) $a['link'] = null; });
        flash('ok', 'Link de envio revogado. Ele deixou de funcionar.');
        voltar_area($id, '#link');
    }

    if ($acao === 'sair') {
        unset($_SESSION['admin']); session_regenerate_id(true);
        header('Location: ./'); exit;
    }

    if ($acao === 'salvar_area') {
        $nova = ($id === '');
        $atual = $nova ? null : area_por_id($db, $id);
        if (!$nova && !$atual) { flash('erro', 'Área não encontrada.'); header('Location: ./'); exit; }
        $d = [
            'cliente' => trim((string)$_POST['cliente']),
            'evento' => trim((string)$_POST['evento']),
            'data' => (string)$_POST['data'],
            'local' => trim((string)($_POST['local'] ?? '')),
            'palestra_id' => (string)($_POST['palestra_id'] ?? ''),
            'tipo_personalizado' => trim((string)($_POST['tipo_personalizado'] ?? '')),
            'titulo_personalizado' => trim((string)($_POST['titulo_personalizado'] ?? '')),
            'subtitulo_personalizado' => trim((string)($_POST['subtitulo_personalizado'] ?? '')),
            'mensagem' => trim((string)($_POST['mensagem'] ?? '')),
            'email' => mb_strtolower(trim((string)$_POST['email'])),
            'expira' => (string)($_POST['expira'] ?? ''),
            'ativo' => !empty($_POST['ativo']),
        ];
        $senha = (string)($_POST['senha'] ?? '');
        $erros = [];
        if ($d['cliente'] === '') $erros[] = 'Informe o nome do cliente.';
        if ($d['evento'] === '') $erros[] = 'Informe o nome do evento.';
        if (!data_valida($d['data'])) $erros[] = 'Informe a data do evento.';
        if (!filter_var($d['email'], FILTER_VALIDATE_EMAIL)) $erros[] = 'Informe um e-mail de acesso válido.';
        if ($nova && $senha === '') $erros[] = 'Defina uma senha para o cliente.';
        if ($senha !== '' && mb_strlen($senha) < 8) $erros[] = 'A senha do cliente precisa ter pelo menos 8 caracteres.';
        if ($d['palestra_id'] !== '' && !palestra_por_id($db, $d['palestra_id'])) $d['palestra_id'] = '';
        if ($d['palestra_id'] === '' && $d['titulo_personalizado'] === '') $erros[] = 'Escolha a palestra ou escreva um título.';
        // Validade: por padrão, o dia do evento. Se a data mudou e a validade acompanhava a data, acompanha de novo.
        if (!data_valida($d['expira'])) $d['expira'] = $d['data'];
        if (!$nova && ($atual['expira'] ?? '') === ($atual['data'] ?? '') && ($_POST['expira'] ?? '') === $atual['expira'] && $d['data'] !== $atual['data']) $d['expira'] = $d['data'];

        $novoId = $nova ? novo_id(8) : $id;
        $erroLogo = '';
        $logo = mover_logo($novoId, $_FILES['logo'] ?? null, $erroLogo);
        if ($erroLogo) $erros[] = $erroLogo;
        if ($erros) {
            $_SESSION['form_area'] = $_POST;
            flash('erro', implode('<br>', array_map('h', $erros)));
            header('Location: ?p=area' . ($nova ? '' : '&id=' . rawurlencode($id))); exit;
        }
        base_alterar(function (&$db) use ($nova, $novoId, $d, $senha, $logo) {
            if ($nova) {
                $db['areas'][] = array_merge($d, [
                    'id' => $novoId, 'senha' => password_hash($senha, PASSWORD_DEFAULT), 'versao_acesso' => 1,
                    'logo' => $logo, 'arquivos' => [], 'acessos' => [], 'criado_em' => agora()->format(DATE_ATOM),
                ]);
                return;
            }
            foreach ($db['areas'] as &$a) if ($a['id'] === $novoId) {
                $a = array_merge($a, $d);
                if ($senha !== '') { $a['senha'] = password_hash($senha, PASSWORD_DEFAULT); $a['versao_acesso'] = ($a['versao_acesso'] ?? 1) + 1; }
                if ($logo) $a['logo'] = $logo;
                $a['alterado_em'] = agora()->format(DATE_ATOM);
            }
        });
        if ($senha !== '') $_SESSION['senha_mostrar'][$novoId] = $senha;
        flash('ok', $nova ? 'Área criada. Agora envie os arquivos.' : 'Alterações salvas.');
        voltar_area($novoId, $nova ? '#arquivos' : '');
    }

    $area = area_por_id($db, $id);
    if (in_array($acao, ['enviar_arquivos', 'remover_arquivo', 'reativar', 'desativar', 'remover_logo', 'excluir_area', 'renomear_arquivo', 'ordem'], true) && !$area) {
        flash('erro', 'Área não encontrada.'); header('Location: ./'); exit;
    }

    if ($acao === 'enviar_arquivos') {
        $pasta = dir_dados('arquivos/' . $id);
        $novos = []; $msgs = [];
        $f = $_FILES['arquivos'] ?? null;
        $n = $f ? count((array)$f['name']) : 0;
        for ($i = 0; $i < $n; $i++) {
            $nome = nome_seguro($f['name'][$i]);
            if ($f['error'][$i] === UPLOAD_ERR_NO_FILE) continue;
            if ($f['error'][$i] !== UPLOAD_ERR_OK) { $msgs[] = erro_upload($f['error'][$i], $nome); continue; }
            if (!in_array(extensao($nome), EXTENSOES_PERMITIDAS, true)) { $msgs[] = "“$nome”: tipo de arquivo não permitido."; continue; }
            $fid = novo_id(8);
            if (!move_uploaded_file($f['tmp_name'][$i], $pasta . '/' . $fid)) { $msgs[] = "Falha ao salvar “$nome”."; continue; }
            $novos[] = ['id' => $fid, 'nome' => $nome, 'tamanho' => filesize($pasta . '/' . $fid), 'enviado_em' => agora()->format(DATE_ATOM), 'downloads' => 0];
        }
        if ($novos) base_alterar(function (&$db) use ($id, $novos) {
            foreach ($db['areas'] as &$a) if ($a['id'] === $id) $a['arquivos'] = array_merge($a['arquivos'] ?? [], $novos);
        });
        if ($novos) flash('ok', count($novos) === 1 ? '1 arquivo enviado.' : count($novos) . ' arquivos enviados.');
        if ($msgs) flash('erro', implode('<br>', array_map('h', $msgs)));
        if (!$novos && !$msgs) flash('erro', 'Escolha ao menos um arquivo.');
        voltar_area($id, '#arquivos');
    }

    if ($acao === 'remover_arquivo') {
        $fid = (string)($_POST['arquivo'] ?? '');
        base_alterar(function (&$db) use ($id, $fid) {
            foreach ($db['areas'] as &$a) if ($a['id'] === $id) {
                $a['arquivos'] = array_values(array_filter($a['arquivos'], function ($f) use ($fid) { return $f['id'] !== $fid; }));
            }
        });
        if (preg_match('/^[a-f0-9]+$/', $fid)) @unlink(dir_dados('arquivos/' . $id) . '/' . $fid);
        flash('ok', 'Arquivo removido.');
        voltar_area($id, '#arquivos');
    }

    if ($acao === 'renomear_arquivo') {
        $fid = (string)($_POST['arquivo'] ?? '');
        $nome = nome_seguro($_POST['nome'] ?? '');
        base_alterar(function (&$db) use ($id, $fid, $nome) {
            foreach ($db['areas'] as &$a) if ($a['id'] === $id) foreach ($a['arquivos'] as &$f) if ($f['id'] === $fid) {
                if (extensao($nome) === '') $nome .= '.' . extensao($f['nome']);
                $f['nome'] = $nome;
            }
        });
        flash('ok', 'Nome do arquivo atualizado.');
        voltar_area($id, '#arquivos');
    }

    if ($acao === 'ordem') {
        $fid = (string)($_POST['arquivo'] ?? ''); $dir = ($_POST['dir'] ?? '') === 'cima' ? -1 : 1;
        base_alterar(function (&$db) use ($id, $fid, $dir) {
            foreach ($db['areas'] as &$a) if ($a['id'] === $id) {
                foreach ($a['arquivos'] as $i => $f) if ($f['id'] === $fid) {
                    $j = $i + $dir;
                    if (isset($a['arquivos'][$j])) { $t = $a['arquivos'][$j]; $a['arquivos'][$j] = $a['arquivos'][$i]; $a['arquivos'][$i] = $t; }
                    break;
                }
            }
        });
        voltar_area($id, '#arquivos');
    }

    if ($acao === 'reativar') {
        $ate = (string)($_POST['ate'] ?? '');
        if (!data_valida($ate) || $ate < agora()->format('Y-m-d')) { flash('erro', 'Escolha uma data de hoje em diante.'); voltar_area($id); }
        base_alterar(function (&$db) use ($id, $ate) {
            foreach ($db['areas'] as &$a) if ($a['id'] === $id) { $a['ativo'] = true; $a['expira'] = $ate; }
        });
        flash('ok', 'Acesso reativado até 23h59 de ' . h(data_br($ate)) . '.');
        voltar_area($id);
    }

    if ($acao === 'desativar') {
        base_alterar(function (&$db) use ($id) { foreach ($db['areas'] as &$a) if ($a['id'] === $id) $a['ativo'] = false; });
        flash('ok', 'Acesso desativado. O cliente verá a mensagem de acesso expirado.');
        voltar_area($id);
    }

    if ($acao === 'remover_logo') {
        base_alterar(function (&$db) use ($id) { foreach ($db['areas'] as &$a) if ($a['id'] === $id) $a['logo'] = null; });
        @unlink(dir_dados('logos') . '/' . $id);
        flash('ok', 'Logo removido.');
        voltar_area($id);
    }

    if ($acao === 'excluir_area') {
        if (($_POST['confirmar'] ?? '') !== 'EXCLUIR') { flash('erro', 'Para excluir, digite EXCLUIR.'); voltar_area($id, '#excluir'); }
        base_alterar(function (&$db) use ($id) {
            $db['areas'] = array_values(array_filter($db['areas'], function ($a) use ($id) { return $a['id'] !== $id; }));
        });
        apagar_pasta(dir_dados('arquivos/' . $id));
        @unlink(dir_dados('logos') . '/' . $id);
        flash('ok', 'Área “' . h($area['evento']) . '” excluída com todos os arquivos.');
        header('Location: ./'); exit;
    }

    if ($acao === 'salvar_palestra') {
        $tipo = trim((string)($_POST['tipo'] ?? ''));
        $titulo = trim((string)($_POST['titulo'] ?? ''));
        $sub = trim((string)($_POST['subtitulo'] ?? ''));
        if ($titulo === '' || $tipo === '') { flash('erro', 'Informe o tipo e o título.'); header('Location: ?p=palestras'); exit; }
        base_alterar(function (&$db) use ($id, $tipo, $titulo, $sub) {
            if ($id === '') { $db['palestras'][] = ['id' => novo_id(4), 'tipo' => $tipo, 'titulo' => $titulo, 'subtitulo' => $sub, 'criado_em' => agora()->format(DATE_ATOM)]; return; }
            foreach ($db['palestras'] as &$pl) if ($pl['id'] === $id) { $pl['tipo'] = $tipo; $pl['titulo'] = $titulo; $pl['subtitulo'] = $sub; }
        });
        flash('ok', $id === '' ? 'Item adicionado ao catálogo.' : 'Item atualizado.');
        header('Location: ?p=palestras'); exit;
    }

    if ($acao === 'excluir_palestra') {
        $uso = array_filter($db['areas'], function ($a) use ($id) { return ($a['palestra_id'] ?? '') === $id; });
        if ($uso) { flash('erro', 'Este item está em uso por ' . count($uso) . ' área(s) e não pode ser excluído.'); header('Location: ?p=palestras'); exit; }
        base_alterar(function (&$db) use ($id) {
            $db['palestras'] = array_values(array_filter($db['palestras'], function ($pl) use ($id) { return $pl['id'] !== $id; }));
        });
        flash('ok', 'Item excluído do catálogo.');
        header('Location: ?p=palestras'); exit;
    }

    header('Location: ./'); exit;
}

/* ============ Telas ============ */

$db = base_ler();
$nav = '<a href="./"' . ($p === 'painel' ? ' aria-current="page"' : '') . '>Áreas</a>'
    . '<a href="?p=palestras"' . ($p === 'palestras' ? ' aria-current="page"' : '') . '>Palestras e treinamentos</a>'
    . '<form method="post" class="inline">' . csrf_campo() . '<input type="hidden" name="acao" value="sair"><button class="link-nav" type="submit">Sair</button></form>';

/* ---------- Lista de áreas ---------- */
if ($p === 'painel') {
    $areas = $db['areas'];
    usort($areas, function ($x, $y) {
        $ex = area_expirada($x); $ey = area_expirada($y);
        if ($ex !== $ey) return $ex ? 1 : -1;
        return $ex ? strcmp($y['data'], $x['data']) : strcmp($x['data'], $y['data']);
    });
    topo('Áreas dos clientes', ['classe' => 'admin', 'nav' => $nav]);
    ?>
    <section class="adm-topo"><div class="w">
      <div class="adm-cab">
        <h1>Áreas dos clientes</h1>
        <a class="btn" href="?p=area">+ Nova área</a>
      </div>
      <p class="link-publico">Endereço para os clientes: <b><?= h(url_absoluta('')) ?></b>
        <button type="button" class="link" data-copiar="<?= h(url_absoluta('')) ?>">Copiar</button></p>
      <?php avisos_flash(); ?>
    </div></section>
    <section class="adm-lista"><div class="w">
    <?php if (!$areas): ?>
      <div class="vazio-adm"><h2>Nenhuma área ainda</h2><p>Crie a primeira área para um cliente e envie os arquivos da apresentação.</p><div class="row"><a class="btn escuro" href="?p=area">Criar área</a></div></div>
    <?php else: ?>
      <ul class="areas">
      <?php foreach ($areas as $a): $st = status_area($a); $t = titulo_da_area($db, $a);
        $dls = array_sum(array_map(function ($f) { return $f['downloads'] ?? 0; }, $a['arquivos'] ?? []));
        $ult = $a['acessos'] ? end($a['acessos'])['quando'] : ''; ?>
        <li class="<?= h($st[0]) ?>">
          <a href="?p=area&amp;id=<?= h(rawurlencode($a['id'])) ?>">
            <span class="mini-logo"><?php if (!empty($a['logo'])): ?><img src="<?= h(url('logo.php?id=' . rawurlencode($a['id']) . '&v=' . ($a['logo']['v'] ?? 1))) ?>" alt=""><?php else: ?><?= h(mb_substr($a['cliente'], 0, 2)) ?><?php endif; ?></span>
            <span class="a-info">
              <span class="a-cli"><?= h($a['cliente']) ?></span>
              <b><?= h($a['evento']) ?></b>
              <span class="a-pal"><?= h(trim($t['tipo'] . ': ' . $t['titulo'], ': ')) ?></span>
            </span>
            <span class="a-data"><b><?= h(data_br($a['data'])) ?></b><span class="chip <?= h($st[0]) ?>"><?= h($st[1]) ?></span></span>
            <span class="a-num"><?= count($a['arquivos'] ?? []) ?> arquivo(s) · <?= (int)$dls ?> download(s)<br><span>Último acesso: <?= h($ult ? data_hora_br($ult) : 'nunca') ?></span></span>
          </a>
        </li>
      <?php endforeach; ?>
      </ul>
    <?php endif; ?>
    </div></section>
    <?php
    rodape(['script' => '<script src="../ap.js"></script>']);
    exit;
}

/* ---------- Catálogo de palestras, reuniões e treinamentos ---------- */
if ($p === 'palestras') {
    $editar = isset($_GET['id']) ? palestra_por_id($db, (string)$_GET['id']) : null;
    $tipos = ['Palestra', 'Treinamento', 'Workshop', 'Reunião', 'Mentoria', 'Painel'];
    foreach ($db['palestras'] as $pl) if (!in_array($pl['tipo'], $tipos, true)) $tipos[] = $pl['tipo'];
    topo('Palestras e treinamentos', ['classe' => 'admin', 'nav' => $nav]);
    ?>
    <section class="adm-topo"><div class="w">
      <div class="adm-cab"><h1>Palestras e treinamentos</h1></div>
      <p class="lead-adm">O catálogo que aparece ao criar uma área. Em cada área você ainda pode usar uma variação do título.</p>
      <?php avisos_flash(); ?>
    </div></section>
    <section class="adm-lista"><div class="w adm-duas">
      <ul class="catalogo">
      <?php foreach ($db['palestras'] as $pl):
        $uso = count(array_filter($db['areas'], function ($a) use ($pl) { return ($a['palestra_id'] ?? '') === $pl['id']; })); ?>
        <li>
          <span class="tipo-chip"><?= h($pl['tipo']) ?></span>
          <b><?= h($pl['titulo']) ?></b>
          <?php if ($pl['subtitulo']): ?><span class="sub"><?= h($pl['subtitulo']) ?></span><?php endif; ?>
          <span class="uso">Usado em <?= $uso ?> área(s)</span>
          <span class="acoes">
            <a class="link" href="?p=palestras&amp;id=<?= h($pl['id']) ?>#form">Editar</a>
            <?php if (!$uso): ?>
            <form method="post" class="inline" data-confirmar="Excluir “<?= h($pl['titulo']) ?>” do catálogo?">
              <?= csrf_campo() ?><input type="hidden" name="acao" value="excluir_palestra"><input type="hidden" name="id" value="<?= h($pl['id']) ?>">
              <button class="link perigo" type="submit">Excluir</button>
            </form>
            <?php endif; ?>
          </span>
        </li>
      <?php endforeach; ?>
      </ul>
      <form method="post" class="painel-form" id="form">
        <h2><?= $editar ? 'Editar item' : 'Adicionar ao catálogo' ?></h2>
        <?= csrf_campo() ?><input type="hidden" name="acao" value="salvar_palestra"><input type="hidden" name="id" value="<?= h($editar['id'] ?? '') ?>">
        <label for="tipo">Tipo</label>
        <input class="campo" id="tipo" name="tipo" list="tipos" required value="<?= h($editar['tipo'] ?? 'Palestra') ?>">
        <datalist id="tipos"><?php foreach ($tipos as $tp): ?><option value="<?= h($tp) ?>"><?php endforeach; ?></datalist>
        <label for="titulo">Título</label>
        <input class="campo" id="titulo" name="titulo" required value="<?= h($editar['titulo'] ?? '') ?>">
        <label for="subtitulo">Subtítulo (opcional)</label>
        <input class="campo" id="subtitulo" name="subtitulo" value="<?= h($editar['subtitulo'] ?? '') ?>">
        <div class="row"><button class="btn escuro" type="submit"><?= $editar ? 'Salvar' : 'Adicionar' ?></button>
        <?php if ($editar): ?><a class="btn alt" href="?p=palestras">Cancelar</a><?php endif; ?></div>
      </form>
    </div></section>
    <?php
    rodape(['script' => '<script src="../ap.js"></script>']);
    exit;
}

/* ---------- Criar / editar área ---------- */
if ($p === 'area') {
    $id = (string)($_GET['id'] ?? '');
    $a = $id !== '' ? area_por_id($db, $id) : null;
    if ($id !== '' && !$a) { flash('erro', 'Área não encontrada.'); header('Location: ./'); exit; }
    $nova = !$a;
    $v = $_SESSION['form_area'] ?? ($a ?: ['ativo' => true, 'palestra_id' => $db['palestras'][0]['id'] ?? '']);
    unset($_SESSION['form_area']);
    $senhaMostrar = $a ? ($_SESSION['senha_mostrar'][$a['id']] ?? '') : '';
    if ($a) unset($_SESSION['senha_mostrar'][$a['id']]);
    $temPersonalizado = ($v['titulo_personalizado'] ?? '') !== '' || ($v['tipo_personalizado'] ?? '') !== '';

    topo($nova ? 'Nova área' : $a['evento'], ['classe' => 'admin', 'nav' => $nav]);
    ?>
    <section class="adm-topo"><div class="w">
      <p class="voltar"><a href="./">← Todas as áreas</a></p>
      <div class="adm-cab">
        <h1><?= $nova ? 'Nova área' : h($a['evento']) ?></h1>
        <?php if (!$nova): ?><a class="btn alt" href="<?= h(url('area.php?previa=' . rawurlencode($a['id']))) ?>">Ver como o cliente</a><?php endif; ?>
      </div>
      <?php
        if (!$nova && isset($_GET['enviados'])) {
            $qt = max(1, (int)$_GET['enviados']);
            echo '<p class="aviso-box ok" role="status">' . $qt . ($qt === 1 ? ' arquivo enviado.' : ' arquivos enviados.') . '</p>';
        }
        avisos_flash();
      ?>
    </div></section>

    <?php if (!$nova): $st = status_area($a); $fim = fim_do_acesso($a);
      $tituloArea = titulo_da_area($db, $a);
      $texto = "Olá!\n\nOs materiais do evento {$a['evento']} já estão disponíveis para download.\n\n"
        . "Acesse: " . url_absoluta('') . "\nE-mail: {$a['email']}\nSenha: " . ($senhaMostrar !== '' ? $senhaMostrar : '[a senha que você definiu]')
        . "\n\nNo acesso, enviaremos um código de verificação para este e-mail. A área fica disponível até 23h59 de " . $fim->format('d/m/Y') . ".\n\nAbraço,\nMarcus Lemos"; ?>
    <section class="adm-bloco"><div class="w adm-status">
      <div class="status-box <?= h($st[0]) ?>">
        <span class="chip <?= h($st[0]) ?>"><?= h($st[1]) ?></span>
        <p><?php if ($st[0] === 'ativo'): ?>O cliente pode entrar até <b>23h59 de <?= h($fim->format('d/m/Y')) ?></b>.
          <?php elseif ($st[0] === 'expirado'): ?>Expirou às 23h59 de <?= h($fim->format('d/m/Y')) ?>. O cliente vê a mensagem de acesso expirado.
          <?php else: ?>Acesso desligado manualmente. O cliente vê a mensagem de acesso expirado.<?php endif; ?></p>
        <form method="post" class="reativar">
          <?= csrf_campo() ?><input type="hidden" name="acao" value="reativar"><input type="hidden" name="id" value="<?= h($a['id']) ?>">
          <label for="ate"><?= $st[0] === 'ativo' ? 'Estender até' : 'Reativar até' ?></label>
          <input class="campo" type="date" id="ate" name="ate" min="<?= h(agora()->format('Y-m-d')) ?>" value="<?= h(max(agora()->modify('+7 days')->format('Y-m-d'), $a['expira'] ?? '')) ?>" required>
          <button class="btn" type="submit"><?= $st[0] === 'ativo' ? 'Estender' : 'Reativar' ?></button>
        </form>
        <?php if ($st[0] === 'ativo'): ?>
        <form method="post" data-confirmar="Desativar o acesso agora?">
          <?= csrf_campo() ?><input type="hidden" name="acao" value="desativar"><input type="hidden" name="id" value="<?= h($a['id']) ?>">
          <button class="link perigo" type="submit">Desativar acesso agora</button>
        </form>
        <?php endif; ?>
      </div>
      <div class="convite">
        <h2>Mensagem para o cliente</h2>
        <?php if ($senhaMostrar !== ''): ?><p class="aviso-box ok">A senha aparece aqui só agora. Copie a mensagem antes de sair desta página.</p><?php endif; ?>
        <pre id="convite"><?= h($texto) ?></pre>
        <div class="row"><button type="button" class="btn escuro" data-copiar-de="convite">Copiar mensagem</button></div>
      </div>
    </div></section>
    <?php endif; ?>

    <?php if (!$nova): ?>
    <section class="adm-bloco gelo" id="arquivos"><div class="w">
      <h2>Arquivos</h2>
      <?php $arqs = $a['arquivos'] ?? []; if ($arqs): ?>
      <ul class="arq-adm">
        <?php foreach ($arqs as $i => $f): ?>
        <li>
          <span class="ext"><?= h(strtoupper(extensao($f['nome']))) ?></span>
          <span class="arq-info">
            <form method="post" class="renomear">
              <?= csrf_campo() ?><input type="hidden" name="acao" value="renomear_arquivo"><input type="hidden" name="id" value="<?= h($a['id']) ?>"><input type="hidden" name="arquivo" value="<?= h($f['id']) ?>">
              <input class="campo-nome" name="nome" value="<?= h($f['nome']) ?>" aria-label="Nome do arquivo">
              <button class="link" type="submit">Salvar nome</button>
            </form>
            <span><?= h(tamanho_legivel($f['tamanho'])) ?> · enviado em <?= h(data_hora_br($f['enviado_em'])) ?> · <b><?= (int)($f['downloads'] ?? 0) ?> download(s)</b><?= !empty($f['ultimo_download']) ? ' · último em ' . h(data_hora_br($f['ultimo_download'])) : '' ?></span>
          </span>
          <span class="acoes">
            <form method="post" class="inline"><?= csrf_campo() ?><input type="hidden" name="acao" value="ordem"><input type="hidden" name="id" value="<?= h($a['id']) ?>"><input type="hidden" name="arquivo" value="<?= h($f['id']) ?>"><input type="hidden" name="dir" value="cima"><button class="seta-ord" type="submit" aria-label="Subir" <?= $i === 0 ? 'disabled' : '' ?>>↑</button></form>
            <form method="post" class="inline"><?= csrf_campo() ?><input type="hidden" name="acao" value="ordem"><input type="hidden" name="id" value="<?= h($a['id']) ?>"><input type="hidden" name="arquivo" value="<?= h($f['id']) ?>"><input type="hidden" name="dir" value="baixo"><button class="seta-ord" type="submit" aria-label="Descer" <?= $i === count($arqs) - 1 ? 'disabled' : '' ?>>↓</button></form>
            <a class="link" href="<?= h(url('baixar.php?f=' . rawurlencode($f['id']) . '&previa=' . rawurlencode($a['id']))) ?>">Baixar</a>
            <form method="post" class="inline" data-confirmar="Remover “<?= h($f['nome']) ?>”?"><?= csrf_campo() ?><input type="hidden" name="acao" value="remover_arquivo"><input type="hidden" name="id" value="<?= h($a['id']) ?>"><input type="hidden" name="arquivo" value="<?= h($f['id']) ?>"><button class="link perigo" type="submit">Remover</button></form>
          </span>
        </li>
        <?php endforeach; ?>
      </ul>
      <?php else: ?><p>Nenhum arquivo enviado ainda.</p><?php endif; ?>
      <form method="post" enctype="multipart/form-data" class="upload" data-upload data-parte="<?= (int)tamanho_parte() ?>" data-max="<?= (int)TAMANHO_MAXIMO_ARQUIVO ?>">
        <?= csrf_campo() ?><input type="hidden" name="acao" value="enviar_arquivos"><input type="hidden" name="id" value="<?= h($a['id']) ?>">
        <label class="soltar">
          <input type="file" name="arquivos[]" multiple required accept="<?= h('.' . implode(',.', EXTENSOES_PERMITIDAS)) ?>">
          <span><b>Escolha ou arraste os arquivos aqui</b><br>PDF, PowerPoint, Keynote, vídeos, imagens e outros. Até <?= h(tamanho_legivel(TAMANHO_MAXIMO_ARQUIVO)) ?> por arquivo. Arquivos grandes são enviados em partes; não feche a página durante o envio.</span>
        </label>
        <div class="progresso" hidden><span></span></div>
        <p class="progresso-txt" aria-live="polite"></p>
        <button class="btn escuro" type="submit">Enviar arquivos</button>
      </form>
      <?php $entrada = array_values(array_filter(scandir(dir_dados('entrada')) ?: [], function ($n) { return $n[0] !== '.' && is_file(dir_dados('entrada') . '/' . $n); })); ?>
      <details class="ftp" <?= $entrada ? 'open' : '' ?>>
        <summary>Enviar pelo Gerenciador de Arquivos ou FTP<?= $entrada ? ' (' . count($entrada) . ' arquivo(s) aguardando)' : '' ?></summary>
        <p>Alternativa para arquivos muito grandes: envie para a pasta <code>apresentacoes/dados/entrada/</code> pelo cPanel ou por FTP e adicione aqui.</p>
        <?php if ($entrada): ?>
        <ul class="entrada-lista">
          <?php foreach ($entrada as $n): ?>
          <li><span><b><?= h($n) ?></b> · <?= h(tamanho_legivel(filesize(dir_dados('entrada') . '/' . $n))) ?></span>
            <form method="post" class="inline"><?= csrf_campo() ?><input type="hidden" name="acao" value="importar"><input type="hidden" name="id" value="<?= h($a['id']) ?>"><input type="hidden" name="arquivo" value="<?= h($n) ?>"><button class="btn" type="submit">Adicionar a esta área</button></form></li>
          <?php endforeach; ?>
        </ul>
        <?php else: ?><p class="opc">Nenhum arquivo na pasta de entrada.</p><?php endif; ?>
      </details>
    </div></section>

    <section class="adm-bloco" id="link"><div class="w">
      <h2>Link de envio protegido</h2>
      <p class="lead-adm">Uma página só para <b>enviar arquivos</b> a esta área, sem entrar no painel. Abra o link em qualquer aparelho ou rede (celular, casa) e envie — útil quando o computador do trabalho bloqueia uploads. Protegido por PIN e com validade.</p>
      <?php $temLink = !empty($a['link']['token']); $linkValido = $temLink && link_valido($a); $pinMostrar = $_SESSION['pin_mostrar'][$a['id']] ?? ''; unset($_SESSION['pin_mostrar'][$a['id']]); ?>
      <?php if ($temLink): $u = link_envio_url($a['link']['token']); ?>
        <div class="link-box">
          <p class="chip <?= $linkValido ? 'ativo' : 'expirado' ?>"><?= $linkValido ? 'Link ativo até 23h59 de ' . h(data_br($a['link']['expira'])) : 'Link expirado em ' . h(data_br($a['link']['expira'])) ?></p>
          <label>Endereço do link</label>
          <div class="link-copia">
            <input class="campo" readonly value="<?= h($u) ?>" onclick="this.select()">
            <button type="button" class="btn" data-copiar="<?= h($u) ?>">Copiar</button>
          </div>
          <?php if ($pinMostrar !== ''): ?>
            <p class="aviso-box ok">PIN deste link: <b style="font-size:20px;letter-spacing:2px"><?= h($pinMostrar) ?></b> — anote agora; por segurança ele não volta a aparecer.</p>
          <?php else: ?>
            <p class="opc">O PIN foi definido por você. Se esqueceu, gere um novo PIN abaixo.</p>
          <?php endif; ?>
          <p class="envios-link"><?= (int)($a['link']['envios'] ?? 0) ?> arquivo(s) já enviados por este link.</p>
        </div>
      <?php endif; ?>

      <form method="post" class="painel-form link-form">
        <?= csrf_campo() ?><input type="hidden" name="acao" value="criar_link"><input type="hidden" name="id" value="<?= h($a['id']) ?>">
        <h3><?= $temLink ? 'Renovar ou trocar o PIN' : 'Criar o link' ?></h3>
        <div class="duas">
          <div>
            <label for="pin">PIN de acesso <span class="opc"><?= $temLink ? '4 a 8 dígitos · deixe em branco para manter o atual' : '4 a 8 dígitos' ?></span></label>
            <div class="senha-wrap">
              <input class="campo" id="pin" name="pin" inputmode="numeric" pattern="[0-9]{4,8}" maxlength="8" <?= $temLink ? '' : 'required' ?> autocomplete="off">
              <button type="button" class="ver-senha" data-gerar-pin="pin">Gerar</button>
            </div>
          </div>
          <div>
            <label for="ate-link">Validade do link <span class="opc">23h59 deste dia</span></label>
            <input class="campo" type="date" id="ate-link" name="ate" min="<?= h(agora()->format('Y-m-d')) ?>" value="<?= h($temLink ? $a['link']['expira'] : agora()->modify('+' . LINK_VALIDADE_DIAS . ' days')->format('Y-m-d')) ?>">
          </div>
        </div>
        <?php if ($temLink): ?><input type="hidden" name="manter_token" value="1"><?php endif; ?>
        <div class="row">
          <button class="btn escuro" type="submit"><?= $temLink ? 'Atualizar link' : 'Criar link de envio' ?></button>
          <?php if ($temLink): ?><button class="link perigo" type="submit" form="form-revogar-link">Revogar link</button><?php endif; ?>
        </div>
      </form>
      <?php if ($temLink): ?>
      <form method="post" id="form-revogar-link" data-confirmar="Revogar o link? Ele deixará de funcionar imediatamente."><?= csrf_campo() ?><input type="hidden" name="acao" value="revogar_link"><input type="hidden" name="id" value="<?= h($a['id']) ?>"></form>
      <?php endif; ?>
    </div></section>
    <?php endif; ?>

    <section class="adm-bloco"><div class="w">
      <h2><?= $nova ? 'Dados da área' : 'Dados da área' ?></h2>
      <form method="post" enctype="multipart/form-data" class="painel-form grade-form">
        <?= csrf_campo() ?><input type="hidden" name="acao" value="salvar_area"><input type="hidden" name="id" value="<?= h($a['id'] ?? '') ?>">
        <fieldset>
          <legend>Cliente e evento</legend>
          <label for="cliente">Nome do cliente</label>
          <input class="campo" id="cliente" name="cliente" required value="<?= h($v['cliente'] ?? '') ?>" placeholder="Ex.: Embraer">
          <label for="logo">Logo do cliente <span class="opc">PNG, JPG, WEBP ou SVG · fundo transparente fica melhor</span></label>
          <?php if (!empty($a['logo'])): ?>
            <div class="logo-atual"><img src="<?= h(url('logo.php?id=' . rawurlencode($a['id']) . '&v=' . ($a['logo']['v'] ?? 1))) ?>" alt="Logo atual">
              <button class="link perigo" type="submit" form="form-remover-logo">Remover logo</button></div>
          <?php endif; ?>
          <input class="campo" id="logo" name="logo" type="file" accept=".png,.jpg,.jpeg,.webp,.gif,.svg">
          <label for="evento">Nome do evento</label>
          <input class="campo" id="evento" name="evento" required value="<?= h($v['evento'] ?? '') ?>" placeholder="Ex.: Convenção de Vendas 2027">
          <div class="duas">
            <div><label for="data">Data do evento</label>
            <input class="campo" id="data" name="data" type="date" required value="<?= h($v['data'] ?? '') ?>"></div>
            <div><label for="local">Local <span class="opc">opcional</span></label>
            <input class="campo" id="local" name="local" value="<?= h($v['local'] ?? '') ?>" placeholder="Ex.: São Paulo (SP)"></div>
          </div>
        </fieldset>
        <fieldset>
          <legend>Palestra, reunião ou treinamento</legend>
          <label for="palestra_id">Do catálogo</label>
          <select class="campo" id="palestra_id" name="palestra_id">
            <option value="">— Nenhum (usar só o título abaixo) —</option>
            <?php foreach ($db['palestras'] as $pl): ?>
              <option value="<?= h($pl['id']) ?>" <?= ($v['palestra_id'] ?? '') === $pl['id'] ? 'selected' : '' ?>><?= h($pl['tipo'] . ' · ' . $pl['titulo']) ?></option>
            <?php endforeach; ?>
          </select>
          <p class="opc"><a href="?p=palestras">Gerenciar catálogo</a></p>
          <details class="variacao" <?= $temPersonalizado ? 'open' : '' ?>>
            <summary>Usar uma variação do nome neste evento</summary>
            <label for="tipo_personalizado">Tipo <span class="opc">ex.: Palestra, Treinamento, Reunião</span></label>
            <input class="campo" id="tipo_personalizado" name="tipo_personalizado" list="tipos-a" value="<?= h($v['tipo_personalizado'] ?? '') ?>">
            <datalist id="tipos-a"><option value="Palestra"><option value="Treinamento"><option value="Workshop"><option value="Reunião"><option value="Mentoria"></datalist>
            <label for="titulo_personalizado">Título exibido ao cliente</label>
            <input class="campo" id="titulo_personalizado" name="titulo_personalizado" value="<?= h($v['titulo_personalizado'] ?? '') ?>">
            <label for="subtitulo_personalizado">Subtítulo</label>
            <input class="campo" id="subtitulo_personalizado" name="subtitulo_personalizado" value="<?= h($v['subtitulo_personalizado'] ?? '') ?>">
          </details>
          <label for="mensagem">Recado para o cliente <span class="opc">opcional, aparece acima dos arquivos</span></label>
          <textarea class="campo" id="mensagem" name="mensagem" rows="3"><?= h($v['mensagem'] ?? '') ?></textarea>
        </fieldset>
        <fieldset>
          <legend>Acesso do cliente</legend>
          <label for="email">E-mail de acesso <span class="opc">recebe o código de verificação</span></label>
          <input class="campo" id="email" name="email" type="email" required value="<?= h($v['email'] ?? '') ?>">
          <label for="senha"><?= $nova ? 'Senha' : 'Nova senha' ?> <span class="opc"><?= $nova ? 'mínimo 8 caracteres' : 'deixe em branco para manter a atual' ?></span></label>
          <div class="senha-wrap">
            <input class="campo" id="senha" name="senha" type="text" autocomplete="new-password" minlength="8" <?= $nova ? 'required' : '' ?>>
            <button type="button" class="ver-senha" data-gerar="senha">Gerar</button>
          </div>
          <div class="duas">
            <div><label for="expira">Acesso válido até <span class="opc">23h59 deste dia</span></label>
            <input class="campo" id="expira" name="expira" type="date" value="<?= h($v['expira'] ?? '') ?>" placeholder="dia do evento"></div>
            <div class="check"><label><input type="checkbox" name="ativo" value="1" <?= !empty($v['ativo']) ? 'checked' : '' ?>> Acesso ativo</label></div>
          </div>
          <p class="opc">Se deixar a validade em branco, o acesso expira às 23h59 do dia do evento.</p>
        </fieldset>
        <div class="row"><button class="btn escuro" type="submit"><?= $nova ? 'Criar área' : 'Salvar alterações' ?></button></div>
      </form>
      <?php if (!$nova): ?>
      <form method="post" id="form-remover-logo" data-confirmar="Remover o logo?"><?= csrf_campo() ?><input type="hidden" name="acao" value="remover_logo"><input type="hidden" name="id" value="<?= h($a['id']) ?>"></form>
      <?php endif; ?>
    </div></section>

    <?php if (!$nova): ?>
    <section class="adm-bloco"><div class="w adm-duas">
      <div>
        <h2>Últimos acessos</h2>
        <?php if (empty($a['acessos'])): ?><p>O cliente ainda não entrou.</p><?php else: ?>
        <ul class="acessos"><?php foreach (array_reverse($a['acessos']) as $ac): ?><li><?= h(data_hora_br($ac['quando'])) ?> <span>IP <?= h($ac['ip']) ?></span></li><?php endforeach; ?></ul>
        <?php endif; ?>
      </div>
      <form method="post" class="excluir" id="excluir" data-confirmar="Excluir esta área e todos os arquivos? Não dá para desfazer.">
        <h2>Excluir área</h2>
        <p>Apaga a área, o logo e todos os arquivos do servidor. Digite <b>EXCLUIR</b> para confirmar.</p>
        <?= csrf_campo() ?><input type="hidden" name="acao" value="excluir_area"><input type="hidden" name="id" value="<?= h($a['id']) ?>">
        <input class="campo" name="confirmar" autocomplete="off" aria-label="Digite EXCLUIR">
        <button class="btn perigo" type="submit">Excluir definitivamente</button>
      </form>
    </div></section>
    <?php endif; ?>
    <?php
    rodape(['script' => '<script src="../ap.js"></script>']);
    exit;
}

header('Location: ./');
