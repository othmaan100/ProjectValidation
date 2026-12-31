<?php
/**
 * Email notifications.
 *
 * Events put messages in the email_queue table, inside the same database transaction as
 * the change they report (so a rolled-back allocation sends nothing). The queue is sent
 * over SMTP in small batches:
 *   - after a page has been delivered to the browser (at most once a minute), and
 *   - by cron/send_emails.php, if a cPanel cron job is set up.
 * So bulk actions such as auto-allocation stay fast whatever the number of recipients.
 *
 * Settings live in system_settings (Super Admin > Email Notifications). Nothing is queued
 * while email is switched off, so switching it on later doesn't release a backlog.
 */

const PV_MAIL_MAX_ATTEMPTS = 5;
const PV_MAIL_KICK_INTERVAL = 60; // seconds between background sending runs

/** Email settings, read once per request. */
function pv_mail_settings(PDO $conn, $refresh = false)
{
    static $cache = null;
    if ($cache !== null && !$refresh) {
        return $cache;
    }
    $cache = [
        'mail_enabled' => '0', 'notify_allocations' => '1',
        'mail_smtp_host' => '', 'mail_smtp_port' => '465', 'mail_smtp_secure' => 'ssl',
        'mail_smtp_user' => '', 'mail_smtp_pass' => '',
        'mail_from_email' => '', 'mail_from_name' => 'FUD Project Validation (No Reply)',
        'mail_site_url' => '',
    ];
    try {
        $stmt = $conn->query("SELECT setting_key, setting_value FROM system_settings
                              WHERE setting_key LIKE 'mail\\_%' OR setting_key = 'notify_allocations'");
        foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $k => $v) {
            $cache[$k] = (string)$v;
        }
    } catch (Throwable $e) {
        // settings table unreadable: keep defaults (email off)
    }
    return $cache;
}

function pv_mail_queue_exists(PDO $conn)
{
    static $exists = null;
    if ($exists === null) {
        try {
            $s = $conn->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'email_queue'");
            $exists = (int)$s->fetchColumn() > 0;
        } catch (Throwable $e) {
            $exists = false;
        }
    }
    return $exists;
}

/** True when an event of this kind should be queued now. */
function pv_mail_event_on(PDO $conn, $setting)
{
    $s = pv_mail_settings($conn);
    return $s['mail_enabled'] === '1' && ($s[$setting] ?? '0') === '1' && pv_mail_queue_exists($conn);
}

/** The site's address, for links in emails. */
function pv_mail_site_url(PDO $conn)
{
    $configured = rtrim(pv_mail_settings($conn)['mail_site_url'], '/');
    if ($configured !== '') {
        return $configured . '/';
    }
    if (!empty($_SERVER['HTTP_HOST'])) {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        $root = defined('PROJECT_ROOT') ? PROJECT_ROOT : '/';
        return ($https ? 'https://' : 'http://') . $_SERVER['HTTP_HOST'] . $root;
    }
    return '';
}

/**
 * Adds one message to the queue. $event_key names the thing the message is about
 * (e.g. "supervision:student:12"); a newer message for the same key replaces an older one
 * that hasn't been sent yet, so a quick change of mind sends only the final result.
 */
function pv_queue_email(PDO $conn, $to, $to_name, $subject, $html, $event_key = null)
{
    $to = trim((string)$to);
    if (!filter_var($to, FILTER_VALIDATE_EMAIL) || !pv_mail_queue_exists($conn)) {
        return false;
    }
    try {
        if ($event_key !== null) {
            $conn->prepare("DELETE FROM email_queue WHERE event_key = ? AND status = 'pending'")->execute([$event_key]);
        }
        $conn->prepare("INSERT INTO email_queue (to_email, to_name, subject, body_html, event_key) VALUES (?, ?, ?, ?, ?)")
             ->execute([$to, (string)$to_name, (string)$subject, (string)$html, $event_key]);
        return true;
    } catch (Throwable $e) {
        // A notification must never break the action that triggered it.
        error_log('Could not queue email: ' . $e->getMessage());
        return false;
    }
}

