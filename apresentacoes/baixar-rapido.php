<?php
/* Compartilhamento rápido: página pública de download (sem login), PIN opcional. */
require __DIR__ . '/lib.php';
iniciar_sessao();

$token = (string)($_REQUEST['t'] ?? '');
$db = base_ler();
$s = share_por_token($db, $token);

function rotulo_tipo($ext) {
    $m = ['pdf' => 'Documento PDF', 'ppt' => 'Apresentação PowerPoint', 'pptx' => 'Apresentação PowerPoint',
        'pps' => 'Apresentação PowerPoint', 'ppsx' => 'Apresentação PowerPoint', 'key' => 'Apresentação Keynote',
        'odp' => 'Apresentação', 'doc' => 'Documento Word', 'docx' => 'Documento Word', 'odt' => 'Documento',
        'xls' => 'Planilha', 'xlsx' => 'Planilha', 'zip' => 'Arquivo compactado',
        'mp4' => 'Vídeo', 'mov' => 'Vídeo', 'm4v' => 'Vídeo', 'mp3' => 'Áudio', 'wav' => 'Áudio',
        'jpg' => 'Imagem', 'jpeg' => 'Imagem', 'png' => 'Imagem', 'gif' => 'Imagem', 'webp' => 'Imagem', 'txt' => 'Texto'];
    return $m[$ext] ?? 'Arquivo';
}

if (!$s || !share_valido($s)) {
    topo('Download de arquivos', ['classe' => 'entrada envio']);
    ?>
    <section class="noite entrada-sec"><div class="w entrada-grade">
      <div class="entrada-txt"><p class="sobretitulo">Download de arquivos</p><h1>Link indisponível</h1></div>
      <div class="cartao"><div class="expirou">
        <span class="selo" aria-hidden="true">!</span>
        <h2>Este link não está mais ativo</h2>
        <p>O link expirou ou foi desativado. Peça um novo a <a href="mailto:<?= h(EMAIL_CONTATO) ?>"><?= h(EMAIL_CONTATO) ?></a>.</p>
      </div></div>
    </div></section>
    <?php
    rodape();
    exit;
}

$precisaPin = !empty($s['pin']);
$erro = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'pin') {
    if (!csrf_ok()) {
        $erro = 'A página ficou aberta por muito tempo. Tente novamente.';
    } else {
        $chave = 'share:' . $s['id'];
        $ate = bloqueado_ate($chave);
        if ($ate) {
            $erro = 'Muitas tentativas. Aguarde ' . max(1, (int)ceil(($ate - time()) / 60)) . ' minuto(s).';
        } elseif (password_verify(preg_replace('/\D/', '', (string)($_POST['pin'] ?? '')), $s['pin'])) {
            limpar_falhas($chave);
            session_regenerate_id(true);
            $_SESSION['share_ok'][$s['token']] = time();
            ir('baixar-rapido.php?t=' . $s['token']);
        } else {
            registrar_falha($chave);
            $erro = 'PIN incorreto.';
        }
    }
}

$liberado = !$precisaPin || !empty($_SESSION['share_ok'][$s['token']]);
$arquivos = $s['arquivos'] ?? [];
$q = '&t=' . rawurlencode($s['token']);

topo($s['nome'], ['classe' => 'cliente']);
?>
<section class="noite evento">
<div class="w evento-grade">
  <div class="logo-cliente"><span class="logo-texto">Marcus Lemos</span></div>
  <div class="evento-txt">
    <p class="sobretitulo">Arquivos para você</p>
    <h1><?= h($s['nome']) ?></h1>
    <?php if (($s['expira'] ?? '') !== ''): ?><p class="quando"><span>Disponível até <?= h(data_extenso($s['expira'])) ?></span></p><?php endif; ?>
  </div>
</div>
</section>

<?php if (!$liberado): ?>
<section class="arquivos-sec"><div class="w" style="max-width:520px">
  <div class="cartao" style="box-shadow:none;border-top:6px solid var(--ambar)">
    <h2>Digite o PIN</h2>
    <p class="passo">Estes arquivos são protegidos. Informe o PIN para ver a lista.</p>
    <?php if ($erro): ?><p class="aviso-box erro" role="alert"><?= h($erro) ?></p><?php endif; ?>
    <form method="post" class="form" action="<?= h(url('baixar-rapido.php?t=' . $s['token'])) ?>">
      <?= csrf_campo() ?><input type="hidden" name="acao" value="pin">
      <label for="pin">PIN</label>
      <input class="campo codigo" id="pin" name="pin" inputmode="numeric" autocomplete="off" maxlength="8" pattern="[0-9]{4,8}" required autofocus placeholder="----">
      <button class="btn escuro" type="submit">Ver arquivos</button>
    </form>
  </div>
</div></section>
<?php else: ?>
<section class="arquivos-sec"><div class="w">
  <div class="arquivos-topo">
    <h2>Arquivos para download</h2>
    <?php if (count($arquivos) > 1 && class_exists('ZipArchive') && array_sum(array_column($arquivos, 'tamanho')) <= ZIP_MAXIMO): ?>
      <a class="btn escuro" href="<?= h(url('baixar.php?share=' . rawurlencode($s['token']) . '&todos=1')) ?>">Baixar todos (ZIP)</a>
    <?php endif; ?>
  </div>
  <?php if (!$arquivos): ?>
    <p class="vazio">Ainda não há arquivos neste link.</p>
  <?php else: ?>
    <ul class="arquivos">
    <?php foreach ($arquivos as $f): $ext = extensao($f['nome']); ?>
      <li>
        <span class="ext ext-<?= h(in_array($ext, ['ppt','pptx','pps','ppsx','key','odp']) ? 'apres' : ($ext === 'pdf' ? 'pdf' : 'outro')) ?>" aria-hidden="true"><?= h(strtoupper($ext ?: 'arq')) ?></span>
        <span class="arq-info"><b><?= h($f['nome']) ?></b><span><?= h(rotulo_tipo($ext)) ?> · <?= h(tamanho_legivel($f['tamanho'])) ?></span></span>
        <a class="btn" href="<?= h(url('baixar.php?share=' . rawurlencode($s['token']) . '&f=' . rawurlencode($f['id']))) ?>" download>Baixar<span class="sr"> <?= h($f['nome']) ?></span></a>
      </li>
    <?php endforeach; ?>
    </ul>
  <?php endif; ?>
</div></section>
<?php endif; ?>
<?php
rodape();
