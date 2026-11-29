<?php
if (is_post()) {
    $act = post('action');
    if ($act === 'add' && post('name') !== '') {
        q('INSERT INTO lists (name, created_at) VALUES (?,?)', [post('name'), now()]);
        flash('List created.');
    } elseif ($act === 'rename' && post('name') !== '') {
        q('UPDATE lists SET name=? WHERE id=?', [post('name'), (int)post('id')]);
        flash('List renamed.');
    } elseif ($act === 'delete') {
        $id = (int)post('id');
        if (val('SELECT COUNT(*) FROM campaigns WHERE list_id=?', [$id])) {
            flash('This list is used by a campaign. Delete the campaign first.', 'err');
        } else {
            q('DELETE FROM contacts WHERE list_id=?', [$id]);
            q('DELETE FROM lists WHERE id=?', [$id]);
            flash('List and its contacts deleted.');
        }
    }
    redirect('/lists');
}
$lists = rows("SELECT l.*, (SELECT COUNT(*) FROM contacts c WHERE c.list_id=l.id) AS total,
               (SELECT COUNT(*) FROM contacts c WHERE c.list_id=l.id AND c.status='active') AS active FROM lists l ORDER BY l.id DESC");
ob_start(); ?>
<div class="panel"><form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="add">
    <input name="name" placeholder="New list name" required><button class="btn">Create list</button></form></div>
<table class="tbl"><tr><th>List</th><th>Contacts</th><th>Active</th><th>Created</th><th></th></tr>
<?php foreach ($lists as $l): ?><tr>
    <td><form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="rename"><input type="hidden" name="id" value="<?= $l['id'] ?>">
        <input name="name" value="<?= e($l['name']) ?>"><button class="btn sm ghost">Rename</button></form></td>
    <td><a href="<?= e(url('/contacts?list=' . $l['id'])) ?>"><?= $l['total'] ?></a></td><td><?= $l['active'] ?></td><td><?= e(fdt($l['created_at'])) ?></td>
    <td><form method="post" data-confirm="Delete this list and ALL its contacts?"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $l['id'] ?>"><button class="btn sm danger">Delete</button></form></td>
</tr><?php endforeach; if (!$lists): ?><tr><td colspan="5" class="muted">No lists yet.</td></tr><?php endif; ?></table>
<?php layout('Lists', 'lists');
