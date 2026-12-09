<?php
session_start();
include 'db_connect.php';
require_once 'chat_helper.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');

$myId = chat_my_id($conn);
if ($myId <= 0) { echo json_encode(['total' => 0, 'latest' => 0, 'user' => 0]); exit; }

chat_mark_delivered($conn, $myId);

$q = $conn->query("SELECT COUNT(*) AS total, COALESCE(MAX(id), 0) AS latest FROM messages
    WHERE receiver_id = $myId AND is_read = 0 AND COALESCE(deleted_by_receiver, 0) = 0 AND COALESCE(is_deleted, 0) = 0");
$r = $q->fetch_assoc();
echo json_encode(['total' => (int)$r['total'], 'latest' => (int)$r['latest'], 'user' => $myId]);