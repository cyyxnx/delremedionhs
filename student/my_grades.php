<?php
session_start();
include("../config/db.php");

// SESSION CHECK
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'student' || !isset($_SESSION['user_id'])) {
    die("⚠ You are not logged in as a student.");
}

$user_id = $_SESSION['user_id'];
$currentPage = 'my_grades.php';

// ============ 1. ARCHIVE LOGIC (FIXED) ============

// 1. Fetch Active Year from Database
$settings_query = $conn->query("SELECT current_school_year FROM system_settings WHERE id = 1");
$settings = $settings_query->fetch_assoc();
$active_school_year = $settings['current_school_year'] ?? '2025-2026';

// 2. Handle Year Switching
if (isset($_GET['school_year'])) {
    $current_school_year = $_GET['school_year'];
} elseif (isset($_SESSION['student_school_year_grades'])) {
    $current_school_year = $_SESSION['student_school_year_grades'];
} else {
    $current_school_year = $active_school_year;
}

// Save to session to persist selection
$_SESSION['student_school_year_grades'] = $current_school_year;

// 3. Determine Archive View
$is_archived_view = ($current_school_year !== $active_school_year);

// =========================================================================

// STEP 2: GET STUDENT INFO
// We fetch the Primary ID (for grade linking) and Current Section (for active view)
$student_res = mysqli_query($conn, "
    SELECT 
        id AS primary_id, 
        student_id AS school_id, 
        first_name, 
        last_name, 
        section_id 
    FROM students 
    WHERE user_id='$user_id'
");

$student_row = mysqli_fetch_assoc($student_res);
$student_primary_id = $student_row['primary_id'] ?? 0;
$student_school_id = $student_row['school_id'] ?? 'N/A';
$current_enrolled_section_id = $student_row['section_id'] ?? 0;
$fullName = htmlspecialchars($student_row['first_name'] . ' ' . $student_row['last_name']);

// --- Fetch Historical Years for Dropdown ---
$available_years = [];
$year_q = mysqli_query($conn, "SELECT DISTINCT school_year FROM grades WHERE student_id = '$student_primary_id' ORDER BY school_year DESC");

while($yr = mysqli_fetch_assoc($year_q)){
    $available_years[] = $yr['school_year'];
}
if (!in_array($active_school_year, $available_years)) {
    array_unshift($available_years, $active_school_year);
}
$available_years = array_unique($available_years);

// =========================================================================

// STEP 3: DETERMINE TARGET SECTION FOR THE SELECTED YEAR
// This is the fix. We cannot always use the current section ID.

$query_section_id = 0;

if ($is_archived_view) {
    // ARCHIVE VIEW: Look up what section the student was in *that year* based on grade history
    // We assume 'grades' table has 'section_name' stored. If not, we rely on joins.
    // Querying for section name in grades history:
    $hist_q = mysqli_query($conn, "SELECT DISTINCT section_name FROM grades WHERE student_id = '$student_primary_id' AND school_year = '$current_school_year' LIMIT 1");
    
    if ($hist_row = mysqli_fetch_assoc($hist_q)) {
        $hist_section_name = mysqli_real_escape_string($conn, $hist_row['section_name']);
        // Resolve Name back to ID to use in teacher_assignments query
        $sec_id_q = mysqli_query($conn, "SELECT id FROM sections WHERE name = '$hist_section_name'");
        if ($sec_id_row = mysqli_fetch_assoc($sec_id_q)) {
            $query_section_id = $sec_id_row['id'];
        }
    }
} else {
    // ACTIVE VIEW: Use the student's currently enrolled section
    $query_section_id = $current_enrolled_section_id;
}

// Get Section Name for Display
$section_name = "N/A";
if ($query_section_id > 0) {
    $sec_res = mysqli_query($conn, "SELECT name FROM sections WHERE id='$query_section_id'");
    $sec_row = mysqli_fetch_assoc($sec_res);
    $section_name = $sec_row['name'] ?? "N/A";
}

// =========================================================================

// STEP 4: FETCH GRADES & SUBJECTS
// Note: We use $query_section_id here, NOT the static student section

$subjects = [];

if ($query_section_id > 0) {
    $query = "
        SELECT 
            subj.id AS subject_id,
            subj.name AS subject_name,
            subj.parent_subject_id,
            MAX(CASE WHEN g.quarter='1st' THEN g.grade END) AS q1,
            MAX(CASE WHEN g.quarter='2nd' THEN g.grade END) AS q2,
            MAX(CASE WHEN g.quarter='3rd' THEN g.grade END) AS q3,
            MAX(CASE WHEN g.quarter='4th' THEN g.grade END) AS q4
        FROM teacher_assignments ta
        INNER JOIN subjects subj ON ta.subject_id = subj.id
        LEFT JOIN grades g 
            ON g.subject_id = subj.id 
            AND g.student_id = '$student_primary_id' 
            AND g.posted = 1
            AND g.school_year = '$current_school_year'
        WHERE ta.section_id = '$query_section_id'
        AND ta.school_year = '$current_school_year'
        GROUP BY subj.id
        ORDER BY 
            CASE WHEN subj.parent_subject_id IS NULL THEN subj.id ELSE subj.parent_subject_id END,
            subj.parent_subject_id IS NOT NULL,
            subj.name
    ";
    $result = mysqli_query($conn, $query);

    if ($result && mysqli_num_rows($result) > 0) {
        while ($row = mysqli_fetch_assoc($result)) {
            $subjects[$row['subject_id']] = $row;
        }
    }
}

// --- HELPER: Get Grade Analysis (Status & Descriptor) ---
function getGradeAnalysis($grade) {
    if ($grade >= 90) return ['status' => 'Passed', 'descriptor' => 'Outstanding'];
    if ($grade >= 85) return ['status' => 'Passed', 'descriptor' => 'Very Satisfactory'];
    if ($grade >= 80) return ['status' => 'Passed', 'descriptor' => 'Satisfactory'];
    if ($grade >= 75) return ['status' => 'Passed', 'descriptor' => 'Fairly Satisfactory'];
    return ['status' => 'Failed', 'descriptor' => 'Did Not Meet Expectations'];
}

// --- HELPER: Format Grade ---
function formatGrade($grade) {
    return is_numeric($grade) ? round($grade) : '';
}

// --- LOGIC: Calculate Parent Grades (e.g. MAPEH) from Children ---
foreach ($subjects as $id => &$subj) {
    if ($subj['parent_subject_id'] === NULL) { // Parent
        $children = array_filter($subjects, fn($c) => $c['parent_subject_id'] == $id);
        
        if (!empty($children)) {
            foreach (['q1', 'q2', 'q3', 'q4'] as $q) {
                $sum = 0; $count = 0;
                foreach ($children as $child) {
                    if (is_numeric($child[$q])) {
                        $sum += $child[$q];
                        $count++;
                    }
                }
                $subj[$q] = ($count > 0) ? round($sum / $count) : null;
            }
        }
    }
}
unset($subj); // Break reference

// --- LOGIC: Calculate Final Ratings & Analysis ---
foreach ($subjects as $id => &$subj) {
    $subj['final_rating'] = '';
    $subj['status'] = '';
    $subj['descriptor'] = '';

    if (is_numeric($subj['q1']) && is_numeric($subj['q2']) && is_numeric($subj['q3']) && is_numeric($subj['q4'])) {
        $average = round(($subj['q1'] + $subj['q2'] + $subj['q3'] + $subj['q4']) / 4);
        $subj['final_rating'] = $average;
        
        $analysis = getGradeAnalysis($average);
        $subj['status'] = $analysis['status'];
        $subj['descriptor'] = $analysis['descriptor'];
    }
}
unset($subj);

// --- LOGIC: Calculate General Averages ---
$quarterly_totals = ['q1'=>0, 'q2'=>0, 'q3'=>0, 'q4'=>0, 'final'=>0];
$quarterly_counts = ['q1'=>0, 'q2'=>0, 'q3'=>0, 'q4'=>0, 'final'=>0];
$all_subjects_complete = true;

foreach ($subjects as $subj) {
    if ($subj['parent_subject_id'] === NULL) {
        foreach (['q1', 'q2', 'q3', 'q4'] as $q) {
            if (is_numeric($subj[$q])) {
                $quarterly_totals[$q] += $subj[$q];
                $quarterly_counts[$q]++;
            }
        }
        if ($subj['final_rating'] !== '') {
            $quarterly_totals['final'] += $subj['final_rating'];
            $quarterly_counts['final']++;
        } else {
            $all_subjects_complete = false;
        }
    }
}

$gen_avg_q1 = ($quarterly_counts['q1'] > 0) ? round($quarterly_totals['q1'] / $quarterly_counts['q1']) : '';
$gen_avg_q2 = ($quarterly_counts['q2'] > 0) ? round($quarterly_totals['q2'] / $quarterly_counts['q2']) : '';
$gen_avg_q3 = ($quarterly_counts['q3'] > 0) ? round($quarterly_totals['q3'] / $quarterly_counts['q3']) : '';
$gen_avg_q4 = ($quarterly_counts['q4'] > 0) ? round($quarterly_totals['q4'] / $quarterly_counts['q4']) : '';

$gen_avg_final = '';
$gen_status = '';
$gen_descriptor = '';

if ($all_subjects_complete && $quarterly_counts['final'] > 0) {
    $gen_avg_final = round($quarterly_totals['final'] / $quarterly_counts['final']);
    $analysis = getGradeAnalysis($gen_avg_final);
    $gen_status = $analysis['status'];
    $gen_descriptor = $analysis['descriptor'];
}

// --- RENDER HELPERS ---
function renderRemarksCell($status, $descriptor) {
    if (empty($status)) return '';
    $color = ($status == 'Failed') ? '#e74c3c' : '#16a085';
    return '
        <div class="remarks-cell">
            <div style="color:'.$color.'; font-weight:700; font-size:14px; line-height:1.2;">'.$status.'</div>
            <div style="color:'.$color.'; font-size:11px; font-weight:400;">'.$descriptor.'</div>
        </div>
    ';
}

$menuItems = [
     ['icon_svg' => '<path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/>', 'label' => 'Dashboard', 'link' => 'dashboard.php'],
     ['icon_svg' => '<path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20v-2a2 2 0 0 0-2-2H6.5A2.5 2.5 0 0 1 4 10.5v-8A2.5 2.5 0 0 1 6.5 0H20a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6.5A2.5 2.5 0 0 1 4 15.5Z"/><path d="m14 13-3-3-3 3"/>', 'label' => 'My Subjects', 'link' => 'my_subjects.php'],
     ['icon_svg' => '<path d="M16 20V4a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/><rect width="20" height="14" x="2" y="6" rx="2"/>', 'label' => 'My Grades', 'link' => 'my_grades.php'],
     ['icon_svg' => '<path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>', 'label' => 'My Teachers', 'link' => 'my_teacher.php'],
];
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>My Grades</title>
    <style>
    /* [Existing CSS preserved] */
    * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Segoe UI', Roboto, Arial, sans-serif; }

    body { background: #f0f2f5; color: #1a1a1a; }

    .header {
        background: linear-gradient(135deg, #16a085 0%, #0e8c73 100%);
        padding: 0 20px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        height: 65px;
        box-shadow: 0 2px 8px rgba(0,0,0,0.1);
        position: fixed; top: 0; left: 0; right: 0; z-index: 1000;
    }

    .header-left { display: flex; align-items: center; gap: 15px; }
    .school-logo { width: 45px; height: 45px; background: white; border-radius: 50%; display: flex; align-items: center; justify-content: center; }
    .logo-image { width: 100%; height: 100%; object-fit: contain; }
    .school-name { color: white; font-size: 16px; font-weight: 600; letter-spacing: 0.5px; }
    .header-right { display: flex; align-items: center; gap: 15px; }
    .user-info { text-align: right; }
    .user-name { color: white; font-size: 14px; font-weight: 600; }
    .user-role { color: rgba(255,255,255,0.8); font-size: 12px; }
    .user-avatar { width: 40px; height: 40px; background: #3bc9b0; border-radius: 50%; display: flex; align-items: center; justify-content: center; color: white; font-weight: 600; font-size: 16px; cursor: pointer; }

    /* Sidebar */
    .sidebar { position: fixed; left: 0; top: 65px; bottom: 0; width: 250px; background: #2c3e50; transition: width 0.3s ease; overflow: hidden; z-index: 999; }
    .sidebar.collapsed { width: 65px; }
    .sidebar-toggle { background: #34495e; border: none; color: white; padding: 15px; width: 100%; cursor: pointer; font-size: 20px; text-align: left; }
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

    /* Main Content */
    .main-content {
        margin-left: 250px; margin-top: 65px; padding: 30px;
        transition: margin-left 0.3s ease; min-height: calc(100vh - 65px);
    }
    .sidebar.collapsed ~ .main-content { margin-left: 65px; }

    /* ADDED ARCHIVE STYLES */
    .content-header {
        background: white; padding: 25px; border-radius: 8px;
        box-shadow: 0 2px 4px rgba(0,0,0,0.05); margin-bottom: 25px;
        display: flex;
        justify-content: space-between; 
        align-items: flex-start;
    }
    .content-header-left h2 { margin-bottom: 8px; font-size: 24px; color: #2c3e50; }
    .content-header-left p { color: #7f8c8d; font-size: 14px; }
    .archive-warning { color: #e67e22; font-weight: bold; font-size: 14px; margin-top: 5px; }

    .year-selector-container { 
        text-align: right; 
        display: flex;
        gap: 10px;
        align-items: flex-end;
        flex-direction: column;
    }
    .year-selector-container label { font-size: 12px; font-weight: 600; color: #7f8c8d; display: block; margin-bottom: 4px; }
    .year-selector-container select { 
        padding: 8px 12px; 
        border-radius: 6px; 
        border: 1px solid #ddd; 
        font-weight: 600; 
        color: #2c3e50; 
        cursor: pointer;
        transition: border-color 0.2s;
    }
    .year-selector-container select:hover { border-color: #16a085; }

    /* PRINT BUTTON STYLES */
    .print-btn {
        background-color: #34495e;
        color: white;
        border: none;
        padding: 9px 15px;
        border-radius: 6px;
        font-weight: 600;
        cursor: pointer;
        display: flex;
        align-items: center;
        gap: 8px;
        transition: background 0.2s;
        font-size: 13px;
    }
    .print-btn:hover { background-color: #2c3e50; }
    .print-header-only { display: none; } /* Hidden by default */

    .content-body { background: white; padding: 25px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.05); }

    /* Table Styles with Vertical Lines */
    table { 
        width: 100%; 
        border-collapse: collapse; 
        margin-top: 15px; 
        border: 2px solid #bdc3c7; 
    }
    
    th, td { 
        padding: 14px; 
        text-align: center; 
        border: 1px solid #bdc3c7; /* Visible vertical/horizontal lines */
        vertical-align: middle;
    }
    
    th { 
        background: #f8f9fa; 
        font-size: 13px; 
        font-weight: 700; 
        color: #2c3e50; 
        text-transform: uppercase; 
    }
    
    td:first-child, th:first-child { text-align: left; }

    tr:hover { background: #f8f9fa; }
    .avg-row { font-weight: bold; background: #ecf0f1; border-top: 2px solid #7f8c8d; }

    /* Legend Styles */
    .legend-container {
        margin-top: 30px;
        background: white;
        padding: 20px;
        border-radius: 8px;
        box-shadow: 0 2px 4px rgba(0,0,0,0.05);
    }
    .legend-title { font-weight: 700; margin-bottom: 15px; color: #2c3e50; }
    .legend-table { width: 100%; max-width: 600px; font-size: 13px; border: none; }
    .legend-table th { background: #f8f9fa; color: #2c3e50; border: none; border-bottom: 1px solid #eee; text-align: left;}
    .legend-table td { border: none; border-bottom: 1px solid #eee; text-align: left; padding: 8px 14px;}

    /* ======================== */
    /* === PRINT MEDIA QUERY == */
    /* ======================== */
    @media print {
        /* 1. Hide UI Elements */
        .sidebar, .header, .year-selector-container, .print-btn, .sidebar-toggle, .logout-section {
            display: none !important;
        }

        /* 2. Hide the Screen Content Header to avoid duplicates */
        .content-header-left {
            display: none !important;
        }
        
        /* Reset Main Layout */
        .main-content { margin: 0 !important; padding: 0 !important; width: 100% !important; box-shadow: none !important; }
        .content-header, .content-body, .legend-container { box-shadow: none !important; border: none !important; padding: 10px 0 !important; }
        
        body { background: white !important; color: black !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; font-family: Arial, sans-serif !important; }

        /* 3. Show Special Print Header */
        .print-header-only {
            display: block !important;
            text-align: center;
            margin-bottom: 10px;
        }
        .print-header-only h1 { font-size: 25px; margin: 0; text-transform: uppercase; font-weight: bold; color: #000; }
        .print-header-only p { font-size: 16px; margin: 3px 0; color: #000; }
        .print-header-divider { border-bottom: 2px solid #000; margin: 10px 0 15px 0; width: 100%; }
        
        /* 4. Large Name and Section */
        .print-student-info {
            text-align: left;
            font-size: 30px !important; /* Made Larger */
            font-weight: bold !important; 
            margin-bottom: 15px;
            color: #000;
            line-height: 1.5;
        }

        .print-student-info p {
            font-size: 20px;
        }

        /* Adjust Table for Print */
        table { border: 1px solid #000 !important; font-size: 12px; width: 100%; margin-top: 10px; border-collapse: collapse; }
        th, td { border: 1px solid #000 !important; color: #000 !important; padding: 6px 8px !important; text-align: center; }
        th { background-color: #acacac4f !important; font-weight: bold; text-transform: uppercase; }
        td:first-child, th:first-child { text-align: left; }
        .avg-row { border-top: 2px solid #000 !important; background: #acacac4f !important; }
        .remarks-cell div { color: #000 !important; } 

        .archive-warning { display: none !important; }
        .legend-container { margin-top: 20px; padding: 0; }
        .legend-table th, .legend-table td { border: none !important; border-bottom: 1px solid #ccc !important; padding: 4px; }
        .legend-title { font-size: 14px; margin-bottom: 10px; text-decoration: underline; }
    }

    /* ------------------------------------------------ */
    /* RESPONSIVE MEDIA QUERIES (Screen Only)           */
    /* ------------------------------------------------ */

    @media screen and (max-width: 768px) {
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
        
        .year-selector-container {
            flex-direction: row; /* Keep select and button side-by-side or stack? */
            width: 100%;
            justify-content: flex-start;
            align-items: center;
        }
        
        /* SCROLLING: Handle table overflow safely */
        .content-body, .legend-container { overflow-x: auto; }
        
        /* Ensure table retains structure when scrolling */
        table { min-width: 600px; font-size: 13px; }
        th, td { padding: 10px; }
    }
</style>
</head>
<body>

<div class="header">
    <div class="header-left">
        <div class="school-logo">
            <img src="../includes/assets/logo.png" alt="School Logo" class="logo-image">
        </div>
        <div class="school-name">DEL REMEDIO</div>
    </div>
    <div class="header-right">
        <div class="user-info">
            <div class="user-name"><?= $fullName; ?></div>
            <div class="user-role">Student</div>
        </div>
        <div class="user-avatar" onclick="window.location.href='profile.php'">
            <?= strtoupper(substr($student_row['first_name'] ?? 'S', 0, 1)); ?>
        </div>
    </div>
</div>

<div class="sidebar" id="sidebar">
    <button class="sidebar-toggle" onclick="toggleSidebar()">☰</button>
    <nav class="sidebar-menu">
        <?php foreach ($menuItems as $item): ?>
            <a href="<?= $item['link'] ?>" class="menu-item <?= ($currentPage == $item['link'] ? 'active' : '') ?>">
                <span class="menu-icon"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><?= $item['icon_svg'] ?></svg></span>
                <span class="menu-text"><?= $item['label'] ?></span>
            </a>
        <?php endforeach; ?>
    </nav>
    <div class="logout-section">
        <a href="../logout.php" class="logout-btn">
            <span class="menu-icon"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg></span>
            <span class="menu-text">Logout</span>
        </a>
    </div>
</div>

<div class="main-content">
    
    <div class="print-header-only">
        <h1>DEL REMEDIO NATIONAL HIGH SCHOOL</h1>
        <p>Student Grade Record</p>
        <p><strong>SY:</strong> <?= $current_school_year ?></p>
        
        <div class="print-header-divider"></div>
        
        <div class="print-student-info">
            <p>Name: <?= $fullName ?> (<?= $student_school_id ?>)</p>
            <p>Section: <?= $section_name ?></p>
        </div>
    </div>
    <div class="content-header">
        <div class="content-header-left">
            <h2>My Grades</h2>
            <p>Section: <?= htmlspecialchars($section_name) ?></p>
            <?php if($is_archived_view): ?>
                <p class="archive-warning">⚠️ Viewing Archived Records from <?= $current_school_year ?>.</p>
            <?php endif; ?>
        </div>
        <div class="year-selector-container">
            <button class="print-btn" onclick="window.print()">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <polyline points="6 9 6 2 18 2 18 9"></polyline>
                    <path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"></path>
                    <rect x="6" y="14" width="12" height="8"></rect>
                </svg>
                Print Grades
            </button>

            <form method="GET" action="my_grades.php" style="margin-top:5px;">
                <select name="school_year" onchange="this.form.submit()">
                    <?php foreach($available_years as $year): ?>
                        <option value="<?= $year ?>" <?= $current_school_year == $year ? 'selected' : '' ?>>
                            <?= $year ?> <?= $year == $active_school_year ? '(Active)' : '' ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </form>
        </div>
    </div>

    <div class="content-body">
        <?php if (!empty($subjects)): ?>
        <table>
            <thead>
                <tr>
                    <th style="width: 30%;">Learning Areas</th>
                    <th>Quarter 1</th>
                    <th>Quarter 2</th>
                    <th>Quarter 3</th>
                    <th>Quarter 4</th>
                    <th>Final Rating</th>
                    <th>Remarks</th>
                </tr>
            </thead>
            <tbody>
            <?php
            foreach ($subjects as $subj):
                if ($subj['parent_subject_id'] === NULL):

                $child_order = ['Music','Arts','PE','Health'];
                $children = array_filter($subjects, fn($c) => $c['parent_subject_id'] == $subj['subject_id']);

                if ($subj['subject_name'] === 'MAPEH') {
                    usort($children, function($a, $b) use ($child_order) {
                        $posA = array_search($a['subject_name'], $child_order);
                        $posB = array_search($b['subject_name'], $child_order);
                        if ($posA === false) $posA = 999;
                        if ($posB === false) $posB = 999;
                        return $posA - $posB;
                    });
                }
                $parent_display_name = $subj['subject_name'];
            ?>
            <tr>
                <td style="font-weight:500; background-color: #fafafa;"><?= htmlspecialchars($parent_display_name) ?></td>
                <td><?= formatGrade($subj['q1']) ?></td>
                <td><?= formatGrade($subj['q2']) ?></td>
                <td><?= formatGrade($subj['q3']) ?></td>
                <td><?= formatGrade($subj['q4']) ?></td>
                <td style="font-weight:600;"><?= formatGrade($subj['final_rating']) ?></td>
                <td><?= renderRemarksCell($subj['status'], $subj['descriptor']) ?></td>
            </tr>

            <?php foreach ($children as $child): ?>
            <tr>
                <td style="padding-left:40px; color:#555;"><?= htmlspecialchars($child['subject_name']) ?></td>
                <td><?= formatGrade($child['q1']) ?></td>
                <td><?= formatGrade($child['q2']) ?></td>
                <td><?= formatGrade($child['q3']) ?></td>
                <td><?= formatGrade($child['q4']) ?></td>
                <td><?= formatGrade($child['final_rating']) ?></td>
                <td><?= renderRemarksCell($child['status'], $child['descriptor']) ?></td>
            </tr>
            <?php endforeach; ?>

            <?php
                endif;
            endforeach;
            ?>

            <tr class="avg-row">
                <td style="text-align: left;">General Average</td>
                <td><?= formatGrade($gen_avg_q1) ?></td>
                <td><?= formatGrade($gen_avg_q2) ?></td>
                <td><?= formatGrade($gen_avg_q3) ?></td>
                <td><?= formatGrade($gen_avg_q4) ?></td>
                <td><?= formatGrade($gen_avg_final) ?></td>
                <td><?= renderRemarksCell($gen_status, $gen_descriptor) ?></td>
            </tr>
            </tbody>
        </table>
        <?php else: ?>
             <div class="no-data" style="text-align: center; padding: 40px; color: #7f8c8d;">
                No grades found for the <?= $current_school_year ?> academic year.
            </div>
        <?php endif; ?>

    </div>

    <div class="legend-container">
        <div class="legend-title">Grading Scale & Descriptions</div>
        <table class="legend-table">
            <thead>
                <tr>
                    <th>Descriptions</th>
                    <th>Grading Scale</th>
                    <th>Remarks</th>
                </tr>
            </thead>
            <tbody>
                <tr><td>Outstanding</td><td>90 - 100</td><td>Passed</td></tr>
                <tr><td>Very Satisfactory</td><td>85 - 89</td><td>Passed</td></tr>
                <tr><td>Satisfactory</td><td>80 - 84</td><td>Passed</td></tr>
                <tr><td>Fairly Satisfactory</td><td>75 - 79</td><td>Passed</td></tr>
                <tr><td style="color:red;">Did Not Meet Expectations</td><td>Below 75</td><td style="color:red;">Failed</td></tr>
            </tbody>
        </table>
    </div>

</div>

<script>
    const sidebar = document.getElementById('sidebar');
    function toggleSidebar() {
        sidebar.classList.toggle('collapsed');
        localStorage.setItem('sidebarCollapsed', sidebar.classList.contains('collapsed'));
    }
    (function() {
        if (localStorage.getItem('sidebarCollapsed') === 'true') {
            sidebar.classList.add('collapsed');
        }
    })();
</script>

</body>
</html>