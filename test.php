<?php
require 'PHPMailer/src/PHPMailer.php';
require 'PHPMailer/src/SMTP.php';
require 'PHPMailer/src/Exception.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

$mail = new PHPMailer(true);

try {
    $mail->isSMTP();
    $mail->Host = 'smtp.gmail.com';
    $mail->SMTPAuth = true;
    $mail->Username = 'bitongalfhacyries@gmail.com';
    $mail->Password = 'nwduirlwztkktpvb';
    $mail->SMTPSecure = 'tls';
    $mail->Port = 587;

    $mail->setFrom('bitongalfhacyries@gmail.com', 'DRNHS System');
    $mail->addAddress('cyriesan@gmail.com');

    $mail->isHTML(true);
    $mail->Subject = 'Test Email';
    $mail->Body = '<h1>Hello World</h1>';

    $mail->send();
    echo "Email sent!";
} catch (Exception $e) {
    echo "Mailer Error: " . $mail->ErrorInfo;
}
?>

