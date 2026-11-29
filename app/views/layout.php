<?php
$groups = [
    'MAIN' => ['dashboard' => ['Dashboard', '/', 'home'], 'replies' => ['Replies', '/replies', 'message'], 'compose' => ['Compose', '/compose', 'mail'],
               'inbox' => ['Mailbox', '/inbox', 'inbox'], 'followups' => ['Follow-ups', '/followups', 'repeat'], 'suppressions' => ['Unsubscribes', '/suppressions', 'ban']],
    'WORKSPACE' => ['tags' => ['Campaigns & folders', '/tags', 'tag'], 'settings' => ['Settings', '/settings', 'settings'], 'logs' => ['System log', '/logs', 'activity']],
];
$flashes = $_SESSION['flash'] ?? [];
unset($_SESSION['flash']);
$me = (string)setting('admin_user', 'admin');
$initial = strtoupper(substr($me, 0, 1));
$sentToday = sent_today(); $dayLimit = daily_limit();
$headRight = $GLOBALS['headRight'] ?? '';
$collapsed = ($_COOKIE['sb'] ?? '') === 'c';
try { $fuDue = count(followups_due()); } catch (Exception $e) { $fuDue = 0; }
try { $unreadReplies = (int)val("SELECT COUNT(*) FROM inbox WHERE is_read=0 AND kind='reply' AND matched=1"); } catch (Exception $e) { $unreadReplies = 0; }
try { $needsReply = needs_reply_count(); } catch (Exception $e) { $needsReply = 0; }
?><!doctype html>
<html lang="en"<?= $collapsed ? ' class="sb-c"' : '' ?>><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><meta name="theme-color" content="#f1f2f4">
<meta name="robots" content="noindex,nofollow"><title><?= e($title) ?> — Outreach</title>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap">
<link rel="icon" type="image/svg+xml" href="<?= e(asset('/assets/favicon.svg')) ?>">
<link rel="stylesheet" href="<?= e(asset('/assets/style.css')) ?>"></head>
<body>
<a class="skip" href="#main">Skip to content</a>
<aside class="side" id="sidebar">
    <div class="side-top">
        <a class="brand" href="<?= e(url('/')) ?>" aria-label="Outreach home"><?= logo_mark(36) ?><?= wordmark() ?></a>
        <button type="button" class="side-toggle" data-side-toggle aria-controls="sidebar" aria-expanded="<?= $collapsed ? 'false' : 'true' ?>"
            aria-label="<?= $collapsed ? 'Expand sidebar' : 'Collapse sidebar' ?>" title="<?= $collapsed ? 'Expand sidebar' : 'Collapse sidebar' ?>"><?= icon('panel', 17) ?></button>
    </div>
    <?php foreach ($groups as $label => $items): ?>
        <div class="navlabel"><?= e($label === 'MAIN' ? 'MENU' : $label) ?></div>
        <nav aria-label="<?= e($label === 'MAIN' ? 'Menu' : 'Workspace') ?>">
            <?php foreach ($items as $k => $n): ?><a href="<?= e(url($n[1])) ?>" <?= $k === $active ? 'class="on" aria-current="page"' : '' ?>><?= icon($n[2]) ?><span class="nl"><?= e($n[0]) ?></span><span class="tip" aria-hidden="true"><?= e($n[0]) ?></span><?php if ($k === 'replies' && $needsReply): ?><span class="navbadge nb-hot" title="Waiting for your reply"><?= $needsReply ?><span class="sr-only"> waiting for your reply</span></span><?php endif; ?><?php if ($k === 'inbox' && $unreadReplies): ?><span class="navbadge nb-soft"><?= $unreadReplies ?><span class="sr-only"> unread</span></span><?php endif; ?><?php if ($k === 'followups' && $fuDue): ?><span class="navbadge nb-soft"><?= $fuDue ?><span class="sr-only"> due</span></span><?php endif; ?></a><?php endforeach; ?>
        </nav>
    <?php endforeach; ?>
    <div class="usercard"><span class="avatar" aria-hidden="true"><?= e($initial) ?></span>
        <div class="who"><b><?= e(ucfirst($me)) ?></b><small>Admin</small></div>
        <a href="<?= e(url('/logout?t=' . csrf())) ?>" aria-label="Log out" title="Log out"><?= icon('log-out') ?></a></div>
</aside>
<div class="shell">
    <header class="topbar">
        <a class="top-brand only-sm" href="<?= e(url('/')) ?>" aria-label="Outreach home"><?= logo_mark(32) ?></a>
        <div class="top-title hide-sm"><h1><?= e($title) ?></h1><?php if ($headRight !== ''): ?><div class="top-head"><?= $headRight ?></div><?php endif; ?></div>
        <form class="search" action="<?= e(url('/inbox')) ?>" method="get" role="search"><?= icon('search') ?>
            <input type="search" name="q" placeholder="Search people…" aria-label="Search conversations"></form>
        <div class="top-actions">
            <span class="pill<?= $sentToday < $dayLimit ? ' live' : '' ?>" title="Emails sent today"><span class="dot"></span><?= $sentToday ?> / <?= $dayLimit ?> sent today</span>
            <a class="iconbtn" href="<?= e(url('/replies')) ?>" aria-label="Replies<?= $needsReply ? ', ' . $needsReply . ' waiting for you' : '' ?>"><?= icon('bell') ?><?php if ($needsReply || $unreadReplies): ?><span class="badge-dot"></span><?php endif; ?></a>
            <span class="avatar hide-sm" aria-hidden="true"><?= e($initial) ?></span>
            <a class="iconbtn only-sm" href="<?= e(url('/logout?t=' . csrf())) ?>" aria-label="Log out"><?= icon('log-out') ?></a>
        </div>
    </header>
    <main id="main">
        <div class="pagehead only-sm-block"><h2 class="h1"><?= e($title) ?></h2><?= $headRight ?></div>
        <?php foreach ($flashes as $f): ?><div class="flash <?= e($f[0]) ?>" role="status"><?= e($f[1]) ?></div><?php endforeach; ?>
        <?= $content ?>
        <footer class="appfoot"><?= dev_credit() ?></footer>
    </main>
</div>
<nav class="bottomnav" aria-label="Main">
    <?php foreach (['replies' => ['Replies', '/replies', 'message'], 'inbox' => ['Mailbox', '/inbox', 'inbox'], 'compose' => ['Compose', '/compose', 'mail'],
                    'followups' => ['Follow-ups', '/followups', 'repeat'], 'settings' => ['Settings', '/settings', 'settings']] as $k => $n): ?>
        <a href="<?= e(url($n[1])) ?>" <?= $k === $active ? 'class="on" aria-current="page"' : '' ?>><span class="bn-ic"><?= icon($n[2], 22) ?><?php if ($k === 'replies' && $needsReply): ?><span class="bn-badge"><?= $needsReply ?><span class="sr-only"> waiting</span></span><?php endif; ?><?php if ($k === 'inbox' && $unreadReplies): ?><span class="bn-badge"><?= $unreadReplies ?><span class="sr-only"> unread</span></span><?php endif; ?><?php if ($k === 'followups' && $fuDue): ?><span class="bn-badge"><?= $fuDue ?><span class="sr-only"> due</span></span><?php endif; ?></span><span class="bn-label"><?= e($n[0]) ?></span></a>
    <?php endforeach; ?>
</nav>
<script src="<?= e(asset('/assets/app.js')) ?>"></script>
</body></html>
