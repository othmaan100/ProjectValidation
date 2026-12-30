<?php
/**
 * Email notification settings, test sending and the outgoing queue.
 */
require_once __DIR__ . '/../includes/session.php'; pv_session_start();
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/database.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header("Location: " . PROJECT_ROOT);
    exit();
}

$h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
$flash = ['type' => '', 'text' => ''];
$queue_ready = pv_mail_queue_exists($conn);
$action = $_POST['action'] ?? '';

$save = function ($key, $value) use ($conn) {
    $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)
                    ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$key, (string)$value]);
};

if ($action === 'save_settings') {
    $host = trim($_POST['mail_smtp_host'] ?? '');
    $port = (int)($_POST['mail_smtp_port'] ?? 0);
    $secure = in_array($_POST['mail_smtp_secure'] ?? '', ['ssl', 'tls', 'none'], true) ? $_POST['mail_smtp_secure'] : 'ssl';
    $from = trim($_POST['mail_from_email'] ?? '');
    $site = trim($_POST['mail_site_url'] ?? '');
    $enabled = !empty($_POST['mail_enabled']);
    $problems = [];
    if ($from !== '' && !filter_var($from, FILTER_VALIDATE_EMAIL)) {
        $problems[] = 'The From address is not a valid email address.';
    }
    if ($port < 1 || $port > 65535) {
        $problems[] = 'The port must be a number such as 465 or 587.';
    }
    if ($site !== '' && !preg_match('#^https?://[^\s"<>]+$#i', $site)) {
        $problems[] = 'The site address must start with https:// (for example https://projects.fud.edu.ng/).';
    }
    if ($enabled && ($host === '' || $from === '')) {
        $problems[] = 'To switch email on, fill in the SMTP server and the From address.';
    }
    if ($problems) {
        $flash = ['type' => 'error', 'text' => implode(' ', $problems)];
    } else {
        $save('mail_enabled', $enabled ? '1' : '0');
        $save('notify_allocations', !empty($_POST['notify_allocations']) ? '1' : '0');
        $save('mail_smtp_host', $host);
        $save('mail_smtp_port', $port);
        $save('mail_smtp_secure', $secure);
        $save('mail_smtp_user', trim($_POST['mail_smtp_user'] ?? ''));
        if (($_POST['mail_smtp_pass'] ?? '') !== '') { // blank keeps the saved password
            $save('mail_smtp_pass', $_POST['mail_smtp_pass']);
        }
        $save('mail_from_email', $from);
        $save('mail_from_name', trim($_POST['mail_from_name'] ?? '') ?: 'FUD Project Validation System');
        $save('mail_site_url', $site);
        $flash = ['type' => 'success', 'text' => 'Email settings saved.' . ($enabled ? ' Send a test email to check them.' : ' Email is switched off; nothing will be sent.')];
    }
}

if ($action === 'send_test') {
    $to = trim($_POST['test_to'] ?? '');
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        $flash = ['type' => 'error', 'text' => 'Enter a valid email address to send the test to.'];
    } else {
        $site = pv_mail_site_url($conn);
        $err = pv_mail_send_now($conn, $to, '', 'Test email from the FUD Project Validation System',
            pv_mail_layout('Hello,', [
                'This is a test email from the Project Validation System.',
                'If you can read this, email notifications are set up correctly.',
            ], ['Sent' => date('l, j F Y, g:i a'), 'Sent by' => $_SESSION['username'] ?? ''],
            $site !== '' ? ['Open the Project Validation System', $site] : null));
        $flash = $err === ''
            ? ['type' => 'success', 'text' => "Test email sent to $to. If it doesn't arrive within a few minutes, check the spam folder."]
            : ['type' => 'error', 'text' => 'The test email could not be sent: ' . $err];
    }
}

if ($action === 'send_now' && $queue_ready) {
    $r = pv_mail_process_queue($conn, 25);
    $flash = $r['error'] !== '' && $r['sent'] === 0
        ? ['type' => 'error', 'text' => 'Nothing could be sent: ' . $r['error']]
        : ['type' => 'success', 'text' => "Sent {$r['sent']} message(s)" . ($r['failed'] ? ", {$r['failed']} failed (they will be retried)." : '.')];
}

if ($action === 'retry_failed' && $queue_ready) {
    $n = $conn->exec("UPDATE email_queue SET status = 'pending', attempts = 0, next_attempt_at = NOW() WHERE status = 'failed'");
    $flash = ['type' => 'success', 'text' => "$n failed message(s) put back in the queue."];
}

if ($action === 'clear_sent' && $queue_ready) {
    $n = $conn->exec("DELETE FROM email_queue WHERE status = 'sent' AND sent_at < NOW() - INTERVAL 30 DAY");
    $flash = ['type' => 'success', 'text' => "Removed $n sent message(s) older than 30 days from the log."];
}

