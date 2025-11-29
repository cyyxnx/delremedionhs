<?php
session_start();
if (!isset($_SESSION['role']) || $_SESSION['role'] != 'student') {
    header("Location: ../login.php");
    exit;
}

include("../config/db.php");

// ============ ARCHIVE LOGIC (School Year Selector) ============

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

// STEP 1: Get logged-in student details
$user_id = $_SESSION['user_id'];

// UPDATED QUERY: Fetch section name as well
$studentQuery = "
    SELECT s.id AS student_id, s.first_name, s.last_name, s.section_id, sec.grade_level_id, sec.name AS section_name
    FROM students s
    LEFT JOIN sections sec ON s.section_id = sec.id
    WHERE s.user_id = ?
    LIMIT 1
";
$stmt = mysqli_prepare($conn, $studentQuery);
mysqli_stmt_bind_param($stmt, "i", $user_id);
mysqli_stmt_execute($stmt);
$studentResult = mysqli_stmt_get_result($stmt);
$student = mysqli_fetch_assoc($studentResult);

if (!$student) {
    echo "Student record not found.";
    exit;
}

$student_id = $student['student_id'];
$section_id = $student['section_id']; // We will use this for ranking now
$section_name = $student['section_name'] ?? 'Section'; 

$fullName = htmlspecialchars($student['first_name'] . ' ' . $student['last_name']);

// Get selected quarter for performance (default: overall)
$selectedQuarterPerformance = isset($_GET['quarter_performance']) ? $_GET['quarter_performance'] : 'overall';

// Get selected quarter for ranking (default: overall)
$selectedQuarterRanking = isset($_GET['quarter_ranking']) ? $_GET['quarter_ranking'] : 'overall';

// STEP 2: Fetch grades for chart based on selected quarter AND selected year
$query = "
    SELECT subj.name AS subject_name,
           ROUND(AVG(g.grade), 2) AS avg_grade
    FROM grades g
    INNER JOIN subjects subj ON g.subject_id = subj.id
    WHERE g.student_id = ?
      AND g.posted = 1
      AND subj.parent_subject_id IS NULL
      AND g.school_year = ? 
";

if ($selectedQuarterPerformance != 'overall') {
    $query .= " AND g.quarter = ?";
}

$query .= " GROUP BY subj.name ORDER BY subj.name";

$stmt = mysqli_prepare($conn, $query);
if ($selectedQuarterPerformance != 'overall') {
    mysqli_stmt_bind_param($stmt, "iss", $student_id, $current_school_year, $selectedQuarterPerformance);
} else {
    mysqli_stmt_bind_param($stmt, "is", $student_id, $current_school_year);
}
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);

$subjects = [];
$grades = [];

while ($row = mysqli_fetch_assoc($result)) {
    $subjects[] = $row['subject_name'];
    $grades[] = $row['avg_grade'] ?? 0;
}

// STEP 3: Calculate Overall Ranking (UPDATED TO USE SECTION_ID)
// Rank against students in the same SECTION, not the whole grade level.

$overallRankQuery = "
    SELECT 
        s.id,
        s.first_name,
        s.last_name,
        ROUND(AVG(g.grade), 2) AS overall_avg,
        RANK() OVER (ORDER BY AVG(g.grade) DESC) AS ranking
    FROM students s
    INNER JOIN grades g ON s.id = g.student_id
    INNER JOIN subjects subj ON g.subject_id = subj.id
    WHERE g.posted = 1
      AND subj.parent_subject_id IS NULL
      AND s.section_id = ?  /* CHANGED: Filter by Section ID */
      AND g.school_year = ?
";

if ($selectedQuarterRanking != 'overall') {
    $overallRankQuery .= " AND g.quarter = ?";
}

$overallRankQuery .= " GROUP BY s.id, s.first_name, s.last_name";

$stmt = mysqli_prepare($conn, $overallRankQuery);
if ($selectedQuarterRanking != 'overall') {
    // Bind section_id (int), school_year (string), quarter (string)
    mysqli_stmt_bind_param($stmt, "iss", $section_id, $current_school_year, $selectedQuarterRanking);
} else {
    // Bind section_id (int), school_year (string)
    mysqli_stmt_bind_param($stmt, "is", $section_id, $current_school_year);
}
mysqli_stmt_execute($stmt);
$overallRankResult = mysqli_stmt_get_result($stmt);

