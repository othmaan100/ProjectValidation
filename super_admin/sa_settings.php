<?php
include_once __DIR__ . '/../includes/auth.php';
include __DIR__ . '/../includes/database.php';

// Check if the user is logged in as Admin
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header("Location: " . PROJECT_ROOT);
    exit();
}

$message = '';
$message_type = '';

// Handle Settings Update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_settings'])) {
    $old_session = (string)$current_session;
    $new_session = trim((string)($_POST['current_session'] ?? ''));
    try {
        // Sessions look like 2025/2026 (consecutive years)
        if (!preg_match('#^(\d{4})/(\d{4})$#', $new_session, $sm) || (int)$sm[2] !== (int)$sm[1] + 1) {
            throw new Exception("The academic session must look like 2025/2026 (two consecutive years).");
        }
        $_POST['current_session'] = $new_session;
        $conn->beginTransaction();
        
        $settings_to_update = [
            'current_session' => $_POST['current_session'] ?? '2023/2024',
            'max_proposals_per_student' => (string)max(1, min(10, (int)($_POST['max_proposals_per_student'] ?? 3))),
            'allow_student_topic_edit' => isset($_POST['allow_student_topic_edit']) ? '1' : '0',
            'system_announcement' => $_POST['system_announcement'] ?? '',
            // Topic validation (see includes/topic_validation.php)
            'ai_validation_enabled' => isset($_POST['ai_validation_enabled']) ? '1' : '0',
            'ai_daily_check_limit' => (string)max(0, min(100000, (int)($_POST['ai_daily_check_limit'] ?? 300))),
        ];
        $review = max(30, min(95, (int)($_POST['similarity_review_threshold'] ?? 60)));
        $dup = max($review + 1, min(100, (int)($_POST['similarity_duplicate_threshold'] ?? 92)));
        $settings_to_update['similarity_review_threshold'] = (string)$review;
        $settings_to_update['similarity_duplicate_threshold'] = (string)$dup;

        $stmt = $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        foreach ($settings_to_update as $key => $value) {
            $stmt->execute([$key, $value]);
        }

        $conn->commit();
        $message = "System settings updated successfully!";
        if ($new_session !== $old_session) {
            // Nothing is deleted: the previous session's students simply become read-only
            $cnt = $conn->prepare("SELECT COUNT(*) FROM students WHERE session = ?");
            $cnt->execute([$old_session]);
            $closed = (int)$cnt->fetchColumn();
            $cnt->execute([$new_session]);
            $open = (int)$cnt->fetchColumn();
            // Supervisor slots now count only students of the new session
            require_once __DIR__ . '/../includes/session_lifecycle.php';
            $current_session = $new_session;
            sl_sync_supervisor_loads($conn);
            $message .= " Active session changed from $old_session to $new_session. $closed student(s) of $old_session are now read-only (their records are kept); $open student(s) are registered in $new_session so far. Students repeating the project can be moved with Carry Over by their DPC or HOD. Supervisor slots now count only $new_session students.";
        }
        $message_type = "success";
    } catch (Exception $e) {
        if ($conn->inTransaction()) $conn->rollBack();
        $message = "Error updating settings: " . safe_error($e);
        $message_type = "error";
    }
}

// Fetch current settings
$settings = [];
try {
    $stmt = $conn->query("SELECT * FROM system_settings");
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $settings[$row['setting_key']] = $row['setting_value'];
    }
} catch (Exception $e) {}

$current_session_value = $settings['current_session'] ?? (date('Y') . '/' . (date('Y') + 1));

