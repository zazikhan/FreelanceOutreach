<?php
// Open-tracking pixel: /o/{messageId}/{signature}.gif — counts an open and returns a 1x1 transparent GIF.
$mid = (int)($parts[1] ?? 0);
$sig = preg_replace('/\.gif$/', '', (string)($parts[2] ?? ''));
if ($mid > 0 && hash_equals(sign('o|' . $mid), $sig)) {
    try {
        // ignore loads in the first few seconds after sending (link scanners / pre-fetch at handoff)
        q("UPDATE messages SET opens = opens + 1, first_open_at = COALESCE(first_open_at, ?), last_open_at = ?
           WHERE id = ? AND sent_at < ?", [now(), now(), $mid, gmdate('Y-m-d H:i:s', time() - 5)]);
    } catch (Exception $e) {}
}
header('Content-Type: image/gif');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
echo base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