$studentOverallRank = null;
$studentOverallAvg = 0;
$totalStudents = 0;

$overallRankData = [];
while ($row = mysqli_fetch_assoc($overallRankResult)) {
    $overallRankData[] = $row;
    $totalStudents++;
    if ($row['id'] == $student_id) {
        $studentOverallRank = $row['ranking'];
        $studentOverallAvg = $row['overall_avg'];
    }
}
$totalStudents = count($overallRankData);


// STEP 4: Calculate Subject Rankings (UPDATED TO USE SECTION_ID)
$subjectRankings = [];
$subjectRankQuery = "
    SELECT 
        subj.name AS subject_name,
        s.id AS student_id,
        ROUND(AVG(g.grade), 2) AS subject_avg,
        RANK() OVER (PARTITION BY subj.id ORDER BY AVG(g.grade) DESC) AS ranking
    FROM students s
    INNER JOIN grades g ON s.id = g.student_id
    INNER JOIN subjects subj ON g.subject_id = subj.id
    WHERE g.posted = 1
      AND subj.parent_subject_id IS NULL
      AND s.section_id = ? /* CHANGED: Filter by Section ID */
      AND g.school_year = ?
";

if ($selectedQuarterRanking != 'overall') {
    $subjectRankQuery .= " AND g.quarter = ?";
}

$subjectRankQuery .= " GROUP BY subj.id, subj.name, s.id HAVING s.id = ? ORDER BY subj.name";

$stmt = mysqli_prepare($conn, $subjectRankQuery);
if ($selectedQuarterRanking != 'overall') {
    mysqli_stmt_bind_param($stmt, "issi", $section_id, $current_school_year, $selectedQuarterRanking, $student_id);
} else {
    mysqli_stmt_bind_param($stmt, "isi", $section_id, $current_school_year, $student_id);
}
mysqli_stmt_execute($stmt);
$subjectRankResult = mysqli_stmt_get_result($stmt);

while ($row = mysqli_fetch_assoc($subjectRankResult)) {
    $subjectRankings[] = [
        'subject' => $row['subject_name'],
        'rank' => $row['ranking'],
        'average' => $row['subject_avg']
    ];
}

$currentPage = 'dashboard.php';

