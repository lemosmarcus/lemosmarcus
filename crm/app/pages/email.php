<?php
declare(strict_types=1);
require_once CRM_APP . '/views/layout.php';

$tab = (string) ($_GET['tab'] ?? '');
if (!in_array($tab, crm_tabs(), true)) {
    redirect(url('board'));
}
$rows = array_slice(array_unique(array_map('intval', (array) ($_GET['rows'] ?? []))), 0, 50);
$leads = array_values(array_filter(array_map(fn($r) => lead($tab, $r), $rows)));
if (!$leads) {
    flash('error', 'Selecione pelo menos um registro.');
    redirect(url('list', ['tab' => $tab]));
}
$tpls = templates('email');
$tplId = (int) ($_GET['tpl'] ?? ($tpls[0]['id'] ?? 0));
$tpl = template($tplId) ?: ($tpls[0] ?? null);
$tplAtt = $tpl ? (json_decode((string) $tpl['attachment_ids'], true) ?: []) : [];
$atts = attachments_list();
$stages = tab_stages(leads($tab));
$lint = lint_config();
$bulk = count($leads) > 1;
$withEmail = count(array_filter($leads, fn($l) => $l['emails']));

layout_start('E-mail', ['active' => 'list', 'tab' => $tab, 'main_class' => 'container container-mail']);
?>
<p class="crumbs"><a href="<?= e($bulk ? url('list', ['tab' => $tab]) : url('lead', ['tab' => $tab, 'row' => $leads[0]['row']])) ?>">← Voltar</a></p>
<h1><?= $bulk ? 'E-mail em massa (' . count($leads) . ')' : 'E-mail para ' . e($leads[0]['title']) ?></h1>
<?php if (!google_connected()): ?><div class="flash flash-error">A conta Google não está conectada. Peça ao administrador.</div><?php endif; ?>
<?php if ($withEmail < count($leads)): ?><div class="flash flash-info"><?= $bulk ? (count($leads) - $withEmail) . ' registro(s) sem e-mail na planilha: digite o destinatário no campo "Para" (os que ficarem em branco serão pulados).' : 'Este lead não tem e-mail na planilha: digite o destinatário no campo "Para".' ?></div><?php endif; ?>

<form class="card compose-top" method="get" action="<?= e(url()) ?>index.php">
  <input type="hidden" name="p" value="email"><input type="hidden" name="tab" value="<?= e($tab) ?>">
  <?php foreach ($rows as $r): ?><input type="hidden" name="rows[]" value="<?= (int) $r ?>"><?php endforeach; ?>
  <label>Modelo
    <select name="tpl" data-autosubmit>
      <?php foreach ($tpls as $t): ?><option value="<?= (int) $t['id'] ?>" <?= $tpl && $t['id'] == $tpl['id'] ? 'selected' : '' ?>><?= e(($t['code'] ? $t['code'] . '. ' : '') . $t['name']) ?></option><?php endforeach; ?>
    </select>
  </label>
  <p class="small muted">Trocar de modelo refaz os textos abaixo. O CRM já insere o caso da seção 9 pelo perfil do lead e tira os trechos opcionais.<?php if (ai_configured()): ?> A IA tenta completar o que faltar; se ela não responder, complete à mão.<?php else: ?> O que sobrar entre [colchetes] você completa à mão<?= snippets_all(true) ? ' ou com uma frase pronta' : (is_admin() ? ' (dica: ative as <a href="' . e(url('snippets')) . '">frases prontas</a> para preencher as frases sobre a empresa)' : '') ?>.<?php endif; ?></p>
</form>

