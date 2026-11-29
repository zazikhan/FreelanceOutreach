<?php
// Core helpers. Kept PHP 7.4 compatible for older shared hosts.

if (!function_exists('str_contains')) { function str_contains($h, $n) { return $n === '' || strpos($h, $n) !== false; } }
if (!function_exists('str_starts_with')) { function str_starts_with($h, $n) { return strncmp($h, $n, strlen($n)) === 0; } }

function e($s) { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function cfg($k, $d = null) { global $CONFIG; return isset($CONFIG[$k]) ? $CONFIG[$k] : $d; }
function now() { return gmdate('Y-m-d H:i:s'); }
function client_ip() { return substr($_SERVER['REMOTE_ADDR'] ?? '', 0, 45); }

// ---------- database ----------
function db() {
    static $pdo;
    if (!$pdo) {
        $pdo = new PDO(
            'mysql:host=' . str_replace(':', ';port=', cfg('db_host')) . ';dbname=' . cfg('db_name') . ';charset=utf8mb4',
            cfg('db_user'), cfg('db_pass'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => true]
        );
        $pdo->exec("SET time_zone = '+00:00'");
    }
    return $pdo;
}
function q($sql, $p = []) { $s = db()->prepare($sql); $s->execute($p); return $s; }
function rows($sql, $p = []) { return q($sql, $p)->fetchAll(); }
function row($sql, $p = []) { $r = q($sql, $p)->fetch(); return $r ?: null; }
function val($sql, $p = []) { $v = q($sql, $p)->fetchColumn(); return $v === false ? null : $v; }
function last_id() { return (int)db()->lastInsertId(); }

// ---------- settings ----------
function setting_defaults() {
    return [
        'brevo_key' => '', 'from_name' => '', 'from_email' => '', 'reply_to' => '',
        'daily_limit' => '300', 'warmup_on' => '0', 'warmup_start' => '20', 'warmup_step' => '10', 'warmup_date' => '',
        'timezone' => 'UTC', 'window_start' => '09:00', 'window_end' => '17:00', 'send_days' => '1,2,3,4,5',
        'per_run' => '25', 'delay_min' => '2', 'delay_max' => '6', 'spread' => '1',
        'footer_text' => '', 'unsub_mailto' => '', 'signature_html' => '', 'signature_on' => '1', 'open_tracking' => '1', 'click_tracking' => '1', 'fu1_days' => '3', 'fu2_days' => '7', 'fu_max' => '2', 'sched_tz' => '',
        'fu1_tpl' => "Hi {{first_name|there}},\n\nJust bringing this back to the top of your inbox in case it got buried. Happy to share the idea I had for {{company|your business}}, it only takes a minute to look at.\n\n{{sender_name}}",
        'fu2_tpl' => "Hi {{first_name|there}},\n\nLast note from me, I promise. If this isn't a priority for {{company|you}} right now, no problem at all. If it is, just reply and I'll send it over.\n\n{{sender_name}}", 'tol_base' => 'https://tieroneleads.com', 'tol_key' => '', 'cron_last' => '', 'cron_summary' => '', 'last_error' => '',
    ];
}
function setting($k, $d = null) {
    if (!isset($GLOBALS['_settings'])) {
        $GLOBALS['_settings'] = setting_defaults();
        foreach (rows('SELECT k, v FROM settings') as $r) $GLOBALS['_settings'][$r['k']] = $r['v'];
    }
    return isset($GLOBALS['_settings'][$k]) ? $GLOBALS['_settings'][$k] : $d;
}
function set_setting($k, $v) {
    q('REPLACE INTO settings (k, v) VALUES (?, ?)', [$k, (string)$v]);
    setting('x');
    $GLOBALS['_settings'][$k] = (string)$v;
}

function log_event($level, $msg) {
    try { q('INSERT INTO logs (level, msg, ip, created_at) VALUES (?,?,?,?)', [$level, mb_substr((string)$msg, 0, 2000), client_ip(), now()]); } catch (Exception $e) {}
}

// ---------- time ----------
function tz() { try { return new DateTimeZone(setting('timezone', 'UTC')); } catch (Exception $e) { return new DateTimeZone('UTC'); } }
function fdt($utc, $fmt = 'M j, H:i') {
    if (!$utc) return '—';
    $d = new DateTime($utc, new DateTimeZone('UTC'));
    $d->setTimezone(tz());
    return $d->format($fmt);
}
function today_start_utc() {
    $d = new DateTime('today', tz());
    $d->setTimezone(new DateTimeZone('UTC'));
    return $d->format('Y-m-d H:i:s');
}

// ---------- web helpers ----------
function base_path() { $d = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/'); return $d; }
function url($p = '/') { return base_path() . $p; }
function asset($p) { $f = ROOT_DIR . $p; return url($p) . (is_file($f) ? '?v=' . filemtime($f) : ''); }
function abs_url($p = '/') { return rtrim(cfg('base_url', ''), '/') . $p; }
function redirect($p) { header('Location: ' . (preg_match('~^https?://~', $p) ? $p : url($p))); exit; }
function flash($msg, $type = 'ok') { $_SESSION['flash'][] = [$type, $msg]; }
function csrf() { if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16)); return $_SESSION['csrf']; }
function csrf_field() { return '<input type="hidden" name="_csrf" value="' . e(csrf()) . '">'; }
function check_csrf() {
    if (!isset($_POST['_csrf']) || !hash_equals(csrf(), (string)$_POST['_csrf'])) { http_response_code(400); exit('Invalid or expired form token. Go back, refresh and try again.'); }
}
function is_post() { return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'; }
function post($k, $d = '') { return isset($_POST[$k]) ? trim((string)$_POST[$k]) : $d; }
function layout($title, $active = '') {
    $content = ob_get_clean();
    include APP_DIR . '/views/layout.php';
    exit;
}
function qs($over = []) {
    $a = array_merge($_GET, $over);
    unset($a['r']);
    foreach ($a as $k => $v) if ($v === '' || $v === null) unset($a[$k]);
    return $a ? '?' . http_build_query($a) : '';
}
function paginate($total, $per, &$page) {
    $pages = max(1, (int)ceil($total / $per));
    $page = max(1, min($pages, (int)$page));
    return [($page - 1) * $per, $pages];
}
function pager($page, $pages) {
    if ($pages <= 1) return '';
    $h = '<div class="pager">';
    if ($page > 1) $h .= '<a href="' . e(qs(['page' => $page - 1])) . '">&laquo; Prev</a>';
    $h .= '<span>Page ' . $page . ' of ' . $pages . '</span>';
    if ($page < $pages) $h .= '<a href="' . e(qs(['page' => $page + 1])) . '">Next &raquo;</a>';
    return $h . '</div>';
}
function opts($arr, $sel) {
    $h = '';
    foreach ($arr as $v => $l) $h .= '<option value="' . e($v) . '"' . ((string)$v === (string)$sel ? ' selected' : '') . '>' . e($l) . '</option>';
    return $h;
}
function badge($status) { return '<span class="badge b-' . e($status) . '">' . e($status) . '</span>'; }
function pct($a, $b) { return $b > 0 ? round($a / $b * 100, 1) . '%' : '—'; }

// ---------- validation / text ----------
function valid_email($e) { return strlen($e) <= 190 && filter_var($e, FILTER_VALIDATE_EMAIL) !== false; }
function norm_key($s) { return trim(preg_replace('/[^a-z0-9]+/', '_', strtolower((string)$s)), '_'); }
function is_role_address($email) {
    return (bool)preg_match('/^(info|admin|support|sales|contact|hello|office|help|billing|noreply|no-reply|postmaster|abuse|webmaster|team|hr|jobs|careers|marketing|press|enquiries|inquiries)@/i', $email);
}

function merge($s, $vars, $escape) {
    return preg_replace_callback('/\{\{\s*([a-z0-9_]+)\s*(?:\|([^}]*))?\}\}/i', function ($m) use ($vars, $escape) {
        $k = strtolower($m[1]);
        $v = isset($vars[$k]) ? (string)$vars[$k] : '';
        if (trim($v) === '' && isset($m[2])) $v = trim($m[2]);
        return $escape ? e($v) : $v;
    }, (string)$s);
}
function spin($s) {
    $n = 0;
    do {
        $s = preg_replace_callback('/\{([^{}]*\|[^{}]*)\}/', function ($m) {
            $o = explode('|', $m[1]);
            return $o[array_rand($o)];
        }, $s, -1, $c);
    } while ($c > 0 && ++$n < 10);
    return $s;
}
function body_to_html($b) {
    $b = str_replace(["\r\n", "\r"], "\n", (string)$b);
    if (preg_match('/<(p|br|div|table|a|b|i|strong|em|ul|ol|li|h[1-6])[\s>\/]/i', $b)) return $b;
    $h = e($b);
    $h = preg_replace_callback('~(https?://[^\s<]+)~i', function ($m) {
        $u = $m[1]; $tail = '';
        while ($u !== '' && strpos('.,;:!?)', substr($u, -1)) !== false) { $tail = substr($u, -1) . $tail; $u = substr($u, 0, -1); }
        return '<a href="' . $u . '">' . $u . '</a>' . $tail;
    }, $h);
    $paras = preg_split('/\n{2,}/', trim($h));
    $out = '';
    foreach ($paras as $p) $out .= '<p style="margin:0 0 14px">' . nl2br($p, false) . '</p>';
    return '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.55;color:#222">' . $out . '</div>';
}
function html_to_text($h) {
    $h = preg_replace('~<(style|script)[^>]*>.*?</\1>~is', '', $h);
    $h = preg_replace_callback('~<a\s[^>]*href=["\']([^"\']+)["\'][^>]*>(.*?)</a>~is', function ($m) {
        $t = trim(strip_tags($m[2]));
        return ($t === '' || $t === $m[1]) ? $m[1] : $t . ' (' . $m[1] . ')';
    }, $h);
    $h = preg_replace('~</p>|</h[1-6]>~i', "\n\n", $h);
    $h = preg_replace('~<br\s*/?>|</div>|</li>|</tr>~i', "\n", $h);
    $t = html_entity_decode(strip_tags($h), ENT_QUOTES, 'UTF-8');
    $t = preg_replace("/[ \t]+\n/", "\n", $t);
    return trim(preg_replace("/\n{3,}/", "\n\n", $t));
}
function b64u($s) { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function b64u_dec($s) { return base64_decode(strtr($s, '-_', '+/')); }
function sign($data) { return substr(hash_hmac('sha256', $data, cfg('secret')), 0, 16); }

// ---------- icons (Lucide-style, 24px stroke) ----------
function icon($name, $size = 18) {
    static $p = [
        'home' => '<path d="m3 9 9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/>',
        'send' => '<path d="m22 2-7 20-4-9-9-4Z"/><path d="M22 2 11 13"/>',
        'users' => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
        'list' => '<line x1="8" x2="21" y1="6" y2="6"/><line x1="8" x2="21" y1="12" y2="12"/><line x1="8" x2="21" y1="18" y2="18"/><line x1="3" x2="3.01" y1="6" y2="6"/><line x1="3" x2="3.01" y1="12" y2="12"/><line x1="3" x2="3.01" y1="18" y2="18"/>',
        'file' => '<path d="M14.5 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7.5L14.5 2z"/><polyline points="14 2 14 8 20 8"/>',
        'inbox' => '<polyline points="22 12 16 12 14 15 10 15 8 12 2 12"/><path d="M5.45 5.11 2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z"/>',
        'ban' => '<circle cx="12" cy="12" r="10"/><path d="m4.9 4.9 14.2 14.2"/>',
        'settings' => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 4.68 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.68a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/>',
        'activity' => '<polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/>',
        'target' => '<circle cx="12" cy="12" r="10"/><circle cx="12" cy="12" r="6"/><circle cx="12" cy="12" r="2"/>',
        'bell' => '<path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/>',
        'search' => '<circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/>',
        'check' => '<polyline points="20 6 9 17 4 12"/>',
        'clock' => '<circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>',
        'star' => '<polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/>',
        'archive' => '<rect width="20" height="5" x="2" y="3" rx="1"/><path d="M4 8v11a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8"/><path d="M10 12h4"/>',
        'trash' => '<path d="M3 6h18"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6"/><path d="M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/>',
        'folder' => '<path d="M20 20a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2h-7.9a2 2 0 0 1-1.69-.9L9.6 3.9A2 2 0 0 0 7.93 3H4a2 2 0 0 0-2 2v13a2 2 0 0 0 2 2Z"/>',
        'tag' => '<path d="M12.59 2.59A2 2 0 0 0 11.17 2H4a2 2 0 0 0-2 2v7.17a2 2 0 0 0 .59 1.42l8.71 8.71a2.43 2.43 0 0 0 3.42 0l6.58-6.58a2.43 2.43 0 0 0 0-3.42z"/><circle cx="7.5" cy="7.5" r=".5" fill="currentColor"/>',
        'reply' => '<polyline points="9 17 4 12 9 7"/><path d="M20 18v-2a4 4 0 0 0-4-4H4"/>',
        'pen' => '<path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"/>',
        'filter' => '<polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"/>',
        'panel' => '<rect width="18" height="18" x="3" y="3" rx="2"/><path d="M9 3v18"/>',
        'link' => '<path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/>',
        'repeat' => '<path d="m17 2 4 4-4 4"/><path d="M3 11v-1a4 4 0 0 1 4-4h14"/><path d="m7 22-4-4 4-4"/><path d="M21 13v1a4 4 0 0 1-4 4H3"/>',
        'arrow-left' => '<path d="M19 12H5"/><path d="m12 19-7-7 7-7"/>',
        'arrow-right' => '<path d="M5 12h14"/><path d="m12 5 7 7-7 7"/>',
        'arrow-up-right' => '<path d="M7 7h10v10"/><path d="M7 17 17 7"/>',
        'alert' => '<path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3"/><path d="M12 9v4"/><path d="M12 17h.01"/>',
        'shield' => '<path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/>',
        'message' => '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>',
        'calendar' => '<rect width="18" height="18" x="3" y="4" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/>',
        'log-out' => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" x2="9" y1="12" y2="12"/>',
        'mail' => '<rect width="20" height="16" x="2" y="4" rx="2"/><path d="m22 7-8.97 5.7a1.94 1.94 0 0 1-2.06 0L2 7"/>',
        'trending-up' => '<polyline points="22 7 13.5 15.5 8.5 10.5 2 17"/><polyline points="16 7 22 7 22 13"/>',
        'eye' => '<path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/>',
    ];
    return '<svg class="ic" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . ($p[$name] ?? '') . '</svg>';
}

function logo_mark($size = 34) {
    static $n = 0; $n++;
    return '<svg class="logo" width="' . $size . '" height="' . $size . '" viewBox="0 0 48 48" role="img" aria-label="Outreach" xmlns="http://www.w3.org/2000/svg">'
        . '<defs><linearGradient id="lg' . $n . '" x1="6" y1="4" x2="42" y2="44" gradientUnits="userSpaceOnUse"><stop stop-color="#FF8F5E"/><stop offset="1" stop-color="#E5482A"/></linearGradient></defs>'
        . '<rect width="48" height="48" rx="13" fill="url(#lg' . $n . ')"/>'
        . '<path d="M9 31c3.5 8.5 15 12.5 24 7" fill="none" stroke="#FFFFFF" stroke-opacity=".45" stroke-width="2.4" stroke-linecap="round"/>'
        . '<path d="M35.5 11.5 13.8 20.2c-.9.4-.8 1.7.2 2l7.4 2.2 2.2 7.4c.3 1 1.6 1.1 2 .2l8.6-21.7c.4-1-.6-1.9-1.5-1.5Z" fill="#FFFFFF"/>'
        . '<path d="m21.4 24.4 8.3-7.3" stroke="#E5482A" stroke-width="2.2" stroke-linecap="round"/></svg>';
}
// Developer credit. Shown on the login screen and in the app footer.
function dev_credit() {
    return '<p class="devcredit">Developed by <a href="https://www.naumansaeed.com" target="_blank" rel="noopener">Nauman Saeed</a>'
        . ' <span aria-hidden="true">·</span> <a href="https://www.naumansaeed.com" target="_blank" rel="noopener">www.NaumanSaeed.com</a>'
        . ' <span aria-hidden="true">·</span> <a href="mailto:info@naumansaeed.com">info@naumansaeed.com</a></p>';
}
function wordmark() { return '<span class="wordmark"><b>Out</b><i>reach</i></span>'; }

// ---------- CSV export safety (spreadsheet formula injection) ----------
function csv_safe($v) { $v = (string)$v; return preg_match('/^[=+\-@	
]/', $v) ? "'" . $v : $v; }

// ---------- TOTP (RFC 6238) for two-factor login ----------
function b32_encode($bin) {
    $map = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; $bits = '';
    foreach (str_split($bin) as $c) $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
    $out = '';
    foreach (str_split($bits, 5) as $b) $out .= $map[bindec(str_pad($b, 5, '0'))];
    return $out;
}
function b32_decode($s) {
    $map = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; $s = strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $s)); $bits = '';
    foreach (str_split($s) as $c) $bits .= str_pad(decbin(strpos($map, $c)), 5, '0', STR_PAD_LEFT);
    $out = '';
    foreach (str_split($bits, 8) as $b) if (strlen($b) === 8) $out .= chr(bindec($b));
    return $out;
}
function totp_code($secret, $step) {
    $h = hash_hmac('sha1', pack('N', 0) . pack('N', $step), b32_decode($secret), true);
    $o = ord($h[19]) & 15;
    $v = ((ord($h[$o]) & 0x7f) << 24) | (ord($h[$o + 1]) << 16) | (ord($h[$o + 2]) << 8) | ord($h[$o + 3]);
    return str_pad((string)($v % 1000000), 6, '0', STR_PAD_LEFT);
}
/** Accepts the current code +/- one 30s step. Sets $stepUsed so a code can't be replayed. */
function totp_verify($secret, $code, &$stepUsed) {
    $code = preg_replace('/\D/', '', (string)$code);
    if (strlen($code) !== 6) return false;
    $now = (int)floor(time() / 30);
    for ($i = -1; $i <= 1; $i++) if (hash_equals(totp_code($secret, $now + $i), $code)) { $stepUsed = $now + $i; return true; }
    return false;
}

// ---------- campaign tags, folders, relative time ----------
function tag_colors() {
    // all pass 4.5:1 as text on their 12% tint and as white-on-colour
    return ['#0d9488' => 'Teal', '#2563eb' => 'Blue', '#7c3aed' => 'Violet', '#b45309' => 'Amber', '#be123c' => 'Rose', '#15803d' => 'Green', '#0e7490' => 'Cyan', '#475569' => 'Slate'];
}
function all_tags() { static $t; if ($t === null) { $t = []; foreach (rows('SELECT * FROM tags ORDER BY name') as $r) $t[(int)$r['id']] = $r; } return $t; }
function all_folders() { static $f; if ($f === null) { $f = []; foreach (rows('SELECT * FROM folders ORDER BY name') as $r) $f[(int)$r['id']] = $r; } return $f; }
function tag_chip($t) { return '<span class="tag" style="--c:' . e($t['color']) . '"><i aria-hidden="true"></i>' . e($t['name']) . '</span>'; }
function ago($utc) {
    if (!$utc) return '';
    $d = time() - strtotime($utc . ' UTC');
    if ($d < 60) return 'now';
    if ($d < 3600) return floor($d / 60) . 'm';
    if ($d < 86400) return floor($d / 3600) . 'h';
    return fdt($utc, 'j M');
}

// ---------- timezones offered for "send later" (your markets first) ----------
function tz_options() {
    return [
        'United States' => ['America/New_York' => 'US Eastern (New York)', 'America/Chicago' => 'US Central (Chicago)', 'America/Denver' => 'US Mountain (Denver)',
                            'America/Phoenix' => 'Arizona (Phoenix)', 'America/Los_Angeles' => 'US Pacific (Los Angeles)', 'America/Anchorage' => 'Alaska', 'Pacific/Honolulu' => 'Hawaii'],
        'Canada' => ['America/Toronto' => 'Ontario / Quebec (Toronto)', 'America/Winnipeg' => 'Manitoba (Winnipeg)', 'America/Regina' => 'Saskatchewan (Regina)',
                     'America/Edmonton' => 'Alberta (Edmonton)', 'America/Vancouver' => 'British Columbia (Vancouver)', 'America/Halifax' => 'Atlantic (Halifax)', 'America/St_Johns' => 'Newfoundland'],
        'UK & Ireland' => ['Europe/London' => 'United Kingdom (London)', 'Europe/Dublin' => 'Ireland (Dublin)'],
        'Europe' => ['Europe/Paris' => 'France (Paris)', 'Europe/Berlin' => 'Germany (Berlin)', 'Europe/Amsterdam' => 'Netherlands (Amsterdam)', 'Europe/Zurich' => 'Switzerland (Zurich)',
                     'Europe/Stockholm' => 'Sweden (Stockholm)', 'Europe/Oslo' => 'Norway (Oslo)', 'Europe/Copenhagen' => 'Denmark (Copenhagen)'],
        'Asia-Pacific' => ['Australia/Sydney' => 'Australia – NSW/ACT (Sydney)', 'Australia/Melbourne' => 'Australia – VIC (Melbourne)', 'Australia/Brisbane' => 'Australia – QLD (Brisbane)',
                           'Australia/Adelaide' => 'Australia – SA (Adelaide)', 'Australia/Perth' => 'Australia – WA (Perth)', 'Pacific/Auckland' => 'New Zealand (Auckland)',
                           'Asia/Singapore' => 'Singapore', 'Asia/Dubai' => 'UAE (Dubai)', 'Asia/Karachi' => 'Pakistan (Karachi)'],
    ];
}
function tz_valid($tz) { foreach (tz_options() as $g) if (isset($g[$tz])) return true; return false; }
function tz_label($tz) { foreach (tz_options() as $g) if (isset($g[$tz])) return $g[$tz]; return $tz; }
/** Local date + time in a timezone -> UTC "Y-m-d H:i:s", or null if invalid. */
function sched_to_utc($date, $time, $tz) {
    if (!tz_valid($tz) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$date) || !preg_match('/^\d{2}:\d{2}$/', (string)$time)) return null;
    try { $d = new DateTime($date . ' ' . $time . ':00', new DateTimeZone($tz)); } catch (Exception $e) { return null; }
    $d->setTimezone(new DateTimeZone('UTC'));
    return $d->format('Y-m-d H:i:s');
}
function in_tz($utc, $tz, $fmt = 'D j M, g:i a') {
    $d = new DateTime($utc, new DateTimeZone('UTC'));
    try { $d->setTimezone(new DateTimeZone($tz)); } catch (Exception $e) {}
    return $d->format($fmt);
}

// ---------- email signature ----------
/** Keep a pasted HTML signature safe: no scripts, embeds, forms, event handlers or javascript: links. */
function sig_clean($h) {
    $h = (string)$h;
    if (!mb_check_encoding($h, "UTF-8")) $h = mb_convert_encoding($h, "UTF-8", "Windows-1252");
    $h = preg_replace('~<(script|style|iframe|object|embed|form|input|button|textarea|select|link|meta|base)\b[^>]*>.*?</\1>~is', '', $h);
    $h = preg_replace('~<(script|style|iframe|object|embed|form|input|button|textarea|select|link|meta|base)\b[^>]*/?>~is', '', $h);
    $h = preg_replace('~\son[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)~i', '', $h);
    $h = preg_replace('~(href|src)\s*=\s*(["\']?)\s*(javascript|vbscript|data):[^"\'\s>]*\2~i', '$1="#"', $h);
    return trim(mb_substr($h, 0, 20000));
}
function signature_html() { return setting('signature_html') !== '' ? setting('signature_html') : ''; }
