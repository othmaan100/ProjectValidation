<?php
/**
 * Topic validation page shared by the DPC and the HOD (same rights, same department scope).
 * Included by department_project_coordinator/dpc_topic_validation.php and
 * hod/hod_topic_validation.php, which set $tvp_role ('dpc' or 'hod') first.
 */

include_once __DIR__ . '/auth.php';
include_once __DIR__ . '/database.php';
include_once __DIR__ . '/config.php';
include_once __DIR__ . '/functions.php';
include_once __DIR__ . '/topic_validation.php';
include_once __DIR__ . '/topic_workflow.php';

if (!isset($tvp_role) || $_SESSION['role'] !== $tvp_role) {
    header("Location: " . PROJECT_ROOT);
    exit();
}

const TVP_BULK_SECONDS = 20;   // "Validate all" stops after this long; click again to continue

$actor = tw_actor($conn);
$dept_id = $actor['department'];
$schema_ready = tv_schema_ready($conn);

$page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$limit = 10;
$offset = ($page - 1) * $limit;
$search = isset($_GET['search']) ? trim($_GET['search']) : '';
$self = basename($_SERVER['PHP_SELF']);
$back = $self . '?' . http_build_query(array_filter(['page' => $page > 1 ? $page : null, 'search' => $search ?: null]));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Pre-approval check (AJAX): word and stored-meaning matching only, no paid AI call
    if (($_POST['action'] ?? '') === 'check_similarity_ajax') {
        while (ob_get_level()) {
            ob_end_clean();
        }
        header('Content-Type: application/json');
        $topic_id = (int)($_POST['topic_id'] ?? 0);
        if (!tw_can_view($conn, $topic_id)) {
            echo json_encode(['status' => 'error', 'message' => 'This topic is not in your department.']);
            exit();
        }
        try {
            echo json_encode(tv_validate_quick($conn, $topic_id));
        } catch (Exception $e) {
            echo json_encode(['status' => 'error', 'message' => safe_error($e)]);
        }
        exit();
    }

    if (!isset($_POST['csrf_token']) || !verify_csrf_token($_POST['csrf_token'])) {
        $_SESSION['error'] = "Your session expired or the request was invalid. Please try again.";
        header("Location: " . $back);
        exit();
    }

    $topic_id = (int)($_POST['topic_id'] ?? 0);
    if (isset($_POST['validate_topic'])) {
        if (!tw_can_view($conn, $topic_id)) {
            $_SESSION['error'] = 'This topic is not in your department.';
        } else {
            $r = tv_validate($conn, $topic_id);
            if (!$schema_ready && $r['status'] === 'ok') {
                $_SESSION['tv_unsaved_results'][$topic_id] = $r;
            }
        }
    } elseif (isset($_POST['validate_all_pending'])) {
        @set_time_limit(TVP_BULK_SECONDS + 40);
        $stmt = $conn->prepare("SELECT pt.id, pt.topic FROM project_topics pt JOIN students s ON s.id = pt.student_id
                                WHERE pt.status = 'pending' AND s.department = ? AND s.session = ? ORDER BY pt.id");
        $stmt->execute([$dept_id, $current_session]);
        $pending = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        // Skip topics that already have a saved result for their current wording
        $todo = array_diff_key($pending, tv_latest_results($conn, $pending));
        // One batched embedding request for all of them, instead of one per topic
        $texts = [];
        foreach ($todo as $t) {
            $texts[tv_text_hash($t)] = $t;
        }
        tv_embeddings($conn, $texts);
        $start = microtime(true);
        $done = 0;
        foreach (array_keys($todo) as $tid) {
            if (microtime(true) - $start > TVP_BULK_SECONDS) {
                break;
            }
            $r = tv_validate($conn, (int)$tid);
            if (!$schema_ready && $r['status'] === 'ok') {
                $_SESSION['tv_unsaved_results'][$tid] = $r;
            }
            $done++;
        }
        $left = count($todo) - $done;
        $_SESSION['success'] = $todo
            ? "Checked $done pending topic(s)." . ($left > 0 ? " $left still to check: click \"Validate all\" again to continue." : '')
            : 'All pending topics in this session already have an up-to-date check.';
    } elseif (isset($_POST['approve_topic'])) {
        $r = tw_approve($conn, $topic_id, $_POST['approval_note'] ?? '');
        $_SESSION[$r['ok'] ? 'success' : 'error'] = $r['message'];
    } elseif (isset($_POST['reject_topic'])) {
        $r = tw_reject($conn, $topic_id, $_POST['rejection_reason'] ?? '');
        $_SESSION[$r['ok'] ? 'success' : 'error'] = $r['message'];
    } elseif (isset($_POST['update_topic'])) {
        $r = tw_edit($conn, $topic_id, $_POST['new_topic'] ?? '');
        $_SESSION[$r['ok'] ? 'success' : 'error'] = $r['message'];
    }
    header("Location: " . $back);
    exit();
}

