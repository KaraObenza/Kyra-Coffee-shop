<?php
session_start();
include 'db_connect.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require './vendor/phpmailer/phpmailer/src/Exception.php';
require './vendor/phpmailer/phpmailer/src/PHPMailer.php';
require './vendor/phpmailer/phpmailer/src/SMTP.php';

$username = trim($_POST['username'] ?? '');
$email    = trim($_POST['email'] ?? '');
$password = $_POST['password'] ?? '';
$address  = trim($_POST['address'] ?? '');

// Validation errors — notification LANG
if (empty($username) || empty($email) || empty($password) || empty($address)) {
    echo "<script>showNotification('warning', 'Missing Fields', 'Please fill in all fields.');</script>";
    exit;
}

if (!preg_match('/@gmail\.com$/i', $email)) {
    echo "<script>showNotification('warning', 'Invalid Email', 'Only Gmail addresses are accepted.');</script>";
    exit;
}

$allowed = ['San Isidro', 'Kasiglahahan', 'Double L', 'EastWood'];
if (!in_array($address, $allowed)) {
    echo "<script>showNotification('warning', 'Invalid Address', 'Please select from the available areas.');</script>";
    exit;
}

$stmt = $conn->prepare("SELECT id FROM users WHERE email = ?");
$stmt->bind_param("s", $email);
$stmt->execute();
$stmt->store_result();
if ($stmt->num_rows > 0) {
    $stmt->close();
    echo "<script>showNotification('error', 'Email Already Registered', 'This email is already in use. Try logging in instead.');</script>";
    exit;
}
$stmt->close();

$stmt = $conn->prepare("SELECT id FROM users WHERE username = ?");
$stmt->bind_param("s", $username);
$stmt->execute();
$stmt->store_result();
if ($stmt->num_rows > 0) {
    $stmt->close();
    echo "<script>showNotification('error', 'Username Taken', 'This username is already used. Please choose another.');</script>";
    exit;
}
$stmt->close();

$code    = str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);
$expires = date('Y-m-d H:i:s', strtotime('+10 minutes'));
$hashed  = password_hash($password, PASSWORD_DEFAULT);

$stmt = $conn->prepare("INSERT INTO users (username, email, password, address, role, is_verified, verification_code, verification_expires) VALUES (?, ?, ?, ?, 'customer', 0, ?, ?)");
$stmt->bind_param("ssssss", $username, $email, $hashed, $address, $code, $expires);

if (!$stmt->execute()) {
    $stmt->close();
    echo "<script>showNotification('error', 'Registration Failed', 'Something went wrong. Please try again.');</script>";
    exit;
}
$stmt->close();

// Send email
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
    $mail->addAddress($email, $username);

    $mail->isHTML(true);
    $mail->Subject = 'Your Kylyn Cafe Verification Code';
    $mail->Body    = "
        <div style='font-family: Arial; max-width: 500px; margin: auto; padding: 30px; background: #f5efe2; border-radius: 12px;'>
            <h2 style='color: #CEB180; text-align: center;'>Kylyn Café</h2>
            <p>Hi <b>" . htmlspecialchars($username) . "</b>,</p>
            <p>Use this code to verify your email:</p>
            <div style='background: #161515; color: yellow; font-size: 32px; font-weight: bold; text-align: center; padding: 15px; border-radius: 8px; letter-spacing: 8px;'>
                $code
            </div>
            <p style='margin-top: 20px;'>This code expires in <b>10 minutes</b>.</p>
        </div>
    ";

    $mail->send();
    
    // Success marker
    echo "SUCCESS_REGISTER|" . urlencode($email);
    exit;
    
} catch (Exception $e) {
    $conn->query("DELETE FROM users WHERE email = '" . $conn->real_escape_string($email) . "'");
    echo "<script>showNotification('error', 'Email Sending Failed', 'Could not send the verification email. Please try again.');</script>";
    exit;
}
?>