<?php
session_start();
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'teacher') {
    header("Location: ../login.php");
    exit;
}

include("../config/db.php");

// ============ 1. ARCHIVE LOGIC (DATABASE DRIVEN) ============
$settings_query = $conn->query("SELECT current_school_year FROM system_settings WHERE id = 1");
$settings = $settings_query->fetch_assoc();
$active_school_year = $settings['current_school_year'] ?? '2025-2026';

// Allow user to select a year for archive viewing, default to active year
$context_year = isset($_GET['school_year']) ? $_GET['school_year'] : ($active_school_year);
$_SESSION['advisory_school_year'] = $context_year; 

$current_school_year = $context_year;
$is_archived_view = ($current_school_year != $active_school_year);
$user_id = intval($_SESSION['user_id']);

// --- Fetch Historical Years for Dropdown (from sections table) ---
$available_years = [];
$year_q = mysqli_query($conn, "SELECT DISTINCT school_year FROM sections WHERE adviser_id = (SELECT id FROM teachers WHERE user_id = $user_id) ORDER BY school_year DESC");

while($yr = mysqli_fetch_assoc($year_q)){
    $available_years[] = $yr['school_year'];
}
if (!in_array($active_school_year, $available_years)) {
    array_unshift($available_years, $active_school_year);
}
$available_years = array_unique($available_years);
// =========================================================================

// --- 2. DATA FETCHING: TEACHER INFO & ADVISORY SECTIONS ---
$tRes = mysqli_query($conn, "SELECT id, user_id, first_name, last_name FROM teachers WHERE user_id = $user_id");
if (!$tRes || mysqli_num_rows($tRes) === 0) { die("Teacher record not found."); }
$tRow = mysqli_fetch_assoc($tRes);
$teacher_id = intval($tRow['id']);

// Fetch sections where this teacher is the adviser for the CURRENT SCHOOL YEAR
$advisory_sql = "
    SELECT 
        s.id, s.name, s.grade_level_id, gl.name AS grade_name,
        (SELECT COUNT(st.id) FROM students st WHERE st.section_id = s.id AND st.school_year = ?) AS student_count
    FROM sections s 
    JOIN grade_levels gl ON s.grade_level_id = gl.id
    WHERE s.adviser_id = ? AND s.school_year = ?
";
$advisory_stmt = mysqli_prepare($conn, $advisory_sql);
// Binding THREE parameters: (student_year, teacher_id, section_year)
mysqli_stmt_bind_param($advisory_stmt, "sis", $current_school_year, $teacher_id, $current_school_year);
mysqli_stmt_execute($advisory_stmt);
$advisory_res = mysqli_stmt_get_result($advisory_stmt);
$advisory_sections = [];
$advisory_section_ids = [];
// Populate advisory sections and collect their IDs
while ($row = mysqli_fetch_assoc($advisory_res)) {
    $advisory_sections[] = [
        'id' => intval($row['id']),
        'name' => $row['name'],
        'grade_level_id' => intval($row['grade_level_id']),
        'grade_name' => $row['grade_name'],
        'student_count' => intval($row['student_count'] ?? 0)
    ];
    $advisory_section_ids[] = intval($row['id']);
}

// Initialize containers used later to avoid undefined-variable notices
$students_by_section = [];
$grades_by_student = [];
$subjects_by_section = [];
$primary_subjects = [];

