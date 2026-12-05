<?php
/* Área do cliente — entrada com e-mail, senha e código enviado por e-mail. */
require __DIR__ . '/lib.php';
iniciar_sessao();

$erro = '';
$expirado = false;
$info = '';

// Já está dentro? Vai direto para os arquivos.
if (cliente_logado()) ir('area.php');

if (isset($_GET['cancelar'])) { unset($_SESSION['pendente']); ir(''); }
if (isset($_GET['expirado'])) $expirado = true;
if (isset($_GET['saiu'])) $info = 'Você saiu da área do cliente.';

// Modo PIN: o cliente chega por um link com token (?t=...). Mostra a tela de PIN.
$areaPin = null;
$token = (string)($_REQUEST['t'] ?? ($_SESSION['area_pin_token'] ?? ''));
if ($token !== '') {
    $areaPin = area_por_token_cliente(base_ler(), $token);
    if ($areaPin && modo_acesso($areaPin) === 'pin') {
        $_SESSION['area_pin_token'] = $areaPin['acesso_token'];
        if (area_expirada($areaPin)) { unset($_SESSION['area_pin_token']); $expirado = true; $areaPin = null; }
    } else {
        $areaPin = null;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok()) {
        $erro = 'A página ficou aberta por muito tempo. Tente novamente.';
    } else {
        $acao = $_POST['acao'] ?? '';

        if ($acao === 'pin_area') {
            $db = base_ler();
            $area = area_por_token_cliente($db, (string)($_POST['token'] ?? ''));
            if (!$area || modo_acesso($area) !== 'pin') {
                $erro = 'Link inválido. Peça um novo.';
            } elseif (area_expirada($area)) {
                unset($_SESSION['area_pin_token']); $expirado = true; $areaPin = null;
            } else {
                $chave = 'areapin:' . $area['id'];
                $ate = bloqueado_ate($chave);
                if ($ate) {
                    $erro = 'Muitas tentativas. Aguarde ' . max(1, (int)ceil(($ate - time()) / 60)) . ' minuto(s).';
                } elseif (!empty($area['pin']) && password_verify(preg_replace('/\D/', '', (string)($_POST['pin'] ?? '')), $area['pin'])) {
                    limpar_falhas($chave);
                    session_regenerate_id(true);
                    $_SESSION['cliente'] = ['area' => $area['id'], 'ult' => time(), 'versao' => $area['versao_acesso'] ?? 1];
                    unset($_SESSION['area_pin_token']);
                    base_alterar(function (&$db) use ($area) {
                        foreach ($db['areas'] as &$a) if ($a['id'] === $area['id']) {
                            $a['acessos'][] = ['quando' => agora()->format(DATE_ATOM), 'ip' => ip_cliente()];
                            $a['acessos'] = array_slice($a['acessos'], -30);
                        }
                    });
                    ir('area.php');
                } else {
                    registrar_falha($chave);
                    $erro = 'PIN incorreto.';
                }
            }
        }

        if ($acao === 'entrar') {
            $email = mb_strtolower(trim((string)($_POST['email'] ?? '')));
            $senha = (string)($_POST['senha'] ?? '');
            $ate = bloqueado_ate($email);
            if ($ate) {
                $erro = 'Muitas tentativas. Aguarde ' . max(1, (int)ceil(($ate - time()) / 60)) . ' minuto(s) e tente de novo.';
            } elseif ($email === '' || $senha === '') {
                $erro = 'Informe o e-mail e a senha.';
            } else {
                $db = base_ler();
                $achadas = [];
                foreach ($db['areas'] as $a) {
                    if (modo_acesso($a) === 'login' && mb_strtolower($a['email'] ?? '') === $email && !empty($a['senha']) && password_verify($senha, $a['senha'])) {
                        $achadas[] = $a;
                    }
                }
                if (!$achadas) {
                    registrar_falha($email);
                    $erro = 'E-mail ou senha incorretos.';
                } else {
                    limpar_falhas($email);
                    $validas = array_values(array_filter($achadas, function ($a) { return !area_expirada($a); }));
                    if (!$validas) {
                        $expirado = true;
                    } else {
                        usort($validas, function ($x, $y) { return strcmp($x['data'], $y['data']); });
                        $area = $validas[0];
                        $codigo = codigo_criar('cliente', $email, ['area' => $area['id']]);
                        if (enviar_codigo_email($email, $codigo, 'os arquivos do evento ' . $area['evento'])) {
                            ir('');
                        }
                        unset($_SESSION['pendente']);
                        $erro = 'Não foi possível enviar o código agora. Tente novamente em instantes ou escreva para ' . h(EMAIL_CONTATO) . '.';
                    }
                }
            }
        }

        if ($acao === 'codigo') {
            $p = codigo_pendente('cliente');
            $r = codigo_conferir('cliente', $_POST['codigo'] ?? '');
            if ($r === 'ok') {
                $db = base_ler();
                $area = area_por_id($db, $p['area']);
                unset($_SESSION['pendente']);
                if (!$area || area_expirada($area)) {
                    $expirado = true;
                } else {
                    session_regenerate_id(true);
                    $_SESSION['cliente'] = ['area' => $area['id'], 'ult' => time(), 'versao' => $area['versao_acesso'] ?? 1];
                    base_alterar(function (&$db) use ($area) {
                        foreach ($db['areas'] as &$a) if ($a['id'] === $area['id']) {
                            $a['acessos'][] = ['quando' => agora()->format(DATE_ATOM), 'ip' => ip_cliente()];
                            $a['acessos'] = array_slice($a['acessos'], -30);
                        }
                    });
                    ir('area.php');
                }
            } elseif ($r === 'errado') {
                $erro = 'Código incorreto. Confira o e-mail e tente de novo.';
            } elseif ($r === 'esgotado') {
                $erro = 'Muitas tentativas com código errado. Entre novamente para receber um novo código.';
            } else {
                $erro = 'O código expirou. Entre novamente para receber um novo código.';
            }
        }

        if ($acao === 'reenviar') {
            $p = codigo_pendente('cliente');
            if (!$p) {
                $erro = 'Entre novamente para receber um novo código.';
            } elseif (time() - $p['enviado'] < 60) {
                $erro = 'Aguarde um minuto antes de pedir outro código.';
            } else {
                $area = area_por_id(base_ler(), $p['area']);
                if (!$area || area_expirada($area)) { unset($_SESSION['pendente']); $expirado = true; }
                else {
                    $codigo = codigo_criar('cliente', $p['email'], ['area' => $area['id']]);
                    $info = enviar_codigo_email($p['email'], $codigo, 'os arquivos do evento ' . $area['evento'])
                        ? 'Enviamos um novo código.' : 'Não foi possível reenviar agora. Tente em instantes.';
                }
            }
        }
    }
}

