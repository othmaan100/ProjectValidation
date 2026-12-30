<?php
/**
 * Password change page for every role.
 * Users who logged in with a default or guessable password (their reg no / staff no /
 * username, TempPassword123, 1234, ...) are sent here by includes/auth.php and can't
 * open any other page until they have chosen a proper password.
 */
require_once __DIR__ . '/includes/session.php'; pv_session_start();
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/database.php';

if ($_SESSION['role'] === 'guest') {
    header("Location: " . PROJECT_ROOT . "library/guest_catalog.php");
    exit();
}

$homes = [
    'stu'   => 'student/index.php',
    'dpc'   => 'department_project_coordinator/index.php',
    'hod'   => 'hod/index.php',
    'fpc'   => 'faculty_project_coordinator/index.php',
    'sup'   => 'supervisor/index.php',
    'admin' => 'super_admin/index.php',
    'lib'   => 'library/index.php',
    'ext'   => 'external_examiner/index.php',
];
$user_id = $_SESSION['user_id'];
$role = $_SESSION['role'];
$forced = !empty($_SESSION['must_change_password']);
$error = '';

$stmt = $conn->prepare("SELECT username, password FROM users WHERE id = ?");
$stmt->execute([$user_id]);
$account = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$account) {
    header("Location: " . PROJECT_ROOT . "index.php?logout=1");
    exit();
}

// Values a new password must not equal
$identifiers = [$account['username']];
if ($role === 'stu') {
    $s = $conn->prepare("SELECT reg_no FROM students WHERE id = ?");
    $s->execute([$user_id]);
    $identifiers[] = $s->fetchColumn();
} elseif ($role === 'sup') {
    $s = $conn->prepare("SELECT staff_no FROM supervisors WHERE id = ?");
    $s->execute([$user_id]);
    $identifiers[] = $s->fetchColumn();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $current = $_POST['current_password'] ?? '';
    $new = $_POST['new_password'] ?? '';
    $confirm = $_POST['confirm_password'] ?? '';

    if (!password_verify($current, $account['password'])) {
        $error = 'Your current password is incorrect.';
    } elseif (password_verify($new, $account['password'])) {
        $error = 'The new password must be different from your current password.';
    } elseif (($problem = pv_new_password_problem($new, $confirm, $identifiers)) !== '') {
        $error = $problem;
    } else {
        try {
            $conn->beginTransaction();
            $stmt = $conn->prepare("UPDATE users SET password = ? WHERE id = ?");
            $stmt->execute([password_hash($new, PASSWORD_DEFAULT), $user_id]);
            if ($role === 'stu') {
                $stmt = $conn->prepare("UPDATE students SET first_login = 0 WHERE id = ?");
                $stmt->execute([$user_id]);
            }
            $conn->commit();

            unset($_SESSION['must_change_password']);
            session_regenerate_id(true);
            header("Location: " . PROJECT_ROOT . ($homes[$role] ?? 'index.php') . "?pwd_updated=1");
            exit();
        } catch (Exception $e) {
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }
            $error = safe_error($e);
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="stylesheet" href="assets/css/theme.css?v=2">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Change Password | Project Validation System</title>
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@400;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: 'Outfit', sans-serif; background: radial-gradient(circle at top right, #f8fafc, #e2e8f0); min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 20px; color: #1e293b; }
        .card { background: #fff; border-radius: 20px; box-shadow: 0 20px 50px rgba(15, 23, 42, 0.12); padding: 40px; width: 100%; max-width: 440px; }
        .icon { width: 56px; height: 56px; border-radius: 16px; background: var(--fud-green-soft); color: var(--fud-green); display: flex; align-items: center; justify-content: center; font-size: 24px; margin-bottom: 18px; }
        h1 { font-size: 24px; margin-bottom: 8px; }
        p.lead { color: #64748b; font-size: 15px; line-height: 1.5; margin-bottom: 24px; }
        .notice { background: #fff7ed; border: 1px solid #fed7aa; color: #9a3412; padding: 12px 14px; border-radius: 12px; font-size: 14px; margin-bottom: 20px; line-height: 1.45; }
        .error { background: #fef2f2; border: 1px solid #fecaca; color: #b91c1c; padding: 12px 14px; border-radius: 12px; font-size: 14px; margin-bottom: 20px; }
        label { display: block; font-weight: 600; font-size: 14px; margin-bottom: 6px; }
        input[type=password] { width: 100%; padding: 12px 14px; border: 2px solid #e2e8f0; border-radius: 12px; font-size: 15px; margin-bottom: 16px; font-family: inherit; }
        input[type=password]:focus { outline: none; border-color: var(--fud-green); }
        .hint { color: #64748b; font-size: 13px; margin: -8px 0 18px; }
        button { width: 100%; padding: 13px; background: var(--fud-green); color: #fff; border: none; border-radius: 12px; font-size: 16px; font-weight: 700; cursor: pointer; font-family: inherit; }
        button:hover { background: var(--fud-green); }
        .links { display: flex; justify-content: space-between; margin-top: 18px; font-size: 14px; }
        .links a { color: var(--fud-green); text-decoration: none; font-weight: 600; }
    </style>
</head>
<body>
    <div class="card">
        <div class="icon"><i class="fas fa-key"></i></div>
        <h1>Change your password</h1>
        <p class="lead">Signed in as <strong><?= htmlspecialchars($account['username']) ?></strong>.</p>

        <?php if ($forced): ?>
            <div class="notice"><i class="fas fa-shield-halved"></i> You signed in with a default or easy-to-guess password. Please choose a new one to continue.</div>
        <?php endif; ?>
        <?php if ($error): ?>
            <div class="error"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <form method="POST" autocomplete="off">
            <label for="current_password">Current password</label>
            <input type="password" id="current_password" name="current_password" required>

            <label for="new_password">New password</label>
            <input type="password" id="new_password" name="new_password" minlength="8" required>
            <div class="hint">At least 8 characters, and not your username, registration or staff number.</div>

            <label for="confirm_password">Confirm new password</label>
            <input type="password" id="confirm_password" name="confirm_password" minlength="8" required>

            <button type="submit">Update password</button>
        </form>

        <div class="links">
            <?php if (!$forced): ?>
                <a href="<?= PROJECT_ROOT . ($homes[$role] ?? 'index.php') ?>"><i class="fas fa-arrow-left"></i> Back</a>
            <?php else: ?>
                <span></span>
            <?php endif; ?>
            <a href="<?= PROJECT_ROOT ?>index.php?logout=1">Log out</a>
        </div>
    </div>
</body>
</html>
