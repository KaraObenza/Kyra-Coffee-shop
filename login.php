<?php
session_start();
include 'db_connect.php';

$email    = trim($_POST['email'] ?? '');
$password = $_POST['password'] ?? '';

if (empty($email) || empty($password)) {
    echo "<script>showNotification('warning', 'Missing Fields', 'Please enter email and password.');</script>";
    exit;
}

// SELECT * para gagana kahit hindi pa nagagawa ang block columns (is_blocked, block_reason)
$stmt = $conn->prepare("SELECT * FROM users WHERE email = ?");
$stmt->bind_param("s", $email);
$stmt->execute();
$result = $stmt->get_result();

if ($result->num_rows === 1) {
    $user = $result->fetch_assoc();

    if (!password_verify($password, $user['password'])) {
        echo "<script>showNotification('error', 'Incorrect Password', 'The password you entered is incorrect.');</script>";
        exit;
    }

    // === BLOCKED ACCOUNT CHECK (pagkatapos ma-verify ang password, bago pumasok) ===
    if (!empty($user['is_blocked'])) {
        $reason = trim($user['block_reason'] ?? '');
        if ($reason === '') $reason = 'No reason provided.';
        $msg = "Your account has been blocked by the admin. Reason: " . $reason;
        echo "<script>showNotification('error', 'Account Blocked', " . json_encode($msg, JSON_HEX_TAG) . ");</script>";
        exit;
    }

    if ($user['role'] === 'customer' && $user['is_verified'] == 0) {
        echo "<script>showNotification('warning', 'Email Not Verified', 'Please verify your email first.');</script>";
        exit;
    }

    // === FIRST LOGIN CHECK PARA SA EMPLOYEE AT RIDER ===
    if (($user['role'] === 'employee' || $user['role'] === 'rider') && $user['is_first_login'] == 1) {

        // I-save muna sa temp session para makapasok sa change_password.php
        $_SESSION['temp_user_id'] = $user['id'];
        $_SESSION['temp_email'] = $user['email'];
        $_SESSION['temp_role'] = $user['role'];

        $redirectURL = 'change_password.html';
        $welcomeMsg = "First time login detected. Please change your password.";

        echo "SUCCESS_LOGIN|" . $redirectURL . "|" . $welcomeMsg;
        exit;
    }

    // === NORMAL LOGIN (Customer, Admin, o nag-change password na) ===
    $_SESSION['user_id']  = $user['id'];
    $_SESSION['username'] = $user['username'];
    $_SESSION['email']    = $user['email'];
    $_SESSION['address']  = $user['address'];
    $_SESSION['role']     = $user['role'];

    $redirectURL = 'index.html';
    $welcomeMsg  = "Welcome, " . htmlspecialchars($user['username']) . "!";

    if ($user['role'] === 'admin') {
        $redirectURL = 'admin_dashboard.php';
    } elseif ($user['role'] === 'employee') {
        $redirectURL = 'employee_dashboard.php';
    } elseif ($user['role'] === 'rider') {
        $redirectURL = 'rider_dashboard.php';
    } else {
        $redirectURL = 'customer_dashboard.php';
    }

    echo "SUCCESS_LOGIN|" . $redirectURL . "|" . $welcomeMsg;
    exit;
} else {
    echo "<script>showNotification('error', 'Account Not Found', 'No account exists with this email.');</script>";
    exit;
}

$stmt->close();
$conn->close();
?>