<?php
// Mailbox: Gmail-style mailbox. Conversations = one per person; filters, folders, bulk actions, open tracking.
$RM = !empty($REPLIES);                 // Replies page = same mailbox, only people who wrote back
$base = $RM ? '/replies' : '/inbox';
$act = $parts[1] ?? '';
$back = (string)($_POST['back'] ?? '');
$back = preg_match('/^\?[A-Za-z0-9_=&%.\-+@]*$/', $back) ? $back : '';

if (is_post()) {
    if ($act === 'reply') {
        $email = strtolower(post('email'));
        $hadReply = (bool)val('SELECT 1 FROM inbox WHERE from_email=? LIMIT 1', [$email]);
        $r = send_in_thread($email, post('subject'), (string)($_POST['body'] ?? ''), ['track_opens' => isset($_POST['track'])]);
        if ($r['ok']) flash($hadReply ? 'Reply sent.' : 'Follow-up sent.'); else flash($r['error'], 'err');
        redirect($base . ($back ?: '?e=' . rawurlencode($email)));
    }
    if ($act === 'bulk') {
        $one = post('one');
        if ($one !== '' && strpos($one, ':') !== false) { list($do, $em) = explode(':', $one, 2); $emails = [$em]; }
        else {
            $emails = (array)($_POST['emails'] ?? []);
            $do = post('do');
            if ($do === 'move') $do = post('move_to');
            if ($do === 'tag') $do = post('tag_to');
        }
        $emails = array_values(array_unique(array_filter(array_map(function ($x) { return strtolower(trim((string)$x)); }, $emails), 'valid_email')));
        if (!$emails) { flash('Select at least one conversation first.', 'warn'); redirect($base . $back); }
        $n = count($emails); $in = implode(',', array_fill(0, $n, '?')); $msg = '';
        switch (true) {
            case $do === 'read':    q("UPDATE inbox SET is_read=1 WHERE from_email IN ($in)", $emails); $msg = 'Marked as read.'; break;
            case $do === 'unread':  q("UPDATE inbox SET is_read=0 WHERE from_email IN ($in)", $emails); $msg = 'Marked as unread.'; break;
            case $do === 'star':    conv_meta_set($emails, ['starred' => 1]); $msg = 'Starred.'; break;
            case $do === 'unstar':  conv_meta_set($emails, ['starred' => 0]); $msg = 'Star removed.'; break;
            case $do === 'archive': conv_meta_set($emails, ['archived' => 1, 'trashed' => 0]); $msg = 'Archived.'; break;
            case $do === 'inbox':   conv_meta_set($emails, ['archived' => 0, 'trashed' => 0, 'folder_id' => 0]); $msg = 'Moved to Inbox.'; break;
            case $do === 'trash':   conv_meta_set($emails, ['trashed' => 1]); $msg = 'Moved to Trash. You can restore it from Trash.'; break;
            case $do === 'restore': conv_meta_set($emails, ['trashed' => 0]); $msg = 'Restored.'; break;
            case $do === 'block':   foreach ($emails as $e) block_email($e, 'unsubscribed', 'manual'); $msg = 'Moved to Unsubscribes. They will never be emailed again.'; break;
            case (bool)preg_match('/^f(\d+)$/', $do, $m):
                $fd = (int)$m[1]; $fname = all_folders()[$fd]['name'] ?? null;
                if ($fname !== null) { conv_meta_set($emails, ['folder_id' => $fd, 'archived' => 0, 'trashed' => 0]); $msg = 'Moved to ' . $fname . '.'; }
                break;
            case (bool)preg_match('/^(add|remove):(\d+)$/', $do, $m):
                $tid = (int)$m[2]; $tname = all_tags()[$tid]['name'] ?? null;
                if ($tname === null) break;
                if ($m[1] === 'add') { q("INSERT IGNORE INTO message_tags (message_id, tag_id) SELECT id, ? FROM messages WHERE email IN ($in)", array_merge([$tid], $emails)); $msg = 'Added to ' . $tname . '.'; }
                else { q("DELETE mt FROM message_tags mt JOIN messages m ON m.id=mt.message_id WHERE mt.tag_id=? AND m.email IN ($in)", array_merge([$tid], $emails)); $msg = 'Removed from ' . $tname . '.'; }
                break;
            case $do === 'delete_forever':
                $gone = array_column(rows("SELECT email FROM conv_meta WHERE trashed=1 AND email IN ($in)", $emails), 'email');
                if ($gone) {
                    $g = implode(',', array_fill(0, count($gone), '?'));
                    q("DELETE mt FROM message_tags mt JOIN messages m ON m.id=mt.message_id WHERE m.email IN ($g)", $gone);
                    q("DELETE FROM messages WHERE email IN ($g)", $gone);
                    q("DELETE FROM inbox WHERE from_email IN ($g)", $gone);
                    q("DELETE FROM conv_meta WHERE email IN ($g)", $gone);
                    $msg = count($gone) . ' conversation' . (count($gone) === 1 ? '' : 's') . ' permanently deleted.';
                } else $msg = 'Only conversations already in Trash can be deleted permanently.';
                break;
        }
        flash($msg ?: 'Nothing changed.', $msg ? 'ok' : 'warn');
        redirect($base . $back);
    }
    redirect($base);
}

