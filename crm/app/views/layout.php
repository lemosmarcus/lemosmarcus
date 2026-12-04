<?php
declare(strict_types=1);

function layout_start(string $title, array $opts = []): void
{
    $u = current_user();
    $bare = $opts['bare'] ?? false;
    $active = $opts['active'] ?? '';
    $tab = $opts['tab'] ?? null;
    ?><!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow">
<meta name="theme-color" content="#0e2240">
<title><?= e($title) ?> · CRM Marcus Lemos</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Montserrat:wght@600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="<?= e(asset('app.css')) ?>">
<link rel="icon" href="data:image/svg+xml,<?= rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32"><rect width="32" height="32" rx="7" fill="#0e2240"/><text x="16" y="22" font-family="Arial" font-weight="700" font-size="15" fill="#fff" text-anchor="middle">ML</text></svg>') ?>">
</head>
<body class="<?= $bare ? 'bare' : '' ?>" data-csrf="<?= e(csrf_token()) ?>" data-api="<?= e(url('api')) ?>">
<?php if (!$bare && $u): ?>
<header class="topbar">
  <a class="brand" href="<?= e(url('board')) ?>"><span class="logo">ML</span><span class="brand-text">CRM <b>Marcus Lemos</b></span></a>
  <?php $tabs = crm_tabs(); if ($tabs): ?>
  <form class="tab-select" method="get" action="<?= e(url()) ?>index.php">
    <input type="hidden" name="p" value="<?= e(in_array($active, ['board', 'list'], true) ? $active : 'board') ?>">
    <label class="sr-only" for="tabsel">Aba da planilha</label>
    <select id="tabsel" name="tab" data-autosubmit>
      <?php foreach ($tabs as $t): ?>
        <option value="<?= e($t) ?>" <?= $t === $tab ? 'selected' : '' ?>><?= e($t) ?></option>
      <?php endforeach; ?>
    </select>
  </form>
  <?php endif; ?>
  <button class="menu-btn" type="button" aria-label="Menu" aria-expanded="false" data-menu-toggle>
    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 6h16M4 12h16M4 18h16"/></svg>
  </button>
  <nav class="mainnav" data-menu>
    <a class="<?= $active === 'board' ? 'on' : '' ?>" href="<?= e(url('board', $tab ? ['tab' => $tab] : [])) ?>">Kanban</a>
    <a class="<?= $active === 'list' ? 'on' : '' ?>" href="<?= e(url('list', $tab ? ['tab' => $tab] : [])) ?>">Lista</a>
    <?php $dueN = reminders_due_count((int) $u['id']); ?>
    <a class="<?= $active === 'followups' ? 'on' : '' ?>" href="<?= e(url('followups')) ?>">Follow-ups<?= $dueN ? ' <span class="badge" title="Follow-ups para hoje ou atrasados">' . $dueN . '</span>' : '' ?></a>
    <?php $obN = outbox_pending_count($u['role'] === 'admin' ? null : (int) $u['id']); ?>
    <a class="<?= $active === 'outbox' ? 'on' : '' ?>" href="<?= e(url('outbox')) ?>">Envios<?= $obN ? ' <span class="badge badge-soft" title="E-mails na fila">' . $obN . '</span>' : '' ?></a>
    <a class="<?= $active === 'templates' ? 'on' : '' ?>" href="<?= e(url('templates')) ?>">Modelos</a>
    <a class="<?= $active === 'report' ? 'on' : '' ?>" href="<?= e(url('report')) ?>">Relatório</a>
    <?php if ($u['role'] === 'admin'): ?>
      <a class="<?= $active === 'users' ? 'on' : '' ?>" href="<?= e(url('users')) ?>">Usuários</a>
      <a class="<?= $active === 'settings' ? 'on' : '' ?>" href="<?= e(url('settings')) ?>">Configurações</a>
    <?php endif; ?>
    <a class="<?= $active === 'account' ? 'on' : '' ?>" href="<?= e(url('account')) ?>">Minha conta</a>
    <form method="post" action="<?= e(url('logout')) ?>" class="inline"><?= csrf_field() ?><button class="linklike" type="submit">Sair</button></form>
  </nav>
</header>
<?php endif; ?>
<main class="<?= e($opts['main_class'] ?? 'container') ?>">
<?php foreach (take_flashes() as [$type, $msg]): ?>
  <div class="flash flash-<?= e($type) ?>" role="status"><?= e($msg) ?></div>
<?php endforeach; ?>
<?php
}

function layout_end(array $scripts = []): void
{
    ?>
</main>
<div class="toast" id="toast" role="status" aria-live="polite"></div>
<?php foreach ($scripts as $s): ?>
<script src="<?= e($s) ?>"></script>
<?php endforeach; ?>
<script src="<?= e(asset('app.js')) ?>"></script>
</body>
</html>
<?php
}

/** Garante que a aba pedida existe; senão usa a primeira. */
function current_tab(): ?string
{
    $tabs = crm_tabs();
    $t = (string) ($_GET['tab'] ?? ($_SESSION['tab'] ?? ''));
    if (!in_array($t, $tabs, true)) {
        $t = $tabs[0] ?? null;
    }
    if ($t) {
        $_SESSION['tab'] = $t;
    }
    return $t;
}

function google_status_banner(): void
{
    if (google_connected() && (google_mock() || spreadsheet_id() !== '')) {
        return;
    }
    echo '<div class="card empty"><h1>Falta conectar a planilha</h1>';
    if (is_admin()) {
        echo '<p>Conecte a conta Google e informe a planilha do Radar em Configurações.</p><p><a class="btn" href="' . e(url('settings')) . '">Abrir configurações</a></p>';
    } else {
        echo '<p>O administrador ainda não conectou a planilha do Radar.</p>';
    }
    echo '</div>';
}

function status_class(string $status): string
{
    $n = norm($status);
    return match (true) {
        str_contains($n, 'fechad') => 's-won',
        str_contains($n, 'sem interesse'), str_contains($n, 'perdid'), str_contains($n, 'descart') => 's-lost',
        str_contains($n, 'proposta') => 's-proposal',
        str_contains($n, 'conversa') => 's-talk',
        str_contains($n, 'follow') => 's-follow',
        str_contains($n, 'enviad') => 's-sent',
        default => 's-new',
    };
}
