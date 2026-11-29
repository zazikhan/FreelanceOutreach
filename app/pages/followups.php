<?php
// Follow-ups due today (with ready drafts) and everything scheduled to send later.
if (is_post()) {
    $act = post('action');
    $email = strtolower(post('email'));
    $back = post('back');
    $back = preg_match('#^/(inbox|replies|followups)(\?[A-Za-z0-9_=&%.\-+@]*)?$#', $back) ? $back : '/followups';
    $tz = post('tz');
    if ($act === 'send') {
        $r = send_in_thread($email, post('subject'), (string)($_POST['body'] ?? ''));
        flash($r['ok'] ? 'Follow-up sent to ' . $email . '.' : $r['error'], $r['ok'] ? 'ok' : 'err');
    } elseif ($act === 'schedule') {
        $at = sched_to_utc(post('date'), post('time'), $tz);
        if (!$at) flash('Pick a valid date, time and timezone.', 'err');
        elseif (strtotime($at . ' UTC') < time() + 60) flash('That time has already passed in ' . tz_label($tz) . '. Pick a later time.', 'err');
        elseif (trim(post('subject')) === '' || trim((string)($_POST['body'] ?? '')) === '') flash('Subject and message are required.', 'err');
        else {
            schedule_email($email, post('subject'), (string)$_POST['body'], $at, $tz, [], true);
            flash('Follow-up to ' . $email . ' scheduled for ' . in_tz($at, $tz) . ' their time (' . tz_label($tz) . ').');
        }
    } elseif ($act === 'snooze') {
        $days = max(1, min(14, (int)post('days', 2)));
        q('INSERT IGNORE INTO conv_meta (email, updated_at) VALUES (?,?)', [$email, now()]);
        q('UPDATE conv_meta SET fu_snooze_until=?, updated_at=? WHERE email=?', [gmdate('Y-m-d H:i:s', time() + $days * 86400), now(), $email]);
        flash('Snoozed for ' . $days . ' day' . ($days === 1 ? '' : 's') . '.');
    } elseif ($act === 'stop') {
        conv_meta_set([$email], ['fu_stopped' => 1]);
        flash('No more follow-ups for ' . $email . '.');
    } elseif ($act === 'resume') {
        conv_meta_set([$email], ['fu_stopped' => 0]);
        q('UPDATE conv_meta SET fu_snooze_until=NULL WHERE email=?', [$email]);
        flash('Follow-ups switched back on for ' . $email . '.');
    } elseif ($act === 'cancel') {
        $n = q("UPDATE scheduled SET status='cancelled', error='Cancelled by you' WHERE id=? AND status='pending'", [(int)post('id')])->rowCount();
        flash($n ? 'Scheduled email cancelled.' : 'That email was already sent or cancelled.', $n ? 'ok' : 'warn');
    }
    redirect($back);
}

$tab = ($_GET['tab'] ?? '') === 'scheduled' ? 'scheduled' : 'due';
$conv = conversations();
$due = followups_due($conv);
$hot = count(array_filter($due, function ($c) { return $c['opened'] || $c['clicked']; }));
$pendingN = (int)val("SELECT COUNT(*) FROM scheduled WHERE status='pending'");
$fuMax = max(0, (int)setting('fu_max', 2));
$tzDefault = tz_valid(setting('sched_tz')) ? setting('sched_tz') : 'America/New_York';
$tomorrow = (new DateTime('tomorrow', new DateTimeZone($tzDefault)))->format('Y-m-d');
$names = [];
foreach (rows('SELECT email, first_name, last_name, company FROM contacts ORDER BY id') as $r) $names[$r['email']] = $r;
$tzSelect = function ($sel, $id) {
    $h = '<select name="tz" id="' . e($id) . '">';
    foreach (tz_options() as $g => $list) {
        $h .= '<optgroup label="' . e($g) . '">';
        foreach ($list as $k => $l) $h .= '<option value="' . e($k) . '"' . ($k === $sel ? ' selected' : '') . '>' . e($l) . '</option>';
        $h .= '</optgroup>';
    }
    return $h . '</select>';
};
$GLOBALS['headRight'] = '<a class="btn ghost" href="' . e(url('/settings#followups')) . '">' . icon('settings', 16) . 'Follow-up timing</a>';
ob_start(); ?>
<p class="muted fu-intro">Follow-up 1 is due <?= (int)setting('fu1_days', 3) ?> days after your email, follow-up 2 around day <?= (int)setting('fu2_days', 7) ?>, up to <?= $fuMax ?> follow-up<?= $fuMax === 1 ? '' : 's' ?>. Anyone who replies, unsubscribes or bounces drops off automatically, including emails already scheduled.</p>
<nav class="seg fu-seg" aria-label="Follow-up views">
    <a href="<?= e(url('/followups')) ?>" class="<?= $tab === 'due' ? 'on' : '' ?>" <?= $tab === 'due' ? 'aria-current="page"' : '' ?>>Due now <span class="segn"><?= count($due) ?></span></a>
    <a href="<?= e(url('/followups?tab=scheduled')) ?>" class="<?= $tab === 'scheduled' ? 'on' : '' ?>" <?= $tab === 'scheduled' ? 'aria-current="page"' : '' ?>>Scheduled <span class="segn"><?= $pendingN ?></span></a>
