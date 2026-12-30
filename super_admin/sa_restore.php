<?php
/**
 * Restore the database from a backup made on the Backup & Export page.
 *
 * Guards:
 *  - Only files made by this system's backup are accepted. Every statement in the file is checked
 *    against the kinds a backup contains before the database is touched.
 *  - Two steps: the file is checked and its contents shown; restoring then needs the admin's
 *    password and the word RESTORE typed in.
 *  - A safety copy of the current database is saved first. If the restore fails part-way, or
 *    would leave no Super Admin account, the safety copy is put back automatically.
 *  - While it runs, other users see a short "being updated" notice (see includes/database.php).
 */
define('PV_RESTORE_PAGE', true); // this page stays reachable while the restore notice is up

require_once __DIR__ . '/../includes/session.php'; pv_session_start();
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/database.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header("Location: " . PROJECT_ROOT);
    exit();
}

require_once __DIR__ . '/../includes/backup_lib.php';

$h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
$fmt_size = function ($b) {
    return $b >= 1048576 ? round($b / 1048576, 1) . ' MB' : max(1, round($b / 1024)) . ' KB';
};
$ini_bytes = function ($v) {
    $v = trim((string)$v);
    $n = (float)$v;
    switch (strtolower(substr($v, -1))) {
        case 'g': $n *= 1024;
        // no break
        case 'm': $n *= 1024;
        // no break
        case 'k': $n *= 1024;
    }
    return (int)$n;
};
$upload_limit = min($ini_bytes(ini_get('upload_max_filesize')), $ini_bytes(ini_get('post_max_size')));

/** Checks the signed-in admin's password. */
$password_ok = function ($password) use ($conn) {
    $stmt = $conn->prepare("SELECT password FROM users WHERE id = ? AND role = 'admin'");
    $stmt->execute([$_SESSION['user_id']]);
    $hash = (string)$stmt->fetchColumn();
    return $hash !== '' && password_verify((string)$password, $hash);
};

// Uploaded files waiting for confirmation are removed after an hour.
bk_private_dir(BK_PENDING_DIR);
foreach (glob(BK_PENDING_DIR . '/*.upload') ?: [] as $f) {
    if (filemtime($f) < time() - 3600) {
        @unlink($f);
    }
}
$pending = $_SESSION['restore_pending'] ?? null;
if ($pending && !is_file(BK_PENDING_DIR . '/' . $pending['file'])) {
    unset($_SESSION['restore_pending']);
    $pending = null;
}
$forget_pending = function () use (&$pending) {
    if ($pending) {
        @unlink(BK_PENDING_DIR . '/' . $pending['file']);
    }
    unset($_SESSION['restore_pending']);
    $pending = null;
};

$error = '';
$result = null;   // outcome of a restore
$preview = null;  // parsed contents of the pending file
$action = $_POST['action'] ?? '';

/* ---------- Step 1: upload and check ---------- */
if ($action === 'check') {
    $forget_pending();
    $up = $_FILES['backup_file'] ?? null;
    $code = $up['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($code === UPLOAD_ERR_INI_SIZE || $code === UPLOAD_ERR_FORM_SIZE) {
        $error = 'The file is larger than this server accepts (' . $fmt_size($upload_limit) . '). Ask your hosting provider to raise the upload limit.';
    } elseif ($code === UPLOAD_ERR_NO_FILE) {
        $error = 'Choose a backup file first.';
    } elseif ($code !== UPLOAD_ERR_OK || !is_uploaded_file($up['tmp_name'])) {
        $error = 'The upload did not complete. Please try again.';
    } elseif (!preg_match('/\.(sql|sql\.gz|gz)$/i', (string)$up['name'])) {
        $error = 'Choose a backup file ending in .sql.gz or .sql, as downloaded from the Backup & Export page.';
    } else {
        @ini_set('memory_limit', '1024M');
        @set_time_limit(300);
        $sql = bk_read_backup_file($up['tmp_name'], $error);
        $parsed = $sql === null ? null : bk_parse_backup($sql, $error);
        unset($sql);
        if ($parsed !== null) {
            $name = bin2hex(random_bytes(16)) . '.upload';
            if (!bk_private_dir(BK_PENDING_DIR) || !move_uploaded_file($up['tmp_name'], BK_PENDING_DIR . '/' . $name)) {
                $error = 'The server could not keep the uploaded file (the hosting space may be full).';
            } else {
                $pending = $_SESSION['restore_pending'] = [
                    'file' => $name,
                    'original' => basename((string)$up['name']),
                    'size' => (int)$up['size'],
                    'uploaded' => time(),
                ];
                $preview = $parsed;
            }
        }
    }
}

