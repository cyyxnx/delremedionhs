<?php
session_start();
if (!isset($_SESSION['role']) || $_SESSION['role'] != 'teacher') {
    header("Location: ../login.php");
    exit;
}
include("../config/db.php");

// Fetch teacher ID
$teacher_id = intval($_SESSION['user_id']);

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


// --- 2. Fetch Sections (FILTERED BY YEAR) ---
$sections = [];
$sectionsQuery = mysqli_query($conn, "
    SELECT DISTINCT s.id, s.name, s.grade_level 
    FROM sections s
    JOIN teacher_assignments ta ON ta.section_id = s.id
    WHERE ta.teacher_id = '$teacher_id' AND ta.school_year = '$current_school_year'
    ORDER BY s.grade_level, s.name
");
while($sec = mysqli_fetch_assoc($sectionsQuery)) {
    $sections[] = $sec;
}

// Group sections by grade level for dropdowns
$sectionsByGrade = [];
foreach($sections as $sec) {
    $grade = $sec['grade_level'];
    if(!isset($sectionsByGrade[$grade])) {
        $sectionsByGrade[$grade] = [];
    }
    $sectionsByGrade[$grade][] = $sec;
}
ksort($sectionsByGrade);

// --- 3. Fetch Subjects (FILTERED BY YEAR) ---
$teacherSubjects = [];
$subjectsQuery = mysqli_query($conn, "
    SELECT DISTINCT sub.id, sub.name, ta.section_id
    FROM teacher_assignments ta
    JOIN subjects sub ON ta.subject_id = sub.id
    WHERE ta.teacher_id = '$teacher_id' AND ta.school_year = '$current_school_year'
    ORDER BY sub.name
");
while($row = mysqli_fetch_assoc($subjectsQuery)){
    $subj_name = $row['name'];
    if(!isset($teacherSubjects[$subj_name])){
        $teacherSubjects[$subj_name] = ['id' => $row['id'], 'sections' => []];
    }
    $teacherSubjects[$subj_name]['sections'][] = $row['section_id'];
}

// --- 4. Fetch Data for Charts (Averages - FILTERED BY YEAR) ---
// Average per section (All subjects)
$allSubjectsAverages = [];
foreach($sections as $sec) {
    $section_id = $sec['id'];
    
    // If Active: Join students (current enrollment) -> grades
    // If Archive: Join grades (history) -> students (profile)
    if (!$is_archived_view) {
        $avgQuery = mysqli_query($conn, "
            SELECT AVG(g.grade) AS avg_grade 
            FROM students st
            LEFT JOIN grades g ON g.student_id = st.id AND g.school_year = '$current_school_year'
            WHERE st.section_id = '$section_id'
        ");
    } else {
        // Archive Mode: Look directly at grades table filtered by section name & year
        // We need section name because section_id might change or be reused technically (though name is safer for history display logic usually)
        // But since we fetched section_id from teacher_assignments history, we can use section_id if grades table has it? 
        // Your grades table stores section_name. Let's use that for archive consistency.
        $sec_name = $sec['name'];
        $avgQuery = mysqli_query($conn, "
            SELECT AVG(grade) AS avg_grade 
            FROM grades 
            WHERE section_name = '$sec_name' AND school_year = '$current_school_year'
        ");
    }
    
    $avgRow = mysqli_fetch_assoc($avgQuery);
    $allSubjectsAverages[$sec['name']] = round($avgRow['avg_grade'] ?? 0, 2);
}

// Average per section per subject
$subjectSectionAverages = [];
foreach($teacherSubjects as $subj_name => $subj_data) {
    $subj_id = $subj_data['id'];
    $handled_sections = $subj_data['sections'];
    
    foreach($sections as $sec) {
        $section_id = $sec['id'];
        $section_name = $sec['name'];
        
        if(!in_array($section_id, $handled_sections)) {
            $subjectSectionAverages[$subj_name][$section_name] = 0;
        } else {
            if (!$is_archived_view) {
                $avgQuery = mysqli_query($conn, "
                    SELECT AVG(g.grade) AS avg_grade 
                    FROM students st
                    LEFT JOIN grades g ON g.student_id = st.id AND g.school_year = '$current_school_year'
                    WHERE st.section_id = '$section_id' AND g.subject_id = '$subj_id'
                ");
            } else {
                $avgQuery = mysqli_query($conn, "
                    SELECT AVG(grade) AS avg_grade 
                    FROM grades 
                    WHERE section_name = '$section_name' AND subject_id = '$subj_id' AND school_year = '$current_school_year'
                ");
            }
            $avgRow = mysqli_fetch_assoc($avgQuery);
            $subjectSectionAverages[$subj_name][$section_name] = round($avgRow['avg_grade'] ?? 0, 2);
        }
    }
}

// --- 5. Fetch Detailed Student Grade Data for Lists (FILTERED BY YEAR) ---
$detailedGradeData = [];

if (!$is_archived_view) {
    // Active: Students currently in section
    // Added: s.grade_level and g.quarter
    $rawGradeQuery = mysqli_query($conn, "
        SELECT 
            CONCAT(st.first_name, ' ', st.last_name) as student_name,
            st.id as student_id,
            s.name as section_name,
            s.grade_level,
            sub.name as subject_name,
            COALESCE(g.grade, 0) as grade,
            COALESCE(g.quarter, '1st') as quarter 
        FROM students st
        JOIN sections s ON st.section_id = s.id
        LEFT JOIN grades g ON st.id = g.student_id AND g.school_year = '$current_school_year'
        LEFT JOIN subjects sub ON g.subject_id = sub.id
        WHERE s.id IN (SELECT section_id FROM teacher_assignments WHERE teacher_id = '$teacher_id' AND school_year = '$current_school_year')
    ");
} else {
    // Archive: Grades history table
    // Added: grade_level (assuming it's not in grades table, we join section to get it) and quarter
    $rawGradeQuery = mysqli_query($conn, "
        SELECT 
            g.student_name,
            g.student_id,
            g.section_name,
            s.grade_level,
            sub.name as subject_name,
            g.grade,
            g.quarter
        FROM grades g
        JOIN subjects sub ON g.subject_id = sub.id
        LEFT JOIN sections s ON g.section_name = s.name 
        WHERE g.school_year = '$current_school_year'
          AND g.subject_id IN (SELECT subject_id FROM teacher_assignments WHERE teacher_id = '$teacher_id' AND school_year = '$current_school_year')
          AND g.section_name IN (SELECT s.name FROM sections s JOIN teacher_assignments ta ON s.id = ta.section_id WHERE ta.teacher_id = '$teacher_id' AND ta.school_year = '$current_school_year')
    ");
}

while($row = mysqli_fetch_assoc($rawGradeQuery)) {
    // Standardize quarter format just in case
    $detailedGradeData[] = $row;
}

// Calculate general averages for lists
$studentGeneralAverages = [];
// (Re-using logic in JS mostly, but if needed here for fallback)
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
    <title>Teacher Dashboard</title>
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <style>
    /* [Existing CSS preserved] */
    * {margin:0;padding:0;box-sizing:border-box;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,"Helvetica Neue",Arial,sans-serif;}
    body{background-color:#f0f2f5;color:#1a1a1a;}
    
    /* HEADER */
    .header{background:linear-gradient(135deg,#16a085 0%,#0e8c73 100%);padding:0 20px;display:flex;align-items:center;justify-content:space-between;height:65px;box-shadow:0 2px 8px rgba(0,0,0,0.1);position:fixed;top:0;left:0;right:0;z-index:1000;}
    .header-left{display:flex;align-items:center;gap:15px;}
    .school-logo{width:45px;height:45px;background:white;border-radius:50%;display:flex;align-items:center;justify-content:center;}
    .logo-image{width:100%;height:100%;object-fit:contain;}
    .school-name{color:white;font-size:16px;font-weight:600;letter-spacing:0.5px;}
    .header-right{display:flex;align-items:center;gap:15px;}
    .user-info{text-align:right;}
    .user-name{color:white;font-size:14px;font-weight:600;}
    .user-role{color:rgba(255,255,255,0.8);font-size:12px;}
    .user-avatar{width:40px;height:40px;background:#3bc9b0;border-radius:50%;display:flex;align-items:center;justify-content:center;color:white;font-weight:600;font-size:16px;cursor:pointer;}
    
    /* SIDEBAR */
    .sidebar{position:fixed;left:0;top:65px;bottom:0;width:250px;background:#2c3e50;transition:width 0.3s ease;overflow:hidden;z-index:999;}
    .sidebar.collapsed{width:65px;}
    .sidebar-toggle{background:#34495e;border:none;color:white;padding:15px;width:100%;cursor:pointer;font-size:20px;text-align:left;transition:background 0.2s;}
    .sidebar-toggle:hover{background:#3d5a73;}
    .sidebar-menu{padding:20px 0;}
    .menu-item{display:flex;align-items:center;padding:15px 20px;color:rgba(255,255,255,0.8);text-decoration:none;transition:all 0.2s;white-space:nowrap;}
    .menu-item:hover{background:#34495e;color:white;}
    .menu-item.active{background:#34495e;color:white;border-left:4px solid #16a085;}
    .menu-icon{width:24px;min-width:24px;height:24px;margin-right:15px;display:flex;align-items:center;justify-content:center;}
    .menu-text{font-size:14px;font-weight:500;}
    .sidebar.collapsed .menu-text{display:none;}
    .sidebar.collapsed .menu-icon{margin-right:0;}
    .logout-section{position:absolute;bottom:0;width:100%;}
    .logout-btn{display:flex;align-items:center;padding:15px 20px;color:rgba(255,255,255,0.8);text-decoration:none;background:#1a252f;transition:all 0.2s;white-space:nowrap;}
    .logout-btn{display:flex;align-items:center;padding:15px 20px;color:rgba(255,255,255,0.8);text-decoration:none;background:#1a252f;transition:all 0.2s;white-space:nowrap;}
    .logout-btn:hover{background:#243442;color:white;}
    
    /* MAIN CONTENT */
    .main-content{margin-left:250px;margin-top:65px;padding:30px;transition:margin-left 0.3s ease;min-height:calc(100vh - 65px);}
    .sidebar.collapsed ~ .main-content{margin-left:65px;}
    .content-header{background:white;padding:25px;border-radius:8px;box-shadow:0 2px 4px rgba(0,0,0,0.05);margin-bottom:25px;}
    .content-header h2{font-size:24px;color:#2c3e50;margin-bottom:8px;}
    .content-header p{color:#7f8c8d;font-size:14px;}
    .content-body{background:white;padding:25px;border-radius:8px;box-shadow:0 2px 4px rgba(0,0,0,0.05);}
    
    /* DASHBOARD ELEMENTS */
    .chart-container { position: relative; background: #ffffff; border-radius: 12px; padding: 20px; box-shadow: 0 4px 12px rgba(0,0,0,0.08); border: 1px solid #e8ecef; transition: transform 0.2s, box-shadow 0.2s; }
    .chart-container:hover { transform: translateY(-2px); box-shadow: 0 6px 16px rgba(0,0,0,0.12); }
    .chart-title { font-size: 18px; font-weight: 600; color: #2c3e50; margin-bottom: 15px; padding-bottom: 10px; border-bottom: 2px solid #16a085; }
    
    .filter-container { background: #f8f9fa; padding: 15px 20px; border-radius: 8px; margin-bottom: 20px; border: 1px solid #e8ecef; display: flex; gap: 20px; align-items: center; flex-wrap: wrap; }
    .filter-container label { font-weight: 600; color: #2c3e50; margin-right: 5px; font-size: 14px; }
    .filter-container select { padding: 10px 15px; border-radius: 6px; border: 2px solid #ddd; font-size: 14px; background: white; color: #2c3e50; cursor: pointer; transition: all 0.2s; min-width: 200px; }
    .filter-container select:hover { border-color: #16a085; }
    .filter-container select:focus { outline: none; border-color: #16a085; box-shadow: 0 0 0 3px rgba(22,160,133,0.1); }
    
    .charts-grid { display: grid; grid-template-columns: 70% 30%; gap: 25px; margin-top: 20px; }
    @media (max-width: 1024px) { .charts-grid { grid-template-columns: 1fr; } }
    
    .student-lists-container {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
        gap: 20px;
        margin-top: 20px;
    }
    
    .student-list-box { background: #ffffff; border-radius: 12px; padding: 20px; box-shadow: 0 4px 12px rgba(0,0,0,0.08); border: 1px solid #e8ecef; }
    .student-list-box h3 { font-size: 18px; font-weight: 600; color: #2c3e50; margin-bottom: 15px; padding-bottom: 10px; border-bottom: 2px solid #16a085; }
    .student-list-box ul { list-style: none; padding: 0; max-height: 320px; overflow-y: auto; }
    .student-list-box ul li { padding: 10px 12px; margin-bottom: 8px; background: #f8f9fa; border-radius: 6px; border-left: 3px solid #16a085; font-size: 14px; color: #2c3e50; transition: all 0.2s; display: flex; justify-content: space-between;}
    .student-list-box ul li:hover { background: #e8f5f1; transform: translateX(5px); }
    
    #topStudentsList li { border-left-color: #16a085; }
    #needsHelpList li { border-left-color: #f39c12; }
    #failedStudentsList li { border-left-color: #e74c3c; }
    .grade-badge { font-weight: bold; background: #fff; padding: 2px 6px; border-radius: 4px; border: 1px solid #ddd; font-size: 12px;}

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

        /* FILTERS: Stack vertically */
        .filter-container { flex-direction: column; align-items: stretch; gap: 10px; }
        .filter-container select { width: 100%; min-width: unset; }

        /* GRIDS: Stack everything vertically */
        .charts-grid { grid-template-columns: 1fr; }
        .student-lists-container { grid-template-columns: 1fr; }
        
        /* BOXES: Reduce padding on small screens */
        .chart-container, .student-list-box { padding: 15px; }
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
    <div class="content-header" style="display:flex; justify-content:space-between; align-items:center;">
        <div>
            <h2>My Statistics</h2>
            <?php if($is_archived_view): ?>
                <p style="color: #e67e22; font-weight:bold;">⚠️ Viewing Archived History: <?= $current_school_year ?></p>
            <?php else: ?>
                <p>Average Grades per Section and Student Performance</p>
            <?php endif; ?>
        </div>
        
        <div>
            <form method="GET" action="dashboard.php">
                <label style="font-size: 12px; font-weight: 600; color: #7f8c8d; display: block; margin-bottom: 4px;">ACADEMIC SESSION</label>
                <select name="school_year" onchange="this.form.submit()" style="padding: 8px 12px; border-radius: 6px; border: 1px solid #ddd; font-weight: 600; color: #2c3e50; cursor: pointer;">
                    <option value="<?= $active_school_year ?>" <?= $current_school_year == $active_school_year ? 'selected' : '' ?>>
                        <?= $active_school_year ?> (Active)
                    </option>
                    <?php
                    // Fetch years from grades table where this teacher had students
                    // (This is a simplified history check)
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
        <div class="charts-grid">
            <div class="chart-container">
                <div class="chart-title">Average Grades by Section</div>
                <div class="filter-container">
                    <label for="subjectFilter">Select Subject:</label>
                    <select id="subjectFilter" onchange="updateCharts()">
                        <option value="">All Subjects</option>
                        <?php foreach($teacherSubjects as $subj_name => $data): ?>
                            <option value="<?= htmlspecialchars($subj_name) ?>"><?= htmlspecialchars($subj_name) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <canvas id="avgGradesChart"></canvas>
            </div>
            <div class="chart-container">
                <div class="chart-title">Pass/Fail Distribution</div>
                <div class="filter-container">
                    <label for="sectionFilter">Select Section:</label>
                    <select id="sectionFilter" onchange="updateCharts()">
                        <option value="">All Sections</option>
                        <?php foreach($sectionsByGrade as $grade => $secs): ?>
                            <optgroup label="Grade <?= htmlspecialchars($grade) ?>">
                                <?php foreach($secs as $sec): ?>
                                    <option value="<?= htmlspecialchars($sec['name']) ?>"><?= htmlspecialchars($sec['name']) ?></option>
                                <?php endforeach; ?>
                            </optgroup>
                        <?php endforeach; ?>
                    </select>
                </div>
                <canvas id="passFailChart"></canvas>
            </div>
        </div>
    </div>

 <div class="content-header" style="margin-top:30px;">
        <h2>Student Performance</h2>
        <p>Breakdown by Grade, Section, Subject and Quarter</p>
    </div>
    <div class="content-body">
        <div class="filter-container" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 15px;">
            
            <div>
                <label for="gradeLevelFilter">Grade Level:</label>
                <select id="gradeLevelFilter" onchange="updateStudentLists()" style="width:100%">
                    <option value="">All Grade Levels</option>
                    <option value="7">Grade 7</option>
                    <option value="8">Grade 8</option>
                    <option value="9">Grade 9</option>
                    <option value="10">Grade 10</option>
                </select>
            </div>

            <div>
                <label for="sectionFilter2">Section:</label>
                <select id="sectionFilter2" onchange="updateStudentLists()" style="width:100%">
                    <option value="">All Sections</option>
                    <?php foreach($sectionsByGrade as $grade => $secs): ?>
                        <optgroup label="Grade <?= htmlspecialchars($grade) ?>">
                            <?php foreach($secs as $sec): ?>
                                <option value="<?= htmlspecialchars($sec['name']) ?>"><?= htmlspecialchars($sec['name']) ?></option>
                            <?php endforeach; ?>
                        </optgroup>
                    <?php endforeach; ?>
                </select>
            </div>

            <div>
                <label for="subjectFilter2">Subject:</label>
                <select id="subjectFilter2" onchange="updateStudentLists()" style="width:100%">
                    <option value="">All Subjects</option>
                    <?php foreach($teacherSubjects as $subj_name => $data): ?>
                        <option value="<?= htmlspecialchars($subj_name) ?>"><?= htmlspecialchars($subj_name) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div>
                <label for="quarterFilter">Quarter:</label>
                <select id="quarterFilter" onchange="updateStudentLists()" style="width:100%">
                    <option value="">All Quarters</option>
                    <option value="1st">1st Quarter</option>
                    <option value="2nd">2nd Quarter</option>
                    <option value="3rd">3rd Quarter</option>
                    <option value="4th">4th Quarter</option>
                </select>
            </div>
            
        </div>
        
        <div class="student-lists-container">
            <div class="student-list-box">
                <h3 style="border-bottom-color: #16a085;">Top Students</h3>
                <ul id="topStudentsList"></ul>
            </div>
            <div class="student-list-box">
                <h3 style="border-bottom-color: #f39c12;">Needs Improvement</h3>
                <ul id="needsHelpList"></ul>
            </div>
            <div class="student-list-box">
                <h3 style="border-bottom-color: #e74c3c;">Failed Students</h3>
                <ul id="failedStudentsList"></ul>
            </div>
        </div>
    </div>

<script>
// --- Data Preparation ---
let sectionNames = <?= json_encode(array_column($sections, 'name')) ?>;
let allSubjectsAverages = <?= json_encode($allSubjectsAverages) ?>;
let subjectSectionAverages = <?= json_encode($subjectSectionAverages) ?>;

// Detailed data for lists
let detailedGradeData = <?= json_encode($detailedGradeData) ?>; 

const avgGradesCtx = document.getElementById('avgGradesChart').getContext('2d');
const passFailCtx = document.getElementById('passFailChart').getContext('2d');

// --- Helper: Get Grade Data for Charts ---
function getStudentDataForCharts(section) {
    let dataPool = detailedGradeData;
    let filtered = section ? dataPool.filter(s => s.section_name === section) : dataPool;
    let pass = 0, fail = 0;
    
    // Aggregate per student
    let studentAverages = {};
    filtered.forEach(s => {
        if(!studentAverages[s.student_id]) {
            studentAverages[s.student_id] = { total: 0, count: 0 };
        }
        let g = parseFloat(s.grade);
        if(g > 0) {
            studentAverages[s.student_id].total += g;
            studentAverages[s.student_id].count++;
        }
    });
    
    // Count pass/fail
    Object.values(studentAverages).forEach(student => {
        if(student.count > 0) {
            let avg = student.total / student.count;
            // Updated Logic: Below 75 is fail
            avg >= 75 ? pass++ : fail++;
        }
    });

    return {pass, fail};
}

// --- Charts Initialization ---
let avgGradesChart = new Chart(avgGradesCtx, {
    type: 'bar',
    data: {
        labels: sectionNames,
        datasets: [{
            label: 'Average Grade',
            data: sectionNames.map(s => allSubjectsAverages[s] || 0),
            backgroundColor: 'rgba(22, 160, 133, 0.8)',
            borderColor: '#16a085',
            borderWidth: 2,
            borderRadius: 8
        }]
    },
    options: {
        responsive: true,
        plugins: { legend: { position: 'top' } },
        scales: { y: { beginAtZero: true, max: 100 } }
    }
});

let passFailChart = new Chart(passFailCtx, {
    type: 'doughnut',
    data: {
        labels: ['Passed (≥75)', 'Failed (<75)'],
        datasets: [{
            data: [0, 0],
            backgroundColor: ['#16a085', '#e74c3c'],
            borderColor: ['#16a085', '#e74c3c'],
            borderWidth: 2
        }]
    },
    options: { responsive: true, plugins: { legend: { position: 'bottom' } } }
});

function updateCharts(){
    // 1. Bar Chart Logic
    let selectedSubject = document.getElementById('subjectFilter').value;
    if(selectedSubject && subjectSectionAverages[selectedSubject]) {
        let subjectData = sectionNames.map(s => subjectSectionAverages[selectedSubject][s] || 0);
        avgGradesChart.data.datasets[0].data = subjectData;
        avgGradesChart.data.datasets[0].label = selectedSubject + ' - Average Grade';
    } else {
        avgGradesChart.data.datasets[0].data = sectionNames.map(s => allSubjectsAverages[s] || 0);
        avgGradesChart.data.datasets[0].label = 'Average Grade (All Subjects)';
    }
    avgGradesChart.update();
    
    // 2. Pie Chart Logic
    let selectedSection = document.getElementById('sectionFilter').value;
    let pf = getStudentDataForCharts(selectedSection);
    passFailChart.data.datasets[0].data = [pf.pass, pf.fail];
    passFailChart.update();
}

// --- List Update Logic (UPDATED CATEGORIES) ---
function updateStudentLists(){
    let selSection = document.getElementById('sectionFilter2').value;
    let selSubject = document.getElementById('subjectFilter2').value;
    
    let topList = document.getElementById('topStudentsList');
    let helpList = document.getElementById('needsHelpList');
    let failedList = document.getElementById('failedStudentsList');
    
    topList.innerHTML = '';
    helpList.innerHTML = '';
    failedList.innerHTML = '';

    // 1. Determine Data Source
    let dataset = [];
    
    if (selSubject === "") {
        let grouped = {};
        detailedGradeData.forEach(item => {
            if (selSection && item.section_name !== selSection) return;
            
            if (!grouped[item.student_id]) {
                grouped[item.student_id] = { name: item.student_name, total: 0, count: 0 };
            }
            if(parseFloat(item.grade) > 0) {
                grouped[item.student_id].total += parseFloat(item.grade);
                grouped[item.student_id].count++;
            }
        });
        
        for (let id in grouped) {
            let avg = grouped[id].count > 0 ? (grouped[id].total / grouped[id].count) : 0;
            if(avg > 0) dataset.push({ name: grouped[id].name, grade: avg });
        }
    } else {
        detailedGradeData.forEach(item => {
            if (selSection && item.section_name !== selSection) return;
            if (item.subject_name !== selSubject) return;
            
            let g = parseFloat(item.grade);
            if (g > 0) dataset.push({ name: item.student_name, grade: g });
        });
    }

    // 2. Sort by Grade Descending (Highest to Lowest)
    dataset.sort((a, b) => b.grade - a.grade);

    // 3. Categorize based on new requirements
    
    // FAILED: Below 75
    let failingStudents = dataset.filter(s => s.grade < 75);

    // NEEDS IMPROVEMENT: 75 to 79
    // We reverse this list so the lowest (75) appear first, as they need the most help
    let needsImprovementStudents = dataset.filter(s => s.grade >= 75 && s.grade <= 79).reverse();

    // TOP STUDENTS: Above 79 (The highest)
    let topStudentsGroup = dataset.filter(s => s.grade > 79);

    // 4. Populate Lists

    // Failed Students
    if(failingStudents.length > 0) {
        failingStudents.forEach(s => {
            let li = document.createElement('li');
            li.innerHTML = `<span>${s.name}</span> <span class="grade-badge" style="color:#e74c3c">${s.grade.toFixed(2)}</span>`;
            failedList.appendChild(li);
        });
    } else {
        failedList.innerHTML = '<li style="border-left-color:#ccc; color:#777">No students failed.</li>';
    }

    // Needs Improvement (75 - 79)
    if(needsImprovementStudents.length > 0) {
        needsImprovementStudents.forEach(s => {
            let li = document.createElement('li');
            li.innerHTML = `<span>${s.name}</span> <span class="grade-badge" style="color:#f39c12">${s.grade.toFixed(2)}</span>`;
            helpList.appendChild(li);
        });
    } else {
        helpList.innerHTML = '<li style="border-left-color:#ccc; color:#777">No students.</li>';
    }

    // Top Students (>79, showing top 10)
    let top10 = topStudentsGroup.slice(0, 10);
    if(top10.length > 0) {
        top10.forEach(s => {
            let li = document.createElement('li');
            li.innerHTML = `<span>${s.name}</span> <span class="grade-badge" style="color:#16a085">${s.grade.toFixed(2)}</span>`;
            topList.appendChild(li);
        });
    } else {
        topList.innerHTML = '<li style="border-left-color:#ccc; color:#16a085">No students.</li>';
    }
}

// Initialize
updateCharts();
updateStudentLists();

</script>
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