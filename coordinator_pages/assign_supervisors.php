<?php
require_once __DIR__ . '/_role.php'; // Shared by the DPC and HOD pages: see _role.php.
include_once __DIR__ . '/../includes/auth.php';
include_once __DIR__ . '/../includes/database.php';

// Authentication check
if (!isset($_SESSION['role']) || $_SESSION['role'] !== PV_COORD_ROLE) {
    header("Location: " . PROJECT_ROOT);
    exit();
}

$hod_id = $_SESSION['user_id'];

// Fetch the HOD's department info
$stmt = $conn->prepare("SELECT u.department as dept_id, d.department_name FROM users u JOIN departments d ON u.department = d.id WHERE u.id = ?");
$stmt->execute([$hod_id]);
$hod_info = $stmt->fetch(PDO::FETCH_ASSOC);
$dept_id = $hod_info['dept_id'];
$dept_name = $hod_info['department_name'];

// Supervisor slots count only students of the active session (see sl_sync_supervisor_loads)
require_once __DIR__ . '/../includes/session_lifecycle.php';
sl_sync_supervisor_loads($conn, $dept_id);

// Optional area-of-interest matching, switched on per department on the Research Areas page
require_once __DIR__ . '/../includes/research_areas.php';
$ra_ready = ra_ready($conn);
$ra_on = ra_enabled($conn, $dept_id);
$ra_areas = $ra_ready ? ra_areas($conn, $dept_id) : [];
$ra_sup_areas = $ra_ready ? ra_department_supervisor_areas($conn, $dept_id) : [];

// Function to get distinct unassigned students with all their proposed topics
function getUnassignedStudents($conn, $dept_id, $session) {
    $areaCol = ra_ready($conn) ? 's.research_area_id' : 'NULL';
    $stmt = $conn->prepare("
        SELECT s.id, s.reg_no, s.name, s.department, $areaCol AS research_area_id,
               GROUP_CONCAT(p.topic SEPARATOR '||') AS topics,
               d.department_name
        FROM students s
        JOIN departments d ON d.id = s.department
        LEFT JOIN project_topics p ON p.student_id = s.id
        WHERE s.id NOT IN (SELECT student_id FROM supervision)
        AND s.department = ? AND s.session = ?
        GROUP BY s.id
        ORDER BY s.name
    ");
    $stmt->execute([$dept_id, $session]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// Handle automatic allocation
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['auto_allocate'])) {
    // "area": prefer a supervisor who shares the student's area; "load": least-loaded supervisor only
    $byArea = $ra_on && ($_POST['alloc_mode'] ?? 'area') === 'area';
    try {
        $conn->beginTransaction();

        $unassignedStudents = getUnassignedStudents($conn, $dept_id, $current_session);
        if ($byArea) {
            // Students with an area go first, so matching slots are not used up by students without one
            usort($unassignedStudents, fn($a, $b) => (int)empty($a['research_area_id']) <=> (int)empty($b['research_area_id']));
        }

        $stmt = $conn->prepare("SELECT id, name, current_load, max_students FROM supervisors WHERE department = ? AND current_load < max_students");
        $stmt->execute([$dept_id]);
        $supervisors = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $allocationsMade = 0;
        $matched = 0; $fallback = 0; $noArea = 0;
        $errors = [];
        $currentDate = date('Y-m-d H:i:s');
        $checkStmt = $conn->prepare("SELECT allocation_id FROM supervision WHERE student_id = ?");
        $insStmt = $conn->prepare("INSERT INTO supervision (supervisor_id, student_id, allocation_date, status) VALUES (?, ?, ?, 'active')");
        $loadStmt = $conn->prepare("UPDATE supervisors SET current_load = current_load + 1 WHERE id = ?");

        foreach ($unassignedStudents as $student) {
            $checkStmt->execute([$student['id']]);
            if ($checkStmt->fetchColumn()) continue;

            $areaId = $byArea ? (int)$student['research_area_id'] : 0;
            [$idx, $isMatch] = ra_pick_supervisor($supervisors, $areaId, $ra_sup_areas);
            if ($idx === null) {
                $errors[] = "No available supervisors for {$student['name']} ({$student['reg_no']})";
                continue;
            }
            $supervisor = $supervisors[$idx];
            try {
                $insStmt->execute([$supervisor['id'], $student['id'], $currentDate]);
            } catch (PDOException $e) {
                if ($e->getCode() != '23000') throw $e;
                continue; // allocated meanwhile
            }
            pv_notify_supervision($conn, $student['id'], $supervisor['id']);
            $loadStmt->execute([$supervisor['id']]);
            $supervisors[$idx]['current_load']++;

            $allocationsMade++;
            if ($byArea) {
                if (!$areaId) $noArea++;
                elseif ($isMatch) $matched++;
                else $fallback++;
            }
        }

        $conn->commit();
        if ($allocationsMade > 0) {
            $msg = "Allocated $allocationsMade students automatically";
            $msg .= $byArea
                ? ": $matched matched by area of interest, $fallback by load (no supervisor in their area had a free slot), $noArea by load (no area chosen)."
                : " by supervisor load.";
            $_SESSION['success'] = $msg;
        }
        if (!empty($errors)) $_SESSION['error'] = "Some issues:<br>" . implode("<br>", array_map('htmlspecialchars', array_unique($errors)));
    } catch (Exception $e) { $conn->rollBack(); $_SESSION['error'] = "Allocation failed: " . safe_error($e); }
    header("Location: " . PV_COORD_PREFIX . "assign_supervisors.php");
    exit();
}

// Set or correct a student's research area (Unassigned Students tab)
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['set_student_area']) && $ra_ready) {
    try {
        ra_set_student_area($conn, (int)$_POST['student_id'], $dept_id, $_POST['area_id'] ?? null);
        $_SESSION['success'] = "Student's research area saved.";
    } catch (Exception $e) { $_SESSION['error'] = htmlspecialchars($e->getMessage()); }
    header("Location: " . PV_COORD_PREFIX . "assign_supervisors.php?tab=unassigned");
    exit();
}

