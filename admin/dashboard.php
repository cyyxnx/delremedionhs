<?php
session_start();
// 1. Check Authorization
if (!isset($_SESSION['role']) || $_SESSION['role'] != 'admin') {
    header("Location: ../login.php");
    exit;
}

include("../config/db.php");

// 2. Get Current User Data using ID (Since session doesn't have username)
$current_user_id = $_SESSION['user_id']; // This is 15
$stmt_user = $conn->prepare("SELECT username FROM users WHERE id = ?");
$stmt_user->bind_param("i", $current_user_id);
$stmt_user->execute();
$res_user = $stmt_user->get_result();
$current_user_data = $res_user->fetch_assoc();

// Fallback if user deleted
if (!$current_user_data) {
    session_destroy();
    header("Location: ../login.php");
    exit;
}

$current_username = $current_user_data['username']; // "admin"

// ====================================================
//  HANDLE PROFILE UPDATE
// ====================================================
$profile_message = '';
$profile_message_type = '';

if (isset($_POST['update_profile'])) {
    $form_username = trim($_POST['username']);
    $current_password = $_POST['current_password'];
    $new_password = $_POST['new_password'];
    $confirm_password = $_POST['confirm_password'];

    // 1. Fetch Password to Verify
    $stmt = $conn->prepare("SELECT password FROM users WHERE id = ?");
    $stmt->bind_param("i", $current_user_id);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();

    if ($user && password_verify($current_password, $user['password'])) {
        $allow_update = true;

        // 2. Check duplicate username (if changed)
        if ($form_username !== $current_username) {
            $check = $conn->prepare("SELECT id FROM users WHERE username = ? AND id != ?");
            $check->bind_param("si", $form_username, $current_user_id);
            $check->execute();
            if ($check->get_result()->num_rows > 0) {
                $profile_message = "Username already taken.";
                $profile_message_type = "danger";
                $allow_update = false;
            }
        }

        // 3. Update Database
        if ($allow_update) {
            if (!empty($new_password)) {
                if ($new_password === $confirm_password) {
                    $hashed = password_hash($new_password, PASSWORD_BCRYPT);
                    $up = $conn->prepare("UPDATE users SET username = ?, password = ? WHERE id = ?");
                    $up->bind_param("ssi", $form_username, $hashed, $current_user_id);
                } else {
                    $profile_message = "New passwords do not match.";
                    $profile_message_type = "danger";
                    $allow_update = false;
                }
            } else {
                // Only update username
                $up = $conn->prepare("UPDATE users SET username = ? WHERE id = ?");
                $up->bind_param("si", $form_username, $current_user_id);
            }

            if ($allow_update && $up->execute()) {
                $_SESSION['flash_msg'] = "Profile updated successfully!";
                // Refresh to show new username
                header("Location: dashboard.php"); 
                exit;
            }
        }
    } else {
        $profile_message = "Incorrect current password.";
        $profile_message_type = "danger";
    }
}

// Check for flash success message
if (isset($_SESSION['flash_msg'])) {
    $profile_message = $_SESSION['flash_msg'];
    $profile_message_type = "success";
    unset($_SESSION['flash_msg']);
}

// ====================================================
//  ARCHIVE / SCHOOL YEAR LOGIC (FIXED)
// ====================================================

// 1. Fetch the "Real" Active Year from the Database
$settings_query = $conn->query("SELECT current_school_year FROM system_settings WHERE id = 1");
$settings = $settings_query->fetch_assoc();
$active_school_year = $settings['current_school_year'] ?? '2025-2026';

// 2. Handle Year Switching
if (isset($_GET['school_year'])) {
    // If user selects a specific year via dropdown, use that
    $_SESSION['school_year'] = $_GET['school_year'];
} else {
    // FIX: If no specific year is requested in the URL, FORCE the dashboard 
    // to match the Database's Active Year. This fixes the "Stuck Session" issue.
    $_SESSION['school_year'] = $active_school_year;
}

$current_school_year = $_SESSION['school_year'];

// 3. Determine Archive View
$is_archived_view = ($current_school_year != $active_school_year);


$current_school_year = $_SESSION['school_year'];

