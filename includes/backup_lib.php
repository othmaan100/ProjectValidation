<?php
/**
 * Shared backup and restore code for the Super Admin pages (Backup & Export, Restore).
 *
 * Backups are plain SQL written by bk_write_sql(). Restores only accept files made by it:
 * bk_parse_backup() reads a file statement by statement and refuses anything that is not one of
 * the statement kinds a backup contains, before the database is touched.
 */

const BK_LOG_FILE = __DIR__ . "/../storage/backup_log.json";

/** Base tables of this database with exact row counts. */
function bk_tables(PDO $conn)
{
    $out = [];
    foreach ($conn->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_NUM) as $row) {
        $name = $row[0];
        $out[$name] = (int)$conn->query("SELECT COUNT(*) FROM `" . str_replace('`', '``', $name) . "`")->fetchColumn();
    }
    ksort($out);
    return $out;
}

function bk_log_read()
{
    if (!is_file(BK_LOG_FILE)) {
        return [];
    }
    $data = json_decode((string)@file_get_contents(BK_LOG_FILE), true);
    return is_array($data) ? $data : [];
}

function bk_log_add(array $entry)
{
    $dir = dirname(BK_LOG_FILE);
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    if (!is_file($dir . '/.htaccess')) {
        @file_put_contents($dir . '/.htaccess', "Require all denied\n");
    }
    $log = bk_log_read();
    array_unshift($log, $entry);
    @file_put_contents(BK_LOG_FILE, json_encode(array_slice($log, 0, 50), JSON_PRETTY_PRINT), LOCK_EX);
}

/** Stops every output buffer (the CSRF filter included) so a download streams as it is written. */
function bk_begin_download($filename, $type, $length = null)
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: ' . $type);
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('X-Content-Type-Options: nosniff');
    if ($length !== null) {
        header('Content-Length: ' . $length);
    }
}

/** Writes the full SQL backup through $write. Returns [table count, row count]. */
function bk_write_sql(PDO $conn, callable $write)
{
    $q = function ($name) { return '`' . str_replace('`', '``', $name) . '`'; };
    $db = (string)$conn->query("SELECT DATABASE()")->fetchColumn();

    // Read and write TIMESTAMP values in UTC, as mysqldump does, so a restore on a server
    // with a different time zone keeps the same moments in time.
    $saved_tz = (string)$conn->query("SELECT @@session.time_zone")->fetchColumn();
    $conn->exec("SET time_zone = '+00:00'");

    $write("-- Project Validation System: full database backup\n");
    $write("-- Database: " . $db . "\n");
    $write("-- Created: " . date('Y-m-d H:i:s T') . " by " . ($_SESSION['username'] ?? 'admin') . "\n");
    $write("-- Restore: import this file into an empty database (phpMyAdmin > Import, or: mysql dbname < file.sql)\n\n");
    $write("SET NAMES utf8mb4;\nSET time_zone = '+00:00';\nSET FOREIGN_KEY_CHECKS = 0;\nSET UNIQUE_CHECKS = 0;\nSET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\n\n");

    // Binary columns are written as hex so their bytes survive any character set.
    $binary = [];
    $cols = $conn->query("SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()");
    foreach ($cols->fetchAll(PDO::FETCH_ASSOC) as $c) {
        if (preg_match('/blob|binary/i', $c['DATA_TYPE'])) {
            $binary[$c['TABLE_NAME']][$c['COLUMN_NAME']] = true;
        }
    }

    $tables = $conn->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_NUM);
    $total_rows = 0;
    foreach ($tables as $t) {
        $table = $t[0];
        $create = $conn->query("SHOW CREATE TABLE " . $q($table))->fetch(PDO::FETCH_NUM)[1];
        $write("--\n-- Table " . $table . "\n--\nDROP TABLE IF EXISTS " . $q($table) . ";\n" . $create . ";\n\n");

        // Unbuffered: rows stream from MySQL one at a time, so large tables don't fill memory.
        $conn->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        $stmt = $conn->query("SELECT * FROM " . $q($table));
        $columns = null;
        $batch = [];
        $flush = function () use (&$batch, &$columns, $write, $q, $table) {
            if ($batch) {
                $write("INSERT INTO " . $q($table) . " (" . implode(', ', array_map($q, $columns)) . ") VALUES\n" . implode(",\n", $batch) . ";\n");
                $batch = [];
            }
        };
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if ($columns === null) {
                $columns = array_keys($row);
            }
            $values = [];
            foreach ($row as $col => $v) {
                if ($v === null) {
                    $values[] = 'NULL';
                } elseif (isset($binary[$table][$col])) {
                    $values[] = $v === '' ? "''" : '0x' . bin2hex($v);
                } else {
                    $values[] = $conn->quote($v);
                }
            }
            $batch[] = '(' . implode(', ', $values) . ')';
            $total_rows++;
            if (count($batch) >= 200) {
                $flush();
            }
        }
        $flush();
        $stmt->closeCursor();
        $conn->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
        $write("\n");
    }

    foreach ($conn->query("SHOW FULL TABLES WHERE Table_type = 'VIEW'")->fetchAll(PDO::FETCH_NUM) as $v) {
        $create = $conn->query("SHOW CREATE VIEW " . $q($v[0]))->fetch(PDO::FETCH_NUM)[1];
        $create = preg_replace('/DEFINER=`[^`]*`@`[^`]*`\s*/', '', $create);
        $write("DROP VIEW IF EXISTS " . $q($v[0]) . ";\n" . $create . ";\n\n");
    }
    foreach ($conn->query("SHOW TRIGGERS")->fetchAll(PDO::FETCH_ASSOC) as $tr) {
        $create = $conn->query("SHOW CREATE TRIGGER " . $q($tr['Trigger']))->fetch(PDO::FETCH_ASSOC)['SQL Original Statement'] ?? '';
        if ($create !== '') {
            $create = preg_replace('/DEFINER=`[^`]*`@`[^`]*`\s*/', '', $create);
            $write("DROP TRIGGER IF EXISTS " . $q($tr['Trigger']) . ";\nDELIMITER ;;\n" . $create . ";;\nDELIMITER ;\n\n");
        }
    }

    $write("SET FOREIGN_KEY_CHECKS = 1;\nSET UNIQUE_CHECKS = 1;\n-- End of backup\n");
    $conn->exec("SET time_zone = " . $conn->quote($saved_tz));
    return [count($tables), $total_rows];
}

