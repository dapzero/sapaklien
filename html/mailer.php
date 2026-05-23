<?php
require_once __DIR__ . '/vendor/autoload.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

function sendMail(string $toEmail, string $toName, string $subject, string $body): bool {
    $mail = new PHPMailer(true);
    try {
        // SMTP config — sesuaikan di .env atau langsung di sini
        $mail->isSMTP();
        $mail->Host       = getenv('MAIL_HOST')     ?: 'smtp.gmail.com';
        $mail->SMTPAuth   = true;
        $mail->Username   = getenv('MAIL_USER')     ?: 'your@gmail.com';
        $mail->Password   = getenv('MAIL_PASS')     ?: 'your_app_password';
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port       = (int)(getenv('MAIL_PORT') ?: 587);

        $mail->setFrom(
            getenv('MAIL_FROM') ?: (getenv('MAIL_USER') ?: 'noreply@sapaklien.com'),
            getenv('MAIL_FROM_NAME') ?: 'Sapaklien'
        );
        $mail->addAddress($toEmail, $toName);
        $mail->isHTML(true);
        $mail->CharSet = 'UTF-8';
        $mail->Subject = $subject;
        $mail->Body    = $body;
        $mail->send();
        return true;
    } catch (Exception $e) {
        error_log("Mailer Error: " . $mail->ErrorInfo);
        return false;
    }
}
