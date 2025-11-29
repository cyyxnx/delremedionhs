<?php
session_start();
if ($_SESSION['role'] != 'student') {
    header("Location: ../login.php");
    exit;
}
include("../config/db.php");

$user_id = $_SESSION['user_id'];
$currentPage = 'my_teacher.php'; 

// ============ 1. ARCHIVE LOGIC ============

// 1. Fetch Active Year
$settings_query = $conn->query("SELECT current_school_year FROM system_settings WHERE id = 1");
$settings = $settings_query->fetch_assoc();
$active_school_year = $settings['current_school_year'] ?? '2025-2026';

// 2. Check if user switched years
if (isset($_GET['school_year'])) {
    $_SESSION['student_school_year_teacher'] = $_GET['school_year']; 
} elseif (!isset($_SESSION['student_school_year_teacher'])) {
    $_SESSION['student_school_year_teacher'] = $active_school_year;
}

$current_school_year = $_SESSION['student_school_year_teacher'];
$is_archived_view = ($current_school_year != $active_school_year);

// =========================================================================

// STEP 1: GET STUDENT INFO
$studentQuery = "SELECT id, student_id, first_name, last_name, section_id FROM students WHERE user_id = ?";
$stmt = mysqli_prepare($conn, $studentQuery);
mysqli_stmt_bind_param($stmt, "i", $user_id);
mysqli_stmt_execute($stmt);
$studentResult = mysqli_stmt_get_result($stmt);
$studentRow = mysqli_fetch_assoc($studentResult);

$student_primary_id = $studentRow['id'];
$current_section_id = $studentRow['section_id'] ?? 0;
$fullName = htmlspecialchars($studentRow['first_name'] . ' ' . $studentRow['last_name']);

// --- Fetch Historical Years ---
$available_years = [];
// Use grades table to find years the student was active
$year_q = mysqli_query($conn, "SELECT DISTINCT school_year FROM grades WHERE student_id = '$student_primary_id' ORDER BY school_year DESC");

while($yr = mysqli_fetch_assoc($year_q)){
    $available_years[] = $yr['school_year'];
}
if (!in_array($active_school_year, $available_years)) {
    array_unshift($available_years, $active_school_year);
}
$available_years = array_unique($available_years);

// =========================================================================

// STEP 2: DETERMINE TARGET SECTION FOR THE SELECTED YEAR
// We must find out which section the student was in during the selected year.

$query_section_id = 0;

if ($is_archived_view) {
    // ARCHIVE VIEW: Look up section from grades history
    $hist_q = mysqli_query($conn, "SELECT DISTINCT section_name FROM grades WHERE student_id = '$student_primary_id' AND school_year = '$current_school_year' LIMIT 1");
    
    if ($hist_row = mysqli_fetch_assoc($hist_q)) {
        $hist_section_name = mysqli_real_escape_string($conn, $hist_row['section_name']);
        // Resolve Name back to ID
        $sec_id_q = mysqli_query($conn, "SELECT id FROM sections WHERE name = '$hist_section_name'");
        if ($sec_id_row = mysqli_fetch_assoc($sec_id_q)) {
            $query_section_id = $sec_id_row['id'];
        }
    }
} else {
    // ACTIVE VIEW: Use current section
    $query_section_id = $current_section_id;
}

// =========================================================================

// STEP 3: FETCH ADVISER AND TEACHERS (Using $query_section_id)

$adviser = null;
$result = false; // Teachers result

