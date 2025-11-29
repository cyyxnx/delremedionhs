<?php
session_start();
include("../config/db.php");
include "../includes/admin_log.php";

// Restrict access to admin only
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header("Location: ../login.php");
    exit;
}

if (!isset($_SESSION['username'])) {
    $_SESSION['username'] = 'Admin';
}

// ============ 1. ARCHIVE LOGIC (DYNAMIC FIX) ============

// A. Fetch Active Year from Database
$settings_query = $conn->query("SELECT current_school_year FROM system_settings WHERE id = 1");
$settings = $settings_query->fetch_assoc();
$active_school_year = $settings['current_school_year'] ?? '2025-2026';

// B. Handle Year Switching
if (isset($_GET['school_year'])) {
    $current_school_year = $_GET['school_year'];
} elseif (isset($_SESSION['school_year'])) {
    $current_school_year = $_SESSION['school_year'];
} else {
    $current_school_year = $active_school_year;
}

// C. Determine Archive View
// If the year being viewed DOES NOT MATCH the active year in DB, it's an archive.
$is_archived_view = ($current_school_year !== $active_school_year);

$alert_message = '';
$alert_type = '';

// --- GET FILTERS ---
$quarter = isset($_GET['quarter']) ? $_GET['quarter'] : '1st';
$selected_grade_id = isset($_GET['grade_id']) ? intval($_GET['grade_id']) : 0;
$selected_section_id = isset($_GET['section_id']) ? intval($_GET['section_id']) : 0;

// =========================================================
// 2. AJAX HANDLER: FETCH GRADES FOR MODAL
// =========================================================
if (isset($_GET['ajax_fetch_grades'])) {
    $section_id = intval($_GET['section_id']);
    $subject_id = intval($_GET['subject_id']);
    $q_fetch = $_GET['quarter'];
    
    // We need the Section Name to query the history correctly (since grades stores Names)
    $sec_name_query = $conn->query("SELECT name FROM sections WHERE id = $section_id");
    $sec_name_row = $sec_name_query->fetch_assoc();
    $section_name_str = $sec_name_row['name'] ?? '';

    if (!$is_archived_view) {
        // --- ACTIVE VIEW: Get current students in this section ---
        $query = "
            SELECT 
                s.id AS student_id, 
                s.first_name, 
                s.last_name, 
                g.grade, 
                g.status 
            FROM students s
            LEFT JOIN grades g ON g.student_id = s.id 
                AND g.subject_id = ? 
                AND g.quarter = ?
                AND g.school_year = ? 
            WHERE s.section_id = ?
            ORDER BY s.last_name ASC
        ";
        $stmt = $conn->prepare($query);
        $stmt->bind_param("issi", $subject_id, $q_fetch, $current_school_year, $section_id);
    } else {
        // --- ARCHIVE VIEW: Get students from HISTORY (grades table) ---
        // We look for grades that match the School Year, Quarter, Subject, and Section Name
        $query = "
            SELECT 
                s.id AS student_id, 
                s.first_name, 
                s.last_name, 
                g.grade, 
                g.status 
            FROM grades g
            JOIN students s ON g.student_id = s.id 
            WHERE g.subject_id = ? 
              AND g.quarter = ?
              AND g.school_year = ?
              AND g.section_name = ?
            ORDER BY s.last_name ASC
        ";
        $stmt = $conn->prepare($query);
        $stmt->bind_param("isss", $subject_id, $q_fetch, $current_school_year, $section_name_str);
    }

    $stmt->execute();
    $res = $stmt->get_result();

    $data = [];
    while ($row = $res->fetch_assoc()) {
        $data[] = $row;
    }
    
    echo json_encode($data);
    exit;
}