// ---------------- filters ----------------
$defBox = $RM ? 'all' : 'inbox';
$box = (string)($_GET['box'] ?? $defBox);
if (!in_array($box, ['inbox', 'starred', 'archive', 'trash', 'all', 'other'], true) && !preg_match('/^f\d+$/', $box)) $box = $defBox;
if (preg_match('/^f(\d+)$/', $box, $bm) && !isset(all_folders()[(int)$bm[1]])) $box = 'inbox';
$st = in_array($_GET['s'] ?? '', $RM ? ['unread', 'needs', 'due'] : ['unread', 'replied', 'awaiting', 'bounced'], true) ? $_GET['s'] : '';
$stages = lead_stages();
$GLOBALS['rmSortQ'] = $RM && in_array($_GET['sort'] ?? '', ['waiting', 'reminder', 'name'], true) ? $_GET['sort'] : '';
$lf = $RM && isset($stages[$_GET['ls'] ?? '']) ? $_GET['ls'] : '';
$today = (new DateTime('now', tz()))->format('Y-m-d');
$tf = (string)($_GET['t'] ?? '');
if ($tf !== 'none' && !isset(all_tags()[(int)$tf])) $tf = '';
$of = in_array($_GET['o'] ?? '', ['opened', 'unopened', 'hot', 'clicked'], true) ? $_GET['o'] : '';
$search = strtolower(trim((string)($_GET['q'] ?? '')));
$link = function ($over = []) use ($box, $st, $tf, $of, $search, $lf, $defBox, $base) {
    $p = array_merge(['box' => $box === $defBox ? '' : $box, 's' => $st, 't' => $tf, 'o' => $of, 'ls' => $lf, 'sort' => $GLOBALS['rmSortQ'] ?? '', 'q' => $search], $over);
    $p = array_filter($p, function ($v) use ($defBox) { return $v !== '' && $v !== null && $v !== $defBox; });
    return url($base . ($p ? '?' . http_build_query($p) : ''));
};
$here = function ($over = []) use ($link) { $u = $link($over); $i = strpos($u, '?'); return $i === false ? '' : substr($u, $i); };

$names = [];
foreach (rows('SELECT email, first_name, last_name, company FROM contacts ORDER BY id') as $r) $names[$r['email']] = $r;
$label = function ($email) use ($names) {
    $n = isset($names[$email]) ? trim($names[$email]['first_name'] . ' ' . $names[$email]['last_name']) : '';
    if ($n === '') { $in = row('SELECT from_name FROM inbox WHERE from_email=? AND from_name<>? LIMIT 1', [$email, '']); $n = $in ? $in['from_name'] : ''; }
    return $n !== '' ? $n : $email;
};

$all = conversations();
$rmSort = $RM && in_array($_GET['sort'] ?? '', ['waiting', 'reminder', 'name'], true) ? $_GET['sort'] : '';
if ($RM) {
    $emailed = 0; foreach ($all as $c) if ($c['sent_ok'] > 0) $emailed++;
    $all = array_filter($all, function ($c) { return $c['n_in'] > 0; });
    // headline numbers (people who replied, not in Trash)
    $firstIn = [];
    foreach (rows("SELECT from_email, MIN(received_at) f FROM inbox WHERE matched=1 AND kind='reply' GROUP BY from_email") as $r) $firstIn[$r['from_email']] = $r['f'];
    $kp = ['leads' => 0, 'from_emailed' => 0, 'needs' => 0, 'warm' => 0, 'interested' => 0, 'meeting' => 0, 'won' => 0]; $rt = [];
    foreach ($all as $c) {
        if ($c['trashed']) continue;
        $kp['leads']++; if ($c['sent_ok'] > 0) $kp['from_emailed']++; if ($c['needs']) $kp['needs']++;
        if (in_array($c['stage'], ['interested', 'meeting', 'won'], true)) $kp['warm']++;
        if (isset($kp[$c['stage']])) $kp[$c['stage']]++;
        $fi = $firstIn[$c['email']] ?? null;
        if ($c['first_out'] && $fi && $fi > $c['first_out']) $rt[] = (strtotime($fi) - strtotime($c['first_out'])) / 3600;
    }
    sort($rt); $medH = $rt ? $rt[intdiv(count($rt), 2)] : null;
}
$fmtH = function ($h) { if ($h === null) return '—'; if ($h < 1) return max(1, round($h * 60)) . ' min'; if ($h < 48) return round($h, 1) . ' h'; return round($h / 24, 1) . ' days'; };
$inBox = function ($c, $b) {
    if ($b === 'trash') return $c['trashed'];
    if ($c['trashed']) return false;
    if ($b === 'all') return true;
    if ($b === 'starred') return $c['starred'];
    if ($b === 'archive') return $c['archived'];
    if (preg_match('/^f(\d+)$/', $b, $m)) return !$c['archived'] && $c['folder_id'] === (int)$m[1];
    return !$c['archived'] && $c['folder_id'] === 0; // inbox
};
$boxCount = function ($b) use ($all, $inBox) { $n = 0; foreach ($all as $c) if ($inBox($c, $b)) $n++; return $n; };
$otherUnread = (int)val("SELECT COUNT(DISTINCT from_email) FROM inbox WHERE (matched=0 OR kind='auto') AND is_read=0");

