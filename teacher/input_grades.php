<?php
session_start();
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'teacher') {
    header("Location: ../login.php");
    exit;
}

include("../config/db.php");

// ============ 1. ARCHIVE LOGIC (DATABASE DRIVEN) ============
// Fetch Active Year
$settings_query = $conn->query("SELECT current_school_year FROM system_settings WHERE id = 1");
$settings = $settings_query->fetch_assoc();
$active_school_year = $settings['current_school_year'] ?? '2025-2026';

// Context Retrieval (from previous page URL)
$context_year = isset($_GET['school_year']) ? $_GET['school_year'] : ($_SESSION['school_year'] ?? $active_school_year);
$_SESSION['school_year'] = $context_year; 

$current_school_year = $context_year;
$is_archived_view = ($current_school_year != $active_school_year);
// ==========================================================

// --- 2. DATA FETCHING AND VALIDATION ---
$section_id = isset($_GET['section_id']) ? intval($_GET['section_id']) : 0;
$subject_id = isset($_GET['subject_id']) ? intval($_GET['subject_id']) : 0;

if ($section_id <= 0 || $subject_id <= 0) {
    die("Invalid request: Missing section or subject ID.");
}

// Get teacher ID from session
$user_id = intval($_SESSION['user_id']);
$tRes = mysqli_query($conn, "SELECT user_id, first_name, last_name FROM teachers WHERE user_id = $user_id");
if (!$tRes || mysqli_num_rows($tRes) === 0) { die("Teacher record not found."); }
$tRow = mysqli_fetch_assoc($tRes);
$teacher_id = intval($tRow['user_id']);
$teacher_name = trim($tRow['first_name'] . ' ' . $tRow['last_name']);

// Verify assignment to this section/subject (CRUCIAL: FILTER BY YEAR)
$checkSql = "
    SELECT 1 FROM teacher_assignments
    WHERE teacher_id = $teacher_id AND section_id = $section_id
      AND school_year = '$current_school_year'
      AND subject_id = $subject_id
    LIMIT 1
";
$check = mysqli_query($conn, $checkSql);
if (mysqli_num_rows($check) === 0) {
    die("Access denied: You are not assigned to this section/subject in the year $current_school_year.");
}

// Get Metadata for the page
$metaSql = "SELECT s.name AS section_name, gl.id AS grade_id, gl.name AS grade_name, sub.name AS subject_name 
            FROM sections s 
            JOIN grade_levels gl ON s.grade_level_id = gl.id
            JOIN subjects sub ON sub.id = ?
            WHERE s.id = ?";
$metaStmt = mysqli_prepare($conn, $metaSql);
mysqli_stmt_bind_param($metaStmt, "ii", $subject_id, $section_id);
mysqli_stmt_execute($metaStmt);
$metaRes = mysqli_stmt_get_result($metaStmt);
$meta = mysqli_fetch_assoc($metaRes);
if (!$meta) { die("Invalid section or subject."); }
$grade_id = $meta['grade_id'];
$grade_name = $meta['grade_name'];
$section_name = $meta['section_name'];
$subject_name = $meta['subject_name'];

$alert_message = '';

// Check if subject is MAPEH (Option B: save components & parent)
$is_mapeh = strpos(strtolower(trim($subject_name)), 'mapeh') !== false;
$component_names = [];
$component_ids = [];
$mapeh_parent_id = $subject_id;

if ($is_mapeh) {
    $component_names = ['Music', 'Arts', 'PE', 'Health'];
    $safeNames = array_map(function($n){ global $conn; return "'" . mysqli_real_escape_string($conn, $n) . "'"; }, $component_names);
    $sqlNames = "SELECT id, name, parent_subject_id FROM subjects WHERE name IN (" . implode(",", $safeNames) . ")";
    $res = mysqli_query($conn, $sqlNames);
    while ($r = mysqli_fetch_assoc($res)) {
        $component_ids[$r['name']] = intval($r['id']);
        if (!empty($r['parent_subject_id'])) {
            $mapeh_parent_id = intval($r['parent_subject_id']);
        }
    }
    foreach ($component_names as $c) {
        if (!isset($component_ids[$c])) {
            die("MAPEH component '$c' not found in subjects table.");
        }
    }
}

