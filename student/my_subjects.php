<?php
session_start();
if (!isset($_SESSION['role']) || $_SESSION['role'] != 'student') {
    header("Location: ../login.php");
    exit;
}
include("../config/db.php");

$user_id = $_SESSION['user_id'];
$currentPage = 'my_subjects.php';

// ============ 1. ARCHIVE LOGIC (School Year Selector) ============

// 1. Fetch Active Year
$settings_query = $conn->query("SELECT current_school_year FROM system_settings WHERE id = 1");
$settings = $settings_query->fetch_assoc();
$active_school_year = $settings['current_school_year'] ?? '2025-2026';

// 2. Check if user switched years via Dropdown
if (isset($_GET['school_year'])) {
    $_SESSION['student_school_year'] = $_GET['school_year']; 
}

// 3. Set Current School Year (defaulting to active if session not set)
if (!isset($_SESSION['student_school_year'])) {
    $_SESSION['student_school_year'] = $active_school_year;
}
$current_school_year = $_SESSION['student_school_year'];
$is_archived_view = ($current_school_year != $active_school_year);

// =========================================================================

// STEP 1: Get Student ID from User ID
$studentQuery = "SELECT id, first_name, last_name, section_id FROM students WHERE user_id = ?";
$stmt = mysqli_prepare($conn, $studentQuery);
mysqli_stmt_bind_param($stmt, "i", $user_id);
mysqli_stmt_execute($stmt);
$studentResult = mysqli_stmt_get_result($stmt);
$student = mysqli_fetch_assoc($studentResult);
$student_id = $student['id'];
$fullName = htmlspecialchars($student['first_name'] . ' ' . $student['last_name']);

// --- Fetch Historical Years for Dropdown ---
$available_years = [];
// Fetch years from grades table where this student has records
$year_q = mysqli_query($conn, "SELECT DISTINCT school_year FROM grades WHERE student_id = '$student_id' ORDER BY school_year DESC");

while($yr = mysqli_fetch_assoc($year_q)){
    $available_years[] = $yr['school_year'];
}
// Ensure the active year is in the list
if (!in_array($active_school_year, $available_years)) {
    array_unshift($available_years, $active_school_year);
}
$available_years = array_unique($available_years);

// =========================================================================

// STEP 2: DETERMINE THE SECTION FOR THE SELECTED YEAR
// This is the critical fix. We can't just use $student['section_id'] because that's for the current year.

$target_section_id = 0;

if ($current_school_year == $active_school_year) {
    // If viewing Active Year, use the student's current section
    $target_section_id = $student['section_id'];
} else {
    // If viewing Past Year, find what section the student was in *that year*.
    // We look at the 'grades' table to find a section_id associated with this student for that year.
    // We assume the student was in one section per year.
    $hist_sec_query = "SELECT DISTINCT s.section_id 
                       FROM grades g
                       JOIN students s ON g.student_id = s.id
                       /* NOTE: If your grades table stores section_id, use that directly. 
                          If it relies on the student table join, this might be tricky if student changed sections.
                          Better Approach: Check if 'grades' table has 'section_name' or similar. 
                          Assuming here we can link via teacher_assignments if grades table is sparse.
                       */
                       WHERE g.student_id = ? AND g.school_year = ? LIMIT 1";
    
    // ALTERNATIVE: If grades doesn't have section_id, we might need to rely on 'section_name' if you stored it in history.
    // Let's try to fetch the section name from grades if available, then get ID.
    $hist_sec_query = "SELECT DISTINCT section_name FROM grades WHERE student_id = ? AND school_year = ? LIMIT 1";
    $stmt_hist = mysqli_prepare($conn, $hist_sec_query);
    mysqli_stmt_bind_param($stmt_hist, "is", $student_id, $current_school_year);
    mysqli_stmt_execute($stmt_hist);
    $hist_res = mysqli_stmt_get_result($stmt_hist);
    
    if ($hist_row = mysqli_fetch_assoc($hist_res)) {
        $sec_name = $hist_row['section_name'];
        // Now get the ID for this name
        $get_id_q = mysqli_query($conn, "SELECT id FROM sections WHERE name = '$sec_name'");
        if ($gid_row = mysqli_fetch_assoc($get_id_q)) {
            $target_section_id = $gid_row['id'];
        }
    }
}

// Fallback: If no section found for that year (maybe no grades yet?), we can't show subjects.
$result = false;

if ($target_section_id > 0) {
    // Get subjects and teacher info for the TARGET SECTION and TARGET YEAR
    $query = "
        SELECT 
            subjects.id AS subject_id,
            subjects.name AS subject_name,
            subjects.parent_subject_id,
            teachers.first_name,
            teachers.last_name
        FROM teacher_assignments
        INNER JOIN subjects ON teacher_assignments.subject_id = subjects.id
        INNER JOIN teachers ON teacher_assignments.teacher_id = teachers.user_id
        WHERE teacher_assignments.section_id = ?
        AND teacher_assignments.school_year = ? 
        AND subjects.parent_subject_id IS NULL
        ORDER BY subjects.name
    ";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, "is", $target_section_id, $current_school_year); 
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
}

// Get MAPEH sub-subjects 
$subQuery = "
    SELECT 
        subjects.id, 
        subjects.name AS subject_name,
        subjects.parent_subject_id,
        CASE 
            WHEN subjects.name = 'Music' THEN 1
            WHEN subjects.name = 'Arts' THEN 2
            WHEN subjects.name = 'PE' THEN 3
            WHEN subjects.name = 'Health' THEN 4
            ELSE 5
        END AS custom_order
    FROM subjects
    WHERE subjects.parent_subject_id IS NOT NULL
    ORDER BY custom_order
