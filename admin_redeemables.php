<?php
session_start();
include 'db_connect.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header("Location: login.html");
    exit;
}

// Add new redeem item
if (isset($_POST['add_redeem'])) {
    $name = trim($_POST['name']);
    $desc = trim($_POST['description']);
    $cost = intval($_POST['points_cost']);
    
    $img = 'Screenshot_20260304_232812_com_tayasui_sketches_MainActivity-removebg-preview.png';
    if (isset($_FILES['image']) && $_FILES['image']['error'] == 0) {
        $uploadDir = 'uploads/rewards/';
        if (!is_dir($uploadDir)) mkdir($uploadDir, 0777, true);
        $ext = strtolower(pathinfo($_FILES['image']['name'], PATHINFO_EXTENSION));
        $filename = uniqid('reward_') . '.' . $ext;
        if (move_uploaded_file($_FILES['image']['tmp_name'], $uploadDir . $filename)) {
            $img = $uploadDir . $filename;
        }
    }
    
    $stmt = $conn->prepare("INSERT INTO redeem_items (name, description, points_cost, image_path) VALUES (?, ?, ?, ?)");
    $stmt->bind_param("ssis", $name, $desc, $cost, $img);
    $stmt->execute();
    header("Location: admin_redeemables.php");
    exit;
}

$items = $conn->query("SELECT * FROM redeem_items ORDER BY points_cost ASC");
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Manage Redeemables - Kylyn Café</title>
    <link href='https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css' rel='stylesheet'>
    <link rel="stylesheet" href="admin.css">
    <style>
        .container { padding: 30px; max-width: 1000px; margin: auto; }
        .card { background: #fff; padding: 20px; border-radius: 12px; box-shadow: 0 4px 10px rgba(0,0,0,0.05); margin-bottom: 20px; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 12px; text-align: left; border-bottom: 1px solid #eee; }
        .form-group { margin-bottom: 15px; }
        .form-group label { display: block; font-weight: 600; margin-bottom: 5px; }
        .form-group input, .form-group textarea { width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 6px; }
        .btn { background: #CEB180; color: #fff; padding: 10px 20px; border: none; border-radius: 6px; cursor: pointer; }
    </style>
</head>
<body>
    <div class="container">
        <h1>Manage Redeemable Items</h1>
        
        <div class="card">
            <h3>Add New Reward</h3>
            <form method="POST" enctype="multipart/form-data">
                <div class="form-group">
                    <label>Reward Name</label>
                    <input type="text" name="name" required>
                </div>
                <div class="form-group">
                    <label>Description</label>
                    <textarea name="description" rows="2"></textarea>
                </div>
                <div class="form-group">
                    <label>Points Cost</label>
                    <input type="number" name="points_cost" required>
                </div>
                <div class="form-group">
                    <label>Image</label>
                    <input type="file" name="image" accept="image/*">
                </div>
                <button type="submit" name="add_redeem" class="btn">Add Reward</button>
            </form>
        </div>

        <div class="card">
            <h3>Existing Rewards</h3>
            <table>
                <thead>
                    <tr>
                        <th>Image</th>
                        <th>Name</th>
                        <th>Points Cost</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php while($row = $items->fetch_assoc()): ?>
                    <tr>
                        <td><img src="<?= $row['image_path'] ?>" width="50" style="border-radius:5px;"></td>
                        <td><?= htmlspecialchars($row['name']) ?></td>
                        <td><?= $row['points_cost'] ?> pts</td>
                        <td><?= $row['is_active'] ? 'Active' : 'Inactive' ?></td>
                    </tr>
                    <?php endwhile; ?>
                </tbody>
            </table>
        </div>
    </div>
</body>
</html>