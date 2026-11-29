<?php
$sub = $parts[1] ?? '';
$statuses = ['active', 'replied', 'unsubscribed', 'bounced', 'complained', 'invalid'];
$listNames = [];
foreach (rows('SELECT id, name FROM lists ORDER BY name') as $l) $listNames[$l['id']] = $l['name'];

function extra_to_text($json) {
    $a = json_decode((string)$json, true); $t = '';
    if (is_array($a)) foreach ($a as $k => $v) $t .= $k . '=' . $v . "\n";
    return trim($t);
}
function text_to_extra($t) {
    $a = [];
    foreach (preg_split('/\R/', (string)$t) as $line) {
        if (strpos($line, '=') === false) continue;
        list($k, $v) = explode('=', $line, 2);
        $k = norm_key($k);
        if ($k !== '') $a[$k] = trim($v);
    }
    return $a ? json_encode($a, JSON_UNESCAPED_UNICODE) : null;
}

// ---------------- export ----------------
if ($sub === 'export') {
    header('Content-Type: text/csv'); header('Content-Disposition: attachment; filename="contacts.csv"');
    $o = fopen('php://output', 'w'); fputcsv($o, ['email', 'first_name', 'last_name', 'company', 'status', 'list']);
    foreach (rows('SELECT c.email, c.first_name, c.last_name, c.company, c.status, l.name AS list FROM contacts c LEFT JOIN lists l ON l.id=c.list_id' . (!empty($_GET['list']) ? ' WHERE c.list_id=' . (int)$_GET['list'] : '') . ' ORDER BY c.id') as $r) fputcsv($o, array_map('csv_safe', $r));
    exit;
}
if ($sub === 'sample') {
    header('Content-Type: text/csv'); header('Content-Disposition: attachment; filename="sample.csv"');
    echo "email,first_name,last_name,company,city\njane@example.com,Jane,Doe,Acme Inc,Lahore\n";
    exit;
}

// ---------------- bulk actions ----------------
if ($sub === 'bulk' && is_post()) {
    $ids = array_values(array_filter(array_map('intval', (array)($_POST['ids'] ?? []))));
    $act = post('bulk');
    if (!$ids) { flash('Select at least one contact.', 'warn'); redirect('/contacts'); }
    $in = implode(',', $ids);
    if ($act === 'delete') {
        q("DELETE FROM enrollments WHERE contact_id IN ($in)");
        q("DELETE FROM contacts WHERE id IN ($in)");
        flash(count($ids) . ' contacts deleted.');
    } elseif ($act === 'replied') {
        q("UPDATE contacts SET status='replied' WHERE id IN ($in) AND status='active'");
        q("UPDATE enrollments SET status='stopped', stop_reason='replied' WHERE status='active' AND contact_id IN ($in)");
        flash('Marked as replied; their sequences are stopped.');
    } elseif ($act === 'suppress') {
        foreach (rows("SELECT email FROM contacts WHERE id IN ($in)") as $c) block_email($c['email'], 'unsubscribed', 'manual');
        flash('Added to suppression list.');
    } elseif ($act === 'reactivate') {
        $n = 0;
        foreach (rows("SELECT id, email FROM contacts WHERE id IN ($in) AND status IN ('replied','invalid')") as $c) {
            if (!suppressed($c['email'])) { q("UPDATE contacts SET status='active' WHERE id=?", [$c['id']]); $n++; }
        }
        flash("$n contacts set back to active (unsubscribed/bounced ones can only be released from the suppression list).");
    } elseif (strpos($act, 'move:') === 0) {
        $to = (int)substr($act, 5);
        if (isset($listNames[$to])) {
            q("UPDATE IGNORE contacts SET list_id=? WHERE id IN ($in)", [$to]);
            flash('Contacts moved (duplicates already in the target list stayed put).');
        }
    }
    redirect('/contacts');
}

