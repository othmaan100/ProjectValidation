<?php
/**
 * Student department repair.
 *
 * Before the fix of Dec 2026, the FPC's CSV topic import put every new student in
 * department 1 (Computer Science), whatever the FPC's faculty. Those students are
 * registered in one faculty but sit in a department of another. This page lists them
 * so the Super Admin can move each one to the right department. A search also finds
 * any student by Reg No or name, for students misplaced inside their own faculty
 * (which cannot be detected automatically).
 *
 * Moving a student updates students.department/faculty_id and the matching users row.
 * Supervisor and panel assignments are kept; the page warns when they belong to the
 * old department so they can be reassigned.
 */
require_once __DIR__ . '/../includes/session.php'; pv_session_start();
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/database.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header("Location: " . PROJECT_ROOT);
    exit();
}

$h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };

// Departments with their faculty, for the dropdowns and for checking a move
$departments = $conn->query("SELECT d.id, d.department_name, d.faculty_id, COALESCE(f.faculty, '') AS faculty
                             FROM departments d LEFT JOIN faculty f ON f.id = d.faculty_id
                             ORDER BY f.faculty, d.department_name")->fetchAll(PDO::FETCH_ASSOC);
$deptById = [];
foreach ($departments as $d) {
    $deptById[(int)$d['id']] = $d;
}

// Move the selected students
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'move') {
    $ids = array_map('intval', (array)($_POST['move'] ?? []));
    $targets = (array)($_POST['dept'] ?? []);
    $moved = 0;
    $skipped = [];
    $keepNotes = 0;
    if (!$ids) {
        $_SESSION['sd_flash'] = ['error', 'Tick at least one student to move.'];
    } else {
        try {
            $conn->beginTransaction();
            $get = $conn->prepare("SELECT id, reg_no, department FROM students WHERE id = ? FOR UPDATE");
            $updS = $conn->prepare("UPDATE students SET department = ?, faculty_id = ? WHERE id = ?");
            $updU = $conn->prepare("UPDATE users SET department = ?, faculty_id = ? WHERE id = ? AND role = 'stu'");
            $tied = $conn->prepare("SELECT
                    (SELECT COUNT(*) FROM supervision sp JOIN supervisors su ON su.id = sp.supervisor_id
                      WHERE sp.student_id = ? AND sp.status = 'active' AND su.department <> ?) +
                    (SELECT COUNT(*) FROM student_panel_assignments spa JOIN defense_panels dp ON dp.id = spa.panel_id
                      WHERE spa.student_id = ? AND dp.department_id <> ?)");
            foreach (array_unique($ids) as $sid) {
                $deptId = (int)($targets[$sid] ?? 0);
                $get->execute([$sid]);
                $st = $get->fetch(PDO::FETCH_ASSOC);
                if (!$st) {
                    continue;
                }
                if (!isset($deptById[$deptId])) {
                    $skipped[] = $st['reg_no'] . ' (no valid department chosen)';
                    continue;
                }
                if ((int)$st['department'] === $deptId) {
                    $skipped[] = $st['reg_no'] . ' (already in that department)';
                    continue;
                }
                $fac = (int)$deptById[$deptId]['faculty_id'];
                $updS->execute([$deptId, $fac, $sid]);
                $updU->execute([$deptId, $fac, $sid]);
                $tied->execute([$sid, $deptId, $sid, $deptId]);
                if ((int)$tied->fetchColumn() > 0) {
                    $keepNotes++;
                }
                $moved++;
            }
            $conn->commit();
            $msg = $moved . ' student' . ($moved === 1 ? '' : 's') . ' moved.';
            if ($keepNotes) {
                $msg .= ' ' . $keepNotes . ' of them still ' . ($keepNotes === 1 ? 'has' : 'have')
                      . ' a supervisor or panel from another department: reassign on the department\'s Assign Supervisors or Manage Panels page if needed.';
            }
            if ($skipped) {
                $msg .= ' Not moved: ' . implode(', ', array_slice($skipped, 0, 15)) . (count($skipped) > 15 ? ' and ' . (count($skipped) - 15) . ' more' : '') . '.';
            }
            $_SESSION['sd_flash'] = [$moved ? 'success' : 'error', $msg];
        } catch (Exception $e) {
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }
            $_SESSION['sd_flash'] = ['error', 'Nothing was moved: ' . safe_error($e)];
        }
    }
    $back = 'sa_student_departments.php';
    $q = array_filter(['scope' => $_POST['scope'] ?? '', 'q' => $_POST['q'] ?? '']);
    header('Location: ' . $back . ($q ? '?' . http_build_query($q) : ''));
    exit();
}