// 4. Determine Archive View
// We compare the User's Selected Year vs The Database's Active Year
$is_archived_view = ($current_school_year != $active_school_year);

// ====================================================
//  DASHBOARD STATS (FILTERED BY YEAR)
// ====================================================

// 1. Student Count
if (!$is_archived_view) {
    // Active Year: Count from students table
    $student_count = mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(id) AS count FROM students"))['count'] ?? 0;
} else {
    // Archived Year: Count unique students in grades history
    $stmt_hist = $conn->prepare("SELECT COUNT(DISTINCT student_id) AS count FROM grades WHERE school_year = ?");
    $stmt_hist->bind_param("s", $current_school_year);
    $stmt_hist->execute();
    $student_count = $stmt_hist->get_result()->fetch_assoc()['count'] ?? 0;
}

// 2. General Counts
$teacher_count = mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(id) AS count FROM teachers"))['count'] ?? 0;
$subject_count = mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(id) AS count FROM subjects"))['count'] ?? 0;
$section_count = mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(id) AS count FROM sections"))['count'] ?? 0;

// 3. Pending Grades (Count AND List)
$pending_total = 0;
$pending_items_q = false; 

if (!$is_archived_view) {
    // Get Total Count
    $pending_total = mysqli_fetch_assoc(mysqli_query($conn, "
        SELECT COUNT(DISTINCT CONCAT(section_name, '-', subject_name)) AS count
        FROM grades WHERE posted = 0 AND status IN ('pending','pending approval') AND school_year = '$current_school_year'
    "))['count'] ?? 0;

    // Get The List (UPDATED QUERY: Joins 'sections' to get IDs for the link)
    $pending_items_q = mysqli_query($conn, "
        SELECT 
            g.section_name, 
            g.subject_name, 
            g.teacher_name, 
            g.quarter, 
            COUNT(*) AS students_pending,
            s.id AS section_id,        /* We need this for the link */
            s.grade_level_id           /* We need this for the link */
        FROM grades g
        LEFT JOIN sections s ON g.section_name = s.name 
        WHERE g.posted = 0 
          AND g.status IN ('pending','pending approval') 
          AND g.school_year = '$current_school_year'
        GROUP BY g.section_name, g.subject_name, g.teacher_name, g.quarter, s.id, s.grade_level_id
        ORDER BY students_pending DESC LIMIT 10
    ");
}

// 4. Recent Activity (This was also missing!)
// This query runs regardless of archive status so admins can see logs
$recent_activity_q = mysqli_query($conn, "
    SELECT id, admin_username, description, date_time FROM admin_logs ORDER BY date_time DESC LIMIT 20
");

// 5. Pass/Fail Stats
$pass_fail_stats = ["q1_pass"=>0,"q1_fail"=>0,"q2_pass"=>0,"q2_fail"=>0,"q3_pass"=>0,"q3_fail"=>0,"q4_pass"=>0,"q4_fail"=>0];

// Use Prepared Statement for safety
$pf_query = "SELECT quarter, CASE WHEN AVG(grade) >= 75 THEN 1 ELSE 0 END AS passed 
             FROM grades 
             WHERE status = 'approved' AND school_year = ? 
             GROUP BY quarter, student_id";

$stmt_pf = $conn->prepare($pf_query);
$stmt_pf->bind_param("s", $current_school_year);
$stmt_pf->execute();
$res_pf = $stmt_pf->get_result();

while ($row = $res_pf->fetch_assoc()) {
    $qnum = match($row['quarter']) { '1st'=>1, '2nd'=>2, '3rd'=>3, '4th'=>4, default=>0 };
    if($qnum>0) { $row['passed']==1 ? $pass_fail_stats["q{$qnum}_pass"]++ : $pass_fail_stats["q{$qnum}_fail"]++; }
}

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
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0"/>
  <title>Admin Dashboard</title>
  <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
  <style>
    /* Base */
    * { margin: 0; padding: 0; box-sizing: border-box; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif; }
    body { background-color: #f0f2f5; color: #1a1a1a; }
    .header { background: linear-gradient(135deg, #16a085 0%, #0e8c73 100%); padding: 0 20px; display: flex; align-items: center; justify-content: space-between; height: 65px; box-shadow: 0 2px 8px rgba(0,0,0,0.1); position: fixed; top: 0; left: 0; right: 0; z-index: 1000; }
    .header-left { display: flex; align-items: center; gap: 15px; }
    .school-logo { width: 45px; height: 45px; background: white; border-radius: 50%; display: flex; align-items: center; justify-content: center; }
    .logo-image { width: 100%; height: 100%; object-fit: contain; }
    .school-name { color: white; font-size: 16px; font-weight: 600; letter-spacing: 0.5px; }
    .header-right { display: flex; align-items: center; gap: 15px; position: relative; }
    .user-info { text-align: right; }
    .user-name { color: white; font-size: 14px; font-weight: 600; }
    .user-role { color: rgba(255,255,255,0.8); font-size: 12px; }
    
    /* === PROFILE DROPDOWN === */
    .user-avatar { 
        width: 40px; height: 40px; 
        background: #3bc9b0; border-radius: 50%; 
        display: flex; align-items: center; justify-content: center; 
        color: white; font-weight: 600; font-size: 16px; 
        cursor: pointer; 
        transition: transform 0.2s;
        user-select: none;
    }
    .user-avatar:hover { transform: scale(1.05); }

    .profile-dropdown {
        position: absolute; top: 60px; right: 20px;
        background: white; width: 200px;
        border-radius: 8px; box-shadow: 0 4px 12px rgba(0,0,0,0.15);
        display: none; z-index: 1001; overflow: hidden;
        border: 1px solid #e5e7eb;
    }
    .profile-dropdown.show { display: block; }
    .dropdown-item {
        display: flex; align-items: center; gap: 10px; padding: 12px 20px;
        color: #2c3e50; text-decoration: none; font-size: 14px;
        border-bottom: 1px solid #f8f9fa; transition: background 0.2s; cursor: pointer;
    }
    .dropdown-item:last-child { border-bottom: none; }
    .dropdown-item:hover { background: #f0f2f5; color: #16a085; }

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

    /* Main layout */
    .main-content { margin-left: 250px; margin-top: 65px; padding: 24px; transition: margin-left 0.3s ease; min-height: calc(100vh - 65px); }
    .sidebar.collapsed ~ .main-content { margin-left: 65px; }
    .content-header { background: white; padding: 20px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.05); margin-bottom: 18px; }
    .content-header h2 { font-size: 22px; color: #2c3e50; margin-bottom: 6px; }
    .content-header p { color: #7f8c8d; font-size: 13px; }

    /* Dashboard Grid */
    .dashboard-grid { display: grid; grid-template-columns: 1fr 320px; gap: 20px; align-items: start; }
    .stat-row { display: grid; grid-template-columns: repeat(4, 1fr); gap: 16px; margin-bottom: 18px; }
    .stat-card { background: white; padding: 20px; border-radius: 10px; box-shadow: 0 2px 6px rgba(0,0,0,0.05); display: flex; flex-direction: column; gap: 8px; text-decoration: none; color: inherit; }
    .stat-card h3 { font-size: 13px; color: #7f8c8d; margin: 0; font-weight: 600; }
    .stat-card .count { font-size: 32px; font-weight: 700; color: #16a085; }
    .card { background: white; padding: 16px; border-radius: 10px; box-shadow: 0 2px 6px rgba(0,0,0,0.05); }
    .card h4 { margin-bottom: 10px; color: #2c3e50; font-size: 15px; }

    /* Right panel */
    .right-panel { display: flex; flex-direction: column; gap: 14px; }
    .task-item { display:flex; align-items:center; justify-content:space-between; gap:10px; padding:10px; border-radius:8px; background:#fafafa; border:1px solid #eef3f2; margin-bottom: 8px; }
    .task-left { display:flex; gap:10px; align-items:center; }
    .task-badge { background:#16a085; color:white; border-radius:6px; padding:6px 8px; font-weight:600; font-size:12px; }
    .muted-small { font-size:12px; color:#7f8c8d; }

    .mini-calendar { width: 100%; padding: 13px; }
    .calendar-header { display: flex; justify-content: space-between; align-items: center; font-weight: 700; margin-bottom: 10px; }
    .calendar-header button { padding: 5px 10px; background: #eee; border: none; border-radius: 6px; cursor: pointer; transition: 0.2s; }
    .calendar-header button:hover { background: #ddd; }
    .calendar-grid { display: grid; grid-template-columns: repeat(7, 1fr); gap: 5px; text-align: center; font-size: 14px; }
    .calendar-grid div { padding: 8px 0; }
    .day-name { font-weight: 600; color: #666; }
    .day { background: #f7f7f7; padding: 8px; border-radius: 50%; cursor: pointer; }
    .day:hover { background: #16a085; color: white; }
    .today { background: #16a085 !important; color: white !important; font-weight: 700; }

    /* Pending Tasks */
    .pending-card h4 { font-size: 15px; color: #2c3e50; margin-bottom: 8px; }
    .pending-count { font-size: 20px; font-weight: 700; color: #16a085; margin-bottom: 4px; }
    .pending-subtext { font-size: 12px; color: #7f8c8d; margin-bottom: 10px; }
    .pending-item { display: flex; align-items: center; justify-content: space-between; gap: 8px; padding: 8px; border-radius: 6px; background: #fafafa; border: 1px solid #eef3f2; margin-bottom: 6px; font-size: 13px; }
    .pending-left { display: flex; gap: 8px; align-items: center; }
    .pending-badge { background: #16a085; color: white; border-radius: 6px; padding: 4px 6px; font-weight: 600; font-size: 12px; }
    .pending-meta { line-height: 1.2; font-size: 12px; color: #2c3e50; }
    .pending-item-link { text-decoration: none; color: inherit; display: block; }
    .pending-item-link:hover .pending-item { background: #f0f2f5; border-color: #dbe4e2; }

    .activity-scroll-container { max-height: 280px; overflow-y: auto; padding-right: 5px; }
    .activity-scroll-container::-webkit-scrollbar { width: 6px; }
    .activity-scroll-container::-webkit-scrollbar-track { background: #f1f1f1; border-radius: 3px; }
    .activity-scroll-container::-webkit-scrollbar-thumb { background: #ccc; border-radius: 3px; }
    .activity-scroll-container::-webkit-scrollbar-thumb:hover { background: #bbb; }

    /* === MODAL STYLES === */
    .modal-overlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); z-index: 2000; align-items: center; justify-content: center; }
    .modal { background: white; padding: 25px; border-radius: 10px; width: 90%; max-width: 400px; box-shadow: 0 5px 15px rgba(0,0,0,0.2); }
    .modal h3 { margin-top: 0; color: #2c3e50; border-bottom: 1px solid #eee; padding-bottom: 10px; margin-bottom: 15px; }
    .form-group-modal { margin-bottom: 15px; }
    .form-group-modal label { display: block; margin-bottom: 5px; font-weight: 600; font-size: 13px; color: #555; }
    .form-group-modal input { width: 100%; padding: 8px 10px; border: 1px solid #ddd; border-radius: 5px; font-size: 14px; }
    .modal-footer { display: flex; justify-content: flex-end; gap: 10px; margin-top: 20px; }
    .btn-modal { padding: 8px 16px; border-radius: 5px; border: none; cursor: pointer; font-size: 14px; }
    .btn-cancel { background: #e0e0e0; color: #333; }
    .btn-save { background: #16a085; color: white; }
    .flash-alert { padding: 10px; margin-bottom: 15px; border-radius: 5px; text-align: center; font-size: 14px; }
    .flash-success { background: #d4edda; color: #155724; border: 1px solid #c3e6cb; }
    .flash-danger { background: #f8d7da; color: #721c24; border: 1px solid #f5c6cb; }

    @media (max-width: 1000px) { .dashboard-grid { grid-template-columns: 1fr; } .stat-row { grid-template-columns: repeat(2,1fr); } }
  </style>
</head>
<body>
<div class="flex h-screen">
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

  <div class="flex-1 flex flex-col">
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
        
        <div class="user-avatar" onclick="toggleDropdown()">
            <?= strtoupper(substr($current_username,0,2)) ?>
        </div>

        <div id="userDropdown" class="profile-dropdown">
            <div class="dropdown-item" onclick="openProfileModal()">
                <span class="dropdown-icon"></span> Account Settings
            </div>
        </div>

      </div>
    </div>

<main class="main-content">
  <div class="content-header" style="display: flex; justify-content: space-between; align-items: center;">
    <div>
      <h2>Admin Dashboard</h2>
      <p>
          <?php if($is_archived_view): ?>
              <span style="color: #e67e22; font-weight: bold;">⚠️ You are viewing Archived Data (<?= $current_school_year ?>)</span>
          <?php else: ?>
              Welcome, <?= htmlspecialchars($current_username) ?> — Data for Active Year: <strong><?= $active_school_year ?></strong>
          <?php endif; ?>
      </p>
    </div>

    <div style="text-align: right;">
        <form method="GET" action="dashboard.php">
            <label style="font-size: 12px; font-weight: 600; color: #7f8c8d; display: block; margin-bottom: 4px;">ACADEMIC SESSION</label>
            
            <select name="school_year" onchange="this.form.submit()" style="padding: 8px 12px; border-radius: 6px; border: 1px solid #ddd; font-weight: 600; color: #2c3e50; cursor: pointer;">
                
                <option value="<?= $active_school_year ?>" <?= $current_school_year == $active_school_year ? 'selected' : '' ?>>
                    <?= $active_school_year ?> (Active)
                </option>
                
                <?php
                // Option 2: Historical Years
                // Fetch distinct years that are NOT the active year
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

      <?php if ($profile_message): ?>
        <div class="flash-alert flash-<?= $profile_message_type ?>">
            <?= htmlspecialchars($profile_message) ?>
        </div>
      <?php endif; ?>

      <div class="stat-row">
        <a href="students.php" class="stat-card card"><h3>Total Students</h3><div class="count"><?= $student_count ?></div></a>
        <a href="teachers.php" class="stat-card card"><h3>Total Teachers</h3><div class="count"><?= $teacher_count ?></div></a>
        <a href="subjects.php" class="stat-card card"><h3>Total Subjects</h3><div class="count"><?= $subject_count ?></div></a>
        <a href="sections.php" class="stat-card card"><h3>Total Sections</h3><div class="count"><?= $section_count ?></div></a>
      </div>

      <div class="dashboard-grid">
        <div>
        <div class="card" style="margin-bottom:14px;">
            <h4>Statistics</h4>
            <canvas id="passFailChart" style="width:100%; height:280px;"></canvas>
        </div>

        <div class="card" style="margin-bottom:14px;">
            <h4>Recent Admin Activity</h4>
            <div class="muted-small" style="margin-bottom:10px;">Latest actions performed by administrators</div>
            
           <div class="activity-scroll-container">
           <?php if(mysqli_num_rows($recent_activity_q) > 0): ?>
              <?php while($a = mysqli_fetch_assoc($recent_activity_q)): ?>
                  <?php
                      $desc = $a['description'];

                      // 1. Find and Replace Section ID with Name
                      if (preg_match('/Sec ID (\d+)/', $desc, $matches)) {
                          $sec_id = intval($matches[1]);
                          $sec_res = mysqli_query($conn, "SELECT name FROM sections WHERE id = $sec_id");
                          if ($sec_row = mysqli_fetch_assoc($sec_res)) {
                              $desc = str_replace("Sec ID $sec_id", "Section " . $sec_row['name'], $desc);
                          }
                      }

                      // 2. Find and Replace Subject ID with Name
                      if (preg_match('/Subj ID (\d+)/', $desc, $matches)) {
                          $subj_id = intval($matches[1]);
                          $subj_res = mysqli_query($conn, "SELECT name FROM subjects WHERE id = $subj_id");
                          if ($subj_row = mysqli_fetch_assoc($subj_res)) {
                              $desc = str_replace("Subj ID $subj_id", $subj_row['name'], $desc);
                          }
                      }
                  ?>
                  <div class="task-item">
                      <div class="task-left">
                          <div class="task-badge"><?= strtoupper(substr($a['admin_username'],0,2)) ?></div>
                          <div>
                              <div style="font-weight:700; font-size: 13px;"><?= htmlspecialchars($desc) ?></div>
                              <div class="muted-small">
                                  <?= htmlspecialchars($a['admin_username']) ?> ·
                                  <?= date('M d, Y h:i A', strtotime($a['date_time'])) ?>
                              </div>
                          </div>
                      </div>
                  </div>
              <?php endwhile; ?>
          <?php else: ?>
              <div style="padding:10px;" class="muted-small">No recent admin activity.</div>
          <?php endif; ?>
          </div> </div>
        </div>

        <aside class="right-panel">

    <div class="card" style="text-align:center;">
        <h4>Calendar</h4>
        <div class="mini-calendar">
            <div class="calendar-header">
                <button id="prevMonth">◀</button>
                <span id="calendarMonth"></span>
                <button id="nextMonth">▶</button>
            </div>
            <div class="calendar-grid" id="calendarGrid"></div>
        </div>
    </div>

    <div class="card pending-card">
        <h4>Pending Tasks</h4>

        <?php if($is_archived_view): ?>
            <div style="padding: 30px 0; text-align: center; color: #95a5a6;">
                <div style="font-size: 24px; margin-bottom: 10px;">🔒</div>
                <i>Tasks are disabled<br>in Archive View.</i>
            </div>

        <?php else: ?>
            <div class="pending-count"><?= $pending_total ?></div>
            <div class="pending-subtext">pending items</div>

            <?php if($pending_items_q && mysqli_num_rows($pending_items_q) > 0): ?>
                
                <?php while($p = mysqli_fetch_assoc($pending_items_q)): ?>
                    <a href="grades.php?quarter=<?= urlencode($p['quarter']) ?>&grade_id=<?= $p['grade_level_id'] ?>&section_id=<?= $p['section_id'] ?>" style="text-decoration:none; color:inherit;">
                        <div class="pending-item">
                            <div class="pending-left">
                                <div class="pending-badge"><?= htmlspecialchars($p['section_name'][0] ?? 'S') ?></div>
                                <div class="pending-meta">
                                    <strong><?= htmlspecialchars($p['section_name']) ?> — <?= htmlspecialchars($p['subject_name']) ?></strong><br>
                                    <span style="font-size:11px; color:#16a085; font-weight:600;"><?= htmlspecialchars($p['quarter']) ?> Quarter</span> 
                                    <span style="color:#ccc">|</span> 
                                    Teacher: <?= htmlspecialchars($p['teacher_name']) ?>
                                </div>
                            </div>
                            <div style="color:#bdc3c7;">›</div>
                        </div>
                    </a>
                <?php endwhile; ?>

            <?php else: ?>
                <div style="margin-top: 15px; padding: 10px; background: #f8f9fa; border-radius: 6px; font-size: 13px; color: #16a085;">
                    No pending tasks.
                </div>
            <?php endif; ?>

        <?php endif; ?>
    </div>

</aside>
      </div>
    </main>
  </div>
</div>

<div class="modal-overlay" id="profileModal">
    <div class="modal">
        <h3>Account Settings</h3>
        <form method="POST">
            <div class="form-group-modal">
                <label>Username</label>
                <input type="text" name="username" value="<?= htmlspecialchars($current_username) ?>" required>
            </div>
            <div class="form-group-modal">
                <label>Current Password <span style="color:red">*</span></label>
                <input type="password" name="current_password" placeholder="Required to save changes" required>
            </div>
            <div class="form-group-modal">
                <label>New Password (Optional)</label>
                <input type="password" name="new_password" placeholder="Leave blank to keep current">
            </div>
            <div class="form-group-modal">
                <label>Confirm New Password</label>
                <input type="password" name="confirm_password" placeholder="Confirm new password">
            </div>
            
            <div class="modal-footer">
                <button type="button" class="btn-modal btn-cancel" onclick="closeProfileModal()">Cancel</button>
                <button type="submit" name="update_profile" class="btn-modal btn-save">Save Changes</button>
            </div>
        </form>
    </div>
</div>

<script>
// Sidebar toggle
const sidebar = document.getElementById('sidebar');
function toggleSidebar(){ sidebar.classList.toggle('collapsed'); localStorage.setItem('sidebarCollapsed', sidebar.classList.contains('collapsed')); }
if(localStorage.getItem('sidebarCollapsed')==='true'){ sidebar.classList.add('collapsed'); }

// --- DROPDOWN & MODAL LOGIC ---
const dropdown = document.getElementById('userDropdown');
const profileModal = document.getElementById('profileModal');

function toggleDropdown() {
    dropdown.classList.toggle('show');
}

// Close dropdown if clicking outside
window.onclick = function(event) {
    if (!event.target.matches('.user-avatar') && !event.target.matches('.user-avatar *')) {
        if (dropdown.classList.contains('show')) {
            dropdown.classList.remove('show');
        }
    }
    if (event.target === profileModal) {
        closeProfileModal();
    }
}

function openProfileModal() {
    profileModal.style.display = 'flex';
    dropdown.classList.remove('show'); // hide dropdown
}

function closeProfileModal() {
    profileModal.style.display = 'none';
}

//Calendar
      function generateCalendar(month, year) {
          const grid = document.getElementById("calendarGrid");
          const header = document.getElementById("calendarMonth");
          grid.innerHTML = "";
          const date = new Date(year, month, 1);
          const today = new Date();
          const monthName = date.toLocaleString("default", { month: "long" });
          header.textContent = `${monthName} ${year}`;
          const days = ["Sun","Mon","Tue","Wed","Thu","Fri","Sat"];
          days.forEach(d => {
              const div = document.createElement("div");
              div.classList.add("day-name");
              div.textContent = d;
              grid.appendChild(div);
          });
          let firstDay = date.getDay();
          for (let i = 0; i < firstDay; i++) {
              grid.appendChild(document.createElement("div"));
          }
          const lastDate = new Date(year, month + 1, 0).getDate();
          for (let d = 1; d <= lastDate; d++) {
              const dayDiv = document.createElement("div");
              dayDiv.classList.add("day");
              dayDiv.textContent = d;
              if (
                  d === today.getDate() &&
                  month === today.getMonth() &&
                  year === today.getFullYear()
              ) {
                  dayDiv.classList.add("today");
              }
              grid.appendChild(dayDiv);
          }
      }

      let currentMonth = new Date().getMonth();
      let currentYear = new Date().getFullYear();

      document.getElementById("prevMonth").onclick = () => {
          currentMonth--;
          if (currentMonth < 0) { currentMonth = 11; currentYear--; }
          generateCalendar(currentMonth, currentYear);
      };

      document.getElementById("nextMonth").onclick = () => {
          currentMonth++;
          if (currentMonth > 11) { currentMonth = 0; currentYear++; }
          generateCalendar(currentMonth, currentYear);
      };
      generateCalendar(currentMonth, currentYear);

// Statistics
const passData = [
    <?= $pass_fail_stats["q1_pass"] ?>,
    <?= $pass_fail_stats["q2_pass"] ?>,
    <?= $pass_fail_stats["q3_pass"] ?>,
    <?= $pass_fail_stats["q4_pass"] ?>
];

const failData = [
    <?= $pass_fail_stats["q1_fail"] ?>,
    <?= $pass_fail_stats["q2_fail"] ?>,
    <?= $pass_fail_stats["q3_fail"] ?>,
    <?= $pass_fail_stats["q4_fail"] ?>
];

const ctx = document.getElementById('passFailChart');

new Chart(ctx, {
    type: 'bar',
    data: {
        labels: ['1st Quarter', '2nd Quarter', '3rd Quarter', '4th Quarter'],
        datasets: [
            {
                label: 'Passed',
                data: passData,
                backgroundColor: '#16a085',
                borderRadius: 8
            },
            {
                label: 'Failed',
                data: failData,
                backgroundColor: '#e74c3c',
                borderRadius: 8
            }
        ]
    },
    options: {
        responsive: true,
        scales: {
            y: { beginAtZero: true }
        },
        plugins: {
            legend: { position: 'bottom' }
        }
    }
});
</script>
</body>
</html>