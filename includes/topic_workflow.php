<?php
/**
 * Topic approval workflow, shared by the supervisor, DPC and HOD pages.
 *
 * Who may decide on a topic:
 *   - the student's active supervisor;
 *   - the DPC or HOD of the student's department (e.g. when the supervisor has not acted
 *     and a panel has approved the topic). DPC/HOD decisions take precedence: a supervisor
 *     cannot edit or reject a topic the DPC/HOD approved.
 * Rules enforced here for every role:
 *   - a student can have only one approved topic; approving it rejects their other pending ones;
 *   - only pending topics can be approved or rejected;
 *   - editing a topic keeps its status: an approved topic stays approved after rewording;
 *   - every decision is recorded in topic_decisions (after the database upgrade has been run);
 *   - only students of the active academic session can be acted on (see session_lifecycle.php).
 * The student is always taken from the topic itself, never from the submitted form.
 */

require_once __DIR__ . '/topic_validation.php';
require_once __DIR__ . '/session_lifecycle.php';

function tw_actor(PDO $conn)
{
    static $actor = null;
    if ($actor !== null) {
        return $actor;
    }
    $stmt = $conn->prepare("SELECT id, name, department FROM users WHERE id = ?");
    $stmt->execute([$_SESSION['user_id'] ?? 0]);
    $u = $stmt->fetch(PDO::FETCH_ASSOC) ?: ['id' => 0, 'name' => '', 'department' => null];
    return $actor = [
        'id' => (int)$u['id'],
        'role' => $_SESSION['role'] ?? '',
        'name' => (string)$u['name'],
        'department' => $u['department'],
    ];
}

function tw_role_label($role)
{
    return ['sup' => 'Supervisor', 'dpc' => 'Project Coordinator', 'hod' => 'HOD', 'stu' => 'Student'][$role] ?? strtoupper((string)$role);
}

