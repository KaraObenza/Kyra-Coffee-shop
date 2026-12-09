<?php
session_start();
include 'db_connect.php';
require_once 'losses_setup.php';
require_once 'remit_badge.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header("Location: login.html");
    exit;
}
ensure_losses_table($conn);

$myId = intval($_SESSION['user_id'] ?? 0);
$userQuery = $conn->query("SELECT username, profile_pic FROM users WHERE id = $myId");
$adminData = $userQuery ? $userQuery->fetch_assoc() : null;
$adminName = $adminData['username'] ?? 'Employee';
$adminPic  = $adminData['profile_pic'] ?? null;

// ===================== FILTERS =====================
$periods = ['all' => 'All Time', 'today' => 'Today', 'week' => 'This Week', 'month' => 'This Month'];
$statuses = [
    'all' => 'All', 'pending' => 'Pending', 'preparing' => 'Preparing', 'ready' => 'Ready',
    'out_for_delivery' => 'Out for Delivery', 'delivered' => 'Delivered', 'completed' => 'Completed', 'cancelled' => 'Cancelled',
];

$period = $_GET['period'] ?? 'all';
if (!isset($periods[$period])) $period = 'all';
$status = $_GET['status'] ?? 'all';
if (!isset($statuses[$status])) $status = 'all';
$search  = trim($_GET['search'] ?? '');
$page    = max(1, intval($_GET['page'] ?? 1));
$perPage = 10;

function valid_date($d) {
    $d = trim((string)$d);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) return '';
    return checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4)) ? $d : '';
}
$dateFrom = valid_date($_GET['date_from'] ?? '');
$dateTo   = valid_date($_GET['date_to'] ?? '');
if ($dateFrom !== '' && $dateTo !== '' && $dateFrom > $dateTo) { $tmp = $dateFrom; $dateFrom = $dateTo; $dateTo = $tmp; }
$useRange = ($dateFrom !== '' || $dateTo !== '');

$rangeLabel = '';
if ($dateFrom !== '' && $dateTo !== '') $rangeLabel = date('M d, Y', strtotime($dateFrom)) . ' – ' . date('M d, Y', strtotime($dateTo));
elseif ($dateFrom !== '') $rangeLabel = 'From ' . date('M d, Y', strtotime($dateFrom)) . ' onwards';
elseif ($dateTo !== '') $rangeLabel = 'Up to ' . date('M d, Y', strtotime($dateTo));

function periodCond($col, $period) {
    switch ($period) {
        case 'today': return "DATE($col) = CURDATE()";
        case 'week':  return "YEARWEEK($col, 1) = YEARWEEK(CURDATE(), 1)";
        case 'month': return "(YEAR($col) = YEAR(CURDATE()) AND MONTH($col) = MONTH(CURDATE()))";
        default:      return "1=1";
    }
}

function run($conn, $sql, $types = '', $params = []) {
    $st = $conn->prepare($sql);
    if (!$st) return null;
    if ($types !== '') $st->bind_param($types, ...$params);
    $st->execute();
    return $st->get_result();
}

$baseTypes  = '';
$baseParams = [];
if ($useRange) {
    $baseWhere = "1=1";
    if ($dateFrom !== '') { $baseWhere .= " AND o.created_at >= ?"; $baseTypes .= "s"; $baseParams[] = $dateFrom . ' 00:00:00'; }
    if ($dateTo !== '')   { $baseWhere .= " AND o.created_at < DATE_ADD(?, INTERVAL 1 DAY)"; $baseTypes .= "s"; $baseParams[] = $dateTo; }
} else {
    $baseWhere = periodCond('o.created_at', $period);
}

if ($search !== '') {
    $baseWhere .= " AND (o.order_code LIKE ? OR u.username LIKE ? OR o.payment_method LIKE ?
                    OR EXISTS (SELECT 1 FROM order_items oi WHERE oi.order_id = o.id AND oi.product_name LIKE ?))";
    $like = "%$search%";
    $baseTypes .= "ssss";
    array_push($baseParams, $like, $like, $like, $like);
}

$where  = $baseWhere;
$types  = $baseTypes;
$params = $baseParams;
if ($status !== 'all') { $where .= " AND o.status = ?"; $types .= "s"; $params[] = $status; }