";
$subResult = mysqli_query($conn, $subQuery);
$subSubjects = [];
while ($sub = mysqli_fetch_assoc($subResult)) {
    $subSubjects[$sub['parent_subject_id']][] = $sub['subject_name'];
}

// --- UPDATED MENU ITEMS ---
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
    <title>My Subjects</title>
    <style>
    /* [Existing CSS preserved] */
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

    /* Main content */
    .main-content { margin-left: 250px; margin-top: 65px; padding: 30px; transition: margin-left 0.3s ease; }
    .sidebar.collapsed ~ .main-content { margin-left: 65px; }

    .content-header { background: white; padding: 25px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.05); margin-bottom: 25px; display: flex; justify-content: space-between; align-items: flex-start; }
    .content-header-left h2 { font-size: 24px; color: #2c3e50; margin-bottom: 8px; }
    .content-header-left p { color: #7f8c8d; font-size: 14px; }
    .archive-warning { color: #e67e22; font-weight: bold; font-size: 14px; margin-top: 5px; }

    /* ARCHIVE STYLES */
    .year-selector-container { text-align: right; }
    .year-selector-container label { font-size: 12px; font-weight: 600; color: #7f8c8d; display: block; margin-bottom: 4px; }
    .year-selector-container select { padding: 8px 12px; border-radius: 6px; border: 1px solid #ddd; font-weight: 600; color: #2c3e50; cursor: pointer; transition: border-color 0.2s; }
    .year-selector-container select:hover { border-color: #16a085; }

    .content-body { background: white; padding: 25px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.05); }

    /* Table */
    table { width: 100%; border-collapse: collapse; margin-top: 15px; }
    th, td { padding: 14px; border-bottom: 1px solid #e9ecef; text-align: left; }
    th { background: #f8f9fa; font-size: 13px; font-weight: 600; color: #2c3e50; text-transform: uppercase; }
    tr:hover { background: #f8f9fa; }
    .sub-subject-row { background: #f8f9fb; }
    .sub-subject-row td:first-child { padding-left: 35px; font-size: 12px; color: #5a6c7d; font-style: italic; border-bottom: 1px solid #f0f2f5; }
    .sub-subject-row td:last-child { border-bottom: 1px solid #f0f2f5; }
    .sub-subject-row:hover { background: #f0f2f5; }
    .no-data { text-align: center; padding: 40px; color: #7f8c8d; }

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
        
        /* CONTENT HEADER: Stack vertically */
        .content-header { 
            flex-direction: column; 
            gap: 15px; 
            align-items: stretch;
        }
        
        /* YEAR SELECTOR: Left align on mobile */
        .year-selector-container { text-align: left; width: 100%; }
        .year-selector-container select { width: 100%; }

        /* TABLE SCROLLING */
        .content-body { overflow-x: auto; } /* Allows horizontal scroll */
        table { min-width: 600px; } /* Ensures table structure holds shape */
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
                <?= strtoupper(substr($student['first_name'] ?? 'S', 0, 1)); ?>
            </div>
        </div>
    </div>

    <div id="sidebar" class="sidebar">
        <button class="sidebar-toggle" onclick="toggleSidebar()">☰</button>
        <nav class="sidebar-menu">
            <?php foreach ($menuItems as $item): ?>
                <a href="<?= $item['link']; ?>" class="menu-item <?= ($currentPage == $item['link']) ? 'active' : ''; ?>">
                    <span class="menu-icon"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><?php echo $item['icon_svg']; ?></svg></span>
                    <span class="menu-text"><?php echo $item['label']; ?></span>
                </a>
            <?php endforeach; ?>
        </nav>
        <div class="logout-section">
            <a href="../logout.php" class="logout-btn">
                <span class="menu-icon">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/>
                        <polyline points="16 17 21 12 16 7"/>
                        <line x1="21" y1="12" x2="9" y2="12"/>
                    </svg>
                </span>
                <span class="menu-text">Logout</span>
            </a>
        </div>
    </div>

    <div class="main-content">
        <div class="content-header">
            <div class="content-header-left">
                <h2>My Subjects & Teachers</h2>
                <?php if($is_archived_view): ?>
                    <p class="archive-warning">⚠️ Viewing Archived Records from <?= $current_school_year ?>.</p>
                <?php else: ?>
                    <p>Here's a list of your enrolled subjects and assigned teachers for <?= $current_school_year ?>.</p>
                <?php endif; ?>
            </div>
            <div class="year-selector-container">
                <form method="GET" action="my_subjects.php">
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

        <div class="content-body">
            <?php if ($result && mysqli_num_rows($result) > 0): ?>
            <table>
                <thead>
                    <tr>
                        <th><b>Subject</b></th>
                        <th><b>Teacher</b></th>
                    </tr>
                </thead>
                <tbody>
                    <?php 
                    // Rewind the result set to display the table
                    mysqli_data_seek($result, 0); 
                    while ($row = mysqli_fetch_assoc($result)): ?>
                    <tr>
                        <td><?php echo htmlspecialchars($row['subject_name']); ?></td>
                        <td><?php echo htmlspecialchars($row['first_name'] . ' ' . $row['last_name']); ?></td>
                    </tr>

                    <?php 
                        // Render sub-subjects (MAPEH) if any
                        if (isset($subSubjects[$row['subject_id']])): 
                            foreach ($subSubjects[$row['subject_id']] as $subSubject):
                    ?>
                    <tr class="sub-subject-row">
                        <td>↳ <?php echo htmlspecialchars($subSubject); ?></td>
                        <td></td>
                    </tr>
                    <?php 
                            endforeach;
                        endif;
                    ?>
                    <?php endwhile; ?>
                </tbody>
            </table>
            <?php else: ?>
                <div class="no-data">No subjects found for your section during the <?= $current_school_year ?>academic year.</div>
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