// --- Fetch Historical Years for Dropdown ---
$available_years = [];
$year_q = mysqli_query($conn, "SELECT DISTINCT school_year FROM grades WHERE student_id = '$student_id' ORDER BY school_year DESC");
while($yr = mysqli_fetch_assoc($year_q)){
    $available_years[] = $yr['school_year'];
}
if (!in_array($active_school_year, $available_years)) {
    array_unshift($available_years, $active_school_year);
}
$available_years = array_unique($available_years);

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
    <title>Student Dashboard</title>
    <style>
    /* [Existing CSS preserved] */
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
    .user-avatar { width: 40px; height: 40px; background: #3bc9b0; border-radius: 50%; display: flex; align-items: center; justify-content: center; color: white; font-weight: 600; font-size: 16px; cursor: pointer; }

    /* SIDEBAR */
    .sidebar { position: fixed; left: 0; top: 65px; bottom: 0; width: 250px; background: #2c3e50; transition: width 0.3s ease; overflow: hidden; z-index: 999; }
    .sidebar.collapsed { width: 65px; }
    .sidebar-toggle { background: #34495e; border: none; color: white; padding: 15px; width: 100%; cursor: pointer; font-size: 20px; text-align: left; }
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

    .content-header { background: white; padding: 25px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.05); margin-bottom: 25px; display: flex; justify-content: space-between; align-items: flex-start; }
    .content-header-left h2 { font-size: 24px; color: #2c3e50; margin-bottom: 8px; }
    .content-header-left p { color: #7f8c8d; font-size: 14px; }
    .archive-warning { color: #e67e22; font-weight: bold; font-size: 14px; margin-top: 5px; }

    /* ARCHIVE STYLES */
    .year-selector-container { text-align: right; }
    .year-selector-container label { font-size: 12px; font-weight: 600; color: #7f8c8d; display: block; margin-bottom: 4px; }
    .year-selector-container select { padding: 8px 12px; border-radius: 6px; border: 1px solid #ddd; font-weight: 600; color: #2c3e50; cursor: pointer; transition: border-color 0.2s; }
    .year-selector-container select:hover { border-color: #16a085; }

    /* PERFORMANCE SECTION */
    .performance-section { display: flex; gap: 25px; margin-top: 25px; height: 500px; }
    .chart-container { flex: 2; background: white; padding: 25px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.05); display: flex; flex-direction: column; height: 100%; }
    .chart-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; flex-shrink: 0; }
    .chart-header h3 { color: #2c3e50; font-size: 18px; font-weight: 600; margin: 0; }
    .quarter-dropdown { padding: 8px 12px; border: 1px solid #ddd; border-radius: 6px; background: white; color: #2c3e50; font-size: 14px; cursor: pointer; outline: none; transition: border-color 0.2s; }
    .quarter-dropdown:hover, .quarter-dropdown:focus { border-color: #16a085; }
    .chart-wrapper { position: relative; flex-grow: 1; width: 100%; min-height: 0; }
    canvas { width: 100% !important; height: 100% !important; }

    /* RANKINGS SECTION */
    .rankings-container { flex: 1; background: white; padding: 25px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.05); display: flex; flex-direction: column; gap: 15px; height: 100%; }
    .rankings-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 5px; flex-shrink: 0; }
    .rankings-header h3 { color: #2c3e50; font-size: 18px; font-weight: 600; margin: 0; }
    .overall-rank-card { background: linear-gradient(135deg, #16a085 0%, #0e8c73 100%); padding: 15px; border-radius: 8px; color: white; text-align: center; flex-shrink: 0; }
    .overall-rank-card .rank-number { font-size: 32px; font-weight: 700; margin-bottom: 2px; line-height: 1; }
    .overall-rank-card .rank-label { font-size: 12px; opacity: 0.9; margin-bottom: 5px; text-transform: uppercase; letter-spacing: 0.5px; }
    .overall-rank-card .rank-average { font-size: 18px; font-weight: 600; margin-top: 5px; }
    .overall-rank-card .rank-average-label { font-size: 11px; opacity: 0.8; }
    .subject-rankings { flex: 1; overflow-y: auto; padding-right: 5px; }
    .subject-rankings::-webkit-scrollbar { width: 5px; }
    .subject-rankings::-webkit-scrollbar-track { background: #f1f1f1; }
    .subject-rankings::-webkit-scrollbar-thumb { background: #ddd; border-radius: 5px; }
    .subject-rankings::-webkit-scrollbar-thumb:hover { background: #16a085; }
    .subject-rank-item { display: flex; justify-content: space-between; align-items: center; padding: 10px 0; border-bottom: 1px solid #e9ecef; transition: background 0.2s; }
    .subject-rank-item:hover { background: #f8f9fa; padding-left: 5px; padding-right: 5px; border-radius: 4px; }
    .subject-rank-item:last-child { border-bottom: none; }
    .subject-name { font-weight: 500; color: #2c3e50; font-size: 13px; }
    .subject-rank-info { display: flex; align-items: center; gap: 8px; }
    .subject-rank-badge { background: #16a085; color: white; padding: 2px 8px; border-radius: 10px; font-size: 11px; font-weight: 600; }
    .subject-average { color: #7f8c8d; font-size: 13px; font-weight: 600; }
    .no-data { text-align: center; color: #7f8c8d; display: flex; align-items: center; justify-content: center; height: 100%; font-size: 14px; background: #f9f9f9; border-radius: 6px; border: 1px dashed #ddd; }

    /* ------------------------------------------------ */
    /* RESPONSIVE MEDIA QUERIES                         */
    /* ------------------------------------------------ */

    @media (max-width: 1024px) {
        .performance-section {
            flex-direction: column;
            height: auto; /* Remove fixed height on tablet/mobile */
        }
        .chart-container, .rankings-container {
            min-height: 450px; /* Give them a reasonable height */
            height: auto;
        }
    }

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
        
        /* CONTENT HEADER: Stack elements vertically */
        .content-header { 
            flex-direction: column; 
            gap: 15px; 
            align-items: stretch;
        }
        
        /* YEAR SELECTOR: Align left on mobile */
        .year-selector-container { text-align: left; }
        .year-selector-container select { width: 100%; }

        /* CHARTS & RANKINGS */
        .chart-header, .rankings-header {
            flex-direction: column;
            align-items: flex-start;
            gap: 10px;
        }
        
        .chart-header h3, .rankings-header h3 {
            margin-bottom: 5px;
        }
        
        .quarter-dropdown {
            width: 100%;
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
                <div class="user-name"><?= $fullName; ?></div>
                <div class="user-role">Student</div>
            </div>
            <div class="user-avatar" onclick="window.location.href='profile.php'">
                <?= strtoupper(substr($student['first_name'] ?? 'S', 0, 1)); ?>
            </div>
        </div>
    </div>

    <div class="sidebar" id="sidebar">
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
                <h2>Welcome, <?= htmlspecialchars($student['first_name']); ?>!</h2>
                <?php if($is_archived_view): ?>
                    <p class="archive-warning">⚠️ Viewing Archived Records from <?= $current_school_year ?>.</p>
                <?php else: ?>
                    <p>This is your current academic dashboard for <?= $current_school_year ?>.</p>
                <?php endif; ?>
            </div>
            
            <div class="year-selector-container">
                <form method="GET" action="dashboard.php">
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

        <div class="performance-section">
            <div class="chart-container">
                <div class="chart-header">
                    <h3>My Grade Performance</h3>
                    <select class="quarter-dropdown" id="quarterPerformanceSelect" onchange="changeQuarterPerformance(this.value)">
                        <option value="overall" <?= $selectedQuarterPerformance == 'overall' ? 'selected' : ''; ?>>Overall</option>
                        <option value="1st" <?= $selectedQuarterPerformance == '1st' ? 'selected' : ''; ?>>1st Quarter</option>
                        <option value="2nd" <?= $selectedQuarterPerformance == '2nd' ? 'selected' : ''; ?>>2nd Quarter</option>
                        <option value="3rd" <?= $selectedQuarterPerformance == '3rd' ? 'selected' : ''; ?>>3rd Quarter</option>
                        <option value="4th" <?= $selectedQuarterPerformance == '4th' ? 'selected' : ''; ?>>4th Quarter</option>
                    </select>
                </div>
                
                <?php if (count($subjects) > 0): ?>
                    <div class="chart-wrapper">
                        <canvas id="gradeChart"></canvas>
                    </div>
                <?php else: ?>
                    <div class="no-data">No grades available for <?= $current_school_year; ?> in the selected quarter.</div>
                <?php endif; ?>
            </div>

            <div class="rankings-container">
                <div class="rankings-header">
                    <h3>My Rankings</h3>
                    <select class="quarter-dropdown" id="quarterRankingSelect" onchange="changeQuarterRanking(this.value)">
                        <option value="overall" <?= $selectedQuarterRanking == 'overall' ? 'selected' : ''; ?>>Overall</option>
                        <option value="1st" <?= $selectedQuarterRanking == '1st' ? 'selected' : ''; ?>>1st Quarter</option>
                        <option value="2nd" <?= $selectedQuarterRanking == '2nd' ? 'selected' : ''; ?>>2nd Quarter</option>
                        <option value="3rd" <?= $selectedQuarterRanking == '3rd' ? 'selected' : ''; ?>>3rd Quarter</option>
                        <option value="4th" <?= $selectedQuarterRanking == '4th' ? 'selected' : ''; ?>>4th Quarter</option>
                    </select>
                </div>
                
                <div class="overall-rank-card">
                    <div class="rank-label">Overall <?= htmlspecialchars($section_name); ?> Ranking</div>
                    <div class="rank-number">
                        <?php if ($studentOverallRank): ?>
                            #<?= $studentOverallRank; ?>
                        <?php else: ?>
                            N/A
                        <?php endif; ?>
                    </div>
                    <?php if ($totalStudents > 0): ?>
                        <div style="font-size: 11px; opacity: 0.7;">
                            out of <?= $totalStudents; ?> sectionmates
                        </div>
                    <?php endif; ?>
                    <div class="rank-average">
                        <?= number_format($studentOverallAvg, 2); ?>%
                    </div>
                    <div class="rank-average-label">Overall Average</div>
                </div>

                <div class="subject-rankings">
                    <?php if (count($subjectRankings) > 0): ?>
                        <?php foreach ($subjectRankings as $subjectRank): ?>
                            <div class="subject-rank-item">
                                <div class="subject-name"><?= htmlspecialchars($subjectRank['subject']); ?></div>
                                <div class="subject-rank-info">
                                    <span class="subject-rank-badge">Top <?= $subjectRank['rank']; ?></span>
                                    <span class="subject-average"><?= number_format($subjectRank['average'], 2); ?>%</span>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div class="no-data">No subject rankings available for this period.</div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <script>
        // Quarter change functions
        function changeQuarterPerformance(quarter) {
            const url = new URL(window.location.href);
            url.searchParams.set('quarter_performance', quarter);
            // Retain the school_year filter
            url.searchParams.set('school_year', '<?= $current_school_year; ?>'); 
            window.location.href = url.toString();
        }
        
        function changeQuarterRanking(quarter) {
            const url = new URL(window.location.href);
            url.searchParams.set('quarter_ranking', quarter);
            // Retain the school_year filter
            url.searchParams.set('school_year', '<?= $current_school_year; ?>'); 
            window.location.href = url.toString();
        }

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

        // Chart.js setup
        <?php if (count($subjects) > 0): ?>
        const ctx = document.getElementById('gradeChart').getContext('2d');
        const gradient = ctx.createLinearGradient(0, 0, 0, 350);
        gradient.addColorStop(0, 'rgba(22, 160, 133, 0.3)');
        gradient.addColorStop(1, 'rgba(22, 160, 133, 0.02)');

        new Chart(ctx, {
            type: 'line',
            data: {
                labels: <?= json_encode($subjects); ?>,
                datasets: [{
                    label: 'Average Grade (%)',
                    data: <?= json_encode($grades); ?>,
                    fill: true,
                    backgroundColor: gradient,
                    borderColor: '#16a085',
                    borderWidth: 3,
                    tension: 0.4,
                    pointBackgroundColor: '#16a085',
                    pointBorderColor: '#fff',
                    pointBorderWidth: 2,
                    pointRadius: 5,
                    pointHoverRadius: 7,
                    pointHoverBackgroundColor: '#16a085',
                    pointHoverBorderColor: '#fff',
                    pointHoverBorderWidth: 3
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: { 
                    legend: { display: false },
                    tooltip: {
                        backgroundColor: 'rgba(44, 62, 80, 0.9)',
                        padding: 12,
                        titleColor: '#fff',
                        bodyColor: '#fff',
                        borderColor: '#16a085',
                        borderWidth: 1,
                        displayColors: false,
                        callbacks: {
                            label: function(context) {
                                return 'Grade: ' + context.parsed.y + '%';
                            }
                        }
                    }
                },
                scales: {
                    y: { 
                        beginAtZero: true, 
                        max: 100,
                        grid: {
                            color: 'rgba(0, 0, 0, 0.05)',
                            drawBorder: false
                        },
                        ticks: { 
                            color: '#7f8c8d',
                            font: {
                                size: 12
                            },
                            callback: function(value) {
                                return value + '%';
                            }
                        }
                    },
                    x: { 
                        grid: {
                            display: false,
                            drawBorder: false
                        },
                        ticks: { 
                            color: '#7f8c8d',
                            font: {
                                size: 11
                            },
                            maxRotation: 45,
                            minRotation: 45
                        }
                    }
                },
                interaction: {
                    intersect: false,
                    mode: 'index'
                }
            }
        });
        <?php endif; ?>
    </script>

</body>
</html>