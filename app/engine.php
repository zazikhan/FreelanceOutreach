<?php
// Sending engine: enrollment, scheduling, rendering, suppression and Brevo event handling.

// ---------- suppression ----------
function suppressed($email) {
    $email = strtolower($email);
    $at = strrpos($email, '@');
    $domain = $at === false ? '' : substr($email, $at + 1);
    return (bool)val("SELECT 1 FROM suppressions WHERE (type='email' AND value=?) OR (type='domain' AND value=?) LIMIT 1", [$email, $domain]);
}
function add_suppression($value, $type, $reason) {
    $value = strtolower(trim($value));
    if ($value === '') return;
    q('INSERT IGNORE INTO suppressions (value, type, reason, created_at) VALUES (?,?,?,?)', [$value, $type, $reason, now()]);
}
function stop_for_email($email, $reason) {
    q("UPDATE enrollments SET status='stopped', stop_reason=? WHERE status='active' AND contact_id IN (SELECT id FROM contacts WHERE email=?)", [$reason, strtolower($email)]);
}
// Unsubscribe / bounce / complaint: suppress the address everywhere and stop all sequences.
function block_email($email, $status, $reason) {
    $email = strtolower(trim($email));
    add_suppression($email, 'email', $reason);
    q('UPDATE contacts SET status=? WHERE email=?', [$status, $email]);
    stop_for_email($email, $reason);
    q("UPDATE scheduled SET status='cancelled', error=? WHERE email=? AND status='pending'", ['Cancelled: ' . $reason, $email]);
}

// ---------- limits & schedule ----------
function daily_limit() {
    $l = max(1, (int)setting('daily_limit'));
    if (setting('warmup_on') === '1' && setting('warmup_date')) {
        $start = new DateTime(setting('warmup_date') . ' 00:00:00', tz());
        $days = max(0, (int)floor((time() - $start->getTimestamp()) / 86400));
        $l = min($l, (int)setting('warmup_start') + $days * (int)setting('warmup_step'));
    }
    return max(1, $l);
}
function sent_today() {
    return (int)val("SELECT COUNT(*) FROM messages WHERE sent_at >= ? AND status <> 'failed'", [today_start_utc()]);
}
function hm_minutes($s) { $p = explode(':', $s . ':0'); return (int)$p[0] * 60 + (int)$p[1]; }
function window_state() {
    $n = new DateTime('now', tz());
    $days = explode(',', setting('send_days'));
    if (!in_array($n->format('N'), $days, true)) return ['open' => false, 'frac' => 0, 'why' => 'Not a sending day'];
    $s = hm_minutes(setting('window_start')); $e = hm_minutes(setting('window_end'));
    $m = (int)$n->format('G') * 60 + (int)$n->format('i');
    if ($e <= $s || $m < $s || $m >= $e) return ['open' => false, 'frac' => 0, 'why' => 'Outside sending window'];
    return ['open' => true, 'frac' => min(1, ($m - $s + 5) / ($e - $s)), 'why' => ''];
}

// ---------- enrollment ----------
function sync_enrollments($campaignId = 0) {
    $sql = "INSERT IGNORE INTO enrollments (campaign_id, contact_id, next_step, next_send_at, status)
            SELECT ca.id, c.id, 1, ?, 'active' FROM campaigns ca JOIN contacts c ON c.list_id = ca.list_id
            WHERE ca.status = 'running' AND c.status = 'active'" . ($campaignId ? ' AND ca.id = ' . (int)$campaignId : '') . "
            AND NOT EXISTS (SELECT 1 FROM suppressions s WHERE (s.type='email' AND s.value = c.email)
                 OR (s.type='domain' AND c.email LIKE CONCAT('%@', s.value)))";
    return q($sql, [now()])->rowCount();
}

