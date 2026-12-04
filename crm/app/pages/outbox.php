<?php
declare(strict_types=1);
require_once CRM_APP . '/views/layout.php';

// Fila de e-mails agendados e automáticos.

if (is_post()) {
    csrf_check();
    $act = (string) ($_POST['action'] ?? '');
    $o = outbox_get((int) ($_POST['id'] ?? 0));
    if ($act === 'cancel_batch') {
        $batch = (string) ($_POST['batch'] ?? '');
        $sql = "UPDATE outbox SET state = 'canceled' WHERE state = 'pending' AND batch = ?" . (is_admin() ? '' : ' AND user_id = ' . (int) current_user()['id']);
        $st = db()->prepare($sql);
        $st->execute([$batch]);
        flash('success', $st->rowCount() . ' envio(s) cancelado(s).');
    } elseif ($act === 'resume' && is_admin()) {
        set_setting('outbox_paused_until', '0');
        set_setting('outbox_note', '');
        flash('success', 'Fila liberada.');
    } elseif ($o && outbox_can_edit($o)) {
        if ($act === 'cancel' && $o['state'] === 'pending') {
            outbox_set((int) $o['id'], ['state' => 'canceled']);
            log_activity($o['tab'], $o['row_key'], (int) $o['row_num'], 'scheduled', 'Cancelou o e-mail agendado: ' . $o['subject']);
            flash('success', 'Envio cancelado.');
        } elseif ($act === 'now' && $o['state'] === 'pending') {
            outbox_set((int) $o['id'], ['send_at' => date('Y-m-d H:i:s')]);
            flash('success', 'Vai sair no próximo ciclo da fila (em instantes, com esta página aberta).');
        } elseif ($act === 'retry' && in_array($o['state'], ['failed', 'canceled', 'skipped'], true)) {
            outbox_set((int) $o['id'], ['state' => 'pending', 'send_at' => date('Y-m-d H:i:s'), 'error' => null, 'attempts' => 0]);
            flash('success', 'Voltou para a fila.');
        }
    }
    redirect(url('outbox', array_filter(['all' => $_GET['all'] ?? null])));
}

$mine = !(is_admin() && !empty($_GET['all']));
$uid = (int) current_user()['id'];
$where = $mine ? ' AND user_id = ' . $uid : '';
$pending = db()->query("SELECT * FROM outbox WHERE state IN ('pending', 'sending')$where ORDER BY send_at, id")->fetchAll();
$recent = db()->query("SELECT * FROM outbox WHERE state NOT IN ('pending', 'sending')$where ORDER BY COALESCE(sent_at, send_at) DESC, id DESC LIMIT 60")->fetchAll();
$cfg = outbox_cfg();
$paused = (int) setting('outbox_paused_until', '0') > time();
$note = (string) setting('outbox_note', '');
$cronAt = (int) setting('reminders_cron_at', '0');
$due = count(array_filter($pending, fn($o) => strtotime((string) $o['send_at']) <= time()));
$batches = [];
foreach ($pending as $o) {
    if ($o['batch'] !== '' && $o['batch'] !== null) {
        $batches[$o['batch']] = ($batches[$o['batch']] ?? 0) + 1;
    }
}

layout_start('Envios', ['active' => 'outbox']);
?>
<div class="toolbar"><h1>Envios agendados</h1>
  <?php if (is_admin()): ?><div class="toolbar-actions"><a class="btn" href="<?= e(url('outbox', $mine ? ['all' => 1] : [])) ?>"><?= $mine ? 'Ver de todos' : 'Ver só os meus' ?></a></div><?php endif; ?>
</div>
<div data-outbox data-due="<?= $due ?>" data-pending="<?= count($pending) ?>"></div>

<div class="card stack">
  <p class="small">
    Hoje: <b><?= outbox_sent_today() ?></b> de <?= (int) $cfg['daily_limit'] ?> e-mails ·
    intervalo de ~<?= (int) round($cfg['interval'] / 60) ?> min entre envios da fila<?= $cfg['business'] ? ' · automáticos só em horário comercial' : '' ?> ·
    <?php if ($cronAt > time() - 1800): ?><span class="ok-text">cron funcionando</span> (última vez às <?= date('H:i', $cronAt) ?>)<?php else: ?><span class="warn-text">cron sem sinal</span>: a fila só anda com o CRM aberto<?php endif; ?>
  </p>
  <?php if ($paused || $note !== ''): ?>
    <div class="flash flash-info"><?= e($note ?: 'Fila em pausa.') ?>
      <?php if ($paused && is_admin()): ?><form method="post" class="inline"><?= csrf_field() ?><button class="linklike" name="action" value="resume">Liberar agora</button></form><?php endif; ?>
    </div>
  <?php endif; ?>
  <p class="small muted" data-outbox-status><?= $due ? 'Enviando o que já venceu… mantenha esta página aberta.' : '' ?></p>
