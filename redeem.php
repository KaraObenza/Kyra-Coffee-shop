<?php
session_start();
include 'db_connect.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'customer') {
    header("Location: login.html");
    exit;
}

$user_id = $_SESSION['user_id'] ?? 0;

// Kunin points ng user
$userQuery = $conn->query("SELECT points FROM users WHERE id = $user_id");
$user = $userQuery->fetch_assoc();
$points = intval($user['points'] ?? 0);

// Kunin ang mga redeemable items
$items = [];
$res = $conn->query("SELECT * FROM redeem_items WHERE is_active = 1");
while($row = $res->fetch_assoc()) { $items[] = $row; }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Redeem Rewards - Kylyn Café</title>
    <link href='https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css' rel='stylesheet'>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="notification.css">
    <style>
        @import url('https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700&display=swap');
        :root { --main-color: #CEB180; --yellow: yellow; --dark: #161515; --bg: #f5f5f5; --text: #333; --gray: #777; }
        * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Outfit', sans-serif; }
        body { background: var(--bg); color: var(--text); }
        html { font-size: 62.5%; }

        /* HEADER */
        header.cust-header {
            background: var(--dark); padding: 2rem 9%; display: flex; align-items: center; justify-content: space-between; position: sticky; top: 0; z-index: 1000; box-shadow: 0 .5rem 1rem rgba(0,0,0,0.5);
        }
        header.cust-header .logo { font-size: 3rem; font-weight: 700; color: rgb(255, 250, 160); text-decoration: none; }
        header.cust-header .logo span { color: var(--main-color); }
        .cust-nav { display: flex; align-items: center; gap: 2rem; }
        .cust-nav a { font-size: 2rem; color: var(--main-color); display: flex; align-items: center; gap: 0.5rem; text-decoration: none; }
        .cust-nav a:hover, .cust-nav a.active { color: var(--yellow); }
        .cust-actions { display: flex; align-items: center; gap: 1.5rem; }
        .cart-icon { position: relative; font-size: 2.5rem; color: var(--main-color); text-decoration: none; }
        .logout-btn { background: none; border: none; cursor: pointer; font-size: 2.5rem; color: var(--main-color); }

        /* REDEEM UI */
        .redeem-wrapper { max-width: 1000px; margin: 40px auto; padding: 0 20px; }
        .points-banner {
            background: linear-gradient(135deg, #1e1e1e, #333); color: #fff; border-radius: 15px; padding: 30px; text-align: center; margin-bottom: 40px; box-shadow: 0 10px 30px rgba(0,0,0,0.1);
        }
        .points-banner h2 { font-size: 2.5rem; color: var(--main-color); margin-bottom: 10px; }
        .points-banner h1 { font-size: 6rem; color: var(--yellow); }

        .item-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(250px, 1fr)); gap: 25px; }
        .redeem-card {
            background: #fff; border-radius: 15px; overflow: hidden; box-shadow: 0 4px 20px rgba(0,0,0,0.05); text-align: center; padding-bottom: 20px;
        }
        .redeem-card img { width: 100%; height: 200px; object-fit: contain; background: #fafafa; padding: 15px; }
        .redeem-card h3 { font-size: 1.8rem; color: #333; margin-top: 15px; }
        .redeem-card p { font-size: 1.4rem; color: #777; margin-bottom: 15px; }
        .redeem-cost { font-size: 2rem; color: #e67e22; font-weight: 700; margin-bottom: 15px; display: block; }
        .redeem-btn {
            padding: 10px 25px; border: none; border-radius: 8px; font-weight: 600; font-size: 1.4rem; cursor: pointer; transition: 0.3s;
            background: var(--main-color); color: #fff;
        }
        .redeem-btn:hover { background: #b89d6f; }
        .redeem-btn:disabled { background: #ccc; cursor: not-allowed; }

        @media (max-width: 768px) {
            .cust-nav { display: none; }
        }
    </style>
</head>
<body>

    <header class="cust-header">
        <a href="customer_dashboard.php" class="logo">Kylyn <span>Cafe</span></a>
        <div class="cust-actions">
            <a href="customer_profile.php" class="cart-icon"><i class='bx bx-arrow-back'></i></a>
        </div>
    </header>

    <div class="redeem-wrapper">
        <div class="points-banner">
            <h2>Your Points</h2>
            <h1><?= $points ?></h1>
        </div>

        <h3 style="margin-bottom:20px; font-size:2rem;">Available Rewards</h3>
        <div class="item-grid">
            <?php if(!empty($items)): ?>
                <?php foreach($items as $item): 
                    $canRedeem = $points >= $item['points_cost'];
                ?>
                    <div class="redeem-card">
                        <img src="<?= htmlspecialchars($item['image_path'] ?? 'Screenshot_20260304_232812_com_tayasui_sketches_MainActivity-removebg-preview.png') ?>" alt="">
                        <h3><?= htmlspecialchars($item['name']) ?></h3>
                        <p><?= htmlspecialchars($item['description']) ?></p>
                        <span class="redeem-cost"><i class='bx bx-medal'></i> <?= $item['points_cost'] ?> Points</span>
                        <button class="redeem-btn" onclick="confirmRedeem(<?= $item['id'] ?>, <?= $item['points_cost'] ?>)" <?= !$canRedeem ? 'disabled' : '' ?>>
                            <?= $canRedeem ? 'Redeem Now' : 'Not Enough Points' ?>
                        </button>
                    </div>
                <?php endforeach; ?>
            <?php else: ?>
                <p style="text-align:center; width:100%; color:#999;">No rewards available at the moment.</p>
            <?php endif; ?>
        </div>
    </div>

    <!-- MODAL CONFIRM REDEEM -->
    <div class="modal-overlay" id="redeemModal" style="position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(0,0,0,0.7); z-index:9999; display:none; align-items:center; justify-content:center;">
        <div style="background:#fff; padding:30px; border-radius:15px; text-align:center; max-width:400px;">
            <i class='bx bx-gift' style="font-size:50px; color:var(--main-color); margin-bottom:15px;"></i>
            <h3>Redeem Item?</h3>
            <p style="margin-bottom:20px;">Gagamitin mo ang <strong id="modalCost"></strong> points para dito.</p>
            <div style="display:flex; gap:10px; justify-content:center;">
                <button onclick="closeRedeemModal()" style="padding:10px 20px; border:none; border-radius:8px; background:#eee; cursor:pointer;">Cancel</button>
                <button onclick="proceedRedeem()" style="padding:10px 20px; border:none; border-radius:8px; background:var(--main-color); color:#fff; cursor:pointer;">Yes, Redeem</button>
            </div>
        </div>
    </div>

    <script src="notification.js"></script>
    <script>
        let redeemItemId = null;
        let redeemPointsCost = 0;

        function confirmRedeem(id, cost) {
            redeemItemId = id;
            redeemPointsCost = cost;
            document.getElementById('modalCost').textContent = cost;
            document.getElementById('redeemModal').style.display = 'flex';
        }

        function closeRedeemModal() {
            document.getElementById('redeemModal').style.display = 'none';
            redeemItemId = null;
        }

        function proceedRedeem() {
            if (!redeemItemId) return;

            const fd = new FormData();
            fd.append('redeem_item_id', redeemItemId);
            fd.append('points_cost', redeemPointsCost);

            fetch('process_redeem.php', { method: 'POST', body: fd })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    alert('Successfully redeemed! Please check your email or show this to the counter.');
                    window.location.reload();
                } else {
                    alert(data.message || 'Failed to redeem.');
                }
            })
            .catch(() => alert('Network error.'));
        }
    </script>
</body>
</html>