<?php
/* Página do cliente: logo, evento, data e arquivos para download. */
require __DIR__ . '/lib.php';
iniciar_sessao();

$db = base_ler();
$previa = false;

if (isset($_GET['previa']) && admin_logado()) {
    $area = area_por_id($db, (string)$_GET['previa']);
    if (!$area) { http_response_code(404); exit('Área não encontrada.'); }
    $previa = true;
} else {
    $c = cliente_logado();
    if (!$c) ir('');
    $area = area_por_id($db, $c['area']);
    if (!$area || ($area['versao_acesso'] ?? 1) !== ($c['versao'] ?? 1)) {
        unset($_SESSION['cliente']);
        ir('');
    }
    if (area_expirada($area)) {
        unset($_SESSION['cliente']);
        ir('?expirado=1');
    }
}

$t = titulo_da_area($db, $area);
$arquivos = $area['arquivos'] ?? [];
$fim = fim_do_acesso($area);
$q = $previa ? '&previa=' . rawurlencode($area['id']) : '';

function rotulo_tipo($ext) {
    $m = ['pdf' => 'Documento PDF', 'ppt' => 'Apresentação PowerPoint', 'pptx' => 'Apresentação PowerPoint',
        'pps' => 'Apresentação PowerPoint', 'ppsx' => 'Apresentação PowerPoint', 'key' => 'Apresentação Keynote',
        'odp' => 'Apresentação', 'doc' => 'Documento Word', 'docx' => 'Documento Word', 'odt' => 'Documento',
        'xls' => 'Planilha Excel', 'xlsx' => 'Planilha Excel', 'zip' => 'Arquivo compactado',
        'mp4' => 'Vídeo', 'mov' => 'Vídeo', 'm4v' => 'Vídeo', 'mp3' => 'Áudio', 'wav' => 'Áudio',
        'jpg' => 'Imagem', 'jpeg' => 'Imagem', 'png' => 'Imagem', 'gif' => 'Imagem', 'webp' => 'Imagem', 'txt' => 'Texto'];
    return $m[$ext] ?? 'Arquivo';
}

$nav = $previa
    ? '<a class="btn alt" href="' . h(url('admin/?p=area&id=' . rawurlencode($area['id']))) . '">Voltar ao painel</a>'
    : '<a class="sair" href="' . h(url('sair.php')) . '">Sair</a>';
topo($area['evento'], ['classe' => 'cliente', 'nav' => $nav]);
?>
<?php if ($previa): ?>
<div class="faixa-previa"><div class="w">Pré-visualização: é assim que o cliente vê esta área.</div></div>
<?php endif; ?>

<section class="noite evento">
<div class="w evento-grade">
  <div class="logo-cliente">
    <?php if (!empty($area['logo'])): ?>
      <img src="<?= h(url('logo.php?id=' . rawurlencode($area['id']) . '&v=' . rawurlencode($area['logo']['v'] ?? '1'))) ?>" alt="<?= h($area['cliente']) ?>">
    <?php else: ?>
      <span class="logo-texto"><?= h($area['cliente']) ?></span>
    <?php endif; ?>
  </div>
  <div class="evento-txt">
    <p class="sobretitulo">Material exclusivo para <?= h($area['cliente']) ?></p>
    <h1><?= h($area['evento']) ?></h1>
    <p class="quando">
      <span><?= h(data_extenso($area['data'])) ?></span>
      <?php if (!empty($area['local'])): ?><span><?= h($area['local']) ?></span><?php endif; ?>
    </p>
  </div>
</div>
<?php if ($t['titulo'] !== ''): ?>
<div class="w">
  <div class="tema">
    <?php if ($t['tipo'] !== ''): ?><span class="tipo"><?= h($t['tipo']) ?></span><?php endif; ?>
    <h2><?= h($t['titulo']) ?></h2>
    <?php if ($t['subtitulo'] !== ''): ?><p class="sub"><?= h($t['subtitulo']) ?></p><?php endif; ?>
    <p class="com">com Marcus Lemos</p>
  </div>
</div>
<?php endif; ?>
</section>

<section class="arquivos-sec">
<div class="w">
  <div class="arquivos-topo">
    <h2>Arquivos para download</h2>
    <?php if (count($arquivos) > 1 && class_exists('ZipArchive') && array_sum(array_column($arquivos, 'tamanho')) <= ZIP_MAXIMO): ?>
      <a class="btn escuro" href="<?= h(url('baixar.php?todos=1' . $q)) ?>">Baixar todos (ZIP)</a>
    <?php endif; ?>
  </div>

  <?php if (!empty($area['mensagem'])): ?>
    <div class="recado">
      <p><?= nl2br(h($area['mensagem'])) ?></p>
      <p class="assina">Marcus Lemos</p>
    </div>
  <?php endif; ?>

  <?php if (!$arquivos): ?>
    <p class="vazio">Os arquivos do seu evento ainda estão sendo preparados. Volte em breve.</p>
  <?php else: ?>
    <ul class="arquivos">
    <?php foreach ($arquivos as $arq): $ext = extensao($arq['nome']); ?>
      <li>
        <span class="ext ext-<?= h(in_array($ext, ['ppt','pptx','pps','ppsx','key','odp']) ? 'apres' : ($ext === 'pdf' ? 'pdf' : 'outro')) ?>" aria-hidden="true"><?= h(strtoupper($ext ?: 'arq')) ?></span>
        <span class="arq-info">
          <b><?= h($arq['nome']) ?></b>
          <span><?= h(rotulo_tipo($ext)) ?> · <?= h(tamanho_legivel($arq['tamanho'])) ?></span>
        </span>
        <a class="btn" href="<?= h(url('baixar.php?f=' . rawurlencode($arq['id']) . $q)) ?>" download>Baixar<span class="sr"> <?= h($arq['nome']) ?></span></a>
      </li>
    <?php endforeach; ?>
    </ul>
  <?php endif; ?>
</div>
</section>

<section class="gelo validade">
<div class="w validade-grade">
  <p><b>Acesso disponível até 23h59 de <?= h($fim->format('d/m/Y')) ?></b> (horário de Brasília). Depois disso, os arquivos deixam de ficar disponíveis nesta página.</p>
  <p>Dúvidas ou precisa de outro formato? Escreva para <a href="mailto:<?= h(EMAIL_CONTATO) ?>"><?= h(EMAIL_CONTATO) ?></a>.</p>
</div>
</section>
<?php
rodape();