$flash = $_SESSION['sd_flash'] ?? null;
unset($_SESSION['sd_flash']);

$scope = ($_GET['scope'] ?? '') === 'all' ? 'all' : 'current';
$q = trim((string)($_GET['q'] ?? ''));

$rowSql = "SELECT s.id, s.reg_no, s.name, s.session, s.department, s.faculty_id,
                  d.department_name, d.faculty_id AS dept_faculty, fs.faculty AS student_faculty, fd.faculty AS dept_faculty_name,
                  (SELECT su.name FROM supervision sp JOIN supervisors su ON su.id = sp.supervisor_id
                    WHERE sp.student_id = s.id AND sp.status = 'active' LIMIT 1) AS supervisor,
                  (SELECT COUNT(*) FROM student_panel_assignments spa WHERE spa.student_id = s.id) AS panels
           FROM students s
           LEFT JOIN departments d ON d.id = s.department
           LEFT JOIN faculty fs ON fs.id = s.faculty_id
           LEFT JOIN faculty fd ON fd.id = d.faculty_id";

// Students registered in one faculty but placed in a department of another
$where = "s.faculty_id > 0 AND (d.id IS NULL OR d.faculty_id <> s.faculty_id)";
$params = [];
if ($scope === 'current') {
    $where .= " AND s.session = ?";
    $params[] = $current_session;
}
$stmt = $conn->prepare("$rowSql WHERE $where ORDER BY s.session DESC, s.reg_no LIMIT 500");
$stmt->execute($params);
$misplaced = $stmt->fetchAll(PDO::FETCH_ASSOC);
$cnt = $conn->prepare("SELECT COUNT(*) FROM students s LEFT JOIN departments d ON d.id = s.department WHERE $where");
$cnt->execute($params);
$misplacedTotal = (int)$cnt->fetchColumn();

