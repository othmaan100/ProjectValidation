<?php
include_once __DIR__ . '/../includes/auth.php';
include_once __DIR__ . '/../includes/database.php';
include_once __DIR__ . '/../includes/config.php';
include_once __DIR__ . '/../includes/functions.php';
include_once __DIR__ . '/../includes/topic_validation.php';
include_once __DIR__ . '/../includes/topic_workflow.php';

$supervisor_id = (int)$_SESSION['user_id'];
$message = '';
$message_ok = true;

if ($_SESSION['role'] !== 'sup') {
    header("Location: " . PROJECT_ROOT);
    exit();
}

$schema_ready = tv_schema_ready($conn);
// Current-session students by default; ?view=previous lists closed sessions, read-only
$view_previous = ($_GET['view'] ?? '') === 'previous';

// Handle Topic Actions. Every action checks, from the topic itself, that the student is
// actively assigned to this supervisor (see includes/topic_workflow.php).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    // Pre-approval check (AJAX): word and stored-meaning matching only, no paid AI call
    if ($_POST['action'] === 'check_similarity_ajax') {
        while (ob_get_level()) ob_end_clean();
        header('Content-Type: application/json');
        $topic_id = intval($_POST['topic_id'] ?? 0);
        if (!tw_can_view($conn, $topic_id)) {
            echo json_encode(['status' => 'error', 'message' => 'Access denied: this student is not assigned to you.']);
            exit();
        }
        try {
            echo json_encode(tv_validate_quick($conn, $topic_id));
        } catch (Exception $e) {
            echo json_encode(['status' => 'error', 'message' => 'Server Error: ' . safe_error($e)]);
        }
        exit();
    }

    if (!isset($_POST['csrf_token']) || !verify_csrf_token($_POST['csrf_token'])) {
        $r = ['ok' => false, 'message' => "Your session expired or the request was invalid. Please try again."];
    } else {
        $topic_id = intval($_POST['topic_id'] ?? 0);
        switch ($_POST['action']) {
            case 'approve':
                $r = tw_approve($conn, $topic_id, $_POST['approval_note'] ?? '');
                break;
            case 'reject':
                $r = tw_reject($conn, $topic_id, $_POST['rejection_reason'] ?? '');
                break;
            case 'reject_all':
                $student_id = intval($_POST['student_id'] ?? 0);
                $own = $conn->prepare("SELECT 1 FROM supervision WHERE supervisor_id = ? AND student_id = ? AND status = 'active'");
                $own->execute([$supervisor_id, $student_id]);
                $r = $own->fetchColumn()
                    ? tw_reject_all_pending($conn, $student_id, $_POST['rejection_reason'] ?? '')
                    : ['ok' => false, 'message' => 'Access denied. This student is not assigned to you.'];
                break;
            case 'edit_topic':
                $r = tw_edit($conn, $topic_id, $_POST['new_topic'] ?? '');
                break;
            case 'validate_topic':
                if (!tw_can_view($conn, $topic_id)) {
                    $r = ['ok' => false, 'message' => 'Access denied. This student is not assigned to you.'];
                } else {
                    $res = tv_validate($conn, $topic_id);
                    if (!$schema_ready && $res['status'] === 'ok') {
                        $_SESSION['tv_unsaved_results'][$topic_id] = $res;
                    }
                    $r = ['ok' => true, 'message' => 'Duplicate check finished. The result is shown under the topic.'];
                }
                break;
            default:
                $r = ['ok' => false, 'message' => 'Unknown action.'];
        }
    }
    $_SESSION['sup_tv_flash'] = $r;
    header('Location: sup_topic_validation.php');
    exit();
}
if (isset($_SESSION['sup_tv_flash'])) {
    $message = $_SESSION['sup_tv_flash']['message'];
    $message_ok = $_SESSION['sup_tv_flash']['ok'];
    unset($_SESSION['sup_tv_flash']);
}

