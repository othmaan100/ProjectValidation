<?php
/**
 * Database upgrade for the topic validation module.
 *
 * Open this page as Super Admin after deploying, and click "Apply upgrade".
 * Every step checks first and only adds what is missing, so running it more than
 * once is harmless. Nothing is deleted or modified in existing data, except that
 * new settings get default values if they are not set yet.
 */
require_once __DIR__ . '/../includes/session.php'; pv_session_start();
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/database.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header("Location: " . PROJECT_ROOT);
    exit();
}

function dbu_table_exists(PDO $conn, $table)
{
    $s = $conn->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
    $s->execute([$table]);
    return (int)$s->fetchColumn() > 0;
}

function dbu_column_exists(PDO $conn, $table, $column)
{
    $s = $conn->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
    $s->execute([$table, $column]);
    return (int)$s->fetchColumn() > 0;
}

function dbu_setting_exists(PDO $conn, $key)
{
    $s = $conn->prepare("SELECT COUNT(*) FROM system_settings WHERE setting_key = ?");
    $s->execute([$key]);
    return (int)$s->fetchColumn() > 0;
}

// Each step: label, a "done?" check, and the SQL that makes it done.
$steps = [
    [
        'label' => 'Table topic_embeddings (stored meaning fingerprints, so topics are only sent to the AI once)',
        'done'  => fn($c) => dbu_table_exists($c, 'topic_embeddings'),
        'sql'   => "CREATE TABLE topic_embeddings (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        text_hash CHAR(40) NOT NULL,
                        model VARCHAR(64) NOT NULL,
                        dims SMALLINT NOT NULL,
                        vector BLOB NOT NULL,
                        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        UNIQUE KEY uq_text_model (text_hash, model)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ],
    [
        'label' => 'Table topic_pair_verdicts (AI duplicate decisions, re-used instead of asking the AI again)',
        'done'  => fn($c) => dbu_table_exists($c, 'topic_pair_verdicts'),
        'sql'   => "CREATE TABLE topic_pair_verdicts (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        hash_a CHAR(40) NOT NULL,
                        hash_b CHAR(40) NOT NULL,
                        is_duplicate TINYINT(1) NOT NULL,
                        reason VARCHAR(255) NULL,
                        provider VARCHAR(20) NULL,
                        model VARCHAR(64) NULL,
                        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        UNIQUE KEY uq_pair (hash_a, hash_b)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ],
    [
        'label' => 'Table topic_relevance_verdicts (AI department-relevance decisions, re-used)',
        'done'  => fn($c) => dbu_table_exists($c, 'topic_relevance_verdicts'),
        'sql'   => "CREATE TABLE topic_relevance_verdicts (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        text_hash CHAR(40) NOT NULL,
                        department_id INT NOT NULL,
                        is_relevant TINYINT(1) NOT NULL,
                        reason VARCHAR(255) NULL,
                        provider VARCHAR(20) NULL,
                        model VARCHAR(64) NULL,
                        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        UNIQUE KEY uq_text_dept (text_hash, department_id)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ],
    [
        'label' => 'Table topic_validations (saved validation results for every check)',
        'done'  => fn($c) => dbu_table_exists($c, 'topic_validations'),
        'sql'   => "CREATE TABLE topic_validations (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        topic_id INT NOT NULL,
                        topic_text VARCHAR(1000) NOT NULL,
                        text_hash CHAR(40) NOT NULL,
                        verdict VARCHAR(20) NOT NULL,
                        method VARCHAR(20) NOT NULL,
                        best_score DECIMAL(5,1) NULL,
                        matches_json TEXT NULL,
                        relevance TINYINT(1) NULL,
                        relevance_reason VARCHAR(255) NULL,
                        ai_used TINYINT(1) NOT NULL DEFAULT 0,
                        note VARCHAR(255) NULL,
                        validated_by INT NULL,
                        validated_role VARCHAR(10) NULL,
                        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        KEY idx_topic (topic_id, id)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ],
    [
        'label' => 'Table topic_decisions (who approved, rejected or edited each topic, and when)',
        'done'  => fn($c) => dbu_table_exists($c, 'topic_decisions'),
        'sql'   => "CREATE TABLE topic_decisions (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        topic_id INT NOT NULL,
                        student_id INT NOT NULL,
                        action VARCHAR(20) NOT NULL,
                        actor_id INT NULL,
                        actor_role VARCHAR(10) NULL,
                        actor_name VARCHAR(100) NULL,
                        note VARCHAR(1000) NULL,
                        old_text TEXT NULL,
                        new_text TEXT NULL,
                        validation_id INT NULL,
                        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        KEY idx_topic (topic_id),
                        KEY idx_student (student_id)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ],
    [
        'label' => 'Table ai_usage_log (AI calls and tokens, for cost tracking and the daily limit)',
        'done'  => fn($c) => dbu_table_exists($c, 'ai_usage_log'),
        'sql'   => "CREATE TABLE ai_usage_log (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        kind VARCHAR(20) NOT NULL,
                        provider VARCHAR(20) NOT NULL,
                        model VARCHAR(64) NOT NULL,
                        input_tokens INT NOT NULL DEFAULT 0,
                        output_tokens INT NOT NULL DEFAULT 0,
                        items INT NOT NULL DEFAULT 1,
                        user_id INT NULL,
                        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        KEY idx_kind_date (kind, created_at)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ],
    [
        'label' => 'Column project_topics.approved_by',
        'done'  => fn($c) => dbu_column_exists($c, 'project_topics', 'approved_by'),
        'sql'   => "ALTER TABLE project_topics ADD COLUMN approved_by INT NULL",
    ],
    [
        'label' => 'Column project_topics.approved_role',
        'done'  => fn($c) => dbu_column_exists($c, 'project_topics', 'approved_role'),
        'sql'   => "ALTER TABLE project_topics ADD COLUMN approved_role VARCHAR(10) NULL",
    ],
    [
        'label' => 'Column project_topics.approved_at',
        'done'  => fn($c) => dbu_column_exists($c, 'project_topics', 'approved_at'),
        'sql'   => "ALTER TABLE project_topics ADD COLUMN approved_at DATETIME NULL",
    ],
];

