<?php
$f = ['to' => '', 'first_name' => '', 'company' => '', 'subject' => '', 'body' => '', 'footer' => 0, 'track' => setting('open_tracking') === '1' ? 1 : 0, 'clicks' => setting('click_tracking') === '1' ? 1 : 0, 'sig' => setting('signature_on') === '1' ? 1 : 0, 'tags' => []];
if (is_post()) {
    $f = ['to' => post('to'), 'first_name' => post('first_name'), 'company' => post('company'), 'subject' => post('subject'), 'body' => (string)($_POST['body'] ?? ''), 'footer' => isset($_POST['footer']) ? 1 : 0,
          'track' => isset($_POST['track']) ? 1 : 0, 'clicks' => isset($_POST['clicks']) ? 1 : 0, 'sig' => isset($_POST['sig']) ? 1 : 0, 'tags' => array_map('intval', (array)($_POST['tags'] ?? []))];
    $opts = ['first_name' => $f['first_name'], 'company' => $f['company'], 'footer' => (bool)$f['footer'], 'track_opens' => (bool)$f['track'],
             'track_clicks' => (bool)$f['clicks'], 'signature' => (bool)$f['sig'], 'tags' => $f['tags'], 'from_name' => post('from_name'), 'reply_to' => post('reply_to')];
    if (post('when') === 'schedule') {
        $to = strtolower($f['to']); $tz = post('tz'); $at = sched_to_utc(post('date'), post('time'), $tz);
        if (!valid_email($to)) flash('Invalid recipient address.', 'err');
        elseif (suppressed($to)) flash('That address is in Unsubscribes, so it can’t be emailed.', 'err');
        elseif (trim($f['subject']) === '' || trim($f['body']) === '') flash('Subject and message are required.', 'err');
        elseif (!$at) flash('Pick a valid date, time and timezone.', 'err');
        elseif (strtotime($at . ' UTC') < time() + 60) flash('That time has already passed in ' . tz_label($tz) . '. Pick a later time.', 'err');
        else {
            schedule_email($to, $f['subject'], $f['body'], $at, $tz, $opts, false);
            flash('Scheduled for ' . in_tz($at, $tz) . ' their time (' . tz_label($tz) . '). It goes out automatically.');
            redirect('/followups?tab=scheduled');
        }
    } else {
    $r = send_single($f['to'], $f['subject'], $f['body'], $opts);
    if ($r['ok']) { flash('Email sent to ' . strtolower($f['to']) . '. Their reply will appear here.'); redirect('/inbox?e=' . rawurlencode(strtolower($f['to']))); }
    flash($r['error'], 'err');
    }
}
$recent = rows('SELECT m.* FROM messages m WHERE m.campaign_id=0 ORDER BY m.id DESC LIMIT 10');
$left = max(0, daily_limit() - sent_today());
ob_start(); ?>
<form method="post" class="panel"><?= csrf_field() ?>
    <div class="row"><label>To<input type="email" name="to" value="<?= e($f['to']) ?>" placeholder="jane@company.com" required autofocus></label>
        <label>First name <span class="muted">(optional, for {{first_name}})</span><input name="first_name" value="<?= e($f['first_name']) ?>"></label>
        <label>Company <span class="muted">(optional)</span><input name="company" value="<?= e($f['company']) ?>"></label></div>
    <fieldset class="tagpick"><legend>Campaign <span class="muted">(for tracking)</span> <a class="small" href="<?= e(url('/tags')) ?>">Manage</a></legend>
        <?php foreach (all_tags() as $t): ?><input type="checkbox" name="tags[]" value="<?= (int)$t['id'] ?>" id="tg<?= (int)$t['id'] ?>" <?= in_array((int)$t['id'], $f['tags'], true) ? 'checked' : '' ?>><label for="tg<?= (int)$t['id'] ?>" style="--c:<?= e($t['color']) ?>"><i aria-hidden="true"></i><?= e($t['name']) ?></label><?php endforeach; ?>
        <?php if (!all_tags()): ?><span class="muted small">No campaigns yet. <a href="<?= e(url('/tags')) ?>">Create one</a>, e.g. “Google Maps outreach”.</span><?php endif; ?>
    </fieldset>
    <label>Subject<input name="subject" value="<?= e($f['subject']) ?>" required></label>
    <label>Message <span class="muted">(plain text or HTML)</span><textarea name="body" rows="12" required placeholder="Hi {{first_name|there}},&#10;&#10;…"><?= e($f['body']) ?></textarea></label>
    <details class="adv"><summary>Sender options (optional)</summary>
    <div class="row"><label>From name <span class="muted">(blank = <?= e(setting('from_name') ?: 'default') ?>)</span><input name="from_name" value="<?= e($_POST['from_name'] ?? '') ?>"></label>
        <label>Reply-to <span class="muted">(blank = <?= e(setting('reply_to') ?: 'sender address') ?>)</span><input type="email" name="reply_to" value="<?= e($_POST['reply_to'] ?? '') ?>"></label></div>
    </details>
    <?php if (signature_html() !== ''): ?><label class="chk"><input type="checkbox" name="sig" <?= $f['sig'] ? 'checked' : '' ?>> Add my signature <a class="small" href="<?= e(url('/settings#signature')) ?>">Edit</a></label>
    <?php else: ?><p class="muted small" style="margin:0 0 8px">No signature yet. <a href="<?= e(url('/settings#signature')) ?>">Add an HTML signature</a> in Settings.</p><?php endif; ?>
    <label class="chk"><input type="checkbox" name="clicks" <?= $f['clicks'] ? 'checked' : '' ?>> Track link clicks (more reliable than opens)</label>
    <label class="chk"><input type="checkbox" name="track" <?= $f['track'] ? 'checked' : '' ?>> Track opens (adds an invisible image; Apple Mail can show false opens)</label>
    <label class="chk"><input type="checkbox" name="footer" <?= $f['footer'] ? 'checked' : '' ?>> Add the unsubscribe link and footer (recommended for cold email)</label>
    <?php include APP_DIR . '/views/tags-help.php'; ?>
    <?php $tzD = tz_valid(setting('sched_tz')) ? setting('sched_tz') : 'America/New_York'; ?>
    <details class="adv sched-box"><summary><?= icon('clock', 16) ?> Schedule for later (their business hours)</summary>
        <div class="row"><label for="cd">Date<input type="date" id="cd" name="date" value="<?= e((new DateTime('tomorrow', new DateTimeZone($tzD)))->format('Y-m-d')) ?>"></label>
            <label for="ct">Time<input type="time" id="ct" name="time" value="09:30"></label>
            <label for="cz">Their timezone<select id="cz" name="tz"><?php foreach (tz_options() as $g => $l): ?><optgroup label="<?= e($g) ?>"><?php foreach ($l as $k => $v): ?><option value="<?= e($k) ?>" <?= $k === $tzD ? 'selected' : '' ?>><?= e($v) ?></option><?php endforeach; ?></optgroup><?php endforeach; ?></select></label></div>
        <button class="btn ghost" name="when" value="schedule"><?= icon('clock', 16) ?>Schedule email</button>
    </details>
    <div class="send-row"><button class="btn" name="when" value="now">Send now <?= icon('send', 16) ?></button> <span class="muted small">Sends immediately. <?= $left ?> of today's <?= daily_limit() ?> left.</span></div>
</form>
<h3>Recently sent</h3>
<table class="tbl stack"><tr><th>When</th><th>To</th><th>Subject</th><th>Status</th><th></th></tr>
<?php foreach ($recent as $m): ?><tr><td data-label="Sent"><?= e(fdt($m['sent_at'])) ?></td><td data-label="To"><?= e($m['email']) ?></td><td data-label="Subject"><?= e($m['subject']) ?></td><td data-label="Status"><?= badge($m['status']) ?></td>
    <td data-label=""><a class="btn ghost sm" href="<?= e(url('/inbox?e=' . rawurlencode($m['email']))) ?>">Open thread</a></td></tr>
<?php endforeach; if (!$recent): ?><tr><td colspan="5" class="muted">Nothing sent yet.</td></tr><?php endif; ?></table>
<?php layout('Compose', 'compose');
