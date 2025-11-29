<?php
session_start();
if (!isset($_SESSION['role']) || $_SESSION['role'] != 'admin') {
    header("Location: ../login.php");
    exit;
}
include("../config/db.php");

// ============ 1. ARCHIVE LOGIC (FIXED) ============

// A. Fetch Active Year from Database
$settings_query = $conn->query("SELECT current_school_year FROM system_settings WHERE id = 1");
$settings = $settings_query->fetch_assoc();
$active_school_year = $settings['current_school_year'] ?? '2025-2026';

// B. Handle Year Switching & Force Sync
if (isset($_GET['school_year'])) {
    $_SESSION['school_year'] = $_GET['school_year'];
} else {
    // FORCE sync with Database Active Year on page load to prevent "stuck" sessions
    $_SESSION['school_year'] = $active_school_year;
}

$current_school_year = $_SESSION['school_year'];
$is_archived_view = ($current_school_year != $active_school_year);

// ---------------------------------------------------------
// 2. HANDLE FORM SUBMISSIONS
// ---------------------------------------------------------
$alert_message = '';
$alert_type = '';

if (!$is_archived_view && $_SERVER['REQUEST_METHOD'] == 'POST') {
    
    // --- A. ASSIGN SINGLE ADVISER ---
    if (isset($_POST['assign_adviser'])) {
        $section_id = intval($_POST['section_id']);
        $teacher_id = $_POST['teacher_id'];

        // If teacher_id is empty, set to NULL (removes adviser)
        $adviser_value = empty($teacher_id) ? "NULL" : "'" . mysqli_real_escape_string($conn, $teacher_id) . "'";

        $update_sql = "UPDATE sections SET adviser_id = $adviser_value WHERE id = $section_id";
        
        if (mysqli_query($conn, $update_sql)) {
            $alert_message = 'Adviser updated successfully.';
            $alert_type = 'success';
        } else {
            $alert_message = 'Error updating adviser: ' . mysqli_error($conn);
            $alert_type = 'danger';
        }
    }

    // --- B. CLEAR ALL ADVISERS (NEW FEATURE) ---
    // This fixes the issue if the rollover didn't clear them automatically
    if (isset($_POST['clear_all_advisers'])) {
        if (mysqli_query($conn, "UPDATE sections SET adviser_id = NULL")) {
            $alert_message = 'All advisory assignments have been reset for the new school year.';
            $alert_type = 'success';
        } else {
            $alert_message = 'Error resetting advisers: ' . mysqli_error($conn);
            $alert_type = 'danger';
        }
    }
}

// ---------------------------------------------------------
// 3. FETCH DATA
// ---------------------------------------------------------

// Fetch Teachers (Only Active ones)
if (!$is_archived_view) {
    $teachers_result = mysqli_query($conn, "SELECT id, first_name, last_name FROM teachers WHERE status = 'Active' ORDER BY last_name ASC");
} else {
    $teachers_result = mysqli_query($conn, "SELECT id, first_name, last_name FROM teachers ORDER BY last_name ASC");
}

$teachers_list = [];
while ($row = mysqli_fetch_assoc($teachers_result)) {
    $teachers_list[] = $row;
}

// Fetch Sections
$sections_sql = "SELECT 
                    sections.id, 
                    sections.name AS section_name, 
                    sections.grade_level_id, 
                    sections.adviser_id,
                    grade_levels.name AS grade_name
                 FROM sections 
                 JOIN grade_levels ON sections.grade_level_id = grade_levels.id 
                 ORDER BY grade_levels.id ASC, sections.name ASC";
$sections_result = mysqli_query($conn, $sections_sql);


