<?php
// Run every 5 minutes:  */5 * * * * /usr/local/bin/php /var/www/outreach/cron.php
// Or over HTTP:  /cron.php?key=CRON_KEY
require __DIR__ . '/app/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    header('Content-Type: text/plain');
    if (!hash_equals((string)cfg('cron_key'), (string)($_GET['key'] ?? ''))) { http_response_code(403); exit("Forbidden\n"); }
}
try {
    $res = run_cron();
    echo json_encode($res) . "\n";
} catch (Throwable $e) {
    log_event('error', 'Cron crashed: ' . $e->getMessage());
    http_response_code(500);
    echo "Error: " . $e->getMessage() . "\n";
}
