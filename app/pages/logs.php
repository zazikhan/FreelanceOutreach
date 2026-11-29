<?php
if (is_post() && post('action') === 'clear') { q('DELETE FROM logs'); flash('Log cleared.'); redirect('/logs'); }
$list = rows('SELECT * FROM logs ORDER BY id DESC LIMIT 300');
ob_start(); ?>
<form method="post" data-confirm="Clear the whole log?"><?= csrf_field() ?><input type="hidden" name="action" value="clear"><button class="btn sm ghost">Clear log</button></form>
<table class="tbl"><tr><th>When</th><th>Level</th><th>Message</th><th>IP</th></tr>
<?php foreach ($list as $l): ?><tr><td><?= e(fdt($l['created_at'], 'M j, H:i:s')) ?></td><td><?= badge($l['level']) ?></td><td><?= e($l['msg']) ?></td><td><?= e($l['ip']) ?></td></tr>
<?php endforeach; if (!$list): ?><tr><td colspan="4" class="muted">Empty.</td></tr><?php endif; ?></table>
<?php layout('System log', 'logs');