// Handle manual allocation
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['manual_allocate'])) {
    $studentId = $_POST['student_id'];
    $supervisorId = $_POST['supervisor_id'];
    $currentDate = date('Y-m-d H:i:s');
    
    try {
        $conn->beginTransaction();
        
        $stmt = $conn->prepare("SELECT id, current_load, max_students FROM supervisors WHERE id = ? AND department = ?");
        $stmt->execute([$supervisorId, $dept_id]);
        $supervisor = $stmt->fetch();
        if (!$supervisor) throw new Exception("Supervisor not found.");
        if ($supervisor['current_load'] >= $supervisor['max_students']) throw new Exception("Supervisor at capacity!");
        // Lock the student row so a double click cannot allocate the same student twice
        $stmt = $conn->prepare("SELECT id FROM students WHERE id = ? AND department = ? FOR UPDATE");
        $stmt->execute([$studentId, $dept_id]);
        if (!$stmt->fetchColumn()) throw new Exception("Student not found in your department.");
        $stmt = $conn->prepare("SELECT COUNT(*) FROM supervision WHERE student_id = ? AND status = 'active'");
        $stmt->execute([$studentId]);
        if ($stmt->fetchColumn()) throw new Exception("This student already has a supervisor. Use Reassign to change it.");

        $stmt = $conn->prepare("INSERT INTO supervision (supervisor_id, student_id, allocation_date, status) VALUES (?, ?, ?, 'active')");
        $stmt->execute([$supervisorId, $studentId, $currentDate]);
        pv_notify_supervision($conn, $studentId, $supervisorId);
        
        $stmt = $conn->prepare("UPDATE supervisors SET current_load = current_load + 1 WHERE id = ?");
        $stmt->execute([$supervisorId]);
        
        $conn->commit();
        $_SESSION['success'] = "Allocation successful!";
    } catch (Exception $e) { $conn->rollBack(); $_SESSION['error'] = safe_error($e); }
    header("Location: " . PV_COORD_PREFIX . "assign_supervisors.php");
    exit();
}

// Handle reassigning supervisor
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['reassign'])) {
    $allocationId = $_POST['allocation_id'];
    $newSupervisorId = $_POST['new_supervisor_id'];
    
    try {
        $conn->beginTransaction();
        
        // Get old supervisor
        $stmt = $conn->prepare("SELECT sp.supervisor_id FROM supervision sp JOIN students s ON s.id = sp.student_id WHERE sp.allocation_id = ? AND s.department = ?");
        $stmt->execute([$allocationId, $dept_id]);
        $oldSupId = $stmt->fetchColumn();
        if (!$oldSupId) throw new Exception("Allocation not found in your department.");
        
        if ($oldSupId == $newSupervisorId) throw new Exception("Already assigned to this supervisor.");

        // Check new supervisor capacity
        $stmt = $conn->prepare("SELECT current_load, max_students FROM supervisors WHERE id = ? AND department = ?");
        $stmt->execute([$newSupervisorId, $dept_id]);
        $newSup = $stmt->fetch();
        if (!$newSup) throw new Exception("Supervisor not found in your department.");
        if ($newSup['current_load'] >= $newSup['max_students']) throw new Exception("New supervisor at capacity!");

        // Update allocation
        $stmt = $conn->prepare("UPDATE supervision SET supervisor_id = ? WHERE allocation_id = ?");
        $stmt->execute([$newSupervisorId, $allocationId]);
        $stmt = $conn->prepare("SELECT student_id FROM supervision WHERE allocation_id = ?");
        $stmt->execute([$allocationId]);
        pv_notify_supervision($conn, $stmt->fetchColumn(), $newSupervisorId, true);
        
        // Update loads
        $stmt = $conn->prepare("UPDATE supervisors SET current_load = current_load - 1 WHERE id = ?");
        $stmt->execute([$oldSupId]);
        $stmt = $conn->prepare("UPDATE supervisors SET current_load = current_load + 1 WHERE id = ?");
        $stmt->execute([$newSupervisorId]);
        
        $conn->commit();
        $_SESSION['success'] = "Reassigned successfully!";
    } catch (Exception $e) { $conn->rollBack(); $_SESSION['error'] = safe_error($e); }
    header("Location: " . PV_COORD_PREFIX . "assign_supervisors.php");
    exit();
}

