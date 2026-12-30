<?php
/**
 * Database backup and table export for the Super Admin.
 *
 * Full backup: a gzip-compressed SQL file that recreates every table and its data
 * (structure, rows, views and triggers). It is built in a temporary file, sent to the
 * browser and deleted, so backups never use the hosting account's disk quota.
 * It contains password hashes, so the admin must confirm their password first.
 *
 * Table export: any table as a CSV file that opens in Excel. Password, passcode and
 * login-session columns are left out.
 */
require_once __DIR__ . '/../includes/session.php'; pv_session_start();
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/database.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header("Location: " . PROJECT_ROOT);
    exit();
}

require_once __DIR__ . '/../includes/backup_lib.php';

/** Readable names for the tables people will look for. Other tables show their own name. */
$bk_labels = [
    'students' => 'Students',
    'project_topics' => 'Project topics, reports and source-code links',
    'supervisors' => 'Supervisors',
    'supervision' => 'Supervisor allocations',
    'users' => 'User accounts',
    'departments' => 'Departments',
    'faculty' => 'Faculties',
    'defense_panels' => 'Defense panels',
    'panel_members' => 'Panel members',
    'student_panel_assignments' => 'Students on panels',
    'defense_scores' => 'Defense panel scores',
    'supervisor_assessments' => 'Supervisor assessments',
    'external_examiners' => 'External examiners',
    'chapter_approvals' => 'Chapter clearances',
    'past_projects' => 'Past projects archive',
    'submission_schedules' => 'Topic submission windows',
    'report_schedules' => 'Report submission windows',
    'evaluations' => 'System evaluation responses',
    'messages' => 'In-app messages',
    'library_temp_access' => 'Library guest access',
];

/** Columns never written to a CSV export. */
function bk_hidden_column($table, $column)
{
    $c = strtolower($column);
    return strpos($c, 'password') !== false
        || strpos($c, 'passcode') !== false
        || strpos($c, 'token') !== false
        || strpos($c, 'api_key') !== false
        || ($table === 'users' && $c === 'session');
}

$error = '';
$action = $_POST['action'] ?? '';

/* ---------- Full backup ---------- */
if ($action === 'full_backup') {
    $stmt = $conn->prepare("SELECT password FROM users WHERE id = ? AND role = 'admin'");
    $stmt->execute([$_SESSION['user_id']]);
    $hash = (string)$stmt->fetchColumn();
    if ($hash === '' || !password_verify((string)($_POST['confirm_password'] ?? ''), $hash)) {
        $error = 'That password is not correct. The backup was not created.';
    } else {
        @set_time_limit(0);
        @ini_set('memory_limit', '512M');
        $gzip = function_exists('gzopen');
        $tmp = tempnam(sys_get_temp_dir(), 'pvbk');
        $fh = $tmp !== false ? ($gzip ? gzopen($tmp, 'wb6') : fopen($tmp, 'wb')) : false;
        if (!$fh) {
            $error = 'The server could not create a temporary file for the backup. Please contact your hosting provider.';
        } else {
            try {
                $write = $gzip ? function ($s) use ($fh) { gzwrite($fh, $s); } : function ($s) use ($fh) { fwrite($fh, $s); };
                [$table_count, $row_count] = bk_write_sql($conn, $write);
                $gzip ? gzclose($fh) : fclose($fh);

                $size = filesize($tmp);
                $name = 'pv-backup-' . date('Y-m-d-Hi') . ($gzip ? '.sql.gz' : '.sql');
                bk_log_add([
                    'type' => 'Full backup', 'file' => $name, 'when' => date('Y-m-d H:i:s'),
                    'by' => $_SESSION['username'] ?? '', 'size' => $size,
                    'detail' => $table_count . ' tables, ' . number_format($row_count) . ' rows',
                ]);
                bk_begin_download($name, $gzip ? 'application/gzip' : 'application/sql', $size);
                readfile($tmp);
                @unlink($tmp);
                exit();
            } catch (Throwable $e) {
                if (is_resource($fh)) {
                    $gzip ? gzclose($fh) : fclose($fh);
                }
                @unlink($tmp);
                error_log('Backup failed: ' . $e->getMessage());
                $error = 'The backup could not be completed. The server error has been logged; please try again.';
            }
        }
    }
}

