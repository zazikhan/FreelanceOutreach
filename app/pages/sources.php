<?php
$a1 = $parts[1] ?? '';
$id = ctype_digit($a1) ? (int)$a1 : 0;
$campNames = $listNames = [];
foreach (rows('SELECT id, name FROM campaigns ORDER BY id DESC') as $c) $campNames[$c['id']] = $c['name'];
foreach (rows('SELECT id, name FROM lists ORDER BY name') as $l) $listNames[$l['id']] = $l['name'];

if (is_post()) {
    $act = post('action');
    if ($act === 'connection') {
        set_setting('tol_base', rtrim(post('tol_base', 'https://tieroneleads.com'), '/'));
        if (post('tol_key') !== '') set_setting('tol_key', post('tol_key'));
        flash('Connection saved.');
    } elseif ($act === 'test') {
        $r = tol_request('/api/v1/usage');
        if ($r['code'] === 200) {
            $u = $r['data']; $u = isset($u['usage']) ? $u['usage'] : $u;
            flash('Connected. Plan: ' . ($u['plan'] ?? '?') . ' · daily limit ' . ($u['daily_limit'] ?? '?') . ' · used ' . ($u['used_last_24h'] ?? '?') . ' · remaining ' . ($u['remaining'] ?? '?') . '.');
        } else flash('TierOneLeads said: ' . $r['error'] . ($r['code'] === 401 ? ' (check the key; API access needs an Agency plan)' : ''), 'err');
    } elseif ($act === 'save') {
        $eid = (int)post('id');
        $camp = (int)post('campaign_id'); $lid = (int)post('list_id');
        if (post('name') === '' || post('query') === '') flash('Name and filters are required.', 'err');
        elseif (!$camp && !isset($listNames[$lid])) flash('Pick a campaign (auto-enroll) or a list.', 'err');
        else {
            $v = [post('name'), post('query'), $camp, $camp ? 0 : $lid, max(1, (int)post('daily_cap', 50)), max(5, (int)post('interval_min', 60)), isset($_POST['active']) ? 1 : 0];
            if ($eid) q('UPDATE lead_sources SET name=?, query=?, campaign_id=?, list_id=?, daily_cap=?, interval_min=?, active=? WHERE id=?', array_merge($v, [$eid]));
            else q('INSERT INTO lead_sources (name, query, campaign_id, list_id, daily_cap, interval_min, active, created_at) VALUES (?,?,?,?,?,?,?,?)', array_merge($v, [now()]));
            flash('Source saved.');
        }
    } elseif ($act === 'pull') {
        $s = row('SELECT * FROM lead_sources WHERE id=?', [(int)post('id')]);
        if ($s) { $r = pull_source($s); flash($r['summary'], $r['returned'] || $r['msg'] === 'OK' ? 'ok' : 'warn'); }
    } elseif ($act === 'count') {
        $s = row('SELECT * FROM lead_sources WHERE id=?', [(int)post('id')]);
        if ($s) {
            $r = tol_request('/api/v1/leads/count', array_merge(source_filters($s['query']), ['fresh' => 1]));
            if ($r['code'] === 200) flash('Not yet pulled & matching: ' . $r['data']['matching'] . ' · with email: ' . $r['data']['with_email'] . ' (counting is free).');
            else flash('Count failed: ' . $r['error'], 'err');
        }
    } elseif ($act === 'delete') {
        q('DELETE FROM lead_sources WHERE id=?', [(int)post('id')]);
        flash('Source deleted (imported contacts are kept).');
    }
    redirect('/sources');
}

