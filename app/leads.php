<?php
// Lead intake: pulls leads from the TierOneLeads API (or any JSON push) into a list.
// Contacts landing in a running campaign's list are enrolled automatically by sync_enrollments().

function import_lead($listId, $f) {
    $raw = trim((string)($f['email'] ?? ''));
    $parts = preg_split('/[\s,;|]+/', $raw, -1, PREG_SPLIT_NO_EMPTY);
    $email = strtolower($parts ? $parts[0] : '');
    if (!valid_email($email)) return 'invalid';
    if (suppressed($email)) return 'suppressed';
    $first = trim((string)($f['first_name'] ?? ''));
    $last = trim((string)($f['last_name'] ?? ''));
    $company = trim((string)($f['company'] ?? $f['name'] ?? ''));
    $skip = ['email', 'first_name', 'last_name', 'company', 'name'];
    $extra = [];
    foreach ($f as $k => $v) {
        $k = norm_key($k);
        if ($k === '' || in_array($k, $skip, true) || !is_scalar($v) || trim((string)$v) === '') continue;
        $extra[$k] = mb_substr(trim((string)$v), 0, 500);
    }
    $st = q('INSERT IGNORE INTO contacts (list_id, email, first_name, last_name, company, extra, status, token, created_at) VALUES (?,?,?,?,?,?,?,?,?)',
        [$listId, $email, mb_substr($first, 0, 120), mb_substr($last, 0, 120), mb_substr($company, 0, 190),
         $extra ? json_encode($extra, JSON_UNESCAPED_UNICODE) : null, 'active', bin2hex(random_bytes(16)), now()]);
    return $st->rowCount() ? 'added' : 'dup';
}

function tol_request($path, $params = []) {
    $key = trim(setting('tol_key'));
    if ($key === '') return ['code' => 0, 'data' => null, 'error' => 'TierOneLeads API key is not set'];
    $url = rtrim(setting('tol_base'), '/') . $path . ($params ? '?' . http_build_query($params) : '');
    return http_json('GET', $url, ['Authorization: Bearer ' . $key]);
}

/** Query string typed by the user -> filter array, minus the params this app controls. */
function source_filters($query) {
    parse_str(ltrim(trim((string)$query), '?'), $f);
    foreach (['page', 'limit', 'fresh', 'email', 'sort', 'dir'] as $k) unset($f[$k]);
    return $f;
}

function source_list_id($s) {
    if ((int)$s['campaign_id']) {
        $c = row('SELECT list_id FROM campaigns WHERE id=?', [(int)$s['campaign_id']]);
        if ($c) return (int)$c['list_id'];
    }
    return (int)$s['list_id'];
}

/** Pull up to the source's daily cap of not-yet-exported leads that have an email. */
function pull_source($s) {
    $today = fdt(now(), 'Y-m-d');
    $pulledToday = $s['pulled_date'] === $today ? (int)$s['pulled_today'] : 0;
    $listId = source_list_id($s);
    $res = ['returned' => 0, 'added' => 0, 'dup' => 0, 'invalid' => 0, 'suppressed' => 0, 'msg' => ''];
    if (!$listId || !row('SELECT id FROM lists WHERE id=?', [$listId])) {
        $res['msg'] = 'No target list/campaign found';
    } else {
        $room = (int)$s['daily_cap'] - $pulledToday;
        $filters = source_filters($s['query']);
        $guard = 0;
        if ($room <= 0) $res['msg'] = 'Daily cap reached';
        while ($room > 0 && $guard++ < 10) {
            $r = tol_request('/api/v1/leads', array_merge($filters, ['email' => 'has', 'fresh' => 1, 'page' => 1, 'limit' => min(100, $room)]));
            if ($r['code'] !== 200) {
                $res['msg'] = $r['code'] === 402 ? 'TierOneLeads daily allowance used up' : ($r['code'] === 401 ? 'API key rejected (needs an active Agency plan)' : 'API error: ' . $r['error']);
                break;
            }
            $leads = (array)($r['data']['leads'] ?? []);
            foreach ($leads as $lead) {
                $o = import_lead($listId, (array)$lead);
                $res[$o]++;
            }
            $n = count($leads);
            $res['returned'] += $n;
            $room -= $n;
            $remaining = $r['data']['usage']['remaining'] ?? null;
            if ($n === 0) { $res['msg'] = 'No new matching leads'; break; }
            if (!empty($r['data']['truncated']) || ($remaining !== null && (int)$remaining <= 0)) { $res['msg'] = 'TierOneLeads allowance reached'; break; }
        }
        if ($res['msg'] === '') $res['msg'] = 'OK';
    }
    $summary = mb_substr(sprintf('%s — pulled %d, added %d, dup %d, no/invalid email %d, suppressed %d', $res['msg'], $res['returned'], $res['added'], $res['dup'], $res['invalid'], $res['suppressed']), 0, 500);
    q('UPDATE lead_sources SET pulled_today=?, pulled_date=?, total_pulled = total_pulled + ?, last_pull_at=?, last_result=? WHERE id=?',
        [$pulledToday + $res['returned'], $today, $res['returned'], now(), $summary, $s['id']]);
    if ($res['added'] > 0) sync_enrollments();
    $res['summary'] = $summary;
    return $res;
}

function pull_due_sources() {
    $due = rows("SELECT * FROM lead_sources WHERE active=1 AND (last_pull_at IS NULL OR last_pull_at <= ?) ORDER BY last_pull_at LIMIT 5",
        [gmdate('Y-m-d H:i:s', time() - 60)]);
    foreach ($due as $s) {
        if ($s['last_pull_at'] && strtotime($s['last_pull_at'] . ' UTC') + (int)$s['interval_min'] * 60 > time()) continue;
        try { pull_source($s); } catch (Exception $e) { log_event('error', 'Lead pull failed: ' . $e->getMessage()); }
    }
}
