<?php
session_start();
include 'db_connect.php';
require_once 'chat_helper.php';
require_once 'rider_helper.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'rider') {
    header("Location: login.html");
    exit;
}

$rider_id = intval($_SESSION['user_id'] ?? 0);

// KUNIN ANG PANGALAN AT PROFILE PIC
$meQ = $conn->query("SELECT username, profile_pic FROM users WHERE id = $rider_id");
$me = $meQ ? $meQ->fetch_assoc() : null;
$username = $me['username'] ?? ($_SESSION['username'] ?? 'Rider');
$riderPic = $me['profile_pic'] ?? null;

ensure_rider_tables($conn);
backfill_active($conn);
rider_seen($conn, $rider_id);
auto_assign($conn);

// ===================== NGAYONG ARAW LANG =====================
$today = today_cond();
$assignedToday = (int)$conn->query("SELECT COUNT(*) c FROM orders o WHERE o.rider_id = $rider_id AND $today")->fetch_assoc()['c'];
$deliveredToday = (int)$conn->query("SELECT COUNT(*) c FROM orders o WHERE o.rider_id = $rider_id AND o.status IN ('delivered','completed') AND $today")->fetch_assoc()['c'];
$collectedToday = (float)$conn->query("SELECT COALESCE(SUM(collected_amount),0) s FROM rider_deliveries WHERE rider_id = $rider_id AND DATE(delivered_at) = CURDATE()")->fetch_assoc()['s'];
// Kasama ang mga hindi pa na-remit kahit galing sa nakaraang araw
$toRemit = (float)$conn->query("SELECT COALESCE(SUM(collected_amount),0) s FROM rider_deliveries WHERE rider_id = $rider_id AND remit_status = 'pending'")->fetch_assoc()['s'];

// Maikling listahan ng items ng isang order
function rider_items($conn, $orderId) {
    $res = $conn->query("SELECT product_name, quantity FROM order_items WHERE order_id = " . intval($orderId));
    $list = [];
    if ($res) while ($i = $res->fetch_assoc()) $list[] = $i['quantity'] . "x " . $i['product_name'];
    return implode(", ", $list);
}

function payment_info($method) {
    if ($method === 'GCash')  return ['gcash', 'GCash (Paid)'];
    if ($method === 'Redeem') return ['redeem', 'Points Redeemed'];
    return ['cod', 'COD'];
}

$active = $conn->query("SELECT o.*, u.username FROM orders o JOIN users u ON o.customer_id = u.id WHERE o.status = 'out_for_delivery' AND o.rider_id = $rider_id ORDER BY o.created_at ASC");
$activeCount = $active ? $active->num_rows : 0;
$activeSig = $conn->query("SELECT COALESCE(GROUP_CONCAT(id ORDER BY id),'') g FROM orders WHERE rider_id = $rider_id AND status = 'out_for_delivery'")->fetch_assoc()['g'];

