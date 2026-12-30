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
