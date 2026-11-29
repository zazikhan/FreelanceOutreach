<?php
// Reply intake: reads the reply mailbox (e.g. Gmail) over IMAP, links each reply to the email it answers,
// and stops that contact's campaign follow-ups. Pure PHP (no imap extension needed).

// ---------- secrets at rest (mailbox password) ----------
function enc_secret($plain) {
    if ($plain === '') return '';
    $key = hash('sha256', 'imap|' . cfg('secret'), true);
    $iv = random_bytes(12); $tag = '';
    $ct = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    return 'v1:' . b64u($iv . $tag . $ct);
}
function dec_secret($s) {
    if (strpos((string)$s, 'v1:') !== 0) return '';
    $raw = b64u_dec(substr($s, 3));
    $key = hash('sha256', 'imap|' . cfg('secret'), true);
    $p = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $p === false ? '' : $p;
}

// ---------- minimal IMAP client ----------
class ImapClient {
    private $fp;
    private $n = 0;

    public function open($host, $port, $ssl, $timeout = 15) {
        $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true]]);
        $this->fp = @stream_socket_client(($ssl ? 'ssl://' : 'tcp://') . $host . ':' . (int)$port, $en, $es, $timeout, STREAM_CLIENT_CONNECT, $ctx);
        if (!$this->fp) throw new Exception("Cannot connect to $host:$port" . ($es ? " ($es)" : ''));
        stream_set_timeout($this->fp, $timeout);
        $greet = (string)fgets($this->fp);
        if (strpos($greet, '* OK') !== 0 && strpos($greet, '* PREAUTH') !== 0) throw new Exception('Unexpected server greeting');
    }
    private function q($s) { return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $s) . '"'; }
    public function login($user, $pass) {
        $r = $this->cmd('LOGIN ' . $this->q($user) . ' ' . $this->q($pass));
        if (!$r['ok']) throw new Exception('Login rejected. For Gmail use an App Password (not your normal password). Server said: ' . preg_replace('/^\S+\s+/', '', $r['status']));
    }
    /** Runs a command; returns ok, status line, untagged lines (with literals inlined) and the literals. */
    public function cmd($c) {
        $tag = 'A' . (++$this->n);
        fwrite($this->fp, $tag . ' ' . $c . "\r\n");
        $lines = []; $lits = [];
        while (true) {
            $line = fgets($this->fp);
            if ($line === false) throw new Exception('IMAP connection dropped (timeout?)');
            if (strpos($line, $tag . ' ') === 0) {
                return ['ok' => (bool)preg_match('/^\S+ OK/i', $line), 'status' => trim($line), 'lines' => $lines, 'lits' => $lits];
            }
            $full = $line;
            while (preg_match('/\{(\d+)\}\r?\n$/', $full, $m)) {
                $len = (int)$m[1]; $data = '';
                while (strlen($data) < $len) {
                    $chunk = fread($this->fp, min(65536, $len - strlen($data)));
                    if ($chunk === false || $chunk === '') throw new Exception('IMAP connection dropped mid-message');
                    $data .= $chunk;
                }
                $lits[] = $data;
                $rest = fgets($this->fp);
                if ($rest === false) throw new Exception('IMAP connection dropped');
                $full .= $data . $rest;
            }
            $lines[] = $full;
        }
    }
    public function close() { if ($this->fp) { @fwrite($this->fp, 'Z LOGOUT' . "\r\n"); @fclose($this->fp); $this->fp = null; } }
}

