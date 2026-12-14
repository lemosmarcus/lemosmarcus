<?php
declare(strict_types=1);
require_once CRM_APP . '/views/layout.php';

$tab = (string) ($_GET['tab'] ?? '');
$row = (int) ($_GET['row'] ?? 0);
if (!in_array($tab, crm_tabs(), true)) {
    redirect(url('board'));
}
$lead = lead($tab, $row);
if (!$lead) {
    flash('error', 'Registro não encontrado. A planilha pode ter mudado; sincronize.');
    redirect(url('board', ['tab' => $tab]));
}
$headers = tab_headers($tab);
$roles = tab_roles($tab);

if (is_post()) {
    csrf_check();
    $action = $_POST['action'] ?? 'save';
    if ($action === 'save') {
        $orig = (array) ($_POST['orig'] ?? []);
        $new = (array) ($_POST['f'] ?? []);
        $changes = [];
        foreach ($new as $i => $val) {
            $i = (int) $i;
            $val = str_replace("\r\n", "\n", (string) $val);
            $before = str_replace("\r\n", "\n", (string) ($orig[$i] ?? ''));
            if ($val !== $before) {
                $h = $headers[$i] ?? null;
                if ($h !== null) {
                    $changes[$h !== '' ? $h : 'Coluna ' . col_letter($i)] = $val;
                }
            }
        }
        if ($changes) {
            $lead = update_lead($tab, $lead['row'], $lead['key'], $changes);
            log_activity($tab, $lead['key'], $lead['row'], 'edit', 'Editou: ' . implode(', ', array_keys($changes)));
            flash('success', 'Alterações salvas na planilha.');
        } else {
            flash('info', 'Nenhuma alteração para salvar.');
        }
    } elseif ($action === 'delete_lead') {
        if (!is_admin()) {
            flash('error', 'Só administradores podem excluir leads.');
        } else {
            delete_lead($lead);
            flash('success', '"' . $lead['title'] . '" foi excluído da planilha.');
            redirect(url('board', ['tab' => $tab]));
        }
    } elseif ($action === 'remind') {
        $date = (string) ($_POST['date'] ?? '');
        $time = (string) ($_POST['time'] ?? '') ?: '09:00';
        $ts = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && preg_match('/^\d{2}:\d{2}$/', $time) ? strtotime("$date $time") : false;
        $who = is_admin() ? (int) ($_POST['user_id'] ?? 0) : (int) current_user()['id'];
        $whoOk = db()->prepare('SELECT COUNT(*) FROM users WHERE id = ? AND active = 1');
        $whoOk->execute([$who]);
        if (!$ts) {
            flash('error', 'Escolha a data do follow-up.');
        } elseif (!$whoOk->fetchColumn()) {
            flash('error', 'Usuário inválido.');
        } else {
            $note = trim((string) ($_POST['note'] ?? ''));
            reminder_add($lead, date('Y-m-d H:i', $ts), $note, $who);
            log_activity($tab, $lead['key'], $lead['row'], 'reminder', 'Agendou follow-up para ' . date('d/m/Y H:i', $ts) . ($note !== '' ? ': ' . $note : ''));
            flash('success', 'Follow-up agendado para ' . format_due(date('Y-m-d H:i', $ts)) . '. O aviso chega por e-mail nesse horário.');
        }
    } elseif (in_array($action, ['ob_cancel', 'ob_stop_seq'], true)) {
        $o = outbox_get((int) ($_POST['id'] ?? 0));
        if ($o && outbox_can_edit($o) && $o['tab'] === $tab && $o['row_key'] === $lead['key'] && in_array($o['state'], ['pending', 'sending'], true)) {
            if ($action === 'ob_cancel' && $o['state'] === 'pending') {
                outbox_set((int) $o['id'], ['state' => 'canceled']);
                log_activity($tab, $lead['key'], $lead['row'], 'scheduled', ($o['mode'] === 'sequence' ? 'Cancelou o follow-up automático: ' : 'Cancelou o e-mail agendado: ') . $o['subject']);
                flash('success', $o['mode'] === 'sequence' ? 'Follow-up automático cancelado.' : 'Envio cancelado.');
            } elseif ($action === 'ob_stop_seq') {
                outbox_set((int) $o['id'], ['seq' => null]);
                log_activity($tab, $lead['key'], $lead['row'], 'scheduled', 'Removeu os follow-ups automáticos depois de: ' . $o['subject']);
                flash('success', 'Este e-mail sai normalmente, mas sem follow-ups depois.');
            }
        }
    } elseif ($action === 'ob_cancel_all') {
        [$n, $m] = outbox_cancel_followups($lead);
        if ($n || $m) {
            log_activity($tab, $lead['key'], $lead['row'], 'scheduled', 'Cancelou os follow-ups automáticos deste lead');
        }
        flash('success', $n + $m ? 'Follow-ups automáticos deste lead cancelados.' : 'Não havia follow-up automático na fila.');
    } elseif (in_array($action, ['remind_done', 'remind_undo', 'remind_delete'], true)) {
        $r = reminder_get((int) ($_POST['id'] ?? 0));
        if ($r && reminder_can_edit($r)) {
            if ($action === 'remind_delete') {
                reminder_delete((int) $r['id']);
            } else {
                reminder_set_done((int) $r['id'], $action === 'remind_done');
            }
        }
    } elseif ($action === 'note') {
        $note = trim((string) ($_POST['note'] ?? ''));
        if ($note !== '') {
            $summary = $note . ' (' . today_br() . ')';
            $status = trim((string) ($_POST['status'] ?? '')) ?: null;
            if (!empty($_POST['to_sheet'])) {
                $lead = record_lead_action($lead, 'note', $summary, $status);
            } else {
                log_activity($tab, $lead['key'], $lead['row'], 'note', $summary);
            }
            flash('success', 'Anotação registrada.');
        }
    }
    redirect(url('lead', ['tab' => $tab, 'row' => $lead['row']]));
}