$edit = null;
if ($a1 === 'new') $edit = ['id' => 0, 'name' => '', 'query' => 'country=US&website=no_real', 'campaign_id' => 0, 'list_id' => 0, 'daily_cap' => 50, 'interval_min' => 60, 'active' => 1];
elseif ($id) $edit = row('SELECT * FROM lead_sources WHERE id=?', [$id]);
$hookKey = cfg('webhook_key');
ob_start();
if ($edit): ?>
<form method="post" class="panel"><?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= $edit['id'] ?>">
    <label>Source name<input name="name" value="<?= e($edit['name']) ?>" placeholder="Austin dentists without a website" required></label>
    <label>TierOneLeads filters (URL query format)
        <input name="query" value="<?= e($edit['query']) ?>" placeholder="country=US&city=Austin&category=Dental Clinic&website=no_real" required></label>
    <p class="muted small">Filters: <code>country</code> (2-letter), <code>city</code>, <code>category</code>, <code>group</code>, <code>website</code> (<code>no_real</code>, <code>none</code>, <code>social</code>, <code>real</code>), <code>phone</code> (<code>has</code>/<code>no</code>), <code>minConfidence</code> (0–1), <code>q</code>.
        Only leads <strong>with an email</strong> that you haven't pulled before are fetched, so nothing is charged twice.</p>
    <div class="row"><label>Auto-enroll into campaign<select name="campaign_id"><option value="0">— none (just add to a list) —</option><?= opts($campNames, $edit['campaign_id']) ?></select></label>
        <label>…or just add to list<select name="list_id"><option value="0">—</option><?= opts($listNames, $edit['list_id']) ?></select></label></div>
    <div class="row"><label>Max leads pulled per day<input type="number" name="daily_cap" min="1" value="<?= (int)$edit['daily_cap'] ?>"></label>
        <label>Check for new leads every (minutes)<input type="number" name="interval_min" min="5" value="<?= (int)$edit['interval_min'] ?>"></label></div>
    <label class="chk"><input type="checkbox" name="active" <?= $edit['active'] ? 'checked' : '' ?>> Active (pulled automatically by the cron job)</label>
    <button class="btn">Save source</button> <a class="btn ghost" href="<?= e(url('/sources')) ?>">Cancel</a>
</form>
<?php else:
$list = rows('SELECT * FROM lead_sources ORDER BY id DESC'); ?>
<div class="panel"><h3>TierOneLeads connection</h3>
    <form method="post" class="row"><?= csrf_field() ?><input type="hidden" name="action" value="connection">
        <label>API base URL<input name="tol_base" value="<?= e(setting('tol_base')) ?>"></label>
        <label>API key <span class="muted"><?= setting('tol_key') !== '' ? '(saved — leave blank to keep)' : '(tol_…)' ?></span><input type="password" name="tol_key" autocomplete="off" placeholder="tol_…"></label>
        <label>&nbsp;<button class="btn">Save</button></label></form>
    <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="test"><button class="btn ghost">Test connection &amp; show allowance</button></form>
    <p class="muted small">Create the key in TierOneLeads → Account → API (Agency plan). Leads can also be pushed to <code>POST <?= e(abs_url('/hook/leads?key=' . $hookKey . '&source=ID')) ?></code> as <code>{"leads":[{"email":"…","name":"…"}]}</code>.</p></div>
<p><a class="btn" href="<?= e(url('/sources/new')) ?>">New lead source</a></p>
<table class="tbl"><tr><th>Source</th><th>Filters</th><th>Target</th><th>Today / cap</th><th>Total</th><th>Last pull</th><th></th></tr>
<?php foreach ($list as $s): $today = $s['pulled_date'] === fdt(now(), 'Y-m-d') ? $s['pulled_today'] : 0; ?><tr>
    <td><a href="<?= e(url('/sources/' . $s['id'])) ?>"><?= e($s['name']) ?></a><?= $s['active'] ? '' : ' ' . badge('paused') ?></td>
    <td class="small"><code><?= e($s['query']) ?></code></td>
    <td><?= $s['campaign_id'] ? 'Campaign: ' . e($campNames[$s['campaign_id']] ?? '?') : 'List: ' . e($listNames[$s['list_id']] ?? '?') ?></td>
    <td><?= $today ?> / <?= $s['daily_cap'] ?></td><td><?= $s['total_pulled'] ?></td>
    <td class="small"><?= $s['last_pull_at'] ? e(fdt($s['last_pull_at'])) . '<br><span class="muted">' . e($s['last_result']) . '</span>' : '—' ?></td>
    <td><form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $s['id'] ?>">
        <button class="btn sm" name="action" value="pull">Pull now</button><button class="btn sm ghost" name="action" value="count">Count</button>
        <button class="btn sm danger" name="action" value="delete" data-confirm-btn>Delete</button></form></td></tr>
<?php endforeach; if (!$list): ?><tr><td colspan="7" class="muted">No sources yet. Create one, point it at a campaign, and leads will flow in automatically.</td></tr><?php endif; ?></table>
<?php endif;
layout('Lead sources', 'sources');