// Search any student
$found = [];
if (mb_strlen($q) >= 3) {
    $stmt = $conn->prepare("$rowSql WHERE s.reg_no LIKE ? OR s.name LIKE ? ORDER BY s.session DESC, s.reg_no LIMIT 50");
    $like = '%' . $q . '%';
    $stmt->execute([$like, $like]);
    $found = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** Department dropdown: the student's own faculty first (or only, when $onlyFaculty). */
$deptSelect = function ($sid, $facultyId, $onlyFaculty) use ($departments, $h) {
    $out = '<select name="dept[' . (int)$sid . ']" class="sd-select" aria-label="New department"><option value="">Choose department</option>';
    $groups = [];
    foreach ($departments as $d) {
        if ($onlyFaculty && (int)$d['faculty_id'] !== (int)$facultyId) {
            continue;
        }
        $groups[$d['faculty'] !== '' ? $d['faculty'] : 'No faculty'][] = $d;
    }
    foreach ($groups as $fac => $list) {
        $out .= '<optgroup label="' . $h($fac) . '">';
        foreach ($list as $d) {
            $out .= '<option value="' . (int)$d['id'] . '">' . $h($d['department_name']) . '</option>';
        }
        $out .= '</optgroup>';
    }
    return $out . '</select>';
};

$renderRows = function (array $rows, $onlyFaculty) use ($h, $deptSelect) {
    $out = '';
    foreach ($rows as $r) {
        $warn = [];
        if ($r['supervisor']) {
            $warn[] = 'Supervisor: ' . $r['supervisor'];
        }
        if ((int)$r['panels'] > 0) {
            $warn[] = (int)$r['panels'] . ' panel assignment' . ((int)$r['panels'] === 1 ? '' : 's');
        }
        $out .= '<tr>'
            . '<td><input type="checkbox" name="move[]" value="' . (int)$r['id'] . '" aria-label="Move ' . $h($r['reg_no']) . '"></td>'
            . '<td><strong>' . $h($r['reg_no']) . '</strong><br><span class="sd-muted">' . $h($r['name']) . '</span></td>'
            . '<td>' . $h($r['session']) . '</td>'
            . '<td>' . ($r['department_name'] !== null ? $h($r['department_name']) . '<br><span class="sd-muted">' . $h($r['dept_faculty_name'] ?: 'no faculty') . '</span>' : '<span class="sd-bad">Missing department</span>') . '</td>'
            . '<td>' . $h($r['student_faculty'] ?: '—') . '</td>'
            . '<td class="sd-muted">' . ($warn ? $h(implode(' · ', $warn)) : '—') . '</td>'
            . '<td>' . $deptSelect($r['id'], $r['faculty_id'], $onlyFaculty && (int)$r['faculty_id'] > 0) . '</td>'
            . '</tr>';
    }
    return $out;
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Student Departments | Super Admin</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        .sd-page { max-width: 1200px; margin: 0 auto; padding: 24px 20px 40px; }
        .sd-title h1 { font-size: 26px; color: var(--fud-green-darker); margin: 0 0 6px; display: flex; align-items: center; gap: 12px; }
        .sd-title p { color: var(--text-muted); margin: 0 0 22px; line-height: 1.55; }
        .sd-card { background: #fff; border: 1px solid var(--border-color); border-radius: 16px; padding: 24px; margin-bottom: 22px; box-shadow: 0 4px 14px rgba(0,0,0,0.04); }
        .sd-card h2 { font-size: 19px; margin: 0 0 8px; color: var(--fud-green-darker); display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
        .sd-card > p { color: var(--text-muted); margin: 0 0 16px; line-height: 1.55; }
        .sd-page form { background: none; padding: 0; margin: 0; box-shadow: none; border: none; max-width: none; width: auto; }
        .sd-count { font-size: 13px; font-weight: 700; padding: 3px 10px; border-radius: 20px; background: var(--fud-gold-soft); color: var(--fud-gold-dark); }
        .sd-count.zero { background: #dcfce7; color: var(--fud-success); }
        .sd-tools { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; margin-bottom: 14px; }
        .sd-tools a, .sd-btn { display: inline-flex; align-items: center; gap: 8px; padding: 9px 15px; border-radius: 10px; font-weight: 600; font-size: 14px; text-decoration: none; border: none; cursor: pointer; font-family: inherit; }
        .sd-tools a { background: var(--fud-green-soft); color: var(--fud-green-dark); }
        .sd-tools a.on { background: var(--fud-green); color: #fff; }
        .sd-btn { background: var(--fud-green); color: #fff; padding: 11px 18px; font-size: 15px; }
        .sd-btn:hover { background: var(--fud-green-dark); }
        .sd-search { display: flex; gap: 10px; flex-wrap: wrap; margin-bottom: 14px; }
        .sd-search input { flex: 1; min-width: 220px; padding: 11px 13px; border: 1.5px solid var(--border-color); border-radius: 10px; font-size: 15px; font-family: inherit; box-sizing: border-box; }
        .sd-wrap { overflow-x: auto; }
        .sd-table { width: 100%; border-collapse: collapse; font-size: 14px; min-width: 860px; }
        .sd-table th, .sd-table td { padding: 10px; border-bottom: 1px solid var(--border-color); text-align: left; vertical-align: top; }
        .sd-table th { font-size: 12.5px; text-transform: uppercase; color: var(--text-muted); }
        .sd-table input[type=checkbox] { width: 18px; height: 18px; accent-color: var(--fud-green); }
        .sd-select { padding: 8px 10px; border: 1.5px solid var(--border-color); border-radius: 8px; font-family: inherit; font-size: 14px; max-width: 240px; }
        .sd-muted { color: var(--text-muted); font-size: 13px; }
        .sd-bad { color: var(--fud-danger); font-weight: 600; }
        .sd-alert { padding: 12px 16px; border-radius: 12px; margin-bottom: 18px; line-height: 1.5; }
        .sd-alert.success { background: #f0fdf4; color: var(--fud-success); border-left: 4px solid var(--fud-success); }
        .sd-alert.error { background: #fef2f2; color: var(--fud-danger); border-left: 4px solid var(--fud-danger); }
        .sd-actions { margin-top: 16px; display: flex; gap: 12px; align-items: center; flex-wrap: wrap; }
        .sd-empty { padding: 18px; text-align: center; color: var(--text-muted); background: #f8faf9; border-radius: 12px; }
    </style>
</head>
<body>
<?php include_once __DIR__ . '/../includes/header.php'; ?>

<div class="sd-page">
    <div class="sd-title">
        <h1><i class="fas fa-people-arrows"></i> Student Departments</h1>
        <p>Move students who were put in the wrong department. Each student's faculty follows the department you choose.
           Their topics, supervisor and panel assignments are kept.</p>
    </div>

    <?php if ($flash): ?>
        <div class="sd-alert <?= $h($flash[0]) ?>"><?= $h($flash[1]) ?></div>
    <?php endif; ?>

    <div class="sd-card">
        <h2><i class="fas fa-triangle-exclamation"></i> In a department of another faculty
            <span class="sd-count <?= $misplacedTotal ? '' : 'zero' ?>"><?= $misplacedTotal ?></span></h2>
        <p>These students are registered in one faculty but placed in a department of another. Most came from the
           faculty coordinator's CSV topic import, which used to put every new student in Computer Science.
           Choose each student's correct department, tick them and move them.</p>
        <div class="sd-tools">
            <a href="?scope=current" class="<?= $scope === 'current' ? 'on' : '' ?>">Current session (<?= $h($current_session) ?>)</a>
            <a href="?scope=all" class="<?= $scope === 'all' ? 'on' : '' ?>">All sessions</a>
        </div>
        <?php if ($misplaced): ?>
            <form method="post">
                <input type="hidden" name="action" value="move">
                <input type="hidden" name="scope" value="<?= $h($scope === 'all' ? 'all' : '') ?>">
                <div class="sd-wrap"><table class="sd-table">
                    <thead><tr><th><input type="checkbox" onclick="document.querySelectorAll('#sd-mis input[name=\'move[]\']').forEach(c => c.checked = this.checked)" aria-label="Tick all"></th>
                        <th>Student</th><th>Session</th><th>Current department</th><th>Registered faculty</th><th>Assigned</th><th>Move to</th></tr></thead>
                    <tbody id="sd-mis"><?= $renderRows($misplaced, true) ?></tbody>
                </table></div>
                <div class="sd-actions">
                    <button type="submit" class="sd-btn"><i class="fas fa-people-arrows"></i> Move ticked students</button>
                    <?php if ($misplacedTotal > count($misplaced)): ?>
                        <span class="sd-muted">Showing the first <?= count($misplaced) ?> of <?= $misplacedTotal ?>. Move these, then reload for the rest.</span>
                    <?php endif; ?>
                </div>
            </form>
        <?php else: ?>
            <div class="sd-empty"><i class="fas fa-check-circle" style="color: var(--fud-success);"></i>
                No students <?= $scope === 'current' ? 'of this session ' : '' ?>are in a department of another faculty.</div>
        <?php endif; ?>
    </div>

    <div class="sd-card">
        <h2><i class="fas fa-magnifying-glass"></i> Find a student</h2>
        <p>A student put in the wrong department of their own faculty can't be found automatically. Search by Reg No
           or name (at least 3 characters) and move them here.</p>
        <form method="get" class="sd-search">
            <input type="search" name="q" value="<?= $h($q) ?>" placeholder="e.g. FCP/CIT/22/1001 or a name" minlength="3" required>
            <button type="submit" class="sd-btn"><i class="fas fa-search"></i> Search</button>
        </form>
        <?php if ($q !== '' && mb_strlen($q) < 3): ?>
            <div class="sd-empty">Type at least 3 characters.</div>
        <?php elseif ($q !== ''): ?>
            <?php if ($found): ?>
                <form method="post">
                    <input type="hidden" name="action" value="move">
                    <input type="hidden" name="q" value="<?= $h($q) ?>">
                    <div class="sd-wrap"><table class="sd-table">
                        <thead><tr><th></th><th>Student</th><th>Session</th><th>Current department</th><th>Registered faculty</th><th>Assigned</th><th>Move to</th></tr></thead>
                        <tbody><?= $renderRows($found, false) ?></tbody>
                    </table></div>
                    <div class="sd-actions">
                        <button type="submit" class="sd-btn"><i class="fas fa-people-arrows"></i> Move ticked students</button>
                        <?php if (count($found) === 50): ?><span class="sd-muted">Showing the first 50 matches. Search more precisely to narrow them down.</span><?php endif; ?>
                    </div>
                </form>
            <?php else: ?>
                <div class="sd-empty">No student matches "<?= $h($q) ?>".</div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<?php include_once __DIR__ . '/../includes/footer.php'; ?>
</body>
</html>
