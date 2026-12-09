<?php
session_start();
include 'db_connect.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require './vendor/phpmailer/phpmailer/src/Exception.php';
require './vendor/phpmailer/phpmailer/src/PHPMailer.php';
require './vendor/phpmailer/phpmailer/src/SMTP.php';

$email = trim($_POST['email'] ?? '');

if (empty($email)) {
    echo "<script>showNotification('warning', 'Missing Email', 'Please enter your email.');</script>";
    exit;
}

if (!preg_match('/@gmail\.com$/i', $email)) {
    echo "<script>showNotification('warning', 'Invalid Email', 'Only Gmail addresses are accepted.');</script>";
    exit;
}

$stmt = $conn->prepare("SELECT id, username, role FROM users WHERE email = ?");
$stmt->bind_param("s", $email);
$stmt->execute();
$result = $stmt->get_result();

if ($result->num_rows !== 1) {
    $stmt->close();
    echo "<script>showNotification('error', 'Account Not Found', 'No account exists with this email.');</script>";
    exit;
}

$user = $result->fetch_assoc();
$stmt->close();

$reset_code = str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);
$expires    = date('Y-m-d H:i:s', strtotime('+15 minutes'));

$stmt = $conn->prepare("UPDATE users SET reset_code = ?, reset_expires = ? WHERE id = ?");
$stmt->bind_param("ssi", $reset_code, $expires, $user['id']);
$stmt->execute();
$stmt->close();

$mail = new PHPMailer(true);
try {
    $mail->isSMTP();
    $mail->Host       = 'smtp.gmail.com';
    $mail->SMTPAuth   = true;
    $mail->Username   = 'obenzakaraciara@gmail.com';
    $mail->Password   = 'jqug tkfs csxa elfx';
    $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
    $mail->Port       = 587;

    $mail->setFrom('obenzakaraciara@gmail.com', 'Kylyn Cafe');
    $mail->addAddress($email, $user['username']);

    $mail->isHTML(true);
    $mail->Subject = 'Kylyn Cafe Password Reset Code';
    $mail->Body    = "
        <div style='font-family: Arial; max-width: 500px; margin: auto; padding: 30px; background: #f5efe2; border-radius: 12px;'>
            <h2 style='color: #CEB180; text-align: center;'>Kylyn Café</h2>
            <p>Hi <b>" . htmlspecialchars($user['username']) . "</b>,</p>
            <p>You requested to reset your password. Use this code:</p>
            <div style='background: #161515; color: yellow; font-size: 32px; font-weight: bold; text-align: center; padding: 15px; border-radius: 8px; letter-spacing: 8px;'>
                $reset_code
            </div>
            <p style='margin-top: 20px;'>This code expires in <b>15 minutes</b>.</p>
        </div>
    ";

    $mail->send();
    echo "SUCCESS_FORGOT|" . urlencode($email);
    exit;
} catch (Exception $e) {
    echo "<script>showNotification('error', 'Email Sending Failed', 'Could not send the reset code. Please try again.');</script>";
    exit;
}
?>