/* ------------------------------------------------------------------ */
/*  Message layout                                                     */
/* ------------------------------------------------------------------ */

function pv_mail_e($s)
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

/**
 * Branded HTML email. $paragraphs are plain text; $details is label => value (plain text);
 * $button is [label, url] or null.
 */
function pv_mail_layout($greeting, array $paragraphs, array $details = [], $button = null, $note = '')
{
    $p = '';
    foreach ($paragraphs as $para) {
        $p .= '<p style="margin:0 0 14px;line-height:1.55">' . pv_mail_e($para) . '</p>';
    }
    $rows = '';
    foreach ($details as $label => $value) {
        if ($value === null || $value === '') {
            continue;
        }
        $rows .= '<tr><td style="padding:8px 12px;color:#5b6472;font-size:13px;white-space:nowrap;vertical-align:top;border-bottom:1px solid #e5ece8">'
            . pv_mail_e($label) . '</td><td style="padding:8px 12px;font-size:14px;border-bottom:1px solid #e5ece8"><strong>'
            . nl2br(pv_mail_e($value)) . '</strong></td></tr>';
    }
    $table = $rows ? '<table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;border-collapse:collapse;background:#f4f9f6;border-radius:8px;margin:4px 0 18px">' . $rows . '</table>' : '';
    $btn = $button ? '<p style="margin:22px 0 8px"><a href="' . pv_mail_e($button[1]) . '" style="background:#0f6b3a;color:#ffffff;text-decoration:none;padding:12px 22px;border-radius:8px;font-weight:bold;display:inline-block">'
        . pv_mail_e($button[0]) . '</a></p>' : '';
    $note_html = $note !== '' ? '<p style="margin:14px 0 0;font-size:13px;color:#5b6472;line-height:1.5">' . pv_mail_e($note) . '</p>' : '';

    return '<!DOCTYPE html><html><body style="margin:0;padding:0;background:#f4f7f5;font-family:Arial,Helvetica,sans-serif;color:#1f2937">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f7f5;padding:24px 12px"><tr><td align="center">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:580px;background:#ffffff;border-radius:12px;overflow:hidden;border:1px solid #dfe7e2">'
        . '<tr><td style="background:#0a4d2a;border-bottom:4px solid #d4a72c;padding:18px 24px;color:#ffffff">'
        . '<div style="font-size:18px;font-weight:bold">Federal University Dutse</div>'
        . '<div style="font-size:13px;opacity:0.85;margin-top:2px">Project Validation System</div></td></tr>'
        . '<tr><td style="padding:26px 24px 22px;font-size:15px">'
        . '<p style="margin:0 0 14px">' . pv_mail_e($greeting) . '</p>' . $p . $table . $btn . $note_html
        . '</td></tr>'
        . '<tr><td style="padding:14px 24px;background:#f9fbfa;border-top:1px solid #e5ece8;font-size:12px;color:#5b6472">'
        . 'This is an automatic message from the FUD Project Validation System. Please do not reply to this email; use In-App Messages in the system instead.'
        . '</td></tr></table></td></tr></table></body></html>';
}

/** Plain-text version of an HTML email, for mail programs that don't show HTML. */
function pv_mail_text($html)
{
    $text = preg_replace('#<a [^>]*href="([^"]*)"[^>]*>(.*?)</a>#is', '$2: $1', $html);
    $text = preg_replace('#</td>\s*<td[^>]*>#i', ": ", $text);   // "Label: value"
    $text = preg_replace('#<br\s*/?>\s*#i', "\n  ", $text);          // lines inside a value
    $text = preg_replace('#</(p|tr|div|h\d)>#i', "\n", $text);
    $text = html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8');
    $text = preg_replace("/[ \t]+/", ' ', $text);
    return trim(preg_replace("/\n\s*\n+/", "\n\n", $text));
}

/* ------------------------------------------------------------------ */
/*  Events                                                             */
/* ------------------------------------------------------------------ */

/**
 * A student was allocated to a supervisor (or moved to a new one): tell both.
 * Call it inside the transaction that makes the change.
 */
