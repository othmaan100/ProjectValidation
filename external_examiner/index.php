<?php
include_once __DIR__ . '/../includes/auth.php';
include_once __DIR__ . '/../includes/database.php';
include_once __DIR__ . '/../includes/session_lifecycle.php';
$panel_sessions_on = sl_panels_per_session($conn);

// Check if role is external examiner
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'ext') {
    header("Location: ../index.php");
    exit();
}

$user_id = $_SESSION['user_id'];
$name = $_SESSION['name'];

// Fetch examiner info
$stmt = $conn->prepare("SELECT * FROM external_examiners WHERE id = ?");
$stmt->execute([$user_id]);
$examiner = $stmt->fetch(PDO::FETCH_ASSOC);

// Fetch assigned panels
$stmt = $conn->prepare("
    SELECT dp.*, 
    (SELECT COUNT(*) FROM student_panel_assignments WHERE panel_id = dp.id) as student_count
    FROM defense_panels dp
    JOIN panel_members pm ON dp.id = pm.panel_id
    WHERE pm.supervisor_id = ? AND dp.panel_type = 'external'
" . ($panel_sessions_on ? "    ORDER BY (dp.session = " . $conn->quote($current_session) . ") DESC, dp.session DESC, dp.panel_name" : "") . "
");
$stmt->execute([$user_id]);
$panels = $stmt->fetchAll(PDO::FETCH_ASSOC);

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>External Examiner Dashboard - Project Pro</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;600;700&display=swap" rel="stylesheet">
    <style>
        :root { --primary: var(--fud-green); --secondary: var(--fud-green-dark); --glass: rgba(255, 255, 255, 0.95); --text-main: #1e293b; --text-muted: #64748b; }
        * { margin:0; padding:0; box-sizing: border-box; }
        body { font-family: 'Outfit', sans-serif; background: #f1f5f9; color: var(--text-main); }
        .dashboard-container { max-width: 1200px; margin: 40px auto; padding: 0 20px; }
        .welcome-card { background: linear-gradient(135deg, var(--primary) 0%, var(--fud-green-darker) 100%); color: white; padding: 40px; border-radius: 30px; margin-bottom: 30px; box-shadow: 0 10px 25px rgba(15, 107, 58, 0.2); }
        .welcome-card h1 { font-size: 32px; margin-bottom: 10px; }
        .welcome-card p { opacity: 0.9; font-size: 18px; }
        .grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(350px, 100%), 1fr)); gap: 20px; }
        .panel-card { background: white; border-radius: 20px; padding: 30px; box-shadow: 0 4px 6px -1px rgba(0,0,0,0.1); border: 1px solid #e2e8f0; transition: transform 0.3s; }
        .panel-card:hover { transform: translateY(-5px); }
        .panel-name { font-size: 20px; font-weight: 700; color: var(--primary); margin-bottom: 15px; }
        .panel-info { display: flex; align-items: center; gap: 10px; color: var(--text-muted); font-size: 15px; margin-bottom: 20px; }
        .btn { display: inline-flex; align-items: center; gap: 8px; background: var(--primary); color: white; padding: 12px 24px; border-radius: 12px; text-decoration: none; font-weight: 600; transition: 0.3s; }
        .btn:hover { background: var(--fud-green); box-shadow: 0 10px 15px -3px rgba(15, 107, 58, 0.2); }
        .stats-badge { background: var(--fud-green-soft); color: var(--primary); padding: 5px 15px; border-radius: 50px; font-size: 13px; font-weight: 700; }
    </style>
</head>
<body>
    <?php include_once __DIR__ . '/../includes/header.php'; ?>

    <div class="dashboard-container">
        <div class="welcome-card">
            <p>External Assessor Portal</p>
            <h1>Welcome, <?= htmlspecialchars($examiner['name'] ?? $name) ?></h1>
            <p><i class="fas fa-university"></i> <?= htmlspecialchars($examiner['affiliation'] ?: 'Visiting Examiner') ?></p>
        </div>

        <section>
            <h2 style="margin-bottom: 20px;">Your Assigned Panels</h2>
            <?php if (empty($panels)): ?>
                <div style="background: white; padding: 60px; border-radius: 20px; text-align: center; color: var(--text-muted);">
                    <i class="fas fa-folder-open" style="font-size: 50px; margin-bottom: 20px; opacity: 0.3;"></i>
                    <p>No panels have been assigned to you yet. Please check back later.</p>
                </div>
            <?php else: ?>
                <div class="grid">
                    <?php foreach ($panels as $panel): ?>
                        <div class="panel-card">
                            <?php $p_open = !$panel_sessions_on || empty($panel['session']) || $panel['session'] === $current_session; ?>
                            <div class="panel-name"><?= htmlspecialchars($panel['panel_name']) ?></div>
                            <?php if ($panel_sessions_on && !empty($panel['session'])): ?>
                                <div style="font-size: 12px; color: var(--text-muted); margin-bottom: 6px;">Session <?= htmlspecialchars($panel['session']) ?><?= $p_open ? '' : ' (closed)' ?></div>
                            <?php endif; ?>
                            <div class="panel-info">
                                <i class="fas fa-graduation-cap"></i> External Project Defense
                                <span class="stats-badge"><?= $panel['student_count'] ?> Students</span>
                            </div>
                            <a href="ext_score_students.php?panel_id=<?= $panel['id'] ?>" class="btn">
                                <i class="fas fa-<?= $p_open ? 'pen-nib' : 'eye' ?>"></i> <?= $p_open ? 'Grade Students' : 'View Scores' ?>
                            </a>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    </div>

    <!-- Mobile Nav padding -->
    <div style="height: 50px;"></div>
    
    <?php include_once __DIR__ . '/../includes/footer.php'; ?>
</body>
</html>
