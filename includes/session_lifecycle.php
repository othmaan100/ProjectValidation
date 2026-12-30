<?php
/**
 * Academic session lifecycle.
 *
 * The Super Admin's "Active Academic Session" setting ($current_session, loaded in db.php) decides
 * which students are live. A student whose students.session is not the active session belongs to a
 * CLOSED session:
 *   - they can still log in and view their records, but cannot submit topics or upload files;
 *   - supervisors, DPCs and HODs see and act on current-session students only (previous sessions
 *     can be viewed, read-only, where a page offers it);
 *   - topic and report submission windows are set per department AND per session, so opening a
 *     window for the new session does not reopen it for the old one.
 * Nothing is deleted when the session changes, and switching the setting back reopens the old session.
 * A student who repeats the project year is moved into the active session with "Carry Over"
 * (DPC/HOD), which keeps their account, topics and history.
 */

function sl_column_exists(PDO $conn, $table, $column)
{
    static $cache = [];
    $k = "$table.$column";
    if (!isset($cache[$k])) {
        try {
            $s = $conn->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
            $s->execute([$table, $column]);
            $cache[$k] = (int)$s->fetchColumn() > 0;
        } catch (Exception $e) {
            $cache[$k] = false;
        }
    }
    return $cache[$k];
}

function sl_table_exists(PDO $conn, $table)
{
    static $cache = [];
    if (!isset($cache[$table])) {
        try {
            $s = $conn->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
            $s->execute([$table]);
            $cache[$table] = (int)$s->fetchColumn() > 0;
        } catch (Exception $e) {
            $cache[$table] = false;
        }
    }
    return $cache[$table];
}

/** The active session (set by the Super Admin). */
function sl_current_session()
{
    global $current_session;
    return (string)$current_session;
}

/** The session of a student, or null if not found. */
function sl_student_session(PDO $conn, $studentId)
{
    $s = $conn->prepare("SELECT session FROM students WHERE id = ?");
    $s->execute([(int)$studentId]);
    $v = $s->fetchColumn();
    return $v === false ? null : (string)$v;
}

/** True when the student belongs to a session other than the active one. */
function sl_student_is_closed(PDO $conn, $studentId)
{
    $sess = sl_student_session($conn, $studentId);
    return $sess !== null && $sess !== sl_current_session();
}

/**
 * For student pages that change data: a student of a closed session is sent back to their
 * dashboard with an explanation. Call it before handling the form (and before showing it).
 */
function sl_block_closed_student(PDO $conn, $studentId)
{
    if (sl_student_is_closed($conn, $studentId)) {
        header('Location: index.php?error=session_closed');
        exit();
    }
}

/** Message shown to a closed-session student. */
function sl_closed_message(PDO $conn, $studentId)
{
    $sess = sl_student_session($conn, $studentId);
    return 'Your academic session (' . $sess . ') has been closed. You can still view your records, '
        . 'but you can no longer submit topics or upload files. If you are repeating your project, '
        . 'ask your Project Coordinator to carry you over to the ' . sl_current_session() . ' session.';
}

/* ------------------------------------------------------------------ */
/*  Submission windows (topic and final report) per department+session */
/* ------------------------------------------------------------------ */

/** Whether the schedule tables have the session column (after Database Upgrade). */
function sl_schedules_per_session(PDO $conn, $table)
{
    return sl_column_exists($conn, $table, 'session');
}

/**
 * The department's schedule row for a session ($table is submission_schedules or report_schedules).
 * Before the database upgrade the tables have one row per department, which is returned as is.
 */