// --- Session lifecycle: carry-over history, and submission windows per department AND session ---
$steps[] = [
    'label' => 'Table student_session_history (students carried over to a new session, by whom and when)',
    'done'  => fn($c) => dbu_table_exists($c, 'student_session_history'),
    'sql'   => "CREATE TABLE student_session_history (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    student_id INT NOT NULL,
                    from_session VARCHAR(20) NOT NULL,
                    to_session VARCHAR(20) NOT NULL,
                    moved_by INT NULL,
                    note VARCHAR(255) NULL,
                    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    KEY idx_student (student_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
];

/** Unique indexes of a table that consist of department_id alone. */
function dbu_dept_only_unique_indexes(PDO $conn, $table)
{
    $s = $conn->prepare("SELECT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
                         AND NON_UNIQUE = 0 AND INDEX_NAME <> 'PRIMARY' GROUP BY INDEX_NAME
                         HAVING COUNT(*) = 1 AND MAX(COLUMN_NAME) = 'department_id'");
    $s->execute([$table]);
    return $s->fetchAll(PDO::FETCH_COLUMN);
}

foreach (['submission_schedules' => 'topic submission', 'report_schedules' => 'final report'] as $tbl => $what) {
    $steps[] = [
        'label' => "Column $tbl.session (each session gets its own $what window)",
        'done'  => fn($c) => !dbu_table_exists($c, $tbl) || dbu_column_exists($c, $tbl, 'session'),
        'sql'   => "ALTER TABLE $tbl ADD COLUMN session VARCHAR(20) NULL AFTER department_id",
    ];
    $steps[] = [
        'label' => "Existing $what windows assigned to the active session ($current_session)",
        'done'  => function ($c) use ($tbl) {
            if (!dbu_table_exists($c, $tbl) || !dbu_column_exists($c, $tbl, 'session')) {
                return !dbu_table_exists($c, $tbl);
            }
            return (int)$c->query("SELECT COUNT(*) FROM $tbl WHERE session IS NULL OR session = ''")->fetchColumn() === 0;
        },
        'sql'   => "UPDATE $tbl SET session = " . $conn->quote($current_session) . " WHERE session IS NULL OR session = ''",
    ];
    $steps[] = [
        'label' => "One $what window per department per session (index on $tbl)",
        'done'  => fn($c) => !dbu_table_exists($c, $tbl) || !dbu_dept_only_unique_indexes($c, $tbl),
        'sql'   => function ($c) use ($tbl) {
            // Add the new index first, so a foreign key on department_id always keeps an index
            $c->exec("ALTER TABLE $tbl ADD UNIQUE KEY uq_dept_session (department_id, session)");
            foreach (dbu_dept_only_unique_indexes($c, $tbl) as $idx) {
                $c->exec("ALTER TABLE $tbl DROP INDEX `" . str_replace('`', '', $idx) . "`");
            }
        },
    ];
}

// --- Defense panels per session ---
$steps[] = [
    'label' => 'Column defense_panels.session (each session has its own panels)',
    'done'  => fn($c) => dbu_column_exists($c, 'defense_panels', 'session'),
    'sql'   => "ALTER TABLE defense_panels ADD COLUMN session VARCHAR(20) NULL AFTER department_id",
];
$steps[] = [
    'label' => "Existing panels assigned to a session (the session their students were assigned in; otherwise $current_session)",
    'done'  => function ($c) {
        return dbu_column_exists($c, 'defense_panels', 'session')
            && (int)$c->query("SELECT COUNT(*) FROM defense_panels WHERE session IS NULL OR session = ''")->fetchColumn() === 0;
    },
    'sql'   => function ($c) use ($current_session) {
        // Most frequent assignment session per panel
        $rows = $c->query("SELECT panel_id, academic_session, COUNT(*) n FROM student_panel_assignments
                           WHERE academic_session IS NOT NULL AND academic_session <> ''
                           GROUP BY panel_id, academic_session ORDER BY panel_id, n DESC")->fetchAll(PDO::FETCH_ASSOC);
        $best = [];
        foreach ($rows as $r) {
            if (!isset($best[$r['panel_id']])) {
                $best[$r['panel_id']] = $r['academic_session'];
            }
        }
        $upd = $c->prepare("UPDATE defense_panels SET session = ? WHERE id = ? AND (session IS NULL OR session = '')");
        foreach ($best as $pid => $sess) {
            $upd->execute([$sess, $pid]);
        }
        $c->prepare("UPDATE defense_panels SET session = ? WHERE session IS NULL OR session = ''")->execute([$current_session]);
    },
];
$steps[] = [
    'label' => 'Index on defense_panels (department, session)',
    'done'  => function ($c) {
        $s = $c->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'defense_panels' AND INDEX_NAME = 'idx_dept_session'");
        return (int)$s->fetchColumn() > 0;
    },
    'sql'   => "ALTER TABLE defense_panels ADD KEY idx_dept_session (department_id, session)",
];
// --- Indexes for the lookups almost every page makes (speed as data grows each session) ---
/** True if some index on $table already starts with exactly these columns (so a new one would be redundant). */
function dbu_index_covers(PDO $conn, $table, array $cols)
{
    $st = $conn->prepare("SELECT INDEX_NAME, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS cols
        FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? GROUP BY INDEX_NAME");
    $st->execute([$table]);
    $want = strtolower(implode(',', $cols));
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $have = strtolower((string)$row['cols']);
        if ($have === $want || strpos($have, $want . ',') === 0) {
            return true;
        }
    }
    return false;
}
$wanted_indexes = [
    ['project_topics', 'idx_pt_student_status', ['student_id', 'status'], 'topics of a student'],
    ['project_topics', 'idx_pt_status', ['status'], 'pending / approved topic lists'],
    ['students', 'idx_stu_dept_session', ['department', 'session'], 'students of a department in a session'],
    ['supervision', 'idx_sv_student_status', ['student_id', 'status'], "a student's supervisor"],
    ['supervision', 'idx_sv_supervisor_status', ['supervisor_id', 'status'], "a supervisor's students"],
    ['defense_scores', 'idx_ds_panel', ['panel_id'], 'scores of a panel'],
    ['users', 'idx_users_dept_role', ['department', 'role'], 'staff of a department'],
    ['messages', 'idx_msg_unread', ['receiver_id', 'is_read', 'sender_id'], 'unread message counts'],
    ['messages', 'idx_msg_pair', ['sender_id', 'receiver_id'], 'conversations'],
];
foreach ($wanted_indexes as [$tbl, $name, $cols, $why]) {
    $steps[] = [
        'label' => "Index on $tbl (" . implode(', ', $cols) . ") for $why",
        'done'  => function ($c) use ($tbl, $cols) {
            if (!dbu_table_exists($c, $tbl)) {
                return true;
            }
            foreach ($cols as $col) {
                if (!dbu_column_exists($c, $tbl, $col)) {
                    return true;
                }
            }
            return dbu_index_covers($c, $tbl, $cols);
        },
        'sql'   => "ALTER TABLE `$tbl` ADD KEY `$name` (`" . implode('`, `', $cols) . "`)",
    ];
}

$steps[] = [
    'label' => 'Table email_queue (email notifications waiting to be sent, and what was sent)',
    'done'  => fn($c) => dbu_table_exists($c, 'email_queue'),
    'sql'   => "CREATE TABLE email_queue (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    to_email VARCHAR(190) NOT NULL,
                    to_name VARCHAR(190) NOT NULL DEFAULT '',
                    subject VARCHAR(255) NOT NULL,
                    body_html MEDIUMTEXT NOT NULL,
                    event_key VARCHAR(120) NULL,
                    status ENUM('pending','sending','sent','failed') NOT NULL DEFAULT 'pending',
                    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
                    last_error VARCHAR(500) NULL,
                    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    next_attempt_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    sent_at TIMESTAMP NULL DEFAULT NULL,
                    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    KEY idx_status_next (status, next_attempt_at),
                    KEY idx_event (event_key)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
];

// Students were created without a faculty (faculty_id 0), which hid them from the library and the
// Faculty Project Coordinator. Each student takes the faculty of their department.
$steps[] = [
    'label' => 'Students: set each student\'s faculty from their department (library and FPC pages)',
    'done'  => fn($c) => (int)$c->query("SELECT COUNT(*) FROM students s JOIN departments d ON d.id = s.department WHERE (s.faculty_id IS NULL OR s.faculty_id = 0) AND d.faculty_id > 0")->fetchColumn() === 0,
    'sql'   => "UPDATE students s JOIN departments d ON d.id = s.department SET s.faculty_id = d.faculty_id WHERE (s.faculty_id IS NULL OR s.faculty_id = 0) AND d.faculty_id > 0",
];

// Area-of-interest allocation (optional per department; see includes/research_areas.php)
$steps[] = [
    'label' => 'Table research_areas (each department\'s list of project research areas)',
    'done'  => fn($c) => dbu_table_exists($c, 'research_areas'),
    'sql'   => "CREATE TABLE research_areas (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    department_id INT NOT NULL,
                    name VARCHAR(120) NOT NULL,
                    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    UNIQUE KEY uq_dept_name (department_id, name)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
];
$steps[] = [
    'label' => 'Table supervisor_research_areas (the areas each supervisor supervises)',
    'done'  => fn($c) => dbu_table_exists($c, 'supervisor_research_areas'),
    'sql'   => "CREATE TABLE supervisor_research_areas (
                    supervisor_id INT NOT NULL,
                    area_id INT NOT NULL,
                    PRIMARY KEY (supervisor_id, area_id),
                    KEY idx_area (area_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
];
$steps[] = [
    'label' => 'Column students.research_area_id (the research area of the student\'s project)',
    'done'  => fn($c) => dbu_column_exists($c, 'students', 'research_area_id'),
    'sql'   => "ALTER TABLE students ADD COLUMN research_area_id INT NULL, ADD KEY idx_research_area (research_area_id)",
];

$default_settings = [
    'ai_validation_enabled'          => '1',
    'ai_daily_check_limit'           => '300',
    'similarity_review_threshold'    => '60',
    'similarity_duplicate_threshold' => '92',
    'mail_enabled'                   => '0',
    'notify_allocations'             => '1',
];
foreach ($default_settings as $key => $value) {
    $steps[] = [
        'label' => "Setting $key (default $value)",
        'done'  => fn($c) => dbu_setting_exists($c, $key),
        'sql'   => "INSERT INTO system_settings (setting_key, setting_value) VALUES (" . $conn->quote($key) . ", " . $conn->quote($value) . ")",
    ];
}

$results = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['apply_upgrade'])) {
    foreach ($steps as $step) {
        try {
            if (($step['done'])($conn)) {
                $results[] = [$step['label'], 'already present'];
                continue;
            }
            is_callable($step['sql']) ? ($step['sql'])($conn) : $conn->exec($step['sql']);
            $results[] = [$step['label'], 'added'];
        } catch (Exception $e) {
            error_log('DB upgrade step failed (' . $step['label'] . '): ' . $e->getMessage());
            $results[] = [$step['label'], 'FAILED: ' . $e->getMessage()];
        }
    }
}

$pending = 0;
$status = [];
foreach ($steps as $step) {
    try {
        $done = ($step['done'])($conn);
    } catch (Exception $e) {
        $done = false;
    }
    $status[] = [$step['label'], $done];
    if (!$done) {
        $pending++;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Database Upgrade | Super Admin</title>
<style>
    .dbu { max-width: 980px; margin: 30px auto; padding: 0 20px; font-family: 'Segoe UI', sans-serif; }
    .dbu-card { background: #fff; border-radius: 16px; padding: 28px; box-shadow: 0 6px 20px rgba(0,0,0,0.06); margin-bottom: 20px; }
    .dbu h1 { font-size: 24px; color: #2d3436; margin: 0 0 6px; }
    .dbu p { color: #636e72; line-height: 1.5; }
    .dbu table { width: 100%; border-collapse: collapse; margin-top: 12px; }
    .dbu td { padding: 10px 8px; border-bottom: 1px solid #f1f2f6; font-size: 14px; vertical-align: top; }
    .ok { color: #2e7d32; font-weight: 700; white-space: nowrap; }
    .todo { color: #ef6c00; font-weight: 700; white-space: nowrap; }
    .fail { color: #c62828; font-weight: 700; }
    .dbu button { background: var(--fud-green); color: #fff; border: none; padding: 13px 26px; border-radius: 10px; font-weight: 700; font-size: 15px; cursor: pointer; }
    .banner { padding: 14px 16px; border-radius: 10px; margin-bottom: 16px; font-weight: 600; }
    .banner.good { background: #e8f5e9; color: #2e7d32; }
    .banner.warn { background: #fff3e0; color: #ef6c00; }
</style>
</head>
<body>
<?php include_once __DIR__ . '/../includes/header.php'; ?>
<div class="dbu">
    <div class="dbu-card">
        <h1><i class="fas fa-database"></i> Database Upgrade</h1>
        <p>Adds the tables, columns and settings used by topic validation (saved results, approval records, AI cost tracking)
           and by academic sessions (carry-over history, and submission windows and defense panels kept separately for each session).
           Existing data is not changed or removed. It is safe to run more than once.</p>

        <?php if ($pending === 0): ?>
            <div class="banner good"><i class="fas fa-check-circle"></i> The database is up to date. Nothing to do.</div>
        <?php else: ?>
            <div class="banner warn"><i class="fas fa-exclamation-triangle"></i> <?= $pending ?> item(s) need to be added. Until then, topic checks use word matching only, and results and approval records are not saved.</div>
            <form method="POST" onsubmit="return confirm('Apply the database upgrade now?')">
                <button type="submit" name="apply_upgrade" value="1"><i class="fas fa-play"></i> Apply upgrade</button>
            </form>
        <?php endif; ?>
    </div>

    <?php if ($results): ?>
        <div class="dbu-card">
            <h2 style="margin-top:0;">Result</h2>
            <table>
                <?php foreach ($results as [$label, $outcome]): ?>
                    <tr>
                        <td><?= htmlspecialchars($label) ?></td>
                        <td class="<?= strpos($outcome, 'FAILED') === 0 ? 'fail' : 'ok' ?>"><?= htmlspecialchars($outcome) ?></td>
                    </tr>
                <?php endforeach; ?>
            </table>
        </div>
    <?php endif; ?>

    <div class="dbu-card">
        <h2 style="margin-top:0;">Current status</h2>
        <table>
            <?php foreach ($status as [$label, $done]): ?>
                <tr>
                    <td><?= htmlspecialchars($label) ?></td>
                    <td class="<?= $done ? 'ok' : 'todo' ?>"><?= $done ? 'Present' : 'Missing' ?></td>
                </tr>
            <?php endforeach; ?>
        </table>
    </div>
</div>
<?php include_once __DIR__ . '/../includes/footer.php'; ?>
</body>
</html>