if ($query_section_id > 0) {

    // --- A. GET ADVISER ---
    if (!$is_archived_view) {
        // ACTIVE: Get directly from sections table
        $adviserQuery = "
            SELECT t.first_name, t.last_name, t.email, t.phone
            FROM sections s
            INNER JOIN teachers t ON s.adviser_id = t.id
            WHERE s.id = ? LIMIT 1
        ";
        $stmtAdviser = mysqli_prepare($conn, $adviserQuery);
        mysqli_stmt_bind_param($stmtAdviser, "i", $query_section_id);
        mysqli_stmt_execute($stmtAdviser);
        $adviserResult = mysqli_stmt_get_result($stmtAdviser);
        $adviser = mysqli_fetch_assoc($adviserResult);
    } else {
        // ARCHIVE: Attempt to find who was assigned 'Advisory' subject for this section + year
        $adviserQuery = "
            SELECT t.first_name, t.last_name, t.email, t.phone
            FROM teacher_assignments ta
            INNER JOIN teachers t ON ta.teacher_id = t.user_id
            INNER JOIN subjects s ON ta.subject_id = s.id
            WHERE ta.section_id = ? 
            AND ta.school_year = ?
            AND s.name LIKE 'Advisory' 
            LIMIT 1
        ";
        $stmtAdviser = mysqli_prepare($conn, $adviserQuery);
        mysqli_stmt_bind_param($stmtAdviser, "is", $query_section_id, $current_school_year);
        mysqli_stmt_execute($stmtAdviser);
        $adviserResult = mysqli_stmt_get_result($stmtAdviser);
        $adviser = mysqli_fetch_assoc($adviserResult);
    }

    // --- B. GET SUBJECT TEACHERS ---
    $query = "
        SELECT DISTINCT 
            teachers.id AS teacher_id,
            teachers.first_name,
            teachers.last_name,
            teachers.email,
            teachers.phone,
            subjects.name AS subject_name -- Added subject name for context
        FROM teacher_assignments
        INNER JOIN teachers ON teacher_assignments.teacher_id = teachers.user_id
        INNER JOIN subjects ON teacher_assignments.subject_id = subjects.id
        WHERE teacher_assignments.section_id = ?
        AND teacher_assignments.school_year = ?
        AND subjects.name NOT LIKE 'Advisory'
        ORDER BY teachers.last_name, teachers.first_name
    ";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, "is", $query_section_id, $current_school_year);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
}

