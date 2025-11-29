<?php
session_start();
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'teacher') {
    header("Location: ../login.php");
    exit;
}
include("../config/db.php");

// Get current teacher's ID from session's user_id
$user_id = intval($_SESSION['user_id']);

// FIX: Join the 'users' table to correctly fetch the username
$teacherRes = mysqli_query($conn, "
    SELECT 
        t.user_id, t.first_name, t.last_name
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

// ============ 1. ARCHIVE LOGIC (DATABASE DRIVEN) ============
// Fetch Active Year
$settings_query = $conn->query("SELECT current_school_year FROM system_settings WHERE id = 1");
$settings = $settings_query->fetch_assoc();
$active_school_year = $settings['current_school_year'] ?? '2025-2026';

// Check if user switched years via Dropdown
if (isset($_GET['school_year'])) {
    $_SESSION['school_year'] = $_GET['school_year'];
}

// Session Check
if (!isset($_SESSION['school_year'])) {
    $_SESSION['school_year'] = $active_school_year;
}
$current_school_year = $_SESSION['school_year'];
$is_archived_view = ($current_school_year != $active_school_year);

// ============ 2. FETCH SECTIONS (FILTERED BY YEAR) ============
$sql = "
    SELECT DISTINCT gl.id AS grade_id, gl.name AS grade_name
    FROM teacher_assignments ta
    INNER JOIN sections s ON ta.section_id = s.id
    INNER JOIN grade_levels gl ON s.grade_level_id = gl.id
    WHERE ta.teacher_id = $teacher_id AND ta.school_year = '$current_school_year'
    ORDER BY gl.id ASC
";
$grades = mysqli_query($conn, $sql);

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
    <title>My Sections</title>
    <style>
    /* All of your existing CSS remains unchanged */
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

    .sidebar{position:fixed;left:0;top:65px;bottom:0;width:250px;background:#2c3e50;transition:width 0.3s ease;overflow:hidden;z-index:999;}
    .sidebar.collapsed{width:65px;}
    .sidebar-toggle{background:#34495e;border:none;color:white;padding:15px;width:100%;cursor:pointer;font-size:20px;text-align:left;transition:background 0.2s;}
    .sidebar-toggle:hover{background:#3d5a73;}
    .sidebar-menu{padding:20px 0;}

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

    .content-body {
        background: white;
        padding: 25px;
        border-radius: 8px;
        box-shadow: 0 2px 4px rgba(0,0,0,0.05);
    }

    .section-list {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
        gap: 20px;
        list-style: none;
    }

    .section-card {
        background: linear-gradient(135deg, #f8f9fa 0%, #e9ecef 100%);
        border: 1px solid #dee2e6;
        border-radius: 8px;
        padding: 20px;
        text-decoration: none;
        color: #2c3e50;
        transition: all 0.3s;
        display: block;
    }

    .section-card:hover {
        transform: translateY(-3px);
        box-shadow: 0 4px 12px rgba(0,0,0,0.1);
        border-color: #16a085;
    }

    .section-card h3 {
        font-size: 18px;
        margin-bottom: 8px;
        color: #16a085;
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
        
        /* GRID: Adjust for narrow screens if necessary */
        .section-list {
            grid-template-columns: 1fr; /* Stack cards vertically on phones */
        }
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
                <div class="user-name"><?php echo htmlspecialchars($teacher['first_name'] . ' ' . $teacher['last_name']); ?></div>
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
        <div class="content-header" style="display:flex; justify-content:space-between; align-items:center;">
            <div>
                <h2>My Assigned Grade Levels</h2>
                <?php if($is_archived_view): ?>
                    <p style="color: #e67e22; font-weight:bold;">⚠️ Viewing Archived History: <?= $current_school_year ?></p>
                <?php endif; ?>
            </div>
            
            <div>
                <form method="GET" action="my_sections.php">
                    <label style="font-size: 12px; font-weight: 600; color: #7f8c8d; display: block; margin-bottom: 4px;">ACADEMIC SESSION</label>
                    <select name="school_year" onchange="this.form.submit()" style="padding: 8px 12px; border-radius: 6px; border: 1px solid #ddd; font-weight: 600; color: #2c3e50; cursor: pointer;">
                        <option value="<?= $active_school_year ?>" <?= $current_school_year == $active_school_year ? 'selected' : '' ?>>
                            <?= $active_school_year ?> (Active)
                        </option>
                        <?php
                        // Fetch years from grades table (history check)
                        $year_q = mysqli_query($conn, "SELECT DISTINCT school_year FROM grades WHERE school_year != '$active_school_year' ORDER BY school_year DESC");
                        while($yr = mysqli_fetch_assoc($year_q)): 
                        ?>
                            <option value="<?= $yr['school_year'] ?>" <?= $current_school_year == $yr['school_year'] ? 'selected' : '' ?>>
                                <?= $yr['school_year'] ?>
                            </option>
                        <?php endwhile; ?>
                    </select>
                </form>
            </div>
        </div>
        
        <div class="content-body">
            <?php if (mysqli_num_rows($grades) === 0): ?>
                <div class="empty-state">
                    <?php if($is_archived_view): ?>
                        <p>You had no assignments in the school year <?= $current_school_year ?>.</p>
                    <?php else: ?>
                        <p>You are not assigned to any grade levels yet.</p>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <ul class="section-list">
                    <?php while ($g = mysqli_fetch_assoc($grades)): ?>
                        <li>
                            <a href="view_grade.php?grade_id=<?= intval($g['grade_id']) ?>&school_year=<?= $current_school_year ?>" class="section-card">
                                <h3><?= htmlspecialchars($g['grade_name']) ?></h3>
                                <p style="color: #7f8c8d; font-size: 13px; margin-top: 8px;">View sections & students →</p>
                            </a>
                        </li>
                    <?php endwhile; ?>
                </ul>
            <?php endif; ?>
        </div>
    </div>

    <script>
        const sidebar = document.getElementById('sidebar');
        function toggleSidebar() {
            sidebar.classList.toggle('collapsed');
            localStorage.setItem('sidebarCollapsed', sidebar.classList.contains('collapsed'));
        }
        (function(){ if(localStorage.getItem('sidebarCollapsed')==='true') sidebar.classList.add('collapsed'); })();
    </script>
</body>
</html>