/* ======================================================================
 * Restore
 * ====================================================================== */

const BK_SAFETY_DIR = __DIR__ . '/../storage/restore_safety';
const BK_PENDING_DIR = __DIR__ . '/../storage/restore_pending';
const BK_RESTORE_FLAG = __DIR__ . '/../storage/restore_in_progress';
const BK_MAX_SQL_BYTES = 268435456; // 256 MB once uncompressed

/** Makes a folder inside storage/ that the web server never serves. */
function bk_private_dir($dir)
{
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    $storage = dirname($dir);
    foreach ([$storage, $dir] as $d) {
        if (is_dir($d) && !is_file($d . '/.htaccess')) {
            @file_put_contents($d . '/.htaccess', "Require all denied\n");
        }
    }
    return is_dir($dir) && is_writable($dir);
}

/** Reads a backup file (.sql or .sql.gz, told apart by its first bytes). Returns the SQL text or null. */
function bk_read_backup_file($path, &$error)
{
    $fh = @fopen($path, 'rb');
    if (!$fh) {
        $error = 'The uploaded file could not be read.';
        return null;
    }
    $magic = fread($fh, 2);
    fclose($fh);
    $gz = $magic === "\x1f\x8b";
    if ($gz && !function_exists('gzopen')) {
        $error = 'This server cannot open compressed (.gz) files. Unzip the backup on your computer and upload the .sql file.';
        return null;
    }
    $fh = $gz ? @gzopen($path, 'rb') : @fopen($path, 'rb');
    if (!$fh) {
        $error = 'The uploaded file could not be read.';
        return null;
    }
    $sql = '';
    while (!($gz ? gzeof($fh) : feof($fh))) {
        $chunk = $gz ? gzread($fh, 1048576) : fread($fh, 1048576);
        if ($chunk === false) {
            $error = 'The file is damaged and could not be decompressed.';
            $sql = null;
            break;
        }
        $sql .= $chunk;
        if (strlen($sql) > BK_MAX_SQL_BYTES) {
            $error = 'The backup is larger than 256 MB once uncompressed, which this page cannot restore.';
            $sql = null;
            break;
        }
    }
    $gz ? gzclose($fh) : fclose($fh);
    return $sql;
}

/**
 * Splits SQL text into statements the way MySQL reads them: quotes (with backslash escapes),
 * backtick names, "-- " comments and DELIMITER lines. /* *\/ and # comments never appear in
 * a backup and are refused, so no text can hide from the statement check. Returns null on error.
 */
