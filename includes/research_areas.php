<?php
/**
 * Area-of-interest supervisor allocation.
 *
 * Each department keeps a list of research areas. Supervisors tick the areas they supervise and
 * students pick the area of their project. When the department's DPC or HOD turns matching on,
 * Auto Allocate gives a student a supervisor who shares their area, falling back to the
 * least-loaded supervisor. It is off by default and is a per-department choice.
 *
 * Tables (added by Super Admin > Database Upgrade): research_areas, supervisor_research_areas,
 * students.research_area_id. Until they exist every function here reports "not available"
 * and allocation works by load only.
 */

const RA_MAX_SUPERVISOR_AREAS = 5;

/** True once the Database Upgrade has added the area tables and column. */
function ra_ready(PDO $conn)
{
    static $ready = null;
    if ($ready === null) {
        try {
            $conn->query("SELECT id, department_id, name FROM research_areas LIMIT 0");
            $conn->query("SELECT supervisor_id, area_id FROM supervisor_research_areas LIMIT 0");
            $conn->query("SELECT research_area_id FROM students LIMIT 0");
            $ready = true;
        } catch (PDOException $e) {
            $ready = false;
        }
    }
    return $ready;
}

function ra_setting_key($deptId)
{
    return 'area_alloc_' . (int)$deptId;
}

/** Has this department's coordinator turned area matching on? */
function ra_enabled(PDO $conn, $deptId)
{
    if (!ra_ready($conn)) return false;
    $s = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
    $s->execute([ra_setting_key($deptId)]);
    return $s->fetchColumn() === '1';
}

function ra_set_enabled(PDO $conn, $deptId, $on)
{
    $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)
                    ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
         ->execute([ra_setting_key($deptId), $on ? '1' : '0']);
}

/** The department's areas as [id => name], alphabetical. */
function ra_areas(PDO $conn, $deptId)
{
    if (!ra_ready($conn)) return [];
    $s = $conn->prepare("SELECT id, name FROM research_areas WHERE department_id = ? ORDER BY name");
    $s->execute([(int)$deptId]);
    return $s->fetchAll(PDO::FETCH_KEY_PAIR);
}

/** Every supervisor of the department with their area ids: [supervisor_id => [area_id, ...]]. */
function ra_department_supervisor_areas(PDO $conn, $deptId)
{
    if (!ra_ready($conn)) return [];
    $s = $conn->prepare("SELECT sra.supervisor_id, sra.area_id
                         FROM supervisor_research_areas sra
                         JOIN research_areas ra ON ra.id = sra.area_id
                         WHERE ra.department_id = ?");
    $s->execute([(int)$deptId]);
    $out = [];
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(int)$r['supervisor_id']][] = (int)$r['area_id'];
    }
    return $out;
}

/** Area ids of one supervisor. */
function ra_supervisor_area_ids(PDO $conn, $supervisorId)
{
    if (!ra_ready($conn)) return [];
    $s = $conn->prepare("SELECT area_id FROM supervisor_research_areas WHERE supervisor_id = ?");
    $s->execute([(int)$supervisorId]);
    return array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Replace a supervisor's areas with the given ones. Only areas of the department are kept,
 * at most RA_MAX_SUPERVISOR_AREAS. Returns the number saved.
 */
function ra_set_supervisor_areas(PDO $conn, $supervisorId, $deptId, array $areaIds)
{
    $valid = ra_areas($conn, $deptId);
    $ids = [];
    foreach ($areaIds as $a) {
        $a = (int)$a;
        if (isset($valid[$a]) && !in_array($a, $ids, true)) $ids[] = $a;
    }
    $ids = array_slice($ids, 0, RA_MAX_SUPERVISOR_AREAS);

    $conn->prepare("DELETE sra FROM supervisor_research_areas sra
                    JOIN research_areas ra ON ra.id = sra.area_id
                    WHERE sra.supervisor_id = ? AND ra.department_id = ?")
         ->execute([(int)$supervisorId, (int)$deptId]);
    $ins = $conn->prepare("INSERT INTO supervisor_research_areas (supervisor_id, area_id) VALUES (?, ?)");
    foreach ($ids as $a) $ins->execute([(int)$supervisorId, $a]);
    return count($ids);
}

/** Set (or clear, with null) a student's area. Student and area must both belong to the department. */
function ra_set_student_area(PDO $conn, $studentId, $deptId, $areaId)
{
    $areaId = ($areaId === null || $areaId === '' || (int)$areaId === 0) ? null : (int)$areaId;
    if ($areaId !== null && !isset(ra_areas($conn, $deptId)[$areaId])) {
        throw new Exception('That research area does not belong to this department.');
    }
    $s = $conn->prepare("SELECT COUNT(*) FROM students WHERE id = ? AND department = ?");
    $s->execute([(int)$studentId, (int)$deptId]);
    if (!$s->fetchColumn()) {
        throw new Exception('Student not found in this department.');
    }
    $conn->prepare("UPDATE students SET research_area_id = ? WHERE id = ? AND department = ?")
         ->execute([$areaId, (int)$studentId, (int)$deptId]);
}

/** A student's area id, or null. */
function ra_student_area_id(PDO $conn, $studentId)
{
    if (!ra_ready($conn)) return null;
    $s = $conn->prepare("SELECT research_area_id FROM students WHERE id = ?");
    $s->execute([(int)$studentId]);
    $v = $s->fetchColumn();
    return $v ? (int)$v : null;
}

/**
 * Pick a supervisor for one student from $supervisors (rows with id, current_load,
 * max_students), returning [index into $supervisors, matched?] or [null, false] when nobody
 * has a free slot. With an area, supervisors who share it come first; within a group the
 * one with the most free room wins (fewest students, then most remaining slots), ties random.
 */
function ra_pick_supervisor(array $supervisors, $areaId, array $supAreas)
{
    $best = null;
    $bestKey = null;
    foreach ($supervisors as $i => $sup) {
        $free = (int)$sup['max_students'] - (int)$sup['current_load'];
        if ($free <= 0) continue;
        $match = $areaId && in_array((int)$areaId, $supAreas[(int)$sup['id']] ?? [], true);
        // Smaller key wins: matching first, then lowest load, then most free slots, then random.
        $key = [$match ? 0 : 1, (int)$sup['current_load'], -$free, mt_rand()];
        if ($bestKey === null || $key < $bestKey) {
            $best = $i;
            $bestKey = $key;
        }
    }
    return $best === null ? [null, false] : [$best, $bestKey[0] === 0];
}
