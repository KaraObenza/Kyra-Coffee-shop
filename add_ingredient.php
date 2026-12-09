<?php
session_start();
include 'db_connect.php';

if (!isset($_SESSION['role']) || ($_SESSION['role'] !== 'admin' && $_SESSION['role'] !== 'employee')) {
    header("Location: login.html");
    exit;
}

if (isset($_POST['add_ingredient'])) {
    $name = trim($_POST['name']);
    $unit = $_POST['unit'];
    $stock = floatval($_POST['stock']);
    
    $stmt = $conn->prepare("INSERT INTO ingredients (name, unit, stock) VALUES (?, ?, ?)");
    $stmt->bind_param("ssd", $name, $unit, $stock);
    $stmt->execute();
    
    header("Location: inventory.php");
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Add Ingredient - Kylyn Café</title>
    <link href='https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css' rel='stylesheet'>
    <link rel="stylesheet" href="admin.css">
    <style>
        .form-container { background: #fff; padding: 30px; border-radius: 12px; max-width: 500px; margin: 0 auto; box-shadow: 0 4px 20px rgba(0,0,0,0.05); }
        .form-group { margin-bottom: 15px; }
        .form-group label { display: block; font-weight: 600; margin-bottom: 5px; font-size: 14px; }
        .form-group input, .form-group select { width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 8px; font-family: inherit; }
        .btn-submit { width: 100%; padding: 12px; background: #CEB180; color: #fff; border: none; border-radius: 8px; font-weight: 700; cursor: pointer; }
    </style>
</head>
<body>
    <main class="main-content" style="display: flex; align-items: center; justify-content: center; min-height: 100vh;">
        <div class="form-container">
            <h2 style="margin-bottom: 20px; text-align: center;">Add New Ingredient</h2>
            <form method="POST">
                <div class="form-group">
                    <label>Ingredient Name</label>
                    <input type="text" name="name" placeholder="e.g. Matcha Powder, Small Cup, Pearl" required>
                </div>
                <div class="form-group">
                    <label>Unit</label>
                    <!-- 🔧 IDINAGDAG NA ANG CC AT IBA PA -->
                    <select name="unit" required>
                        <option value="">-- Select Unit --</option>
                        <option value="grams">Grams (g)</option>
                        <option value="kilos">Kilos (kg)</option>
                        <option value="pcs">Pieces (pcs)</option>
                        <option value="cc">Cubic Centimeters (cc)</option>
                        <option value="ml">Milliliters (ml)</option>
                        <option value="liters">Liters (L)</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>Initial Stock</label>
                    <input type="number" step="0.01" name="stock" placeholder="e.g. 1000" required>
                </div>
                <button type="submit" name="add_ingredient" class="btn-submit">Save Ingredient</button>
                <a href="inventory.php" style="display: block; text-align: center; margin-top: 15px; color: #777; text-decoration: none;">Cancel</a>
            </form>
        </div>
    </main>
</body>
</html>