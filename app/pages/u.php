<?php
// Public unsubscribe. GET shows a confirm button (so link scanners don't unsubscribe people);
// POST (button or RFC 8058 one-click from mail clients) performs it.
$token = preg_replace('/[^a-f0-9]/', '', $parts[1] ?? '');
$c = $token !== '' ? row('SELECT id, email FROM contacts WHERE token=?', [$token]) : null;
$state = 'ask';
if (!$c) {
    $state = 'bad';
} elseif (is_post()) {
    block_email($c['email'], 'unsubscribed', 'unsubscribed');
    log_event('info', 'Unsubscribed ' . $c['email']);
    $state = 'done';
}
header('Cache-Control: no-store');
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow"><title>Unsubscribe</title>
<link rel="stylesheet" href="<?= e(asset('/assets/style.css')) ?>"></head>
<body class="bare"><div class="card narrow center">
<?php if ($state === 'bad'): ?>
    <h2>Link not valid</h2><p class="muted">This unsubscribe link is invalid or expired.</p>
<?php elseif ($state === 'done'): ?>
    <h2>You're unsubscribed</h2><p class="muted"><?= e($c['email']) ?> won't receive any more emails from us. Sorry to bother you.</p>
<?php else: ?>
    <h2>Unsubscribe</h2>
    <p class="muted">Stop all emails to <strong><?= e($c['email']) ?></strong>?</p>
    <form method="post"><button class="btn" type="submit">Yes, unsubscribe me</button></form>
<?php endif; ?>
</div></body></html>
