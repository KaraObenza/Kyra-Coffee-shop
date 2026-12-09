<?php
session_start();
include 'db_connect.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'employee') {
    echo "<script>showNotification('error', 'Access Denied', 'Employee only.'); window.location.href='login.html';</script>";
    exit;
}

$name = trim($_POST['name'] ?? '');
$desc = trim($_POST['description'] ?? '');
$price = floatval($_POST['price'] ?? 0);
$cat_id = intval($_POST['category_id'] ?? 0);
$stock = intval($_POST['stock'] ?? 50);
$discount = floatval($_POST['discount'] ?? 0);
$promo = trim($_POST['promo'] ?? '');

if (empty($name) || $price <= 0 || $cat_id <= 0) {
    echo "<script>showNotification('warning', 'Missing Fields', 'Name, Category, and valid Price are required.');</script>";
    exit;
}

// Image Upload Logic
$image_path = null;
if (isset($_FILES['product_image']) && $_FILES['product_image']['error'] === UPLOAD_ERR_OK) {
    $uploadDir = 'uploads/';
    if (!is_dir($uploadDir)) mkdir($uploadDir, 0777, true);
    
    $fileTmpPath = $_FILES['product_image']['tmp_name'];
    $fileName = $_FILES['product_image']['name'];
    $fileExtension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
    
    $allowedExts = ['jpg', 'jpeg', 'png', 'webp'];
    if (in_array($fileExtension, $allowedExts)) {
        $newFileName = uniqid('prod_') . '.' . $fileExtension;
        $destPath = $uploadDir . $newFileName;
        
        if (move_uploaded_file($fileTmpPath, $destPath)) {
            $image_path = $destPath;
        }
    }
}

$stmt = $conn->prepare("INSERT INTO products (category_id, name, image_path, description, price, discount_percent, promo_text, stock) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
$stmt->bind_param("isssddsi", $cat_id, $name, $image_path, $desc, $price, $discount, $promo, $stock);

if ($stmt->execute()) {
    echo "<script>showNotification('success', 'Product Added!', 'The new product has been added to the menu.', { buttons: [{ text: 'OK', type: 'primary', action: () => window.location.reload() }] });</script>";
} else {
    echo "<script>showNotification('error', 'Failed', 'Could not add product.');</script>";
}

$stmt->close();
$conn->close();
?>