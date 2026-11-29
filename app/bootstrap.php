<?php
define('APP_DIR', __DIR__);
define('ROOT_DIR', dirname(__DIR__));
date_default_timezone_set('UTC');
if (function_exists('mb_internal_encoding')) mb_internal_encoding('UTF-8');

if (!is_file(APP_DIR . '/config.php')) {
    if (PHP_SAPI !== 'cli') { header('Location: install.php'); }
    exit("Not installed yet. Open /install.php in your browser.\n");
}
$CONFIG = require APP_DIR . '/config.php';

require_once APP_DIR . '/helpers.php';
require_once APP_DIR . '/brevo.php';
require_once APP_DIR . '/engine.php';
require_once APP_DIR . '/leads.php';
require_once APP_DIR . '/imap.php';

// Apply schema changes shipped with newer versions (idempotent CREATE IF NOT EXISTS), once per version.
const SCHEMA_VERSION = '7';
if (setting('schema_v') !== SCHEMA_VERSION) {
    foreach (array_filter(array_map('trim', explode(";\n", file_get_contents(APP_DIR . '/schema.sql')))) as $sql) db()->exec($sql);
    // column additions: each fails harmlessly if it already exists
    foreach (['body_text MEDIUMTEXT NULL', 'opens INT UNSIGNED NOT NULL DEFAULT 0', 'first_open_at DATETIME NULL', 'last_open_at DATETIME NULL'] as $col) {
        try { db()->exec('ALTER TABLE messages ADD COLUMN ' . $col); } catch (PDOException $e) {}
    }
    foreach (['fu_snooze_until DATETIME NULL', 'fu_stopped TINYINT NOT NULL DEFAULT 0', "lead_stage VARCHAR(16) NOT NULL DEFAULT 'new'", 'lead_note TEXT NULL', 'remind_on DATE NULL'] as $col) {
        try { db()->exec('ALTER TABLE conv_meta ADD COLUMN ' . $col); } catch (PDOException $e) {}
    }
    // v6: remember which emails carried tracking, so rates only count emails that could be measured
    $hadTracked = true;
    try { db()->exec('ALTER TABLE messages ADD COLUMN tracked_opens TINYINT NOT NULL DEFAULT 0'); $hadTracked = false; } catch (PDOException $e) {}
    try { db()->exec('ALTER TABLE messages ADD COLUMN tracked_clicks TINYINT NOT NULL DEFAULT 0'); } catch (PDOException $e) {}
    if (!$hadTracked) {
        // backfill: anything opened/clicked was tracked; one-off emails sent since the first recorded open had the pixel by default
        db()->exec('UPDATE messages SET tracked_opens=1 WHERE opens>0');
        db()->exec('UPDATE messages SET tracked_clicks=1 WHERE clicks>0');
        $since = val('SELECT MIN(sent_at) FROM messages WHERE opens>0');
        if ($since) q("UPDATE messages SET tracked_opens=1 WHERE campaign_id=0 AND sent_at >= ? AND status NOT IN ('failed','queued')", [$since]);
    }
    set_setting('schema_v', SCHEMA_VERSION);
}

function start_session() {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_name('coldmail');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
    session_start();
    // idle timeout: 8 hours without activity ends the login
    if (!empty($_SESSION['uid'])) {
        if (time() - (int)($_SESSION['last'] ?? 0) > 28800) { $_SESSION = []; session_regenerate_id(true); }
        else $_SESSION['last'] = time();
    }
}