function bk_split_sql($sql, &$error)
{
    $n = strlen($sql);
    $i = 0;
    $delim = ';';
    $cur = '';
    $out = [];
    $line_start = true;
    while ($i < $n) {
        if ($line_start && trim($cur) === '' && preg_match('/\GDELIMITER[ \t]+(\S+)[ \t]*(\r?\n|$)/A', $sql, $m, 0, $i)) {
            $delim = $m[1];
            $i += strlen($m[0]);
            $cur = '';
            continue;
        }
        $line_start = false;
        $c = $sql[$i];
        if ($c === "'" || $c === '"' || $c === '`') {
            $j = $i + 1;
            while (true) {
                $j += strcspn($sql, $c === '`' ? '`' : $c . '\\', $j);
                if ($j >= $n) {
                    $error = 'The file ends inside a quoted value, so it is incomplete or damaged.';
                    return null;
                }
                if ($sql[$j] === '\\') {
                    $j += 2;
                    continue;
                }
                break; // closing quote; a doubled quote simply opens the next quoted part
            }
            $cur .= substr($sql, $i, $j - $i + 1);
            $i = $j + 1;
            continue;
        }
        if ($c === '-' && substr($sql, $i, 2) === '--' && ($i + 2 >= $n || ctype_space($sql[$i + 2]))) {
            $eol = strpos($sql, "\n", $i);
            $i = $eol === false ? $n : $eol;
            continue;
        }
        if ($c === '#' || ($c === '/' && substr($sql, $i, 2) === '/*')) {
            $error = 'The file contains comments a backup from this system never has, so it was refused.';
            return null;
        }
        if (substr($sql, $i, strlen($delim)) === $delim) {
            if (trim($cur) !== '') {
                $out[] = trim($cur);
            }
            $cur = '';
            $i += strlen($delim);
            continue;
        }
        if ($c === "\n") {
            $line_start = true;
        }
        $stop = strcspn($sql, "'\"`-#/\n" . $delim[0], $i + 1) + 1;
        $cur .= substr($sql, $i, $stop);
        $i += $stop;
    }
    if (trim($cur) !== '') {
        $error = 'The file ends in the middle of a statement, so it is incomplete.';
        return null;
    }
    return $out;
}

/** The kinds of statement bk_write_sql() writes. Anything else makes the whole file refused. */
function bk_statement_allowed($s)
{
    static $patterns = [
        '/^SET NAMES utf8mb4$/',
        "/^SET time_zone = '\\+00:00'$/",
        '/^SET (FOREIGN_KEY_CHECKS|UNIQUE_CHECKS) = [01]$/',
        "/^SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO'$/",
        '/^DROP TABLE IF EXISTS `[^`]+`$/',
        '/^CREATE TABLE `[^`]+` \(/',
        '/^INSERT INTO `[^`]+` \(/',
        '/^DROP VIEW IF EXISTS `[^`]+`$/',
        '/^CREATE (ALGORITHM=\w+ )?(SQL SECURITY \w+ )?VIEW `[^`]+` AS /',
        '/^DROP TRIGGER IF EXISTS `[^`]+`$/',
        '/^CREATE TRIGGER `[^`]+` /',
    ];
    foreach ($patterns as $p) {
        if (preg_match($p, $s)) {
            return true;
        }
    }
    return false;
}

/**
 * Checks a backup file completely without touching the database.
 * Returns ['statements', 'tables', 'rows', 'created', 'database'] or null with $error set.
 */
function bk_parse_backup($sql, &$error)
{
    $sql = preg_replace('/^\xEF\xBB\xBF/', '', $sql);
    if (!preg_match("/^-- Project Validation System: full database backup\r?\n/", $sql)) {
        $error = 'This is not a backup made by this system\'s Backup & Export page, so it cannot be restored here.';
        return null;
    }
    if (!preg_match('/-- End of backup\s*$/', $sql)) {
        $error = 'The backup is incomplete: its last part is missing. The download may have been interrupted; take or upload the file again.';
        return null;
    }
    $statements = bk_split_sql($sql, $error);
    if ($statements === null) {
        return null;
    }
    $tables = [];
    $rows = [];
    foreach ($statements as $k => $s) {
        if (!bk_statement_allowed($s)) {
            $error = 'Statement ' . ($k + 1) . ' is not something a backup from this system contains ("'
                . mb_strimwidth(preg_replace('/\s+/', ' ', $s), 0, 70, '...') . '"), so the file was refused.';
            return null;
        }
        if (preg_match('/^CREATE TABLE `([^`]+)`/', $s, $m)) {
            $tables[$m[1]] = true;
            $rows[$m[1]] = 0;
        } elseif (preg_match('/^INSERT INTO `([^`]+)`/', $s, $m)) {
            if (!isset($tables[$m[1]])) {
                $error = 'The file adds rows to a table it never creates (' . $m[1] . '), so it was refused.';
                return null;
            }
            $rows[$m[1]] += substr_count($s, "),\n(") + 1;
        }
    }
    if (!isset($tables['users'])) {
        $error = 'The backup has no user accounts table, so restoring it would lock everyone out. It was refused.';
        return null;
    }
    preg_match('/^-- Created: (.+?)(?: by (.+))?\r?$/m', $sql, $c);
    preg_match('/^-- Database: (.+)$/m', $sql, $d);
    return [
        'statements' => $statements,
        'tables' => array_keys($tables),
        'rows' => $rows,
        'created' => trim($c[1] ?? ''),
        'created_by' => trim($c[2] ?? ''),
        'database' => trim($d[1] ?? ''),
    ];
}

