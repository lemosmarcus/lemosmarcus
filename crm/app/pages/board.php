<?php
declare(strict_types=1);
require_once CRM_APP . '/views/layout.php';

sync_sheet(isset($_GET['sync']));
$tab = current_tab();
layout_start('Kanban', ['active' => 'board', 'tab' => $tab, 'main_class' => 'wide']);

if (!$tab) {
    google_status_banner();
    layout_end();
    return;
}
$all = leads($tab);
$roles = tab_roles($tab);
$hasStatus = $roles['status'] !== null;
$stages = tab_stages($all);
$reminderMap = pending_reminders_by_key($tab);
$groups = array_fill_keys($stages, []);
$noStatus = [];
foreach ($all as $l) {
    if ($l['status'] === '') {
        $noStatus[] = $l;
    } else {
        $groups[$l['status']][] = $l;
    }
}
if ($noStatus) {
    $groups = ['' => $noStatus] + $groups;
}
?>
<div class="toolbar">
  <div class="toolbar-title">
    <h1><?= e($tab) ?></h1>
    <span class="muted small"><?= count($all) ?> registros · atualizado <?= e(date('H:i', last_sync_at() ?: time())) ?></span>
  </div>
  <div class="toolbar-actions">
    <input type="search" class="search" placeholder="Buscar…" data-filter-cards aria-label="Buscar">
    <a class="btn" href="<?= e(url('list', ['tab' => $tab])) ?>" title="Na Lista, marque os leads e escolha o disparo automático ou o e-mail em massa">⚡ Disparo automático</a>
    <a class="btn" href="<?= e(url('board', ['tab' => $tab, 'sync' => 1])) ?>" title="Buscar alterações da planilha">↻ Sincronizar</a>
    <a class="btn btn-primary" href="<?= e(url('new', ['tab' => $tab])) ?>">+ Novo</a>
  </div>
</div>
<?php if (!$hasStatus): ?>
  <div class="flash flash-info">Esta aba não tem coluna "Status", então todos os registros aparecem numa coluna só. Use a Lista para filtrar.</div>
<?php endif; ?>
<nav class="stage-chips" aria-label="Ir para a etapa">
  <?php $i = 0; foreach ($groups as $stage => $items): ?>
    <button type="button" class="chip <?= e(status_class((string) $stage)) ?>" data-jump="<?= $i++ ?>"><?= $stage === '' ? 'Sem status' : e($stage) ?> <b><?= count($items) ?></b></button>
  <?php endforeach; ?>
</nav>
<div class="board" data-board data-tab="<?= e($tab) ?>">
  <?php foreach ($groups as $stage => $items): ?>
  <section class="col <?= e(status_class((string) $stage)) ?>">
    <header class="col-head"><span class="dot"></span><h2><?= $stage === '' ? 'Sem status' : e($stage) ?></h2><span class="count"><?= count($items) ?></span></header>
    <div class="col-body" data-stage="<?= e((string) $stage) ?>">
      <?php foreach ($items as $l): ?>
        <a class="kcard" href="<?= e(url('lead', ['tab' => $tab, 'row' => $l['row']])) ?>"
           data-row="<?= (int) $l['row'] ?>" data-key="<?= e($l['key']) ?>"
           data-search="<?= e(norm($l['title'] . ' ' . $l['contact'] . ' ' . $l['city'] . ' ' . $l['last_action'])) ?>">
          <strong><?= e($l['title']) ?></strong>
          <?php if ($l['contact']): ?><span class="kc-contact"><?= e(mb_strimwidth($l['contact'], 0, 70, '…')) ?></span><?php endif; ?>
          <?php if ($l['start']): ?><span class="kc-meta">📅 <?= e($l['start']) ?></span><?php endif; ?>
          <?php if ($l['city']): ?><span class="kc-meta"><?= e($l['city']) ?></span><?php endif; ?>
          <?php if (isset($reminderMap[$l['key']])): $rd = $reminderMap[$l['key']]; ?><span class="kc-remind <?= $rd <= date('Y-m-d H:i') ? 'late' : '' ?>">⏰ Follow-up <?= e(format_due($rd)) ?></span><?php endif; ?>
          <?php if ($l['last_action']): ?><span class="kc-last"><?= e(mb_strimwidth($l['last_action'], 0, 90, '…')) ?></span><?php endif; ?>
          <?php if (is_admin()): ?><button type="button" class="kc-del" data-card-delete title="Excluir lead" aria-label="Excluir <?= e($l['title']) ?>">🗑</button><?php endif; ?>
          <span class="kc-icons">
            <?php if ($l['emails']): ?><span class="pill" title="Tem e-mail">E-mail</span><?php endif; ?>
            <?php if ($l['phones']): ?><span class="pill pill-wa" title="Tem telefone">WhatsApp</span><?php endif; ?>
          </span>
        </a>
      <?php endforeach; ?>
    </div>
  </section>
  <?php endforeach; ?>
</div>
<?php
layout_end($hasStatus ? [asset('vendor/sortable-1.15.2.min.js')] : []);
