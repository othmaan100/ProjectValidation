<?php
/**
 * Carry Over: move a student of an earlier (closed) session into the active session, e.g. a student
 * repeating the project year. Shared by the DPC and HOD; the wrappers set $co_role first.
 * The student keeps their account, topics, supervisor and history; nothing is deleted.
 */

include_once __DIR__ . '/auth.php';
include_once __DIR__ . '/database.php';
include_once __DIR__ . '/functions.php';
include_once __DIR__ . '/session_lifecycle.php';

if (!isset($co_role) || $_SESSION['role'] !== $co_role) {
    header("Location: " . PROJECT_ROOT);
    exit();
}

$stmt = $conn->prepare("SELECT department FROM users WHERE id = ?");
$stmt->execute([$_SESSION['user_id']]);
$dept_id = $stmt->fetchColumn();
$search = trim($_GET['search'] ?? '');
$self = basename($_SERVER['PHP_SELF']);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['carry_over'])) {
    if (!isset($_POST['csrf_token']) || !verify_csrf_token($_POST['csrf_token'])) {
        $r = ['ok' => false, 'message' => 'Your session expired or the request was invalid. Please try again.'];
    } else {
        $r = sl_carry_over($conn, (int)($_POST['student_id'] ?? 0), $dept_id, (int)$_SESSION['user_id'], trim($_POST['note'] ?? ''));
    }
    $_SESSION[$r['ok'] ? 'success' : 'error'] = $r['message'];
    header('Location: ' . $self . ($search !== '' ? '?search=' . urlencode($search) : ''));
    exit();
}

// Students of this department in other sessions
$sql = "SELECT s.id, s.name, s.reg_no, s.session,
               (SELECT pt.topic FROM project_topics pt WHERE pt.student_id = s.id AND pt.status = 'approved' LIMIT 1) AS approved_topic,
               (SELECT GROUP_CONCAT(u.name SEPARATOR ', ') FROM supervision sp JOIN users u ON u.id = sp.supervisor_id
                 WHERE sp.student_id = s.id AND sp.status = 'active') AS supervisor
        FROM students s
        WHERE s.department = ? AND s.session <> ?";
$params = [$dept_id, $current_session];
if ($search !== '') {
    $sql .= " AND (s.reg_no LIKE ? OR s.name LIKE ?)";
    $params[] = "%$search%";
    $params[] = "%$search%";
}
$stmt = $conn->prepare($sql . " ORDER BY s.session DESC, s.name ASC LIMIT 100");
$stmt->execute($params);
$students = $stmt->fetchAll(PDO::FETCH_ASSOC);

