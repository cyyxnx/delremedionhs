<?php
session_start();
include "config/db.php";

$error = ""; // Initialize error variable

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $username = trim($_POST['username']);
    $password = trim($_POST['password']);

    if (isset($conn)) {
        // ✅ Join teachers table to get first_name and last_name
        $sql = "
            SELECT 
                u.*, 
                t.first_name, 
                t.last_name
            FROM users u
            LEFT JOIN teachers t ON t.user_id = u.id
            WHERE u.username = ?
            LIMIT 1
        ";

        $stmt = $conn->prepare($sql);
        if ($stmt) {
            $stmt->bind_param("s", $username);
            $stmt->execute();
            $result = $stmt->get_result();

            if ($result->num_rows === 1) {
                $row = $result->fetch_assoc();
                $db_pass = $row['password'];
                $valid = false;

                // ✅ Check both hashed and MD5 passwords
                if (password_verify($password, $db_pass) || $db_pass === md5($password)) {
                    $valid = true;
                }

                if ($valid) {
                    // ✅ Store core user info
                    $_SESSION['user_id'] = $row['id'];
                    $_SESSION['role'] = $row['role'];

                    // ✅ Store teacher name (if joined)
                    if (!empty($row['first_name'])) {
                        $_SESSION['first_name'] = $row['first_name'];
                    }
                    if (!empty($row['last_name'])) {
                        $_SESSION['last_name'] = $row['last_name'];
                    }

                    // ✅ Redirect by role
                    if ($row['role'] === 'admin') {
                        header("Location: admin/dashboard.php");
                    } elseif ($row['role'] === 'teacher') {
                        header("Location: teacher/dashboard.php");
                    } else {
                        header("Location: student/dashboard.php");
                    }
                    exit;
                } else {
                    $error = "Invalid password!";
                }
            } else {
                $error = "User not found!";
            }
        } else {
            $error = "Database preparation error. Check SQL statement.";
        }
    } else {
        $error = "Database connection failed. Check config/db.php.";
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>DRNHS - System Login</title>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css">
    
    <style>
    /* CSS Reset and Global Styles */
    * {
        margin: 0;
        padding: 0;
        box-sizing: border-box;
        font-family: 'Poppins', sans-serif;
    }

    :root {
        /* Colors based on the school sign's palette (Teal/Silver) */
        --color-primary-teal: #008080; /* Strong Teal */
        --color-secondary-silver: #c0c0c0;
        --color-dark-text: #2c3e50;
        --color-light-text: #ecf0f1;
        /* Glassmorphism variables */
        --color-glass-bg: rgba(255, 255, 255, 0.15); /* Very light, transparent white */
        --color-glass-border: rgba(255, 255, 255, 0.2);
        --color-login-bg: rgba(26, 35, 43, 0.9); /* Dark background for visibility */
    }

    body {
        display: flex;
        justify-content: center;
        align-items: center;
        min-height: 100vh;
        background-image: url('includes/assets/background.png');
        background-size: cover;
        background-position: center;
        background-repeat: no-repeat;
        /* Dark overlay for better text contrast */
        position: relative;
    }
    
    /* Dark overlay effect */
    body::before {
        content: '';
        position: absolute;
        top: 0;
        left: 0;
        right: 0;
        bottom: 0;
        background-color: rgba(0, 0, 0, 0.5); /* 50% opacity black overlay */
        backdrop-filter: blur(2px); /* Slight blur on the background */
        z-index: 1;
    }

    .login-wrapper {
        display: flex;
        /* UPDATED: Fluid width with a max limit */
        width: 90%; 
        max-width: 800px;
        /* UPDATED: min-height allows growth on mobile */
        min-height: 450px; 
        border-radius: 15px;
        box-shadow: 0 10px 40px rgba(0, 0, 0, 0.5);
        overflow: hidden;
        z-index: 2; /* Ensure it is above the body overlay */
    }

    /* --- LEFT PANEL (Logo and Welcome) - Glassmorphism --- */
    .panel-left {
        flex: 1;
        padding: 30px;
        display: flex;
        flex-direction: column;
        justify-content: center;
        align-items: center;
        text-align: center;
        
        /* Glassmorphism Effect */
        background: var(--color-glass-bg);
        backdrop-filter: blur(10px); /* The key glass effect */
        border: 1px solid var(--color-glass-border);
        border-right: none;
    }

    .school-logo {
        width: 120px;
        height: 120px;
        border-radius: 50%;
        object-fit: cover;
        border: 3px solid var(--color-light-text);
        box-shadow: 0 0 15px rgba(0, 0, 0, 0.3);
        margin-bottom: 20px;
    }
    
    .school-name {
        color: var(--color-light-text);
        font-size: 1.8rem;
        font-weight: 600;
        line-height: 1.2;
        text-shadow: 0 2px 5px rgba(0, 0, 0, 0.5);
    }

    .system-tag {
        color: var(--color-secondary-silver);
        font-size: 0.9rem;
        margin-top: 5px;
        font-weight: 300;
    }


    /* --- RIGHT PANEL (Login Form) - Dark/Solid --- */
    .panel-right {
        flex: 1;
        padding: 50px 40px;
        display: flex;
        flex-direction: column;
        justify-content: center;
        background-color: var(--color-login-bg); 
        color: var(--color-light-text);
    }
    
    .panel-right h2 {
        font-size: 2rem;
        font-weight: 700;
        margin-bottom: 10px;
        color: var(--color-primary-teal);
    }
    
    .panel-right p.subtitle {
        font-size: 1rem;
        margin-bottom: 30px;
        color: var(--color-secondary-silver);
    }

    .input-group {
        position: relative;
        margin-bottom: 20px;
    }

    .input-field {
        width: 100%;
        padding: 15px 15px 15px 50px; /* Left padding for icon */
        border: 1px solid #34495e;
        border-radius: 8px;
        background-color: #1e2a36; /* Slightly lighter than container */
        color: var(--color-light-text);
        font-size: 1rem;
        outline: none;
        transition: border-color 0.3s, box-shadow 0.3s;
    }

    .input-field:focus {
        border-color: var(--color-primary-teal);
        box-shadow: 0 0 0 2px rgba(0, 128, 128, 0.3);
    }

    .input-icon {
        position: absolute;
        left: 15px;
        top: 50%;
        transform: translateY(-50%);
        color: var(--color-secondary-silver);
        font-size: 1.1rem;
    }
    
    .forgot-password {
        text-align: right;
        margin-top: -10px;
        margin-bottom: 30px;
    }

    .forgot-password a {
        color: var(--color-secondary-silver);
        text-decoration: none;
        font-size: 0.8rem;
        transition: color 0.3s;
    }

    .forgot-password a:hover {
        color: var(--color-primary-teal);
    }

    /* Login Button */
    .login-btn {
        width: 100%;
        padding: 15px;
        border: none;
        border-radius: 8px;
        background-color: var(--color-primary-teal);
        color: white;
        font-size: 1.1rem;
        font-weight: 600;
        cursor: pointer;
        transition: background-color 0.3s, transform 0.1s;
        display: flex;
        justify-content: center;
        align-items: center;
        gap: 10px;
    }

    .login-btn:hover {
        background-color: #00a0a0; /* Slightly brighter teal */
    }

    .login-btn:active {
        transform: scale(0.99);
    }
    
    .error-message {
        color: #ff6b6b; /* Red color for errors */
        text-align: center;
        margin-top: 15px;
        font-weight: 600;
        font-size: 0.9rem;
    }

    /* ------------------------------------------------ */
    /* RESPONSIVE MEDIA QUERIES                         */
    /* ------------------------------------------------ */

    @media (max-width: 768px) {
        .login-wrapper {
            flex-direction: column; /* Stack panels vertically */
            height: auto; /* Allow height to adjust to content */
            margin: 20px 0; /* Add margin on mobile scroll */
        }

        .panel-left {
            padding: 30px 20px;
            border-right: none;
            border-bottom: 1px solid var(--color-glass-border);
            flex: 0 0 auto; /* Don't stretch */
        }

        .school-logo {
            width: 80px; /* Smaller logo on mobile */
            height: 80px;
            margin-bottom: 15px;
        }

        .school-name {
            font-size: 1.5rem; /* Smaller font */
        }

        .panel-right {
            padding: 40px 25px; /* Reduce padding */
        }

        .panel-right h2 {
            font-size: 1.8rem;
            text-align: center;
        }

        .panel-right p.subtitle {
            text-align: center;
            font-size: 0.9rem;
        }
    }
</style>
</head>
<body>
    <div class="login-wrapper">
        <div class="panel-left">
            <img src="includes/assets/logo.png" alt="DRNHS Emblem" class="school-logo">

            <div class="school-name">
                DEL REMEDIO<br>
                NATIONAL HIGH SCHOOL
            </div>
        </div>

        <div class="panel-right">
            <h2>System Sign In</h2>
            <p class="subtitle">Enter your credentials to access the system.</p>

            <form method="POST">
                <div class="input-group">
                    <i class="fas fa-user input-icon"></i>
                    <input type="text" name="username" class="input-field" placeholder="Email Address" required 
                           value="<?php echo htmlspecialchars($username ?? ''); ?>">
                </div>

                <div class="input-group">
                    <i class="fas fa-lock input-icon"></i>
                    <input type="password" name="password" class="input-field" placeholder="Password" required>
                </div>

                <div class="forgot-password">
                    <a href="forgot_password.php">Forgot Password?</a>
                </div>

                <button type="submit" class="login-btn">
                    <i class="fas fa-sign-in-alt"></i> LOGIN
                </button>
            </form>
            
            <?php 
                // Display error message if set
                if (!empty($error)) {
                    echo "<p class='error-message'>$error</p>";
                } 
            ?>
        </div>
    </div>
</body>
</html>