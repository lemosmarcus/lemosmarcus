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
    if ($act === 'link') {
        $raw = trim((string) ($_POST['doc'] ?? ''));
        if ($raw !== '' && script_doc_id($raw) === '') {
            flash('error', 'Esse link não parece ser de um documento do Google Docs.');
            redirect(url('script'));
        }
        set_setting('script_doc_id', script_doc_id($raw));
        set_setting('script_auto', !empty($_POST['auto']) ? '1' : '0');
        set_setting('script_doc_rev', '');
        set_setting('script_last_check', '0');
        flash('success', 'Ligação com o script salva.');
        redirect(url('script'));
    }
    $text = (string) ($_POST['text'] ?? '');
    if ($act === 'pull') {
        try {
            [$text] = script_fetch_doc();
            set_setting('script_last_error', null);
        } catch (Throwable $e) {
            flash('error', $e->getMessage());
            redirect(url('script'));
        }
    }
    $parsed = script_parse($text);
    if ($act === 'apply') {
        $n = script_apply($parsed, array_map('strval', (array) ($_POST['pick'] ?? [])));
        set_setting('script_doc_rev', '');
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
<?php
$docId = script_doc_id();
$last = setting_json('script_last_sync', []);
$lastErr = (string) setting('script_last_error', '');
?>
<div class="card stack">
  <h2>Direto do Google Docs</h2>
  <p class="small">O CRM confere o script <b>de hora em hora</b>. Quando ele muda, os modelos e os casos são atualizados sozinhos, e o texto anterior fica guardado aqui embaixo. Você também pode puxar agora e conferir antes de aplicar.</p>
  <form method="post" class="stack">
    <?= csrf_field() ?>
    <label>Link do script no Google Docs
      <input name="doc" value="<?= e($docId ? 'https://docs.google.com/document/d/' . $docId . '/edit' : '') ?>" placeholder="https://docs.google.com/document/d/…"></label>
    <label class="check"><input type="checkbox" name="auto" value="1" <?= setting('script_auto', '1') === '1' ? 'checked' : '' ?>> Atualizar sozinho quando o script mudar</label>
    <div class="row-actions">
      <button class="btn" name="action" value="link">Salvar</button>
      <?php if ($docId): ?><button class="btn btn-primary" name="action" value="pull" formnovalidate>Puxar agora e conferir</button><?php endif; ?>
    </div>
  </form>
  <p class="small muted">
    <?php if ((int) setting('script_last_check', '0') > 0): ?>Última conferência: <?= e(date('d/m H:i', (int) setting('script_last_check'))) ?>.<?php endif; ?>
    <?php if (!empty($last['at'])): ?> Última atualização vinda do script: <?= e(date('d/m H:i', (int) $last['at'])) ?> (<?= (int) $last['n'] ?> item(ns)).<?php endif; ?>
  </p>
  <?php if ($lastErr !== ''): ?><div class="flash flash-error"><?= e($lastErr) ?></div><?php endif; ?>
  <p class="small muted">Para funcionar: (1) a Google Docs API ativada no projeto do Google Cloud; (2) o script compartilhado com a conta conectada ao CRM<?= sender_email() ? ' (' . e(sender_email()) . ')' : '' ?>; (3) a conta reconectada uma vez em Configurações, para autorizar a leitura de documentos.</p>
</div>

<div class="card stack">
  <h2>Ou cole o texto</h2>
  <p class="small">Se a leitura direta não estiver configurada, dá para trazer as mudanças à mão:</p>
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