function pv_notify_supervision(PDO $conn, $student_id, $supervisor_id, $reassigned = false)
{
    if (!pv_mail_event_on($conn, 'notify_allocations')) {
        return;
    }
    try {
        $stmt = $conn->prepare("SELECT s.id, s.name, s.reg_no, s.email, s.phone, s.session, d.department_name,
                                       (SELECT pt.topic FROM project_topics pt WHERE pt.student_id = s.id AND pt.status = 'approved' ORDER BY pt.id DESC LIMIT 1) AS topic
                                FROM students s LEFT JOIN departments d ON d.id = s.department WHERE s.id = ?");
        $stmt->execute([$student_id]);
        $stu = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt = $conn->prepare("SELECT id, name, email, phone FROM supervisors WHERE id = ?");
        $stmt->execute([$supervisor_id]);
        $sup = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$stu || !$sup) {
            return;
        }
        $site = pv_mail_site_url($conn);

        pv_queue_email($conn, $stu['email'], $stu['name'],
            ($reassigned ? 'Your project supervisor has changed: ' : 'Your project supervisor: ') . $sup['name'],
            pv_mail_layout('Dear ' . $stu['name'] . ',', [
                $reassigned
                    ? 'Your final-year project has been moved to a new supervisor.'
                    : 'You have been allocated a supervisor for your final-year project.',
                'Please contact your supervisor soon to agree on how you will work together.',
            ], [
                'Supervisor' => $sup['name'],
                'Email' => $sup['email'],
                'Phone' => $sup['phone'],
                'Project topic' => $stu['topic'],
                'Session' => $stu['session'],
            ], $site !== '' ? ['Open the Project Validation System', $site] : null,
            'You can also chat with your supervisor through In-App Messages after you sign in.'),
            'supervision:student:' . (int)$stu['id']);

        pv_queue_email($conn, $sup['email'], $sup['name'],
            'New project student allocated: ' . $stu['name'],
            pv_mail_layout('Dear ' . $sup['name'] . ',', [
                'A final-year student has been allocated to you for project supervision.',
            ], [
                'Student' => $stu['name'],
                'Registration no.' => $stu['reg_no'],
                'Department' => $stu['department_name'],
                'Project topic' => $stu['topic'],
                'Email' => $stu['email'],
                'Phone' => $stu['phone'],
                'Session' => $stu['session'],
            ], $site !== '' ? ['View my students', $site . 'supervisor/sup_view_students.php'] : null),
            'supervision:supervisor:' . (int)$sup['id'] . ':' . (int)$stu['id']);
    } catch (Throwable $e) {
        error_log('Supervision notification failed: ' . $e->getMessage());
    }
}

/** A student was put on a defense panel: tell the student. Call inside the transaction. */
function pv_notify_panel_assignment(PDO $conn, $student_id, $panel_id)
{
    if (!pv_mail_event_on($conn, 'notify_allocations')) {
        return;
    }
    try {
        $stmt = $conn->prepare("SELECT id, name, email FROM students WHERE id = ?");
        $stmt->execute([$student_id]);
        $stu = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt = $conn->prepare("SELECT * FROM defense_panels WHERE id = ?");
        $stmt->execute([$panel_id]);
        $panel = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$stu || !$panel) {
            return;
        }
        $stmt = $conn->prepare("SELECT sp.name FROM panel_members pm JOIN supervisors sp ON sp.id = pm.supervisor_id WHERE pm.panel_id = ? ORDER BY sp.name");
        $stmt->execute([$panel_id]);
        $members = $stmt->fetchAll(PDO::FETCH_COLUMN);

        $types = ['proposal' => 'Proposal defense', 'internal' => 'Internal defense', 'external' => 'External defense'];
        $type = $types[$panel['panel_type']] ?? ucfirst((string)$panel['panel_type']) . ' defense';
        $date = !empty($panel['panel_date']) ? date('l, j F Y', strtotime($panel['panel_date'])) : 'To be announced';
        $time = !empty($panel['panel_time']) ? date('g:i a', strtotime($panel['panel_time'])) : '';
        $site = pv_mail_site_url($conn);

        pv_queue_email($conn, $stu['email'], $stu['name'],
            $type . ' panel: ' . $panel['panel_name'],
            pv_mail_layout('Dear ' . $stu['name'] . ',', [
                'You have been assigned to a panel for your ' . strtolower($type) . '.',
            ], [
                'Stage' => $type,
                'Panel' => $panel['panel_name'],
                'Date' => $date,
                'Time' => $time,
                'Venue' => $panel['venue'] ?? '',
                'Examiners' => $members ? implode("\n", $members) : '',
            ], $site !== '' ? ['View my defense panels', $site . 'student/stu_view_panels.php'] : null,
            'Dates and venues can change. Always check My Defense Panels in the system before your defense.'),
            'panel:' . (int)$stu['id'] . ':' . $panel['panel_type']);
    } catch (Throwable $e) {
        error_log('Panel notification failed: ' . $e->getMessage());
    }
}

