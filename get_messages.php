<?php
session_start();
include 'db_connect.php';
require_once 'chat_helper.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');

$myId = chat_my_id($conn);
if ($myId <= 0) { echo "[]"; exit; }

$chatWith = intval($_GET['chat_with'] ?? 0);
chat_mark_delivered($conn, $myId);

// Seen lang kapag talagang nakabukas sa screen ang chat
if (($_GET['seen'] ?? '1') === '1') {
    $conn->query("UPDATE messages SET is_read = 1 WHERE sender_id = $chatWith AND receiver_id = $myId AND is_read = 0");
}

$stmt = $conn->prepare("
    SELECT m.id, m.sender_id, m.receiver_id, m.message, m.image_path, m.is_deleted, m.is_read, m.is_delivered, m.created_at, u.username as sender_name
    FROM messages m
    JOIN users u ON m.sender_id = u.id
    WHERE ((m.sender_id = ? AND m.receiver_id = ?) OR (m.sender_id = ? AND m.receiver_id = ?))
    AND NOT (m.sender_id = ? AND COALESCE(m.deleted_by_sender, 0) = 1)
    AND NOT (m.receiver_id = ? AND COALESCE(m.deleted_by_receiver, 0) = 1)
    ORDER BY m.created_at ASC, m.id ASC
");
$stmt->bind_param("iiiiii", $myId, $chatWith, $chatWith, $myId, $myId, $myId);
$stmt->execute();
$result = $stmt->get_result();

$messages = [];
while ($row = $result->fetch_assoc()) $messages[] = $row;
echo json_encode($messages);