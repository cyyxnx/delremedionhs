<?php
session_start();
if (!isset($_SESSION['role']) || $_SESSION['role'] != 'admin') {
    header("Location: ../login.php");
    exit;
}
include("../config/db.php");
include "../includes/admin_log.php";
include "../mail_config.php";

// ============ 1. ARCHIVE LOGIC (DYNAMIC FIX) ============

// A. Fetch the Real Active Year from Database
$settings_query = $conn->query("SELECT current_school_year FROM system_settings WHERE id = 1");
$settings = $settings_query->fetch_assoc();
$active_school_year = $settings['current_school_year'] ?? '2025-2026';

// B. Set Session Default if missing
if (!isset($_SESSION['school_year'])) {
    $_SESSION['school_year'] = $active_school_year;
}

$current_school_year = $_SESSION['school_year'];

// C. Determine Archive View (Compare Session vs Database Value)
$is_archived_view = ($current_school_year != $active_school_year);

// ============ HELPER FUNCTIONS ============
function generateRandomPassword($length = 10) {
    $chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789!@#$%^&*()';
    $password = '';
    for ($i = 0; $i < $length; $i++) {
        $password .= $chars[random_int(0, strlen($chars) - 1)];
    }
    return $password;
}

$alert_message = '';
$alert_type = '';

