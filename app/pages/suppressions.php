<?php
if (($parts[1] ?? '') === 'export') {
    header('Content-Type: text/csv'); header('Content-Disposition: attachment; filename="suppressions.csv"');
    $o = fopen('php://output', 'w'); fputcsv($o, ['value', 'type', 'reason', 'created_at']);
    foreach (rows('SELECT value, type, reason, created_at FROM suppressions ORDER BY id') as $r) fputcsv($o, array_map('csv_safe', $r));
    exit;
}
if (is_post()) {
    if (post('action') === 'add') {
        $n = 0;
        foreach (preg_split('/[\s,;]+/', (string)$_POST['values'], -1, PREG_SPLIT_NO_EMPTY) as $v) {
            $v = strtolower(trim($v));
            if (strpos($v, '@') === 0) $v = substr($v, 1);
            if (strpos($v, '@') === false && strpos($v, '.') !== false) { add_suppression($v, 'domain', 'manual'); $n++; }
            elseif (valid_email($v)) { block_email($v, 'unsubscribed', 'manual'); $n++; }
        }
        flash("Added $n entries. Matching contacts were stopped in all campaigns.");
    } elseif (post('action') === 'remove') {
        $s = row('SELECT * FROM suppressions WHERE id=?', [(int)post('id')]);
        if ($s) {
            q('DELETE FROM suppressions WHERE id=?', [$s['id']]);
            if ($s['type'] === 'email') q("UPDATE contacts SET status='active' WHERE email=? AND status IN ('unsubscribed','bounced','complained')", [$s['value']]);
            flash('Removed from suppression list. Only do this if the person asked to receive email again.', 'warn');
        }
    }
    redirect('/suppressions');
}
$search = trim($_GET['q'] ?? '');
$page = (int)($_GET['page'] ?? 1);
$where = $search !== '' ? 'WHERE value LIKE ?' : '';
$p = $search !== '' ? ['%' . $search . '%'] : [];
$total = (int)val("SELECT COUNT(*) FROM suppressions $where", $p);
list($off, $pages) = paginate($total, 50, $page);
$list = rows("SELECT * FROM suppressions $where ORDER BY id DESC LIMIT 50 OFFSET $off", $p);
ob_start(); ?>
<p class="muted">Everyone here unsubscribed, bounced, complained or was marked “do not contact”. The app will never email them again; every send is checked against this list.</p>
<form method="post" class="panel"><?= csrf_field() ?><input type="hidden" name="action" value="add">
    <label>Block emails or whole domains yourself (one per line, e.g. <code>bob@acme.com</code> or <code>competitor.com</code>)
    <textarea name="values" rows="3"></textarea></label><button class="btn">Add to Unsubscribes</button></form>
<form class="inline" method="get"><input name="q" value="<?= e($search) ?>" placeholder="Search"><button class="btn ghost">Search</button>
    <a class="btn ghost" href="<?= e(url('/suppressions/export')) ?>">Export CSV</a></form>
<table class="tbl stack"><tr><th>Value</th><th>Type</th><th>Reason</th><th>Added</th><th></th></tr>
<?php foreach ($list as $s): ?><tr><td data-label=""><?= e($s['value']) ?></td><td data-label="Type"><?= e($s['type']) ?></td><td data-label="Reason"><?= badge($s['reason']) ?></td><td data-label="Added"><?= e(fdt($s['created_at'])) ?></td>
    <td data-label=""><form method="post" data-confirm="Remove from suppression list?"><?= csrf_field() ?><input type="hidden" name="action" value="remove"><input type="hidden" name="id" value="<?= $s['id'] ?>"><button class="btn sm ghost">Remove</button></form></td></tr>
<?php endforeach; if (!$list): ?><tr><td colspan="5" class="muted">Nobody has unsubscribed yet.</td></tr><?php endif; ?></table>
<?= pager($page, $pages) ?>
<?php layout('Unsubscribes', 'suppressions');