// ---------- MIME parsing ----------
function mime_headers($block) {
    $block = preg_replace("/\r?\n[ \t]+/", ' ', $block); // unfold
    $h = [];
    foreach (preg_split("/\r?\n/", $block) as $line) {
        if (strpos($line, ':') === false) continue;
        list($k, $v) = explode(':', $line, 2);
        $k = strtolower(trim($k));
        if (!isset($h[$k])) $h[$k] = trim($v);
    }
    return $h;
}
function mime_decode_header($s) {
    if (strpos($s, '=?') === false) return $s;
    $d = function_exists('iconv_mime_decode') ? @iconv_mime_decode($s, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8') : false;
    if ($d === false || $d === '') $d = mb_decode_mimeheader($s);
    return $d;
}
function mime_param($value, $name) {
    if (!preg_match('/' . $name . '\s*=\s*("([^"]*)"|[^;\s]+)/i', (string)$value, $m)) return '';
    return isset($m[2]) && $m[2] !== '' ? $m[2] : trim($m[1], '"');
}
function mime_to_utf8($body, $cte, $charset) {
    $cte = strtolower(trim((string)$cte));
    if ($cte === 'base64') $body = base64_decode(preg_replace('/\s+/', '', $body));
    elseif ($cte === 'quoted-printable') $body = quoted_printable_decode($body);
    $charset = strtolower(trim((string)$charset));
    if ($charset !== '' && $charset !== 'utf-8' && $charset !== 'us-ascii') {
        $c = @mb_convert_encoding($body, 'UTF-8', $charset);
        if ($c !== false) $body = $c;
    }
    if (!mb_check_encoding($body, 'UTF-8')) $body = mb_convert_encoding($body, 'UTF-8', 'ISO-8859-1');
    return $body;
}
/** Returns ['headers'=>[], 'text'=>'', 'html'=>''] collecting the first text/plain and text/html parts. */
function mime_parse($raw, $depth = 0) {
    $out = ['headers' => [], 'text' => '', 'html' => ''];
    $parts = preg_split("/\r?\n\r?\n/", $raw, 2);
    $h = mime_headers($parts[0]);
    $body = $parts[1] ?? '';
    $out['headers'] = $h;
    $ctype = strtolower($h['content-type'] ?? 'text/plain');
    $disp = strtolower($h['content-disposition'] ?? '');
    if (strpos($ctype, 'multipart/') === 0 && $depth < 6) {
        $b = mime_param($h['content-type'], 'boundary');
        if ($b === '') return $out;
        $segs = explode('--' . $b, $body);
        array_shift($segs);
        foreach ($segs as $seg) {
            if (strpos($seg, '--') === 0) break;
            $sub = mime_parse(ltrim($seg, "\r\n"), $depth + 1);
            if ($out['text'] === '' && $sub['text'] !== '') $out['text'] = $sub['text'];
            if ($out['html'] === '' && $sub['html'] !== '') $out['html'] = $sub['html'];
        }
        return $out;
    }
    if (strpos($disp, 'attachment') === 0) return $out;
    $decoded = mime_to_utf8($body, $h['content-transfer-encoding'] ?? '', mime_param($h['content-type'] ?? '', 'charset'));
    if (strpos($ctype, 'text/html') === 0) $out['html'] = $decoded;
    elseif (strpos($ctype, 'text/plain') === 0 || !isset($h['content-type'])) $out['text'] = $decoded;
    return $out;
}
/** Drop the quoted history below the new reply ("On ... wrote:", Outlook headers, '>' lines). */
function strip_quoted($t) {
    $t = str_replace(["\r\n", "\r"], "\n", $t);
    $lines = explode("\n", $t); $keep = [];
    foreach ($lines as $i => $l) {
        $next = $lines[$i + 1] ?? '';
        if (preg_match('/^\s*On .{3,200}(wrote|écrit|schrieb):?\s*$/i', $l)) break;
        if (preg_match('/^\s*On .{3,200}$/i', $l) && preg_match('/wrote:\s*$/i', $next)) break;
        if (preg_match('/^\s*-{2,}\s*(Original Message|Forwarded message)/i', $l)) break;
        if (preg_match('/^\s*From:\s.+/i', $l) && preg_match('/^\s*(Sent|Date):\s/i', $next)) break;
        if (preg_match('/^\s*>/', $l)) continue;
        $keep[] = $l;
    }
    return trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $keep)));
}
function parse_addr($s) {
    $s = mime_decode_header((string)$s);
    if (preg_match('/^\s*"?([^"<]*?)"?\s*<([^>]+)>/', $s, $m)) return [strtolower(trim($m[2])), trim($m[1])];
    return [strtolower(trim($s, " <>\t")), ''];
}
function msg_ids($s) { preg_match_all('/<([^<>\s]+)>/', (string)$s, $m); return $m[1]; }

