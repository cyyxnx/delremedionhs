<?php
session_start();
if (!isset($_SESSION['role']) || $_SESSION['role'] != 'admin') {
    header("Location: ../login.php");
    exit;
}
include("../config/db.php");

// Fetch Current Settings
$query = $conn->query("SELECT * FROM system_settings WHERE id = 1");
$settings = $query->fetch_assoc();
$current_db_year = $settings['current_school_year'] ?? '2025-2026';

// Calculate Next Year for display
$parts = explode('-', $current_db_year);
$next_year_display = (intval($parts[0]) + 1) . "-" . (intval($parts[1]) + 1);

$currentPage = basename($_SERVER['PHP_SELF']);
// ... (Include your $menuItems array here just like other pages) ...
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
    <title>System Settings</title>
    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <style>
    /* CORE STYLES */
    * { margin: 0; padding: 0; box-sizing: border-box; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif; }
    body { background-color: #f0f2f5; color: #1a1a1a; }
    
    /* HEADER */
    .header { background: linear-gradient(135deg, #16a085 0%, #0e8c73 100%); padding: 0 20px; display: flex; align-items: center; justify-content: space-between; height: 65px; box-shadow: 0 2px 8px rgba(0,0,0,0.1); position: fixed; top: 0; left: 0; right: 0; z-index: 1000; }
    .header-left { display: flex; align-items: center; gap: 15px; }
    .school-logo { width: 45px; height: 45px; background: white; border-radius: 50%; display: flex; align-items: center; justify-content: center; }
    .logo-image { width: 100%; height: 100%; object-fit: contain; }
    .school-name { color: white; font-size: 16px; font-weight: 600; }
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
    .content-header { background: white; padding: 25px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.05); margin-bottom: 25px; }
    .content-header h2 { font-size: 24px; color: #2c3e50; margin-bottom: 8px; }
    .content-header p { color: #7f8c8d; font-size: 14px; }

    /* SETTINGS CARD */
    .settings-card { background: white; padding: 30px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.05); border: 1px solid #e9ecef; max-width: 600px; }
    .settings-row { display: flex; justify-content: space-between; align-items: center; padding: 20px 0; border-bottom: 1px solid #eee; }
    .settings-row:last-child { border-bottom: none; }
    .setting-info h4 { margin: 0 0 5px 0; color: #2c3e50; }
    .setting-info p { margin: 0; color: #7f8c8d; font-size: 13px; }
    
    .badge-year { background: #16a085; color: white; padding: 5px 12px; border-radius: 20px; font-weight: bold; font-size: 14px; }
    
    .btn-danger { background: #e74c3c; color: white; border: none; padding: 10px 20px; border-radius: 5px; cursor: pointer; font-weight: 500; }
    .btn-danger:hover { background: #c0392b; }

    /* MODAL */
    .modal-overlay { position: fixed; top: 0; left: 0; right: 0; bottom: 0; background: rgba(0,0,0,0.5); z-index: 1050; display: none; align-items: center; justify-content: center; }
    .modal-content { background: white; border-radius: 8px; width: 90%; max-width: 450px; padding: 25px; text-align: center; }
    .modal-title { font-size: 20px; font-weight: bold; margin-bottom: 10px; color: #e74c3c; }
    .warning-text { color: #555; font-size: 14px; line-height: 1.5; margin-bottom: 20px; }
    .input-password { width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 5px; margin-bottom: 20px; }
    .modal-actions { display: flex; justify-content: flex-end; gap: 10px; }
    .btn-cancel { background: #95a5a6; color: white; padding: 10px 20px; border-radius: 5px; border: none; cursor: pointer; }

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

        /* SETTINGS CARD: Stack content vertically */
        .settings-card { padding: 20px; width: 100%; }
        .settings-row {
            flex-direction: column;
            align-items: flex-start; /* Left align text */
            gap: 15px;
        }
        
        /* BUTTONS: Full width for touch targets */
        .btn-danger { width: 100%; }
        .modal-actions { justify-content: center; }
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
                <div class="user-name"><?= htmlspecialchars($_SESSION['username'] ?? 'Admin') ?></div>
                <div class="user-role">Administrator</div>
            </div>
            <div class="user-avatar"><?= strtoupper(substr($_SESSION['username'] ?? 'AD',0,2)) ?></div>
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
            <h2>System Settings</h2>
            <p>Manage school year and global configurations.</p>
        </div>

        <div class="settings-card">
            <div class="settings-row">
                <div class="setting-info">
                    <h4>Current Active School Year</h4>
                    <p>This is the default year for new enrollments and grades.</p>
                </div>
                <div class="badge-year"><?= htmlspecialchars($current_db_year) ?></div>
            </div>

            <div class="settings-row">
                <div class="setting-info">
                    <h4>End School Year</h4>
                    <p>Rollover data to <strong><?= $next_year_display ?></strong>. <br>This will archive current grades and promote students.</p>
                </div>
                <button class="btn-danger" onclick="openRolloverModal()">End School Year</button>
            </div>
        </div>
    </main>

    <div id="rolloverModal" class="modal-overlay">
        <div class="modal-content">
            <div class="modal-title">⚠️ Warning: End School Year</div>
            <div class="warning-text">
                You are about to end <strong><?= $current_db_year ?></strong> and start <strong><?= $next_year_display ?></strong>.<br><br>
                • All current grades will be archived.<br>
                • All teacher assignments will be cleared.<br>
                • Students will move up one grade level.<br>
                • Grade 10 students will be marked as 'Graduated'.<br><br>
                <strong>This action cannot be undone.</strong> Please enter your admin password to confirm.
            </div>
            <input type="password" id="confirmPassword" class="input-password" placeholder="Enter Admin Password">
            <div class="modal-actions">
                <button class="btn-cancel" onclick="closeRolloverModal()">Cancel</button>
                <button class="btn-danger" id="confirmBtn" onclick="confirmRollover()">Confirm & Process</button>
            </div>
        </div>
    </div>

    <script>
        const modal = document.getElementById('rolloverModal');
        
        function openRolloverModal() { modal.style.display = 'flex'; }
        function closeRolloverModal() { modal.style.display = 'none'; document.getElementById('confirmPassword').value = ''; }

        function confirmRollover() {
            const password = document.getElementById('confirmPassword').value;
            const btn = document.getElementById('confirmBtn');
            
            if(!password) { alert("Please enter your password."); return; }

            btn.textContent = "Processing...";
            btn.disabled = true;

            $.ajax({
                url: 'api_rollover.php',
                type: 'POST',
                data: { password: password },
                success: function(response) {
                    if(response.success) {
                        alert(response.message);
                        location.reload();
                    } else {
                        alert("Error: " + response.message);
                        btn.textContent = "Confirm & Process";
                        btn.disabled = false;
                    }
                },
                error: function() {
                    alert("Server error occurred.");
                    btn.textContent = "Confirm & Process";
                    btn.disabled = false;
                }
            });
        }
    </script>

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