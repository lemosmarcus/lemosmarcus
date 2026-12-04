<?php
declare(strict_types=1);
require_once CRM_APP . '/views/layout.php';

// Relatório: e-mails enviados e respostas, por semana, modelo, caso e aba.
// A resposta conta para o e-mail da mesma conversa (thread) no Gmail.

$days = in_array((int) ($_GET['d'] ?? 90), [30, 90, 180, 365], true) ? (int) ($_GET['d'] ?? 90) : 90;
$since = date('Y-m-d H:i:s', time() - $days * 86400);

$st = db()->prepare("SELECT tab, row_key, detail, created_at FROM activity WHERE type = 'email' AND created_at >= ? ORDER BY id");
$st->execute([$since]);
$sent = [];
$byThread = [];
foreach ($st as $a) {
    $d = json_decode((string) $a['detail'], true) ?: [];
    if (!empty($d['draft'])) {
        continue;
    }
    $row = [
        'tab' => $a['tab'], 'key' => $a['row_key'], 'ts' => strtotime((string) $a['created_at']),
        'template' => trim((string) ($d['template'] ?? '')) ?: '(sem modelo)',
        'case' => trim(preg_replace('/\s*\(.*$/', '', (string) ($d['case'] ?? ''))) ?: '(sem caso)',
        'via' => ['auto' => 'Automático', 'sequence' => 'Sequência', 'scheduled' => 'Agendado'][$d['via'] ?? ''] ?? 'Manual',
        'replied' => false, 'bounced' => false,
    ];
    $sent[] = $row;
    if (!empty($d['thread_id'])) {
        $byThread[(string) $d['thread_id']][] = count($sent) - 1;
    }
}
$st = db()->prepare("SELECT thread_id, kind, received_at FROM gmail_seen WHERE kind IN ('reply', 'bounce') AND received_at >= ?");
$st->execute([$since]);
foreach ($st as $r) {
    // a resposta conta para o último e-mail da conversa enviado antes dela
    $idx = null;
    foreach ($byThread[(string) $r['thread_id']] ?? [] as $i) {
        if ($sent[$i]['ts'] <= strtotime((string) $r['received_at']) + 120) {
            $idx = $i;
        }
    }
    if ($idx !== null) {
        $sent[$idx][$r['kind'] === 'reply' ? 'replied' : 'bounced'] = true;
    }
}

function report_group(array $sent, callable $key): array
{
    $g = [];
    foreach ($sent as $s) {
        $k = $key($s);
        $g[$k] = $g[$k] ?? ['n' => 0, 'r' => 0, 'b' => 0];
        $g[$k]['n']++;
        $g[$k]['r'] += $s['replied'] ? 1 : 0;
        $g[$k]['b'] += $s['bounced'] ? 1 : 0;
    }
    return $g;
}
function pct(int $a, int $b): string
{
    return $b ? number_format(100 * $a / $b, 0) . '%' : '–';
}
function report_table(string $title, array $g, bool $keepOrder = false): void
{
    if (!$keepOrder) {
        uasort($g, fn($a, $b) => $b['n'] <=> $a['n']);
    }
    echo '<section class="card"><h2>' . e($title) . '</h2><div class="table-wrap"><table class="leads report"><thead><tr><th></th><th>Enviados</th><th>Respostas</th><th>Taxa</th><th>Voltaram</th></tr></thead><tbody>';
    foreach ($g as $k => $v) {
        $bar = $v['n'] ? round(100 * $v['r'] / $v['n']) : 0;
        echo '<tr><td>' . e((string) $k) . '</td><td>' . $v['n'] . '</td><td>' . $v['r'] . '</td><td><span class="rate"><span style="width:' . (int) $bar . '%"></span></span> '
            . pct($v['r'], $v['n']) . '</td><td>' . ($v['b'] ?: '') . '</td></tr>';
    }
    if (!$g) {
        echo '<tr><td colspan="5" class="muted">Nenhum envio no período.</td></tr>';
    }
    echo '</tbody></table></div></section>';
}

$total = count($sent);
$replies = count(array_filter($sent, fn($s) => $s['replied']));
$bounces = count(array_filter($sent, fn($s) => $s['bounced']));
$pendingQ = outbox_pending_count();
$lastCheck = (int) setting('replies_last_run', '0');

layout_start('Relatório', ['active' => 'report']);
?>
<div class="toolbar"><h1>Relatório</h1>
  <div class="toolbar-actions">
    <?php foreach ([30 => '30 dias', 90 => '90 dias', 180 => '6 meses', 365 => '1 ano'] as $d => $label): ?>
      <a class="btn btn-sm <?= $d === $days ? 'btn-primary' : '' ?>" href="<?= e(url('report', ['d' => $d])) ?>"><?= e($label) ?></a>
    <?php endforeach; ?>
  </div>
</div>
<div class="stats">
  <div class="card stat"><span class="muted small">E-mails enviados</span><b><?= $total ?></b></div>
  <div class="card stat"><span class="muted small">Responderam</span><b><?= $replies ?></b><span class="small muted"><?= pct($replies, $total) ?></span></div>
  <div class="card stat"><span class="muted small">Voltaram (endereço inválido)</span><b><?= $bounces ?></b></div>
  <div class="card stat"><span class="muted small">Na fila agora</span><b><?= $pendingQ ?></b></div>
</div>
<p class="small muted">Respostas detectadas pelo Gmail nas conversas abertas pelo CRM<?= $lastCheck ? ' (última verificação: ' . date('d/m H:i', $lastCheck) . ')' : '' ?>. Respostas por WhatsApp ou telefone não entram aqui.</p>
<?php
report_table('Por modelo', report_group($sent, fn($s) => $s['template']));
report_table('Por caso da seção 9', report_group($sent, fn($s) => $s['case']));
report_table('Por forma de envio', report_group($sent, fn($s) => $s['via']));
report_table('Por aba', report_group($sent, fn($s) => $s['tab']));
$weeks = report_group($sent, fn($s) => date('Y-m-d', strtotime('monday this week', $s['ts'])));
krsort($weeks);
$weeksLabeled = [];
foreach ($weeks as $k => $v) {
    $weeksLabeled['Semana de ' . date('d/m/Y', strtotime($k))] = $v;
}
report_table('Por semana', $weeksLabeled, true);
layout_end();
