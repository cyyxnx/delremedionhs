<?php
session_start();
if (!isset($_SESSION['role']) || $_SESSION['role'] != 'admin') {
    header("Location: ../login.php");
    exit;
}
include("../config/db.php");
include "../includes/admin_log.php";

// ============ 1. ARCHIVE LOGIC ============
$settings_query = $conn->query("SELECT current_school_year FROM system_settings WHERE id = 1");
$settings = $settings_query->fetch_assoc();
$active_school_year = $settings['current_school_year'] ?? '2025-2026';

if (!isset($_SESSION['school_year'])) {
    $_SESSION['school_year'] = $active_school_year;
}
$current_school_year = $_SESSION['school_year'];
$is_archived_view = ($current_school_year != $active_school_year);

// ============ FIX: Initialize Alert Message Variables ============
$alert_message = '';
$alert_type = '';

if (isset($_SESSION['flash_message'])) {
    $alert_message = $_SESSION['flash_message'];
    $alert_type = $_SESSION['flash_type'];
    unset($_SESSION['flash_message']);
    unset($_SESSION['flash_type']);
}

// ============ 2. DELETE LOGIC ============
if (!$is_archived_view && isset($_GET['delete_assignment_id'])) {
    $id_to_delete = intval($_GET['delete_assignment_id']);
    $stmt = $conn->prepare("DELETE FROM teacher_assignments WHERE id = ?");
    $stmt->bind_param("i", $id_to_delete);
    if ($stmt->execute()) {
        $_SESSION['flash_message'] = 'Assignment deleted successfully.';
        $_SESSION['flash_type'] = 'success';
    } else {
        $_SESSION['flash_message'] = 'Error deleting assignment.';
        $_SESSION['flash_type'] = 'danger';
    }
    header("Location: assignments.php");
    exit;
}

// ============ 3. FETCH DATA (Optimized) ============

// A. Fetch All Assignments
$join_type = $is_archived_view ? 'JOIN' : 'LEFT JOIN';

$query = "
    SELECT 
        s.id AS section_id, s.name AS section_name, s.grade_level_id,
        sub.id AS subject_id, sub.name AS subject_name,
        sub.type, sub.parent_subject_id,
        ta.id AS assignment_id, ta.teacher_id,
        t.first_name, t.last_name
    FROM sections s
    CROSS JOIN subjects sub
    $join_type teacher_assignments ta ON ta.section_id = s.id 
        AND ta.subject_id = sub.id 
        AND ta.school_year = '$current_school_year' 
    LEFT JOIN teachers t ON t.user_id = ta.teacher_id
    ORDER BY s.grade_level_id, s.name, sub.name
";
$assignments_result = mysqli_query($conn, $query);
$assignments_array = [];

// B. Fetch Sections
$sections_res = mysqli_query($conn, "SELECT id, name, is_special FROM sections ORDER BY name ASC");
$sections_array = mysqli_fetch_all($sections_res, MYSQLI_ASSOC);

// C. Filter Assignments Logic
while ($row = mysqli_fetch_assoc($assignments_result)) {
    // Find section details
    $section = null;
    foreach ($sections_array as $s) {
        if ($s['id'] == $row['section_id']) { $section = $s; break; }
    }
    if (!$section) continue;

    $section_is_special = ($section['is_special'] == 1);
    if ($row['parent_subject_id'] != null) continue; // Hide child subjects

    // Filter logic
    if ($row['type'] === 'regular') {
        $assignments_array[] = $row;
    } elseif ($row['type'] === 'special' && $section_is_special) {
        $assignments_array[] = $row;
    }
}

// D. Fetch Teachers
$teachers_res = mysqli_query($conn, "SELECT user_id, first_name, last_name FROM teachers ORDER BY last_name ASC");
$teachers_array = mysqli_fetch_all($teachers_res, MYSQLI_ASSOC);

// E. Fetch Grade Levels
$grades_res = mysqli_query($conn, "SELECT * FROM grade_levels ORDER BY id ASC");
$grade_levels = mysqli_fetch_all($grades_res, MYSQLI_ASSOC);

// F. Fetch Subjects Map (Optimized for JavaScript Dropdowns)
$all_subjects_res = mysqli_query($conn, "SELECT id, name, type, parent_subject_id FROM subjects ORDER BY name ASC");
$all_subjects = mysqli_fetch_all($all_subjects_res, MYSQLI_ASSOC);