function sl_schedule_fetch(PDO $conn, $table, $deptId, $session, $activeOnly = false)
{
    $table = $table === 'report_schedules' ? 'report_schedules' : 'submission_schedules';
    $sql = "SELECT * FROM $table WHERE department_id = ?";
    $params = [$deptId];
    if (sl_schedules_per_session($conn, $table)) {
        $sql .= " AND session = ?";
        $params[] = $session;
    }
    if ($activeOnly) {
        $sql .= " AND is_active = 1";
    }
    $s = $conn->prepare($sql . " LIMIT 1");
    $s->execute($params);
    return $s->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Create or update the department's schedule for a session. */
function sl_schedule_save(PDO $conn, $table, $deptId, $session, $start, $end, $isActive)
{
    $table = $table === 'report_schedules' ? 'report_schedules' : 'submission_schedules';
    $existing = sl_schedule_fetch($conn, $table, $deptId, $session);
    if ($existing) {
        $conn->prepare("UPDATE $table SET submission_start = ?, submission_end = ?, is_active = ? WHERE id = ?")
             ->execute([$start, $end, $isActive, $existing['id']]);
    } elseif (sl_schedules_per_session($conn, $table)) {
        $conn->prepare("INSERT INTO $table (department_id, session, submission_start, submission_end, is_active) VALUES (?, ?, ?, ?, ?)")
             ->execute([$deptId, $session, $start, $end, $isActive]);
    } else {
        $conn->prepare("INSERT INTO $table (department_id, submission_start, submission_end, is_active) VALUES (?, ?, ?, ?)")
             ->execute([$deptId, $start, $end, $isActive]);
    }
}

/* ------------------------------------------------------------------ */
/*  Carry over                                                         */
/* ------------------------------------------------------------------ */

/**
 * Move a previous-session student of the given department into the active session.
 * Their account, topics, supervisor and history are kept. Returns ['ok' => bool, 'message' => string].
 */
function sl_carry_over(PDO $conn, $studentId, $deptId, $actorId, $note = '')
{
    $to = sl_current_session();
    try {
        $conn->beginTransaction();
        $s = $conn->prepare("SELECT id, name, reg_no, session, department FROM students WHERE id = ? FOR UPDATE");
        $s->execute([(int)$studentId]);
        $st = $s->fetch(PDO::FETCH_ASSOC);
        if (!$st || (string)$st['department'] !== (string)$deptId) {
            throw new RuntimeException('Student not found in your department.');
        }
        if ((string)$st['session'] === $to) {
            throw new RuntimeException($st['reg_no'] . ' is already in the ' . $to . ' session.');
        }
        $conn->prepare("UPDATE students SET session = ? WHERE id = ?")->execute([$to, $st['id']]);
        if (sl_table_exists($conn, 'student_session_history')) {
            $conn->prepare("INSERT INTO student_session_history (student_id, from_session, to_session, moved_by, note) VALUES (?, ?, ?, ?, ?)")
                 ->execute([$st['id'], $st['session'], $to, $actorId, $note !== '' ? mb_substr($note, 0, 255) : null]);
        }
        $conn->prepare("INSERT INTO feedback (student_reg_no, message) VALUES (?, ?)")
             ->execute([$st['reg_no'], 'You have been carried over from the ' . $st['session'] . ' session to the ' . $to . ' session. Your earlier records are kept.']);
        $conn->commit();
        return ['ok' => true, 'message' => $st['name'] . ' (' . $st['reg_no'] . ') was carried over from ' . $st['session'] . ' to ' . $to . '.'];
    } catch (Exception $e) {
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }
        return ['ok' => false, 'message' => $e instanceof RuntimeException ? $e->getMessage() : 'Carry over failed: ' . safe_error($e)];
    }
}

/* ------------------------------------------------------------------ */
/*  Supervisor load                                                    */
/* ------------------------------------------------------------------ */

/**
 * Recounts each supervisor's load (supervisors.current_load) as their active allocations of
 * students in the active session. Allocations of earlier-session students stay on record but no
 * longer take a slot, so a new session starts with free capacity; a carried-over student moves
 * into the new session and keeps counting. Also corrects any drift in the stored counter.
 * Pass a department id to recount only that department. Returns the number of supervisors changed.
 */
function sl_sync_supervisor_loads(PDO $conn, $deptId = null)
{
    try {
        $sql = "UPDATE supervisors su
                SET su.current_load = (
                    SELECT COUNT(*) FROM supervision sp
                    JOIN students s ON s.id = sp.student_id
                    WHERE sp.supervisor_id = su.id AND sp.status = 'active' AND s.session = ?
                )";
        $params = [sl_current_session()];
        if ($deptId !== null) {
            $sql .= " WHERE su.department = ?";
            $params[] = $deptId;
        }
        $stmt = $conn->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount();
    } catch (PDOException $e) {
        error_log('Could not recount supervisor loads: ' . $e->getMessage());
        return 0;
    }
}

/* ------------------------------------------------------------------ */
/*  Defense panels per session                                         */
/* ------------------------------------------------------------------ */
/*
 * Each defense panel belongs to one academic session (defense_panels.session, added by the
 * Database Upgrade). Coordinators, supervisors and external examiners work with the active
 * session's panels; earlier panels and their scores stay viewable but are read-only.
 * Result pages count a student's defense scores only from panels of the student's own session,
 * so a carried-over student's old and new scores are not mixed (formulas are unchanged).
 * Before the upgrade, panels have no session and everything behaves as before.
 */

