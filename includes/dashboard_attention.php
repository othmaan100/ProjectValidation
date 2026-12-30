<?php
/**
 * "Needs your attention" panel for the dashboards.
 *
 * Each item is a count of work waiting for this user in the active session, with a
 * link to the page where it is done. Items at zero are shown together as "all clear",
 * so the panel always tells the user where they stand.
 */

/** Work waiting for a department coordinator (DPC or HOD). $prefix is 'dpc' or 'hod'. */
function pv_dept_attention_items(PDO $conn, $dept_id, $session, $prefix)
{
    $count = function ($sql) use ($conn, $dept_id, $session) {
        $stmt = $conn->prepare($sql);
        $stmt->execute([$dept_id, $session]);
        return (int)$stmt->fetchColumn();
    };

    $pending_topics = $count("SELECT COUNT(DISTINCT s.id) FROM project_topics pt JOIN students s ON s.id = pt.student_id
        WHERE s.department = ? AND s.session = ? AND pt.status = 'pending'");
    $no_supervisor = $count("SELECT COUNT(*) FROM students s
        WHERE s.department = ? AND s.session = ? AND s.id NOT IN (SELECT student_id FROM supervision)");
    $submissions = $count("SELECT
            COALESCE(SUM(pt.pdf_path IS NOT NULL AND pt.pdf_path <> '' AND pt.report_status = 'pending'), 0)
          + COALESCE(SUM(pt.source_code_path IS NOT NULL AND pt.source_code_path <> '' AND pt.source_code_status = 'pending'), 0)
        FROM project_topics pt JOIN students s ON s.id = pt.student_id
        WHERE s.department = ? AND s.session = ? AND pt.status = 'approved'");
    $stmt = $conn->prepare("SELECT COUNT(DISTINCT s.id) FROM students s JOIN project_topics pt ON pt.student_id = s.id AND pt.status = 'approved'
        WHERE s.department = ? AND s.session = ?
        AND s.id NOT IN (SELECT student_id FROM student_panel_assignments WHERE academic_session = ? AND panel_type = 'proposal')");
    $stmt->execute([$dept_id, $session, $session]);
    $no_panel = (int)$stmt->fetchColumn();
    $no_topic = $count("SELECT COUNT(*) FROM students s
        WHERE s.department = ? AND s.session = ? AND NOT EXISTS (SELECT 1 FROM project_topics pt WHERE pt.student_id = s.id)");

    return [
        ['count' => $pending_topics, 'icon' => 'fa-clipboard-check', 'href' => "{$prefix}_topic_validation.php",
         'label' => 'students with topics waiting for a decision', 'one' => 'student with topics waiting for a decision', 'action' => 'Review topics'],
        ['count' => $no_supervisor, 'icon' => 'fa-user-tie', 'href' => "{$prefix}_assign_supervisors.php",
         'label' => 'students without a supervisor', 'one' => 'student without a supervisor', 'action' => 'Assign supervisors'],
        ['count' => $submissions, 'icon' => 'fa-file-circle-check', 'href' => "{$prefix}_manage_submissions.php",
         'label' => 'reports and source-code links waiting for review', 'one' => 'report or source-code link waiting for review', 'action' => 'Review submissions'],
        ['count' => $no_panel, 'icon' => 'fa-users-rectangle', 'href' => "{$prefix}_assign_panels.php",
         'label' => 'approved students not yet on a proposal panel', 'one' => 'approved student not yet on a proposal panel', 'action' => 'Assign panels'],
        ['count' => $no_topic, 'icon' => 'fa-hourglass-half', 'href' => "{$prefix}_manage_students.php",
         'label' => 'students who have not submitted a topic yet', 'one' => 'student who has not submitted a topic yet', 'action' => 'View students', 'tone' => 'info'],
    ];
}

/** Work waiting for a supervisor. */
function pv_sup_attention_items(PDO $conn, $supervisor_id, $session, $panel_scope = '')
{
    $count = function ($sql, array $params) use ($conn) {
        $stmt = $conn->prepare($sql);
        $stmt->execute($params);
        return (int)$stmt->fetchColumn();
    };
    $mine = "FROM supervision sp JOIN students s ON s.id = sp.student_id
        WHERE sp.supervisor_id = ? AND sp.status = 'active' AND s.session = ?";

    $pending_topics = $count("SELECT COUNT(DISTINCT s.id) $mine
        AND EXISTS (SELECT 1 FROM project_topics pt WHERE pt.student_id = s.id AND pt.status = 'pending')", [$supervisor_id, $session]);
    $submissions = $count("SELECT
            COALESCE(SUM(pt.pdf_path IS NOT NULL AND pt.pdf_path <> '' AND pt.report_status = 'pending'), 0)
          + COALESCE(SUM(pt.source_code_path IS NOT NULL AND pt.source_code_path <> '' AND pt.source_code_status = 'pending'), 0)
        FROM supervision sp JOIN students s ON s.id = sp.student_id
        JOIN project_topics pt ON pt.student_id = s.id AND pt.status = 'approved'
        WHERE sp.supervisor_id = ? AND sp.status = 'active' AND s.session = ?", [$supervisor_id, $session]);
    $panel_scores = $count("SELECT COUNT(*)
        FROM student_panel_assignments spa
        JOIN panel_members pm ON spa.panel_id = pm.panel_id
        JOIN defense_panels dp ON dp.id = spa.panel_id
        LEFT JOIN defense_scores ds ON spa.student_id = ds.student_id AND pm.supervisor_id = ds.supervisor_id AND spa.panel_id = ds.panel_id
        WHERE pm.supervisor_id = ? AND ds.score IS NULL AND spa.academic_session = ?" . $panel_scope, [$supervisor_id, $session]);
    $assessments = $count("SELECT COUNT(DISTINCT s.id) $mine
        AND EXISTS (SELECT 1 FROM project_topics pt WHERE pt.student_id = s.id AND pt.status = 'approved')
        AND NOT EXISTS (SELECT 1 FROM supervisor_assessments sa
                        WHERE sa.student_id = s.id AND sa.supervisor_id = sp.supervisor_id AND sa.academic_session = s.session)",
        [$supervisor_id, $session]);

    return [
        ['count' => $pending_topics, 'icon' => 'fa-clipboard-check', 'href' => 'sup_topic_validation.php',
         'label' => 'of your students have topics waiting for a decision', 'one' => 'of your students has topics waiting for a decision', 'action' => 'Review topics'],
        ['count' => $submissions, 'icon' => 'fa-file-circle-check', 'href' => 'sup_manage_submissions.php',
         'label' => 'reports and source-code links waiting for your review', 'one' => 'report or source-code link waiting for your review', 'action' => 'Review submissions'],
        ['count' => $panel_scores, 'icon' => 'fa-pen-to-square', 'href' => 'sup_manage_panels.php',
         'label' => 'defense panel scores still to enter', 'one' => 'defense panel score still to enter', 'action' => 'Enter panel scores'],
        ['count' => $assessments, 'icon' => 'fa-star-half-stroke', 'href' => 'sup_assess_my_students.php',
         'label' => 'approved students without your supervisor assessment', 'one' => 'approved student without your supervisor assessment', 'action' => 'Assess students', 'tone' => 'info'],
    ];
}

/** Prints the panel. */
function pv_render_attention(array $items)
{
    $open = array_values(array_filter($items, function ($i) { return $i['count'] > 0; }));
    $clear = array_values(array_filter($items, function ($i) { return $i['count'] <= 0; }));
    $h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
    ?>
    <section class="attention-panel" aria-labelledby="attentionTitle">
        <div class="attention-head">
            <h2 id="attentionTitle"><i class="fas fa-bell"></i> Needs your attention</h2>
            <?php if (!$open): ?>
                <span class="attention-allclear"><i class="fas fa-circle-check"></i> All clear for this session</span>
            <?php endif; ?>
        </div>
        <?php if ($open): ?>
            <ul class="attention-list">
                <?php foreach ($open as $i): ?>
                    <li class="attention-item <?= ($i['tone'] ?? '') === 'info' ? 'is-info' : '' ?>">
                        <span class="attention-icon"><i class="fas <?= $h($i['icon']) ?>"></i></span>
                        <span class="attention-text"><strong><?= (int)$i['count'] ?></strong> <?= $h($i['count'] === 1 && isset($i['one']) ? $i['one'] : $i['label']) ?></span>
                        <a class="attention-action" href="<?= $h($i['href']) ?>"><?= $h($i['action']) ?> <i class="fas fa-arrow-right"></i></a>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <?php if ($open && $clear): ?>
            <p class="attention-done"><i class="fas fa-check"></i> Nothing waiting:
                <?= $h(implode(' · ', array_map(function ($i) { return $i['action']; }, $clear))) ?></p>
        <?php endif; ?>
    </section>
    <?php
}
