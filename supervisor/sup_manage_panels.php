<?php
require_once __DIR__ . '/../includes/session.php'; pv_session_start();
require_once __DIR__ . '/../includes/auth.php';
include_once __DIR__ . '/../includes/database.php';

// Auth check
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'sup') {
    header("Location: " . PROJECT_ROOT);
    exit();
}

$supervisor_id = $_SESSION['user_id'];

// Use current session from global settings
$active_session = $current_session;
include_once __DIR__ . '/../includes/session_lifecycle.php';
$view_previous = ($_GET['view'] ?? '') === 'previous';
$panel_sessions_on = sl_panels_per_session($conn);

$message = '';
$message_type = '';

// Maximum achievable score per panel/defense stage
$panel_score_max = [
    'proposal' => 10,
    'internal' => 20,
    'external' => 100,
];

// Handle assessment submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_assessment'])) {
    $student_id = $_POST['student_id'];
    $panel_id = $_POST['panel_id'];
    $score = $_POST['score'];
    $comments = trim($_POST['comments']);

    try {
        // Look up the panel's own type server-side - never trust the client for the max
        $type_stmt = $conn->prepare("SELECT panel_type FROM defense_panels WHERE id = ?");
        $type_stmt->execute([$panel_id]);
        $panel_type = $type_stmt->fetchColumn();
        if ($panel_type === false) {
            throw new Exception("Panel not found.");
        }
        // Only a member of this panel may score, and only students assigned to it
        // (a supervisor on the panel may score their own supervisees like any other member)
        $member_stmt = $conn->prepare("SELECT 1 FROM panel_members WHERE panel_id = ? AND supervisor_id = ?");
        $member_stmt->execute([$panel_id, $supervisor_id]);
        if (!$member_stmt->fetchColumn()) {
            throw new Exception("You are not a member of this panel.");
        }
        $panel_session = (string)sl_panel_session($conn, $panel_id);
        $assigned_stmt = $conn->prepare("SELECT 1 FROM student_panel_assignments WHERE panel_id = ? AND student_id = ?"
            . ($panel_session !== '' ? " AND academic_session = " . $conn->quote($panel_session) : ''));
        $assigned_stmt->execute([$panel_id, $student_id]);
        if (!$assigned_stmt->fetchColumn()) {
            throw new Exception("This student is not assigned to this panel.");
        }
        if (!sl_panel_is_open($conn, $panel_id)) {
            throw new Exception(sl_panel_closed_message(sl_panel_session($conn, $panel_id)));
        }
        $max_for_panel = $panel_score_max[$panel_type] ?? 100;

        if (!is_numeric($score) || $score < 0 || $score > $max_for_panel) {
            throw new Exception("Score must be between 0 and $max_for_panel for a " . ucfirst($panel_type) . " defense.");
        }

        $stmt = $conn->prepare("
            INSERT INTO defense_scores (student_id, supervisor_id, panel_id, score, comments)
            VALUES (?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE score = VALUES(score), comments = VALUES(comments)
        ");
        $stmt->execute([$student_id, $supervisor_id, $panel_id, $score, $comments]);
        mark_evaluation_due($conn, $supervisor_id);
        mark_evaluation_due($conn, $student_id);
        $message = "Assessment saved successfully!";
        $message_type = "success";
    } catch (Exception $e) {
        $message = "Error: " . safe_error($e);
        $message_type = "danger";
    }
}

// Fetch panels where current supervisor is a member
$panel_stmt = $conn->prepare("
    SELECT dp.id, dp.panel_name, dp.panel_type, dp.venue, dp.panel_date, dp.panel_time, " . ($panel_sessions_on ? 'dp.session' : "''") . " AS panel_session
    FROM defense_panels dp
    JOIN panel_members pm ON dp.id = pm.panel_id
    WHERE pm.supervisor_id = ?" . ($view_previous ? sl_panel_scope_previous($conn) : sl_panel_scope($conn)) . "
    ORDER BY " . ($view_previous ? 'dp.session DESC, ' : '') . "FIELD(dp.panel_type, 'proposal', 'internal', 'external'), dp.panel_name
");
$panel_stmt->execute([$supervisor_id]);
$panels = $panel_stmt->fetchAll(PDO::FETCH_ASSOC);

// For each panel, fetch assigned students and their current assessment
$panels_data = [];
foreach ($panels as $panel) {
    $student_stmt = $conn->prepare("
        SELECT s.id as student_id, s.name as student_name, s.reg_no, 
               pt.topic as project_title,
               ds.score, ds.comments
        FROM students s
        JOIN student_panel_assignments spa ON s.id = spa.student_id
        LEFT JOIN project_topics pt ON s.id = pt.student_id AND pt.status = 'approved'
        LEFT JOIN defense_scores ds ON s.id = ds.student_id AND ds.panel_id = ? AND ds.supervisor_id = ?
        WHERE spa.panel_id = ? AND spa.academic_session = ? AND spa.panel_type = ?
        GROUP BY s.id
    ");
    $student_stmt->execute([$panel['id'], $supervisor_id, $panel['id'], $view_previous ? $panel['panel_session'] : $active_session, $panel['panel_type']]);
    $students = $student_stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $panels_data[] = [
        'panel_name' => $panel['panel_name'],
        'panel_type' => $panel['panel_type'],
        'panel_id' => $panel['id'],
        'venue' => $panel['venue'],
        'panel_date' => $panel['panel_date'],
        'panel_time' => $panel['panel_time'],
        'panel_session' => $view_previous ? $panel['panel_session'] : $active_session,
        'students' => $students
    ];
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Panels & Assessments | Project Pro</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root { 
            --primary: var(--fud-green); 
            --success: var(--fud-success); 
            --danger: var(--fud-danger); 
            --info: var(--fud-info); 
            --bg: #f8f9fc;
        }
        body { font-family: 'Segoe UI', sans-serif; background: var(--bg); margin: 0; color: #2d3436; }
        .container { max-width: 1200px; margin: 0 auto; padding: 30px 20px; }
        
        .header { background: white; padding: 25px; border-radius: 15px; box-shadow: 0 4px 6px rgba(0,0,0,0.05); margin-bottom: 30px; display: flex; justify-content: space-between; align-items: center; }
        .header h1 { font-size: 24px; color: var(--primary); margin: 0; }
        
        .alert { padding: 15px; border-radius: 10px; margin-bottom: 20px; font-weight: 600; }
        .alert-success { background: #d1e7dd; color: #0f5132; }
        .alert-danger { background: #f8d7da; color: #842029; }

        .panel-card { background: white; border-radius: 20px; box-shadow: 0 4px 15px rgba(0,0,0,0.05); margin-bottom: 30px; overflow: hidden; }
        .panel-header { background: var(--primary); color: white; padding: 20px 30px; display: flex; justify-content: space-between; align-items: center; }
        .panel-header h2 { margin: 0; font-size: 20px; }

        table { width: 100%; border-collapse: collapse; }
        th { text-align: left; padding: 18px 30px; background: #f1f3f9; color: #4b6584; font-size: 13px; text-transform: uppercase; letter-spacing: 1px; }
        td { padding: 18px 30px; border-bottom: 1px solid #f1f3f9; vertical-align: middle; }
        
        .student-info { display: flex; flex-direction: column; }
        .student-name { font-weight: 700; color: var(--fud-green-darker); }
        .student-reg { font-size: 13px; color: #7f8c8d; }
        
        .project-title { font-size: 14px; color: #34495e; font-style: italic; max-width: 300px; }
        
        .score-badge { padding: 5px 12px; border-radius: 20px; font-weight: 700; font-size: 14px; }
        .score-yes { background: #e8f5e9; color: #2e7d32; }
        .score-no { background: #fff3e0; color: #ef6c00; }

        .type-badge { padding: 4px 10px; border-radius: 8px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px; margin-left: 10px; }
        .type-proposal { background: #e0f2fe; color: #0369a1; }
        .type-internal { background: #fef3c7; color: #92400e; }
        .type-external { background: #dcfce7; color: #166534; }

        .btn { padding: 10px 20px; border-radius: 8px; font-weight: 600; text-decoration: none; cursor: pointer; transition: 0.3s; border: none; display: inline-flex; align-items: center; gap: 8px; }
        .btn-assess { background: var(--info); color: white; }
        .btn-assess:hover { background: #2da4b9; }

        /* Modal Styles */
        .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); backdrop-filter: blur(5px); }
        .modal-content { background: white; margin: 60px auto; padding: 30px; border-radius: 20px; width: 650px; box-shadow: 0 10px 30px rgba(0,0,0,0.2); position: relative; }
        .modal-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
        .modal-header h2 { margin: 0; color: var(--primary); }
        .close { font-size: 28px; cursor: pointer; color: #999; }
        
        .form-group { margin-bottom: 20px; }
        label { display: block; margin-bottom: 8px; font-weight: 600; color: #444; }
        input[type="number"], textarea { width: 100%; padding: 12px; border: 2px solid #e0e0e0; border-radius: 10px; font-family: inherit; font-size: 16px; box-sizing: border-box; }
        textarea { height: 120px; resize: none; }
        input:focus, textarea:focus { border-color: var(--primary); outline: none; }

        .submit-btn { width: 100%; padding: 15px; background: var(--success); color: white; border: none; border-radius: 10px; font-size: 16px; font-weight: 700; cursor: pointer; transition: 0.3s; }
        .submit-btn:hover { background: #17a673; transform: translateY(-2px); }

    </style>
</head>
<body>
    <?php include_once __DIR__ . '/../includes/header.php'; ?>

    <div class="container">
        <div class="header">
            <div>
                <h1>Project Defense Panels</h1>
                <p style="color: #858796; margin: 5px 0 0 0;"><?= $view_previous ? 'Panels from previous sessions. Scores can be viewed but no longer changed.' : 'Manage assessments for students in your assigned panels.' ?></p>
            </div>
            <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                <?php if ($panel_sessions_on): ?>
                    <?php if ($view_previous): ?>
                        <a href="sup_manage_panels.php" class="btn btn-assess"><i class="fas fa-arrow-left"></i> Current Session</a>
                    <?php else: ?>
                        <a href="sup_manage_panels.php?view=previous" class="btn btn-assess" style="background: #eaecf4; color: #5a5c69;"><i class="fas fa-history"></i> Previous Sessions</a>
                    <?php endif; ?>
                <?php endif; ?>
                <a href="index.php" class="btn btn-assess" style="background: #eaecf4; color: #5a5c69;"><i class="fas fa-home"></i> Dashboard</a>
            </div>
        </div>

        <?php if ($message): ?>
            <div class="alert alert-<?= $message_type ?>">
                <i class="fas fa-<?= $message_type === 'success' ? 'check-circle' : 'exclamation-circle' ?>"></i>
                <?= htmlspecialchars($message) ?>
            </div>
        <?php endif; ?>

        <?php if (empty($panels_data)): ?>
            <div style="text-align: center; padding: 100px 20px; background: white; border-radius: 20px; box-shadow: 0 4px 6px rgba(0,0,0,0.05);">
                <i class="fas fa-users-slash" style="font-size: 80px; color: #ddd; margin-bottom: 20px;"></i>
                <h2>No Panels Assigned</h2>
                <p style="color: #777;"><?= $view_previous ? 'You were not on any panels in previous sessions.' : 'You are not currently assigned to any defense panels for this session.' ?></p>
            </div>
        <?php else: ?>
            <?php foreach ($panels_data as $data): ?>
                <div class="panel-card">
                    <div class="panel-header">
                        <div style="display: flex; align-items: center;">
                            <h2><i class="fas fa-users"></i> <?= htmlspecialchars($data['panel_name']) ?></h2>
                            <span class="type-badge type-<?= $data['panel_type'] ?>"><?= $data['panel_type'] ?></span>
                        </div>
                        <div style="text-align: right;">
                            <div style="font-size: 13px; font-weight: 600; margin-bottom: 2px;">
                                <?php if ($data['panel_date']): ?>
                                    <i class="far fa-clock"></i> <?= date('M d, Y', strtotime($data['panel_date'])) ?>
                                    <?php if ($data['panel_time']): ?>
                                        at <?= date('h:i A', strtotime($data['panel_time'])) ?>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <i class="far fa-clock"></i> TBD
                                <?php endif; ?>
                                <span style="margin: 0 5px;">|</span>
                                <i class="fas fa-map-marker-alt"></i> <?= htmlspecialchars($data['venue'] ?: 'TBD') ?>
                            </div>
                            <span style="font-size: 12px; opacity: 0.9;">Academic Session: <?= htmlspecialchars($data['panel_session']) ?></span>
                        </div>
                    </div>
                    <?php if (empty($data['students'])): ?>
                        <div style="padding: 40px; text-align: center; color: #888;">No students assigned to this panel yet.</div>
                    <?php else: ?>
                        <table class="stack-on-phone">
                            <thead>
                                <tr>
                                    <th>Student</th>
                                    <th>Approved Project Title</th>
                                    <th>Assessed</th>
                                    <th>Score</th>
                                    <th style="text-align: right;">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($data['students'] as $stu): ?>
                                    <tr>
                                        <td data-label="Student">
                                            <div class="student-info">
                                                <span class="student-name"><?= htmlspecialchars($stu['student_name']) ?></span>
                                                <span class="student-reg"><?= htmlspecialchars($stu['reg_no']) ?></span>
                                            </div>
                                        </td>
                                        <td data-label="Approved Project Title">
                                            <div class="project-title"><?= htmlspecialchars($stu['project_title'] ?: 'No approved project yet') ?></div>
                                        </td>
                                        <td data-label="Assessed">
                                            <?php if ($stu['score'] !== null): ?>
                                                <span class="score-badge score-yes"><i class="fas fa-check"></i> Yes</span>
                                            <?php else: ?>
                                                <span class="score-badge score-no"><i class="fas fa-times"></i> No</span>
                                            <?php endif; ?>
                                        </td>
                                        <td data-label="Score">
                                            <strong><?= $stu['score'] !== null ? $stu['score'] . ' / ' . ($panel_score_max[$data['panel_type']] ?? 100) : '--' ?></strong>
                                        </td>
                                        <td data-label="Action" style="text-align: right;">
                                            <?php if ($view_previous): ?>
                                                <span style="color: #858796; font-size: 13px;"><i class="fas fa-lock"></i> Closed session</span>
                                            <?php else: ?>
                                            <button class="btn btn-assess" onclick="openAssessmentModal(
                                                <?= (int)$stu['student_id'] ?>,
                                                <?= (int)$data['panel_id'] ?>,
                                                <?= htmlspecialchars(json_encode((string)$stu['student_name']), ENT_QUOTES) ?>,
                                                <?= htmlspecialchars(json_encode((string)$stu['score']), ENT_QUOTES) ?>,
                                                <?= htmlspecialchars(json_encode((string)($stu['comments'] ?: '')), ENT_QUOTES) ?>,
                                                <?= htmlspecialchars(json_encode((string)$data['panel_type']), ENT_QUOTES) ?>
                                            )">
                                                <i class="fas fa-vial"></i> <?= $stu['score'] !== null ? 'Edit Score' : 'Assess' ?>
                                            </button>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>

    <!-- Assessment Modal -->
    <div id="assessmentModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2 id="modalStudentName">Assess Student</h2>
                <span class="close" onclick="closeModal()">&times;</span>
            </div>
            <form method="POST">
                <input type="hidden" name="student_id" id="modalStudentId">
                <input type="hidden" name="panel_id" id="modalPanelId">
                
                <div class="form-group">
                    <label for="score">Score (Max <span id="modalMaxLabel">100</span>)</label>
                    <input type="number" step="0.01" min="0" max="100" name="score" id="modalScore" required placeholder="0.00">
                </div>
                
                <div class="form-group">
                    <label for="comments">Reviewer Comments</label>
                    <textarea name="comments" id="modalComments" placeholder="Enter feedback or notes for this student..."></textarea>
                </div>
                
                <button type="submit" name="submit_assessment" class="submit-btn">Save Assessment</button>
            </form>
        </div>
    </div>

    <script>
        const modal = document.getElementById("assessmentModal");
        const panelScoreMax = { proposal: 10, internal: 20, external: 100 };

        function openAssessmentModal(studentId, panelId, studentName, score, comments, panelType) {
            const maxScore = panelScoreMax[panelType] ?? 100;
            document.getElementById("modalStudentId").value = studentId;
            document.getElementById("modalPanelId").value = panelId;
            document.getElementById("modalStudentName").innerText = "Assess: " + studentName;
            document.getElementById("modalScore").max = maxScore;
            document.getElementById("modalMaxLabel").innerText = maxScore;
            document.getElementById("modalScore").value = score !== '' ? score : '';
            document.getElementById("modalComments").value = comments;
            modal.style.display = "block";
        }

        function closeModal() {
            modal.style.display = "none";
        }

        window.onclick = function(event) {
            if (event.target == modal) {
                closeModal();
            }
        }
    </script>
    <?php include_once __DIR__ . '/../includes/footer.php'; ?>
</body>
</html>