$pend = $expirado ? null : codigo_pendente('cliente');
if ($pend && time() > $pend['expira']) { unset($_SESSION['pendente']); $pend = null; }

topo('Área do cliente', ['classe' => 'entrada']);
?>
<section class="noite entrada-sec">
<div class="w entrada-grade">
<div class="entrada-txt">
<p class="sobretitulo">Área do cliente</p>
<h1>Materiais do seu evento</h1>
<p class="lead"><?= $areaPin ? 'Digite o PIN que você recebeu para acessar os materiais do seu evento.' : 'Acesse as apresentações e os arquivos preparados para o seu evento com o e-mail e a senha que você recebeu.' ?></p>
</div>

<div class="cartao" aria-live="polite">
<?php if ($expirado): ?>
  <div class="expirou">
    <span class="selo" aria-hidden="true">!</span>
    <h2>Acesso expirado</h2>
    <p><?= mensagem_expirado() ?></p>
    <div class="row"><a class="btn escuro" href="<?= h(url('?cancelar=1')) ?>">Voltar</a></div>
  </div>

<?php elseif ($areaPin): ?>
  <h2>Digite o PIN</h2>
  <p class="passo">Informe o PIN de acesso aos materiais de <b><?= h($areaPin['evento']) ?></b>.</p>
  <?php if ($erro): ?><p class="aviso-box erro" role="alert"><?= h($erro) ?></p><?php endif; ?>
  <form method="post" action="<?= h(url('')) ?>" class="form">
    <?= csrf_campo() ?>
    <input type="hidden" name="acao" value="pin_area">
    <input type="hidden" name="token" value="<?= h($areaPin['acesso_token']) ?>">
    <label for="pin">PIN</label>
    <input class="campo codigo" id="pin" name="pin" inputmode="numeric" autocomplete="off" pattern="[0-9]{4,8}" maxlength="8" required autofocus placeholder="----">
    <button class="btn escuro" type="submit">Entrar</button>
  </form>
  <p class="dica">Não recebeu o PIN? Escreva para <a href="mailto:<?= h(EMAIL_CONTATO) ?>"><?= h(EMAIL_CONTATO) ?></a>.</p>

