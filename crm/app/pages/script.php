<?php
declare(strict_types=1);
require_once CRM_APP . '/views/layout.php';

// Atualizar modelos e casos pelo Script de Tom de Voz: o administrador cola o
// texto do Google Doc, confere o que mudou e aplica.

require_admin();
$text = '';
$parsed = null;

if (is_post()) {
    csrf_check();
    $act = $_POST['action'] ?? '';
    if ($act === 'restore') {
        $key = (string) ($_POST['key'] ?? '');
        $ok = script_restore($key);
        flash($ok ? 'success' : 'error', script_restore_label($key) . ($ok ? ' voltou ao texto anterior.' : ': não há texto anterior guardado.'));
        redirect(url('script'));
    }
    $text = (string) ($_POST['text'] ?? '');
    $parsed = script_parse($text);
    if ($act === 'apply') {
        $n = script_apply($parsed, array_map('strval', (array) ($_POST['pick'] ?? [])));
        flash('success', $n ? $n . ' item(ns) atualizado(s) pelo script. O texto anterior ficou guardado e pode ser restaurado abaixo.' : 'Nada foi alterado.');
        redirect(url('script'));
    }
}

function script_restore_label(string $key): string
{
    [$kind, $k] = array_pad(explode(':', $key, 2), 2, '');
    return ($kind === 'template' ? 'Modelo ' : 'Caso ') . $k;
}

$diff = $parsed ? script_diff($parsed) : [];
$changed = array_filter($diff, fn($d) => $d['changed']);
$backup = setting_json('script_backup', []);

layout_start('Atualizar pelo script', ['active' => 'templates']);
?>
<p class="crumbs"><a href="<?= e(url('templates')) ?>">← Modelos</a></p>
<h1>Atualizar pelo script</h1>
<div class="card stack">
  <p>O CRM guarda uma cópia dos modelos e dos casos. Quando você muda o <b>Script de Tom de Voz</b> no Google Docs, traga as mudanças para cá:</p>
  <ol class="small">
    <li>Abra o script no Google Docs, aperte <b>Ctrl+A</b> (no Mac, Cmd+A) e depois <b>Ctrl+C</b>.</li>
    <li>Clique na caixa abaixo, aperte <b>Ctrl+V</b> e clique em <b>Conferir mudanças</b>.</li>
    <li>Confira o que mudou e clique em <b>Aplicar</b>.</li>
  </ol>
  <p class="small muted">São lidos os modelos A a G e a variação para agências (seção 5) e os casos 1 a 8 com a frase de ligação (seção 9). Status, anexos, palavras-chave e prioridades dos casos continuam como estão no CRM.</p>
  <form method="post" class="stack">
    <?= csrf_field() ?>
    <textarea name="text" rows="8" placeholder="Cole aqui o texto inteiro do script" required><?= e($text) ?></textarea>
    <div class="row-actions"><button class="btn btn-primary" name="action" value="preview">Conferir mudanças</button></div>
  </form>
</div>

<?php if ($parsed): ?>
  <?php foreach ($parsed['errors'] as $err): ?><div class="flash flash-error"><?= e($err) ?></div><?php endforeach; ?>
  <?php if ($diff): ?>
  <form method="post" class="stack">
    <?= csrf_field() ?>
    <input type="hidden" name="text" value="<?= e($text) ?>">
    <div class="card row-actions">
      <span class="small"><b><?= count($changed) ?></b> de <?= count($diff) ?> item(ns) mudaram em relação ao CRM.</span>
      <button class="btn btn-primary" name="action" value="apply" <?= $changed ? '' : 'disabled' ?> data-confirm="Trocar os textos marcados pelos do script?">Aplicar</button>
    </div>
    <?php foreach ($diff as $d): $key = $d['kind'] . ':' . $d['key']; ?>
    <article class="card auto-item <?= $d['changed'] ? '' : 'skip' ?>">
      <header class="mail-head">
        <label class="check"><input type="checkbox" name="pick[]" value="<?= e($key) ?>" <?= $d['changed'] ? 'checked' : 'disabled' ?>> <b><?= e($d['label']) ?></b></label>
        <span class="small <?= $d['changed'] ? 'warn-text' : 'muted' ?>"><?= $d['changed'] ? ($d['cur'] ? 'Mudou' : 'Novo') : 'Igual ao CRM' ?></span>
      </header>
      <?php if ($d['changed']): ?>
        <?php if ($d['kind'] === 'template'): ?><p class="small"><span class="muted">Assunto:</span> <?= e($d['new']['subject']) ?></p><?php endif; ?>
        <details><summary class="small">Ver texto novo<?= $d['cur'] ? ' e o atual' : '' ?></summary>
          <div class="grid2">
            <div><p class="small muted">No script</p><pre class="mail-preview"><?= e($d['kind'] === 'template' ? $d['new']['body'] : $d['new']['body'] . "\n\n" . $d['new']['link']) ?></pre></div>
            <?php if ($d['cur']): ?><div><p class="small muted">No CRM hoje</p><pre class="mail-preview"><?= e($d['kind'] === 'template' ? $d['cur']['body'] : $d['cur']['body'] . "\n\n" . $d['cur']['link']) ?></pre></div><?php endif; ?>
          </div>
        </details>
      <?php endif; ?>
    </article>
    <?php endforeach; ?>
  </form>
  <?php endif; ?>
<?php endif; ?>

<?php if ($backup): ?>
<section class="card stack">
  <h2>Textos anteriores guardados</h2>
  <p class="small muted">A última versão de cada item antes de ser atualizado pelo script. Restaurar desfaz a atualização só daquele item.</p>
  <?php foreach ($backup as $key => $b): ?>
  <div class="row-actions">
    <span class="small"><b><?= e(script_restore_label((string) $key)) ?></b> <span class="muted">· guardado em <?= e(date('d/m/Y H:i', strtotime((string) ($b['saved_at'] ?? 'now')))) ?></span></span>
    <form method="post" class="inline" data-confirm="Voltar este item ao texto anterior?"><?= csrf_field() ?><input type="hidden" name="key" value="<?= e((string) $key) ?>"><button class="btn btn-sm" name="action" value="restore">Restaurar</button></form>
  </div>
  <?php endforeach; ?>
</section>
<?php endif; ?>
<?php
layout_end();
