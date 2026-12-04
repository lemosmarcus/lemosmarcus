<?php
declare(strict_types=1);
require_once CRM_APP . '/views/layout.php';

require_admin();

if (is_post()) {
    csrf_check();
    $act = $_POST['action'] ?? '';
    switch ($act) {
        case 'google':
            set_setting('google_client_id', trim((string) ($_POST['client_id'] ?? '')));
            if (trim((string) ($_POST['client_secret'] ?? '')) !== '') {
                set_secret_setting('google_client_secret', trim((string) $_POST['client_secret']));
            }
            set_setting('spreadsheet_id', trim((string) ($_POST['spreadsheet_id'] ?? '')));
            set_setting('last_sync', '0');
            flash('success', 'Dados do Google salvos.');
            break;
        case 'connect':
            if (!google_configured()) {
                flash('error', 'Preencha o Client ID e o Client Secret primeiro.');
                break;
            }
            redirect(google_auth_url());
            // no break
        case 'finish_oauth':
            $pasted = trim((string) ($_POST['callback_url'] ?? ''));
            $q = [];
            parse_str((string) (parse_url($pasted, PHP_URL_QUERY) ?? ''), $q);
            $state = (string) ($q['state'] ?? '');
            if (!empty($q['error'])) {
                flash('error', 'Autorização cancelada no Google: ' . (string) $q['error']);
                break;
            }
            if ($state === '' || empty($q['code'])) {
                flash('error', 'Não encontrei o código no endereço colado. Copie o endereço inteiro da aba que abriu (começa com http://localhost).');
                break;
            }
            if (!hash_equals((string) ($_SESSION['oauth_state'] ?? ''), $state)) {
                flash('error', 'Esse endereço não corresponde à última tentativa de conexão. Clique em Conectar de novo e cole o endereço novo.');
                break;
            }
            unset($_SESSION['oauth_state']);
            google_exchange_code((string) $q['code']);
            set_setting('last_sync', '0');
            flash('success', 'Conta Google conectada' . (setting('google_account_email') ? ': ' . setting('google_account_email') : '') . '.');
            break;
        case 'disconnect':
            set_secret_setting('google_refresh_token', null);
            set_secret_setting('google_access_token', null);
            set_setting('google_account_email', '');
            flash('success', 'Conta Google desconectada.');
            break;
        case 'ai':
            $key = trim((string) ($_POST['gemini_key'] ?? ''));
            if ($key !== '') {
                set_secret_setting('gemini_api_key', $key);
            }
            set_setting('ai_autofill', !empty($_POST['ai_autofill']) ? '1' : '0');
            $prompt = str_replace("\r\n", "\n", (string) ($_POST['ai_prompt'] ?? ''));
            $seed = is_file(CRM_ROOT . '/seed/ia_prompt.txt') ? (string) file_get_contents(CRM_ROOT . '/seed/ia_prompt.txt') : '';
            set_setting('ai_prompt', trim($prompt) === trim($seed) ? '' : $prompt);
            if ((string) secret_setting('gemini_api_key') !== '') {
                try {
                    $model = gemini_setup();
                    flash('success', 'IA salva e testada. Modelo em uso: ' . preg_replace('#^models/#', '', $model) . '.');
                } catch (AiError $e) {
                    flash('error', 'Chave salva, mas o teste falhou: ' . $e->getMessage());
                }
            } else {
                flash('success', 'Ajustes da IA salvos.');
            }
            break;
        case 'ai_probe':
            try {
                $_SESSION['ai_probe'] = gemini_probe_models();
                $okN = count(array_filter($_SESSION['ai_probe'], fn($r) => $r[1]));
                flash($okN ? 'success' : 'error', $okN ? "$okN modelo(s) responderam. O CRM passa a usar primeiro o mais rápido." : 'Nenhum modelo respondeu agora. Veja o detalhe abaixo.');
            } catch (AiError $e) {
                flash('error', 'Teste falhou: ' . $e->getMessage());
            }
            redirect(url('settings') . '#ia');
            // no break
        case 'ai_remove':
            set_secret_setting('gemini_api_key', null);
            set_setting('gemini_model', '');
            set_setting('gemini_models', '');
            flash('success', 'Chave do Gemini removida.');
            break;
        case 'outbox':
            set_setting('outbox_daily_limit', (string) max(1, min(500, (int) ($_POST['daily_limit'] ?? 80))));
            set_setting('outbox_interval', (string) max(30, min(1800, (int) ($_POST['interval'] ?? 120))));
            set_setting('outbox_business_hours', !empty($_POST['business']) ? '1' : '0');
            set_setting('outbox_skip_days', (string) max(0, min(90, (int) ($_POST['skip_days'] ?? 7))));
            set_setting('outbox_block_status', trim((string) ($_POST['block_status'] ?? '')));
            set_setting('outbox_optout', trim(str_replace(["\r", "\n"], ' ', (string) ($_POST['optout'] ?? ''))));
            flash('success', 'Regras de envio salvas.');
            break;
        case 'replies':
            $rs = trim((string) ($_POST['reply_status'] ?? ''));
            set_setting('reply_status', in_array($rs, stages(), true) ? $rs : '');
            set_setting('backup_weekly', !empty($_POST['backup_weekly']) ? '1' : '0');
            $bt = trim((string) ($_POST['backup_to'] ?? ''));
            set_setting('backup_to', filter_var($bt, FILTER_VALIDATE_EMAIL) ? $bt : '');
            flash('success', 'Configurações salvas.');
            break;
        case 'replies_run':
            $r = check_replies();
            flash('success', 'Verificado: ' . $r['replies'] . ' resposta(s) nova(s) e ' . $r['bounces'] . ' e-mail(s) que voltaram.');
            break;
        case 'backup_send':
            try {
                flash('success', 'Backup enviado para ' . backup_send() . '.');
            } catch (Throwable $e) {
                flash('error', 'Não foi possível enviar o backup: ' . $e->getMessage());
            }
            break;
        case 'backup_download':
            $file = backup_make();
            header('Content-Type: application/gzip');
            header('Content-Disposition: attachment; filename="' . backup_filename() . '"');
            header('Content-Length: ' . filesize($file));
            readfile($file);
            @unlink($file);
            exit;
        case 'reminders_run':
            $n = send_due_reminders();
            flash('success', $n ? "Lembretes enviados: $n." : 'Nenhum lembrete vencido para enviar.');
            break;
        case 'sync':
            sync_sheet(true);
            flash('success', 'Planilha sincronizada: ' . count(crm_tabs()) . ' abas.');
            break;
        case 'email':
            set_setting('sender_name', trim((string) ($_POST['sender_name'] ?? '')));
            set_setting('signature', str_replace("\r\n", "\n", (string) ($_POST['signature'] ?? '')));
            $words = array_values(array_filter(array_map('trim', explode("\n", (string) ($_POST['banned'] ?? '')))));
            set_setting('banned_words', json_encode($words, JSON_UNESCAPED_UNICODE));
            set_setting('word_min', (string) max(0, (int) ($_POST['word_min'] ?? 120)));
            set_setting('word_max', (string) max(0, (int) ($_POST['word_max'] ?? 250)));
            flash('success', 'Configurações de e-mail salvas.');
            break;
        case 'pipeline':
            $stages = array_values(array_unique(array_filter(array_map('trim', explode("\n", (string) ($_POST['stages'] ?? ''))))));
            if ($stages) {
                set_setting('stages', json_encode($stages, JSON_UNESCAPED_UNICODE));
            }
            $all = (array) ($_POST['all_tabs'] ?? []);
            $show = (array) ($_POST['show_tabs'] ?? []);
            set_setting('hidden_tabs', json_encode(array_values(array_diff($all, $show)), JSON_UNESCAPED_UNICODE));
            flash('success', 'Funil salvo.');
            break;
        case 'security':
            set_setting('require_2fa', !empty($_POST['require_2fa']) ? '1' : '0');
            set_setting('trust_days', (string) min(90, max(1, (int) ($_POST['trust_days'] ?? 30))));
            flash('success', 'Segurança atualizada.');
            break;
        case 'upload':
            $f = $_FILES['file'] ?? null;
            if (!$f || $f['error'] !== UPLOAD_ERR_OK) {
                flash('error', 'Falha no envio do arquivo.');
                break;
            }
            if ($f['size'] > 15 * 1048576) {
                flash('error', 'Arquivo maior que 15 MB.');
                break;
            }
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']) ?: 'application/octet-stream';
            $allowed = ['application/pdf', 'image/png', 'image/jpeg', 'application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'];
            if (!in_array($mime, $allowed, true)) {
                flash('error', 'Tipo de arquivo não permitido (use PDF, imagem, PPTX ou DOCX).');
                break;
            }
            $stored = bin2hex(random_bytes(16)) . '.bin';
            move_uploaded_file($f['tmp_name'], attachments_dir() . '/' . $stored);
            $name = preg_replace('/[\x00-\x1f"\\\\\/]/', '', basename((string) $f['name']));
            db()->prepare('INSERT INTO attachments (filename, stored, mime, size, created_at) VALUES (?, ?, ?, ?, ?)')
                ->execute([$name, $stored, $mime, (int) $f['size'], date('Y-m-d H:i:s')]);
            flash('success', 'Anexo cadastrado: ' . $name);
            break;
        case 'delete_att':
            if ($a = attachment((int) ($_POST['id'] ?? 0))) {
                @unlink(attachments_dir() . '/' . basename($a['stored']));
                db()->prepare('DELETE FROM attachments WHERE id = ?')->execute([$a['id']]);
                flash('success', 'Anexo removido.');
            }
            break;
    }
    redirect(url('settings'));
}

