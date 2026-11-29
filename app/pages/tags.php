<?php
// Campaigns (tags you tick when sending, for tracking) and mailbox folders.
if (is_post()) {
    $act = post('action');
    $name = mb_substr(post('name'), 0, 80);
    $color = array_key_exists(post('color'), tag_colors()) ? post('color') : '#0d9488';
    try {
        if ($act === 'tag_add' && $name !== '') { q('INSERT INTO tags (name, color, created_at) VALUES (?,?,?)', [$name, $color, now()]); flash("Campaign “{$name}” created."); }
        elseif ($act === 'tag_save' && $name !== '') { q('UPDATE tags SET name=?, color=? WHERE id=?', [$name, $color, (int)post('id')]); flash('Campaign saved.'); }
        elseif ($act === 'tag_delete') { q('DELETE FROM message_tags WHERE tag_id=?', [(int)post('id')]); q('DELETE FROM tags WHERE id=?', [(int)post('id')]); flash('Campaign deleted. The emails themselves are kept.'); }
        elseif ($act === 'folder_add' && $name !== '') { q('INSERT INTO folders (name, created_at) VALUES (?,?)', [$name, now()]); flash("Folder “{$name}” created."); }
        elseif ($act === 'folder_save' && $name !== '') { q('UPDATE folders SET name=? WHERE id=?', [$name, (int)post('id')]); flash('Folder renamed.'); }
        elseif ($act === 'folder_delete') { q('UPDATE conv_meta SET folder_id=0 WHERE folder_id=?', [(int)post('id')]); q('DELETE FROM folders WHERE id=?', [(int)post('id')]); flash('Folder deleted. Its conversations moved back to the Inbox.'); }
    } catch (PDOException $e) { flash('That name is already used.', 'err'); }
    redirect('/tags');
}
$stats = tag_stats();
$folders = all_folders();
$fcount = [];
foreach (rows('SELECT folder_id, COUNT(*) n FROM conv_meta WHERE trashed=0 GROUP BY folder_id') as $r) $fcount[(int)$r['folder_id']] = (int)$r['n'];
$pct = function ($a, $b) { return $b > 0 ? number_format($a / $b * 100, 1) . '%' : '—'; };
$colorPicker = function ($sel, $idp) {
    $h = '<fieldset class="swatches"><legend class="sr-only">Colour</legend>';
    foreach (tag_colors() as $hex => $n) {
        $id = $idp . substr($hex, 1);
        $h .= '<input type="radio" name="color" id="' . e($id) . '" value="' . e($hex) . '"' . ($hex === $sel ? ' checked' : '') . '>'
            . '<label for="' . e($id) . '" style="--c:' . e($hex) . '" title="' . e($n) . '"><span class="sr-only">' . e($n) . '</span></label>';
    }
    return $h . '</fieldset>';
};
ob_start(); ?>
<p class="muted">Tick a campaign when you send an email (for example “Google Maps outreach”) to see how each source performs. Follow-ups and replies in the same thread keep the campaign automatically.</p>

<section class="panel" aria-labelledby="h-camp">
    <div class="panelhead"><div><h3 id="h-camp">Campaigns</h3><p>Opens count only emails sent while open tracking was on.</p></div></div>
    <form method="post" class="tag-new"><?= csrf_field() ?><input type="hidden" name="action" value="tag_add">
        <label class="grow">New campaign<input name="name" maxlength="80" placeholder="e.g. Google Maps outreach" required></label>
        <?= $colorPicker('#0d9488', 'n') ?>
        <button class="btn"><?= icon('tag', 16) ?>Add campaign</button></form>
    <table class="tbl stack" style="margin-top:14px"><tr><th>Campaign</th><th>Emails sent</th><th>People</th><th>Opened</th><th>Replied</th><th></th></tr>
    <?php foreach ($stats as $t): ?><tr>
        <td data-label=""><?= tag_chip($t) ?></td>
        <td data-label="Emails sent"><?= (int)$t['sent'] ?></td><td data-label="People"><?= (int)$t['people'] ?></td>
        <td data-label="Opened"><?= $pct($t['opened'], $t['sent']) ?></td><td data-label="Replied"><?= (int)$t['replied'] ?> · <?= $pct($t['replied'], $t['people']) ?></td>
        <td data-label=""><div class="row-actions">
            <a class="btn ghost sm" href="<?= e(url('/inbox?box=all&t=' . $t['id'])) ?>">View emails</a>
            <details class="pop"><summary class="btn ghost sm">Edit</summary><div class="pop-wrap">
                <form method="post" ><?= csrf_field() ?><input type="hidden" name="action" value="tag_save"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
                    <label>Name<input name="name" value="<?= e($t['name']) ?>" maxlength="80" required></label>
                    <?= $colorPicker($t['color'], 'e' . $t['id'] . '-') ?>
                    <button class="btn sm">Save</button></form>
                <form method="post"  data-confirm="Delete this campaign? Emails stay, only the tag is removed."><?= csrf_field() ?><input type="hidden" name="action" value="tag_delete"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>"><button class="btn danger sm"><?= icon('trash', 14) ?>Delete campaign</button></form>
            </div></details></div></td>
    </tr><?php endforeach; if (!$stats): ?><tr><td colspan="6" class="muted">No campaigns yet. Add your first one above.</td></tr><?php endif; ?></table>
</section>

<section class="panel" aria-labelledby="h-fold">
    <div class="panelhead"><div><h3 id="h-fold">Folders</h3><p>Organise conversations in Mailbox. Inbox, Starred, Archive and Trash are built in.</p></div></div>
    <form method="post" class="tag-new"><?= csrf_field() ?><input type="hidden" name="action" value="folder_add">
        <label class="grow">New folder<input name="name" maxlength="80" placeholder="e.g. Hot leads" required></label>
        <button class="btn"><?= icon('folder', 16) ?>Add folder</button></form>
    <table class="tbl stack" style="margin-top:14px"><tr><th>Folder</th><th>Conversations</th><th></th></tr>
    <?php foreach ($folders as $f): ?><tr>
        <td data-label=""><?= icon('folder', 16) ?> <?= e($f['name']) ?></td><td data-label="Conversations"><?= $fcount[(int)$f['id']] ?? 0 ?></td>
        <td data-label=""><div class="row-actions">
            <a class="btn ghost sm" href="<?= e(url('/inbox?box=f' . $f['id'])) ?>">Open</a>
            <details class="pop"><summary class="btn ghost sm">Edit</summary><div class="pop-wrap">
                <form method="post" ><?= csrf_field() ?><input type="hidden" name="action" value="folder_save"><input type="hidden" name="id" value="<?= (int)$f['id'] ?>">
                    <label>Name<input name="name" value="<?= e($f['name']) ?>" maxlength="80" required></label><button class="btn sm">Rename</button></form>
                <form method="post"  data-confirm="Delete this folder? Its conversations go back to the Inbox."><?= csrf_field() ?><input type="hidden" name="action" value="folder_delete"><input type="hidden" name="id" value="<?= (int)$f['id'] ?>"><button class="btn danger sm"><?= icon('trash', 14) ?>Delete folder</button></form>
            </div></details></div></td>
    </tr><?php endforeach; if (!$folders): ?><tr><td colspan="3" class="muted">No custom folders yet.</td></tr><?php endif; ?></table>
</section>
<?php layout('Campaigns & folders', 'tags');
