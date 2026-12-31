<?php
require_once __DIR__ . '/includes/session.php'; pv_session_start();
require_once __DIR__ . '/includes/auth.php';
include_once __DIR__ . '/includes/database.php';

if (!isset($_SESSION['user_id'])) {
    header("Location: index.php");
    exit();
}

$user_id = (int)$_SESSION['user_id'];
$role = $_SESSION['role'];
$dept_id = $_SESSION['department'] ?? null;

// Fallback if department is not in session
if (empty($dept_id)) {
    $stmt = $conn->prepare("SELECT department FROM users WHERE id = ?");
    $stmt->execute([$user_id]);
    $dept_id = $stmt->fetchColumn();
    $_SESSION['department'] = $dept_id;
}

// $current_session is the active academic session (set by includes/database.php)

const MSG_MAX_LEN = 2000;          // characters per message
const MSG_HISTORY_LIMIT = 300;     // most recent messages shown in a conversation
const MSG_BROADCAST_PREFIX = '[BROADCAST]: ';

$is_coord = in_array($role, ['dpc', 'hod'], true);
$role_labels = [
    'dpc' => 'Project Coordinator', 'hod' => 'Head of Department', 'sup' => 'Supervisor',
    'stu' => 'Student', 'ext' => 'External Examiner',
];

/**
 * Everyone this user may message, keyed by user id: [id, name, role, group].
 * The same list decides who appears in the sidebar and who a message may be sent to.
 *  - Coordinators (DPC, HOD): the department's other coordinator(s), supervisors and external
 *    examiners, and its students in the current session.
 *  - Supervisors: the department's coordinators and their own current students.
 *  - Students: their supervisor and the department's coordinators.
 *  - External examiners: the department's coordinators.
 */