if (!empty($advisory_section_ids)) {
    $section_ids_string = implode(',', $advisory_section_ids);

// 3. FETCH ALL STUDENTS FOR ADVISORY SECTIONS
$students_sql = "
    SELECT id, section_id, first_name, last_name, student_id AS student_identifier
    FROM students 
    WHERE section_id IN ($section_ids_string) 
    AND school_year = ? 
    ORDER BY last_name, first_name
";
$students_stmt = mysqli_prepare($conn, $students_sql);
// Binding ONE parameter: school_year
mysqli_stmt_bind_param($students_stmt, "s", $current_school_year);
mysqli_stmt_execute($students_stmt);
    $students_res = mysqli_stmt_get_result($students_stmt);
    $all_student_ids = [];

    while ($row = mysqli_fetch_assoc($students_res)) {
        $sec_id = intval($row['section_id']);
        $student_id = intval($row['id']);
        $students_by_section[$sec_id][$student_id] = $row;
        $all_student_ids[] = $student_id;
    }
    mysqli_stmt_close($students_stmt);
    
    // 4. FETCH ALL SUBJECTS ASSIGNED TO THESE SECTIONS (including components)
    $section_grade_levels_sql = "
        SELECT DISTINCT s.id AS subject_id, s.name, s.parent_subject_id, gl.id as grade_level_id, sec.id AS section_id, sec.is_special
        FROM teacher_assignments ta
        JOIN sections sec ON ta.section_id = sec.id
        JOIN subjects s ON ta.subject_id = s.id
        JOIN grade_levels gl ON sec.grade_level_id = gl.id
        WHERE ta.section_id IN ($section_ids_string) AND ta.school_year = ?
        GROUP BY s.id, sec.id
    ";
    $subjects_stmt = mysqli_prepare($conn, $section_grade_levels_sql);
    mysqli_stmt_bind_param($subjects_stmt, "s", $current_school_year);
    mysqli_stmt_execute($subjects_stmt);
    $subjects_res = mysqli_stmt_get_result($subjects_stmt);

    $all_subject_ids = [];
    $subject_id_map = [];

    while ($row = mysqli_fetch_assoc($subjects_res)) {
        $subj_id = intval($row['subject_id']);
        $is_component = !empty($row['parent_subject_id']);
        $row['is_component'] = $is_component;
        $row['display_id'] = $is_component ? intval($row['parent_subject_id']) : $subj_id; // For grouping components under MAPEH
        $sec_id_for_row = intval($row['section_id']);

        // Exclude Farm Subject and Research for non-special sections
        $is_special_section = intval($row['is_special']) === 1;
        if (!$is_special_section && in_array($row['name'], ['Farm Subject', 'Research'])) {
            continue;
        }
        
        // Store per section subjects
        if (!isset($subjects_by_section[$sec_id_for_row])) {
            $subjects_by_section[$sec_id_for_row] = [];
        }
        $subjects_by_section[$sec_id_for_row][$subj_id] = $row;
        $all_subject_ids[] = $subj_id;
        $subject_id_map[$subj_id] = $row;
    }
    mysqli_stmt_close($subjects_stmt);
    
    // 5. FETCH ALL GRADES 
    if (!empty($all_student_ids) && !empty($all_subject_ids)) {
        // Build comma-separated ID lists for the IN clauses
        $student_ids_string = implode(',', array_map('intval', $all_student_ids));
        $subject_ids_string = implode(',', array_map('intval', $all_subject_ids));
        
        $grades_sql = "
            SELECT student_id, quarter, grade, status, subject_id 
            FROM grades 
            WHERE student_id IN ($student_ids_string) 
            AND subject_id IN ($subject_ids_string)
            AND school_year = ?
        ";
        $grades_stmt = mysqli_prepare($conn, $grades_sql);
        // Binding the school year parameter
        mysqli_stmt_bind_param($grades_stmt, "s", $current_school_year);
        mysqli_stmt_execute($grades_stmt);
        $grades_res = mysqli_stmt_get_result($grades_stmt);
        
        while ($row = mysqli_fetch_assoc($grades_res)) {
            $s_id = intval($row['student_id']);
            $q = intval($row['quarter']);
            $subj_id = intval($row['subject_id']);
            
            $grades_by_student[$s_id][$q][$subj_id] = floatval($row['grade']);
        }
        mysqli_stmt_close($grades_stmt);

        // Map grades back to student array
        foreach ($students_by_section as $sec_id => &$students) {
            foreach ($students as $s_id => &$student) {
                $student['grades'] = $grades_by_student[$s_id] ?? [];
            }
        }
        unset($students);
        unset($student);
    }
}

