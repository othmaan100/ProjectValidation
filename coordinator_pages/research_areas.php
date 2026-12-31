<?php
require_once __DIR__ . '/_role.php'; // Shared by the DPC and HOD pages: see _role.php.
include_once __DIR__ . '/../includes/auth.php';
include_once __DIR__ . '/../includes/database.php';
include_once __DIR__ . '/../includes/research_areas.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== PV_COORD_ROLE) {
    header("Location: " . PROJECT_ROOT);
    exit();
}

$stmt = $conn->prepare("SELECT u.department AS dept_id, d.department_name FROM users u JOIN departments d ON u.department = d.id WHERE u.id = ?");
$stmt->execute([$_SESSION['user_id']]);
$info = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$info) { header("Location: " . PROJECT_ROOT); exit(); }
$dept_id = (int)$info['dept_id'];
$dept_name = $info['department_name'];
$self = PV_COORD_PREFIX . 'research_areas.php';
$ready = ra_ready($conn);

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (isset($_POST['set_enabled'])) {
            $on = $_POST['set_enabled'] === '1';
            if ($on && count(ra_areas($conn, $dept_id)) === 0) {
                throw new Exception('Add at least one research area before turning matching on.');
            }
            ra_set_enabled($conn, $dept_id, $on);
            $_SESSION['success'] = $on
                ? 'Area-of-interest matching is ON. Students now choose an area with their topic, and Auto Allocate can match them.'
                : 'Area-of-interest matching is OFF. Allocation works by supervisor load only. Areas already chosen are kept.';
        } elseif (isset($_POST['add_area'])) {
            $name = trim(preg_replace('/\s+/', ' ', (string)$_POST['name']));
            if (mb_strlen($name) < 2 || mb_strlen($name) > 120) throw new Exception('An area name must be 2 to 120 characters.');
            foreach (ra_areas($conn, $dept_id) as $existing) {
                if (mb_strtolower($existing) === mb_strtolower($name)) throw new Exception("\"$name\" is already on the list.");
            }
            $conn->prepare("INSERT INTO research_areas (department_id, name) VALUES (?, ?)")->execute([$dept_id, $name]);
            $_SESSION['success'] = "Area \"$name\" added.";
        } elseif (isset($_POST['rename_area'])) {
            $id = (int)$_POST['area_id'];
            $name = trim(preg_replace('/\s+/', ' ', (string)$_POST['name']));
            $areas = ra_areas($conn, $dept_id);
            if (!isset($areas[$id])) throw new Exception('Area not found.');
            if (mb_strlen($name) < 2 || mb_strlen($name) > 120) throw new Exception('An area name must be 2 to 120 characters.');
            foreach ($areas as $aid => $existing) {
                if ($aid !== $id && mb_strtolower($existing) === mb_strtolower($name)) throw new Exception("\"$name\" is already on the list.");
            }
            $conn->prepare("UPDATE research_areas SET name = ? WHERE id = ? AND department_id = ?")->execute([$name, $id, $dept_id]);
            $_SESSION['success'] = 'Area renamed.';
        } elseif (isset($_POST['delete_area'])) {
            $id = (int)$_POST['delete_area'];
            $areas = ra_areas($conn, $dept_id);
            if (!isset($areas[$id])) throw new Exception('Area not found.');
            $conn->beginTransaction();
            $conn->prepare("DELETE FROM supervisor_research_areas WHERE area_id = ?")->execute([$id]);
            $conn->prepare("UPDATE students SET research_area_id = NULL WHERE research_area_id = ? AND department = ?")->execute([$id, $dept_id]);
            $conn->prepare("DELETE FROM research_areas WHERE id = ? AND department_id = ?")->execute([$id, $dept_id]);
            $conn->commit();
            $_SESSION['success'] = 'Area "' . $areas[$id] . '" deleted. Supervisors and students who had it no longer have it.';
        } elseif (isset($_POST['save_supervisor_areas'])) {
            $stmt = $conn->prepare("SELECT id FROM supervisors WHERE department = ?");
            $stmt->execute([$dept_id]);
            $deptSups = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
            $posted = $_POST['sup_areas'] ?? [];
            $validAreaIds = array_keys(ra_areas($conn, $dept_id));
            $conn->beginTransaction();
            $trimmed = 0;
            foreach (array_map('intval', (array)($_POST['sup_ids'] ?? [])) as $sid) {
                if (!in_array($sid, $deptSups, true)) continue;
                $want = array_map('intval', (array)($posted[$sid] ?? []));
                ra_set_supervisor_areas($conn, $sid, $dept_id, $want);
                if (count(array_intersect(array_unique($want), $validAreaIds)) > RA_MAX_SUPERVISOR_AREAS) $trimmed++;
            }
            $conn->commit();
            $_SESSION['success'] = 'Supervisor areas saved.' . ($trimmed ? " $trimmed supervisor(s) had more than " . RA_MAX_SUPERVISOR_AREAS . ' areas ticked; only the first ' . RA_MAX_SUPERVISOR_AREAS . ' were kept.' : '');
        }
    } catch (Exception $e) {
        if ($conn->inTransaction()) $conn->rollBack();
        $_SESSION['error'] = $e instanceof PDOException ? safe_error($e) : $e->getMessage();
    }
    header("Location: $self");
    exit();
}

