<?php
/**
 * University letterhead for printed sheets: FUD mark, university name and faculty.
 * The page keeps its own department line and document title underneath.
 */
function pv_print_letterhead(PDO $conn, $dept_id)
{
    $faculty = '';
    try {
        $stmt = $conn->prepare("SELECT f.faculty FROM departments d JOIN faculty f ON f.id = d.faculty_id WHERE d.id = ?");
        $stmt->execute([$dept_id]);
        $faculty = trim((string)$stmt->fetchColumn());
    } catch (Throwable $e) {
        $faculty = '';
    }
    if ($faculty !== '' && stripos($faculty, 'faculty') !== 0) {
        $faculty = 'Faculty of ' . $faculty;
    }
    ?>
    <style>
        .pv-letterhead { display: flex; align-items: center; justify-content: center; gap: 14px; margin: 0 0 8px; }
        .pv-letterhead-mark {
            width: 54px; height: 54px; flex-shrink: 0;
            border-radius: 10px;
            background: #0f6b3a; color: #d4a72c;
            border: 2px solid #d4a72c;
            display: flex; align-items: center; justify-content: center;
            font: 800 17px/1 Arial, sans-serif; letter-spacing: 0.5px;
            -webkit-print-color-adjust: exact; print-color-adjust: exact;
        }
        .pv-letterhead-text { text-align: left; }
        .pv-letterhead-name { font: 700 18pt/1.15 "Times New Roman", serif; letter-spacing: 1px; color: #0a4d2a; text-transform: uppercase; }
        .pv-letterhead-sub { font: 11pt/1.3 "Times New Roman", serif; color: #333; margin-top: 2px; }
        .pv-letterhead-rule {
            height: 0; margin: 6px auto 10px;
            border-top: 3px solid #0f6b3a; border-bottom: 1px solid #d4a72c;
            padding-top: 2px;
            -webkit-print-color-adjust: exact; print-color-adjust: exact;
        }
    </style>
    <div class="pv-letterhead">
        <div class="pv-letterhead-mark" aria-hidden="true">FUD</div>
        <div class="pv-letterhead-text">
            <div class="pv-letterhead-name">Federal University Dutse</div>
            <div class="pv-letterhead-sub"><?= htmlspecialchars($faculty !== '' ? $faculty . ' · ' : '', ENT_QUOTES, 'UTF-8') ?>Final-Year Project Validation &amp; Assessment</div>
        </div>
    </div>
    <div class="pv-letterhead-rule"></div>
    <?php
}
