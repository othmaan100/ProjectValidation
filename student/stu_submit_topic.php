<?php
require_once __DIR__ . '/../includes/session.php'; pv_session_start();
require_once __DIR__ . '/../includes/auth.php';

// Redirect if the user is not logged in or is not a student
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'stu') {
    header("Location: " . PROJECT_ROOT);
    exit();
}

include_once __DIR__ . '/../includes/database.php';
include_once __DIR__ . '/../includes/functions.php';
include_once __DIR__ . '/../includes/topic_validation.php';
include_once __DIR__ . '/../includes/session_lifecycle.php';
include_once __DIR__ . '/../includes/research_areas.php';

// Topic limit set by the Super Admin in System Settings
$max_topics = max(1, min(10, (int)($system_settings['max_proposals_per_student'] ?? 3)));

$student_id = $_SESSION['user_id'];

// Fetch student details
$stmt = $conn->prepare("SELECT * FROM students WHERE id = ?");
$stmt->execute([$student_id]);
$student = $stmt->fetch();

if (!$student) {
    header("Location: stu_login.php");
    exit();
}

// Students of a closed session can no longer submit topics
sl_block_closed_student($conn, $student_id);

// Check submission schedule
$dept_id = $student['department'];
$can_submit = false;
$deadline_info = "No submission schedule set.";

// 1. Check for individual student override first
$stmt = $conn->prepare("SELECT * FROM student_submission_overrides WHERE student_id = ? AND is_active = 1");
$stmt->execute([$student_id]);
$override = $stmt->fetch();

$now = time();

if ($override) {
    $start_time = strtotime($override['submission_start']);
    $end_time = strtotime($override['submission_end']);
    
    if ($now >= $start_time && $now <= $end_time) {
        $can_submit = true;
    }
    $deadline_info = "Individual Extension: " . date('M d, Y H:i', $start_time) . " to " . date('M d, Y H:i', $end_time);
} else {
    // 2. Fallback to departmental schedule
    $schedule = sl_schedule_fetch($conn, 'submission_schedules', $dept_id, $student['session'], true);

    if ($schedule) {
        $start_time = strtotime($schedule['submission_start']);
        $end_time = strtotime($schedule['submission_end']);
        
        if ($now >= $start_time && $now <= $end_time) {
            $can_submit = true;
        }
        $deadline_info = "Dept Window: " . date('M d, Y H:i', $start_time) . " to " . date('M d, Y H:i', $end_time);
    }
}

// Redirect only if absolutely no schedule exists (optional, but let's be graceful)
// if (!$schedule) { header("Location: stu_dashboard.php"); exit(); }

// Check how many topics they have already submitted
$stmt = $conn->prepare("SELECT COUNT(*) FROM project_topics WHERE student_id = ?");
$stmt->execute([$student_id]);
$submitted_count = $stmt->fetchColumn();

// A student whose topic has been approved has nothing left to propose
$stmt = $conn->prepare("SELECT COUNT(*) FROM project_topics WHERE student_id = ? AND status = 'approved'");
$stmt->execute([$student_id]);
$has_approved = $stmt->fetchColumn() > 0;

if ($submitted_count >= $max_topics || $has_approved) {
    header("Location: stu_dashboard.php");
    exit();
}

$message = '';
$error = '';

// Area of interest: asked only when the department has turned area matching on
$ra_areas = ra_enabled($conn, $dept_id) ? ra_areas($conn, $dept_id) : [];
$ra_current = $ra_areas ? ra_student_area_id($conn, $student_id) : null;

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['submit_topics'])) {
    if (!isset($_POST['csrf_token']) || !verify_csrf_token($_POST['csrf_token'])) {
        $error = "Session expired. Please refresh and try again.";
    } else {
        $new_topics = [];
        for ($i = 1; $i <= $max_topics; $i++) {
            $t = trim(preg_replace('/\s+/', ' ', (string)($_POST['topic' . $i] ?? '')));
            if ($t !== '') $new_topics[] = $t;
        }

    if (!$can_submit) {
        $error = "The topic submission window is closed.";
    } elseif (empty($new_topics)) {
        $error = "Please provide at least one project topic.";
    } elseif ($submitted_count + count($new_topics) > $max_topics) {
        $error = "You can only submit up to $max_topics topics in total. You have already submitted $submitted_count.";
    } elseif (array_filter($new_topics, fn($t) => mb_strlen($t) < 10 || mb_strlen($t) > 500)) {
        $error = "Each topic must be between 10 and 500 characters long.";
    } elseif (count(array_unique(array_map('tv_text_hash', $new_topics))) < count($new_topics)) {
        $error = "You entered the same topic more than once.";
    } elseif ($ra_areas && !isset($ra_areas[(int)($_POST['research_area_id'] ?? 0)])) {
        $error = "Please choose the research area of your project.";
    } else {
        try {
            $conn->beginTransaction();
            $session = $current_session; // Use global session from settings
            $stmt = $conn->prepare("INSERT INTO project_topics (topic, student_id, student_name, session, status) VALUES (?, ?, ?, ?, 'pending')");
            
            foreach ($new_topics as $topic) {
                $stmt->execute([$topic, $student_id, $student['name'], $session]);
            }
            if ($ra_areas) {
                ra_set_student_area($conn, $student_id, $dept_id, (int)$_POST['research_area_id']);
            }
            
            $conn->commit();
            header("Location: stu_dashboard.php?success=1");
            exit();
        } catch (Exception $e) {
            $conn->rollBack();
            $error = "An error occurred while saving your topics. Please try again.";
        }
    }
    }
}

