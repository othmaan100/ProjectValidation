<?php
/**
 * What students are told about decisions on their work.
 *
 * - sn_topic_decisions(): for each of a student's topics, the latest reject decision with its
 *   reason, from topic_decisions (written by includes/topic_workflow.php).
 * - sn_recent_notices(): the latest messages the system has written to the student in the
 *   feedback table (topic approved or rejected, carried over to a new session, ...).
 */

/** [topic_id => ['action', 'note', 'role', 'at']] for the latest reject / auto_reject of each topic. */
function sn_topic_decisions(PDO $conn, $studentId)
{
    try {
        if (!$conn->query("SHOW TABLES LIKE 'topic_decisions'")->fetchColumn()) {
            return [];
        }
        $stmt = $conn->prepare("SELECT topic_id, action, note, actor_role, created_at FROM topic_decisions
                                WHERE student_id = ? AND action IN ('reject', 'auto_reject') ORDER BY id ASC");
        $stmt->execute([(int)$studentId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int)$r['topic_id']] = [ // later rows replace earlier ones: the latest decision wins
                'action' => $r['action'],
                'note' => trim((string)$r['note']),
                'role' => $r['actor_role'],
                'at' => $r['created_at'],
            ];
        }
        return $out;
    } catch (PDOException $e) {
        error_log('Could not read topic decisions: ' . $e->getMessage());
        return [];
    }
}

/** Who decided, in words a student reads: "your supervisor", "the Project Coordinator", ... */
function sn_role_words($role)
{
    return ['sup' => 'your supervisor', 'dpc' => 'the Project Coordinator', 'hod' => 'the Head of Department'][$role] ?? 'the department';
}

/** HTML explaining why a rejected topic was rejected (escaped, ready to print). */
function sn_rejection_html(array $topic, array $decisions)
{
    $e = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
    $d = $decisions[(int)$topic['id']] ?? null;
    if ($d && $d['action'] === 'auto_reject') {
        return '<div class="sn-reason sn-auto"><i class="fas fa-circle-info"></i> Closed automatically because another of your topics was approved.</div>';
    }
    if ($d) {
        $who = 'Rejected by ' . sn_role_words($d['role']) . ($d['at'] ? ' on ' . date('j M Y', strtotime($d['at'])) : '');
        if ($d['note'] !== '') {
            return '<div class="sn-reason"><div class="sn-who">' . $e($who) . '</div><div class="sn-text"><strong>Reason:</strong> ' . nl2br($e($d['note'])) . '</div></div>';
        }
        return '<div class="sn-reason"><div class="sn-who">' . $e($who) . '</div><div class="sn-text">No reason was written. You can ask through <a href="../app_messages.php">Messages</a>.</div></div>';
    }
    return '<div class="sn-reason sn-auto">No reason was recorded for this decision. You can ask your supervisor through <a href="../app_messages.php">Messages</a>.</div>';
}

/** The student's latest notices, newest first: [['message', 'at'], ...]. */
function sn_recent_notices(PDO $conn, $regNo, $limit = 5)
{
    try {
        $stmt = $conn->prepare("SELECT message, created_at FROM feedback WHERE student_reg_no = ? ORDER BY id DESC LIMIT " . max(1, (int)$limit));
        $stmt->execute([(string)$regNo]);
        return array_map(function ($r) {
            return ['message' => $r['message'], 'at' => $r['created_at']];
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    } catch (PDOException $e) {
        error_log('Could not read student notices: ' . $e->getMessage());
        return [];
    }
}

/** Shared look for reasons and notices. */
function sn_styles()
{
    return '<style>
        .sn-reason { margin-top: 8px; padding: 9px 12px; border-radius: 10px; background: #fdf2f2; border-left: 3px solid var(--fud-danger, #c62828); font-size: 13.5px; line-height: 1.5; color: #4a2020; font-weight: 400; }
        .sn-reason.sn-auto { background: #f4f6f5; border-left-color: #9aa5a0; color: #4b5563; }
        .sn-reason .sn-who { font-size: 12.5px; color: #7f3b3b; margin-bottom: 2px; }
        .sn-reason a { color: var(--fud-green, #0f6b3a); font-weight: 600; }
        .sn-notices { list-style: none; margin: 0; padding: 0; }
        .sn-notices li { padding: 10px 0; border-bottom: 1px solid var(--border-color, #e5e7eb); font-size: 14px; line-height: 1.5; }
        .sn-notices li:last-child { border-bottom: none; }
        .sn-notices .sn-date { display: block; font-size: 12px; color: var(--text-muted, #6b7280); margin-top: 2px; }
        .sn-new { display: inline-block; font-size: 11px; font-weight: 700; padding: 1px 7px; border-radius: 999px; background: var(--fud-gold-soft, #fbf3dc); color: var(--fud-gold-dark, #8a6a12); margin-right: 6px; vertical-align: 1px; }
    </style>';
}