/* ---------- Cancel ---------- */
if ($action === 'cancel') {
    $forget_pending();
}

/* ---------- Step 2: restore ---------- */
$signed_out = false;
if ($action === 'restore') {
    $typed = strtoupper(trim((string)($_POST['confirm_text'] ?? '')));
    if (!$pending) {
        $error = 'The uploaded file has expired. Please upload the backup again.';
    } elseif (!$password_ok($_POST['confirm_password'] ?? '')) {
        $error = 'That password is not correct. Nothing was restored.';
    } elseif ($typed !== 'RESTORE') {
        $error = 'Type the word RESTORE to confirm. Nothing was restored.';
    } else {
        $lock = @fopen(dirname(BK_RESTORE_FLAG) . '/restore.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            $error = 'Another restore is already running. Wait for it to finish, then reload this page.';
        } else {
            @ini_set('memory_limit', '1024M');
            @set_time_limit(0);
            ignore_user_abort(true);
            $started = microtime(true);

            $sql = bk_read_backup_file(BK_PENDING_DIR . '/' . $pending['file'], $error);
            $parsed = $sql === null ? null : bk_parse_backup($sql, $error);
            unset($sql);

            if ($parsed !== null) {
                @file_put_contents(BK_RESTORE_FLAG, json_encode(['by' => $_SESSION['username'] ?? '', 'started' => date('c')]));
                $result = ['ok' => false, 'safety' => null, 'rolled_back' => null, 'message' => ''];
                try {
                    $safety = bk_safety_backup($conn, $error);
                    if ($safety === null) {
                        $result['message'] = $error;
                    } else {
                        $result['safety'] = basename($safety);
                        $run_error = '';
                        $ok = bk_execute_statements($conn, $parsed['statements'], $run_error);
                        if ($ok && (int)$conn->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn() === 0) {
                            $ok = false;
                            $run_error = 'The backup has no Super Admin account, so no one could manage the system after restoring it.';
                        }
                        if ($ok) {
                            $result['ok'] = true;
                        } else {
                            error_log('Restore failed: ' . $run_error);
                            $result['message'] = $run_error;
                            // Put the database back as it was.
                            $back_error = '';
                            $back_sql = bk_read_backup_file($safety, $back_error);
                            $back = $back_sql === null ? null : bk_parse_backup($back_sql, $back_error);
                            unset($back_sql);
                            $result['rolled_back'] = $back !== null && bk_execute_statements($conn, $back['statements'], $back_error);
                            if (!$result['rolled_back']) {
                                error_log('Restore rollback failed: ' . $back_error);
                            }
                        }
                    }
                } catch (Throwable $e) {
                    error_log('Restore error: ' . $e->getMessage());
                    $result['message'] = 'Unexpected error: ' . $e->getMessage();
                } finally {
                    @unlink(BK_RESTORE_FLAG);
                }

                $seconds = round(microtime(true) - $started, 1);
                bk_log_add([
                    'type' => $result['ok'] ? 'Restore' : 'Restore failed',
                    'file' => $pending['original'],
                    'when' => date('Y-m-d H:i:s'),
                    'by' => $_SESSION['username'] ?? '',
                    'size' => $pending['size'],
                    'detail' => $result['ok']
                        ? count($parsed['tables']) . ' tables, ' . number_format(array_sum($parsed['rows'])) . ' rows, ' . $seconds . ' s'
                        : ($result['rolled_back'] ? 'undone automatically' : ($result['safety'] ? 'NOT undone' : 'nothing changed')),
                ]);
                $forget_pending();

                // The restored accounts may not include the admin who is signed in.
                if ($result['ok']) {
                    $me = $conn->prepare("SELECT COUNT(*) FROM users WHERE id = ? AND username = ? AND role = 'admin'");
                    $me->execute([$_SESSION['user_id'], $_SESSION['username'] ?? '']);
                    if ((int)$me->fetchColumn() === 0) {
                        $signed_out = true;
                        $_SESSION = [];
                        session_destroy();
                    }
                }
            }
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}

/* ---------- Download a safety copy ---------- */
$safety_files = bk_safety_files();
if ($action === 'download_safety') {
    $name = (string)($_POST['file'] ?? '');
    $match = null;
    foreach ($safety_files as $f) {
        if ($f['name'] === $name) {
            $match = $f;
        }
    }
    if (!$match) {
        $error = 'That safety copy no longer exists.';
    } elseif (!$password_ok($_POST['confirm_password'] ?? '')) {
        $error = 'That password is not correct.';
    } else {
        bk_begin_download($match['name'], substr($match['name'], -3) === '.gz' ? 'application/gzip' : 'application/sql', $match['size']);
        readfile(BK_SAFETY_DIR . '/' . $match['name']);
        exit();
    }
}

// Show the pending file again after a wrong password or a page reload.
if ($pending && $preview === null && !$result) {
    $sql = bk_read_backup_file(BK_PENDING_DIR . '/' . $pending['file'], $error);
    $preview = $sql === null ? null : bk_parse_backup($sql, $error);
    unset($sql);
    if ($preview === null) {
        $forget_pending();
    }
}
$current = bk_tables($conn);
$taken = 'the backup was taken';
if ($preview && $preview['created'] !== '') {
    $ts = strtotime($preview['created']);
    $taken = $ts ? date('j M Y, g:i a', $ts) : $preview['created'];
}

if ($signed_out): ?>
<!DOCTYPE html>
<html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Database restored | Project Validation System</title></head>
<body style="margin:0;font-family:system-ui,Segoe UI,Arial,sans-serif;background:#f4f6f4;display:flex;min-height:100vh;align-items:center;justify-content:center">
<div style="background:#fff;max-width:500px;margin:20px;padding:32px;border-radius:16px;border-top:5px solid #d4a72c;box-shadow:0 6px 20px rgba(0,0,0,.08)">
    <h1 style="color:#0f6b3a;font-size:22px;margin:0 0 12px">Database restored</h1>
    <p style="color:#444;line-height:1.6">The backup was restored. Your account is different in the restored data, so you have been signed out.
        Sign in again with a Super Admin account from the backup.</p>
    <p style="color:#444;line-height:1.6">A safety copy of the database as it was before is kept on the server: <strong><?= $h($result['safety']) ?></strong>.</p>
    <a href="<?= $h(PROJECT_ROOT) ?>" style="display:inline-block;margin-top:8px;background:#0f6b3a;color:#fff;padding:12px 20px;border-radius:10px;text-decoration:none;font-weight:600">Sign in</a>
</div></body></html>
<?php exit(); endif; ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Restore Backup | Super Admin</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        .rs-page { max-width: 1100px; margin: 0 auto; padding: 24px 20px 40px; }
        .rs-title h1 { font-size: 26px; color: var(--fud-green-darker); margin: 0 0 6px; display: flex; align-items: center; gap: 12px; }
        .rs-title p { color: var(--text-muted); margin: 0 0 22px; }
        .rs-title a { color: var(--fud-green); }
        .rs-card { background: #fff; border: 1px solid var(--border-color); border-radius: 16px; padding: 24px; margin-bottom: 22px; box-shadow: 0 4px 14px rgba(0,0,0,0.04); }
        .rs-card h2 { font-size: 19px; margin: 0 0 8px; color: var(--fud-green-darker); display: flex; align-items: center; gap: 10px; }
        .rs-card > p { color: var(--text-muted); margin: 0 0 16px; line-height: 1.55; }
        .rs-form { display: flex; gap: 12px; align-items: flex-end; flex-wrap: wrap; }
        .rs-form label { display: block; font-size: 14px; font-weight: 600; margin-bottom: 6px; color: var(--text-main); }
        .rs-form input[type=password], .rs-form input[type=text], .rs-form input[type=file] { padding: 11px 14px; border: 1.5px solid var(--border-color); border-radius: 10px; font-size: 16px; width: 280px; max-width: 100%; background: #fff; }
        .rs-form input[type=file] { width: 380px; font-size: 15px; }
        .rs-btn { display: inline-flex; align-items: center; gap: 8px; padding: 12px 18px; border: none; border-radius: 10px; font-weight: 600; font-size: 15px; cursor: pointer; font-family: inherit; text-decoration: none; }
        .rs-btn-primary { background: var(--fud-green); color: #fff; }
        .rs-btn-primary:hover { background: var(--fud-green-dark); }
        .rs-btn-danger { background: var(--fud-danger); color: #fff; }
        .rs-btn-danger:disabled { opacity: .45; cursor: not-allowed; }
        .rs-btn-plain { background: #eef1ef; color: var(--text-main); }
        .rs-btn-small { padding: 7px 12px; font-size: 13.5px; background: var(--fud-green-soft); color: var(--fud-green-dark); }
        .rs-alert { padding: 12px 16px; border-radius: 12px; margin-bottom: 18px; line-height: 1.55; }
        .rs-alert.err { background: #fef2f2; color: var(--fud-danger); border-left: 4px solid var(--fud-danger); }
        .rs-alert.ok { background: var(--fud-green-soft); color: var(--fud-green-darker); border-left: 4px solid var(--fud-green); }
        .rs-alert.warn { background: var(--fud-gold-soft); color: var(--fud-gold-dark); border-left: 4px solid var(--fud-gold); }
        .rs-steps { margin: 0 0 18px; padding-left: 20px; color: var(--text-muted); font-size: 14.5px; line-height: 1.75; }
        .rs-facts { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(200px, 100%), 1fr)); gap: 12px; margin-bottom: 18px; }
        .rs-fact { border: 1px solid var(--border-color); border-radius: 12px; padding: 12px 14px; }
        .rs-fact .k { font-size: 12.5px; color: var(--text-muted); text-transform: uppercase; letter-spacing: .04em; }
        .rs-fact .v { font-size: 16px; font-weight: 600; color: var(--text-main); margin-top: 4px; word-break: break-word; }
        .rs-table { width: 100%; border-collapse: collapse; font-size: 14.5px; }
        .rs-table th, .rs-table td { padding: 9px 12px; border-bottom: 1px solid var(--border-color); text-align: left; }
        .rs-table td.num, .rs-table th.num { text-align: right; }
        .rs-table tr.diff td { background: var(--fud-gold-soft); }
        .rs-table tr.diff td.num:nth-child(3) { font-weight: 700; }
        .rs-legend { font-size: 13.5px; color: var(--text-muted); margin: 0 0 8px; }
        .rs-fact .by { font-size: 13px; font-weight: 400; color: var(--text-muted); margin-top: 2px; }
        @media (max-width: 640px) { .rs-table { font-size: 13px; } .rs-table th, .rs-table td { padding: 7px 6px; word-break: break-word; } .rs-tag { white-space: normal; } }
        .rs-tag { display: inline-block; font-size: 12px; padding: 2px 8px; border-radius: 999px; font-weight: 600; }
        .rs-tag.new { background: var(--fud-green-soft); color: var(--fud-green-dark); }
        .rs-tag.kept { background: var(--fud-gold-soft); color: var(--fud-gold-dark); }
        .rs-confirm { margin-top: 20px; padding: 18px; border: 2px solid var(--fud-danger); border-radius: 14px; background: #fffafa; }
        .rs-confirm h3 { margin: 0 0 8px; color: var(--fud-danger); font-size: 17px; }
        .rs-confirm p { margin: 0 0 14px; color: var(--text-main); line-height: 1.55; }
        /* styles.css draws every form as a white card; these forms are inline controls */
        .rs-page form { background: none; padding: 0; margin: 0; box-shadow: none; border: none; max-width: none; width: auto; }
        .rs-page input { box-sizing: border-box; }
        @media (max-width: 640px) {
            .rs-form > div, .rs-form input, .rs-form .rs-btn { width: 100% !important; }
            .rs-form .rs-btn { justify-content: center; }
        }
    </style>
</head>
<body>
<?php include_once __DIR__ . '/../includes/header.php'; ?>

<div class="rs-page">
    <div class="rs-title">
        <h1><i class="fas fa-clock-rotate-left"></i> Restore Backup</h1>
        <p>Put the whole database back to how it was in a backup from the <a href="sa_backup.php">Backup &amp; Export</a> page.</p>
    </div>

    <?php if ($error && !$result): ?>
        <div class="rs-alert err" role="alert"><i class="fas fa-circle-exclamation"></i> <?= $h($error) ?></div>
    <?php endif; ?>

    <?php if ($result): ?>
        <?php if ($result['ok']): ?>
            <div class="rs-alert ok" role="status"><i class="fas fa-circle-check"></i>
                <strong>The database was restored.</strong> If the backup is from before a system update, open
                <a href="sa_db_upgrade.php">Database Upgrade</a> and run it once so the newest features keep working.
                The database as it was before is kept below as a safety copy.</div>
        <?php elseif ($result['rolled_back']): ?>
            <div class="rs-alert warn" role="alert"><i class="fas fa-triangle-exclamation"></i>
                <strong>The restore did not complete, and the database was put back exactly as it was.</strong> Nothing has changed.
                Reason: <?= $h($result['message']) ?></div>
        <?php elseif ($result['safety']): ?>
            <div class="rs-alert err" role="alert"><i class="fas fa-circle-exclamation"></i>
                <strong>The restore failed part-way and the automatic undo also failed.</strong> Download the safety copy
                <strong><?= $h($result['safety']) ?></strong> below and restore it from this page straight away.
                Reason: <?= $h($result['message']) ?></div>
        <?php else: ?>
            <div class="rs-alert err" role="alert"><i class="fas fa-circle-exclamation"></i>
                Nothing was restored. <?= $h($result['message']) ?></div>
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($preview && $pending): ?>
    <section class="rs-card">
        <h2><i class="fas fa-magnifying-glass"></i> Step 2: Check what will be restored</h2>
        <p>The file was checked and is a complete backup from this system. Nothing has been changed yet.</p>
        <div class="rs-facts">
            <div class="rs-fact"><div class="k">File</div><div class="v"><?= $h($pending['original']) ?></div></div>
            <div class="rs-fact"><div class="k">Backup taken</div><div class="v"><?= $h($preview['created'] !== '' ? $taken : 'Unknown') ?><?php if ($preview['created_by'] !== ''): ?><div class="by">by <?= $h($preview['created_by']) ?></div><?php endif; ?></div></div>
            <div class="rs-fact"><div class="k">Tables</div><div class="v"><?= count($preview['tables']) ?></div></div>
            <div class="rs-fact"><div class="k">Rows</div><div class="v"><?= number_format(array_sum($preview['rows'])) ?></div></div>
        </div>

        <p class="rs-legend">Tables whose number of rows will change are highlighted.</p>
        <table class="rs-table">
            <thead><tr><th>Table</th><th class="num">Rows now</th><th class="num">Rows in backup</th></tr></thead>
            <tbody>
            <?php
            $all = array_unique(array_merge(array_keys($current), $preview['tables']));
            sort($all);
            foreach ($all as $t):
                $in_backup = array_key_exists($t, $preview['rows']);
                $now = $current[$t] ?? null; ?>
                <tr class="<?= $in_backup && $now !== null && $now !== $preview['rows'][$t] ? 'diff' : '' ?>">
                    <td data-label="Table"><?= $h($t) ?>
                        <?php if (!$in_backup): ?><br><span class="rs-tag kept">Not in backup: left as it is</span>
                        <?php elseif ($now === null): ?><br><span class="rs-tag new">Will be created</span>
                        <?php endif; ?>
                    </td>
                    <td class="num" data-label="Rows now"><?= $now === null ? '-' : number_format($now) ?></td>
                    <td class="num" data-label="Rows in backup"><?= $in_backup ? number_format($preview['rows'][$t]) : '-' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>

        <div class="rs-confirm">
            <h3><i class="fas fa-triangle-exclamation"></i> This replaces the current data</h3>
            <p>Every table in the backup is replaced with the backup's copy. Anything added or changed since
                <strong><?= $h($taken) ?></strong> (new students, topics, scores, allocations) will be gone.
                A safety copy of the current database is saved first, and other users see a short "being updated" notice while it runs.</p>
            <form method="POST" class="rs-form" autocomplete="off" id="rsRestoreForm">
                <input type="hidden" name="action" value="restore">
                <div>
                    <label for="confirm_password">Your password</label>
                    <input type="password" id="confirm_password" name="confirm_password" required autocomplete="current-password">
                </div>
                <div>
                    <label for="confirm_text">Type RESTORE to confirm</label>
                    <input type="text" id="confirm_text" name="confirm_text" required autocomplete="off" spellcheck="false" placeholder="RESTORE">
                </div>
                <button type="submit" class="rs-btn rs-btn-danger" id="rsRestoreBtn" disabled><i class="fas fa-rotate-left"></i> Restore now</button>
            </form>
            <form method="POST" style="margin-top:12px">
                <input type="hidden" name="action" value="cancel">
                <button type="submit" class="rs-btn rs-btn-plain"><i class="fas fa-xmark"></i> Cancel and remove the uploaded file</button>
            </form>
        </div>
    </section>
    <?php else: ?>
    <section class="rs-card">
        <h2><i class="fas fa-upload"></i> Step 1: Upload a backup</h2>
        <p>Choose a <strong>.sql.gz</strong> (or <strong>.sql</strong>) file downloaded from Backup &amp; Export. It is checked first; nothing changes until you confirm in step 2.</p>
        <ol class="rs-steps">
            <li>Before restoring, take a fresh backup from <a href="sa_backup.php">Backup &amp; Export</a> in case you need today's data later.</li>
            <li>Only backups made by this system are accepted. Files from other tools, or that have been edited, are refused.</li>
            <li>Uploaded files (report PDFs, guidelines) are not part of the database and are not changed.</li>
        </ol>
        <form method="POST" enctype="multipart/form-data" class="rs-form">
            <input type="hidden" name="action" value="check">
            <div>
                <label for="backup_file">Backup file (up to <?= $h($fmt_size($upload_limit)) ?>)</label>
                <input type="file" id="backup_file" name="backup_file" accept=".gz,.sql" required>
            </div>
            <button type="submit" class="rs-btn rs-btn-primary"><i class="fas fa-file-shield"></i> Check file</button>
        </form>
    </section>
    <?php endif; ?>

    <?php if ($safety_files): ?>
    <section class="rs-card">
        <h2><i class="fas fa-life-ring"></i> Safety copies</h2>
        <p>The database as it was just before each restore. The newest three are kept on the server. To go back, download one and restore it above.</p>
        <form method="POST" class="rs-form" autocomplete="off" style="margin-bottom:14px">
            <input type="hidden" name="action" value="download_safety">
            <div>
                <label for="safety_file">Safety copy</label>
                <select id="safety_file" name="file" style="padding:11px 14px;border:1.5px solid var(--border-color);border-radius:10px;font-size:15px;max-width:100%">
                    <?php foreach ($safety_files as $f): ?>
                        <option value="<?= $h($f['name']) ?>"><?= $h(date('j M Y, g:i a', $f['time'])) ?> (<?= $h($fmt_size($f['size'])) ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label for="safety_password">Your password</label>
                <input type="password" id="safety_password" name="confirm_password" required autocomplete="current-password">
            </div>
            <button type="submit" class="rs-btn rs-btn-small"><i class="fas fa-download"></i> Download</button>
        </form>
    </section>
    <?php endif; ?>
</div>

<script>
(function () {
    var t = document.getElementById('confirm_text'), b = document.getElementById('rsRestoreBtn'), f = document.getElementById('rsRestoreForm');
    if (!t || !b) return;
    t.addEventListener('input', function () { b.disabled = this.value.trim().toUpperCase() !== 'RESTORE'; });
    f.addEventListener('submit', function () {
        b.disabled = true;
        b.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Restoring, please wait...';
    });
})();
</script>
<?php include_once __DIR__ . '/../includes/footer.php'; ?>
</body>
</html>