// Helper: upsert single grade row but DO NOT overwrite pending/approved (ARCHIVE AWARE)
function upsert_grade_respecting_status($conn, $student_id, $subject_id, $student_name, $subject_name, $teacher_id, $teacher_name, $section_name, $quarter, $grade_val, $new_status, $current_school_year) {
    
    // Check existing row (FILTER BY YEAR)
    $select = $conn->prepare("SELECT id, status FROM grades WHERE student_id=? AND subject_id=? AND quarter=? AND school_year=? LIMIT 1");
    $select->bind_param("iiss", $student_id, $subject_id, $quarter, $current_school_year);
    $select->execute();
    $res = $select->get_result();
    $now = date('Y-m-d H:i:s');
    
    if ($row = $res->fetch_assoc()) {
        // If existing is approved, do not overwrite
        if ($row['status'] === 'approved') {
            return ['updated' => false, 'reason' => 'locked'];
        }
        // Otherwise update draft or pending
        $update = $conn->prepare("UPDATE grades SET grade=?, status=?, teacher_id=?, teacher_name=?, student_name=?, subject_name=?, section_name=?, date_encoded=? WHERE id=?");
        $update->bind_param("dsiissssi", $grade_val, $new_status, $teacher_id, $teacher_name, $student_name, $subject_name, $section_name, $now, $row['id']);
        $ok = $update->execute();
        return ['updated' => $ok, 'id' => $row['id'], 'reason' => $ok ? 'updated' : $update->error];
    } else {
        // Insert new (MUST include school_year)
        $insert = $conn->prepare("INSERT INTO grades 
        (student_id, subject_id, student_name, subject_name, teacher_id, teacher_name, section_name, quarter, grade, status, posted, date_encoded, school_year) 
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?)");
        $insert->bind_param("iississsssss", $student_id, $subject_id, $student_name, $subject_name, $teacher_id, $teacher_name, $section_name, $quarter, $grade_val, $new_status, $now, $current_school_year);
        $ok = $insert->execute();
        return ['updated' => $ok, 'id' => $conn->insert_id, 'reason' => $ok ? 'inserted' : $insert->error];
    }
}

