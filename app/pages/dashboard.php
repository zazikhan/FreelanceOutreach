<?php
// Dashboard: one-by-one outreach at a glance. Rates only count emails that could actually be measured.
$limit = daily_limit();
$today = sent_today();
$nowLocal = new DateTime('now', tz());
$hour = (int)$nowLocal->format('G');
$greet = $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening');
$me = ucfirst((string)setting('admin_user', 'there'));
$pct = function ($a, $b) { return $b > 0 ? $a / $b * 100 : 0; };
$fmtPct = function ($v) { return $v >= 10 || $v == 0 ? number_format($v, 0) : number_format($v, 1); };

// ---------- conversations ----------
$conv = array_filter(conversations(), function ($c) { return !$c['trashed']; });
$n = ['all' => count($conv), 'replied' => 0, 'awaiting' => 0, 'unread' => 0, 'warm' => 0];
foreach ($conv as $c) {
    if ($c['status'] === 'replied') $n['replied']++;
    if ($c['status'] === 'awaiting') $n['awaiting']++;
    if ($c['unread'] > 0) $n['unread']++;
    if (($c['opened'] || $c['clicked']) && $c['status'] === 'awaiting') $n['warm']++;
}
$fuList = followups_due($conv);
$scheduled = (int)val("SELECT COUNT(*) FROM scheduled WHERE status='pending'");
$nextSched = row("SELECT send_at, tz FROM scheduled WHERE status='pending' ORDER BY send_at LIMIT 1");

