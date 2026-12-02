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
    <h2>Ações</h2>
    <?php if ($lead['emails']): ?>
      <a class="btn btn-primary block" href="<?= e(url('email', ['tab' => $tab, 'rows' => [$lead['row']]])) ?>">✉ Escrever e-mail</a>
      <p class="small muted"><?= e(implode(', ', $lead['emails'])) ?></p>
    <?php else: ?>
      <p class="small muted">Sem e-mail cadastrado.</p>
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
