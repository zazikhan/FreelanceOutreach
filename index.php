<?php
require __DIR__ . '/app/bootstrap.php';

header('X-Robots-Tag: noindex, nofollow');
header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; font-src https://fonts.gstatic.com; img-src 'self' data: https:; frame-ancestors 'self'; base-uri 'self'; form-action 'self'");
if ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')) header('Strict-Transport-Security: max-age=31536000');

$r = trim((string)($_GET['r'] ?? ''), '/');
$parts = $r === '' ? [] : explode('/', $r);
$page = $parts[0] ?? 'dashboard';

$routes = ['dashboard', 'contacts', 'lists', 'campaigns', 'templates', 'suppressions', 'messages', 'settings', 'logs', 'sources', 'compose', 'inbox', 'replies', 'followups', 'tags', 'api', 'o', 'login', 'logout', 'u', 'c', 'hook'];
if (!in_array($page, $routes, true)) { http_response_code(404); exit('Not found'); }

$public = ['u', 'c', 'hook', 'api', 'o'];
if (!in_array($page, $public, true)) {
    start_session();
    if ($page !== 'login' && empty($_SESSION['uid'])) redirect('/login');
    if (is_post() && $page !== 'login') check_csrf();
}

include APP_DIR . '/pages/' . $page . '.php';
