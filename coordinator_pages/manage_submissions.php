<?php
require_once __DIR__ . '/_role.php'; // Shared by the DPC and HOD pages: see _role.php.
include_once __DIR__ . '/../includes/auth.php';
include_once __DIR__ . '/../includes/database.php';

// Authentication check
if (!isset($_SESSION['role']) || $_SESSION['role'] !== PV_COORD_ROLE) {
    header("Location: " . PROJECT_ROOT);
    exit();
}

$dpc_id = $_SESSION['user_id'];
$message = '';
$status = '';

// Fetch the DPC's department info
$stmt = $conn->prepare("SELECT department FROM users WHERE id = ?");
$stmt->execute([$dpc_id]);
$dept_id = $stmt->fetchColumn();

// Batch approval/rejection of several reports at once
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['bulk_approve', 'bulk_reject'], true)) {
    $action = $_POST['action'];
    $feedback = trim($_POST['feedback'] ?? '');
    $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['topic_ids'] ?? [])))));

    try {
        if (!$ids) {
            throw new Exception("Select at least one report first.");
        }
        if (count($ids) > 500) {
            throw new Exception("Too many reports selected at once (the limit is 500).");
        }
        if ($action === 'bulk_reject' && $feedback === '') {
            throw new Exception("Please provide feedback for the rejection.");
        }

        // Keep only reports that were uploaded by this department's students in the active session
        $in = implode(',', array_fill(0, count($ids), '?'));
        $own = $conn->prepare("SELECT pt.id, pt.report_status FROM project_topics pt
                               JOIN students s ON s.id = pt.student_id
                               WHERE pt.id IN ($in) AND pt.status = 'approved'
                                 AND pt.pdf_path IS NOT NULL AND pt.pdf_path <> ''
                                 AND s.department = ? AND s.session = ?");
        $own->execute(array_merge($ids, [$dept_id, $current_session]));
        $valid = $own->fetchAll(PDO::FETCH_KEY_PAIR);

        $target = $action === 'bulk_approve' ? 'approved' : 'rejected';
        $todo = array_keys(array_filter($valid, fn($st) => $st !== $target));
        $already = count($valid) - count($todo);
        $skipped = count($ids) - count($valid);

        if ($todo) {
            $conn->beginTransaction();
            $upd = $action === 'bulk_approve'
                ? $conn->prepare("UPDATE project_topics SET report_status = 'approved', report_feedback = NULL WHERE id = ?")
                : $conn->prepare("UPDATE project_topics SET report_status = 'rejected', report_feedback = ? WHERE id = ?");
            foreach ($todo as $tid) {
                $upd->execute($action === 'bulk_approve' ? [$tid] : [$feedback, $tid]);
            }
            $conn->commit();
        }

        $done = count($todo);
        $message = $done . ' report' . ($done === 1 ? '' : 's') . ' ' . $target . '.';
        if ($already) $message .= " $already already $target.";
        if ($skipped) $message .= " $skipped skipped (not in your department for the current session, or no report uploaded).";
        $status = ($done || $already) ? "success" : "error";
    } catch (Exception $e) {
        if ($conn->inTransaction()) $conn->rollBack();
        $message = safe_error($e);
        $status = "error";
    }
}

