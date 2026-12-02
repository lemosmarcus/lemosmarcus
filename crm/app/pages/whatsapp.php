<?php
declare(strict_types=1);
require_once CRM_APP . '/views/layout.php';

$tab = (string) ($_GET['tab'] ?? '');
if (!in_array($tab, crm_tabs(), true)) {
    redirect(url('board'));
}
$rows = array_slice(array_unique(array_map('intval', (array) ($_GET['rows'] ?? []))), 0, 100);
$leads = array_values(array_filter(array_map(fn($r) => lead($tab, $r), $rows)));
if (!$leads) {
    flash('error', 'Selecione pelo menos um registro.');
    redirect(url('list', ['tab' => $tab]));
}
$tpls = templates('whatsapp');
$tpl = template((int) ($_GET['tpl'] ?? 0)) ?: ($tpls[0] ?? null);
$stages = tab_stages(leads($tab));
$noPhone = array_filter($leads, fn($l) => !$l['phones']);

layout_start('WhatsApp', ['active' => 'list', 'tab' => $tab]);
?>
<p class="crumbs"><a href="<?= e(url('list', ['tab' => $tab])) ?>">← Voltar</a></p>
<h1>WhatsApp em sequência (<?= count($leads) - count($noPhone) ?>)</h1>
<p class="muted">Cada botão abre o WhatsApp com a mensagem pronta. Envie, volte para esta aba e siga para o próximo. O envio fica registrado na planilha quando você abre a conversa.</p>
<?php if ($noPhone): ?><div class="flash flash-info">Sem telefone reconhecido: <?= e(implode(', ', array_map(fn($l) => $l['title'], $noPhone))) ?>.</div><?php endif; ?>

<form class="card compose-top" method="get" action="<?= e(url()) ?>index.php">
  <input type="hidden" name="p" value="whatsapp"><input type="hidden" name="tab" value="<?= e($tab) ?>">
  <?php foreach ($rows as $r): ?><input type="hidden" name="rows[]" value="<?= (int) $r ?>"><?php endforeach; ?>
  <label>Modelo
    <select name="tpl" data-autosubmit>
      <?php foreach ($tpls as $t): ?><option value="<?= (int) $t['id'] ?>" <?= $tpl && $t['id'] == $tpl['id'] ? 'selected' : '' ?>><?= e($t['name']) ?></option><?php endforeach; ?>
    </select>
  </label>
  <label>Depois de abrir, mudar status para
    <select data-wa-status>
      <option value="">(manter)</option>
      <?php foreach ($stages as $s): ?><option <?= $tpl && $s === $tpl['set_status'] ? 'selected' : '' ?>><?= e($s) ?></option><?php endforeach; ?>
    </select>
  </label>
</form>

<div class="wa-queue">
<?php foreach ($leads as $l): if (!$l['phones']) continue; $text = $tpl ? render_template($tpl['body'], template_vars($l)) : ''; ?>
  <article class="card wa-item" data-wa-item>
    <header class="mail-head"><h2><?= e($l['title']) ?></h2><span class="mail-state" data-state></span></header>
    <p class="small muted"><?= e($l['contact']) ?></p>
    <textarea data-wa-text rows="6" data-autogrow><?= e($text) ?></textarea>
    <div class="row-actions">
      <?php foreach ($l['phones'] as $p): ?>
        <a class="btn btn-wa" target="_blank" rel="noopener" href="https://wa.me/<?= e($p['wa']) ?>" data-wa-open data-wa="<?= e($p['wa']) ?>"
           data-tab="<?= e($tab) ?>" data-row="<?= (int) $l['row'] ?>" data-key="<?= e($l['key']) ?>" data-tpl="<?= e((string) ($tpl['name'] ?? '')) ?>">Abrir WhatsApp <?= e($p['display']) ?></a>
      <?php endforeach; ?>
    </div>
  </article>
<?php endforeach; ?>
</div>
<?php
layout_end();
