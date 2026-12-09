<?php
session_start();
include 'db_connect.php';
header('Content-Type: application/json');

if (isset($_SESSION['user_id'])) {
    $myId = $_SESSION['user_id'];
} elseif (isset($_SESSION['email'])) {
    $email = $_SESSION['email'];
    $res = $conn->query("SELECT id FROM users WHERE email = '$email'");
    $myId = $res->fetch_assoc()['id'] ?? 0;
} else { echo "[]"; exit; }

$search = trim($_GET['search'] ?? '');

if ($search !== '') {
    // Search Mode (Kinuha na rin ang profile_pic)
    $stmt = $conn->prepare("SELECT id, username, role, profile_pic, 0 as unread FROM users WHERE id != ? AND (username LIKE ? OR role LIKE ?) LIMIT 10");
    $searchTerm = "%$search%";
    $stmt->bind_param("iss", $myId, $searchTerm, $searchTerm);
    $stmt->execute();
    $result = $stmt->get_result();
} else {
    // Recent Chats Mode (Kinuha na rin ang profile_pic)
    $stmt = $conn->prepare("
        SELECT u.id, u.username, u.role, u.profile_pic,
        (SELECT COUNT(*) FROM messages m2 WHERE m2.sender_id = u.id AND m2.receiver_id = ? AND m2.is_read = 0) as unread,
        (SELECT MAX(created_at) FROM messages m3 WHERE (m3.sender_id = u.id AND m3.receiver_id = ?) OR (m3.sender_id = ? AND m3.receiver_id = u.id)) as last_msg_time
        FROM users u
        JOIN messages m ON (u.id = m.sender_id OR u.id = m.receiver_id)
        WHERE (m.sender_id = ? OR m.receiver_id = ?) AND u.id != ?
        GROUP BY u.id
        ORDER BY last_msg_time DESC
    ");
    $stmt->bind_param("iiiiii", $myId, $myId, $myId, $myId, $myId, $myId);
    $stmt->execute();
    $result = $stmt->get_result();
}

$users = [];
while($row = $result->fetch_assoc()) { 
    $row['id'] = (int)$row['id'];
    $row['unread'] = (int)$row['unread'];
    $users[] = $row; 
}
echo json_encode($users);
?>