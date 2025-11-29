<?php
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require 'PHPMailer/src/PHPMailer.php';
require 'PHPMailer/src/SMTP.php';
require 'PHPMailer/src/Exception.php';

function sendResetCode($email, $reset_code) {
    $mail = new PHPMailer(true);

    try {
        $mail->isSMTP();
        $mail->Host = 'smtp.gmail.com';
        $mail->SMTPAuth = true;
        $mail->Username = "drnhssystem@gmail.com";
        $mail->Password = "thrauskofwkbmqzc";
        $mail->SMTPSecure = 'tls';
        $mail->Port = 587;

        $mail->setFrom("drnhssystem@gmail.com", "DRNHS System");
        $mail->addAddress($email);

        $mail->isHTML(true);
        $mail->Subject = "DRNHS Password Reset Code";
        $mail->Body = "
            <h2>Your Password Reset Code</h2>
            <p>Hello,</p>
            <p>Your password reset code is:</p>
            <h1 style='color:darkblue;'>$reset_code</h1>
            <p>Enter this code on the Reset Password page.</p>
        ";

        $mail->send();
        return true;

    } catch (Exception $e) {
        echo "Mailer Error: " . $mail->ErrorInfo;
        return false;
    }
}

function sendTeacherCredentials($email, $first_name, $password) {
    $mail = new PHPMailer(true);

    try {
        $mail->isSMTP();
        $mail->Host = 'smtp.gmail.com';
        $mail->SMTPAuth = true;
        $mail->Username = "drnhssystem@gmail.com";
        $mail->Password = "thrauskofwkbmqzc";
        $mail->SMTPSecure = 'tls';
        $mail->Port = 587;

        $mail->setFrom("drnhssystem@gmail.com", "DRNHS System");
        $mail->addAddress($email);

        $mail->isHTML(true);
        $mail->Subject = "Your Teacher Account Login Credentials";
        $mail->Body = "
            <h3>Hello $first_name,</h3>
            <p>Your teacher account has been created.</p>

            <p><b>Login Details:</b><br>
            Username: $email<br>
            Password: $password</p>

            <p>Please change your password after logging in.</p>
            <br>
            <p>DRNHS System</p>
        ";

        $mail->send();
        return true;

    } catch (Exception $e) {
        echo "Mailer Error: " . $mail->ErrorInfo;
        return false;
    }
}

function sendStudentCredentials($email, $first_name, $password) {
    $mail = new PHPMailer(true);

    try {
        $mail->isSMTP();
        $mail->Host = 'smtp.gmail.com';
        $mail->SMTPAuth = true;
        $mail->Username = "drnhssystem@gmail.com";
        $mail->Password = "thrauskofwkbmqzc";
        $mail->SMTPSecure = 'tls';
        $mail->Port = 587;

        $mail->setFrom("drnhssystem@gmail.com", "DRNHS System");
        $mail->addAddress($email);

        $mail->isHTML(true);
        $mail->Subject = "Your Student Account Login Credentials";
        $mail->Body = "
            <h3>Hello $first_name,</h3>
            <p>Your student account has been created.</p>

            <p><b>Login Details:</b><br>
            Username: $email<br>
            Password: $password</p>

            <p>Please change your password after logging in.</p>
            <br>
            <p>DRNHS System</p>
        ";

        $mail->send();
        return true;

    } catch (Exception $e) {
        error_log("Mailer Error: " . $mail->ErrorInfo);
        return false;
    }
}

?>