/* ------------------------------------------------------------------ */
/*  Sending                                                            */
/* ------------------------------------------------------------------ */

/** A configured PHPMailer, or null with $error set. */
function pv_mailer(array $s, &$error = null)
{
    if ($s['mail_smtp_host'] === '' || $s['mail_from_email'] === '') {
        $error = 'Email is not configured yet (SMTP server and From address are required).';
        return null;
    }
    $autoload = dirname(__DIR__) . '/vendor/autoload.php';
    if (!class_exists('PHPMailer\\PHPMailer\\PHPMailer') && is_file($autoload)) {
        require_once $autoload;
    }
    if (!class_exists('PHPMailer\\PHPMailer\\PHPMailer')) {
        $error = 'The PHPMailer library is missing from vendor/.';
        return null;
    }
    $m = new PHPMailer\PHPMailer\PHPMailer(true);
    $m->isSMTP();
    $m->Host = $s['mail_smtp_host'];
    $m->Port = (int)$s['mail_smtp_port'] ?: 465;
    if ($s['mail_smtp_secure'] === 'ssl') {
        $m->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
    } elseif ($s['mail_smtp_secure'] === 'tls') {
        $m->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
    } else {
        $m->SMTPSecure = '';
        $m->SMTPAutoTLS = false;
    }
    if ($s['mail_smtp_user'] !== '') {
        $m->SMTPAuth = true;
        $m->Username = $s['mail_smtp_user'];
        $m->Password = $s['mail_smtp_pass'];
    }
    $m->Timeout = 15;
    $m->CharSet = PHPMailer\PHPMailer\PHPMailer::CHARSET_UTF8;
    $m->setFrom($s['mail_from_email'], $s['mail_from_name']);
    return $m;
}

/** Sends one message straight away (used by "Send test email"). Returns '' or the error. */
function pv_mail_send_now(PDO $conn, $to, $to_name, $subject, $html)
{
    $error = '';
    $m = pv_mailer(pv_mail_settings($conn, true), $error);
    if (!$m) {
        return $error;
    }
    try {
        $m->addAddress($to, $to_name);
        $m->isHTML(true);
        $m->Subject = $subject;
        $m->Body = $html;
        $m->AltBody = pv_mail_text($html);
        $m->send();
        return '';
    } catch (Throwable $e) {
        return $m->ErrorInfo ?: $e->getMessage();
    }
}

/**
 * Sends up to $limit queued messages. Returns ['sent' => n, 'failed' => n, 'error' => last error].
 * Safe to run from several requests at once: each message is claimed before it is sent.
 */