// ---------------------------------------------------------
// 4. MENU ITEMS
// ---------------------------------------------------------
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
    <title>Advisory Class - Admin</title>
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
    
    .content-header { display: flex; justify-content: space-between; align-items: center; background: white; padding: 25px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.05); margin-bottom: 25px; }
    .content-header h2 { font-size: 24px; color: #2c3e50; margin: 0; }
    .content-header p { color: #7f8c8d; font-size: 14px; margin: 0; }
    
    .content-body { background: white; padding: 25px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.05); margin-bottom: 25px; }
    
    /* TABLE STYLES */
    .data-table { width: 100%; border-collapse: collapse; min-width: 600px; /* Forces table structure */ }
    .data-table th, .data-table td { padding: 12px 15px; text-align: left; border-bottom: 1px solid #e9ecef; vertical-align: middle; }
    .data-table th { background: #f8f9fa; color: #2c3e50; font-weight: 600; font-size: 13px; text-transform: uppercase; }
    .data-table tr:hover { background: #f8f9fa; }
    
    .adviser-select { width: 100%; padding: 8px; border: 1px solid #ced4da; border-radius: 5px; font-size: 14px; cursor: pointer;}
    .btn { padding: 8px 15px; border: none; border-radius: 5px; font-weight: 500; cursor: pointer; text-decoration: none; display: inline-block; text-align: center; }
    .btn-update { background: #16a085; color: white; font-size: 13px; }
    .btn-update:hover { background: #138f75; }
    .btn-disabled { background: #bdc3c7; color: #fff; cursor: not-allowed; pointer-events: none; }
    
    .btn-reset { background: #e74c3c; color: white; font-size: 13px; }
    .btn-reset:hover { background: #c0392b; }

    .alert { padding: 15px; margin-bottom: 20px; border-radius: 5px; border: 1px solid transparent; }
    .alert-success { color: #155724; background-color: #d4edda; border-color: #c3e6cb; }
    .alert-danger { color: #721c24; background-color: #f8d7da; border-color: #f5c6cb; }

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

        /* CONTENT HEADER: Stack items */
        .content-header { flex-direction: column; align-items: flex-start; gap: 10px; }
        
        /* SCROLLING: Handle table overflow safely */
        .content-body { overflow-x: auto; }
        
        /* CONTROLS: Easier touch targets */
        .adviser-select { margin-bottom: 5px; }
        
        /* BUTTONS: Full width on mobile for better touch, unless inside table */
        .btn { width: 100%; margin-bottom: 5px; }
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
                <h2>Advisory Class Assignments</h2>
                <?php if($is_archived_view): ?>
                    <p style="color: #e67e22; font-weight:bold;">⚠️ Viewing Archived History: <?= $current_school_year ?></p>
                <?php else: ?>
                    <p>Assign a teacher to oversee each section/class (Active Year).</p>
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
            <div style="display:flex; justify-content:space-between; align-items:center;">
                <h3>Assignments List</h3>
                
                <?php if (!$is_archived_view): ?>
                    <form method="POST" onsubmit="return confirm('⚠️ WARNING: This will remove ALL advisers from ALL sections for this school year. Are you sure?');">
                        <button type="submit" name="clear_all_advisers" class="btn btn-reset">Reset / Clear All Advisers</button>
                    </form>
                <?php endif; ?>
            </div>
            
            <hr style="margin: 15px 0 25px 0; border: 0; border-top: 1px solid #e9ecef;">
            
            <div style="overflow-x: auto;">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Grade Level</th>
                            <th>Section Name</th>
                            <th style="width: 40%;">Assigned Adviser</th>
                            <th style="width: 150px;">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php while ($section = mysqli_fetch_assoc($sections_result)): ?>
                        <tr>
                            <td><?= htmlspecialchars($section['grade_name']) ?></td>
                            <td><?= htmlspecialchars($section['section_name']) ?></td>
                            
                            <form method="POST" action="">
                                <td>
                                    <input type="hidden" name="section_id" value="<?= $section['id'] ?>">
                                    
                                    <?php if (!$is_archived_view): ?>
                                        <select name="teacher_id" class="adviser-select">
                                            <option value="">-- No Adviser Assigned --</option>
                                            <?php foreach ($teachers_list as $teacher): ?>
                                                <?php 
                                                $selected = ($teacher['id'] == $section['adviser_id']) ? 'selected' : ''; 
                                                ?>
                                                <option value="<?= $teacher['id'] ?>" <?= $selected ?>>
                                                    <?= htmlspecialchars($teacher['last_name'] . ", " . $teacher['first_name']) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    <?php else: ?>
                                        <?php
                                            // Archive View: Just display the text
                                            $found_adviser = "No Adviser Assigned";
                                            foreach ($teachers_list as $t) {
                                                if ($t['id'] == $section['adviser_id']) {
                                                    $found_adviser = htmlspecialchars($t['last_name'] . ", " . $t['first_name']);
                                                    break;
                                                }
                                            }
                                            echo "<span style='color:#555; font-weight:500;'>" . $found_adviser . "</span>";
                                        ?>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if (!$is_archived_view): ?>
                                        <button type="submit" name="assign_adviser" class="btn btn-update">Save</button>
                                    <?php else: ?>
                                        <button type="button" class="btn btn-disabled" disabled>Locked</button>
                                    <?php endif; ?>
                                </td>
                            </form>
                        </tr>
                        <?php endwhile; ?>
                    </tbody>
                </table>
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

</body>
</html>