$allTabs = db()->query('SELECT tab FROM sheet_headers ORDER BY position')->fetchAll(PDO::FETCH_COLUMN);
$hidden = setting_json('hidden_tabs', []);

layout_start('Configurações', ['active' => 'settings']);
?>
<h1>Configurações</h1>

<section class="card">
  <h2>1. Google (planilha e Gmail)</h2>
  <?php if (google_mock()): ?><div class="flash flash-info">Modo de demonstração: usando dados de exemplo, sem Google.</div><?php endif; ?>
  <p class="small muted">Crie um cliente OAuth do tipo “Aplicativo da Web” no Google Cloud e cadastre exatamente este endereço como URI de redirecionamento autorizado:</p>
  <p><code class="secret"><?= e(google_redirect_uri()) ?></code></p>
  <form method="post" class="stack">
    <?= csrf_field() ?><input type="hidden" name="action" value="google">
    <label>Client ID<input name="client_id" value="<?= e(setting('google_client_id', '')) ?>" autocomplete="off"></label>
    <label>Client Secret <?= secret_setting('google_client_secret') ? '<span class="muted small">(salvo; deixe em branco para manter)</span>' : '' ?><input name="client_secret" type="password" autocomplete="off"></label>
    <label>Planilha do Radar (link ou ID)<input name="spreadsheet_id" value="<?= e(setting('spreadsheet_id', '')) ?>" placeholder="https://docs.google.com/spreadsheets/d/…"></label>
    <button class="btn" type="submit">Salvar</button>
  </form>
  <div class="row-actions connect-row">
    <?php if (google_connected()): ?>
      <span class="ok-dot">Conectado<?= setting('google_account_email') ? ' como <b>' . e(setting('google_account_email')) . '</b>' : '' ?></span>
      <form method="post" class="inline"><?= csrf_field() ?><button class="btn" name="action" value="sync">↻ Sincronizar agora</button></form>
      <form method="post" class="inline" target="_blank"><?= csrf_field() ?><button class="btn" name="action" value="connect">Reconectar</button></form>
      <form method="post" class="inline" data-confirm="Desconectar a conta Google?"><?= csrf_field() ?><button class="btn btn-danger" name="action" value="disconnect">Desconectar</button></form>
    <?php else: ?>
      <form method="post" class="inline" target="_blank"><?= csrf_field() ?><button class="btn btn-primary" name="action" value="connect">Conectar conta Google</button></form>
      <span class="small muted">Entre com a conta que envia os e-mails e que pode editar a planilha.</span>
    <?php endif; ?>
  </div>
  <?php if (google_configured() && (!google_connected() || !empty($_SESSION['oauth_state']))): ?>
  <form method="post" class="stack oauth-finish">
    <?= csrf_field() ?><input type="hidden" name="action" value="finish_oauth">
    <p class="small"><b>Concluir a conexão:</b> depois de autorizar, o Google abre uma aba com o endereço <code>http://localhost/?state=…</code> e a mensagem “não é possível acessar esse site”. Isso é esperado. Copie o endereço inteiro dessa aba, cole aqui e clique em Concluir.</p>
    <label>Endereço da aba do Google<input name="callback_url" autocomplete="off" placeholder="http://localhost/?state=…&amp;code=…" required></label>
    <button class="btn btn-primary" type="submit">Concluir conexão</button>
  </form>
  <?php endif; ?>
