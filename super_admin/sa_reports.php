<?php
include_once __DIR__ . '/../includes/auth.php';
include_once __DIR__ . '/../includes/database.php';

// Check if the user is logged in as Admin
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header("Location: " . PROJECT_ROOT);
    exit();
}

// Fetch global stats
$stats = [
    'total_students' => 0,
    'approved' => 0,
    'pending' => 0,
];

try {
    $stmt = $conn->prepare("SELECT COUNT(*) FROM students WHERE session = ?");
    $stmt->execute([$current_session]);
    $stats['total_students'] = $stmt->fetchColumn();

    $stmt = $conn->prepare("SELECT COUNT(*) FROM project_topics pt JOIN students s ON pt.student_id = s.id WHERE pt.status = 'approved' AND s.session = ?");
    $stmt->execute([$current_session]);
    $stats['approved'] = $stmt->fetchColumn();

    $stmt = $conn->prepare("SELECT COUNT(*) FROM project_topics pt JOIN students s ON pt.student_id = s.id WHERE pt.status = 'pending' AND s.session = ?");
    $stmt->execute([$current_session]);
    $stats['pending'] = $stmt->fetchColumn();
} catch (Exception $e) {}

// Faculty Breakdown
$stmt = $conn->prepare("
    SELECT
        f.id, f.faculty as faculty_name,
        (SELECT COUNT(*) FROM students s
         JOIN departments d ON s.department = d.id
         WHERE d.faculty_id = f.id AND s.session = :session) as students_count,
        (SELECT COUNT(*) FROM project_topics pt
         JOIN students s2 ON pt.student_id = s2.id
         JOIN departments d2 ON s2.department = d2.id
         WHERE d2.faculty_id = f.id AND pt.status = 'approved' AND s2.session = :session) as approved_count,
        (SELECT COUNT(*) FROM project_topics pt
         JOIN students s2 ON pt.student_id = s2.id
         JOIN departments d2 ON s2.department = d2.id
         WHERE d2.faculty_id = f.id AND pt.status = 'pending' AND s2.session = :session) as pending_count
    FROM faculty f
    ORDER BY f.faculty ASC
");
$stmt->execute([':session' => $current_session]);
$faculty_stats = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Department Breakdown
$stmt = $conn->prepare("
    SELECT
        d.id, d.department_name, f.faculty as faculty_name,
        (SELECT COUNT(*) FROM students s WHERE s.department = d.id AND s.session = :session) as students_count,
        (SELECT COUNT(*) FROM project_topics pt
         JOIN students s2 ON pt.student_id = s2.id
         WHERE s2.department = d.id AND pt.status = 'approved' AND s2.session = :session) as approved_count,
        (SELECT COUNT(*) FROM project_topics pt
         JOIN students s2 ON pt.student_id = s2.id
         WHERE s2.department = d.id AND pt.status = 'pending' AND s2.session = :session) as pending_count
    FROM departments d
    JOIN faculty f ON d.faculty_id = f.id
    ORDER BY f.faculty ASC, d.department_name ASC
");
$stmt->execute([':session' => $current_session]);
$dept_stats = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Recent Approved Projects
$stmt = $conn->prepare("
    SELECT pt.topic, pt.student_name, pt.session, f.faculty as faculty_name
    FROM project_topics pt
    JOIN students s ON pt.student_id = s.id
    JOIN departments d ON s.department = d.id
    JOIN faculty f ON d.faculty_id = f.id
    WHERE pt.status = 'approved' AND s.session = ?
    ORDER BY pt.id DESC LIMIT 10
");
$stmt->execute([$current_session]);
$recent_approved = $stmt->fetchAll(PDO::FETCH_ASSOC);

?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Global Reports - Super Admin</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/jquery.dataTables.min.css">
    <style>
        :root { --primary: var(--fud-green); --secondary: var(--fud-green-dark); --success: var(--fud-success); --warning: #d97706; }
        body { font-family: 'Outfit', sans-serif; background: #f1f5f9; padding: 20px; }
        .container { max-width: 1200px; margin: 0 auto; }
        .header { background: white; padding: 30px; border-radius: 20px; box-shadow: 0 10px 30px rgba(0,0,0,0.1); margin-bottom: 30px; display: flex; justify-content: space-between; align-items: center; }
        
        .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(280px, 100%), 1fr)); gap: 20px; margin-bottom: 40px; }
        .stat-card { background: white; padding: 25px; border-radius: 20px; box-shadow: 0 4px 6px rgba(0,0,0,0.05); text-align: center; }
        .stat-card h3 { font-size: 32px; color: var(--primary); margin-bottom: 5px; }
        .stat-card p { color: #64748b; font-weight: 600; text-transform: uppercase; font-size: 13px; }

        .card { background: white; border-radius: 24px; box-shadow: 0 10px 25px rgba(0,0,0,0.05); margin-bottom: 30px; overflow: hidden; }
        .card-header { padding: 25px 35px; border-bottom: 1px solid #f1f5f9; background: #fafbff; }
        .card-header h2 { font-size: 20px; color: #1e293b; }
        
        table { width: 100%; border-collapse: collapse; }
        th { text-align: left; padding: 20px 35px; background: #f8fafc; font-size: 12px; color: #64748b; text-transform: uppercase; }
        td { padding: 20px 35px; border-bottom: 1px solid #f1f5f9; font-size: 15px; }
        
        .progress-bar { height: 8px; background: #f1f5f9; border-radius: 10px; overflow: hidden; margin-top: 10px; }
        .progress-fill { height: 100%; background: var(--success); }
        .btn-print { padding: 12px 24px; background: var(--fud-green-dark); color: white; border-radius: 12px; text-decoration: none; font-weight: 600; display: inline-flex; align-items: center; gap: 8px; }

        /* DataTables overrides to match theme */
        .dataTables_wrapper { padding: 20px 35px; }
        .dataTables_wrapper .dataTables_filter input { border: 1px solid #e2e8f0; border-radius: 8px; padding: 6px 12px; outline: none; }
        .dataTables_wrapper .dataTables_length select { border: 1px solid #e2e8f0; border-radius: 8px; padding: 4px 8px; outline: none; }
        table.dataTable.no-footer { border-bottom: none; }
        table.dataTable thead th, table.dataTable thead td { border-bottom: 2px solid #e2e8f0; }
        .dataTables_wrapper .dataTables_paginate .paginate_button { border-radius: 8px; font-weight: 600; }
        .dataTables_wrapper .dataTables_paginate .paginate_button.current, .dataTables_wrapper .dataTables_paginate .paginate_button.current:hover { background: var(--primary); color: white !important; border-color: var(--primary); }
    </style>
</head>
<body>
    <?php include_once __DIR__ . '/../includes/header.php'; ?>

    <div class="container">
        <div class="header">
            <div>
                <h1>University Project Analytics</h1>
                <p>Consolidated data overview across all faculties &middot; Session: <strong><?= htmlspecialchars($current_session) ?></strong></p>
            </div>
            <a href="javascript:window.print()" class="btn-print"><i class="fas fa-print"></i> Print Insight</a>
        </div>

        <div class="stats-grid">
            <div class="stat-card"><h3><?= number_format($stats['total_students']) ?></h3><p>Total Registered Students</p></div>
            <div class="stat-card" style="border-bottom: 4px solid var(--success);"><h3><?= number_format($stats['approved']) ?></h3><p>Approved Final Topics</p></div>
            <div class="stat-card" style="border-bottom: 4px solid var(--warning);"><h3><?= number_format($stats['pending']) ?></h3><p>Proposals Awaiting Review</p></div>
        </div>

        <div class="card">
            <div class="card-header"><h2>Faculty Performance Breakdown</h2></div>
            <table class="datatable">
                <thead>
                    <tr>
                        <th>Faculty</th>
                        <th>Students</th>
                        <th>Approved</th>
                        <th>Pending</th>
                        <th>Completion status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($faculty_stats as $fac): 
                        $pct = $fac['students_count'] > 0 ? ($fac['approved_count'] / $fac['students_count']) * 100 : 0;
                    ?>
                        <tr>
                            <td><strong><?= htmlspecialchars($fac['faculty_name']) ?></strong></td>
                            <td><?= $fac['students_count'] ?></td>
                            <td><span style="color: var(--success); font-weight: 700;"><?= $fac['approved_count'] ?></span></td>
                            <td><span style="color: var(--warning); font-weight: 700;"><?= $fac['pending_count'] ?></span></td>
                            <td width="250">
                                <div style="display: flex; justify-content: space-between; font-size: 12px; margin-bottom: 5px;">
                                    <span><?= round($pct, 1) ?>%</span>
                                </div>
                                <div class="progress-bar"><div class="progress-fill" style="width: <?= $pct ?>%"></div></div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <div class="card">
            <div class="card-header"><h2>Department Performance Breakdown</h2></div>
            <table class="datatable">
                <thead>
                    <tr>
                        <th>Department</th>
                        <th>Faculty</th>
                        <th>Students</th>
                        <th>Approved</th>
                        <th>Pending</th>
                        <th>Completion status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($dept_stats as $dept): 
                        $pct = $dept['students_count'] > 0 ? ($dept['approved_count'] / $dept['students_count']) * 100 : 0;
                    ?>
                        <tr>
                            <td><strong><?= htmlspecialchars($dept['department_name']) ?></strong></td>
                            <td style="color: #64748b; font-size: 13px;"><?= htmlspecialchars($dept['faculty_name']) ?></td>
                            <td><?= $dept['students_count'] ?></td>
                            <td><span style="color: var(--success); font-weight: 700;"><?= $dept['approved_count'] ?></span></td>
                            <td><span style="color: var(--warning); font-weight: 700;"><?= $dept['pending_count'] ?></span></td>
                            <td width="250">
                                <div style="display: flex; justify-content: space-between; font-size: 12px; margin-bottom: 5px;">
                                    <span><?= round($pct, 1) ?>%</span>
                                </div>
                                <div class="progress-bar"><div class="progress-fill" style="width: <?= $pct ?>%"></div></div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <div class="card">
            <div class="card-header"><h2>Latest Approved Projects</h2></div>
            <table class="datatable">
                <thead>
                    <tr>
                        <th>Topic</th>
                        <th>Student</th>
                        <th>Faculty</th>
                        <th>Session</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($recent_approved as $proj): ?>
                        <tr>
                            <td><strong><?= htmlspecialchars($proj['topic']) ?></strong></td>
                            <td><?= htmlspecialchars($proj['student_name']) ?></td>
                            <td><?= htmlspecialchars($proj['faculty_name']) ?></td>
                            <td style="color: #64748b; font-size: 13px;"><?= htmlspecialchars($proj['session']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <?php include_once __DIR__ . '/../includes/footer.php'; ?>

    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
    <script>
    $(document).ready(function() {
        $('.datatable').DataTable({
            pageLength: 10,
            responsive: true,
            language: {
                search: "",
                searchPlaceholder: "Search records..."
            }
        });
    });
    </script>
</body>
</html>