// Students of this department and session who have topics
$where = "s.department = :dept AND s.session = :session";
if ($search) {
    $where .= " AND (s.name LIKE :search OR s.reg_no LIKE :search OR pt.topic LIKE :search)";
}
$countStmt = $conn->prepare("SELECT COUNT(DISTINCT s.id) FROM students s JOIN project_topics pt ON s.id = pt.student_id WHERE $where");
$countStmt->bindValue(':dept', $dept_id);
$countStmt->bindValue(':session', $current_session);
if ($search) {
    $countStmt->bindValue(':search', "%$search%");
}
$countStmt->execute();
$totalPages = (int)ceil($countStmt->fetchColumn() / $limit);

$stmt = $conn->prepare("SELECT DISTINCT s.id, s.reg_no, s.name AS student_name FROM students s JOIN project_topics pt ON s.id = pt.student_id
                        WHERE $where ORDER BY s.name ASC LIMIT :limit OFFSET :offset");
$stmt->bindValue(':dept', $dept_id);
$stmt->bindValue(':session', $current_session);
if ($search) {
    $stmt->bindValue(':search', "%$search%");
}
$stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();
$students = $stmt->fetchAll(PDO::FETCH_ASSOC);

$all_topics = $supervisors = $results = $approvals = [];
if ($students) {
    $ids = array_column($students, 'id');
    $in = implode(',', array_fill(0, count($ids), '?'));
    $topicStmt = $conn->prepare("SELECT student_id, id, topic, status FROM project_topics WHERE student_id IN ($in) ORDER BY id ASC");
    $topicStmt->execute($ids);
    $all_topics = $topicStmt->fetchAll(PDO::FETCH_GROUP | PDO::FETCH_ASSOC);

    $supStmt = $conn->prepare("SELECT sp.student_id, GROUP_CONCAT(u.name SEPARATOR ', ') FROM supervision sp JOIN users u ON u.id = sp.supervisor_id
                               WHERE sp.status = 'active' AND sp.student_id IN ($in) GROUP BY sp.student_id");
    $supStmt->execute($ids);
    $supervisors = $supStmt->fetchAll(PDO::FETCH_KEY_PAIR);

    $texts = [];
    foreach ($all_topics as $list) {
        foreach ($list as $t) {
            $texts[$t['id']] = $t['topic'];
        }
    }
    $results = tv_latest_results($conn, $texts);
    foreach ($_SESSION['tv_unsaved_results'] ?? [] as $tid => $r) {
        if (isset($texts[$tid]) && !isset($results[$tid])) {
            $results[$tid] = $r;
        }
    }
    $approvals = tw_approval_info($conn, array_keys($texts));
}

$ai_note = '';
if ($schema_ready) {
    $set = tv_settings($conn);
    $used = (int)$conn->query("SELECT COUNT(*) FROM ai_usage_log WHERE kind = 'judge' AND created_at >= CURDATE()")->fetchColumn();
    $ai_note = $set['ai_enabled'] ? "AI reviews used today (whole system): $used of " . $set['ai_daily_limit'] : 'AI reviews are turned off; checks use word and meaning matching only.';
}
$role_title = $tvp_role === 'hod' ? 'HOD' : 'DPC';
$e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Topic Validation Queue - <?= $role_title ?></title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root { --primary: var(--fud-green); --secondary: var(--fud-green-dark); --success: var(--fud-success); --danger: var(--fud-danger); --info: var(--fud-info); --glass: rgba(255, 255, 255, 0.95); }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: 'Segoe UI', sans-serif; background: linear-gradient(135deg, var(--fud-green) 0%, var(--fud-green-dark) 100%); min-height: 100vh; padding-bottom: 50px; }
        .page-container { max-width: 1400px; margin: 0 auto; padding: 20px; }
        .header-card { background: var(--glass); padding: 30px; border-radius: 20px; box-shadow: 0 10px 30px rgba(0,0,0,0.2); margin-bottom: 30px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 20px; }
        .header-card h1 { color: var(--primary); font-size: 28px; }
        .main-card { background: var(--glass); padding: 30px; border-radius: 20px; box-shadow: 0 10px 30px rgba(0,0,0,0.2); }
        .search-container { display: flex; gap: 10px; margin-bottom: 25px; }
        .search-input { flex: 1; padding: 14px; border: 2px solid #eee; border-radius: 12px; outline: none; transition: 0.3s; }
        .search-input:focus { border-color: var(--primary); }
        table { width: 100%; border-collapse: collapse; background: white; border-radius: 15px; overflow: hidden; }
        th { background: var(--fud-green-soft); padding: 18px; text-align: left; color: #747d8c; font-size: 13px; text-transform: uppercase; }
        td { padding: 20px; border-bottom: 1px solid #eee; vertical-align: top; }
        .student-box { border-bottom: 2px solid #f1f2f6; padding-bottom: 10px; margin-bottom: 10px; }
        .student-name { font-weight: 700; color: #2d3436; font-size: 16px; display: block; }
        .student-reg { color: var(--primary); font-size: 12px; font-weight: 600; }
        .topic-row { display: grid; grid-template-columns: 1fr 140px 180px; gap: 20px; padding: 15px; background: #fbfbfc; border-radius: 12px; margin-top: 10px; border-left: 5px solid #dcdde1; transition: 0.2s; }
        .topic-row:hover { background: #f1f2f6; }
        .topic-row.approved { border-left-color: var(--success); background: #f0fff4; }
        .topic-row.rejected { border-left-color: var(--danger); background: #fff5f5; opacity: 0.8; }
        .topic-row.pending { border-left-color: var(--info); }
        .topic-content { display: flex; flex-direction: column; gap: 8px; }
        .topic-text { font-style: italic; color: #2f3640; line-height: 1.4; }
        .ai-box { background: #fffdf3; padding: 10px; border-radius: 8px; font-size: 12px; border-left: 3px solid #ffca28; color: #374151; margin-top: 5px; }
        .btn-sm { padding: 6px 12px; border-radius: 8px; font-size: 12px; cursor: pointer; border: none; transition: 0.2s; color: white; display: inline-flex; align-items: center; gap: 5px; }
        .btn-check { background: var(--info); }
        .btn-approve { background: var(--success); }
        .btn-reject { background: var(--danger); }
        .status-badge { font-size: 10px; font-weight: 700; text-transform: uppercase; padding: 4px 10px; border-radius: 12px; display: inline-block; }
        .badge-pending { background: #fff3e0; color: #ef6c00; }
        .badge-approved { background: #e8f5e9; color: #2e7d32; }
        .badge-rejected { background: #ffebee; color: #c62828; }
        .notice { padding: 15px; border-radius: 12px; margin-bottom: 20px; }
        .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); align-items: center; justify-content: center; }
        .modal-content { background: white; padding: 30px; border-radius: 15px; width: 100%; max-width: 600px; box-shadow: 0 10px 25px rgba(0,0,0,0.2); border-top: 5px solid var(--primary); }
        .modal-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
        .modal-header h2 { margin: 0; font-size: 20px; color: #2d3436; }
        .close-modal { font-size: 24px; cursor: pointer; color: #999; }
        .match-item { background: #fff5f5; border: 1px solid #feb2b2; padding: 10px; border-radius: 8px; margin-top: 10px; text-align: left; }
        .match-score { color: var(--danger); font-weight: bold; }
        .modal-footer { display: flex; justify-content: flex-end; gap: 10px; margin-top: 20px; }
        .btn { padding: 10px 20px; border: none; border-radius: 8px; font-weight: 600; cursor: pointer; transition: 0.3s; color: white; }
        .btn-cancel { background: #6c757d; }
        textarea.field { width: 100%; padding: 10px; border-radius: 8px; border: 1px solid #ccc; font-family: inherit; }
        label.field-label { display: block; margin-bottom: 5px; color: #2d3436; font-weight: 600; }
    </style>
</head>
<body>
    <?php include_once __DIR__ . '/header.php'; ?>
    </div> <!-- Close header container -->

    <div class="page-container">
        <?= csrf_field() ?>

        <?php if (!$schema_ready): ?>
            <div class="notice" style="background:#fff8e1;color:#8d6e00;border-left:5px solid #ffb300;">
                <i class="fas fa-database"></i> The database upgrade for the improved topic checks has not been run yet. Approving and rejecting work,
                but meaning comparison, AI review, saved results and the approval record are off until the Super Admin runs <strong>Database Upgrade</strong>.
            </div>
        <?php endif; ?>
        <?php if (isset($_SESSION['success'])): ?>
            <div class="notice" style="background:#e8f5e9;color:#2e7d32;border-left:5px solid #2e7d32;">
                <i class="fas fa-check-circle"></i> <?= $e($_SESSION['success']); unset($_SESSION['success']); ?>
            </div>
        <?php endif; ?>
        <?php if (isset($_SESSION['error'])): ?>
            <div class="notice" style="background:#fff5f5;color:#c62828;border-left:5px solid #c62828;">
                <i class="fas fa-times-circle"></i> <?= $e($_SESSION['error']); unset($_SESSION['error']); ?>
            </div>
        <?php endif; ?>

        <div class="header-card">
            <div>
                <h1><i class="fas fa-layer-group"></i> Grouped Topic Validation</h1>
                <p style="color: #636e72; margin-top: 5px;">Each topic is checked against topics already approved in your department (this and previous sessions) and the faculty's past-project archive.</p>
                <?php if ($ai_note): ?><p style="color:#9aa0a6;font-size:12px;margin-top:4px;"><i class="fas fa-coins"></i> <?= $e($ai_note) ?></p><?php endif; ?>
            </div>
            <form method="POST">
                <?= csrf_field() ?>
                <button type="submit" name="validate_all_pending" class="btn" style="background: var(--primary); color:white; padding: 12px 24px; border-radius: 15px;">
                    <i class="fas fa-robot"></i> Validate All Pending (this session)
                </button>
            </form>
        </div>

        <div class="main-card">
            <form method="GET" class="search-container">
                <input type="text" name="search" class="search-input" placeholder="Search students or topics..." value="<?= $e($search) ?>">
                <button type="submit" class="btn" style="background: var(--fud-green); color:white;"><i class="fas fa-search"></i> Search</button>
            </form>

            <table>
                <thead>
                    <tr>
                        <th style="width: 250px;">Student Information</th>
                        <th>Project Proposals</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($students)): ?>
                        <tr><td colspan="2" style="text-align:center; padding: 60px; color: #636e72;">No student topics found.</td></tr>
                    <?php else: ?>
                        <?php foreach ($students as $s):
                            $st_topics = $all_topics[$s['id']] ?? [];
                            $hasApproved = (bool)array_filter($st_topics, fn($tp) => $tp['status'] === 'approved');
                            $display_topics = $hasApproved ? array_filter($st_topics, fn($tp) => $tp['status'] === 'approved') : $st_topics;
                        ?>
                        <tr>
                            <td>
                                <div class="student-box">
                                    <span class="student-name"><?= $e($s['student_name']) ?></span>
                                    <span class="student-reg"><code><?= $e($s['reg_no']) ?></code></span>
                                </div>
                                <div style="font-size: 11px; color:#7f8c8d;">
                                    Total Topics: <?= count($st_topics) ?><br>
                                    Supervisor: <?= isset($supervisors[$s['id']]) ? $e($supervisors[$s['id']]) : '<em>not assigned</em>' ?>
                                </div>
                            </td>
                            <td>
                                <?php foreach ($display_topics as $idx => $t): $tid = (int)$t['id']; ?>
                                    <div class="topic-row <?= $e($t['status']) ?>">
                                        <div class="topic-content">
                                            <span style="font-weight: 700; color: #7f8c8d; font-size: 11px;">PROPOSAL #<?= $idx + 1 ?></span>
                                            <span class="topic-text">"<?= $e($t['topic']) ?>"</span>
                                            <?= tw_render_approval($approvals[$tid] ?? null) ?>
                                            <?php if (isset($results[$tid])): ?>
                                                <div class="ai-box"><?= tv_render_result($results[$tid]) ?></div>
                                            <?php endif; ?>
                                        </div>
                                        <div style="text-align: center;">
                                            <span class="status-badge badge-<?= $e($t['status']) ?>"><?= $e($t['status']) ?></span>
                                        </div>
                                        <div style="display: flex; gap: 5px; justify-content: flex-end; align-items: start; flex-wrap: wrap;">
                                            <?php if ($t['status'] === 'pending'): ?>
                                                <button type="button" onclick='openEditModal(<?= $tid ?>, <?= $e(json_encode($t['topic'])) ?>, false)' class="btn-sm" style="background: var(--primary);" title="Edit Topic"><i class="fas fa-edit"></i></button>
                                                <form method="POST" style="display: inline;">
                                                    <?= csrf_field() ?>
                                                    <input type="hidden" name="topic_id" value="<?= $tid ?>">
                                                    <button type="submit" name="validate_topic" class="btn-sm btn-check" title="Check for duplicates"><i class="fas fa-shield-alt"></i></button>
                                                </form>
                                                <button type="button" onclick="handleApprove(event, <?= $tid ?>)" class="btn-sm btn-approve" title="Approve"><i class="fas fa-check"></i></button>
                                                <button type="button" onclick="openRejectModal(<?= $tid ?>)" class="btn-sm btn-reject" title="Reject"><i class="fas fa-times"></i></button>
                                            <?php elseif ($t['status'] === 'approved'): ?>
                                                <button type="button" onclick='openEditModal(<?= $tid ?>, <?= $e(json_encode($t['topic'])) ?>, true)' class="btn-sm" style="background: var(--primary);" title="Edit Topic"><i class="fas fa-edit"></i></button>
                                                <i class="fas fa-check-double" style="color: var(--success); font-size: 20px;" title="Selected Project"></i>
                                            <?php else: ?>
                                                <small style="color: #bdc3c7; font-weight: 700; margin-left: 5px;">ARCHIVED</small>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>

            <?php if ($totalPages > 1): ?>
                <div style="display: flex; justify-content: center; gap: 8px; margin-top: 30px; flex-wrap: wrap;">
                    <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                        <a href="?page=<?= $i ?><?= $search ? "&search=" . urlencode($search) : "" ?>"
                           style="padding: 10px 16px; border-radius: 12px; text-decoration: none; font-weight: 600; <?= $i == $page ? 'background: var(--primary); color: white;' : 'background: white; color: var(--primary); border: 1px solid #eee;' ?>">
                            <?= $i ?>
                        </a>
                    <?php endfor; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <?php include_once __DIR__ . '/footer.php'; ?>

    <!-- Approve modal: similarity warning (if any) + optional note -->
    <div id="approveModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2 id="approve-title"><i class="fas fa-check-circle"></i> Approve Topic</h2>
                <span class="close-modal" onclick="closeModal('approveModal')">&times;</span>
            </div>
            <div id="match-results"></div>
            <form method="POST" id="approve-form">
                <?= csrf_field() ?>
                <input type="hidden" name="approve_topic" value="1">
                <input type="hidden" name="topic_id" id="approve_topic_id" value="">
                <p style="color:#636e72;margin:15px 0 10px;">Approving this topic rejects the student's other pending proposals.</p>
                <label class="field-label" for="approval_note">Note (optional)</label>
                <textarea name="approval_note" id="approval_note" rows="2" maxlength="1000" class="field" placeholder="e.g. Approved at the proposal panel on 12 January"></textarea>
                <div class="modal-footer">
                    <button type="button" class="btn btn-cancel" onclick="closeModal('approveModal')">Cancel</button>
                    <button type="submit" class="btn btn-approve" id="approve-submit">Approve</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Reject modal -->
    <div id="rejectModal" class="modal">
        <div class="modal-content" style="border-top-color: var(--danger);">
            <div class="modal-header">
                <h2><i class="fas fa-times-circle"></i> Reject Topic</h2>
                <span class="close-modal" onclick="closeModal('rejectModal')">&times;</span>
            </div>
            <form method="POST">
                <?= csrf_field() ?>
                <input type="hidden" name="reject_topic" value="1">
                <input type="hidden" name="topic_id" id="reject_topic_id" value="">
                <label class="field-label" for="rejection_reason">Reason (sent to the student)</label>
                <textarea name="rejection_reason" id="rejection_reason" rows="3" maxlength="1000" class="field" placeholder="e.g. Too similar to a project approved in 2023/2024"></textarea>
                <div class="modal-footer">
                    <button type="button" class="btn btn-cancel" onclick="closeModal('rejectModal')">Cancel</button>
                    <button type="submit" class="btn btn-reject">Reject</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Edit modal -->
    <div id="editTopicModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2><i class="fas fa-edit"></i> Edit Topic</h2>
                <span class="close-modal" onclick="closeModal('editTopicModal')">&times;</span>
            </div>
            <form method="POST">
                <?= csrf_field() ?>
                <input type="hidden" name="update_topic" value="1">
                <input type="hidden" name="topic_id" id="edit_topic_id" value="">
                <p id="edit-warning" style="display:none;color:#8d6e00;margin-bottom:10px;"><i class="fas fa-info-circle"></i> This topic is approved and stays approved after editing. The old wording is kept in the topic's history.</p>
                <label class="field-label" for="edit_topic_text">Topic Text</label>
                <textarea name="new_topic" id="edit_topic_text" rows="4" maxlength="500" class="field"></textarea>
                <div class="modal-footer">
                    <button type="button" class="btn btn-cancel" onclick="closeModal('editTopicModal')">Cancel</button>
                    <button type="submit" class="btn btn-approve" style="background: var(--primary);">Save Changes</button>
                </div>
            </form>
        </div>
    </div>

    <script>
        function el(tag, text, style) {
            const n = document.createElement(tag);
            if (text !== undefined) n.textContent = text;
            if (style) n.style.cssText = style;
            return n;
        }

        async function handleApprove(event, topicId) {
            const btn = event.currentTarget;
            btn.disabled = true;
            const box = document.getElementById('match-results');
            box.replaceChildren();
            let warning = false;
            try {
                const fd = new FormData();
                fd.append('action', 'check_similarity_ajax');
                fd.append('topic_id', topicId);
                fd.append('csrf_token', document.querySelector('input[name="csrf_token"]').value);
                const res = await fetch(window.location.href, { method: 'POST', body: fd });
                const result = await res.json();
                if (result.status === 'match') {
                    warning = true;
                    box.appendChild(el('strong', 'Similar projects found - review before approving:', 'color:#c62828'));
                    result.matches.forEach(m => {
                        const item = el('div'); item.className = 'match-item';
                        const sc = el('div', m.score + '% similar - ' + m.note); sc.className = 'match-score';
                        item.append(sc, el('div', m.topic, 'font-weight:600;color:#2d3436'), el('div', m.source, 'font-size:11px;color:#64748b;margin-top:4px'));
                        box.appendChild(item);
                    });
                } else if (result.status === 'error') {
                    box.appendChild(el('div', 'The duplicate check failed: ' + result.message, 'color:#c62828'));
                } else {
                    box.appendChild(el('div', 'No similar approved or archived project was found.', 'color:#2e7d32'));
                }
            } catch (err) {
                box.appendChild(el('div', 'The duplicate check could not be run. You can still approve manually.', 'color:#c62828'));
            } finally {
                btn.disabled = false;
            }
            document.getElementById('approve_topic_id').value = topicId;
            document.getElementById('approve-submit').textContent = warning ? 'Approve anyway' : 'Approve';
            document.getElementById('approve-submit').style.background = warning ? 'var(--danger)' : 'var(--success)';
            document.getElementById('approveModal').style.display = 'flex';
        }

        function openRejectModal(topicId) {
            document.getElementById('reject_topic_id').value = topicId;
            document.getElementById('rejectModal').style.display = 'flex';
        }

        function openEditModal(topicId, text, approved) {
            document.getElementById('edit_topic_id').value = topicId;
            document.getElementById('edit_topic_text').value = text;
            document.getElementById('edit-warning').style.display = approved ? 'block' : 'none';
            document.getElementById('editTopicModal').style.display = 'flex';
        }

        function closeModal(id) { document.getElementById(id).style.display = 'none'; }

        window.onclick = function (event) {
            ['approveModal', 'rejectModal', 'editTopicModal'].forEach(id => { if (event.target === document.getElementById(id)) closeModal(id); });
        };
    </script>
</body>
</html>
