<?php
declare(strict_types=1);
require_once CRM_APP . '/views/layout.php';

sync_sheet(isset($_GET['sync']));
$tab = current_tab();
layout_start('Lista', ['active' => 'list', 'tab' => $tab, 'main_class' => 'wide']);
if (!$tab) {
    google_status_banner();
    layout_end();
    return;
}
$all = leads($tab);
$stages = tab_stages($all);
$hasStatus = tab_roles($tab)['status'] !== null;
?>
<div class="toolbar">
  <div class="toolbar-title">
    <h1><?= e($tab) ?></h1>
    <span class="muted small"><span data-visible-count><?= count($all) ?></span> de <?= count($all) ?> registros</span>
  </div>
  <div class="toolbar-actions">
    <input type="search" class="search" placeholder="Buscar…" data-filter-rows aria-label="Buscar" value="<?= e((string) ($_GET['q'] ?? '')) ?>">
    <?php if ($hasStatus): ?>
    <select data-filter-status aria-label="Filtrar por status">
      <option value="">Todos os status</option>
      <?php foreach ($stages as $s): ?><option value="<?= e(norm($s)) ?>"><?= e($s) ?></option><?php endforeach; ?>
    </select>
    <?php endif; ?>
    <a class="btn" href="<?= e(url('list', ['tab' => $tab, 'sync' => 1])) ?>">↻ Sincronizar</a>
    <a class="btn btn-primary" href="<?= e(url('new', ['tab' => $tab])) ?>">+ Novo</a>
  </div>
</div>

<form method="get" action="<?= e(url()) ?>index.php" data-bulk-form>
  <input type="hidden" name="tab" value="<?= e($tab) ?>">
  <div class="bulkbar idle" data-bulkbar>
    <span data-bulk-hint>Marque os leads na coluna da esquerda (ou todos, no alto) para:</span>
    <span data-bulk-n hidden><b data-selected-count>0</b> selecionado(s):</span>
    <button class="btn" name="p" value="auto" disabled title="Monta cada e-mail pelas regras (caso, evento, frases prontas), tira os [colchetes] sem dado e envia agora ou agendado, com prévia antes">⚡ Disparo automático</button>
    <button class="btn btn-primary" name="p" value="email" disabled title="Abre os e-mails já preenchidos para você revisar um a um">✉ E-mail em massa</button>
    <button class="btn btn-wa" name="p" value="whatsapp" disabled>WhatsApp em sequência</button>
  </div>
  <div class="table-wrap">
  <table class="leads">
    <thead><tr>
      <th class="chk"><input type="checkbox" data-check-all aria-label="Selecionar todos visíveis"></th>
      <th>Nome</th><?php if ($hasStatus): ?><th>Status</th><?php endif; ?><th>Contato</th><th>Cidade</th><th>Canais</th><th>Última ação</th>
    </tr></thead>
    <tbody>
    <?php foreach ($all as $l): ?>
      <tr data-search="<?= e(norm(implode(' ', $l['cells']))) ?>" data-status="<?= e(norm($l['status'])) ?>">
        <td class="chk"><input type="checkbox" name="rows[]" value="<?= (int) $l['row'] ?>" aria-label="Selecionar <?= e($l['title']) ?>"></td>
        <td class="t-title"><a href="<?= e(url('lead', ['tab' => $tab, 'row' => $l['row']])) ?>"><?= e($l['title']) ?></a></td>
        <?php if ($hasStatus): ?><td><span class="badge <?= e(status_class($l['status'])) ?>"><?= e($l['status'] ?: '—') ?></span></td><?php endif; ?>
        <td><?= e(mb_strimwidth($l['contact'], 0, 60, '…')) ?></td>
        <td><?= e($l['city']) ?></td>
        <td class="nowrap"><?php if ($l['emails']): ?><span class="pill">E-mail</span><?php endif; ?><?php if ($l['phones']): ?><span class="pill pill-wa">WhatsApp</span><?php endif; ?></td>
        <td class="t-last"><?= e(mb_strimwidth($l['last_action'], 0, 80, '…')) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</form>
<?php
layout_end();
