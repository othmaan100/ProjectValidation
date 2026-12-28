<?php
require_once __DIR__ . '/session.php';
pv_session_start();
require_once __DIR__ . '/security.php';

// Dynamically determine the project root URL path
$script_directory = str_replace('\\', '/', dirname(__DIR__));
$document_root = str_replace('\\', '/', $_SERVER['DOCUMENT_ROOT']);
$base_path = str_replace($document_root, '', $script_directory);
$base_path = '/' . ltrim($base_path, '/') . '/';
$base_path = str_replace('//', '/', $base_path);
if (!defined('PROJECT_ROOT')) {
    define('PROJECT_ROOT', $base_path);
}

// Set session timeout to 30 minutes
$inactive = 1800; // 30 minutes in seconds
if (isset($_SESSION['timeout'])) {
    $session_life = time() - $_SESSION['timeout'];
    if ($session_life > $inactive) {
        session_unset();
        session_destroy();
        header("Location: " . PROJECT_ROOT);
        exit();
    }
}
$_SESSION['timeout'] = time();

// Check if user is logged in
if (!isset($_SESSION['user_id'], $_SESSION['role'])) {
    header("Location: " . PROJECT_ROOT);
    exit();
}

// Fetch role from session
$role = $_SESSION['role'];

// Each role may only use pages in its own folder (matched on the exact folder name).
$pv_role_areas = [
    'fpc'   => ['dir' => 'faculty_project_coordinator',    'home' => 'faculty_project_coordinator/fpc_dashboard.php'],
    'dpc'   => ['dir' => 'department_project_coordinator', 'home' => 'department_project_coordinator/index.php'],
    'hod'   => ['dir' => 'hod',                            'home' => 'hod/index.php'],
    'sup'   => ['dir' => 'supervisor',                     'home' => 'supervisor/sup_dashboard.php'],
    'stu'   => ['dir' => 'student',                        'home' => 'student/stu_dashboard.php'],
    'admin' => ['dir' => 'super_admin',                    'home' => 'super_admin/sa_dashboard.php'],
    'lib'   => ['dir' => 'library',                        'home' => 'library/lib_dashboard.php'],
    'ext'   => ['dir' => 'external_examiner',              'home' => 'external_examiner/index.php'],
    'guest' => ['dir' => null,                             'home' => 'library/guest_catalog.php'],
];

if (!isset($pv_role_areas[$role])) {
    // Unknown role: never let it through.
    session_unset();
    session_destroy();
    header("Location: " . PROJECT_ROOT);
    exit();
}

$pv_script = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? $_SERVER['PHP_SELF']);
$pv_page = basename($pv_script);
$pv_dir = basename(dirname($pv_script));
$pv_in_root = (rtrim(dirname($pv_script), '/') . '/') === PROJECT_ROOT;

// Pages every logged-in role may open (they do their own permission checks).
$pv_shared_page = ($pv_in_root && in_array($pv_page, ['change_password.php', 'file.php', 'app_messages.php'], true))
    || $pv_dir === 'evaluation';

if ($role === 'guest') {
    // Temporary library visitors may only browse the catalogue.
    $pv_allowed = ($pv_in_root && $pv_page === 'file.php')
        || ($pv_dir === 'library' && $pv_page === 'guest_catalog.php');
} else {
    $pv_allowed = $pv_shared_page || $pv_dir === $pv_role_areas[$role]['dir'];
}

if (!$pv_allowed) {
    header("Location: " . PROJECT_ROOT . $pv_role_areas[$role]['home']);
    exit();
}

// Users still on a default/guessable password must change it before anything else.
if (!empty($_SESSION['must_change_password']) && !($pv_in_root && $pv_page === 'change_password.php')) {
    header("Location: " . PROJECT_ROOT . "change_password.php");
    exit();
}

// CSRF protection for every form and AJAX POST on authenticated pages.
pv_protect_page();
