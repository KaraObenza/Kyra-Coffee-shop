<?php
header('Content-Type: application/json');
include 'db_connect.php';

$category = trim($_GET['category'] ?? '');

if (!empty($category) && strtolower($category) !== 'all') {
    // Case-insensitive match
    $stmt = $conn->prepare("SELECT id FROM categories WHERE LOWER(TRIM(name)) = LOWER(TRIM(?))");
    $stmt->bind_param("s", $category);
    $stmt->execute();
    $cat = $stmt->get_result()->fetch_assoc();

    if ($cat) {
        $cat_id = (int)$cat['id'];
        $stmt2 = $conn->prepare("SELECT * FROM addons WHERE is_available = 1 AND (category_id = ? OR category_id IS NULL)");
        $stmt2->bind_param("i", $cat_id);
    } else {
        $stmt2 = $conn->prepare("SELECT * FROM addons WHERE is_available = 1 AND category_id IS NULL");
    }
} else {
    $stmt2 = $conn->prepare("SELECT * FROM addons WHERE is_available = 1");
}

$stmt2->execute();
$result = $stmt2->get_result();

$addons = [];
while ($row = $result->fetch_assoc()) {
    $addons[] = [
        'id'    => (int)$row['id'],
        'name'  => $row['name'],
        'price' => (float)$row['price']
    ];
}

echo json_encode($addons);
$conn->close();