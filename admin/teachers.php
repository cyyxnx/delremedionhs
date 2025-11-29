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

$alert_message = '';
$alert_type = '';

// Check for flash messages
if (isset($_SESSION['flash_message'])) {
    $alert_message = $_SESSION['flash_message'];
    $alert_type = $_SESSION['flash_type'];
    unset($_SESSION['flash_message']);
    unset($_SESSION['flash_type']);
}

// ============ ACTIONS (ONLY ACTIVE YEAR) ============
if (!$is_archived_view) {

    // --- ADD TEACHER ---
    if (isset($_POST['add_teacher'])) {
        $email = $_POST['email'] ?? '';

        if (empty($email)) {
            $alert_message = 'Email is required!';
            $alert_type = 'danger';
        } else {
            $stmt_check_user = $conn->prepare("SELECT id FROM users WHERE username = ?");
            $stmt_check_user->bind_param("s", $email);
            $stmt_check_user->execute();

            if ($stmt_check_user->get_result()->num_rows > 0) {
                $alert_message = 'Email already used as login! Please use a different email.';
                $alert_type = 'danger';
            } else {
                $password = substr(str_shuffle("abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789!@#$%&"), 0, 10);
                $password_hashed = password_hash($password, PASSWORD_BCRYPT);

                $stmt_user = $conn->prepare("INSERT INTO users (username, password, role) VALUES (?, ?, 'teacher')");
                $stmt_user->bind_param("ss", $email, $password_hashed);

                if ($stmt_user->execute()) {
                    $user_id = $stmt_user->insert_id;
                    // Default status is 'Active'
                    $stmt_teacher = $conn->prepare("INSERT INTO teachers (user_id, teacher_id, first_name, last_name, gender, email, phone, address, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Active')");
                    $stmt_teacher->bind_param("isssssss", $user_id, $_POST['teacher_id'], $_POST['first_name'], $_POST['last_name'], $_POST['gender'], $email, $_POST['phone'], $_POST['address']);

                    if ($stmt_teacher->execute()) {
                        if (function_exists('sendTeacherCredentials')) {
                            sendTeacherCredentials($email, $_POST['first_name'], $password);
                        }
                        $current_admin = isset($_SESSION['username']) ? $_SESSION['username'] : 'System Admin';
                        logAdminAction($current_admin, 'added_teacher', "Added teacher: {$_POST['first_name']} {$_POST['last_name']}");

                        $_SESSION['flash_message'] = 'Teacher added successfully!';
                        $_SESSION['flash_type'] = 'success';
                        header("Location: teachers.php");
                        exit;
                    } else {
                        $conn->query("DELETE FROM users WHERE id = $user_id");
                        $alert_message = "Error adding teacher details: " . $stmt_teacher->error;
                        $alert_type = 'danger';
                    }
                } else {
                    $alert_message = "Error creating user account: " . $stmt_user->error;
                    $alert_type = 'danger';
                }
            }
        }
    }

    // --- RESIGN TEACHER (SOFT DELETE) ---
    if (isset($_GET['resign_id'])) {
        $teacher_id = intval($_GET['resign_id']);
        
        // Get name for log
        $stmt_name = $conn->prepare("SELECT first_name, last_name FROM teachers WHERE id = ?");
        $stmt_name->bind_param("i", $teacher_id);
        $stmt_name->execute();
        $res_name = $stmt_name->get_result();
        $teacher_name = ($row = $res_name->fetch_assoc()) ? $row['first_name'] . ' ' . $row['last_name'] : 'Unknown';

        // Update status to Resigned instead of deleting
        $stmt = $conn->prepare("UPDATE teachers SET status = 'Resigned' WHERE id = ?");
        $stmt->bind_param("i", $teacher_id);
        
        if ($stmt->execute()) {
            $current_admin = isset($_SESSION['username']) ? $_SESSION['username'] : 'System Admin';
            logAdminAction($current_admin, 'resigned_teacher', "Marked teacher as Resigned: $teacher_name");

            $_SESSION['flash_message'] = 'Teacher marked as resigned. They will stay in history but disappear from the active list.';
            $_SESSION['flash_type'] = 'warning';
        } else {
            $_SESSION['flash_message'] = 'Error updating status.';
            $_SESSION['flash_type'] = 'danger';
        }
        header("Location: teachers.php");
        exit;
    }
} 