// Handle Similarity AJAX
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'check_similarity') {
    header('Content-Type: application/json');
    if (!isset($_POST['csrf_token']) || !verify_csrf_token($_POST['csrf_token'])) {
        echo json_encode(['status' => 'error', 'message' => 'Invalid CSRF token']);
        exit();
    }
    // Free word matching only (no paid AI call from student pages), against approved topics
    // of the student's department and the faculty's past-project archive.
    echo json_encode(tv_student_check($conn, (int)$student_id, $_POST['topic'] ?? ''));
    exit();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Submit Topics | Project Pro</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root { --primary: var(--fud-green); --secondary: var(--fud-green-dark); --glass: rgba(255, 255, 255, 0.95); }
        body { font-family: 'Segoe UI', sans-serif; background: linear-gradient(135deg, var(--fud-green) 0%, var(--fud-green-dark) 100%); min-height: 100vh; margin: 0; }
        .page-container { max-width: 700px; margin: 50px auto; padding: 20px; }
        .card { 
            background: var(--glass); padding: 40px; border-radius: 25px; 
            box-shadow: 0 15px 35px rgba(0,0,0,0.2); backdrop-filter: blur(15px);
        }
        .card h1 { color: #2d3436; font-size: 26px; margin-bottom: 10px; text-align: center; }
        .card p { color: #636e72; font-size: 14px; text-align: center; margin-bottom: 30px; }
        
        .form-group { margin-bottom: 25px; }
        .form-group label { display: block; margin-bottom: 10px; font-weight: 700; color: #2d3436; font-size: 14px; }
        .textarea-styled { 
            width: 100%; padding: 15px; border: 2px solid #eee; border-radius: 15px; 
            font-family: inherit; font-size: 15px; transition: 0.3s; box-sizing: border-box;
            resize: vertical; min-height: 80px;
        }
        .textarea-styled:focus { border-color: var(--primary); outline: none; box-shadow: 0 0 10px rgba(15, 107, 58, 0.1); }
        
        .btn-submit { 
            width: 100%; padding: 16px; border: none; border-radius: 15px; 
            background: var(--primary); color: white; font-weight: 700; cursor: pointer; 
            transition: 0.3s; font-size: 16px; display: flex; align-items: center; justify-content: center; gap: 10px;
        }
        .btn-submit:hover { background: var(--secondary); transform: translateY(-2px); }
        
        .alert { padding: 15px; border-radius: 12px; margin-bottom: 25px; font-size: 14px; font-weight: 600; text-align: center; }
        .alert-danger { background: #ffebee; color: #c62828; border: 1px solid #ffcdd2; }
        
        .limit-info { 
            background: #e3f2fd; color: #1976d2; padding: 12px; border-radius: 12px; 
            font-size: 13px; margin-bottom: 25px; display: flex; align-items: center; gap: 10px;
        }
        .similarity-warning {
            background: #fff3cd; color: #856404; padding: 10px; border-radius: 10px; 
            font-size: 12px; margin-top: 5px; border-left: 4px solid #ffca28; display: none;
        }
    </style>
</head>
<body>
    <?php include_once __DIR__ . '/../includes/header.php'; ?>
    

    <div class="page-container">
        <div class="card">
            <h1><i class="fas fa-paper-plane" style="color: var(--primary); margin-right: 10px;"></i>Topic Proposal</h1>
            <p>Enter your proposed project titles below for review and approval.</p>

            <?php if ($error): ?>
                <div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
            <?php endif; ?>

            <div class="limit-info" style="<?= !$can_submit ? 'background: #ffebee; color: #c62828;' : '' ?>">
                <i class="fas <?= $can_submit ? 'fa-info-circle' : 'fa-clock' ?>"></i>
                <div>
                    <div>Total limit: <?= $max_topics ?> topics. Currently submitted: <strong><?= $submitted_count ?></strong></div>
                    <div style="font-size: 11px; margin-top: 4px; font-weight: 600; opacity: 0.8;"><?= htmlspecialchars($deadline_info) ?></div>
                </div>
            </div>

            <?php if (!$can_submit): ?>
                <div class="alert alert-danger" style="margin-bottom: 25px;">
                    <i class="fas fa-exclamation-triangle"></i> Submission window is currently closed.
                </div>
            <?php endif; ?>

            <form method="POST">
                <?php echo csrf_field(); ?>
                <?php if ($ra_areas): $ra_sel = (int)($_POST['research_area_id'] ?? $ra_current); ?>
                    <div class="form-group" style="<?= !$can_submit ? 'opacity: 0.6;' : '' ?>">
                        <label for="research_area_id">Research area of your project</label>
                        <select name="research_area_id" id="research_area_id" class="textarea-styled" style="min-height: 0; height: auto;" required <?= !$can_submit ? 'disabled' : '' ?>>
                            <option value="">-- Choose an area --</option>
                            <?php foreach ($ra_areas as $aid => $aname): ?>
                                <option value="<?= (int)$aid ?>" <?= $ra_sel === (int)$aid ? 'selected' : '' ?>><?= htmlspecialchars($aname) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div style="font-size: 12px; color: #636e72; margin-top: 6px;">Your department uses this to match you with a supervisor who works in the same area. Pick the one closest to your topics.</div>
                    </div>
                <?php endif; ?>
                <?php for ($i = 1; $i <= ($max_topics - $submitted_count); $i++): ?>
                    <div class="form-group" style="<?= !$can_submit ? 'opacity: 0.6;' : '' ?>">
                        <label>Proposed Topic #<?= $submitted_count + $i ?></label>
                        <textarea name="topic<?= $i ?>" class="textarea-styled topic-input" placeholder="<?= $can_submit ? 'Enter topic title...' : 'Submissions closed' ?>" <?= !$can_submit ? 'disabled' : '' ?> onblur="checkSimilarity(this)"></textarea>
                        <div class="similarity-warning"></div>
                    </div>
                <?php endfor; ?>

                <button type="submit" name="submit_topics" class="btn-submit" <?= !$can_submit ? 'disabled style="background: #ccc; cursor: not-allowed;"' : '' ?>>
                    <?= $can_submit ? 'Submit Proposals' : 'Submissions Closed' ?> <i class="fas <?= $can_submit ? 'fa-chevron-right' : 'fa-lock' ?>"></i>
                </button>
            </form>

            <a href="stu_dashboard.php" style="display: block; text-align: center; margin-top: 25px; color: #636e72; text-decoration: none; font-weight: 600; font-size: 14px;">
                <i class="fas fa-arrow-left"></i> Cancel and Return
            </a>
        </div>
    </div>

    <?php include_once __DIR__ . '/../includes/footer.php'; ?>
    <script>
        async function checkSimilarity(textarea) {
            const topic = textarea.value.trim();
            const warningBox = textarea.nextElementSibling;
            
            if (topic.length < 10) {
                warningBox.style.display = 'none';
                return;
            }

            const formData = new FormData();
            formData.append('action', 'check_similarity');
            formData.append('topic', topic);
            const csrfToken = document.querySelector('input[name="csrf_token"]').value;
            formData.append('csrf_token', csrfToken);

            try {
                const response = await fetch('stu_submit_topic.php', {
                    method: 'POST',
                    body: formData
                });
                const result = await response.json();

                if (result.status === 'match') {
                    warningBox.replaceChildren();
                    const head = document.createElement('strong');
                    head.textContent = '⚠️ Similarity Alert: similar projects already exist:';
                    warningBox.appendChild(head);
                    result.matches.forEach(m => {
                        const line = document.createElement('div');
                        line.textContent = '• "' + m.topic + '" (' + m.source + ')';
                        warningBox.appendChild(line);
                    });
                    const tip = document.createElement('em');
                    tip.textContent = 'Your topic must be new: change it so it is clearly a different project.';
                    warningBox.appendChild(tip);
                    warningBox.style.display = 'block';
                } else {
                    warningBox.style.display = 'none';
                }
            } catch (err) {
                console.error(err);
            }
        }
    </script>
</body>
</html>