// ============ ACTIONS (ONLY ALLOWED IN ACTIVE YEAR) ============
if (!$is_archived_view) {

    // --- ADD STUDENT ---
    if (isset($_POST['add_student'])) {
        // ... (Your existing Add Student Logic) ...
        $stmt_check = $conn->prepare("SELECT id FROM students WHERE student_id = ?");
        $stmt_check->bind_param("s", $_POST['student_id']);
        $stmt_check->execute();
        $result_check = $stmt_check->get_result();

        if ($result_check->num_rows > 0) {
            $alert_message = 'Student ID already exists! Please use a unique ID.';
            $alert_type = 'danger';
        } else {
            $username = $_POST['email'];
            $plain_password = generateRandomPassword(); 
            $hashed_password = password_hash($plain_password, PASSWORD_DEFAULT);

            $stmt_user = $conn->prepare("INSERT INTO users (username, password, role) VALUES (?, ?, 'student')");
            $stmt_user->bind_param("ss", $username, $hashed_password);

            if ($stmt_user->execute()) {
                $user_id = $stmt_user->insert_id;
                $stmt_student = $conn->prepare("INSERT INTO students (user_id, student_id, first_name, last_name, middle_initial, gender, address, email, birthday, contact_number, grade_level_id, section_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt_student->bind_param("isssssssssii", $user_id, $_POST['student_id'], $_POST['first_name'], $_POST['last_name'], $_POST['middle_initial'], $_POST['gender'], $_POST['address'], $_POST['email'], $_POST['birthday'], $_POST['contact_number'], $_POST['grade_level_id'], $_POST['section_id']);
                
                if ($stmt_student->execute()) {
                    sendStudentCredentials($_POST['email'], $_POST['first_name'], $plain_password);
                    $current_admin = isset($_SESSION['username']) ? $_SESSION['username'] : 'System Admin';
                    logAdminAction($current_admin, 'added_student', "Added student: {$_POST['first_name']} {$_POST['last_name']} (ID: {$_POST['student_id']})");
                    $_SESSION['flash_message'] = "Student added successfully! Login credentials sent to email.";
                    $_SESSION['flash_type'] = 'success';
                    header("Location: students.php");
                    exit;
                } else {
                    $conn->query("DELETE FROM users WHERE id = $user_id"); 
                    $alert_message = "Error adding student details: " . $stmt_student->error;
                    $alert_type = 'danger';
                }
            } else {
                $alert_message = "Error creating user account: " . $stmt_user->error;
                $alert_type = 'danger';
            }
        }
    }

    // --- IMPORT CSV ---
    if (isset($_POST['import_csv'])) {
        // ... (Your existing CSV Logic) ...
        if (isset($_FILES['csv_file']) && $_FILES['csv_file']['error'] == 0) {
            $file = fopen($_FILES['csv_file']['tmp_name'], 'r');
            fgetcsv($file); // skip header
            $imported = 0; $skipped = 0;
            $grades_map = [];
            $g_query = $conn->query("SELECT id, name FROM grade_levels");
            while($Grow = $g_query->fetch_assoc()) { $grades_map[strtolower(trim($Grow['name']))] = $Grow['id']; }
            $sections_map = [];
            $s_query = $conn->query("SELECT id, name, grade_level_id FROM sections");
            while($Srow = $s_query->fetch_assoc()) { $sections_map[$Srow['grade_level_id'] . '|' . strtolower(trim($Srow['name']))] = $Srow['id']; }

            while (($data = fgetcsv($file, 1000, ",")) !== FALSE) {
                // ... (CSV processing logic same as before) ...
                $student_id = trim($data[0]);
                $first_name = trim($data[1]);
                $last_name  = trim($data[2]);
                $mi         = trim($data[3]);
                $gender     = trim($data[4]);
                $email      = trim($data[5]);
                $address    = trim($data[6]);
                $birthday   = trim($data[7]);
                $contact    = trim($data[8]);
                $grade_name = strtolower(trim($data[9]));
                $section_name = strtolower(trim($data[10]));

                if (empty($student_id) || empty($first_name) || empty($last_name)) continue;
                $grade_level_id = isset($grades_map[$grade_name]) ? $grades_map[$grade_name] : null;
                $section_id = null;
                if ($grade_level_id && isset($sections_map[$grade_level_id . '|' . $section_name])) {
                    $section_id = $sections_map[$grade_level_id . '|' . $section_name];
                }
                if (!$grade_level_id || !$section_id) { continue; }

                $check = $conn->prepare("SELECT id FROM students WHERE student_id = ?");
                $check->bind_param("s", $student_id);
                $check->execute();
                if ($check->get_result()->num_rows > 0) { $skipped++; continue; }

                $default_pass = password_hash("student123", PASSWORD_DEFAULT);
                $stmt_user = $conn->prepare("INSERT INTO users (username, password, role) VALUES (?, ?, 'student')");
                $stmt_user->bind_param("ss", $email, $default_pass);
                $stmt_user->execute();
                $user_id = $stmt_user->insert_id;

                $stmt = $conn->prepare("INSERT INTO students (user_id, student_id, first_name, last_name, middle_initial, gender, address, email, birthday, contact_number, grade_level_id, section_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt->bind_param("isssssssssii", $user_id, $student_id, $first_name, $last_name, $mi, $gender, $address, $email, $birthday, $contact, $grade_level_id, $section_id);
                $stmt->execute();
                $imported++;
            }
            fclose($file);
            $alert_message = "Imported $imported students. Skipped $skipped.";
            $alert_type = "success";
        } else {
            $alert_message = "Error uploading CSV file.";
            $alert_type = "danger";
        }
    }

    // --- DELETE STUDENT ---
    if (isset($_GET['delete'])) {
        // ... (Your existing Delete Logic) ...
        $id = intval($_GET['delete']);
        $stmt_info = $conn->prepare("SELECT student_id, first_name, last_name, user_id FROM students WHERE id = ?");
        $stmt_info->bind_param("i", $id);
        $stmt_info->execute();
        $result_info = $stmt_info->get_result();

        if ($row = $result_info->fetch_assoc()) {
            $student_log_desc = "Deleted student: {$row['first_name']} {$row['last_name']} ({$row['student_id']})";
            $user_id_to_delete = $row['user_id'];
            if ($user_id_to_delete) { $conn->query("DELETE FROM users WHERE id = $user_id_to_delete"); }
            $stmt_del = $conn->prepare("DELETE FROM students WHERE id = ?");
            $stmt_del->bind_param("i", $id);
            if ($stmt_del->execute()) {
                 $current_admin = isset($_SESSION['username']) ? $_SESSION['username'] : 'System Admin';
                 logAdminAction($current_admin, 'Deleted_student', $student_log_desc);
                 $_SESSION['flash_message'] = 'Student deleted successfully.';
                 $_SESSION['flash_type'] = 'success';
            } else {
                 $_SESSION['flash_message'] = 'Error deleting student record.';
                 $_SESSION['flash_type'] = 'danger';
            }
        }
        header("Location: students.php");
        exit;
    }
} // End if !$is_archived_view

// ============ FLASH MESSAGES ============
if (isset($_SESSION['flash_message'])) {
    $alert_message = $_SESSION['flash_message'];
    $alert_type = $_SESSION['flash_type'];
    unset($_SESSION['flash_message']);
    unset($_SESSION['flash_type']);
}

// ============ FETCH DATA FOR DISPLAY ============
$students_array = [];

if (!$is_archived_view) {
    // ACTIVE VIEW: Show ONLY 'Enrolled' students. Hide 'Graduated' or 'Dropped'.
    $query = "SELECT s.*, g.name AS grade_level_name, sec.name AS section_name 
              FROM students s 
              LEFT JOIN grade_levels g ON s.grade_level_id = g.id 
              LEFT JOIN sections sec ON s.section_id = sec.id 
              WHERE s.status = 'Enrolled' 
              ORDER BY s.last_name ASC";
} else {
    // ARCHIVE VIEW: Show students who were present in that specific past year
    // This effectively shows Graduates if they were students during that year.
    $query = "SELECT DISTINCT s.*, g.section_name, 'History' as grade_level_name
              FROM students s 
              JOIN grades g ON s.id = g.student_id 
              WHERE g.school_year = '$current_school_year'
              ORDER BY s.last_name ASC";
}

$students_result = mysqli_query($conn, $query);
while ($s = mysqli_fetch_assoc($students_result)) {
    $students_array[] = $s;
}

$grade_levels = mysqli_query($conn, "SELECT * FROM grade_levels ORDER BY id ASC");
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
    <title>Manage Students - Admin</title>
    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <style>
    /* Base styles */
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
    
    /* MAIN CONTENT */
    .main-content { margin-left: 250px; margin-top: 65px; padding: 30px; transition: margin-left 0.3s ease; min-height: calc(100vh - 65px); }
    .sidebar.collapsed ~ .main-content { margin-left: 65px; }
    .content-header { background: white; padding: 25px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.05); margin-bottom: 25px; }
    .content-header h2 { font-size: 24px; color: #2c3e50; margin-bottom: 8px; }
    .content-header p { color: #7f8c8d; font-size: 14px; }
    .content-body { background: white; padding: 25px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.05); margin-bottom: 25px; }
    
    /* FORMS */
    .form-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(250px, 1fr)); gap: 20px;  }
    .form-grid .full-width { grid-column: 1 / -1; }
    .form-group { margin-bottom: 15px; }
    .form-group label { display: block; margin-bottom: 8px; color: #2c3e50; font-weight: 500; font-size: 14px; }
    .form-group input, .form-group select {width: 100%; padding: 10px; border: 1px solid #ced4da; border-radius: 5px; font-size: 14px; background-color: white; color: #1a1a1a; }
    
    /* BUTTONS */
    .btn { padding: 10px 20px; border: none; border-radius: 5px; font-weight: 500; cursor: pointer; text-decoration: none; display: inline-block; text-align: center; }
    .btn-primary { background: #16a085; color: white; }
    .btn-primary:hover { background: #138f75; }
    .btn-edit { background: #f39c12; color: white; padding: 5px 10px; font-size: 12px; }
    .btn-delete { background: #e74c3c; color: white; padding: 5px 10px; font-size: 12px; }
    
    /* TABLES & ALERTS */
    .students-table { width: 100%; border-collapse: collapse; min-width: 600px; /* Ensure table retains shape */ }
    .students-table th, .students-table td { padding: 12px 15px; text-align: left; border-bottom: 1px solid #e9ecef; }
    .students-table th { background: #f8f9fa; color: #2c3e50; font-weight: 600; font-size: 13px; text-transform: uppercase; }
    .students-table tr:hover { background: #f8f9fa; }
    .alert { padding: 15px; margin-bottom: 20px; border-radius: 5px; border: 1px solid transparent; }
    .alert-success { color: #155724; background-color: #d4edda; border-color: #c3e6cb; }
    .alert-danger { color: #721c24; background-color: #f8d7da; border-color: #f5c6cb; }
    .alert-warning { color: #856404; background-color: #fff3cd; border-color: #ffeeba; }

    /* MODAL STYLES */
    .modal-overlay { position: fixed; top: 0; left: 0; right: 0; bottom: 0; background: rgba(0,0,0,0.6); z-index: 1050; display: none; align-items: center; justify-content: center; }
    .modal-content { background: white; border-radius: 8px; box-shadow: 0 5px 15px rgba(0,0,0,0.3); width: 90%; max-width: 800px; max-height: 90vh; overflow-y: auto; }
    .modal-header { padding: 20px; border-bottom: 1px solid #e9ecef; display: flex; justify-content: space-between; align-items: center; position: sticky; top: 0; background: white; z-index: 1;}
    .modal-header h4 { margin: 0; font-size: 20px; color: #2c3e50; }
    .modal-close { background: none; border: none; font-size: 24px; cursor: pointer; color: #7f8c8d; }
    .modal-body { padding: 30px; }
    .modal-footer { padding: 15px 30px; text-align: right; border-top: 1px solid #e9ecef; position: sticky; bottom: 0; background: white; z-index: 1;}
    .btn-secondary { background: #6c757d; color: white; margin-left: 10px; }
    .modal-status { padding: 0 30px 10px; font-size: 14px; color: #16a085; min-height: 20px;}

    /* CUSTOM CARDS & TABLE CONTAINERS */
    .card-custom { background: white; padding: 25px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.05); margin-bottom: 25px; }
    .card-header-custom { font-size: 20px; font-weight: bold; cursor: pointer; display: flex; justify-content: space-between; align-items: center; padding-bottom: 10px; border-bottom: 1px solid #e5e7eb; }
    .collapse-icon { transition: transform 0.3s ease; }
    .collapse-icon.rotate { transform: rotate(180deg); }
    
    /* Added overflow-x to allow horizontal scroll on mobile tables */
    .table-container { height: 500px; overflow-y: auto; overflow-x: auto; border: 1px solid #e9ecef; border-radius: 5px; background: white; }
    .students-table thead th { position: sticky; top: 0; z-index: 2; background: #f8f9fa; box-shadow: 0 2px 2px -1px rgba(0, 0, 0, 0.1); }
    .search-input { padding: 10px; border: 1px solid #ced4da; border-radius: 5px; width: 250px; }

    /* ------------------------------------------------ */
    /* RESPONSIVE MEDIA QUERIES                         */
    /* ------------------------------------------------ */
    
    @media (max-width: 992px) {
        /* Tablet: Ensure search input doesn't overflow */
        .card-header-custom {
            flex-direction: column;
            align-items: flex-start;
            gap: 10px;
        }
        .search-input { width: 100%; }
    }

    @media (max-width: 768px) {
        /* HEADER: Save space */
        .school-name { display: none; }
        .user-info { display: none; } /* Hide text, keep avatar */
        .header { padding: 0 15px; }

        /* SIDEBAR: Auto-collapse to icons */
        .sidebar {
            width: 65px; /* Force collapsed width */
        }
        .sidebar .menu-text { display: none; }
        .sidebar .menu-icon { margin-right: 0; }
        
        /* If hovered or active, you can optionally expand it via JS or :hover 
           .sidebar:hover { width: 250px; } 
           .sidebar:hover .menu-text { display: block; }
        */

        /* MAIN CONTENT: Adjust margin for collapsed sidebar */
        .main-content { margin-left: 65px; padding: 15px; }
        
        /* FORMS: Stack inputs vertically */
        .form-grid {
            grid-template-columns: 1fr;
        }
        
        /* MODALS: Use full width */
        .modal-content {
            width: 95%;
            margin: 10px;
            max-height: 85vh;
        }
        .modal-body { padding: 20px; }

        /* BUTTONS */
        .btn { width: 100%; margin-bottom: 5px; }
        .btn-edit, .btn-delete { width: auto; } /* Keep action buttons small */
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
                <div class="user-name"><?php echo htmlspecialchars($_SESSION['username'] ?? 'Admin'); ?></div>
                <div class="user-role">Administrator</div>
            </div>
            <div class="user-avatar"><?php echo strtoupper(substr($_SESSION['username'] ?? 'AD', 0, 2)); ?></div>
        </div>
    </div>

    <div id="sidebar" class="sidebar">
        <button class="sidebar-toggle" onclick="toggleSidebar()">☰</button>
        <nav class="sidebar-menu">
            <?php foreach ($menuItems as $item): ?>
                 <?php $isStudentsPageOrChild = ($currentPage == $item['link'] || ($item['link'] == 'students.php' && $currentPage == 'students.php')); ?>
                <a href="<?php echo $item['link']; ?>" class="menu-item <?php echo $isStudentsPageOrChild ? 'active' : ''; ?>">
                    <span class="menu-icon"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><?php echo $item['icon_svg']; ?></svg></span>
                    <span class="menu-text"><?php echo $item['label']; ?></span>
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
                <h2>Manage Students</h2>
                <?php if($is_archived_view): ?>
                    <p style="color: #e67e22; font-weight:bold;">⚠️ Viewing Archived History: <?= $current_school_year ?></p>
                <?php else: ?>
                    <p>Add, import, edit, and manage student records (Active Year).</p>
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

        <?php if (!$is_archived_view): ?>
            <?php $sections = mysqli_query($conn, "SELECT * FROM sections ORDER BY name ASC"); ?>
            <div class="card-custom">
                <div class="card-header-custom" onclick="toggleCard('addStudentCard', this)">
                    <span>Add Student</span>
                    <span class="collapse-icon" id="icon-add">&#9660;</span>
                </div>

                <div id="addStudentCard" style="margin-top: 18px; display:none;">
                    <form method="POST">
                        <div class="form-grid">
                            <div class="form-group"><label>Student ID</label><input type="text" name="student_id" required></div>
                            <div class="form-group"><label>First Name</label><input type="text" name="first_name" required></div>
                            <div class="form-group"><label>Last Name</label><input type="text" name="last_name" required></div>
                            <div class="form-group"><label>M.I.</label><input type="text" name="middle_initial" maxlength="1"></div>
                            <div class="form-group"><label>Gender</label><select name="gender" required><option value="">Select Gender</option><option value="Male">Male</option><option value="Female">Female</option></select></div>
                            <div class="form-group"><label>Email</label><input type="email" name="email" required></div>
                            <div class="form-group"><label>Contact Number</label><input type="text" name="contact_number"></div>
                            <div class="form-group full-width"><label>Address</label><input type="text" name="address"></div>
                            <div class="form-group"><label>Birthday</label><input type="date" name="birthday" required></div>
                            
                            <div class="form-group">
                            <label>Grade Level</label>
                            <select name="grade_level_id" id="grade_level" required>
                                <option value="">Select Grade Level</option>
                                <?php foreach ($grade_levels as $grade): ?>
                                    <option value="<?= $grade['id'] ?>"><?= $grade['name'] ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="form-group">
                            <label>Section</label>
                            <select name="section_id" id="section" required>
                                <option value="">Select a Grade Level First</option>
                                <?php 
                                    mysqli_data_seek($sections, 0);
                                    while($sec = mysqli_fetch_assoc($sections)): ?>
                                    <option value="<?= $sec['id'] ?>" data-grade="<?= $sec['grade_level_id'] ?>">
                                        <?= $sec['name'] ?>
                                    </option>
                                <?php endwhile; ?>
                            </select>
                        </div>

                        <div class="form-group full-width" style="display:flex; gap:10px; align-items:center;">
                            <button type="submit" name="add_student" class="btn btn-primary">Add Student</button>
                        </div>
                    </div>
                    </form>
                </div>
            </div>

            <div class="card-custom">
                <div class="card-header-custom" onclick="toggleCard('bulkUploadCard', this)">
                    <span>Bulk Upload Students (CSV)</span>
                    <span class="collapse-icon" id="icon-bulk">&#9660;</span>
                </div>

                <div id="bulkUploadCard" style="margin-top: 18px; display:none;">
                    <form method="POST" enctype="multipart/form-data">
                        <div class="form-group">
                            <label for="csv_file" style="font-weight:600;">Select CSV File</label>
                            <input type="file" name="csv_file" id="csv_file" accept=".csv" required
                                   style="padding: 12px; border: 1px solid #ced4da; border-radius: 6px; display: block; width: 100%; margin-top: 8px;">
                        </div>
                        <div style="display:flex; gap:10px; align-items:center;">
                            <button type="submit" name="import_csv" class="btn btn-primary" style="margin-top: 10px; padding: 10px 20px; border-radius: 6px;">Upload & Import</button>
                        </div>
                    </form>
                </div>
            </div>
        <?php endif; ?>

        <div class="content-body">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom: 15px;">
                <h3>Student List (<?= $is_archived_view ? 'Archived Records' : 'Active' ?>)</h3>
                <input type="text" id="searchInput" class="search-input" placeholder="Search by ID or Name..." style="padding:10px; width:250px; border:1px solid #ccc; border-radius:5px;">
            </div>
            
            <hr style="margin: 0 0 20px 0; border: 0; border-top: 1px solid #e9ecef;">

            <div style="display:flex; gap:15px; margin-bottom:20px;">
                <select id="filterGrade" class="input" style="width:200px; padding:10px; border:1px solid #ccc; border-radius:5px;">
                    <option value="">All Grade Levels</option>
                    <?php
                    // Fetch all grades
                    $gradeQuery = $conn->query("SELECT name FROM grade_levels ORDER BY id");
                    while ($g = $gradeQuery->fetch_assoc()) {
                        echo "<option value='" . htmlspecialchars($g['name']) . "'>" . htmlspecialchars($g['name']) . "</option>";
                    }
                    ?>
                </select>

                <select id="filterSection" class="input" style="width:200px; padding:10px; border:1px solid #ccc; border-radius:5px;">
                    <option value="">All Sections</option>
                    <?php
                    // Fetch Sections WITH their Grade Name so we can filter them via JS
                    $secQuery = $conn->query("SELECT sections.name, grade_levels.name AS grade_name 
                                              FROM sections 
                                              JOIN grade_levels ON sections.grade_level_id = grade_levels.id 
                                              ORDER BY grade_levels.id, sections.name");
                    
                    while ($s = $secQuery->fetch_assoc()) {
                        echo "<option data-grade='" . htmlspecialchars($s['grade_name']) . "' value='" . htmlspecialchars($s['name']) . "'>" . htmlspecialchars($s['name']) . "</option>";
                    }
                    ?>
                </select>
            </div>

            <div class="table-container">
                <table class="students-table">
                    <thead>
                        <tr>
                            <th>Student ID</th><th>Name</th><th>Grade</th><th>Section</th><th>Email</th><th>Contact</th>
                            <?php if (!$is_archived_view): ?>
                            <th>Actions</th>
                            <?php endif; ?>
                        </tr>
                    </thead>
                    <tbody id="studentTableBody">
                        <?php foreach ($students_array as $row) { ?>
                            <tr class="student-row" 
                                data-grade="<?= htmlspecialchars($row['grade_level_name'] ?? 'N/A') ?>" 
                                data-section="<?= htmlspecialchars($row['section_name'] ?? 'N/A') ?>">
                                
                                <td class="student-data" data-col="student_id"><?= htmlspecialchars($row['student_id']) ?></td>
                                <td class="student-data" data-col="name"><?= htmlspecialchars($row['last_name'] . ", " . $row['first_name'] . " " . $row['middle_initial']) ?></td>
                                <td class="student-data" data-col="grade"><?= htmlspecialchars($row['grade_level_name'] ?? 'N/A') ?></td>
                                <td class="student-data" data-col="section"><?= htmlspecialchars($row['section_name'] ?? 'N/A') ?></td>
                                <td class="student-data" data-col="email"><?= htmlspecialchars($row['email']) ?></td>
                                <td class="student-data" data-col="contact"><?= htmlspecialchars($row['contact_number']) ?></td>
                                
                                <?php if (!$is_archived_view): ?>
                                <td>
                                    <button class="btn btn-edit" onclick="openEditModal(<?= $row['id'] ?>)">Edit</button>
                                    <a href="students.php?delete=<?= $row['id'] ?>" onclick="return confirm('Are you sure? This will delete the student and their user account.');" class="btn btn-delete">Delete</a>
                                </td>
                                <?php endif; ?>
                            </tr>
                        <?php } ?>
                        <?php if (empty($students_array)) : ?>
                            <tr><td colspan="<?= $is_archived_view ? 6 : 7 ?>" style="text-align: center; padding: 20px;">No students found for this school year.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </main>

    <?php if (!$is_archived_view): ?>
    <div class="modal-overlay" id="editStudentModal">
        <div class="modal-content">
            <div class="modal-header">
                <h4>Edit Student Record</h4>
                <button class="modal-close" onclick="closeEditModal()">&times;</button>
            </div>
            <form id="editStudentForm">
                <div class="modal-body">
                    <input type="hidden" name="id" id="edit_id"> 
                    
                     <div class="form-grid">
                        <div class="form-group"><label>Student ID</label><input type="text" name="student_id" id="edit_student_id" required></div>
                        <div class="form-group"><label>First Name</label><input type="text" name="first_name" id="edit_first_name" required></div>
                        <div class="form-group"><label>Last Name</label><input type="text" name="last_name" id="edit_last_name" required></div>
                        <div class="form-group"><label>Middle Initial</label><input type="text" name="middle_initial" id="edit_middle_initial" maxlength="1"></div>
                        
                        <div class="form-group">
                            <label>Gender</label>
                            <select name="gender" id="edit_gender" required>
                                <option value="">Select Gender</option>
                                <option value="Male">Male</option>
                                <option value="Female">Female</option>
                            </select>
                        </div>
                        <div class="form-group"><label>Email</label><input type="email" name="email" id="edit_email"></div>
                        <div class="form-group"><label>Contact Number</label><input type="text" name="contact_number" id="edit_contact_number"></div>
                        <div class="form-group" style="grid-column: 1 / -1;"><label>Address</label><input type="text" name="address" id="edit_address"></div>
                        <div class="form-group"><label>Birthday</label><input type="date" name="birthday" id="edit_birthday" required></div>
                        <div class="form-group">
                            <label>Grade Level</label>
                            <select name="grade_level_id" id="edit_grade_level" required>
                                <option value="">-- Select Grade --</option>
                                <?php 
                                    if ($grade_levels) mysqli_data_seek($grade_levels, 0);
                                    while($gl = mysqli_fetch_assoc($grade_levels)) {
                                        echo "<option value='{$gl['id']}'>{$gl['name']}</option>";
                                    }
                                ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Section</label>
                            <select name="section_id" id="edit_section" required>
                                <option value="">-- Select Grade First --</option>
                            </select>
                        </div>
                    </div>
                </div>
                 <div id="modalStatus" class="modal-status"></div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" onclick="closeEditModal()">Cancel</button>
                    <button type="submit" class="btn btn-primary">Update Student</button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <script>
        // Store student data fetched by PHP in a JS variable
        const studentsData = <?= json_encode($students_array, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;
        
        // --- Persistent Sidebar ---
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

        // --- Collapsible Cards ---
        function toggleCard(cardId, headerElem) {
            const body = document.getElementById(cardId);
            const icon = headerElem.querySelector('.collapse-icon');
            if (!body || !icon) return;
            if (body.style.display === "none" || getComputedStyle(body).display === "none") {
                body.style.display = "block";
                icon.classList.remove("rotate");
            } else {
                body.style.display = "none";
                icon.classList.add("rotate");
            }
        }
        // Start with cards collapsed (hidden by default)
        document.addEventListener('DOMContentLoaded', function() {
            // Add rotate class to icons to indicate collapsed state
            if(document.getElementById('icon-add')) document.getElementById('icon-add').classList.add('rotate');
            if(document.getElementById('icon-bulk')) document.getElementById('icon-bulk').classList.add('rotate');
        });

        <?php if (!$is_archived_view): ?>
        // --- Dependent Dropdowns (Add Form) ---
        $(document).ready(function(){
            $('#grade_level').on('change', function(){
                var grade_level_id = $(this).val();
                if(grade_level_id){
                    $.ajax({
                        url: 'get_sections.php',
                        type: 'GET',
                        data: {grade_level_id: grade_level_id},
                        success: function(data){ $('#section').html('<option value="">-- Select Section --</option>' + data); },
                        error: function() { $('#section').html('<option value="">-- Error Loading --</option>');}
                    });
                } else {
                    $('#section').html('<option value="">-- Select Grade First --</option>');
                }
            });
        });

         // --- Edit Modal Logic ---
        const modal = document.getElementById('editStudentModal');
        const modalStatus = document.getElementById('modalStatus');
        const editForm = document.getElementById('editStudentForm');

        function openEditModal(studentId) {
            modalStatus.textContent = ''; // Clear status message
            const student = studentsData.find(s => s.id == studentId); // Find student data from JS array
            if (!student) { alert('Student data not found!'); return; }

            // Populate form fields
            document.getElementById('edit_id').value = student.id;
            document.getElementById('edit_student_id').value = student.student_id;
            document.getElementById('edit_first_name').value = student.first_name;
            document.getElementById('edit_last_name').value = student.last_name;
            document.getElementById('edit_middle_initial').value = student.middle_initial;
            document.getElementById('edit_address').value = student.address;
            document.getElementById('edit_email').value = student.email;
            document.getElementById('edit_birthday').value = student.birthday;
            document.getElementById('edit_contact_number').value = student.contact_number;
            document.getElementById('edit_grade_level').value = student.grade_level_id;
            
            // Trigger AJAX for sections dropdown AFTER setting grade level
            loadEditSections(student.grade_level_id, student.section_id); 

            modal.style.display = 'flex';
        }

        function closeEditModal() {
            modal.style.display = 'none';
        }

        // Function to load sections for the edit modal's dropdown
        function loadEditSections(gradeLevelId, selectedSectionId = null) {
            const sectionSelect = document.getElementById('edit_section');
            if (gradeLevelId) {
                $.ajax({
                    url: 'get_sections.php', // Ensure this path is correct
                    type: 'GET', data: { grade_level_id: gradeLevelId },
                    success: function(data) {
                        sectionSelect.innerHTML = '<option value="">-- Select Section --</option>' + data;
                        if (selectedSectionId) {
                           // Set the selected section after options are loaded
                           sectionSelect.value = selectedSectionId;
                        }
                    },
                    error: function() { sectionSelect.innerHTML = '<option value="">-- Error Loading --</option>'; }
                });
            } else {
                sectionSelect.innerHTML = '<option value="">-- Select Grade First --</option>';
            }
        }
        
         // Add event listener for grade level change in the EDIT modal
        $('#edit_grade_level').on('change', function(){
            loadEditSections($(this).val()); // Load new sections, don't pre-select old one
        });

        // Handle Edit Form Submission via Fetch API
        editForm.addEventListener('submit', function(e) {
            e.preventDefault();
            modalStatus.style.color = '#16a085';
            modalStatus.textContent = 'Updating...';
            
            const formData = new FormData(this);

            fetch('api_update_student.php', { // Target the new API file
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    modalStatus.textContent = 'Update successful!';
                    
                    // --- Update table row dynamically ---
                    const studentId = formData.get('id');
                    const row = document.querySelector(`.student-row button[onclick="openEditModal(${studentId})"]`).closest('tr'); // Find row via edit button
                    
                    if (row) {
                         // Fetch updated grade/section names (optional but good UX)
                         const gradeText = document.querySelector('#edit_grade_level option:checked').text;
                         const sectionText = document.querySelector('#edit_section option:checked').text;

                         row.querySelector('[data-col="student_id"]').textContent = formData.get('student_id');
                         row.querySelector('[data-col="name"]').textContent = formData.get('last_name') + ', ' + formData.get('first_name') + ' ' + formData.get('middle_initial');
                         row.querySelector('[data-col="grade"]').textContent = gradeText;
                         row.querySelector('[data-col="section"]').textContent = sectionText;
                         row.querySelector('[data-col="email"]').textContent = formData.get('email');
                         row.querySelector('[data-col="contact"]').textContent = formData.get('contact_number');
                         
                         // Update the studentsData array as well
                         const index = studentsData.findIndex(s => s.id == studentId);
                         if (index !== -1) {
                            studentsData[index].student_id = formData.get('student_id');
                            studentsData[index].first_name = formData.get('first_name');
                            studentsData[index].last_name = formData.get('last_name');
                            studentsData[index].middle_initial = formData.get('middle_initial');
                            studentsData[index].address = formData.get('address');
                            studentsData[index].email = formData.get('email');
                            studentsData[index].birthday = formData.get('birthday');
                            studentsData[index].contact_number = formData.get('contact_number');
                            studentsData[index].grade_level_id = formData.get('grade_level_id');
                            studentsData[index].section_id = formData.get('section_id');
                            studentsData[index].grade_level_name = gradeText; // Update text name
                            studentsData[index].section_name = sectionText; // Update text name
                         }
                    }
                    
                    setTimeout(closeEditModal, 1200); // Close after delay
                } else {
                    modalStatus.style.color = '#721c24'; // Make errors red
                    modalStatus.textContent = 'Error: ' + (data.message || 'Unknown error');
                }
            })
            .catch(error => {
                console.error('Error:', error);
                modalStatus.style.color = '#721c24';
                modalStatus.textContent = 'An unexpected error occurred.';
            });
        });

        // Close modal if clicking outside the content
         modal.addEventListener('click', function(e) {
            if (e.target === modal) {
                closeEditModal();
            }
        });

        // Filter sections in add form by data-grade attribute (for users who want client-side filtering instead of AJAX)
        $(document).ready(function() {
            $("#grade_level").change(function() {
                var gradeID = $(this).val();

                $("#section option").hide();       // hide all
                $("#section option[value='']").show().text("Select Section"); // show default

                if (gradeID === "") return;

                $("#section option[data-grade='" + gradeID + "']").show(); // show only related
            });
        });
        <?php endif; ?>

// --- UNIFIED FILTER & SEARCH LOGIC ---
    function filterTable() {
        var grade = $("#filterGrade").val();
        var section = $("#filterSection").val();
        var searchText = $("#searchInput").val().toLowerCase();

        $(".student-row").each(function() {
            var row = $(this);
            
            // Get Data from Row Attributes (Names)
            var rowGrade = row.data("grade"); 
            var rowSection = row.data("section");
            
            // Search Text Logic
            var idText = row.find('[data-col="student_id"]').text().toLowerCase();
            var nameText = row.find('[data-col="name"]').text().toLowerCase();
            var fullText = idText + " " + nameText;

            // Compare
            var gradeMatch = (grade === "" || rowGrade === grade);
            var sectionMatch = (section === "" || rowSection === section);
            var searchMatch = (searchText === "" || fullText.indexOf(searchText) > -1);

            if (gradeMatch && sectionMatch && searchMatch) {
                row.show();
            } else {
                row.hide();
            }
        });
    }

    // --- Event Listeners ---

    // 1. Search Input -> Just Filter
    $("#searchInput").on("keyup", filterTable);

    // 2. Section Change -> Just Filter
    $("#filterSection").change(filterTable);

    // 3. Grade Change -> Filter Sections Dropdown + Reset Value + Filter Table
    $("#filterGrade").change(function() {
        var selectedGrade = $(this).val();

        // A. Reset the Section Dropdown to "All Sections"
        $("#filterSection").val("");

        // B. Logic to Hide/Show Section Options based on Grade
        $("#filterSection option").each(function() {
            var optionGrade = $(this).data("grade"); // Get the grade attached to this section option

            if (selectedGrade === "") {
                // If "All Grades" selected, show everything
                $(this).show();
            } else if ($(this).val() === "") {
                // Always show the "All Sections" placeholder option
                $(this).show();
            } else if (optionGrade === selectedGrade) {
                // Show sections that match the grade
                $(this).show();
            } else {
                // Hide sections from other grades
                $(this).hide();
            }
        });

        // C. Apply the table filter immediately
        filterTable();
    });

    </script>
</body>
</html>