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

$message = '';
$message_type = '';

// Supervisor score contributes a maximum of 40% to the final total
$supervisor_score_max = 40;

// Handle assessment submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_assessment'])) {
    $student_id = $_POST['student_id'];
    $score = $_POST['score'];
    $comments = trim($_POST['comments']);

    try {
        if (!is_numeric($score) || $score < 0 || $score > $supervisor_score_max) {
            throw new Exception("Score must be between 0 and $supervisor_score_max.");
        }
        // Only the student's own supervisor, for a student of the active session
        $own = $conn->prepare("SELECT 1 FROM supervision sp JOIN students s ON s.id = sp.student_id
                               WHERE sp.student_id = ? AND sp.supervisor_id = ? AND sp.status = 'active' AND s.session = ?");
        $own->execute([$student_id, $supervisor_id, $active_session]);
        if (!$own->fetchColumn()) {
            throw new Exception("You can only assess students you supervise in the current session.");
        }

        $stmt = $conn->prepare("
            INSERT INTO supervisor_assessments (student_id, supervisor_id, score, comments, academic_session)
            VALUES (?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE score = VALUES(score), comments = VALUES(comments)
        ");
        $stmt->execute([$student_id, $supervisor_id, $score, $comments, $active_session]);
        mark_evaluation_due($conn, $supervisor_id);
        $message = "Supervisor assessment saved successfully!";
        $message_type = "success";
    } catch (Exception $e) {
        $message = "Error: " . safe_error($e);
        $message_type = "danger";
    }
}

// Fetch students assigned to this supervisor
$stmt = $conn->prepare("
    SELECT s.id as student_id, s.name as student_name, s.reg_no, 
           pt.topic as project_title,
           sa.score, sa.comments
    FROM students s
    JOIN supervision sp ON s.id = sp.student_id
    LEFT JOIN project_topics pt ON s.id = pt.student_id AND pt.status = 'approved'
    LEFT JOIN supervisor_assessments sa ON s.id = sa.student_id AND sa.supervisor_id = ? AND sa.academic_session = ?
    WHERE sp.supervisor_id = ? AND sp.status = 'active' AND s.session = ?
    GROUP BY s.id
    ORDER BY s.name ASC
");
$stmt->execute([$supervisor_id, $active_session, $supervisor_id, $active_session]);
$students = $stmt->fetchAll(PDO::FETCH_ASSOC);

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Assess My Students | Project Pro</title>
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

        .card { background: white; border-radius: 20px; box-shadow: 0 4px 15px rgba(0,0,0,0.05); margin-bottom: 30px; overflow: hidden; }
        .card-header { background: var(--primary); color: white; padding: 20px 30px; }
        .card-header h2 { margin: 0; font-size: 20px; }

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
                <h1>Supervisor Assessment</h1>
                <p style="color: #858796; margin: 5px 0 0 0;">Grade students under your direct supervision.</p>
            </div>
            <a href="index.php" class="btn btn-assess" style="background: #eaecf4; color: #5a5c69;"><i class="fas fa-home"></i> Dashboard</a>
        </div>

        <?php if ($message): ?>
            <div class="alert alert-<?= $message_type ?>">
                <i class="fas fa-<?= $message_type === 'success' ? 'check-circle' : 'exclamation-circle' ?>"></i>
                <?= htmlspecialchars((string)$message) ?>
            </div>
        <?php endif; ?>

        <div class="card">
            <div class="card-header">
                <h2><i class="fas fa-user-graduate"></i> My Assigned Students (<?= $active_session ?>)</h2>
            </div>
            <?php if (empty($students)): ?>
                <div style="padding: 40px; text-align: center; color: #888;">You don't have any students assigned to you for supervision yet.</div>
            <?php else: ?>
                <table class="stack-on-phone">
                    <thead>
                        <tr>
                            <th>Student</th>
                            <th>Approved Topic</th>
                            <th>Status</th>
                            <th>Score</th>
                            <th style="text-align: right;">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($students as $stu): ?>
                            <tr>
                                <td data-label="Student">
                                    <div class="student-info">
                                        <span class="student-name"><?= htmlspecialchars($stu['student_name']) ?></span>
                                        <span class="student-reg"><?= htmlspecialchars($stu['reg_no']) ?></span>
                                    </div>
                                </td>
                                <td data-label="Approved Topic">
                                    <div class="project-title"><?= htmlspecialchars($stu['project_title'] ?: 'No approved topic yet') ?></div>
                                </td>
                                <td data-label="Status">
                                    <?php if ($stu['score'] !== null): ?>
                                        <span class="score-badge score-yes"><i class="fas fa-check"></i> Graded</span>
                                    <?php else: ?>
                                        <span class="score-badge score-no"><i class="fas fa-times"></i> Pending</span>
                                    <?php endif; ?>
                                </td>
                                <td data-label="Score">
                                    <strong><?= $stu['score'] !== null ? $stu['score'] . ' / ' . $supervisor_score_max : '--' ?></strong>
                                </td>
                                <td data-label="Action" style="text-align: right;">
                                    <button class="btn btn-assess" onclick="openAssessmentModal(
                                        '<?= $stu['student_id'] ?>', 
                                        '<?= htmlspecialchars($stu['student_name']) ?>', 
                                        '<?= $stu['score'] ?>', 
                                        '<?= htmlspecialchars($stu['comments'] ?: '') ?>'
                                    )">
                                        <i class="fas fa-edit"></i> <?= $stu['score'] !== null ? 'Edit grade' : 'Grade Student' ?>
                                    </button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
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
                
                <div class="form-group">
                    <label for="score">Supervisor's Score (Max <?= $supervisor_score_max ?>)</label>
                    <input type="number" step="0.01" min="0" max="<?= $supervisor_score_max ?>" name="score" id="modalScore" required placeholder="0.00">
                    <small style="color: #7f8c8d;">This score reflects your assessment of the student's overall project effort and performance.</small>
                </div>
                
                <div class="form-group">
                    <label for="comments">Supervisor's Comments</label>
                    <textarea name="comments" id="modalComments" placeholder="Enter private progress notes or feedback..."></textarea>
                </div>
                
                <button type="submit" name="submit_assessment" class="submit-btn">Save Assessment</button>
            </form>
        </div>
    </div>

    <script>
        const modal = document.getElementById("assessmentModal");

        function openAssessmentModal(studentId, studentName, score, comments) {
            document.getElementById("modalStudentId").value = studentId;
            document.getElementById("modalStudentName").innerText = "Assess: " + studentName;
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
</body>
</html>