/** Runs checked statements. Returns true, or false with $error naming the statement that failed. */
function bk_execute_statements(PDO $conn, array $statements, &$error)
{
    $saved = $conn->query("SELECT @@session.time_zone, @@session.sql_mode")->fetch(PDO::FETCH_NUM);
    $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $ok = true;
    $last_touch = time();
    foreach ($statements as $k => $s) {
        try {
            $conn->exec($s);
        } catch (PDOException $e) {
            $where = preg_match('/^(?:CREATE TABLE|INSERT INTO|DROP TABLE IF EXISTS) `([^`]+)`/', $s, $m) ? ' (table ' . $m[1] . ')' : '';
            $error = 'Statement ' . ($k + 1) . $where . ' failed: ' . $e->getMessage();
            $ok = false;
            break;
        }
        if (time() - $last_touch >= 20) { // keeps the "being restored" notice alive during long restores
            @touch(BK_RESTORE_FLAG);
            $last_touch = time();
        }
    }
    try {
        $conn->exec("SET FOREIGN_KEY_CHECKS = 1");
        $conn->exec("SET UNIQUE_CHECKS = 1");
        $conn->exec("SET time_zone = " . $conn->quote($saved[0]) . ", sql_mode = " . $conn->quote($saved[1]));
    } catch (PDOException $e) {
        error_log('Restore: could not reset session settings: ' . $e->getMessage());
    }
    return $ok;
}

/** Writes a full backup into storage/restore_safety and keeps the newest three. Returns the path or null. */
function bk_safety_backup(PDO $conn, &$error)
{
    if (!bk_private_dir(BK_SAFETY_DIR)) {
        $error = 'The server would not let the system save a safety copy (storage folder not writable), so nothing was restored.';
        return null;
    }
    $gzip = function_exists('gzopen');
    $path = BK_SAFETY_DIR . '/pv-before-restore-' . date('Y-m-d-His') . ($gzip ? '.sql.gz' : '.sql');
    $fh = $gzip ? @gzopen($path, 'wb6') : @fopen($path, 'wb');
    if (!$fh) {
        $error = 'The safety copy could not be written (the hosting space may be full), so nothing was restored.';
        return null;
    }
    $failed = false;
    try {
        $write = $gzip
            ? function ($s) use ($fh, &$failed) { if (gzwrite($fh, $s) === false) { $failed = true; } }
            : function ($s) use ($fh, &$failed) { if (fwrite($fh, $s) === false) { $failed = true; } };
        bk_write_sql($conn, $write);
    } catch (Throwable $e) {
        error_log('Restore safety backup failed: ' . $e->getMessage());
        $failed = true;
    }
    $gzip ? gzclose($fh) : fclose($fh);
    if ($failed || !filesize($path)) {
        @unlink($path);
        $error = 'The safety copy could not be completed (the hosting space may be full), so nothing was restored.';
        return null;
    }
    $all = bk_safety_files();
    foreach (array_slice($all, 3) as $old) {
        @unlink(BK_SAFETY_DIR . '/' . $old['name']);
    }
    return $path;
}

/** Safety copies, newest first: [['name', 'size', 'time'], ...]. */
function bk_safety_files()
{
    $out = [];
    foreach (glob(BK_SAFETY_DIR . '/pv-before-restore-*.sql*') ?: [] as $f) {
        $out[] = ['name' => basename($f), 'size' => filesize($f), 'time' => filemtime($f)];
    }
    usort($out, function ($a, $b) { return $b['time'] <=> $a['time']; });
    return $out;
}