// ---------------- import ----------------
if ($sub === 'import') {
    $report = null;
    if (is_post()) {
        @set_time_limit(300);
        $text = '';
        if (!empty($_FILES['csv']['tmp_name']) && is_uploaded_file($_FILES['csv']['tmp_name'])) $text = file_get_contents($_FILES['csv']['tmp_name']);
        if (trim($text) === '') $text = (string)($_POST['paste'] ?? '');
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);
        $listId = (int)post('list_id');
        if (post('new_list') !== '') { q('INSERT INTO lists (name, created_at) VALUES (?,?)', [post('new_list'), now()]); $listId = last_id(); }
        if (trim($text) === '') { flash('Upload a CSV or paste some rows.', 'err'); redirect('/contacts/import'); }
        if (!$listId) { flash('Pick a list or name a new one.', 'err'); redirect('/contacts/import'); }

        $firstLine = strtok($text, "\n");
        $delim = ',';
        foreach ([';', "\t"] as $d) if (substr_count($firstLine, $d) > substr_count($firstLine, $delim)) $delim = $d;
        $fh = fopen('php://temp', 'r+'); fwrite($fh, $text); rewind($fh);
        $hdr = fgetcsv($fh, 0, $delim);
        $map = array_map('norm_key', (array)$hdr);
        $aliases = [
            'email' => ['email', 'email_address', 'e_mail', 'mail', 'work_email'],
            'first_name' => ['first_name', 'firstname', 'first', 'fname', 'given_name'],
            'last_name' => ['last_name', 'lastname', 'last', 'lname', 'surname', 'family_name'],
            'company' => ['company', 'company_name', 'organization', 'organisation', 'org', 'business', 'employer'],
            'full_name' => ['name', 'full_name', 'fullname', 'contact_name'],
        ];
        $col = [];
        foreach ($aliases as $field => $names) foreach ($map as $i => $h) if (!isset($col[$field]) && in_array($h, $names, true)) $col[$field] = $i;
        $headerless = false;
        if (!isset($col['email'])) {
            if (valid_email(trim((string)($hdr[0] ?? '')))) { $headerless = true; $col['email'] = 0; rewind($fh); }
            else { flash('No "email" column found in the header row.', 'err'); redirect('/contacts/import'); }
        }
        $used = array_values($col);
        $rep = ['added' => 0, 'dup' => 0, 'invalid' => 0, 'suppressed' => 0, 'role' => 0, 'nomx' => 0, 'rows' => 0];
        $mxCache = [];
        $stmt = db()->prepare('INSERT IGNORE INTO contacts (list_id, email, first_name, last_name, company, extra, status, token, created_at) VALUES (?,?,?,?,?,?,?,?,?)');
        while (($r = fgetcsv($fh, 0, $delim)) !== false && $rep['rows'] < 20000) {
            if (!$r || (count($r) === 1 && trim((string)$r[0]) === '')) continue;
            $rep['rows']++;
            $get = function ($f) use ($col, $r) { return isset($col[$f], $r[$col[$f]]) ? trim($r[$col[$f]]) : ''; };
            $email = strtolower($get('email'));
            if (!valid_email($email)) { $rep['invalid']++; continue; }
            if (isset($_POST['skip_role']) && is_role_address($email)) { $rep['role']++; continue; }
            if (suppressed($email)) { $rep['suppressed']++; continue; }
            if (isset($_POST['check_mx'])) {
                $dom = substr($email, strrpos($email, '@') + 1);
                if (!isset($mxCache[$dom])) $mxCache[$dom] = function_exists('checkdnsrr') ? (checkdnsrr($dom, 'MX') || checkdnsrr($dom, 'A')) : true;
                if (!$mxCache[$dom]) { $rep['nomx']++; continue; }
            }
            $first = $get('first_name'); $last = $get('last_name');
            if ($first === '' && $get('full_name') !== '') { $p = explode(' ', $get('full_name'), 2); $first = $p[0]; $last = $p[1] ?? $last; }
            $extra = [];
            if (!$headerless) foreach ($map as $i => $h) if ($h !== '' && !in_array($i, $used, true) && isset($r[$i]) && trim($r[$i]) !== '' && !isset($aliases[$h])) $extra[$h] = trim($r[$i]);
            $stmt->execute([$listId, $email, mb_substr($first, 0, 120), mb_substr($last, 0, 120), mb_substr($get('company'), 0, 190),
                $extra ? json_encode($extra, JSON_UNESCAPED_UNICODE) : null, 'active', bin2hex(random_bytes(16)), now()]);
            if ($stmt->rowCount()) $rep['added']++; else $rep['dup']++;
        }
        $report = $rep;
        $report['list'] = $listId;
        $listNames = [];
        foreach (rows('SELECT id, name FROM lists ORDER BY name') as $l) $listNames[$l['id']] = $l['name'];
    }
    ob_start(); ?>
    <?php if ($report): ?><div class="flash ok">Imported <?= $report['added'] ?> of <?= $report['rows'] ?> rows into “<?= e($listNames[$report['list']] ?? '') ?>”.
        Duplicates: <?= $report['dup'] ?> · Invalid emails: <?= $report['invalid'] ?> · Suppressed: <?= $report['suppressed'] ?> · Role addresses skipped: <?= $report['role'] ?> · No mail server: <?= $report['nomx'] ?>.
        <a href="<?= e(url('/contacts?list=' . $report['list'])) ?>">View contacts</a></div><?php endif; ?>
    <form method="post" enctype="multipart/form-data" class="panel"><?= csrf_field() ?>
        <p class="muted">CSV with a header row. Recognised columns: <code>email</code>, <code>first_name</code>, <code>last_name</code>, <code>company</code> (or a single <code>name</code>). Any other column becomes a merge tag by its header name.
            <a href="<?= e(url('/contacts/sample')) ?>">Download sample</a>.</p>
        <label>CSV file<input type="file" name="csv" accept=".csv,.txt"></label>
        <label>…or paste CSV / one email per line<textarea name="paste" rows="5" placeholder="email,first_name,company&#10;jane@example.com,Jane,Acme"></textarea></label>
        <div class="row"><label>Import into list<select name="list_id"><option value="">— choose —</option><?= opts($listNames, $report['list'] ?? '') ?></select></label>
            <label>…or create new list<input name="new_list" placeholder="e.g. Web agencies Q4"></label></div>
        <label class="chk"><input type="checkbox" name="check_mx" checked> Verify the domain can receive email (DNS check; drops obvious typos and dead domains)</label>
        <label class="chk"><input type="checkbox" name="skip_role"> Skip role addresses (info@, sales@, admin@, …)</label>
        <button class="btn">Import</button> <a class="btn ghost" href="<?= e(url('/contacts')) ?>">Back</a>
    </form>
    <?php layout('Import contacts', 'contacts');
}

