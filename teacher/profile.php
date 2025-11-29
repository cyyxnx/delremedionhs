<?php
session_start();
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'teacher') {
    header("Location: ../login.php");
    exit;
}
include("../config/db.php");

$user_id = intval($_SESSION['user_id']);
$alert_message = '';
$alert_type = '';

// Handle Form Submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // --- 1. Update Personal Details ---
    $first_name = mysqli_real_escape_string($conn, $_POST['first_name']);
    $last_name = mysqli_real_escape_string($conn, $_POST['last_name']);
    $gender = mysqli_real_escape_string($conn, $_POST['gender']); // NEW
    $email = mysqli_real_escape_string($conn, $_POST['email']);
    $contact_number = mysqli_real_escape_string($conn, $_POST['contact_number']);
    $address = mysqli_real_escape_string($conn, $_POST['address']); 

    // Update teachers table (Added gender)
    $update_profile = mysqli_query($conn, "
        UPDATE teachers 
        SET first_name='$first_name', last_name='$last_name', gender='$gender', 
            email='$email', phone='$contact_number', address='$address' 
        WHERE user_id=$user_id
    ");

    if ($update_profile) {
        $_SESSION['username'] = $first_name . ' ' . $last_name;
        $_SESSION['first_name'] = $first_name; 
        $_SESSION['last_name'] = $last_name;
        
        $alert_message = "Profile details updated successfully!";
        $alert_type = 'success';
    } else {
        $alert_message = "Failed to update profile details: " . mysqli_error($conn);
        $alert_type = 'danger';
    }

    // --- 2. Update Password (Optional) ---
    $new_password = $_POST['new_password'];
    $confirm_password = $_POST['confirm_password'];

    if (!empty($new_password)) {
        if ($new_password === $confirm_password) {
            $hashed_password = password_hash($new_password, PASSWORD_DEFAULT);
            $update_pass = mysqli_query($conn, "UPDATE users SET password='$hashed_password' WHERE id=$user_id");

            if ($update_pass) {
                if ($alert_type == 'success') {
                    $alert_message .= " Password changed successfully.";
                } else {
                    $alert_message = "Password changed successfully.";
                    $alert_type = 'success';
                }
            } else {
                $alert_message = "Error updating password: " . mysqli_error($conn);
                $alert_type = 'danger';
            }
        } else {
            $alert_message = "New password and Confirm password do not match.";
            $alert_type = 'danger';
        }
    }
}

// Fetch teacher data for display
$result = mysqli_query($conn, "SELECT * FROM teachers WHERE user_id = $user_id");
$teacher = mysqli_fetch_assoc($result);
if (!$teacher) {
    die("Teacher record not found.");
}

