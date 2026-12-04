<?php
declare(strict_types=1);
require_once CRM_APP . '/views/layout.php';

// Disparo automático: monta o e-mail de cada lead pelas regras, tira os
// [colchetes] que não dá para preencher, mostra a prévia e põe na fila.

$tab = (string) ($_GET['tab'] ?? $_POST['tab'] ?? '');
if (!in_array($tab, crm_tabs(), true)) {
    redirect(url('board'));
}
$rows = array_slice(array_unique(array_map('intval', (array) ($_GET['rows'] ?? $_POST['rows'] ?? []))), 0, 200);
$leads = array_values(array_filter(array_map(fn($r) => lead($tab, $r), $rows)));
if (!$leads) {
    flash('error', 'Selecione pelo menos um registro na Lista.');
    redirect(url('list', ['tab' => $tab]));
}
$tpls = templates('email');
$tplId = (int) ($_GET['tpl'] ?? $_POST['tpl'] ?? 0);
if (!$tplId) {
    foreach ($tpls as $t) {
        if (($t['code'] ?? '') === 'A') {
            $tplId = (int) $t['id'];
        }
    }
}
$tpl = template($tplId) ?: ($tpls[0] ?? null);
if (!$tpl) {
    flash('error', 'Cadastre um modelo de e-mail primeiro.');
    redirect(url('templates'));
}
$cfg = outbox_cfg();

