<?php
/**
 * Database connection for every page.
 *
 * includes/db.php holds the server's own connection settings and is not in git (each server
 * keeps its own copy). This tracked wrapper loads it and then puts MySQL on the same clock as
 * PHP (West Africa Time), so NOW(), CURRENT_TIMESTAMP and PHP's date() all agree whatever time
 * zone the hosting server itself uses.
 */
require_once __DIR__ . '/timezone.php';

// While the Super Admin restores a backup, everyone else waits a moment instead of reading or
// writing half-restored tables. The restore keeps the flag file fresh; a stale one is ignored.
if (!defined('PV_RESTORE_PAGE')) {
    $pv_restore_flag = __DIR__ . '/../storage/restore_in_progress';
    if (is_file($pv_restore_flag) && (int)@filemtime($pv_restore_flag) > time() - 600) {
        if (PHP_SAPI === 'cli') {
            exit(0);
        }
        http_response_code(503);
        header('Retry-After: 60');
        header('Content-Type: text/html; charset=UTF-8');
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">'
            . '<meta http-equiv="refresh" content="30"><title>Please wait | Project Validation System</title></head>'
            . '<body style="margin:0;font-family:system-ui,Segoe UI,Arial,sans-serif;background:#f4f6f4;display:flex;min-height:100vh;align-items:center;justify-content:center">'
            . '<div style="background:#fff;max-width:460px;margin:20px;padding:32px;border-radius:16px;border-top:5px solid #d4a72c;box-shadow:0 6px 20px rgba(0,0,0,.08);text-align:center">'
            . '<h1 style="color:#0f6b3a;font-size:22px;margin:0 0 10px">The system is being updated</h1>'
            . '<p style="color:#555;line-height:1.6;margin:0">The Super Admin is restoring the database. This usually takes less than a minute. '
            . 'This page will try again by itself. If you were saving something, save it again once the page is back.</p></div></body></html>';
        exit;
    }
}

require_once __DIR__ . '/db.php';

if (isset($conn) && $conn instanceof PDO) {
    try {
        $conn->exec("SET time_zone = " . $conn->quote((new DateTime())->format('P')));
    } catch (Exception $e) {
        error_log('Could not set the MySQL session time zone: ' . $e->getMessage());
    }
}

// Email notifications: queued messages are sent in small batches after pages are delivered.
require_once __DIR__ . '/notify.php';
pv_mail_register_background();