function msg_allowed_contacts(PDO $conn, $role, $user_id, $dept_id, $session)
{
    $rows = [];
    $q = function ($sql, $params, $group) use ($conn, &$rows, $user_id) {
        $st = $conn->prepare($sql);
        $st->execute($params);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ((int)$r['id'] === (int)$user_id || isset($rows[(int)$r['id']])) continue;
            $r['id'] = (int)$r['id'];
            $r['group'] = $group;
            $rows[$r['id']] = $r;
        }
    };
    $coords = "SELECT id, name, role FROM users WHERE department = ? AND role IN ('dpc', 'hod') ORDER BY role, name";

    if (in_array($role, ['dpc', 'hod'], true)) {
        $q($coords, [$dept_id], 'staff');
        $q("SELECT id, name, role FROM users WHERE department = ? AND role IN ('sup', 'ext') ORDER BY role DESC, name", [$dept_id], 'staff');
        $q("SELECT u.id, u.name, u.role FROM students s JOIN users u ON u.id = s.id
            WHERE s.department = ? AND s.session = ? AND u.role = 'stu' ORDER BY u.name", [$dept_id, $session], 'students');
    } elseif ($role === 'sup') {
        $q($coords, [$dept_id], 'staff');
        $q("SELECT u.id, u.name, u.role FROM supervision sv JOIN users u ON u.id = sv.student_id
            WHERE sv.supervisor_id = ? AND sv.status = 'active' AND u.role = 'stu' ORDER BY u.name", [$user_id], 'students');
    } elseif ($role === 'stu') {
        $q("SELECT u.id, u.name, u.role FROM supervision sv JOIN users u ON u.id = sv.supervisor_id
            WHERE sv.student_id = ? AND sv.status = 'active' ORDER BY u.name", [$user_id], 'staff');
        $q($coords, [$dept_id], 'staff');
    } elseif ($role === 'ext') {
        $q($coords, [$dept_id], 'staff');
    }
    return $rows;
}

/** Recipients of a broadcast, or null if this user may not send that broadcast. */
function msg_broadcast_recipients(PDO $conn, $role, $user_id, $dept_id, $session, $type)
{
    $is_coord = in_array($role, ['dpc', 'hod'], true);
    if ($is_coord && $type === 'all_sups') {
        $st = $conn->prepare("SELECT id FROM users WHERE department = ? AND role = 'sup'");
        $st->execute([$dept_id]);
    } elseif ($is_coord && $type === 'all_stus') {
        // Current-session students only: graduated students are not messaged
        $st = $conn->prepare("SELECT u.id FROM students s JOIN users u ON u.id = s.id
                              WHERE s.department = ? AND s.session = ? AND u.role = 'stu'");
        $st->execute([$dept_id, $session]);
    } elseif ($role === 'sup' && $type === 'my_stus') {
        $st = $conn->prepare("SELECT DISTINCT sv.student_id FROM supervision sv JOIN users u ON u.id = sv.student_id
                              WHERE sv.supervisor_id = ? AND sv.status = 'active' AND u.role = 'stu'");
        $st->execute([$user_id]);
    } else {
        return null;
    }
    return array_values(array_diff(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)), [(int)$user_id]));
}

$broadcast_titles = $is_coord
    ? ['all_sups' => 'All Supervisors', 'all_stus' => 'All Students (' . $current_session . ')']
    : ($role === 'sup' ? ['my_stus' => 'My Students'] : []);

$allowed = msg_allowed_contacts($conn, $role, $user_id, $dept_id, $current_session);

// Handle sending a message or broadcast
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['send_message'])) {
    $message_text = trim(str_replace("\r\n", "\n", (string)($_POST['message_text'] ?? '')));
    $broadcast_type = (string)($_POST['broadcast_type'] ?? '');
    $receiver_id = (int)($_POST['receiver_id'] ?? 0);
    $back = $broadcast_type !== '' ? 'app_messages.php?broadcast=' . urlencode($broadcast_type)
                                   : 'app_messages.php' . ($receiver_id ? '?contact=' . $receiver_id : '');
    $error = '';

    if ($message_text === '') {
        $error = 'The message is empty.';
    } elseif (mb_strlen($message_text) > MSG_MAX_LEN) {
        $error = 'The message is too long (at most ' . MSG_MAX_LEN . ' characters).';
    } elseif ($broadcast_type !== '') {
        $recipients = msg_broadcast_recipients($conn, $role, $user_id, $dept_id, $current_session, $broadcast_type);
        if ($recipients === null) {
            $error = 'You cannot send that broadcast.';
        } elseif (!$recipients) {
            $error = 'There is nobody to send this broadcast to.';
        } else {
            $conn->beginTransaction();
            $stmt = $conn->prepare("INSERT INTO messages (sender_id, receiver_id, message_text, academic_session) VALUES (?, ?, ?, ?)");
            foreach ($recipients as $rid) {
                $stmt->execute([$user_id, $rid, MSG_BROADCAST_PREFIX . $message_text, $current_session]);
            }
            $conn->commit();
            $_SESSION['msg_flash'] = ['ok', 'Broadcast sent to ' . count($recipients) . ' ' . (count($recipients) === 1 ? 'person' : 'people') . '.'];
            header('Location: app_messages.php');
            exit();
        }
    } elseif (!$receiver_id || !isset($allowed[$receiver_id])) {
        $error = 'You cannot send a message to this person.';
    } else {
        $stmt = $conn->prepare("INSERT INTO messages (sender_id, receiver_id, message_text, academic_session) VALUES (?, ?, ?, ?)");
        $stmt->execute([$user_id, $receiver_id, $message_text, $current_session]);
        header('Location: ' . $back);
        exit();
    }

    $_SESSION['msg_flash'] = ['error', $error];
    if ($message_text !== '') $_SESSION['msg_draft'] = mb_substr($message_text, 0, MSG_MAX_LEN * 2);
    header('Location: ' . $back);
    exit();
}

$flash = $_SESSION['msg_flash'] ?? null;
$draft = $_SESSION['msg_draft'] ?? '';
unset($_SESSION['msg_flash'], $_SESSION['msg_draft']);

// Conversation summary in one pass: last message and unread count per person
$st = $conn->prepare("SELECT other_id, MAX(id) AS last_id, SUM(unread) AS unread FROM (
                          SELECT receiver_id AS other_id, id, 0 AS unread FROM messages WHERE sender_id = ?
                          UNION ALL
                          SELECT sender_id, id, (is_read = 0) FROM messages WHERE receiver_id = ?
                      ) t GROUP BY other_id");
