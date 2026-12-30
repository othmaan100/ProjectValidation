<?php
/**
 * Sends queued email notifications. Optional: pages already send the queue in small
 * batches, but a cron job keeps sending steady when few people are using the site.
 *
 * cPanel > Cron Jobs, every 5 minutes:
 *   php /home/<cpanel-user>/public_html/cron/send_emails.php
 * (adjust the path to where the system is installed; the Email Notifications page shows it)
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../includes/database.php';

$total = ['sent' => 0, 'failed' => 0];
for ($round = 0; $round < 5; $round++) {           // up to 5 x 20 messages per run
    $r = pv_mail_process_queue($conn, 20);
    $total['sent'] += $r['sent'];
    $total['failed'] += $r['failed'];
    if ($r['sent'] + $r['failed'] < 20 || $r['error'] !== '' && $r['sent'] === 0) {
        break;
    }
}
if ($total['sent'] || $total['failed']) {
    echo date('Y-m-d H:i:s') . " sent {$total['sent']}, failed {$total['failed']}" . ($r['error'] ? " (last error: {$r['error']})" : '') . "\n";
}
