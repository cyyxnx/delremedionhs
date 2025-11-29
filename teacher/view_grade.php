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

// 1. Determine Context (URL/Session)
$context_year = isset($_GET['school_year']) ? $_GET['school_year'] : ($_SESSION['school_year'] ?? $active_school_year);
$_SESSION['school_year'] = $context_year; // Ensure session reflects URL context

$current_school_year = $context_year;
$is_archived_view = ($current_school_year != $active_school_year);
// ==========================================================


$grade_id = isset($_GET['grade_id']) ? intval($_GET['grade_id']) : 0;
if ($grade_id <= 0) {
    header("Location: my_sections.php");
    exit;
}

// Get current teacher's ID from session's user_id
$user_id = intval($_SESSION['user_id']);

// FIX: Join the 'users' table to correctly fetch the username
$teacherRes = mysqli_query($conn, "
    SELECT 
        t.user_id, t.first_name, t.last_name, u.username 
    FROM teachers t 
    JOIN users u ON t.user_id = u.id 
    WHERE t.user_id = $user_id
");

$teacher = mysqli_fetch_assoc($teacherRes);
if (!$teacher) {
    // If the teacher record doesn't exist, log out the user
    session_destroy();
    header("Location: ../login.php");
    exit; 
}
$teacher_id = intval($teacher['user_id']);

// Get grade name
$gRes = mysqli_query($conn, "SELECT name FROM grade_levels WHERE id = $grade_id");
$gRow = mysqli_fetch_assoc($gRes);
$grade_name = $gRow ? $gRow['name'] : 'Grade';

// Fetch Section + Subject pairs this teacher handles in this grade (FILTERED BY YEAR)
$sql = "
    SELECT 
        s.id AS section_id,
        s.name AS section_name,
        sub.id AS subject_id,
        sub.name AS subject_name
    FROM teacher_assignments ta
    INNER JOIN sections s ON ta.section_id = s.id
    INNER JOIN subjects sub ON ta.subject_id = sub.id
    WHERE ta.teacher_id = $teacher_id
      AND s.grade_level_id = $grade_id
      AND ta.school_year = '$current_school_year' -- CRUCIAL FILTER
      AND sub.parent_subject_id IS NULL 
    ORDER BY s.name ASC, sub.name ASC
";

$rows = mysqli_query($conn, $sql);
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
    <title>Sections • <?= htmlspecialchars($grade_name) ?></title>
    <style>
    /* [Existing CSS preserved] */
    * {
        margin: 0;
        padding: 0;
        box-sizing: border-box;
        font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
    }

    body {
        background-color: #f0f2f5;
        color: #1a1a1a;
    }

    .header {
        background: linear-gradient(135deg, #16a085 0%, #0e8c73 100%);
        padding: 0 20px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        height: 65px;
        box-shadow: 0 2px 8px rgba(0,0,0,0.1);
        position: fixed;
        top: 0;
        left: 0;
        right: 0;
        z-index: 1000;
    }

    .header-left {
        display: flex;
        align-items: center;
        gap: 15px;
    }

    .school-logo {
        width: 45px;
        height: 45px;
        background: white;
        border-radius: 50%;
        display: flex;
        align-items: center;
        justify-content: center;
    }

    .logo-image {
        width: 100%;
        height: 100%;
        object-fit: contain;
    }

    .school-name {
        color: white;
        font-size: 16px;
        font-weight: 600;
        letter-spacing: 0.5px;
    }

    .header-right {
        display: flex;
        align-items: center;
        gap: 15px;
    }

    .user-info {
        text-align: right;
    }

    .user-name {
        color: white;
        font-size: 14px;
        font-weight: 600;
    }

    .user-role {
        color: rgba(255,255,255,0.8);
        font-size: 12px;
    }

    .user-avatar {
        width: 40px;
        height: 40px;
        background: #3bc9b0;
        border-radius: 50%;
        display: flex;
        align-items: center;
        justify-content: center;
        color: white;
        font-weight: 600;
        font-size: 16px;
    }

    .sidebar {
        position: fixed;
        left: 0;
        top: 65px;
        bottom: 0;
        width: 250px;
        background: #2c3e50;
        transition: width 0.3s ease;
        overflow: hidden;
        z-index: 999;
    }

    .sidebar.collapsed {
        width: 65px;
    }

    .sidebar-toggle {
        background: #34495e;
        border: none;
        color: white;
        padding: 15px;
        width: 100%;
        cursor: pointer;
        font-size: 20px;
        text-align: left;
        transition: background 0.2s;
    }

    .sidebar-toggle:hover {
        background: #3d5a73;
    }

    .sidebar-menu {
        padding: 20px 0;
    }

    .menu-item {
        display: flex;
        align-items: center;
        padding: 15px 20px;
        color: rgba(255,255,255,0.8);
        text-decoration: none;
        transition: all 0.2s;
        white-space: nowrap;
    }

    .menu-item:hover {
        background: #34495e;
        color: white;
    }

    .menu-item.active {
        background: #34495e;
        color: white;
        border-left: 4px solid #16a085;
    }

    .menu-icon {
        width: 24px;
        min-width: 24px;
        height: 24px;
        margin-right: 15px;
        display: flex;
        align-items: center;
        justify-content: center;
    }

    .menu-text {
        font-size: 14px;
        font-weight: 500;
    }

    .sidebar.collapsed .menu-text {
        display: none;
    }
    
    .sidebar.collapsed .menu-icon {
        margin-right: 0;
    }
    
    .logout-section {
        position: absolute;
        bottom: 0;
        width: 100%;
    }

    .logout-btn {
        display: flex;
        align-items: center;
        padding: 15px 20px;
        color: rgba(255,255,255,0.8);
        text-decoration: none;
        background: #1a252f;
        transition: all 0.2s;
        white-space: nowrap;
    }
    
    .logout-btn:hover {
        background: #243442;
        color: white;
    }

    .main-content {
        margin-left: 250px;
        margin-top: 65px;
        padding: 30px;
        transition: margin-left 0.3s ease;
        min-height: calc(100vh - 65px);
    }

    .sidebar.collapsed ~ .main-content {
        margin-left: 65px;
    }

    .content-header {
        background: white;
        padding: 25px;
        border-radius: 8px;
        box-shadow: 0 2px 4px rgba(0,0,0,0.05);
        margin-bottom: 25px;
    }

    .content-header h2 {
        font-size: 24px;
        color: #2c3e50;
        margin-bottom: 8px;
    }

    .content-header p {
        color: #7f8c8d;
        font-size: 14px;
    }
    
    .content-header .breadcrumb {
        font-size: 14px;
        margin-bottom: 10px;
    }

    .content-header .breadcrumb a {
        color: #16a085;
        text-decoration: none;
        font-weight: 500;
    }

    .content-header .breadcrumb a:hover {
        text-decoration: underline;
    }

    .content-header .breadcrumb span {
        color: #7f8c8d;
        margin: 0 8px;
    }

    .content-body {
        background: white;
        padding: 25px;
        border-radius: 8px;
        box-shadow: 0 2px 4px rgba(0,0,0,0.05);
    }

    .students-table {
        width: 100%;
        border-collapse: collapse;
    }

    .students-table th,
    .students-table td {
        padding: 15px;
        text-align: left;
        border-bottom: 1px solid #e9ecef;
    }

    .students-table th {
        background: #f8f9fa;
        color: #2c3e50;
        font-weight: 600;
        font-size: 13px;
        text-transform: uppercase;
        letter-spacing: 0.5px;
    }

    .students-table tr:hover {
        background: #f8f9fa;
    }
    
    .btn-grade {
        background: #16a085;
        color: white;
        padding: 8px 16px;
        border-radius: 5px;
        text-decoration: none;
        font-size: 13px;
        font-weight: 500;
        transition: background 0.2s;
        display: inline-block;
    }

    .btn-grade:hover {
        background: #138f75;
    }

    .empty-state {
            text-align: center;
            padding: 40px;
            color: #7f8c8d;
    }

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
        .content-body { overflow-x: auto; }
        
        /* Ensure table retains structure when scrolling */
        .students-table { min-width: 600px; }
        
        /* BREADCRUMBS: Smaller font on mobile */
        .content-header .breadcrumb { font-size: 12px; }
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
            <div class="breadcrumb">
                <a href="my_sections.php">Grade Levels</a>
                <span>/</span>
                <b style="color:#2c3e50"><?= htmlspecialchars($grade_name) ?></b>
            </div>
            <div style="display: flex; justify-content: space-between; align-items: center;">
                <div>
                    <h2>Assigned Sections</h2>
                    <?php if($is_archived_view): ?>
                        <p style="color: #e67e22; font-weight:bold;">⚠️ Viewing Archived History: <?= $current_school_year ?></p>
                    <?php else: ?>
                         <p>Manage grades for the sections and subjects you are currently assigned.</p>
                    <?php endif; ?>
                </div>
                 <div>
                    <a href="dashboard.php" style="font-size:13px; color:#16a085; text-decoration:none; font-weight:600;">
                        Current Session: <?= $current_school_year ?> 
                        <?= $is_archived_view ? '🔒' : '✅' ?>
                    </a>
                </div>
            </div>
        </div>
        
        <div class="content-body">
            <?php if (mysqli_num_rows($rows) === 0): ?>
                <div class="empty-state">
                    <p>You have no assigned sections or subjects for this grade level in the year <?= $current_school_year ?>.</p>
                </div>
            <?php else: ?>
                <table class="students-table">
                    <thead>
                        <tr>
                            <th>Section</th>
                            <th>Subject</th>
                            <th style="width: 150px;">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php while ($r = mysqli_fetch_assoc($rows)): ?>
                            <tr>
                                <td><?= htmlspecialchars($r['section_name']) ?></td>
                                <td><?= htmlspecialchars($r['subject_name']) ?></td>
                                <td>
                                    <?php 
                                        // The 'View Students' button will pass the school year context 
                                        $view_url = "view_students.php?section_id=" . intval($r['section_id']) . 
                                                    "&subject_id=" . intval($r['subject_id']) . 
                                                    "&school_year=" . urlencode($current_school_year);
                                    ?>
                                    <a href="<?= $view_url ?>" class="btn-grade">
                                        View Students
                                    </a>
                                </td>
                            </tr>
                        <?php endwhile; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    </div>

    <script>
        const sidebar = document.getElementById('sidebar');

        /**
         * Toggles the sidebar's collapsed state and saves the preference.
         */
        function toggleSidebar() {
            sidebar.classList.toggle('collapsed');
            const isCollapsed = sidebar.classList.contains('collapsed');
            localStorage.setItem('sidebarCollapsed', isCollapsed);
        }

        /**
         * Checks for a saved sidebar state on page load and applies it.
         */
        (function() {
            const savedState = localStorage.getItem('sidebarCollapsed');
            if (savedState === 'true') {
                sidebar.classList.add('collapsed');
            }
        })();
    </script>
</body>
</html>