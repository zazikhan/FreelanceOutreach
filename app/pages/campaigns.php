<?php
$a1 = $parts[1] ?? '';
$a2 = $parts[2] ?? '';
$id = ctype_digit($a1) ? (int)$a1 : 0;
if ($a1 === 'save' && is_post()) { $id = (int)($_POST['id'] ?? 0); $a2 = 'save'; }
$camp = $id ? row('SELECT * FROM campaigns WHERE id=?', [$id]) : null;
if ($id && !$camp) { flash('Campaign not found.', 'err'); redirect('/campaigns'); }

$listNames = [];
foreach (rows('SELECT id, name FROM lists ORDER BY name') as $l) $listNames[$l['id']] = $l['name'];

function sample_contact($camp) {
    $c = row("SELECT * FROM contacts WHERE list_id=? ORDER BY id LIMIT 1", [$camp['list_id']]);
    return $c ?: ['email' => 'jane@example.com', 'first_name' => 'Jane', 'last_name' => 'Doe', 'company' => 'Acme Inc', 'extra' => null, 'token' => str_repeat('0', 32)];
}
function campaign_numbers($id) {
    $m = row("SELECT SUM(status NOT IN ('failed','queued')) sent, SUM(status='delivered') delivered, SUM(status='bounced') bounced,
                     SUM(status='complained') complained, SUM(clicks>0) clicked FROM messages WHERE campaign_id=?", [$id]);
    $e = rows("SELECT status, stop_reason, COUNT(*) n FROM enrollments WHERE campaign_id=? GROUP BY status, stop_reason", [$id]);
    $n = ['total' => 0, 'active' => 0, 'done' => 0, 'replied' => 0, 'unsub' => 0, 'stopped' => 0];
    foreach ($e as $r) {
        $n['total'] += $r['n'];
        if ($r['stop_reason'] === 'replied') $n['replied'] += $r['n'];
        if ($r['stop_reason'] === 'unsubscribed') $n['unsub'] += $r['n'];
        if ($r['status'] === 'active') $n['active'] += $r['n'];
        elseif ($r['status'] === 'done') $n['done'] += $r['n'];
        else $n['stopped'] += $r['n'];
    }
    return [$m, $n];
}

// ===================== POST actions =====================
if (is_post()) {
    $act = $a2;

    if ($act === 'save') {
        $name = post('name'); $lid = (int)post('list_id');
        $steps = [];
        foreach ((array)($_POST['steps'] ?? []) as $s) {
            if (trim((string)($s['body'] ?? '')) === '' && trim((string)($s['subject'] ?? '')) === '') continue;
            $steps[] = ['delay' => max(0, (int)($s['delay'] ?? 0)), 'subject' => trim((string)($s['subject'] ?? '')), 'body' => (string)($s['body'] ?? '')];
        }
        $problem = '';
        if ($name === '') $problem = 'Give the campaign a name.';
        elseif (!isset($listNames[$lid])) $problem = 'Choose a list.';
        elseif (!$steps) $problem = 'Add at least one email step.';
        elseif ($steps[0]['subject'] === '') $problem = 'The first email needs a subject.';
        elseif (post('from_email') !== '' && !valid_email(post('from_email'))) $problem = 'Invalid from email.';
        if ($problem) { flash($problem, 'err'); redirect($id ? "/campaigns/$id/edit" : '/campaigns/new'); }

        $vals = [$name, $lid, post('from_name'), post('from_email'), post('reply_to'), isset($_POST['track_clicks']) ? 1 : 0];
        if ($id) { q('UPDATE campaigns SET name=?, list_id=?, from_name=?, from_email=?, reply_to=?, track_clicks=? WHERE id=?', array_merge($vals, [$id])); }
        else { q('INSERT INTO campaigns (name, list_id, from_name, from_email, reply_to, track_clicks, status, created_at) VALUES (?,?,?,?,?,?,?,?)', array_merge($vals, ['draft', now()])); $id = last_id(); }
        q('DELETE FROM steps WHERE campaign_id=?', [$id]);
        foreach ($steps as $i => $s) q('INSERT INTO steps (campaign_id, position, delay_days, subject, body) VALUES (?,?,?,?,?)', [$id, $i + 1, $i === 0 ? 0 : $s['delay'], $s['subject'], $s['body']]);
        flash('Campaign saved.');
        redirect("/campaigns/$id");
    }

    if (!$camp) redirect('/campaigns');

    if ($act === 'start' || $act === 'resume') {
        $first = step_row($id, 1);
        $err = '';
        if (setting('brevo_key') === '') $err = 'Set your Brevo API key in Settings first.';
        elseif (sender_for($camp)['email'] === '') $err = 'Set a sender email (campaign or Settings).';
        elseif (trim(setting('footer_text')) === '') $err = 'Add your postal address / footer text in Settings (required for cold email compliance).';
        elseif (!$first || trim($first['subject']) === '' || trim($first['body']) === '') $err = 'The first email needs a subject and body.';
        if ($err) { flash($err, 'err'); redirect("/campaigns/$id"); }
        q("UPDATE campaigns SET status='running', started_at=COALESCE(started_at, ?) WHERE id=?", [now(), $id]);
        $n = sync_enrollments($id);
        flash($act === 'start' ? "Campaign started — $n contacts queued. Sending follows your window and daily limit." : 'Campaign resumed.');
    } elseif ($act === 'pause') {
        q("UPDATE campaigns SET status='paused' WHERE id=?", [$id]);
        flash('Campaign paused. Nothing more will be sent until you resume.');
    } elseif ($act === 'delete') {
        q('DELETE FROM enrollments WHERE campaign_id=?', [$id]); q('DELETE FROM steps WHERE campaign_id=?', [$id]);
        q('DELETE FROM clicks WHERE message_id IN (SELECT id FROM messages WHERE campaign_id=?)', [$id]);
        q('DELETE FROM messages WHERE campaign_id=?', [$id]); q('DELETE FROM campaigns WHERE id=?', [$id]);
        flash('Campaign deleted.'); redirect('/campaigns');
    } elseif ($act === 'duplicate') {
        q("INSERT INTO campaigns (name, list_id, from_name, from_email, reply_to, track_clicks, status, created_at) VALUES (?,?,?,?,?,?,'draft',?)",
            [$camp['name'] . ' (copy)', $camp['list_id'], $camp['from_name'], $camp['from_email'], $camp['reply_to'], $camp['track_clicks'], now()]);
        $nid = last_id();
        q('INSERT INTO steps (campaign_id, position, delay_days, subject, body) SELECT ?, position, delay_days, subject, body FROM steps WHERE campaign_id=?', [$nid, $id]);
        flash('Duplicated as draft.'); redirect("/campaigns/$nid");
    } elseif ($act === 'test') {
        $to = post('to'); $pos = max(1, (int)post('pos', 1));
        $step = step_row($id, $pos);
        if (!valid_email($to) || !$step) { flash('Enter a valid address and pick an existing step.', 'err'); redirect("/campaigns/$id"); }
        $c = sample_contact($camp);
        list($subject, $html, $text) = build_email($c, $camp, $step, 0, '');
        $s = sender_for($camp);
        $r = brevo_send($to, '', '[TEST] ' . $subject, $html, $text, ['name' => $s['name'], 'email' => $s['email']], $s['reply'], unsub_headers($c['token']), ['coldmail-test']);
        flash($r['ok'] ? "Test sent to $to (rendered with " . $c['email'] . "'s data; counts toward your Brevo quota)." : 'Test failed: ' . $r['error'], $r['ok'] ? 'ok' : 'err');
    } elseif ($act === 'replied') {
        $em = strtolower(post('email'));
        $c = row('SELECT id FROM contacts WHERE email=? AND list_id=?', [$em, $camp['list_id']]);
        if ($c) {
            q("UPDATE contacts SET status='replied' WHERE email=? AND status='active'", [$em]);
            stop_for_email($em, 'replied');
            flash("Marked $em as replied; sequence stopped.");
        } else flash('No contact with that email in this campaign\'s list.', 'err');
    }
    redirect("/campaigns/$id");
}

// ===================== views =====================
// ---- new / edit form ----
if ($a1 === 'new' || $a2 === 'edit') {
    if ($camp) $steps = rows('SELECT * FROM steps WHERE campaign_id=? ORDER BY position', [$id]);
    else {
        $camp = ['id' => 0, 'name' => '', 'list_id' => (int)array_key_first($listNames), 'from_name' => '', 'from_email' => '', 'reply_to' => '', 'track_clicks' => 0, 'status' => 'draft'];
        $steps = [['delay_days' => 0, 'subject' => '', 'body' => '']];
    }
    $tpls = rows('SELECT id, name, subject, body FROM templates ORDER BY name');
    ob_start(); ?>
    <?php if (!$listNames): ?><div class="flash warn">Create a list and import contacts first.</div><?php endif; ?>
    <form method="post" action="<?= e(url('/campaigns/save')) ?>" class="panel" id="campform"><?= csrf_field() ?>
        <div class="row"><label>Campaign name<input name="name" value="<?= e($camp['name']) ?>" required></label>
            <label>Send to list<select name="list_id"><?= opts($listNames, $camp['list_id']) ?></select></label></div>
        <div class="row"><label>From name <span class="muted">(blank = default)</span><input name="from_name" value="<?= e($camp['from_name']) ?>"></label>
            <label>From email <span class="muted">(blank = default)</span><input name="from_email" value="<?= e($camp['from_email']) ?>"></label>
            <label>Reply-to <span class="muted">(blank = default)</span><input name="reply_to" value="<?= e($camp['reply_to']) ?>"></label></div>
        <label class="chk"><input type="checkbox" name="track_clicks" <?= $camp['track_clicks'] ? 'checked' : '' ?>> Track link clicks (rewrites links through this app; leave off for the most plain-text-looking, best-deliverability emails)</label>
        <h3>Sequence</h3>
        <p class="muted small">Step 1 goes out first. Each follow-up is sent N days after the previous email, only if the contact hasn't replied, unsubscribed or bounced. Leave a follow-up's subject blank to reply in the same thread (“Re: …”).</p>
        <div id="steps" data-templates="<?= e(json_encode($tpls)) ?>">
        <?php foreach ($steps as $i => $s): ?>
            <div class="step"><div class="step-head"><strong>Email <span class="num"><?= $i + 1 ?></span></strong>
                <label class="delay">wait <input type="number" min="0" name="steps[<?= $i ?>][delay]" value="<?= (int)$s['delay_days'] ?>"> days after previous</label>
                <?php if ($tpls): ?><select class="tplpick"><option value="">Insert template…</option><?php foreach ($tpls as $t): ?><option value="<?= $t['id'] ?>"><?= e($t['name']) ?></option><?php endforeach; ?></select><?php endif; ?>
                <button type="button" class="btn sm ghost rm">Remove</button></div>
                <input name="steps[<?= $i ?>][subject]" value="<?= e($s['subject']) ?>" placeholder="Subject">
                <textarea name="steps[<?= $i ?>][body]" rows="9" placeholder="Hi {{first_name|there}},&#10;&#10;…"><?= e($s['body']) ?></textarea></div>
        <?php endforeach; ?>
        </div>
        <button type="button" class="btn ghost" id="addstep">+ Add follow-up</button>
        <?php include APP_DIR . '/views/tags-help.php'; ?>
        <button class="btn">Save campaign</button> <a class="btn ghost" href="<?= e(url($camp['id'] ? '/campaigns/' . $camp['id'] : '/campaigns')) ?>">Cancel</a>
        <?php if ($camp['id']): ?><input type="hidden" name="id" value="<?= $camp['id'] ?>"><?php endif; ?>
    </form>
    <?php layout($camp['id'] ? 'Edit campaign' : 'New campaign', 'campaigns');
}

// ---- preview ----
if ($camp && $a2 === 'preview') {
    $step = step_row($id, max(1, (int)($parts[3] ?? 1)));
    if (!$step) { flash('Step not found.', 'err'); redirect("/campaigns/$id"); }
    $c = sample_contact($camp);
    list($subject, $html) = build_email($c, $camp, $step, 0, '');
    ob_start(); ?>
    <p class="muted">Rendered with <?= e($c['email']) ?>'s data. Spintax is re-rolled on every load.</p>
    <div class="panel"><p><strong>Subject:</strong> <?= e($subject) ?></p><iframe class="preview" sandbox srcdoc="<?= e($html) ?>"></iframe></div>
    <a class="btn ghost" href="<?= e(url('/campaigns/' . $id)) ?>">Back</a>
    <?php layout('Preview', 'campaigns');
}

// ---- single campaign ----
if ($camp) {
    list($m, $n) = campaign_numbers($id);
    $steps = rows('SELECT s.*, (SELECT COUNT(*) FROM messages mm WHERE mm.campaign_id=s.campaign_id AND mm.step_pos=s.position AND mm.status NOT IN (\'failed\',\'queued\')) AS sent FROM steps s WHERE s.campaign_id=? ORDER BY position', [$id]);
    $recent = rows('SELECT * FROM messages WHERE campaign_id=? ORDER BY id DESC LIMIT 15', [$id]);
    $enrolledSql = row('SELECT COUNT(*) c FROM contacts WHERE list_id=?', [$camp['list_id']]);
    ob_start(); ?>
    <p><?= badge($camp['status']) ?> · List: <strong><?= e($listNames[$camp['list_id']] ?? '?') ?></strong> · Sender: <?= e(sender_for($camp)['name']) ?> &lt;<?= e(sender_for($camp)['email'] ?: 'not set') ?>&gt; · Click tracking <?= $camp['track_clicks'] ? 'on' : 'off' ?></p>
    <div class="toolbar">
        <?php if ($camp['status'] === 'running'): ?>
            <form method="post" action="<?= e(url("/campaigns/$id/pause")) ?>"><?= csrf_field() ?><button class="btn">Pause</button></form>
        <?php else: ?>
            <form method="post" action="<?= e(url("/campaigns/$id/" . ($camp['status'] === 'draft' ? 'start' : 'resume'))) ?>" data-confirm="<?= $camp['status'] === 'draft' ? 'Start sending to everyone in the list?' : 'Resume sending?' ?>"><?= csrf_field() ?><button class="btn"><?= $camp['status'] === 'draft' ? 'Start campaign' : 'Resume' ?></button></form>
        <?php endif; ?>
        <a class="btn ghost" href="<?= e(url("/campaigns/$id/edit")) ?>">Edit</a>
        <form method="post" action="<?= e(url("/campaigns/$id/duplicate")) ?>"><?= csrf_field() ?><button class="btn ghost">Duplicate</button></form>
        <form method="post" action="<?= e(url("/campaigns/$id/delete")) ?>" data-confirm="Delete this campaign and its send history?"><?= csrf_field() ?><button class="btn danger">Delete</button></form>
    </div>
    <div class="grid">
        <div class="stat"><div class="n"><?= $n['total'] ?></div><div class="l">Enrolled</div></div>
        <div class="stat"><div class="n"><?= (int)$m['sent'] ?></div><div class="l">Emails sent</div></div>
        <div class="stat"><div class="n"><?= pct($m['delivered'], $m['sent']) ?></div><div class="l">Delivered</div></div>
        <div class="stat"><div class="n"><?= pct($m['clicked'], $m['sent']) ?></div><div class="l">Clicked</div></div>
        <div class="stat"><div class="n"><?= $n['replied'] ?></div><div class="l">Replied</div></div>
        <div class="stat"><div class="n"><?= pct($m['bounced'], $m['sent']) ?></div><div class="l">Bounced</div></div>
        <div class="stat"><div class="n"><?= $n['unsub'] ?></div><div class="l">Unsubscribed</div></div>
        <div class="stat"><div class="n"><?= $n['active'] ?></div><div class="l">Still in sequence</div></div>
    </div>
    <div class="panel"><h3>Sequence</h3>
        <table class="tbl"><tr><th>#</th><th>Wait</th><th>Subject</th><th>Sent</th><th></th></tr>
        <?php foreach ($steps as $s): ?><tr><td><?= $s['position'] ?></td><td><?= $s['position'] == 1 ? '—' : $s['delay_days'] . 'd' ?></td><td><?= e($s['subject'] ?: '(Re: first subject)') ?></td><td><?= $s['sent'] ?></td>
            <td><a href="<?= e(url("/campaigns/$id/preview/" . $s['position'])) ?>">Preview</a></td></tr><?php endforeach; ?></table>
        <form method="post" action="<?= e(url("/campaigns/$id/test")) ?>" class="inline"><?= csrf_field() ?>
            <input type="email" name="to" placeholder="Send a test to…" required>
            <select name="pos"><?php foreach ($steps as $s): ?><option value="<?= $s['position'] ?>">Email <?= $s['position'] ?></option><?php endforeach; ?></select>
            <button class="btn ghost">Send test</button></form>
    </div>
    <div class="panel"><h3>Mark a reply</h3><p class="muted small">Replies land in your inbox, not here. When someone replies, mark them so no follow-up goes out.</p>
        <form method="post" action="<?= e(url("/campaigns/$id/replied")) ?>" class="inline"><?= csrf_field() ?><input type="email" name="email" placeholder="contact@example.com" required><button class="btn ghost">Mark as replied</button></form></div>
    <div class="panel"><h3>Recent sends</h3>
        <table class="tbl"><tr><th>When</th><th>To</th><th>Step</th><th>Status</th><th>Clicks</th></tr>
        <?php foreach ($recent as $r): ?><tr><td><?= e(fdt($r['sent_at'])) ?></td><td><?= e($r['email']) ?></td><td><?= $r['step_pos'] ?></td><td><?= badge($r['status']) ?></td><td><?= $r['clicks'] ?: '' ?></td></tr>
        <?php endforeach; if (!$recent): ?><tr><td colspan="5" class="muted">Nothing sent yet.</td></tr><?php endif; ?></table>
        <a href="<?= e(url('/messages?campaign=' . $id)) ?>">All messages for this campaign</a></div>
    <?php layout($camp['name'], 'campaigns');
}

// ---- index ----
$list = rows("SELECT c.*, l.name AS lname,
    (SELECT COUNT(*) FROM enrollments e WHERE e.campaign_id=c.id) AS enrolled,
    (SELECT COUNT(*) FROM messages m WHERE m.campaign_id=c.id AND m.status NOT IN ('failed','queued')) AS sent,
    (SELECT COUNT(*) FROM messages m WHERE m.campaign_id=c.id AND m.status='delivered') AS delivered,
    (SELECT COUNT(*) FROM messages m WHERE m.campaign_id=c.id AND m.status='bounced') AS bounced,
    (SELECT COUNT(*) FROM messages m WHERE m.campaign_id=c.id AND m.clicks>0) AS clicked
    FROM campaigns c LEFT JOIN lists l ON l.id=c.list_id ORDER BY c.id DESC");
ob_start(); ?>
<p><a class="btn" href="<?= e(url('/campaigns/new')) ?>">New campaign</a></p>
<table class="tbl"><tr><th>Campaign</th><th>Status</th><th>List</th><th>Enrolled</th><th>Sent</th><th>Delivered</th><th>Clicked</th><th>Bounced</th></tr>
<?php foreach ($list as $c): ?><tr><td><a href="<?= e(url('/campaigns/' . $c['id'])) ?>"><?= e($c['name']) ?></a></td><td><?= badge($c['status']) ?></td><td><?= e($c['lname']) ?></td>
    <td><?= $c['enrolled'] ?></td><td><?= $c['sent'] ?></td><td><?= pct($c['delivered'], $c['sent']) ?></td><td><?= pct($c['clicked'], $c['sent']) ?></td><td><?= pct($c['bounced'], $c['sent']) ?></td></tr>
<?php endforeach; if (!$list): ?><tr><td colspan="8" class="muted">No campaigns yet.</td></tr><?php endif; ?></table>
<?php layout('Campaigns', 'campaigns');