// --- 3. HANDLE FORM SUBMISSION ---
if (!$is_archived_view && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_grades'])) {
    $action = $_POST['save_grades'];
    $status = ($action === 'submit') ? 'pending' : 'draft';
    mysqli_begin_transaction($conn);

    try {
        if ($is_mapeh) {
            $postedGrades = $_POST['grades'] ?? [];
            foreach ($postedGrades as $student_id_str => $quarters) {
                $student_id = intval($student_id_str);
                $sRes = mysqli_prepare($conn, "SELECT first_name, last_name FROM students WHERE id = ?");
                $sRes->bind_param("i", $student_id);
                $sRes->execute();
                $sR = $sRes->get_result()->fetch_assoc();
                $student_name = $sR ? trim($sR['first_name'] . ' ' . $sR['last_name']) : 'Unknown Student';

                foreach ($quarters as $quarter => $components) {
                    $component_grades_present = [];
                    foreach ($component_names as $comp) {
                        if (!isset($components[$comp]) || $components[$comp] === '') continue;
                        $grade_raw = $components[$comp];
                        $grade_val = floatval($grade_raw);
                        $comp_subject_id = $component_ids[$comp];

                        $resUp = upsert_grade_respecting_status(
                            $conn, $student_id, $comp_subject_id, $student_name, $comp, $teacher_id,
                            $teacher_name, $section_name, $quarter, $grade_val, $status, $current_school_year // PASS YEAR
                        );
                        if ($resUp['updated']) { $component_grades_present[$comp] = $grade_val; }
                    }

                    // Calculate MAPEH parent average
                    $valuesForAverage = array_filter($component_grades_present, fn($g) => $g !== null);
                    if (!empty($valuesForAverage)) {
                        $mapeh_average = round(array_sum($valuesForAverage) / count($valuesForAverage), 2);
                        upsert_grade_respecting_status(
                            $conn, $student_id, $mapeh_parent_id, $student_name, 'MAPEH', $teacher_id,
                            $teacher_name, $section_name, $quarter, $mapeh_average, $status, $current_school_year // PASS YEAR
                        );
                    }

                    // Final check for complete MAPEH average calculation
                    $haveAll = true;
                    $valuesForAverage = [];
                    foreach ($component_names as $comp) {
                        $comp_subject_id = $component_ids[$comp];
                        $gstmt = $conn->prepare("SELECT grade FROM grades WHERE student_id=? AND subject_id=? AND quarter=? AND school_year=?");
                        $gstmt->bind_param("iiss", $student_id, $comp_subject_id, $quarter, $current_school_year); // FILTER YEAR
                        $gstmt->execute();
                        $gR = $gstmt->get_result()->fetch_assoc();
                        if ($gR && $gR['grade'] !== null && $gR['grade'] !== '') {
                            $valuesForAverage[] = floatval($gR['grade']);
                        } else {
                            $haveAll = false; break;
                        }
                    }

                    if ($haveAll && count($valuesForAverage) === 4) {
                        $mapeh_average = round(array_sum($valuesForAverage) / 4, 2);
                        upsert_grade_respecting_status(
                            $conn, $student_id, $mapeh_parent_id, $student_name, 'MAPEH', $teacher_id,
                            $teacher_name, $section_name, $quarter, $mapeh_average, $status, $current_school_year // PASS YEAR
                        );
                    }
                }
            }
        } else {
            // Non-MAPEH: POST structure: grades[student_id][quarter] => grade
            $postedGrades = $_POST['grades'] ?? [];
            foreach ($postedGrades as $student_id_str => $quarters) {
                $student_id = intval($student_id_str);
                $sRes = mysqli_prepare($conn, "SELECT first_name, last_name FROM students WHERE id = ?");
                $sRes->bind_param("i", $student_id);
                $sRes->execute();
                $sR = $sRes->get_result()->fetch_assoc();
                $student_name = $sR ? trim($sR['first_name'] . ' ' . $sR['last_name']) : 'Unknown Student';

                foreach ($quarters as $quarter => $grade_raw) {
                    if ($grade_raw === '') continue;
                    $grade_val = floatval($grade_raw);
                    upsert_grade_respecting_status(
                        $conn, $student_id, $subject_id, $student_name, $subject_name, $teacher_id,
                        $teacher_name, $section_name, $quarter, $grade_val, $status, $current_school_year // PASS YEAR
                    );
                }
            }
        }

        mysqli_commit($conn);

        $alert_message = ($status === 'pending')
            ? "✅ Final grades have been submitted and locked (pending admin approval)."
            : "📝 Grades saved as draft. You can still edit them.";
    } catch (Exception $e) {
        mysqli_rollback($conn);
        $alert_message = "Error saving grades: " . $e->getMessage();
    }
} elseif ($is_archived_view && isset($_POST['save_grades'])) {
    // Block submission in archive mode
    $alert_message = "🔒 Error: Grades cannot be saved or submitted for the archived year $current_school_year.";
}

// --- 4. PRE-FETCH DATA (ARCHIVE AWARE) ---
$students_result = mysqli_prepare($conn, "SELECT id, student_id AS student_identifier, first_name, last_name FROM students WHERE section_id=? ORDER BY last_name, first_name");
$students_result->bind_param("i", $section_id);
$students_result->execute();
$students_res = $students_result->get_result();
$students = [];
$student_ids_for_query = [];
while($row = mysqli_fetch_assoc($students_res)) {
    $students[] = $row;
    $student_ids_for_query[] = $row['id'];
}

