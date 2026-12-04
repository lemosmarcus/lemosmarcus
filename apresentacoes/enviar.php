<?php
/* Link de envio protegido: página pública (só para enviar arquivos a uma área),
   protegida por PIN. Usa o mesmo envio em partes do painel. */
require __DIR__ . '/lib.php';
iniciar_sessao();

$token = (string)($_REQUEST['t'] ?? '');
$db = base_ler();
$area = area_por_token($db, $token);

function sessao_link_ok($token) { return !empty($_SESSION['link_ok'][$token]); }

/* ---- Recebimento de um pedaço (XHR) ---- */
if (($_SERVER['REQUEST_METHOD'] === 'POST') && (($_POST['acao'] ?? '') === 'parte')) {
    if (!csrf_ok()) responder_json(['erro' => 'Sessão expirada. Recarregue a página.'], 403);
    $area = area_por_token($db, (string)($_POST['token'] ?? ''));
    if (!$area || !link_valido($area)) responder_json(['erro' => 'Este link não está mais disponível.'], 403);
    if (!empty($area['link']['pin']) && !sessao_link_ok($area['link']['token'])) responder_json(['erro' => 'Confirme o PIN novamente.'], 403);
    $aid = $area['id'];
    session_write_close();
    processar_parte(dir_dados('arquivos/' . $aid), function ($fid, $nome, $total) use ($aid) {
        adicionar_arquivo($aid, $fid, $nome, $total);
        base_alterar(function (&$db) use ($aid) {
            foreach ($db['areas'] as &$a) if ($a['id'] === $aid) $a['link']['envios'] = ($a['link']['envios'] ?? 0) + 1;
        });
    });
}

/* ---- Link inexistente, revogado ou expirado ---- */
if (!$area || !link_valido($area)) {
    topo('Envio de arquivos', ['classe' => 'entrada envio']);
    ?>
    <section class="noite entrada-sec"><div class="w entrada-grade">
      <div class="entrada-txt"><p class="sobretitulo">Envio de arquivos</p><h1>Link indisponível</h1></div>
      <div class="cartao"><div class="expirou">
        <span class="selo" aria-hidden="true">!</span>
        <h2>Este link não está mais ativo</h2>
        <p>O link de envio expirou ou foi desativado. Peça um novo a <a href="mailto:<?= h(EMAIL_CONTATO) ?>"><?= h(EMAIL_CONTATO) ?></a>.</p>
      </div></div>
    </div></section>
    <?php
    rodape();
    exit;
}

$precisaPin = !empty($area['link']['pin']);
$erro = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'pin') {
    if (!csrf_ok()) {
        $erro = 'A página ficou aberta por muito tempo. Tente novamente.';
    } else {
        $chave = 'link:' . $area['id'];
        $ate = bloqueado_ate($chave);
        if ($ate) {
            $erro = 'Muitas tentativas. Aguarde ' . max(1, (int)ceil(($ate - time()) / 60)) . ' minuto(s).';
        } elseif (password_verify(preg_replace('/\D/', '', (string)($_POST['pin'] ?? '')), $area['link']['pin'])) {
            limpar_falhas($chave);
            session_regenerate_id(true);
            $_SESSION['link_ok'][$area['link']['token']] = time();
            ir('enviar.php?t=' . $area['link']['token']);
        } else {
            registrar_falha($chave);
            $erro = 'PIN incorreto.';
        }
    }
}

$liberado = !$precisaPin || sessao_link_ok($area['link']['token']);
$t = titulo_da_area($db, $area);

topo('Enviar arquivos', ['classe' => 'entrada envio']);
?>
<section class="noite entrada-sec"><div class="w entrada-grade">
  <div class="entrada-txt">
    <p class="sobretitulo">Envio de arquivos</p>
    <h1><?= h($area['evento']) ?></h1>
    <p class="lead">Envie aqui os arquivos para <b><?= h($area['cliente']) ?></b><?= $t['titulo'] !== '' ? ' — ' . h($t['titulo']) : '' ?>. Funciona em qualquer aparelho, inclusive para arquivos grandes.</p>
  </div>

  <?php if (!$liberado): ?>
  <div class="cartao">
    <h2>Digite o PIN</h2>
    <p class="passo">Este link é protegido. Informe o PIN de acesso para continuar.</p>
    <?php if ($erro): ?><p class="aviso-box erro" role="alert"><?= h($erro) ?></p><?php endif; ?>
    <form method="post" class="form" action="<?= h(url('enviar.php?t=' . $area['link']['token'])) ?>">
      <?= csrf_campo() ?><input type="hidden" name="acao" value="pin">
      <label for="pin">PIN</label>
      <input class="campo codigo" id="pin" name="pin" inputmode="numeric" autocomplete="off" maxlength="8" pattern="[0-9]{4,8}" required autofocus placeholder="----">
      <button class="btn escuro" type="submit">Continuar</button>
    </form>
  </div>
  <?php else: ?>
  <div class="cartao envio-cartao">
    <h2>Enviar arquivos</h2>
    <form method="post" enctype="multipart/form-data" class="upload" data-upload data-parte="<?= (int)tamanho_parte() ?>" data-max="<?= (int)TAMANHO_MAXIMO_ARQUIVO ?>" action="<?= h(url('enviar.php?t=' . $area['link']['token'])) ?>">
      <?= csrf_campo() ?>
      <input type="hidden" name="acao" value="parte">
      <input type="hidden" name="id" value="<?= h($area['id']) ?>">
      <input type="hidden" name="token" value="<?= h($area['link']['token']) ?>">
      <label class="soltar">
        <input type="file" name="arquivos[]" multiple required accept="<?= h('.' . implode(',.', EXTENSOES_PERMITIDAS)) ?>">
        <span><b>Escolha ou arraste os arquivos aqui</b><br>Até <?= h(tamanho_legivel(TAMANHO_MAXIMO_ARQUIVO)) ?> por arquivo. Não feche a página durante o envio.</span>
      </label>
      <div class="progresso" hidden><span></span></div>
      <p class="progresso-txt" aria-live="polite"></p>
      <button class="btn escuro" type="submit">Enviar arquivos</button>
    </form>
    <?php if (!empty($_GET['enviados'])): ?>
      <p class="aviso-box ok" role="status"><?= (int)$_GET['enviados'] ?> arquivo(s) enviado(s) com sucesso. Pode enviar mais, se precisar.</p>
    <?php endif; ?>
    <p class="dica">Os arquivos vão direto para a área do cliente. Validade do link: 23h59 de <?= h(data_br($area['link']['expira'])) ?>.</p>
  </div>
  <?php endif; ?>
</div></section>
<?php
rodape(['script' => '<script src="' . h(url('ap.js')) . '"></script>']);
