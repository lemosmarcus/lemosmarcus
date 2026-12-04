<?php
declare(strict_types=1);
require_once CRM_APP . '/views/layout.php';

$admin = is_admin();
$editId = isset($_GET['edit']) ? (int) $_GET['edit'] : null;

if (is_post()) {
    require_admin();
    csrf_check();
    $act = $_POST['action'] ?? '';
    if ($act === 'li_note') {
        $note = trim(str_replace(["\r\n", "\n"], ' ', (string) ($_POST['li_note'] ?? '')));
        set_setting('linkedin_note', $note !== '' ? $note : null);
        flash('success', 'Texto do convite no LinkedIn salvo.');
        redirect(url('templates'));
    }
    if ($act === 'delete') {
        db()->prepare('DELETE FROM templates WHERE id = ?')->execute([(int) $_POST['id']]);
        flash('success', 'Modelo excluído.');
        redirect(url('templates'));
    }
    $channel = ($_POST['channel'] ?? 'email') === 'whatsapp' ? 'whatsapp' : 'email';
    $data = [
        $channel,
        trim((string) ($_POST['code'] ?? '')) ?: null,
        trim((string) ($_POST['name'] ?? '')),
        $channel === 'email' ? trim((string) ($_POST['subject'] ?? '')) : null,
        str_replace("\r\n", "\n", (string) ($_POST['body'] ?? '')),
        trim((string) ($_POST['set_status'] ?? '')) ?: null,
        json_encode(array_map('intval', (array) ($_POST['att'] ?? []))),
        !empty($_POST['reply_in_thread']) ? 1 : 0,
        (int) ($_POST['sort'] ?? 0),
        date('Y-m-d H:i:s'),
    ];
    if ($data[2] === '' || trim($data[4]) === '') {
        flash('error', 'Nome e texto são obrigatórios.');
    } elseif (!empty($_POST['id'])) {
        $data[] = (int) $_POST['id'];
        db()->prepare('UPDATE templates SET channel=?, code=?, name=?, subject=?, body=?, set_status=?, attachment_ids=?, reply_in_thread=?, sort=?, updated_at=? WHERE id=?')->execute($data);
        flash('success', 'Modelo salvo.');
    } else {
        db()->prepare('INSERT INTO templates (channel, code, name, subject, body, set_status, attachment_ids, reply_in_thread, sort, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)')->execute($data);
        flash('success', 'Modelo criado.');
    }
    redirect(url('templates'));
}

layout_start('Modelos', ['active' => 'templates']);

if ($editId !== null && $admin):
    $t = $editId ? template($editId) : null;
    $t = $t ?: ['id' => '', 'channel' => $_GET['channel'] ?? 'email', 'code' => '', 'name' => '', 'subject' => '', 'body' => "Olá, {{Nome}}, tudo bem?\n\n\n\n{{Assinatura}}", 'set_status' => '', 'attachment_ids' => '[]', 'reply_in_thread' => 0, 'sort' => 99];
    $tAtt = json_decode((string) $t['attachment_ids'], true) ?: [];
?>
  <p class="crumbs"><a href="<?= e(url('templates')) ?>">← Modelos</a></p>
  <h1><?= $t['id'] ? 'Editar modelo' : 'Novo modelo' ?></h1>
  <form method="post" class="card stack">
    <?= csrf_field() ?><input type="hidden" name="id" value="<?= e($t['id']) ?>">
    <div class="grid2">
      <label>Canal<select name="channel" data-channel><option value="email" <?= $t['channel'] === 'email' ? 'selected' : '' ?>>E-mail</option><option value="whatsapp" <?= $t['channel'] === 'whatsapp' ? 'selected' : '' ?>>WhatsApp</option></select></label>
      <label>Código (ex.: A)<input name="code" value="<?= e($t['code']) ?>" maxlength="10"></label>
      <label>Nome<input name="name" required value="<?= e($t['name']) ?>"></label>
      <label>Ordem<input type="number" name="sort" value="<?= e($t['sort']) ?>"></label>
    </div>
    <label data-email-only>Assunto<input name="subject" value="<?= e($t['subject']) ?>"></label>
    <label>Texto<textarea name="body" rows="16" data-autogrow><?= e($t['body']) ?></textarea></label>
    <p class="small muted">Variáveis: <code>{{Nome}}</code> (primeiro nome do contato), <code>{{Empresa}}</code> (1ª coluna da aba), <code>{{Assinatura}}</code>, <code>{{Hoje}}</code> e qualquer coluna da planilha, como <code>{{Cidade}}</code>. Trechos entre <code>[colchetes]</code> ficam marcados para você completar a cada envio.</p>
    <div class="grid2">
      <label>Status sugerido depois do envio<select name="set_status"><option value="">(manter)</option><?php foreach (stages() as $s): ?><option <?= $s === $t['set_status'] ? 'selected' : '' ?>><?= e($s) ?></option><?php endforeach; ?></select></label>
      <label class="check" data-email-only><input type="checkbox" name="reply_in_thread" value="1" <?= $t['reply_in_thread'] ? 'checked' : '' ?>> Responder na conversa do último e-mail (follow-ups)</label>
    </div>
    <fieldset data-email-only class="att-list"><legend>Anexos padrão</legend>
      <?php foreach (attachments_list() as $a): ?><label class="check"><input type="checkbox" name="att[]" value="<?= (int) $a['id'] ?>" <?= in_array((int) $a['id'], array_map('intval', $tAtt), true) ? 'checked' : '' ?>> <?= e($a['filename']) ?></label><?php endforeach; ?>
      <?php if (!attachments_list()): ?><span class="small muted">Cadastre os PDFs em Configurações.</span><?php endif; ?>
    </fieldset>
    <div class="row-actions"><button class="btn btn-primary" type="submit">Salvar</button></div>
  </form>
  <?php if ($t['id']): ?>
  <form method="post" data-confirm="Excluir este modelo?"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= e($t['id']) ?>"><button class="btn btn-danger" type="submit">Excluir modelo</button></form>
  <?php endif; ?>