</nav>

<?php if ($tab === 'due'): ?>
    <?php if ($due): ?><p class="fu-sum"><strong><?= count($due) ?></strong> follow-up<?= count($due) === 1 ? '' : 's' ?> due<?= $hot ? ' · <strong>' . $hot . '</strong> opened or clicked (listed first)' : '' ?>. Edit the draft if you like, then send now or schedule for their morning.</p><?php endif; ?>
    <div class="fu-list">
    <?php foreach ($due as $e => $c):
        list($subj, $body) = fu_draft($e, $c['fu_stage']);
        $n = $names[$e] ?? null; $nm = $n ? trim($n['first_name'] . ' ' . $n['last_name']) : ''; $nm = $nm !== '' ? $nm : $e;
        $last = row("SELECT subject, body_text, sent_at FROM messages WHERE email=? AND status NOT IN ('failed','queued') ORDER BY sent_at DESC LIMIT 1", [$e]);
        $id = substr(md5($e), 0, 8); ?>
        <article class="fu-card<?= $c['clicked'] || $c['opened'] ? ' warm' : '' ?>" aria-labelledby="fu-<?= $id ?>">
            <header class="fu-head">
                <span class="avatar" aria-hidden="true"><?= e(strtoupper(substr($nm, 0, 1))) ?></span>
                <div class="fu-who"><h3 id="fu-<?= $id ?>"><?= e($nm) ?><?= $n && $n['company'] ? ' <span class="muted">· ' . e($n['company']) . '</span>' : '' ?></h3><p><?= e($e) ?></p></div>
                <div class="conv-chips fu-chips">
                    <span class="badge b-awaiting">Follow-up <?= (int)$c['fu_stage'] ?> of <?= $fuMax ?></span>
                    <span class="badge"><?= $c['fu_overdue'] > 0 ? 'Due ' . $c['fu_overdue'] . ' day' . ($c['fu_overdue'] === 1 ? '' : 's') . ' ago' : 'Due today' ?></span>
                    <?php if ($c['clicked']): ?><span class="clicked"><?= icon('link', 13) ?>Clicked <?= (int)$c['clicks'] ?>×</span><?php endif; ?>
                    <?php if ($c['opened']): ?><span class="opened"><?= icon('eye', 13) ?>Opened <?= (int)$c['opens'] ?>×</span><?php endif; ?>
                    <?php foreach ($c['tags'] as $tid) if (isset(all_tags()[$tid])) echo tag_chip(all_tags()[$tid]); ?>
                </div>
            </header>
            <?php if ($last): ?><details class="fu-orig"><summary>Your last email · <?= e(ago($last['sent_at'])) ?> ago: <strong><?= e($last['subject']) ?></strong></summary><div class="msg-text"><?= e((string)$last['body_text']) ?></div></details><?php endif; ?>
            <form method="post" action="<?= e(url('/followups')) ?>" class="fu-form"><?= csrf_field() ?>
                <input type="hidden" name="email" value="<?= e($e) ?>"><input type="hidden" name="back" value="/followups">
                <label for="s-<?= $id ?>">Subject<input id="s-<?= $id ?>" name="subject" value="<?= e($subj) ?>" required></label>
                <label for="b-<?= $id ?>">Follow-up message<textarea id="b-<?= $id ?>" name="body" rows="5" required><?= e($body) ?></textarea></label>
                <div class="fu-actions">
                    <button class="btn" name="action" value="send"><?= icon('send', 15) ?>Send now</button>
                    <details class="pop fu-sched"><summary class="btn ghost"><?= icon('clock', 15) ?>Schedule</summary>
                        <div class="pop-wrap">
                            <p class="small muted" style="margin:0 0 8px">Send at this time in <em>their</em> timezone:</p>
                            <div class="row"><label for="d-<?= $id ?>">Date<input type="date" id="d-<?= $id ?>" name="date" value="<?= e($tomorrow) ?>"></label>
                                <label for="t-<?= $id ?>">Time<input type="time" id="t-<?= $id ?>" name="time" value="09:30"></label></div>
                            <label for="z-<?= $id ?>">Their timezone<?= $tzSelect($tzDefault, 'z-' . $id) ?></label>
                            <button class="btn sm" name="action" value="schedule">Schedule follow-up</button>
                        </div></details>
                    <span class="fu-spacer"></span>
                    <input type="hidden" name="days" value="2">
                    <button class="btn ghost sm" name="action" value="snooze" formnovalidate>Snooze 2 days</button>
                    <button class="btn ghost sm" name="action" value="stop" formnovalidate>Don't follow up</button>
                    <a class="btn ghost sm" href="<?= e(url('/inbox?box=all&e=' . rawurlencode($e))) ?>">Open thread</a>
                </div>
            </form>
        </article>
    <?php endforeach; ?>
    </div>
    <?php if (!$due): ?><div class="db-card db-empty"><span class="tile t-ok"><?= icon('check', 20) ?></span>
        <p>No follow-ups due right now. Anyone who hasn't replied will show up here <?= (int)setting('fu1_days', 3) ?> days after your email.</p>
        <a class="btn" href="<?= e(url('/compose')) ?>"><?= icon('pen', 16) ?>Write email</a></div><?php endif; ?>