</section>

<section class="card">
  <h2>2. Funil (colunas do Kanban)</h2>
  <form method="post" class="grid2">
    <?= csrf_field() ?><input type="hidden" name="action" value="pipeline">
    <label>Etapas, uma por linha, na ordem<textarea name="stages" rows="9"><?= e(implode("\n", stages())) ?></textarea>
      <span class="small muted">Status que existirem na planilha e não estiverem aqui aparecem no fim, para nada sumir.</span></label>
    <fieldset class="att-list"><legend>Abas exibidas</legend>
      <?php foreach ($allTabs as $t): ?>
        <input type="hidden" name="all_tabs[]" value="<?= e($t) ?>">
        <label class="check"><input type="checkbox" name="show_tabs[]" value="<?= e($t) ?>" <?= in_array($t, $hidden, true) ? '' : 'checked' ?>> <?= e($t) ?></label>
      <?php endforeach; ?>
      <?php if (!$allTabs): ?><span class="small muted">Sincronize a planilha para listar as abas.</span><?php endif; ?>
    </fieldset>
    <div><button class="btn" type="submit">Salvar funil</button></div>
  </form>
</section>

<section class="card">
  <h2>3. E-mail e tom de voz</h2>
  <form method="post" class="grid2">
    <?= csrf_field() ?><input type="hidden" name="action" value="email">
    <label>Nome do remetente<input name="sender_name" value="<?= e(setting('sender_name', '')) ?>"></label>
    <label>Assinatura (variável {{Assinatura}})<textarea name="signature" rows="5"><?= e(setting('signature', '')) ?></textarea></label>
    <label>Expressões a evitar (alerta antes de enviar), uma por linha<textarea name="banned" rows="8"><?= e(implode("\n", setting_json('banned_words', []))) ?></textarea></label>
    <div class="stack">
      <label>Mínimo de palavras<input type="number" name="word_min" value="<?= e(setting('word_min', '120')) ?>"></label>
      <label>Máximo de palavras<input type="number" name="word_max" value="<?= e(setting('word_max', '250')) ?>"></label>
      <button class="btn" type="submit">Salvar</button>
    </div>
  </form>
