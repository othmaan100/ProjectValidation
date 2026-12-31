<?php
if (!defined('PROJECT_ROOT')) {
    $script_directory = str_replace('\\', '/', dirname(__DIR__));
    $document_root = str_replace('\\', '/', $_SERVER['DOCUMENT_ROOT']);
    $base_path = str_replace($document_root, '', $script_directory);
    $base_path = '/' . ltrim($base_path, '/') . '/';
    $base_path = str_replace('//', '/', $base_path);
    define('PROJECT_ROOT', $base_path);
}
?>
<!-- Core CSS & Icons -->
<link rel="stylesheet" href="<?= PROJECT_ROOT ?>assets/css/styles.css?v=2">
<!-- University theme: loaded after every page's own styles so its palette applies everywhere -->
<link rel="stylesheet" href="<?= PROJECT_ROOT ?>assets/css/theme.css?v=4">
<?php
$pv_role_labels = [
    'stu' => 'Student', 'sup' => 'Supervisor', 'dpc' => 'Dept. Project Coordinator', 'hod' => 'Head of Department',
    'fpc' => 'Faculty Project Coordinator', 'admin' => 'Super Admin', 'lib' => 'Library', 'ext' => 'External Examiner', 'guest' => 'Guest',
];
$pv_role_label = $pv_role_labels[$_SESSION['role'] ?? ''] ?? strtoupper((string)($_SESSION['role'] ?? ''));
?>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<script src="<?= PROJECT_ROOT ?>assets/js/scripts.js" defer></script>

<script>
    // Global function to open the message modal
    function showMessageModal(message) {
        const modal = document.getElementById('messageModal');
        const text = document.getElementById('messageText');
        if (modal && text) {
            text.innerText = message;
            modal.style.display = 'block';
        }
    }

    // Global function to close the message modal
    function closeMessageModal() {
        const modal = document.getElementById('messageModal');
        if (modal) modal.style.display = 'none';
    }

    // Mobile Sidebar controls
    document.addEventListener("DOMContentLoaded", function() {
        const sidebar = document.getElementById("appSidebar");
        const toggleBtn = document.getElementById("sidebarToggleBtn");
        const closeBtn = document.getElementById("sidebarCloseBtn");
        const overlay = document.getElementById("sidebarOverlay");
        
        if (toggleBtn && sidebar && overlay) {
            toggleBtn.addEventListener("click", function() {
                sidebar.classList.add("open");
                overlay.classList.add("show");
            });
        }
        
        function closeSidebar() {
            if (sidebar && overlay) {
                sidebar.classList.remove("open");
                overlay.classList.remove("show");
            }
        }
        
        if (closeBtn) {
            closeBtn.addEventListener("click", closeSidebar);
        }
        if (overlay) {
            overlay.addEventListener("click", closeSidebar);
        }

        // A table wider than the screen (mostly on phones) scrolls sideways inside
        // its own box instead of pushing the whole page, top bar included, off screen.
        document.querySelectorAll(".main-wrapper table").forEach(function (table) {
            if (table.classList.contains("datatable") || table.classList.contains("stack-on-phone")) return;
            for (var el = table.parentElement; el && el !== document.body; el = el.parentElement) {
                var ox = getComputedStyle(el).overflowX;
                if (ox === "auto" || ox === "scroll") return;
                if (el.classList.contains("main-wrapper")) break;
            }
            var box = document.createElement("div");
            box.className = "table-scroll";
            table.parentNode.insertBefore(box, table);
            box.appendChild(table);
        });
    });
</script>

<?php 
    $current_page = basename($_SERVER['PHP_SELF']); 
    function isActive($page, $current) { return strpos($current, $page) !== false ? 'active' : ''; }
    
    // Get unread message count
    $unread_count = 0;
    if (isset($_SESSION['user_id'])) {
        $stmt = $conn->prepare("SELECT COUNT(*) FROM messages WHERE receiver_id = ? AND is_read = 0");
        $stmt->execute([$_SESSION['user_id']]);
        $unread_count = $stmt->fetchColumn();
    }

    // System Evaluation: nav badge + compulsory-completion gate
    $eval_gate = null;
    if (isset($_SESSION['user_id'], $_SESSION['role'])) {
        $eval_gate = evaluation_gate_state($conn, $_SESSION['user_id'], $_SESSION['role']);
    }
    $eval_gate_blocking = $eval_gate
        && $eval_gate['due']
        && !$eval_gate['submitted']
        && empty($_SESSION['evaluation_reminded_this_login'])
        && !evaluation_gate_exempt($current_page);
    $eval_can_remind = $eval_gate && $eval_gate['remind_count'] < $eval_gate['max_reminders'];
