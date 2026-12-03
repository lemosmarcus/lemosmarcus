<?php
declare(strict_types=1);
require_once CRM_APP . '/views/layout.php';

$admin = is_admin();
$editId = isset($_GET['edit']) ? (int) $_GET['edit'] : null;

if (is_post()) {
    require_admin();
    csrf_check();
    $act = $_POST['action'] ?? '';
    $id = (int) ($_POST['id'] ?? 0);
    if ($act === 'delete') {
        db()->prepare('DELETE FROM cases WHERE id = ?')->execute([$id]);
        if ((int) setting('case_default', 0) === $id) {
            set_setting('case_default', null);
        }
        flash('success', 'Caso excluído.');
        redirect(url('cases'));
    }
    if ($act === 'toggle') {
        db()->prepare('UPDATE cases SET active = 1 - active, updated_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s'), $id]);
        redirect(url('cases'));
    }
    $clean = fn($k) => trim(str_replace("\r\n", "\n", (string) ($_POST[$k] ?? '')));
    $data = [
        $clean('code') ?: null,
        $clean('title'),
        $clean('body'),
        $clean('link'),
        $clean('keywords'),
        (int) ($_POST['priority'] ?? 50),
        !empty($_POST['active']) ? 1 : 0,
        date('Y-m-d H:i:s'),
    ];
    if ($data[1] === '' || $data[2] === '') {
        flash('error', 'Título e texto do caso são obrigatórios.');
        redirect(url('cases', ['edit' => $id]));
    }
    if ($id) {
        $data[] = $id;
        db()->prepare('UPDATE cases SET code=?, title=?, body=?, link=?, keywords=?, priority=?, active=?, updated_at=? WHERE id=?')->execute($data);
        flash('success', 'Caso salvo.');
    } else {
        db()->prepare('INSERT INTO cases (code, title, body, link, keywords, priority, active, updated_at) VALUES (?,?,?,?,?,?,?,?)')->execute($data);
        $id = (int) db()->lastInsertId();
        flash('success', 'Caso criado.');
    }
    if (!empty($_POST['is_default'])) {
        set_setting('case_default', (string) $id);
    } elseif ((int) setting('case_default', 0) === $id) {
        set_setting('case_default', null);
    }
    redirect(url('cases'));
}

layout_start('Casos', ['active' => 'templates']);
$defaultId = (int) (case_default()['id'] ?? 0);

if ($editId !== null && $admin):
    $c = $editId ? case_get($editId) : null;
    $c = $c ?: ['id' => '', 'code' => '', 'title' => '', 'body' => '', 'link' => '', 'keywords' => '', 'priority' => 50, 'active' => 1];
?>
  <p class="crumbs"><a href="<?= e(url('cases')) ?>">← Casos</a></p>
  <h1><?= $c['id'] ? 'Editar caso' : 'Novo caso' ?></h1>
  <form method="post" class="card stack">
    <?= csrf_field() ?><input type="hidden" name="id" value="<?= e($c['id']) ?>">
    <div class="grid2">
      <label>Número (ex.: 9)<input name="code" value="<?= e($c['code']) ?>" maxlength="12"></label>
      <label>Título<input name="title" required value="<?= e($c['title']) ?>" placeholder="Ex.: O líder que olha para a frente (liderança e confiança)"></label>
    </div>
    <label>Texto do caso<textarea name="body" rows="7" required data-autogrow><?= e($c['body']) ?></textarea></label>
    <label>Frase de ligação com a empresa<textarea name="link" rows="2" data-autogrow placeholder="Ex.: Nas empresas, a pergunta é parecida: ..."><?= e($c['link']) ?></textarea></label>
    <p class="small muted">No e-mail, o texto do caso e a frase de ligação formam um parágrafo só.</p>
    <label>Palavras-chave para a escolha automática<textarea name="keywords" rows="2" data-autogrow placeholder="liderança, gestores, convenção"><?= e($c['keywords']) ?></textarea></label>
    <p class="small muted">Separe por vírgula. O CRM procura essas palavras no nome da aba e nas colunas do lead (sem diferenciar acentos e maiúsculas) e escolhe o caso com mais palavras encontradas. Palavras de até 4 letras (RH, IA, CX) só contam inteiras; as maiores aceitam variações (“operaç” pega operação e operações). Deixe em branco para o caso só ser escolhido à mão.</p>
    <div class="grid2">
      <label>Prioridade no desempate (menor vence)<input type="number" name="priority" value="<?= e($c['priority']) ?>"></label>
      <div class="stack">
        <label class="check"><input type="checkbox" name="active" value="1" <?= (int) $c['active'] ? 'checked' : '' ?>> Ativo (aparece na escolha dos e-mails)</label>
        <label class="check"><input type="checkbox" name="is_default" value="1" <?= $c['id'] && (int) $c['id'] === $defaultId ? 'checked' : '' ?>> Caso padrão (perfil misto ou desconhecido e agências)</label>
      </div>
    </div>
    <div class="row-actions"><button class="btn btn-primary" type="submit">Salvar</button></div>
  </form>
  <?php if ($c['id']): ?>
  <form method="post" data-confirm="Excluir este caso? Os e-mails já enviados não mudam."><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= e($c['id']) ?>"><button class="btn btn-danger" type="submit">Excluir caso</button></form>
  <?php endif; ?>
<?php else: ?>
  <p class="crumbs"><a href="<?= e(url('templates')) ?>">← Modelos</a></p>
  <div class="toolbar"><h1>Casos da seção 9</h1>
    <?php if ($admin): ?><div class="toolbar-actions"><a class="btn btn-primary" href="<?= e(url('cases', ['edit' => 0])) ?>">+ Novo caso</a></div><?php endif; ?>
  </div>
  <p class="muted small">Nos modelos de primeiro contato, o CRM insere um destes casos pelas palavras-chave do perfil do lead. Na tela de e-mail, dá para trocar o caso antes de enviar.</p>
  <div class="tpl-grid">
  <?php foreach (cases_all() as $c): ?>
    <article class="card tpl<?= (int) $c['active'] ? '' : ' case-off' ?>">
      <header><b><?= e(case_label($c)) ?></b><?php if ($admin): ?> <a class="small" href="<?= e(url('cases', ['edit' => $c['id']])) ?>">Editar</a><?php endif; ?></header>
      <p class="small"><?php if ((int) $c['id'] === $defaultId): ?><span class="pill">Padrão</span> <?php endif; ?><?php if (!(int) $c['active']): ?><span class="pill">Inativo</span> <?php endif; ?></p>
      <p class="tpl-body"><?= nl2br(e(case_paragraph($c))) ?></p>
      <p class="small muted">Palavras-chave: <?= $c['keywords'] !== '' && $c['keywords'] !== null ? e($c['keywords']) : '(só escolha manual)' ?> · prioridade <?= (int) $c['priority'] ?></p>
      <?php if ($admin): ?>
      <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int) $c['id'] ?>"><button class="btn btn-sm" type="submit"><?= (int) $c['active'] ? 'Desativar' : 'Ativar' ?></button></form>
      <?php endif; ?>
    </article>
  <?php endforeach; ?>
  </div>
  <?php if (!cases_all()): ?><p class="muted">Nenhum caso cadastrado.</p><?php endif; ?>
<?php endif;
layout_end();
