<?php
require_once __DIR__ . '/_role.php'; // Shared by the DPC and HOD pages: see _role.php.
include_once __DIR__ . '/../includes/auth.php';
include_once __DIR__ . '/../includes/database.php';
include_once __DIR__ . '/../includes/print_letterhead.php';
include_once __DIR__ . '/../includes/session_lifecycle.php';
include_once __DIR__ . '/../includes/project_results.php';   // the shared result calculation and grade bands

// Authentication check
if (!isset($_SESSION['role']) || $_SESSION['role'] !== PV_COORD_ROLE) {
    header("Location: " . PROJECT_ROOT);
    exit();
}

$dpc_id = $_SESSION['user_id'];

// Fetch DPC's department info
$stmt = $conn->prepare("SELECT u.department as dept_id, d.department_name FROM users u JOIN departments d ON u.department = d.id WHERE u.id = ?");
$stmt->execute([$dpc_id]);
$dpc_info = $stmt->fetch(PDO::FETCH_ASSOC);
$dept_id = $dpc_info['dept_id'];
$dept_name = $dpc_info['department_name'] ?? 'Department';

$active_session = $current_session;

// Same figures and grade bands as the Final Result Template and the students' result card,
// grouped by supervisor (students without a supervisor come last, in their own group).
$rows = pr_results($conn, $dept_id, $active_session);
usort($rows, function ($a, $b) {
    $na = $a['supervisor_id'] === null; $nb = $b['supervisor_id'] === null;
    if ($na !== $nb) return $na ? 1 : -1;
    $byName = strcasecmp((string)$a['supervisor_name_raw'], (string)$b['supervisor_name_raw']);
    return $byName !== 0 ? $byName : strcmp((string)$a['reg_no'], (string)$b['reg_no']);
});