$history = $conn->query("SELECT o.order_code, o.total, o.payment_method, u.username, d.delivered_at, d.collected_amount, d.remit_status, d.received_amount
    FROM orders o JOIN users u ON o.customer_id = u.id LEFT JOIN rider_deliveries d ON d.order_id = o.id
    WHERE o.rider_id = $rider_id AND o.status IN ('delivered','completed') AND $today ORDER BY COALESCE(d.delivered_at, o.created_at) DESC");
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Rider Dashboard - Kylyn Café</title>
    <link href='https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css' rel='stylesheet'>
    <link rel="stylesheet" href="admin.css">
    <link rel="stylesheet" href="notification.css">
    <style>
        /* ===== SIDEBAR (kapareho ng admin / employee) ===== */
        .sidebar-brand { color: rgb(255, 250, 160); display: flex; align-items: center; gap: 10px; }
        .sidebar-brand span { color: #CEB180; }
        .sidebar-brand img { width: 35px; height: 35px; object-fit: contain; }
        button.logout-link { background: transparent; border: none; width: 100%; text-align: left; cursor: pointer; font-family: inherit; font-size: 14px; font-weight: 500; display: flex; align-items: center; gap: 12px; padding: 12px 25px; color: #ff7675; transition: all 0.3s ease; border-left: 3px solid transparent; margin-top: 20px; }
        button.logout-link:hover { background: rgba(255,118,117,0.1); color: #fff; border-left-color: #ff7675; transform: translateX(5px); }
        button.logout-link i { font-size: 20px; transition: all 0.3s ease; }
        button.logout-link:hover i { transform: scale(1.2) rotate(-10deg); color: #ff7675; }

        /* ===== TOPBAR ===== */
        .topbar-right { display: flex; align-items: center; gap: 12px; }
        .online-pill { display: inline-flex; align-items: center; gap: 6px; background: #e8f8f5; color: #00a383; font-size: 12px; font-weight: 700; padding: 8px 14px; border-radius: 30px; white-space: nowrap; }
        .online-pill i { font-size: 10px; color: #00b894; animation: pulse 1.6s infinite; }
        @keyframes pulse { 0%,100% { opacity: 1; } 50% { opacity: .35; } }
        .btn-refresh { background: #CEB180; color: #fff; border: none; padding: 10px 18px; border-radius: 30px; cursor: pointer; font-weight: 700; font-family: inherit; font-size: 13px; display: inline-flex; align-items: center; gap: 5px; white-space: nowrap; transition: .3s; }
        .btn-refresh:hover { background: #b89d6f; }
        .topbar-profile { text-decoration: none; cursor: pointer; display: flex; align-items: center; gap: 10px; background: #fff; padding: 5px 15px 5px 20px; border-radius: 30px; box-shadow: 0 2px 10px rgba(0,0,0,0.05); transition: 0.3s; }
        .topbar-profile:hover { transform: translateY(-2px); box-shadow: 0 4px 15px rgba(0,0,0,0.1); }
        .topbar-profile span { font-weight: 600; color: #161515; }
        .topbar-pic { width: 35px; height: 35px; border-radius: 50%; object-fit: cover; border: 2px solid #CEB180; }

        /* ===== STATS ===== */
        .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 20px; margin-bottom: 25px; }
        .stat-card { background: #fff; border-radius: 15px; padding: 20px; display: flex; align-items: center; gap: 15px; box-shadow: 0 4px 15px rgba(0,0,0,0.03); }
        .stat-icon { width: 50px; height: 50px; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 24px; flex-shrink: 0; }
        .stat-icon.pickups { background: #fff4e5; color: #f39c12; }
        .stat-icon.delivered { background: #e8f8f5; color: #00b894; }
        .stat-icon.active { background: #fdf0e6; color: #d35400; }
        .stat-icon.rating { background: #e3f2fd; color: #0984e3; }
        .stat-data { min-width: 0; flex: 1; }
        .stat-data span { font-size: 13px; color: #777; }
        .stat-data h2 { font-size: 26px; margin: 4px 0 0; color: #161515; font-variant-numeric: tabular-nums; }
        .stat-sub { display: block; font-size: 11px; color: #999; margin-top: 2px; }

        /* ===== PERIOD DROPDOWN (kapareho ng admin dashboard) ===== */
        .period-bar { display: flex; align-items: center; justify-content: flex-end; gap: 10px; margin-bottom: 14px; }
        .period-label { font-size: 13px; font-weight: 600; color: #777; display: inline-flex; align-items: center; gap: 5px; }
        .period-select { padding: 8px 16px; border: 1px solid #e5ddd0; border-radius: 20px; background: #fff; font-family: inherit; font-size: 13px; font-weight: 600; color: #8a6d3b; cursor: pointer; outline: none; }
        .period-select:hover, .period-select:focus { border-color: #CEB180; }

        /* ===== LAYOUT ===== */
        .rider-grid { display: grid; grid-template-columns: 1.4fr 1fr; gap: 25px; align-items: start; }
        .rider-grid > .card { min-width: 0; }
        .card-title { display: flex; align-items: center; justify-content: space-between; gap: 10px; margin: 0 0 18px; padding-bottom: 14px; border-bottom: 1px solid #f2f2f2; }
        .card-title h3 { display: flex; align-items: center; gap: 8px; margin: 0; font-size: 17px; color: #161515; }
        .card-title h3 i { color: #CEB180; font-size: 22px; }
        .count-pill { background: #f5efe2; color: #8a6d3b; font-size: 12px; font-weight: 700; padding: 3px 12px; border-radius: 20px; }
        .count-pill.alert { background: #e74c3c; color: #fff; }

        /* ===== ORDER CARDS ===== */
        .order-card { border: 1px solid #e5ddd0; border-radius: 14px; padding: 18px; margin-bottom: 15px; background: #fafafa; box-shadow: 0 2px 8px rgba(0,0,0,0.02); }
        .order-card.active-card { background: #fffdf8; border-color: #CEB180; }
        .order-head { display: flex; justify-content: space-between; align-items: center; gap: 10px; margin-bottom: 14px; flex-wrap: wrap; }
        .order-id { font-size: 14px; font-weight: 700; color: #CEB180; word-break: break-all; }
        .tag { padding: 4px 12px; border-radius: 20px; font-size: 11px; font-weight: 700; white-space: nowrap; }
        .tag.ready { background: #e8f8f5; color: #00a383; }
        .tag.progress { background: #e3f2fd; color: #0984e3; }
        .payment-badge { padding: 4px 10px; border-radius: 20px; font-size: 11px; font-weight: 700; white-space: nowrap; }
        .payment-badge.cod { background: #fff3cd; color: #856404; }
        .payment-badge.gcash { background: #e3f2fd; color: #007bff; }
        .payment-badge.redeem { background: #f3e8ff; color: #8e44ad; }
        .head-tags { display: flex; gap: 6px; flex-wrap: wrap; }

        .order-body { display: flex; flex-direction: column; gap: 8px; margin-bottom: 16px; }
        .order-body div { font-size: 13px; color: #555; display: flex; align-items: flex-start; gap: 8px; word-break: break-word; }
        .order-body div i { color: #999; font-size: 17px; flex-shrink: 0; }
        .order-body strong { color: #333; font-weight: 600; }
        .order-body .collect { background: #fff3cd; color: #856404; padding: 8px 12px; border-radius: 8px; font-weight: 700; }
        .order-body .collect i { color: #856404; }
        .order-body a.tel { color: inherit; text-decoration: none; font-weight: 600; }
        .order-body a.tel:hover { color: #CEB180; }

        .btn-block { width: 100%; box-sizing: border-box; padding: 12px; border: none; border-radius: 10px; font-weight: 700; font-size: 14px; font-family: inherit; cursor: pointer; display: flex; align-items: center; justify-content: center; gap: 8px; transition: 0.3s; text-decoration: none; color: #fff; }
        .btn-block i { font-size: 19px; }
        .btn-pickup { background: #27ae60; }
        .btn-pickup:hover { background: #1e8e4e; transform: translateY(-1px); }
        .btn-map { background: #0984e3; margin-bottom: 10px; }
        .btn-map:hover { background: #0770c0; transform: translateY(-1px); }
        .btn-done { background: #161515; }
        .btn-done:hover { background: #CEB180; transform: translateY(-1px); }
        .btn-block:disabled, .btn-block.is-busy { opacity: .7; cursor: not-allowed; pointer-events: none; }

        .btn-message { width: 100%; box-sizing: border-box; margin-top: 10px; padding: 11px; background: #fff; color: #161515; border: 1.5px solid #CEB180; border-radius: 10px; font-weight: 600; font-size: 14px; display: flex; align-items: center; justify-content: center; gap: 8px; text-decoration: none; transition: 0.3s; }
        .btn-message i { font-size: 18px; color: #CEB180; transition: 0.3s; }
        .btn-message:hover { background: #CEB180; color: #fff; }
        .btn-message:hover i { color: #fff; }

        .empty { text-align: center; color: #999; padding: 34px 10px; }
        .empty i { display: block; font-size: 44px; color: #e0d6c2; margin-bottom: 8px; }

        /* ===== MOBILE HEADER & DRAWER ===== */
        .mobile-header { display: none; background: #161515; padding: 12px 16px; justify-content: space-between; align-items: center; position: fixed; top: 0; left: 0; width: 100%; box-sizing: border-box; z-index: 1001; box-shadow: 0 2px 10px rgba(0,0,0,0.3); }
        .mobile-header .logo { color: rgb(255,250,160); font-size: 20px; font-weight: 700; display: flex; align-items: center; gap: 10px; text-decoration: none; }
        .mobile-header .logo {
            margin-right: 110px;
        }
        .mobile-header .logo span { color: #CEB180; }
        .mobile-header .logo img { width: 30px; height: 30px; object-fit: contain; }
        .mobile-menu-btn { background: #2a2a2a; border: 1px solid #444; border-radius: 8px; color: #CEB180; font-size: 24px; cursor: pointer; padding: 5px 10px; display: flex; align-items: center; justify-content: center; }
        .sidebar-overlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.6); z-index: 1999; backdrop-filter: blur(2px); }
        .sidebar-overlay.active { display: block; }
        body.no-scroll { overflow: hidden; }

        @media (max-width: 1000px) {
            .rider-grid { grid-template-columns: 1fr; }
            .active-col { order: -1; }
        }

        @media (max-width: 768px) {
            .sidebar { position: fixed !important; top: 0 !important; left: 0 !important; width: 260px !important; max-width: 82vw !important; height: 100vh !important; height: 100dvh !important; overflow-y: auto !important; overflow-x: hidden !important; padding-bottom: 30px !important; box-sizing: border-box; transform: translateX(-100%); transition: transform 0.3s ease; z-index: 2000 !important; -webkit-overflow-scrolling: touch; }
            .sidebar.active { transform: translateX(0); box-shadow: 4px 0 25px rgba(0,0,0,0.4); }
            .sidebar-brand { font-size: 22px !important; justify-content: flex-start !important; padding: 22px 25px !important; }
            .sidebar-brand span { display: inline !important; }
            .sidebar-menu { padding: 0 0 20px !important; }
            .sidebar-menu a { font-size: 14px !important; justify-content: flex-start !important; text-align: left !important; padding: 12px 25px !important; gap: 12px !important; }
            .sidebar-menu a i { font-size: 20px !important; margin: 0 !important; }
            .menu-label { display: block !important; font-size: 11px !important; text-align: left !important; padding: 0 25px !important; }
            button.logout-link { padding: 12px 25px !important; }

            .mobile-header { display: flex; }
            .main-content { margin-left: 0 !important; padding: 15px !important; padding-top: 80px !important; width: 100% !important; box-sizing: border-box; overflow-x: hidden; }

            .topbar { flex-direction: column !important; align-items: flex-start !important; gap: 12px; }
            .topbar-left h1 { font-size: 22px; }
            .topbar-left p { font-size: 13px; }
            .topbar-right { width: 100%; justify-content: space-between; flex-wrap: wrap; }
            .topbar-profile { padding: 5px 12px 5px 15px; min-width: 0; }
            .topbar-profile span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 110px; }

            .stats-grid { grid-template-columns: 1fr 1fr; gap: 12px; margin-bottom: 20px; }
            .stat-card { padding: 14px; gap: 10px; flex-direction: column; align-items: flex-start; }
            .stat-icon { width: 42px; height: 42px; font-size: 20px; }
            .stat-data h2 { font-size: 22px; }
            .stat-data span { font-size: 12px; }
            .period-bar { justify-content: space-between; }
            .period-select { font-size: 16px; }

            .card { padding: 15px !important; }
            .order-card { padding: 15px; }
        }
    </style>
</head>
<body>

    <!-- MOBILE HEADER (Hamburger Menu) -->
    <div class="mobile-header">
        <button class="mobile-menu-btn" onclick="toggleSidebar()" aria-label="Toggle menu"><i class='bx bx-menu'></i></button>
        <a href="rider_dashboard.php" class="logo">
            <img src="./logo.png" alt="Kylyn Logo">
            Kylyn<span>Cafe</span>
        </a>
    </div>
    <div class="sidebar-overlay" id="sidebarOverlay" onclick="toggleSidebar()"></div>

    <aside class="sidebar" id="sidebar">
        <div class="sidebar-brand">
            <img src="./logo.png" alt="Kylyn Logo">
            Kylyn<span>Cafe</span>
        </div>
        <div class="sidebar-menu">
            <div class="menu-label">MAIN MENU</div>
            <a href="rider_dashboard.php" class="active"><i class='bx bxs-dashboard'></i> Dashboard</a>
            <a href="rider_activity.php"><i class='bx bx-history'></i> Activity Log</a>
            <a href="messages.php" id="nav-messages"><i class='bx bx-message-dots'></i> Messages <span id="sidebar-msg-badge" style="display:none; background:#e74c3c; color:#fff; font-size:11px; padding:2px 6px; border-radius:10px; margin-left:auto;"></span></a>

            <div class="menu-label" style="margin-top: 20px;">ACCOUNT</div>
            <a href="rider_profile.php"><i class='bx bx-user-circle'></i> My Profile</a>

            <button type="button" onclick="confirmLogout()" class="logout-link"><i class='bx bx-log-out'></i> Logout</button>
        </div>
    </aside>

    <main class="main-content">
        <header class="topbar">
            <div class="topbar-left">
                <h1>Rider Dashboard</h1>
                <p>Ride safe, <strong><?= htmlspecialchars($username) ?>!</strong></p>
            </div>
            <div class="topbar-right">
                <span class="online-pill"><i class='bx bxs-circle'></i> Online</span>
                <button type="button" class="btn-refresh" onclick="window.location.reload()"><i class='bx bx-refresh'></i> Refresh</button>
                <a href="rider_profile.php" class="topbar-profile">
                    <span><?= htmlspecialchars($username) ?></span>
                    <?php if ($riderPic): ?>
                        <img src="<?= htmlspecialchars($riderPic) ?>" alt="Profile" class="topbar-pic">
                    <?php else: ?>
                        <i class='bx bx-user-circle' style="font-size: 32px; color: #CEB180;"></i>
                    <?php endif; ?>
                </a>
            </div>
        </header>

        <!-- STATS (TODAY) -->
        <section class="stats-grid">
            <div class="stat-card">
                <div class="stat-icon pickups"><i class='bx bx-package'></i></div>
                <div class="stat-data"><span>Assigned Today</span><h2><?= $assignedToday ?></h2></div>
            </div>
            <div class="stat-card">
                <div class="stat-icon delivered"><i class='bx bx-check-double'></i></div>
                <div class="stat-data"><span>Delivered Today</span><h2><?= $deliveredToday ?></h2></div>
            </div>
            <div class="stat-card">
                <div class="stat-icon rating"><i class='bx bx-money'></i></div>
                <div class="stat-data"><span>Collected Today</span><h2>₱<?= number_format($collectedToday, 2) ?></h2></div>
            </div>
            <div class="stat-card">
                <div class="stat-icon active"><i class='bx bx-wallet'></i></div>
                <div class="stat-data"><span>To be remitted</span><h2>₱<?= number_format($toRemit, 2) ?></h2></div>
            </div>
        </section>

        <div class="rider-grid">
            <!-- MY ACTIVE DELIVERY -->
            <section class="card active-col">
                <div class="card-title">
                    <h3><i class='bx bx-cycling'></i> My Active Delivery</h3>
                    <span class="count-pill"><?= $activeCount ?></span>
                </div>
                <?php if ($activeCount > 0): while ($row = $active->fetch_assoc()):
                    list($payClass, $payText) = payment_info($row['payment_method'] ?? 'COD');
                    $items = rider_items($conn, $row['id']);
                    $phone = $row['phone'] ?? '';
                ?>
                <div class="order-card active-card">
                    <div class="order-head">
                        <span class="order-id"><?= htmlspecialchars($row['order_code']) ?></span>
                        <div class="head-tags">
                            <span class="payment-badge <?= $payClass ?>"><?= $payText ?></span>
                            <span class="tag progress">In Progress</span>
                        </div>
                    </div>
                    <div class="order-body">
                        <div><i class='bx bx-map'></i> <span><strong><?= htmlspecialchars($row['delivery_address'] ?? 'N/A') ?></strong></span></div>
                        <div><i class='bx bx-user'></i> <span><?= htmlspecialchars($row['username']) ?></span></div>
                        <div><i class='bx bx-phone'></i>
                            <span><?php if ($phone !== ''): ?><a class="tel" href="tel:<?= htmlspecialchars($phone) ?>"><?= htmlspecialchars($phone) ?></a><?php else: ?>N/A<?php endif; ?></span>
                        </div>
                        <?php if ($items !== ''): ?><div><i class='bx bx-coffee-togo'></i> <span><?= htmlspecialchars($items) ?></span></div><?php endif; ?>
                        <?php if ($payClass === 'cod'): ?>
                            <div class="collect"><i class='bx bx-money'></i> <span>Collect from customer: ₱<?= number_format($row['total'] ?? 0, 2) ?></span></div>
                        <?php endif; ?>
                    </div>
                    <a href="rider_active_map.php?id=<?= intval($row['id']) ?>" class="btn-block btn-map"><i class='bx bx-map'></i> Open Map / Deliver</a>
                    <a href="rider_deliver.php?id=<?= intval($row['id']) ?>" class="btn-block btn-done"><i class='bx bx-check-double'></i> Delivered</a>
                    <a href="messages.php?user=<?= intval($row['customer_id']) ?>&amp;order=<?= urlencode($row['order_code']) ?>" class="btn-message"><i class='bx bx-message-dots'></i> Message Customer</a>
                </div>
                <?php endwhile; else: ?>
                    <div class="empty"><i class='bx bx-cycling'></i>No active delivery. Keep this page open, you will automatically receive an order.</div>
                <?php endif; ?>
            </section>

            <!-- DELIVERY HISTORY (TODAY) -->
            <section class="card">
                <div class="card-title"><h3><i class='bx bx-history'></i> Delivery History (Today)</h3><span class="count-pill"><?= $history->num_rows ?></span></div>
                <?php if ($history->num_rows > 0): while ($x = $history->fetch_assoc()):
                    list($payClass, $payText) = payment_info($x['payment_method'] ?? 'COD');
                    $rs = $x['remit_status'] ?? 'none';
                    $remitText = ['pending' => 'Not yet remitted', 'confirmed' => 'Remit confirmed', 'short' => 'Kulang ang remit'][$rs] ?? '';
                ?>
                <div class="order-card">
                    <div class="order-head"><span class="order-id"><?= htmlspecialchars($x['order_code']) ?></span><span class="payment-badge <?= $payClass ?>"><?= $payText ?></span></div>
                    <div class="order-body" style="margin-bottom:0">
                        <div><i class='bx bx-user'></i> <span><?= htmlspecialchars($x['username']) ?><?= !empty($x['delivered_at']) ? ' • ' . date('h:i A', strtotime($x['delivered_at'])) : '' ?></span></div>
                        <div><i class='bx bx-money'></i> <span>Order: <strong>₱<?= number_format($x['total'], 2) ?></strong><?php if ($remitText !== ''): ?> • Collected: <strong>₱<?= number_format($x['collected_amount'], 2) ?></strong><?php endif; ?></span></div>
                        <?php if ($remitText !== ''): ?><div><i class='bx bx-transfer'></i> <span><strong><?= $remitText ?></strong></span></div><?php endif; ?>
                    </div>
                </div>
                <?php endwhile; else: ?>
                    <div class="empty"><i class='bx bx-history'></i>You haven't made any deliveries today.</div>
                <?php endif; ?>
            </section>

        </div>
    </main>

    <script src="notification.js"></script>
    <script>
        // ===== MOBILE SIDEBAR =====
        function toggleSidebar() {
            const open = document.getElementById('sidebar').classList.toggle('active');
            document.getElementById('sidebarOverlay').classList.toggle('active', open);
            document.body.classList.toggle('no-scroll', open);
        }
        function closeSidebar() {
            document.getElementById('sidebar').classList.remove('active');
            document.getElementById('sidebarOverlay').classList.remove('active');
            document.body.classList.remove('no-scroll');
        }
        document.querySelectorAll('#sidebar a').forEach(a => a.addEventListener('click', closeSidebar));
        document.addEventListener('keydown', e => { if (e.key === 'Escape') closeSidebar(); });
        window.addEventListener('resize', () => { if (window.innerWidth > 768) closeSidebar(); });
        if (typeof confirmLogout !== 'function') {
            window.confirmLogout = function () { if (confirm('Are you sure you want to log out?')) window.location.href = 'logout.php'; };
        }

        // ===== AUTO ASSIGN: online habang bukas ang page; reload kapag may bagong order =====
        const ACTIVE = <?= json_encode((string)$activeSig) ?>;
        function ping() {
            fetch('rider_ping.php', { cache: 'no-store' }).then(r => r.json())
                .then(d => { if (d.ok && d.active !== ACTIVE) window.location.href = 'rider_dashboard.php'; })
                .catch(() => {});
        }
        setInterval(ping, 10000);
        document.addEventListener('visibilitychange', () => { if (!document.hidden) ping(); });

        // ===== SIDEBAR MESSAGE BADGE =====
        function checkSidebarNotif() {
            fetch('get_unread_count.php').then(res => res.json()).then(data => {
                const badge = document.getElementById('sidebar-msg-badge');
                if (badge) {
                    if (data.total > 0) { badge.textContent = data.total; badge.style.display = 'inline-block'; }
                    else { badge.style.display = 'none'; }
                }
            }).catch(() => {});
        }
        checkSidebarNotif();
        setInterval(checkSidebarNotif, 5000);
    </script>
</body>
</html>