</section>

<section class="card">
  <h2>4. Anexos (PDFs das palestras)</h2>
  <ul class="att-admin">
    <?php foreach (attachments_list() as $a): ?>
      <li><a href="<?= e(url('attachment', ['id' => $a['id']])) ?>"><?= e($a['filename']) ?></a> <span class="muted small"><?= number_format($a['size'] / 1048576, 1, ',', '.') ?> MB</span>
        <form method="post" class="inline" data-confirm="Remover anexo?"><?= csrf_field() ?><input type="hidden" name="action" value="delete_att"><input type="hidden" name="id" value="<?= (int) $a['id'] ?>"><button class="btn btn-sm">Remover</button></form></li>
    <?php endforeach; ?>
  </ul>
  <form method="post" enctype="multipart/form-data" class="row-actions">
    <?= csrf_field() ?><input type="hidden" name="action" value="upload">
    <input type="file" name="file" required accept=".pdf,.png,.jpg,.jpeg,.pptx,.docx">
    <button class="btn" type="submit">Enviar anexo</button>
  </form>
</section>

<section class="card">
  <h2>5. Segurança</h2>
  <form method="post" class="grid2">
    <?= csrf_field() ?><input type="hidden" name="action" value="security">
    <label class="check"><input type="checkbox" name="require_2fa" value="1" <?= setting('require_2fa', '1') === '1' ? 'checked' : '' ?>> Exigir código por e-mail ao entrar em um dispositivo novo (verificação em duas etapas)</label>
    <label>Dias sem pedir o código no mesmo dispositivo<input type="number" name="trust_days" min="1" max="90" value="<?= e(setting('trust_days', '30')) ?>"></label>
    <div><button class="btn" type="submit">Salvar</button></div>
  </form>
