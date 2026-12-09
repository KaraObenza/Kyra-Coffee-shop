<?php
session_start();
include 'db_connect.php';
require_once 'chat_helper.php';
require_once 'rider_helper.php';
require_once 'remit_badge.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header("Location: login.html");
    exit;
}

$myId = $_SESSION['user_id'] ?? 0;
$userQuery = $conn->query("SELECT username, profile_pic FROM users WHERE id = $myId");
$adminData = $userQuery->fetch_assoc();
$adminName = $adminData['username'] ?? 'Admin';
$adminPic = $adminData['profile_pic'] ?? null;

// 🛵 AUTO ASSIGN at REASSIGN
ensure_rider_tables($conn);
backfill_active($conn);
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
if (isset($_POST['reassign'])) {
    $ok = hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))
        && reassign_order($conn, $_POST['order_id'] ?? 0, $_POST['new_rider'] ?? 0);
    header("Location: admin_orders.php?reassigned=" . ($ok ? 1 : 0));
    exit;
}
auto_assign($conn);

// 🔧 LOGIC PARA SA PAG-DECLINE NG ORDER
if (isset($_GET['decline_id'])) {
    $decline_id = intval($_GET['decline_id']);
    $order_res = $conn->query("SELECT customer_id, notes, payment_method FROM orders WHERE id = $decline_id");
    if ($order_res && $order_res->num_rows > 0) {
        $ord = $order_res->fetch_assoc();
        if ($ord['payment_method'] === 'Redeem') {
            $notes = $ord['notes'];
            if (preg_match('/Redeemed using (\d+) points/', $notes, $matches)) {
                $points_to_return = intval($matches[1]);
                $cust_id = intval($ord['customer_id']);
                $conn->query("UPDATE users SET points = points + $points_to_return WHERE id = $cust_id");
            }
        }
        $conn->query("UPDATE orders SET status = 'cancelled' WHERE id = $decline_id");
    }
    header("Location: admin_orders.php");
    exit;
}

