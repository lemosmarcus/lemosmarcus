<?php
declare(strict_types=1);
require_once CRM_APP . '/views/layout.php';

$me = current_user();
$all = is_admin() && ($_GET['who'] ?? '') === 'all';

if (is_post()) {
    csrf_check();
    $r = reminder_get((int) ($_POST['id'] ?? 0));
    $act = (string) ($_POST['action'] ?? '');
    if ($r && reminder_can_edit($r)) {
        if ($act === 'done' || $act === 'undo') {
            reminder_set_done((int) $r['id'], $act === 'done');
            if ($act === 'done') {
                log_activity((string) $r['tab'], (string) $r['row_key'], (int) $r['row_num'], 'reminder', 'Concluiu o follow-up de ' . date('d/m/Y H:i', strtotime($r['due_at'])));
            }
        } elseif ($act === 'delete') {
            reminder_delete((int) $r['id']);
        } elseif ($act === 'snooze') {
            $days = max(1, min(60, (int) ($_POST['days'] ?? 1)));
            $base = max(time(), strtotime($r['due_at']));
            $new = date('Y-m-d', strtotime("+$days day", $base)) . ' ' . date('H:i', strtotime($r['due_at']));
            db()->prepare('UPDATE reminders SET due_at = ?, notified_at = NULL WHERE id = ?')->execute([$new, $r['id']]);
            flash('success', 'Lembrete adiado para ' . format_due($new) . '.');
        }
    }
    redirect(url('followups', $all ? ['who' => 'all'] : []));
}

$pending = reminders_list($all ? null : (int) $me['id'], false);
$done = reminders_list($all ? null : (int) $me['id'], true);
$today = date('Y-m-d');
$groups = ['Atrasados' => [], 'Hoje' => [], 'Próximos' => []];
foreach ($pending as $r) {
    $day = substr($r['due_at'], 0, 10);
    if ($day < $today) {
        $groups['Atrasados'][] = $r;
    } elseif ($day === $today) {
        $groups['Hoje'][] = $r;
    } else {
        $groups['Próximos'][] = $r;
    }
}

function followup_row(array $r, bool $showUser): void
{
    $lead = lead((string) $r['tab'], (int) $r['row_num']);
    $href = $lead && $lead['key'] === $r['row_key']
        ? url('lead', ['tab' => $r['tab'], 'row' => $r['row_num']]) . '#followup'
        : url('list', ['tab' => $r['tab'], 'q' => $r['title']]);
    ?>
    <li class="fu-item <?= $r['done_at'] ? 'done' : '' ?>">
      <div class="fu-main">
        <a href="<?= e($href) ?>"><b><?= e($r['title']) ?></b></a>
        <span class="small muted"><?= e($r['tab']) ?><?= $lead && $lead['contact'] ? ' · ' . e(mb_strimwidth($lead['contact'], 0, 50, '…')) : '' ?><?= $showUser ? ' · para ' . e((string) $r['user_name']) : '' ?></span>
        <?php if ($r['note']): ?><span><?= e($r['note']) ?></span><?php endif; ?>
      </div>
      <div class="fu-when"><?= $r['done_at'] ? '✔ ' . e(date('d/m H:i', strtotime($r['done_at']))) : '⏰ ' . e(format_due($r['due_at'])) ?></div>
      <form method="post" class="fu-actions"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
        <?php if ($r['done_at']): ?>
          <button class="btn btn-sm" name="action" value="undo">Reabrir</button>
        <?php else: ?>
          <button class="btn btn-sm btn-primary" name="action" value="done">✔ Feito</button>
          <input type="hidden" name="days" value="1">
          <button class="btn btn-sm" name="action" value="snooze" title="Adiar 1 dia">+1 dia</button>
          <a class="btn btn-sm" target="_blank" rel="noopener" href="<?= e(reminder_gcal_link($r)) ?>" title="Adicionar ao Google Agenda">Agenda</a>
        <?php endif; ?>
        <button class="btn btn-sm btn-danger" name="action" value="delete" data-confirm="Excluir este lembrete?">Excluir</button>
      </form>
    </li>
    <?php
}

layout_start('Follow-ups', ['active' => 'followups']);
?>
<div class="toolbar">
  <div class="toolbar-title"><h1>Follow-ups agendados</h1></div>
  <?php if (is_admin()): ?>
  <div class="toolbar-actions">
    <a class="btn <?= $all ? '' : 'btn-primary' ?>" href="<?= e(url('followups')) ?>">Meus</a>
    <a class="btn <?= $all ? 'btn-primary' : '' ?>" href="<?= e(url('followups', ['who' => 'all'])) ?>">Todos os usuários</a>
  </div>
  <?php endif; ?>
</div>
<?php if (!$pending): ?>
  <div class="card empty"><p>Nenhum follow-up pendente.</p><p class="small muted">Para agendar, abra um lead e use “Agendar follow-up”.</p></div>
<?php endif; ?>
<?php foreach ($groups as $label => $items): if (!$items) continue; ?>
  <section class="card fu-group fu-<?= e(norm($label)) ?>">
    <h2><?= e($label) ?> <span class="count"><?= count($items) ?></span></h2>
    <ul class="fu-list"><?php foreach ($items as $r) followup_row($r, $all); ?></ul>
  </section>
<?php endforeach; ?>
<?php if ($done): ?>
  <section class="card fu-group">
    <h2>Concluídos recentemente</h2>
    <ul class="fu-list"><?php foreach ($done as $r) followup_row($r, $all); ?></ul>
  </section>
<?php endif; ?>
<?php
layout_end();
