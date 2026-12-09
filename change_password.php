<?php
session_start();
include 'db_connect.php';

// Check kung may temp session (from login na nag-force change password)
if (!isset($_SESSION['temp_user_id'])) {
    echo "<script>
        showNotification('error', 'Unauthorized', 'Please log in first.', {
            buttons: [{ text: 'Go to Login', type: 'primary', action: () => window.location.href='login.html' }]
        });
    </script>";
    exit;
}

$userId = $_SESSION['temp_user_id'];
$currentPwd = $_POST['current_password'] ?? '';
$newPwd = $_POST['new_password'] ?? '';

if (empty($currentPwd) || empty($newPwd)) {
    echo "<script>showNotification('warning', 'Missing Fields', 'Please fill in all fields.');</script>";
    exit;
}

// Kunin current password sa DB
$stmt = $conn->prepare("SELECT password FROM users WHERE id = ?");
$stmt->bind_param("i", $userId);
$stmt->execute();
$result = $stmt->get_result();

if ($result->num_rows !== 1) {
    $stmt->close();
    echo "<script>showNotification('error', 'User Not Found', 'Please log in again.');</script>";
    exit;
}

$user = $result->fetch_assoc();
$stmt->close();

// Verify current password
if (!password_verify($currentPwd, $user['password'])) {
    echo "<script>showNotification('error', 'Wrong Password', 'Your current password is incorrect.');</script>";
    exit;
}

// Hash bagong password
$newHashed = password_hash($newPwd, PASSWORD_DEFAULT);

// Update password + set is_first_login = 0
$stmt = $conn->prepare("UPDATE users SET password = ?, is_first_login = 0 WHERE id = ?");
$stmt->bind_param("si", $newHashed, $userId);

if (!$stmt->execute()) {
    $stmt->close();
    echo "<script>showNotification('error', 'Failed', 'Could not update password. Please try again.');</script>";
    exit;
}

$stmt->close();
$conn->close();

// Clear temp sessions
unset($_SESSION['temp_user_id']);
unset($_SESSION['temp_email']);
unset($_SESSION['temp_role']);

echo "SUCCESS";
?>