<div class="compose" data-compose data-ai="<?= ai_configured() ? '1' : '' ?>" data-ai-auto="<?= ai_configured() && ai_autofill() ? '1' : '' ?>" data-lint='<?= e(json_encode($lint, JSON_UNESCAPED_UNICODE)) ?>'>
  <div class="card compose-opts">
    <label>Depois de enviar, mudar status para
      <select data-opt-status>
        <option value="">(manter)</option>
        <?php foreach ($stages as $s): ?><option <?= $tpl && $s === $tpl['set_status'] ? 'selected' : '' ?>><?= e($s) ?></option><?php endforeach; ?>
      </select>
    </label>
    <fieldset class="att-list"><legend>Anexos</legend>
      <?php if (!$atts): ?><span class="small muted">Nenhum anexo cadastrado<?= is_admin() ? ' (cadastre em Configurações)' : '' ?>.</span><?php endif; ?>
      <?php foreach ($atts as $a): ?>
        <label class="check"><input type="checkbox" data-opt-att value="<?= (int) $a['id'] ?>" <?= in_array((int) $a['id'], array_map('intval', $tplAtt), true) ? 'checked' : '' ?>> <?= e($a['filename']) ?> <span class="muted small">(<?= number_format($a['size'] / 1048576, 1, ',', '.') ?> MB)</span></label>
      <?php endforeach; ?>
    </fieldset>
    <?= sequence_fields($tpl) ?>
    <p class="small muted">Remetente: <b><?= e(setting('sender_name', '')) ?> &lt;<?= e(sender_email() ?: 'conta Google não conectada') ?>&gt;</b></p>
  </div>

  <?php
  $activeSnippets = snippets_all(true);
  $activeCases = cases_all(true);
  $casesJson = [];
  foreach ($activeCases as $c) {
      $casesJson[(int) $c['id']] = case_paragraph($c);
  }
  ?>
  <script type="application/json" id="cases-data"><?= json_encode($casesJson, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
  <?php foreach ($leads as $l):
      $vars = template_vars($l);
      $last = last_email_sent($tab, $l['key']);
      $subject = $tpl ? render_template((string) $tpl['subject'], $vars) : '';
      $body = $tpl ? render_template((string) $tpl['body'], $vars) : '';
      $ruleNote = '';
      $caseId = null;
      $caseText = '';
      if ($tpl) {
          $filled = rules_fill($l, (string) ($tpl['code'] ?? ''), $subject, $body);
          [$subject, $body, $ruleNote, $caseId, $caseText] = [$filled['subject'], $filled['body'], $filled['note'], $filled['case_id'], $filled['case_text']];
      }
      $reply = $last && $tpl && (int) $tpl['reply_in_thread'] === 1;
      if ($reply) {
          $subject = 'Re: ' . preg_replace('/^(re:\s*)+/i', '', (string) ($last['subject'] ?? $subject));
      }
  ?>
  <article class="card mail" data-mail data-min-words="<?= $tpl && preg_match('/^(A|B|G)/i', (string) $tpl['code']) ? '1' : '' ?>" data-tab="<?= e($tab) ?>" data-row="<?= (int) $l['row'] ?>" data-key="<?= e($l['key']) ?>" data-tpl="<?= e((string) ($tpl['code'] ?? $tpl['name'] ?? '')) ?>">
    <header class="mail-head">
      <h2><a href="<?= e(url('lead', ['tab' => $tab, 'row' => $l['row']])) ?>" target="_blank"><?= e($l['title']) ?></a></h2>
      <span class="mail-state" data-state></span>
    </header>
    <div class="mail-grid">
    <details class="ctx" <?= count($leads) <= 3 ? 'open' : '' ?>><summary>Sobre o lead</summary>
      <?= lead_org_html($l, true) ?>
      <dl><?php foreach (lead_context($l) as $k => $v): ?><dt><?= e($k) ?></dt><dd><?= linkify_text($v) ?></dd><?php endforeach; ?></dl>
      <p class="small"><a href="<?= e(url('lead', ['tab' => $tab, 'row' => $l['row']])) ?>" target="_blank">Abrir ficha completa e histórico ↗</a></p>
    </details>
    <div class="mail-main">
    <label>Para<input data-to type="text" inputmode="email" autocomplete="off" value="<?= e(implode(', ', $l['emails'])) ?>" placeholder="email@empresa.com"></label>
    <?php if (!$l['emails'] && ($emailCols = tab_roles($tab)['email'])): ?>
      <label class="check small"><input type="checkbox" data-save-email checked> Gravar o endereço digitado na coluna “<?= e(tab_headers($tab)[$emailCols[0]] ?? 'E-mail') ?>” da planilha</label>
    <?php endif; ?>
    <label>Assunto<input data-subject value="<?= e($subject) ?>"></label>
    <label>Mensagem<textarea data-body rows="14" data-autogrow><?= e($body) ?></textarea></label>
    <?php if ($last): ?>
      <label class="check"><input type="checkbox" data-reply <?= $reply ? 'checked' : '' ?>> Responder na mesma conversa do último e-mail (<?= e($last['subject'] ?? '') ?>)</label>
    <?php endif; ?>
    <div class="lint" data-lint-out></div>
    <?php if ($caseId !== null): ?>
    <div class="case-pick">
      <label>Caso da seção 9<select data-case data-case-text="<?= e($caseText) ?>">
        <?php foreach ($activeCases as $c): ?><option value="<?= (int) $c['id'] ?>" <?= (int) $c['id'] === $caseId ? 'selected' : '' ?>><?= e(case_label($c)) ?></option><?php endforeach; ?>
        <option value="">(sem caso)</option>
      </select></label>
      <p class="small muted rule-note">Escolhido automaticamente: <?= e($ruleNote) ?>. <a href="<?= e(url('cases')) ?>" target="_blank">Editar casos</a></p>
    </div>
    <?php endif; ?>
    <?php if ($activeSnippets): $snipMap = []; foreach ($activeSnippets as $sn) { $snipMap[(int) $sn['id']] = snippet_text($sn, $l); } ?>
    <label class="snip-pick">Inserir frase pronta
      <select data-snippet data-snippets="<?= e(json_encode($snipMap, JSON_UNESCAPED_UNICODE)) ?>">
        <option value="">Escolha um segmento…</option>
        <?php foreach ($activeSnippets as $sn): ?><option value="<?= (int) $sn['id'] ?>"><?= e($sn['title']) ?></option><?php endforeach; ?>
      </select>
    </label>
    <?php endif; ?>
    <?php if (ai_configured()): ?><button class="btn btn-sm" type="button" data-ai-fill>✨ Preencher [colchetes] com IA</button><?php endif; ?>
    <?php if (!$bulk): ?>
    <div class="row-actions">
      <button class="btn" type="button" data-send="draft">Salvar rascunho no Gmail</button>
      <button class="btn" type="button" data-schedule-toggle>🕒 Agendar envio</button>
      <button class="btn btn-primary" type="button" data-send="send">Enviar agora</button>
    </div>
    <div class="sched-row" data-schedule-row hidden>
      <div class="dt-row">
        <label>Data<input type="date" data-sched-date min="<?= e(date('Y-m-d')) ?>" value="<?= e(date('Y-m-d', strtotime('+1 day'))) ?>"></label>
        <label>Hora<input type="time" data-sched-time value="09:00"></label>
      </div>
      <button class="btn btn-primary" type="button" data-schedule-confirm>Confirmar agendamento</button>
      <p class="small muted">O e-mail fica pronto na fila e sai sozinho na hora marcada (pelo cron, mesmo com o CRM fechado). Acompanhe ou cancele em <a href="<?= e(url('outbox')) ?>">Envios</a>.</p>
    </div>
    <?php endif; ?>
    </div>
    </div>
  </article>
  <?php endforeach; ?>

  <?php if ($bulk): ?>
  <div class="card sticky-bulk">
    <div class="progress" hidden data-progress><div></div></div>
    <div class="row-actions">
      <button class="btn" type="button" data-send-all="draft">Criar todos como rascunho no Gmail</button>
      <button class="btn" type="button" data-schedule-toggle>🕒 Agendar todos</button>
      <button class="btn btn-primary" type="button" data-send-all="send">Enviar todos</button>
    </div>
    <div class="sched-row" data-schedule-row hidden>
      <div class="dt-row">
        <label>A partir de<input type="date" data-sched-date min="<?= e(date('Y-m-d')) ?>" value="<?= e(date('Y-m-d', strtotime('+1 day'))) ?>"></label>
        <label>Hora<input type="time" data-sched-time value="09:00"></label>
      </div>
      <button class="btn btn-primary" type="button" data-schedule-all>Confirmar agendamento</button>
      <p class="small muted">Os e-mails saem um por vez, a partir desse horário, com cerca de <?= (int) round(outbox_cfg()['interval'] / 60) ?> min entre um e outro.</p>
    </div>
    <p class="small muted">Os envios saem um por vez, com intervalo de alguns segundos. E-mails com <b>[colchetes]</b> não preenchidos ficam de fora até você completar.</p>
  </div>
  <?php endif; ?>
</div>
<?php
layout_end();