/* ---------- CSV export of one table ---------- */
$tables = bk_tables($conn);
if ($action === 'export_csv') {
    $table = (string)($_POST['table'] ?? '');
    if (!array_key_exists($table, $tables)) {
        $error = 'Unknown table.';
    } else {
        @set_time_limit(0);
        $qt = '`' . str_replace('`', '``', $table) . '`';
        $columns = array_values(array_filter(
            $conn->query("SHOW COLUMNS FROM $qt")->fetchAll(PDO::FETCH_COLUMN),
            function ($c) use ($table) { return !bk_hidden_column($table, $c); }
        ));
        $name = $table . '-' . date('Y-m-d') . '.csv';
        bk_log_add([
            'type' => 'CSV export', 'file' => $name, 'when' => date('Y-m-d H:i:s'),
            'by' => $_SESSION['username'] ?? '', 'size' => null,
            'detail' => number_format($tables[$table]) . ' rows',
        ]);
        bk_begin_download($name, 'text/csv; charset=UTF-8');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF"); // lets Excel read the file as UTF-8
        fputcsv($out, $columns);
        if ($columns) {
            $conn->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
            $stmt = $conn->query("SELECT " . implode(', ', array_map(function ($c) { return '`' . str_replace('`', '``', $c) . '`'; }, $columns)) . " FROM $qt");
            // Secrets kept as settings (such as the email account password) are not exported.
            $key_col = $table === 'system_settings' ? array_search('setting_key', $columns, true) : false;
            $val_col = $table === 'system_settings' ? array_search('setting_value', $columns, true) : false;
            while ($row = $stmt->fetch(PDO::FETCH_NUM)) {
                if ($key_col !== false && $val_col !== false && preg_match('/pass|secret|key/i', (string)$row[$key_col]) && (string)$row[$val_col] !== '') {
                    $row[$val_col] = '(hidden)';
                }
                foreach ($row as &$v) {
                    // A cell starting with = + - @ would run as a formula in Excel.
                    if (is_string($v) && $v !== '' && strpos('=+-@', $v[0]) !== false && !is_numeric($v)) {
                        $v = "'" . $v;
                    }
                }
                unset($v);
                fputcsv($out, $row);
            }
        }
        fclose($out);
        exit();
    }
}