function sl_panels_per_session(PDO $conn)
{
    return sl_column_exists($conn, 'defense_panels', 'session');
}

/** SQL to keep only active-session panels, e.g. " AND dp.session = '2026/2027'" (empty before the upgrade). */
function sl_panel_scope(PDO $conn, $alias = 'dp')
{
    return sl_panels_per_session($conn) ? " AND $alias.session = " . $conn->quote(sl_current_session()) : '';
}

/** SQL to keep only panels of a different (closed) session. */
function sl_panel_scope_previous(PDO $conn, $alias = 'dp')
{
    return sl_panels_per_session($conn) ? " AND $alias.session <> " . $conn->quote(sl_current_session()) : " AND 1 = 0";
}

/**
 * For result pages: a defense score counts only if its panel belongs to the student's own session.
 * Appended to "JOIN defense_panels dp ON ds.panel_id = dp.id" ($dp = panel alias, $s = student alias).
 */
function sl_panel_result_cond(PDO $conn, $dp = 'dp', $s = 's')
{
    return sl_panels_per_session($conn) ? " AND ($dp.session IS NULL OR $dp.session = $s.session)" : '';
}

/** The session a panel belongs to, '' if unknown (before the upgrade), or null if no such panel. */
function sl_panel_session(PDO $conn, $panelId)
{
    if (!sl_panels_per_session($conn)) {
        $st = $conn->prepare("SELECT 1 FROM defense_panels WHERE id = ?");
        $st->execute([(int)$panelId]);
        return $st->fetchColumn() ? '' : null;
    }
    $st = $conn->prepare("SELECT COALESCE(session, '') FROM defense_panels WHERE id = ?");
    $st->execute([(int)$panelId]);
    $v = $st->fetchColumn();
    return $v === false ? null : (string)$v;
}

/** True if the panel can still be changed or scored (it belongs to the active session). */
function sl_panel_is_open(PDO $conn, $panelId)
{
    $sess = sl_panel_session($conn, $panelId);
    return $sess !== null && ($sess === '' || $sess === sl_current_session());
}

function sl_panel_closed_message($session)
{
    return 'This panel belongs to the closed ' . $session . ' session. Its scores can be viewed and printed but no longer changed.';
}

/** The most recent earlier session (before the active one) of the department that has panels, or null. */
function sl_previous_panel_session(PDO $conn, $deptId)
{
    if (!sl_panels_per_session($conn)) {
        return null;
    }
    $st = $conn->prepare("SELECT session FROM defense_panels WHERE department_id = ? AND session IS NOT NULL AND session < ? GROUP BY session ORDER BY session DESC LIMIT 1");
    $st->execute([$deptId, sl_current_session()]);
    $v = $st->fetchColumn();
    return $v === false ? null : (string)$v;
}

/**
 * Recreate a session's panels (name, type, capacity, venue, members) for the active session,
 * with no students, dates or scores. Panels that already exist in the active session with the same
 * name and type are skipped. Returns ['ok', 'message'].
 */
function sl_copy_panels(PDO $conn, $deptId, $fromSession)
{
    $to = sl_current_session();
    if (!sl_panels_per_session($conn)) {
        return ['ok' => false, 'message' => 'Run the Database Upgrade first (Super Admin).'];
    }
    if ($fromSession === $to) {
        return ['ok' => false, 'message' => 'Choose an earlier session to copy from.'];
    }
    try {
        $conn->beginTransaction();
        $src = $conn->prepare("SELECT * FROM defense_panels WHERE department_id = ? AND session = ?");
        $src->execute([$deptId, $fromSession]);
        $panels = $src->fetchAll(PDO::FETCH_ASSOC);
        $exists = $conn->prepare("SELECT 1 FROM defense_panels WHERE department_id = ? AND session = ? AND panel_name = ? AND panel_type = ?");
        $ins = $conn->prepare("INSERT INTO defense_panels (panel_name, panel_type, department_id, session, max_students, venue, panel_date, panel_time) VALUES (?, ?, ?, ?, ?, ?, NULL, NULL)");
        $mem = $conn->prepare("SELECT supervisor_id FROM panel_members WHERE panel_id = ?");
        $insMem = $conn->prepare("INSERT INTO panel_members (panel_id, supervisor_id) VALUES (?, ?)");
        $made = $skipped = 0;
        foreach ($panels as $p) {
            $exists->execute([$deptId, $to, $p['panel_name'], $p['panel_type']]);
            if ($exists->fetchColumn()) {
                $skipped++;
                continue;
            }
            $ins->execute([$p['panel_name'], $p['panel_type'], $deptId, $to, $p['max_students'], $p['venue']]);
            $newId = $conn->lastInsertId();
            $mem->execute([$p['id']]);
            foreach ($mem->fetchAll(PDO::FETCH_COLUMN) as $uid) {
                $insMem->execute([$newId, $uid]);
            }
            $made++;
        }
        $conn->commit();
        if (!$panels) {
            return ['ok' => false, 'message' => "No panels were found in the $fromSession session."];
        }
        return ['ok' => true, 'message' => "Copied $made panel(s) from $fromSession to $to" . ($skipped ? " ($skipped already existed and were skipped)" : '') . '. Set their dates and assign this session\'s students.'];
    } catch (Exception $e) {
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }
        return ['ok' => false, 'message' => 'Copy failed: ' . safe_error($e)];
    }
}

