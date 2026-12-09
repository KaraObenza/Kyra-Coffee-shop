<?php
session_start();
header('Content-Type: application/json');
include 'db_connect.php';

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['status' => 'error', 'message' => 'Please login to add to wishlist.']);
    exit;
}

$user_id = intval($_SESSION['user_id']);
$product_id = isset($_POST['product_id']) ? intval($_POST['product_id']) : 0;

if ($product_id <= 0) {
    echo json_encode(['status' => 'error', 'message' => 'Invalid product.']);
    exit;
}

$check = $conn->query("SELECT id FROM wishlists WHERE user_id = $user_id AND product_id = $product_id");

if ($check && $check->num_rows > 0) {
    $conn->query("DELETE FROM wishlists WHERE user_id = $user_id AND product_id = $product_id");
    echo json_encode(['status' => 'removed', 'message' => 'Removed from wishlist.']);
} else {
    $conn->query("INSERT INTO wishlists (user_id, product_id) VALUES ($user_id, $product_id)");
    echo json_encode(['status' => 'added', 'message' => 'Added to wishlist!']);
}

$conn->close();
?>