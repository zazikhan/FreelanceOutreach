<?php
// Automation API. Authenticate with  Authorization: Bearer <key>  (create the key in Settings).
//   POST /api/send   {"to":"a@b.com","subject":"…","body":"…", "first_name":"", "company":"", "from_name":"", "reply_to":"", "footer":true,
//                     "campaigns":["Google Maps outreach"], "track_opens":true}
//   GET  /api/status {"sent_today":..,"limit":..,"remaining":..}
header('Content-Type: application/json');
header('Cache-Control: no-store');
// Campaign names (or ids) -> tag ids; unknown names are created so automations can tag freely.
function api_tag_ids($list) {
    $ids = [];
    foreach ((array)$list as $v) {
        if (is_int($v) || ctype_digit((string)$v)) { if (val('SELECT id FROM tags WHERE id=?', [(int)$v])) $ids[] = (int)$v; continue; }
        $n = mb_substr(trim((string)$v), 0, 80); if ($n === '') continue;
        $id = val('SELECT id FROM tags WHERE name=?', [$n]);
        if (!$id) { q('INSERT INTO tags (name, color, created_at) VALUES (?,?,?)', [$n, '#0d9488', now()]); $id = last_id(); }
        $ids[] = (int)$id;
    }
    return $ids;
}
function api_out($code, $data) { http_response_code($code); echo json_encode($data, JSON_UNESCAPED_SLASHES); exit; }

$hash = (string)setting('api_key_hash', '');
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
$token = preg_match('/^Bearer\s+(\S+)$/i', $auth, $m) ? $m[1] : '';
$ip = client_ip();
$since = gmdate('Y-m-d H:i:s', time() - 900);
if ((int)val("SELECT COUNT(*) FROM logs WHERE level='api_fail' AND ip=? AND created_at > ?", [$ip, $since]) >= 20) api_out(429, ['error' => 'Too many failed attempts']);
if ($hash === '' || $token === '' || !hash_equals($hash, hash('sha256', $token))) {
    log_event('api_fail', 'Bad API key');
    api_out(401, ['error' => 'Missing or invalid API key']);
}
if ((int)val("SELECT COUNT(*) FROM logs WHERE level='api' AND created_at > ?", [gmdate('Y-m-d H:i:s', time() - 60)]) >= 60) api_out(429, ['error' => 'Rate limit: 60 requests per minute']);
log_event('api', ($_SERVER['REQUEST_METHOD'] ?? '') . ' /api/' . ($parts[1] ?? ''));
if (mt_rand(1, 50) === 1) q("DELETE FROM logs WHERE level='api' AND created_at < ?", [gmdate('Y-m-d H:i:s', time() - 86400)]);

$act = $parts[1] ?? '';
if ($act === 'status' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    $l = daily_limit(); $n = sent_today();
    api_out(200, ['sent_today' => $n, 'limit' => $l, 'remaining' => max(0, $l - $n), 'sending_window_open' => window_state()['open']]);
}
if ($act === 'send' && is_post()) {
    $raw = file_get_contents('php://input', false, null, 0, 300000);
    $d = json_decode((string)$raw, true);
    if (!is_array($d)) api_out(400, ['error' => 'Send a JSON body with Content-Type: application/json']);
    $r = send_single($d['to'] ?? '', $d['subject'] ?? '', $d['body'] ?? '', [
        'first_name' => $d['first_name'] ?? '', 'last_name' => $d['last_name'] ?? '', 'company' => $d['company'] ?? '',
        'from_name' => $d['from_name'] ?? '', 'reply_to' => $d['reply_to'] ?? '',
        'footer' => array_key_exists('footer', $d) ? (bool)$d['footer'] : true, 'dedupe' => true,
        'track_opens' => array_key_exists('track_opens', $d) ? (bool)$d['track_opens'] : setting('open_tracking') === '1',
        'signature' => array_key_exists('signature', $d) ? (bool)$d['signature'] : setting('signature_on') === '1',
        'tags' => api_tag_ids($d['campaigns'] ?? [])]);
    if ($r['ok']) api_out(200, ['ok' => true, 'status' => 'sent', 'message_id' => $r['id'], 'contact_id' => $r['contact_id']]);
    api_out($r['code'], ['ok' => false, 'error' => $r['error']]);
}
api_out(404, ['error' => 'Unknown endpoint. Use POST /api/send or GET /api/status']);