// ---------- ingest one message ----------
function ingest_message($raw, $fallbackDate = '') {
    $p = mime_parse($raw);
    $h = $p['headers'];
    list($from, $fromName) = parse_addr($h['from'] ?? '');
    if (!valid_email($from)) return 'skip';
    $own = array_filter([strtolower(setting('imap_user')), strtolower(setting('from_email')), strtolower(setting('reply_to'))]);
    if (in_array($from, $own, true)) return 'own';

    $mid = trim($h['message-id'] ?? '', '<> ');
    if ($mid === '') $mid = 'nomid-' . sha1($raw);
    $irt = trim($h['in-reply-to'] ?? '');
    $refs = $h['references'] ?? '';
    $subject = mb_substr(trim(mime_decode_header($h['subject'] ?? '')), 0, 250);
    $ts = strtotime($h['date'] ?? '') ?: (strtotime($fallbackDate) ?: time());
    $text = $p['text'] !== '' ? $p['text'] : html_to_text($p['html']);
    $body = mb_substr(strip_quoted($text), 0, 20000);
    if ($body === '') $body = mb_substr(trim($text), 0, 20000);

    $auto = preg_match('/mailer-daemon|postmaster|no-?reply/i', $from)
        || (isset($h['auto-submitted']) && strtolower($h['auto-submitted']) !== 'no')
        || isset($h['x-autoreply']) || isset($h['x-autorespond'])
        || preg_match('/^(bulk|junk|list|auto_reply)$/i', $h['precedence'] ?? '')
        || preg_match('/^(automatic reply|auto(matic)?[- ]?reply|out of (the )?office|undeliver|delivery status notification|returned mail)/i', $subject);

    // link to the email it answers: thread headers first, then the sender address
    $contactId = 0; $campaignId = 0; $matched = 0;
    $ids = array_slice(array_unique(array_merge(msg_ids($irt), msg_ids($refs))), 0, 30);
    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $m = row("SELECT contact_id, campaign_id FROM messages WHERE brevo_id IN ($in) ORDER BY id DESC LIMIT 1", $ids);
        if ($m) { $contactId = (int)$m['contact_id']; $campaignId = (int)$m['campaign_id']; $matched = 1; }
    }
    if (!$matched) {
        $m = row('SELECT contact_id, campaign_id FROM messages WHERE email=? ORDER BY id DESC LIMIT 1', [$from]);
        if ($m) { $contactId = (int)$m['contact_id']; $campaignId = (int)$m['campaign_id']; $matched = 1; }
    }

    $st = q('INSERT IGNORE INTO inbox (message_id, in_reply_to, refs, from_email, from_name, subject, body_text, received_at, contact_id, campaign_id, kind, matched, is_read, created_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,0,?)',
        [mb_substr($mid, 0, 190), mb_substr(trim($irt, '<> '), 0, 190), mb_substr((string)$refs, 0, 5000), $from, mb_substr($fromName, 0, 190),
         $subject, $body, gmdate('Y-m-d H:i:s', $ts), $contactId, $campaignId, $auto ? 'auto' : 'reply', $matched, now()]);
    if (!$st->rowCount()) return 'dup';

    if ($matched && !$auto) {
        q("UPDATE contacts SET status='replied' WHERE email=? AND status='active'", [$from]);
        stop_for_email($from, 'replied');
        conv_meta_set([$from], ['archived' => 0, 'trashed' => 0]);
        // they replied: never send a follow-up that was queued for them
        q("UPDATE scheduled SET status='cancelled', error='Cancelled: they replied' WHERE email=? AND status='pending' AND thread=1", [$from]);
        // sequences that already finished still count the reply in campaign stats
        q("UPDATE enrollments SET stop_reason='replied' WHERE stop_reason='' AND contact_id IN (SELECT id FROM contacts WHERE email=?)", [$from]);
    }
    return $auto ? 'auto' : ($matched ? 'reply' : 'other');
}