$s = pv_mail_settings($conn, true);
$counts = ['pending' => 0, 'sending' => 0, 'sent' => 0, 'failed' => 0];
$recent = [];
if ($queue_ready) {
    foreach ($conn->query("SELECT status, COUNT(*) FROM email_queue GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR) as $st => $n) {
        $counts[$st] = (int)$n;
    }
    $recent = $conn->query("SELECT to_email, to_name, subject, status, attempts, last_error, created_at, sent_at
                            FROM email_queue ORDER BY id DESC LIMIT 25")->fetchAll(PDO::FETCH_ASSOC);
}
$cron_path = realpath(__DIR__ . '/../cron/send_emails.php') ?: 'cron/send_emails.php';
$admin_email = (string)$conn->query("SELECT email FROM users WHERE id = " . (int)$_SESSION['user_id'])->fetchColumn();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Email Notifications | Super Admin</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        .em-page { max-width: 1100px; margin: 0 auto; padding: 24px 20px 40px; }
        .em-title h1 { font-size: 26px; color: var(--fud-green-darker); margin: 0 0 6px; display: flex; align-items: center; gap: 12px; }
        .em-title p { color: var(--text-muted); margin: 0 0 22px; }
        .em-card { background: #fff; border: 1px solid var(--border-color); border-radius: 16px; padding: 24px; margin-bottom: 22px; box-shadow: 0 4px 14px rgba(0,0,0,0.04); }
        .em-card h2 { font-size: 19px; margin: 0 0 8px; color: var(--fud-green-darker); display: flex; align-items: center; gap: 10px; }
        .em-card > p { color: var(--text-muted); margin: 0 0 16px; line-height: 1.55; }
        .em-page form { background: none; padding: 0; margin: 0; box-shadow: none; border: none; max-width: none; width: auto; }
        .em-page input, .em-page select { box-sizing: border-box; }
        .em-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(260px, 100%), 1fr)); gap: 16px 20px; }
        .em-field label { display: block; font-size: 14px; font-weight: 600; margin-bottom: 6px; color: var(--text-main); }
        .em-field input, .em-field select { width: 100%; padding: 11px 13px; border: 1.5px solid var(--border-color); border-radius: 10px; font-size: 15px; font-family: inherit; background: #fff; }
        .em-field small { display: block; color: var(--text-muted); font-size: 12.5px; margin-top: 5px; line-height: 1.45; }
        .em-switch { display: flex; gap: 10px; align-items: flex-start; padding: 12px 14px; border-radius: 12px; background: var(--fud-green-soft); margin-bottom: 12px; }
        .em-switch input { width: 20px; height: 20px; margin-top: 2px; accent-color: var(--fud-green); flex-shrink: 0; }
        .em-switch strong { display: block; color: var(--fud-green-darker); }
        .em-switch span { font-size: 13.5px; color: var(--text-muted); }
        .em-btn { display: inline-flex; align-items: center; gap: 8px; padding: 11px 18px; border: none; border-radius: 10px; font-weight: 600; font-size: 15px; cursor: pointer; font-family: inherit; }
        .em-btn-primary { background: var(--fud-green); color: #fff; }
        .em-btn-primary:hover { background: var(--fud-green-dark); }
        .em-btn-light { background: var(--fud-green-soft); color: var(--fud-green-dark); }
        .em-btn-light:hover { background: var(--fud-green); color: #fff; }
        .em-actions { display: flex; gap: 10px; flex-wrap: wrap; margin-top: 18px; align-items: flex-end; }
        .em-alert { padding: 12px 16px; border-radius: 12px; margin-bottom: 18px; }
        .em-alert.success { background: #f0fdf4; color: var(--fud-success); border-left: 4px solid var(--fud-success); }
        .em-alert.error { background: #fef2f2; color: var(--fud-danger); border-left: 4px solid var(--fud-danger); }
        .em-alert.warn { background: var(--fud-gold-soft); color: var(--fud-gold-dark); border-left: 4px solid var(--fud-gold); }
        .em-stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap: 12px; margin-bottom: 16px; }
        .em-stat { border: 1px solid var(--border-color); border-radius: 12px; padding: 12px 14px; }
        .em-stat b { display: block; font-size: 22px; color: var(--fud-green-darker); }
        .em-stat span { font-size: 13px; color: var(--text-muted); }
        .em-table { width: 100%; border-collapse: collapse; font-size: 14px; }
        .em-table th, .em-table td { padding: 9px 10px; border-bottom: 1px solid var(--border-color); text-align: left; vertical-align: top; }
        .em-pill { padding: 3px 9px; border-radius: 20px; font-size: 12px; font-weight: 700; text-transform: uppercase; }
        .em-pill.sent { background: #dcfce7; color: var(--fud-success); }
        .em-pill.pending, .em-pill.sending { background: var(--fud-gold-soft); color: var(--fud-gold-dark); }
        .em-pill.failed { background: #fee2e2; color: var(--fud-danger); }
        .em-err { color: var(--fud-danger); font-size: 12.5px; margin-top: 4px; }
        .em-steps { margin: 0; padding-left: 20px; line-height: 1.75; color: var(--text-main); font-size: 14.5px; }
        .em-steps code { background: #f1f5f2; padding: 2px 6px; border-radius: 5px; font-size: 13px; word-break: break-all; }
    </style>
</head>
<body>
<?php include_once __DIR__ . '/../includes/header.php'; ?>

<div class="em-page">
    <div class="em-title">
        <h1><i class="fas fa-envelope-open-text"></i> Email Notifications</h1>
        <p>Students and supervisors get an email when a supervisor is allocated or a student is put on a defense panel.</p>
    </div>

    <?php if (!$queue_ready): ?>
        <div class="em-alert warn"><i class="fas fa-database"></i> Run <a href="sa_db_upgrade.php"><strong>Database Upgrade</strong></a> first. It adds the table that holds outgoing email. Until then no notifications are sent.</div>
    <?php endif; ?>
    <?php if ($flash['text'] !== ''): ?>
        <div class="em-alert <?= $h($flash['type']) ?>" role="status"><?= $h($flash['text']) ?></div>
    <?php endif; ?>

    <section class="em-card">
        <h2><i class="fas fa-sliders"></i> Settings</h2>
        <p>Create an address such as <strong>noreply@yourdomain</strong> in cPanel &rarr; Email Accounts, then enter its details here. cPanel shows the server and port under that account's <em>Connect Devices</em> (Mail Client Manual Settings).</p>
        <form method="POST" autocomplete="off">
            <input type="hidden" name="action" value="save_settings">
            <label class="em-switch">
                <input type="checkbox" name="mail_enabled" value="1" <?= $s['mail_enabled'] === '1' ? 'checked' : '' ?>>
                <div><strong>Send email notifications</strong><span>When off, nothing is queued or sent.</span></div>
            </label>
            <label class="em-switch">
                <input type="checkbox" name="notify_allocations" value="1" <?= $s['notify_allocations'] === '1' ? 'checked' : '' ?>>
                <div><strong>Allocations</strong><span>Student and supervisor when a supervisor is allocated or changed; student when put on a defense panel.</span></div>
            </label>

            <div class="em-grid" style="margin-top: 10px;">
                <div class="em-field">
                    <label for="mail_smtp_host">SMTP server</label>
                    <input id="mail_smtp_host" name="mail_smtp_host" value="<?= $h($s['mail_smtp_host']) ?>" placeholder="mail.yourdomain.edu.ng">
                </div>
                <div class="em-field">
                    <label for="mail_smtp_port">Port</label>
                    <input id="mail_smtp_port" name="mail_smtp_port" inputmode="numeric" value="<?= $h($s['mail_smtp_port']) ?>">
                    <small>Usually 465 with SSL, or 587 with STARTTLS.</small>
                </div>
                <div class="em-field">
                    <label for="mail_smtp_secure">Encryption</label>
                    <select id="mail_smtp_secure" name="mail_smtp_secure">
                        <?php foreach (['ssl' => 'SSL (port 465)', 'tls' => 'STARTTLS (port 587)', 'none' => 'None (not recommended)'] as $v => $l): ?>
                            <option value="<?= $v ?>" <?= $s['mail_smtp_secure'] === $v ? 'selected' : '' ?>><?= $l ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="em-field">
                    <label for="mail_smtp_user">Username</label>
                    <input id="mail_smtp_user" name="mail_smtp_user" value="<?= $h($s['mail_smtp_user']) ?>" placeholder="noreply@yourdomain.edu.ng" autocomplete="off">
                    <small>Normally the full email address.</small>
                </div>
                <div class="em-field">
                    <label for="mail_smtp_pass">Password</label>
                    <input id="mail_smtp_pass" name="mail_smtp_pass" type="password" placeholder="<?= $s['mail_smtp_pass'] !== '' ? 'Saved (leave blank to keep)' : 'Email account password' ?>" autocomplete="new-password">
                </div>
                <div class="em-field">
                    <label for="mail_from_email">From address</label>
                    <input id="mail_from_email" name="mail_from_email" type="email" value="<?= $h($s['mail_from_email']) ?>" placeholder="noreply@yourdomain.edu.ng">
                    <small>Use the same address as the username, or mail may be marked as spam.</small>
                </div>
                <div class="em-field">
                    <label for="mail_from_name">From name</label>
                    <input id="mail_from_name" name="mail_from_name" value="<?= $h($s['mail_from_name']) ?>">
                </div>
                <div class="em-field">
                    <label for="mail_site_url">Site address for links (optional)</label>
                    <input id="mail_site_url" name="mail_site_url" value="<?= $h($s['mail_site_url']) ?>" placeholder="<?= $h(pv_mail_site_url($conn)) ?>">
                    <small>Buttons in emails link here. Leave blank to use the address you are using now.</small>
                </div>
            </div>
            <div class="em-actions">
                <button type="submit" class="em-btn em-btn-primary"><i class="fas fa-floppy-disk"></i> Save settings</button>
            </div>
        </form>

        <form method="POST" class="em-actions" style="margin-top: 22px; padding-top: 18px; border-top: 1px solid var(--border-color);">
            <input type="hidden" name="action" value="send_test">
            <div class="em-field" style="flex: 1; min-width: 220px; max-width: 360px;">
                <label for="test_to">Send a test email to</label>
                <input id="test_to" name="test_to" type="email" value="<?= $h($admin_email) ?>" required>
            </div>
            <button type="submit" class="em-btn em-btn-light"><i class="fas fa-paper-plane"></i> Send test email</button>
        </form>
    </section>

    <section class="em-card">
        <h2><i class="fas fa-inbox"></i> Outgoing email</h2>
        <p>Messages wait here and are sent a few at a time while people use the system, so large allocations stay fast. Failed messages are retried up to <?= PV_MAIL_MAX_ATTEMPTS ?> times.</p>
        <div class="em-stats">
            <div class="em-stat"><b><?= $counts['pending'] + $counts['sending'] ?></b><span>Waiting</span></div>
            <div class="em-stat"><b><?= $counts['sent'] ?></b><span>Sent</span></div>
            <div class="em-stat"><b><?= $counts['failed'] ?></b><span>Failed</span></div>
        </div>
        <div class="em-actions" style="margin-top: 0; margin-bottom: 16px;">
            <form method="POST"><input type="hidden" name="action" value="send_now"><button class="em-btn em-btn-light" <?= $queue_ready ? '' : 'disabled' ?>><i class="fas fa-paper-plane"></i> Send waiting now</button></form>
            <?php if ($counts['failed']): ?>
                <form method="POST"><input type="hidden" name="action" value="retry_failed"><button class="em-btn em-btn-light"><i class="fas fa-rotate-right"></i> Retry failed</button></form>
            <?php endif; ?>
            <?php if ($counts['sent']): ?>
                <form method="POST"><input type="hidden" name="action" value="clear_sent"><button class="em-btn em-btn-light"><i class="fas fa-broom"></i> Clear sent older than 30 days</button></form>
            <?php endif; ?>
        </div>
        <?php if ($recent): ?>
            <table class="em-table stack-on-phone">
                <thead><tr><th>To</th><th>Subject</th><th>Status</th><th>Queued</th></tr></thead>
                <tbody>
                <?php foreach ($recent as $r): ?>
                    <tr>
                        <td data-label="To"><?= $h($r['to_name']) ?><div style="color: var(--text-muted); font-size: 12.5px;"><?= $h($r['to_email']) ?></div></td>
                        <td data-label="Subject"><?= $h($r['subject']) ?></td>
                        <td data-label="Status"><span class="em-pill <?= $h($r['status']) ?>"><?= $h($r['status']) ?></span>
                            <?php if ($r['last_error'] && $r['status'] !== 'sent'): ?><div class="em-err"><?= $h($r['last_error']) ?></div><?php endif; ?></td>
                        <td data-label="Queued"><?= $h(date('j M, g:i a', strtotime($r['created_at']))) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php else: ?>
            <p style="color: var(--text-muted); margin: 0;">No email has been queued yet.</p>
        <?php endif; ?>
    </section>

    <section class="em-card">
        <h2><i class="fas fa-clock"></i> Optional: steadier sending with a cron job</h2>
        <p>Without this, email goes out while people are using the system. A cron job also sends it at quiet times.</p>
        <ol class="em-steps">
            <li>In cPanel, open <strong>Cron Jobs</strong>.</li>
            <li>Choose <strong>Once Per Five Minutes</strong> under Common Settings.</li>
            <li>Enter this command and click <strong>Add New Cron Job</strong>:<br><code>php <?= $h($cron_path) ?></code></li>
        </ol>
    </section>
</div>

<?php include_once __DIR__ . '/../includes/footer.php'; ?>
</body>
</html>