$subjects_map = []; // array[section_id] = [subject_objects]
$extra_special_subjects = ['Farm Subject', 'Research'];

foreach ($sections_array as $sec) {
    $sid = $sec['id'];
    $is_special = ($sec['is_special'] == 1);
    $subjects_map[$sid] = [];

    foreach ($all_subjects as $sub) {
        if ($sub['parent_subject_id'] != null) continue; 
        
        if ($sub['type'] === 'regular') {
            $subjects_map[$sid][] = $sub;
        } elseif ($sub['type'] === 'special' && $is_special) {
            $subjects_map[$sid][] = $sub;
        } elseif ($is_special && in_array($sub['name'], $extra_special_subjects)) {
            $subjects_map[$sid][] = $sub;
        }
    }
}

$currentPage = basename($_SERVER['PHP_SELF']);
// Restored Full Sidebar Menu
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
    <title>Manage Assignments - Admin</title>
    <style>
    /* CSS Styles */
    * { margin: 0; padding: 0; box-sizing: border-box; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif; }
    body { background-color: #f0f2f5; color: #1a1a1a; }
    
    /* Header & Sidebar */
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
    .sidebar-toggle { background: #34495e; border: none; color: white; padding: 15px; width: 100%; cursor: pointer; font-size: 20px; text-align: left; }
    .sidebar-menu { padding: 20px 0; }
    .menu-item { display: flex; align-items: center; padding: 15px 20px; color: rgba(255,255,255,0.8); text-decoration: none; transition: all 0.2s; white-space: nowrap; }
    .menu-item:hover, .menu-item.active { background: #34495e; color: white; }
    .menu-item.active { border-left: 4px solid #16a085; }
    .menu-icon { width: 24px; min-width: 24px; height: 24px; margin-right: 15px; display: flex; align-items: center; justify-content: center; }
    .menu-text { font-size: 14px; font-weight: 500; }
    .sidebar.collapsed .menu-text { display: none; }
    .logout-section { position: absolute; bottom: 0; width: 100%; }
    .logout-btn { display: flex; align-items: center; padding: 15px 20px; color: rgba(255,255,255,0.8); text-decoration: none; background: #1a252f; transition: all 0.2s; white-space: nowrap; }
    
    /* Main Content */
    .main-content { margin-left: 250px; margin-top: 65px; padding: 30px; transition: margin-left 0.3s ease; min-height: calc(100vh - 65px); }
    .sidebar.collapsed ~ .main-content { margin-left: 65px; }
    .content-header { display: flex; justify-content: space-between; align-items: center; background: white; padding: 25px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.05); margin-bottom: 25px; }
    .content-body { background: white; padding: 25px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.05); }

    /* Tables & Buttons */
    .btn { padding: 8px 15px; border: none; border-radius: 5px; font-weight: 500; cursor: pointer; text-decoration: none; display: inline-block; font-size: 13px; }
    .btn-primary { background: #16a085; color: white; }
    .btn-edit { background: #f39c12; color: white; }
    .btn-delete { background: #e74c3c; color: white; }
    .btn-assign { background: #16a085; color: white; }
    .data-table { width: 100%; border-collapse: collapse; min-width: 600px; }
    .data-table th, .data-table td { padding: 12px 15px; text-align: left; border-bottom: 1px solid #e9ecef; }
    .data-table th { background: #f8f9fa; color: #2c3e50; font-weight: 600; text-transform: uppercase; font-size: 13px; }
    .table-scroll-container { max-height: 600px; overflow-y: auto; overflow-x: auto; border: 1px solid #e9ecef; border-radius: 5px; }
    .unassigned { color: #7f8c8d; font-style: italic; }
    .alert { padding: 15px; margin-bottom: 20px; border-radius: 5px; }
    .alert-success { background: #d4edda; color: #155724; border: 1px solid #c3e6cb; }
    .alert-danger { background: #f8d7da; color: #721c24; border: 1px solid #f5c6cb; }

    /* Modals */
    .modal-overlay { position: fixed; top: 0; left: 0; right: 0; bottom: 0; background: rgba(0,0,0,0.6); z-index: 1050; display: none; align-items: center; justify-content: center; }
    .modal-content { background: white; border-radius: 8px; width: 90%; max-width: 500px; max-height: 90vh; overflow-y: auto; box-shadow: 0 5px 15px rgba(0,0,0,0.3); }
    .modal-header { padding: 20px; border-bottom: 1px solid #e9ecef; display: flex; justify-content: space-between; align-items: center; }
    .modal-body { padding: 20px; }
    .modal-footer { padding: 15px 20px; text-align: right; border-top: 1px solid #e9ecef; }
    .form-group { margin-bottom: 15px; }
    .form-group label { display: block; margin-bottom: 8px; font-size: 14px; font-weight: 600; color: #495057; }
    .form-group select, .form-group input { width: 100%; padding: 10px; border: 1px solid #ced4da; border-radius: 5px; font-size: 14px; }
    .modal-status { padding: 0 20px 10px; font-size: 14px; min-height: 20px; }
    .btn-secondary { background: #6c757d; color: white; margin-left: 10px; }

    @media (max-width: 768px) {
        .header .school-name, .header .user-info { display: none; }
        .sidebar { width: 65px; }
        .sidebar .menu-text { display: none; }
        .main-content { margin-left: 65px; padding: 15px; }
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

    <main class="main-content">
        <div class="content-header">
            <div>
                <h2>Manage Assignments</h2>
                <?php if($is_archived_view): ?>
                    <p style="color: #e67e22; font-weight:bold;">⚠️ Viewing Archived History: <?= $current_school_year ?></p>
                <?php else: ?>
                    <p>Assign teachers to specific sections and subjects.</p>
                <?php endif; ?>
            </div>
            <?php if ($is_archived_view): ?>
                <a href="dashboard.php" style="color:#16a085; text-decoration:none; font-weight:600;">Current Session: <?= $active_school_year ?> 🔒</a>
            <?php endif; ?>
        </div>

        <?php if ($alert_message): ?>
            <div class="alert alert-<?= $alert_type ?>"><?= htmlspecialchars($alert_message) ?></div>
        <?php endif; ?>

        <div class="content-body">
            <div style="margin-bottom: 15px;">
                <select id="gradeFilter" onchange="filterAssignments()" style="padding: 10px; border: 1px solid #ced4da; border-radius: 5px; min-width: 200px;">
                    <option value="">All Grade Levels</option>
                    <?php foreach($grade_levels as $gl): ?>
                        <option value="<?= $gl['id'] ?>"><?= $gl['name'] ?></option>
                    <?php endforeach; ?>
                </select>
                
                <?php if (!$is_archived_view): ?>
                    <button class="btn btn-primary" style="float: right;" onclick="openAddModal()">+ Add New Assignment</button>
                <?php endif; ?>
            </div>

            <div class="table-scroll-container">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Section</th><th>Subject</th><th>Assigned Teacher</th>
                            <?php if (!$is_archived_view): ?>
                            <th style="width: 200px;">Actions</th>
                            <?php endif; ?>
                        </tr>
                    </thead>
                    <tbody id="assignmentTableBody">
                        <?php if (!empty($assignments_array)) { foreach ($assignments_array as $row) { ?>
                            <tr class="assignment-row" data-grade-id="<?= $row['grade_level_id'] ?>">
                                <td><?= htmlspecialchars($row['section_name']) ?></td>
                                <td><?= htmlspecialchars($row['subject_name']) ?></td>
                                <td>
                                    <?php if ($row['assignment_id']): ?>
                                        <?= htmlspecialchars($row['first_name'] . ' ' . $row['last_name']) ?>
                                    <?php else: ?>
                                        <span class="unassigned">Unassigned</span>
                                    <?php endif; ?>
                                </td>
                                
                                <?php if (!$is_archived_view): ?>
                                <td>
                                    <?php if ($row['assignment_id']): ?>
                                         <button class="btn btn-edit" onclick="openEditModal(<?= $row['assignment_id'] ?>, <?= $row['teacher_id'] ?>, <?= $row['section_id'] ?>, <?= $row['subject_id'] ?>)">Edit</button>
                                         <a href="assignments.php?delete_assignment_id=<?= intval($row['assignment_id']) ?>" onclick="return confirm('Are you sure you want to delete this assignment?');" class="btn btn-delete">Delete</a>
                                    <?php else: ?>
                                         <button class="btn btn-assign" onclick="openAddModal(<?= $row['section_id'] ?>, <?= $row['subject_id'] ?>)">Assign Teacher</button>
                                    <?php endif; ?>
                                </td>
                                <?php endif; ?>
                            </tr>
                        <?php }} else { ?>
                            <tr><td colspan="<?= $is_archived_view ? 3 : 4 ?>" style="text-align: center; padding: 20px;">No assignments found.</td></tr>
                        <?php } ?>
                    </tbody>
                </table>
            </div>
        </div>
    </main>

    <?php if (!$is_archived_view): ?>
    <div class="modal-overlay" id="addAssignmentModal">
        <div class="modal-content">
            <div class="modal-header">
                <h4>Add New Assignment</h4>
                <button type="button" class="modal-close" style="background:none; border:none; font-size:20px; cursor:pointer;" onclick="closeAddModal()">&times;</button>
            </div>
            <form id="addAssignmentForm">
                <div class="modal-body">
                    <div class="form-group">
                        <label for="add_teacher_id">Teacher</label>
                        <select name="teacher_id" id="add_teacher_id" required>
                            <option value="">-- Select Teacher --</option>
                            <?php foreach ($teachers_array as $t): ?>
                                <option value="<?= $t['user_id'] ?>"><?= htmlspecialchars($t['last_name'] . ', ' . $t['first_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="add_section_id">Section</label>
                        <select name="section_id" id="add_section_id" required>
                            <option value="">-- Select Section --</option>
                             <?php foreach ($sections_array as $s): ?>
                                <option value="<?= $s['id'] ?>"><?= htmlspecialchars($s['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="add_subject_id">Subject</label>
                        <select name="subject_id" id="add_subject_id" required>
                            <option value="">-- Select Subject --</option>
                        </select>
                    </div>
                </div>
                <div id="addModalStatus" class="modal-status"></div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" onclick="closeAddModal()">Cancel</button>
                    <button type="submit" class="btn btn-primary">Save Assignment</button>
                </div>
            </form>
        </div>
    </div>

    <div class="modal-overlay" id="editAssignmentModal">
        <div class="modal-content">
            <div class="modal-header">
                <h4>Edit Assignment</h4>
                <button type="button" class="modal-close" style="background:none; border:none; font-size:20px; cursor:pointer;" onclick="closeEditModal()">&times;</button>
            </div>
            <form id="editAssignmentForm">
                 <input type="hidden" name="assignment_id" id="edit_assignment_id">
                 <input type="hidden" name="section_id" id="edit_section_id">
                 <input type="hidden" name="subject_id" id="edit_subject_id">

                <div class="modal-body">
                    <div class="form-group">
                        <label>Section</label>
                        <input type="text" id="edit_section_name" disabled style="background:#e9ecef;">
                    </div>
                    <div class="form-group">
                        <label>Subject</label>
                        <input type="text" id="edit_subject_name" disabled style="background:#e9ecef;">
                    </div>
                    <div class="form-group">
                        <label for="edit_teacher_id">Change Teacher To</label>
                        <select name="teacher_id" id="edit_teacher_id" required>
                            <option value="">-- Select Teacher --</option>
                            <?php foreach ($teachers_array as $t): ?>
                                <option value="<?= $t['user_id'] ?>"><?= htmlspecialchars($t['last_name'] . ', ' . $t['first_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div id="editModalStatus" class="modal-status"></div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" onclick="closeEditModal()">Cancel</button>
                    <button type="submit" class="btn btn-primary">Update Assignment</button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

<script>
    // Pass PHP data to JS
    const assignmentsData = <?= json_encode($assignments_array, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
    const subjectsMap = <?= json_encode($subjects_map, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

    // Sidebar Logic
    const sidebar = document.getElementById('sidebar');
    function toggleSidebar() {
        sidebar.classList.toggle('collapsed');
        localStorage.setItem('sidebarCollapsed', sidebar.classList.contains('collapsed'));
    }
    if (localStorage.getItem('sidebarCollapsed') === 'true') sidebar.classList.add('collapsed');

    // Filter Logic
    function filterAssignments() {
        const selectedGrade = document.getElementById('gradeFilter').value;
        document.querySelectorAll('.assignment-row').forEach(row => {
            const rowGrade = row.getAttribute('data-grade-id');
            row.style.display = (selectedGrade === "" || rowGrade === selectedGrade) ? "" : "none";
        });
    }

    <?php if (!$is_archived_view): ?>
    // --- ADD MODAL LOGIC ---
    const addModal = document.getElementById('addAssignmentModal');
    const addForm = document.getElementById('addAssignmentForm');
    const addStatus = document.getElementById('addModalStatus');
    const sectionSelect = document.getElementById('add_section_id');
    const subjectSelect = document.getElementById('add_subject_id');

    // Populate Subject Dropdown based on Section
    function populateSubjects(sectionId) {
        subjectSelect.innerHTML = '<option value="">-- Select Subject --</option>';
        if (sectionId && subjectsMap[sectionId]) {
            subjectsMap[sectionId].forEach(sub => {
                const opt = document.createElement('option');
                opt.value = sub.id;
                opt.textContent = sub.name;
                subjectSelect.appendChild(opt);
            });
        }
    }

    // Manual Section Change
    sectionSelect.addEventListener('change', function() {
        populateSubjects(this.value);
    });

    // OPEN ADD MODAL
    function openAddModal(prefillSectionId = null, prefillSubjectId = null) {
        addForm.reset();
        addStatus.textContent = '';
        addStatus.style.color = 'inherit';

        if (prefillSectionId) {
            // 1. Set the Section
            sectionSelect.value = prefillSectionId;
            
            // 2. Populate Subjects immediately based on that section
            populateSubjects(prefillSectionId);
            
            // 3. If a subject ID is provided, set it now (options exist now)
            if (prefillSubjectId) {
                subjectSelect.value = prefillSubjectId;
            }
        } else {
            // Generic add - just clear subjects
            populateSubjects(""); 
        }

        addModal.style.display = 'flex';
    }

    function closeAddModal() { addModal.style.display = 'none'; }

    // SUBMIT ADD FORM (AJAX)
    addForm.addEventListener('submit', function(e) {
        e.preventDefault();
        addStatus.textContent = 'Saving...';
        addStatus.style.color = '#16a085';

        const formData = new FormData(this);
        fetch('api_add_assignment.php', { method: 'POST', body: formData })
        .then(res => res.json())
        .then(data => {
            if (data.success) {
                addStatus.textContent = 'Saved successfully! Reloading...';
                setTimeout(() => location.reload(), 1000);
            } else {
                addStatus.textContent = 'Error: ' + data.message;
                addStatus.style.color = '#e74c3c';
            }
        })
        .catch(err => {
            console.error(err);
            addStatus.textContent = 'An error occurred.';
            addStatus.style.color = '#e74c3c';
        });
    });

    // --- EDIT MODAL LOGIC ---
    const editModal = document.getElementById('editAssignmentModal');
    const editForm = document.getElementById('editAssignmentForm');
    const editStatus = document.getElementById('editModalStatus');

    function openEditModal(assignId, teachId, secId, subId) {
        editForm.reset();
        editStatus.textContent = '';
        editStatus.style.color = 'inherit';

        // Fill Data
        document.getElementById('edit_assignment_id').value = assignId;
        document.getElementById('edit_section_id').value = secId;
        document.getElementById('edit_subject_id').value = subId;
        document.getElementById('edit_teacher_id').value = teachId;

        // Find names for display
        const assignment = assignmentsData.find(a => a.assignment_id == assignId);
        if(assignment) {
            document.getElementById('edit_section_name').value = assignment.section_name;
            document.getElementById('edit_subject_name').value = assignment.subject_name;
        }
        
        editModal.style.display = 'flex';
    }

    function closeEditModal() { editModal.style.display = 'none'; }

    // SUBMIT EDIT FORM (AJAX)
    editForm.addEventListener('submit', function(e) {
        e.preventDefault();
        editStatus.textContent = 'Updating...';
        editStatus.style.color = '#16a085';

        const formData = new FormData(this);
        fetch('api_update_assignment.php', { method: 'POST', body: formData })
        .then(res => res.json())
        .then(data => {
            if (data.success) {
                editStatus.textContent = 'Updated successfully! Reloading...';
                setTimeout(() => location.reload(), 1000);
            } else {
                editStatus.textContent = 'Error: ' + data.message;
                editStatus.style.color = '#e74c3c';
            }
        })
        .catch(err => {
            console.error(err);
            editStatus.textContent = 'An error occurred.';
            editStatus.style.color = '#e74c3c';
        });
    });

    // Close on overlay click
    window.addEventListener('click', function(e) {
        if (e.target === addModal) closeAddModal();
        if (e.target === editModal) closeEditModal();
    });
    <?php endif; ?>
</script>
</body>
</html>