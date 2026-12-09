<?php
session_start();
include 'db_connect.php';

$email = trim($_POST['email'] ?? '');
$code  = trim($_POST['code'] ?? '');

// Validation errors — notification LANG
if (empty($email) || empty($code)) {
    echo "<script>showNotification('warning', 'Missing Fields', 'Please enter both email and code.');</script>";
    exit;
}

$stmt = $conn->prepare("SELECT id, verification_code, verification_expires FROM users WHERE email = ? AND is_verified = 0");
$stmt->bind_param("s", $email);
$stmt->execute();
$result = $stmt->get_result();

if ($result->num_rows !== 1) {
    $stmt->close();
    echo "<script>showNotification('error', 'No Pending Verification', 'No pending verification found for this email.');</script>";
    exit;
}

$user = $result->fetch_assoc();
$stmt->close();

if (strtotime($user['verification_expires']) < time()) {
    echo "<script>showNotification('warning', 'Code Expired', 'The verification code has expired. Please sign up again.');</script>";
    exit;
}

if ($user['verification_code'] !== $code) {
    echo "<script>showNotification('error', 'Incorrect Code', 'The verification code you entered is incorrect.');</script>";
    exit;
}

// ✅ SUCCESS
$stmt = $conn->prepare("UPDATE users SET is_verified = 1, verification_code = NULL, verification_expires = NULL WHERE id = ?");
$stmt->bind_param("i", $user['id']);
$stmt->execute();
$stmt->close();
$conn->close();

// Success marker
echo "SUCCESS_VERIFY";
exit;
?>