$activity = lead_activity($tab, $lead['key']);
$reminders = reminders_for_lead($tab, $lead['key']);
$users = is_admin() ? db()->query('SELECT id, name FROM users WHERE active = 1 ORDER BY name')->fetchAll() : [];
$waTemplates = templates('whatsapp');
$stages = tab_stages(leads($tab));
$vars = template_vars($lead);

layout_start($lead['title'], ['active' => 'board', 'tab' => $tab]);
?>
<p class="crumbs"><a href="<?= e(url('board', ['tab' => $tab])) ?>">← <?= e($tab) ?></a></p>
<div class="lead-head">
  <div>
    <h1><?= e($lead['title']) ?></h1>
    <p class="muted"><?= e($lead['contact']) ?><?= $lead['city'] ? ' · ' . e($lead['city']) : '' ?></p>
  </div>
  <?php if ($roles['status'] !== null): ?>
  <label class="status-pick">Status
    <select data-status-select data-tab="<?= e($tab) ?>" data-row="<?= (int) $lead['row'] ?>" data-key="<?= e($lead['key']) ?>">
      <?php foreach ($stages as $s): ?><option <?= $s === $lead['status'] ? 'selected' : '' ?>><?= e($s) ?></option><?php endforeach; ?>
      <?php if ($lead['status'] === ''): ?><option selected value="">(sem status)</option><?php endif; ?>
    </select>
  </label>
  <?php endif; ?>
</div>

