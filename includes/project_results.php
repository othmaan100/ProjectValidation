<?php
/**
 * Final project results: one calculation for the coordinators' Final Result Template and
 * for students, and the "published to students" switch.
 *
 *   pr_grade($total)                                   letter grade, remark and colours
 *   pr_results($conn, $deptId, $session, $studentId)   processed result rows
 *   pr_publication($conn, $deptId, $session)           null, or who published and when
 *   pr_publish() / pr_unpublish()
 *
 * Total (/100) = Proposal (/10) + Internal (/20) + Supervisor (/40) + External (raw /100 scaled to /30).
 * Defense scores count only from panels of the student's own session; only the assigned
 * supervisor's assessment counts. Publishing is per department and session and is kept in
 * system_settings, so it needs no database upgrade.
 */

require_once __DIR__ . '/session_lifecycle.php';

function pr_grade($total)
{
    if ($total >= 70) return ['grade' => 'A', 'remark' => 'Excellent (Distinction)', 'short' => 'Excellent', 'color' => '#059669', 'bg' => '#ecfdf5'];
    if ($total >= 60) return ['grade' => 'B', 'remark' => 'Very Good', 'short' => 'Very Good', 'color' => '#2563eb', 'bg' => '#eff6ff'];
    if ($total >= 50) return ['grade' => 'C', 'remark' => 'Good', 'short' => 'Good', 'color' => '#d97706', 'bg' => '#fffbeb'];
    if ($total >= 45) return ['grade' => 'D', 'remark' => 'Fair (Pass)', 'short' => 'Fair', 'color' => '#b45309', 'bg' => '#fef3c7'];
    if ($total >= 40) return ['grade' => 'E', 'remark' => 'Pass', 'short' => 'Pass', 'color' => '#ea580c', 'bg' => '#fff7ed'];
    return ['grade' => 'F', 'remark' => 'Fail', 'short' => 'Fail', 'color' => '#dc2626', 'bg' => '#fef2f2'];
}

/** Result rows of a department's students in a session (or of one student when $studentId is given). */
function pr_results(PDO $conn, $deptId, $session, $studentId = null)
{
    $cond = sl_panel_result_cond($conn);
    $avg = function ($type) use ($cond) {
        return "(SELECT AVG(ds.score) FROM defense_scores ds JOIN defense_panels dp ON ds.panel_id = dp.id{$cond}
                 WHERE ds.student_id = s.id AND dp.panel_type = '$type')";
    };
    $sql = "SELECT s.id AS student_id, s.name AS student_name, s.reg_no,
                   pt.topic AS project_title, sv.supervisor_id, sup.name AS supervisor_name,
                   {$avg('proposal')} AS proposal_avg,
                   {$avg('internal')} AS internal_avg,
                   {$avg('external')} AS external_avg,
                   (SELECT ROUND(AVG(sa.score), 2)
                      FROM supervisor_assessments sa
                      JOIN supervision sva ON sva.student_id = sa.student_id AND sva.supervisor_id = sa.supervisor_id AND sva.status = 'active'
                     WHERE sa.student_id = s.id AND sa.academic_session = ?) AS supervisor_score
            FROM students s
            LEFT JOIN project_topics pt ON s.id = pt.student_id AND pt.status = 'approved'
            LEFT JOIN supervision sv ON s.id = sv.student_id AND sv.status = 'active'
            LEFT JOIN supervisors sup ON sv.supervisor_id = sup.id
            WHERE s.department = ? AND s.session = ?" . ($studentId !== null ? " AND s.id = ?" : "") . "
            ORDER BY s.reg_no ASC, s.name ASC";
    $params = [$session, $deptId, $session];
    if ($studentId !== null) {
        $params[] = (int)$studentId;
    }
    $stmt = $conn->prepare($sql);
    $stmt->execute($params);

    $rows = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $prop = $row['proposal_avg'] !== null ? floatval($row['proposal_avg']) : null;
        $int = $row['internal_avg'] !== null ? floatval($row['internal_avg']) : null;
        $ext = $row['external_avg'] !== null ? floatval($row['external_avg']) : null;
        $sup = $row['supervisor_score'] !== null ? floatval($row['supervisor_score']) : null;

        $missing = [];
        if ($prop === null) $missing[] = 'Proposal';
        if ($int === null) $missing[] = 'Internal';
        if ($sup === null) $missing[] = 'Supervisor';
        if ($ext === null) $missing[] = 'External';

        // External defense: raw /100 converted to its 30-point share. Proposal (/10),
        // Internal (/20) and Supervisor (/40) are entered on their own scales and summed.
        $extScore = $ext !== null ? ($ext / 100.0) * 30.0 : 0.0;
        $examScore = ($prop ?? 0.0) + ($int ?? 0.0) + ($sup ?? 0.0);
        $total = $examScore + $extScore;
        $g = pr_grade($total);

        $rows[] = [
            'student_id' => $row['student_id'],
            'student_name' => $row['student_name'],
            'reg_no' => $row['reg_no'],
            'project_title' => $row['project_title'] ?: 'Not assigned / Approved yet',
            'supervisor_name' => $row['supervisor_name'] ?: 'Not Assigned',
            'project_title_raw' => $row['project_title'],     // null when no topic is approved
            'supervisor_id' => $row['supervisor_id'],
            'supervisor_name_raw' => $row['supervisor_name'],
            'proposal_raw' => $prop,
            'internal_raw' => $int,
            'external_raw' => $ext,
            'external_score' => $extScore,
            'supervisor_raw' => $sup,
            'exam_score' => $examScore,
            'final_total' => $total,
            'grade' => $g['grade'],
            'remark' => $g['remark'],
            'remark_short' => $g['short'],
            'grade_color' => $g['color'],
            'grade_bg' => $g['bg'],
            'is_complete' => !$missing,
            'missing_components' => $missing,
        ];
    }
    return $rows;
}

