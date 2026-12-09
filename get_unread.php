<?php
session_start();
include 'db_connect.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

$myId = intval($_SESSION['user_id'] ?? 0);

// Fallback: hanapin ang ID gamit ang email sa session
if ($myId === 0 && !empty($_SESSION['email'])) {
    $stmt = $conn->prepare("SELECT id FROM users WHERE email = ?");
    if ($stmt) {
        $stmt->bind_param("s", $_SESSION['email']);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $myId = intval($row['id'] ?? 0);
        $stmt->close();
    }
}

if ($myId === 0) {
    echo json_encode(['total' => 0]);
    exit;
}

$stmt = $conn->prepare("SELECT COUNT(*) AS c FROM messages WHERE receiver_id = ? AND is_read = 0");
$count = 0;
if ($stmt) {
    $stmt->bind_param("i", $myId);
    $stmt->execute();
    $count = (int)($stmt->get_result()->fetch_assoc()['c'] ?? 0);
    $stmt->close();
}

// Ito ang inaasahan ng sidebar badge ng lahat ng pages: data.total
echo json_encode(['total' => $count]);
?>