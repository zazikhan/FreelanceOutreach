<?php
$testResult = null;
if (is_post()) {
    $act = post('action');
    if ($act === 'save') {
        $err = [];
        foreach (['from_name', 'from_email', 'reply_to', 'footer_text', 'unsub_mailto', 'timezone', 'window_start', 'window_end'] as $k) set_setting($k, post($k));
        $bk = preg_replace('~\s+~', '', (string)post('brevo_key'));
        if ($bk !== '') {
            // Browsers sometimes autofill the login password here, so only accept something shaped like a Brevo v3 key.
            if (preg_match('~^xkeysib-[A-Za-z0-9-]{20,}$~', $bk)) set_setting('brevo_key', $bk);
            else $err[] = 'That is not a Brevo API key (it should start with xkeysib-). The saved key was left unchanged.';
        }
        if (post('from_email') !== '' && !valid_email(post('from_email'))) $err[] = 'Sender email is not valid.';
        try { new DateTimeZone(post('timezone')); } catch (Exception $e) { $err[] = 'Unknown timezone (use e.g. Asia/Karachi, America/New_York).'; set_setting('timezone', 'UTC'); }
        set_setting('daily_limit', max(1, (int)post('daily_limit', 300)));
        set_setting('per_run', max(1, min(200, (int)post('per_run', 25))));
        set_setting('delay_min', max(0, (int)post('delay_min', 2)));
        set_setting('delay_max', max((int)post('delay_min', 2), (int)post('delay_max', 6)));
        set_setting('spread', isset($_POST['spread']) ? '1' : '0');
        set_setting('open_tracking', isset($_POST['open_tracking']) ? '1' : '0');
        set_setting('click_tracking', isset($_POST['click_tracking']) ? '1' : '0');
        set_setting('signature_html', sig_clean($_POST['signature_html'] ?? ''));
        set_setting('signature_on', isset($_POST['signature_on']) ? '1' : '0');
        $d1 = max(1, min(30, (int)post('fu1_days', 3))); set_setting('fu1_days', $d1);
        set_setting('fu2_days', max($d1 + 1, min(60, (int)post('fu2_days', 7))));
        set_setting('fu_max', max(0, min(5, (int)post('fu_max', 2))));
        foreach (['fu1_tpl', 'fu2_tpl'] as $k) if (trim((string)($_POST[$k] ?? '')) !== '') set_setting($k, str_replace("\r\n", "\n", (string)$_POST[$k]));
        $days = array_filter(array_map('intval', (array)($_POST['days'] ?? [])), function ($d) { return $d >= 1 && $d <= 7; });
        set_setting('send_days', implode(',', $days));
        $wasOn = setting('warmup_on') === '1';
        $on = isset($_POST['warmup_on']);
        set_setting('warmup_on', $on ? '1' : '0');
        set_setting('warmup_start', max(1, (int)post('warmup_start', 20)));
        set_setting('warmup_step', max(1, (int)post('warmup_step', 10)));
        if ($on && (!$wasOn || !setting('warmup_date'))) set_setting('warmup_date', (new DateTime('now', tz()))->format('Y-m-d'));
        foreach ($err as $x) flash($x, 'err');
        if (!$err) flash('Settings saved.');
        redirect('/settings');
    } elseif ($act === 'password') {
        if (!password_verify((string)$_POST['current'], (string)setting('admin_hash'))) flash('Current password is wrong.', 'err');
        elseif (strlen((string)$_POST['new']) < 10) flash('New password must be at least 10 characters.', 'err');
        else { set_setting('admin_hash', password_hash((string)$_POST['new'], PASSWORD_DEFAULT)); flash('Password changed.'); }
        redirect('/settings');
    } elseif ($act === 'test') {
        $testResult = ['account' => brevo_call('GET', '/account'), 'senders' => brevo_call('GET', '/senders')];
    } elseif ($act === 'imap_save') {
        $user = strtolower(post('imap_user'));
        if ($user !== '' && !valid_email($user)) { flash('Enter the full mailbox address.', 'err'); redirect('/settings#replies'); }
        set_setting('imap_user', $user);
        set_setting('imap_host', post('imap_host', 'imap.gmail.com') ?: 'imap.gmail.com');
        set_setting('imap_port', max(1, (int)post('imap_port', 993)));
        set_setting('imap_ssl', '1');
        $pw = preg_replace('/\s+/', '', (string)($_POST['imap_pass'] ?? ''));
        if ($pw !== '') set_setting('imap_pass', enc_secret($pw));
        set_setting('imap_on', isset($_POST['imap_on']) ? '1' : '0');
        if ($user !== '' && setting('reply_to') === '') { set_setting('reply_to', $user); flash('Reply-to set to ' . $user . ' so replies reach this mailbox.'); }
        flash('Reply mailbox saved.');
        redirect('/settings#replies');
    } elseif ($act === 'imap_test') {
        try {
            $c = imap_connect(); $sel = $c->cmd('EXAMINE INBOX'); $n = 0;
            foreach ($sel['lines'] as $l) if (preg_match('/^\* (\d+) EXISTS/i', trim($l), $m)) $n = (int)$m[1];
            $c->close();
            flash('Connected to ' . setting('imap_user') . ' — ' . $n . ' messages in INBOX.');
        } catch (Exception $e) { flash('Connection failed: ' . $e->getMessage(), 'err'); }
        redirect('/settings#replies');
    } elseif ($act === 'imap_poll') {
        $r = poll_inbox(true);
        flash('Checked mailbox: ' . $r['note'] . (isset($r['new']) ? ' · ' . $r['new'] . ' new, ' . $r['reply'] . ' replies' : '') . (!empty($r['retried']) && $r['note'] === 'OK' ? ' (recovered after a brief connection drop)' : ''), $r['note'] === 'OK' ? 'ok' : 'err');
        redirect('/settings#replies');
    } elseif ($act === 'apikey_new') {
        $key = 'ak_' . bin2hex(random_bytes(20));
        set_setting('api_key_hash', hash('sha256', $key));
        $_SESSION['new_api_key'] = $key;
        redirect('/settings#api');
    } elseif ($act === 'apikey_revoke') {
        set_setting('api_key_hash', '');
        flash('API key revoked. Anything still using it will get 401.');
        redirect('/settings#api');
    } elseif ($act === 'totp_start') {
        set_setting('totp_pending', b32_encode(random_bytes(10)));
        redirect('/settings#2fa');
    } elseif ($act === 'totp_confirm') {
        $used = 0;
        if (setting('totp_pending') !== '' && totp_verify(setting('totp_pending'), (string)$_POST['code'], $used)) {
            set_setting('totp_secret', setting('totp_pending'));
            set_setting('totp_pending', '');
            set_setting('totp_last', $used);
            flash('Two-factor authentication is on. You will be asked for a code at every login.');
        } else flash('That code did not match. Check your phone clock and try again.', 'err');
        redirect('/settings#2fa');
    } elseif ($act === 'totp_disable') {
        $used = 0;
        if (password_verify((string)$_POST['current'], (string)setting('admin_hash')) && totp_verify(setting('totp_secret'), (string)$_POST['code'], $used)) {
            set_setting('totp_secret', ''); set_setting('totp_pending', '');
            flash('Two-factor authentication turned off.', 'warn');
        } else flash('Password or code was wrong; two-factor stays on.', 'err');
        redirect('/settings#2fa');
    } elseif ($act === 'testmail') {
        $to = post('to');
        if (!valid_email($to)) { flash('Enter a valid address.', 'err'); redirect('/settings'); }
        $r = brevo_send($to, '', 'Outreach test message', '<p>This is a test from your Outreach app. Sending works.</p>', 'This is a test from your Outreach app. Sending works.',
            ['name' => setting('from_name'), 'email' => setting('from_email')], setting('reply_to'));
        flash($r['ok'] ? "Test email sent to $to." : 'Failed: ' . $r['error'], $r['ok'] ? 'ok' : 'err');
        redirect('/settings');
    }
}
$s = function ($k) { return e(setting($k)); };
$sendDays = explode(',', setting('send_days'));
$dayNames = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
$php = (PHP_BINARY && stripos(PHP_BINARY, 'php') !== false && PHP_OS_FAMILY !== 'Windows') ? PHP_BINARY : '/usr/local/bin/php';
ob_start(); ?>
<p class="muted small only-sm-block"><a href="<?= e(url('/tags')) ?>">Campaigns &amp; folders</a> · <a href="<?= e(url('/logs')) ?>">System log</a></p>
<form method="post" class="panel"><?= csrf_field() ?><input type="hidden" name="action" value="save">
    <h3>Brevo</h3>
    <label>API key (v3) <span class="muted"><?= setting('brevo_key') !== '' ? '— saved (' . e(substr(setting('brevo_key'), 0, 8)) . '…' . e(substr(setting('brevo_key'), -4)) . '). Leave blank to keep.' : '— not set' ?></span>
        <input type="text" name="brevo_key" class="secret-in" autocomplete="off" autocapitalize="off" spellcheck="false" data-lpignore="true" data-1p-ignore placeholder="xkeysib-…"></label>
    <h3>Default sender</h3>
    <div class="row"><label>From name<input name="from_name" value="<?= $s('from_name') ?>" placeholder="Jane Smith"></label>
        <label>From email (must be a verified Brevo sender)<input name="from_email" value="<?= $s('from_email') ?>" placeholder="jane@yourdomain.com"></label>
        <label>Reply-to<input name="reply_to" value="<?= $s('reply_to') ?>" placeholder="same as from if blank"></label></div>
    <h3>Daily limit</h3>
    <div class="row"><label>Max emails per day (Brevo free = 300)<input type="number" name="daily_limit" min="1" value="<?= $s('daily_limit') ?>"></label>
        <label>Your timezone<input name="timezone" value="<?= $s('timezone') ?>" placeholder="Asia/Karachi"></label></div>
    <label class="chk"><input type="checkbox" name="warmup_on" <?= setting('warmup_on') === '1' ? 'checked' : '' ?>> Warm-up for a new domain: start at
        <input class="tiny" type="number" name="warmup_start" min="1" value="<?= $s('warmup_start') ?>"> per day and add
        <input class="tiny" type="number" name="warmup_step" min="1" value="<?= $s('warmup_step') ?>"> each day
        <?php if (setting('warmup_on') === '1'): ?><span class="muted">(today's cap: <?= daily_limit() ?>, started <?= $s('warmup_date') ?>)</span><?php endif; ?></label>
    <details class="adv"><summary>Advanced: automatic bulk scheduling (not used for one-by-one emails)</summary>
        <div class="row"><label>Max emails per cron run<input type="number" name="per_run" min="1" max="200" value="<?= $s('per_run') ?>"></label>
            <label>Pause between emails (sec) min<input type="number" name="delay_min" min="0" value="<?= $s('delay_min') ?>"></label>
            <label>max<input type="number" name="delay_max" min="0" value="<?= $s('delay_max') ?>"></label></div>
        <label class="chk"><input type="checkbox" name="spread" <?= setting('spread') === '1' ? 'checked' : '' ?>> Spread automatic sends across the window</label>
        <div class="row"><label>Window from<input type="time" name="window_start" value="<?= $s('window_start') ?>"></label>
            <label>until<input type="time" name="window_end" value="<?= $s('window_end') ?>"></label></div>
        <div class="chk-row"><?php foreach ($dayNames as $n => $nm): ?><label class="chk"><input type="checkbox" name="days[]" value="<?= $n ?>" <?= in_array((string)$n, $sendDays, true) ? 'checked' : '' ?>> <?= $nm ?></label><?php endforeach; ?></div>
    </details>
    <h3 id="signature">Email signature</h3>
    <div class="sig-edit">
        <label for="sigh">Signature HTML <span class="muted">(paste from a signature generator or write your own)</span>
            <textarea id="sigh" name="signature_html" rows="8" spellcheck="false" data-sig-src placeholder="&lt;table cellpadding=&quot;0&quot; cellspacing=&quot;0&quot; style=&quot;font-family:Arial,sans-serif;font-size:13px;color:#333&quot;&gt;&lt;tr&gt;&lt;td&gt;&lt;strong&gt;Jane Smith&lt;/strong&gt;&lt;br&gt;Founder · &lt;a href=&quot;https://yourdomain.com&quot;&gt;yourdomain.com&lt;/a&gt;&lt;/td&gt;&lt;/tr&gt;&lt;/table&gt;"><?= e(setting('signature_html')) ?></textarea></label>
        <div class="sig-prev"><span class="sig-prev-l">Preview</span><iframe title="Signature preview" sandbox data-sig-prev srcdoc="<?= e('<body style="margin:12px;font-family:Arial,sans-serif;font-size:14px;color:#222">' . (setting('signature_html') ?: '<span style="color:#999">Your signature will appear here.</span>') . '</body>') ?>"></iframe></div>
    </div>
    <label class="chk"><input type="checkbox" name="signature_on" <?= setting('signature_on') === '1' ? 'checked' : '' ?>> Add my signature to emails by default (new emails, follow-ups and replies; you can untick it per email in Compose)</label>
    <p class="muted small">Tips: use full <code>https://</code> links for images (e.g. a logo hosted on your own website), keep it under ~10 lines, and avoid big images, which hurt deliverability. Scripts and forms are removed automatically. <code>{{sender_name}}</code> works here too.</p>
    <h3>Tracking</h3>
    <label class="chk"><input type="checkbox" name="open_tracking" <?= setting('open_tracking') === '1' ? 'checked' : '' ?>> Track opens by default (can be switched off per email in Compose)</label>
    <p class="muted small">Opens are an estimate: Apple Mail pre-loads images (false opens) and some clients block them (missed opens). Replies are the reliable signal.</p>
    <label class="chk"><input type="checkbox" name="click_tracking" <?= setting('click_tracking') === '1' ? 'checked' : '' ?>> Track link clicks by default (links go through your domain so clicks can be counted)</label>
    <h3 id="followups">Follow-ups</h3>
    <div class="row"><label>Follow-up 1 after (days)<input type="number" name="fu1_days" min="1" max="30" value="<?= $s('fu1_days') ?>"></label>
        <label>Follow-up 2 around day<input type="number" name="fu2_days" min="2" max="60" value="<?= $s('fu2_days') ?>"></label>
        <label>Max follow-ups per person<input type="number" name="fu_max" min="0" max="5" value="<?= $s('fu_max') ?>"></label></div>
    <label>Follow-up 1 draft<textarea name="fu1_tpl" rows="5"><?= $s('fu1_tpl') ?></textarea></label>
    <label>Follow-up 2 (and later) draft<textarea name="fu2_tpl" rows="5"><?= $s('fu2_tpl') ?></textarea></label>
    <p class="muted small">Drafts are pre-filled on the Follow-ups page and editable before sending. Tags: <code>{{first_name|there}}</code> <code>{{company}}</code> <code>{{sender_name}}</code>.</p>
    <h3>Compliance footer</h3>
    <label>Footer text (your name/company and postal address — added to every email)
        <textarea name="footer_text" rows="3" placeholder="Your Company, 123 Street, City, Country"><?= $s('footer_text') ?></textarea></label>
    <label>Unsubscribe mailbox (optional, adds a mailto: to List-Unsubscribe)<input name="unsub_mailto" value="<?= $s('unsub_mailto') ?>" placeholder="unsubscribe@yourdomain.com"></label>
    <button class="btn">Save settings</button>
</form>

<div class="panel"><h3>Test connection</h3>
    <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="test"><button class="btn ghost">Check Brevo account &amp; senders</button></form>
    <?php if ($testResult): $a = $testResult['account']; $sn = $testResult['senders']; ?>
        <?php if ($a['code'] === 200): ?>
            <p class="ok-box">Connected as <?= e($a['data']['email'] ?? '') ?>.
            <?php foreach (($a['data']['plan'] ?? []) as $pl): ?> Plan: <?= e(($pl['type'] ?? '') . ' / ' . ($pl['credits'] ?? '') . ' credits') ?>.<?php endforeach; ?></p>
        <?php else: ?><p class="err-box">Account check failed: <?= e($a['error']) ?>. If your key is right, Brevo may be blocking this server's IP — see Security &rarr; Authorized IPs in Brevo.</p><?php endif; ?>
        <?php if ($sn['code'] === 200):
            $found = null;
            foreach ($sn['data']['senders'] ?? [] as $x) if (strcasecmp($x['email'], setting('from_email')) === 0) $found = $x; ?>
            <?php if ($found && !empty($found['active'])): ?><p class="ok-box">Sender <?= e($found['email']) ?> is verified and active.</p>
            <?php elseif ($found): ?><p class="err-box">Sender <?= e($found['email']) ?> exists but is not active/verified yet.</p>
            <?php else: ?><p class="err-box">Sender <?= e(setting('from_email')) ?> is not in your Brevo senders. Add and verify it (and your domain) in Brevo first.</p><?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>
    <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="testmail"><input type="email" name="to" placeholder="Send a test email to…" required><button class="btn ghost">Send test</button></form>
</div>

<div class="panel"><h3>Cron &amp; webhook</h3>
    <p class="muted">cPanel &rarr; Cron Jobs, every 5 minutes:</p>
    <pre>*/5 * * * * <?= e($php) ?> <?= e(ROOT_DIR) ?>/cron.php &gt;/dev/null 2&gt;&amp;1</pre>
    <p class="muted">No command-line cron? Call this URL every 5 minutes from any pinger (cron-job.org etc.):</p>
    <pre><?= e(abs_url('/cron.php?key=' . cfg('cron_key'))) ?></pre>
    <p class="muted">Brevo webhook (Transactional &rarr; Settings &rarr; Webhooks; tick delivered, soft/hard bounce, blocked, spam, invalid, unsubscribed):</p>
    <pre><?= e(abs_url('/hook/brevo?key=' . cfg('webhook_key'))) ?></pre>
    <p class="muted">Last cron: <?= setting('cron_last') ? e(fdt(setting('cron_last'), 'M j, H:i:s')) : 'never' ?> — <?= e(setting('cron_summary')) ?></p>
</div>

<div class="panel" id="replies"><h3>Reply mailbox (Gmail)</h3>
    <p class="muted">Replies to your emails go to this mailbox (it becomes your Reply-to). The app checks it every minute, shows replies in <a href="<?= e(url('/inbox')) ?>">Inbox</a>, and stops that contact's follow-ups.
        For Gmail: turn on 2-Step Verification, then create an App Password at <a href="https://myaccount.google.com/apppasswords" target="_blank" rel="noopener">myaccount.google.com/apppasswords</a>.</p>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="imap_save">
        <div class="row"><label>Mailbox address<input type="email" name="imap_user" value="<?= e(setting('imap_user')) ?>" placeholder="you@gmail.com"></label>
            <label>App password <span class="muted"><?= setting('imap_pass') !== '' ? '(saved, encrypted — leave blank to keep)' : '(16 characters from Google)' ?></span><input type="password" name="imap_pass" autocomplete="new-password" placeholder="xxxx xxxx xxxx xxxx"></label></div>
        <div class="row"><label>IMAP server<input name="imap_host" value="<?= e(setting('imap_host', 'imap.gmail.com') ?: 'imap.gmail.com') ?>"></label>
            <label>Port (SSL)<input type="number" name="imap_port" value="<?= e(setting('imap_port', '993') ?: '993') ?>"></label></div>
        <label class="chk"><input type="checkbox" name="imap_on" <?= setting('imap_on') === '1' ? 'checked' : '' ?>> Check this mailbox for replies automatically</label>
        <button class="btn">Save</button></form>
    <form method="post" class="inline" style="margin-top:12px"><?= csrf_field() ?>
        <button class="btn ghost" name="action" value="imap_test">Test connection</button>
        <button class="btn ghost" name="action" value="imap_poll">Check for replies now</button></form>
    <p class="muted small">Current reply-to: <strong><?= e(setting('reply_to') ?: '(not set — replies go to the sender address)') ?></strong> · Last check: <?= e(setting('imap_status') ?: 'never') ?></p>
</div>

<div class="panel" id="2fa"><h3>Two-factor authentication</h3>
    <?php if (setting('totp_secret') !== ''): ?>
        <p class="ok-box">On. Logging in needs your password <strong>and</strong> a code from your authenticator app.</p>
        <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="totp_disable">
            <input type="password" name="current" placeholder="Current password" required autocomplete="current-password">
            <input name="code" placeholder="6-digit code" inputmode="numeric" maxlength="7" required autocomplete="one-time-code">
            <button class="btn danger">Turn off</button></form>
    <?php elseif (setting('totp_pending') !== ''): $sec = setting('totp_pending'); ?>
        <p class="muted">In an authenticator app (Google Authenticator, Authy, 1Password, Microsoft Authenticator) choose <em>Enter a setup key</em> and use:</p>
        <pre><?= e(trim(chunk_split($sec, 4, ' '))) ?></pre>
        <p class="muted small">Account: <code>Outreach (<?= e(setting('admin_user')) ?>)</code> · Type: time-based · Or paste this link where an app accepts one: <code>otpauth://totp/Outreach:<?= e(rawurlencode(setting('admin_user'))) ?>?secret=<?= e($sec) ?>&amp;issuer=Outreach</code></p>
        <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="totp_confirm">
            <input name="code" placeholder="Enter the 6-digit code" inputmode="numeric" maxlength="7" required autocomplete="one-time-code"><button class="btn">Confirm and turn on</button></form>
    <?php else: ?>
        <p class="muted">Stops anyone who learns your password from logging in. Strongly recommended.</p>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="totp_start"><button class="btn">Set up two-factor</button></form>
    <?php endif; ?>
</div>

<div class="panel" id="api"><h3>Automation API</h3>
    <?php $newKey = $_SESSION['new_api_key'] ?? null; unset($_SESSION['new_api_key']); ?>
    <?php if ($newKey): ?><div class="flash warn" role="status">Copy this key now. It is shown only once: <code><?= e($newKey) ?></code></div><?php endif; ?>
    <p class="muted">Lets a tool (n8n, Zapier, Make, scripts) send one email at a time. The key is stored hashed; limits: 60 requests/min, your daily cap, suppression list respected, duplicate sends within 10 minutes refused.
        Status: <?= setting('api_key_hash') !== '' ? '<strong>key active</strong>' : '<strong>no key</strong>' ?></p>
    <form method="post" class="inline"><?= csrf_field() ?>
        <button class="btn" name="action" value="apikey_new" data-confirm-btn><?= setting('api_key_hash') !== '' ? 'Replace key' : 'Create API key' ?></button>
        <?php if (setting('api_key_hash') !== ''): ?><button class="btn danger" name="action" value="apikey_revoke" data-confirm-btn>Revoke</button><?php endif; ?></form>
    <pre>curl -X POST <?= e(abs_url('/api/send')) ?> \
  -H "Authorization: Bearer ak_..." -H "Content-Type: application/json" \
  -d '{"to":"jane@company.com","subject":"Quick question","body":"Hi {{first_name|there}}, ...","first_name":"Jane","company":"Acme"}'

curl <?= e(abs_url('/api/status')) ?> -H "Authorization: Bearer ak_..."</pre>
</div>

<form method="post" class="panel"><?= csrf_field() ?><input type="hidden" name="action" value="password"><h3>Change password</h3>
    <div class="row"><label>Current<input type="password" name="current" required></label><label>New (10+ chars)<input type="password" name="new" required></label></div>
    <button class="btn ghost">Change password</button></form>
<?php layout('Settings', 'settings');
