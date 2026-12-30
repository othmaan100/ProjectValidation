<?php
require_once __DIR__ . '/includes/session.php'; pv_session_start();
include __DIR__ . '/includes/database.php';
include __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/security.php';

// Handle login form submission
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'login') {
    // CSRF Verification
    if (!isset($_POST['csrf_token']) || !verify_csrf_token($_POST['csrf_token'])) {
        $error_message = "Session expired or invalid request. Please refresh and try again.";
    } else {
        $input_username = trim($_POST['username']);
        // Passwords are checked exactly as typed; the trimmed form is also accepted for older
        // passwords. (Trimming alone locked out anyone whose password starts or ends with a space.)
        $raw_password = (string)($_POST['password'] ?? '');
        $input_password = trim($raw_password);
        $blocked_for = pv_login_blocked_for($input_username);

        if (empty($input_username) || empty($input_password)) {
            $error_message = "Please fill in all required fields.";
        } elseif ($blocked_for > 0) {
            $error_message = pv_login_blocked_message($blocked_for);
        } else {
            try {
                $stmt = $conn->prepare("SELECT * FROM users WHERE username = ? AND is_active = '1'");
                $stmt->execute([$input_username]);
                $user = $stmt->fetch(PDO::FETCH_ASSOC);
                
                $password_ok = false;
                if ($user && password_verify($raw_password, $user['password'])) {
                    $password_ok = true;
                    $input_password = $raw_password;
                } elseif ($user && $raw_password !== $input_password && password_verify($input_password, $user['password'])) {
                    $password_ok = true;
                }
                if ($password_ok) {
                    // Anything that identifies the account is a guessable password for it.
                    $identifiers = [$user['username']];
                    $must_change = false;
                    if ($user['role'] === 'stu') {
                        $stmt = $conn->prepare("SELECT reg_no, first_login FROM students WHERE id = ?");
                        $stmt->execute([$user['id']]);
                        $stu = $stmt->fetch(PDO::FETCH_ASSOC);
                        if ($stu) {
                            $identifiers[] = $stu['reg_no'];
                            $must_change = (int)$stu['first_login'] === 1;
                        }
                    } elseif ($user['role'] === 'sup') {
                        $stmt = $conn->prepare("SELECT staff_no FROM supervisors WHERE id = ?");
                        $stmt->execute([$user['id']]);
                        $identifiers[] = $stmt->fetchColumn();
                    }
                    $must_change = $must_change || pv_is_weak_password($input_password, $identifiers);

                    pv_login_succeeded($input_username);
                    pv_begin_login_session();

                    $_SESSION['user_id'] = $user['id'];
                    $_SESSION['username'] = $user['username'];
                    $_SESSION['role'] = $user['role'];
                    $_SESSION['department'] = $user['department'];
                    $_SESSION['name'] = $user['name'];
                    $_SESSION['email'] = $user['email'];
                    $_SESSION['faculty_id'] = $user['faculty_id'];
                    $_SESSION['logged_in'] = true;
                    $_SESSION['login_time'] = time();
                    if ($must_change) {
                        $_SESSION['must_change_password'] = true;
                    }
                    
                    $update_stmt = $conn->prepare("UPDATE users SET first_login = NOW(), session = ? WHERE id = ?");
                    $session_id = session_id();
                    $update_stmt->execute([$session_id, $user['id']]);
                    
                    // Redirect to the role's dashboard
                    $location = pv_role_home($user['role']) ?? "index.php";
                    if ($must_change) {
                        $location = "change_password.php";
                    }
                    header("Location: $location");
                    exit();
                } else {
                    // Check Temporary Access Table. Codes are one-time use, as printed on the slip:
                    // once a code has been used to log in it can't be used again.
                    $stmt = $conn->prepare("SELECT * FROM library_temp_access WHERE username = ? AND passcode = ? AND (is_used = 0 OR is_used IS NULL)");
                    $stmt->execute([$input_username, $input_password]);
                    $temp = $stmt->fetch(PDO::FETCH_ASSOC);

                    if ($temp) {
                        // Mark as used for accounting
                        $stmt = $conn->prepare("UPDATE library_temp_access SET is_used = 1, used_at = NOW() WHERE id = ?");
                        $stmt->execute([$temp['id']]);

                        pv_login_succeeded($input_username);
                        pv_begin_login_session();

                        $_SESSION['user_id'] = $temp['id'];
                        $_SESSION['username'] = $temp['username'];
                        $_SESSION['role'] = 'guest'; // Special role
                        $_SESSION['name'] = 'Guest Student';
                        $_SESSION['logged_in'] = true;
                        $_SESSION['is_temp'] = true; // Mark as temporary
                        $_SESSION['login_time'] = time();

                        header("Location: library/guest_catalog.php");
                        exit();
                    } else {
                        pv_login_failed($input_username);
                        $error_message = "Invalid username or password.";
                    }
                }
            } catch(PDOException $e) {
                error_log('Login error: ' . $e->getMessage());
                $error_message = "Authentication error. Please try again later.";
            }
        }
    }
}