// TAB COUNTS
$tabCounts = array_fill_keys(array_keys($statuses), 0);
$tcRes = run($conn,
    "SELECT o.status, COUNT(*) AS c FROM orders o LEFT JOIN users u ON o.customer_id = u.id
     WHERE $baseWhere GROUP BY o.status", $baseTypes, $baseParams);
if ($tcRes) while ($t = $tcRes->fetch_assoc()) {
    if (isset($tabCounts[$t['status']])) $tabCounts[$t['status']] = (int)$t['c'];
    $tabCounts['all'] += (int)$t['c'];
}

// TOTAL ROWS + SALES
$sumRes = run($conn,
    "SELECT COUNT(*) AS total,
            COALESCE(SUM(CASE WHEN o.status IN ('delivered','completed') THEN o.total ELSE 0 END), 0) AS sales
     FROM orders o LEFT JOIN users u ON o.customer_id = u.id WHERE $where", $types, $params);
$sum = $sumRes ? $sumRes->fetch_assoc() : ['total' => 0, 'sales' => 0];
$totalRows  = (int)$sum['total'];
$totalPages = max(1, (int)ceil($totalRows / $perPage));
if ($page > $totalPages) $page = $totalPages;
$offset = ($page - 1) * $perPage;

// 🔻 Revenue Loss ng mga order na pasok sa current filter (active records lang)
$lossRes = run($conn,
    "SELECT COALESCE(SUM(l.amount), 0) AS loss
     FROM revenue_losses l
     JOIN orders o ON l.order_id = o.id
     LEFT JOIN users u ON o.customer_id = u.id
     WHERE l.status = 'active' AND $where", $types, $params);
$lossRow = $lossRes ? $lossRes->fetch_assoc() : null;
$filterLoss = (float)($lossRow['loss'] ?? 0);

// PAGE DATA
$listRes = run($conn,
    "SELECT o.id, o.order_code, o.status, o.total, o.payment_method, o.created_at, u.username
     FROM orders o LEFT JOIN users u ON o.customer_id = u.id
     WHERE $where ORDER BY o.created_at DESC LIMIT $perPage OFFSET $offset", $types, $params);
$rows = []; $ids = [];
if ($listRes) while ($r = $listRes->fetch_assoc()) { $rows[] = $r; $ids[] = (int)$r['id']; }

$itemsMap = [];
$lossMap  = [];
if ($ids) {
    $idList = implode(',', $ids);
    $res = $conn->query("SELECT order_id, product_name, quantity FROM order_items WHERE order_id IN ($idList)");
    if ($res) while ($i = $res->fetch_assoc()) $itemsMap[$i['order_id']][] = $i['quantity'] . "x " . $i['product_name'];

    $lres = $conn->query("SELECT order_id, SUM(amount) AS amount FROM revenue_losses WHERE status = 'active' AND order_id IN ($idList) GROUP BY order_id");
    if ($lres) while ($l = $lres->fetch_assoc()) $lossMap[(int)$l['order_id']] = (float)$l['amount'];
}

$showFrom = $totalRows ? $offset + 1 : 0;
$showTo   = min($offset + $perPage, $totalRows);

function page_url($p) { $qs = $_GET; $qs['page'] = $p; return '?' . http_build_query($qs); }
function tab_url($status) {
    $qs = $_GET; unset($qs['page']);
    if ($status === 'all') unset($qs['status']); else $qs['status'] = $status;
    $q = http_build_query($qs);
    return $q ? "?$q" : '?';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Order History - Kylyn Café</title>
    <link href='https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css' rel='stylesheet'>
    <link rel="stylesheet" href="admin.css">
    <link rel="stylesheet" href="notification.css">
    <style>
        .sidebar-brand { color: rgb(255, 250, 160); display: flex; align-items: center; gap: 10px; }
        .sidebar-brand span { color: #CEB180; }
        .sidebar-brand img { width: 35px; height: 35px; object-fit: contain; }
        button.logout-link { background: transparent; border: none; width: 100%; text-align: left; cursor: pointer; font-family: inherit; font-size: 14px; font-weight: 500; display: flex; align-items: center; gap: 12px; padding: 12px 25px; color: #ff7675; transition: all 0.3s ease; border-left: 3px solid transparent; margin-top: 20px; }
        button.logout-link:hover { background: rgba(255,118,117,0.1); color: #fff; border-left-color: #ff7675; transform: translateX(5px); }
        button.logout-link i { font-size: 20px; }

        .topbar-profile { text-decoration: none; display: flex; align-items: center; gap: 10px; background: #fff; padding: 5px 15px 5px 20px; border-radius: 30px; box-shadow: 0 2px 10px rgba(0,0,0,0.05); transition: 0.3s; }
        .topbar-profile:hover { transform: translateY(-2px); box-shadow: 0 4px 15px rgba(0,0,0,0.1); }
        .topbar-profile span { font-weight: 600; color: #161515; }
        .topbar-pic { width: 35px; height: 35px; border-radius: 50%; object-fit: cover; border: 2px solid #CEB180; }

        .summary-row { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 16px; margin-bottom: 20px; }
        .sum-card { background: #fff; border-radius: 14px; padding: 16px 18px; display: flex; align-items: center; gap: 14px; box-shadow: 0 4px 15px rgba(0,0,0,0.03); }
        .sum-icon { width: 46px; height: 46px; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 22px; flex-shrink: 0; }
        .sum-icon.orders { background: #fff4e5; color: #f39c12; }
        .sum-icon.sales { background: #e8f8f5; color: #00b894; }
        .sum-icon.loss { background: #fdeaea; color: #e74c3c; }
        .sum-card span { font-size: 12px; color: #777; display: block; }
        .sum-card h2 { font-size: 22px; margin: 3px 0 0; color: #161515; }
        .sum-card h2.red { color: #e74c3c; }

        .status-tabs { display: flex; gap: 8px; margin-bottom: 14px; overflow-x: auto; padding-bottom: 4px; -webkit-overflow-scrolling: touch; scrollbar-width: none; }
        .status-tabs::-webkit-scrollbar { display: none; }
        .status-tab { display: inline-flex; align-items: center; gap: 8px; padding: 9px 16px; border-radius: 30px; background: #fff; border: 1px solid #e5ddd0; color: #8a6d3b; font-size: 13px; font-weight: 700; text-decoration: none; white-space: nowrap; transition: .2s; }
        .status-tab:hover { background: #f5efe2; }
        .status-tab .tab-count { background: #f5efe2; color: #8a6d3b; font-size: 11px; padding: 2px 8px; border-radius: 20px; min-width: 18px; text-align: center; }
        .status-tab.active { background: #161515; border-color: #161515; color: #fff; }
        .status-tab.active .tab-count { background: rgba(255,255,255,0.2); color: #fff; }

        .filter-bar { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; margin-bottom: 18px; background: #fff; padding: 14px 16px; border-radius: 14px; box-shadow: 0 4px 15px rgba(0,0,0,0.03); }
        .filter-bar select, .filter-bar input[type=text] { padding: 9px 16px; border: 1px solid #e5ddd0; border-radius: 20px; background: #fff; font-family: inherit; font-size: 13px; color: #444; outline: none; }
        .filter-bar select { font-weight: 600; color: #8a6d3b; cursor: pointer; }
        .filter-bar input[type=text] { flex: 1; min-width: 180px; }
        .filter-bar select:focus, .filter-bar input:focus { border-color: #CEB180; }
        .btn-filter { background: #CEB180; color: #fff; border: none; padding: 10px 20px; border-radius: 30px; cursor: pointer; font-weight: 700; font-family: inherit; font-size: 13px; display: inline-flex; align-items: center; gap: 5px; }
        .btn-filter:hover { background: #b89d6f; }
        .btn-reset { color: #999; font-size: 13px; text-decoration: none; font-weight: 600; }
        .btn-reset:hover { color: #CEB180; }

        .date-range { display: flex; gap: 8px; flex-wrap: wrap; }
        .date-field { display: inline-flex; align-items: center; gap: 6px; padding: 0 12px; border: 1px solid #e5ddd0; border-radius: 20px; background: #fff; cursor: pointer; }
        .date-field:focus-within { border-color: #CEB180; }
        .date-field i { color: #CEB180; font-size: 18px; }
        .date-field span { font-size: 12px; font-weight: 700; color: #8a6d3b; }
        .date-field input[type=date] { border: none !important; outline: none; background: transparent; padding: 9px 0 !important; font-family: inherit; font-size: 13px; color: #444; cursor: pointer; border-radius: 0 !important; min-width: 0; }
        .range-chip { display: inline-flex; align-items: center; gap: 8px; background: #fff4e5; color: #b9770e; border: 1px solid #f5deb3; padding: 8px 14px; border-radius: 20px; font-size: 13px; margin-bottom: 14px; }
        .range-chip i { font-size: 18px; }

        .table-card { background: #fff; border-radius: 15px; padding: 8px 18px 18px; box-shadow: 0 4px 15px rgba(0,0,0,0.03); }
        .table-wrap { width: 100%; overflow-x: auto; -webkit-overflow-scrolling: touch; }
        table.history-table { width: 100%; border-collapse: collapse; }
        .history-table th { text-align: left; font-size: 12px; text-transform: uppercase; letter-spacing: .4px; color: #999; padding: 14px 12px; border-bottom: 1px solid #f0ebe0; white-space: nowrap; }
        .history-table td { padding: 14px 12px; font-size: 13px; color: #444; border-bottom: 1px solid #f7f3ea; vertical-align: middle; }
        .history-table tbody tr:hover { background: #fcfaf5; }
        .history-table .code { font-weight: 700; color: #CEB180; white-space: nowrap; }
        .history-table .items { max-width: 280px; line-height: 1.4; }
        .history-table .date { color: #999; font-size: 12px; white-space: nowrap; }
        .num { text-align: right !important; font-variant-numeric: tabular-nums; white-space: nowrap; font-weight: 700; color: #161515; }

        .pay { font-weight: 700; font-size: 12px; }
        .pay.gcash { color: #007bff; } .pay.cod { color: #27ae60; } .pay.redeem { color: #d39e00; } .pay.walkin { color: #8e44ad; }

        .badge { padding: 5px 12px; border-radius: 20px; font-size: 11px; font-weight: 700; text-transform: uppercase; white-space: nowrap; display: inline-block; }
        .badge.pending { background: rgba(255,152,0,0.15); color: #e67e22; }
        .badge.preparing { background: rgba(243,156,18,0.15); color: #f39c12; }
        .badge.ready { background: rgba(253,203,110,0.3); color: #d35400; }
        .badge.out_for_delivery { background: rgba(9,132,227,0.15); color: #0984e3; }
        .badge.delivered { background: #e8f8f5; color: #00a383; }
        .badge.completed { background: #efeaff; color: #6c5ce7; }
        .badge.cancelled { background: rgba(231,76,60,0.15); color: #e74c3c; }

        .loss-tag { display: inline-flex; align-items: center; gap: 3px; margin-top: 5px; background: #e74c3c; color: #fff; font-size: 10px; font-weight: 700; padding: 3px 9px; border-radius: 20px; white-space: nowrap; text-transform: uppercase; letter-spacing: .3px; }
        .loss-tag i { font-size: 12px; }
        .history-table tr.has-loss { background: #fffafa; }

        .empty { text-align: center; color: #999; padding: 50px 10px; }
        .empty i { display: block; font-size: 50px; color: #e0d6c2; margin-bottom: 8px; }

        .pager-wrap { display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; margin-top: 18px; }
        .pager-info { font-size: 13px; color: #999; }
        .pager { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
        .pager a, .pager span { padding: 8px 14px; border-radius: 10px; font-size: 13px; font-weight: 600; text-decoration: none; background: #fff; color: #8a6d3b; border: 1px solid #e5ddd0; }
        .pager a:hover { background: #f5efe2; }
        .pager .cur { background: #CEB180; color: #fff; border-color: #CEB180; }
        .pager .dis { opacity: .4; }
        .pager .dots { border: none; background: transparent; padding: 8px 4px; }
        .mobile-header .logo {
            margin-right: 110px;
        }
        
        .mobile-header { display: none; background: #161515; padding: 12px 16px; justify-content: space-between; align-items: center; position: fixed; top: 0; left: 0; width: 100%; box-sizing: border-box; z-index: 1001; box-shadow: 0 2px 10px rgba(0,0,0,0.3); }
        .mobile-header .logo { color: rgb(255,250,160); font-size: 20px; font-weight: 700; display: flex; align-items: center; gap: 10px; text-decoration: none; }
        .mobile-header .logo span { color: #CEB180; }
        .mobile-header .logo img { width: 30px; height: 30px; object-fit: contain; }
        .mobile-menu-btn { background: #2a2a2a; border: 1px solid #444; border-radius: 8px; color: #CEB180; font-size: 24px; cursor: pointer; padding: 5px 10px; display: flex; align-items: center; justify-content: center; }
        .sidebar-overlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.6); z-index: 1999; backdrop-filter: blur(2px); }
        .sidebar-overlay.active { display: block; }
        body.no-scroll { overflow: hidden; }

        @media (max-width: 768px) {
            .sidebar { position: fixed !important; top: 0 !important; left: 0 !important; width: 260px !important; max-width: 82vw !important; height: 100vh !important; height: 100dvh !important; overflow-y: auto !important; overflow-x: hidden !important; padding-bottom: 30px !important; box-sizing: border-box; transform: translateX(-100%); transition: transform 0.3s ease; z-index: 2000 !important; }
            .sidebar.active { transform: translateX(0); box-shadow: 4px 0 25px rgba(0,0,0,0.4); }
            .sidebar-brand { font-size: 22px !important; justify-content: flex-start !important; padding: 22px 25px !important; }
            .sidebar-brand span { display: inline !important; }
            .sidebar-menu { padding: 0 0 20px !important; }
            .sidebar-menu a { font-size: 14px !important; justify-content: flex-start !important; text-align: left !important; padding: 12px 25px !important; gap: 12px !important; }
            .sidebar-menu a i { font-size: 20px !important; margin: 0 !important; }
            .menu-label { display: block !important; font-size: 11px !important; text-align: left !important; padding: 0 25px !important; }
            .mobile-header { display: flex; }
            button.logout-link { padding: 12px 25px !important; }
            .main-content { margin-left: 0 !important; padding: 15px !important; padding-top: 80px !important; width: 100% !important; box-sizing: border-box; overflow-x: hidden; }
            .topbar { flex-direction: column !important; align-items: flex-start !important; gap: 12px; }
            .topbar-left h1 { font-size: 22px; }
            .topbar-right { width: 100%; justify-content: space-between !important; gap: 10px !important; }
            .topbar-profile { padding: 5px 12px 5px 15px; min-width: 0; }
            .topbar-profile span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 110px; }
            .summary-row { grid-template-columns: 1fr 1fr; gap: 12px; }
            .sum-card { padding: 14px; flex-direction: column; align-items: flex-start; gap: 10px; }
            .sum-card h2 { font-size: 18px; }
            .filter-bar select, .filter-bar input[type=text] { font-size: 16px; width: 100%; }
            .date-range { width: 100%; flex-wrap: nowrap; }
            .date-field { flex: 1; min-width: 0; }
            .date-field input[type=date] { font-size: 16px; width: 100%; }
            .table-card { padding: 4px 12px 14px; }
            .history-table { min-width: 720px; }
            .pager-wrap { justify-content: center; }
        }
    </style>
</head>
<body>

    <div class="mobile-header">
        <button class="mobile-menu-btn" onclick="toggleSidebar()" aria-label="Toggle menu"><i class='bx bx-menu'></i></button>
        <a href="admin_dashboard.php" class="logo"><img src="./logo.png" alt="Kylyn Logo">Kylyn<span>Cafe</span></a>
        
    </div>
    <div class="sidebar-overlay" id="sidebarOverlay" onclick="toggleSidebar()"></div>

    <aside class="sidebar" id="sidebar">
        <div class="sidebar-brand"><img src="./logo.png" alt="Kylyn Logo">Kylyn<span>Cafe</span></div>
        <div class="sidebar-menu">
            <div class="menu-label">MAIN MENU</div>
            <a href="admin_dashboard.php"><i class='bx bxs-dashboard'></i> Dashboard</a>
            <a href="admin_orders.php"><i class='bx bx-receipt'></i> Manage Orders</a>
            <a href="admin_order_history.php" class="active"><i class='bx bx-history'></i> Order History</a>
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

            <button type="button" onclick="confirmLogout()" class="logout-link"><i class='bx bx-log-out'></i> Logout</button>
        </div>
    </aside>

    <main class="main-content">
        <header class="topbar">
            <div class="topbar-left">
                <h1>Order History</h1>
                <p>All orders, 10 per page.</p>
            </div>
            <div class="topbar-right" style="display:flex; align-items:center; gap:15px;">
                <a href="admin_profile.php" class="topbar-profile">
                    <span><?= htmlspecialchars($adminName) ?></span>
                    <?php if ($adminPic): ?>
                        <img src="<?= htmlspecialchars($adminPic) ?>" alt="Profile" class="topbar-pic">
                    <?php else: ?>
                        <i class='bx bx-user-circle' style="font-size:32px; color:#CEB180;"></i>
                    <?php endif; ?>
                </a>
            </div>
        </header>

        <section class="summary-row">
            <div class="sum-card">
                <div class="sum-icon orders"><i class='bx bx-receipt'></i></div>
                <div><span>Orders (current filter)</span><h2><?= $totalRows ?></h2></div>
            </div>
            <div class="sum-card">
                <div class="sum-icon sales"><i class='bx bx-wallet'></i></div>
                <div><span>Sales (Delivered/Completed)</span><h2>₱<?= number_format((float)$sum['sales'], 2) ?></h2></div>
            </div>
            <div class="sum-card">
                <div class="sum-icon loss"><i class='bx bx-trending-down'></i></div>
                <div><span>Revenue Loss (current filter)</span><h2 class="red">₱<?= number_format($filterLoss, 2) ?></h2></div>
            </div>
        </section>

        <nav class="status-tabs" aria-label="Order status">
            <?php foreach ($statuses as $k => $l): ?>
                <a href="<?= tab_url($k) ?>" class="status-tab <?= $k === $status ? 'active' : '' ?>">
                    <?= $l ?> <span class="tab-count"><?= (int)($tabCounts[$k] ?? 0) ?></span>
                </a>
            <?php endforeach; ?>
        </nav>

        <form method="GET" class="filter-bar">
            <input type="hidden" name="status" value="<?= htmlspecialchars($status) ?>">
            <select name="period" aria-label="Period">
                <?php foreach ($periods as $k => $l): ?>
                    <option value="<?= $k ?>" <?= $k === $period ? 'selected' : '' ?>><?= $l ?></option>
                <?php endforeach; ?>
            </select>
            <div class="date-range">
                <label class="date-field"><i class='bx bx-calendar'></i><span>From</span>
                    <input type="date" name="date_from" id="dateFrom" value="<?= htmlspecialchars($dateFrom) ?>" max="<?= date('Y-m-d') ?>">
                </label>
                <label class="date-field"><i class='bx bx-calendar'></i><span>To</span>
                    <input type="date" name="date_to" id="dateTo" value="<?= htmlspecialchars($dateTo) ?>" max="<?= date('Y-m-d') ?>">
                </label>
            </div>
            <input type="text" name="search" value="<?= htmlspecialchars($search) ?>" placeholder="Search order ID, customer, item, payment...">
            <button type="submit" class="btn-filter"><i class='bx bx-search'></i> Apply</button>
            <?php if ($period !== 'all' || $status !== 'all' || $search !== '' || $useRange): ?>
                <a href="admin_order_history.php" class="btn-reset">Reset</a>
            <?php endif; ?>
        </form>

        <?php if ($useRange): ?>
            <div class="range-chip"><i class='bx bx-calendar-check'></i> Showing orders: <strong><?= htmlspecialchars($rangeLabel) ?></strong></div>
        <?php endif; ?>

        <div class="table-card">
            <?php if (!$rows): ?>
                <div class="empty"><i class='bx bx-receipt'></i>
                    <?= $search !== '' ? 'Walang order na tugma sa "' . htmlspecialchars($search) . '".' : 'Walang orders na makita.' ?>
                </div>
            <?php else: ?>
            <div class="table-wrap">
                <table class="history-table">
                    <thead>
                        <tr><th>Order ID</th><th>Customer</th><th>Items</th><th class="num">Total</th><th>Payment</th><th>Status</th><th>Date</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($rows as $r):
                        $pm = $r['payment_method'] ?? 'COD';
                        $payClass = 'cod'; $payText = 'COD';
                        if ($pm === 'GCash')   { $payClass = 'gcash';  $payText = 'GCash'; }
                        if ($pm === 'Redeem')  { $payClass = 'redeem'; $payText = 'Points'; }
                        if ($pm === 'Walk-in') { $payClass = 'walkin'; $payText = 'Walk-in'; }
                        $stRaw  = strtolower(str_replace(' ', '_', $r['status'] ?? 'pending'));
                        $stText = ucwords(str_replace('_', ' ', $r['status'] ?? 'pending'));
                        $items  = isset($itemsMap[$r['id']]) ? implode(', ', $itemsMap[$r['id']]) : '';
                        $lossAmt = $lossMap[(int)$r['id']] ?? null;
                    ?>
                        <tr class="<?= $lossAmt !== null ? 'has-loss' : '' ?>">
                            <td class="code"><?= htmlspecialchars($r['order_code'] ?? 'N/A') ?></td>
                            <td><?= $pm === 'Walk-in' ? '<em>Walk-in</em>' : htmlspecialchars($r['username'] ?? 'Unknown') ?></td>
                            <td class="items"><?= htmlspecialchars($items) ?></td>
                            <td class="num">₱<?= number_format((float)($r['total'] ?? 0), 2) ?></td>
                            <td><span class="pay <?= $payClass ?>"><?= $payText ?></span></td>
                            <td>
                                <span class="badge <?= htmlspecialchars($stRaw) ?>"><?= htmlspecialchars($stText) ?></span>
                                <?php if ($lossAmt !== null): ?>
                                    <br><span class="loss-tag" title="Na-declare bilang Revenue Loss"><i class='bx bx-error'></i> Loss ₱<?= number_format($lossAmt, 2) ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="date"><?= date('M d, Y h:i A', strtotime($r['created_at'] ?? 'now')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div class="pager-wrap">
                <div class="pager-info">Showing <strong><?= $showFrom ?>–<?= $showTo ?></strong> of <strong><?= $totalRows ?></strong> orders</div>
                <?php if ($totalPages > 1): ?>
                <div class="pager">
                    <?php if ($page > 1): ?><a href="<?= page_url($page - 1) ?>">« Prev</a><?php else: ?><span class="dis">« Prev</span><?php endif; ?>
                    <?php if ($page > 3): ?>
                        <a href="<?= page_url(1) ?>">1</a>
                        <?php if ($page > 4): ?><span class="dots">…</span><?php endif; ?>
                    <?php endif; ?>
                    <?php for ($p = max(1, $page - 2); $p <= min($totalPages, $page + 2); $p++): ?>
                        <?php if ($p === $page): ?><span class="cur"><?= $p ?></span><?php else: ?><a href="<?= page_url($p) ?>"><?= $p ?></a><?php endif; ?>
                    <?php endfor; ?>
                    <?php if ($page < $totalPages - 2): ?>
                        <?php if ($page < $totalPages - 3): ?><span class="dots">…</span><?php endif; ?>
                        <a href="<?= page_url($totalPages) ?>"><?= $totalPages ?></a>
                    <?php endif; ?>
                    <?php if ($page < $totalPages): ?><a href="<?= page_url($page + 1) ?>">Next »</a><?php else: ?><span class="dis">Next »</span><?php endif; ?>
                </div>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
    </main>

    <script src="notification.js"></script>
    <script>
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

        (function () {
            const from = document.getElementById('dateFrom');
            const to = document.getElementById('dateTo');
            const period = document.querySelector('select[name="period"]');
            if (!from || !to) return;
            function sync() { to.min = from.value || ''; from.max = to.value || from.getAttribute('data-max') || from.max; }
            from.setAttribute('data-max', from.max);
            from.addEventListener('change', () => { sync(); if (from.value && period) period.value = 'all'; if (from.value && !to.value) to.focus(); });
            to.addEventListener('change', () => { sync(); if (to.value && period) period.value = 'all'; });
            if (period) period.addEventListener('change', () => { if (period.value !== 'all') { from.value = ''; to.value = ''; sync(); } });
            sync();
        })();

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