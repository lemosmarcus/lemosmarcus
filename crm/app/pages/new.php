<?php
declare(strict_types=1);
require_once CRM_APP . '/views/layout.php';

sync_sheet();
$tab = current_tab();
if (!$tab) {
    redirect(url('board'));
}
$headers = tab_headers($tab);
$roles = tab_roles($tab);
$error = null;

if (is_post()) {
    csrf_check();
    $f = (array) ($_POST['f'] ?? []);
    $values = [];
    foreach ($headers as $i => $h) {
        $values[$h] = trim(str_replace("\r\n", "\n", (string) ($f[$i] ?? '')));
    }
    if (($values[$headers[0]] ?? '') === '') {
        $error = 'Preencha "' . $headers[0] . '".';
    } else {
        $lead = add_lead($tab, $values);
        log_activity($tab, $lead['key'], $lead['row'], 'create', 'Incluiu o registro pelo CRM');
        flash('success', 'Incluído na planilha, linha ' . $lead['row'] . '.');
        redirect(url('lead', ['tab' => $tab, 'row' => $lead['row']]));
    }
}

layout_start('Novo registro', ['active' => 'board', 'tab' => $tab]);
?>
<p class="crumbs"><a href="<?= e(url('board', ['tab' => $tab])) ?>">← <?= e($tab) ?></a></p>
<h1>Novo registro em “<?= e($tab) ?>”</h1>
<?php if ($error): ?><div class="flash flash-error"><?= e($error) ?></div><?php endif; ?>
<form method="post" class="card fields">
  <?= csrf_field() ?>
  <?php foreach ($headers as $i => $h):
    $val = (string) ($_POST['f'][$i] ?? '');
    if ($val === '' && $i === $roles['added']) $val = today_br();
  ?>
    <label class="field <?= in_array(norm($h), ['gatilho / historico', 'como abordar', 'o que fazem', 'observacoes', 'como oferecer a palestra'], true) ? 'field-long' : '' ?>">
      <span><?= e($h) ?><?= $i === 0 ? ' *' : '' ?></span>
      <?php if ($i === $roles['status']): ?>
        <select name="f[<?= $i ?>]"><?php foreach (stages() as $s): ?><option <?= $s === $val ? 'selected' : '' ?>><?= e($s) ?></option><?php endforeach; ?></select>
      <?php else: ?>
        <input name="f[<?= $i ?>]" value="<?= e($val) ?>" <?= $i === 0 ? 'required autofocus' : '' ?>>
      <?php endif; ?>
    </label>
  <?php endforeach; ?>
  <div class="sticky-save"><button class="btn btn-primary" type="submit">Incluir na planilha</button></div>
</form>
<?php
layout_end();
