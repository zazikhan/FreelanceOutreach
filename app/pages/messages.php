<?php
$where = ['1=1']; $p = [];
if (!empty($_GET['status'])) { $where[] = 'm.status=?'; $p[] = $_GET['status']; }
if (!empty($_GET['campaign'])) { $where[] = 'm.campaign_id=?'; $p[] = (int)$_GET['campaign']; }
if (!empty($_GET['q'])) { $where[] = 'm.email LIKE ?'; $p[] = '%' . trim($_GET['q']) . '%'; }
$W = implode(' AND ', $where);
$page = (int)($_GET['page'] ?? 1);
$total = (int)val("SELECT COUNT(*) FROM messages m WHERE $W", $p);
list($off, $pages) = paginate($total, 50, $page);
$list = rows("SELECT m.*, c.name AS cname FROM messages m LEFT JOIN campaigns c ON c.id=m.campaign_id WHERE $W ORDER BY m.id DESC LIMIT 50 OFFSET $off", $p);
$camps = [];
foreach (rows('SELECT id, name FROM campaigns ORDER BY id DESC') as $c) $camps[$c['id']] = $c['name'];
ob_start(); ?>
<form method="get" class="inline">
    <input name="q" value="<?= e($_GET['q'] ?? '') ?>" placeholder="Search email">
    <select name="status"><option value="">All statuses</option><?= opts(array_combine(['sent', 'delivered', 'bounced', 'soft_bounce', 'complained', 'failed', 'queued'], ['sent', 'delivered', 'bounced', 'soft_bounce', 'complained', 'failed', 'queued']), $_GET['status'] ?? '') ?></select>
    <select name="campaign"><option value="">All campaigns</option><?= opts($camps, $_GET['campaign'] ?? '') ?></select>
    <button class="btn ghost">Filter</button></form>
<table class="tbl"><tr><th>When</th><th>To</th><th>Campaign</th><th>Step</th><th>Subject</th><th>Status</th><th>Clicks</th></tr>
<?php foreach ($list as $m): ?><tr>
    <td><?= e(fdt($m['sent_at'])) ?></td><td><?= e($m['email']) ?></td><td><?= e($m['cname'] ?: 'One-off') ?></td><td><?= $m['step_pos'] ?: '—' ?></td>
    <td><?= e($m['subject']) ?></td><td><?= badge($m['status']) ?><?php if ($m['error']): ?> <span class="muted small" title="<?= e($m['error']) ?>">ⓘ</span><?php endif; ?></td><td><?= $m['clicks'] ?: '' ?></td></tr>
<?php endforeach; if (!$list): ?><tr><td colspan="7" class="muted">No messages.</td></tr><?php endif; ?></table>
<?= pager($page, $pages) ?>
<?php layout('Sent log', 'messages');
