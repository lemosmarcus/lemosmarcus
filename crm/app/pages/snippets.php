<?php
declare(strict_types=1);
require_once CRM_APP . '/views/layout.php';

// Banco de frases prontas por segmento: preenchem o colchete das
// "2 ou 3 frases específicas" quando as palavras-chave batem com o lead.

$admin = is_admin();
$editId = isset($_GET['edit']) ? (int) $_GET['edit'] : null;

if (is_post()) {
    require_admin();
    csrf_check();
    $act = $_POST['action'] ?? '';
    $id = (int) ($_POST['id'] ?? 0);
    if ($act === 'delete') {
        db()->prepare('DELETE FROM snippets WHERE id = ?')->execute([$id]);
        flash('success', 'Frase excluída.');
        redirect(url('snippets'));
    }
    if ($act === 'toggle') {
        db()->prepare('UPDATE snippets SET active = 1 - active, updated_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s'), $id]);
        redirect(url('snippets'));
    }
    $clean = fn($k) => trim(str_replace("\r\n", "\n", (string) ($_POST[$k] ?? '')));
    $data = [$clean('title'), $clean('body'), $clean('keywords'), (int) ($_POST['priority'] ?? 50), !empty($_POST['active']) ? 1 : 0, date('Y-m-d H:i:s')];
    if ($data[0] === '' || $data[1] === '') {
        flash('error', 'Título e texto são obrigatórios.');
        redirect(url('snippets', ['edit' => $id]));
    }
    if ($id) {
        $data[] = $id;
        db()->prepare('UPDATE snippets SET title=?, body=?, keywords=?, priority=?, active=?, updated_at=? WHERE id=?')->execute($data);
        flash('success', 'Frase salva.');
    } else {
        db()->prepare('INSERT INTO snippets (title, body, keywords, priority, active, updated_at) VALUES (?,?,?,?,?,?)')->execute($data);
        flash('success', 'Frase criada.');
    }
    redirect(url('snippets'));
}

layout_start('Frases prontas', ['active' => 'templates']);

if ($editId !== null && $admin):
    $s = $editId ? snippet_get($editId) : null;
    $s = $s ?: ['id' => '', 'title' => '', 'body' => '', 'keywords' => '', 'priority' => 50, 'active' => 1];
?>
  <p class="crumbs"><a href="<?= e(url('snippets')) ?>">← Frases prontas</a></p>
  <h1><?= $s['id'] ? 'Editar frase' : 'Nova frase' ?></h1>
  <form method="post" class="card stack">
    <?= csrf_field() ?><input type="hidden" name="id" value="<?= e($s['id']) ?>">
    <label>Título (segmento)<input name="title" required value="<?= e($s['title']) ?>" placeholder="Ex.: Cooperativas do agro"></label>
    <label>Texto (2 ou 3 frases)<textarea name="body" rows="5" required data-autogrow><?= e($s['body']) ?></textarea></label>
    <p class="small muted">Pode usar <code>{{Empresa}}</code>, <code>{{Nome}}</code> e qualquer coluna da planilha, como <code>{{Público do evento}}</code>. Se a coluna estiver vazia para um lead, no envio automático a frase que depende dela sai do texto; no envio manual ela aparece entre [colchetes] para você completar.</p>
    <label>Palavras-chave<textarea name="keywords" rows="2" data-autogrow placeholder="agro, cooperativa, produtores"><?= e($s['keywords']) ?></textarea></label>
    <p class="small muted">Separe por vírgula. Funciona como nos casos: o CRM procura as palavras na aba e nas colunas do lead e usa a frase com mais palavras encontradas. Sem nenhuma, o colchete continua para você escrever.</p>
    <div class="grid2">
      <label>Prioridade no desempate (menor vence)<input type="number" name="priority" value="<?= e($s['priority']) ?>"></label>
      <label class="check"><input type="checkbox" name="active" value="1" <?= (int) $s['active'] ? 'checked' : '' ?>> Ativa</label>
    </div>
    <div class="row-actions"><button class="btn btn-primary" type="submit">Salvar</button></div>
  </form>
  <?php if ($s['id']): ?>
  <form method="post" data-confirm="Excluir esta frase?"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= e($s['id']) ?>"><button class="btn btn-danger" type="submit">Excluir frase</button></form>
  <?php endif; ?>
<?php else: ?>
  <p class="crumbs"><a href="<?= e(url('templates')) ?>">← Modelos</a></p>
  <div class="toolbar"><h1>Frases prontas</h1>
    <?php if ($admin): ?><div class="toolbar-actions"><a class="btn btn-primary" href="<?= e(url('snippets', ['edit' => 0])) ?>">+ Nova frase</a></div><?php endif; ?>
  </div>
  <p class="muted small">Preenchem o colchete “2 ou 3 frases específicas sobre a pessoa ou o evento” quando as palavras-chave batem com o perfil do lead, no e-mail manual e no disparo automático. Na tela de e-mail também dá para inserir qualquer frase com um clique. As frases de exemplo começam <b>desativadas</b>: revise o texto no seu tom e ative.</p>
  <div class="tpl-grid">
  <?php foreach (snippets_all() as $s): ?>
    <article class="card tpl<?= (int) $s['active'] ? '' : ' case-off' ?>">
      <header><b><?= e($s['title']) ?></b><?php if ($admin): ?> <a class="small" href="<?= e(url('snippets', ['edit' => $s['id']])) ?>">Editar</a><?php endif; ?></header>
      <?php if (!(int) $s['active']): ?><p class="small"><span class="pill">Desativada</span></p><?php endif; ?>
      <p class="tpl-body"><?= nl2br(e($s['body'])) ?></p>
      <p class="small muted">Palavras-chave: <?= trim((string) $s['keywords']) !== '' ? e($s['keywords']) : '(só inserção manual)' ?> · prioridade <?= (int) $s['priority'] ?></p>
      <?php if ($admin): ?>
      <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int) $s['id'] ?>"><button class="btn btn-sm" type="submit"><?= (int) $s['active'] ? 'Desativar' : 'Ativar' ?></button></form>
      <?php endif; ?>
    </article>
  <?php endforeach; ?>
  </div>
  <?php if (!snippets_all()): ?><p class="muted">Nenhuma frase cadastrada.</p><?php endif; ?>
<?php endif;
layout_end();
