<?php
session_start();
include 'db_connect.php';

$email        = trim($_POST['email'] ?? '');
$code         = trim($_POST['code'] ?? '');
$new_password = $_POST['new_password'] ?? '';

if (empty($email) || empty($code) || empty($new_password)) {
    echo "<script>showNotification('warning', 'Missing Fields', 'Please fill in all fields.');</script>";
    exit;
}

$stmt = $conn->prepare("SELECT id, reset_code, reset_expires FROM users WHERE email = ?");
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

if (empty($user['reset_code']) || empty($user['reset_expires'])) {
    echo "<script>showNotification('warning', 'No Reset Request', 'Please request a new reset code first.');</script>";
    exit;
}

if (strtotime($user['reset_expires']) < time()) {
    echo "<script>showNotification('warning', 'Code Expired', 'The reset code has expired. Please request a new one.');</script>";
    exit;
}

if ($user['reset_code'] !== $code) {
    echo "<script>showNotification('error', 'Incorrect Code', 'The reset code you entered is incorrect.');</script>";
    exit;
}

$hashed = password_hash($new_password, PASSWORD_DEFAULT);

$stmt = $conn->prepare("UPDATE users SET password = ?, reset_code = NULL, reset_expires = NULL WHERE id = ?");
$stmt->bind_param("si", $hashed, $user['id']);
$stmt->execute();
$stmt->close();
$conn->close();

echo "SUCCESS_RESET";
exit;
?>