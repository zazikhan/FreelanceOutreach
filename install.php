<?php
// One-time web installer. Deletes itself after a successful install (except on localhost).
error_reporting(E_ALL);
$appDir = __DIR__ . '/app';
if (is_file($appDir . '/config.php')) { http_response_code(403); exit('Already installed. Delete install.php from the server.'); }

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
$guessBase = ($https ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'localhost');
$isLocal = (bool)preg_match('/^(localhost|127\.0\.0\.1)(:\d+)?$/', $_SERVER['HTTP_HOST'] ?? '');

$checks = [
    'PHP 7.4 or newer (found ' . PHP_VERSION . ')' => version_compare(PHP_VERSION, '7.4.0', '>='),
    'pdo_mysql extension' => extension_loaded('pdo_mysql'),
    'curl extension (or allow_url_fopen)' => extension_loaded('curl') || ini_get('allow_url_fopen'),
    'mbstring extension' => extension_loaded('mbstring'),
    'openssl extension' => extension_loaded('openssl'),
    'app/ folder writable' => is_writable($appDir),
];
$ok = !in_array(false, $checks, true);
$error = '';
$done = null;

if ($ok && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $f = array_map('trim', $_POST);
    try {
        if (strlen($_POST['admin_pass'] ?? '') < 10) throw new Exception('Admin password must be at least 10 characters.');
        if (($f['admin_user'] ?? '') === '') throw new Exception('Admin username is required.');
        $pdo = new PDO('mysql:host=' . str_replace(':', ';port=', $f['db_host']) . ';dbname=' . $f['db_name'] . ';charset=utf8mb4', $f['db_user'], $_POST['db_pass'] ?? '',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => true]);
        foreach (array_filter(array_map('trim', explode(";\n", file_get_contents($appDir . '/schema.sql')))) as $sql) $pdo->exec($sql);

        $secret = bin2hex(random_bytes(32));
        $cronKey = bin2hex(random_bytes(16));
        $hookKey = bin2hex(random_bytes(16));
        $config = "<?php\nreturn " . var_export([
            'db_host' => $f['db_host'], 'db_name' => $f['db_name'], 'db_user' => $f['db_user'], 'db_pass' => $_POST['db_pass'] ?? '',
            'base_url' => rtrim($f['base_url'], '/'), 'secret' => $secret, 'cron_key' => $cronKey, 'webhook_key' => $hookKey,
        ], true) . ";\n";
        if (file_put_contents($appDir . '/config.php', $config) === false) throw new Exception('Could not write app/config.php');
        @chmod($appDir . '/config.php', 0640);

        $ins = $pdo->prepare('REPLACE INTO settings (k, v) VALUES (?, ?)');
        $ins->execute(['admin_user', $f['admin_user']]);
        $ins->execute(['admin_hash', password_hash($_POST['admin_pass'], PASSWORD_DEFAULT)]);
        $ins->execute(['timezone', $f['timezone'] ?: 'UTC']);
        $done = ['base' => rtrim($f['base_url'], '/'), 'cron' => $cronKey, 'hook' => $hookKey, 'dir' => __DIR__];
        if (!$isLocal) @unlink(__FILE__);
    } catch (Exception $e) {
        $error = $e->getMessage();
    }
}
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex"><title>Install — Outreach</title>
<link rel="stylesheet" href="assets/style.css"></head>
<body class="bare"><div class="card narrow">
<h1>Install Outreach</h1>
<?php if ($done): ?>
    <p class="ok-box">Installed.<?= $isLocal ? '' : ' install.php has been removed (delete it manually if it is still there).' ?></p>
    <h3>1. Cron job (every minute is ideal, every 5 minutes minimum)</h3>
    <pre>*/5 * * * * /usr/bin/php <?= h($done['dir']) ?>/cron.php &gt;/dev/null 2&gt;&amp;1</pre>
    <p class="muted">No CLI cron? Use: <code><?= h($done['base']) ?>/cron.php?key=<?= h($done['cron']) ?></code> from an external pinger.</p>
    <h3>2. Brevo webhook URL (Transactional &rarr; Settings &rarr; Webhooks)</h3>
    <pre><?= h($done['base']) ?>/hook/brevo?key=<?= h($done['hook']) ?></pre>
    <p class="muted">Events: delivered, soft bounce, hard bounce, blocked, spam, invalid, unsubscribed. These URLs are also shown in Settings.</p>
    <p><a class="btn" href="login">Go to login</a></p>
<?php else: ?>
    <ul class="checks"><?php foreach ($checks as $l => $v): ?><li class="<?= $v ? 'pass' : 'fail' ?>"><?= $v ? '✔' : '✘' ?> <?= h($l) ?></li><?php endforeach; ?></ul>
    <?php if ($error): ?><p class="err-box"><?= h($error) ?></p><?php endif; ?>
    <?php if ($ok): ?>
    <form method="post" autocomplete="off">
        <h3>Database</h3>
        <label>Host (use host:port if not default)<input name="db_host" value="<?= h($_POST['db_host'] ?? 'localhost') ?>" required></label>
        <label>Database name<input name="db_name" value="<?= h($_POST['db_name'] ?? '') ?>" required></label>
        <label>Database user<input name="db_user" value="<?= h($_POST['db_user'] ?? '') ?>" required></label>
        <label>Database password<input type="password" name="db_pass"></label>
        <h3>App</h3>
        <label>Public URL<input name="base_url" value="<?= h($_POST['base_url'] ?? $guessBase) ?>" required></label>
        <label>Timezone<input name="timezone" value="<?= h($_POST['timezone'] ?? 'UTC') ?>" placeholder="e.g. Asia/Karachi"></label>
        <h3>Admin login</h3>
        <label>Username<input name="admin_user" value="<?= h($_POST['admin_user'] ?? 'admin') ?>" required></label>
        <label>Password (10+ chars)<input type="password" name="admin_pass" required></label>
        <button class="btn" type="submit">Install</button>
    </form>
    <?php endif; ?>
<?php endif; ?>
</div></body></html>