if ($box === 'other') {
    $list = [];
    foreach (rows("SELECT from_email AS email, MAX(received_at) AS last_at, SUM(is_read=0) AS unread FROM inbox WHERE matched=0 OR kind='auto' GROUP BY from_email ORDER BY last_at DESC LIMIT 200") as $r)
        $list[$r['email']] = ['email' => $r['email'], 'last_at' => $r['last_at'], 'unread' => (int)$r['unread'], 'status' => 'other', 'tags' => [], 'starred' => false, 'trashed' => false, 'archived' => false, 'opens' => 0, 'opened' => false, 'n_out' => 0];
    $boxList = $list;
} else {
    $boxList = array_filter($all, function ($c) use ($inBox, $box) { return $inBox($c, $box); });
}
$cnt = ['' => count($boxList), 'unread' => 0, 'replied' => 0, 'awaiting' => 0, 'bounced' => 0, 'needs' => 0, 'due' => 0];
foreach ($boxList as $c) { if ($c['unread'] > 0) $cnt['unread']++; if (isset($cnt[$c['status']])) $cnt[$c['status']]++; if (!empty($c['needs'])) $cnt['needs']++; if (!empty($c['remind_on']) && $c['remind_on'] <= $today) $cnt['due']++; }
$list = array_filter($boxList, function ($c) use ($st, $tf, $of, $search, $names, $lf, $today) {
    if ($st === 'unread' && $c['unread'] <= 0) return false;
    if ($st === 'needs' && empty($c['needs'])) return false;
    if ($st === 'due' && !(!empty($c['remind_on']) && $c['remind_on'] <= $today)) return false;
    if ($st !== '' && !in_array($st, ['unread', 'needs', 'due'], true) && $c['status'] !== $st) return false;
    if ($lf !== '' && ($c['stage'] ?? 'new') !== $lf) return false;
    if ($tf === 'none' && $c['tags']) return false;
    if ($tf !== '' && $tf !== 'none' && !in_array((int)$tf, $c['tags'], true)) return false;
    if ($of === 'opened' && !$c['opened']) return false;
    if ($of === 'hot' && !($c['opened'] && $c['status'] === 'awaiting')) return false;
    if ($of === 'clicked' && empty($c['clicked'])) return false;
    if ($of === 'unopened' && ($c['opened'] || $c['n_out'] === 0)) return false;
    if ($search !== '') {
        $n = $names[$c['email']] ?? null;
        if (strpos($c['email'], $search) === false && strpos(strtolower($c['note'] ?? ''), $search) === false && !($n && strpos(strtolower($n['first_name'] . ' ' . $n['last_name'] . ' ' . $n['company']), $search) !== false)) return false;
    }
    return true;
});
if ($rmSort !== '') uasort($list, function ($a, $b) use ($rmSort, $label) {
    if ($rmSort === 'waiting') return [!$b['needs'], (string)$a['last_in']] <=> [!$a['needs'], (string)$b['last_in']];
    if ($rmSort === 'reminder') return [$a['remind_on'] === null, (string)$a['remind_on']] <=> [$b['remind_on'] === null, (string)$b['remind_on']];
    return strcasecmp($label($a['email']), $label($b['email']));
});
$total = count($list);
if ($RM && ($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="replied-leads-' . $today . '.csv"');
    $o = fopen('php://output', 'w');
    fputcsv($o, ['email', 'name', 'company', 'stage', 'starred', 'needs_reply', 'replies', 'last_reply', 'campaigns', 'reminder', 'note']);
    foreach ($list as $c) { $n = $names[$c['email']] ?? null; fputcsv($o, array_map('csv_safe', [$c['email'], $label($c['email']), $n ? $n['company'] : '', $stages[$c['stage']][0] ?? '', $c['starred'] ? 'yes' : '', !empty($c['needs']) ? 'yes' : '',
        $c['n_in'], $c['last_in'], implode('; ', array_map(function ($t) { return all_tags()[$t]['name'] ?? ''; }, $c['tags'])), $c['remind_on'], $c['note']])); }
    exit;
}
$list = array_slice($list, 0, 200, true);

// ---------------- selected conversation ----------------
$explicit = trim((string)($_GET['e'] ?? '')) !== '';
$sel = strtolower(trim((string)($_GET['e'] ?? '')));
if ($sel === '' && $list) $sel = array_key_first($list);
$thread = []; $lastIn = null; $firstSubject = '';
if ($sel !== '') {
    foreach (rows('SELECT * FROM inbox WHERE from_email=? ORDER BY received_at', [$sel]) as $m)
        $thread[] = ['dir' => 'in', 'at' => $m['received_at'], 'subject' => $m['subject'], 'body' => $m['body_text'], 'name' => $m['from_name'] ?: $m['from_email'], 'auto' => $m['kind'] === 'auto'];
    $outs = rows("SELECT * FROM messages WHERE email=? AND status<>'queued' ORDER BY sent_at", [$sel]);
    $mtags = [];
    if ($outs) { $ids = array_column($outs, 'id'); foreach (rows('SELECT message_id, tag_id FROM message_tags WHERE message_id IN (' . implode(',', array_map('intval', $ids)) . ')') as $r) $mtags[(int)$r['message_id']][] = (int)$r['tag_id']; }
    foreach ($outs as $m) {
        if ($firstSubject === '') $firstSubject = $m['subject'];
        $thread[] = ['dir' => 'out', 'at' => $m['sent_at'], 'subject' => $m['subject'], 'body' => $m['body_text'], 'name' => 'You', 'auto' => false, 'status' => $m['status'],
                     'error' => $m['error'], 'opens' => (int)$m['opens'], 'clicks' => (int)$m['clicks'], 'first_click' => $m['first_click_at'], 'first_open' => $m['first_open_at'], 'last_open' => $m['last_open_at'], 'tags' => $mtags[(int)$m['id']] ?? []];
    }
    usort($thread, function ($a, $b) { return strcmp($a['at'], $b['at']); });
    $lastIn = row('SELECT * FROM inbox WHERE from_email=? ORDER BY received_at DESC LIMIT 1', [$sel]);
    if ($firstSubject === '' && $lastIn) $firstSubject = $lastIn['subject'];
    q('UPDATE inbox SET is_read=1 WHERE from_email=? AND is_read=0', [$sel]);
}
$selConv = $all[$sel] ?? ($list[$sel] ?? null);
$replySubject = $firstSubject !== '' ? 'Re: ' . preg_replace('/^(re:\s*)+/i', '', $firstSubject) : '';
$isUnsub = $sel !== '' && suppressed($sel);
$connected = setting('imap_on') === '1' && setting('imap_user') !== '';
$lastLine = function ($email) {
    $o = row("SELECT subject, sent_at AS t FROM messages WHERE email=? AND status<>'queued' ORDER BY sent_at DESC LIMIT 1", [$email]);
    $i = row('SELECT subject, body_text, received_at AS t FROM inbox WHERE from_email=? ORDER BY received_at DESC LIMIT 1', [$email]);
    if ($i && (!$o || $i['t'] >= $o['t'])) return [$i['subject'], preg_replace('/\s+/', ' ', (string)$i['body_text'])];
    return [$o ? $o['subject'] : '', $o ? 'You: ' . $o['subject'] : ''];
};
$boxes = ['inbox' => ['Inbox', 'inbox'], 'starred' => ['Starred', 'star'], 'archive' => ['Archive', 'archive'], 'trash' => ['Trash', 'trash'], 'all' => ['All mail', 'list']];
foreach (all_folders() as $fid => $fo) $boxes['f' . $fid] = [$fo['name'], 'folder'];
$boxes['other'] = ['Other mail', 'mail'];
$segs = $RM ? ['' => 'All', 'needs' => 'Needs reply', 'unread' => 'Unread'] + ($cnt['due'] || $st === 'due' ? ['due' => 'Reminders'] : []) : ['' => 'All', 'unread' => 'Unread', 'replied' => 'Replied', 'awaiting' => 'Awaiting'];
$active = [];
if ($tf !== '') $active['t'] = 'Campaign: ' . ($tf === 'none' ? 'none' : all_tags()[(int)$tf]['name']);
if ($lf !== '') $active['ls'] = 'Stage: ' . $stages[$lf][0];
if ($of !== '') $active['o'] = ['opened' => 'Opened', 'unopened' => 'Not opened', 'hot' => 'Opened, no reply', 'clicked' => 'Clicked a link'][$of];
if ($search !== '') $active['q'] = '“' . $search . '”';
$GLOBALS['headRight'] = $RM ? '<a class="btn ghost" href="' . e($link(['export' => 'csv'])) . '">' . icon('file', 16) . 'Export CSV</a>' : '';
ob_start(); ?>
<?php if (!$connected): ?><div class="flash warn">Replies won't show here until you connect your reply mailbox in <a href="<?= e(url('/settings#replies')) ?>">Settings → Reply mailbox</a>.</div><?php endif; ?>
<?php if ($RM): ?>
<div class="rl-strip">
    <div class="rls"><span class="k">Replied leads</span><b><?= $kp['leads'] ?></b><span class="muted small"><?= pct($kp['from_emailed'], $emailed) ?> of <?= $emailed ?> emailed</span></div>
    <a class="rls<?= $st === 'needs' ? ' on' : '' ?>" href="<?= e($link(['s' => $st === 'needs' ? '' : 'needs', 'e' => null])) ?>"><span class="k">Needs your reply</span><b class="<?= $kp['needs'] ? 'hot' : '' ?>"><?= $kp['needs'] ?></b><span class="muted small">They wrote last</span></a>
    <a class="rls<?= $lf === 'interested' ? ' on' : '' ?>" href="<?= e($link(['ls' => $lf === 'interested' ? '' : 'interested'])) ?>"><span class="k">Warm leads</span><b><?= $kp['warm'] ?></b><span class="muted small"><?= $kp['interested'] ?> interested · <?= $kp['meeting'] ?> meeting</span></a>
    <a class="rls<?= $lf === 'won' ? ' on' : '' ?>" href="<?= e($link(['ls' => $lf === 'won' ? '' : 'won'])) ?>"><span class="k">Won</span><b><?= $kp['won'] ?></b><span class="muted small"><?= pct($kp['won'], $kp['leads']) ?> of replies</span></a>
    <div class="rls"><span class="k">Typical time to reply</span><b><?= e($fmtH($medH)) ?></b><span class="muted small">From your first email</span></div>
</div>
<?php if ($cnt['due'] && $st !== 'due'): ?><a class="flash warn rl-due" href="<?= e($link(['s' => 'due'])) ?>"><?= icon('bell', 16) ?><span><b><?= $cnt['due'] ?> reminder<?= $cnt['due'] === 1 ? '' : 's' ?> due</b> — leads you planned to get back to. Show them →</span></a><?php endif; ?>
<?php endif; ?>
<?php $lw = (int)($_COOKIE['lw'] ?? 0); if ($lw < 260 || $lw > 720) $lw = 0; ?>
<div class="mail mail2<?= $explicit ? ' has-sel' : '' ?>" data-mail<?= $lw ? ' style="--list-w:' . $lw . 'px"' : '' ?>>
    <aside class="mail-list" aria-label="Conversations">
        <div class="ml-top">
            <a class="btn ml-write" href="<?= e(url('/compose')) ?>"><?= icon('pen', 16) ?>Write email</a>
            <form method="get" class="ml-search" role="search"><?php foreach (['box' => $box === $defBox ? '' : $box, 's' => $st, 't' => $tf, 'o' => $of, 'ls' => $lf, 'sort' => $rmSort] as $k => $v) if ($v !== '') echo '<input type="hidden" name="' . $k . '" value="' . e($v) . '">'; ?>
                <label class="sr-only" for="mlq">Search conversations</label>
                <input id="mlq" type="search" name="q" value="<?= e($search) ?>" placeholder="Search name, email, company"><button class="iconbtn" aria-label="Search"><?= icon('search') ?></button></form>
        </div>
        <nav class="seg" aria-label="Status">
            <?php foreach ($segs as $k => $t): ?><a href="<?= e($link(['s' => $k, 'box' => $box === 'starred' ? '' : $box])) ?>" class="<?= $st === $k && $box !== 'starred' ? 'on' : '' ?>" <?= $st === $k ? 'aria-current="page"' : '' ?>><?= e($t) ?><?php if ($k !== '' && $cnt[$k] && $box !== 'starred'): ?> <span class="segn<?= $k === 'needs' ? ' hot' : '' ?>"><?= $cnt[$k] ?></span><?php endif; ?></a><?php endforeach; ?>
            <?php $nStar = $boxCount('starred'); ?><a href="<?= e($link(['box' => $box === 'starred' ? '' : 'starred', 's' => ''])) ?>" class="seg-star<?= $box === 'starred' ? ' on' : '' ?>" <?= $box === 'starred' ? 'aria-current="page"' : '' ?> title="Conversations you starred"><?= icon('star', 14) ?>Starred<?php if ($nStar): ?> <span class="segn"><?= $nStar ?></span><?php endif; ?></a>
        </nav>
        <form method="get" class="ml-filters" data-autosubmit>
            <?php if ($st !== ''): ?><input type="hidden" name="s" value="<?= e($st) ?>"><?php endif; ?><?php if ($RM && $box === $defBox): ?><input type="hidden" name="box" value=""><?php endif; ?><?php if ($search !== ''): ?><input type="hidden" name="q" value="<?= e($search) ?>"><?php endif; ?>
            <label><span class="sr-only">Folder</span><select name="box" aria-label="Folder">
                <?php foreach ($boxes as $k => $b): $n = $k === 'other' ? $otherUnread : $boxCount($k); ?><option value="<?= e($k === 'inbox' ? '' : $k) ?>" <?= $box === $k ? 'selected' : '' ?>><?= e($b[0]) ?><?= $n ? ' (' . $n . ')' : '' ?></option><?php endforeach; ?></select></label>
            <label><span class="sr-only">Campaign</span><select name="t" aria-label="Campaign">
                <option value="">All campaigns</option><?php foreach (all_tags() as $tid => $t): ?><option value="<?= $tid ?>" <?= (string)$tf === (string)$tid ? 'selected' : '' ?>><?= e($t['name']) ?></option><?php endforeach; ?><option value="none" <?= $tf === 'none' ? 'selected' : '' ?>>No campaign</option></select></label>
            <?php if ($RM): ?><label><span class="sr-only">Lead stage</span><select name="ls" aria-label="Lead stage"><option value="">Any stage</option><?php foreach ($stages as $k => $s): ?><option value="<?= $k ?>" <?= $lf === $k ? 'selected' : '' ?>><?= e($s[0]) ?></option><?php endforeach; ?></select></label>
            <label><span class="sr-only">Sort</span><select name="sort" aria-label="Sort"><option value="">Newest first</option><option value="waiting" <?= $rmSort === 'waiting' ? 'selected' : '' ?>>Waiting longest for me</option><option value="reminder" <?= $rmSort === 'reminder' ? 'selected' : '' ?>>Reminder date</option><option value="name" <?= $rmSort === 'name' ? 'selected' : '' ?>>Name A–Z</option></select></label>
            <?php else: ?><label><span class="sr-only">Opens</span><select name="o" aria-label="Opens">
                <option value="">Any opens</option><option value="opened" <?= $of === 'opened' ? 'selected' : '' ?>>Opened</option><option value="unopened" <?= $of === 'unopened' ? 'selected' : '' ?>>Not opened</option><option value="hot" <?= $of === 'hot' ? 'selected' : '' ?>>Opened, no reply</option><option value="clicked" <?= $of === 'clicked' ? 'selected' : '' ?>>Clicked a link</option></select></label><?php endif; ?>
            <noscript><button class="btn ghost sm">Apply</button></noscript>
        </form>
        <?php if ($active): ?><div class="chips-active" aria-label="Active filters">
            <?php foreach ($active as $k => $t): ?><a class="fchip" href="<?= e($link([$k => ''])) ?>" aria-label="Remove filter <?= e($t) ?>"><?= e($t) ?> <span aria-hidden="true">×</span></a><?php endforeach; ?>
            <a class="fchip clear" href="<?= e($link(['t' => '', 'o' => '', 'q' => ''])) ?>">Clear all</a></div><?php endif; ?>

        <form method="post" action="<?= e(url($base . '/bulk')) ?>" class="bulk" id="bulkform" data-bulk><?= csrf_field() ?>
            <input type="hidden" name="back" value="<?= e($here()) ?>">
            <div class="bulkbar">
                <label class="selall"><input type="checkbox" data-selall aria-label="Select all conversations"><span data-selcount><?= $total ?> conversation<?= $total === 1 ? '' : 's' ?></span></label>
                <div class="bulk-actions" data-bulkactions hidden>
                    <?php if ($box === 'trash'): ?>
                        <button class="btn ghost sm" name="do" value="restore">Restore</button>
                        <button class="btn danger sm" name="do" value="delete_forever" data-confirm-btn="Permanently delete the selected conversations? This cannot be undone.">Delete forever</button>
                    <?php else: ?>
                        <button class="btn ghost sm" name="do" value="read">Mark read</button>
                        <button class="btn ghost sm" name="do" value="unread">Unread</button>
                        <?php if ($box !== 'other'): ?>
                        <button class="btn ghost sm" name="do" value="star"><?= icon('star', 14) ?>Star</button>
                        <?php if ($box === 'archive'): ?><button class="btn ghost sm" name="do" value="inbox">Move to Inbox</button><?php else: ?><button class="btn ghost sm" name="do" value="archive"><?= icon('archive', 14) ?>Archive</button><?php endif; ?>
                        <span class="inlinesel"><label class="sr-only" for="mvto">Move to folder</label><select id="mvto" name="move_to"><option value="inbox">Inbox</option><?php foreach (all_folders() as $fid => $fo): ?><option value="f<?= $fid ?>"><?= e($fo['name']) ?></option><?php endforeach; ?></select><button class="btn ghost sm" name="do" value="move"><?= icon('folder', 14) ?>Move</button></span>
                        <?php if (all_tags()): ?><span class="inlinesel"><label class="sr-only" for="tgto">Campaign</label><select id="tgto" name="tag_to"><?php foreach (all_tags() as $tid => $t): ?><option value="add:<?= $tid ?>">Add to <?= e($t['name']) ?></option><?php endforeach; ?><?php foreach (all_tags() as $tid => $t): ?><option value="remove:<?= $tid ?>">Remove from <?= e($t['name']) ?></option><?php endforeach; ?></select><button class="btn ghost sm" name="do" value="tag"><?= icon('tag', 14) ?>Apply</button></span><?php endif; ?>
                        <button class="btn danger sm" name="do" value="trash"><?= icon('trash', 14) ?>Delete</button>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>
            <ul class="convlist">
            <?php foreach ($list as $c): list($subj, $snip) = $lastLine($c['email']); $on = $c['email'] === $sel; $nm = $label($c['email']); $unread = $c['unread'] && !$on; ?>
                <li class="crow<?= $on ? ' on' : '' ?><?= $unread ? ' unread' : '' ?>">
                    <label class="cselw"><input type="checkbox" name="emails[]" value="<?= e($c['email']) ?>" class="csel"><span class="sr-only">Select <?= e($nm) ?></span></label>
                    <a class="conv" href="<?= e($link(['e' => $c['email']])) ?>" <?= $on ? 'aria-current="true"' : '' ?>>
                        <span class="avatar sm" aria-hidden="true"><?= e(strtoupper(substr($nm, 0, 1))) ?></span>
                        <span class="conv-main">
                            <span class="conv-top"><b><?= e($nm) ?></b><time datetime="<?= e($c['last_at']) ?>"><?= e(ago($c['last_at'])) ?></time></span>
                            <span class="conv-sub"><?= e($subj ?: '(no subject)') ?></span>
                            <span class="conv-snip"><?= e(mb_substr($snip, 0, 90)) ?></span>
                            <span class="conv-chips">
                                <?php if ($RM): ?><?php if (!empty($c['needs'])): ?><span class="flag hot"><?= icon('reply', 12) ?>Needs reply</span><?php endif; ?><span class="stagechip"><span class="sdot s-<?= e($c['stage']) ?>" aria-hidden="true"></span><?= e($stages[$c['stage']][0] ?? 'New reply') ?></span><?php if (!empty($c['remind_on'])): ?><span class="stagechip<?= $c['remind_on'] <= $today ? ' due' : '' ?>"><?= icon('bell', 12) ?><?= e(date('j M', strtotime($c['remind_on']))) ?></span><?php endif; ?>
                                <?php elseif ($c['status'] !== 'other'): ?><?= badge($c['status']) ?><?php endif; ?>
                                <?php if ($c['opened']): ?><span class="opened" title="Opened <?= (int)$c['opens'] ?> time<?= $c['opens'] == 1 ? '' : 's' ?>"><?= icon('eye', 13) ?><?= (int)$c['opens'] ?><span class="sr-only"> opens</span></span><?php endif; ?>
                                <?php if (!empty($c['clicked'])): ?><span class="clicked" title="Clicked a link <?= (int)$c['clicks'] ?> time<?= $c['clicks'] == 1 ? '' : 's' ?>"><?= icon('link', 13) ?><?= (int)$c['clicks'] ?><span class="sr-only"> clicks</span></span><?php endif; ?>
                                <?php foreach ($c['tags'] as $tid) if (isset(all_tags()[$tid])) echo tag_chip(all_tags()[$tid]); ?>
                                <?php if ($unread): ?><span class="sr-only">Unread</span><?php endif; ?>
                            </span>
                        </span>
                    </a>
                    <?php if ($box !== 'other'): ?><button class="starbtn<?= $c['starred'] ? ' on' : '' ?>" name="one" value="<?= $c['starred'] ? 'unstar' : 'star' ?>:<?= e($c['email']) ?>" aria-label="<?= $c['starred'] ? 'Remove star from' : 'Star' ?> <?= e($nm) ?>" aria-pressed="<?= $c['starred'] ? 'true' : 'false' ?>"><?= icon('star', 18) ?></button><?php endif; ?>
                </li>
            <?php endforeach; ?>
            </ul>
            <?php if (!$list): ?><p class="muted empty"><?= $active || $st !== '' ? 'No conversations match these filters.' : ($RM ? 'No replies yet. When someone answers one of your emails, they show up here.' : ($box === 'inbox' ? 'Nothing here yet. Use “Write email” to send your first one.' : 'This folder is empty.')) ?></p><?php endif; ?>
            <?php if ($total > 200): ?><p class="muted small empty">Showing the latest 200 of <?= $total ?>. Use filters or search to narrow down.</p><?php endif; ?>
        </form>
    </aside>
    <div class="mail-split" data-split role="separator" tabindex="0" aria-orientation="vertical" aria-label="Resize conversation list"
         aria-valuemin="260" aria-valuemax="720" aria-valuenow="<?= $lw ?: 380 ?>" title="Drag to resize · double-click to reset"></div>

    <section class="mail-thread" aria-label="Conversation">
        <?php if ($sel === '' || !$thread): ?>
            <div class="empty-thread"><span class="tile t-blue"><?= icon('message', 22) ?></span><p>Select a conversation</p></div>
        <?php else: $c0 = $names[$sel] ?? null; $who = $label($sel); $isTrash = $selConv && !empty($selConv['trashed']); $isArch = $selConv && !empty($selConv['archived']); $starred = $selConv && !empty($selConv['starred']); $backSel = $here(['e' => $sel]); ?>
            <header class="rp-head">
                <a class="back-link only-sm" href="<?= e($link()) ?>"><?= icon('arrow-left', 18) ?>All conversations</a>
                <div class="rp-who"><span class="avatar lg" aria-hidden="true"><?= e(strtoupper(substr($who, 0, 1))) ?></span>
                    <div><h2><?= e($who) ?></h2><p><?= e($sel) ?><?= $c0 && $c0['company'] ? ' · ' . e($c0['company']) : '' ?></p></div></div>
                <div class="rp-side">
                    <time class="muted small"><?= e(fdt($selConv['last_at'] ?? '', 'j F Y, H:i')) ?></time>
                    <div class="rp-actions">
                        <?php if (!$isUnsub): ?><a class="btn ghost sm" href="#reply"><?= icon('reply', 14) ?><?= $lastIn ? 'Reply' : 'Follow up' ?></a><?php endif; ?>
                        <?php if ($box !== 'other'): ?>
                        <form method="post" action="<?= e(url($base . '/bulk')) ?>"><?= csrf_field() ?><input type="hidden" name="back" value="<?= e($backSel) ?>">
                            <button class="btn ghost sm" name="one" value="<?= $starred ? 'unstar' : 'star' ?>:<?= e($sel) ?>" aria-pressed="<?= $starred ? 'true' : 'false' ?>"><?= icon('star', 14) ?><?= $starred ? 'Starred' : 'Star' ?></button>
                            <?php if ($isTrash): ?><button class="btn ghost sm" name="one" value="restore:<?= e($sel) ?>">Restore</button>
                            <?php elseif ($isArch): ?><button class="btn ghost sm" name="one" value="inbox:<?= e($sel) ?>">Move to Inbox</button>
                            <?php else: ?><button class="btn ghost sm" name="one" value="archive:<?= e($sel) ?>"><?= icon('archive', 14) ?>Archive</button><?php endif; ?>
                        </form>
                        <?php if (!$isTrash): ?><form method="post" action="<?= e(url($base . '/bulk')) ?>"><?= csrf_field() ?><input type="hidden" name="back" value="<?= e($here()) ?>"><button class="btn ghost sm" name="one" value="trash:<?= e($sel) ?>" aria-label="Delete conversation"><?= icon('trash', 14) ?>Delete</button></form><?php endif; ?>
                        <?php endif; ?>
                        <?php if (!$isUnsub): ?><form method="post" action="<?= e(url($base . '/bulk')) ?>" data-confirm="Never email <?= e($sel) ?> again?"><?= csrf_field() ?><input type="hidden" name="back" value="<?= e($backSel) ?>"><button class="btn ghost sm" name="one" value="block:<?= e($sel) ?>">Do not contact</button></form><?php endif; ?>
                    </div>
                </div>
            </header>
            <div class="rp-subject"><h3><?= e($firstSubject ?: '(no subject)') ?></h3>
                <div class="conv-chips"><?php if ($selConv && ($selConv['status'] ?? '') !== 'other'): ?><?= badge($selConv['status']) ?><?php endif; ?>
                    <?php foreach (($selConv['tags'] ?? []) as $tid) if (isset(all_tags()[$tid])) echo tag_chip(all_tags()[$tid]); ?></div></div>
            <?php if ($RM && $selConv): $sc0 = $selConv; ?>
            <div class="leadbar">
                <form method="post" action="<?= e(url('/replies')) ?>" class="stage-form" data-autosubmit><?= csrf_field() ?><input type="hidden" name="email" value="<?= e($sel) ?>"><input type="hidden" name="back" value="<?= e($here(['e' => $sel])) ?>"><input type="hidden" name="action" value="stage">
                    <label><span class="muted small">Stage</span><span class="sdot s-<?= e($sc0['stage']) ?>" aria-hidden="true"></span><select name="stage" aria-label="Lead stage"><?php foreach ($stages as $k => $s): ?><option value="<?= $k ?>" <?= $sc0['stage'] === $k ? 'selected' : '' ?>><?= e($s[0]) ?></option><?php endforeach; ?></select></label><noscript><button class="btn ghost sm">Set</button></noscript></form>
                <details class="lead-more"<?= $sc0['note'] === '' && !$sc0['remind_on'] ? '' : '' ?>><summary class="btn ghost sm"><?= icon('pen', 14) ?><?= $sc0['note'] !== '' || $sc0['remind_on'] ? 'Edit note' : 'Note & reminder' ?></summary>
                    <form method="post" action="<?= e(url('/replies')) ?>" class="note-form"><?= csrf_field() ?><input type="hidden" name="email" value="<?= e($sel) ?>"><input type="hidden" name="back" value="<?= e($here(['e' => $sel])) ?>"><input type="hidden" name="action" value="note">
                        <label>Note <span class="muted">(only you see this)</span><textarea name="note" rows="3" placeholder="e.g. Wants a quote for a 5-page site, budget ~$800"><?= e($sc0['note']) ?></textarea></label>
                        <div class="note-row"><label>Remind me on<input type="date" name="remind_on" value="<?= e((string)$sc0['remind_on']) ?>"></label><button class="btn sm">Save</button></div></form></details>
                <?php if ($sc0['remind_on']): ?><form method="post" action="<?= e(url('/replies')) ?>"><?= csrf_field() ?><input type="hidden" name="email" value="<?= e($sel) ?>"><input type="hidden" name="back" value="<?= e($here(['e' => $sel])) ?>"><span class="stagechip<?= $sc0['remind_on'] <= $today ? ' due' : '' ?>"><?= icon('bell', 12) ?>Reminder <?= e(date('j M', strtotime($sc0['remind_on']))) ?></span> <button class="btn ghost sm" name="action" value="done"><?= icon('check', 14) ?>Done</button></form><?php endif; ?>
            </div>
            <?php if ($sc0['note'] !== ''): ?><p class="lead-note thread-note"><?= nl2br(e($sc0['note'])) ?></p><?php endif; ?>
            <?php endif; ?>
            <div class="thread-body">
                <?php foreach ($thread as $m): ?>
                    <article class="msg <?= $m['dir'] ?><?= $m['auto'] ? ' auto' : '' ?>">
                        <div class="msg-head"><span class="avatar sm<?= $m['dir'] === 'out' ? ' me' : '' ?>" aria-hidden="true"><?= e(strtoupper(substr($m['name'], 0, 1))) ?></span>
                            <b><?= e($m['name']) ?></b><?php if ($m['auto']): ?> <span class="badge">auto-reply</span><?php endif; ?>
                            <?php if (!empty($m['status']) && $m['status'] !== 'sent'): ?><?= badge($m['status']) ?><?php endif; ?>
                            <time class="muted small"><?= e(fdt($m['at'], 'j M, H:i')) ?></time></div>
                        <?php if ($m['dir'] === 'out' && $m['subject'] !== $firstSubject): ?><div class="msg-subj"><?= e($m['subject']) ?></div><?php endif; ?>
                        <div class="msg-text"><?= $m['body'] !== null && $m['body'] !== '' ? e($m['body']) : '<span class="muted">(content not stored for this email)</span>' ?></div>
                        <?php if ($m['dir'] === 'out'): ?><div class="msg-foot">
                            <?php if ($m['opens'] > 0): ?><span class="opened"><?= icon('eye', 13) ?>Opened <?= $m['opens'] ?>× · first <?= e(fdt($m['first_open'], 'j M, H:i')) ?><?= $m['opens'] > 1 ? ' · last ' . e(fdt($m['last_open'], 'j M, H:i')) : '' ?></span><?php endif; ?>
                            <?php if (!empty($m['clicks'])): ?><span class="clicked"><?= icon('link', 13) ?>Clicked <?= $m['clicks'] ?>× · first <?= e(fdt($m['first_click'], 'j M, H:i')) ?></span><?php endif; ?>
                            <?php foreach ($m['tags'] as $tid) if (isset(all_tags()[$tid])) echo tag_chip(all_tags()[$tid]); ?></div><?php endif; ?>
                        <?php if (!empty($m['error'])): ?><p class="err-box small" style="margin:8px 0 0"><?= e($m['error']) ?></p><?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
            <?php foreach (rows("SELECT * FROM scheduled WHERE email=? AND status='pending' ORDER BY send_at", [$sel]) as $sc): ?>
                <div class="sched-card"><?= icon('clock', 16) ?><span><b>Scheduled<?= $sc['thread'] ? ' follow-up' : '' ?>:</b> <?= e($sc['subject']) ?> · <?= e(in_tz($sc['send_at'], $sc['tz'])) ?> their time (<?= e(tz_label($sc['tz'])) ?>)</span>
                    <form method="post" action="<?= e(url('/followups')) ?>" data-confirm="Cancel this scheduled email?"><?= csrf_field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="id" value="<?= (int)$sc['id'] ?>"><input type="hidden" name="back" value="<?= e($base . $here(['e' => $sel])) ?>"><button class="btn ghost sm">Cancel</button></form></div>
            <?php endforeach; ?>
            <?php if ($isUnsub): ?>
                <div class="composer"><p class="muted" style="margin:0">This person is in Unsubscribes, so you can't email them again.</p></div>
            <?php else: ?>
            <form method="post" action="<?= e(url($base . '/reply')) ?>" class="composer" id="reply"><?= csrf_field() ?>
                <input type="hidden" name="email" value="<?= e($sel) ?>"><input type="hidden" name="back" value="<?= e($here(['e' => $sel])) ?>">
                <div class="cmp-row"><span class="cmp-k">To:</span><span class="pchip"><span class="avatar xs" aria-hidden="true"><?= e(strtoupper(substr($who, 0, 1))) ?></span><?= e($who) ?><?= $who !== $sel ? ' <span class="muted">&lt;' . e($sel) . '&gt;</span>' : '' ?></span></div>
                <div class="cmp-row"><label class="cmp-k" for="rsub">Subject:</label><input id="rsub" name="subject" value="<?= e($replySubject) ?>" required></div>
                <label class="sr-only" for="rbody"><?= $lastIn ? 'Reply' : 'Follow-up' ?> message</label>
                <textarea id="rbody" name="body" rows="4" required placeholder="<?= $lastIn ? 'Write your reply…' : 'Write a short follow-up…' ?>"></textarea>
                <div class="cmp-foot">
                    <label class="chk"><input type="checkbox" name="track" <?= setting('open_tracking') === '1' ? 'checked' : '' ?>> Track opens</label>
                    <span class="muted small cmp-note">Same thread<?= $lastIn ? '' : ', with your unsubscribe footer' ?><?= !empty($selConv['tags']) ? ' · keeps campaign tags' : '' ?></span>
                    <button class="btn"><?= $lastIn ? 'Send reply' : 'Send follow-up' ?> <?= icon('send', 16) ?></button>
                </div>
            </form>
            <?php endif; ?>
        <?php endif; ?>
    </section>
</div>
<?php layout($RM ? 'Replies' : 'Mailbox', $RM ? 'replies' : 'inbox');
