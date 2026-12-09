<?php
session_start();
include 'db_connect.php';

if (isset($_SESSION['user_id'])) {
    $myId = $_SESSION['user_id'];
} elseif (isset($_SESSION['email'])) {
    $email = $_SESSION['email'];
    $res = $conn->query("SELECT id FROM users WHERE email = '$email'");
    $myId = $res->fetch_assoc()['id'] ?? 0;
} else { exit; }

$receiver = intval($_POST['receiver_id'] ?? 0);
$message = trim($_POST['message'] ?? '');
$image_path = null;

// IMAGE UPLOAD LOGIC
if (isset($_FILES['chat_image']) && $_FILES['chat_image']['error'] === UPLOAD_ERR_OK) {
    $uploadDir = 'uploads/chat/';
    if (!is_dir($uploadDir)) mkdir($uploadDir, 0777, true);
    
    $fileTmpPath = $_FILES['chat_image']['tmp_name'];
    $fileName = $_FILES['chat_image']['name'];
    $fileExtension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
    $allowedExts = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
    
    if (in_array($fileExtension, $allowedExts)) {
        $newFileName = uniqid('chat_') . '.' . $fileExtension;
        $destPath = $uploadDir . $newFileName;
        if (move_uploaded_file($fileTmpPath, $destPath)) {
            $image_path = $destPath;
        }
    }
}

if ($myId > 0 && $receiver > 0 && (!empty($message) || $image_path)) {
    $stmt = $conn->prepare("INSERT INTO messages (sender_id, receiver_id, message, image_path) VALUES (?, ?, ?, ?)");
    $stmt->bind_param("iiss", $myId, $receiver, $message, $image_path);
    $stmt->execute();
}
?>