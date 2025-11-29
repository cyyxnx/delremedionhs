<?php
session_start();
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'student') {
    header("Location: ../login.php");
    exit;
}

include("../config/db.php");

$alert_message = '';
$alert_type = '';

// Fetch logged-in student info
$user_id = $_SESSION['user_id'];
$query = "
    SELECT s.*, 
           g.name AS grade_level_name, 
           sec.name AS section_name 
    FROM students s
    LEFT JOIN grade_levels g ON s.grade_level_id = g.id
    LEFT JOIN sections sec ON s.section_id = sec.id
    WHERE s.user_id = ?
";
$stmt = $conn->prepare($query);
$stmt->bind_param("i", $user_id);
$stmt->execute();
$result = $stmt->get_result();
$student = $result->fetch_assoc();
$fullName = htmlspecialchars($student['first_name'] . ' ' . $student['last_name']);

if (!$student) {
    die("Student record not found.");
}

// Handle profile update
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $first_name = $_POST['first_name'];
    $last_name = $_POST['last_name'];
    $middle_initial = $_POST['middle_initial'];
    $email = $_POST['email'];
    $address = $_POST['address'];
    $birthday = $_POST['birthday'];
    $contact_number = $_POST['contact_number'];
    
    // Password Inputs
    $new_password = $_POST['new_password'];
    $confirm_password = $_POST['confirm_password'];

    $conn->begin_transaction(); // Start transaction to ensure both updates happen or neither

    try {
        // 1. Update Personal Info
        $update = $conn->prepare("
            UPDATE students 
            SET first_name=?, last_name=?, middle_initial=?, email=?, address=?, birthday=?, contact_number=? 
            WHERE user_id=?
        ");
        $update->bind_param("sssssssi", $first_name, $last_name, $middle_initial, $email, $address, $birthday, $contact_number, $user_id);
        
        if (!$update->execute()) {
            throw new Exception("Error updating profile information.");
        }

        // 2. Handle Password Update (Only if fields are filled)
        if (!empty($new_password)) {
            if ($new_password !== $confirm_password) {
                throw new Exception("New password and confirmation do not match.");
            }
            
            // Hash the new password
            $hashed_password = password_hash($new_password, PASSWORD_DEFAULT);
            
            // Update Password Query
            // NOTE: If your password is in a 'users' table, change 'students' to 'users' below
            $stmt_pw = $conn->prepare("UPDATE students SET password = ? WHERE user_id = ?");
            $stmt_pw->bind_param("si", $hashed_password, $user_id);
            
            if (!$stmt_pw->execute()) {
                throw new Exception("Error updating password.");
            }
        }

        // Commit changes
        $conn->commit();

        // Update session username if email changed
        if ($email !== $_SESSION['username']) {
            $_SESSION['username'] = $email;
        }

        $alert_message = 'Profile details updated successfully!';
        if (!empty($new_password)) {
            $alert_message = 'Profile and Password updated successfully!';
        }
        $alert_type = 'success';

        // Re-fetch student data
        $stmt->execute();
        $result = $stmt->get_result();
        $student = $result->fetch_assoc();

    } catch (Exception $e) {
        $conn->rollback();
        $alert_message = $e->getMessage();
        $alert_type = 'danger';
    }
}