// ---------- poll the mailbox (called from cron and the Settings page) ----------
function imap_connect() {
    $c = new ImapClient();
    $c->open(setting('imap_host', 'imap.gmail.com'), (int)setting('imap_port', 993), setting('imap_ssl', '1') === '1', 25);
    $c->login(setting('imap_user'), dec_secret(setting('imap_pass')));
    return $c;
}
/** One pass over the mailbox: fetch messages newer than the last seen UID. Throws on connection problems. */
function poll_once(&$res) {
    $c = imap_connect();
    try {
        $sel = $c->cmd('SELECT INBOX');
        if (!$sel['ok']) throw new Exception('Cannot open INBOX');
        $uidv = '';
        foreach ($sel['lines'] as $l) if (preg_match('/UIDVALIDITY (\d+)/i', $l, $m)) $uidv = $m[1];
        if ($uidv !== setting('imap_uidvalidity')) { set_setting('imap_uidvalidity', $uidv); set_setting('imap_last_uid', '0'); }
        $last = (int)setting('imap_last_uid', 0);
        $r = $last > 0 ? $c->cmd('UID SEARCH UID ' . ($last + 1) . ':*') : $c->cmd('UID SEARCH SINCE ' . gmdate('d-M-Y', time() - 7 * 86400));
        $uids = [];
        foreach ($r['lines'] as $l) if (preg_match('/^\* SEARCH(.*)$/i', trim($l), $m)) foreach (preg_split('/\s+/', trim($m[1]), -1, PREG_SPLIT_NO_EMPTY) as $u) if ((int)$u > $last) $uids[] = (int)$u;
        sort($uids);
        foreach (array_slice($uids, 0, 25) as $uid) {
            $f = $c->cmd('UID FETCH ' . $uid . ' (UID INTERNALDATE BODY.PEEK[]<0.400000>)');
            if ($f['ok'] && $f['lits']) {
                $date = '';
                foreach ($f['lines'] as $l) if (preg_match('/INTERNALDATE "([^"]+)"/', $l, $m)) $date = $m[1];
                $o = ingest_message($f['lits'][count($f['lits']) - 1], $date);
                if (isset($res[$o])) $res[$o]++;
                if (in_array($o, ['reply', 'auto', 'other'], true)) $res['new']++;
            }
            set_setting('imap_last_uid', $uid); // progress is saved per message, so a retry resumes where it stopped
        }
    } finally {
        $c->close();
    }
}

function poll_inbox($force = false) {
    if (setting('imap_on') !== '1' || setting('imap_user') === '' || setting('imap_pass') === '') return ['note' => 'Reply mailbox not connected'];
    $lastPoll = setting('imap_polled') ? strtotime(setting('imap_polled') . ' UTC') : 0;
    if (!$force && time() - $lastPoll < 50) return ['note' => 'Polled recently'];
    set_setting('imap_polled', now());
    $res = ['new' => 0, 'reply' => 0, 'auto' => 0, 'other' => 0, 'note' => 'OK', 'retried' => 0];
    $err = '';
    // Gmail occasionally drops or stalls a connection; one quiet retry fixes almost all of these.
    for ($attempt = 1; $attempt <= 2; $attempt++) {
        try { poll_once($res); $err = ''; break; }
        catch (Exception $e) {
            $err = $e->getMessage();
            if (stripos($err, 'Login rejected') !== false) break; // wrong password: retrying won't help
            if ($attempt < 2) { $res['retried'] = 1; sleep(3); }
        }
    }
    if ($err === '') {
        set_setting('imap_fail_streak', '0');
        set_setting('imap_status', now() . ' — OK · ' . $res['new'] . ' new (' . $res['reply'] . ' replies)' . ($res['retried'] ? ' · recovered after a brief connection drop' : ''));
    } else {
        $streak = (int)setting('imap_fail_streak', 0) + 1;
        set_setting('imap_fail_streak', (string)$streak);
        $res['note'] = $err;
        // a one-off drop is harmless (the next check a minute later catches up); only persistent failures are worth attention
        $persistent = $streak >= 3 || stripos($err, 'Login rejected') !== false;
        if ($persistent && ($streak === 3 || $streak % 60 === 0 || stripos($err, 'Login rejected') !== false)) log_event('error', 'Reply mailbox: ' . $err . ' (' . $streak . ' checks in a row)');
        set_setting('imap_status', now() . ' — ' . ($persistent ? $err : 'Temporary connection drop; will retry next minute') . ($streak > 1 ? ' (' . $streak . ' in a row)' : ''));
    }
    return $res;
}

// ---------- conversation state (folder / archive / trash / star) ----------
function conv_meta_set($emails, $fields) {
    $allowed = ['folder_id', 'archived', 'trashed', 'starred', 'fu_stopped'];
    foreach ($emails as $e) {
        $e = strtolower(trim($e)); if ($e === '') continue;
        q('INSERT IGNORE INTO conv_meta (email, updated_at) VALUES (?,?)', [$e, now()]);
        foreach ($fields as $k => $v) if (in_array($k, $allowed, true)) q("UPDATE conv_meta SET $k=?, updated_at=? WHERE email=?", [(int)$v, now(), $e]);
    }
}