if (is_post()) {
    csrf_check();
    if (!google_connected()) {
        flash('error', 'A conta Google não está conectada.');
        redirect(url('auto', ['tab' => $tab, 'rows' => $rows, 'tpl' => $tpl['id']]));
    }
    $pick = array_map('intval', (array) ($_POST['pick'] ?? []));
    $start = time();
    if (($_POST['when'] ?? 'now') === 'at') {
        $d = (string) ($_POST['date'] ?? '');
        $t = (string) ($_POST['time'] ?? '') ?: '09:00';
        $start = preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && preg_match('/^\d{2}:\d{2}$/', $t) ? (int) strtotime("$d $t") : 0;
        if ($start < time() - 300) {
            flash('error', 'Escolha uma data e hora no futuro.');
            redirect(url('auto', ['tab' => $tab, 'rows' => $rows, 'tpl' => $tpl['id']]));
        }
    }
    $attIds = array_map('intval', (array) ($_POST['att'] ?? []));
    $seq = parse_sequence($_POST['seq'] ?? []);
    $status = trim((string) ($_POST['status'] ?? '')) ?: null;
    $ready = [];
    $seen = [];
    foreach ($leads as $l) {
        if (!in_array((int) $l['row'], $pick, true)) {
            continue;
        }
        $a = auto_compose($l, $tpl);
        $key = strtolower(implode(',', $a['to']));
        if ($a['skip'] || isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $ready[] = [$l, $a];
    }
    if (!$ready) {
        flash('error', 'Nenhum lead pronto para envio automático.');
        redirect(url('auto', ['tab' => $tab, 'rows' => $rows, 'tpl' => $tpl['id']]));
    }
    $times = outbox_schedule_times($start, count($ready));
    $batch = 'auto-' . date('YmdHis');
    $code = (string) ($tpl['code'] ?: $tpl['name']);
    foreach ($ready as $i => [$l, $a]) {
        outbox_add($l, $a['to'], $a['subject'], $a['body'], $attIds, $status, $code, false, 'auto', $times[$i], $batch, false, $seq, $a['case_label']);
        log_activity($l['tab'], $l['key'], $l['row'], 'scheduled', 'Disparo automático agendado (modelo ' . $code . ') para ' . date('d/m/Y H:i', $times[$i]));
    }
    $first = date('d/m H:i', $times[0]);
    $lastT = date('d/m H:i', end($times));
    flash('success', count($ready) . ' e-mail(s) na fila: o primeiro sai ' . ($start <= time() + 60 ? 'agora' : 'em ' . $first)
        . (count($ready) > 1 ? ' e o último por volta de ' . $lastT : '') . '. Mantenha esta página aberta ou deixe o cron trabalhar.');
    redirect(url('outbox'));
}

$preview = [];
$seen = [];
foreach ($leads as $l) {
    $a = auto_compose($l, $tpl);
    $key = strtolower(implode(',', $a['to']));
    if (!$a['skip'] && $key !== '' && isset($seen[$key])) {
        $a['skip'] = 'mesmo endereço de outro lead deste lote';
    }
    $seen[$key] = true;
    $preview[] = [$l, $a];
}
$okN = count(array_filter($preview, fn($p) => !$p[1]['skip']));
$tplAtt = json_decode((string) $tpl['attachment_ids'], true) ?: [];
$stages = tab_stages(leads($tab));
$nowBusiness = next_business_time(time()) <= time() + 60;

layout_start('Disparo automático', ['active' => 'list', 'tab' => $tab]);
?>
<p class="crumbs"><a href="<?= e(url('list', ['tab' => $tab])) ?>">← Lista</a></p>
<h1>Disparo automático (<?= count($leads) ?>)</h1>
<?php if (!google_connected()): ?><div class="flash flash-error">A conta Google não está conectada. Peça ao administrador.</div><?php endif; ?>

<form class="card compose-top" method="get" action="<?= e(url()) ?>index.php">
  <input type="hidden" name="p" value="auto"><input type="hidden" name="tab" value="<?= e($tab) ?>">
  <?php foreach ($rows as $r): ?><input type="hidden" name="rows[]" value="<?= (int) $r ?>"><?php endforeach; ?>
  <label>Modelo
    <select name="tpl" data-autosubmit>
      <?php foreach ($tpls as $t): ?><option value="<?= (int) $t['id'] ?>" <?= (int) $t['id'] === (int) $tpl['id'] ? 'selected' : '' ?>><?= e(($t['code'] ? $t['code'] . '. ' : '') . $t['name']) ?></option><?php endforeach; ?>
    </select>
  </label>
  <p class="small muted">O CRM preenche cada e-mail pelas regras (caso da seção 9 pelo perfil, mês, data) e <b>tira os [colchetes] que não dá para preencher</b>: o parágrafo de instrução sai inteiro e, se o colchete estiver no meio do texto, sai a frase toda. Confira a prévia abaixo.</p>
</form>

<form method="post" class="stack" data-auto-form>
  <?= csrf_field() ?>
  <input type="hidden" name="tab" value="<?= e($tab) ?>"><input type="hidden" name="tpl" value="<?= (int) $tpl['id'] ?>">
  <?php foreach ($rows as $r): ?><input type="hidden" name="rows[]" value="<?= (int) $r ?>"><?php endforeach; ?>

  <div class="card stack">
    <div class="grid2">
      <label>Depois de enviar, mudar status para
        <select name="status"><option value="">(manter)</option><?php foreach ($stages as $s): ?><option <?= $s === $tpl['set_status'] ? 'selected' : '' ?>><?= e($s) ?></option><?php endforeach; ?></select>
      </label>
      <fieldset class="att-list"><legend>Anexos</legend>
        <?php foreach (attachments_list() as $a): ?><label class="check"><input type="checkbox" name="att[]" value="<?= (int) $a['id'] ?>" <?= in_array((int) $a['id'], array_map('intval', $tplAtt), true) ? 'checked' : '' ?>> <?= e($a['filename']) ?></label><?php endforeach; ?>
        <?php if (!attachments_list()): ?><span class="small muted">Nenhum anexo cadastrado.</span><?php endif; ?>
      </fieldset>
    </div>
    <?= sequence_fields($tpl) ?>
    <fieldset class="when"><legend>Quando</legend>
      <label class="check"><input type="radio" name="when" value="now" checked data-when> Agora</label>
      <label class="check"><input type="radio" name="when" value="at" data-when> Agendar para</label>
      <div class="dt-row" data-when-at hidden>
        <label>Data<input type="date" name="date" min="<?= e(date('Y-m-d')) ?>" value="<?= e(date('Y-m-d', strtotime('+1 day'))) ?>"></label>
        <label>Hora<input type="time" name="time" value="09:00"></label>
      </div>
    </fieldset>
    <p class="small muted">
      Proteções para o Gmail: um e-mail por lead, um de cada vez, com cerca de <?= (int) round($cfg['interval'] / 60) ?> min entre eles;
      no máximo <?= (int) $cfg['daily_limit'] ?> por dia (hoje: <?= outbox_sent_today() ?>)<?= $cfg['business'] ? '; só em horário comercial (seg a sex, 8h às 18h)' : '' ?>;
      não repete para quem recebeu e-mail nos últimos <?= (int) $cfg['skip_days'] ?> dias<?= $cfg['optout'] !== '' ? '; inclui a frase de descadastro' : '' ?>.
      <?php if (is_admin()): ?><a href="<?= e(url('settings')) ?>#envios">Ajustar</a><?php endif; ?>
    </p>
    <?php if ($cfg['business'] && !$nowBusiness): ?><div class="flash flash-info">Agora está fora do horário comercial: os envios automáticos começam às 8h do próximo dia útil.</div><?php endif; ?>
    <div class="row-actions">
      <span class="muted small"><b data-auto-count><?= $okN ?></b> de <?= count($preview) ?> pronto(s)</span>
      <button class="btn btn-primary" type="submit" <?= $okN ? '' : 'disabled' ?> data-confirm="Colocar os e-mails marcados na fila de envio automático?">⚡ Disparar</button>
    </div>
  </div>

  <?php foreach ($preview as [$l, $a]): ?>
  <article class="card auto-item <?= $a['skip'] ? 'skip' : '' ?>">
    <header class="mail-head">
      <label class="check"><input type="checkbox" name="pick[]" value="<?= (int) $l['row'] ?>" <?= $a['skip'] ? 'disabled' : 'checked' ?> data-auto-pick>
        <b><?= e($l['title']) ?></b></label>
      <span class="small <?= $a['skip'] ? 'err-text' : 'muted' ?>"><?= $a['skip'] ? 'Pulado: ' . e($a['skip']) : e(implode(', ', $a['to'])) ?></span>
    </header>
    <?php if (!$a['skip']): ?>
    <p class="small"><span class="muted">Assunto:</span> <?= e($a['subject']) ?></p>
    <?php if ($a['case']): ?><p class="small muted"><?= e($a['case']) ?></p><?php endif; ?>
    <?php foreach ($a['warn'] as $w): ?><p class="small warn-text">⚠ <?= e($w) ?></p><?php endforeach; ?>
    <?php if ($a['removed']): ?><p class="small muted">Saiu do texto: <?= e(implode(' · ', array_map(fn($r) => mb_strimwidth($r, 0, 90, '…'), $a['removed']))) ?></p><?php endif; ?>
    <details><summary class="small">Ver e-mail completo</summary><pre class="mail-preview"><?= e($a['body']) ?></pre></details>
    <p class="small"><a href="<?= e(url('email', ['tab' => $tab, 'rows' => [$l['row']], 'tpl' => $tpl['id']])) ?>" target="_blank">Prefere revisar e escrever à mão? Abrir este e-mail ↗</a></p>
    <?php endif; ?>
  </article>
  <?php endforeach; ?>
</form>
<?php
layout_end();
