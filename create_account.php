<?php
session_start();
include 'db_connect.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    echo "<script>showNotification('error', 'Access Denied', 'Admin only.'); window.location.href='login.html';</script>";
    exit;
}

$username = trim($_POST['username'] ?? '');
$email    = trim($_POST['email'] ?? '');
$password = $_POST['password'] ?? '';
$address  = trim($_POST['address'] ?? '');
$role     = $_POST['role'] ?? '';

if (empty($username) || empty($email) || empty($password) || empty($role)) {
    echo "<script>showNotification('warning', 'Missing Fields', 'Please fill in all fields.');</script>";
    exit;
}

if (!preg_match('/@gmail\.com$/i', $email)) {
    echo "<script>showNotification('warning', 'Invalid Email', 'Only Gmail addresses are accepted.');</script>";
    exit;
}

if (!in_array($role, ['employee', 'rider'])) {
    echo "<script>showNotification('error', 'Invalid Role', 'Please select Employee or Rider.');</script>";
    exit;
}

$stmt = $conn->prepare("SELECT id FROM users WHERE email = ?");
$stmt->bind_param("s", $email);
$stmt->execute();
$stmt->store_result();
if ($stmt->num_rows > 0) {
    $stmt->close();
    echo "<script>showNotification('error', 'Email Already Used', 'This email is already registered.');</script>";
    exit;
}
$stmt->close();

$stmt = $conn->prepare("SELECT id FROM users WHERE username = ?");
$stmt->bind_param("s", $username);
$stmt->execute();
$stmt->store_result();
if ($stmt->num_rows > 0) {
    $stmt->close();
    echo "<script>showNotification('error', 'Username Taken', 'Please choose another username.');</script>";
    exit;
}
$stmt->close();

$hashed = password_hash($password, PASSWORD_DEFAULT);

// is_first_login = 1 para mapilitan mag-change password sa unang login
$stmt = $conn->prepare("INSERT INTO users (username, email, password, address, role, is_verified, is_first_login) VALUES (?, ?, ?, ?, ?, 1, 1)");
$stmt->bind_param("sssss", $username, $email, $hashed, $address, $role);

if ($stmt->execute()) {
    echo "<script>
        showNotification('success', 'Account Created!', '" . ucfirst($role) . " account for " . htmlspecialchars($username) . " is ready. They will be asked to change their password on first login.', {
            buttons: [{ text: 'OK', type: 'primary', action: () => window.location.reload() }]
        });
    </script>";
} else {
    echo "<script>showNotification('error', 'Failed', 'Could not create account. Please try again.');</script>";
}

$stmt->close();
$conn->close();
?>