// ---------- conversations: one row per person you emailed (or who replied to you) ----------
function conversations() {
    $c = [];
    foreach (rows("SELECT email, MAX(sent_at) AS last_out, COUNT(*) AS n_out, SUM(status='bounced') AS bounced, SUM(status='failed') AS failed,
                          SUM(opens) AS opens, SUM(opens>0) AS opened_msgs, SUM(clicks) AS clicks,
                          MIN(sent_at) AS first_out, SUM(status NOT IN ('failed','queued')) AS sent_ok
                   FROM messages WHERE status<>'queued' GROUP BY email") as $r) {
        $c[$r['email']] = ['email' => $r['email'], 'last_out' => $r['last_out'], 'n_out' => (int)$r['n_out'], 'bounced' => (int)$r['bounced'],
                           'failed' => (int)$r['failed'], 'opens' => (int)$r['opens'], 'opened' => (int)$r['opened_msgs'] > 0,
                           'clicks' => (int)$r['clicks'], 'clicked' => (int)$r['clicks'] > 0, 'first_out' => $r['first_out'], 'sent_ok' => (int)$r['sent_ok'],
                           'last_in' => null, 'n_in' => 0, 'unread' => 0];
    }
    foreach (rows("SELECT from_email AS email, MAX(received_at) AS last_in, COUNT(*) AS n_in, SUM(is_read=0) AS unread
                   FROM inbox WHERE matched=1 AND kind='reply' GROUP BY from_email") as $r) {
        if (!isset($c[$r['email']])) $c[$r['email']] = ['email' => $r['email'], 'last_out' => null, 'n_out' => 0, 'bounced' => 0, 'failed' => 0, 'opens' => 0, 'opened' => false, 'clicks' => 0, 'clicked' => false, 'first_out' => null, 'sent_ok' => 0];
        $c[$r['email']] = array_merge($c[$r['email']], ['last_in' => $r['last_in'], 'n_in' => (int)$r['n_in'], 'unread' => (int)$r['unread']]);
    }
    $supp = [];
    foreach (rows("SELECT value FROM suppressions WHERE type='email'") as $s) $supp[$s['value']] = true;
    $meta = [];
    foreach (rows('SELECT * FROM conv_meta') as $m) $meta[$m['email']] = $m;
    $tags = [];
    foreach (rows('SELECT DISTINCT m.email, mt.tag_id FROM message_tags mt JOIN messages m ON m.id = mt.message_id') as $t) $tags[$t['email']][] = (int)$t['tag_id'];
    foreach ($c as $e => &$x) {
        $x['last_at'] = max((string)$x['last_out'], (string)$x['last_in']);
        if (isset($supp[$e])) $x['status'] = 'unsubscribed';
        elseif ($x['n_in'] > 0) $x['status'] = 'replied';
        elseif ($x['bounced'] > 0) $x['status'] = 'bounced';
        elseif ($x['n_out'] > 0 && $x['failed'] === $x['n_out']) $x['status'] = 'failed';
        else $x['status'] = 'awaiting';
        $m = $meta[$e] ?? null;
        $x['folder_id'] = $m ? (int)$m['folder_id'] : 0;
        $x['archived'] = $m ? (int)$m['archived'] === 1 : false;
        $x['trashed'] = $m ? (int)$m['trashed'] === 1 : false;
        $x['starred'] = $m ? (int)$m['starred'] === 1 : false;
        $x['tags'] = $tags[$e] ?? [];
        $x['fu_stopped'] = $m ? (int)($m['fu_stopped'] ?? 0) === 1 : false;
        $x['fu_snooze'] = $m ? ($m['fu_snooze_until'] ?? null) : null;
        $x['stage'] = $m && !empty($m['lead_stage']) ? $m['lead_stage'] : 'new';
        $x['note'] = $m ? (string)($m['lead_note'] ?? '') : '';
        $x['remind_on'] = $m ? ($m['remind_on'] ?? null) : null;
        $x['needs'] = $x['last_in'] && (!$x['last_out'] || $x['last_in'] > $x['last_out']) && $x['status'] !== 'unsubscribed';
    }
    unset($x);
    uasort($c, function ($a, $b) { return strcmp($b['last_at'], $a['last_at']); });
    return $c;
}

/** Per-campaign tracking: emails sent, people, opened emails, people who replied. */
function tag_stats() {
    $out = [];
    foreach (rows("SELECT t.id, t.name, t.color,
            COUNT(DISTINCT m.id) AS sent, COUNT(DISTINCT m.email) AS people,
            COUNT(DISTINCT CASE WHEN m.opens > 0 THEN m.id END) AS opened,
            COUNT(DISTINCT CASE WHEN EXISTS (SELECT 1 FROM inbox i WHERE i.from_email = m.email AND i.matched = 1 AND i.kind = 'reply') THEN m.email END) AS replied
        FROM tags t LEFT JOIN message_tags mt ON mt.tag_id = t.id
        LEFT JOIN messages m ON m.id = mt.message_id AND m.status NOT IN ('failed','queued')
        GROUP BY t.id, t.name, t.color ORDER BY t.name") as $r) $out[(int)$r['id']] = $r;
    return $out;
}


// ---------- send in an existing thread (replies + follow-ups) ----------
function send_in_thread($email, $subject, $body, $o = []) {
    $email = strtolower(trim($email));
    $lastIn = row('SELECT message_id, received_at FROM inbox WHERE from_email=? ORDER BY received_at DESC LIMIT 1', [$email]);
    $lastOut = row("SELECT brevo_id, sent_at FROM messages WHERE email=? AND brevo_id<>'' ORDER BY sent_at DESC LIMIT 1", [$email]);
    $irt = '';
    if ($lastIn && (!$lastOut || $lastIn['received_at'] >= $lastOut['sent_at'])) $irt = $lastIn['message_id'];
    elseif ($lastOut) $irt = $lastOut['brevo_id'];
    $ids = [];
    foreach (rows("SELECT brevo_id AS id, sent_at AS t FROM messages WHERE email=? AND brevo_id<>'' UNION ALL SELECT message_id, received_at FROM inbox WHERE from_email=? ORDER BY t", [$email, $email]) as $r)
        if ($r['id'] !== $irt) $ids[] = '<' . $r['id'] . '>';
    $tags = array_map('intval', array_column(rows('SELECT DISTINCT mt.tag_id FROM message_tags mt JOIN messages m ON m.id=mt.message_id WHERE m.email=?', [$email]), 'tag_id'));
    // before they ever replied it's still cold email, so it keeps the unsubscribe footer
    return send_single($email, $subject, $body, array_merge(['footer' => !$lastIn, 'in_reply_to' => $irt,
        'references' => implode(' ', array_slice($ids, -10)), 'tags' => $tags], $o));
}

// ---------- follow-ups ----------
/** Conversations whose next follow-up is due: no reply yet, last email N days ago, within the follow-up limit. */
function followups_due($conv = null) {
    $conv = $conv ?? conversations();
    $d1 = max(1, (int)setting('fu1_days', 3));
    $d2 = max($d1 + 1, (int)setting('fu2_days', 7));
    $max = max(0, min(5, (int)setting('fu_max', 2)));
    $queued = array_flip(array_column(rows("SELECT DISTINCT email FROM scheduled WHERE status='pending'"), 'email'));
    $now = time(); $out = [];
    foreach ($conv as $e => $c) {
        if ($c['status'] !== 'awaiting' || $c['trashed'] || $c['fu_stopped'] || $c['sent_ok'] < 1 || isset($queued[$e])) continue;
        $stage = $c['sent_ok'];                        // emails already sent: 1 = original only, so follow-up #1 is next
        if ($stage > $max) continue;
        $gap = $stage === 1 ? $d1 : ($d2 - $d1);      // FU1 N days after the first email, FU2 at about day N2
        $due = strtotime($c['last_out'] . ' UTC') + $gap * 86400;
        if ($due > $now) continue;
        if ($c['fu_snooze'] && strtotime($c['fu_snooze'] . ' UTC') > $now) continue;
        $c['fu_stage'] = $stage; $c['fu_due'] = $due; $c['fu_overdue'] = (int)floor(($now - $due) / 86400);
        $out[$e] = $c;
    }
    // warmest first: clicked, then opened, then longest waiting
    uasort($out, function ($a, $b) {
        $sa = ($a['clicked'] ? 2 : 0) + ($a['opened'] ? 1 : 0); $sb = ($b['clicked'] ? 2 : 0) + ($b['opened'] ? 1 : 0);
        return $sa !== $sb ? $sb - $sa : $a['fu_due'] - $b['fu_due'];
    });
    return $out;
}
/** Ready-to-send draft for follow-up #stage, merged with the contact's details. */
function fu_draft($email, $stage) {
    $c = row('SELECT * FROM contacts WHERE email=? ORDER BY id DESC LIMIT 1', [$email]) ?: ['email' => $email, 'first_name' => '', 'last_name' => '', 'company' => '', 'extra' => null, 'token' => ''];
    $tpl = setting($stage >= 2 ? 'fu2_tpl' : 'fu1_tpl');
    $body = merge($tpl, contact_vars($c, ['from_name' => '']), false);
    $first = row("SELECT subject FROM messages WHERE email=? AND status NOT IN ('failed','queued') ORDER BY sent_at LIMIT 1", [$email]);
    $subject = $first ? 'Re: ' . preg_replace('/^(re:\s*)+/i', '', $first['subject']) : '';
    return [$subject, $body];
}

// ---------- send later ----------
function schedule_email($email, $subject, $body, $sendAtUtc, $tz, $opts = [], $thread = false) {
    q('INSERT INTO scheduled (email, subject, body, opts, thread, send_at, tz, status, created_at) VALUES (?,?,?,?,?,?,?,?,?)',
        [strtolower(trim($email)), mb_substr($subject, 0, 255), $body, json_encode($opts), $thread ? 1 : 0, $sendAtUtc, $tz, 'pending', now()]);
    set_setting('sched_tz', $tz);
    return last_id();
}
/** Called by cron every minute: send whatever is due. */
function run_scheduled() {
    foreach (rows("SELECT * FROM scheduled WHERE status='pending' AND send_at <= ? ORDER BY send_at LIMIT 20", [now()]) as $s) {
        if (!q("UPDATE scheduled SET status='sending' WHERE id=? AND status='pending'", [$s['id']])->rowCount()) continue;
        $o = json_decode((string)$s['opts'], true) ?: [];
        $r = $s['thread'] ? send_in_thread($s['email'], $s['subject'], (string)$s['body'], $o) : send_single($s['email'], $s['subject'], (string)$s['body'], $o);
        if ($r['ok']) { q("UPDATE scheduled SET status='sent', sent_at=?, message_id=?, error=NULL WHERE id=?", [now(), $r['id'], $s['id']]); continue; }
        if (in_array((int)$r['code'], [429, 500, 502], true)) {   // daily limit / Brevo hiccup / not configured: try again next run
            q("UPDATE scheduled SET status='pending', error=? WHERE id=?", [$r['error'], $s['id']]);
            break;
        }
        q("UPDATE scheduled SET status='failed', error=? WHERE id=?", [$r['error'], $s['id']]);
        log_event('error', 'Scheduled email to ' . $s['email'] . ' failed: ' . $r['error']);
    }
}

// ---------- replied leads pipeline ----------
function lead_stages() {
    return ['new' => ['New reply', 'new'], 'interested' => ['Interested', 'interested'], 'meeting' => ['Meeting / call', 'meeting'],
            'won' => ['Won', 'won'], 'lost' => ['Not interested', 'lost']];
}
/** Set text/date lead fields on a conversation (stage, note, reminder). */
function lead_set($email, $fields) {
    $email = strtolower(trim($email)); if ($email === '') return;
    q('INSERT IGNORE INTO conv_meta (email, updated_at) VALUES (?,?)', [$email, now()]);
    foreach ($fields as $k => $v) if (in_array($k, ['lead_stage', 'lead_note', 'remind_on'], true)) q("UPDATE conv_meta SET $k=?, updated_at=? WHERE email=?", [$v, now(), $email]);
}
/** People who wrote back and are waiting on you (their message is newer than your last one). */
function needs_reply_count() {
    return (int)val("SELECT COUNT(*) FROM (SELECT i.from_email, MAX(i.received_at) li FROM inbox i WHERE i.matched=1 AND i.kind='reply' GROUP BY i.from_email) x
        LEFT JOIN (SELECT email, MAX(sent_at) lo FROM messages WHERE status<>'queued' GROUP BY email) m ON m.email=x.from_email
        LEFT JOIN conv_meta c ON c.email=x.from_email
        LEFT JOIN suppressions s ON s.type='email' AND s.value=x.from_email
        WHERE (m.lo IS NULL OR x.li > m.lo) AND COALESCE(c.trashed,0)=0 AND s.value IS NULL");
}