// Check for GET message
if (isset($_GET['updated'])) {
    $alert_message = 'Profile updated successfully!';
    $alert_type = 'success';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>My Profile - Student</title>
<style>
    /* ... (KEEP YOUR EXISTING CSS HERE) ... */
    /* I am hiding the CSS block for brevity, keep your existing styles exactly as they were */
    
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
    .user-avatar { width: 40px; height: 40px; background: #3bc9b0; border-radius: 50%; display: flex; align-items: center; justify-content: center; color: white; font-weight: 600; font-size: 16px; cursor: pointer; transition: transform 0.2s; }
    .user-avatar:hover { transform: scale(1.05); }
    .main-content { margin-top: 65px; padding: 40px 20px; min-height: calc(100vh - 65px); }
    .profile-container { max-width: 900px; margin: 0 auto; }
    .content-header { background: white; padding: 30px; border-radius: 10px; box-shadow: 0 2px 8px rgba(0,0,0,0.08); margin-bottom: 25px; border-left: 4px solid #16a085; }
    .content-header h2 { font-size: 28px; color: #2c3e50; margin-bottom: 10px; }
    .breadcrumb { font-size: 14px; color: #7f8c8d; }
    .breadcrumb a { color: #16a085; text-decoration: none; font-weight: 500; transition: color 0.2s; }
    .breadcrumb a:hover { color: #138f75; text-decoration: underline; }
    .alert { padding: 16px 20px; margin-bottom: 25px; border-radius: 8px; border: 1px solid transparent; display: flex; align-items: center; gap: 12px; animation: slideIn 0.3s ease-out; }
    @keyframes slideIn { from { opacity: 0; transform: translateY(-10px); } to { opacity: 1; transform: translateY(0); } }
    .alert-success { color: #155724; background-color: #d4edda; border-color: #c3e6cb; }
    .alert-success::before { content: "✓"; display: flex; align-items: center; justify-content: center; width: 24px; height: 24px; background: #28a745; color: white; border-radius: 50%; font-weight: bold; }
    .alert-danger { color: #721c24; background-color: #f8d7da; border-color: #f5c6cb; }
    .alert-danger::before { content: "✕"; display: flex; align-items: center; justify-content: center; width: 24px; height: 24px; background: #dc3545; color: white; border-radius: 50%; font-weight: bold; }
    .content-body { background: white; padding: 35px; border-radius: 10px; box-shadow: 0 2px 8px rgba(0,0,0,0.08); margin-bottom: 25px; }
    .section-title { font-size: 18px; font-weight: 600; color: #2c3e50; margin-bottom: 20px; padding-bottom: 12px; border-bottom: 2px solid #e9ecef; display: flex; align-items: center; gap: 8px; }
    .section-title::before { content: ""; width: 4px; height: 20px; background: #16a085; border-radius: 2px; }
    .form-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 25px; margin-bottom: 25px; }
    .form-group { display: flex; flex-direction: column; }
    .form-group.full-width { grid-column: 1 / -1; }
    .form-group label { display: block; margin-bottom: 8px; font-weight: 500; color: #495057; font-size: 14px; }
    .form-group input { width: 100%; padding: 12px 15px; border: 1.5px solid #ced4da; border-radius: 6px; font-size: 14px; transition: all 0.3s; }
    .form-group input:focus { outline: none; border-color: #16a085; box-shadow: 0 0 0 3px rgba(22, 160, 133, 0.1); }
    .form-group span { width: 100%; padding: 12px 15px; border: 1.5px solid #e9ecef; border-radius: 6px; font-size: 14px; background-color: #f8f9fa; display: block; color: #6c757d; font-weight: 500; }
    .readonly-section { background: #f8f9fa; padding: 25px; border-radius: 8px; margin-bottom: 30px; border: 1px solid #e9ecef; }
    .form-actions { margin-top: 30px; padding-top: 25px; border-top: 2px solid #e9ecef; display: flex; gap: 15px; flex-wrap: wrap; }
    .btn { padding: 12px 28px; border: none; border-radius: 6px; font-weight: 500; cursor: pointer; text-decoration: none; display: inline-flex; align-items: center; gap: 8px; text-align: center; font-size: 14px; transition: all 0.3s; }
    .btn-primary { background: #16a085; color: white; box-shadow: 0 2px 4px rgba(22, 160, 133, 0.3); }
    .btn-primary:hover { background: #138f75; transform: translateY(-2px); box-shadow: 0 4px 8px rgba(22, 160, 133, 0.4); }
    .btn-secondary { background: #6c757d; color: white; box-shadow: 0 2px 4px rgba(108, 117, 125, 0.3); }
    .btn-secondary:hover { background: #5a6268; transform: translateY(-2px); box-shadow: 0 4px 8px rgba(108, 117, 125, 0.4); }
    @media (max-width: 768px) { .main-content { padding: 20px 15px; } .content-header { padding: 20px; } .content-header h2 { font-size: 24px; } .content-body { padding: 25px 20px; } .form-grid { grid-template-columns: 1fr; } .form-actions { flex-direction: column; } .btn { width: 100%; justify-content: center; } }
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

<main class="main-content">
    <div class="profile-container">
        <div class="content-header">
            <h2>My Profile</h2>
            <div class="breadcrumb">
                <a href="dashboard.php">Dashboard</a> / My Profile
            </div>
        </div>

        <?php if ($alert_message): ?>
            <div class="alert alert-<?= $alert_type ?>"><?= htmlspecialchars($alert_message) ?></div>
        <?php endif; ?>

        <div class="content-body">
            <form method="post">
                <div class="section-title">Student Information</div>
                <div class="readonly-section">
                    <div class="form-grid">
                        <div class="form-group">
                            <label>Student ID</label>
                            <span><?= htmlspecialchars($student['student_id']) ?></span>
                        </div>
                        <div class="form-group">
                            <label>Grade Level</label>
                            <span><?= htmlspecialchars($student['grade_level_name']) ?></span>
                        </div>
                        <div class="form-group">
                            <label>Section</label>
                            <span><?= htmlspecialchars($student['section_name']) ?></span>
                        </div>
                    </div>
                </div>

                <div class="section-title">Personal Details</div>
                <div class="form-grid">
                    <div class="form-group">
                        <label>First Name *</label>
                        <input type="text" name="first_name" value="<?= htmlspecialchars($student['first_name']) ?>" required>
                    </div>
                    <div class="form-group">
                        <label>Last Name *</label>
                        <input type="text" name="last_name" value="<?= htmlspecialchars($student['last_name']) ?>" required>
                    </div>
                    <div class="form-group">
                        <label>Middle Initial</label>
                        <input type="text" name="middle_initial" value="<?= htmlspecialchars($student['middle_initial']) ?>" maxlength="1">
                    </div>
                    <div class="form-group">
                        <label>Birthday *</label>
                        <input type="date" name="birthday" value="<?= htmlspecialchars($student['birthday']) ?>" required>
                    </div>
                </div>

                <div class="section-title">Contact Information</div>
                <div class="form-grid">
                    <div class="form-group">
                        <label>Email (Username) *</label>
                        <input type="email" name="email" value="<?= htmlspecialchars($student['email']) ?>" required>
                    </div>
                    <div class="form-group">
                        <label>Contact Number *</label>
                        <input type="text" name="contact_number" value="<?= htmlspecialchars($student['contact_number']) ?>" required>
                    </div>
                    <div class="form-group full-width">
                        <label>Address *</label>
                        <input type="text" name="address" value="<?= htmlspecialchars($student['address']) ?>" required>
                    </div>
                </div>

                <div class="section-title">Security</div>
                <div class="form-grid">
                    <div class="form-group">
                        <label>New Password <small style="color:#7f8c8d; font-weight:normal;">(Leave blank to keep current)</small></label>
                        <input type="password" name="new_password" placeholder="Enter new password">
                    </div>
                    <div class="form-group">
                        <label>Confirm New Password</label>
                        <input type="password" name="confirm_password" placeholder="Confirm new password">
                    </div>
                </div>
                
                <div class="form-actions">
                    <button type="submit" class="btn btn-primary">
                        <span>Save Changes</span>
                    </button>
                </div>
            </form>
        </div>
    </div>
</main>
</body>
</html>