// ---------- rendering ----------
function contact_vars($c, $camp) {
    $v = ['email' => $c['email'], 'first_name' => $c['first_name'], 'last_name' => $c['last_name'], 'company' => $c['company'],
          'full_name' => trim($c['first_name'] . ' ' . $c['last_name'])];
    $extra = json_decode((string)($c['extra'] ?? ''), true);
    if (is_array($extra)) foreach ($extra as $k => $x) if (!isset($v[$k])) $v[$k] = $x;
    $v['sender_name'] = $camp['from_name'] !== '' ? $camp['from_name'] : setting('from_name');
    $v['unsubscribe_url'] = abs_url('/u/' . $c['token']);
    return $v;
}
function footer_html($unsub) {
    $f = trim(setting('footer_text'));
    return '<div style="margin-top:26px;padding-top:10px;border-top:1px solid #e5e5e5;font-family:Arial,sans-serif;font-size:11px;line-height:1.5;color:#888">'
        . ($f !== '' ? nl2br(e($f), false) . '<br>' : '')
        . 'Not interested? <a href="' . e($unsub) . '" style="color:#888">Unsubscribe</a></div>';
}
function track_links($html, $msgId, $skipPrefix) {
    return preg_replace_callback('/href="(https?:\/\/[^"]+)"/i', function ($m) use ($msgId, $skipPrefix) {
        $u = html_entity_decode($m[1], ENT_QUOTES);
        if (strpos($u, $skipPrefix) === 0) return $m[0];
        $sig = sign($msgId . '|' . $u);
        return 'href="' . e(abs_url('/c/' . $msgId . '/' . $sig . '?u=' . b64u($u))) . '"';
    }, $html);
}
/** Returns [subject, html, text]. $firstSubject lets a blank follow-up subject thread as "Re: ...". */
function build_email($c, $camp, $step, $msgId, $firstSubject = '', $footer = true, $signature = '') {
    $vars = contact_vars($c, $camp);
    $subject = trim(spin(merge($step['subject'], $vars, false)));
    if ($subject === '' && $firstSubject !== '') $subject = 'Re: ' . preg_replace('/^(re:\s*)+/i', '', $firstSubject);
    $html = spin(merge(body_to_html($step['body']), $vars, true));
    if ($signature !== '') $html .= '<div style="margin-top:18px">' . merge($signature, $vars, false) . '</div>';
    if ($footer && strpos($step['body'], '{{unsubscribe_url}}') === false && strpos($step['body'], '{{ unsubscribe_url }}') === false) {
        $html .= footer_html($vars['unsubscribe_url']);
    }
    $text = html_to_text($html);
    if ($camp['track_clicks'] && $msgId) $html = track_links($html, $msgId, abs_url('/u/'));
    return [$subject, $html, $text];
}

function campaign_row($id) {
    static $cache = [];
    if (!isset($cache[$id])) $cache[$id] = row('SELECT * FROM campaigns WHERE id=?', [$id]);
    return $cache[$id];
}
function step_row($cid, $pos) {
    static $cache = [];
    $k = $cid . '_' . $pos;
    if (!array_key_exists($k, $cache)) $cache[$k] = row('SELECT * FROM steps WHERE campaign_id=? AND position=?', [$cid, $pos]);
    return $cache[$k];
}
function sender_for($camp) {
    return [
        'name' => $camp['from_name'] !== '' ? $camp['from_name'] : setting('from_name'),
        'email' => $camp['from_email'] !== '' ? $camp['from_email'] : setting('from_email'),
        'reply' => $camp['reply_to'] !== '' ? $camp['reply_to'] : setting('reply_to'),
    ];
}
function unsub_headers($token) {
    $u = abs_url('/u/' . $token);
    $mail = trim(setting('unsub_mailto'));
    return [
        'List-Unsubscribe' => '<' . $u . '>' . ($mail !== '' ? ', <mailto:' . $mail . '?subject=unsubscribe>' : ''),
        'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
    ];
}