$fullName = htmlspecialchars($teacher['first_name'] . ' ' . $teacher['last_name']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>My Profile - Teacher</title>
<style>
    /* CSS Reset and Global Styles */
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
    .user-avatar { width: 40px; height: 40px; background: #3bc9b0; border-radius: 50%; display: flex; align-items: center; justify-content: center; color: white; font-weight: 600; font-size: 16px; cursor: pointer; transition: transform 0.2s; }
    .user-avatar:hover { transform: scale(1.05); }
    
    /* Main Content - Centered */
    .main-content { margin-left: 0; margin-top: 65px; padding: 40px 20px; min-height: calc(100vh - 65px); display: flex; justify-content: center; }
    .profile-container { width: 100%; max-width: 900px; margin: 0 auto; }

    .content-header { background: white; padding: 30px; border-radius: 10px; box-shadow: 0 2px 8px rgba(0,0,0,0.08); margin-bottom: 25px; border-left: 4px solid #16a085; }
    .content-header h2 { font-size: 28px; color: #2c3e50; margin-bottom: 10px; }
    .breadcrumb { font-size: 14px; color: #7f8c8d; }
    .breadcrumb a { color: #16a085; text-decoration: none; font-weight: 500; transition: color 0.2s; }
    .breadcrumb a:hover { color: #138f75; text-decoration: underline; }

    /* Alert Messages */
    .alert { padding: 16px 20px; margin-bottom: 25px; border-radius: 8px; border: 1px solid transparent; display: flex; align-items: center; gap: 12px; animation: slideIn 0.3s ease-out; }
    @keyframes slideIn { from { opacity: 0; transform: translateY(-10px); } to { opacity: 1; transform: translateY(0); } }
    .alert-success { color: #155724; background-color: #d4edda; border-color: #c3e6cb; }
    .alert-danger { color: #721c24; background-color: #f8d7da; border-color: #f5c6cb; }

    /* Content Body */
    .content-body { background: white; padding: 35px; border-radius: 10px; box-shadow: 0 2px 8px rgba(0,0,0,0.08); margin-bottom: 25px; }
    .section-title { font-size: 18px; font-weight: 600; color: #2c3e50; margin-bottom: 20px; padding-bottom: 12px; border-bottom: 2px solid #e9ecef; display: flex; align-items: center; gap: 8px; }
    .section-title::before { content: ""; width: 4px; height: 20px; background: #16a085; border-radius: 2px; }
    
    .form-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 25px; margin-bottom: 25px; }
    .form-group { display: flex; flex-direction: column; }
    .form-group.full-width { grid-column: 1 / -1; }
    .form-group label { display: block; margin-bottom: 8px; font-weight: 500; color: #495057; font-size: 14px; }
    .form-group input, .form-group select { width: 100%; padding: 12px 15px; border: 1.5px solid #ced4da; border-radius: 6px; font-size: 14px; transition: all 0.3s; background: white; }
    .form-group input:focus, .form-group select:focus { outline: none; border-color: #16a085; box-shadow: 0 0 0 3px rgba(22, 160, 133, 0.1); }
    .form-group span { width: 100%; padding: 12px 15px; border: 1.5px solid #e9ecef; border-radius: 6px; font-size: 14px; background-color: #f8f9fa; display: block; color: #6c757d; font-weight: 500; }

    .readonly-section { background: #f8f9fa; padding: 25px; border-radius: 8px; margin-bottom: 30px; border: 1px solid #e9ecef; }

    /* Form Actions */
    .form-actions { margin-top: 30px; padding-top: 25px; border-top: 2px solid #e9ecef; display: flex; gap: 15px; flex-wrap: wrap; }
    .btn { padding: 12px 28px; border: none; border-radius: 6px; font-weight: 500; cursor: pointer; text-decoration: none; display: inline-flex; align-items: center; gap: 8px; text-align: center; font-size: 14px; transition: all 0.3s; }
    .btn-primary { background: #16a085; color: white; box-shadow: 0 2px 4px rgba(22, 160, 133, 0.3); }
    .btn-primary:hover { background: #138f75; transform: translateY(-2px); box-shadow: 0 4px 8px rgba(22, 160, 133, 0.4); }

    /* ------------------------------------------------ */
    /* RESPONSIVE MEDIA QUERIES                         */
    /* ------------------------------------------------ */

    @media (max-width: 768px) {
        /* HEADER: Save space */
        .header { padding: 0 15px; }
        .school-name { display: none; }
        .user-info { display: none; } /* Hide text info, keep avatar */
        
        /* MAIN LAYOUT */
        .main-content { padding: 20px 15px; margin-top: 65px; }
        .profile-container { width: 100%; }

        /* CONTENT SPACING: Reduce padding inside boxes */
        .content-header, .content-body { padding: 20px; }
        .content-header h2 { font-size: 24px; }
        .readonly-section { padding: 15px; }

        /* FORMS: Stack vertically */
        .form-grid { grid-template-columns: 1fr; gap: 15px; }
        
        /* BUTTONS: Full width and stacked */
        .form-actions { flex-direction: column; gap: 10px; }
        .btn { width: 100%; justify-content: center; }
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
            <div class="user-role">Teacher</div>
        </div>
        <div class="user-avatar" onclick="window.location.href='profile.php'">
            <?= strtoupper(substr($teacher['last_name'] , 0, 1)); ?>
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
                
                <div class="section-title">Teacher Information</div>
                <div class="readonly-section">
                    <div class="form-grid">
                        <div class="form-group">
                            <label>Teacher ID</label>
                            <span><?= htmlspecialchars($teacher['teacher_id']) ?></span>
                        </div>
                        </div>
                </div>

                <div class="section-title">Personal Details</div>
                <div class="form-grid">
                    <div class="form-group">
                        <label>First Name *</label>
                        <input type="text" name="first_name" value="<?= htmlspecialchars($teacher['first_name']) ?>" required>
                    </div>
                    <div class="form-group">
                        <label>Last Name *</label>
                        <input type="text" name="last_name" value="<?= htmlspecialchars($teacher['last_name']) ?>" required>
                    </div>
                    
                    <div class="form-group">
                        <label>Gender *</label>
                        <select name="gender" required>
                            <option value="">Select Gender</option>
                            <option value="Male" <?= (isset($teacher['gender']) && $teacher['gender'] == 'Male') ? 'selected' : '' ?>>Male</option>
                            <option value="Female" <?= (isset($teacher['gender']) && $teacher['gender'] == 'Female') ? 'selected' : '' ?>>Female</option>
                        </select>
                    </div>
                </div>

                <div class="section-title">Contact Information</div>
                <div class="form-grid">
                    <div class="form-group">
                        <label>Email *</label>
                        <input type="email" name="email" value="<?= htmlspecialchars($teacher['email']) ?>" required>
                    </div>
                    <div class="form-group">
                        <label>Contact Number *</label>
                        <input type="text" name="contact_number" value="<?= htmlspecialchars($teacher['phone']) ?>" required>
                    </div>
                    <div class="form-group full-width">
                        <label>Address *</label>
                        <input type="text" name="address" value="<?= htmlspecialchars($teacher['address'] ?? '') ?>" required>
                    </div>
                </div>

                <div class="section-title">Change Password</div>
                <div class="form-grid">
                    <div class="form-group">
                        <label>New Password</label>
                        <input type="password" name="new_password" placeholder="Leave blank to keep current password">
                    </div>
                    <div class="form-group">
                        <label>Confirm New Password</label>
                        <input type="password" name="confirm_password" placeholder="Re-type new password">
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