</section>
<section class="card" id="ia">
  <h2>6. IA para preencher os [colchetes] (Gemini, gratuito)</h2>
  <p class="small">Ao abrir um e-mail, o CRM manda para o Gemini o modelo escolhido, o prompt do seu script de tom de voz e os dados do lead na planilha, e recebe o texto com os colchetes preenchidos (caso da seção 9 pelo perfil, frases sobre a empresa ou o evento). Você revisa e envia. O que não estiver na planilha, como valor ou nome de quem indicou, continua entre colchetes para você completar.</p>
  <p class="small">Chave gratuita: entre em <b>aistudio.google.com/apikey</b> com uma conta Google, clique em <b>Criar chave de API</b> e cole aqui. Na camada gratuita, o Google pode usar o conteúdo enviado para melhorar os produtos dele.</p>
  <form method="post" class="stack">
    <?= csrf_field() ?><input type="hidden" name="action" value="ai">
    <label>Chave da API do Gemini <?= secret_setting('gemini_api_key') ? '<span class="muted small">(salva' . (setting('gemini_model') ? '; modelo ' . e(preg_replace('#^models/#', '', (string) setting('gemini_model'))) : '') . '; deixe em branco para manter)</span>' : '' ?>
      <input name="gemini_key" type="password" autocomplete="off" placeholder="AIza…"></label>
    <label class="check"><input type="checkbox" name="ai_autofill" value="1" <?= ai_autofill() ? 'checked' : '' ?>> Preencher automaticamente ao abrir um e-mail</label>
    <details><summary class="small">Prompt do script (seção 6), enviado em toda geração</summary>
      <textarea name="ai_prompt" rows="16" data-autogrow><?= e(ai_prompt()) ?></textarea>
    </details>
    <div class="row-actions"><button class="btn" type="submit">Salvar e testar</button></div>
  </form>
  <?php if (secret_setting('gemini_api_key')): ?>
  <?php $probe = $_SESSION['ai_probe'] ?? null; unset($_SESSION['ai_probe']); if ($probe): ?>
  <table class="probe"><thead><tr><th>Modelo</th><th>Resultado</th><th>Tempo</th></tr></thead><tbody>
    <?php foreach ($probe as [$m, $ok, $sec, $msg]): ?><tr class="<?= $ok ? 'ok' : 'bad' ?>"><td><?= e($m) ?></td><td><?= $ok ? '✔ ' : '✖ ' ?><?= e($msg) ?></td><td><?= $sec ? e(number_format((float) $sec, 1, ',', '')) . ' s' : '' ?></td></tr><?php endforeach; ?>
  </tbody></table>
  <?php endif; ?>
  <form method="post" class="inline"><?= csrf_field() ?><button class="btn btn-sm" name="action" value="ai_probe">Testar modelos</button></form>
  <span class="small muted">Testa cada modelo gratuito com a sua chave (leva até 1 a 2 minutos) e passa a usar primeiro o que responder mais rápido.</span>
  <form method="post" class="inline" data-confirm="Remover a chave do Gemini?"><?= csrf_field() ?><button class="btn btn-danger btn-sm" name="action" value="ai_remove">Remover chave</button></form>
  <?php endif; ?>
</section>

<section class="card">
  <h2>7. Lembretes de follow-up</h2>
  <p class="small">Os avisos saem por e-mail, pelo Gmail conectado, para o e-mail de quem vai fazer o follow-up. Para saírem no horário certo, crie uma tarefa no <b>cPanel &gt; Cron Jobs</b> (gratuito), com a frequência “a cada 5 minutos” (<code>*/5 * * * *</code>) e este comando. Ele também envia os e-mails agendados:</p>
  <p><code class="secret">/usr/local/bin/php -q <?= e(CRM_ROOT) ?>/cron.php &gt;/dev/null 2&gt;&amp;1</code></p>
  <?php $cronAt = (int) setting('reminders_cron_at', '0'); ?>
  <p class="small <?= $cronAt && time() - $cronAt < 3600 ? '' : 'muted' ?>">
    <?php if ($cronAt): ?>Último disparo pelo Cron Job: <?= e(date('d/m/Y H:i', $cronAt)) ?><?= time() - $cronAt < 3600 ? ' ✔ funcionando' : ' (parado há mais de 1 hora; confira o Cron Job)' ?>.
    <?php else: ?>O Cron Job ainda não rodou. Enquanto isso, os avisos saem quando alguém abre o CRM.<?php endif; ?>
  </p>
  <form method="post" class="inline"><?= csrf_field() ?><button class="btn" name="action" value="reminders_run">Enviar agora os lembretes vencidos</button></form>
</section>

