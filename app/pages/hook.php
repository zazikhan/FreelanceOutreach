<?php
// Brevo webhook receiver: /hook/brevo?key=WEBHOOK_KEY
header('Content-Type: text/plain');
if (!hash_equals((string)cfg('webhook_key'), (string)($_GET['key'] ?? ''))) { http_response_code(403); exit('Forbidden'); }
$raw = file_get_contents('php://input');
$data = json_decode($raw, true);
if (!is_array($data)) { http_response_code(400); exit('Bad payload'); }
// Inbound leads: POST /hook/leads?key=KEY&source=ID  body: {"leads":[{"email":..,"name":..,...}]} or a bare array
if (($parts[1] ?? '') === 'leads') {
    $s = row('SELECT * FROM lead_sources WHERE id=?', [(int)($_GET['source'] ?? 0)]);
    if (!$s || !source_list_id($s)) { http_response_code(404); exit('Unknown source'); }
    $items = isset($data['leads']) ? $data['leads'] : (isset($data['email']) ? [$data] : $data);
    $c = ['added' => 0, 'dup' => 0, 'invalid' => 0, 'suppressed' => 0];
    foreach ((array)$items as $lead) if (is_array($lead)) $c[import_lead(source_list_id($s), $lead)]++;
    if ($c['added']) sync_enrollments();
    q('UPDATE lead_sources SET last_pull_at=?, total_pulled = total_pulled + ?, last_result=? WHERE id=?', [now(), $c['added'], 'Webhook: ' . json_encode($c), $s['id']]);
    echo json_encode($c);
    exit;
}
$events = isset($data['event']) ? [$data] : $data;
$n = 0;
foreach ($events as $ev) {
    if (!is_array($ev)) continue;
    try { handle_brevo_event($ev); $n++; } catch (Exception $e) { log_event('error', 'Webhook error: ' . $e->getMessage()); }
}
echo 'OK ' . $n;
