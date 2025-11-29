<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

include "config/db.php";
include "mail_config.php";

$message = "";
$show_reset_form = false;
$success_reset = false;

if ($_SERVER["REQUEST_METHOD"] == "POST") {

    // Send Reset Code
    if (isset($_POST['send_code'])) {
        $username = trim($_POST['username']);
        if (empty($username)) {
            $message = "Please enter your email.";
        } else {
            $sql = "SELECT * FROM users WHERE username=? LIMIT 1";
            if ($stmt = $conn->prepare($sql)) {
                $stmt->bind_param("s", $username);
                $stmt->execute();
                $result = $stmt->get_result();

                if ($result->num_rows === 1) {
                    $row = $result->fetch_assoc();
                    $email = $row['username'];

                    $reset_code = strtoupper(substr(str_shuffle("0123456789ABCDEFGHJKLMNPQRSTUVWXYZ"), 0, 6));
                    $expires = date('Y-m-d H:i:s', strtotime('+15 minutes'));

                    $update = $conn->prepare("UPDATE users SET reset_code=?, reset_expires=? WHERE username=?");
                    $update->bind_param("sss", $reset_code, $expires, $username);
                    $update->execute();

                    if (sendResetCode($email, $reset_code)) {
                        $message = "Reset code sent to your email!";
                        $show_reset_form = true;
                    } else {
                        $message = "Failed to send email. Check your SMTP settings.";
                    }

                } else {
                    $message = "Email not found!";
                }
            } else {
                $message = "Database error: " . $conn->error;
            }
        }
    }

    // Reset Password
    if (isset($_POST['reset_password'])) {
        $username = trim($_POST['username']);
        $reset_code = trim($_POST['reset_code']);
        $new_password = trim($_POST['new_password']);
        $confirm_password = trim($_POST['confirm_password']);

        if (empty($username) || empty($reset_code) || empty($new_password) || empty($confirm_password)) {
            $message = "All fields are required.";
            $show_reset_form = true;
        } elseif ($new_password !== $confirm_password) {
            $message = "Passwords do not match.";
            $show_reset_form = true;
        } else {
            $sql = "SELECT * FROM users WHERE username=? AND reset_code=? LIMIT 1";
            if ($stmt = $conn->prepare($sql)) {
                $stmt->bind_param("ss", $username, $reset_code);
                $stmt->execute();
                $result = $stmt->get_result();

                if ($result->num_rows === 1) {
                    $row = $result->fetch_assoc();
                    $now = date('Y-m-d H:i:s');

                    if (!empty($row['reset_expires']) && $row['reset_expires'] < $now) {
                        $message = "Reset code has expired. Please request a new one.";
                        $show_reset_form = false;
                    } else {
                        $hashed_password = password_hash($new_password, PASSWORD_DEFAULT);
                        $update = $conn->prepare("UPDATE users SET password=?, reset_code=NULL, reset_expires=NULL WHERE username=?");
                        $update->bind_param("ss", $hashed_password, $username);
                        $update->execute();

                        $message = "Password successfully reset!";
                        $success_reset = true;
                        $show_reset_form = false;
                    }

                } else {
                    $message = "Invalid email or reset code.";
                    $show_reset_form = true;
                }
            } else {
                $message = "Database error: " . $conn->error;
                $show_reset_form = true;
            }
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>DRNHS - Forgot/Reset Password</title>
<link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css">

<style>
* { margin:0; padding:0; box-sizing:border-box; font-family:'Poppins',sans-serif; }
:root {
    --color-primary-teal: #008080;
    --color-secondary-silver: #c0c0c0;
    --color-light-text: #ecf0f1;
    --color-glass-bg: rgba(255, 255, 255, 0.15);
    --color-glass-border: rgba(255, 255, 255, 0.2);
    --color-login-bg: rgba(26, 35, 43, 0.9);
}
body {
    display:flex;
    justify-content:center;
    align-items:center;
    min-height:100vh;
    background-image: url('includes/assets/background.png');
    background-size: cover;
    background-position: center;
    position: relative;
}
body::before {
    content: '';
    position: absolute; top:0; left:0; right:0; bottom:0;
    background-color: rgba(0,0,0,0.5);
    backdrop-filter: blur(2px);
    z-index: 1;
}
.login-wrapper {
    display:flex;
    width: 800px;
    border-radius: 15px;
    box-shadow: 0 10px 40px rgba(0,0,0,0.5);
    overflow: hidden;
    z-index: 2;
    transition: all 0.5s;
}
.panel-left {
    flex:1;
    padding:30px;
    display:flex;
    flex-direction:column;
    justify-content:center;
    align-items:center;
    text-align:center;
    background: var(--color-glass-bg);
    backdrop-filter: blur(10px);
    border:1px solid var(--color-glass-border);
    border-right:none;
}
.school-logo { width:120px; height:120px; border-radius:50%; object-fit:cover; border:3px solid var(--color-light-text); margin-bottom:20px; }
.school-name { color:var(--color-light-text); font-size:1.8rem; font-weight:600; line-height:1.2; text-shadow:0 2px 5px rgba(0,0,0,0.5); }
.panel-right {
    flex:1;
    padding:50px 40px;
    display:flex;
    flex-direction:column;
    justify-content:center;
    background-color: var(--color-login-bg); 
    color: var(--color-light-text);
    transition: all 0.5s;
}
.panel-right h2 { font-size:2rem; font-weight:700; margin-bottom:10px; color:var(--color-primary-teal); }
.panel-right p.subtitle { font-size:1rem; margin-bottom:30px; color:var(--color-secondary-silver); }
.input-group { position:relative; margin-bottom:20px; }
.input-field { width:100%; padding:15px 15px 15px 50px; border:1px solid #34495e; border-radius:8px; background-color:#1e2a36; color:var(--color-light-text); font-size:1rem; outline:none; }
.input-field:focus { border-color:var(--color-primary-teal); box-shadow:0 0 0 2px rgba(0,128,128,0.3); }
.input-icon { position:absolute; left:15px; top:50%; transform:translateY(-50%); color:var(--color-secondary-silver); font-size:1.1rem; }
.login-btn { width:100%; padding:15px; border:none; border-radius:8px; background-color:var(--color-primary-teal); color:white; font-size:1.1rem; font-weight:600; cursor:pointer; display:flex; justify-content:center; align-items:center; gap:10px; transition:0.2s; }
.login-btn:hover { background-color:#00a0a0; }
.message { margin-top:10px; font-weight:600; font-size:0.9rem; text-align:center; }
.message.error { color:#ff6b6b; }
.message.success { color:#2ecc71; }
.hidden { display:none; }
.login-link { margin-top:20px; text-align:center; }
.login-link a { color:var(--color-light-text); text-decoration:none; font-weight:600; }
.login-link a:hover { color:var(--color-primary-teal); }
</style>
</head>
<body>
<div class="login-wrapper">
    <div class="panel-left">
        <img src="includes/assets/logo.png" class="school-logo" alt="DRNHS Logo">
        <div class="school-name">DEL REMEDIO<br>NATIONAL HIGH SCHOOL</div>
    </div>

    <div class="panel-right">
        <h2><?php echo $success_reset ? "Password Reset Success" : ($show_reset_form ? "Reset Password" : "Forgot Password"); ?></h2>
        <p class="subtitle">
            <?php 
                if ($success_reset) echo "Your password has been reset. You can now log in.";
                elseif ($show_reset_form) echo "Enter the code sent to your email and your new password.";
                else echo "Enter your email to receive a reset code.";
            ?>
        </p>

        <!-- Send Reset Code Form -->
        <form method="POST" class="<?php echo $show_reset_form || $success_reset ? 'hidden' : ''; ?>">
            <div class="input-group">
                <i class="fas fa-user input-icon"></i>
                <input type="text" name="username" class="input-field" placeholder="Email" required>
            </div>
            <button type="submit" name="send_code" class="login-btn"><i class="fas fa-paper-plane"></i> Send Reset Code</button>
        </form>

        <!-- Reset Password Form -->
        <form method="POST" class="<?php echo $show_reset_form ? '' : 'hidden'; ?>">
            <div class="input-group">
                <i class="fas fa-user input-icon"></i>
                <input type="text" name="username" class="input-field" placeholder="Email" value="<?php echo htmlspecialchars($username ?? ''); ?>" required>
            </div>
            <div class="input-group">
                <i class="fas fa-key input-icon"></i>
                <input type="text" name="reset_code" class="input-field" placeholder="Reset Code" required>
            </div>
            <div class="input-group">
                <i class="fas fa-lock input-icon"></i>
                <input type="password" name="new_password" class="input-field" placeholder="New Password" required>
            </div>
            <div class="input-group">
                <i class="fas fa-lock input-icon"></i>
                <input type="password" name="confirm_password" class="input-field" placeholder="Confirm Password" required>
            </div>
            <button type="submit" name="reset_password" class="login-btn"><i class="fas fa-check"></i> Reset Password</button>
        </form>

        <!-- Success Message -->
        <?php if ($success_reset) : ?>
            <div class="message success"><?php echo $message; ?></div>
            <div class="login-link">
                <a href="index.php"><i class="fas fa-sign-in-alt"></i> Go to Login</a>
            </div>
        <?php elseif (!empty($message)) : ?>
            <div class="message error"><?php echo $message; ?></div>
        <?php endif; ?>

    </div>
</div>
</body>
</html>