/* ------------------------------------------------------------------ */
/*  Examiner clashes                                                   */
/* ------------------------------------------------------------------ */
/*
 * An examiner cannot sit on two panels that start at the same date and time. Panels of every
 * department are checked, since one examiner can serve more than one department.
 */

/**
 * Other panels at this date and time that share any of these members.
 * Returns [['member', 'panel', 'panel_type', 'department'], ...]; empty when date or time is not set.
 */
function sl_panel_clashes(PDO $conn, $date, $time, array $memberIds, $excludePanelId = null)
{
    $memberIds = array_values(array_unique(array_filter(array_map('intval', $memberIds))));
    if (!$date || !$time || !$memberIds) {
        return [];
    }
    $in = implode(',', array_fill(0, count($memberIds), '?'));
    $sql = "SELECT u.name AS member, dp.panel_name AS panel, dp.panel_type, d.department_name AS department
            FROM panel_members pm
            JOIN defense_panels dp ON dp.id = pm.panel_id
            JOIN users u ON u.id = pm.supervisor_id
            LEFT JOIN departments d ON d.id = dp.department_id
            WHERE dp.panel_date = ? AND dp.panel_time = ? AND pm.supervisor_id IN ($in)";
    $params = array_merge([$date, $time], $memberIds);
    if ($excludePanelId) {
        $sql .= " AND dp.id <> ?";
        $params[] = (int)$excludePanelId;
    }
    $stmt = $conn->prepare($sql . " ORDER BY u.name, dp.panel_name");
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** One sentence per clash, for the coordinator. */
function sl_panel_clash_message(array $clashes, $date, $time)
{
    $when = date('j M Y', strtotime($date)) . ' at ' . date('g:i a', strtotime($time));
    $lines = [];
    foreach ($clashes as $c) {
        $lines[] = $c['member'] . ' is already on ' . $c['panel'] . ' (' . ucfirst($c['panel_type'])
            . ($c['department'] ? ', ' . $c['department'] : '') . ')';
    }
    return 'Examiner clash on ' . $when . ': ' . implode('; ', array_unique($lines))
        . '. Choose another date or time, or change the panel members. Nothing was saved.';
}

/**
 * Clashes that already exist for a department's panels (for a warning on Manage Panels).
 * Returns [['member', 'panel_a', 'panel_b', 'panel_date', 'panel_time'], ...].
 */
function sl_department_panel_clashes(PDO $conn, $deptId)
{
    $scope = sl_panels_per_session($conn) ? " AND a.session = " . $conn->quote(sl_current_session()) : '';
    $stmt = $conn->prepare("SELECT DISTINCT u.name AS member, a.panel_name AS panel_a, b.panel_name AS panel_b, a.panel_date, a.panel_time
            FROM defense_panels a
            JOIN panel_members ma ON ma.panel_id = a.id
            JOIN panel_members mb ON mb.supervisor_id = ma.supervisor_id AND mb.panel_id <> a.id
            JOIN defense_panels b ON b.id = mb.panel_id AND b.panel_date = a.panel_date AND b.panel_time = a.panel_time
            JOIN users u ON u.id = ma.supervisor_id
            WHERE a.department_id = ? AND a.panel_date IS NOT NULL AND a.panel_time IS NOT NULL
              AND (b.department_id <> a.department_id OR a.id < b.id)" . $scope . "
            ORDER BY a.panel_date, a.panel_time, u.name");
    $stmt->execute([$deptId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
