<?php
session_start();
if (!isset($_SESSION['role']) || $_SESSION['role'] != 'admin') {
    header("Location: ../login.php");
    exit;
}
include("../config/db.php");
include "../includes/admin_log.php";

// ============ 1. ARCHIVE LOGIC (DATABASE DRIVEN) ============
// Fetch Active Year
$settings_query = $conn->query("SELECT current_school_year FROM system_settings WHERE id = 1");
$settings = $settings_query->fetch_assoc();
$active_school_year = $settings['current_school_year'] ?? '2025-2026';

// Session Check
if (!isset($_SESSION['school_year'])) {
    $_SESSION['school_year'] = $active_school_year;
}
$current_school_year = $_SESSION['school_year'];
$is_archived_view = ($current_school_year != $active_school_year);

$alert_message = '';
$alert_type = '';

// ============ ACTIONS (ONLY ACTIVE YEAR) ============
if (!$is_archived_view) {

    // ADD SECTION
    if (isset($_POST['add_section'])) {
        $name = trim($_POST['name']);
        $grade_level_id = intval($_POST['grade_level_id']);
        $is_special = isset($_POST['is_special']) ? 1 : 0;

        $stmt_check = $conn->prepare("SELECT id FROM sections WHERE name = ? AND grade_level_id = ?");
        $stmt_check->bind_param("si", $name, $grade_level_id);
        $stmt_check->execute();

        if ($stmt_check->get_result()->num_rows > 0) {
            $alert_message = 'A section with this name already exists for the selected grade level.';
            $alert_type = 'danger';
        } else {
            $stmt_insert = $conn->prepare("INSERT INTO sections (name, grade_level_id, is_special) VALUES (?, ?, ?)");
            $stmt_insert->bind_param("sii", $name, $grade_level_id, $is_special);

            if ($stmt_insert->execute()) {
                // Auto-add Research & Farm Subject for special sections
                if ($is_special) {
                    $special_subjects = ['Research', 'Farm Subject'];
                    foreach ($special_subjects as $subj_name) {
                        $check = $conn->prepare("SELECT id FROM subjects WHERE name = ?");
                        $check->bind_param("s", $subj_name);
                        $check->execute();
                        $result = $check->get_result();

                        if ($result->num_rows == 0) {
                            $insert_subj = $conn->prepare("INSERT INTO subjects (name) VALUES (?)");
                            $insert_subj->bind_param("s", $subj_name);
                            $insert_subj->execute();
                        }
                    }
                }
                $current_admin = isset($_SESSION['username']) ? $_SESSION['username'] : 'System Admin';
                logAdminAction($current_admin, 'added_section', "Added section: $name");

                $_SESSION['flash_message'] = 'Section added successfully.';
                $_SESSION['flash_type'] = 'success';
            } else {
                $_SESSION['flash_message'] = 'Error adding section.';
                $_SESSION['flash_type'] = 'danger';
            }
            header("Location: sections.php");
            exit();
        }
    }

    // DELETE SECTION
    if (isset($_GET['delete'])) {
        $id = intval($_GET['delete']);
        
        // Get info for log
        $info_q = $conn->query("SELECT name FROM sections WHERE id=$id");
        $s_name = $info_q->fetch_assoc()['name'] ?? 'Unknown';

        $stmt = $conn->prepare("DELETE FROM sections WHERE id = ?");
        $stmt->bind_param("i", $id);

        if ($stmt->execute()) {
            $current_admin = isset($_SESSION['username']) ? $_SESSION['username'] : 'System Admin';
            logAdminAction($current_admin, 'deleted_section', "Deleted section: $s_name");

            $_SESSION['flash_message'] = 'Section deleted successfully.';
            $_SESSION['flash_type'] = 'success';
        } else {
            $_SESSION['flash_message'] = 'Error deleting section.';
            $_SESSION['flash_type'] = 'danger';
        }
        header("Location: sections.php");
        exit();
    }
}

