<?php
// Click tracking redirect: /c/{messageId}/{signature}?u={base64url(url)}. Signature prevents open-redirect abuse.
$mid = (int)($parts[1] ?? 0);
$sig = (string)($parts[2] ?? '');
$target = b64u_dec((string)($_GET['u'] ?? ''));
if ($mid < 1 || !preg_match('~^https?://~i', $target) || !hash_equals(sign($mid . '|' . $target), $sig)) {
    http_response_code(404);
    exit('Link not found');
}
try {
    $m = row('SELECT id, clicks FROM messages WHERE id=?', [$mid]);
    if ($m) {
        q('UPDATE messages SET clicks = clicks + 1, first_click_at = COALESCE(first_click_at, ?) WHERE id=?', [now(), $mid]);
        q('INSERT INTO clicks (message_id, url, ip, created_at) VALUES (?,?,?,?)', [$mid, $target, client_ip(), now()]);
    }
} catch (Exception $e) {}
header('Cache-Control: no-store');
header('Location: ' . $target, true, 302);
