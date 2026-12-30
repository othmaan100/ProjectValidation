<?php
/**
 * Permission-checked download of student project reports (PDF) and source code (ZIP).
 * These folders are blocked from direct web access (assets/uploads/<folder>/.htaccess),
 * so every link goes through here: file.php?f=assets/uploads/student_reports/report_12_....pdf
 *
 * Who may open a student's files:
 *   student      - their own
 *   supervisor   - students they supervise, or students in their department
 *   DPC / HOD    - students in their department
 *   FPC          - students in their faculty
 *   admin        - everyone
 *   ext examiner - students on a panel they sit on
 *   library / library guest - reports (not source code) of approved topics, as in the catalogue
 */
require_once __DIR__ . '/includes/session.php'; pv_session_start();
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/database.php';

function pv_deny($code = 403)
{
    while (ob_get_level()) {
        ob_end_clean();
    }
    http_response_code($code);
    header('Content-Type: text/plain; charset=UTF-8');
    echo $code === 404 ? 'File not found.' : 'You do not have permission to open this file.';
    exit();
}

$rel = (string)($_GET['f'] ?? '');
if (!preg_match('#^assets/uploads/(student_reports|student_source_code)/[A-Za-z0-9._-]+\.(pdf|zip)$#', $rel, $m)) {
    pv_deny(404);
}
$is_code = ($m[1] === 'student_source_code');

$base = realpath(__DIR__ . '/assets/uploads/' . $m[1]);
$full = realpath(__DIR__ . '/' . $rel);
if ($base === false || $full === false || strpos($full, $base . DIRECTORY_SEPARATOR) !== 0 || !is_file($full)) {
    pv_deny(404);
}

// Which student does this file belong to? (Files no longer referenced, e.g. replaced uploads, are not served.)
$col = $is_code ? 'source_code_path' : 'pdf_path';
$stmt = $conn->prepare("
    SELECT pt.student_id, pt.status, pt.report_status, s.department, s.faculty_id
    FROM project_topics pt
    JOIN students s ON s.id = pt.student_id
    WHERE pt.$col = ?
    LIMIT 1
");
$stmt->execute([$rel]);
$owner = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$owner) {
    pv_deny(404);
}

$role = $_SESSION['role'];
$uid = (int)$_SESSION['user_id'];
$my_dept = (string)($_SESSION['department'] ?? '');
$same_dept = $my_dept !== '' && $my_dept === (string)$owner['department'];

switch ($role) {
    case 'stu':
        $allowed = $uid === (int)$owner['student_id'];
        break;
    case 'sup':
        $q = $conn->prepare("SELECT 1 FROM supervision WHERE supervisor_id = ? AND student_id = ? LIMIT 1");
        $q->execute([$uid, $owner['student_id']]);
        $allowed = $same_dept || (bool)$q->fetchColumn();
        break;
    case 'dpc':
    case 'hod':
        $allowed = $same_dept;
        break;
    case 'fpc':
        $allowed = (string)($_SESSION['faculty_id'] ?? '') !== '' && (string)$_SESSION['faculty_id'] === (string)$owner['faculty_id'];
        break;
    case 'admin':
        $allowed = true;
        break;
    case 'ext':
        $q = $conn->prepare("
            SELECT 1 FROM student_panel_assignments spa
            JOIN panel_members pm ON pm.panel_id = spa.panel_id
            WHERE spa.student_id = ? AND pm.supervisor_id = ? LIMIT 1
        ");
        $q->execute([$owner['student_id'], $uid]);
        $allowed = (bool)$q->fetchColumn();
        break;
    case 'lib':
    case 'guest':
        // The library and guests only see final reports the supervisor has approved
        $allowed = !$is_code && $owner['status'] === 'approved' && $owner['report_status'] === 'approved';
        break;
    default:
        $allowed = false;
}
if (!$allowed) {
    pv_deny(403);
}

while (ob_get_level()) {
    ob_end_clean();
}
$name = basename($full);
header('Content-Type: ' . ($is_code ? 'application/zip' : 'application/pdf'));
header('Content-Disposition: ' . ($is_code ? 'attachment' : 'inline') . '; filename="' . $name . '"');
header('Content-Length: ' . filesize($full));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
readfile($full);
exit();