function pv_mail_process_queue(PDO $conn, $limit = 10)
{
    $result = ['sent' => 0, 'failed' => 0, 'error' => ''];
    $s = pv_mail_settings($conn, true);
    if ($s['mail_enabled'] !== '1' || !pv_mail_queue_exists($conn)) {
        return $result;
    }
    // A message left 'sending' by a request that died goes back in the queue.
    $conn->exec("UPDATE email_queue SET status = 'pending' WHERE status = 'sending' AND updated_at < NOW() - INTERVAL 15 MINUTE");

    $ids = $conn->query("SELECT id FROM email_queue WHERE status = 'pending' AND next_attempt_at <= NOW() ORDER BY id LIMIT " . (int)$limit)
                ->fetchAll(PDO::FETCH_COLUMN);
    if (!$ids) {
        return $result;
    }
    $error = '';
    $m = pv_mailer($s, $error);
    if (!$m) {
        $result['error'] = $error;
        return $result;
    }
    $m->SMTPKeepAlive = true;
    $claim = $conn->prepare("UPDATE email_queue SET status = 'sending', attempts = attempts + 1 WHERE id = ? AND status = 'pending'");
    $load = $conn->prepare("SELECT * FROM email_queue WHERE id = ?");
    $done = $conn->prepare("UPDATE email_queue SET status = 'sent', sent_at = NOW(), last_error = NULL, body_html = '' WHERE id = ?");
    $fail = $conn->prepare("UPDATE email_queue SET status = IF(attempts >= ?, 'failed', 'pending'),
                                   next_attempt_at = NOW() + INTERVAL (attempts * 10) MINUTE, last_error = ? WHERE id = ?");
    foreach ($ids as $id) {
        $claim->execute([$id]);
        if ($claim->rowCount() !== 1) {
            continue; // another request took it
        }
        $load->execute([$id]);
        $msg = $load->fetch(PDO::FETCH_ASSOC);
        try {
            $m->clearAddresses();
            $m->addAddress($msg['to_email'], $msg['to_name']);
            $m->isHTML(true);
            $m->Subject = $msg['subject'];
            $m->Body = $msg['body_html'];
            $m->AltBody = pv_mail_text($msg['body_html']);
            $m->send();
            $done->execute([$id]);
            $result['sent']++;
        } catch (Throwable $e) {
            $err = substr($m->ErrorInfo ?: $e->getMessage(), 0, 500);
            $fail->execute([PV_MAIL_MAX_ATTEMPTS, $err, $id]);
            $result['failed']++;
            $result['error'] = $err;
            if (stripos($err, 'connect') !== false || stripos($err, 'authenticate') !== false) {
                break; // the server itself is unreachable or refusing us: stop this run
            }
        }
    }
    try {
        $m->smtpClose();
    } catch (Throwable $e) {
    }
    return $result;
}

/**
 * Sends a few queued messages after the current page has been delivered, at most once a minute.
 * Called from includes/database.php, so it runs on ordinary page views.
 */
function pv_mail_register_background()
{
    if (PHP_SAPI === 'cli') {
        return;
    }
    register_shutdown_function(function () {
        global $conn;
        if (!($conn instanceof PDO)) {
            return;
        }
        $stamp = dirname(__DIR__) . '/storage/mail_last_run';
        $last = @filemtime($stamp);
        if ($last !== false && time() - $last < PV_MAIL_KICK_INTERVAL) {
            return;
        }
        try {
            $s = pv_mail_settings($conn);
            if ($s['mail_enabled'] !== '1' || !pv_mail_queue_exists($conn)) {
                return;
            }
            if (!is_dir(dirname($stamp))) {
                @mkdir(dirname($stamp), 0755, true);
                @file_put_contents(dirname($stamp) . "/.htaccess", "Require all denied\n");
            }
            @touch($stamp); // checked at most once a minute, whether or not mail is waiting
            if (!(int)$conn->query("SELECT COUNT(*) FROM email_queue WHERE status = 'pending' AND next_attempt_at <= NOW()")->fetchColumn()) {
                return;
            }

            // Hand the page to the browser first, and release the session so the user's
            // next click isn't kept waiting while email is sent.
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            while (ob_get_level() > 0) {
                @ob_end_flush();
            }
            @flush();
            $detached = false;
            if (function_exists("fastcgi_finish_request")) {
                $detached = fastcgi_finish_request();
            } elseif (function_exists("litespeed_finish_request")) {
                $detached = litespeed_finish_request();
            }
            ignore_user_abort(true);
            @set_time_limit(60);
            pv_mail_process_queue($conn, $detached ? 10 : 3);
        } catch (Throwable $e) {
            error_log('Background email sending failed: ' . $e->getMessage());
        }
    });
}
