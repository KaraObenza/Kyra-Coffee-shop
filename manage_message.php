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

$message_id = intval($_POST['message_id'] ?? 0);
$action = $_POST['action'] ?? '';

// Kunin info ng message
$check = $conn->query("SELECT sender_id, receiver_id FROM messages WHERE id = $message_id");
if ($check->num_rows === 0) { echo "error"; exit; }
$msg = $check->fetch_assoc();

if ($action === 'unsend') {
    // Unsend for everyone (kung ikaw ang sender)
    if ($msg['sender_id'] == $myId) {
        $conn->query("UPDATE messages SET is_deleted = 1, message = NULL, image_path = NULL WHERE id = $message_id");
        echo "unsent";
    }
} elseif ($action === 'edit') {
    // Edit (kung ikaw ang sender)
    if ($msg['sender_id'] == $myId) {
        $new_msg = trim($_POST['new_message'] ?? '');
        if (!empty($new_msg)) {
            $stmt = $conn->prepare("UPDATE messages SET message = ? WHERE id = ?");
            $stmt->bind_param("si", $new_msg, $message_id);
            $stmt->execute();
        }
        echo "edited";
    }
} elseif ($action === 'delete_for_me') {
    // Delete for me (pwede sa sender or receiver)
    if ($msg['sender_id'] == $myId) {
        $conn->query("UPDATE messages SET deleted_by_sender = 1 WHERE id = $message_id");
    } elseif ($msg['receiver_id'] == $myId) {
        $conn->query("UPDATE messages SET deleted_by_receiver = 1 WHERE id = $message_id");
    }
    echo "deleted";
}
?>