// AI usage for topic validation (last 30 days). Cost is an estimate at OpenAI list prices
// (gpt-4o-mini $0.15 / $0.60 per million input/output tokens, text-embedding-3-small $0.02);
// the provider's billing page is the authority.
$ai_usage = null;
try {
    $ai_usage = $conn->query("SELECT
            SUM(kind = 'judge' AND created_at >= CURDATE()) AS judge_today,
            SUM(kind = 'judge') AS judge_calls,
            SUM(CASE WHEN kind = 'embedding' THEN items ELSE 0 END) AS embedded_titles,
            SUM(CASE WHEN kind = 'judge' THEN input_tokens ELSE 0 END) AS judge_in,
            SUM(CASE WHEN kind = 'judge' THEN output_tokens ELSE 0 END) AS judge_out,
            SUM(CASE WHEN kind = 'embedding' THEN input_tokens ELSE 0 END) AS embed_in,
            SUM(CASE WHEN kind = 'judge' AND provider = 'openai' THEN input_tokens * 0.15 + output_tokens * 0.60
                     WHEN kind = 'embedding' THEN input_tokens * 0.02 ELSE 0 END) / 1000000 AS est_cost,
            SUM(kind = 'judge' AND provider <> 'openai') AS other_provider_calls
        FROM ai_usage_log WHERE created_at >= NOW() - INTERVAL 30 DAY")->fetch(PDO::FETCH_ASSOC);
    $ai_usage['checks_30d'] = (int)$conn->query("SELECT COUNT(*) FROM topic_validations WHERE created_at >= NOW() - INTERVAL 30 DAY")->fetchColumn();
} catch (Exception $e) {
    $ai_usage = null; // database upgrade not run yet
}

// Build the session dropdown from every session that's actually been used, plus
// whatever is currently active (in case it hasn't been used by any student yet).
$known_sessions = [];
try {
    $known_sessions = $conn->query("SELECT DISTINCT session FROM students WHERE session IS NOT NULL AND session != '' ORDER BY session DESC")->fetchAll(PDO::FETCH_COLUMN);
} catch (Exception $e) {}
if (!in_array($current_session_value, $known_sessions, true)) {
    array_unshift($known_sessions, $current_session_value);
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Global Settings - Super Admin</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;600;700&display=swap" rel="stylesheet">
    <style>
        :root {
            --primary: var(--fud-green);
            --primary-light: var(--fud-green);
            --secondary: var(--fud-green-dark);
            --success: var(--fud-success);
            --warning: #d97706;
            --danger: var(--fud-danger);
            --bg-body: #f1f5f9;
            --card-bg: #ffffff;
            --text-main: #1e293b;
            --text-muted: #64748b;
        }

        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Outfit', sans-serif; background-color: var(--bg-body); color: var(--text-main); }
        .container { max-width: 1000px; margin: 40px auto; padding: 0 20px; }

        .settings-header {
            background: white;
            padding: 30px;
            border-radius: 24px;
            box-shadow: 0 4px 6px -1px rgba(0,0,0,0.05);
            margin-bottom: 30px;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .settings-header h1 { font-size: 24px; font-weight: 700; color: var(--primary); }
        
        .alert {
            padding: 15px 25px;
            border-radius: 12px;
            margin-bottom: 25px;
            display: flex;
            align-items: center;
            gap: 15px;
            font-weight: 600;
        }
        .alert-success { background: #ecfdf5; color: #065f46; border: 1px solid var(--fud-success); }
        .alert-error { background: #fef2f2; color: #991b1b; border: 1px solid var(--fud-danger); }

        .settings-card {
            background: white;
            padding: 40px;
            border-radius: 24px;
            box-shadow: 0 10px 25px rgba(0,0,0,0.05);
        }

        .form-section { margin-bottom: 35px; }
        .form-section-title {
            font-size: 18px;
            font-weight: 700;
            margin-bottom: 20px;
            padding-bottom: 10px;
            border-bottom: 2px solid #f1f5f9;
            color: var(--text-main);
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .grid-form {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 25px;
        }

        .form-group { display: flex; flex-direction: column; gap: 8px; }
        .form-group.full-width { grid-column: span 2; }
        
        label { font-size: 14px; font-weight: 700; color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.5px; }
        
        input[type="text"], 
        input[type="number"], 
        textarea, 
        select {
            padding: 14px 18px;
            border: 2px solid #e2e8f0;
            border-radius: 12px;
            font-family: inherit;
            font-size: 16px;
            transition: all 0.2s;
            outline: none;
        }
        
        input:focus, textarea:focus { border-color: var(--primary-light); box-shadow: 0 0 0 4px rgba(15, 107, 58, 0.1); }
        
        .toggle-switch {
            display: flex;
            align-items: center;
            gap: 15px;
            cursor: pointer;
        }
        .switch {
            position: relative;
            display: inline-block;
            width: 50px;
            height: 26px;
        }
        .switch input { opacity: 0; width: 0; height: 0; }
        .slider {
            position: absolute;
            cursor: pointer;
            top: 0; left: 0; right: 0; bottom: 0;
            background-color: #cbd5e1;
            transition: .4s;
            border-radius: 34px;
        }
        .slider:before {
            position: absolute;
            content: "";
            height: 18px; width: 18px;
            left: 4px; bottom: 4px;
            background-color: white;
            transition: .4s;
            border-radius: 50%;
        }
        input:checked + .slider { background-color: var(--success); }
        input:checked + .slider:before { transform: translateX(24px); }

        .btn-save {
            background: var(--primary);
            color: white;
            padding: 16px 32px;
            border: none;
            border-radius: 14px;
            font-size: 16px;
            font-weight: 700;
            cursor: pointer;
            transition: all 0.3s;
            display: inline-flex;
            align-items: center;
            gap: 10px;
            width: 100%;
            justify-content: center;
            margin-top: 20px;
        }
        .btn-save:hover { background: var(--fud-green-dark); transform: translateY(-2px); box-shadow: 0 10px 15px -3px rgba(15, 107, 58, 0.3); }
        
        .help-text { font-size: 13px; color: var(--text-muted); margin-top: 4px; }

        @media (max-width: 768px) {
            .grid-form { grid-template-columns: 1fr; }
            .form-group.full-width { grid-column: span 1; }
        }
    </style>
</head>
<body>
    <?php include_once __DIR__ . '/../includes/header.php'; ?>

    <div class="container">
        <div class="settings-header">
            <div>
                <h1>Global System Settings</h1>
                <p style="color: var(--text-muted);">Configure academic sessions and project submission rules.</p>
            </div>
            <a href="index.php" style="text-decoration: none; color: var(--primary); font-weight: 700;"><i class="fas fa-arrow-left"></i> Back</a>
        </div>

        <?php if ($message): ?>
            <div class="alert alert-<?= $message_type ?>">
                <i class="fas fa-<?= $message_type === 'success' ? 'check-circle' : 'exclamation-circle' ?>"></i>
                <?= htmlspecialchars((string)$message) ?>
            </div>
        <?php endif; ?>

        <form method="POST" action="">
            <div class="settings-card">
                <!-- Academic Settings -->
                <div class="form-section">
                    <h2 class="form-section-title"><i class="fas fa-calendar-alt"></i> Academic Session & Submissions</h2>
                    <div class="grid-form">
                        <div class="form-group">
                            <label for="current_session_select">Active Academic Session</label>
                            <select id="current_session_select" onchange="toggleNewSessionInput()">
                                <?php foreach ($known_sessions as $s): ?>
                                    <option value="<?= htmlspecialchars($s) ?>" <?= $s === $current_session_value ? 'selected' : '' ?>><?= htmlspecialchars($s) ?></option>
                                <?php endforeach; ?>
                                <option value="__new__">+ Add New Session...</option>
                            </select>
                            <input type="text" id="current_session_new" placeholder="e.g. 2027/2028" style="display:none; margin-top: 8px;">
                            <input type="hidden" id="current_session" name="current_session" value="<?= htmlspecialchars($current_session_value) ?>">
                            <p class="help-text">Switching this isolates student registrations, topics, allocations, and submissions to the selected session.</p>
                        </div>
                        <div class="form-group">
                            <label for="max_proposals_per_student">Max Topics per Student</label>
                            <input type="number" id="max_proposals_per_student" name="max_proposals_per_student" value="<?= htmlspecialchars($settings['max_proposals_per_student'] ?? '3') ?>" min="1" max="10">
                            <p class="help-text">Limit on how many topics a student can submit for validation.</p>
                        </div>
                    </div>
                </div>

                <!-- Validation Logic -->
                <div class="form-section">
                    <h2 class="form-section-title"><i class="fas fa-shield-halved"></i> Validation Rules</h2>
                    <div class="grid-form">
                        <div class="form-group">
                            <label for="similarity_review_threshold">Close-Match Threshold (%)</label>
                            <input type="number" id="similarity_review_threshold" name="similarity_review_threshold" value="<?= htmlspecialchars($settings['similarity_review_threshold'] ?? '60') ?>" min="30" max="95">
                            <p class="help-text">Meaning similarity at which an approved or archived project counts as a close match and is shown to the approver (and sent for AI review). Lower catches more rewordings but costs more AI checks.</p>
                        </div>
                        <div class="form-group">
                            <label for="similarity_duplicate_threshold">Automatic Duplicate Threshold (%)</label>
                            <input type="number" id="similarity_duplicate_threshold" name="similarity_duplicate_threshold" value="<?= htmlspecialchars($settings['similarity_duplicate_threshold'] ?? '92') ?>" min="31" max="100">
                            <p class="help-text">At or above this, a match is flagged as a duplicate without asking the AI (saves cost on obvious copies).</p>
                        </div>
                        <div class="form-group">
                            <label>AI Review</label>
                            <label class="toggle-switch">
                                <div class="switch">
                                    <input type="checkbox" name="ai_validation_enabled" <?= ($settings['ai_validation_enabled'] ?? '1') == '1' ? 'checked' : '' ?>>
                                    <span class="slider"></span>
                                </div>
                                <span>Use AI to confirm close matches</span>
                            </label>
                            <p class="help-text">When off, approvers still see close matches, but must judge them manually. No AI cost.</p>
                        </div>
                        <div class="form-group">
                            <label for="ai_daily_check_limit">Daily AI Review Limit</label>
                            <input type="number" id="ai_daily_check_limit" name="ai_daily_check_limit" value="<?= htmlspecialchars($settings['ai_daily_check_limit'] ?? '300') ?>" min="0" max="100000">
                            <p class="help-text">Most AI reviews the whole system may make per day. After that, close matches are shown for manual review. Each review costs a small fraction of a cent.</p>
                        </div>
                        <div class="form-group">
                            <label>Topic Modification</label>
                            <label class="toggle-switch">
                                <div class="switch">
                                    <input type="checkbox" name="allow_student_topic_edit" <?= ($settings['allow_student_topic_edit'] ?? '1') == '1' ? 'checked' : '' ?>>
                                    <span class="slider"></span>
                                </div>
                                <span>Allow students to revise rejected topics</span>
                            </label>
                            <p class="help-text">If disabled, a rejected topic cannot be reworded and resubmitted by the student. Pending topics are never editable by students.</p>
                        </div>
                    </div>
                </div>

                <!-- AI usage -->
                <div class="form-section">
                    <h2 class="form-section-title"><i class="fas fa-coins"></i> AI Usage (last 30 days)</h2>
                    <?php if ($ai_usage === null): ?>
                        <p class="help-text">Not available until the <a href="sa_db_upgrade.php">Database Upgrade</a> has been run.</p>
                    <?php else: ?>
                        <div class="grid-form">
                            <div class="form-group"><label>Topic checks run</label><div style="font-size:22px;font-weight:700;"><?= number_format((int)$ai_usage['checks_30d']) ?></div></div>
                            <div class="form-group"><label>AI reviews (today / 30 days)</label><div style="font-size:22px;font-weight:700;"><?= (int)$ai_usage['judge_today'] ?> / <?= number_format((int)$ai_usage['judge_calls']) ?></div></div>
                            <div class="form-group"><label>Titles fingerprinted</label><div style="font-size:22px;font-weight:700;"><?= number_format((int)$ai_usage['embedded_titles']) ?></div></div>
                            <div class="form-group"><label>Estimated cost</label><div style="font-size:22px;font-weight:700;">$<?= number_format((float)$ai_usage['est_cost'], 4) ?></div></div>
                        </div>
                        <p class="help-text">Tokens: <?= number_format((int)$ai_usage['judge_in']) ?> in / <?= number_format((int)$ai_usage['judge_out']) ?> out for reviews, <?= number_format((int)$ai_usage['embed_in']) ?> for fingerprints. Estimate at OpenAI list prices<?= (int)$ai_usage['other_provider_calls'] ? '; ' . (int)$ai_usage['other_provider_calls'] . ' fallback review(s) by Claude are not priced here' : '' ?>. Your provider's billing page is the authority.</p>
                    <?php endif; ?>
                </div>

                <!-- Global Announcements -->
                <div class="form-section">
                    <h2 class="form-section-title"><i class="fas fa-bullhorn"></i> System Announcement</h2>
                    <div class="form-group full-width">
                        <label for="system_announcement">Dashboard Banner Text</label>
                        <textarea id="system_announcement" name="system_announcement" rows="3" placeholder="Enter announcement for all users..."><?= htmlspecialchars($settings['system_announcement'] ?? '') ?></textarea>
                        <p class="help-text">This message will appear on Student, Supervisor, and Coordinator dashboards.</p>
                    </div>
                </div>

                <button type="submit" name="update_settings" class="btn-save">
                    <i class="fas fa-save"></i> Save Global Configurations
                </button>
            </div>
        </form>
    </div>

    <?php include_once __DIR__ . '/../includes/footer.php'; ?>

    <script>
        function toggleNewSessionInput() {
            const select = document.getElementById('current_session_select');
            const newInput = document.getElementById('current_session_new');
            if (select.value === '__new__') {
                newInput.style.display = 'block';
                newInput.required = true;
                newInput.focus();
            } else {
                newInput.style.display = 'none';
                newInput.required = false;
            }
        }

        document.querySelector('form').addEventListener('submit', function (e) {
            const select = document.getElementById('current_session_select');
            const newInput = document.getElementById('current_session_new');
            const hidden = document.getElementById('current_session');

            if (select.value === '__new__') {
                const newVal = newInput.value.trim();
                if (!newVal) {
                    e.preventDefault();
                    alert('Please enter the new academic session.');
                    newInput.focus();
                    return;
                }
                hidden.value = newVal;
            } else {
                hidden.value = select.value;
            }
            const activeSession = <?= json_encode($current_session_value) ?>;
            if (hidden.value !== activeSession && !confirm('Switch the active session from ' + activeSession + ' to ' + hidden.value + '?\n\n'
                + 'Students of ' + activeSession + ' become read-only: they can log in and view their records, but cannot submit topics or upload files, '
                + 'and coordinators and supervisors will work with ' + hidden.value + ' students only.\n\nNothing is deleted, and switching back reopens ' + activeSession + '.')) {
                e.preventDefault();
            }
        });
    </script>
</body>
</html>