// Handle deleting allocation
if (isset($_POST['delete_allocation'])) {
    $id = (int)$_POST['delete_allocation'];
    try {
        $conn->beginTransaction();
        
        // Get supervisor id to decrement load
        // Only allocations for students in this department
        $stmt = $conn->prepare("SELECT sp.supervisor_id FROM supervision sp JOIN students s ON sp.student_id = s.id WHERE sp.allocation_id = ? AND s.department = ?");
        $stmt->execute([$id, $dept_id]);
        $supId = $stmt->fetchColumn();
        
        if ($supId) {
            $stmt = $conn->prepare("DELETE FROM supervision WHERE allocation_id = ?");
            $stmt->execute([$id]);
            
            $stmt = $conn->prepare("UPDATE supervisors SET current_load = GREATEST(0, current_load - 1) WHERE id = ?");
            $stmt->execute([$supId]);
        }
        
        $conn->commit();
        $_SESSION['success'] = "Allocation removed!";
    } catch (Exception $e) { $conn->rollBack(); $_SESSION['error'] = "Failed to remove mapping."; }
    header("Location: " . PV_COORD_PREFIX . "assign_supervisors.php");
    exit();
}

// Get system statistics for department
$statsStmt = $conn->prepare("
    SELECT
        (SELECT COUNT(DISTINCT s.id) FROM students s
         WHERE s.department = :dept AND s.session = :session AND s.id NOT IN (SELECT student_id FROM supervision)) AS unassigned_count,
        (SELECT COUNT(*) FROM students WHERE department = :dept AND session = :session) AS total_students,
        (SELECT COUNT(*) FROM supervisors WHERE department = :dept AND current_load < max_students) AS available_sup,
        (SELECT COUNT(*) FROM supervisors WHERE department = :dept) AS total_sup,
        (SELECT COUNT(DISTINCT sp.student_id) FROM supervision sp
         JOIN students s ON sp.student_id = s.id WHERE s.department = :dept AND s.session = :session) AS allocated_count
");
$statsStmt->execute([':dept' => $dept_id, ':session' => $current_session]);
$stats = $statsStmt->fetch(PDO::FETCH_ASSOC);

// Get data for display
$allocStmt = $conn->prepare("
    SELECT sp.allocation_id, sp.student_id, sp.supervisor_id,
           s.name AS student_name, s.reg_no, s.department AS student_dept,
           " . ($ra_ready ? 's.research_area_id' : 'NULL') . " AS research_area_id,
           su.name AS supervisor_name, su.department AS supervisor_dept,
           GROUP_CONCAT(p.topic SEPARATOR '||') AS topics,
           sp.allocation_date, sp.status AS allocation_status
    FROM supervision sp
    JOIN students s ON sp.student_id = s.id
    JOIN supervisors su ON sp.supervisor_id = su.id
    LEFT JOIN project_topics p ON s.id = p.student_id
    WHERE s.department = :dept AND s.session = :session
    GROUP BY sp.allocation_id
    ORDER BY su.name, s.name
");
$allocStmt->execute([':dept' => $dept_id, ':session' => $current_session]);
$allocations = $allocStmt->fetchAll(PDO::FETCH_ASSOC);

$unassignedStudents = getUnassignedStudents($conn, $dept_id, $current_session);

$supStmt = $conn->prepare("SELECT * FROM supervisors WHERE department = ? AND current_load < max_students ORDER BY name");
$supStmt->execute([$dept_id]);
$availableSupervisors = $supStmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Assign Supervisors - <?= htmlspecialchars($dept_name) ?></title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <!-- Select2 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />
    <style>
        :root { --primary: var(--fud-green); --secondary: var(--fud-green-dark); --success: var(--fud-success); --danger: var(--fud-danger); --warning: #feca57; --glass: rgba(255, 255, 255, 0.95); }
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Segoe UI', sans-serif; background: linear-gradient(135deg, var(--fud-green) 0%, var(--fud-green-dark) 100%); min-height: 100vh; padding-bottom: 50px; }
        .page-container { max-width: 1400px; margin: 0 auto; padding: 10px 20px 20px 20px; }
        .container { padding: 0 !important; }
        .header-card { background: var(--glass); padding: 30px; border-radius: 20px; box-shadow: 0 10px 30px rgba(0,0,0,0.2); margin-bottom: 30px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 20px; }
        .header-card h1 { color: var(--primary); font-size: 28px; }
        .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(280px, 100%), 1fr)); gap: 20px; margin-bottom: 30px; }
        .stat-card { background: var(--glass); padding: 25px; border-radius: 20px; box-shadow: 0 5px 15px rgba(0,0,0,0.1); display: flex; align-items: center; gap: 20px; }
        .stat-icon { width: 60px; height: 60px; border-radius: 15px; display: flex; align-items: center; justify-content: center; font-size: 24px; color: white; }
        .stat-info h3 { font-size: 28px; color: #2d3436; }
        .stat-info p { color: #636e72; font-size: 14px; font-weight: 600; text-transform: uppercase; }
        .main-card { background: var(--glass); padding: 30px; border-radius: 20px; box-shadow: 0 10px 30px rgba(0,0,0,0.2); }
        .tabs { display: flex; gap: 10px; margin-bottom: 30px; border-bottom: 2px solid rgba(0,0,0,0.05); padding-bottom: 15px; }
        .tab { padding: 12px 25px; border-radius: 12px; cursor: pointer; font-weight: 600; color: #636e72; transition: 0.3s; }
        .tab.active { background: var(--primary); color: white; }
        .tab:hover:not(.active) { background: rgba(15, 107, 58, 0.1); color: var(--primary); }
        .tab-content { display: none; animation: fadeIn 0.4s; }
        .tab-content.active { display: block; }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(10px); } to { opacity: 1; transform: translateY(0); } }
        table { width: 100%; border-collapse: collapse; background: white; border-radius: 15px; overflow: hidden; margin-top: 15px; }
        th { background: var(--fud-green-soft); padding: 18px; text-align: left; color: #747d8c; font-size: 13px; text-transform: uppercase; }
        td { padding: 16px; border-bottom: 1px solid #eee; font-size: 14px; }
        .btn { padding: 12px 24px; border: none; border-radius: 12px; font-weight: 600; cursor: pointer; transition: 0.3s; display: inline-flex; align-items: center; gap: 8px; text-decoration: none; color: #fff; font-size: 14px; }
        .btn:hover { transform: translateY(-2px); box-shadow: 0 5px 15px rgba(0,0,0,0.1); }
        .btn-primary { background: var(--primary); }
        .btn-success { background: var(--success); }
        .btn-warning { background: var(--warning); }
        .form-group { margin-bottom: 20px; }
        .form-group label { display: block; margin-bottom: 8px; font-weight: 600; color: #2d3436; }
        .form-control { width: 100%; padding: 14px; border: 2px solid #eee; border-radius: 12px; outline: none; transition: 0.3s; font-family: inherit; }
        .form-control:focus { border-color: var(--primary); }
        .alert { padding: 15px 25px; border-radius: 12px; margin-bottom: 30px; display: flex; align-items: center; gap: 15px; }
        .alert-success { background: #d4edda; color: #155724; border-left: 5px solid var(--success); }
        .alert-error { background: #f8d7da; color: #721c24; border-left: 5px solid var(--danger); }
        .status-badge { padding: 6px 12px; border-radius: 20px; font-size: 11px; font-weight: 700; text-transform: uppercase; }
        .status-active { background: #e8f5e9; color: #2e7d32; }
        .status-pending { background: #fff8e1; color: #ff8f00; }
        .status-no-project { background: #eee; color: #777; }

        /* Select2 Customization */
        .select2-container--default .select2-selection--single {
            height: 50px;
            border: 2px solid #eee;
            border-radius: 12px;
            padding: 10px;
            background: white;
        }
        .select2-container--default .select2-selection--single .select2-selection__arrow {
            height: 48px;
        }
        .select2-dropdown {
            border-radius: 12px;
            border: 2px solid var(--fud-green);
            box-shadow: 0 10px 25px rgba(0,0,0,0.1);
        }

        @media (max-width: 992px) {
            .header-card { flex-direction: column; text-align: center; }
            .header-actions { width: 100%; }
            .header-actions form { width: 100%; }
            .header-actions .btn { width: 100%; justify-content: center; }
            .stats-grid { grid-template-columns: 1fr 1fr; }
        }

        @media (max-width: 768px) {
            .tabs { flex-wrap: wrap; justify-content: center; }
            .tab { flex: 1; min-width: 150px; text-align: center; padding: 10px; font-size: 13px; }
            .stats-grid { grid-template-columns: 1fr; }
        }

        @media (max-width: 600px) {
            .page-container { padding: 10px; }
            .main-card { padding: 15px; border-radius: 15px; }
            table thead { display: none; }
            table, table tbody, table tr, table td { display: block; width: 100%; }
            table tr { margin-bottom: 20px; border: 1px solid #eee; border-radius: 12px; padding: 10px; background: #fff; }
            table td { border-bottom: none; padding: 10px; position: relative; }
            table td:before { content: attr(data-label); font-weight: 700; color: #777; display: block; font-size: 11px; text-transform: uppercase; margin-bottom: 4px; }
            .status-badge { width: 100%; justify-content: center; display: flex; }
            .btn { width: 100%; justify-content: center; margin-bottom: 10px; }
        }
        @media print {
            .no-print, header, nav, .tabs, .stats-grid, .header-actions, .stat-card, footer, .btn-primary, .btn-warning, .pagination { display: none !important; }
            body { background: white !important; padding: 0 !important; }
            .page-container { max-width: 100% !important; padding: 0 !important; margin: 0 !important; }
            .main-card { background: white !important; box-shadow: none !important; padding: 0 !important; }
            .header-card { background: white !important; box-shadow: none !important; border-bottom: 2px solid #333 !important; border-radius: 0 !important; }
            table { border: 1px solid #333 !important; border-radius: 0 !important; width: 100% !important; margin-top: 20px !important; }
            th, td { border: 1px solid #333 !important; padding: 8px !important; color: black !important; -webkit-print-color-adjust: exact; }
            th { background: #f0f0f0 !important; }
            .allocation-print-header { display: block !important; }
            @page { margin: 1.5cm; }
        }
        .allocation-print-header { display: none; text-align: center; margin-bottom: 30px; }
        .area-form select { min-width: 160px; }
        .alloc-mode, .area-form select { padding: 9px 10px; border: 1px solid var(--border-color, #e2e8f0); border-radius: 10px; font-size: 13px; background: #fff; max-width: 220px; }
        .area-tag { display: inline-block; font-size: 11px; font-weight: 600; padding: 2px 8px; border-radius: 999px; margin-top: 4px; }
        .area-match { background: var(--fud-green-soft); color: var(--fud-green-dark); }
        .area-miss { background: var(--fud-gold-soft); color: var(--fud-gold-dark); }
    </style>
</head>
<body>
    <?php include_once __DIR__ . '/../includes/header.php'; ?>
    

    <div class="page-container">
        <div class="header-card">
            <div>
                <h1><i class="fas fa-sitemap no-print"></i> Supervisor Allocation</h1>
                <p style="color: #636e72; margin-top: 5px;">Department of <?= htmlspecialchars($dept_name) ?></p>
            </div>
            <div class="header-actions">
                <button onclick="window.print()" class="btn btn-primary no-print" style="margin-right: 10px; background: var(--fud-green-dark);"><i class="fas fa-print"></i> Print List</button>
                <?php if ($stats['unassigned_count'] > 0 && $stats['available_sup'] > 0): ?>
                    <form method="POST" style="display: inline-flex; gap: 8px; align-items: center; flex-wrap: wrap;"
                          onsubmit="return confirm('Allocate all <?= (int)$stats['unassigned_count'] ?> unassigned students automatically?')">
                        <?php if ($ra_on): ?>
                            <select name="alloc_mode" class="alloc-mode" title="How Auto Allocate chooses supervisors for this run">
                                <option value="area">By area of interest</option>
                                <option value="load">By load only</option>
                            </select>
                        <?php endif; ?>
                        <button type="submit" name="auto_allocate" class="btn btn-success"><i class="fas fa-magic"></i> Auto Allocate</button>
                    </form>
                <?php endif; ?>
            </div>
        </div>

        <div class="allocation-print-header">
            <h2>PROJECT ALLOCATION LIST</h2>
            <h3>Department of <?= htmlspecialchars($dept_name) ?></h3>
            <p>Session: <?= $current_session ?></p>
        </div>

        <?php if (isset($_SESSION['success'])): ?>
            <div class="alert alert-success"><i class="fas fa-check-circle"></i> <?= $_SESSION['success'] ?><?php unset($_SESSION['success']); ?></div>
        <?php endif; ?>
        <?php if (isset($_SESSION['error'])): ?>
            <div class="alert alert-error"><i class="fas fa-exclamation-circle"></i> <?= $_SESSION['error'] ?><?php unset($_SESSION['error']); ?></div>
        <?php endif; ?>

        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-icon" style="background: var(--primary);"><i class="fas fa-user-graduate"></i></div>
                <div class="stat-info">
                    <h3><?= $stats['total_students'] ?></h3>
                    <p>Total Students</p>
                </div>
            </div>
            <div class="stat-card">
                <div class="stat-icon" style="background: var(--success);"><i class="fas fa-check-double"></i></div>
                <div class="stat-info">
                    <h3><?= $stats['allocated_count'] ?></h3>
                    <p>Allocated</p>
                </div>
            </div>
            <div class="stat-card">
                <div class="stat-icon" style="background: var(--warning);"><i class="fas fa-clock"></i></div>
                <div class="stat-info">
                    <h3><?= $stats['unassigned_count'] ?></h3>
                    <p>Unassigned</p>
                </div>
            </div>
            <div class="stat-card">
                <div class="stat-icon" style="background: var(--secondary);"><i class="fas fa-user-tie"></i></div>
                <div class="stat-info">
                    <h3><?= $stats['available_sup'] ?>/<?= $stats['total_sup'] ?></h3>
                    <p>Available Staff</p>
                </div>
            </div>
        </div>

        <div class="main-card">
            <div class="tabs">
                <div class="tab active" data-tab="allocations" onclick="switchTab('allocations')"><i class="fas fa-list"></i> Current Allocations</div>
                <div class="tab" data-tab="manual" onclick="switchTab('manual')"><i class="fas fa-hand-pointer"></i> Manual Allocation</div>
                <div class="tab" data-tab="unassigned" onclick="switchTab('unassigned')"><i class="fas fa-user-slash"></i> Unassigned Students</div>
            </div>

            <div id="allocations" class="tab-content active">
                <?php if (count($allocations) > 0): ?>
                    <table>
                        <thead>
                            <tr>
                                <th>Student</th>
                                <th>Reg No</th>
                                <th>Supervisor</th>
                                <?php if ($ra_on): ?><th>Research Area</th><?php endif; ?>
                                <th>Project Topic</th>
                                <th class="no-print">Allocation Date</th>
                                <th style="text-align: right;" class="no-print">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($allocations as $alloc): ?>
                                <tr>
                                    <td data-label="Student"><span style="font-weight: 600; color: var(--primary);"><?= htmlspecialchars($alloc['student_name']) ?></span></td>
                                    <td data-label="Reg No"><code><?= htmlspecialchars($alloc['reg_no']) ?></code></td>
                                    <td data-label="Supervisor"><?= htmlspecialchars($alloc['supervisor_name']) ?></td>
                                    <?php if ($ra_on): $aid = (int)$alloc['research_area_id']; ?>
                                    <td data-label="Research Area">
                                        <?php if ($aid && isset($ra_areas[$aid])): ?>
                                            <?= htmlspecialchars($ra_areas[$aid]) ?><br>
                                            <?php if (in_array($aid, $ra_sup_areas[(int)$alloc['supervisor_id']] ?? [], true)): ?>
                                                <span class="area-tag area-match"><i class="fas fa-check"></i> Supervisor's area</span>
                                            <?php else: ?>
                                                <span class="area-tag area-miss">Not the supervisor's area</span>
                                            <?php endif; ?>
                                        <?php else: ?><span style="color:#999; font-style:italic;">Not chosen</span><?php endif; ?>
                                    </td>
                                    <?php endif; ?>
                                    <td data-label="Project Topic" style="max-width:300px;">
                                        <?php 
                                        if ($alloc['topics']) {
                                            $tps = explode('||', $alloc['topics']);
                                            foreach ($tps as $index => $t) {
                                                echo '<div style="font-size: 12px; margin-bottom: 4px; line-height: 1.4;">' . ($index + 1) . '. ' . htmlspecialchars($t) . '</div>';
                                            }
                                        } else {
                                            echo '<span style="color:#999; font-style:italic;">[No Topics Submitted]</span>';
                                        }
                                        ?>
                                    </td>
                                    <td data-label="Allocation Date" class="no-print"><?= date('M j, Y', strtotime($alloc['allocation_date'])) ?></td>
                                    <td data-label="Actions" style="text-align: right;" class="no-print">
                                        <div style="display: flex; gap: 8px; justify-content: flex-end;">
                                            <button class="btn btn-primary" style="padding: 6px 12px; font-size: 12px;" onclick="openReassign(<?= (int)$alloc['allocation_id'] ?>, <?= htmlspecialchars(json_encode((string)$alloc['student_name']), ENT_QUOTES) ?>, <?= (int)$alloc['supervisor_id'] ?>, <?= (int)$alloc['research_area_id'] ?>)">
                                                <i class="fas fa-random"></i> Reassign
                                            </button>
                                            <form method="POST" style="display:inline;" onsubmit="return confirm('Remove this supervisor allocation? Student will return to unassigned list.')"><input type="hidden" name="delete_allocation" value="<?= $alloc['allocation_id'] ?>"><button type="submit" class="btn btn-warning" style="background: rgba(231, 74, 59, 0.1); color: var(--fud-danger); padding: 6px 12px; font-size: 12px; border: none; cursor: pointer;">
                                                <i class="fas fa-trash"></i>
                                            </button></form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php else: ?>
                    <div style="text-align:center; padding: 60px; color: #636e72;">
                        <i class="fas fa-folder-open" style="font-size: 40px; margin-bottom: 20px; opacity: 0.3;"></i>
                        <p>No active allocations found in your department.</p>
                    </div>
                <?php endif; ?>
            </div>

            <div id="manual" class="tab-content">
                <div style="max-width: 600px; margin: 0 auto; padding: 20px;">
                    <h2 style="margin-bottom: 25px; color: var(--primary); text-align: center;">Manual Allocation Form</h2>
                    <?php if (count($unassignedStudents) > 0 && count($availableSupervisors) > 0): ?>
                        <form method="POST">
                            <div class="form-group">
                                <label>Select Student</label>
                                <select name="student_id" id="sel_student" class="form-control select2" required>
                                    <option value="">-- Choose Student --</option>
                                    <?php foreach ($unassignedStudents as $student): ?>
                                        <option value="<?= $student['id'] ?>" data-area="<?= (int)$student['research_area_id'] ?>">
                                            <?= htmlspecialchars($student['name']) ?> (<?= htmlspecialchars($student['reg_no']) ?>)
                                            <?= $student['topics'] ? '' : '- [NO TOPIC]' ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Select Supervisor</label>
                                <select name="supervisor_id" id="sel_supervisor" class="form-control select2" required>
                                    <option value="">-- Choose Supervisor --</option>
                                    <?php foreach ($availableSupervisors as $sup): ?>
                                        <option value="<?= $sup['id'] ?>" data-areas="<?= implode(',', $ra_sup_areas[(int)$sup['id']] ?? []) ?>">
                                            <?= htmlspecialchars($sup['name']) ?> (Slots: <?= $sup['max_students'] - $sup['current_load'] ?> available)
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <!-- Project ID is handled via topics relationship, no longer needed in supervision table -->
                            <button type="submit" name="manual_allocate" class="btn btn-primary" style="width:100%; justify-content: center; padding: 18px; font-size: 16px;">
                                <i class="fas fa-save"></i> Complete Allocation
                            </button>
                        </form>
                    <?php else: ?>
                        <div style="text-align:center; padding: 40px; background: var(--fud-green-soft); border-radius: 20px;">
                            <i class="fas fa-info-circle" style="font-size: 30px; color: var(--primary); margin-bottom: 15px;"></i>
                            <p>No unassigned students or available supervisors found.</p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <div id="unassigned" class="tab-content">
                <?php if (count($unassignedStudents) > 0): ?>
                    <table>
                        <thead>
                            <tr>
                                <th>Student</th>
                                <th>Reg No</th>
                                <th>Proposed Project</th>
                                <?php if ($ra_on): ?><th>Research Area</th><?php endif; ?>
                                <th style="text-align: center;">Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($unassignedStudents as $s): ?>
                                <tr>
                                    <td data-label="Student"><span style="font-weight: 600; color: var(--primary);"><?= htmlspecialchars($s['name']) ?></span></td>
                                    <td data-label="Reg No"><code><?= htmlspecialchars($s['reg_no']) ?></code></td>
                                    <td data-label="Proposed Project">
                                        <?php 
                                        if ($s['topics']) {
                                            $tps = explode('||', $s['topics']);
                                            foreach ($tps as $index => $t) {
                                                echo '<div style="font-size: 12px; margin-bottom: 4px; line-height: 1.4;">' . ($index + 1) . '. ' . htmlspecialchars($t) . '</div>';
                                            }
                                        } else {
                                            echo '<span style="color:#999; font-style:italic;">No project submitted yet</span>';
                                        }
                                        ?>
                                    </td>
                                    <?php if ($ra_on): ?>
                                    <td data-label="Research Area">
                                        <form method="POST" class="area-form">
                                            <input type="hidden" name="set_student_area" value="1">
                                            <input type="hidden" name="student_id" value="<?= (int)$s['id'] ?>">
                                            <select name="area_id" onchange="this.form.submit()" title="Set this student's research area">
                                                <option value="">Not chosen</option>
                                                <?php foreach ($ra_areas as $aid => $aname): ?>
                                                    <option value="<?= (int)$aid ?>" <?= (int)$s['research_area_id'] === (int)$aid ? 'selected' : '' ?>><?= htmlspecialchars($aname) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </form>
                                    </td>
                                    <?php endif; ?>
                                    <td data-label="Status" style="text-align: center;">
                                        <span class="status-badge <?= $s['topics'] ? 'status-pending' : 'status-no-project' ?>">
                                            <?= $s['topics'] ? 'Unassigned' : 'Missing Project' ?>
                                        </span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php else: ?>
                    <div style="text-align:center; padding: 60px; color: #636e72;">
                        <i class="fas fa-check-circle" style="font-size: 40px; margin-bottom: 20px; color: var(--success);"></i>
                        <p>All students in your department have been allocated to supervisors!</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Reassign Modal -->
    <div id="reassignModal" style="display:none; position:fixed; z-index:1001; left:0; top:0; width:100%; height:100%; background:rgba(0,0,0,0.5); backdrop-filter:blur(4px); align-items:center; justify-content:center;">
        <div style="background:white; padding:40px; border-radius:30px; width:90%; max-width:500px; box-shadow:0 15px 50px rgba(0,0,0,0.2);">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:25px;">
                <h2 style="font-size:24px; color:var(--primary);">Change Supervisor</h2>
                <i class="fas fa-times" style="cursor:pointer; font-size:20px; color:#a0aec0;" onclick="closeReassign()"></i>
            </div>
            <p id="reassignText" style="margin-bottom:25px; color:#4a5568; line-height:1.6;"></p>
            <form method="POST">
                <input type="hidden" name="allocation_id" id="modalAllocId">
                <div class="form-group">
                    <label>Select New Supervisor</label>
                    <select name="new_supervisor_id" id="newSupSelect" class="form-control select2" required>
                        <?php 
                        // Fetch all supervisors for the department to allow switching
                        $allSupStmt = $conn->prepare("SELECT * FROM supervisors WHERE department = ? ORDER BY name");
                        $allSupStmt->execute([$dept_id]);
                        $allSupervisors = $allSupStmt->fetchAll(PDO::FETCH_ASSOC);
                        foreach ($allSupervisors as $sup): ?>
                            <option value="<?= $sup['id'] ?>" data-areas="<?= implode(',', $ra_sup_areas[(int)$sup['id']] ?? []) ?>">
                                <?= htmlspecialchars($sup['name']) ?> (Slots: <?= $sup['max_students'] - $sup['current_load'] ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div style="margin-top:30px; display:flex; gap:12px;">
                    <button type="button" class="btn btn-cancel" style="flex:1; justify-content:center; background:#f7fafc; color:#4a5568; border:1px solid #e2e8f0;" onclick="closeReassign()">Cancel</button>
                    <button type="submit" name="reassign" class="btn btn-primary" style="flex:2; justify-content:center;">Save Changes</button>
                </div>
            </form>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
    <script>
        $(document).ready(function() {
            $('.select2').select2({
                placeholder: "-- Select --",
                allowClear: true,
                width: '100%'
            });
        });

        function switchTab(id) {
            document.querySelectorAll('.tab').forEach(t => t.classList.toggle('active', t.dataset.tab === id));
            document.querySelectorAll('.tab-content').forEach(c => c.classList.toggle('active', c.id === id));
        }
        (function () {
            var t = new URLSearchParams(location.search).get('tab');
            if (t && document.getElementById(t)) switchTab(t);
        })();

        // Area of interest: supervisors who share the student's area go to the top, marked with a tick.
        var RA_ON = <?= $ra_on ? 'true' : 'false' ?>;
        function rankSupervisors(select, areaId) {
            if (!RA_ON || !select) return;
            var opts = Array.prototype.slice.call(select.querySelectorAll('option[data-areas]'));
            opts.forEach(function (o) {
                if (!o.dataset.label) o.dataset.label = o.textContent.trim();
                var match = areaId > 0 && o.dataset.areas.split(',').indexOf(String(areaId)) !== -1;
                o.dataset.match = match ? '1' : '0';
                o.textContent = (match ? '\u2713 ' : '') + o.dataset.label + (match ? ' \u2014 shares the student\u2019s area' : '');
            });
            opts.sort(function (a, b) { return (b.dataset.match - a.dataset.match) || a.dataset.label.localeCompare(b.dataset.label); });
            opts.forEach(function (o) { select.appendChild(o); });
            if (window.jQuery) jQuery(select).trigger('change.select2');
        }
        if (window.jQuery) {
            jQuery('#sel_student').on('change', function () {
                var o = this.options[this.selectedIndex];
                rankSupervisors(document.getElementById('sel_supervisor'), o ? parseInt(o.dataset.area || '0', 10) : 0);
            });
        }

        function openReassign(allocId, studentName, currentSupId, areaId) {
            rankSupervisors(document.getElementById('newSupSelect'), areaId || 0);
            document.getElementById('modalAllocId').value = allocId;
            var rt = document.getElementById('reassignText');
            rt.textContent = 'Currently reassigning supervisor for ';
            var b = document.createElement('strong'); b.textContent = studentName; rt.appendChild(b);
            rt.appendChild(document.createTextNode('. Please select the new supervisor from the list below.'));
            $('#newSupSelect').val(currentSupId).trigger('change');
            document.getElementById('reassignModal').style.display = 'flex';
        }

        function closeReassign() {
            document.getElementById('reassignModal').style.display = 'none';
        }

        window.onclick = function(event) {
            if (event.target == document.getElementById('reassignModal')) closeReassign();
        }
    </script>
    <?php include_once __DIR__ . '/../includes/footer.php'; ?>
</body>
</html>