// Group students under their supervisor, preserving the order above.
$groups = [];
foreach ($rows as $r) {
    $sup_key = $r['supervisor_id'] ?? 'unassigned';
    $sup_name = $r['supervisor_name_raw'] ?: 'No Supervisor Assigned';

    if (!isset($groups[$sup_key])) {
        $groups[$sup_key] = ['name' => $sup_name, 'students' => [], 'score_sum' => 0, 'graded_count' => 0];
    }

    $groups[$sup_key]['students'][] = [
        'name' => $r['student_name'],
        'reg_no' => $r['reg_no'],
        'topic' => $r['project_title'],
        'prop' => $r['proposal_raw'],
        'int' => $r['internal_raw'],
        'sup' => $r['supervisor_raw'],
        'ext' => $r['external_raw'],
        'ca' => $r['external_score'],
        'exam' => $r['exam_score'],
        'total' => $r['final_total'],
        'grade' => $r['grade'],
        'remark' => $r['remark_short'],
        'is_complete' => $r['is_complete'],
    ];
    $groups[$sup_key]['score_sum'] += $r['final_total'];
    $groups[$sup_key]['graded_count']++;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="stylesheet" href="../assets/css/theme.css?v=4">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Supervisor Student Score Report - <?= htmlspecialchars($dept_name) ?></title>
    <style>
        @page {
            size: A4 portrait;
            margin: 14mm 12mm 16mm 12mm;
        }
        body {
            font-family: 'Times New Roman', Times, serif;
            color: #000;
            background: #fff;
            margin: 0;
            padding: 15px;
            font-size: 11pt;
            line-height: 1.3;
        }

        .no-print-bar {
            background: #f8fafc;
            border: 1px solid #cbd5e1;
            padding: 12px 20px;
            border-radius: 8px;
            margin-bottom: 20px;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .btn {
            padding: 8px 16px;
            border-radius: 6px;
            font-weight: bold;
            font-size: 13px;
            cursor: pointer;
            border: 1px solid #94a3b8;
            background: #fff;
            color: #0f172a;
        }
        .btn-print { background: var(--fud-green); color: #fff; border-color: var(--fud-green); }

        .header {
            text-align: center;
            margin-bottom: 18px;
            border-bottom: 2px solid #000;
            padding-bottom: 10px;
        }
        .header h1 { font-size: 16pt; margin: 0 0 4px 0; text-transform: uppercase; letter-spacing: 1px; }
        .header h2 { font-size: 12.5pt; margin: 0 0 4px 0; text-transform: uppercase; font-weight: normal; }
        .header h3 { font-size: 11.5pt; margin: 4px 0; text-transform: uppercase; text-decoration: underline; }
        .header-meta {
            display: flex;
            justify-content: space-between;
            font-size: 10pt;
            margin-top: 8px;
            font-weight: bold;
        }

        .supervisor-block {
            margin-bottom: 26px;
            page-break-inside: avoid;
        }
        .supervisor-title {
            display: flex;
            justify-content: space-between;
            align-items: baseline;
            border-bottom: 1px solid #000;
            padding-bottom: 4px;
            margin-bottom: 8px;
        }
        .supervisor-title h4 {
            font-size: 12.5pt;
            text-transform: uppercase;
        }
        .supervisor-title span {
            font-size: 9.5pt;
            font-weight: bold;
        }

        table.sup-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 9.5pt;
        }
        table.sup-table th, table.sup-table td {
            border: 1px solid #000;
            padding: 5px 6px;
            text-align: center;
        }
        table.sup-table th {
            background-color: #f2f2f2;
            font-weight: bold;
            font-size: 9pt;
        }
        table.sup-table td.text-left {
            text-align: left;
        }
        table.sup-table tr:nth-child(even) {
            background-color: #fbfbfb;
        }
        table.sup-table tfoot td {
            font-weight: bold;
            background-color: #f2f2f2;
        }

        .signatures-grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 20px;
            margin-top: 40px;
            page-break-inside: avoid;
        }
        .sig-block {
            text-align: center;
            font-size: 9.5pt;
        }
        .sig-line {
            border-top: 1px solid #000;
            margin-top: 45px;
            padding-top: 5px;
            font-weight: bold;
        }
        .sig-title {
            font-size: 8.5pt;
            color: #333;
        }

        .empty-note {
            text-align: center;
            padding: 40px 0;
            font-style: italic;
            color: #555;
        }

        @media print {
            .no-print { display: none !important; }
            body { padding: 0; }
            table.sup-table th, table.sup-table tfoot td { background-color: #eee !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        }
    </style>
</head>
<body>

    <div class="no-print no-print-bar">
        <div>
            <strong>Print View:</strong> Supervisor &amp; Assigned Student Scores Report
        </div>
        <div style="display: flex; gap: 10px;">
            <button class="btn btn-print" onclick="window.print()">Print Report</button>
            <button class="btn" onclick="window.close()">Close Window</button>
        </div>
    </div>

    <div class="header">
        <?php pv_print_letterhead($conn, $dept_id); ?>
        <h2>Department of <?= htmlspecialchars($dept_name) ?></h2>
        <h3>Supervisor &amp; Assigned Student Scores Report</h3>
        <div class="header-meta">
            <span>Academic Session: <?= htmlspecialchars($active_session) ?></span>
            <span>Total Supervisors: <?= count($groups) ?></span>
            <span>Date: <?= date('d/m/Y') ?></span>
        </div>
    </div>

    <?php if (empty($groups)): ?>
        <div class="empty-note">No students found in this department for session <?= htmlspecialchars($active_session) ?>.</div>
    <?php else: ?>
        <?php foreach ($groups as $group): ?>
            <?php $avg = count($group['students']) > 0 ? $group['score_sum'] / count($group['students']) : 0; ?>
            <div class="supervisor-block">
                <div class="supervisor-title">
                    <h4><?= htmlspecialchars($group['name']) ?></h4>
                    <span><?= count($group['students']) ?> Student(s) &mdash; Average: <?= number_format($avg, 1) ?>%</span>
                </div>
                <table class="sup-table">
                    <thead>
                        <tr>
                            <th style="width: 25px;">S/N</th>
                            <th style="width: 95px;">Reg. Number</th>
                            <th style="text-align: left; width: 150px;">Student Full Name</th>
                            <th style="text-align: left;">Project Topic</th>
                            <th style="width: 45px;">Proposal (/10)</th>
                            <th style="width: 45px;">Internal (/20)</th>
                            <th style="width: 45px;">Supervisor (/40)</th>
                            <th style="width: 50px;">CA (/30)</th>
                            <th style="width: 55px;">Total (100%)</th>
                            <th style="width: 40px;">Grade</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php $sn = 1; foreach ($group['students'] as $st): ?>
                            <tr>
                                <td><?= $sn++ ?></td>
                                <td><?= htmlspecialchars($st['reg_no']) ?></td>
                                <td class="text-left"><strong><?= htmlspecialchars($st['name']) ?></strong></td>
                                <td class="text-left" style="font-style: italic;"><?= htmlspecialchars($st['topic']) ?></td>
                                <td><?= $st['prop'] !== null ? number_format($st['prop'], 1) : '-' ?></td>
                                <td><?= $st['int'] !== null ? number_format($st['int'], 1) : '-' ?></td>
                                <td><?= $st['sup'] !== null ? number_format($st['sup'], 1) : '-' ?></td>
                                <td><?= number_format($st['ca'], 1) ?></td>
                                <td style="font-weight: bold; background-color: #fafafa;"><?= number_format($st['total'], 1) ?></td>
                                <td style="font-weight: bold;"><?= $st['grade'] ?><?= $st['is_complete'] ? '' : '*' ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr>
                            <td colspan="8" class="text-left">Supervisor Average</td>
                            <td colspan="2"><?= number_format($avg, 1) ?>%</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        <?php endforeach; ?>
        <p class="no-print" style="font-size: 11px; color: #64748b;">* Grade marked with an asterisk has one or more missing score components (treated as 0 in the total shown).</p>
    <?php endif; ?>

    <!-- Official Sign-offs -->
    <div class="signatures-grid">
        <div class="sig-block">
            <div class="sig-line">Project Coordinator</div>
            <div class="sig-title">Sign / Date</div>
        </div>
        <div class="sig-block">
            <div class="sig-line">Head of Department</div>
            <div class="sig-title">Sign / Date</div>
        </div>
    </div>

</body>
</html>