$log = bk_log_read();
$last_full = null;
foreach ($log as $entry) {
    if (($entry['type'] ?? '') === 'Full backup') {
        $last_full = $entry;
        break;
    }
}
$total_rows = array_sum($tables);
$h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
$fmt_size = function ($b) {
    if ($b === null) return '';
    return $b >= 1048576 ? round($b / 1048576, 1) . ' MB' : max(1, round($b / 1024)) . ' KB';
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Backup &amp; Export | Super Admin</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        .bk-page { max-width: 1100px; margin: 0 auto; padding: 24px 20px 40px; }
        .bk-title h1 { font-size: 26px; color: var(--fud-green-darker); margin: 0 0 6px; display: flex; align-items: center; gap: 12px; }
        .bk-title p { color: var(--text-muted); margin: 0 0 22px; }
        .bk-card { background: #fff; border: 1px solid var(--border-color); border-radius: 16px; padding: 24px; margin-bottom: 22px; box-shadow: 0 4px 14px rgba(0,0,0,0.04); }
        .bk-card h2 { font-size: 19px; margin: 0 0 8px; color: var(--fud-green-darker); display: flex; align-items: center; gap: 10px; }
        .bk-card > p { color: var(--text-muted); margin: 0 0 16px; line-height: 1.55; }
        .bk-status { display: flex; gap: 12px; align-items: center; padding: 12px 14px; border-radius: 12px; margin-bottom: 18px; font-size: 14.5px; }
        .bk-status.ok { background: var(--fud-green-soft); color: var(--fud-green-darker); }
        .bk-status.warn { background: var(--fud-gold-soft); color: var(--fud-gold-dark); }
        .bk-form { display: flex; gap: 12px; align-items: flex-end; flex-wrap: wrap; }
        .bk-form label { display: block; font-size: 14px; font-weight: 600; margin-bottom: 6px; color: var(--text-main); }
        .bk-form input[type=password] { padding: 12px 14px; border: 1.5px solid var(--border-color); border-radius: 10px; font-size: 16px; width: 280px; max-width: 100%; }
        .bk-btn { display: inline-flex; align-items: center; gap: 8px; padding: 12px 18px; border: none; border-radius: 10px; font-weight: 600; font-size: 15px; cursor: pointer; font-family: inherit; text-decoration: none; }
        .bk-btn-primary { background: var(--fud-green); color: #fff; }
        .bk-btn-primary:hover { background: var(--fud-green-dark); }
        .bk-btn-small { padding: 7px 12px; font-size: 13.5px; background: var(--fud-green-soft); color: var(--fud-green-dark); }
        .bk-btn-small:hover { background: var(--fud-green); color: #fff; }
        .bk-alert { padding: 12px 16px; border-radius: 12px; background: #fef2f2; color: var(--fud-danger); border-left: 4px solid var(--fud-danger); margin-bottom: 18px; }
        .bk-notes { margin: 16px 0 0; padding-left: 20px; color: var(--text-muted); font-size: 14px; line-height: 1.7; }
        .bk-table { width: 100%; border-collapse: collapse; font-size: 14.5px; }
        .bk-table th, .bk-table td { padding: 10px 12px; border-bottom: 1px solid var(--border-color); text-align: left; }
        .bk-table td.num, .bk-table th.num { text-align: right; }
        .bk-table .tname { color: var(--text-muted); font-size: 12.5px; font-family: monospace; }
        /* styles.css draws every form as a white card; these forms are inline controls */
        .bk-page form { background: none; padding: 0; margin: 0; box-shadow: none; border: none; max-width: none; width: auto; }
        .bk-page input { box-sizing: border-box; }
        @media (max-width: 640px) {
            .bk-form > div, .bk-form input[type=password], .bk-form .bk-btn { width: 100%; }
            .bk-form .bk-btn { justify-content: center; }
        }
        .bk-filter { padding: 10px 14px; border: 1.5px solid var(--border-color); border-radius: 10px; font-size: 15px; width: 320px; max-width: 100%; margin-bottom: 12px; }
    </style>
</head>
<body>
<?php include_once __DIR__ . '/../includes/header.php'; ?>

<div class="bk-page">
    <div class="bk-title">
        <h1><i class="fas fa-database"></i> Backup &amp; Export</h1>
        <p>Download a full copy of the database, or export any table to open in Excel. To put a backup back, use <a href="sa_restore.php" style="color:var(--fud-green)">Restore Backup</a>.</p>
    </div>

    <?php if ($error): ?>
        <div class="bk-alert" role="alert"><i class="fas fa-circle-exclamation"></i> <?= $h($error) ?></div>
    <?php endif; ?>

    <section class="bk-card">
        <h2><i class="fas fa-shield-halved"></i> Full database backup</h2>
        <p>One compressed file (<strong>.sql.gz</strong>) with every table and all its data: <?= count($tables) ?> tables, <?= number_format($total_rows) ?> rows. It is created when you click, sent to your computer and not kept on the server, so it uses none of the hosting space.</p>

        <?php if ($last_full): ?>
            <?php $days = (int)floor((time() - strtotime($last_full['when'])) / 86400); ?>
            <div class="bk-status <?= $days > 7 ? 'warn' : 'ok' ?>">
                <i class="fas <?= $days > 7 ? 'fa-triangle-exclamation' : 'fa-circle-check' ?>"></i>
                <span>Last full backup: <strong><?= $h(date('j M Y, g:i a', strtotime($last_full['when']))) ?></strong>
                    (<?= $days === 0 ? 'today' : ($days === 1 ? 'yesterday' : $days . ' days ago') ?>) by <?= $h($last_full['by']) ?>.
                    <?= $days > 7 ? 'Consider taking a new one.' : '' ?></span>
            </div>
        <?php else: ?>
            <div class="bk-status warn"><i class="fas fa-triangle-exclamation"></i> <span>No full backup has been taken from this page yet.</span></div>
        <?php endif; ?>

        <form method="POST" class="bk-form" autocomplete="off">
            <input type="hidden" name="action" value="full_backup">
            <div>
                <label for="confirm_password">Confirm your password</label>
                <input type="password" id="confirm_password" name="confirm_password" required autocomplete="current-password">
            </div>
            <button type="submit" class="bk-btn bk-btn-primary"><i class="fas fa-download"></i> Download full backup</button>
        </form>

        <ul class="bk-notes">
            <li>The backup includes everyone's password hashes and personal details. Keep it somewhere safe, such as an encrypted drive, and don't email it or share it.</li>
            <li>Take one before switching to a new session, before a big import, and at least once a week during the session.</li>
            <li>Uploaded files (report PDFs, guidelines) are not inside the database. Back up the <code>assets/uploads</code> folder from cPanel's File Manager.</li>
            <li>To put a backup back, use <a href="sa_restore.php">Restore Backup</a>. It checks the file first, saves a safety copy of the current data, and asks for your password before replacing anything.</li>
        </ul>
    </section>

    <section class="bk-card">
        <h2><i class="fas fa-file-csv"></i> Export a table to Excel (CSV)</h2>
        <p>Downloads one table with all its rows as a CSV file that opens in Excel. Password, passcode and login-session columns are left out.</p>
        <input type="search" class="bk-filter" id="bkFilter" placeholder="Filter tables..." aria-label="Filter tables">
        <table class="bk-table" id="bkTables">
            <thead><tr><th>Table</th><th class="num">Rows</th><th class="num">Export</th></tr></thead>
            <tbody>
            <?php
            $ordered = $tables;
            uksort($ordered, function ($a, $b) use ($bk_labels) {
                $la = isset($bk_labels[$a]) ? 0 : 1; $lb = isset($bk_labels[$b]) ? 0 : 1;
                return $la <=> $lb ?: strcmp($a, $b);
            });
            foreach ($ordered as $table => $rows): ?>
                <tr>
                    <td data-label="Table">
                        <?= $h($bk_labels[$table] ?? $table) ?>
                        <?php if (isset($bk_labels[$table])): ?><div class="tname"><?= $h($table) ?></div><?php endif; ?>
                    </td>
                    <td class="num" data-label="Rows"><?= number_format($rows) ?></td>
                    <td class="num" data-label="Export">
                        <form method="POST" style="display:inline">
                            <input type="hidden" name="action" value="export_csv">
                            <input type="hidden" name="table" value="<?= $h($table) ?>">
                            <button type="submit" class="bk-btn bk-btn-small"><i class="fas fa-download"></i> CSV</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </section>

    <?php if ($log): ?>
    <section class="bk-card">
        <h2><i class="fas fa-clock-rotate-left"></i> Recent backups, exports and restores</h2>
        <table class="bk-table">
            <thead><tr><th>When</th><th>What</th><th>By</th><th>Details</th></tr></thead>
            <tbody>
            <?php foreach (array_slice($log, 0, 10) as $entry): ?>
                <tr>
                    <td data-label="When"><?= $h(date('j M Y, g:i a', strtotime($entry['when']))) ?></td>
                    <td data-label="What"><?= $h($entry['type']) ?><div class="tname"><?= $h($entry['file']) ?></div></td>
                    <td data-label="By"><?= $h($entry['by']) ?></td>
                    <td data-label="Details"><?= $h(trim($entry['detail'] . ($entry['size'] ? ' · ' . $fmt_size($entry['size']) : ''))) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </section>
    <?php endif; ?>
</div>

<script>
document.getElementById('bkFilter').addEventListener('input', function () {
    var q = this.value.toLowerCase();
    document.querySelectorAll('#bkTables tbody tr').forEach(function (tr) {
        tr.style.display = tr.textContent.toLowerCase().indexOf(q) === -1 ? 'none' : '';
    });
});
</script>
<?php include_once __DIR__ . '/../includes/footer.php'; ?>
</body>
</html>