// ============ FETCH DATA ============
$teachers_array = [];

if (!$is_archived_view) {
    // ACTIVE VIEW: Show only 'Active' teachers
    $teachers_query = "SELECT t.*, u.username 
                       FROM teachers t 
                       JOIN users u ON t.user_id = u.id 
                       WHERE t.status = 'Active' 
                       ORDER BY t.last_name ASC";
} else {
    // ARCHIVE VIEW: Show ANYONE who taught that year (Active OR Resigned)
    $teachers_query = "SELECT DISTINCT t.*
                       FROM teachers t
                       JOIN teacher_assignments ta ON t.user_id = ta.teacher_id
                       WHERE ta.school_year = '$current_school_year'
                       ORDER BY t.last_name ASC";
}

$teachers_result = mysqli_query($conn, $teachers_query);
if($teachers_result) {
    while ($t = mysqli_fetch_assoc($teachers_result)) {
        $teachers_array[] = $t;
    }
}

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
    <title>Manage Teachers - Admin</title>
    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <style>
    /* Base CSS */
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
    .form-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(250px, 1fr)); gap: 20px; }
    .form-group { margin-bottom: 15px; }
    .form-group label { display: block; margin-bottom: 5px; font-weight: 500; color: #495057; font-size: 14px; }
    .form-group input, .form-group select { width: 100%; padding: 10px; border: 1px solid #ced4da; border-radius: 5px; font-size: 14px; }

    /* BUTTONS */
    .btn { padding: 10px 20px; border: none; border-radius: 5px; font-weight: 500; cursor: pointer; text-decoration: none; display: inline-block; text-align: center; }
    .btn-primary { background: #16a085; color: white; }
    .btn-primary:hover { background: #138f75; }
    .btn-edit { background: #f39c12; color: white; padding: 5px 10px; font-size: 12px; }
    .btn-resign { background: #95a5a6; color: white; padding: 5px 10px; font-size: 12px; }
    .btn-resign:hover { background: #7f8c8d; }
    
    /* TABLES & SCROLLING */
    .data-table { width: 100%; border-collapse: collapse; min-width: 600px; /* Forces table to keep shape inside scroll */ }
    .data-table th, .data-table td { padding: 12px 15px; text-align: left; border-bottom: 1px solid #e9ecef; }
    .table-container { height: 500px; overflow-y: auto; overflow-x: auto; /* Added horizontal scroll */ border: 1px solid #e9ecef; border-radius: 5px; background: white; }
    .data-table th { background: #f8f9fa; color: #2c3e50; font-weight: 600; font-size: 13px; text-transform: uppercase; position: sticky; top: 0; z-index: 2; box-shadow: 0 2px 2px -1px rgba(0, 0, 0, 0.1); }
    .data-table tr:hover { background: #f8f9fa; }
    
    /* ALERTS */
    .alert { padding: 15px; margin-bottom: 20px; border-radius: 5px; border: 1px solid transparent; }
    .alert-success { color: #155724; background-color: #d4edda; border-color: #c3e6cb; }
    .alert-danger { color: #721c24; background-color: #f8d7da; border-color: #f5c6cb; }
    .alert-warning { color: #856404; background-color: #fff3cd; border-color: #ffeeba; }

    /* MODALS */
    .modal-overlay { position: fixed; top: 0; left: 0; right: 0; bottom: 0; background: rgba(0,0,0,0.6); z-index: 1050; display: none; align-items: center; justify-content: center; }
    .modal-content { background: white; border-radius: 8px; box-shadow: 0 5px 15px rgba(0,0,0,0.3); width: 90%; max-width: 700px; max-height: 90vh; overflow-y: auto; }
    .modal-header { padding: 20px; border-bottom: 1px solid #e9ecef; display: flex; justify-content: space-between; align-items: center; position: sticky; top: 0; background: white; z-index: 1;}
    .modal-header h4 { margin: 0; font-size: 20px; color: #2c3e50; }
    .modal-close { background: none; border: none; font-size: 24px; cursor: pointer; color: #7f8c8d; }
    .modal-body { padding: 30px; }
    .modal-footer { padding: 15px 30px; text-align: right; border-top: 1px solid #e9ecef; position: sticky; bottom: 0; background: white; z-index: 1;}
    .btn-secondary { background: #6c757d; color: white; margin-left: 10px; }
    .modal-status { padding: 0 30px 10px; font-size: 14px; color: #16a085; min-height: 20px;}

    /* CUSTOM CARDS */
    .card-header-custom { display: flex; justify-content: space-between; align-items: center; cursor: pointer; font-size: 20px; color: #2c3e50; font-weight: bold; user-select: none; }
    .card-header-custom:hover { opacity: 0.8; }
    .collapse-icon { font-size: 16px; transition: transform 0.3s ease; }
    .collapse-icon.rotated { transform: rotate(180deg); }
    #addTeacherCard { display: none; margin-top: 15px; }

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
        
        /* CONTENT: Adjust margins for small sidebar */
        .main-content { margin-left: 65px; padding: 15px; }
        
        /* FORMS: Stack inputs vertically */
        .form-grid { grid-template-columns: 1fr; }
        
        /* MODALS: Use more screen width */
        .modal-content { width: 95%; margin: 10px; }
        .modal-body { padding: 20px; }
        
        /* BUTTONS: Full width for easier touch */
        .btn { width: 100%; margin-bottom: 5px; }
        .btn-edit, .btn-resign { width: auto; margin-bottom: 0; } /* Keep table buttons small */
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
                <a href="<?php echo $item['link']; ?>" class="menu-item <?php echo ($currentPage == $item['link']) ? 'active' : ''; ?>">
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
                <h2>Manage Teachers</h2>
                <?php if($is_archived_view): ?>
                    <p style="color: #e67e22; font-weight:bold;">⚠️ Viewing Archived History: <?= $current_school_year ?></p>
                <?php else: ?>
                    <p>Add, view, edit, and manage teacher records.</p>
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
            
            <?php if (!$is_archived_view): ?>
            <div class="card-header-custom" onclick="toggleCard('addTeacherCard', 'icon-add')">
                <span>Add New Teacher</span>
                <span class="collapse-icon" id="icon-add">&#9660;</span>
            </div>

            <div id="addTeacherCard">
                <hr style="margin: 15px 0 25px 0; border: 0; border-top: 1px solid #e9ecef;">
                <form method="POST">
                    <div class="form-grid">
                        <div class="form-group"><label>Teacher ID</label><input type="text" name="teacher_id" required></div>
                        <div class="form-group"><label>First Name</label><input type="text" name="first_name" required></div>
                        <div class="form-group"><label>Last Name</label><input type="text" name="last_name" required></div>
                        <div class="form-group">
                            <label>Gender</label>
                            <select name="gender" required>
                                <option value="">Select Gender</option>
                                <option value="Male">Male</option>
                                <option value="Female">Female</option>
                            </select>
                        </div>
                        <div class="form-group"><label>Email</label><input type="email" name="email" required></div>
                        <div class="form-group"><label>Phone</label><input type="text" name="phone"></div>
                        <div class="form-group"><label>Address</label><input type="text" name="address"></div>
                    </div>
                    <button type="submit" name="add_teacher" class="btn btn-primary" style="margin-top: 10px;">Add Teacher</button>
                </form>
            </div>
            <?php endif; ?>
        </div>

        <div class="content-body">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom: 15px;">
                <h3>Teacher List (<?= $is_archived_view ? 'Archived' : 'Active' ?>)</h3>
                <input type="text" id="searchInput" class="search-input" placeholder="Search by Name or ID..." style="padding:10px; width:250px; border:1px solid #ced4da; border-radius:5px;">
            </div>
            <hr style="margin: 0 0 20px 0; border: 0; border-top: 1px solid #e9ecef;">
        
        
            <div class="table-container">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Teacher ID</th><th>Name</th><th>Email</th><th>Phone</th>
                            <?php if (!$is_archived_view): ?>
                            <th>Actions</th>
                            <?php endif; ?>
                        </tr>
                    </thead>
                    <tbody id="teacherTableBody">
                        <?php foreach ($teachers_array as $row) { ?>
                            <tr id="teacher-row-<?= $row['id'] ?>" class="teacher-row">
                                <td data-col="teacher_id"><?= htmlspecialchars($row['teacher_id']) ?></td>
                                <td data-col="name"><?= htmlspecialchars($row['last_name'] . ", " . $row['first_name']) ?></td>
                                <td data-col="email"><?= htmlspecialchars($row['email']) ?></td>
                                <td data-col="phone"><?= htmlspecialchars($row['phone']) ?></td>
                                
                                <?php if (!$is_archived_view): ?>
                                <td>
                                    <button class="btn btn-edit" onclick="openEditModal(<?= $row['id'] ?>)">Edit</button>
                                    <a href="teachers.php?resign_id=<?= $row['id'] ?>" onclick="return confirm('Are you sure you want to mark this teacher as Resigned? They will be removed from the active list but kept in history.');" class="btn btn-resign">Resign</a>
                                </td>
                                <?php endif; ?>
                            </tr>
                        <?php } ?>
                        <?php if (empty($teachers_array)) : ?>
                            <tr><td colspan="<?= $is_archived_view ? 4 : 5 ?>" style="text-align: center; padding: 20px;">No teachers found.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </main>

    <?php if (!$is_archived_view): ?>
    <div class="modal-overlay" id="editTeacherModal">
        <div class="modal-content">
            <div class="modal-header">
                <h4>Edit Teacher Record</h4>
                <button class="modal-close" onclick="closeEditModal()">&times;</button>
            </div>
            <form id="editTeacherForm">
                <div class="modal-body">
                    <input type="hidden" name="id" id="edit_id">
                    <input type="hidden" name="user_id" id="edit_user_id"> 
                    
                     <div class="form-grid">
                        <div class="form-group"><label>Teacher ID</label><input type="text" name="teacher_id" id="edit_teacher_id" required></div>
                        <div class="form-group"><label>First Name</label><input type="text" name="first_name" id="edit_first_name" required></div>
                        <div class="form-group"><label>Last Name</label><input type="text" name="last_name" id="edit_last_name" required></div>
                        
                        <div class="form-group">
                            <label>Gender</label>
                            <select name="gender" id="edit_gender" required>
                                <option value="">Select Gender</option>
                                <option value="Male">Male</option>
                                <option value="Female">Female</option>
                            </select>
                        </div>

                        <div class="form-group"><label>Email</label><input type="email" name="email" id="edit_email"></div>
                        <div class="form-group"><label>Phone</label><input type="text" name="phone" id="edit_phone"></div>
                        <div class="form-group"><label>Address</label><input type="text" name="address" id="edit_address"></div>
                        <div class="form-group"><label>New Password <small>(leave blank to keep current)</small></label><input type="password" name="password" id="edit_password"></div>
                    </div>
                </div>
                 <div id="modalStatus" class="modal-status"></div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" onclick="closeEditModal()">Cancel</button>
                    <button type="submit" class="btn btn-primary">Update Teacher</button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <script>
        const teachersData = <?= json_encode($teachers_array, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;
        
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

        <?php if (!$is_archived_view): ?>
        const modal = document.getElementById('editTeacherModal');
        const modalStatus = document.getElementById('modalStatus');
        const editForm = document.getElementById('editTeacherForm');

        function openEditModal(teacherId) {
            modalStatus.textContent = ''; 
            modalStatus.style.color = '#16a085'; 
            editForm.reset(); 

            const teacher = teachersData.find(t => t.id == teacherId);
            if (!teacher) { alert('Teacher data not found!'); return; }

            document.getElementById('edit_id').value = teacher.id;
            if(teacher.user_id) {
                document.getElementById('edit_user_id').value = teacher.user_id;
            } else {
                console.error("Missing user_id for teacher:", teacher);
                alert("Error: Could not load User ID. Please refresh page.");
            }

            document.getElementById('edit_teacher_id').value = teacher.teacher_id;
            document.getElementById('edit_first_name').value = teacher.first_name;
            document.getElementById('edit_last_name').value = teacher.last_name;
            document.getElementById('edit_gender').value = teacher.gender; 
            document.getElementById('edit_email').value = teacher.email;
            document.getElementById('edit_phone').value = teacher.phone;
            document.getElementById('edit_address').value = teacher.address;

            modal.style.display = 'flex';
        }

        function closeEditModal() {
            modal.style.display = 'none';
        }

        editForm.addEventListener('submit', function(e) {
            e.preventDefault();
            modalStatus.textContent = 'Updating...';
            modalStatus.style.color = '#16a085'; 

            const formData = new FormData(this);

            fetch('api_update_teacher.php', { 
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    modalStatus.textContent = 'Update successful!';
                    const teacherId = formData.get('id');
                    const row = document.getElementById(`teacher-row-${teacherId}`);
                    if (row) {
                         row.querySelector('[data-col="teacher_id"]').textContent = formData.get('teacher_id');
                         row.querySelector('[data-col="name"]').textContent = formData.get('last_name') + ', ' + formData.get('first_name');
                         row.querySelector('[data-col="email"]').textContent = formData.get('email');
                         row.querySelector('[data-col="phone"]').textContent = formData.get('phone');
                         
                         const index = teachersData.findIndex(t => t.id == teacherId);
                         if (index !== -1) {
                            teachersData[index].teacher_id = formData.get('teacher_id');
                            teachersData[index].first_name = formData.get('first_name');
                            teachersData[index].last_name = formData.get('last_name');
                            teachersData[index].gender = formData.get('gender'); 
                            teachersData[index].email = formData.get('email');
                            teachersData[index].phone = formData.get('phone');
                            teachersData[index].address = formData.get('address');
                         }
                    }
                    setTimeout(closeEditModal, 1500); 
                } else {
                    modalStatus.style.color = '#721c24'; 
                    modalStatus.textContent = 'Error: ' + data.message;
                }
            })
            .catch(error => {
                console.error('Error:', error);
                modalStatus.style.color = '#721c24';
                modalStatus.textContent = 'An unexpected error occurred.';
            });
        });

         modal.addEventListener('click', function(e) {
            if (e.target === modal) {
                closeEditModal();
            }
        });

        function toggleCard(cardId, iconId) {
            const card = document.getElementById(cardId);
            const icon = document.getElementById(iconId);
            
            if (card.style.display === "block") {
                card.style.display = "none";
                icon.classList.remove("rotated");
            } else {
                card.style.display = "block";
                icon.classList.add("rotated");
            }
        }
        <?php endif; ?>

        $("#searchInput").on("keyup", function() {
            var value = $(this).val().toLowerCase();
            $("#teacherTableBody tr").filter(function() {
                var idText = $(this).find('[data-col="teacher_id"]').text().toLowerCase();
                var nameText = $(this).find('[data-col="name"]').text().toLowerCase();
                var combined = idText + " " + nameText;
                $(this).toggle(combined.indexOf(value) > -1);
            });
        });
    </script>
</body>
</html>