$existing_grades = [];
if (!empty($student_ids_for_query)) {
    $ids_string = implode(',', array_map('intval', $student_ids_for_query));
    if ($is_mapeh) {
        $subject_ids_for_grades = array_values($component_ids);
        $subject_ids_for_grades[] = $mapeh_parent_id;
    } else {
        $subject_ids_for_grades = [$subject_id];
    }
    $subject_ids_for_grades = array_map('intval', $subject_ids_for_grades);
    
    // FETCH GRADES: Filter by school_year
    $grades_sql = "SELECT student_id, quarter, grade, status, subject_id FROM grades WHERE subject_id IN (" . implode(',', $subject_ids_for_grades) . ") AND student_id IN ($ids_string) AND school_year = '$current_school_year'";
    
    $grades_result = mysqli_query($conn, $grades_sql);
    if ($grades_result) {
        while ($row = mysqli_fetch_assoc($grades_result)) {
            $existing_grades[$row['student_id']][$row['quarter']][$row['subject_id']] = $row;
        }
    }
}

$currentPage = basename($_SERVER['PHP_SELF']);
$menuItems = [
    ['icon_svg'=>'<path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/>','label'=>'Dashboard','link'=>'dashboard.php'],
    ['icon_svg'=>'<rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/>','label'=>'My Sections','link'=>'my_sections.php'],
    ['icon_svg'=>'<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>','label'=>'My Advisory','link'=>'advisory.php'],    
];
?>