<?php elseif ($pend): ?>
  <h2>Verificação em duas etapas</h2>
  <p class="passo">Enviamos um código de 6 dígitos para <b><?= h(mascarar_email($pend['email'])) ?></b>. Ele vale por <?= CODIGO_VALIDADE_MIN ?> minutos.</p>
  <?php if ($erro): ?><p class="aviso-box erro" role="alert"><?= $erro ?></p><?php endif; ?>
  <?php if ($info): ?><p class="aviso-box ok" role="status"><?= h($info) ?></p><?php endif; ?>
  <form method="post" action="<?= h(url('')) ?>" class="form">
    <?= csrf_campo() ?>
    <input type="hidden" name="acao" value="codigo">
    <label for="codigo">Código de verificação</label>
    <input class="campo codigo" id="codigo" name="codigo" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]{6,7}" maxlength="7" required autofocus placeholder="000000">
    <button class="btn escuro" type="submit">Confirmar e entrar</button>
  </form>
  <form method="post" action="<?= h(url('')) ?>" class="links-form">
    <?= csrf_campo() ?>
    <input type="hidden" name="acao" value="reenviar">
    <button type="submit" class="link">Reenviar código</button>
    <a class="link" href="<?= h(url('?cancelar=1')) ?>">Usar outro e-mail</a>
  </form>
  <p class="dica">Não chegou? Confira a caixa de spam ou lixo eletrônico.</p>

<?php else: ?>
  <h2>Entrar</h2>
  <?php if ($erro): ?><p class="aviso-box erro" role="alert"><?= $erro ?></p><?php endif; ?>
  <?php if ($info): ?><p class="aviso-box ok" role="status"><?= h($info) ?></p><?php endif; ?>
  <form method="post" action="<?= h(url('')) ?>" class="form">
    <?= csrf_campo() ?>
    <input type="hidden" name="acao" value="entrar">
    <label for="email">E-mail</label>
    <input class="campo" id="email" name="email" type="email" autocomplete="username" required value="<?= h($_POST['email'] ?? '') ?>">
    <label for="senha">Senha</label>
    <div class="senha-wrap">
      <input class="campo" id="senha" name="senha" type="password" autocomplete="current-password" required>
      <button type="button" class="ver-senha" data-ver="senha" aria-label="Mostrar senha">Mostrar</button>
    </div>
    <button class="btn escuro" type="submit">Continuar</button>
  </form>
  <p class="dica">Por segurança, vamos enviar um código de verificação para o seu e-mail.</p>
<?php endif; ?>
</div>
</div>
</section>
<?php
rodape(['script' => '<script src="' . h(url('ap.js')) . '"></script>']);
