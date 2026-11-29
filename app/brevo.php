<?php
// Minimal Brevo (Sendinblue) v3 API client.

function http_json($method, $url, $headers, $body = null) {
    $headers = array_merge(['accept: application/json', 'content-type: application/json'], $headers);
    $payload = $body === null ? null : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers]);
        if ($payload !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        $res = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
    } else {
        $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("
", $headers), 'content' => $payload ?: '', 'timeout' => 30, 'ignore_errors' => true]]);
        $res = @file_get_contents($url, false, $ctx);
        $err = $res === false ? 'connection failed' : '';
        $code = 0;
        if (!empty($http_response_header[0]) && preg_match('~\s(\d{3})\s~', $http_response_header[0], $m)) $code = (int)$m[1];
    }
    if ($res === false || $res === null) return ['code' => 0, 'data' => null, 'error' => $err ?: 'no response'];
    $data = json_decode($res, true);
    $error = '';
    if ($code >= 400) $error = is_array($data) && isset($data['message']) ? $data['message'] : (is_array($data) && isset($data['error']) ? $data['error'] : 'HTTP ' . $code);
    return ['code' => $code, 'data' => $data, 'error' => $error];
}

function brevo_call($method, $path, $body = null) {
    $key = setting('brevo_key');
    if ($key === '') return ['code' => 0, 'data' => null, 'error' => 'Brevo API key is not set'];
    return http_json($method, cfg('brevo_base', 'https://api.brevo.com/v3') . $path, ['api-key: ' . $key], $body);
}

/**
 * Send one transactional email. Returns ['ok','id','code','error','retry','fatal'].
 * retry = temporary failure (leave in queue); fatal = stop the whole run (bad key, quota).
 */
function brevo_send($to, $toName, $subject, $html, $text, $from, $replyTo, $headers = [], $tags = []) {
    $body = [
        'sender' => array_filter(['name' => $from['name'], 'email' => $from['email']]),
        'to' => [array_filter(['email' => $to, 'name' => $toName])],
        'subject' => $subject,
        'htmlContent' => $html,
        'textContent' => $text,
    ];
    if ($replyTo) $body['replyTo'] = ['email' => $replyTo];
    if ($headers) $body['headers'] = $headers;
    if ($tags) $body['tags'] = $tags;
    $r = brevo_call('POST', '/smtp/email', $body);
    $out = ['ok' => false, 'id' => '', 'code' => $r['code'], 'error' => $r['error'], 'retry' => false, 'fatal' => false];
    if ($r['code'] >= 200 && $r['code'] < 300) {
        $out['ok'] = true;
        $out['id'] = trim((string)($r['data']['messageId'] ?? ''), '<> ');
    } elseif ($r['code'] === 0 || $r['code'] >= 500 || $r['code'] === 429) {
        $out['retry'] = true;
    } elseif (in_array($r['code'], [401, 402, 403], true) || stripos($r['error'], 'limit') !== false) {
        $out['fatal'] = true;
    }
    return $out;
}