function pr_publication_key($deptId, $session)
{
    return 'results_pub_' . (int)$deptId . '_' . $session;   // e.g. results_pub_3_2025/2026
}

/** null when not published, else ['at' => datetime, 'by' => user id, 'name' => ..., 'role' => ...]. */
function pr_publication(PDO $conn, $deptId, $session)
{
    $stmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
    $stmt->execute([pr_publication_key($deptId, $session)]);
    $v = $stmt->fetchColumn();
    if ($v === false || $v === '' || $v === null) {
        return null;
    }
    $data = json_decode($v, true);
    return is_array($data) ? $data : null;
}

/** Publish the department's results for the session and tell its students. Returns how many were notified. */
function pr_publish(PDO $conn, $deptId, $session, array $actor)
{
    $data = json_encode(['at' => date('Y-m-d H:i:s'), 'by' => (int)$actor['id'], 'name' => (string)$actor['name'], 'role' => (string)$actor['role']]);
    $conn->beginTransaction();
    try {
        $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)
                        ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
             ->execute([pr_publication_key($deptId, $session), $data]);
        $stmt = $conn->prepare("SELECT reg_no FROM students WHERE department = ? AND session = ?");
        $stmt->execute([$deptId, $session]);
        $regs = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $note = $conn->prepare("INSERT INTO feedback (student_reg_no, message) VALUES (?, ?)");
        foreach ($regs as $reg) {
            $note->execute([$reg, 'Your final project result for the ' . $session . ' session has been published. See it on your dashboard.']);
        }
        $conn->commit();
    } catch (Exception $e) {
        $conn->rollBack();
        throw $e;
    }
    return count($regs);
}

function pr_unpublish(PDO $conn, $deptId, $session)
{
    $conn->prepare("DELETE FROM system_settings WHERE setting_key = ?")->execute([pr_publication_key($deptId, $session)]);
}

/** The student's result card (total and grade only), or '' when results aren't published. */
function pr_student_card(PDO $conn, array $student)
{
    $pub = pr_publication($conn, $student['department'], $student['session']);
    if (!$pub) {
        return '';
    }
    $h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
    $rows = pr_results($conn, $student['department'], $student['session'], $student['id']);
    $r = $rows[0] ?? null;
    $out = '<div class="content-card pr-card"><h2><i class="fas fa-award"></i> My Final Result <span class="pr-session">' . $h($student['session']) . ' session</span></h2>';
    if ($r && $r['is_complete']) {
        $out .= '<div class="pr-result">'
              . '<div class="pr-total"><b>' . number_format($r['final_total'], 2) . '</b><span>out of 100</span></div>'
              . '<div class="pr-grade" style="color:' . $h($r['grade_color']) . ';background:' . $h($r['grade_bg']) . '">' . $h($r['grade']) . '</div>'
              . '<div class="pr-remark">' . $h($r['remark']) . '</div>'
              . '</div>';
    } else {
        $names = ['Proposal' => 'proposal defense score', 'Internal' => 'internal defense score',
                  'Supervisor' => "supervisor's assessment", 'External' => 'external defense score'];
        $missing = $r ? array_map(function ($m) use ($names) { return $names[$m] ?? $m; }, $r['missing_components']) : [];
        $out .= '<p class="pr-pending"><i class="fas fa-hourglass-half"></i> Your result is not complete yet'
              . ($missing ? ': your ' . $h(count($missing) > 1 ? implode(', ', array_slice($missing, 0, -1)) . ' and ' . end($missing) : $missing[0]) . ' ' . (count($missing) === 1 ? 'has' : 'have') . ' not been entered' : '')
              . '. It will appear here once every score is in. Contact your project coordinator if you think this is wrong.</p>';
    }
    return $out . '</div>';
}

function pr_student_styles()
{
    return <<<'CSS'
<style>
    .pr-card { margin-bottom: 30px; border-top: 4px solid var(--fud-gold); }
    .pr-card h2 { flex-wrap: wrap; }
    .pr-session { font-size: 13px; font-weight: 600; color: #636e72; }
    .pr-result { display: flex; align-items: center; gap: 22px; flex-wrap: wrap; }
    .pr-total b { display: block; font-size: 40px; line-height: 1; color: var(--fud-green-darker, #07361d); }
    .pr-total span { font-size: 13px; color: #636e72; font-weight: 600; }
    .pr-grade { width: 64px; height: 64px; border-radius: 16px; display: flex; align-items: center; justify-content: center; font-size: 32px; font-weight: 800; }
    .pr-remark { font-size: 18px; font-weight: 700; color: #2d3436; }
    .pr-pending { margin: 0; font-size: 14px; color: #8a5a00; background: #fff8e1; border-radius: 10px; padding: 12px 14px; line-height: 1.5; }
    @media (max-width: 640px) {
        .pr-card { margin-bottom: 18px; }
        .pr-total b { font-size: 32px; }
        .pr-grade { width: 54px; height: 54px; font-size: 26px; }
        .pr-remark { flex-basis: 100%; font-size: 16px; }
    }
</style>
CSS;
}