// ---------------- add / edit ----------------
if ($sub === 'add' || $sub === 'edit') {
    $id = (int)($parts[2] ?? 0);
    $c = $id ? row('SELECT * FROM contacts WHERE id=?', [$id]) : ['id' => 0, 'list_id' => (int)($_GET['list'] ?? 0), 'email' => '', 'first_name' => '', 'last_name' => '', 'company' => '', 'extra' => '', 'status' => 'active'];
    if (!$c) { flash('Contact not found.', 'err'); redirect('/contacts'); }
    if (is_post() && post('action') === 'delete') {
        q('DELETE FROM enrollments WHERE contact_id=?', [$id]); q('DELETE FROM contacts WHERE id=?', [$id]);
        flash('Contact deleted.'); redirect('/contacts');
    }
    if (is_post()) {
        $email = strtolower(post('email'));
        $lid = (int)post('list_id');
        if (!valid_email($email)) flash('Invalid email address.', 'err');
        elseif (!isset($listNames[$lid])) flash('Choose a list.', 'err');
        else {
            $extra = text_to_extra($_POST['extra'] ?? '');
            try {
                if ($id) {
                    q('UPDATE contacts SET list_id=?, email=?, first_name=?, last_name=?, company=?, extra=?, status=? WHERE id=?',
                        [$lid, $email, post('first_name'), post('last_name'), post('company'), $extra, in_array(post('status'), $statuses, true) ? post('status') : 'active', $id]);
                } else {
                    if (suppressed($email)) throw new Exception('That address is on the suppression list.');
                    q('INSERT INTO contacts (list_id, email, first_name, last_name, company, extra, status, token, created_at) VALUES (?,?,?,?,?,?,?,?,?)',
                        [$lid, $email, post('first_name'), post('last_name'), post('company'), $extra, 'active', bin2hex(random_bytes(16)), now()]);
                }
                flash('Contact saved.'); redirect('/contacts?list=' . $lid);
            } catch (PDOException $e) { flash('That email already exists in this list.', 'err'); }
            catch (Exception $e) { flash($e->getMessage(), 'err'); }
        }
        $c = array_merge($c, ['email' => $email, 'first_name' => post('first_name'), 'last_name' => post('last_name'), 'company' => post('company'), 'list_id' => $lid, 'extra' => $extra]);
    }
    ob_start(); ?>
    <form method="post" class="panel"><?= csrf_field() ?>
        <div class="row"><label>Email<input type="email" name="email" value="<?= e($c['email']) ?>" required></label>
            <label>List<select name="list_id"><?= opts($listNames, $c['list_id']) ?></select></label></div>
        <div class="row"><label>First name<input name="first_name" value="<?= e($c['first_name']) ?>"></label>
            <label>Last name<input name="last_name" value="<?= e($c['last_name']) ?>"></label>
            <label>Company<input name="company" value="<?= e($c['company']) ?>"></label></div>
        <label>Extra merge fields (one <code>key=value</code> per line)<textarea name="extra" rows="3"><?= e(extra_to_text($c['extra'])) ?></textarea></label>
        <?php if ($id): ?><label>Status<select name="status"><?= opts(array_combine($statuses, $statuses), $c['status']) ?></select></label><?php endif; ?>
        <button class="btn">Save</button> <a class="btn ghost" href="<?= e(url('/contacts')) ?>">Cancel</a>
    </form>
    <?php if ($id): ?><form method="post" data-confirm="Delete this contact?"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><button class="btn sm danger">Delete contact</button></form>
        <h3>History</h3>
        <table class="tbl"><tr><th>When</th><th>Campaign</th><th>Step</th><th>Subject</th><th>Status</th><th>Clicks</th></tr>
        <?php foreach (rows('SELECT m.*, ca.name AS cname FROM messages m LEFT JOIN campaigns ca ON ca.id=m.campaign_id WHERE m.contact_id=? ORDER BY m.id DESC LIMIT 50', [$id]) as $m): ?>
            <tr><td><?= e(fdt($m['sent_at'])) ?></td><td><?= e($m['cname']) ?></td><td><?= $m['step_pos'] ?></td><td><?= e($m['subject']) ?></td><td><?= badge($m['status']) ?></td><td><?= $m['clicks'] ?: '' ?></td></tr>
        <?php endforeach; ?></table><?php endif; ?>
    <?php layout($id ? 'Edit contact' : 'Add contact', 'contacts');
}