// Function to safely calculate General Average
function calculate_gwa($student_grades, $quarter, $required_subject_ids) {
    if (!isset($student_grades[$quarter])) {
        return ['avg' => null, 'missing' => true, 'count' => 0];
    }
    
    $quarter_grades = $student_grades[$quarter];
    $total_sum = 0;
    $grade_count = 0;
    $missing_grade = false;

    foreach ($required_subject_ids as $subj_id) {
        if (isset($quarter_grades[$subj_id]) && $quarter_grades[$subj_id] !== null) {
            $total_sum += $quarter_grades[$subj_id];
            $grade_count++;
        } else {
            $missing_grade = true;
            break; // Stop calculation immediately as GWA requires all grades
        }
    }

    if ($missing_grade || $grade_count < count($required_subject_ids)) {
        return ['avg' => null, 'missing' => true, 'count' => $grade_count];
    }

    return ['avg' => round($total_sum / $grade_count, 2), 'missing' => false, 'count' => $grade_count];
}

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
    <title>Advisory Class Dashboard • Teacher</title>
    <style>
    /* CSS from input_grades.php (simplified for space) */
    * { margin: 0; padding: 0; box-sizing: border-box; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif; }
    body { background-color: #f0f2f5; color: #1a1a1a; }
    
    /* HEADER */
    .header{background:linear-gradient(135deg,#16a085 0%,#0e8c73 100%);padding:0 20px;display:flex;align-items:center;justify-content:space-between;height:65px;box-shadow:0 2px 8px rgba(0,0,0,0.1);position:fixed;top:0;left:0;right:0;z-index:1000;}
    .header-left{display:flex;align-items:center;gap:15px;}
    .school-logo{width:45px;height:45px;background:white;border-radius:50%;display:flex;align-items:center;justify-content:center;}
    .logo-image{width:100%;height:100%;object-fit:contain;}
    .school-name{color:white;font-size:16px;font-weight:600;letter-spacing:0.5px;}
    .header-right { display: flex; align-items: center; gap: 15px; }
    .user-info { text-align: right; }
    .user-name { color: white; font-size: 14px; font-weight: 600; }
    .user-role { color: rgba(255,255,255,0.8); font-size: 12px; }
    .user-avatar { width: 40px; height: 40px; background: #3bc9b0; border-radius: 50%; display: flex; align-items: center; justify-content: center; color: white; font-weight: 600; font-size: 16px; }
    
    /* SIDEBAR */
    .sidebar { position: fixed; left: 0; top: 65px; bottom: 0; width: 250px; background: #2c3e50; transition: width 0.3s ease; overflow-y: auto; z-index: 999; }
    .sidebar.collapsed { width: 65px; }
    .sidebar-toggle { background: #34495e; border: none; color: white; padding: 15px; width: 100%; cursor: pointer; font-size: 20px; text-align: left; transition: background 0.2s; }
    .sidebar-menu { padding: 20px 0; }
    .menu-item { display: flex; align-items: center; padding: 15px 20px; color: rgba(255,255,255,0.8); text-decoration: none; transition: all 0.2s; white-space: nowrap; }
    .menu-item:hover { background: #34495e; color: white; }
    .menu-item.active { background: #34495e; color: white; border-left: 4px solid #16a085; }
    .menu-icon { width: 24px; min-width: 24px; height: 24px; margin-right: 15px; display: flex; align-items: center; justify-content: center; }
    .menu-text { font-size: 14px; font-weight: 500; }
    .logout-section { position: absolute; bottom: 0; width: 100%; }
    .logout-btn { display: flex; align-items: center; padding: 15px 20px; color: rgba(255,255,255,0.8); text-decoration: none; background: #1a252f; transition: all 0.2s; white-space: nowrap; }
    .sidebar.collapsed .menu-text{display:none;}
    .sidebar.collapsed .menu-icon{margin-right:0;}
    
    /* MAIN CONTENT */
    .main-content { margin-left: 250px; margin-top: 65px; padding: 30px; transition: margin-left 0.3s ease; }
    .sidebar.collapsed ~ .main-content { margin-left: 65px; }
    .content-header { background: white; padding: 25px; border-radius: 10px; box-shadow: 0 2px 8px rgba(0,0,0,0.08); margin-bottom: 25px; display: flex; justify-content: space-between; align-items: flex-start; }
    .header-info h2 { font-size: 24px; color: #2c3e50; margin-bottom: 8px; }
    .header-info p { color: #7f8c8d; font-size: 14px; margin-bottom: 5px; }
    .empty-state { text-align: center; padding: 60px 20px; color: #95a5a6; }
    
    /* Archive Dropdown Styles */
    .header-actions { text-align: right; }
    .header-actions label { font-size: 12px; font-weight: 600; color: #7f8c8d; display: block; margin-bottom: 4px; }
    .header-actions select { padding: 8px 12px; border-radius: 6px; border: 1px solid #ddd; font-weight: 600; color: #2c3e50; cursor: pointer; transition: border-color 0.2s; }
    
    /* Advisory Specific Styles */
    .section-block { background: white; border-radius: 10px; box-shadow: 0 2px 8px rgba(0,0,0,0.08); margin-bottom: 25px; }
    .section-header { padding: 20px; background: #ecf0f1; border-radius: 10px 10px 0 0; border-bottom: 2px solid #bdc3c7; cursor: pointer; display: flex; justify-content: space-between; align-items: center; transition: background 0.2s; }
    .section-header:hover { background: #e0e6e8; }
    .section-header h2 { font-size: 20px; color: #2c3e50; }
    .section-header p { font-size: 14px; color: #7f8c8d; }
    .section-arrow { font-size: 16px; transition: transform 0.3s; }
    .section-arrow.rotated { transform: rotate(180deg); }
    .section-students-container { display: none; padding: 20px; border-radius: 0 0 10px 10px; }
    
    .student-card { border: 1px solid #ddd; margin-bottom: 15px; border-radius: 8px; overflow: hidden; }
    .student-header { padding: 12px 15px; background: #fff; cursor: pointer; display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid #eee; }
    .student-header.active { background: #f8f9fa; }
    .student-info { display: flex; align-items: center; gap: 15px; }
    .avatar-circle { width: 35px; height: 35px; background: #3498db; border-radius: 50%; display: flex; align-items: center; justify-content: center; color: white; font-weight: 600; font-size: 14px; flex-shrink: 0; }
    .student-name { font-weight: 600; color: #2c3e50; font-size: 15px; }
    .toggle-icon { font-size: 14px; transition: transform 0.3s; }
    .toggle-icon.rotated { transform: rotate(180deg); }
    
    .grades-container { display: none; padding: 15px; background: #fdfdfd; }
    
    .grades-table { width: 100%; border-collapse: collapse; margin-top: 10px; }
    .grades-table th, .grades-table td { padding: 8px 10px; text-align: center; border: 1px solid #dee2e6; }
    .grades-table th { background: #34495e; color: white; font-weight: 600; font-size: 12px; }
    .grades-table td:first-child { text-align: left; background: #fafbfc; font-weight: 500; color: #2c3e50; }
    
    .grade-pass { color: #16a085; font-weight: 700; }
    .grade-fail { color: #e74c3c; font-weight: 700; background-color: #fcecec; }
    .grade-missing { color: #95a5a6; font-style: italic; }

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
        
        /* CONTENT HEADER: Stack elements vertically */
        .content-header { 
            flex-direction: column; 
            align-items: flex-start; 
            gap: 15px; 
        }
        
        /* ACTIONS: Align left on mobile */
        .header-actions { text-align: left; width: 100%; }
        .header-actions select { width: 100%; }

        /* GRADES TABLE: Add scroll if table is too wide */
        .grades-container { overflow-x: auto; }
        .grades-table { min-width: 600px; /* Forces scroll if squeezed */ }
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
            <div class="user-name"><?php echo htmlspecialchars($tRow['first_name'] . ' ' . $tRow['last_name']); ?></div>
            <div class="user-role">Teacher</div>
        </div>
        <div class="user-avatar"><?php $username = $_SESSION['last_name']; echo strtoupper(substr($username, 0, 1)); ?></div>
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
            <h2>My Advisory Class Performance</h2>
            <p>Viewing grades for School Year: <?= htmlspecialchars($current_school_year) ?></p>
            <?php if($is_archived_view): ?>
                <p style="color: #e67e22; font-weight:bold; margin-top: 8px;">🔒 READ-ONLY: Viewing Archived Advisory Data</p>
            <?php endif; ?>
        </div>
        <div class="header-actions">
            <form method="GET" action="advisory.php">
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

    <?php if (empty($advisory_sections)): ?>
        <div class="empty-state">
            <h2>No Advisory Class Assigned</h2>
            <p>You are not currently listed as an adviser for any section in the year <?= htmlspecialchars($current_school_year) ?>.</p>
        </div>
    <?php else: ?>

        <?php foreach ($advisory_sections as $section): ?>
            <?php 
                $sec_id = $section['id'];
                $students = $students_by_section[$sec_id] ?? [];
                // Build per-section primary subjects (exclude components) and sort by name
                $section_subjects = array_filter($subjects_by_section[$sec_id] ?? [], function($s){ return !$s['is_component']; });
                uasort($section_subjects, function($a,$b){ return strcasecmp($a['name'], $b['name']); });
                // Get required subject IDs for GWA calculation
                $required_subject_ids = array_column($section_subjects, 'subject_id');
            ?>
            
            <div class="section-block">
                <div class="section-header" onclick="toggleSection('sec-<?= $sec_id ?>', 'arrow-<?= $sec_id ?>')">
                    <div>
                        <h2><?= htmlspecialchars($section['name']) ?></h2>
                        <p>
                            <?= htmlspecialchars($section['grade_name']) ?> 
                            • <?= count($students) ?> Students
                            • <?= count($section_subjects) ?> Core Subjects
                        </p>
                    </div>
                    <div class="section-arrow" id="arrow-<?= $sec_id ?>">&#9660;</div>
                </div>

                <div class="section-students-container" id="sec-<?= $sec_id ?>">
                    <?php if(empty($students)): ?>
                        <p style="text-align:center; padding:10px; color:#777;">No students found in this section for the selected year.</p>
                    <?php else: ?>
                        
                        <?php foreach($students as $student_id => $student): ?>
                        <div class="student-card">
                            <div class="student-header" onclick="toggleGrades('grades-<?= $student_id ?>', 'icon-<?= $student_id ?>', this)">
                                <div class="student-info">
                                    <div class="avatar-circle">
                                        <?= strtoupper(substr($student['first_name'],0,1).substr($student['last_name'],0,1)) ?>
                                    </div>
                                    <span class="student-name"><?= htmlspecialchars($student['last_name'] . ", " . $student['first_name']) ?></span>
                                </div>
                                <div class="toggle-icon" id="icon-<?= $student_id ?>">&#9660;</div>
                            </div>

                            <div class="grades-container" id="grades-<?= $student_id ?>">
                                <div style="overflow-x:auto;">
                                    <table class="grades-table">
                                        <thead>
                                            <tr>
                                                <th style="width: 100px;">Quarter</th>
                                                <?php foreach($section_subjects as $subj_info): ?>
                                                    <th title="<?= htmlspecialchars($subj_info['name']) ?>"><?= htmlspecialchars($subj_info['name']) ?></th>
                                                <?php endforeach; ?>
                                                <th style="width: 80px;">Gen. Avg</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php for($q=1; $q<=4; $q++): ?>
                                            <tr>
                                                <td>Quarter <?= $q ?></td>
                                                <?php 
                                                // General Average Calculation based on the 'all grades present' rule
                                                $gwa_result = calculate_gwa($student['grades'], $q, $required_subject_ids);
                                                ?>
                                                
                                                <?php foreach($section_subjects as $subj_id => $subj_info): 
                                                    $grade = $student['grades'][$q][$subj_id] ?? null;
                                                    
                                                    if ($grade !== null) {
                                                        $class = ($grade < 75) ? 'grade-fail' : 'grade-pass';
                                                        echo "<td class='$class'>".number_format($grade, 0)."</td>";
                                                    } else {
                                                        echo "<td class='grade-missing'>-</td>";
                                                    }
                                                endforeach; ?>
                                                
                                                <?php if (!$gwa_result['missing'] && $gwa_result['avg'] !== null): ?>
                                                    <td style='font-weight:bold; background:#eee; color:#2c3e50;'>
                                                        <?= number_format($gwa_result['avg'], 2) ?>
                                                    </td>
                                                <?php else: ?>
                                                    <td style='background:#fcfcfc; color:#ccc;'>
                                                        NULL
                                                    </td>
                                                <?php endif; ?>
                                            </tr>
                                            <?php endfor; ?>
                                        </tbody>
                                    </table>
                                </div>
                                <p style="font-size:12px; margin-top:10px; color:#7f8c8d;">NULL General Average means not all required subject grades were present for that quarter.</p>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>

    <?php endif; ?>
</div>

<script>
    const sidebar = document.getElementById('sidebar');
        function toggleSidebar() {
            sidebar.classList.toggle('collapsed');
            localStorage.setItem('sidebarCollapsed', sidebar.classList.contains('collapsed'));
        }
        (function(){ if(localStorage.getItem('sidebarCollapsed')==='true') sidebar.classList.add('collapsed'); })();

    function toggleSection(containerId, arrowId) {
        const el = document.getElementById(containerId);
        const arrow = document.getElementById(arrowId);
        const isCollapsed = el.style.display === "block";
        
        // Close all other sections
        document.querySelectorAll('.section-students-container').forEach(c => c.style.display = 'none');
        document.querySelectorAll('.section-arrow').forEach(a => a.classList.remove('rotated'));

        if (!isCollapsed) {
            el.style.display = "block";
            arrow.classList.add("rotated");
        }
    }

    function toggleGrades(elementId, iconId, headerElement) {
        const el = document.getElementById(elementId);
        const icon = document.getElementById(iconId);
        if (el.style.display === "block") {
            el.style.display = "none";
            icon.classList.remove("rotated");
            headerElement.classList.remove("active");
        } else {
            el.style.display = "block";
            icon.classList.add("rotated");
            headerElement.classList.add("active");
        }
    }
</script>
</body>
</html>