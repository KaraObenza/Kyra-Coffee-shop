<?php
session_start();
header('Content-Type: application/json');
include 'db_connect.php';

if (!isset($_GET['id'])) {
    echo json_encode([]);
    exit;
}

$id = intval($_GET['id']);
$query = $conn->query("SELECT id, username, role, profile_pic FROM users WHERE id = $id");

if ($query && $query->num_rows > 0) {
    echo json_encode($query->fetch_assoc());
} else {
    echo json_encode([]);
}
$conn->close();
?>