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

// Session Check / Context Retrieval (from previous page URL)
$context_year = isset($_GET['school_year']) ? $_GET['school_year'] : ($_SESSION['school_year'] ?? $active_school_year);
$_SESSION['school_year'] = $context_year; 

$current_school_year = $context_year;
$is_archived_view = ($current_school_year != $active_school_year);
// ==========================================================

$section_id = isset($_GET['section_id']) ? intval($_GET['section_id']) : 0;
$subject_id = isset($_GET['subject_id']) ? intval($_GET['subject_id']) : 0;
if ($section_id <= 0) { die("Invalid section."); }

// Identify teacher
$user_id = intval($_SESSION['user_id']);
$teacherRes = mysqli_query($conn, "SELECT user_id FROM teachers WHERE user_id = $user_id");
$teacher = mysqli_fetch_assoc($teacherRes);
if (!$teacher) { die("Teacher record not found."); }
$teacher_id = intval($teacher['user_id']);

// Verify assignment to this section/subject - FILTERED BY YEAR
$checkSql = "
    SELECT 1 FROM teacher_assignments
    WHERE teacher_id = $teacher_id AND section_id = $section_id
      AND school_year = '$current_school_year'
    LIMIT 1
";
$check = mysqli_query($conn, $checkSql);
if (mysqli_num_rows($check) === 0) {
    die("Access denied: You are not assigned to this section/subject in the year $current_school_year.");
}

// Get metadata (Section, Grade, Subject) for display and breadcrumbs
$metaSql = "
    SELECT 
        s.name AS section_name, 
        gl.id AS grade_id, 
        gl.name AS grade_name,
        " . ($subject_id > 0 ? "sub.name AS subject_name" : "NULL AS subject_name") . "
    FROM sections s
    INNER JOIN grade_levels gl ON s.grade_level_id = gl.id
    " . ($subject_id > 0 ? "LEFT JOIN subjects sub ON sub.id = $subject_id" : "") . "
    WHERE s.id = $section_id
";
$metaRes = mysqli_query($conn, $metaSql);
$meta = mysqli_fetch_assoc($metaRes);
$section_name = $meta['section_name'] ?? 'Section';
$grade_id     = $meta['grade_id'] ?? 0;
$grade_name   = $meta['grade_name'] ?? 'Grade';
$subject_name = $meta['subject_name'] ?? null;

// ============ CRUCIAL STUDENT FETCH LOGIC ============
if (!$is_archived_view) {
    // ACTIVE VIEW: Fetch students based on current enrollment in the section
    $studSql = "
        SELECT id, student_id, first_name, last_name, middle_initial, email, contact_number
        FROM students
        WHERE section_id = $section_id
        ORDER BY last_name, first_name
    ";
} else {
    // ARCHIVE VIEW: Fetch students who have grades for this section/year in the history (grades table)
    $studSql = "
        SELECT DISTINCT s.id, s.student_id, s.first_name, s.last_name, s.middle_initial, s.email, s.contact_number
        FROM grades g
        JOIN students s ON g.student_id = s.id
        WHERE g.section_name = '$section_name' 
          AND g.school_year = '$current_school_year'
          AND g.subject_id = $subject_id
        ORDER BY s.last_name, s.first_name
    ";
}