<?php else: ?>
  <div class="toolbar"><h1>Modelos</h1>
    <div class="toolbar-actions"><a class="btn" href="<?= e(url('cases')) ?>">Casos da seção 9</a><a class="btn" href="<?= e(url('snippets')) ?>">Frases prontas</a><?php if (is_admin()): ?><a class="btn" href="<?= e(url('script')) ?>">Atualizar pelo script</a><?php endif; ?></div>
    <?php if ($admin): ?><div class="toolbar-actions"><a class="btn" href="<?= e(url('templates', ['edit' => 0, 'channel' => 'whatsapp'])) ?>">+ WhatsApp</a><a class="btn btn-primary" href="<?= e(url('templates', ['edit' => 0])) ?>">+ E-mail</a></div><?php endif; ?>
  </div>
  <?php foreach (['email' => 'E-mail', 'whatsapp' => 'WhatsApp'] as $ch => $label): ?>
    <h2 class="section"><?= $label ?></h2>
    <div class="tpl-grid">
    <?php foreach (templates($ch) as $t): ?>
      <article class="card tpl">
        <header><b><?= e(($t['code'] ? $t['code'] . '. ' : '') . $t['name']) ?></b><?php if ($admin): ?> <a class="small" href="<?= e(url('templates', ['edit' => $t['id']])) ?>">Editar</a><?php endif; ?></header>
        <?php if ($t['subject']): ?><p class="small"><span class="muted">Assunto:</span> <?= e($t['subject']) ?></p><?php endif; ?>
        <p class="tpl-body"><?= nl2br(e(mb_strimwidth($t['body'], 0, 320, '…'))) ?></p>
        <?php if ($t['set_status']): ?><p class="small muted">Status depois: <?= e($t['set_status']) ?></p><?php endif; ?>
      </article>
    <?php endforeach; ?>
    </div>
  <?php endforeach; ?>
  <h2 class="section">Convite no LinkedIn</h2>
  <div class="card stack">
    <p class="small">Nota que acompanha o convite de conexão. No card do lead, o botão <b>🤝 Convidar</b> ao lado de cada pessoa mostra a nota já preenchida, copia o texto e abre o perfil; aí é só clicar em Conectar, Adicionar nota e colar.</p>
    <p class="small muted">{{Nome}} vira o primeiro nome da pessoa; {{Gancho}}, uma frase sobre o evento que a organização realizou (ou "Encontrei o seu perfil ao pesquisar sobre…"); {{Empresa}}, o nome da organização. Limite do LinkedIn na conta gratuita: <?= LINKEDIN_NOTE_LIMIT ?> caracteres. Se passar, a nota sai sem o gancho.</p>
    <?php if ($admin): ?>
    <form method="post" class="stack">
      <?= csrf_field() ?>
      <textarea name="li_note" rows="3"><?= e((string) setting('linkedin_note', '') ?: LINKEDIN_NOTE_DEFAULT) ?></textarea>
      <div class="row-actions"><button class="btn btn-primary" name="action" value="li_note">Salvar</button></div>
    </form>
    <?php else: ?>
    <p class="tpl-body"><?= e((string) setting('linkedin_note', '') ?: LINKEDIN_NOTE_DEFAULT) ?></p>
    <?php endif; ?>
  </div>
<?php endif;
layout_end();
