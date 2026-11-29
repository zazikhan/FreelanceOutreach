<?php
$id = (int)($parts[1] ?? 0);
if (is_post()) {
    if (post('action') === 'delete') {
        q('DELETE FROM templates WHERE id=?', [(int)post('id')]);
        flash('Template deleted.');
    } elseif (post('name') !== '') {
        if ($id) q('UPDATE templates SET name=?, subject=?, body=? WHERE id=?', [post('name'), post('subject'), (string)$_POST['body'], $id]);
        else q('INSERT INTO templates (name, subject, body, created_at) VALUES (?,?,?,?)', [post('name'), post('subject'), (string)$_POST['body'], now()]);
        flash('Template saved.');
    }
    redirect('/templates');
}
$edit = null;
if (($parts[1] ?? '') === 'new') { $edit = ['id' => 0, 'name' => '', 'subject' => '', 'body' => '']; }
elseif ($id) { $edit = row('SELECT * FROM templates WHERE id=?', [$id]); }
ob_start();
if ($edit): ?>
<form method="post" class="panel"><?= csrf_field() ?>
    <label>Name<input name="name" value="<?= e($edit['name']) ?>" required></label>
    <label>Subject<input name="subject" value="<?= e($edit['subject']) ?>" placeholder="Quick question, {{first_name|there}}"></label>
    <label>Body <span class="muted">(plain text or HTML)</span><textarea name="body" rows="14"><?= e($edit['body']) ?></textarea></label>
    <?php include APP_DIR . '/views/tags-help.php'; ?>
    <button class="btn">Save</button> <a class="btn ghost" href="<?= e(url('/templates')) ?>">Cancel</a>
</form>
<?php else:
$list = rows('SELECT * FROM templates ORDER BY id DESC'); ?>
<p><a class="btn" href="<?= e(url('/templates/new')) ?>">New template</a></p>
<table class="tbl"><tr><th>Name</th><th>Subject</th><th></th></tr>
<?php foreach ($list as $t): ?><tr><td><a href="<?= e(url('/templates/' . $t['id'])) ?>"><?= e($t['name']) ?></a></td><td><?= e($t['subject']) ?></td>
    <td><form method="post" data-confirm="Delete this template?"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $t['id'] ?>"><button class="btn sm danger">Delete</button></form></td></tr>
<?php endforeach; if (!$list): ?><tr><td colspan="3" class="muted">No templates yet.</td></tr><?php endif; ?></table>
<?php endif;
layout('Templates', 'templates');
