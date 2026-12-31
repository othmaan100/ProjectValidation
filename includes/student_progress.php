<?php
/**
 * Student progress tracker: where a student stands in the project, step by step.
 *
 *   sp_student_progress($conn, $student)  -> the steps, worked out from the database
 *   sp_render($progress)                  -> the HTML card (escaped)
 *   sp_styles()                           -> its CSS
 *
 * $student needs id, session and department (a row of the students table).
 * Only the student's own session counts: a carried-over student starts the defenses
 * afresh, as the coordinators' result pages do. Scores are never shown, only whether
 * a defense has been held (a panel member has entered a score).
 */

require_once __DIR__ . '/session_lifecycle.php';

function sp_student_progress(PDO $conn, array $student)
{
    $sid = (int)$student['id'];
    $session = (string)$student['session'];
    $steps = [];

    // Topics
    $stmt = $conn->prepare("SELECT id, topic, status, pdf_path, report_status, report_feedback,
                                   source_code_path, source_code_status, source_code_feedback
                            FROM project_topics WHERE student_id = ? ORDER BY id DESC");
    $stmt->execute([$sid]);
    $topics = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $approved = null;
    $pending = 0;
    foreach ($topics as $t) {
        if ($t['status'] === 'approved' && !$approved) $approved = $t;
        if ($t['status'] === 'pending') $pending++;
    }

    $steps[] = [
        'title' => 'Submit your project topic',
        'done' => count($topics) > 0,
        'detail' => count($topics) > 0
            ? count($topics) . ' topic' . (count($topics) === 1 ? '' : 's') . ' submitted.'
            : 'Submit your proposed topics while the submission window is open.',
        'link' => count($topics) > 0 ? null : ['stu_submit_topic.php', 'Submit a topic'],
    ];

    $attention = false;
    if ($approved) {
        $detail = 'Approved: "' . $approved['topic'] . '"';
    } elseif ($pending) {
        $detail = $pending . ' topic' . ($pending === 1 ? ' is' : 's are') . ' waiting for review by your supervisor or project coordinator.';
    } elseif ($topics) {
        $detail = 'Your topics were not approved. See the reasons under My Proposal Status and submit a new topic.';
        $attention = true;
    } else {
        $detail = 'Your supervisor or project coordinator reviews your topics after you submit them.';
    }
    $steps[] = ['title' => 'Topic approved', 'done' => (bool)$approved, 'attention' => $attention, 'detail' => $detail,
                'link' => ['stu_view_status.php', 'View topic status']];

    // Supervisor
    $stmt = $conn->prepare("SELECT su.name FROM supervision sp JOIN supervisors su ON su.id = sp.supervisor_id
                            WHERE sp.student_id = ? AND sp.status = 'active' LIMIT 1");
    $stmt->execute([$sid]);
    $supName = $stmt->fetchColumn();
    $steps[] = [
        'title' => 'Supervisor assigned',
        'done' => $supName !== false,
        'detail' => $supName !== false ? 'Your supervisor is ' . $supName . '.'
            : ($approved ? 'Waiting for your project coordinator to assign your supervisor.' : 'A supervisor is assigned after your topic is approved.'),
    ];

    // Supervisor clearances for the defenses (this session only)
    $clear = [];
    $stmt = $conn->prepare("SELECT clearance_level, approval_date FROM chapter_approvals
                            WHERE student_id = ? AND status = 'approved' AND (academic_session = ? OR academic_session IS NULL OR academic_session = '')");
    $stmt->execute([$sid, $session]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $clear[$r['clearance_level']] = $r['approval_date'];
    }

    // Panels of this session, and whether a score has been entered (the defense was held)
    $panels = [];
    $stmt = $conn->prepare("SELECT spa.panel_type, dp.id, dp.panel_name, dp.panel_date, dp.panel_time, dp.venue,
                                   EXISTS (SELECT 1 FROM defense_scores ds WHERE ds.student_id = spa.student_id AND ds.panel_id = dp.id) AS held
                            FROM student_panel_assignments spa JOIN defense_panels dp ON dp.id = spa.panel_id
                            WHERE spa.student_id = ? AND spa.academic_session = ?
                            ORDER BY spa.id");
    $stmt->execute([$sid, $session]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $panels[$p['panel_type']] = $p;   // the latest assignment of each type
    }

    $defense = function ($type, $title) use ($clear, $panels) {
        $p = $panels[$type] ?? null;
        $held = $p && (int)$p['held'] === 1;
        $cleared = isset($clear[$type]);
        $items = [];
        if ($cleared || !$held) {   // some defenses were held without a recorded clearance: don't show "not granted" then
            $items[] = ['Supervisor clearance', $cleared
                ? 'Granted' . ($clear[$type] ? ' on ' . date('j M Y', strtotime($clear[$type])) : '') : 'Not yet granted', $cleared];
        }
        if ($p) {
            $when = [];
            if (!empty($p['panel_date'])) $when[] = date('D j M Y', strtotime($p['panel_date']));
            if (!empty($p['panel_time'])) $when[] = date('g:i a', strtotime($p['panel_time']));
            $where = trim((string)$p['venue']);
            $items[] = ['Panel', $p['panel_name'] . ($when ? ' · ' . implode(', ', $when) : '') . ($where !== '' ? ' · ' . $where : ''), true];
        } else {
            $items[] = ['Panel', 'Not assigned yet', false];
        }
        $items[] = ['Defense', $held ? 'Held' : 'Not yet held', $held];
        return [
            'title' => $title,
            'done' => $held,
            'detail' => $held ? 'Your ' . strtolower($title) . ' has been held.'
                : ($p ? 'You are on a panel. Prepare for your defense.'
                : ($cleared ? 'Your supervisor has cleared you. Waiting for the coordinator to assign your panel.'
                : 'Your supervisor clears you, then the coordinator assigns you a panel.')),
            'items' => $items,
            'link' => $p ? ['stu_view_panels.php', 'View my panels'] : null,
        ];
    };
    $steps[] = $defense('proposal', 'Proposal defense');
    $steps[] = $defense('internal', 'Internal defense');

    // Final report and source code link
    $rs = $approved ? ($approved['report_status'] ?: 'not_submitted') : 'not_submitted';
    if ($rs === 'not_submitted' && $approved && !empty($approved['pdf_path'])) $rs = 'pending';
    $cs = $approved ? ($approved['source_code_status'] ?: 'not_submitted') : 'not_submitted';
    $label = ['approved' => 'Approved', 'pending' => 'Submitted, waiting for review', 'rejected' => 'Returned for correction', 'not_submitted' => 'Not submitted'];
    $items = [['Report', $label[$rs] ?? $rs, $rs === 'approved'], ['Source code link', $label[$cs] ?? $cs, $cs === 'approved']];
    if ($approved) {
        // A personal extension replaces the department's window, as on the upload page
        $stmt = $conn->prepare("SELECT submission_start, submission_end FROM student_report_overrides WHERE student_id = ? AND is_active = 1");
        $stmt->execute([$sid]);
        $win = $stmt->fetch(PDO::FETCH_ASSOC);
        $winLabel = 'Upload window (your extension)';
        if (!$win) {
            $win = sl_schedule_fetch($conn, 'report_schedules', $student['department'], $session, true);
            $winLabel = 'Upload window';
        }
        if ($win && !empty($win['submission_start']) && !empty($win['submission_end'])) {
            $items[] = [$winLabel, date('j M', strtotime($win['submission_start'])) . ' – ' . date('j M Y', strtotime($win['submission_end'])), null];
        }
    }
    $fb = '';
    if ($rs === 'rejected' && trim((string)$approved['report_feedback']) !== '') $fb = 'Report feedback: ' . trim($approved['report_feedback']);
    if ($cs === 'rejected' && trim((string)$approved['source_code_feedback']) !== '') $fb .= ($fb ? ' ' : '') . 'Source code feedback: ' . trim($approved['source_code_feedback']);
    $steps[] = [
        'title' => 'Final report',
        'done' => $rs === 'approved',
        'attention' => $rs === 'rejected' || $cs === 'rejected',
        'detail' => $rs === 'approved' ? 'Your supervisor approved your final report.'
            : ($rs === 'rejected' ? 'Your supervisor returned your report. Correct it and upload it again.'
            : ($rs === 'pending' ? 'Your report is waiting for your supervisor\'s review.'
            : ($approved ? 'Upload your final report (PDF) and source code link when the window is open.' : 'You can upload your report after your topic is approved.'))),
        'note' => $fb,
        'items' => $items,
        'link' => $approved ? ['stu_upload_report.php', $rs === 'approved' ? 'View my report' : 'Upload report'] : null,
    ];

    $steps[] = $defense('external', 'External defense');

    // The first step not done is the one to work on now
    $done = 0;
    $next = null;
    foreach ($steps as $i => &$s) {
        $s += ['attention' => false, 'items' => [], 'link' => null, 'note' => ''];
        if ($s['done']) {
            $s['state'] = 'done';
            $done++;
        } elseif ($s['attention']) {
            $s['state'] = 'attention';
        } elseif ($next === null) {
            $s['state'] = 'current';
        } else {
            $s['state'] = 'todo';
        }
        if (!$s['done'] && $next === null) $next = $i;
    }
    unset($s);

    return ['steps' => $steps, 'done' => $done, 'total' => count($steps), 'next' => $next];
}

function sp_render(array $progress)
{
    $h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
    $pct = $progress['total'] ? (int)round(100 * $progress['done'] / $progress['total']) : 0;
    $badge = ['done' => 'Done', 'current' => 'Next step', 'attention' => 'Action needed', 'todo' => 'Later'];
    $icon = ['done' => 'fa-check', 'attention' => 'fa-exclamation'];

    $out = '<div class="content-card sp-card">';
    $out .= '<div class="sp-head"><h2><i class="fas fa-route"></i> My Progress</h2>'
          . '<span class="sp-count">' . $progress['done'] . ' of ' . $progress['total'] . ' steps done</span></div>';
    $out .= '<div class="sp-bar" role="progressbar" aria-valuenow="' . $pct . '" aria-valuemin="0" aria-valuemax="100"><span style="width:' . $pct . '%"></span></div>';
    if ($progress['next'] !== null) {
        $n = $progress['steps'][$progress['next']];
        $out .= '<p class="sp-next"><strong>Next:</strong> ' . $h($n['title']) . ' — ' . $h($n['detail']) . '</p>';
    } else {
        $out .= '<p class="sp-next"><strong>All steps are done.</strong> Congratulations on completing your project.</p>';
    }
    $out .= '<ol class="sp-steps">';
    foreach ($progress['steps'] as $i => $s) {
        $st = $s['state'];
        $out .= '<li class="sp-step sp-' . $st . '">';
        $out .= '<div class="sp-top"><span class="sp-dot">' . (isset($icon[$st]) ? '<i class="fas ' . $icon[$st] . '"></i>' : ($i + 1)) . '</span>'
              . '<span class="sp-title">' . $h($s['title']) . '</span><span class="sp-badge">' . $badge[$st] . '</span></div>';
        $out .= '<p class="sp-detail">' . $h($s['detail']) . '</p>';
        if ($s['note'] !== '') {
            $out .= '<p class="sp-note">' . $h($s['note']) . '</p>';
        }
        if ($s['items']) {
            $out .= '<ul class="sp-items">';
            foreach ($s['items'] as [$label, $value, $ok]) {
                $cls = $ok === true ? 'ok' : ($ok === false ? 'no' : 'info');
                $out .= '<li class="sp-' . $cls . '"><span>' . $h($label) . ':</span> ' . $h($value) . '</li>';
            }
            $out .= '</ul>';
        }
        if ($s['link']) {
            $out .= '<a class="sp-link" href="' . $h($s['link'][0]) . '">' . $h($s['link'][1]) . ' <i class="fas fa-arrow-right"></i></a>';
        }
        $out .= '</li>';
    }
    $out .= '</ol></div>';
    return $out;
}

function sp_styles()
{
    return <<<'CSS'
<style>
    .sp-card { margin-bottom: 30px; }
    .sp-head { display: flex; justify-content: space-between; align-items: baseline; gap: 12px; flex-wrap: wrap; }
    .sp-head h2 { margin-bottom: 12px !important; }
    .sp-count { font-size: 13px; font-weight: 700; color: var(--fud-green); }
    .sp-bar { height: 10px; background: #eef2ef; border-radius: 10px; overflow: hidden; }
    .sp-bar span { display: block; height: 100%; background: linear-gradient(90deg, var(--fud-green), var(--fud-gold)); border-radius: 10px; }
    .sp-next { margin: 14px 0 18px; font-size: 14px; color: #2d3436; }
    .sp-steps { list-style: none; margin: 0; padding: 0; display: grid; grid-template-columns: repeat(auto-fill, minmax(min(250px, 100%), 1fr)); gap: 14px; }
    .sp-step { border: 1px solid #e6ebe8; border-radius: 14px; padding: 14px 16px; background: #fff; display: flex; flex-direction: column; gap: 6px; }
    .sp-top { display: flex; align-items: center; gap: 10px; }
    .sp-dot { flex: 0 0 30px; width: 30px; height: 30px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 13px; font-weight: 700; background: #eef2ef; color: #636e72; }
    .sp-title { font-weight: 700; font-size: 15px; flex: 1; }
    .sp-badge { font-size: 10.5px; font-weight: 700; text-transform: uppercase; letter-spacing: .3px; padding: 4px 8px; border-radius: 20px; background: #f1f2f6; color: #636e72; white-space: nowrap; }
    .sp-detail { margin: 0; font-size: 13px; color: #4b5563; line-height: 1.45; }
    .sp-note { margin: 0; font-size: 12.5px; color: #8a1c1c; background: #fff5f5; border-radius: 8px; padding: 8px 10px; }
    .sp-items { list-style: none; margin: 2px 0 0; padding: 0; font-size: 12.5px; display: flex; flex-direction: column; gap: 3px; }
    .sp-items li span { color: #636e72; font-weight: 600; }
    .sp-items li::before { font-family: 'Font Awesome 6 Free'; font-weight: 900; margin-right: 6px; }
    .sp-items .sp-ok::before { content: '\f00c'; color: var(--fud-success); }
    .sp-items .sp-no::before { content: '\f111'; color: #cbd5e1; font-size: 8px; vertical-align: middle; }
    .sp-items .sp-info::before { content: '\f133'; color: var(--fud-gold-dark, #a67c00); }
    .sp-link { margin-top: auto; padding-top: 6px; font-size: 13px; font-weight: 700; color: var(--fud-green); text-decoration: none; }
    .sp-link:hover { text-decoration: underline; }
    .sp-done .sp-dot { background: var(--fud-success); color: #fff; }
    .sp-done .sp-badge { background: #e8f5e9; color: #2e7d32; }
    .sp-current { border-color: var(--fud-green); box-shadow: 0 0 0 2px var(--fud-green-soft, #e6f2ec); }
    .sp-current .sp-dot { background: var(--fud-green); color: #fff; }
    .sp-current .sp-badge { background: var(--fud-green); color: #fff; }
    .sp-attention { border-color: #e57373; }
    .sp-attention .sp-dot { background: var(--fud-danger, #c62828); color: #fff; }
    .sp-attention .sp-badge { background: #ffebee; color: #c62828; }
    .sp-todo { opacity: .85; }
    @media (max-width: 640px) {
        .sp-card { margin-bottom: 18px; }
        .sp-steps { gap: 10px; }
        .sp-step { padding: 12px 14px; }
        /* Finished steps shrink to their title line on phones, to keep the list short */
        .sp-done { padding: 10px 14px; }
        .sp-done .sp-detail, .sp-done .sp-items, .sp-done .sp-link, .sp-done .sp-note { display: none; }
    }
</style>
CSS;
}
