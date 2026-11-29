<?php
if (!empty($_SESSION['uid'])) redirect('/');
$error = '';
$totpOn = setting('totp_secret', '') !== '';
if (isset($_GET['reset'])) { unset($_SESSION['pre']); redirect('/login'); }
$step2 = $totpOn && !empty($_SESSION['pre']) && time() - (int)$_SESSION['pre'] < 300;

function login_done() {
    session_regenerate_id(true);
    unset($_SESSION['pre']);
    $_SESSION['uid'] = 1;
    $_SESSION['last'] = time();
    redirect('/');
}

if (is_post()) {
    $ip = client_ip();
    $since = gmdate('Y-m-d H:i:s', time() - 900);
    $ipFails = (int)val("SELECT COUNT(*) FROM logs WHERE level='login_fail' AND ip=? AND created_at > ?", [$ip, $since]);
    $allFails = (int)val("SELECT COUNT(*) FROM logs WHERE level='login_fail' AND created_at > ?", [$since]);
    if ($ipFails >= 8 || $allFails >= 40) {
        // locked: do not even evaluate the credentials
        $error = 'Too many failed attempts. Try again in 15 minutes.';
    } elseif ($step2 && isset($_POST['code'])) {
        $used = 0;
        if (totp_verify(setting('totp_secret'), $_POST['code'], $used) && $used > (int)setting('totp_last', 0)) {
            set_setting('totp_last', $used);
            login_done();
        }
        log_event('login_fail', 'Failed 2FA code');
        sleep(1);
        $error = 'That code is not valid. Wait for a fresh one and try again.';
    } else {
        // Always run the password hash so timing doesn't reveal whether the username exists.
        $hash = (string)setting('admin_hash');
        $pwOk = password_verify((string)($_POST['password'] ?? ''), $hash !== '' ? $hash : '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG');
        $userOk = hash_equals((string)setting('admin_user'), post('username'));
        if ($userOk && $pwOk) {
            if ($totpOn) { $_SESSION['pre'] = time(); redirect('/login'); }
            login_done();
        }
        log_event('login_fail', 'Failed login for "' . mb_substr(post('username'), 0, 60) . '"');
        sleep(1);
        $error = 'Wrong username or password.';
    }
}
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><meta name="theme-color" content="#16181d">
<meta name="robots" content="noindex,nofollow"><title>Log in — Outreach</title>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap">
<link rel="icon" type="image/svg+xml" href="<?= e(asset('/assets/favicon.svg')) ?>">
<link rel="stylesheet" href="<?= e(asset('/assets/style.css')) ?>"></head>
<body class="bare">
<div class="auth">
    <aside class="hero" aria-hidden="true">
        <div class="orb o1"></div><div class="orb o2"></div>
        <?php foreach ([8, 22, 41, 58, 74, 90] as $i => $x): ?><span class="float" style="left:<?= $x ?>%;--t:<?= 9 + ($i % 3) * 3 ?>s;--d:<?= $i * 1.7 ?>s"><?= icon($i % 2 ? 'mail' : 'send', 20 + ($i % 3) * 6) ?></span><?php endforeach; ?>
        <div class="brand rise"><?= logo_mark(40) ?><?= wordmark() ?></div>
        <div class="mid">
            <h2 class="rise" style="--d:.15s">Personal outreach, beautifully organised.</h2>
            <ul>
                <li class="rise" style="--d:.35s"><span class="tile"><?= icon('target', 16) ?></span>One researched email at a time, never bulk</li>
                <li class="rise" style="--d:.5s"><span class="tile"><?= icon('send', 16) ?></span>Opens, replies and campaigns tracked for you</li>
                <li class="rise" style="--d:.65s"><span class="tile"><?= icon('shield', 16) ?></span>Bounces and unsubscribes handled for you</li>
            </ul>
        </div>
        <small class="rise" style="--d:.8s">Outreach</small>
    </aside>
    <main class="formside">
        <div class="box rise-box">
            <h1 class="rise" style="--d:.2s"><?= $step2 ? 'Two-step check' : 'Welcome back' ?></h1>
            <p class="sub rise" style="--d:.3s"><?= $step2 ? 'Enter the 6-digit code from your authenticator app.' : 'Log in to your outreach dashboard.' ?></p>
            <?php if ($error): ?><div class="err-box" role="alert"><?= e($error) ?></div><?php endif; ?>
            <?php if ($step2): ?>
            <form method="post">
                <label class="rise" style="--d:.4s" for="c">6-digit code<input id="c" name="code" inputmode="numeric" pattern="[0-9 ]*" maxlength="7" autocomplete="one-time-code" autofocus required></label>
                <button class="btn block rise" style="--d:.5s" type="submit">Verify <?= icon('arrow-right', 16) ?></button>
                <p class="muted small" style="margin-top:12px"><a href="<?= e(url('/login?reset=1')) ?>">Start over</a></p>
            </form>
            <?php else: ?>
            <form method="post">
                <label class="rise" style="--d:.4s" for="u">Username<input id="u" name="username" autocomplete="username" autofocus required></label>
                <label class="rise" style="--d:.5s" for="p">Password
                    <span class="pw"><input id="p" type="password" name="password" autocomplete="current-password" required>
                        <button type="button" data-toggle-pw aria-label="Show password" aria-pressed="false"><?= icon('eye') ?></button></span></label>
                <button class="btn block rise" style="--d:.6s" type="submit">Log in <?= icon('arrow-right', 16) ?></button>
            </form>
            <?php endif; ?>
        </div>
        <?= dev_credit() ?>
    </main>
</div>
<script src="<?= e(asset('/assets/app.js')) ?>"></script>
</body></html>