$st->execute([$user_id, $user_id]);
$summary = [];
foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $summary[(int)$r['other_id']] = ['last_id' => (int)$r['last_id'], 'unread' => (int)$r['unread']];
}
$last_msgs = [];
if ($summary) {
    $ids = array_column($summary, 'last_id');
    $st = $conn->prepare("SELECT id, sender_id, message_text, sent_at FROM messages WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
    $st->execute($ids);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $last_msgs[(int)$r['id']] = $r;
}

// People with a conversation who can no longer be messaged (e.g. a former supervisor): read-only
$past = array_diff(array_keys($summary), array_keys($allowed));
$past_contacts = [];
if ($past) {
    $st = $conn->prepare("SELECT id, name, role FROM users WHERE id IN (" . implode(',', array_fill(0, count($past), '?')) . ")");
    $st->execute(array_values($past));
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $r['id'] = (int)$r['id'];
        $r['group'] = 'past';
        $past_contacts[$r['id']] = $r;
    }
}

// Sidebar: conversations (most recent first), then everyone else grouped
$conversations = [];
foreach ($allowed + $past_contacts as $id => $c) {
    if (isset($summary[$id], $last_msgs[$summary[$id]['last_id']])) {
        $c['last'] = $last_msgs[$summary[$id]['last_id']];
        $c['unread'] = $summary[$id]['unread'];
        $conversations[] = $c;
    }
}
usort($conversations, fn($a, $b) => (int)$b['last']['id'] <=> (int)$a['last']['id']);
$new_staff = array_filter($allowed, fn($c) => $c['group'] === 'staff' && !isset($summary[$c['id']]));
$new_students = array_filter($allowed, fn($c) => $c['group'] === 'students' && !isset($summary[$c['id']]));

$selected_contact_id = isset($_GET['contact']) ? (int)$_GET['contact'] : 0;
$selected_broadcast = (is_string($_GET['broadcast'] ?? null) && isset($broadcast_titles[$_GET['broadcast']])) ? $_GET['broadcast'] : '';
$selected = null;
$can_reply = false;
$messages = [];
$has_older = false;