?>

<div class="app-layout">

    <?php if ($eval_gate_blocking): ?>
    <!-- Compulsory System Evaluation Gate -->
    <div id="evalGateOverlay" style="position: fixed; inset: 0; z-index: 99999; background: rgba(30,32,50,0.85); display: flex; align-items: center; justify-content: center; padding: 20px;">
        <div style="background: #fff; border-radius: 20px; max-width: 460px; width: 100%; padding: 35px; text-align: center; box-shadow: 0 20px 50px rgba(0,0,0,0.3);">
            <i class="fa-solid fa-clipboard-question" style="font-size: 42px; color: var(--fud-green); margin-bottom: 15px;"></i>
            <h2 style="margin: 0 0 12px; color: #2d3436; font-size: 20px;">System Evaluation Required</h2>
            <p style="color: #636e72; font-size: 14px; line-height: 1.6; margin-bottom: 25px;">
                Please take a few minutes to complete the short System Evaluation Survey. Your feedback helps improve the Project Topics Validation System.
            </p>
            <a href="<?= PROJECT_ROOT ?>evaluation/index.php" style="display: block; background: var(--fud-green); color: #fff; text-decoration: none; padding: 14px; border-radius: 12px; font-weight: 700; margin-bottom: 12px;">
                <i class="fa-solid fa-arrow-right"></i> Complete Evaluation Now
            </a>
            <?php if ($eval_can_remind): ?>
                <button type="button" id="evalRemindBtn" style="background: none; border: none; color: #636e72; font-size: 13px; cursor: pointer; text-decoration: underline;">
                    Remind me next login
                </button>
            <?php else: ?>
                <p style="color: #b2bec3; font-size: 12px; margin: 0;">You have postponed this evaluation before. It must be completed to continue using the system.</p>
            <?php endif; ?>
        </div>
    </div>
    <script>
        (function() {
            const btn = document.getElementById('evalRemindBtn');
            if (!btn) return;
            btn.addEventListener('click', function() {
                btn.disabled = true;
                btn.textContent = 'Please wait...';
                fetch('<?= PROJECT_ROOT ?>evaluation/defer.php', { method: 'POST' })
                    .then(r => r.json())
                    .then(() => { document.getElementById('evalGateOverlay').remove(); })
                    .catch(() => { btn.disabled = false; btn.textContent = 'Remind me next login'; });
            });
        })();
    </script>
    <?php endif; ?>

    <!-- Sidebar Overlay -->
    <div class="sidebar-overlay" id="sidebarOverlay"></div>

    <!-- Sidebar Navigation -->
    <aside class="sidebar" id="appSidebar">
        <div class="sidebar-header">
            <a class="sidebar-brand" href="<?= PROJECT_ROOT ?>index.php" title="Federal University Dutse – Project Validation System">
                <span class="sidebar-brand-mark" aria-hidden="true">FUD</span>
                <span class="sidebar-brand-text"><strong>Federal University Dutse</strong><small>Project Validation System</small></span>
            </a>
            <button class="sidebar-close" id="sidebarCloseBtn"><i class="fas fa-times"></i></button>
        </div>
        
        <?php if (isset($_SESSION['role'])): ?>
            <div class="sidebar-user">
                <i class="fas fa-user-circle"></i>
                <div class="user-info">
                    <span class="user-name"><?= htmlspecialchars($_SESSION['name'] ?? 'User') ?></span>
                    <span class="user-role"><?= htmlspecialchars($pv_role_label) ?></span>
                </div>
            </div>
        <?php endif; ?>

        <nav class="sidebar-nav">
            <a href="<?= PROJECT_ROOT ?>index.php" class="<?= isActive('index.php', $current_page) ?>">
                <i class="fa-solid fa-house"></i> Home
            </a>

            <?php if (isset($_SESSION['role'])): ?>
                <?php if ($_SESSION['role'] === 'fpc'): ?>
                    <a href="<?= PROJECT_ROOT ?>faculty_project_coordinator/fpc_manage_departments.php" class="<?= isActive('fpc_manage_departments.php', $current_page) ?>">
                        <i class="fa-solid fa-building"></i> Departments
                    </a>
                    <a href="<?= PROJECT_ROOT ?>faculty_project_coordinator/fpc_manage_dpc.php" class="<?= isActive('fpc_manage_dpc.php', $current_page) ?>">
                        <i class="fa-solid fa-user-tie"></i> Coordinators (DPC)
                    </a>
                    <a href="<?= PROJECT_ROOT ?>faculty_project_coordinator/fpc_manage_hod.php" class="<?= isActive('fpc_manage_hod.php', $current_page) ?>">
                        <i class="fa-solid fa-user-gear"></i> Head of Dept (HOD)
                    </a>
                    <a href="<?= PROJECT_ROOT ?>faculty_project_coordinator/fpc_manage_topics.php" class="<?= isActive('fpc_manage_topics.php', $current_page) ?>">
                        <i class="fa-solid fa-lightbulb"></i> Topics
                    </a>
                    <a href="<?= PROJECT_ROOT ?>faculty_project_coordinator/fpc_view_past_projects.php" class="<?= isActive('fpc_view_past_projects.php', $current_page) ?>">
                        <i class="fa-solid fa-box-archive"></i> Archive
                    </a>
                    <a href="<?= PROJECT_ROOT ?>faculty_project_coordinator/fpc_reports.php" class="<?= isActive('fpc_reports.php', $current_page) ?>">
                        <i class="fa-solid fa-chart-line"></i> Analytics
                    </a>
                    <?= render_evaluation_nav_link($eval_gate) ?>
                    <a href="<?= PROJECT_ROOT ?>faculty_project_coordinator/fpc_profile.php" class="<?= isActive('fpc_profile.php', $current_page) ?>">
                        <i class="fa-solid fa-lock"></i> Security
                    </a>
                <?php elseif ($_SESSION['role'] === 'dpc'): ?>
                    <a href="<?= PROJECT_ROOT ?>department_project_coordinator/dpc_manage_students.php" class="<?= isActive('dpc_manage_students.php', $current_page) ?>">
                        <i class="fa-solid fa-user-graduate"></i> Students
                    </a>
                    <a href="<?= PROJECT_ROOT ?>department_project_coordinator/dpc_carry_over.php" class="<?= isActive('dpc_carry_over.php', $current_page) ?>">
                        <i class="fa-solid fa-people-arrows"></i> Carry Over
                    </a>
                    <a href="<?= PROJECT_ROOT ?>department_project_coordinator/dpc_manage_supervisors.php" class="<?= isActive('dpc_manage_supervisors.php', $current_page) ?>">
                        <i class="fa-solid fa-chalkboard-user"></i> Supervisors
                    </a>
                    <a href="<?= PROJECT_ROOT ?>department_project_coordinator/dpc_manage_external_examiners.php" class="<?= isActive('dpc_manage_external_examiners.php', $current_page) ?>">
                        <i class="fa-solid fa-user-check"></i> External Examiners
                    </a>
                    <div class="sidebar-dropdown">
                        <a href="#" class="sidebar-dropdown-toggle" onclick="this.nextElementSibling.style.display = this.nextElementSibling.style.display === 'flex' ? 'none' : 'flex'; return false;">
                            <i class="fa-solid fa-link"></i> Allocation & Validation <i class="fa-solid fa-chevron-down" style="margin-left:auto; font-size:12px;"></i>
                        </a>
                        <div class="sidebar-dropdown-menu" style="display: none; flex-direction: column; padding-left: 20px; gap: 4px; margin-top: 4px;">
                            <a href="<?= PROJECT_ROOT ?>department_project_coordinator/dpc_assign_supervisors.php" class="<?= isActive('dpc_assign_supervisors.php', $current_page) ?>">
                                <i class="fa-solid fa-link"></i> Allocation
                            </a>
                            <a href="<?= PROJECT_ROOT ?>department_project_coordinator/dpc_topic_validation.php" class="<?= isActive('dpc_topic_validation.php', $current_page) ?>">
                                <i class="fa-solid fa-clipboard-check"></i> Validation
                            </a>
                            <a href="<?= PROJECT_ROOT ?>department_project_coordinator/dpc_research_areas.php" class="<?= isActive('dpc_research_areas.php', $current_page) ?>">
                                <i class="fa-solid fa-compass"></i> Research Areas
                            </a>
                        </div>
                    </div>
                    <div class="sidebar-dropdown">
                        <a href="#" class="sidebar-dropdown-toggle" onclick="this.nextElementSibling.style.display = this.nextElementSibling.style.display === 'flex' ? 'none' : 'flex'; return false;">
                            <i class="fa-solid fa-users-rectangle"></i> Panel <i class="fa-solid fa-chevron-down" style="margin-left:auto; font-size:12px;"></i>
                        </a>
                        <div class="sidebar-dropdown-menu" style="display: none; flex-direction: column; padding-left: 20px; gap: 4px; margin-top: 4px;">
                            <a href="<?= PROJECT_ROOT ?>department_project_coordinator/dpc_manage_panels.php" class="<?= isActive('dpc_manage_panels.php', $current_page) ?>">
                                <i class="fa-solid fa-users-rectangle"></i> Manage Panels
                            </a>
                            <a href="<?= PROJECT_ROOT ?>department_project_coordinator/dpc_panel_pending_topics.php" class="<?= isActive('dpc_panel_pending_topics.php', $current_page) ?>">
                                <i class="fa-solid fa-clock-rotate-left"></i> Pending Topics
                            </a>
                            <a href="<?= PROJECT_ROOT ?>department_project_coordinator/dpc_panel_approved_topics.php" class="<?= isActive('dpc_panel_approved_topics.php', $current_page) ?>">
                                <i class="fa-solid fa-circle-check"></i> Approved Topics
                            </a>
                             <a href="<?= PROJECT_ROOT ?>department_project_coordinator/dpc_view_assessments.php" class="<?= isActive('dpc_view_assessments.php', $current_page) ?>">
                                <i class="fa-solid fa-square-poll-vertical"></i> Assessments
                            </a>
                            <a href="<?= PROJECT_ROOT ?>department_project_coordinator/dpc_correct_scores.php" class="<?= isActive('dpc_correct_scores.php', $current_page) ?>">
                                <i class="fa-solid fa-pen-to-square"></i> Correct Scores
                            </a>
                            <a href="<?= PROJECT_ROOT ?>department_project_coordinator/dpc_final_result_template.php" class="<?= isActive('dpc_final_result_template.php', $current_page) ?>">
                                <i class="fa-solid fa-file-signature"></i> Final Result Template
                            </a>
                            
                        </div>
                    </div>
                    <div class="sidebar-dropdown">
                        <a href="#" class="sidebar-dropdown-toggle" onclick="this.nextElementSibling.style.display = this.nextElementSibling.style.display === 'flex' ? 'none' : 'flex'; return false;">
                            <i class="fa-solid fa-calendar-days"></i> Schedule <i class="fa-solid fa-chevron-down" style="margin-left:auto; font-size:12px;"></i>
                        </a>
                        <div class="sidebar-dropdown-menu" style="display: none; flex-direction: column; padding-left: 20px; gap: 4px; margin-top: 4px;">
                            <a href="<?= PROJECT_ROOT ?>department_project_coordinator/dpc_submission_schedule.php" class="<?= isActive('dpc_submission_schedule.php', $current_page) ?>">
                                <i class="fa-solid fa-calendar-days"></i> Topic Schedule
                            </a>
                            <a href="<?= PROJECT_ROOT ?>department_project_coordinator/dpc_report_schedule.php" class="<?= isActive('dpc_report_schedule.php', $current_page) ?>">
                                <i class="fa-solid fa-calendar-check"></i> Report Schedule
                            </a>
                        </div>
                    </div>
                    <a href="<?= PROJECT_ROOT ?>department_project_coordinator/dpc_manage_submissions.php" class="<?= isActive('dpc_manage_submissions.php', $current_page) ?>">
                        <i class="fa-solid fa-file-arrow-up"></i> Submissions
                    </a>

                    <div class="sidebar-dropdown">
                        <a href="#" class="sidebar-dropdown-toggle" onclick="this.nextElementSibling.style.display = this.nextElementSibling.style.display === 'flex' ? 'none' : 'flex'; return false;">
                            <i class="fa-solid fa-chart-pie"></i> Report <i class="fa-solid fa-chevron-down" style="margin-left:auto; font-size:12px;"></i>
                        </a>
                        <div class="sidebar-dropdown-menu" style="display: none; flex-direction: column; padding-left: 20px; gap: 4px; margin-top: 4px;">
                            <a href="<?= PROJECT_ROOT ?>department_project_coordinator/dpc_reports.php" class="<?= isActive('dpc_reports.php', $current_page) ?>">
                                <i class="fa-solid fa-file-invoice"></i> Reports
                            </a>
                            <a href="<?= PROJECT_ROOT ?>department_project_coordinator/dpc_chapter_reports.php" class="<?= isActive('dpc_chapter_reports.php', $current_page) ?>">
                                <i class="fa-solid fa-book-open"></i> Clearance Reports
                            </a>
                           
                        </div>
                    </div>
                    <a href="<?= PROJECT_ROOT ?>app_messages.php" class="<?= isActive('app_messages.php', $current_page) ?>">
                        <i class="fa-solid fa-envelope"></i> Messages <?php if($unread_count > 0): ?><span style="background: var(--fud-danger); color: white; padding: 2px 6px; border-radius: 50%; font-size: 10px;"><?= $unread_count ?></span><?php endif; ?>
                    </a>

                    <?= render_evaluation_nav_link($eval_gate) ?>
                    <a href="<?= PROJECT_ROOT ?>department_project_coordinator/dpc_change_password.php" class="<?= isActive('dpc_change_password.php', $current_page) ?>">
                        <i class="fa-solid fa-lock"></i> Security
                    </a>
                <?php elseif ($_SESSION['role'] === 'hod'): ?>
                    <a href="<?= PROJECT_ROOT ?>hod/hod_manage_students.php" class="<?= isActive('hod_manage_students.php', $current_page) ?>">
                        <i class="fa-solid fa-user-graduate"></i> Students
                    </a>
                    <a href="<?= PROJECT_ROOT ?>hod/hod_carry_over.php" class="<?= isActive('hod_carry_over.php', $current_page) ?>">
                        <i class="fa-solid fa-people-arrows"></i> Carry Over
                    </a>
                    <a href="<?= PROJECT_ROOT ?>hod/hod_manage_supervisors.php" class="<?= isActive('hod_manage_supervisors.php', $current_page) ?>">
                        <i class="fa-solid fa-chalkboard-user"></i> Supervisors
                    </a>
                    <a href="<?= PROJECT_ROOT ?>hod/hod_manage_external_examiners.php" class="<?= isActive('hod_manage_external_examiners.php', $current_page) ?>">
                        <i class="fa-solid fa-user-check"></i> External Examiners
                    </a>
                    <div class="sidebar-dropdown">
                        <a href="#" class="sidebar-dropdown-toggle" onclick="this.nextElementSibling.style.display = this.nextElementSibling.style.display === 'flex' ? 'none' : 'flex'; return false;">
                            <i class="fa-solid fa-link"></i> Allocation & Validation <i class="fa-solid fa-chevron-down" style="margin-left:auto; font-size:12px;"></i>
                        </a>
                        <div class="sidebar-dropdown-menu" style="display: none; flex-direction: column; padding-left: 20px; gap: 4px; margin-top: 4px;">
                            <a href="<?= PROJECT_ROOT ?>hod/hod_assign_supervisors.php" class="<?= isActive('hod_assign_supervisors.php', $current_page) ?>">
                                <i class="fa-solid fa-link"></i> Allocation
                            </a>
                            <a href="<?= PROJECT_ROOT ?>hod/hod_topic_validation.php" class="<?= isActive('hod_topic_validation.php', $current_page) ?>">
                                <i class="fa-solid fa-clipboard-check"></i> Validation
                            </a>
                            <a href="<?= PROJECT_ROOT ?>hod/hod_research_areas.php" class="<?= isActive('hod_research_areas.php', $current_page) ?>">
                                <i class="fa-solid fa-compass"></i> Research Areas
                            </a>
                        </div>
                    </div>
                    <div class="sidebar-dropdown">
                        <a href="#" class="sidebar-dropdown-toggle" onclick="this.nextElementSibling.style.display = this.nextElementSibling.style.display === 'flex' ? 'none' : 'flex'; return false;">
                            <i class="fa-solid fa-users-rectangle"></i> Panel <i class="fa-solid fa-chevron-down" style="margin-left:auto; font-size:12px;"></i>
                        </a>
                        <div class="sidebar-dropdown-menu" style="display: none; flex-direction: column; padding-left: 20px; gap: 4px; margin-top: 4px;">
                            <a href="<?= PROJECT_ROOT ?>hod/hod_manage_panels.php" class="<?= isActive('hod_manage_panels.php', $current_page) ?>">
                                <i class="fa-solid fa-users-rectangle"></i> Manage Panels
                            </a>
                            <a href="<?= PROJECT_ROOT ?>hod/hod_panel_pending_topics.php" class="<?= isActive('hod_panel_pending_topics.php', $current_page) ?>">
                                <i class="fa-solid fa-clock-rotate-left"></i> Pending Topics
                            </a>
                            <a href="<?= PROJECT_ROOT ?>hod/hod_panel_approved_topics.php" class="<?= isActive('hod_panel_approved_topics.php', $current_page) ?>">
                                <i class="fa-solid fa-circle-check"></i> Approved Topics
                            </a>
                            <a href="<?= PROJECT_ROOT ?>hod/hod_view_assessments.php" class="<?= isActive('hod_view_assessments.php', $current_page) ?>">
                                <i class="fa-solid fa-square-poll-vertical"></i> Assessments
                            </a>
                            <a href="<?= PROJECT_ROOT ?>hod/hod_correct_scores.php" class="<?= isActive('hod_correct_scores.php', $current_page) ?>">
                                <i class="fa-solid fa-pen-to-square"></i> Correct Scores
                            </a>
                            <a href="<?= PROJECT_ROOT ?>hod/hod_final_result_template.php" class="<?= isActive('hod_final_result_template.php', $current_page) ?>">
                                <i class="fa-solid fa-file-signature"></i> Final Result Template
                            </a>
                        </div>
                    </div>
                    <div class="sidebar-dropdown">
                        <a href="#" class="sidebar-dropdown-toggle" onclick="this.nextElementSibling.style.display = this.nextElementSibling.style.display === 'flex' ? 'none' : 'flex'; return false;">
                            <i class="fa-solid fa-calendar-days"></i> Schedule <i class="fa-solid fa-chevron-down" style="margin-left:auto; font-size:12px;"></i>
                        </a>
                        <div class="sidebar-dropdown-menu" style="display: none; flex-direction: column; padding-left: 20px; gap: 4px; margin-top: 4px;">
                            <a href="<?= PROJECT_ROOT ?>hod/hod_submission_schedule.php" class="<?= isActive('hod_submission_schedule.php', $current_page) ?>">
                                <i class="fa-solid fa-calendar-days"></i> Topic Schedule
                            </a>
                            <a href="<?= PROJECT_ROOT ?>hod/hod_report_schedule.php" class="<?= isActive('hod_report_schedule.php', $current_page) ?>">
                                <i class="fa-solid fa-calendar-check"></i> Report Schedule
                            </a>
                        </div>
                    </div>
                    <a href="<?= PROJECT_ROOT ?>hod/hod_manage_submissions.php" class="<?= isActive('hod_manage_submissions.php', $current_page) ?>">
                        <i class="fa-solid fa-file-arrow-up"></i> Submissions
                    </a>
                    
                    <div class="sidebar-dropdown">
                        <a href="#" class="sidebar-dropdown-toggle" onclick="this.nextElementSibling.style.display = this.nextElementSibling.style.display === 'flex' ? 'none' : 'flex'; return false;">
                            <i class="fa-solid fa-chart-pie"></i> Report <i class="fa-solid fa-chevron-down" style="margin-left:auto; font-size:12px;"></i>
                        </a>
                        <div class="sidebar-dropdown-menu" style="display: none; flex-direction: column; padding-left: 20px; gap: 4px; margin-top: 4px;">
                            <a href="<?= PROJECT_ROOT ?>hod/hod_reports.php" class="<?= isActive('hod_reports.php', $current_page) ?>">
                                <i class="fa-solid fa-file-invoice"></i> Reports
                            </a>
                            <a href="<?= PROJECT_ROOT ?>hod/hod_chapter_reports.php" class="<?= isActive('hod_chapter_reports.php', $current_page) ?>">
                                <i class="fa-solid fa-book-open"></i> Clearance Reports
                            </a>
                            
                        </div>
                    </div>
                    <a href="<?= PROJECT_ROOT ?>app_messages.php" class="<?= isActive('app_messages.php', $current_page) ?>">
                        <i class="fa-solid fa-envelope"></i> Messages <?php if($unread_count > 0): ?><span style="background: var(--fud-danger); color: white; padding: 2px 6px; border-radius: 50%; font-size: 10px;"><?= $unread_count ?></span><?php endif; ?>
                    </a>

                    <?= render_evaluation_nav_link($eval_gate) ?>
                    <a href="<?= PROJECT_ROOT ?>hod/hod_change_password.php" class="<?= isActive('hod_change_password.php', $current_page) ?>">
                        <i class="fa-solid fa-lock"></i> Security
                    </a>
                <?php elseif ($_SESSION['role'] === 'sup'): ?>
                    <a href="<?= PROJECT_ROOT ?>supervisor/sup_view_students.php" class="<?= isActive('sup_view_students.php', $current_page) ?>">
                        <i class="fa-solid fa-user-graduate"></i> Students
                    </a>
                    <a href="<?= PROJECT_ROOT ?>supervisor/sup_topic_validation.php" class="<?= isActive('sup_topic_validation.php', $current_page) ?>">
                        <i class="fa-solid fa-clipboard-check"></i> Validation
                    </a>
                    <a href="<?= PROJECT_ROOT ?>supervisor/sup_manage_submissions.php" class="<?= isActive('sup_manage_submissions.php', $current_page) ?>">
                        <i class="fa-solid fa-file-arrow-up"></i> Submissions
                    </a>
                    <a href="<?= PROJECT_ROOT ?>supervisor/sup_chapter_approvals.php" class="<?= isActive('sup_chapter_approvals.php', $current_page) ?>">
                        <i class="fa-solid fa-book-open"></i> Clearances
                    </a>
                    <a href="<?= PROJECT_ROOT ?>app_messages.php" class="<?= isActive('app_messages.php', $current_page) ?>">
                        <i class="fa-solid fa-envelope"></i> Messages <?php if($unread_count > 0): ?><span style="background: var(--fud-danger); color: white; padding: 2px 6px; border-radius: 50%; font-size: 10px;"><?= $unread_count ?></span><?php endif; ?>
                    </a>
                    <a href="<?= PROJECT_ROOT ?>supervisor/sup_manage_panels.php" class="<?= isActive('sup_manage_panels.php', $current_page) ?>">
                        <i class="fa-solid fa-users-rectangle"></i> Panels
                    </a>
                    <?= render_evaluation_nav_link($eval_gate) ?>
                    <a href="<?= PROJECT_ROOT ?>supervisor/sup_change_password.php" class="<?= isActive('sup_change_password.php', $current_page) ?>">
                        <i class="fa-solid fa-lock"></i> Security
                    </a>
                <?php elseif ($_SESSION['role'] === 'stu'): ?>
                    <a href="<?= PROJECT_ROOT ?>student/stu_submit_topic.php" class="<?= isActive('stu_submit_topic.php', $current_page) ?>">
                        <i class="fa-solid fa-file-signature"></i> Submit Topic
                    </a>
                    <a href="<?= PROJECT_ROOT ?>student/stu_view_status.php" class="<?= isActive('stu_view_status.php', $current_page) ?>">
                        <i class="fa-solid fa-circle-info"></i> Status
                    </a>
                    <a href="<?= PROJECT_ROOT ?>student/stu_upload_report.php" class="<?= isActive('stu_upload_report.php', $current_page) ?>">
                        <i class="fa-solid fa-upload"></i> Upload Report
                    </a>
                    <a href="<?= PROJECT_ROOT ?>app_messages.php" class="<?= isActive('app_messages.php', $current_page) ?>">
                        <i class="fa-solid fa-envelope"></i> Messages <?php if($unread_count > 0): ?><span style="background: var(--fud-danger); color: white; padding: 2px 6px; border-radius: 50%; font-size: 10px;"><?= $unread_count ?></span><?php endif; ?>
                    </a>
                    <?= render_evaluation_nav_link($eval_gate) ?>
                    <a href="<?= PROJECT_ROOT ?>student/stu_change_password.php" class="<?= isActive('stu_change_password.php', $current_page) ?>">
                        <i class="fa-solid fa-lock"></i> Security
                    </a>
                <?php elseif ($_SESSION['role'] === 'ext'): ?>
                    <a href="<?= PROJECT_ROOT ?>external_examiner/index.php" class="<?= isActive('index.php', $current_page) ?>">
                        <i class="fa-solid fa-chart-pie"></i> Dashboard
                    </a>
                    <a href="<?= PROJECT_ROOT ?>app_messages.php" class="<?= isActive('app_messages.php', $current_page) ?>">
                        <i class="fa-solid fa-envelope"></i> Messages <?php if($unread_count > 0): ?><span style="background: var(--fud-danger); color: white; padding: 2px 6px; border-radius: 50%; font-size: 10px;"><?= $unread_count ?></span><?php endif; ?>
                    </a>
                <?php elseif ($_SESSION['role'] === 'admin'): ?>
                    <a href="<?= PROJECT_ROOT ?>super_admin/sa_manage_faculties.php" class="<?= isActive('sa_manage_faculties.php', $current_page) ?>">
                        <i class="fa-solid fa-building"></i> Faculties
                    </a>
                    <a href="<?= PROJECT_ROOT ?>super_admin/sa_manage_fpc.php" class="<?= isActive('sa_manage_fpc.php', $current_page) ?>">
                        <i class="fa-solid fa-user-tie"></i> FPC Manager
                    </a>
                    <a href="<?= PROJECT_ROOT ?>super_admin/sa_reports.php" class="<?= isActive('sa_reports.php', $current_page) ?>">
                        <i class="fa-solid fa-shield-halved"></i> System Audit
                    </a>
                    <a href="<?= PROJECT_ROOT ?>super_admin/sa_evaluation_results.php" class="<?= isActive('sa_evaluation_results.php', $current_page) ?>">
                        <i class="fa-solid fa-clipboard-question"></i> Evaluation Results
                    </a>
                    <a href="<?= PROJECT_ROOT ?>super_admin/sa_settings.php" class="<?= isActive('sa_settings.php', $current_page) ?>">
                        <i class="fa-solid fa-gears"></i> Settings
                    </a>
                    <a href="<?= PROJECT_ROOT ?>super_admin/sa_db_upgrade.php" class="<?= isActive('sa_db_upgrade.php', $current_page) ?>">
                        <i class="fa-solid fa-database"></i> Database Upgrade
                    </a>
                    <a href="<?= PROJECT_ROOT ?>super_admin/sa_student_departments.php" class="<?= isActive('sa_student_departments.php', $current_page) ?>">
                        <i class="fa-solid fa-people-arrows"></i> Student Departments
                    </a>
                    <a href="<?= PROJECT_ROOT ?>super_admin/sa_backup.php" class="<?= isActive('sa_backup.php', $current_page) ?: isActive('sa_restore.php', $current_page) ?>">
                        <i class="fa-solid fa-cloud-arrow-down"></i> Backup &amp; Export
                    </a>
                    <a href="<?= PROJECT_ROOT ?>super_admin/sa_email.php" class="<?= isActive('sa_email.php', $current_page) ?>">
                        <i class="fa-solid fa-envelope"></i> Email Notifications
                    </a>
                <?php elseif ($_SESSION['role'] === 'lib'): ?>
                    <a href="<?= PROJECT_ROOT ?>library/lib_manage_projects.php" class="<?= isActive('lib_manage_projects.php', $current_page) ?>">
                        <i class="fa-solid fa-box-archive"></i> Repository
                    </a>
                    <a href="<?= PROJECT_ROOT ?>library/lib_generate_reports.php" class="<?= isActive('lib_generate_reports.php', $current_page) ?>">
                        <i class="fa-solid fa-chart-line"></i> Stats
                    </a>
                <?php endif; ?>

                <a href="<?php echo PROJECT_ROOT; ?>index.php?logout=1" class="sidebar-logout">
                    <i class="fa-solid fa-right-from-bracket"></i> Logout
                </a>
            <?php endif; ?>
        </nav>
    </aside>

    <!-- Main Content wrapper -->
    <div class="main-wrapper">
        <!-- Top Navbar -->
        <header class="top-navbar">
            <button class="sidebar-toggle" id="sidebarToggleBtn" aria-label="Open menu"><i class="fas fa-bars"></i></button>
            <div class="top-navbar-title">
                <strong>Project Validation System</strong>
                <small>Federal University Dutse</small>
            </div>
            <div class="top-navbar-right">
                <?php if (!empty($current_session)): ?>
                    <span class="session-pill" title="Active academic session"><i class="fas fa-calendar-days"></i> <span class="session-label"><?= htmlspecialchars($current_session) ?></span></span>
                <?php endif; ?>
                <?php if (isset($_SESSION['role'])): ?>
                    <div class="user-badge">
                        <i class="fas fa-user-circle"></i>
                        <span><?= htmlspecialchars($pv_role_label) ?></span>
                    </div>
                <?php endif; ?>
            </div>
        </header>

        <!-- Modal for Pop-Up Messages -->
        <div id="messageModal" class="modal" style="display: none;">
            <div class="modal-content">
                <span id="messageText"></span>
                <button onclick="closeMessageModal()">OK</button>
            </div>
        </div>

        <div class="container">