$students = mysqli_query($conn, $studSql);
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
    <title>Students • <?= htmlspecialchars($section_name) ?></title>
    <style>
    /* All of your existing CSS remains unchanged */
    * { margin: 0; padding: 0; box-sizing: border-box; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif; }
    body { background-color: #f0f2f5; color: #1a1a1a; }
    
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
    
    .main-content { margin-left: 250px; margin-top: 65px; padding: 30px; transition: margin-left 0.3s ease; min-height: calc(100vh - 65px); }
    .sidebar.collapsed ~ .main-content { margin-left: 65px; }
    
    .content-header { background: white; display: flex; justify-content: space-between; align-items: flex-start; padding: 25px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.05); margin-bottom: 25px; }
    .content-header .header-info { flex-grow: 1; }
    .content-header h2 { font-size: 24px; color: #2c3e50; margin-bottom: 8px; }
    .content-header p { color: #7f8c8d; font-size: 14px; }
    .content-header .breadcrumb { font-size: 14px; margin-bottom: 10px; }
    .content-header .breadcrumb a { color: #16a085; text-decoration: none; font-weight: 500; }
    .content-header .breadcrumb a:hover { text-decoration: underline; }
    .content-header .breadcrumb span { color: #7f8c8d; margin: 0 8px; }
    .content-header .header-actions { flex-shrink: 0; margin-left: 20px; }
    
    .content-body { background: white; padding: 25px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.05); }
    
    .students-table { width: 100%; border-collapse: collapse; }
    .students-table th, .students-table td { padding: 15px; text-align: left; border-bottom: 1px solid #e9ecef; }
    .students-table th { background: #f8f9fa; color: #2c3e50; font-weight: 600; font-size: 13px; text-transform: uppercase; letter-spacing: 0.5px; }
    .students-table tr:hover { background: #f8f9fa; }
    
    .btn-grade, .btn-primary-action { background: #16a085; color: white; padding: 10px 20px; border-radius: 5px; text-decoration: none; font-size: 14px; font-weight: 500; transition: background 0.2s; display: inline-block; border: none; }
    .btn-grade:hover, .btn-primary-action:hover { background: #138f75; }
    .btn-disabled { background: #bdc3c7; color: #fff; cursor: not-allowed; pointer-events: none; }
    .empty-state { text-align: center; padding: 40px; color: #7f8c8d; }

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
        }
        
        .content-header .header-actions {
            margin-left: 0;
            width: 100%;
        }

        .btn-primary-action {
            width: 100%;
            text-align: center;
        }

        /* SCROLLING: Handle table overflow safely */
        .content-body { overflow-x: auto; }
        
        /* Ensure table retains structure when scrolling */
        .students-table { min-width: 600px; }
        
        /* BUTTONS inside table: keep them inline */
        .btn-grade { width: auto; display: inline-block; }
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
            <div class="header-info">
                <div class="breadcrumb">
                    <a href="my_sections.php">Grade Levels</a>
                    <span>/</span>
                    <a href="view_grade.php?grade_id=<?= $grade_id ?>&school_year=<?= $current_school_year ?>"><?= htmlspecialchars($grade_name) ?></a>
                    <span>/</span>
                    <b style="color:#2c3e50"><?= htmlspecialchars($section_name) ?></b>
                </div>
                <h2>Student List</h2>
                <p>
                    Enrolled students for subject: 
                    <strong><?= htmlspecialchars($subject_name ?? 'N/A') ?></strong>
                    <?php if($is_archived_view): ?>
                        <span style="color: #e67e22; font-weight:bold;"> (Archived Data)</span>
                    <?php endif; ?>
                </p>
            </div>
            <div class="header-actions">
                <button onclick="printStudentList()" class="btn-primary-action" style="margin-right:10px;">🖨️ Print Student List</button>
                
                <a href="input_grades.php?section_id=<?= $section_id ?>&subject_id=<?= $subject_id ?>&school_year=<?= $current_school_year ?>" 
                   class="btn-primary-action <?= $is_archived_view ? 'btn-disabled' : '' ?>">
                    <?= $is_archived_view ? '🔒 Grades Locked' : 'Grade This Class' ?>
                </a>
            </div>
        </div>
        
        <div class="content-body">
            <?php if (!$students || mysqli_num_rows($students) === 0): ?>
                <div class="empty-state">
                    <p>No students found in this section for the school year <?= $current_school_year ?>.</p>
                </div>
            <?php else: ?>
            <table class="students-table">
                <thead>
                    <tr>
                        <th>Student ID</th>
                        <th>Student Name</th>
                        <th>Email</th>
                        <th>Contact Number</th>
                    </tr>
                </thead>
                <tbody>
                    <?php while ($s = mysqli_fetch_assoc($students)): ?>
                        <tr>
                            <td><?= htmlspecialchars($s['student_id']) ?></td>
                            <td><?= htmlspecialchars($s['last_name'] . ', ' . $s['first_name'] . ' ' . $s['middle_initial']) ?></td>
                            <td><?= htmlspecialchars($s['email']) ?></td>
                            <td><?= htmlspecialchars($s['contact_number']) ?></td>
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

function printStudentList() {
    const printWindow = window.open('', '', 'width=900,height=700');
    const grade = "<?= htmlspecialchars($grade_name) ?>";
    const section = "<?= htmlspecialchars($section_name) ?>";
    const subject = "<?= htmlspecialchars($subject_name ?? 'N/A') ?>";
    const year = "<?= htmlspecialchars($current_school_year) ?>";

    // Get table content
    const tableHTML = document.querySelector('.students-table').outerHTML;

    // Create printable HTML
    printWindow.document.write(`
        <html>
        <head>
            <title>Student List - ${grade} ${section} (${year})</title>
            <style>
                body {
                    font-family: Arial, sans-serif;
                    margin: 40px;
                }
                h1, h2, h3 {
                    text-align: center;
                    margin-bottom: 5px;
                }
                h1 { font-size: 22px; }
                h2 { font-size: 18px; color: #16a085; }
                h3 { font-size: 16px; color: #2c3e50; margin-bottom: 25px; }
                table {
                    width: 100%;
                    border-collapse: collapse;
                    margin-top: 15px;
                }
                th, td {
                    border: 1px solid #ccc;
                    padding: 10px;
                    text-align: left;
                    font-size: 14px;
                }
                th {
                    background: #f0f0f0;
                    text-transform: uppercase;
                    font-size: 13px;
                }
                tr:nth-child(even) {
                    background-color: #fafafa;
                }
                @media print {
                    button { display: none; }
                }
            </style>
        </head>
        <body>
            <h1>DEL REMEDIO</h1>
            <h2>${grade} - ${section}</h2>
            <h3>Subject: ${subject} (${year})</h3>
            ${tableHTML}
        </body>
        </html>
    `);

    printWindow.document.close();
    printWindow.focus();
    printWindow.print();
}
</script>

</body>
</html>