// ---------- a 30-day window and the one before it ----------
$now = now();
$d30 = gmdate('Y-m-d H:i:s', time() - 30 * 86400);
$d60 = gmdate('Y-m-d H:i:s', time() - 60 * 86400);
$win = function ($from, $to) {
    $ok = "status NOT IN ('failed','queued')";
    $m = row("SELECT COALESCE(SUM($ok),0) sent, COUNT(DISTINCT CASE WHEN $ok THEN email END) people,
                     COALESCE(SUM($ok AND tracked_opens=1),0) t_open, COALESCE(SUM($ok AND tracked_opens=1 AND opens>0),0) opened,
                     COALESCE(SUM($ok AND tracked_clicks=1),0) t_click, COALESCE(SUM($ok AND tracked_clicks=1 AND clicks>0),0) clicked,
                     COALESCE(SUM(status='delivered'),0) delivered, COALESCE(SUM(status IN ('bounced','soft_bounce')),0) bounced,
                     COALESCE(SUM(status='complained'),0) complained
              FROM messages WHERE sent_at > ? AND sent_at <= ?", [$from, $to]);
    $m['replied'] = (int)val("SELECT COUNT(DISTINCT from_email) FROM inbox WHERE matched=1 AND kind='reply' AND received_at > ? AND received_at <= ?", [$from, $to]);
    $m['followups'] = (int)val("SELECT COUNT(*) FROM messages m WHERE m.sent_at > ? AND m.sent_at <= ? AND m.status NOT IN ('failed','queued')
        AND EXISTS (SELECT 1 FROM messages p WHERE p.email = m.email AND p.sent_at < m.sent_at AND p.status NOT IN ('failed','queued'))", [$from, $to]);
    return array_map('intval', $m);
};
$cur = $win($d30, $now); $prev = $win($d60, $d30);
$openRate = $pct($cur['opened'], $cur['t_open']);    $openPrev = $prev['t_open'] >= 20 ? $pct($prev['opened'], $prev['t_open']) : null;
$clickRate = $pct($cur['clicked'], $cur['t_click']); $clickPrev = $prev['t_click'] >= 20 ? $pct($prev['clicked'], $prev['t_click']) : null;
$replyRate = $pct($cur['replied'], $cur['people']);  $replyPrev = $prev['people'] >= 20 ? $pct($prev['replied'], $prev['people']) : null;
// Brevo only reports on emails sent after the webhook was connected, so delivery/bounce rates start from the first report.
$webhookSince = val("SELECT MIN(sent_at) FROM messages WHERE status IN ('delivered','bounced','soft_bounce','complained')");
$webhookOn = (bool)$webhookSince;
$hw = ['sent' => 0, 'delivered' => 0, 'bounced' => 0];
if ($webhookOn) {
    $hw = array_map('intval', row("SELECT COALESCE(SUM(status NOT IN ('failed','queued')),0) sent, COALESCE(SUM(status='delivered'),0) delivered,
        COALESCE(SUM(status IN ('bounced','soft_bounce')),0) bounced FROM messages WHERE sent_at >= ? AND sent_at > ?", [$webhookSince, $d30]));
}
$unsubTotal = (int)val("SELECT COUNT(*) FROM suppressions WHERE reason IN ('unsubscribed','manual')");
$unsub30 = (int)val("SELECT COUNT(*) FROM suppressions WHERE reason='unsubscribed' AND created_at > ?", [$d30]);
$weekStart = new DateTime('monday this week', tz()); $weekStart->setTimezone(new DateTimeZone('UTC'));
$sentWeek = (int)val("SELECT COUNT(*) FROM messages WHERE sent_at >= ? AND status NOT IN ('failed','queued')", [$weekStart->format('Y-m-d H:i:s')]);

// people funnel (30 days)
$fun = row("SELECT COUNT(DISTINCT email) emailed,
                   COUNT(DISTINCT CASE WHEN tracked_opens=1 AND opens>0 THEN email END) opened,
                   COUNT(DISTINCT CASE WHEN tracked_clicks=1 AND clicks>0 THEN email END) clicked
            FROM messages WHERE sent_at > ? AND status NOT IN ('failed','queued')", [$d30]);
$fun = array_map('intval', $fun); $fun['replied'] = $cur['replied'];

// which touch earned each reply (all time), and how long replies take
$touch = [1 => 0, 2 => 0, 3 => 0]; $hours = [];
foreach (rows("SELECT i.from_email, MIN(i.received_at) first_reply FROM inbox i WHERE i.matched=1 AND i.kind='reply' GROUP BY i.from_email LIMIT 2000") as $r) {
    $b = row("SELECT COUNT(*) n, MIN(sent_at) first_out FROM messages WHERE email=? AND sent_at < ? AND status NOT IN ('failed','queued')", [$r['from_email'], $r['first_reply']]);
    if (!$b || !(int)$b['n']) continue;
    $touch[min(3, (int)$b['n'])]++;
    $hours[] = (strtotime($r['first_reply'] . ' UTC') - strtotime($b['first_out'] . ' UTC')) / 3600;
}
sort($hours);
$medianH = $hours ? $hours[(int)floor((count($hours) - 1) / 2)] : null;
$replyTime = $medianH === null ? null : ($medianH < 1 ? 'under 1 hour' : ($medianH < 48 ? round($medianH) . ' hours' : round($medianH / 24) . ' days'));
$touchTotal = array_sum($touch);

// ---------- 14-day chart ----------
$days = [];
for ($i = 13; $i >= 0; $i--) { $d = new DateTime("-$i days", tz()); $days[$d->format('Y-m-d')] = [0, 0, 0, 0]; }
$since = new DateTime('today -13 days', tz()); $since->setTimezone(new DateTimeZone('UTC')); $since = $since->format('Y-m-d H:i:s');
foreach (rows("SELECT sent_at FROM messages WHERE sent_at >= ? AND status NOT IN ('failed','queued')", [$since]) as $m) { $k = fdt($m['sent_at'], 'Y-m-d'); if (isset($days[$k])) $days[$k][0]++; }
foreach (rows("SELECT first_open_at FROM messages WHERE first_open_at >= ?", [$since]) as $m) { $k = fdt($m['first_open_at'], 'Y-m-d'); if (isset($days[$k])) $days[$k][1]++; }
foreach (rows("SELECT first_click_at FROM messages WHERE first_click_at >= ?", [$since]) as $m) { $k = fdt($m['first_click_at'], 'Y-m-d'); if (isset($days[$k])) $days[$k][2]++; }
foreach (rows("SELECT received_at FROM inbox WHERE received_at >= ? AND matched=1 AND kind='reply'", [$since]) as $m) { $k = fdt($m['received_at'], 'Y-m-d'); if (isset($days[$k])) $days[$k][3]++; }
$max = 1; $tot = [0, 0, 0, 0];
foreach ($days as $v) { $max = max($max, $v[0]); for ($j = 0; $j < 4; $j++) $tot[$j] += $v[$j]; }
$maxSmall = max(1, max(array_map(function ($v) { return max($v[1], $v[2], $v[3]); }, $days)));

// ---------- activity feed ----------
$feed = in_array($_GET['feed'] ?? '', ['warm', 'replied', 'clicked', 'unopened'], true) ? $_GET['feed'] : '';
$items = array_filter($conv, function ($c) use ($feed) {
    if ($feed === 'warm') return ($c['opened'] || $c['clicked']) && $c['status'] === 'awaiting';
    if ($feed === 'replied') return $c['status'] === 'replied';
    if ($feed === 'clicked') return $c['clicked'];
    if ($feed === 'unopened') return !$c['opened'] && $c['n_out'] > 0 && $c['status'] === 'awaiting';
    return true;
});
$items = array_slice($items, 0, 8, true);
$names = [];
foreach (rows('SELECT email, first_name, last_name, company FROM contacts ORDER BY id') as $r) $names[$r['email']] = $r;
$who = function ($email) use ($names) {
    $nm = isset($names[$email]) ? trim($names[$email]['first_name'] . ' ' . $names[$email]['last_name']) : '';
    if ($nm === '') { $i = row('SELECT from_name FROM inbox WHERE from_email=? AND from_name<>? LIMIT 1', [$email, '']); $nm = $i ? $i['from_name'] : ''; }
    return $nm !== '' ? $nm : $email;
};
$lastLine = function ($email) {
    $o = row("SELECT subject, sent_at AS t FROM messages WHERE email=? AND status<>'queued' ORDER BY sent_at DESC LIMIT 1", [$email]);
    $i = row('SELECT subject, body_text, received_at AS t FROM inbox WHERE from_email=? ORDER BY received_at DESC LIMIT 1', [$email]);
    if ($i && (!$o || $i['t'] >= $o['t'])) return [$i['subject'], preg_replace('/\s+/', ' ', (string)$i['body_text'])];
    return [$o ? $o['subject'] : '', $o ? 'You: ' . $o['subject'] : ''];
};

// ---------- campaigns + health ----------
$camps = tag_stats();
$cronAge = setting('cron_last') ? time() - strtotime(setting('cron_last') . ' UTC') : null;
$warn = [];
if (setting('brevo_key') === '') $warn[] = ['Add your Brevo API key', 'Settings → Brevo', '/settings'];
if (setting('from_email') === '') $warn[] = ['Set your sender email', 'Settings → Default sender', '/settings'];
if (trim(setting('footer_text')) === '') $warn[] = ['Add your postal address footer', 'Required for cold email compliance', '/settings'];
if (setting('imap_on') !== '1' || setting('imap_user') === '') $warn[] = ['Connect your reply mailbox', 'So replies show up here', '/settings#replies'];
elseif ((int)setting('imap_fail_streak', 0) >= 3 || stripos((string)setting('imap_status'), 'Login rejected') !== false) $warn[] = ['Reply mailbox has a problem', mb_substr(setting('imap_status'), 0, 80), '/settings#replies'];
if ($cronAge === null || $cronAge > 900) $warn[] = ['Background checks are not running', 'The cron job reads replies every minute', '/settings'];
if (!$webhookOn && $cur['sent'] > 0) $warn[] = ['Connect the Brevo webhook', 'Needed to see delivered, bounced and spam reports', '/settings'];
if (setting('totp_secret') === '') $warn[] = ['Turn on two-factor login', 'Settings → Two-factor authentication', '/settings#2fa'];
$bounceRate = $pct($hw['bounced'], $hw['sent']);

/** Delta vs the previous 30 days in percentage points, or a quiet note when there is nothing to compare. */
function db_delta($cur, $prev) {
    if ($prev === null) return '<span class="db-note">first 30 days of data</span>';
    $d = $cur - $prev;
    if (abs($d) < 0.05) return '<span class="chip flat">no change</span>';
    return '<span class="chip ' . ($d > 0 ? 'up' : 'down') . '"><span aria-hidden="true">' . ($d > 0 ? '▲' : '▼') . '</span> ' . number_format(abs($d), 1) . ' pts<span class="sr-only"> vs previous 30 days</span></span>';
}
$feedTabs = ['' => 'All', 'warm' => 'Opened or clicked, no reply', 'replied' => 'Replied', 'clicked' => 'Clicked', 'unopened' => 'Not opened'];
$feedLink = ['' => '/inbox?box=all', 'warm' => '/inbox?box=all&o=hot', 'replied' => '/inbox?box=all&s=replied', 'clicked' => '/inbox?box=all&o=clicked', 'unopened' => '/inbox?box=all&o=unopened'];
$GLOBALS['headRight'] = '<div class="db-head-actions"><span class="pill">' . icon('calendar', 16) . e($nowLocal->format('l j F')) . '</span>'
    . '<a class="btn" href="' . e(url('/compose')) . '">' . icon('pen', 16) . 'Write email</a></div>';
ob_start(); ?>
<section class="db-hello" aria-label="Today">
    <div class="db-hello-text">
        <h2><?= e($greet) ?>, <?= e($me) ?></h2>
        <p><?php
            $bits = [];
            $bits[] = $n['unread'] ? '<strong>' . $n['unread'] . ' new repl' . ($n['unread'] === 1 ? 'y' : 'ies') . '</strong> to read' : 'no new replies';
            if ($fuList) $bits[] = '<strong>' . count($fuList) . ' follow-up' . (count($fuList) === 1 ? '' : 's') . '</strong> due';
            if ($scheduled) $bits[] = $scheduled . ' email' . ($scheduled === 1 ? '' : 's') . ' scheduled';
            echo ucfirst(implode(', ', $bits)) . '. ' . max(0, $limit - $today) . ' sends left today.';
        ?></p>
    </div>
    <nav class="db-quick" aria-label="Quick actions">
        <a href="<?= e(url('/inbox?box=all&s=unread')) ?>" class="qf qf-unread"><span class="qf-n"><?= $n['unread'] ?></span><span class="qf-l"><?= icon('message', 15) ?>Unread replies</span></a>
        <a href="<?= e(url('/followups')) ?>" class="qf qf-hot"><span class="qf-n"><?= count($fuList) ?></span><span class="qf-l"><?= icon('repeat', 15) ?>Follow-ups due</span></a>
        <a href="<?= e(url('/inbox?box=all&o=hot')) ?>" class="qf"><span class="qf-n"><?= $n['warm'] ?></span><span class="qf-l"><?= icon('eye', 15) ?>Warm, no reply</span></a>
        <a href="<?= e(url('/followups?tab=scheduled')) ?>" class="qf"><span class="qf-n"><?= $scheduled ?></span><span class="qf-l"><?= icon('clock', 15) ?>Scheduled</span></a>
    </nav>
</section>

<div class="db-kpis">
    <a class="db-kpi" href="<?= e(url('/inbox?box=all')) ?>" aria-describedby="k1">
        <span class="db-k"><span class="tile t-blue"><?= icon('send', 16) ?></span>Sent today</span>
        <span class="db-v"><?= $today ?><small> / <?= $limit ?></small></span>
        <span class="bar" role="progressbar" aria-valuenow="<?= $today ?>" aria-valuemin="0" aria-valuemax="<?= $limit ?>" aria-label="Daily limit used"><i style="width:<?= min(100, round($today / max(1, $limit) * 100)) ?>%"></i></span>
        <span class="db-s" id="k1"><?= max(0, $limit - $today) ?> left today · <?= $sentWeek ?> this week</span></a>
    <a class="db-kpi" href="<?= e(url('/inbox?box=all&o=opened')) ?>" aria-describedby="k2">
        <span class="db-k"><span class="tile t-violet"><?= icon('eye', 16) ?></span>Open rate <span class="db-per">30 days</span></span>
        <?php if ($cur['t_open']): ?>
            <span class="db-v"><?= $fmtPct($openRate) ?><small>%</small></span>
            <span class="db-s" id="k2"><?= $cur['opened'] ?> of <?= $cur['t_open'] ?> tracked emails <?= db_delta($openRate, $openPrev) ?></span>
        <?php else: ?><span class="db-v db-na">—</span><span class="db-s" id="k2">No tracked emails yet. Open tracking is <?= setting('open_tracking') === '1' ? 'on' : 'off' ?>.</span><?php endif; ?></a>
    <a class="db-kpi" href="<?= e(url('/inbox?box=all&o=clicked')) ?>" aria-describedby="k3">
        <span class="db-k"><span class="tile t-cyan"><?= icon('link', 16) ?></span>Click rate <span class="db-per">30 days</span></span>
        <?php if ($cur['t_click']): ?>
            <span class="db-v"><?= $fmtPct($clickRate) ?><small>%</small></span>
            <span class="db-s" id="k3"><?= $cur['clicked'] ?> of <?= $cur['t_click'] ?> emails with links <?= db_delta($clickRate, $clickPrev) ?></span>
        <?php else: ?><span class="db-v db-na">—</span><span class="db-s" id="k3">Counts once you send emails containing a link.</span><?php endif; ?></a>
    <a class="db-kpi db-kpi-hi" href="<?= e(url('/inbox?box=all&s=replied')) ?>" aria-describedby="k4">
        <span class="db-k"><span class="tile t-ok"><?= icon('reply', 16) ?></span>Reply rate <span class="db-per">30 days</span></span>
        <span class="db-v"><?= $fmtPct($replyRate) ?><small>%</small></span>
        <span class="db-s" id="k4"><?= $cur['replied'] ?> of <?= $cur['people'] ?> people<?= $replyTime ? ' · typical reply in ' . $replyTime : '' ?> <?= db_delta($replyRate, $replyPrev) ?></span></a>
</div>

<section class="db-strip" aria-label="Last 30 days at a glance">
    <a class="db-mini" href="<?= e(url('/inbox?box=all')) ?>"><b><?= $cur['sent'] ?></b><span>Emails sent</span><small><?= $cur['people'] ?> people</small></a>
    <a class="db-mini" href="<?= e(url('/followups')) ?>"><b><?= $cur['followups'] ?></b><span>Follow-ups sent</span><small><?= $cur['sent'] ? $fmtPct($pct($cur['followups'], $cur['sent'])) . '% of sends' : '—' ?></small></a>
    <a class="db-mini" href="<?= e(url('/settings')) ?>"><b><?= $webhookOn && $hw['sent'] ? $fmtPct($pct($hw['delivered'], $hw['sent'])) . '%' : '—' ?></b><span>Delivered</span><small><?= $webhookOn ? $hw['delivered'] . ' of ' . $hw['sent'] . ' since webhook on' : 'needs Brevo webhook' ?></small></a>
    <a class="db-mini<?= $bounceRate > 2 ? ' bad' : '' ?>" href="<?= e(url('/inbox?box=all')) ?>"><b><?= $hw['bounced'] ?></b><span>Bounced</span><small><?= $webhookOn ? $fmtPct($bounceRate) . '% · keep under 2%' : 'needs Brevo webhook' ?></small></a>
    <a class="db-mini" href="<?= e(url('/suppressions')) ?>"><b><?= $unsubTotal ?></b><span>Unsubscribed</span><small><?= $unsub30 ?> in 30 days<?= $cur['complained'] ? ' · ' . $cur['complained'] . ' spam reports' : '' ?></small></a>
    <a class="db-mini" href="<?= e(url('/followups?tab=scheduled')) ?>"><b><?= $scheduled ?></b><span>Scheduled</span><small><?= $nextSched ? 'next ' . e(in_tz($nextSched['send_at'], $nextSched['tz'], 'D H:i')) : 'nothing queued' ?></small></a>
</section>

<div class="db-main">
    <section class="db-card db-feed" aria-labelledby="h-feed">
        <div class="db-card-head"><h3 id="h-feed">Recent activity</h3><a class="btn ghost sm" href="<?= e(url($feedLink[$feed])) ?>">Open Mailbox <?= icon('arrow-right', 14) ?></a></div>
        <nav class="seg db-seg" aria-label="Activity filter">
            <?php foreach ($feedTabs as $k => $t): ?><a href="<?= e(url('/' . ($k !== '' ? '?feed=' . $k : ''))) ?>" class="<?= $feed === $k ? 'on' : '' ?>" <?= $feed === $k ? 'aria-current="page"' : '' ?>><?= e($t) ?></a><?php endforeach; ?>
        </nav>
        <ul class="convlist db-list">
        <?php foreach ($items as $c): list($subj, $snip) = $lastLine($c['email']); $nm = $who($c['email']); $co = $names[$c['email']]['company'] ?? ''; ?>
            <li class="crow<?= $c['unread'] ? ' unread' : '' ?>">
                <a class="conv" href="<?= e(url('/inbox?box=all&e=' . rawurlencode($c['email']))) ?>">
                    <span class="avatar sm" aria-hidden="true"><?= e(strtoupper(substr($nm, 0, 1))) ?></span>
                    <span class="conv-main">
                        <span class="conv-top"><b><?= e($nm) ?><?= $co ? ' <span class="muted db-co">· ' . e($co) . '</span>' : '' ?></b><time datetime="<?= e($c['last_at']) ?>"><?= e(ago($c['last_at'])) ?></time></span>
                        <span class="conv-sub"><?= e($subj ?: '(no subject)') ?></span>
                        <span class="conv-snip"><?= e(mb_substr($snip, 0, 110)) ?></span>
                        <span class="conv-chips"><?= badge($c['status']) ?>
                            <?php if ($c['clicked']): ?><span class="clicked"><?= icon('link', 13) ?>Clicked <?= (int)$c['clicks'] ?>×</span><?php endif; ?>
                            <?php if ($c['opened']): ?><span class="opened"><?= icon('eye', 13) ?>Opened <?= (int)$c['opens'] ?>×</span><?php endif; ?>
                            <?php foreach ($c['tags'] as $tid) if (isset(all_tags()[$tid])) echo tag_chip(all_tags()[$tid]); ?>
                            <?php if ($c['unread']): ?><span class="sr-only">Unread reply</span><?php endif; ?></span>
                    </span>
                    <span class="db-go" aria-hidden="true"><?= icon('arrow-right', 16) ?></span>
                </a>
            </li>
        <?php endforeach; ?>
        </ul>
        <?php if (!$items): ?><div class="db-empty"><span class="tile t-blue"><?= icon('mail', 20) ?></span>
            <p><?= $feed === '' ? 'No emails yet. Research a lead and write your first one.' : 'Nothing here right now.' ?></p>
            <?php if ($feed === ''): ?><a class="btn" href="<?= e(url('/compose')) ?>"><?= icon('pen', 16) ?>Write email</a><?php endif; ?></div><?php endif; ?>
    </section>

    <div class="db-side">
        <section class="db-card" aria-labelledby="h-funnel">
            <div class="db-card-head"><h3 id="h-funnel">Outreach funnel</h3><span class="db-per">people · 30 days</span></div>
            <ol class="db-funnel">
                <?php foreach ([['Emailed', $fun['emailed'], 'var(--ink-2)'], ['Opened', $fun['opened'], 'var(--violet)'], ['Clicked', $fun['clicked'], '#0e7490'], ['Replied', $fun['replied'], 'var(--ok)']] as $f): $w = $fun['emailed'] ? max(2, round($f[1] / $fun['emailed'] * 100)) : 0; ?>
                <li><span class="fl">
                        <span><?= e($f[0]) ?></span><b><?= $f[1] ?><?php if ($f[0] !== 'Emailed' && $fun['emailed']): ?> <small><?= $fmtPct($pct($f[1], $fun['emailed'])) ?>%</small><?php endif; ?></b></span>
                    <span class="fb" aria-hidden="true"><i style="width:<?= $f[1] ? $w : 0 ?>%;background:<?= $f[2] ?>"></i></span></li>
                <?php endforeach; ?>
            </ol>
            <p class="db-foot">Opens and clicks only count emails sent with tracking on.</p>
        </section>

        <section class="db-card" aria-labelledby="h-touch">
            <div class="db-card-head"><h3 id="h-touch">Which email got the reply</h3><span class="db-per">all time</span></div>
            <?php if ($touchTotal): ?>
            <ul class="db-touch">
                <?php foreach ([1 => 'First email', 2 => 'Follow-up 1', 3 => 'Follow-up 2 or later'] as $k => $l): ?>
                <li><span><?= e($l) ?></span><span class="fb" aria-hidden="true"><i style="width:<?= max($touch[$k] ? 3 : 0, round($touch[$k] / $touchTotal * 100)) ?>%"></i></span><b><?= $touch[$k] ?> <small><?= $fmtPct($pct($touch[$k], $touchTotal)) ?>%</small></b></li>
                <?php endforeach; ?>
            </ul>
            <p class="db-foot"><?= $touch[2] + $touch[3] ? ($touch[2] + $touch[3]) . ' of ' . $touchTotal . ' replies came from a follow-up.' : 'Follow-ups typically add 30–50% more replies. They’re waiting on the Follow-ups page.' ?></p>
            <?php else: ?><p class="muted small">Shows whether people reply to your first email or to a follow-up, once replies come in.</p><?php endif; ?>
        </section>

        <section class="db-card" aria-labelledby="h-chart">
            <div class="db-card-head"><h3 id="h-chart">Last 14 days</h3></div>
            <div class="db-totals"><div><b><?= $tot[0] ?></b><span>sent</span></div><div><b><?= $tot[1] ?></b><span>opened</span></div><div><b><?= $tot[2] ?></b><span>clicked</span></div><div><b><?= $tot[3] ?></b><span>replied</span></div></div>
            <p class="legend"><span class="key k-sent"></span>Sent</p>
            <div class="chart db-chart db-chart-sent" role="img" aria-label="Emails sent per day, last 14 days: <?= $tot[0] ?> in total">
                <?php foreach ($days as $d => $v): ?><div class="col" title="<?= e(date('j M', strtotime($d))) ?>: <?= $v[0] ?> sent"><div class="trio"><i style="height:<?= round($v[0] / $max * 100) ?>%"></i></div><b><?= e(substr($d, 8)) ?></b></div><?php endforeach; ?>
            </div>
            <p class="legend"><span class="key k-open"></span>Opened <span class="key k-click"></span>Clicked <span class="key k-rep"></span>Replied</p>
            <div class="chart db-chart db-chart-eng" role="img" aria-label="Opens, clicks and replies per day: <?= $tot[1] ?> opens, <?= $tot[2] ?> clicks, <?= $tot[3] ?> replies">
                <?php foreach ($days as $d => $v): ?><div class="col" title="<?= e(date('j M', strtotime($d))) ?>: <?= $v[1] ?> opened, <?= $v[2] ?> clicked, <?= $v[3] ?> replied">
                    <div class="trio"><i class="o" style="height:<?= round($v[1] / $maxSmall * 100) ?>%"></i><i class="c" style="height:<?= round($v[2] / $maxSmall * 100) ?>%"></i><i class="r" style="height:<?= round($v[3] / $maxSmall * 100) ?>%"></i></div>
                    <b><?= e(substr($d, 8)) ?></b></div><?php endforeach; ?>
            </div>
        </section>

        <section class="db-card" aria-labelledby="h-camp">
            <div class="db-card-head"><h3 id="h-camp">Campaigns</h3><a class="btn ghost sm" href="<?= e(url('/tags')) ?>">Manage</a></div>
            <?php if (!$camps): ?><p class="muted small">Tag emails with a campaign (e.g. “Google Maps outreach”) to compare which source works best. <a href="<?= e(url('/tags')) ?>">Create one</a>.</p><?php endif; ?>
            <ul class="db-camps">
            <?php foreach ($camps as $t): $or = $pct($t['opened'], $t['sent']); $rr = $pct($t['replied'], $t['people']); ?>
                <li><a href="<?= e(url('/inbox?box=all&t=' . $t['id'])) ?>">
                    <span class="db-camp-top"><?= tag_chip($t) ?><span class="muted small"><?= (int)$t['sent'] ?> sent · <?= (int)$t['people'] ?> people</span></span>
                    <?php if ((int)$t['sent'] === 0): ?><span class="db-note">No emails tagged yet. Tick “<?= e($t['name']) ?>” in Compose to track it.</span>
                    <?php else: ?>
                    <span class="db-meter"><span class="db-ml">Opened</span><span class="db-mb"><i style="width:<?= min(100, round($or)) ?>%;background:<?= e($t['color']) ?>"></i></span><b><?= $fmtPct($or) ?>%</b></span>
                    <span class="db-meter"><span class="db-ml">Replied</span><span class="db-mb"><i style="width:<?= min(100, round($rr)) ?>%;background:var(--ok)"></i></span><b><?= $fmtPct($rr) ?>%</b></span>
                    <?php endif; ?>
                </a></li>
            <?php endforeach; ?>
            </ul>
        </section>

        <section class="db-card" aria-labelledby="h-health">
            <div class="db-card-head"><h3 id="h-health">Setup &amp; health</h3></div>
            <?php foreach (array_slice($warn, 0, 3) as $x): ?>
                <a class="rowlink" href="<?= e(url($x[2])) ?>"><span class="tile t-gold"><?= icon('alert', 16) ?></span><span><b><?= e($x[0]) ?></b><small><?= e($x[1]) ?></small></span><span class="go"><?= icon('arrow-right', 16) ?></span></a>
            <?php endforeach; if (!$warn): ?>
                <a class="rowlink" href="<?= e(url('/settings')) ?>"><span class="tile t-ok"><?= icon('check', 16) ?></span><span><b>Everything is set up</b><small>Sending, replies, webhook and two-factor are working</small></span><span class="go"><?= icon('arrow-right', 16) ?></span></a>
            <?php endif; ?>
        </section>
    </div>
</div>
<?php layout('Dashboard', 'dashboard');