<section class="card" id="respostas">
  <h2>9. Respostas e backup</h2>
  <p class="small">O CRM confere no Gmail (só remetente e assunto, sem ler o conteúdo) as conversas dos e-mails que ele enviou. Quando alguém responde, registra no histórico e na planilha, muda o status e cancela os envios da fila e as sequências daquele lead. E-mails que voltam (endereço inválido) também são marcados.</p>
  <form method="post" class="stack">
    <?= csrf_field() ?><input type="hidden" name="action" value="replies">
    <div class="grid2">
      <label>Status de quem respondeu
        <select name="reply_status"><option value="">(não mudar o status)</option>
          <?php $rsNow = (string) setting('reply_status', 'Em conversa'); foreach (stages() as $s): ?><option <?= $s === $rsNow ? 'selected' : '' ?>><?= e($s) ?></option><?php endforeach; ?>
        </select></label>
      <label>Enviar o backup para (vazio = <?= e(sender_email() ?: 'conta do CRM') ?>)<input type="email" name="backup_to" value="<?= e((string) setting('backup_to', '')) ?>"></label>
    </div>
    <label class="check"><input type="checkbox" name="backup_weekly" value="1" <?= setting('backup_weekly', '1') === '1' ? 'checked' : '' ?>> Enviar backup do CRM por e-mail toda semana</label>
    <?php $bl = (int) setting('backup_last', '0'); ?>
    <p class="small muted">O backup traz usuários, histórico, casos, frases, fila e configurações (os leads já ficam na planilha do Google). <?= $bl ? 'Último backup enviado em ' . date('d/m/Y H:i', $bl) . '.' : 'Nenhum backup enviado ainda.' ?> Guarde os e-mails de backup: eles contêm dados de acesso ao CRM.</p>
    <div class="row-actions"><button class="btn btn-primary" type="submit">Salvar</button></div>
  </form>
  <div class="row-actions">
    <form method="post" class="inline"><?= csrf_field() ?><button class="btn" name="action" value="replies_run">Verificar respostas agora</button></form>
    <form method="post" class="inline"><?= csrf_field() ?><button class="btn" name="action" value="backup_send">Enviar backup agora</button></form>
    <form method="post" class="inline" data-no-enc><?= csrf_field() ?><button class="btn" name="action" value="backup_download">Baixar backup</button></form>
  </div>
</section>

<section class="card" id="envios">
  <h2>8. Envios agendados e automáticos</h2>
  <p class="small">Valem para a fila (e-mails agendados e disparos automáticos). O envio na hora, um a um, não passa por aqui. O mesmo Cron Job acima envia a fila; sem ele, a fila só anda com o CRM aberto.</p>
  <?php $ob = outbox_cfg(); ?>
  <form method="post" class="stack">
    <?= csrf_field() ?><input type="hidden" name="action" value="outbox">
    <div class="grid2">
      <label>Limite de e-mails por dia<input type="number" name="daily_limit" min="1" max="500" value="<?= (int) $ob['daily_limit'] ?>"></label>
      <label>Intervalo entre envios da fila (segundos)<input type="number" name="interval" min="30" max="1800" value="<?= (int) $ob['interval'] ?>"></label>
      <label>Não repetir para quem recebeu e-mail nos últimos (dias)<input type="number" name="skip_days" min="0" max="90" value="<?= (int) $ob['skip_days'] ?>"></label>
      <label>Status que nunca recebem automático (separe por vírgula)<input name="block_status" value="<?= e((string) setting('outbox_block_status', 'Não contatar, Descartado, Sem interesse, Perdido')) ?>"></label>
    </div>
    <label class="check"><input type="checkbox" name="business" value="1" <?= $ob['business'] ? 'checked' : '' ?>> Automáticos só em horário comercial (seg a sex, 8h às 18h)</label>
    <label>Frase de descadastro no fim dos automáticos (deixe em branco para não incluir)<input name="optout" value="<?= e($ob['optout']) ?>"></label>
    <p class="small muted">O Google Workspace permite até 2.000 e-mails por dia, mas para e-mails de prospecção o recomendado é começar baixo (50 a 100 por dia) e ir subindo aos poucos. Volume alto de uma vez, para endereços que nunca falaram com você, é o que mais leva a cair no spam ou a bloqueio da conta. Se o Google acusar limite, a fila pausa sozinha por 1 hora.</p>
    <div class="row-actions"><button class="btn btn-primary" type="submit">Salvar</button></div>
  </form>
</section>
<?php
layout_end();