if ($selected_contact_id) {
    $selected = $allowed[$selected_contact_id] ?? $past_contacts[$selected_contact_id] ?? null;
    $can_reply = isset($allowed[$selected_contact_id]);
}
if ($selected) {
    // Mark as read
    $stmt = $conn->prepare("UPDATE messages SET is_read = 1 WHERE receiver_id = ? AND sender_id = ? AND is_read = 0");
    $stmt->execute([$user_id, $selected_contact_id]);

    $stmt = $conn->prepare("SELECT * FROM messages
                            WHERE (sender_id = ? AND receiver_id = ?) OR (sender_id = ? AND receiver_id = ?)
                            ORDER BY id DESC LIMIT " . (MSG_HISTORY_LIMIT + 1));
    $stmt->execute([$user_id, $selected_contact_id, $selected_contact_id, $user_id]);
    $messages = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $has_older = count($messages) > MSG_HISTORY_LIMIT;
    $messages = array_reverse(array_slice($messages, 0, MSG_HISTORY_LIMIT));
    foreach ($conversations as &$cv) {
        if ($cv['id'] === $selected_contact_id) $cv['unread'] = 0;
    }
    unset($cv);
}

$broadcast_counts = [];
foreach ($broadcast_titles as $bt => $_) {
    $broadcast_counts[$bt] = count(msg_broadcast_recipients($conn, $role, $user_id, $dept_id, $current_session, $bt) ?? []);
}

$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$initial = fn($name) => $h(mb_strtoupper(mb_substr(trim((string)$name) ?: '?', 0, 1)));
$is_broadcast_text = fn($t) => strncmp((string)$t, MSG_BROADCAST_PREFIX, strlen(MSG_BROADCAST_PREFIX)) === 0;
$strip_broadcast = fn($t) => $is_broadcast_text($t) ? substr((string)$t, strlen(MSG_BROADCAST_PREFIX)) : (string)$t;
$when = function ($ts) {
    $t = strtotime((string)$ts);
    if (!$t) return '';
    if (date('Y-m-d', $t) === date('Y-m-d')) return date('g:i a', $t);
    if (date('Y-m-d', $t) === date('Y-m-d', strtotime('-1 day'))) return 'Yesterday';
    return date('Y') === date('Y', $t) ? date('j M', $t) : date('j M Y', $t);
};
$chat_open = $selected || $selected_broadcast;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Messages | FUD Project Validation</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="assets/css/styles.css?v=3">
    <style>
        :root {
            --primary: var(--fud-green);
            --primary-dark: var(--fud-green-dark);
            --bg-light: #f8fafc;
            --border: #e2e8f0;
            --text-main: #334155;
            --text-muted: #64748b;
        }

        .msg-wrapper {
            display: flex;
            height: calc(100vh - 120px);
            background: white;
            border-radius: 12px;
            overflow: hidden;
            box-shadow: 0 4px 20px rgba(0,0,0,0.08);
            margin: 10px 0;
        }

        /* Sidebar Styles */
        .msg-sidebar {
            width: 350px;
            border-right: 1px solid var(--border);
            display: flex;
            flex-direction: column;
            background: white;
            transition: all 0.3s ease;
        }

        .msg-sidebar .sidebar-header {
            padding: 20px;
            border-bottom: 1px solid var(--border);
            background: var(--bg-light);
        }

        .msg-sidebar .sidebar-header h3 {
            margin: 0;
            font-size: 18px;
            font-weight: 800;
            color: var(--primary);
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .contacts-list {
            flex: 1;
            overflow-y: auto;
        }

        .broadcast-section {
            padding: 10px;
            background: #fff;
            border-bottom: 1px solid var(--border);
        }

        .broadcast-btn {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 12px 15px;
            background: rgba(15, 107, 58, 0.05);
            color: var(--primary);
            border-radius: 8px;
            text-decoration: none;
            font-weight: 600;
            font-size: 13px;
            margin-bottom: 8px;
            transition: 0.2s;
            border: 1px dashed var(--primary);
        }

        .broadcast-btn:hover {
            background: rgba(15, 107, 58, 0.1);
        }

        .contact-card {
            display: flex;
            align-items: center;
            gap: 15px;
            padding: 15px 20px;
            border-bottom: 1px solid #f1f5f9;
            cursor: pointer;
            text-decoration: none;
            color: inherit;
            transition: 0.2s;
        }

        .contact-card:hover { background: #f8fafc; }
        .contact-card.active { 
            background: #ebf4ff; 
            border-left: 4px solid var(--primary);
        }

        .avatar {
            width: 45px;
            height: 45px;
            background: linear-gradient(135deg, var(--primary), var(--fud-green));
            color: white;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: 800;
            font-size: 16px;
            flex-shrink: 0;
        }

        .contact-info { flex: 1; min-width: 0; }
        .contact-name { font-weight: 700; font-size: 15px; margin-bottom: 2px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .contact-role { font-size: 12px; color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.5px; }

        /* Main Chat Area */
        .msg-main {
            flex: 1;
            display: flex;
            flex-direction: column;
            background: #f1f5f9;
            transition: all 0.3s ease;
        }

        .chat-header {
            padding: 15px 25px;
            background: white;
            border-bottom: 1px solid var(--border);
            display: flex;
            align-items: center;
            gap: 15px;
        }

        .back-btn {
            display: none;
            color: var(--text-muted);
            font-size: 18px;
            padding: 5px;
        }

        .chat-body {
            flex: 1;
            padding: 25px;
            overflow-y: auto;
            display: flex;
            flex-direction: column;
            gap: 12px;
        }

        .msg-bubble {
            max-width: 75%;
            padding: 8px 12px 22px 12px;
            border-radius: 12px;
            font-size: 14.5px;
            line-height: 1.5;
            position: relative;
            box-shadow: 0 1px 1px rgba(0,0,0,0.1);
            word-wrap: break-word;
        }

        .msg-bubble.sent {
            align-self: flex-end;
            background: #dcf8c6; /* WhatsApp sent color */
            color: #303030;
            border-top-right-radius: 2px;
        }

        .msg-bubble.received {
            align-self: flex-start;
            background: white;
            color: #303030;
            border-top-left-radius: 2px;
        }

        .msg-meta {
            font-size: 10px;
            position: absolute;
            bottom: 4px;
            right: 8px;
            opacity: 0.7;
            display: flex;
            align-items: center;
            gap: 3px;
        }

        .date-separator {
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 20px 0;
            position: relative;
        }

        .date-separator span {
            background: #e1f3fb;
            color: #54656f;
            padding: 5px 12px;
            border-radius: 8px;
            font-size: 11px;
            font-weight: 600;
            text-transform: uppercase;
            box-shadow: 0 1px 0.5px rgba(0,0,0,0.13);
        }

        .chat-footer {
            padding: 20px;
            background: white;
            border-top: 1px solid var(--border);
        }

        .input-group {
            display: flex;
            gap: 12px;
        }

        .msg-input {
            flex: 1;
            padding: 12px 20px;
            border: 2px solid var(--border);
            border-radius: 10px;
            resize: none;
            height: 48px;
            font-family: inherit;
        }

        .msg-input:focus { outline: none; border-color: var(--primary); }

        .btn-send {
            width: 48px;
            height: 48px;
            background: var(--primary);
            color: white;
            border: none;
            border-radius: 10px;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 18px;
            transition: 0.2s;
        }

        .btn-send:hover { background: var(--primary-dark); transform: scale(1.05); }

        .unread-badge {
            background: var(--fud-danger);
            color: white;
            font-size: 10px;
            padding: 2px 6px;
            border-radius: 10px;
            font-weight: 800;
        }

        /* Responsive */
        @media (max-width: 768px) {
            /* position: relative keeps the waiting chat panel inside the clipped box */
            .msg-wrapper { height: calc(100vh - 100px); margin: 0; border-radius: 0; position: relative; }
            .msg-sidebar { width: 100%; border-right: none; }
            .msg-main { width: 100%; position: absolute; top: 0; left: 0; height: 100%; z-index: 100; transform: translateX(100%); }
            
            .msg-wrapper.chat-open .msg-sidebar { display: none; }
            .msg-wrapper.chat-open .msg-main { transform: translateX(0); position: relative; }
            
            .back-btn { display: block; }
        }

        /* Sidebar search, sections, previews */
        .contact-search { padding: 10px 12px; border-bottom: 1px solid var(--border); background: #fff; }
        .contact-search input { width: 100%; box-sizing: border-box; padding: 9px 12px; border: 1px solid var(--border); border-radius: 8px; font: inherit; font-size: 14px; }
        .contact-search input:focus { outline: none; border-color: var(--primary); }
        .list-heading { padding: 10px 20px 6px; font-size: 11px; font-weight: 800; letter-spacing: .6px; text-transform: uppercase; color: var(--text-muted); background: var(--bg-light); border-bottom: 1px solid #f1f5f9; }
        .contact-top { display: flex; align-items: baseline; justify-content: space-between; gap: 8px; }
        .contact-time { font-size: 11px; color: var(--text-muted); flex-shrink: 0; }
        .contact-preview { font-size: 13px; color: var(--text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .contact-card.has-unread .contact-preview { color: var(--text-main); font-weight: 600; }
        .contact-role { text-transform: none; letter-spacing: 0; }
        .contact-card.active { background: var(--fud-green-soft); border-left: 4px solid var(--primary); }
        .avatar.past { background: #94a3b8; }
        .broadcast-btn .count { margin-left: auto; font-size: 11px; font-weight: 700; opacity: .8; }
        .broadcast-btn.active { background: rgba(15, 107, 58, 0.12); border-style: solid; }
        .no-results { display: none; padding: 30px 20px; text-align: center; color: var(--text-muted); font-size: 14px; }
        .bc-tag { display: inline-flex; align-items: center; gap: 5px; font-size: 10px; font-weight: 800; text-transform: uppercase; letter-spacing: .5px; color: var(--primary); margin-bottom: 4px; }
        .msg-text { white-space: pre-wrap; }
        .flash { padding: 12px 16px; border-radius: 8px; margin-bottom: 12px; display: flex; align-items: center; gap: 10px; font-weight: 600; }
        .flash.ok { background: #ecfdf5; color: #065f46; border: 1px solid var(--fud-success); }
        .flash.error { background: #fef2f2; color: #991b1b; border: 1px solid var(--fud-danger); }
        .readonly-note { display: flex; align-items: center; gap: 10px; color: var(--text-muted); font-size: 14px; }
        .older-note { text-align: center; font-size: 12px; color: var(--text-muted); }
        .compose { flex: 1; display: flex; flex-direction: column; gap: 4px; }
        .compose-hint { display: flex; justify-content: space-between; font-size: 11px; color: var(--text-muted); }
        .compose-hint .over { color: var(--fud-danger); font-weight: 700; }
        .msg-input { min-height: 48px; max-height: 160px; height: auto; padding: 12px 16px; box-sizing: border-box; }
        .btn-send:disabled { opacity: .6; cursor: default; transform: none; }
        @media (pointer: coarse) { .hint-enter { display: none; } }
    </style>
</head>
<body style="background: #f1f5f9;">
    <?php include_once __DIR__ . '/includes/header.php'; ?>
    </div> <!-- Close header container -->

    <div class="container" style="max-width: 1400px; padding: 10px;">
        <?php if ($flash): ?>
            <div class="flash <?= $flash[0] === 'ok' ? 'ok' : 'error' ?>" role="status">
                <i class="fas fa-<?= $flash[0] === 'ok' ? 'check-circle' : 'exclamation-circle' ?>"></i> <?= $h($flash[1]) ?>
            </div>
        <?php endif; ?>

        <div class="msg-wrapper <?= $chat_open ? 'chat-open' : '' ?>">
            <!-- Sidebar -->
            <div class="msg-sidebar">
                <div class="sidebar-header">
                    <h3><i class="fas fa-comments"></i> Messages</h3>
                </div>

                <?php if ($broadcast_titles): ?>
                <div class="broadcast-section">
                    <?php foreach ($broadcast_titles as $bt => $title): ?>
                        <a href="app_messages.php?broadcast=<?= $bt ?>" class="broadcast-btn <?= $selected_broadcast === $bt ? 'active' : '' ?>">
                            <i class="fas fa-bullhorn"></i> Broadcast to <?= $h($title) ?>
                            <span class="count"><?= (int)$broadcast_counts[$bt] ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>

                <div class="contact-search">
                    <input type="search" id="contactSearch" placeholder="Search people" aria-label="Search people">
                </div>

                <div class="contacts-list" id="contactsList">
                    <?php if (!$conversations && !$new_staff && !$new_students): ?>
                        <div style="padding: 40px 20px; text-align: center; color: var(--text-muted);">
                            <i class="fas fa-user-slash" style="font-size: 30px; margin-bottom: 10px; opacity: 0.5;"></i>
                            <p>No contacts yet.</p>
                        </div>
                    <?php endif; ?>

                    <?php
                    $card = function ($c, $preview = null) use ($h, $initial, $role_labels, $selected_contact_id, $when, $strip_broadcast, $user_id) {
                        $past = $c['group'] === 'past';
                        $unread = (int)($c['unread'] ?? 0);
                        $label = $role_labels[$c['role']] ?? ucfirst((string)$c['role']);
                        ob_start(); ?>
                        <a href="app_messages.php?contact=<?= (int)$c['id'] ?>" class="contact-card <?= $selected_contact_id === (int)$c['id'] ? 'active' : '' ?> <?= $unread ? 'has-unread' : '' ?>"
                           data-search="<?= $h(mb_strtolower($c['name'] . ' ' . $label)) ?>">
                            <div class="avatar <?= $past ? 'past' : '' ?>"><?= $initial($c['name']) ?></div>
                            <div class="contact-info">
                                <div class="contact-top">
                                    <div class="contact-name"><?= $h($c['name']) ?></div>
                                    <?php if (!empty($c['last'])): ?><span class="contact-time"><?= $h($when($c['last']['sent_at'])) ?></span><?php endif; ?>
                                </div>
                                <?php if (!empty($c['last'])): ?>
                                    <div class="contact-preview"><?= (int)$c['last']['sender_id'] === $user_id ? 'You: ' : '' ?><?= $h(mb_substr(preg_replace('/\s+/u', ' ', $strip_broadcast($c['last']['message_text'])), 0, 80)) ?></div>
                                <?php endif; ?>
                                <div class="contact-role"><?= $h($label) ?><?= $past ? ' · read-only' : '' ?></div>
                            </div>
                            <?php if ($unread > 0): ?><span class="unread-badge" aria-label="<?= $unread ?> unread"><?= $unread ?></span><?php endif; ?>
                        </a>
                        <?php return ob_get_clean();
                    };
                    ?>

                    <?php if ($conversations): ?>
                        <div class="list-heading">Conversations</div>
                        <?php foreach ($conversations as $c) echo $card($c); ?>
                    <?php endif; ?>
                    <?php if ($new_staff): ?>
                        <div class="list-heading"><?= $conversations ? 'Start a conversation' : 'People' ?></div>
                        <?php foreach ($new_staff as $c) echo $card($c); ?>
                    <?php endif; ?>
                    <?php if ($new_students): ?>
                        <div class="list-heading"><?= $role === 'sup' ? 'My students' : 'Students (' . $h($current_session) . ')' ?></div>
                        <?php foreach ($new_students as $c) echo $card($c); ?>
                    <?php endif; ?>
                    <div class="no-results" id="noResults">Nobody matches your search.</div>
                </div>
            </div>

            <!-- Main Chat -->
            <div class="msg-main">
                <?php if ($chat_open): ?>
                    <?php
                        $title = $selected ? $selected['name'] : 'Broadcast to ' . $broadcast_titles[$selected_broadcast];
                        $subtitle = $selected
                            ? ($role_labels[$selected['role']] ?? ucfirst((string)$selected['role']))
                            : 'Sent individually to ' . (int)$broadcast_counts[$selected_broadcast] . ' ' . ((int)$broadcast_counts[$selected_broadcast] === 1 ? 'person' : 'people');
                    ?>
                    <div class="chat-header">
                        <a href="app_messages.php" class="back-btn" aria-label="Back to contacts"><i class="fas fa-arrow-left"></i></a>
                        <div class="avatar" style="width: 40px; height: 40px; font-size: 14px;">
                            <?= $selected_broadcast ? '<i class="fas fa-bullhorn"></i>' : $initial($title) ?>
                        </div>
                        <div style="flex: 1; min-width: 0;">
                            <div style="font-weight: 800; color: var(--text-main);"><?= $h($title) ?></div>
                            <div style="font-size: 12px; color: var(--text-muted);"><?= $h($subtitle) ?></div>
                        </div>
                    </div>

                    <div class="chat-body" id="chatBody">
                        <?php if ($selected_broadcast): ?>
                            <div style="text-align: center; padding: 40px;">
                                <div style="width: 80px; height: 80px; background: rgba(15, 107, 58, 0.1); color: var(--primary); border-radius: 50%; display: flex; align-items: center; justify-content: center; margin: 0 auto 20px; font-size: 30px;">
                                    <i class="fas fa-bullhorn"></i>
                                </div>
                                <h3 style="margin-bottom: 10px;">New Broadcast</h3>
                                <p style="color: var(--text-muted); font-size: 14px; max-width: 340px; margin: 0 auto;">
                                    Your message will be sent to each of the <?= (int)$broadcast_counts[$selected_broadcast] ?> recipient(s) separately, and appears in each one's conversation with you.
                                </p>
                            </div>
                        <?php elseif (empty($messages)): ?>
                            <div style="text-align: center; margin-top: 100px; color: var(--text-muted);">
                                <i class="far fa-paper-plane" style="font-size: 50px; margin-bottom: 15px; opacity: 0.2;"></i>
                                <p>No messages yet. Say hello!</p>
                            </div>
                        <?php else: ?>
                            <?php if ($has_older): ?>
                                <div class="older-note">Showing the latest <?= MSG_HISTORY_LIMIT ?> messages.</div>
                            <?php endif; ?>
                            <?php
                            $last_date = null;
                            foreach ($messages as $m):
                                $msg_date = date('Y-m-d', strtotime($m['sent_at']));
                                if ($msg_date !== $last_date):
                                    $last_date = $msg_date;
                                    if ($msg_date === date('Y-m-d')) $label = "Today";
                                    elseif ($msg_date === date('Y-m-d', strtotime('-1 day'))) $label = "Yesterday";
                                    else $label = date('F j, Y', strtotime($m['sent_at']));
                            ?>
                                <div class="date-separator"><span><?= $label ?></span></div>
                            <?php endif; ?>
                                <div class="msg-bubble <?= ((int)$m['sender_id'] === $user_id) ? 'sent' : 'received' ?>">
                                    <?php if ($is_broadcast_text($m['message_text'])): ?>
                                        <div class="bc-tag"><i class="fas fa-bullhorn"></i> Broadcast</div>
                                    <?php endif; ?>
                                    <div class="msg-text"><?= $h($strip_broadcast($m['message_text'])) ?></div>
                                    <div class="msg-meta">
                                        <?= date('h:i a', strtotime($m['sent_at'])) ?>
                                        <?php if ((int)$m['sender_id'] === $user_id): ?>
                                            <i class="fas fa-check-double" title="<?= $m['is_read'] ? 'Read' : 'Not read yet' ?>" style="<?= $m['is_read'] ? 'color: #34b7f1;' : 'color: #999;' ?>"></i>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>

                    <div class="chat-footer">
                        <?php if ($selected && !$can_reply): ?>
                            <div class="readonly-note"><i class="fas fa-lock"></i> You can read this conversation, but can no longer message this person.</div>
                        <?php else: ?>
                        <form method="POST" class="input-group" id="sendForm"
                              <?php if ($selected_broadcast): ?>data-confirm="Send this broadcast to <?= (int)$broadcast_counts[$selected_broadcast] ?> recipient(s)?"<?php endif; ?>>
                            <?php if ($selected_broadcast): ?>
                                <input type="hidden" name="broadcast_type" value="<?= $h($selected_broadcast) ?>">
                            <?php else: ?>
                                <input type="hidden" name="receiver_id" value="<?= (int)$selected_contact_id ?>">
                            <?php endif; ?>
                            <input type="hidden" name="send_message" value="1">
                            <div class="compose">
                                <textarea name="message_text" class="msg-input" id="msgInput" rows="1" maxlength="<?= MSG_MAX_LEN ?>" placeholder="Write a message..." aria-label="Message" required><?= $h($draft) ?></textarea>
                                <div class="compose-hint"><span class="hint-enter">Enter to send · Shift+Enter for a new line</span><span id="charCount"></span></div>
                            </div>
                            <button type="submit" class="btn-send" id="sendBtn" aria-label="Send">
                                <i class="fas fa-paper-plane"></i>
                            </button>
                        </form>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <div style="flex: 1; display: flex; align-items: center; justify-content: center; flex-direction: column; text-align: center; padding: 20px;">
                        <div style="width: 150px; height: 150px; background: white; border-radius: 50%; display: flex; align-items: center; justify-content: center; margin-bottom: 30px; box-shadow: 0 10px 30px rgba(0,0,0,0.05);">
                            <i class="fas fa-comments" style="font-size: 60px; color: var(--primary); opacity: 0.3;"></i>
                        </div>
                        <h2 style="color: var(--text-main); font-weight: 800; margin-bottom: 10px;">FUD Project Validation Messages</h2>
                        <p style="color: var(--text-muted); max-width: 400px;">Choose a person from the list to read or start a conversation.</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <script>
        (function () {
            var MAX = <?= MSG_MAX_LEN ?>;
            var chatBody = document.getElementById('chatBody');
            if (chatBody) chatBody.scrollTop = chatBody.scrollHeight;

            // Contact search
            var search = document.getElementById('contactSearch');
            if (search) {
                search.addEventListener('input', function () {
                    var q = search.value.trim().toLowerCase(), shown = 0;
                    document.querySelectorAll('#contactsList .contact-card').forEach(function (a) {
                        var ok = !q || a.dataset.search.indexOf(q) !== -1;
                        a.style.display = ok ? '' : 'none';
                        if (ok) shown++;
                    });
                    document.querySelectorAll('#contactsList .list-heading').forEach(function (hd) {
                        var n = hd.nextElementSibling, any = false;
                        while (n && n.classList.contains('contact-card')) { if (n.style.display !== 'none') any = true; n = n.nextElementSibling; }
                        hd.style.display = any ? '' : 'none';
                    });
                    document.getElementById('noResults').style.display = shown ? 'none' : 'block';
                });
            }

            // Composer: grow with text, count characters, Enter sends, no double send
            var form = document.getElementById('sendForm');
            var input = document.getElementById('msgInput');
            if (!form || !input) return;
            var counter = document.getElementById('charCount'), btn = document.getElementById('sendBtn'), sending = false;
            function grow() {
                input.style.height = 'auto';
                input.style.height = Math.min(input.scrollHeight + 2, 160) + 'px';
                var n = input.value.length;
                counter.textContent = n > MAX * 0.8 ? n + ' / ' + MAX : '';
                counter.className = n > MAX ? 'over' : '';
            }
            input.addEventListener('input', grow);
            grow();
            input.focus();
            input.setSelectionRange(input.value.length, input.value.length);

            var coarse = window.matchMedia && window.matchMedia('(pointer: coarse)').matches;
            input.addEventListener('keydown', function (e) {
                if (e.key === 'Enter' && !e.shiftKey && !e.isComposing && !coarse) {
                    e.preventDefault();
                    if (typeof form.requestSubmit === 'function') form.requestSubmit(); else form.dispatchEvent(new Event('submit', { cancelable: true })) && form.submit();
                }
            });
            form.addEventListener('submit', function (e) {
                if (sending || !input.value.trim()) { e.preventDefault(); return; }
                if (form.dataset.confirm && !confirm(form.dataset.confirm)) { e.preventDefault(); return; }
                sending = true;
                btn.disabled = true;
            });
        })();
    </script>
</body>
</html>