<?php else:
    $list = rows("SELECT * FROM scheduled WHERE status IN ('pending','sending') OR created_at > ? ORDER BY (status='pending') DESC, send_at DESC LIMIT 100", [gmdate('Y-m-d H:i:s', time() - 14 * 86400)]); ?>
    <table class="tbl stack"><tr><th>To</th><th>Subject</th><th>When (their time)</th><th>Your time</th><th>Type</th><th>Status</th><th></th></tr>
    <?php foreach ($list as $s): ?><tr>
        <td data-label=""><a href="<?= e(url('/inbox?box=all&e=' . rawurlencode($s['email']))) ?>"><?= e($s['email']) ?></a></td>
        <td data-label="Subject"><?= e($s['subject']) ?></td>
        <td data-label="Their time"><?= e(in_tz($s['send_at'], $s['tz'])) ?><br><span class="muted small"><?= e(tz_label($s['tz'])) ?></span></td>
        <td data-label="Your time"><?= e(fdt($s['send_at'], 'D j M, H:i')) ?></td>
        <td data-label="Type"><?= $s['thread'] ? 'Follow-up' : 'New email' ?></td>
        <td data-label="Status"><?= badge($s['status'] === 'pending' ? 'scheduled' : $s['status']) ?><?php if ($s['error'] && $s['status'] !== 'sent'): ?><br><span class="muted small"><?= e($s['error']) ?></span><?php endif; ?></td>
        <td data-label=""><?php if ($s['status'] === 'pending'): ?><form method="post" action="<?= e(url('/followups')) ?>" data-confirm="Cancel this scheduled email?"><?= csrf_field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>"><input type="hidden" name="back" value="/followups?tab=scheduled"><button class="btn ghost sm">Cancel</button></form><?php endif; ?></td>
    </tr><?php endforeach; if (!$list): ?><tr><td colspan="7" class="muted">Nothing scheduled. Use “Schedule” in Compose or on a follow-up to send at the recipient's business hours.</td></tr><?php endif; ?></table>
<?php endif; ?>
<?php layout('Follow-ups', 'followups');