// Handle logout
if (isset($_GET['logout'])) {
    if (isset($_SESSION['user_id'])) {
        if (isset($_SESSION['is_temp']) && $_SESSION['is_temp'] === true) {
            // Expire temporary passcode automatically
            $stmt = $conn->prepare("DELETE FROM library_temp_access WHERE id = ?");
            $stmt->execute([$_SESSION['user_id']]);
        } else {
            $stmt = $conn->prepare("UPDATE users SET session = NULL WHERE id = ?");
            $stmt->execute([$_SESSION['user_id']]);
        }
    }
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
    header("Location: index.php?logged_out=1");
    exit();
}

$is_logged_in = isset($_SESSION['logged_in']) && $_SESSION['logged_in'] === true;

// Already logged in: go straight to the dashboard instead of showing a "Welcome back" page.
// An idle session (same 30-minute limit as includes/auth.php) or an unknown role is ended first,
// so the login form is shown.
if ($is_logged_in) {
    $idle_expired = isset($_SESSION['timeout']) && (time() - $_SESSION['timeout']) > 1800;
    $home = pv_role_home($_SESSION['role'] ?? '');
    if (!$idle_expired && $home !== null) {
        header('Location: ' . (!empty($_SESSION['must_change_password']) ? 'change_password.php' : $home));
        exit();
    }
    $_SESSION = [];
    session_regenerate_id(true);
    $is_logged_in = false;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="stylesheet" href="assets/css/theme.css?v=4">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#0a4d2a">
    <title>Sign in | Project Validation System | Federal University Dutse</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }

        body {
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 24px;
            background:
                radial-gradient(circle at 0% 0%, rgba(212, 167, 44, 0.12), transparent 40%),
                radial-gradient(circle at 100% 100%, rgba(15, 107, 58, 0.12), transparent 45%),
                var(--bg-body);
        }

        .login-shell {
            width: 100%;
            max-width: 980px;
            display: grid;
            grid-template-columns: 1fr 1.1fr;
            background: #fff;
            border-radius: 20px;
            box-shadow: 0 25px 50px -12px rgba(7, 54, 29, 0.18);
            overflow: hidden;
            border-top: 5px solid var(--fud-gold);
        }

        /* ---------- Left: university panel ---------- */
        .brand-panel {
            background: linear-gradient(160deg, var(--fud-green) 0%, var(--fud-green-dark) 60%, var(--fud-green-darker) 100%);
            color: #fff;
            padding: 48px 40px;
            display: flex;
            flex-direction: column;
            gap: 28px;
        }

        .brand-head { display: flex; align-items: center; gap: 14px; }
        .brand-mark {
            width: 56px; height: 56px; flex-shrink: 0;
            border-radius: 14px;
            background: var(--fud-gold);
            color: var(--fud-green-darker);
            display: flex; align-items: center; justify-content: center;
            font-weight: 800; font-size: 18px; letter-spacing: 0.5px;
        }
        .brand-name { font-size: 20px; font-weight: 700; line-height: 1.2; }
        .brand-sub { font-size: 13px; opacity: 0.85; margin-top: 2px; }

        .brand-panel h1 { font-size: 28px; line-height: 1.25; font-weight: 700; }
        .brand-panel h1 span { color: var(--fud-gold); }
        .brand-panel p { font-size: 15px; line-height: 1.6; opacity: 0.9; }

        .feature-list { list-style: none; display: grid; gap: 14px; margin-top: auto; }
        .feature-item { display: flex; align-items: center; gap: 12px; font-size: 14.5px; }
        .feature-item i {
            width: 34px; height: 34px; flex-shrink: 0;
            border-radius: 10px;
            background: rgba(212, 167, 44, 0.18);
            color: var(--fud-gold);
            display: flex; align-items: center; justify-content: center;
            font-size: 14px;
        }

        /* ---------- Right: sign-in form ---------- */
        .form-panel { padding: 48px 48px 36px; display: flex; flex-direction: column; justify-content: center; }

        /* Compact brand shown only on small screens, where the left panel is hidden */
        .mobile-brand { display: none; }

        .form-header { margin-bottom: 28px; }
        .form-header h2 { font-size: 26px; color: var(--fud-green-darker); margin-bottom: 6px; }
        .form-header p { color: var(--text-muted); font-size: 15px; }

        .form-group { margin-bottom: 20px; }
        .form-group label {
            display: block;
            font-size: 14px; font-weight: 600;
            color: var(--text-main);
            margin-bottom: 7px;
        }
        .input-wrap { position: relative; }
        .input-wrap > i {
            position: absolute; left: 16px; top: 50%;
            transform: translateY(-50%);
            color: var(--text-muted);
            pointer-events: none;
        }
        .input-wrap input {
            width: 100%;
            padding: 14px 16px 14px 46px;
            border: 1.5px solid var(--border-color);
            border-radius: 12px;
            font-size: 16px; /* 16px stops iPhones zooming in on focus */
            font-family: inherit;
            color: var(--text-main);
            background: #f9fbfa;
            transition: border-color 0.2s, box-shadow 0.2s, background 0.2s;
        }
        .input-wrap input:focus {
            outline: none;
            border-color: var(--fud-green);
            background: #fff;
            box-shadow: 0 0 0 4px rgba(15, 107, 58, 0.12);
        }
        .input-wrap input.has-toggle { padding-right: 52px; }

        .toggle-pass {
            position: absolute; right: 6px; top: 50%;
            transform: translateY(-50%);
            width: 42px; height: 42px;
            border: none; background: transparent;
            border-radius: 10px;
            color: var(--text-muted);
            cursor: pointer;
            font-size: 16px;
        }
        .toggle-pass:hover { color: var(--fud-green); background: var(--fud-green-soft); }

        .btn-login {
            width: 100%;
            margin-top: 6px;
            padding: 15px;
            background: var(--fud-green);
            color: #fff;
            border: none;
            border-radius: 12px;
            font-size: 17px; font-weight: 600;
            font-family: inherit;
            cursor: pointer;
            display: flex; align-items: center; justify-content: center; gap: 10px;
            box-shadow: 0 10px 18px -6px rgba(15, 107, 58, 0.45);
            transition: background 0.2s, transform 0.2s;
        }
        .btn-login:hover { background: var(--fud-green-dark); transform: translateY(-1px); }
        .btn-login:disabled { opacity: 0.75; cursor: wait; transform: none; }

        .alert {
            padding: 13px 16px;
            border-radius: 12px;
            margin-bottom: 22px;
            font-size: 14.5px;
            display: flex; align-items: flex-start; gap: 10px;
            line-height: 1.45;
        }
        .alert i { margin-top: 2px; }
        .alert-error { background: #fef2f2; color: var(--fud-danger); border-left: 4px solid var(--fud-danger); }
        .alert-success { background: #f0fdf4; color: var(--fud-success); border-left: 4px solid var(--fud-success); }

        .help-note {
            margin-top: 26px;
            padding-top: 18px;
            border-top: 1px solid var(--border-color);
            font-size: 13.5px;
            color: var(--text-muted);
            text-align: center;
            line-height: 1.5;
        }

        @media (max-width: 860px) {
            body { padding: 0; align-items: stretch; background: #fff; }
            .login-shell {
                grid-template-columns: 1fr;
                border-radius: 0;
                box-shadow: none;
                border-top: none;
                min-height: 100vh;
            }
            .brand-panel { display: none; }
            .form-panel { padding: 0 22px 28px; justify-content: flex-start; }
            .mobile-brand {
                display: flex; align-items: center; gap: 12px;
                margin: 0 -22px 28px;
                padding: 18px 22px;
                background: linear-gradient(160deg, var(--fud-green), var(--fud-green-dark));
                border-bottom: 4px solid var(--fud-gold);
                color: #fff;
            }
            .mobile-brand .brand-mark { width: 44px; height: 44px; font-size: 15px; border-radius: 11px; }
            .mobile-brand .brand-name { font-size: 17px; }
            .mobile-brand .brand-sub { font-size: 12.5px; }
            .form-header h2 { font-size: 23px; }
        }
    </style>
</head>
<body>
    <main class="login-shell">
        <section class="brand-panel" aria-label="Federal University Dutse">
            <div class="brand-head">
                <div class="brand-mark" aria-hidden="true">FUD</div>
                <div>
                    <div class="brand-name">Federal University Dutse</div>
                    <div class="brand-sub">Final-Year Project Management</div>
                </div>
            </div>
            <div>
                <h1>Project Topic <span>Validation</span> System</h1>
                <p style="margin-top: 12px;">Every final-year topic is checked against this session's approved topics and past projects, so each student's work is original.</p>
            </div>
            <ul class="feature-list">
                <li class="feature-item"><i class="fas fa-magnifying-glass"></i> Originality check on every topic</li>
                <li class="feature-item"><i class="fas fa-user-check"></i> Supervisor and coordinator approval</li>
                <li class="feature-item"><i class="fas fa-file-arrow-up"></i> Report submission and review</li>
                <li class="feature-item"><i class="fas fa-award"></i> Defense scoring and final results</li>
            </ul>
        </section>

        <section class="form-panel">
            <div class="mobile-brand">
                <div class="brand-mark" aria-hidden="true">FUD</div>
                <div>
                    <div class="brand-name">Federal University Dutse</div>
                    <div class="brand-sub">Project Validation System</div>
                </div>
            </div>

            <div class="form-header">
                <h2>Sign in</h2>
                <p>Use the username and password given to you by your department.</p>
            </div>

            <?php if (isset($error_message)): ?>
                <div class="alert alert-error" role="alert">
                    <i class="fas fa-circle-exclamation"></i> <span><?php echo htmlspecialchars($error_message, ENT_QUOTES, 'UTF-8'); ?></span>
                </div>
            <?php endif; ?>

            <?php if (isset($_GET['logged_out'])): ?>
                <div class="alert alert-success" role="status">
                    <i class="fas fa-circle-check"></i> <span>You have been signed out.</span>
                </div>
            <?php endif; ?>

            <form method="POST" id="loginForm">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="login">
                <div class="form-group">
                    <label for="username">Username or registration number</label>
                    <div class="input-wrap">
                        <input type="text" id="username" name="username" autocomplete="username" autocapitalize="none" spellcheck="false" required autofocus>
                        <i class="fas fa-user" aria-hidden="true"></i>
                    </div>
                </div>
                <div class="form-group">
                    <label for="password">Password</label>
                    <div class="input-wrap">
                        <input type="password" id="password" name="password" class="has-toggle" autocomplete="current-password" required>
                        <i class="fas fa-lock" aria-hidden="true"></i>
                        <button type="button" class="toggle-pass" id="togglePass" aria-label="Show password" aria-pressed="false">
                            <i class="fas fa-eye"></i>
                        </button>
                    </div>
                </div>
                <button type="submit" class="btn-login" id="loginBtn">
                    <i class="fas fa-right-to-bracket"></i> <span>Sign in</span>
                </button>
            </form>

            <p class="help-note">
                Forgotten your password or locked out? Ask your Department Project Coordinator or the System Administrator to reset it.
            </p>
        </section>
    </main>

    <script>
        (function () {
            var pass = document.getElementById('password');
            var toggle = document.getElementById('togglePass');
            toggle.addEventListener('click', function () {
                var show = pass.type === 'password';
                pass.type = show ? 'text' : 'password';
                toggle.setAttribute('aria-pressed', show ? 'true' : 'false');
                toggle.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
                toggle.firstElementChild.className = show ? 'fas fa-eye-slash' : 'fas fa-eye';
            });
            document.getElementById('loginForm').addEventListener('submit', function () {
                var btn = document.getElementById('loginBtn');
                btn.disabled = true;
                btn.lastElementChild.textContent = 'Signing in…';
            });
            // Coming back with the browser's Back button must not leave the button stuck.
            window.addEventListener('pageshow', function () {
                var btn = document.getElementById('loginBtn');
                btn.disabled = false;
                btn.lastElementChild.textContent = 'Sign in';
            });
        })();
    </script>
</body>
</html>