<div class="lead-grid">
  <section class="card actions-card">
    <h2>Organização</h2>
    <?= lead_org_html($lead) ?>
    <h2>Ações</h2>
    <a class="btn btn-primary block" href="<?= e(url('email', ['tab' => $tab, 'rows' => [$lead['row']]])) ?>">✉ Escrever e-mail</a>
    <?php if ($lead['emails']): ?>
      <p class="small muted"><?= e(implode(', ', $lead['emails'])) ?></p>
    <?php else: ?>
      <p class="small muted">Sem e-mail na planilha: digite o endereço na tela do e-mail.</p>
    <?php endif; ?>

    <?php if ($lead['phones']): ?>
      <div class="wa-box">
        <label>Mensagem de WhatsApp
          <select data-wa-template>
            <option value="">(mensagem em branco)</option>
            <?php foreach ($waTemplates as $t): ?>
              <option value="<?= e(render_template($t['body'], $vars)) ?>" data-tid="<?= (int) $t['id'] ?>" data-status="<?= e((string) $t['set_status']) ?>"><?= e($t['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <textarea data-wa-text rows="5" placeholder="Escreva a mensagem…"></textarea>
        <?php foreach ($lead['phones'] as $p): ?>
          <a class="btn btn-wa block" target="_blank" rel="noopener" href="https://wa.me/<?= e($p['wa']) ?>"
             data-wa-open data-wa="<?= e($p['wa']) ?>" data-tab="<?= e($tab) ?>" data-row="<?= (int) $lead['row'] ?>" data-key="<?= e($lead['key']) ?>">
             WhatsApp <?= e($p['display']) ?><?= $p['mobile'] ? '' : ' (fixo?)' ?></a>
        <?php endforeach; ?>
        <p class="small muted">Abre o WhatsApp com a mensagem pronta; você confere e toca em enviar. O envio fica registrado na planilha.</p>
      </div>
    <?php else: ?>
      <p class="small muted">Sem telefone reconhecido.</p>
    <?php endif; ?>

    <?php $obItems = outbox_for_lead($lead); if ($obItems): ?>
    <div class="remind-box" id="fila">
      <h3>E-mails na fila</h3>
      <?php foreach ($obItems as $o): ?>
        <div class="remind-item">
          <div><b><?= ['auto' => '⚡', 'sequence' => '🔁 Follow-up', 'scheduled' => '🕒'][$o['mode']] ?? '' ?> <?= e(date('d/m H:i', strtotime((string) $o['send_at']))) ?></b> · <?= e($o['subject']) ?>
            <?php if (!empty($o['seq'])): $nx = json_decode((string) $o['seq'], true) ?: []; ?><span class="small muted"> · depois: <?= count($nx) ?> follow-up(s) automático(s)</span><?php endif; ?>
            <?php if ($o['mode'] === 'sequence'): ?><span class="small muted"> · sai só se não houver resposta</span><?php endif; ?></div>
          <?php if (outbox_can_edit($o)): ?>
          <form method="post" class="row-actions"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $o['id'] ?>">
            <?php if (!empty($o['seq'])): ?><button class="linklike small" name="action" value="ob_stop_seq" data-confirm="Manter este e-mail, mas sem os follow-ups automáticos depois?">Sem follow-up depois</button><?php endif; ?>
            <?php if ($o['state'] === 'pending'): ?><button class="linklike small danger" name="action" value="ob_cancel" data-confirm="<?= $o['mode'] === 'sequence' ? 'Cancelar este follow-up automático?' : 'Cancelar este envio?' ?>"><?= $o['mode'] === 'sequence' ? 'Cancelar follow-up' : 'Cancelar envio' ?></button><?php endif; ?>
          </form>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
      <?php if (count(array_filter($obItems, fn($o) => $o['mode'] === 'sequence' || !empty($o['seq']))) > 1): ?>
      <form method="post" class="inline"><?= csrf_field() ?><button class="linklike small danger" name="action" value="ob_cancel_all" data-confirm="Cancelar todos os follow-ups automáticos deste lead?">Cancelar todos os follow-ups deste lead</button></form>
      <?php endif; ?>
    </div>
    <?php endif; ?>

    <div class="remind-box" id="followup">
      <h3>Agendar follow-up</h3>
      <?php foreach ($reminders as $r): $late = !$r['done_at'] && $r['due_at'] <= date('Y-m-d H:i'); ?>
        <div class="remind-item <?= $r['done_at'] ? 'done' : ($late ? 'late' : '') ?>">
          <div><b>⏰ <?= e(format_due($r['due_at'])) ?></b><?= $r['note'] ? ' · ' . e($r['note']) : '' ?>
            <span class="small muted"><?= is_admin() ? ' · ' . e((string) $r['user_name']) : '' ?><?= $r['done_at'] ? ' · feito' : ($r['notified_at'] ? ' · aviso enviado' : '') ?></span></div>
          <?php if (reminder_can_edit($r)): ?>
          <div class="row-actions">
            <a class="small" target="_blank" rel="noopener" href="<?= e(reminder_gcal_link($r)) ?>">+ Google Agenda</a>
            <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
              <?php if ($r['done_at']): ?><button class="linklike small" name="action" value="remind_undo">Reabrir</button>
              <?php else: ?><button class="linklike small" name="action" value="remind_done">✔ Feito</button><?php endif; ?>
              <button class="linklike small danger" name="action" value="remind_delete" data-confirm="Excluir este lembrete?">Excluir</button>
            </form>
          </div>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
      <form method="post" class="stack" data-remind-form data-gcal-title="Follow-up: <?= e($lead['title']) ?>"
        data-gcal-details="<?= e(trim(($lead['contact'] ? 'Contato: ' . $lead['contact'] . "\n" : '') . ($lead['emails'] ? 'E-mail: ' . implode(', ', $lead['emails']) . "\n" : '') . 'Abrir no CRM: ' . url('lead', ['tab' => $tab, 'row' => $lead['row']]))) ?>">
        <?= csrf_field() ?><input type="hidden" name="action" value="remind">
        <div class="quick-dates">
          <button type="button" class="chip" data-days="3">+3 dias</button>
          <button type="button" class="chip" data-days="7">+7 dias</button>
          <button type="button" class="chip" data-days="10">+10 dias</button>
          <button type="button" class="chip" data-days="30">+30 dias</button>
        </div>
        <div class="dt-row">
          <label>Data<input type="date" name="date" required min="<?= e(date('Y-m-d')) ?>"></label>
          <label>Hora<input type="time" name="time" value="09:00"></label>
        </div>
        <label>O que fazer (opcional)<input name="note" maxlength="300" placeholder="Ex.: modelo C, perguntar da data do evento"></label>
        <?php if ($users): ?>
        <label>Avisar
          <select name="user_id"><?php foreach ($users as $us): ?><option value="<?= (int) $us['id'] ?>" <?= (int) $us['id'] === (int) current_user()['id'] ? 'selected' : '' ?>><?= e($us['name']) ?></option><?php endforeach; ?></select>
        </label>
        <?php endif; ?>
        <label class="check"><input type="checkbox" data-gcal-add> Incluir também no Google Agenda</label>
        <button class="btn" type="submit">Agendar</button>
        <p class="small muted">Na data e hora marcadas chega um e-mail com os dados do lead. Marcando a opção acima, o Google Agenda abre com o evento pronto para salvar (no celular, abre o app ou a página da Agenda) e avisa no horário.</p>
      </form>
    </div>

    <form method="post" class="stack note-form">
      <?= csrf_field() ?><input type="hidden" name="action" value="note">
      <label>Registrar contato ou anotação<textarea name="note" rows="2" placeholder="Ex.: Liguei, pediu retorno em janeiro"></textarea></label>
      <?php if ($roles['status'] !== null): ?>
      <label>Mudar status para
        <select name="status"><option value="">(manter)</option><?php foreach ($stages as $s): ?><option><?= e($s) ?></option><?php endforeach; ?></select>
      </label>
      <?php endif; ?>
      <label class="check"><input type="checkbox" name="to_sheet" value="1" checked> Gravar em "<?= e($roles['last_action'] !== null ? $headers[$roles['last_action']] : 'histórico') ?>" na planilha</label>
      <button class="btn" type="submit">Registrar</button>
    </form>
  </section>

  <section class="card">
    <h2>Todos os dados da planilha</h2>
    <form method="post" class="fields">
      <?= csrf_field() ?><input type="hidden" name="action" value="save">
      <?php foreach ($headers as $i => $h):
        $val = (string) ($lead['cells'][$i] ?? '');
        $long = mb_strlen($val) > 60 || str_contains($val, "\n");
        $isStatus = $i === $roles['status'];
      ?>
        <label class="field <?= $long ? 'field-long' : '' ?>"><span><?= e($h !== '' ? $h : 'Coluna ' . col_letter($i)) ?></span>
          <input type="hidden" name="orig[<?= $i ?>]" value="<?= e($val) ?>">
          <?php if ($isStatus): ?>
            <select name="f[<?= $i ?>]"><?php foreach ($stages as $s): ?><option <?= $s === $val ? 'selected' : '' ?>><?= e($s) ?></option><?php endforeach; ?><?php if ($val === ''): ?><option selected value=""></option><?php endif; ?></select>
          <?php elseif ($long): ?>
            <textarea name="f[<?= $i ?>]" rows="3" data-autogrow><?= e($val) ?></textarea>
          <?php else: ?>
            <input name="f[<?= $i ?>]" value="<?= e($val) ?>">
          <?php endif; ?>
        </label>
      <?php endforeach; ?>
      <?php for ($i = count($headers); $i < count($lead['cells']); $i++): if (trim((string) $lead['cells'][$i]) === '') continue; ?>
        <label class="field field-long"><span>Coluna <?= e(col_letter($i)) ?> (sem título)</span>
          <textarea readonly rows="2"><?= e($lead['cells'][$i]) ?></textarea></label>
      <?php endfor; ?>
      <div class="sticky-save"><button class="btn btn-primary" type="submit">Salvar na planilha</button>
        <a class="small" target="_blank" rel="noopener" href="https://docs.google.com/spreadsheets/d/<?= e(spreadsheet_id()) ?>/edit">Abrir planilha ↗</a></div>
    </form>
    <?php if (is_admin()): ?>
    <form method="post" class="danger-zone" data-confirm="Excluir “<?= e($lead['title']) ?>”? A linha será apagada da planilha do Google e não dá para desfazer pelo CRM (no Google Sheets, Arquivo > Histórico de versões recupera).">
      <?= csrf_field() ?><input type="hidden" name="action" value="delete_lead">
      <button class="btn btn-danger btn-sm" type="submit">Excluir lead</button>
    </form>
    <?php endif; ?>
  </section>

  <section class="card">
    <h2>Histórico no CRM</h2>
    <?php if (!$activity): ?><p class="muted small">Nenhuma ação registrada pelo CRM ainda.</p><?php endif; ?>
    <ul class="timeline">
      <?php foreach ($activity as $a): $d = json_decode((string) $a['detail'], true) ?: []; ?>
        <li class="t-<?= e($a['type']) ?>">
          <span class="when"><?= e(date('d/m/Y H:i', strtotime($a['created_at']))) ?> · <?= e($a['user_name']) ?></span>
          <span><?= e($a['summary']) ?></span>
          <?php if (!empty($d['subject'])): ?><span class="small muted">Assunto: <?= e($d['subject']) ?></span><?php endif; ?>
        </li>
      <?php endforeach; ?>
    </ul>
  </section>
</div>
<?php
layout_end();