// Fetch Students and their Topics
$stmt = $conn->prepare("
    SELECT s.id as stu_id, s.name as stu_name, s.reg_no, s.session as stu_session,
           p.id as topic_id, p.topic, p.status
    FROM students s
    JOIN supervision sp ON s.id = sp.student_id
    JOIN project_topics p ON s.id = p.student_id
    WHERE sp.supervisor_id = ? AND sp.status = 'active' AND s.session " . ($view_previous ? '<>' : '=') . " ?
    ORDER BY s.name, p.id
");
$stmt->execute([$supervisor_id, $current_session]);
$data = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Process into grouped array
$students = [];
$texts = [];
foreach ($data as $row) {
    if (!isset($students[$row['stu_id']])) {
        $students[$row['stu_id']] = [
            'name' => $row['stu_name'],
            'reg_no' => $row['reg_no'],
            'session' => $row['stu_session'],
            'topics' => []
        ];
    }
    $students[$row['stu_id']]['topics'][] = [
        'id' => (int)$row['topic_id'],
        'title' => $row['topic'],
        'status' => $row['status']
    ];
    $texts[$row['topic_id']] = $row['topic'];
}
$results = tv_latest_results($conn, $texts);
foreach ($_SESSION['tv_unsaved_results'] ?? [] as $tid => $res) {
    if (isset($texts[$tid]) && !isset($results[$tid])) $results[$tid] = $res;
}
$approvals = tw_approval_info($conn, array_keys($texts));
$e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
?>
<?php include_once __DIR__ . '/../includes/header.php'; ?>
<style>
    :root { --primary: var(--fud-green); --success: var(--fud-success); --danger: var(--fud-danger); --warning: var(--fud-gold); --glass: rgba(255, 255, 255, 0.95); }
    body { font-family: 'Segoe UI', sans-serif; background: #f8f9fc; margin: 0; color: #2d3436; }
    .page-container { max-width: 1200px; margin: 0 auto; padding: 30px 20px; }

    .header-section { margin-bottom: 30px; display: flex; justify-content: space-between; align-items: center; }
    .header-section h1 { font-size: 28px; color: var(--fud-green-darker); }

    .student-card { background: white; border-radius: 15px; box-shadow: 0 4px 15px rgba(0,0,0,0.05); margin-bottom: 25px; overflow: hidden; }
    .student-header { background: #f8f9fa; padding: 20px; border-bottom: 1px solid #eee; display: flex; justify-content: space-between; align-items: center; }
    .student-info h3 { margin: 0; font-size: 18px; color: var(--primary); }
    .student-info p { margin: 5px 0 0; font-size: 13px; color: #636e72; font-weight: 600; }

    .topics-list { padding: 20px; }
    .topic-row {
        display: flex; justify-content: space-between; align-items: center;
        padding: 15px; border: 1px solid #f1f2f6; border-radius: 10px; margin-bottom: 10px;
        transition: 0.3s; flex-wrap: wrap;
    }
    .topic-row:hover { background: #fcfdfe; border-color: var(--primary); }
    .topic-content { flex: 1; min-width: 300px; margin-right: 20px; }
    .topic-title { font-size: 15px; font-weight: 500; }
    .topic-status { margin-top: 5px; display: flex; align-items: center; gap: 10px; }
    .ai-result { background: #fffdf3; color: #374151; padding: 8px 12px; border-radius: 8px; font-size: 12px; margin-top: 10px; border-left: 4px solid #ffca28; width: 100%; box-sizing: border-box; }

    .status-pill { padding: 4px 10px; border-radius: 20px; font-size: 10px; font-weight: 700; text-transform: uppercase; }
    .status-pending { background: #fff8e1; color: #ff8f00; }
    .status-approved { background: #e8f5e9; color: #2e7d32; }
    .status-rejected { background: #ffebee; color: #c62828; }

    .btn { padding: 8px 16px; border: none; border-radius: 8px; font-weight: 600; cursor: pointer; transition: 0.3s; font-size: 12px; display: inline-flex; align-items: center; gap: 5px; text-decoration: none; }
    .btn-approve { background: var(--success); color: white; }
    .btn-reject { background: var(--danger); color: white; }
    .btn-edit { background: #e9ecef; color: #495057; }
    .btn-validate { background: #e0f2f1; color: #00897b; }
    .btn-back { background: #6c757d; color: white; }
    .btn:hover { opacity: 0.9; transform: translateY(-1px); }

    /* Modal Styles */
    .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); align-items: center; justify-content: center; }
    .modal-content { background: white; padding: 30px; border-radius: 15px; width: 100%; max-width: 500px; box-shadow: 0 10px 25px rgba(0,0,0,0.2); }
    .modal-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
    .modal-header h2 { margin: 0; font-size: 20px; color: var(--primary); }
    .close-modal { font-size: 24px; cursor: pointer; color: #999; }
    .form-group { margin-bottom: 15px; }
    .form-group label { display: block; margin-bottom: 5px; font-weight: 600; }
    .form-control { width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 8px; font-family: inherit; box-sizing: border-box; }
    .modal-footer { display: flex; justify-content: flex-end; gap: 10px; margin-top: 20px; }
    .alert { padding: 15px; border-radius: 10px; background: #e8f5e9; color: #2e7d32; margin-bottom: 25px; border: 1px solid #c8e6c9; }
    .alert-error { background: #ffebee; color: #c62828; border-color: #ffcdd2; }
    .alert-warn { background: #fff8e1; color: #8d6e00; border-color: #ffe082; }

    .empty-state { text-align: center; padding: 60px; color: #636e72; background: white; border-radius: 15px; }
    .empty-state i { font-size: 50px; color: #dfe6e9; margin-bottom: 20px; }

    /* Similarity Modal */
    .match-item { background: #fff5f5; border: 1px solid #feb2b2; padding: 10px; border-radius: 8px; margin-top: 10px; }
    .match-score { color: var(--danger); font-weight: bold; }
</style>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<div class="page-container">
        <?= csrf_field() ?>
        <div class="header-section">
            <div>
                <h1><i class="fas fa-check-circle"></i> Topic Validation</h1>
                <p>Review and validate project proposals from your allocated students.</p>
            </div>
            <div style="display:flex;gap:8px;flex-wrap:wrap;">
                <?php if ($view_previous): ?>
                    <a href="sup_topic_validation.php" class="btn btn-edit"><i class="fas fa-arrow-left"></i> Current session</a>
                <?php else: ?>
                    <a href="sup_topic_validation.php?view=previous" class="btn btn-edit"><i class="fas fa-clock-rotate-left"></i> Previous sessions</a>
                <?php endif; ?>
                <a href="sup_dashboard.php" class="btn btn-back"><i class="fas fa-arrow-left"></i> Back to Dashboard</a>
            </div>
        </div>

        <?php if ($message): ?>
            <div class="alert <?= $message_ok ? '' : 'alert-error' ?>"><i class="fas fa-<?= $message_ok ? 'check' : 'times' ?>-circle"></i> <?= $e($message) ?></div>
        <?php endif; ?>
        <?php if ($view_previous): ?>
            <div class="alert alert-warn"><i class="fas fa-lock"></i> Students of closed sessions (any session other than <?= $e($current_session) ?>). Read-only: topics can be viewed but not approved, rejected or edited.</div>
        <?php endif; ?>
        <?php if (!$schema_ready): ?>
            <div class="alert alert-warn"><i class="fas fa-database"></i> The database upgrade for the improved topic checks has not been run yet, so checks use word matching only and results are not saved. Ask the Super Admin to run <strong>Database Upgrade</strong>.</div>
        <?php endif; ?>
        <p style="color:#636e72;font-size:13px;margin:-10px 0 20px;">Topics are checked against topics already approved in your department (this and previous sessions) and the faculty's past-project archive. The Project Coordinator or HOD may also approve topics, for example after a proposal panel.</p>

        <?php if (empty($students)): ?>
            <div class="empty-state">
                <i class="fas fa-tasks"></i>
                <h2>No Topics to Review</h2>
                <p>None of your allocated students have submitted topics yet, or you have no students assigned.</p>
            </div>
        <?php else: ?>
            <?php foreach ($students as $sid => $s):
                $hasApproved = (bool)array_filter($s['topics'], fn($tp) => $tp['status'] === 'approved');
                $hasPending = (bool)array_filter($s['topics'], fn($tp) => $tp['status'] === 'pending');
                $display_topics = $hasApproved ? array_filter($s['topics'], fn($tp) => $tp['status'] === 'approved') : $s['topics'];
            ?>
                <div class="student-card">
                    <div class="student-header">
                        <div class="student-info">
                            <h3><?= $e($s['name']) ?></h3>
                            <p><i class="fas fa-id-badge"></i> <?= $e($s['reg_no']) ?><?= $view_previous ? ' &middot; ' . $e($s['session']) . ' session' : '' ?></p>
                        </div>
                        <?php if (!$view_previous && !$hasApproved && $hasPending): ?>
                            <form method="POST" onsubmit="return confirm('Reject ALL pending topics of this student?')">
                                <?= csrf_field() ?>
                                <input type="hidden" name="student_id" value="<?= (int)$sid ?>">
                                <input type="hidden" name="action" value="reject_all">
                                <button type="submit" class="btn btn-reject"><i class="fas fa-times-circle"></i> Reject All</button>
                            </form>
                        <?php endif; ?>
                    </div>
                    <div class="topics-list">
                        <?php foreach ($display_topics as $t):
                            $tid = $t['id'];
                            $locked = isset($approvals[$tid]) && in_array($approvals[$tid]['approved_role'], ['dpc', 'hod'], true);
                        ?>
                            <div class="topic-row">
                                <div class="topic-content">
                                    <div class="topic-title"><?= $e($t['title']) ?></div>
                                    <div class="topic-status">
                                        <span class="status-pill status-<?= $e($t['status']) ?>"><?= $e($t['status']) ?></span>
                                    </div>
                                    <?= tw_render_approval($approvals[$tid] ?? null) ?>
                                    <?php if (isset($results[$tid])): ?>
                                        <div class="ai-result"><?= tv_render_result($results[$tid]) ?></div>
                                    <?php endif; ?>
                                </div>
                                <div class="topic-actions" style="display: flex; gap: 5px; align-items: center; flex-wrap: wrap;">
                                    <?php if ($view_previous): ?>
                                        <span style="color:#9aa0a6;font-size:12px;font-weight:600;"><i class="fas fa-lock"></i> Closed session</span>
                                    <?php elseif ($t['status'] === 'pending'): ?>
                                        <form method="POST" style="display:inline;">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="topic_id" value="<?= $tid ?>">
                                            <input type="hidden" name="action" value="validate_topic">
                                            <button type="submit" class="btn btn-validate" title="Check for duplicates"><i class="fas fa-robot"></i> Validate</button>
                                        </form>
                                        <button class="btn btn-edit" onclick='openEditModal(<?= $tid ?>, <?= $e(json_encode($t['title'])) ?>, false)' title="Edit Topic"><i class="fas fa-edit"></i></button>
                                        <button type="button" class="btn btn-approve" onclick="handleApprove(event, <?= $tid ?>)"><i class="fas fa-check"></i> Approve</button>
                                        <button type="button" class="btn btn-reject" onclick="openRejectModal(<?= $tid ?>)" title="Reject"><i class="fas fa-times"></i></button>
                                    <?php elseif ($t['status'] === 'approved'): ?>
                                        <?php if (!$locked): ?>
                                            <button class="btn btn-edit" onclick='openEditModal(<?= $tid ?>, <?= $e(json_encode($t['title'])) ?>, true)' title="Edit Topic"><i class="fas fa-edit"></i></button>
                                        <?php endif; ?>
                                        <span style="color: var(--success); font-weight: bold; margin-left: 10px;"><i class="fas fa-check-double"></i> Selected Topic</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>

    <?php include_once __DIR__ . '/../includes/footer.php'; ?>

    <!-- Edit Topic Modal -->
    <div id="editModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2><i class="fas fa-edit"></i> Edit Project Topic</h2>
                <span class="close-modal" onclick="closeModal('editModal')">&times;</span>
            </div>
            <form method="POST">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="edit_topic">
                <input type="hidden" name="topic_id" id="edit_topic_id">
                <p id="edit-warning" style="display:none;color:#8d6e00;"><i class="fas fa-info-circle"></i> This topic is approved and stays approved after editing. The old wording is kept in the topic's history.</p>
                <div class="form-group">
                    <label for="edit_topic_title">Topic Title</label>
                    <textarea name="new_topic" id="edit_topic_title" class="form-control" rows="4" maxlength="500" required></textarea>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-back" onclick="closeModal('editModal')">Cancel</button>
                    <button type="submit" class="btn btn-approve">Update Topic</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Approve Modal: similarity warning (if any) + optional note -->
    <div id="approveModal" class="modal">
        <div class="modal-content" style="max-width: 600px;">
            <div class="modal-header">
                <h2><i class="fas fa-check-circle"></i> Approve Topic</h2>
                <span class="close-modal" onclick="closeModal('approveModal')">&times;</span>
            </div>
            <div id="match-results"></div>
            <form method="POST">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="approve">
                <input type="hidden" name="topic_id" id="approve_topic_id">
                <p style="color:#636e72;">Approving this topic rejects the student's other pending proposals.</p>
                <div class="form-group">
                    <label for="approval_note">Note (optional)</label>
                    <textarea name="approval_note" id="approval_note" class="form-control" rows="2" maxlength="1000"></textarea>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-back" onclick="closeModal('approveModal')">Cancel</button>
                    <button type="submit" class="btn btn-approve" id="approve-submit">Approve</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Reject Modal -->
    <div id="rejectModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2 style="color: var(--danger);"><i class="fas fa-times-circle"></i> Reject Topic</h2>
                <span class="close-modal" onclick="closeModal('rejectModal')">&times;</span>
            </div>
            <form method="POST">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="reject">
                <input type="hidden" name="topic_id" id="reject_topic_id">
                <div class="form-group">
                    <label for="rejection_reason">Reason (sent to the student)</label>
                    <textarea name="rejection_reason" id="rejection_reason" class="form-control" rows="3" maxlength="1000"></textarea>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-back" onclick="closeModal('rejectModal')">Cancel</button>
                    <button type="submit" class="btn btn-reject">Reject</button>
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

        function openEditModal(topicId, topicTitle, approved) {
            document.getElementById('edit_topic_id').value = topicId;
            document.getElementById('edit_topic_title').value = topicTitle;
            document.getElementById('edit-warning').style.display = approved ? 'block' : 'none';
            document.getElementById('editModal').style.display = 'flex';
        }

        function openRejectModal(topicId) {
            document.getElementById('reject_topic_id').value = topicId;
            document.getElementById('rejectModal').style.display = 'flex';
        }

        async function handleApprove(event, topicId) {
            const btn = event.currentTarget;
            const originalHtml = btn.innerHTML;
            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Checking...';
            const box = document.getElementById('match-results');
            box.replaceChildren();
            let warning = false;
            try {
                const fd = new FormData();
                fd.append('action', 'check_similarity_ajax');
                fd.append('topic_id', topicId);
                fd.append('csrf_token', document.querySelector('input[name="csrf_token"]').value);
                const response = await fetch(window.location.href, { method: 'POST', body: fd });
                if (!response.ok) throw new Error('Network response was not ok');
                const result = await response.json();
                if (result.status === 'match') {
                    warning = true;
                    box.appendChild(el('strong', 'Similar projects found - review before approving:', 'color:#c62828'));
                    result.matches.forEach(m => {
                        const item = el('div'); item.className = 'match-item';
                        const sc = el('div', m.score + '% similar - ' + m.note); sc.className = 'match-score';
                        item.append(sc, el('div', m.topic, 'font-weight:600'), el('div', m.source, 'font-size:12px;color:#666'));
                        box.appendChild(item);
                    });
                } else if (result.status === 'error') {
                    throw new Error(result.message);
                } else {
                    box.appendChild(el('p', 'No similar approved or archived project was found.', 'color:#2e7d32'));
                }
            } catch (error) {
                box.appendChild(el('p', 'The duplicate check failed (' + error.message + '). You can still approve manually.', 'color:#c62828'));
            } finally {
                btn.disabled = false;
                btn.innerHTML = originalHtml;
            }
            document.getElementById('approve_topic_id').value = topicId;
            const submit = document.getElementById('approve-submit');
            submit.textContent = warning ? 'Approve anyway' : 'Approve';
            submit.style.background = warning ? 'var(--danger)' : '';
            document.getElementById('approveModal').style.display = 'flex';
        }

        function closeModal(id) { document.getElementById(id).style.display = 'none'; }

        window.onclick = function (event) {
            ['editModal', 'approveModal', 'rejectModal'].forEach(id => { if (event.target === document.getElementById(id)) closeModal(id); });
        };
    </script>
</body>
</html>