// =========================================================
// 3. FORM HANDLER: APPROVE GRADES
// =========================================================
if (isset($_POST['approve_subject_grades'])) {
    
    // SECURITY CHECK: STOP IF ARCHIVED
    if ($is_archived_view) {
        $alert_message = "Error: You cannot approve grades in an Archived School Year.";
        $alert_type = "danger";
    } else {
        $sec_id = intval($_POST['section_id']);
        $sub_id = intval($_POST['subject_id']);
        $q_post = $_POST['quarter'];

        // Only update grades for the CURRENT School Year
        $update = $conn->prepare("
            UPDATE grades g
            INNER JOIN students s ON g.student_id = s.id
            SET g.status='approved', g.posted=1
            WHERE s.section_id = ? 
              AND g.subject_id = ? 
              AND g.quarter = ? 
              AND g.status='pending'
              AND g.school_year = ?
        ");
        $update->bind_param("iiss", $sec_id, $sub_id, $q_post, $current_school_year);

        if ($update->execute()) {
            if ($update->affected_rows > 0) {
                $alert_message = "Successfully approved " . $update->affected_rows . " grades.";
                $alert_type = 'success';
                logAdminAction($_SESSION['username'], 'posted_grades', "Approved grades for Sec ID $sec_id, Subj ID $sub_id ($current_school_year)");
            } else {
                $alert_message = "No pending grades found to approve.";
                $alert_type = 'info';
            }
        } else {
            $alert_message = "Error: " . $update->error;
            $alert_type = 'danger';
        }
        
        // Keep filters active
        $quarter = $q_post;
        $selected_section_id = $sec_id;
        $get_gid = $conn->query("SELECT grade_level_id FROM sections WHERE id=$sec_id");
        if($g_row = $get_gid->fetch_assoc()) {
            $selected_grade_id = $g_row['grade_level_id'];
        }
    }
}

// =========================================================
// 4. FETCH DATA FOR UI
// =========================================================
$grade_levels_result = $conn->query("SELECT * FROM grade_levels ORDER BY id ASC");

$sections_result = null;
if ($selected_grade_id > 0) {
    $stmt_sec = $conn->prepare("SELECT * FROM sections WHERE grade_level_id = ? ORDER BY name ASC");
    $stmt_sec->bind_param("i", $selected_grade_id);
    $stmt_sec->execute();
    $sections_result = $stmt_sec->get_result();
}

// MAIN SUMMARY QUERY
$sections_summary = [];

if ($selected_section_id > 0) {
    
    // We filter the grades JOIN by the current school year
    $query = "
        SELECT
            sec.id AS section_id, sec.name AS section_name, g_lvl.name AS grade_level_name,
            sub.id AS subject_id, sub.name AS subject_name,
            
            -- Count Draft/Pending/Approved specifically for this school year
            SUM(CASE WHEN g.status='draft' THEN 1 ELSE 0 END) AS draft_count,
            SUM(CASE WHEN g.status='pending' THEN 1 ELSE 0 END) AS pending_count,
            SUM(CASE WHEN g.status='approved' THEN 1 ELSE 0 END) AS approved_count
            
        FROM sections sec
        JOIN grade_levels g_lvl ON sec.grade_level_id = g_lvl.id
        CROSS JOIN subjects sub
        LEFT JOIN students s ON s.section_id = sec.id
        LEFT JOIN grades g ON g.student_id = s.id 
             AND g.subject_id = sub.id 
             AND g.quarter = ? 
             AND g.school_year = ? -- Crucial: Filter by Year
        WHERE 
            sec.id = ? 
            AND sub.parent_subject_id IS NULL 
            AND (
                sec.is_special = 1
                OR 
                (sec.is_special = 0 AND sub.name NOT IN ('Farm Subject','Research'))
            )
        GROUP BY sec.id, sub.id
        ORDER BY sub.name ASC
    ";

    $stmt = $conn->prepare($query);
    $stmt->bind_param("ssi", $quarter, $current_school_year, $selected_section_id);
    $stmt->execute();
    $result = $stmt->get_result();

    // Get Student Count Logic
    $total_students = 0;
    if (!$is_archived_view) {
        // Active: Count from students table
        $count_res = $conn->query("SELECT COUNT(id) as count FROM students WHERE section_id = $selected_section_id");
        $total_students = $count_res->fetch_assoc()['count'];
    } else {
        // Archive: Count distinct students who have grades in this section for this year
        // First get section name
        $sn_q = $conn->query("SELECT name FROM sections WHERE id = $selected_section_id");
        $sn = $sn_q->fetch_assoc()['name'] ?? '';
        
        $count_res = $conn->prepare("SELECT COUNT(DISTINCT student_id) as count FROM grades WHERE section_name = ? AND school_year = ?");
        $count_res->bind_param("ss", $sn, $current_school_year);
        $count_res->execute();
        $total_students = $count_res->get_result()->fetch_assoc()['count'];
    }

    while ($row = $result->fetch_assoc()) {
        $key = $row['section_name'];
        if (!isset($sections_summary[$key])) {
            $sections_summary[$key] = [
                'section_id' => $row['section_id'],
                'grade_level' => $row['grade_level_name'],
                'total_students' => $total_students,
                'subjects' => []
            ];
        }
        $sections_summary[$key]['subjects'][] = $row;
    }
}

// Navigation
$currentPage = basename($_SERVER['PHP_SELF']);
$menuItems = [
    ['icon_svg'=>'<path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/>','label'=>'Dashboard','link'=>'dashboard.php'],
    ['icon_svg'=>'<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>','label'=>'Students','link'=>'students.php'],
    ['icon_svg'=>'<path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>','label'=>'Teachers','link'=>'teachers.php'],
    ['icon_svg'=>'<path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20v-2a2 2 0 0 0-2-2H6.5A2.5 2.5 0 0 1 4 10.5v-8A2.5 2.5 0 0 1 6.5 0H20a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6.5A2.5 2.5 0 0 1 4 15.5Z"/><path d="m14 13-3-3-3 3"/>','label'=>'Subjects','link'=>'subjects.php'],
    ['icon_svg'=>'<path d="m12 2-5.5 3v11l5.5 3 5.5-3V5z"/><path d="m17.5 5-11 6"/>','label'=>'Grade Levels','link'=>'grade_levels.php'],
    ['icon_svg'=>'<rect width="8" height="8" x="3" y="3" rx="2"/><path d="M7 13h10a2 2 0 0 0 2-2V7"/><path d="M17 7v10a2 2 0 0 1-2 2H7"/>','label'=>'Assignments','link'=>'assignments.php'],
    ['icon_svg'=>'<rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/>','label'=>'Sections','link'=>'sections.php'],
    ['icon_svg'=>'<path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="8.5" cy="7" r="4"/><polyline points="17 11 19 13 23 9"/>','label'=>'Advisory Class','link'=>'advisory.php'],
    ['icon_svg'=>'<path d="M4 4h16v16H4z"/><path d="M8 8h8v8H8z"/>','label'=>'Grades','link'=>'grades.php'],
    ['icon_svg'=>'<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"/>','label'=>'Settings','link'=>'settings.php'],
];
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Grades - Admin</title>
    <style>
    /* CORE STYLES */
    * { margin: 0; padding: 0; box-sizing: border-box; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif; }
    body { background-color: #f0f2f5; color: #1a1a1a; }
    
    /* HEADER */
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
    
    /* SIDEBAR */
    .sidebar { position: fixed; left: 0; top: 65px; bottom: 0; width: 250px; background: #2c3e50; transition: width 0.3s ease; overflow: hidden; z-index: 999; }
    .sidebar.collapsed { width: 65px; }
    .sidebar-toggle { background: #34495e; border: none; color: white; padding: 15px; width: 100%; cursor: pointer; font-size: 20px; text-align: left; transition: background 0.2s; }
    .sidebar-toggle:hover { background: #3d5a73; }
    .sidebar-menu { padding: 20px 0; max-height: calc(100vh - 130px); overflow-y: auto;}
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
    
    /* MAIN CONTENT */
    .main-content { margin-left: 250px; margin-top: 65px; padding: 30px; transition: margin-left 0.3s ease; min-height: calc(100vh - 65px); }
    .sidebar.collapsed ~ .main-content { margin-left: 65px; }
    
    .content-header { background: white; padding: 25px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.05); margin-bottom: 25px; }
    .content-header h2 { font-size: 24px; color: #2c3e50; margin-bottom: 8px; }
    .content-header p { color: #7f8c8d; font-size: 14px; }
    
    .content-body { background: white; padding: 25px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.05); }
    
    /* FILTERS */
    .filter-container {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
        gap: 20px;
        background: #f8f9fa;
        padding: 20px;
        border-radius: 8px;
        border: 1px solid #e9ecef;
        margin-bottom: 25px;
    }
    .filter-group label { display: block; font-weight: 600; color: #2c3e50; margin-bottom: 8px; font-size: 14px; }
    .big-select {
        width: 100%;
        padding: 12px;
        font-size: 16px;
        border: 1px solid #ced4da;
        border-radius: 6px;
        background-color: white;
        color: #495057;
        cursor: pointer;
        transition: border-color 0.2s;
    }
    .big-select:focus { border-color: #16a085; outline: none; }
    
    /* TABLES & SECTION HEADERS */
    .section-header { 
        background: #16a085; 
        color: white;
        padding: 15px 20px; 
        border-radius: 6px 6px 0 0; 
        font-size: 18px;
        font-weight: 600; 
        display: flex;
        justify-content: space-between;
    }
    .data-table { width: 100%; border-collapse: collapse; min-width: 600px; /* Forces table structure in scroll */ }
    .data-table th, .data-table td { padding: 15px 20px; text-align: left; border-bottom: 1px solid #e9ecef; vertical-align: middle; }
    .data-table th { background: #f8f9fa; color: #2c3e50; font-weight: 600; font-size: 14px; text-transform: uppercase; }
    .data-table tr:hover { background: #f8f9fa; }

    /* BUTTONS */
    .btn { padding: 8px 15px; border: none; border-radius: 5px; font-weight: 500; cursor: pointer; text-decoration: none; display: inline-block; text-align: center; font-size: 13px; transition: background 0.2s;}
    .btn-primary { background: #16a085; color: white; }
    .btn-primary:hover { background: #138f75; }
    .btn-view { background: #3498db; color: white; }
    .btn-view:hover { background: #2980b9; }
    .btn-disabled { background: #bdc3c7; color: #fff; cursor: not-allowed; pointer-events: none; }
    
    .status-posted { color: #16a085; font-weight: 600; }
    .status-submitted { color: #f39c12; font-weight: 600; }
    .status-not { color: #e74c3c; font-weight: 600; }
    
    .alert { padding: 15px; margin-bottom: 20px; border-radius: 5px; border: 1px solid transparent; }
    .alert-success { color: #155724; background-color: #d4edda; border-color: #c3e6cb; }
    .alert-danger { color: #721c24; background-color: #f8d7da; border-color: #f5c6cb; }
    .alert-info { color: #0c5460; background-color: #d1ecf1; border-color: #bee5eb; }

    .no-records { padding: 40px; text-align: center; color: #7f8c8d; font-size: 16px; background: #f8f9fa; border-radius: 8px; border: 1px dashed #ced4da;}

    /* MODAL STYLES */
    .modal-overlay { position: fixed; top: 0; left: 0; right: 0; bottom: 0; background: rgba(0,0,0,0.5); z-index: 1050; display: none; align-items: center; justify-content: center; }
    .modal-content { background: white; border-radius: 8px; box-shadow: 0 5px 15px rgba(0,0,0,0.3); width: 90%; max-width: 800px; max-height: 85vh; display: flex; flex-direction: column; }
    .modal-header { padding: 20px; border-bottom: 1px solid #e9ecef; display: flex; justify-content: space-between; align-items: center; }
    .modal-title { font-size: 18px; font-weight: 600; color: #2c3e50; }
    .modal-close { background: none; border: none; font-size: 24px; cursor: pointer; color: #7f8c8d; }
    .modal-body { padding: 20px; overflow-y: auto; }
    .modal-footer { padding: 20px; border-top: 1px solid #e9ecef; text-align: right; }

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

        /* SCROLLING: Handle table overflow safely */
        .content-body, .modal-body { overflow-x: auto; }
        
        /* FILTERS: Stack vertically */
        .filter-container { grid-template-columns: 1fr; gap: 10px; padding: 15px; }

        /* SECTION HEADER: Stack title and button */
        .section-header { flex-direction: column; gap: 10px; align-items: flex-start; }
        
        /* BUTTONS: Full width on mobile for better touch */
        .btn { width: 100%; margin-bottom: 5px; }
        /* Keep table buttons small/inline */
        .data-table .btn { width: auto; display: inline-block; margin-right: 5px; margin-bottom: 0; }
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
                <div class="user-name"><?= htmlspecialchars($_SESSION['username'] ?? 'Admin') ?></div>
                <div class="user-role">Administrator</div>
            </div>
            <div class="user-avatar"><?= strtoupper(substr($_SESSION['username'] ?? 'AD',0,2)) ?></div>
        </div>
    </div>
    <div id="sidebar" class="sidebar">
        <button class="sidebar-toggle" onclick="toggleSidebar()">☰</button>
        <nav class="sidebar-menu">
            <?php foreach ($menuItems as $item): ?>
                <a href="<?= $item['link'] ?>" class="menu-item <?= ($currentPage==$item['link'])?'active':'' ?>">
                    <span class="menu-icon"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><?= $item['icon_svg']; ?></svg></span>
                    <span class="menu-text"><?= $item['label'] ?></span>
                </a>
            <?php endforeach; ?>
        </nav>
        <div class="logout-section">
            <a href="../logout.php" class="logout-btn"><span class="menu-icon"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg></span><span class="menu-text">Logout</span></a>
        </div>
    </div>

    <main class="main-content">
        <div class="content-header" style="display:flex; justify-content:space-between; align-items:center;">
            <div>
                <h2>Manage Grades Posting</h2>
                <?php if($is_archived_view): ?>
                    <p style="color: #e67e22; font-weight:bold;">⚠️ Viewing Archived History: <?= $current_school_year ?></p>
                <?php else: ?>
                    <p>Select a Grade Level and Section to view and approve grades.</p>
                <?php endif; ?>
            </div>
            <div>
                <a href="dashboard.php" style="font-size:13px; color:#16a085; text-decoration:none; font-weight:600;">
                    Current Session: <?= $current_school_year ?> 
                    <?= $is_archived_view ? '🔒' : '✅' ?>
                </a>
            </div>
        </div>
        
        <?php if ($alert_message): ?>
            <div class="alert alert-<?= $alert_type ?>"><?= htmlspecialchars($alert_message) ?></div>
        <?php endif; ?>
        
        <div class="content-body">
            
            <form method="get" id="filterForm">
                <div class="filter-container">
                    <div class="filter-group">
                        <label for="quarter">1. Select Quarter</label>
                        <select name="quarter" id="quarter" class="big-select" onchange="this.form.submit()">
                            <option value="1st" <?= $quarter=='1st'?'selected':'' ?>>1st Quarter</option>
                            <option value="2nd" <?= $quarter=='2nd'?'selected':'' ?>>2nd Quarter</option>
                            <option value="3rd" <?= $quarter=='3rd'?'selected':'' ?>>3rd Quarter</option>
                            <option value="4th" <?= $quarter=='4th'?'selected':'' ?>>4th Quarter</option>
                        </select>
                    </div>

                    <div class="filter-group">
                        <label for="grade_id">2. Select Grade Level</label>
                        <select name="grade_id" id="grade_id" class="big-select" onchange="this.form.submit()">
                            <option value="0">-- Choose Grade Level --</option>
                            <?php 
                            if ($grade_levels_result->num_rows > 0) {
                                $grade_levels_result->data_seek(0);
                                while($gl = $grade_levels_result->fetch_assoc()): 
                            ?>
                                <option value="<?= $gl['id'] ?>" <?= $selected_grade_id == $gl['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($gl['name']) ?>
                                </option>
                            <?php endwhile; } ?>
                        </select>
                    </div>

                    <div class="filter-group">
                        <label for="section_id">3. Select Section</label>
                        <select name="section_id" id="section_id" class="big-select" onchange="this.form.submit()" <?= $selected_grade_id == 0 ? 'disabled' : '' ?>>
                            <option value="0">-- Choose Section --</option>
                            <?php 
                            if ($sections_result && $sections_result->num_rows > 0) {
                                while($sec = $sections_result->fetch_assoc()): 
                            ?>
                                <option value="<?= $sec['id'] ?>" <?= $selected_section_id == $sec['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($sec['name']) ?>
                                </option>
                            <?php endwhile; } ?>
                        </select>
                    </div>
                </div>
            </form>

            <?php if($selected_section_id > 0 && !empty($sections_summary)): ?>
                <?php foreach($sections_summary as $section_name => $data): ?>
                    <div class="section-container" style="border: 1px solid #e9ecef; border-radius: 6px; overflow: hidden; box-shadow: 0 4px 6px rgba(0,0,0,0.05);">
                        <div class="section-header">
                            <span><?= htmlspecialchars($section_name) ?> <small style="font-weight:400; opacity:0.8; font-size: 14px; margin-left: 10px;">(<?= htmlspecialchars($data['grade_level']) ?> • <?= $data['total_students'] ?> Students)</small></span>
                        </div>
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th style="width: 40%;">Subject</th>
                                    <th style="width: 30%;">Status</th>
                                    <th style="width: 30%;">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach($data['subjects'] as $s): ?>
                                    <tr>
                                        <td style="font-weight: 500;"><?= htmlspecialchars($s['subject_name']) ?></td>
                                        <td>
                                            <?php
                                                if($s['approved_count'] > 0 && $s['pending_count'] == 0 && $s['draft_count'] == 0) 
                                                    echo '<span class="status-posted">Fully Approved</span>';
                                                elseif($s['pending_count'] > 0) 
                                                    echo '<span class="status-submitted">' . $s['pending_count'] . ' Pending Approval</span>';
                                                elseif($s['approved_count'] > 0)
                                                    echo '<span class="status-posted">Partially Approved</span>';
                                                else 
                                                    echo '<span class="status-not">No Grades / Draft</span>';
                                            ?>
                                        </td>
                                        <td>
                                            <?php if($s['pending_count'] > 0 || $s['approved_count'] > 0): ?>
                                                <button class="btn btn-view" onclick="openGradeModal(<?= $data['section_id'] ?>, <?= $s['subject_id'] ?>, '<?= addslashes($s['subject_name']) ?>', '<?= addslashes($section_name) ?>', '<?= addslashes($data['grade_level']) ?>')">
                                                    View Grades
                                                </button>
                                            <?php else: ?>
                                                <span style="color: #bdc3c7; font-size: 13px;">No Grades</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endforeach; ?>
            <?php elseif ($selected_section_id > 0 && empty($sections_summary)): ?>
                 <div class="no-records">No subjects or students found for this section in this school year.</div>
            <?php else: ?>
                <div class="no-records">Please select a <strong>Grade Level</strong> and <strong>Section</strong> above to view grades.</div>
            <?php endif; ?>
        </div>
    </main>

    <div id="viewGradesModal" class="modal-overlay">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h3 class="modal-title" id="modalSubject">Subject Name</h3>
                    <p style="font-size: 13px; color: #7f8c8d; margin-top: 4px;" id="modalDetails">Section | Grade Level</p>
                </div>
                <button class="modal-close" onclick="closeGradeModal()">&times;</button>
            </div>
            
            <div class="modal-body">
                <?php if($is_archived_view): ?>
                    <div style="padding: 10px; background: #fff3cd; border: 1px solid #ffeeba; color: #856404; text-align:center; border-radius: 5px; margin-bottom: 15px;">
                        🔒 <strong>Read Only:</strong> You are viewing archived grades.
                    </div>
                <?php endif; ?>

                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Student Name</th>
                            <th>Grade</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody id="modalGradeList">
                        <tr><td colspan="3" style="text-align:center;">Loading...</td></tr>
                    </tbody>
                </table>
            </div>

            <div class="modal-footer">
                <form method="POST">
                    <input type="hidden" name="quarter" value="<?= $quarter ?>">
                    <input type="hidden" name="section_id" id="approveSectionId">
                    <input type="hidden" name="subject_id" id="approveSubjectId">
                    
                    <button type="button" class="btn" style="background:#95a5a6; color:white; margin-right:10px;" onclick="closeGradeModal()">Close</button>
                    
                    <?php if (!$is_archived_view): ?>
                        <button type="submit" name="approve_subject_grades" id="approveBtn" class="btn btn-primary">Approve Pending Grades</button>
                    <?php endif; ?>
                </form>
            </div>
        </div>
    </div>

    <script>
        const sidebar = document.getElementById('sidebar');
        function toggleSidebar() {
            sidebar.classList.toggle('collapsed');
            localStorage.setItem('sidebarCollapsed', sidebar.classList.contains('collapsed'));
        }
        (function(){ if(localStorage.getItem('sidebarCollapsed')==='true') sidebar.classList.add('collapsed'); })();

        // --- MODAL LOGIC ---
        const modal = document.getElementById('viewGradesModal');
        const listBody = document.getElementById('modalGradeList');
        const currentQuarter = "<?= $quarter ?>";
        const isArchived = <?= $is_archived_view ? 'true' : 'false' ?>;

        function openGradeModal(sectionId, subjectId, subjectName, sectionName, gradeLevel) {
            document.getElementById('modalSubject').textContent = subjectName;
            document.getElementById('modalDetails').textContent = `${sectionName} (${gradeLevel}) - ${currentQuarter} Quarter`;
            document.getElementById('approveSectionId').value = sectionId;
            document.getElementById('approveSubjectId').value = subjectId;

            modal.style.display = 'flex';
            listBody.innerHTML = '<tr><td colspan="3" style="text-align:center; padding: 20px;">Loading student grades...</td></tr>';
            
            if(!isArchived) {
                document.getElementById('approveBtn').style.display = 'none';
            }

            fetch(`grades.php?ajax_fetch_grades=1&section_id=${sectionId}&subject_id=${subjectId}&quarter=${currentQuarter}`)
            .then(response => response.json())
            .then(data => {
                listBody.innerHTML = '';
                let hasPending = false;

                if (data.length === 0) {
                    listBody.innerHTML = '<tr><td colspan="3" style="text-align:center;">No students found.</td></tr>';
                } else {
                    data.forEach(row => {
                        let statusColor = '#7f8c8d';
                        let statusText = 'Not Submitted';
                        let gradeDisplay = row.grade ? row.grade : '-';

                        if (row.status === 'approved') {
                            statusColor = '#16a085';
                            statusText = 'Approved';
                        } else if (row.status === 'pending') {
                            statusColor = '#f39c12';
                            statusText = 'Pending';
                            hasPending = true;
                        } else if (row.status === 'draft') {
                            statusColor = '#95a5a6';
                            statusText = 'Draft';
                        }

                        const tr = document.createElement('tr');
                        tr.innerHTML = `
                            <td>${row.last_name}, ${row.first_name}</td>
                            <td style="font-weight:bold;">${gradeDisplay}</td>
                            <td style="color:${statusColor}; font-weight:600;">${statusText}</td>
                        `;
                        listBody.appendChild(tr);
                    });
                }

                if (!isArchived) {
                    if (hasPending) {
                        document.getElementById('approveBtn').style.display = 'inline-block';
                    } else {
                        document.getElementById('approveBtn').style.display = 'none';
                    }
                }
            })
            .catch(err => {
                console.error(err);
                listBody.innerHTML = '<tr><td colspan="3" style="text-align:center; color:red;">Error loading grades.</td></tr>';
            });
        }

        function closeGradeModal() {
            modal.style.display = 'none';
        }

        window.onclick = function(event) {
            if (event.target == modal) {
                closeGradeModal();
            }
        }
    </script>
</body>
</html>