$history = [];
if (sl_table_exists($conn, 'student_session_history')) {
    $stmt = $conn->prepare("SELECT h.*, s.name, s.reg_no, u.name AS moved_by_name FROM student_session_history h
                            JOIN students s ON s.id = h.student_id LEFT JOIN users u ON u.id = h.moved_by
                            WHERE s.department = ? ORDER BY h.id DESC LIMIT 20");
    $stmt->execute([$dept_id]);
    $history = $stmt->fetchAll(PDO::FETCH_ASSOC);
}
$e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Carry Over Students - <?= $co_role === 'hod' ? 'HOD' : 'DPC' ?></title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root { --primary: var(--fud-green); --success: var(--fud-success); --danger: var(--fud-danger); --glass: rgba(255, 255, 255, 0.95); }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: 'Segoe UI', sans-serif; background: linear-gradient(135deg, var(--fud-green) 0%, var(--fud-green-dark) 100%); min-height: 100vh; padding-bottom: 50px; }
        .page-container { max-width: 1200px; margin: 0 auto; padding: 20px; }
        .card { background: var(--glass); padding: 28px; border-radius: 20px; box-shadow: 0 10px 30px rgba(0,0,0,0.2); margin-bottom: 25px; }
        .card h1 { color: var(--primary); font-size: 26px; margin-bottom: 8px; }
        .card h2 { color: #2d3436; font-size: 18px; margin-bottom: 12px; }
        .card p { color: #636e72; line-height: 1.5; }
        .notice { padding: 15px; border-radius: 12px; margin-bottom: 20px; }
        table { width: 100%; border-collapse: collapse; background: white; border-radius: 12px; overflow: hidden; }
        th { background: var(--fud-green-soft); padding: 14px; text-align: left; color: #747d8c; font-size: 12px; text-transform: uppercase; }
        td { padding: 14px; border-bottom: 1px solid #eee; vertical-align: top; font-size: 14px; }
        .search { display: flex; gap: 10px; margin: 18px 0; }
        .search input { flex: 1; padding: 12px; border: 2px solid #eee; border-radius: 10px; }
        .btn { padding: 9px 16px; border: none; border-radius: 8px; font-weight: 600; cursor: pointer; color: white; background: var(--primary); }
        .btn-go { background: var(--success); }
        .muted { color: #9aa0a6; font-size: 12px; }
        .note { width: 100%; padding: 7px; border: 1px solid #ddd; border-radius: 6px; margin-bottom: 6px; font-family: inherit; }
    </style>
</head>
<body>
    <?php include_once __DIR__ . '/header.php'; ?>
    </div>
    <div class="page-container">
        <?php if (isset($_SESSION['success'])): ?>
            <div class="notice" style="background:#e8f5e9;color:#2e7d32;"><i class="fas fa-check-circle"></i> <?= $e($_SESSION['success']); unset($_SESSION['success']); ?></div>
        <?php endif; ?>
        <?php if (isset($_SESSION['error'])): ?>
            <div class="notice" style="background:#fff5f5;color:#c62828;"><i class="fas fa-times-circle"></i> <?= $e($_SESSION['error']); unset($_SESSION['error']); ?></div>
        <?php endif; ?>

        <div class="card">
            <h1><i class="fas fa-people-arrows"></i> Carry Over Students</h1>
            <p>Students of earlier sessions are read-only. If a student is repeating the project, carry them over to the
               <strong><?= $e($current_session) ?></strong> session: they keep their account, password, topics, supervisor and records,
               and can submit and upload again in this session. Their earlier approved topic stays on record.</p>
            <form method="GET" class="search">
                <input type="text" name="search" placeholder="Search by registration number or name..." value="<?= $e($search) ?>">
                <button class="btn" type="submit"><i class="fas fa-search"></i> Search</button>
            </form>
            <table>
                <thead><tr><th>Student</th><th>Session</th><th>Approved topic</th><th>Supervisor</th><th style="width:230px;">Action</th></tr></thead>
                <tbody>
                <?php if (!$students): ?>
                    <tr><td colspan="5" style="text-align:center;color:#636e72;padding:40px;">No students from earlier sessions<?= $search !== '' ? ' match your search' : '' ?>.</td></tr>
                <?php endif; ?>
                <?php foreach ($students as $s): ?>
                    <tr>
                        <td><strong><?= $e($s['name']) ?></strong><br><span class="muted"><?= $e($s['reg_no']) ?></span></td>
                        <td><?= $e($s['session']) ?></td>
                        <td><?= $s['approved_topic'] ? $e($s['approved_topic']) : '<span class="muted">None</span>' ?></td>
                        <td><?= $s['supervisor'] ? $e($s['supervisor']) : '<span class="muted">Not assigned</span>' ?></td>
                        <td>
                            <form method="POST" onsubmit="return confirm(<?= $e(json_encode('Carry ' . $s['reg_no'] . ' over from ' . $s['session'] . ' to ' . $current_session . '?')) ?>)">
                                <?= csrf_field() ?>
                                <input type="hidden" name="student_id" value="<?= (int)$s['id'] ?>">
                                <input class="note" type="text" name="note" maxlength="255" placeholder="Reason (optional), e.g. repeating">
                                <button class="btn btn-go" type="submit" name="carry_over" value="1"><i class="fas fa-arrow-right"></i> Carry over to <?= $e($current_session) ?></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php if (count($students) === 100): ?><p class="muted" style="margin-top:8px;">Showing the first 100. Search to narrow the list.</p><?php endif; ?>
        </div>

        <?php if ($history): ?>
        <div class="card">
            <h2><i class="fas fa-clock-rotate-left"></i> Recent carry-overs</h2>
            <table>
                <thead><tr><th>Student</th><th>From</th><th>To</th><th>By</th><th>Reason</th><th>Date</th></tr></thead>
                <tbody>
                <?php foreach ($history as $h): ?>
                    <tr>
                        <td><?= $e($h['name']) ?><br><span class="muted"><?= $e($h['reg_no']) ?></span></td>
                        <td><?= $e($h['from_session']) ?></td>
                        <td><?= $e($h['to_session']) ?></td>
                        <td><?= $e($h['moved_by_name']) ?></td>
                        <td><?= $e($h['note']) ?></td>
                        <td><?= $e(date('M j, Y', strtotime($h['created_at']))) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
    <?php include_once __DIR__ . '/footer.php'; ?>
</body>
</html>