// --- MENU ITEMS ---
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
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Teachers</title>
    <style>
    /* Base Styles */
    * { margin: 0; padding: 0; box-sizing: border-box; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif; }
    body { background-color: #f0f2f5; color: #1a1a1a; }
    
    /* Header */
    .header { background: linear-gradient(135deg, #16a085 0%, #0e8c73 100%); padding: 0 20px; display: flex; align-items: center; justify-content: space-between; height: 65px; box-shadow: 0 2px 8px rgba(0,0,0,0.1); position: fixed; top: 0; left: 0; right: 0; z-index: 1000; }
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
    
    /* Main Content */
    .main-content { margin-left: 250px; margin-top: 65px; padding: 30px; transition: margin-left 0.3s ease; min-height: calc(100vh - 65px); background-color: #f0f2f5; }
    .sidebar.collapsed ~ .main-content { margin-left: 65px; }
    
    /* ARCHIVE & TITLE STYLES */
    .page-header-container { background: white; padding: 25px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.05); margin-bottom: 25px; display: flex; justify-content: space-between; align-items: flex-start; }
    .page-title-group { flex-grow: 1; }
    .page-title { font-size: 28px; font-weight: 700; color: #2c3e50; margin-bottom: 5px; }
    .page-subtitle { color: #7f8c8d; font-size: 14px; margin-bottom: 15px; }
    .archive-warning { color: #e67e22; font-weight: bold; font-size: 14px; }
    .year-selector-container { text-align: right; padding-top: 10px; }
    .year-selector-container label { font-size: 12px; font-weight: 600; color: #7f8c8d; display: block; margin-bottom: 4px; }
    .year-selector-container select { padding: 8px 12px; border-radius: 6px; border: 1px solid #ddd; font-weight: 600; color: #2c3e50; cursor: pointer; transition: border-color 0.2s; }
    .year-selector-container select:hover { border-color: #16a085; }
    
    /* Adviser Card */
    .adviser-card { background: linear-gradient(135deg, #16a085 0%, #16a085 100%); border-radius: 12px; padding: 30px; margin-bottom: 30px; box-shadow: 0 4px 12px rgba(22, 160, 133, 0.2); display: flex; align-items: center; gap: 20px; position: relative; overflow: hidden; }
    .adviser-card::before { content: ''; position: absolute; top: -50%; right: -10%; width: 300px; height: 150px; background: rgba(255, 255, 255, 0.1); border-radius: 50%; }
    .adviser-icon { width: 80px; height: 80px; background: white; color: #16a085; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 28px; font-weight: 700; box-shadow: 0 4px 8px rgba(0, 0, 0, 0.15); flex-shrink: 0; position: relative; z-index: 1; }
    .adviser-details { flex: 1; position: relative; z-index: 1; }
    .adviser-label { font-size: 11px; text-transform: uppercase; color: rgba(255, 255, 255, 0.9); font-weight: 700; letter-spacing: 1.5px; margin-bottom: 8px; display: block; }
    .adviser-details h3 { color: white; font-size: 24px; margin-bottom: 12px; font-weight: 700; }
    .adviser-details p { color: rgba(255, 255, 255, 0.95); font-size: 14px; margin-bottom: 6px; display: flex; align-items: center; gap: 8px; }
    
    /* Teachers Section */
    .teachers-section { background: white; border-radius: 12px; padding: 30px; box-shadow: 0 2px 8px rgba(0,0,0,0.08); }
    .section-title { font-size: 20px; font-weight: 600; color: #2c3e50; margin-bottom: 20px; padding-bottom: 15px; border-bottom: 2px solid #e9ecef; }
    .teachers-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(300px, 1fr)); gap: 20px; margin-top: 20px; }
    .teacher-card { background: #f8f9fa; border-radius: 10px; padding: 20px; border: 1px solid #e9ecef; transition: all 0.3s ease; display: flex; align-items: center; gap: 15px; }
    .teacher-card:hover { transform: translateY(-3px); box-shadow: 0 4px 12px rgba(0,0,0,0.1); background: white; }
    .teacher-avatar { width: 50px; height: 50px; background: linear-gradient(135deg, #16a085 0%, #0e8c73 100%); color: white; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 18px; font-weight: 700; flex-shrink: 0; box-shadow: 0 2px 6px rgba(22, 160, 133, 0.3); }
    .teacher-info { flex: 1; }
    .teacher-name { font-size: 16px; font-weight: 600; color: #2c3e50; margin-bottom: 8px; }
    .teacher-contact { font-size: 13px; color: #7f8c8d; margin-bottom: 3px; display: flex; align-items: center; gap: 6px; }
    
    .no-data { text-align: center; padding: 60px 20px; color: #95a5a6; }
    .no-data-icon { font-size: 48px; margin-bottom: 15px; opacity: 0.5; }
    .no-data h3 { font-size: 20px; color: #7f8c8d; margin-bottom: 8px; }
    .no-data p { font-size: 14px; color: #95a5a6; }
    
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
        .main-content { margin-left: 65px; padding: 20px 15px; }
        
        /* PAGE HEADER: Stack elements vertically */
        .page-header-container { flex-direction: column; align-items: flex-start; }
        .year-selector-container { padding-top: 15px; width: 100%; text-align: left; }
        
        /* ADVISER CARD: Vertical layout on mobile */
        .adviser-card { flex-direction: column; text-align: center; padding: 25px 20px; }
        .adviser-details p { justify-content: center; }
        
        /* TEACHERS GRID: Single column */
        .teachers-grid { grid-template-columns: 1fr; }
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
                <div class="user-name"><?= $fullName; ?></div>
                <div class="user-role">Student</div>
            </div>
            <div class="user-avatar" onclick="window.location.href='profile.php'">
                <?= strtoupper(substr($studentRow['first_name'] ?? 'S', 0, 1)); ?>
            </div>
        </div>
    </div>

    <div id="sidebar" class="sidebar">
        <button class="sidebar-toggle" onclick="toggleSidebar()">☰</button>
        <nav class="sidebar-menu">
            <?php foreach ($menuItems as $item): ?>
                <a href="<?= $item['link']; ?>" class="menu-item <?= ($currentPage == $item['link']) ? 'active' : ''; ?>">
                    <span class="menu-icon"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><?php echo $item['icon_svg']; ?></svg></span>
                    <span class="menu-text"><?= $item['label']; ?></span>
                </a>
            <?php endforeach; ?>
        </nav>
        <div class="logout-section">
            <a href="../logout.php" class="logout-btn"><span class="menu-icon"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg></span><span class="menu-text">Logout</span></a>
        </div>
    </div>

    <div class="main-content">
        <div class="page-header-container">
            <div class="page-title-group">
                <h1 class="page-title">My Teachers</h1>
                <p class="page-subtitle">
                    <?php if($is_archived_view): ?>
                        <span class="archive-warning">⚠️ Viewing Archived Teacher Assignments from <?= $current_school_year ?>.</span>
                    <?php else: ?>
                        View your assigned Class Adviser and Subject Teachers for <?= $current_school_year ?>.
                    <?php endif; ?>
                </p>
            </div>
            <div class="year-selector-container">
                <form method="GET" action="my_teacher.php">
                    <label>ACADEMIC SESSION</label>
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

        <?php if ($adviser): ?>
        <div class="adviser-card">
            <div class="adviser-icon">
                <?= strtoupper(substr($adviser['first_name'], 0, 1) . substr($adviser['last_name'], 0, 1)); ?>
            </div>
            <div class="adviser-details">
                <span class="adviser-label">📋 Class Adviser</span>
                <h3><?= htmlspecialchars($adviser['first_name'] . ' ' . $adviser['last_name']); ?></h3>
                <p>
                    <span>📧</span>
                    <span><?= htmlspecialchars($adviser['email'] ?? 'N/A'); ?></span>
                </p>
                <p>
                    <span>📞</span>
                    <span><?= htmlspecialchars($adviser['phone'] ?? 'N/A'); ?></span>
                </p>
            </div>
        </div>
        <?php else: ?>
             <div class="adviser-card" style="background: #f39c12;">
                <div class="adviser-icon" style="color: #f39c12;">!</div>
                <div class="adviser-details">
                    <span class="adviser-label">📋 Class Adviser</span>
                    <h3>Adviser Not Found</h3>
                    <p>No adviser record found for your section in the <?= $current_school_year ?> academic session.</p>
                </div>
            </div>
        <?php endif; ?>

        <div class="teachers-section">
            <h2 class="section-title">Subject Teachers</h2>
            
            <?php if ($result && mysqli_num_rows($result) > 0): ?>
                <div class="teachers-grid">
                    <?php while ($row = mysqli_fetch_assoc($result)): ?>
                        <div class="teacher-card">
                            <div class="teacher-avatar">
                                <?= strtoupper(substr($row['first_name'], 0, 1) . substr($row['last_name'], 0, 1)); ?>
                            </div>
                            <div class="teacher-info">
                                <div class="teacher-name">
                                    <?= htmlspecialchars($row['first_name'] . ' ' . $row['last_name']); ?>
                                </div>
                                <div class="teacher-contact" style="font-weight:600; color: #16a085; font-size:12px; margin-bottom:5px;">
                                    <?= htmlspecialchars($row['subject_name']); ?>
                                </div>
                                <div class="teacher-contact">
                                    <span>📧</span>
                                    <span><?= htmlspecialchars($row['email'] ?? 'N/A'); ?></span>
                                </div>
                                <div class="teacher-contact">
                                    <span>📞</span>
                                    <span><?= htmlspecialchars($row['phone'] ?? 'N/A'); ?></span>
                                </div>
                            </div>
                        </div>
                    <?php endwhile; ?>
                </div>
            <?php else: ?>
                <div class="no-data">
                    <div class="no-data-icon">👨‍🏫</div>
                    <h3>No Subject Teachers Found</h3>
                    <p>There are no subject teachers assigned to your section for the selected academic session (<?= $current_school_year ?>).</p>
                </div>
            <?php endif; ?>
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