// Handle Approval/Rejection
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['approve', 'reject'], true)) {
    $topic_id = $_POST['topic_id'];
    $action = $_POST['action'];
    $feedback = trim($_POST['feedback'] ?? '');

    try {
        // Only topics of this department's students in the active session
        $own = $conn->prepare("SELECT 1 FROM project_topics pt JOIN students s ON s.id = pt.student_id
                               WHERE pt.id = ? AND s.department = ? AND s.session = ?");
        $own->execute([$topic_id, $dept_id, $current_session]);
        if (!$own->fetchColumn()) {
            throw new Exception("Submission not found in your department for the current session.");
        }
        if ($action === 'approve') {
            $stmt = $conn->prepare("UPDATE project_topics SET report_status = 'approved', report_feedback = NULL WHERE id = ?");
            $stmt->execute([$topic_id]);
            $message = "Project report approved successfully.";
            $status = "success";
        } elseif ($action === 'reject') {
            if (empty($feedback)) {
                throw new Exception("Please provide feedback for rejection.");
            }
            $stmt = $conn->prepare("UPDATE project_topics SET report_status = 'rejected', report_feedback = ? WHERE id = ?");
            $stmt->execute([$feedback, $topic_id]);
            $message = "Project report rejected. Student will be notified to re-upload.";
            $status = "success";
        }
    } catch (Exception $e) {
        $message = safe_error($e);
        $status = "error";
    }
}

// Fetch all students in this department and their approved topics (including PDF submission info)
$query = "
    SELECT 
        s.name as student_name, 
        s.reg_no, 
        pt.id as topic_id,
        pt.topic, 
        pt.pdf_path, 
        pt.report_status, 
        pt.report_feedback,
        pt.source_code_path,
        pt.source_code_status,
        pt.source_code_feedback,
        sup.name as supervisor_name
    FROM students s
    JOIN project_topics pt ON s.id = pt.student_id AND pt.status = 'approved'
    LEFT JOIN supervision sv ON s.id = sv.student_id AND sv.status = 'active'
    LEFT JOIN supervisors sup ON sv.supervisor_id = sup.id
    WHERE s.department = ? AND s.session = ?
    ORDER BY (pt.report_status = 'pending' OR pt.source_code_status = 'pending') DESC, s.name ASC
";
$stmt = $conn->prepare($query);
$stmt->execute([$dept_id, $current_session]);
$submissions = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Counts for the filter buttons (report status; no PDF = not submitted)
$counts = ['all' => count($submissions), 'pending' => 0, 'approved' => 0, 'rejected' => 0, 'not_submitted' => 0];
foreach ($submissions as $sub) {
    $k = !empty($sub['pdf_path']) ? ($sub['report_status'] ?: 'pending') : 'not_submitted';
    if (isset($counts[$k])) $counts[$k]++;
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Project Submissions | <?= PV_COORD_LABEL ?></title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;600;700&display=swap" rel="stylesheet">
    <style>
        :root {
            --primary: var(--fud-green);
            --primary-light: var(--fud-green);
            --success: var(--fud-success);
            --danger: var(--fud-danger);
            --warning: var(--fud-warning);
            --bg-body: #f1f5f9;
            --card-bg: #ffffff;
            --text-main: #1e293b;
            --text-muted: #64748b;
        }

        body { font-family: 'Outfit', sans-serif; background-color: var(--bg-body); color: var(--text-main); margin: 0; padding: 0; }
        .container { max-width: 1200px; margin: 20px auto; padding: 0 20px; }

        .header { background: white; padding: 30px; border-radius: 24px; box-shadow: 0 4px 6px -1px rgba(0,0,0,0.05); margin-bottom: 25px; display: flex; justify-content: space-between; align-items: center; }
        .header h1 { font-size: 24px; font-weight: 700; color: var(--primary); margin: 0; }

        .alert { padding: 15px 25px; border-radius: 12px; margin-bottom: 25px; display: flex; align-items: center; gap: 15px; font-weight: 600; }
        .alert-success { background: #ecfdf5; color: #065f46; border: 1px solid var(--fud-success); }
        .alert-error { background: #fef2f2; color: #991b1b; border: 1px solid var(--fud-danger); }

        .card { background: white; padding: 30px; border-radius: 24px; box-shadow: 0 10px 25px rgba(0,0,0,0.05); }
        
        table { width: 100%; border-collapse: collapse; }
        th { text-align: left; padding: 15px; font-size: 12px; color: var(--text-muted); text-transform: uppercase; border-bottom: 2px solid #f1f5f9; }
        td { padding: 15px; border-bottom: 1px solid #f1f5f9; font-size: 14px; vertical-align: middle; }

        .status-badge { padding: 6px 12px; border-radius: 20px; font-size: 11px; font-weight: 700; text-transform: uppercase; display: inline-flex; align-items: center; gap: 5px; }
        .status-pending { background: #fff7ed; color: #9a3412; }
        .status-approved { background: #ecfdf5; color: #065f46; }
        .status-rejected { background: #fef2f2; color: #991b1b; }
        .status-not_submitted { background: #f3f4f6; color: #4b5563; }

        .btn { padding: 8px 16px; border: none; border-radius: 10px; font-family: inherit; font-size: 13px; font-weight: 600; cursor: pointer; transition: 0.3s; display: inline-flex; align-items: center; gap: 8px; text-decoration: none; justify-content: center; }
        .btn-success { background: var(--success); color: white; }
        .btn-danger { background: var(--danger); color: white; }
        .btn-outline { background: transparent; border: 2px solid var(--primary); color: var(--primary); }
        .btn-outline:hover { background: var(--primary); color: white; }
        
        .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); backdrop-filter: blur(4px); align-items: center; justify-content: center; padding: 20px; box-sizing: border-box; }
        .modal-content { background: white; padding: 30px; border-radius: 20px; width: 100%; max-width: 500px; }
        .modal-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
        .modal-header h2 { font-size: 20px; margin: 0; color: var(--primary); }
        
        textarea { width: 100%; padding: 12px; border: 2px solid #e2e8f0; border-radius: 12px; font-family: inherit; resize: vertical; min-height: 100px; box-sizing: border-box; margin-top: 8px; }
        textarea:focus { border-color: var(--primary-light); outline: none; }

        .file-link { color: var(--primary); text-decoration: none; font-weight: 700; display: inline-flex; align-items: center; gap: 5px; }
        .file-link:hover { text-decoration: underline; }

        /* Batch review */
        .toolbar { display: flex; flex-wrap: wrap; gap: 12px; align-items: center; justify-content: space-between; margin-bottom: 18px; }
        .filters { display: flex; flex-wrap: wrap; gap: 8px; }
        .filter-btn { border: 1px solid #e2e8f0; background: #fff; color: var(--text-main); padding: 7px 14px; border-radius: 999px; font: inherit; font-size: 13px; font-weight: 600; cursor: pointer; }
        .filter-btn .n { display: inline-block; min-width: 18px; margin-left: 4px; padding: 0 6px; border-radius: 999px; background: #f1f5f9; color: var(--text-muted); font-size: 11px; }
        .filter-btn.active { background: var(--fud-green); border-color: var(--fud-green); color: #fff; }
        .filter-btn.active .n { background: rgba(255,255,255,.25); color: #fff; }
        .search { padding: 9px 14px; border: 1px solid #e2e8f0; border-radius: 10px; font: inherit; font-size: 14px; min-width: 240px; }
        .search:focus { outline: none; border-color: var(--fud-green); }
        .col-check { width: 36px; }
        .col-check input { width: 18px; height: 18px; accent-color: var(--fud-green); cursor: pointer; margin: 0; }
        tr.selected td { background: var(--fud-green-soft); }
        .bulk-bar { position: sticky; bottom: 16px; z-index: 50; display: none; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap;
                    margin-top: 18px; padding: 14px 20px; border-radius: 16px; background: var(--fud-green-darker); color: #fff; box-shadow: 0 10px 30px rgba(0,0,0,.25); }
        .bulk-bar.show { display: flex; }
        .bulk-bar .actions { display: flex; gap: 8px; flex-wrap: wrap; }
        .bulk-bar .btn-ghost { background: transparent; color: #fff; border: 1px solid rgba(255,255,255,.5); }
        .hint { font-size: 13px; color: var(--text-muted); margin: 0 0 14px; }
        .no-match { display: none; text-align: center; padding: 30px; color: var(--text-muted); }

        @media (max-width: 900px) {
            .header { flex-direction: column; text-align: center; gap: 20px; }
            .header div:last-child { width: 100%; }
            .btn { width: 100%; }
        }

        @media (max-width: 600px) {
            .container { margin: 10px auto; padding: 0 15px; }
            .card { padding: 15px; }
            table thead { display: none; }
            table, table tbody, table tr, table td { display: block; width: 100%; }
            table tr { margin-bottom: 20px; border: 1px solid #e2e8f0; border-radius: 15px; padding: 15px; }
            table td { border: none; padding: 8px 0; text-align: left !important; position: relative; }
            table td:before { content: attr(data-label); font-weight: 700; color: var(--text-muted); display: block; margin-bottom: 4px; font-size: 11px; text-transform: uppercase; }
            table td.col-check { width: auto; }
            table td.col-check:before { display: inline; margin-right: 8px; }
            .btn-group { flex-direction: column; gap: 10px; }
            .search { min-width: 0; width: 100%; }
            .bulk-bar { bottom: 8px; padding: 12px 14px; }
            .bulk-bar .actions, .bulk-bar .btn { width: 100%; }
        }
    </style>
</head>
<body>
    <?php include_once __DIR__ . '/../includes/header.php'; ?>

    <div class="container">
        <div class="header">
            <div>
                <h1>Project Submissions</h1>
                <p style="color: var(--text-muted);">Departmental review of student final project reports.</p>
            </div>
            <div>
                <a href="index.php" class="btn btn-outline"><i class="fas fa-arrow-left"></i> Dashboard</a>
            </div>
        </div>

        <?php if ($message): ?>
            <div class="alert alert-<?= $status ?>">
                <i class="fas fa-<?= $status === 'success' ? 'check-circle' : 'exclamation-circle' ?>"></i>
                <?= htmlspecialchars((string)$message) ?>
            </div>
        <?php endif; ?>

        <div class="card">
            <?php if (count($submissions) > 0): ?>
                <div class="toolbar">
                    <div class="filters" role="group" aria-label="Filter by report status">
                        <?php foreach (['all' => 'All', 'pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected', 'not_submitted' => 'Not submitted'] as $fk => $fl): ?>
                            <button type="button" class="filter-btn<?= $fk === 'pending' && $counts['pending'] ? ' active' : ($fk === 'all' && !$counts['pending'] ? ' active' : '') ?>" data-filter="<?= $fk ?>">
                                <?= $fl ?><span class="n"><?= $counts[$fk] ?></span>
                            </button>
                        <?php endforeach; ?>
                    </div>
                    <input type="search" class="search" id="subSearch" placeholder="Search name, reg. no., topic or supervisor" aria-label="Search submissions">
                </div>
                <p class="hint"><i class="fas fa-info-circle"></i> Tick the reports you want, or use the box at the top to select every report shown, then approve or reject them together.</p>
                <form method="POST" id="bulkForm"><input type="hidden" name="action" id="bulkAction" value=""><input type="hidden" name="feedback" id="bulkFeedback" value=""></form>
                <table>
                    <thead>
                        <tr>
                            <th class="col-check"><input type="checkbox" id="checkAll" title="Select all reports shown" aria-label="Select all reports shown"></th>
                            <th>Student</th>
                            <th>Topic & Supervisor</th>
                            <th>Report (PDF)</th>
                            <th>Source Code</th>
                            <th style="text-align: right;">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($submissions as $sub): 
                            $rs = !empty($sub['pdf_path']) ? $sub['report_status'] : 'not_submitted';
                            $cs = !empty($sub['source_code_path']) ? $sub['source_code_status'] : 'not_submitted';
                        ?>
                            <tr data-status="<?= $rs ?>" data-search="<?= htmlspecialchars(strtolower($sub['student_name'] . ' ' . $sub['reg_no'] . ' ' . $sub['topic'] . ' ' . ($sub['supervisor_name'] ?? ''))) ?>">
                                <td data-label="Select" class="col-check">
                                    <?php if ($sub['pdf_path']): ?>
                                        <input type="checkbox" class="row-check" form="bulkForm" name="topic_ids[]" value="<?= (int)$sub['topic_id'] ?>" aria-label="Select <?= htmlspecialchars($sub['student_name']) ?>">
                                    <?php endif; ?>
                                </td>
                                <td data-label="Student">
                                    <strong><?= htmlspecialchars($sub['student_name']) ?></strong><br>
                                    <small style="color: var(--text-muted);"><?= htmlspecialchars($sub['reg_no']) ?></small>
                                </td>
                                <td data-label="Topic & Supervisor">
                                    <div style="font-size: 13px; line-height: 1.4;"><?= htmlspecialchars($sub['topic']) ?></div>
                                    <div style="margin-top: 5px; font-size: 12px; color: var(--primary);">
                                        <i class="fas fa-user-tie"></i> <?= htmlspecialchars($sub['supervisor_name'] ?: 'No Supervisor Assigned') ?>
                                    </div>
                                </td>
                                <td data-label="Report (PDF)">
                                    <?php if ($sub['pdf_path']): ?>
                                        <a href="<?= pv_file_url($sub['pdf_path']) ?>" target="_blank" class="file-link" style="color: var(--fud-danger); font-weight: 700; text-decoration: none; display: block; margin-bottom: 5px;">
                                            <i class="fas fa-file-pdf"></i> View PDF
                                        </a>
                                    <?php else: ?>
                                        <span style="color: var(--text-muted); font-style: italic; display: block; margin-bottom: 5px;">Not uploaded</span>
                                    <?php endif; ?>
                                    <span class="status-badge status-<?= $rs ?>">
                                        <i class="fas <?= $rs === 'approved' ? 'check' : ($rs === 'rejected' ? 'times' : ($rs === 'pending' ? 'clock' : 'minus')) ?>"></i>
                                        <?= str_replace('_', ' ', ucfirst($rs)) ?>
                                    </span>
                                </td>
                                <td data-label="Source Code">
                                    <?php if ($sub['source_code_path']): ?>
                                        <?= pv_source_code_html($sub['source_code_path'], 'file-link', 'color: var(--fud-info); font-weight: 700; text-decoration: none; display: block; margin-bottom: 5px;') ?>
                                    <?php else: ?>
                                        <span style="color: var(--text-muted); font-style: italic; display: block; margin-bottom: 5px;">Not uploaded</span>
                                    <?php endif; ?>
                                    <span class="status-badge status-<?= $cs ?>">
                                        <i class="fas <?= $cs === 'approved' ? 'check' : ($cs === 'rejected' ? 'times' : ($cs === 'pending' ? 'clock' : 'minus')) ?>"></i>
                                        <?= str_replace('_', ' ', ucfirst($cs)) ?>
                                    </span>
                                </td>
                                <td data-label="Actions" style="text-align: right;">
                                    <?php if ($sub['pdf_path']): ?>
                                        <div class="btn-group" style="display: flex; gap: 8px; justify-content: flex-end;">
                                            <form method="POST" style="display: inline;">
                                                <input type="hidden" name="topic_id" value="<?= $sub['topic_id'] ?>">
                                                <input type="hidden" name="action" value="approve">
                                                <button type="submit" class="btn btn-success" <?= $sub['report_status'] === 'approved' ? 'disabled style="opacity:0.5; cursor:default;"' : '' ?> onclick="return confirm('Approve this project report?')">
                                                    <i class="fas fa-check"></i> Approve
                                                </button>
                                            </form>
                                            <button type="button" class="btn btn-danger" <?= $sub['report_status'] === 'rejected' ? 'disabled style="opacity:0.5; cursor:default;"' : '' ?> onclick="openRejectModal(<?= (int)$sub['topic_id'] ?>, <?= htmlspecialchars(json_encode($sub['student_name']), ENT_QUOTES) ?>)">
                                                <i class="fas fa-times"></i> Reject
                                            </button>
                                        </div>
                                        <?php if ($sub['report_status'] === 'rejected'): ?>
                                            <div style="margin-top: 5px; font-size: 11px; color: var(--danger);">
                                                <i class="fas fa-info-circle"></i> Rejected: <?= htmlspecialchars($sub['report_feedback']) ?>
                                            </div>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <div class="no-match" id="noMatch">No submissions match this filter.</div>

                <div class="bulk-bar" id="bulkBar" role="region" aria-label="Batch actions">
                    <span><strong id="selCount">0</strong> report(s) selected</span>
                    <div class="actions">
                        <button type="button" class="btn btn-ghost" onclick="clearSelection()"><i class="fas fa-times"></i> Clear</button>
                        <button type="button" class="btn btn-danger" onclick="openBulkReject()"><i class="fas fa-times-circle"></i> Reject selected</button>
                        <button type="button" class="btn btn-success" onclick="bulkApprove()"><i class="fas fa-check-double"></i> Approve selected</button>
                    </div>
                </div>
            <?php else: ?>
                <div style="text-align: center; padding: 60px; color: var(--text-muted);">
                    <i class="fas fa-file-invoice" style="font-size: 48px; margin-bottom: 20px; opacity: 0.3;"></i>
                    <p>No project submissions found for your department in the <?= htmlspecialchars((string)$current_session) ?> session yet.</p>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Reject Modal -->
    <div id="rejectModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2>Reject Submission</h2>
                <i class="fas fa-times" style="cursor: pointer;" onclick="closeRejectModal()"></i>
            </div>
            <p style="font-size: 14px; color: var(--text-muted); margin-bottom: 20px;">
                Rejecting report for: <strong id="studentName"></strong>
            </p>
            <form method="POST">
                <input type="hidden" name="topic_id" id="modalTopicId">
                <input type="hidden" name="action" value="reject">
                <div>
                    <label style="font-size: 13px; font-weight: 600; color: var(--text-muted);">Reason for Rejection / Feedback</label>
                    <textarea name="feedback" placeholder="Explain why the report is being rejected..." required></textarea>
                </div>
                <div style="display: flex; gap: 10px; justify-content: flex-end; margin-top: 20px;">
                    <button type="button" class="btn btn-outline" style="border-color:#e2e8f0; color:#64748b;" onclick="closeRejectModal()">Cancel</button>
                    <button type="submit" class="btn btn-danger">Confirm Rejection</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Batch Reject Modal -->
    <div id="bulkRejectModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2>Reject Selected Reports</h2>
                <i class="fas fa-times" style="cursor: pointer;" onclick="closeBulkReject()"></i>
            </div>
            <p style="font-size: 14px; color: var(--text-muted); margin-bottom: 20px;">
                You are rejecting <strong id="bulkRejectCount">0</strong> report(s). Each student sees the same feedback below and must re-upload.
            </p>
            <div>
                <label for="bulkRejectText" style="font-size: 13px; font-weight: 600; color: var(--text-muted);">Reason for Rejection / Feedback</label>
                <textarea id="bulkRejectText" placeholder="Explain why these reports are being rejected..."></textarea>
            </div>
            <div style="display: flex; gap: 10px; justify-content: flex-end; margin-top: 20px;">
                <button type="button" class="btn btn-outline" style="border-color:#e2e8f0; color:#64748b;" onclick="closeBulkReject()">Cancel</button>
                <button type="button" class="btn btn-danger" onclick="submitBulkReject()">Confirm Rejection</button>
            </div>
        </div>
    </div>

    <script>
        (function () {
            var rows = Array.prototype.slice.call(document.querySelectorAll('tbody tr[data-status]'));
            var checkAll = document.getElementById('checkAll');
            if (!checkAll) return;
            var activeBtn = document.querySelector('.filter-btn.active');
            var filter = activeBtn ? activeBtn.dataset.filter : 'all';
            var search = document.getElementById('subSearch');

            function visibleChecks() {
                return rows.filter(function (r) { return r.style.display !== 'none'; })
                           .map(function (r) { return r.querySelector('.row-check'); })
                           .filter(Boolean);
            }
            function selected() { return Array.prototype.slice.call(document.querySelectorAll('.row-check:checked')); }

            window.refreshBulk = function () {
                var sel = selected();
                rows.forEach(function (r) { var c = r.querySelector('.row-check'); r.classList.toggle('selected', !!(c && c.checked)); });
                document.getElementById('selCount').textContent = sel.length;
                document.getElementById('bulkBar').classList.toggle('show', sel.length > 0);
                var vis = visibleChecks(), on = vis.filter(function (c) { return c.checked; }).length;
                checkAll.checked = vis.length > 0 && on === vis.length;
                checkAll.indeterminate = on > 0 && on < vis.length;
                checkAll.disabled = vis.length === 0;
            };

            function applyFilter() {
                var q = (search.value || '').trim().toLowerCase(), shown = 0;
                rows.forEach(function (r) {
                    var ok = (filter === 'all' || r.dataset.status === filter) && (!q || r.dataset.search.indexOf(q) !== -1);
                    r.style.display = ok ? '' : 'none';
                    if (!ok) { var c = r.querySelector('.row-check'); if (c) c.checked = false; } // never act on hidden rows
                    if (ok) shown++;
                });
                document.getElementById('noMatch').style.display = shown ? 'none' : 'block';
                refreshBulk();
            }

            document.querySelectorAll('.filter-btn').forEach(function (b) {
                b.addEventListener('click', function () {
                    document.querySelectorAll('.filter-btn').forEach(function (x) { x.classList.remove('active'); });
                    b.classList.add('active');
                    filter = b.dataset.filter;
                    applyFilter();
                });
            });
            search.addEventListener('input', applyFilter);
            checkAll.addEventListener('change', function () {
                visibleChecks().forEach(function (c) { c.checked = checkAll.checked; });
                refreshBulk();
            });
            document.querySelectorAll('.row-check').forEach(function (c) { c.addEventListener('change', refreshBulk); });

            window.clearSelection = function () { selected().forEach(function (c) { c.checked = false; }); refreshBulk(); };
            window.bulkApprove = function () {
                var n = selected().length;
                if (!n || !confirm('Approve ' + n + ' selected report(s)?')) return;
                document.getElementById('bulkAction').value = 'bulk_approve';
                document.getElementById('bulkForm').submit();
            };
            window.openBulkReject = function () {
                var n = selected().length;
                if (!n) return;
                document.getElementById('bulkRejectCount').textContent = n;
                document.getElementById('bulkRejectModal').style.display = 'flex';
                document.getElementById('bulkRejectText').focus();
            };
            window.closeBulkReject = function () { document.getElementById('bulkRejectModal').style.display = 'none'; };
            window.submitBulkReject = function () {
                var t = document.getElementById('bulkRejectText').value.trim();
                if (!t) { alert('Please give a reason for the rejection.'); return; }
                document.getElementById('bulkAction').value = 'bulk_reject';
                document.getElementById('bulkFeedback').value = t;
                document.getElementById('bulkForm').submit();
            };

            applyFilter();
        })();

        function openRejectModal(topicId, studentName) {
            document.getElementById('modalTopicId').value = topicId;
            document.getElementById('studentName').innerText = studentName;
            document.getElementById('rejectModal').style.display = 'flex';
        }

        function closeRejectModal() {
            document.getElementById('rejectModal').style.display = 'none';
        }

        window.onclick = function(event) {
            if (event.target == document.getElementById('rejectModal')) {
                closeRejectModal();
            }
            if (event.target == document.getElementById('bulkRejectModal')) {
                closeBulkReject();
            }
        }
    </script>

    <?php include_once __DIR__ . '/../includes/footer.php'; ?>
</body>
</html>