// 🔧 Error galing sa pag-accept ng order (hal. kulang ang stock)
$stockError = trim($_GET['stock_error'] ?? '');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Orders - Kylyn Café</title>
    <link href='https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css' rel='stylesheet'>
    <link rel="stylesheet" href="admin.css">
    <link rel="stylesheet" href="notification.css">
    <style>
        /* =========================================
           🔧 MOBILE HEADER & SIDEBAR
           ========================================= */
           .mobile-header .logo {
            margin-right: 110px;
        }
        .mobile-header {
            display: none;
            background: #161515;
            padding: 12px 16px;
            justify-content: space-between;
            align-items: center;
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            box-sizing: border-box;
            z-index: 1001;
            box-shadow: 0 2px 10px rgba(0,0,0,0.3);
        }

        .mobile-header .logo {
            color: rgb(255, 250, 160);
            font-size: 20px;
            font-weight: 700;
            display: flex;
            align-items: center;
            gap: 10px;
            text-decoration: none;
        }
        .mobile-header .logo span { color: #CEB180; }
        .mobile-header .logo img { width: 30px; height: 30px; object-fit: contain; }

        .mobile-menu-btn {
            background: #2a2a2a;
            border: 1px solid #444;
            border-radius: 8px;
            color: #CEB180;
            font-size: 24px;
            cursor: pointer;
            padding: 5px 10px;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .sidebar-overlay {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(0,0,0,0.6);
            z-index: 1999;
            backdrop-filter: blur(2px);
        }
        .sidebar-overlay.active { display: block; }
        body.no-scroll { overflow: hidden; }

        /* =========================================
           🔧 ORIGINAL STYLES MULA SA DASHBOARD
           ========================================= */
        button.logout-link { background: transparent; border: none; width: 100%; text-align: left; cursor: pointer; font-family: inherit; font-size: 14px; font-weight: 500; display: flex; align-items: center; gap: 12px; padding: 12px 25px; color: #ff7675; transition: all 0.3s ease; border-left: 3px solid transparent; margin-top: 20px; }
        button.logout-link:hover { background: rgba(255, 118, 117, 0.1); color: #fff; border-left-color: #ff7675; transform: translateX(5px); }
        button.logout-link i { font-size: 20px; transition: all 0.3s ease; }
        button.logout-link:hover i { transform: scale(1.2) rotate(-10deg); color: #ff7675; }
        .sidebar-brand { color: rgb(255, 250, 160); display: flex; align-items: center; gap: 10px; }
        .sidebar-brand span { color: #CEB180; }
        .sidebar-brand img { width: 35px; height: 35px; object-fit: contain; }

        .topbar-profile { text-decoration: none; cursor: pointer; display: flex; align-items: center; gap: 10px; background: #fff; padding: 5px 15px 5px 20px; border-radius: 30px; box-shadow: 0 2px 10px rgba(0,0,0,0.05); transition: 0.3s; }
        .topbar-profile:hover { transform: translateY(-2px); box-shadow: 0 4px 15px rgba(0,0,0,0.1); }
        .topbar-profile span { font-weight: 600; color: #161515; }
        .topbar-pic { width: 35px; height: 35px; border-radius: 50%; object-fit: cover; border: 2px solid #CEB180; }

        /* =========================================
           🔧 ORDERS SPECIFIC STYLES
           ========================================= */
        .available-orders-box { background: #fff; border-radius: 12px; padding: 20px; margin-bottom: 40px; border: 1px solid #f0f0f0; }
        .available-title { font-size: 16px; font-weight: 700; color: #333; margin-bottom: 20px; display: flex; align-items: center; gap: 8px; border-bottom: 1px solid #f5f5f5; padding-bottom: 15px; }
        .available-title i { color: #CEB180; font-size: 20px; }

        .new-order-card { border: 1px solid #e5ddd0; border-radius: 12px; padding: 20px; margin-bottom: 15px; background: #fafafa; position: relative; box-shadow: 0 2px 8px rgba(0,0,0,0.02); }
        .new-order-card .order-header { display: flex; justify-content: space-between; align-items: center; gap: 10px; margin-bottom: 15px; }
        .new-order-card .order-id { font-size: 14px; font-weight: 700; color: #CEB180; word-break: break-all; }

        .payment-badge { padding: 4px 10px; border-radius: 20px; font-size: 11px; font-weight: 700; white-space: nowrap; }
        .payment-badge.cod { background: #e8f8f5; color: #00b894; }
        .payment-badge.gcash { background: #e3f2fd; color: #007bff; }
        .payment-badge.redeem { background: #fff3cd; color: #856404; }

        .new-order-details { display: flex; flex-direction: column; gap: 8px; margin-bottom: 20px; }
        .new-order-details div { font-size: 13px; color: #555; display: flex; align-items: flex-start; flex-wrap: wrap; gap: 8px; word-break: break-word; }
        .new-order-details div i { color: #999; font-size: 16px; flex-shrink: 0; }
        .new-order-details strong { color: #333; font-weight: 600; }

        .btn-accept-large { width: 100%; box-sizing: border-box; padding: 12px; background: green; color: #fff; border: none; border-radius: 8px; font-weight: 600; font-size: 14px; cursor: pointer; display: flex; align-items: center; justify-content: center; gap: 8px; transition: 0.3s; text-decoration: none; margin-bottom: 10px; }
        

        .btn-decline { background: #e74c3c; color: #fff; }
        .btn-decline:hover { background: #c0392b; }

        .btn-ready { background: #f39c12; color: #fff; }
        .btn-ready:hover { background: #e67e22; }

        .btn-view-receipt-small { background: #007bff; color: #fff; padding: 4px 10px; border-radius: 6px; font-size: 11px; text-decoration: none; font-weight: bold; display: inline-flex; align-items: center; gap: 4px; margin-left: 10px; }

        /* ===== MESSAGE CUSTOMER BUTTON ===== */
        .btn-message { width: 100%; box-sizing: border-box; padding: 11px; background: #fff; color: #161515; border: 1.5px solid #CEB180; border-radius: 8px; font-weight: 600; font-size: 14px; display: flex; align-items: center; justify-content: center; gap: 8px; text-decoration: none; transition: 0.3s; }
        .btn-message i { font-size: 18px; color: #CEB180; transition: 0.3s; }
        .btn-message:hover { background: #CEB180; color: #fff; }
        .btn-message:hover i { color: #fff; }

        /* ===== QUEUE TABS ===== */
        .queue-tabs { display: flex; gap: 8px; margin-bottom: 18px; overflow-x: auto; -webkit-overflow-scrolling: touch; padding-bottom: 2px; }
        .queue-tab { flex: 1; min-width: max-content; display: flex; align-items: center; justify-content: center; gap: 6px; padding: 10px 16px; background: #f5f5f5; color: #666; border: 1px solid transparent; border-radius: 10px; font-family: inherit; font-size: 13px; font-weight: 600; cursor: pointer; transition: 0.2s; white-space: nowrap; }
        .queue-tab i { font-size: 18px; }
        .queue-tab:hover:not(.active) { background: #ebebeb; }
        .queue-tab.active { background: #1a1a1a; color: #fff; }
        .queue-tab.active i { color: #CEB180; }
        .tab-count { background: rgba(0,0,0,0.12); color: inherit; font-size: 11px; font-weight: 700; padding: 2px 8px; border-radius: 10px; }
        .queue-tab.active .tab-count { background: rgba(255,255,255,0.2); }
        .tab-count.alert { background: #e74c3c; color: #fff; }
        .queue-panel { display: none; }
        .queue-panel.active { display: block; }

        /* =========================================
           🔧 RESPONSIVE (MOBILE)
           ========================================= */
        @media (max-width: 768px) {
            /* Sidebar: laging full (may text), slide-in drawer */
            .sidebar {
                position: fixed !important;
                top: 0 !important;
                left: 0 !important;
                width: 260px !important;
                max-width: 82vw !important;
                height: 100vh !important;
                height: 100dvh !important;
                overflow-y: auto !important;
                overflow-x: hidden !important;
                padding-bottom: 30px !important;
                transform: translateX(-100%);
                transition: transform 0.3s ease;
                z-index: 2000 !important;
                box-sizing: border-box;
                -webkit-overflow-scrolling: touch;
            }
            .sidebar.active { transform: translateX(0); box-shadow: 4px 0 25px rgba(0,0,0,0.4); }

            /* Ibalik ang text/labels (kung naka-collapse sa admin.css) */
            .sidebar-brand { font-size: 22px !important; justify-content: flex-start !important; padding: 22px 25px !important; }
            .sidebar-brand span { display: inline !important; }
            .sidebar-menu { padding: 0 0 20px !important; }
            .sidebar-menu a {
                font-size: 14px !important;
                justify-content: flex-start !important;
                text-align: left !important;
                padding: 12px 25px !important;
                gap: 12px !important;
            }
            .sidebar-menu a i { font-size: 20px !important; margin: 0 !important; }
            .menu-label { display: block !important; font-size: 11px !important; text-align: left !important; padding: 0 25px !important; }
            button.logout-link { padding: 12px 25px !important; }

            /* Main content */
            .main-content {
                margin-left: 0 !important;
                padding: 15px !important;
                padding-top: 80px !important;
                width: 100% !important;
                box-sizing: border-box;
                overflow-x: hidden;
            }
            .mobile-header { display: flex; }

            /* Topbar */
            .topbar { flex-direction: column !important; align-items: flex-start !important; gap: 12px; }
            .topbar-left h1 { font-size: 22px; }
            .topbar-left p { font-size: 13px; }
            .topbar-right { width: 100%; justify-content: space-between !important; gap: 10px !important; }
            .topbar-profile { padding: 5px 12px 5px 15px; min-width: 0; }
            .topbar-profile span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 110px; }

            /* Cards */
            .available-orders-box { padding: 15px; margin-bottom: 25px; }
            .new-order-card { padding: 15px; }
            .btn-view-receipt-small { margin-left: 0; }

        }

        @media (max-width: 420px) {
            .topbar-right { flex-wrap: wrap; }
            .topbar-right > button { flex: 1; justify-content: center; }
        }
    </style>
</head>
<body>

    <!-- MOBILE HEADER (Para sa Hamburger Menu) -->
    <div class="mobile-header">
         <button class="mobile-menu-btn" onclick="toggleSidebar()" aria-label="Toggle menu">
            <i class='bx bx-menu'></i>
        </button>
        <a href="admin_dashboard.php" class="logo">
            <img src="./logo.png" alt="Kylyn Logo">
            Kylyn<span>Cafe</span>
        </a>
       
    </div>

    <!-- SIDEBAR OVERLAY (Background kapag bukas ang menu) -->
    <div class="sidebar-overlay" id="sidebarOverlay" onclick="toggleSidebar()"></div>

    <!-- SIDEBAR -->
    <aside class="sidebar" id="sidebar">
        <div class="sidebar-brand">
            <img src="./logo.png" alt="Kylyn Logo">
            Kylyn<span>Cafe</span>
        </div>
        <div class="sidebar-menu">
            <div class="menu-label">MAIN MENU</div>
            <a href="admin_dashboard.php"><i class='bx bxs-dashboard'></i> Dashboard</a>
            <a href="admin_orders.php" class="active"><i class='bx bx-receipt'></i> Manage Orders</a>
            <a href="admin_order_history.php"><i class='bx bx-history'></i> Order History</a>
            <a href="admin_products.php"><i class='bx bx-package'></i> Manage Products</a>
            <a href="inventory.php"><i class='bx bx-box'></i> Inventory</a>
            <a href="admin_transactions.php"><i class='bx bx-line-chart'></i> Transactions</a>
            <?= remit_link($conn) ?>
            <a href="messages.php" id="nav-messages"><i class='bx bx-message-dots'></i> Messages <span id="sidebar-msg-badge" style="display:none; background: #e74c3c; color: #fff; font-size: 11px; padding: 2px 6px; border-radius: 10px; margin-left: auto;"></span></a>

            <div class="menu-label" style="margin-top: 20px;">MANAGEMENT</div>
            <a href="admin_staff.php"><i class='bx bx-group'></i> Staff (Employee/Rider)</a>
            <a href="admin_users.php"><i class='bx bx-user'></i> Customers</a>
            <a href="admin_archive.php"><i class='bx bx-archive'></i> Archive</a>
            <a href="admin_profile.php"><i class='bx bx-user-circle'></i> My Profile</a>

            <button type="button" onclick="confirmLogout()" class="logout-link">
                <i class='bx bx-log-out'></i> Logout
            </button>
        </div>
    </aside>

    <main class="main-content">
        <header class="topbar">
            <div class="topbar-left">
                <h1>Manage Orders</h1>
                <p>Approve, prepare, and track customer orders.</p>
            </div>

            <div class="topbar-right" style="display: flex; align-items: center; gap: 15px;">
                <button onclick="window.location.reload()" style="background: #CEB180; color: #fff; border: none; padding: 10px 20px; border-radius: 8px; cursor: pointer; font-weight: bold; display: flex; align-items: center; gap: 5px; white-space: nowrap;">
                    <i class='bx bx-refresh'></i> Refresh
                </button>
                <a href="admin_profile.php" class="topbar-profile">
                    <span><?= htmlspecialchars($adminName) ?></span>
                    <?php if($adminPic): ?>
                        <img src="<?= htmlspecialchars($adminPic) ?>" alt="Profile" class="topbar-pic">
                    <?php else: ?>
                        <i class='bx bx-user-circle' style="font-size: 32px; color: #CEB180;"></i>
                    <?php endif; ?>
                </a>
            </div>
        </header>

        <?php if (isset($_GET['reassigned'])): ?>
            <p style="padding:12px 16px; border-radius:10px; margin-bottom:15px; font-weight:600; background:<?= $_GET['reassigned'] === '1' ? '#e8f8f5' : '#fdeaea' ?>;">
                <?= $_GET['reassigned'] === '1' ? 'Nailipat na ang order sa bagong rider.' : 'Hindi nailipat. Dapat online at free ang napiling rider.' ?>
            </p>
        <?php endif; ?>

        <?php
        // 🔧 Kunin ang lahat ng live orders at i-group ayon sa status (para sa tabs)
        $queue = ['pending' => [], 'preparing' => [], 'ready' => [], 'out_for_delivery' => []];
        $freeRiders = free_riders($conn);
        $liveOrders = $conn->query("
            SELECT o.*, u.username, rd.username AS rider_name 
            FROM orders o 
            JOIN users u ON o.customer_id = u.id 
            LEFT JOIN users rd ON o.rider_id = rd.id 
            WHERE o.status IN ('pending', 'preparing', 'ready', 'out_for_delivery')
            ORDER BY o.created_at ASC
        ");
        if ($liveOrders) {
            while ($row = $liveOrders->fetch_assoc()) {
                if (isset($queue[$row['status']])) {
                    $queue[$row['status']][] = $row;
                }
            }
        }

        function renderOrderCard($conn, $o, $freeRiders) {
            $items_res = $conn->query("SELECT product_name, quantity FROM order_items WHERE order_id = " . intval($o['id']));
            $items_list = [];
            if ($items_res) {
                while ($item = $items_res->fetch_assoc()) {
                    $items_list[] = $item['quantity'] . "x " . $item['product_name'];
                }
            }
            $items_str = implode(", ", $items_list);

            $receiptHTML = '';
            if ($o['payment_method'] === 'GCash' && !empty($o['gcash_receipt'])) {
                $receiptHTML = '<a href="'.htmlspecialchars($o['gcash_receipt']).'" target="_blank" class="btn-view-receipt-small"><i class="bx bx-image"></i> View Receipt</a>';
            }

            // Reference number at binayad (galing sa resibo)
            $gc = null;
            if ($o['payment_method'] === 'GCash') {
                $t = $conn->query("SHOW TABLES LIKE 'gcash_receipts'");
                if ($t && $t->num_rows > 0) {
                    $g = $conn->query("SELECT ref_no, amount FROM gcash_receipts WHERE order_id = " . intval($o['id']));
                    $gc = $g ? $g->fetch_assoc() : null;
                }
            }

            $paymentClass = 'cod';
            $paymentText = 'COD';
            if ($o['payment_method'] === 'GCash') { $paymentClass = 'gcash'; $paymentText = 'GCash'; }
            if ($o['payment_method'] === 'Redeem') { $paymentClass = 'redeem'; $paymentText = 'Points Redeemed'; }

            $address = $o['delivery_address'] ? $o['delivery_address'] : 'N/A';
            $phone = $o['phone'] ? $o['phone'] : 'N/A';
            $notes = $o['notes'] ? $o['notes'] : '';

            $actionBtn = '';
            if ($o['status'] === 'pending') {
                // TAB: ORDERS -> Accept (lilipat sa In Process) o Decline (may styled na confirmation popup)
                $declineCode = htmlspecialchars($o['order_code'], ENT_QUOTES);
                $isRedeem = ($o['payment_method'] === 'Redeem') ? '1' : '0';
                $actionBtn = '
                    <a href="update_order_status.php?id='.intval($o['id']).'&status=preparing" class="btn-accept-large"><i class="bx bx-check"></i> Accept Order</a>
                    <a href="admin_orders.php?decline_id='.intval($o['id']).'" class="btn-accept-large btn-decline" data-code="'.$declineCode.'" data-redeem="'.$isRedeem.'" onclick="return confirmDecline(this);"><i class="bx bx-x"></i> Decline Order</a>
                ';
            } else if ($o['status'] === 'preparing') {
                // TAB: IN PROCESS -> Mark as Ready
                $actionBtn = '<a href="update_order_status.php?id='.intval($o['id']).'&status=ready" class="btn-accept-large btn-ready"><i class="bx bx-coffee-togo"></i> Mark as Ready</a>';
            } else if ($o['status'] === 'ready') {
                // TAB: READY -> hinihintay ang rider
                $actionBtn = '<div style="text-align:center; padding:10px; color:#d35400; font-weight:bold; background:#fdf0e6; border-radius:8px;"><i class="bx bx-time"></i> Waiting for free rider (auto assign)</div><div style="height:10px"></div>';
            } else if ($o['status'] === 'out_for_delivery') {
                // TAB: ON DELIVERY -> puwedeng ilipat sa ibang free na rider
                $actionBtn = '<div style="padding:10px; margin-bottom:10px; background:#e3f2fd; border-radius:8px; font-size:13px;"><i class="bx bx-cycling"></i> Rider: <strong>' . htmlspecialchars($o['rider_name'] ?? 'N/A') . '</strong></div>';
                if ($freeRiders) {
                    $opts = '';
                    foreach ($freeRiders as $fr) $opts .= '<option value="' . (int)$fr['id'] . '">' . htmlspecialchars($fr['username']) . '</option>';
                    $actionBtn .= '<form method="POST" style="display:flex; gap:8px; margin-bottom:10px;" onsubmit="return confirm(\'Ilipat ang order sa ibang rider?\')">
                        <input type="hidden" name="csrf" value="' . $_SESSION['csrf'] . '"><input type="hidden" name="order_id" value="' . (int)$o['id'] . '">
                        <select name="new_rider" style="flex:1; padding:10px; border-radius:8px; border:1px solid #ddd;">' . $opts . '</select>
                        <button type="submit" name="reassign" class="btn-ready" style="border:0; border-radius:8px; padding:10px 14px; font-weight:600; cursor:pointer;">Reassign</button></form>';
                } else {
                    $actionBtn .= '<p style="font-size:12px; color:#999; margin-bottom:10px;">Walang free na online rider para sa reassign.</p>';
                }
            }
            ?>
            <div class="new-order-card">
                <div class="order-header">
                    <span class="order-id"><?= htmlspecialchars($o['order_code']) ?></span>
                    <span class="payment-badge <?= $paymentClass ?>"><?= $paymentText ?></span>
                </div>
                <div class="new-order-details">
                    <div><i class='bx bx-map'></i> Deliver to: <strong><?= htmlspecialchars($address) ?></strong></div>
                    <div><i class='bx bx-user'></i> Customer: <strong><?= htmlspecialchars($o['username']) ?></strong></div>
                    <div><i class='bx bx-phone'></i> Contact: <strong><?= htmlspecialchars($phone) ?></strong></div>
                    <div><i class='bx bx-package'></i> Items: <strong><?= htmlspecialchars($items_str) ?></strong></div>
                    <?php if($notes): ?><div style="color:#e74c3c;"><i class='bx bx-note'></i> Notes: <strong><?= htmlspecialchars($notes) ?></strong></div><?php endif; ?>
                    <div><i class='bx bx-money'></i> Total: <strong>₱<?= number_format($o['total'], 2) ?></strong> <?= $receiptHTML ?></div>
                    <?php if ($o['payment_method'] === 'GCash'): ?>
                        <?php if ($gc): ?>
                            <div><i class='bx bx-hash'></i> GCash Ref: <strong><?= htmlspecialchars($gc['ref_no']) ?></strong></div>
                            <div><i class='bx bx-check-shield'></i> Nabasang bayad: <strong>₱<?= number_format($gc['amount'], 2) ?></strong> <span style="color:#e67e22;">(i-verify sa GCash history bago i-accept)</span></div>
                        <?php else: ?>
                            <div style="color:#e74c3c;"><i class='bx bx-error'></i> Walang nabasang reference number.</div>
                        <?php endif; ?>
                    <?php endif; ?>
                    <div><i class='bx bx-time-five'></i> Placed: <strong><?= date('M d, h:i A', strtotime($o['created_at'] ?? 'now')) ?></strong></div>
                </div>
                <?= $actionBtn ?>
                <a href="messages.php?user=<?= intval($o['customer_id']) ?>&amp;order=<?= urlencode($o['order_code']) ?>" class="btn-message"><i class='bx bx-message-dots'></i> Message Customer</a>
            </div>
            <?php
        }

        $tabs = [
            'pending'   => ['label' => 'Orders',     'icon' => 'bx-bell',          'empty' => 'No new orders right now. All caught up! ☕'],
            'preparing' => ['label' => 'In Process', 'icon' => 'bx-loader-circle', 'empty' => 'No orders in process.'],
            'ready'     => ['label' => 'Ready',      'icon' => 'bx-coffee-togo',   'empty' => 'No orders ready for delivery.'],
            'out_for_delivery' => ['label' => 'On Delivery', 'icon' => 'bx-cycling', 'empty' => 'No orders currently being delivered.'],
        ];
        ?>
        <div class="available-orders-box">
            <div class="available-title"><i class='bx bx-list-ul'></i> Live Order Queue</div>

            <div class="queue-tabs" id="queueTabs">
                <?php foreach ($tabs as $key => $t): ?>
                    <button type="button" class="queue-tab <?= $key === 'pending' ? 'active' : '' ?>" data-tab="<?= $key ?>">
                        <i class='bx <?= $t['icon'] ?>'></i> <?= $t['label'] ?>
                        <span class="tab-count <?= ($key === 'pending' && count($queue[$key]) > 0) ? 'alert' : '' ?>"><?= count($queue[$key]) ?></span>
                    </button>
                <?php endforeach; ?>
            </div>

            <div id="liveOrdersContainer">
                <?php foreach ($tabs as $key => $t): ?>
                    <div class="queue-panel <?= $key === 'pending' ? 'active' : '' ?>" id="panel-<?= $key ?>">
                        <?php if (count($queue[$key]) > 0): ?>
                            <?php foreach ($queue[$key] as $o) { renderOrderCard($conn, $o, $freeRiders); } ?>
                        <?php else: ?>
                            <p style="text-align: center; color: #999; padding: 20px;"><?= $t['empty'] ?></p>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

    </main>

    <script>
        // Toggle Sidebar at Overlay
        function toggleSidebar() {
            const sidebar = document.getElementById('sidebar');
            const overlay = document.getElementById('sidebarOverlay');
            const isOpen = sidebar.classList.toggle('active');
            overlay.classList.toggle('active', isOpen);
            document.body.classList.toggle('no-scroll', isOpen);
        }

        function closeSidebar() {
            document.getElementById('sidebar').classList.remove('active');
            document.getElementById('sidebarOverlay').classList.remove('active');
            document.body.classList.remove('no-scroll');
        }

        // Isara ang sidebar kapag may pinindot na link, Escape, o lumaki ang screen
        document.querySelectorAll('#sidebar a').forEach(a => a.addEventListener('click', closeSidebar));
        document.addEventListener('keydown', e => { if (e.key === 'Escape') closeSidebar(); });
        window.addEventListener('resize', () => { if (window.innerWidth > 768) closeSidebar(); });

        // Logout: ang styled popup ay galing sa notification.js. Native confirm lang kung wala iyon.
        if (typeof confirmLogout !== 'function') {
            window.confirmLogout = function () {
                if (confirm("Are you sure you want to log out?")) window.location.href = 'logout.php';
            };
        }

        // 🗂️ Tabs ng Live Order Queue (Orders / In Process / Ready)
        (function () {
            const tabs = document.querySelectorAll('.queue-tab');
            const panels = document.querySelectorAll('.queue-panel');
            function showTab(name) {
                tabs.forEach(t => t.classList.toggle('active', t.dataset.tab === name));
                panels.forEach(p => p.classList.toggle('active', p.id === 'panel-' + name));
                try { sessionStorage.setItem('ordersTab', name); } catch (e) {}
            }
            tabs.forEach(t => t.addEventListener('click', () => showTab(t.dataset.tab)));
            let saved = null;
            try { saved = sessionStorage.getItem('ordersTab'); } catch (e) {}
            if (saved && document.getElementById('panel-' + saved)) showTab(saved);
        })();

        // 🚫 DECLINE ORDER: styled confirmation popup (kapareho ng delete popup sa Inventory)
        function confirmDecline(el) {
            const href = el.getAttribute('href');
            const code = el.dataset.code || 'this order';
            const isRedeem = el.dataset.redeem === '1';
            const msg = 'Are you sure you want to decline order ' + code + '?' +
                (isRedeem ? ' The points used will be returned to the customer.' : ' This cannot be undone.');

            if (typeof showNotification !== 'function') {
                return confirm(msg);   // fallback
            }

            showNotification('warning', 'Decline Order', msg, {
                buttons: [
                    { text: 'Cancel', type: 'secondary', action: 'close' },
                    { text: 'Yes, Decline', type: 'primary', action: () => { window.location.href = href; } }
                ]
            });
            return false;   // pigilan ang direktang pag-click ng link
        }

    </script>
    <script src="notification.js"></script>
    <?php if ($stockError !== ''): ?>
    <script>
        // Error galing sa pag-accept ng order (hal. kulang ang stock)
        window.addEventListener('load', () => {
            if (typeof showNotification === 'function') {
                showNotification('error', 'Cannot Accept Order', <?= json_encode($stockError) ?>);
            } else {
                alert(<?= json_encode($stockError) ?>);
            }
            if (history.replaceState) history.replaceState(null, '', 'admin_orders.php');
        });
    </script>
    <?php endif; ?>
</body>
</html>