<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Input Grades • <?= htmlspecialchars($section_name) ?></title>
<style>
    /* All of your existing CSS remains unchanged */
    * { margin: 0; padding: 0; box-sizing: border-box; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif; }
    body { background-color: #f0f2f5; color: #1a1a1a; }
    
    .header { background: linear-gradient(135deg, #16a085 0%, #0e8c73 100%); padding: 0 20px; display: flex; align-items: center; justify-content: space-between; height: 65px; box-shadow: 0 2px 8px rgba(0,0,0,0.1); position: fixed; top: 0; left: 0; right: 0; z-index: 1000; }
    .header-left { display: flex; align-items: center; gap: 15px; }
    .school-logo { width: 45px; height: 45px; background: white; border-radius: 50%; display: flex; align-items: center; justify-content: center; }
    .logo-image { width: 100%; height: 100%; object-fit: contain; }
    .school-name { color: white; font-size: 16px; font-weight: 600; letter-spacing: 0.5px; }
    .header-right { display: flex; align-items: center; gap: 15px; }
    .user-info { text-align: right; }
    .user-name { color: white; font-size: 14px; font-weight: 600; }
    .user-role { color: rgba(255,255,255,0.8); font-size: 12px; }
    .user-avatar { width: 40px; height: 40px; background: #3bc9b0; border-radius: 50%; display: flex; align-items: center; justify-content: center; color: white; font-weight: 600; font-size: 16px; }
    
    .sidebar { position: fixed; left: 0; top: 65px; bottom: 0; width: 250px; background: #2c3e50; transition: width 0.3s ease; overflow: hidden; z-index: 999; }
    .sidebar.collapsed { width: 65px; }
    .sidebar-toggle { background: #34495e; border: none; color: white; padding: 15px; width: 100%; cursor: pointer; font-size: 20px; text-align: left; transition: background 0.2s; }
    .sidebar-toggle:hover { background: #3d5a73; }
    .sidebar-menu { padding: 20px 0; }
    .menu-item { display: flex; align-items: center; padding: 15px 20px; color: rgba(255,255,255,0.8); text-decoration: none; transition: all 0.2s; white-space: nowrap; }
    .menu-item:hover { background: #34495e; color: white; }
    .menu-item.active { background: #34495e; color: white; border-left: 4px solid #16a085; }
    .menu-icon { width: 24px; min-width: 24px; height: 24px; margin-right: 15px; display: flex; align-items: center; justify-content: center; }
    .menu-text { font-size: 14px; font-weight: 500; }
    .sidebar.collapsed .menu-text { display: none; }
    .sidebar.collapsed .menu-icon { margin-right: 0; }
    .logout-section { position: absolute; bottom: 0; width: 100%; }
    .logout-btn { display: flex; align-items: center; padding: 15px 20px; color: rgba(255,255,255,0.8); text-decoration: none; background: #1a252f; transition: all 0.2s; white-space: nowrap; }
    .logout-btn:hover { background: #243442; color: white; }
    
    .main-content { margin-left: 250px; margin-top: 65px; padding: 30px; transition: margin-left 0.3s ease; min-height: calc(100vh - 65px); }
    .sidebar.collapsed ~ .main-content { margin-left: 65px; }
    
    .content-header { background: white; display: flex; justify-content: space-between; align-items: flex-start; padding: 25px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.05); margin-bottom: 25px; }
    .content-header .header-info { flex-grow: 1; }
    .content-header h2 { font-size: 24px; color: #2c3e50; margin-bottom: 8px; }
    .content-header p { color: #7f8c8d; font-size: 14px; }
    .content-header .breadcrumb { font-size: 14px; margin-bottom: 10px; }
    .content-header .breadcrumb a { color: #16a085; text-decoration: none; font-weight: 500; }
    .content-header .breadcrumb a:hover { text-decoration: underline; }
    .content-header .breadcrumb span { color: #7f8c8d; margin: 0 8px; }
    .content-header .header-actions { flex-shrink: 0; margin-left: 20px; }
    
    .content-body { background: white; padding: 25px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.05); }
    
    .grades-table { width: 100%; border-collapse: collapse; }
    .grades-table th, .grades-table td { padding: 12px 15px; text-align: left; border-bottom: 1px solid #e9ecef; }
    .grades-table th { background: #f8f9fa; color: #2c3e50; font-weight: 600; font-size: 13px; text-transform: uppercase; letter-spacing: 0.5px; text-align: center;}
    .grades-table td { font-size: 14px; vertical-align: middle; }
    .grades-table tr:hover { background: #f8f9fa; }
    .grades-table input[type="number"] { width: 80px; padding: 8px; text-align: center; border: 1px solid #ced4da; border-radius: 5px; }
    .grades-table input:disabled { background: #e9ecef; cursor: not-allowed; }
    .grades-table .student-id { font-size: 12px; color: #6c757d; }
    .grades-table .student-name { font-weight: 500; }
    .grades-table .avg-passed { font-weight: bold; color: #16a085; }
    .grades-table .avg-failed { font-weight: bold; color: #e74c3c; }
    
    .form-actions { margin-top: 25px; text-align: right; }
    .btn { padding: 10px 20px; border: none; border-radius: 5px; font-weight: 500; cursor: pointer; transition: background 0.2s; }
    .btn-draft { background: #f39c12; color: white; }
    .btn-draft:hover { background: #e67e22; }
    .btn-submit { background: #27ae60; color: white; margin-left: 10px; }
    .btn-submit:hover { background: #229954; }
    .btn-grade, .btn-primary-action { background: #16a085; color: white; padding: 10px 20px; border-radius: 5px; text-decoration: none; font-size: 14px; font-weight: 500; transition: background 0.2s; display: inline-block; border: none; }
    .btn-grade:hover, .btn-primary-action:hover { background: #138f75; }
    .alert-success { background-color: #d4edda; color: #155724; border: 1px solid #c3e6cb; padding: 15px; border-radius: 5px; margin-bottom: 20px; }
    
    .mapeh-cell { display: grid; grid-template-columns: 45px 1fr; gap: 4px; align-items: center; }
    .mapeh-cell label { font-size: 11px; text-align: right; font-weight: 500; color: #333; }
    .mapeh-cell input { width: 50px; height: 26px; text-align: center; border: 1px solid #bbb; border-radius: 4px; font-size: 13px; padding: 2px; background: #fff; transition: all 0.2s ease-in-out; }
    .mapeh-cell input:focus { outline: none; border-color: #3a8ef6; box-shadow: 0 0 3px #3a8ef6; }
    .btn-disabled { background: #bdc3c7; color: #fff; cursor: not-allowed; pointer-events: none; }

    /* ------------------------------------------------ */
    /* RESPONSIVE MEDIA QUERIES                         */
    /* ------------------------------------------------ */

    @media (max-width: 768px) {
        /* HEADER: Save space */
        .header { padding: 0 15px; }
        .school-name { display: none; }
        .user-info { display: none; } /* Hide text info, keep avatar */
        
        /* SIDEBAR: Force collapsed "Icon Mode" */
        .sidebar { width: 65px; }
        .sidebar .menu-text { display: none; }
        .sidebar .menu-icon { margin-right: 0; }
        
        /* MAIN CONTENT: Adjust margin for collapsed sidebar */
        .main-content { margin-left: 65px; padding: 15px; }
        
        /* CONTENT HEADER: Stack elements vertically */
        .content-header { 
            flex-direction: column; 
            align-items: flex-start;
            gap: 15px; 
        }
        
        /* SCROLLING: Handle table overflow safely */
        .content-body { overflow-x: auto; }
        
        /* TABLE: Minimum width to prevent MAPEH cells from crushing */
        .grades-table { min-width: 800px; } 

        /* BUTTONS: Stack vertically for easier access */
        .form-actions { display: flex; flex-direction: column; gap: 10px; }
        .btn-submit { margin-left: 0; }
        .btn { width: 100%; text-align: center; }
    }
</style>
</head>
<body>
<div class="header">
    <div class="header-left">
        <div class="school-logo"><img src="../includes/assets/logo.png" alt="School Logo" class="logo-image"></div>
        <div class="school-name">DEL REMEDIO</div>
    </div>
    <div class="header-right">
        <div class="user-info">
            <div class="user-name"><?php echo htmlspecialchars($_SESSION['first_name'] . ' ' . $_SESSION['last_name']); ?></div>
            <div class="user-role">Teacher</div>
        </div>
        <div class="user-avatar" onclick="window.location.href='profile.php'">
            <?php $username = $_SESSION['last_name']; echo strtoupper(substr($username, 0, 1)); ?>
        </div>
    </div>
</div>

<div id="sidebar" class="sidebar">
        <button class="sidebar-toggle" onclick="toggleSidebar()">☰</button>
        <nav class="sidebar-menu">
      <?php foreach($menuItems as $item): ?>
        <a href="<?= $item['link'] ?>" class="menu-item <?= ($currentPage==$item['link'])?'active':'' ?>">
          <span class="menu-icon"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><?= $item['icon_svg'] ?></svg></span>
          <span class="menu-text"><?= $item['label'] ?></span>
        </a>
      <?php endforeach; ?>
        </nav>
        <div class="logout-section">
            <a href="../logout.php" class="logout-btn"><span class="menu-icon"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg></span><span class="menu-text">Logout</span></a>
        </div>
    </div>

<div class="main-content">
    <div class="content-header">
        <div class="header-info">
            <div class="breadcrumb">
                <a href="my_sections.php">Grade Levels</a> / 
                <a href="view_grade.php?grade_id=<?= $grade_id ?>&school_year=<?= $current_school_year ?>"><?= htmlspecialchars($grade_name) ?></a> / 
                <a href="view_students.php?section_id=<?= $section_id ?>&subject_id=<?= $subject_id ?>&school_year=<?= $current_school_year ?>"><?= htmlspecialchars($section_name) ?></a> / 
                <b>Input Grades</b>
            </div>
            <h2>Grade Input Sheet</h2>
            <p>Subject: <strong><?= htmlspecialchars($subject_name) ?></strong></p>
            <?php if($is_archived_view): ?>
                <p style="color: #e67e22; font-weight:bold; margin-top: 10px;">🔒 READ-ONLY: Viewing Archived Grades for <?= $current_school_year ?></p>
            <?php endif; ?>
        </div>
        <div class="header-actions">
            <button onclick="printStudentList()" class="btn-primary-action" style="margin-right:10px;">🖨️ Print Grade Sheet</button>
        </div>
    </div>

    <div class="content-body">
        <?php if ($alert_message): ?>
            <div class="alert-success"><?= $alert_message ?></div>
        <?php endif; ?>

        <?php if (empty($students)): ?>
            <div class="empty-state">
                <p>No students found in this section for the school year <?= $current_school_year ?>.</p>
            </div>
        <?php else: ?>
            <form method="post">
                <table class="grades-table">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Student</th>
                            <?php foreach(['1st','2nd','3rd','4th'] as $q): ?>
                                <th><?= $q ?> Quarter</th>
                            <?php endforeach; ?>
                            <th>Average</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php 
                    $quarters = ['1st','2nd','3rd','4th'];
                    $i = 1; 
                    foreach ($students as $s): 
                        $grades_for_avg = [];
                    ?>
                    <tr>
                        <td><?= $i++ ?></td>
                        <td>
                            <div class="student-name"><?= htmlspecialchars($s['last_name'].', '.$s['first_name']) ?></div>
                            <div class="student-id"><?= htmlspecialchars($s['student_identifier']) ?></div>
                        </td>

                        <?php foreach ($quarters as $q): ?>
                        <td style="text-align:center;">
                    <?php 
                        // Determine base disabled state (Archive or Approved/Pending)
                        $base_disabled = $is_archived_view ? 'disabled' : '';

                        if($is_mapeh): 
                            // --- MAPEH COMPONENTS ---
                            echo '<div class="mapeh-cell">';
                            $component_grades = [];
                            foreach($component_names as $comp):
                                $comp_id = $component_ids[$comp];
                                $grade_val = $existing_grades[$s['id']][$q][$comp_id]['grade'] ?? '';
                                $status = $existing_grades[$s['id']][$q][$comp_id]['status'] ?? 'draft';
                                $disabled = (in_array($status, ['pending','approved']) || $is_archived_view) ? 'disabled' : '';
                                if($grade_val !== '') $component_grades[$comp] = floatval($grade_val);
                            ?>
                                <label><?= $comp ?></label>
                                <input type="number" step="0.01" min="0" max="100"
                                    name="grades[<?= $s['id'] ?>][<?= $q ?>][<?= $comp ?>]"
                                    value="<?= htmlspecialchars($grade_val) ?>" <?= $disabled ?>>
                            <?php endforeach; 
                            echo '</div>';

                            // Display MAPEH average beside component inputs
                            $parent_row = $existing_grades[$s['id']][$q][$mapeh_parent_id] ?? null;
                            if($parent_row && $parent_row['grade'] !== null && $parent_row['grade'] !== '') {
                                $mapeh_avg = round(floatval($parent_row['grade']), 2);
                                echo "<div style='margin-top:5px; font-weight:bold; color:#16a085;'>MAPEH: $mapeh_avg</div>";
                                $grades_for_avg[$q] = $mapeh_avg; // store for final average
                            } else {
                                $grades_for_avg[$q] = null;
                            }
                        ?>
                    <?php else: 
                        // --- REGULAR SUBJECT ---
                        $grade_val = $existing_grades[$s['id']][$q][$subject_id]['grade'] ?? '';
                        $status = $existing_grades[$s['id']][$q][$subject_id]['status'] ?? 'draft';
                        $disabled = (in_array($status, ['pending','approved']) || $is_archived_view) ? 'disabled' : '';
                        $grades_for_avg[$q] = ($grade_val !== '') ? floatval($grade_val) : null;
                    ?>
                        <input type="number" step="0.01" min="0" max="100"
                            name="grades[<?= $s['id'] ?>][<?= $q ?>]"
                            value="<?= htmlspecialchars($grade_val) ?>" <?= $disabled ?>>
                    <?php endif; ?>
                </td>

                    <?php endforeach; ?>
                    <td>
                        <?php 
                        $valid_grades = array_filter($grades_for_avg, fn($g) => $g !== null);
                        if(count($valid_grades) === 4){
                            $avg = round(array_sum($valid_grades) / 4, 2);
                            $class = $avg >= 75 ? 'avg-passed' : 'avg-failed';
                            echo "<span class='$class'>$avg</span>";
                        } else {
                            echo "-";
                        }
                        ?>
                    </td>
                    </tr>
                    <?php endforeach; ?>

                    </tbody>
                </table>

                <div class="form-actions">
                    <?php if (!$is_archived_view): ?>
                        <button type="submit" name="save_grades" value="draft" class="btn btn-draft">Save as Draft</button>
                        <button type="submit" name="save_grades" value="submit" class="btn btn-submit">Submit Final Grades</button>
                    <?php else: ?>
                        <button type="button" class="btn btn-disabled">🔒 Grades are locked for <?= $current_school_year ?></button>
                    <?php endif; ?>
                </div>
            </form>
        <?php endif; ?>
    </div>
</div>

<script>
    const sidebar = document.getElementById('sidebar');
    function toggleSidebar() {
        sidebar.classList.toggle('collapsed');
        const isCollapsed = sidebar.classList.contains('collapsed');
        localStorage.setItem('sidebarCollapsed', isCollapsed);
    }
    (function() {
        const savedState = localStorage.getItem('sidebarCollapsed');
        if (savedState === 'true') {
            sidebar.classList.add('collapsed');
        }
    })();

function printStudentList() {
    const printWindow = window.open('', '', 'width=900,height=700');
    const grade = "<?= htmlspecialchars($grade_name) ?>";
    const section = "<?= htmlspecialchars($section_name) ?>";
    const subject = "<?= htmlspecialchars($subject_name ?? 'N/A') ?>";
    const year = "<?= htmlspecialchars($current_school_year) ?>";

    // Get table content (excluding final average column which is calculated via PHP)
    let table = document.querySelector('.grades-table');
    let tableHTML = table.outerHTML;

    // Create printable HTML
    printWindow.document.write(`
        <html>
        <head>
            <title>Grade Sheet - ${section} (${year})</title>
            <style>
                body { font-family: Arial, sans-serif; margin: 40px; }
                h1 { font-size: 22px; text-align: center; }
                h3 { font-size: 16px; color: #2c3e50; margin-bottom: 25px; }
                table { width: 100%; border-collapse: collapse; margin-top: 15px; }
                th, td { border: 1px solid #ccc; padding: 10px; text-align: center; font-size: 14px; }
                th { background: #f0f0f0; font-size: 13px; }
                .mapeh-cell, .student-id, .avg-passed, .avg-failed { display: none !important; } /* Hide dynamic elements */
                /* Ensure all text content is visible for printing */
                input[type="number"] { border: none !important; width: 100%; text-align: center; font-weight: bold; }
            </style>
        </head>
        <body>
            <h1>DEL REMEDIO Grade Sheet</h1>
            <h2>${grade} - ${section}</h2>
            <h3>Subject: ${subject} (${year})</h3>
            ${tableHTML}
        </body>
        </html>
    `);

    printWindow.document.close();
    printWindow.focus();
    printWindow.print();
}
</script>
</body>
</html>