// ---------- the send loop (called by cron.php) ----------
function run_cron() {
    $out = ['sent' => 0, 'failed' => 0, 'note' => ''];
    if (!val("SELECT GET_LOCK('coldmail_run', 0)")) { $out['note'] = 'Another run is in progress'; return $out; }
    try {
        set_setting('cron_last', now());
        pull_due_sources();
        poll_inbox();
        run_scheduled();
        sync_enrollments();
        $w = window_state();
        $limit = daily_limit();
        $sent = sent_today();
        if (!$w['open']) { $out['note'] = $w['why']; return $out; }
        if (setting('brevo_key') === '') { $out['note'] = 'Brevo API key missing'; return $out; }
        $allowed = $limit - $sent;
        if (setting('spread') === '1') $allowed = min($allowed, (int)ceil($limit * $w['frac']) - $sent);
        $allowed = min($allowed, max(1, (int)setting('per_run')));
        if ($allowed <= 0) { $out['note'] = $limit - $sent <= 0 ? "Daily limit reached ($sent/$limit)" : 'Pacing: waiting for next slot'; return $out; }

        $maxExec = (int)ini_get('max_execution_time');
        $budget = PHP_SAPI === 'cli' ? 600 : ($maxExec > 0 ? max(8, $maxExec - 8) : 50);
        if (PHP_SAPI === 'cli') @set_time_limit(0);
        $t0 = microtime(true);

        while ($allowed > 0 && (microtime(true) - $t0) < $budget) {
            $e = row("SELECT e.id AS eid, e.campaign_id, e.contact_id, e.next_step, c.email, c.first_name, c.last_name, c.company, c.extra, c.status AS cstatus, c.token
                      FROM enrollments e JOIN campaigns ca ON ca.id = e.campaign_id AND ca.status = 'running'
                      JOIN contacts c ON c.id = e.contact_id
                      WHERE e.status = 'active' AND e.next_send_at <= ?
                      ORDER BY e.next_step DESC, e.next_send_at ASC LIMIT 1", [now()]);
            if (!$e) break;

            if ($e['cstatus'] !== 'active') { q("UPDATE enrollments SET status='stopped', stop_reason=? WHERE id=?", [$e['cstatus'], $e['eid']]); continue; }
            if (suppressed($e['email'])) { q("UPDATE enrollments SET status='stopped', stop_reason='suppressed' WHERE id=?", [$e['eid']]); continue; }
            $camp = campaign_row($e['campaign_id']);
            $step = step_row($e['campaign_id'], $e['next_step']);
            if (!$step || trim($step['body']) === '') { q("UPDATE enrollments SET status='done' WHERE id=?", [$e['eid']]); continue; }

            $first = row("SELECT subject FROM messages WHERE campaign_id=? AND contact_id=? AND step_pos=1 AND status<>'failed' ORDER BY id LIMIT 1", [$e['campaign_id'], $e['contact_id']]);
            $prev = row("SELECT brevo_id FROM messages WHERE campaign_id=? AND contact_id=? AND brevo_id<>'' ORDER BY id DESC LIMIT 1", [$e['campaign_id'], $e['contact_id']]);

            q('INSERT INTO messages (campaign_id, contact_id, step_pos, email, subject, status, sent_at) VALUES (?,?,?,?,?,?,?)',
                [$e['campaign_id'], $e['contact_id'], $e['next_step'], $e['email'], '', 'queued', now()]);
            $mid = last_id();
            list($subject, $html, $text) = build_email($e, $camp, $step, $mid, $first ? $first['subject'] : '');
            $s = sender_for($camp);
            $headers = unsub_headers($e['token']);
            if ($prev) { $headers['In-Reply-To'] = '<' . $prev['brevo_id'] . '>'; $headers['References'] = '<' . $prev['brevo_id'] . '>'; }
            $name = trim($e['first_name'] . ' ' . $e['last_name']);

            $r = brevo_send($e['email'], $name, $subject, $html, $text, ['name' => $s['name'], 'email' => $s['email']], $s['reply'], $headers, ['coldmail', 'c' . $e['campaign_id']]);

            if ($r['ok']) {
                q("UPDATE messages SET status='sent', subject=?, brevo_id=?, sent_at=?, body_text=? WHERE id=?", [mb_substr($subject, 0, 255), $r['id'], now(), mb_substr($text, 0, 20000), $mid]);
                $next = step_row($e['campaign_id'], $e['next_step'] + 1);
                if ($next) {
                    $due = gmdate('Y-m-d H:i:s', time() + (int)$next['delay_days'] * 86400 + rand(0, 1800));
                    q('UPDATE enrollments SET next_step=?, next_send_at=?, last_sent_at=? WHERE id=?', [$e['next_step'] + 1, $due, now(), $e['eid']]);
                } else {
                    q("UPDATE enrollments SET status='done', last_sent_at=? WHERE id=?", [now(), $e['eid']]);
                }
                $out['sent']++; $allowed--;
                $d = rand(max(0, (int)setting('delay_min')) * 1000, max((int)setting('delay_min'), (int)setting('delay_max')) * 1000);
                usleep($d * 1000);
            } else {
                $out['failed']++;
                if ($r['retry'] || $r['fatal']) {
                    q('DELETE FROM messages WHERE id=?', [$mid]); // leave enrollment due; try again next run
                    $out['note'] = 'Brevo error: ' . $r['error'];
                    set_setting('last_error', now() . ' — ' . $r['error']);
                    log_event('error', 'Send aborted (' . $r['code'] . '): ' . $r['error']);
                    break;
                }
                q("UPDATE messages SET status='failed', subject=?, error=? WHERE id=?", [mb_substr($subject, 0, 255), $r['error'], $mid]);
                q("UPDATE enrollments SET status='stopped', stop_reason='send_error' WHERE id=?", [$e['eid']]);
                log_event('error', 'Rejected ' . $e['email'] . ': ' . $r['error']);
            }
        }
        if ($out['note'] === '') $out['note'] = 'OK';
        return $out;
    } finally {
        q("SELECT RELEASE_LOCK('coldmail_run')");
        set_setting('cron_summary', now() . ' — sent ' . $out['sent'] . ', failed ' . $out['failed'] . ' — ' . $out['note']);
    }
}

// ---------- Brevo webhook events ----------
function handle_brevo_event($ev) {
    $type = strtolower((string)($ev['event'] ?? ''));
    $email = strtolower(trim((string)($ev['email'] ?? '')));
    $bid = trim((string)($ev['message-id'] ?? $ev['messageId'] ?? ''), '<> ');
    $msg = $bid !== '' ? row('SELECT id, status FROM messages WHERE brevo_id=? ORDER BY id DESC LIMIT 1', [$bid]) : null;
    $set = function ($status) use ($msg) { if ($msg) q('UPDATE messages SET status=? WHERE id=?', [$status, $msg['id']]); };

    switch ($type) {
        case 'delivered':
            if ($msg && in_array($msg['status'], ['sent', 'soft_bounce'], true)) q("UPDATE messages SET status='delivered', delivered_at=? WHERE id=?", [now(), $msg['id']]);
            break;
        case 'hard_bounce': case 'blocked': case 'invalid': case 'invalid_email': case 'error':
            $set('bounced');
            if ($email !== '') block_email($email, 'bounced', 'bounce');
            break;
        case 'soft_bounce':
            $set('soft_bounce');
            if ($email !== '' && (int)val("SELECT COUNT(*) FROM messages WHERE email=? AND status='soft_bounce'", [$email]) >= 3) block_email($email, 'bounced', 'bounce');
            break;
        case 'spam': case 'complaint':
            $set('complained');
            if ($email !== '') block_email($email, 'complained', 'complaint');
            break;
        case 'unsubscribed': case 'unsubscribe':
            if ($email !== '') block_email($email, 'unsubscribed', 'unsubscribed');
            break;
    }
    return $type;
}


// ---------- one-off sends (Compose page and /api/send) ----------
function oneoff_list_id() {
    $id = val("SELECT id FROM lists WHERE name='One-off emails' LIMIT 1");
    if (!$id) { q('INSERT INTO lists (name, created_at) VALUES (?,?)', ['One-off emails', now()]); $id = last_id(); }
    return (int)$id;
}
/**
 * Send one email right now through Brevo, outside any campaign.
 * Options: first_name, last_name, company, from_name, reply_to, footer (bool), dedupe (bool).
 * Returns ['ok','code'(http-style),'error','id'(message id),'status'].
 */
function send_single($to, $subject, $body, $o = []) {
    $fail = function ($code, $err) { return ['ok' => false, 'code' => $code, 'error' => $err]; };
    $to = strtolower(trim((string)$to));
    $subject = trim((string)$subject);
    if (!valid_email($to)) return $fail(422, 'Invalid recipient address');
    if ($subject === '' || trim((string)$body) === '') return $fail(422, 'Subject and body are required');
    if (mb_strlen($subject) > 250 || strlen((string)$body) > 200000) return $fail(422, 'Subject or body too long');
    if (setting('brevo_key') === '' || setting('from_email') === '') return $fail(500, 'Brevo key or sender email is not configured in Settings');
    if (suppressed($to)) return $fail(409, 'Recipient is on the suppression list');
    if (sent_today() >= daily_limit()) return $fail(429, 'Daily sending limit reached (' . daily_limit() . ')');
    if (!empty($o['dedupe']) && val("SELECT 1 FROM messages WHERE email=? AND subject=? AND status<>'failed' AND sent_at > ? LIMIT 1", [$to, $subject, gmdate('Y-m-d H:i:s', time() - 600)]))
        return $fail(409, 'The same subject was already sent to this address in the last 10 minutes');

    $listId = oneoff_list_id();
    $c = row('SELECT * FROM contacts WHERE list_id=? AND email=?', [$listId, $to]);
    if (!$c) {
        import_lead($listId, ['email' => $to, 'first_name' => $o['first_name'] ?? '', 'last_name' => $o['last_name'] ?? '', 'company' => $o['company'] ?? '']);
        $c = row('SELECT * FROM contacts WHERE list_id=? AND email=?', [$listId, $to]);
    }
    if (!$c) return $fail(500, 'Could not store the contact');
    if ($c['status'] !== 'active' && $c['status'] !== 'replied') return $fail(409, 'This contact is ' . $c['status']);

    $camp = ['from_name' => trim((string)($o['from_name'] ?? '')), 'from_email' => '', 'reply_to' => trim((string)($o['reply_to'] ?? '')),
             'track_clicks' => (array_key_exists('track_clicks', $o) ? (bool)$o['track_clicks'] : setting('click_tracking') === '1') ? 1 : 0];
    $s = sender_for($camp);
    if ($s['reply'] !== '' && !valid_email($s['reply'])) return $fail(422, 'Invalid reply-to address');
    q('INSERT INTO messages (campaign_id, contact_id, step_pos, email, subject, status, sent_at) VALUES (0,?,0,?,?,?,?)', [$c['id'], $to, '', 'queued', now()]);
    $mid = last_id();
    $sigOn = array_key_exists('signature', $o) ? (bool)$o['signature'] : setting('signature_on') === '1';
    list($subj, $html, $text) = build_email($c, $camp, ['subject' => $subject, 'body' => (string)$body], $mid, '', !isset($o['footer']) || $o['footer'], $sigOn ? signature_html() : '');
    $track = array_key_exists('track_opens', $o) ? (bool)$o['track_opens'] : setting('open_tracking') === '1';
    if ($track) $html .= '<img src="' . e(abs_url('/o/' . $mid . '/' . sign('o|' . $mid) . '.gif')) . '" width="1" height="1" alt="" style="display:block;width:1px;height:1px;border:0">';
    $hdrs = unsub_headers($c['token']);
    if (!empty($o['in_reply_to'])) { $hdrs['In-Reply-To'] = '<' . trim($o['in_reply_to'], '<> ') . '>'; $hdrs['References'] = trim(($o['references'] ?? '') . ' <' . trim($o['in_reply_to'], '<> ') . '>'); }
    $r = brevo_send($to, trim($c['first_name'] . ' ' . $c['last_name']), $subj, $html, $text, ['name' => $s['name'], 'email' => $s['email']], $s['reply'], $hdrs, ['coldmail', empty($o['in_reply_to']) ? 'oneoff' : 'reply']);
    if ($r['ok']) {
        q("UPDATE messages SET status='sent', subject=?, brevo_id=?, sent_at=?, body_text=?, tracked_opens=?, tracked_clicks=? WHERE id=?",
            [mb_substr($subj, 0, 255), $r['id'], now(), mb_substr($text, 0, 20000), $track ? 1 : 0, strpos($html, '/c/' . $mid . '/') !== false ? 1 : 0, $mid]);
        foreach (array_unique(array_map('intval', (array)($o['tags'] ?? []))) as $tid) if ($tid > 0) q('INSERT IGNORE INTO message_tags (message_id, tag_id) VALUES (?,?)', [$mid, $tid]);
        conv_meta_set([$to], ['trashed' => 0]);
        return ['ok' => true, 'code' => 200, 'id' => $mid, 'status' => 'sent', 'contact_id' => (int)$c['id']];
    }
    q("UPDATE messages SET status='failed', subject=?, error=? WHERE id=?", [mb_substr($subj, 0, 255), $r['error'], $mid]);
    return $fail($r['retry'] ? 502 : 400, 'Brevo: ' . $r['error']);
}
