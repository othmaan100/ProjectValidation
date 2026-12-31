<?php
require_once __DIR__ . '/_role.php'; // Shared by the DPC and HOD pages: see _role.php.
include_once __DIR__ .'/../includes/auth.php';
include_once __DIR__ .'/../includes/database.php';
include_once __DIR__ .'/../includes/dashboard_attention.php';

// Redirect if user is not DPC
if ($_SESSION['role'] !== PV_COORD_ROLE) {
    header("Location: " . PROJECT_ROOT);
    exit();
}

// Fetch DPC Info and Department
$stmt = $conn->prepare("SELECT u.*, d.department_name 
                        FROM users u 
                        LEFT JOIN departments d ON u.department = d.id 
                        WHERE u.id = ?");
$stmt->execute([$_SESSION['user_id']]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);

$dept_id = $user['department'];
$dept_name = $user['department_name'] ?? "Unknown Department";
$userName = $user['name'] ?? $user['username'];

// Statistics - active academic session only, so the dashboard starts fresh when the
// Super Admin switches to a new session (earlier sessions' records are kept, not counted)
// 1. Total Students in Department
$stmt = $conn->prepare("SELECT COUNT(*) FROM students WHERE department = ? AND session = ?");
$stmt->execute([$dept_id, $current_session]);
$total_students = $stmt->fetchColumn();

// 2. Count topics within this department (using join)
$stmt = $conn->prepare("SELECT COUNT(*) FROM project_topics pt JOIN students s ON pt.student_id = s.id WHERE s.department = ? AND s.session = ?");
$stmt->execute([$dept_id, $current_session]);
$total_topics = $stmt->fetchColumn();

// 3. Pending topics in department
$stmt = $conn->prepare("SELECT COUNT(*) FROM project_topics pt JOIN students s ON pt.student_id = s.id WHERE s.department = ? AND s.session = ? AND pt.status = 'pending'");
$stmt->execute([$dept_id, $current_session]);
$pending_topics = $stmt->fetchColumn();

// 4. Approved topics in department
$stmt = $conn->prepare("SELECT COUNT(*) FROM project_topics pt JOIN students s ON pt.student_id = s.id WHERE s.department = ? AND s.session = ? AND pt.status = 'approved'");
$stmt->execute([$dept_id, $current_session]);
$approved_topics = $stmt->fetchColumn();

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= PV_COORD_LABEL ?> Dashboard - Project Validation System</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background: #f0f2f5;
            min-height: 100vh;
        }

        .dashboard-container {
            max-width: 1200px;
            margin: 0 auto;
            padding: 30px 20px;
        }

        /* Hero Section */
        .hero {
            background: linear-gradient(135deg, var(--fud-green-dark) 0%, var(--fud-green) 100%);
            padding: 40px;
            border-radius: 20px;
            color: white;
            margin-bottom: 30px;
            box-shadow: 0 10px 20px rgba(0,0,0,0.1);
            position: relative;
            overflow: hidden;
        }

        .hero::after {
            content: '';
            position: absolute;
            top: -50px;
            right: -50px;
            width: 200px;
            height: 200px;
            background: rgba(255,255,255,0.1);
            border-radius: 50%;
        }

        .hero h1 { font-size: 32px; margin-bottom: 10px; }
        .hero p { font-size: 18px; opacity: 0.9; }

        /* Stats Grid */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 20px;
            margin-bottom: 30px;
        }

        .stat-card {
            background: white;
            padding: 25px;
            border-radius: 15px;
            box-shadow: 0 4px 6px rgba(0,0,0,0.05);
            display: flex;
            align-items: center;
            gap: 20px;
            transition: transform 0.3s;
        }

        .stat-card:hover { transform: translateY(-5px); }

        .stat-icon {
            width: 60px;
            height: 60px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 24px;
            color: white;
        }

        .icon-blue { background: var(--fud-green); }
        .icon-yellow { background: var(--fud-gold); }
        .icon-green { background: var(--fud-success); }
        .icon-purple { background: var(--fud-gold-dark); }

        .stat-info h3 { font-size: 28px; color: #333; margin-bottom: 2px; }
        .stat-info p { font-size: 14px; color: #777; font-weight: 600; text-transform: uppercase; }

        /* Action Grid */
        .action-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(min(350px, 100%), 1fr));
            gap: 25px;
        }

        .action-card {
            background: white;
            padding: 30px;
            border-radius: 20px;
            box-shadow: 0 4px 6px rgba(0,0,0,0.05);
            display: flex;
            flex-direction: column;
            gap: 15px;
            border: 1px solid rgba(0,0,0,0.05);
            transition: all 0.3s;
        }

        .action-card:hover {
            box-shadow: 0 15px 30px rgba(0,0,0,0.1);
        }

        .action-card i {
            font-size: 40px;
            color: var(--fud-green);
            margin-bottom: 10px;
        }

        .action-card h2 { font-size: 22px; color: var(--fud-green-darker); }
        .action-card p { font-size: 15px; color: #666; line-height: 1.6; }

        .action-btn {
            margin-top: auto;
            display: inline-flex;
            align-items: center;
            gap: 10px;
            padding: 12px 25px;
            background: var(--fud-green);
            color: white;
            text-decoration: none;
            border-radius: 10px;
            font-weight: 600;
            transition: background 0.3s;
        }

        .action-btn:hover { background: var(--fud-green-dark); }

        @media (max-width: 768px) {
            .hero { padding: 30px 20px; }
            .hero h1 { font-size: 24px; }
        }
    </style>
</head>
<body>
    <?php include_once __DIR__ .'/../includes/header.php'; ?>

    <div class="dashboard-container">
        <!-- Hero Section -->
        <div class="hero">
            <h1>Welcome back, <?php echo htmlspecialchars($userName); ?></h1>
            <p><?= htmlspecialchars(PV_COORD_TITLE) ?> | <strong><?php echo htmlspecialchars($dept_name); ?></strong> | Session <strong><?php echo htmlspecialchars($current_session); ?></strong></p>
        </div>

        <?php pv_render_attention(pv_dept_attention_items($conn, $dept_id, $current_session, PV_COORD_ROLE)); ?>

        <!-- Stats Grid -->
        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-icon icon-blue"><i class="fas fa-user-graduate"></i></div>
                <div class="stat-info"><h3><?php echo $total_students; ?></h3><p>Total Students</p></div>
            </div>
            <div class="stat-card">
                <div class="stat-icon icon-yellow"><i class="fas fa-clock"></i></div>
                <div class="stat-info"><h3><?php echo $pending_topics; ?></h3><p>Topics Pending</p></div>
            </div>
            <div class="stat-card">
                <div class="stat-icon icon-green"><i class="fas fa-check-double"></i></div>
                <div class="stat-info"><h3><?php echo $approved_topics; ?></h3><p>Approved Topics</p></div>
            </div>
            <div class="stat-card">
                <div class="stat-icon icon-purple"><i class="fas fa-file-alt"></i></div>
                <div class="stat-info"><h3><?php echo $total_topics; ?></h3><p>Total Submissions</p></div>
            </div>
        </div>

        <!-- Main Actions -->
        <div class="action-grid">
            <div class="action-card">
                <i class="fas fa-tasks"></i>
                <h2>Validate Topics</h2>
                <p>Review student topic submissions, perform similarity checks against past projects, and approve or request revisions.</p>
                <a href="<?= PV_COORD_PREFIX ?>topic_validation.php" class="action-btn">Launch Validation Page <i class="fas fa-arrow-right"></i></a>
            </div>
            <div class="action-card">
                <i class="fas fa-user-friends"></i>
                <h2>Manage Students</h2>
                <p>View and manage all students in your department. Register new students or update their profile information.</p>
                <a href="<?= PV_COORD_PREFIX ?>manage_students.php" class="action-btn">Manage Students <i class="fas fa-arrow-right"></i></a>
            </div>
            <div class="action-card">
                <i class="fas fa-user-tie"></i>
                <h2>Manage Supervisors</h2>
                <p>Register and manage faculty members as project supervisors. Support for batch uploads and staff load monitoring.</p>
                <a href="<?= PV_COORD_PREFIX ?>manage_supervisors.php" class="action-btn">Manage Supervisors <i class="fas fa-arrow-right"></i></a>
            </div>
            <div class="action-card">
                <i class="fas fa-sitemap"></i>
                <h2>Assign Supervisors</h2>
                <p>Efficiently allocate project supervisors to students using either automatic or manual assignment tools.</p>
                <a href="<?= PV_COORD_PREFIX ?>assign_supervisors.php" class="action-btn">Assign Supervisors <i class="fas fa-arrow-right"></i></a>
            </div>
            <div class="action-card">
                <i class="fas fa-calendar-alt"></i>
                <h2>Submission Schedule</h2>
                <p>Define the start and end dates for project topic submissions. Control when students can access the submission portal.</p>
                <a href="<?= PV_COORD_PREFIX ?>submission_schedule.php" class="action-btn" style="background: var(--fud-gold-dark);">Manage Schedule <i class="fas fa-clock"></i></a>
            </div>
            <div class="action-card">
                <i class="fas fa-users-rectangle"></i>
                <h2>Manage Panels</h2>
                <p>Create project defense panels, assign supervisors as members, and view detailed allocation lists.</p>
                <a href="<?= PV_COORD_PREFIX ?>manage_panels.php" class="action-btn" style="background: var(--fud-success);">Launch Panel Manager <i class="fas fa-arrow-right"></i></a>
            </div>
            <div class="action-card">
                <i class="fas fa-vial"></i>
                <h2>View Assessments</h2>
                <p>Monitor student defense scores given by panel members. View performance averages and print assessment reports.</p>
                <a href="<?= PV_COORD_PREFIX ?>view_assessments.php" class="action-btn" style="background: var(--fud-info);">View All Scores <i class="fas fa-arrow-right"></i></a>
            </div>
            <div class="action-card">
                <i class="fas fa-file-pdf" style="color: var(--fud-success);"></i>
                <h2>Project Submissions</h2>
                <p>Review and approve final project report uploads from all students in your department. Oversight of supervisor approvals.</p>
                <a href="<?= PV_COORD_PREFIX ?>manage_submissions.php" class="action-btn" style="background: var(--fud-success);">Review Submissions <i class="fas fa-file-upload"></i></a>
            </div>
            <div class="action-card">
                <i class="fas fa-file-signature" style="color: var(--fud-green);"></i>
                <h2>Final Result Template</h2>
                <p>View complete student result template with weighted calculations: 30% CA (External Defense) and 70% Exam (Proposal, Internal & Supervisor). Export to CSV and print broadsheets.</p>
                <a href="<?= PV_COORD_PREFIX ?>final_result_template.php" class="action-btn" style="background: var(--fud-green);">Open Result Template <i class="fas fa-arrow-right"></i></a>
            </div>
            <div class="action-card">
                <i class="fas fa-file-invoice-dollar"></i>
                <h2>Final Scores Summary</h2>
                <p>Access the aggregated scores for all students, including Proposal, Internal, External defenses, and Supervisor assessments. Export to CSV.</p>
                <a href="<?= PV_COORD_PREFIX ?>final_scores.php" class="action-btn" style="background: var(--fud-warning);">View Final Scores <i class="fas fa-file-csv"></i></a>
            </div>
            <div class="action-card">
                <i class="fas fa-book-open" style="color: var(--fud-gold-dark);"></i>
                <h2>Project Guideline</h2>
                <p>Upload the official PDF project guideline for your department students to download.</p>
                <a href="<?= PV_COORD_PREFIX ?>upload_guideline.php" class="action-btn" style="background: var(--fud-gold-dark);">Upload Guideline <i class="fas fa-upload"></i></a>
            </div>
            <div class="action-card">
                <i class="fas fa-tasks" style="color: var(--fud-gold);"></i>
                <h2>Chapter Settings</h2>
                <p>Define the number of chapters required for projects in your department. Default is usually 5.</p>
                <a href="<?= PV_COORD_PREFIX ?>chapter_settings.php" class="action-btn" style="background: var(--fud-gold);">Set Chapters <i class="fas fa-cog"></i></a>
            </div>
            <div class="action-card">
                <i class="fas fa-chart-line" style="color: var(--fud-warning);"></i>
                <h2>Chapter Progress</h2>
                <p>Track the chapter approval status for all students. Monitor which students are falling behind and print completion reports.</p>
                <a href="<?= PV_COORD_PREFIX ?>chapter_reports.php" class="action-btn" style="background: var(--fud-warning);">View Progress <i class="fas fa-print"></i></a>
            </div>
            <div class="action-card">
                <i class="fas fa-envelope-open-text" style="color: var(--fud-green);"></i>
                <h2>In-App Messaging</h2>
                <p>Communicate directly with departmental supervisors. Send instructions, feedback, and project-wide announcements.</p>
                <a href="../app_messages.php" class="action-btn" style="background: var(--fud-green);">Open Conversations <i class="fas fa-comments"></i></a>
            </div>
            <div class="action-card">
                <i class="fas fa-user-shield"></i>
                <h2>Security Settings</h2>
                <p>Maintain your account security by updating your password regularly.</p>
                <a href="<?= PV_COORD_PREFIX ?>change_password.php" class="action-btn" style="background: var(--fud-danger);">Change Password <i class="fas fa-key"></i></a>
            </div>
        </div>
    </div>

    <?php include_once __DIR__ .'/../includes/footer.php'; ?>
</body>
</html>