// ---------------- list ----------------
$where = ['1=1']; $p = [];
if (!empty($_GET['list'])) { $where[] = 'c.list_id=?'; $p[] = (int)$_GET['list']; }
if (!empty($_GET['status'])) { $where[] = 'c.status=?'; $p[] = $_GET['status']; }
if (trim($_GET['q'] ?? '') !== '') { $where[] = '(c.email LIKE ? OR c.first_name LIKE ? OR c.last_name LIKE ? OR c.company LIKE ?)'; $like = '%' . trim($_GET['q']) . '%'; array_push($p, $like, $like, $like, $like); }
$W = implode(' AND ', $where);
$page = (int)($_GET['page'] ?? 1);
$total = (int)val("SELECT COUNT(*) FROM contacts c WHERE $W", $p);
list($off, $pages) = paginate($total, 50, $page);
$list = rows("SELECT c.*, l.name AS lname FROM contacts c LEFT JOIN lists l ON l.id=c.list_id WHERE $W ORDER BY c.id DESC LIMIT 50 OFFSET $off", $p);
ob_start(); ?>
<div class="toolbar">
    <a class="btn" href="<?= e(url('/contacts/add' . (!empty($_GET['list']) ? '?list=' . (int)$_GET['list'] : ''))) ?>">Add contact</a>
    <a class="btn ghost" href="<?= e(url('/contacts/import')) ?>">Import CSV</a>
    <a class="btn ghost" href="<?= e(url('/contacts/export' . (!empty($_GET['list']) ? '?list=' . (int)$_GET['list'] : ''))) ?>">Export</a>
</div>
<form method="get" class="inline">
    <input name="q" value="<?= e($_GET['q'] ?? '') ?>" placeholder="Search name, email, company">
    <select name="list"><option value="">All lists</option><?= opts($listNames, $_GET['list'] ?? '') ?></select>
    <select name="status"><option value="">All statuses</option><?= opts(array_combine($statuses, $statuses), $_GET['status'] ?? '') ?></select>
    <button class="btn ghost">Filter</button> <span class="muted"><?= $total ?> contacts</span></form>
<form method="post" action="<?= e(url('/contacts/bulk')) ?>"><?= csrf_field() ?>
<table class="tbl"><tr><th><input type="checkbox" data-all></th><th>Email</th><th>Name</th><th>Company</th><th>List</th><th>Status</th></tr>
<?php foreach ($list as $c): ?><tr>
    <td><input type="checkbox" name="ids[]" value="<?= $c['id'] ?>"></td>
    <td><a href="<?= e(url('/contacts/edit/' . $c['id'])) ?>"><?= e($c['email']) ?></a></td><td><?= e(trim($c['first_name'] . ' ' . $c['last_name'])) ?></td>
    <td><?= e($c['company']) ?></td><td><?= e($c['lname']) ?></td><td><?= badge($c['status']) ?></td></tr>
<?php endforeach; if (!$list): ?><tr><td colspan="6" class="muted">No contacts. Import a CSV to get started.</td></tr><?php endif; ?></table>
<?php if ($list): ?><div class="inline">With selected:
    <select name="bulk"><option value="">— action —</option><option value="replied">Mark as replied (stop sequence)</option><option value="reactivate">Set back to active</option>
        <option value="suppress">Add to suppression list</option><?php foreach ($listNames as $lid => $ln): ?><option value="move:<?= $lid ?>">Move to: <?= e($ln) ?></option><?php endforeach; ?>
        <option value="delete">Delete</option></select><button class="btn sm" data-confirm-bulk>Apply</button></div><?php endif; ?>
</form>
<?= pager($page, $pages) ?>
<?php layout('Contacts', 'contacts');