// FLASH ALERTS
if (isset($_SESSION['flash_message'])) {
    $alert_message = $_SESSION['flash_message'];
    $alert_type = $_SESSION['flash_type'];
    unset($_SESSION['flash_message'], $_SESSION['flash_type']);
}

// FETCH DATA
// Sections are static structure, so we show all of them even in archive view,
// but we prevent editing them.
$sections = mysqli_query($conn, "SELECT s.id, s.name AS section_name, s.is_special, g.name AS grade_name 
                                 FROM sections s 
                                 JOIN grade_levels g ON s.grade_level_id = g.id 
                                 ORDER BY g.id, s.name ASC");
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
    <title>Manage Sections - Admin</title>
    <style>
    /* This CSS is consistent with your other application files */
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
    .content-header { background: white; display:flex; justify-content:space-between; align-items:center; padding: 25px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.05); margin-bottom: 25px; }
    .content-header h2 { font-size: 24px; color: #2c3e50; margin-bottom: 8px; }
    .content-header p { color: #7f8c8d; font-size: 14px; }
    .content-body { background: white; padding: 25px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.05); margin-bottom: 25px; }
    
    /* FORM ELEMENTS */
    .form-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; align-items: flex-end; }
    .form-group label { display: block; margin-bottom: 5px; font-weight: 500; color: #495057; font-size: 14px; }
    .form-group input, .form-group select { width: 100%; padding: 10px; border: 1px solid #ced4da; border-radius: 5px; font-size: 14px; }
    
    /* BUTTONS */
    .btn { padding: 10px 20px; border: none; border-radius: 5px; font-weight: 500; cursor: pointer; text-decoration: none; display: inline-block; text-align: center; }
    .btn-primary { background: #16a085; color: white; }
    .btn-primary:hover { background: #138f75; }
    .btn-edit { background: #f39c12; color: white; padding: 5px 10px; font-size: 12px; }
    .btn-delete { background: #e74c3c; color: white; padding: 5px 10px; font-size: 12px; }
    
    /* TABLES & ALERTS */
    .data-table { width: 100%; border-collapse: collapse; min-width: 600px; /* Ensure table structure remains on scroll */ }
    .data-table th, .data-table td { padding: 12px 15px; text-align: left; border-bottom: 1px solid #e9ecef; vertical-align: middle; }
    .data-table th { background: #f8f9fa; color: #2c3e50; font-weight: 600; font-size: 13px; text-transform: uppercase; }
    .data-table tr:hover { background: #f8f9fa; }
    .alert { padding: 15px; margin-bottom: 20px; border-radius: 5px; border: 1px solid transparent; }
    .alert-success { color: #155724; background-color: #d4edda; border-color: #c3e6cb; }
    .alert-danger { color: #721c24; background-color: #f8d7da; border-color: #f5c6cb; }
    
    /* FORM ACTIONS & CHECKBOX */
    .form-actions { display: flex; justify-content: space-between; align-items: center; margin-top: 15px; }
    .special-section-checkbox { display: flex; align-items: center; gap: 8px; background: #f8f9fa; border: 1px solid #dee2e6; border-radius: 8px; padding: 8px 12px; transition: all 0.3s ease; }
    .special-section-checkbox:hover { background: #e9f7fe; border-color: #b6e0fe; }
    .special-section-checkbox input[type="checkbox"] { width: 18px; height: 18px; accent-color: #16a085; cursor: pointer; }
    .special-section-checkbox label { font-size: 15px; color: #212529; cursor: pointer; }

    /* Collapsible Card Styles */
    .card-header-custom { display: flex; justify-content: space-between; align-items: center; cursor: pointer; font-size: 20px; /* Matches h3 size */ color: #2c3e50; font-weight: bold; user-select: none; }
    .card-header-custom:hover { opacity: 0.8; }
    .collapse-icon { font-size: 16px; transition: transform 0.3s ease; }
    .collapse-icon.rotated { transform: rotate(180deg); }
    /* Hidden by default */
    #addSectionCard { display: none; margin-top: 15px; }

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

        /* CONTENT HEADER: Stack elements if needed */
        .content-header { flex-direction: column; align-items: flex-start; gap: 10px; }
        
        /* SCROLLING: Handle table overflow safely */
        .content-body { overflow-x: auto; }

        /* FORM: Stack grid vertically */
        .form-grid { grid-template-columns: 1fr; gap: 10px; }
        
        /* FORM ACTIONS: Stack checkbox and button vertically */
        .form-actions { 
            flex-direction: column-reverse; /* Button below checkbox? Or just column */
            align-items: stretch; /* Full width items */
            gap: 15px;
        }
        .special-section-checkbox { justify-content: center; }
        .btn { width: 100%; }

        /* TABLE BUTTONS: Keep them small and inline */
        .data-table .btn { width: auto; display: inline-block; margin-right: 5px; }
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
        <div class="content-header">
            <div>
                <h2>Manage Sections</h2>
                <?php if($is_archived_view): ?>
                    <p style="color: #e67e22; font-weight:bold;">⚠️ Viewing Archived History: <?= $current_school_year ?></p>
                <?php else: ?>
                    <p>Add, edit, and delete class sections for each grade level.</p>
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
            <div class="card-header-custom" onclick="toggleCard('addSectionCard', 'icon-add-section')">
                <span>Add New Section</span>
                <span class="collapse-icon" id="icon-add-section">&#9660;</span>
            </div>

            <div id="addSectionCard">
                <hr style="margin: 15px 0 25px 0; border: 0; border-top: 1px solid #e9ecef;">
                <form method="POST" class="add-section-form">
                    <div class="form-grid">
                        <div class="form-group">
                            <input type="text" name="name" placeholder="Enter new section name..." required>
                        </div>
                        <div class="form-group">
                            <select name="grade_level_id" required>
                                <option value="">Select Grade Level</option>
                                <?php 
                                mysqli_data_seek($grade_levels, 0); 
                                while ($g = mysqli_fetch_assoc($grade_levels)) { ?>
                                    <option value="<?= $g['id'] ?>"><?= htmlspecialchars($g['name']) ?></option>
                                <?php } ?>
                            </select>
                        </div>
                    </div>

                    <div class="form-actions">
                        <div class="special-section-checkbox">
                            <input type="checkbox" id="is_special" name="is_special" value="1">
                            <label for="is_special">Special Section</label>
                        </div>
                        <button type="submit" name="add_section" class="btn btn-primary">Add Section</button>
                    </div>
                </form>
            </div>
            <?php endif; ?>
        </div>
        <div class="content-body"> 
            <div class="content-body" style="padding: 0; box-shadow: none;">
                <h3>Section List</h3>
                <hr style="margin: 15px 0 25px 0; border: 0; border-top: 1px solid #e9ecef;">
                <div style="overflow-x: auto;">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>ID</th><th>Section Name</th><th>Grade Level</th>
                                <?php if (!$is_archived_view): ?>
                                <th style="width: 200px;">Actions</th>
                                <?php endif; ?>
                            </tr>
                        </thead>
                        <tbody>
                        <?php while ($row = mysqli_fetch_assoc($sections)) { ?>
                            <tr>
                                <td><?= htmlspecialchars($row['id']) ?></td>
                                <td>
                                    <?= htmlspecialchars($row['section_name']) ?>
                                    <?php if (!empty($row['is_special']) && $row['is_special'] == 1): ?>
                                        <span class="badge bg-info text-dark ms-2" style="border-radius: 10px; font-size: 12px; padding: 4px 8px; background-color:#d1ecf1;">
                                            Special Section
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td><?= htmlspecialchars($row['grade_name']) ?></td>
                                
                                <?php if (!$is_archived_view): ?>
                                <td>
                                    <button 
                                        class="btn btn-edit" 
                                        onclick="openEditModal(<?= $row['id'] ?>, '<?= htmlspecialchars(addslashes($row['section_name'])) ?>', '<?= htmlspecialchars(addslashes($row['grade_name'])) ?>', <?= $row['is_special'] ?>)">
                                        Edit
                                    </button>
                                    <a href="sections.php?delete=<?= $row['id'] ?>" onclick="return confirm('Are you sure you want to delete this section?');" class="btn btn-delete">Delete</a>
                                </td>
                                <?php endif; ?>
                            </tr>
                        <?php } ?>
                    </tbody>

                    </table>
                </div>
            </div>
        </div>
    </main>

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

    <?php if (!$is_archived_view): ?>
        <div id="editSectionModal" class="modal" style="display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(0,0,0,0.4); align-items:center; justify-content:center; z-index: 1050;">
        <div class="modal-content" style="background:#fff; padding:25px; border-radius:10px; width:400px; box-shadow:0 4px 10px rgba(0,0,0,0.2); position:relative;">
            <h3 style="margin-bottom:15px; color:#2c3e50;">Edit Section</h3>
            <form id="editSectionForm">
                <input type="hidden" name="id" id="edit_id">

                <div class="form-group" style="margin-bottom:15px;">
                    <label for="edit_name">Section Name</label>
                    <input type="text" name="name" id="edit_name" class="form-control" required style="width:100%; padding:8px; border:1px solid #ccc; border-radius:5px;">
                </div>

                <div class="form-group" style="margin-bottom:15px;">
                    <label for="edit_grade">Grade Level</label>
                    <select name="grade_level_id" id="edit_grade" required style="width:100%; padding:8px; border:1px solid #ccc; border-radius:5px;">
                        <?php
                        $grade_levels2 = mysqli_query($conn, "SELECT * FROM grade_levels ORDER BY id ASC");
                        while ($g = mysqli_fetch_assoc($grade_levels2)) {
                            echo "<option value='{$g['id']}'>" . htmlspecialchars($g['name']) . "</option>";
                        }
                        ?>
                    </select>
                </div>

                <div class="form-group" style="margin-bottom:15px;">
                    <label><input type="checkbox" id="edit_is_special" name="is_special" value="1"> Special Section</label>
                </div>

                <div style="display:flex; justify-content:flex-end; gap:10px;">
                    <button type="button" onclick="closeEditModal()" class="btn btn-delete" style="padding:8px 12px;">Cancel</button>
                    <button type="submit" class="btn btn-primary" style="padding:8px 12px;">Save Changes</button>
                </div>
            </form>
        </div>
    </div>

    <script>
    function openEditModal(id, name, gradeName, isSpecial) {
        document.getElementById('edit_id').value = id;
        document.getElementById('edit_name').value = name;
        document.getElementById('edit_is_special').checked = (isSpecial == 1);

        // Match grade by name
        const gradeSelect = document.getElementById('edit_grade');
        for (let i = 0; i < gradeSelect.options.length; i++) {
            if (gradeSelect.options[i].text === gradeName) {
                gradeSelect.selectedIndex = i;
                break;
            }
        }

        document.getElementById('editSectionModal').style.display = 'flex';
    }

    function closeEditModal() {
        document.getElementById('editSectionModal').style.display = 'none';
    }

    document.getElementById('editSectionForm').addEventListener('submit', function(e) {
        e.preventDefault();

        const formData = new FormData(this);
        fetch('api_update_section.php', {
            method: 'POST',
            body: formData
        })
        .then(res => res.json())
        .then(data => {
            alert(data.message);
            if (data.status === 'success') location.reload();
        })
        .catch(err => console.error(err));
    });

    // --- Toggle Card Logic ---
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
    </script>
    <?php endif; ?>

</body>
</html>