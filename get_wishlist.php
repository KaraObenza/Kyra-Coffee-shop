<?php
session_start();
header('Content-Type: application/json');
include 'db_connect.php';

if (!isset($_SESSION['user_id'])) {
    echo json_encode([]);
    exit;
}

$user_id = intval($_SESSION['user_id']);

$sql = "
    SELECT p.id, p.name, p.price, p.image_path 
    FROM wishlists w
    JOIN products p ON w.product_id = p.id
    WHERE w.user_id = $user_id
    ORDER BY w.created_at DESC
";

$result = $conn->query($sql);
$wishlist = [];

if ($result && $result->num_rows > 0) {
    while ($row = $result->fetch_assoc()) {
        $wishlist[] = $row;
    }
}

echo json_encode($wishlist);
$conn->close();
?>