</div>

<h2 class="section">Na fila (<?= count($pending) ?>)</h2>
<?php foreach ($batches as $b => $n): if ($n < 2) continue; ?>
  <form method="post" class="inline" data-confirm="Cancelar os <?= $n ?> envios deste lote que ainda não saíram?"><?= csrf_field() ?><input type="hidden" name="action" value="cancel_batch"><input type="hidden" name="batch" value="<?= e($b) ?>">
    <button class="btn btn-sm" type="submit">Cancelar lote <?= e(str_starts_with($b, 'auto-') ? 'automático de ' . date('d/m H:i', strtotime(substr($b, 5, 4) . '-' . substr($b, 9, 2) . '-' . substr($b, 11, 2) . ' ' . substr($b, 13, 2) . ':' . substr($b, 15, 2))) : '') ?> (<?= $n ?>)</button></form>
<?php endforeach; ?>
<?php if (!$pending): ?><p class="muted">Nada na fila.</p><?php endif; ?>
<div class="ob-list">
<?php foreach ($pending as $o): $late = strtotime((string) $o['send_at']) <= time(); ?>
  <div class="card ob-item">
    <div class="ob-main">
      <span class="pill"><?= $o['mode'] === 'auto' ? '⚡ Automático' : '🕒 Agendado' ?></span>
      <b><?= e(date('d/m H:i', strtotime((string) $o['send_at']))) ?></b><?= $late ? ' <span class="small muted">(saindo)</span>' : '' ?>
      · <a href="<?= e(url('lead', ['tab' => $o['tab'], 'row' => $o['row_num']])) ?>"><?= e($o['title']) ?></a>
      <span class="small muted">· <?= e($o['to_addr']) ?></span>
      <div class="small"><?= e($o['subject']) ?></div>
      <?php if ($o['error']): ?><div class="small warn-text"><?= e(mb_strimwidth((string) $o['error'], 0, 160, '…')) ?></div><?php endif; ?>
      <details><summary class="small">Ver texto</summary><pre class="mail-preview"><?= e($o['body']) ?></pre></details>
    </div>
    <?php if (outbox_can_edit($o) && $o['state'] === 'pending'): ?>
    <form method="post" class="ob-actions"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $o['id'] ?>">
      <?php if (!$late): ?><button class="btn btn-sm" name="action" value="now">Enviar já</button><?php endif; ?>
      <button class="btn btn-sm btn-danger" name="action" value="cancel" data-confirm="Cancelar este envio?">Cancelar</button>
    </form>
    <?php endif; ?>
  </div>
<?php endforeach; ?>
</div>

<h2 class="section">Recentes</h2>
<?php if (!$recent): ?><p class="muted">Nenhum envio ainda.</p><?php endif; ?>
<div class="ob-list">
<?php foreach ($recent as $o): ?>
  <div class="card ob-item ob-<?= e($o['state']) ?>">
    <div class="ob-main">
      <span class="pill"><?= e(outbox_state_label((string) $o['state'])) ?></span>
      <b><?= e(date('d/m H:i', strtotime((string) ($o['sent_at'] ?: $o['send_at'])))) ?></b>
      · <a href="<?= e(url('lead', ['tab' => $o['tab'], 'row' => $o['row_num']])) ?>"><?= e($o['title']) ?></a>
      <span class="small muted">· <?= e($o['subject']) ?></span>
      <?php if ($o['error']): ?><div class="small <?= $o['state'] === 'failed' ? 'err-text' : 'muted' ?>"><?= e(mb_strimwidth((string) $o['error'], 0, 200, '…')) ?></div><?php endif; ?>
    </div>
    <?php if (outbox_can_edit($o) && in_array($o['state'], ['failed', 'canceled', 'skipped'], true)): ?>
    <form method="post" class="ob-actions"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $o['id'] ?>">
      <button class="btn btn-sm" name="action" value="retry">Tentar de novo</button>
    </form>
    <?php endif; ?>
  </div>
<?php endforeach; ?>
</div>
<?php
layout_end();