function tw_load_topic(PDO $conn, int $topicId, $forUpdate = false)
{
    $cols = tv_schema_ready($conn) ? ', pt.approved_by, pt.approved_role, pt.approved_at' : ', NULL AS approved_by, NULL AS approved_role, NULL AS approved_at';
    $stmt = $conn->prepare("SELECT pt.id, pt.topic, pt.status, pt.student_id $cols, s.reg_no, s.department AS department_id, s.session AS student_session
                            FROM project_topics pt JOIN students s ON s.id = pt.student_id WHERE pt.id = ?" . ($forUpdate ? ' FOR UPDATE' : ''));
    $stmt->execute([$topicId]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Whether the actor may act on this student at all. Returns '' when allowed, else the reason. */
function tw_scope_problem(PDO $conn, array $actor, array $topic)
{
    if ((string)$topic['student_session'] !== sl_current_session()) {
        return 'This student belongs to the closed ' . $topic['student_session'] . ' session. Carry the student over to the current session first.';
    }
    if ($actor['role'] === 'sup') {
        $stmt = $conn->prepare("SELECT 1 FROM supervision WHERE supervisor_id = ? AND student_id = ? AND status = 'active' LIMIT 1");
        $stmt->execute([$actor['id'], $topic['student_id']]);
        return $stmt->fetchColumn() ? '' : 'This student is not assigned to you.';
    }
    if (in_array($actor['role'], ['dpc', 'hod'], true)) {
        return ((string)$actor['department'] !== '' && (string)$actor['department'] === (string)$topic['department_id'])
            ? '' : 'This student is not in your department.';
    }
    return 'You are not allowed to decide on project topics.';
}

function tw_outranked(array $actor, array $topic)
{
    return $actor['role'] === 'sup' && $topic['status'] === 'approved' && in_array($topic['approved_role'], ['dpc', 'hod'], true);
}

/** Whether the actor can run a validation check on the topic. */
function tw_can_view(PDO $conn, int $topicId)
{
    $topic = tw_load_topic($conn, $topicId);
    return $topic && tw_scope_problem($conn, tw_actor($conn), $topic) === '';
}

function tw_log(PDO $conn, array $topic, $action, array $actor, $note = null, $oldText = null, $newText = null, $validationId = null)
{
    if (!tv_schema_ready($conn)) {
        return;
    }
    $conn->prepare("INSERT INTO topic_decisions (topic_id, student_id, action, actor_id, actor_role, actor_name, note, old_text, new_text, validation_id)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
         ->execute([$topic['id'], $topic['student_id'], $action, $actor['id'], $actor['role'], $actor['name'],
                    $note !== null && $note !== '' ? mb_substr($note, 0, 1000) : null, $oldText, $newText, $validationId]);
}

function tw_feedback(PDO $conn, $regNo, $message)
{
    $conn->prepare("INSERT INTO feedback (student_reg_no, message) VALUES (?, ?)")->execute([$regNo, $message]);
}

function tw_latest_validation_id(PDO $conn, array $topic)
{
    if (!tv_schema_ready($conn)) {
        return null;
    }
    $stmt = $conn->prepare("SELECT id FROM topic_validations WHERE topic_id = ? AND text_hash = ? ORDER BY id DESC LIMIT 1");
    $stmt->execute([$topic['id'], tv_text_hash($topic['topic'])]);
    $id = $stmt->fetchColumn();
    return $id ? (int)$id : null;
}

/**
 * Approve a pending topic. Returns ['ok' => bool, 'message' => string].
 * $note is optional, e.g. "Approved at proposal panel, 12 Jan".
 */
function tw_approve(PDO $conn, int $topicId, $note = '')
{
    $actor = tw_actor($conn);
    $note = trim((string)$note);
    try {
        $conn->beginTransaction();
        $topic = tw_load_topic($conn, $topicId, true);
        if (!$topic) {
            throw new RuntimeException('Topic not found.');
        }
        if (($p = tw_scope_problem($conn, $actor, $topic)) !== '') {
            throw new RuntimeException($p);
        }
        // Lock the student's topics so two approvers can't approve two topics at once
        $stmt = $conn->prepare("SELECT id, status FROM project_topics WHERE student_id = ? FOR UPDATE");
        $stmt->execute([$topic['student_id']]);
        $siblings = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($siblings as $sib) {
            if ($sib['status'] === 'approved' && (int)$sib['id'] !== $topicId) {
                throw new RuntimeException('This student already has an approved topic.');
            }
        }
        if ($topic['status'] !== 'pending') {
            throw new RuntimeException($topic['status'] === 'approved' ? 'This topic is already approved.' : 'Only pending topics can be approved.');
        }

        if (tv_schema_ready($conn)) {
            $conn->prepare("UPDATE project_topics SET status = 'approved', approved_by = ?, approved_role = ?, approved_at = NOW() WHERE id = ?")
                 ->execute([$actor['id'], $actor['role'], $topicId]);
        } else {
            $conn->prepare("UPDATE project_topics SET status = 'approved' WHERE id = ?")->execute([$topicId]);
        }
        tw_log($conn, $topic, 'approve', $actor, $note, null, null, tw_latest_validation_id($conn, $topic));

        $others = 0;
        foreach ($siblings as $sib) {
            if ((int)$sib['id'] !== $topicId && $sib['status'] === 'pending') {
                $conn->prepare("UPDATE project_topics SET status = 'rejected' WHERE id = ?")->execute([$sib['id']]);
                tw_log($conn, ['id' => (int)$sib['id'], 'student_id' => $topic['student_id']], 'auto_reject', $actor, 'Another topic of the student was approved');
                $others++;
            }
        }

        $msg = 'Your topic "' . $topic['topic'] . '" was approved by the ' . tw_role_label($actor['role']) . '.';
        if ($note !== '') {
            $msg .= ' Note: ' . $note;
        }
        tw_feedback($conn, $topic['reg_no'], $msg);
        if ($others) {
            tw_feedback($conn, $topic['reg_no'], 'Since one of your topics was approved, your other pending submissions have been automatically rejected.');
        }
        $conn->commit();
    } catch (Exception $e) {
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }
        return ['ok' => false, 'message' => $e instanceof RuntimeException ? $e->getMessage() : 'Approval failed: ' . safe_error($e)];
    }
    mark_evaluation_due($conn, $topic['student_id']);
    mark_evaluation_due($conn, $actor['id']);
    return ['ok' => true, 'message' => 'Topic approved.'];
}

/** Reject one pending topic. */
function tw_reject(PDO $conn, int $topicId, $reason = '')
{
    $actor = tw_actor($conn);
    $reason = trim((string)$reason);
    try {
        $conn->beginTransaction();
        $topic = tw_load_topic($conn, $topicId, true);
        if (!$topic) {
            throw new RuntimeException('Topic not found.');
        }
        if (($p = tw_scope_problem($conn, $actor, $topic)) !== '') {
            throw new RuntimeException($p);
        }
        if ($topic['status'] !== 'pending') {
            throw new RuntimeException('Only pending topics can be rejected.');
        }
        $conn->prepare("UPDATE project_topics SET status = 'rejected' WHERE id = ?")->execute([$topicId]);
        tw_log($conn, $topic, 'reject', $actor, $reason, null, null, tw_latest_validation_id($conn, $topic));
        tw_feedback($conn, $topic['reg_no'], 'Your topic "' . $topic['topic'] . '" was rejected by the ' . tw_role_label($actor['role']) . '.' . ($reason !== '' ? ' Reason: ' . $reason : ''));
        $conn->commit();
    } catch (Exception $e) {
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }
        return ['ok' => false, 'message' => $e instanceof RuntimeException ? $e->getMessage() : 'Rejection failed: ' . safe_error($e)];
    }
    mark_evaluation_due($conn, $topic['student_id']);
    mark_evaluation_due($conn, $actor['id']);
    return ['ok' => true, 'message' => 'Topic rejected.'];
}

/** Reject every pending topic of a student (the supervisor's "Reject all"). */
function tw_reject_all_pending(PDO $conn, int $studentId, $reason = '')
{
    $stmt = $conn->prepare("SELECT id FROM project_topics WHERE student_id = ? AND status = 'pending'");
    $stmt->execute([$studentId]);
    $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
    if (!$ids) {
        return ['ok' => false, 'message' => 'This student has no pending topics.'];
    }
    $done = 0;
    $last = '';
    foreach ($ids as $id) {
        $r = tw_reject($conn, (int)$id, $reason);
        $r['ok'] ? $done++ : ($last = $r['message']);
    }
    return $done ? ['ok' => true, 'message' => "Rejected $done pending topic(s)."] : ['ok' => false, 'message' => $last];
}

/** Edit a topic's wording. Its status (pending or approved) and approver are kept. */
function tw_edit(PDO $conn, int $topicId, $newText)
{
    $actor = tw_actor($conn);
    $newText = trim(preg_replace('/\s+/', ' ', (string)$newText));
    if (mb_strlen($newText) < 10) {
        return ['ok' => false, 'message' => 'The topic must be at least 10 characters long.'];
    }
    if (mb_strlen($newText) > 500) {
        return ['ok' => false, 'message' => 'The topic must not exceed 500 characters.'];
    }
    try {
        $conn->beginTransaction();
        $topic = tw_load_topic($conn, $topicId, true);
        if (!$topic) {
            throw new RuntimeException('Topic not found.');
        }
        if (($p = tw_scope_problem($conn, $actor, $topic)) !== '') {
            throw new RuntimeException($p);
        }
        if (tw_outranked($actor, $topic)) {
            throw new RuntimeException('This topic was approved by the ' . tw_role_label($topic['approved_role']) . '. Only the Project Coordinator or HOD can change it.');
        }
        if ($topic['status'] === 'rejected') {
            throw new RuntimeException('Rejected topics cannot be edited here.');
        }
        if ($newText === $topic['topic']) {
            throw new RuntimeException('The topic was not changed.');
        }
        // The status is kept: an approved topic stays approved (with its original approver),
        // a pending one stays pending. The old and new wording are kept in topic_decisions.
        $wasApproved = $topic['status'] === 'approved';
        $conn->prepare("UPDATE project_topics SET topic = ? WHERE id = ?")->execute([$newText, $topicId]);
        tw_log($conn, $topic, 'edit', $actor, $wasApproved ? 'Approved topic reworded (still approved)' : null, $topic['topic'], $newText);
        tw_feedback($conn, $topic['reg_no'], 'Your ' . ($wasApproved ? 'approved ' : '') . 'topic was reworded by the ' . tw_role_label($actor['role']) . ' to: "' . $newText . '".');
        $conn->commit();
    } catch (Exception $e) {
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }
        return ['ok' => false, 'message' => $e instanceof RuntimeException ? $e->getMessage() : 'Update failed: ' . safe_error($e)];
    }
    return ['ok' => true, 'message' => $wasApproved ? 'Topic updated. It is still approved.' : 'Topic updated.'];
}

/** "Approved by NAME (Role) on DATE" for display, keyed by topic id. */
function tw_approval_info(PDO $conn, array $topicIds)
{
    if (!$topicIds || !tv_schema_ready($conn)) {
        return [];
    }
    $ids = array_map('intval', $topicIds);
    $in = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $conn->prepare("SELECT pt.id, pt.approved_role, pt.approved_at, u.name,
                                   (SELECT d.note FROM topic_decisions d WHERE d.topic_id = pt.id AND d.action = 'approve' ORDER BY d.id DESC LIMIT 1) AS note
                            FROM project_topics pt LEFT JOIN users u ON u.id = pt.approved_by
                            WHERE pt.id IN ($in) AND pt.status = 'approved' AND pt.approved_by IS NOT NULL");
    $stmt->execute($ids);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(int)$r['id']] = $r;
    }
    return $out;
}

function tw_render_approval($info)
{
    if (!$info) {
        return '';
    }
    $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    return '<div style="font-size:11px;color:#2e7d32;margin-top:4px;"><i class="fas fa-user-check"></i> Approved by '
        . $e($info['name'] ?: 'unknown') . ' (' . $e(tw_role_label($info['approved_role'])) . ')'
        . ($info['approved_at'] ? ' on ' . $e(date('M j, Y', strtotime($info['approved_at']))) : '')
        . ($info['note'] ? ' &mdash; ' . $e($info['note']) : '') . '</div>';
}