$enabled = $ready && ra_enabled($conn, $dept_id);
$areas = $ready ? ra_areas($conn, $dept_id) : [];
$supAreas = $ready ? ra_department_supervisor_areas($conn, $dept_id) : [];

$stmt = $conn->prepare("SELECT id, name, current_load, max_students FROM supervisors WHERE department = ? ORDER BY name");
$stmt->execute([$dept_id]);
$supervisors = $stmt->fetchAll(PDO::FETCH_ASSOC);

$supCount = array_fill_keys(array_keys($areas), 0);
foreach ($supAreas as $ids) foreach ($ids as $a) if (isset($supCount[$a])) $supCount[$a]++;
$stuCount = array_fill_keys(array_keys($areas), 0);
$noArea = 0;
if ($ready) {
    $stmt = $conn->prepare("SELECT research_area_id, COUNT(*) FROM students WHERE department = ? AND session = ? GROUP BY research_area_id");
    $stmt->execute([$dept_id, $current_session]);
    foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$aid, $n]) {
        if ($aid && isset($stuCount[(int)$aid])) $stuCount[(int)$aid] = (int)$n; else $noArea += (int)$n;
    }
}
$supsWithout = count(array_filter($supervisors, fn($s) => empty($supAreas[(int)$s['id']])));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Research Areas - <?= htmlspecialchars($dept_name) ?></title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        .page-container { max-width: 1200px; margin: 0 auto; padding: 10px 20px 30px; }
        /* styles.css draws every form as a card; these forms sit inside cards already */
        .page-container form { background: none; padding: 0; box-shadow: none; border-radius: 0; margin-top: 0; }
        .ra-card { background: #fff; border-radius: 16px; padding: 24px; box-shadow: 0 2px 10px rgba(0,0,0,0.05); margin-bottom: 22px; }
        .ra-card h1 { margin: 0; font-size: 24px; color: var(--fud-green-darker); }
        .ra-card h2 { margin: 0 0 6px; font-size: 18px; color: var(--fud-green-darker); }
        .ra-muted { color: var(--text-muted, #64748b); font-size: 14px; line-height: 1.5; margin: 4px 0 0; }
        .ra-switch { display: flex; justify-content: space-between; align-items: center; gap: 20px; flex-wrap: wrap; }
        .ra-state { display: inline-flex; align-items: center; gap: 8px; font-weight: 700; padding: 6px 14px; border-radius: 999px; font-size: 13px; }
        .ra-state.on { background: var(--fud-green-soft); color: var(--fud-green-dark); }
        .ra-state.off { background: #f1f5f9; color: #475569; }
        .btn { display: inline-flex; align-items: center; gap: 8px; padding: 10px 18px; border-radius: 10px; border: none; font-weight: 600; cursor: pointer; font-size: 14px; text-decoration: none; }
        .btn-green { background: var(--fud-green); color: #fff; }
        .btn-green:hover { background: var(--fud-green-dark); }
        .btn-plain { background: #f1f5f9; color: #334155; }
        .btn-danger { background: #fdecec; color: var(--fud-danger); }
        .btn-sm { padding: 6px 10px; font-size: 12px; }
        .alert { padding: 14px 18px; border-radius: 12px; margin-bottom: 18px; }
        .alert-success { background: var(--fud-green-soft); color: var(--fud-green-dark); }
        .alert-error { background: #fdecec; color: var(--fud-danger); }
        .alert-warn { background: var(--fud-gold-soft); color: var(--fud-gold-dark); }
        .ra-add { display: flex; gap: 10px; margin: 16px 0; flex-wrap: wrap; }
        .ra-add input { flex: 1; min-width: 220px; padding: 10px 12px; border: 1px solid var(--border-color, #e2e8f0); border-radius: 10px; font-size: 14px; }
        table { width: 100%; border-collapse: collapse; }
        th { text-align: left; font-size: 12px; text-transform: uppercase; color: var(--fud-green-darker); background: var(--fud-green-soft); padding: 10px 12px; }
        td { padding: 10px 12px; border-bottom: 1px solid #eef2f0; font-size: 14px; vertical-align: middle; }
        .ra-rename { display: flex; gap: 6px; align-items: center; }
        .ra-rename input { padding: 6px 8px; border: 1px solid var(--border-color, #e2e8f0); border-radius: 8px; font-size: 14px; width: 100%; max-width: 320px; }
        .chips { display: flex; flex-wrap: wrap; gap: 6px; }
        .chip { display: inline-flex; align-items: center; gap: 6px; border: 1px solid #d9e6dd; border-radius: 999px; padding: 4px 10px; font-size: 12px; cursor: pointer; background: #fff; user-select: none; }
        .chip input { margin: 0; accent-color: var(--fud-green); }
        .chip:has(input:checked) { background: var(--fud-green-soft); border-color: var(--fud-green); color: var(--fud-green-dark); font-weight: 600; }
        .ra-none { color: var(--fud-gold-dark); font-size: 12px; font-weight: 600; }
        .ra-stats { display: flex; gap: 14px; flex-wrap: wrap; margin-top: 14px; }
        .ra-stat { background: #f8faf9; border-radius: 12px; padding: 10px 14px; font-size: 13px; color: #475569; }
        .ra-stat b { color: var(--fud-green-darker); font-size: 16px; }
        @media (max-width: 700px) {
            table thead { display: none; }
            table, tbody, tr, td { display: block; width: 100%; }
            tr { border: 1px solid #eef2f0; border-radius: 12px; margin-bottom: 12px; padding: 6px; }
            td { border: none; }
            td[data-label]:before { content: attr(data-label); display: block; font-size: 11px; font-weight: 700; color: #64748b; text-transform: uppercase; margin-bottom: 4px; }
        }
    </style>
</head>
<body>
<?php include_once __DIR__ . '/../includes/header.php'; ?>
<div class="page-container">
    <div class="ra-card">
        <h1><i class="fas fa-compass"></i> Research Areas</h1>
        <p class="ra-muted">Department of <?= htmlspecialchars($dept_name) ?>: optional area-of-interest matching for supervisor allocation.</p>
    </div>

    <?php if (isset($_SESSION['success'])): ?><div class="alert alert-success"><i class="fas fa-check-circle"></i> <?= htmlspecialchars($_SESSION['success']) ?></div><?php unset($_SESSION['success']); endif; ?>
    <?php if (isset($_SESSION['error'])): ?><div class="alert alert-error"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($_SESSION['error']) ?></div><?php unset($_SESSION['error']); endif; ?>

    <?php if (!$ready): ?>
        <div class="alert alert-warn"><i class="fas fa-database"></i> This feature needs a database update. Ask the Super Admin to open <b>Database Upgrade</b> and apply it. Until then, allocation works by supervisor load only.</div>
    <?php else: ?>

    <div class="ra-card">
        <div class="ra-switch">
            <div>
                <h2>Match supervisors by area of interest</h2>
                <span class="ra-state <?= $enabled ? 'on' : 'off' ?>"><i class="fas <?= $enabled ? 'fa-toggle-on' : 'fa-toggle-off' ?>"></i> <?= $enabled ? 'ON' : 'OFF' ?></span>
                <p class="ra-muted" style="max-width: 720px;">
                    <?php if ($enabled): ?>
                        Students choose the area of their project when they submit topics. Auto Allocate gives each student a supervisor who shares that area, and falls back to the least-loaded supervisor when none has a free slot.
                    <?php else: ?>
                        Off: allocation works by supervisor load only and students are not asked for an area. Turn it on once your areas are listed and supervisors have their areas.
                    <?php endif; ?>
                </p>
            </div>
            <form method="POST">
                <input type="hidden" name="set_enabled" value="<?= $enabled ? '0' : '1' ?>">
                <button type="submit" class="btn <?= $enabled ? 'btn-plain' : 'btn-green' ?>"
                    onclick="return confirm('<?= $enabled ? 'Turn area matching off? Allocation will use supervisor load only. Areas already chosen are kept.' : 'Turn area matching on for this department?' ?>')">
                    <i class="fas <?= $enabled ? 'fa-toggle-off' : 'fa-toggle-on' ?>"></i> <?= $enabled ? 'Turn off' : 'Turn on' ?>
                </button>
            </form>
        </div>
        <div class="ra-stats">
            <div class="ra-stat"><b><?= count($areas) ?></b> areas</div>
            <div class="ra-stat"><b><?= count($supervisors) - $supsWithout ?></b> / <?= count($supervisors) ?> supervisors have areas</div>
            <div class="ra-stat"><b><?= $noArea ?></b> students (<?= htmlspecialchars($current_session) ?>) without an area: set them on <a href="<?= PV_COORD_PREFIX ?>assign_supervisors.php">Allocation</a> &rsaquo; Unassigned Students</div>
        </div>
    </div>

    <div class="ra-card">
        <h2>Department areas</h2>
        <p class="ra-muted">Keep the list short and distinct (e.g. Machine Learning, Networking, Cybersecurity). Students pick from this list; supervisors tick up to <?= RA_MAX_SUPERVISOR_AREAS ?>.</p>
        <form method="POST" class="ra-add">
            <input type="text" name="name" maxlength="120" placeholder="New area, e.g. Machine Learning" required>
            <button type="submit" name="add_area" value="1" class="btn btn-green"><i class="fas fa-plus"></i> Add area</button>
        </form>
        <?php if ($areas): ?>
        <div class="table-scroll">
        <table>
            <thead><tr><th>Area</th><th>Supervisors</th><th>Students (<?= htmlspecialchars($current_session) ?>)</th><th style="text-align:right">Delete</th></tr></thead>
            <tbody>
            <?php foreach ($areas as $aid => $aname): ?>
                <tr>
                    <td data-label="Area">
                        <form method="POST" class="ra-rename">
                            <input type="hidden" name="area_id" value="<?= (int)$aid ?>">
                            <input type="text" name="name" value="<?= htmlspecialchars($aname) ?>" maxlength="120" required>
                            <button type="submit" name="rename_area" value="1" class="btn btn-plain btn-sm" title="Save name"><i class="fas fa-save"></i></button>
                        </form>
                    </td>
                    <td data-label="Supervisors"><?= $supCount[$aid] ?: '<span class="ra-none">none yet</span>' ?></td>
                    <td data-label="Students"><?= $stuCount[$aid] ?></td>
                    <td data-label="Delete" style="text-align:right">
                        <form method="POST" onsubmit="return confirm('Delete this area? Supervisors and students who chose it will no longer have it.')">
                            <input type="hidden" name="delete_area" value="<?= (int)$aid ?>">
                            <button type="submit" class="btn btn-danger btn-sm"><i class="fas fa-trash"></i></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php else: ?>
            <p class="ra-muted">No areas yet.</p>
        <?php endif; ?>
    </div>

    <?php if ($areas && $supervisors): ?>
    <div class="ra-card">
        <h2>Supervisors' areas</h2>
        <p class="ra-muted">Supervisors can set their own areas on their profile page; you can set or correct them here (up to <?= RA_MAX_SUPERVISOR_AREAS ?> each).</p>
        <form method="POST" style="margin-top: 14px;">
            <div class="table-scroll">
            <table>
                <thead><tr><th style="width: 28%">Supervisor</th><th>Areas</th></tr></thead>
                <tbody>
                <?php foreach ($supervisors as $sup): $sid = (int)$sup['id']; $mine = $supAreas[$sid] ?? []; ?>
                    <tr>
                        <td data-label="Supervisor">
                            <input type="hidden" name="sup_ids[]" value="<?= $sid ?>">
                            <b><?= htmlspecialchars($sup['name']) ?></b><br>
                            <span class="ra-muted" style="font-size:12px">Load <?= (int)$sup['current_load'] ?> / <?= (int)$sup['max_students'] ?></span>
                            <?php if (!$mine): ?><br><span class="ra-none">No area</span><?php endif; ?>
                        </td>
                        <td data-label="Areas">
                            <div class="chips" data-limit="<?= RA_MAX_SUPERVISOR_AREAS ?>">
                            <?php foreach ($areas as $aid => $aname): ?>
                                <label class="chip"><input type="checkbox" name="sup_areas[<?= $sid ?>][]" value="<?= (int)$aid ?>" <?= in_array((int)$aid, $mine, true) ? 'checked' : '' ?>> <?= htmlspecialchars($aname) ?></label>
                            <?php endforeach; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <button type="submit" name="save_supervisor_areas" value="1" class="btn btn-green" style="margin-top: 16px;"><i class="fas fa-save"></i> Save supervisor areas</button>
        </form>
    </div>
    <?php endif; ?>
    <?php endif; ?>
</div>
<script>
// At most N areas per supervisor: untick the box again past the limit.
document.querySelectorAll('.chips[data-limit]').forEach(function (group) {
    var limit = parseInt(group.dataset.limit, 10);
    group.addEventListener('change', function (e) {
        if (e.target.checked && group.querySelectorAll('input:checked').length > limit) {
            e.target.checked = false;
            alert('A supervisor can have at most ' + limit + ' areas.');
        }
    });
});
</script>
<?php include_once __DIR__ . '/../includes/footer.php'; ?>
</body>
</html>
