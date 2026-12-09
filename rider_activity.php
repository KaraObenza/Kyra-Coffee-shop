<?php
session_start();
include 'db_connect.php';
require_once 'rider_helper.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'rider') {
    header("Location: login.html");
    exit;
}

$rider_id = intval($_SESSION['user_id'] ?? 0);

// PANGALAN AT PROFILE PIC
$meQ = $conn->query("SELECT username, profile_pic FROM users WHERE id = $rider_id");
$me = $meQ ? $meQ->fetch_assoc() : null;
$username = $me['username'] ?? ($_SESSION['username'] ?? 'Rider');
$riderPic = $me['profile_pic'] ?? null;

ensure_rider_tables($conn);

// ===================== OPTIONAL COLUMNS =====================
function has_col($conn, $table, $col) {
    $r = $conn->query("SHOW COLUMNS FROM `$table` LIKE '$col'");
    return $r && $r->num_rows > 0;
}
$hasRiderRating = has_col($conn, 'reviews', 'rider_rating');

// ===================== FILTERS =====================
$statuses = [
    'all'              => 'All Status',
    'out_for_delivery' => 'In Progress',
    'delivered'        => 'Delivered',
    'completed'        => 'Completed',
];

$status = $_GET['status'] ?? 'all';
if (!isset($statuses[$status])) $status = 'all';
$q = trim($_GET['q'] ?? '');
$page = max(1, intval($_GET['page'] ?? 1));
$perPage = 10;

// Build WHERE (prepared params)
$baseWhere  = "o.rider_id = ? AND o.status IN ('out_for_delivery','delivered','completed') AND " . today_cond();
$baseTypes  = "i";
$baseParams = [$rider_id];

if ($q !== '') {
    $baseWhere .= " AND (o.order_code LIKE ? OR u.username LIKE ? OR o.delivery_address LIKE ?)";
    $like = "%$q%";
    $baseTypes .= "sss";
    array_push($baseParams, $like, $like, $like);
}

// Para sa list + summary (may status filter)
$where  = $baseWhere;
$types  = $baseTypes;
$params = $baseParams;
if ($status !== 'all') {
    $where .= " AND o.status = ?";
    $types .= "s";
    $params[] = $status;
}

function run($conn, $sql, $types, $params) {
    $st = $conn->prepare($sql);
    if (!$st) return null;
    $st->bind_param($types, ...$params);
    $st->execute();
    return $st->get_result();
}

// ===================== TAB COUNTS (sumusunod sa period + search, hindi sa status) =====================
$tabCounts = ['all' => 0, 'out_for_delivery' => 0, 'delivered' => 0, 'completed' => 0];
$tcRes = run($conn,
    "SELECT o.status, COUNT(*) AS c
     FROM orders o JOIN users u ON o.customer_id = u.id
     WHERE $baseWhere GROUP BY o.status",
    $baseTypes, $baseParams);
if ($tcRes) while ($t = $tcRes->fetch_assoc()) {
    $tabCounts[$t['status']] = (int)$t['c'];
    $tabCounts['all'] += (int)$t['c'];
}

// ===================== SUMMARY (para sa current filter) =====================
$sumSql = "SELECT COUNT(*) AS total,
                  SUM(o.status IN ('delivered','completed')) AS delivered,
                  SUM(o.status = 'out_for_delivery') AS active,
                  COALESCE(SUM(CASE WHEN o.status IN ('delivered','completed') THEN o.total ELSE 0 END),0) AS value
           FROM orders o JOIN users u ON o.customer_id = u.id WHERE $where";
$sumRes = run($conn, $sumSql, $types, $params);
$sum = $sumRes ? $sumRes->fetch_assoc() : ['total'=>0,'delivered'=>0,'active'=>0,'value'=>0];
$totalRows = (int)$sum['total'];

$avgRating = null; $ratedCount = 0;
if ($hasRiderRating) {
    $rSql = "SELECT AVG(r.rider_rating) AS a, COUNT(*) AS n
             FROM reviews r JOIN orders o ON r.order_id = o.id JOIN users u ON o.customer_id = u.id
             WHERE r.rider_rating > 0 AND $where";
    $rRes = run($conn, $rSql, $types, $params);
    if ($rRes) {
        $rr = $rRes->fetch_assoc();
        if ($rr['a'] !== null) $avgRating = round((float)$rr['a'], 1);
        $ratedCount = (int)$rr['n'];
    }
}

// ===================== PAGE DATA =====================
$totalPages = max(1, (int)ceil($totalRows / $perPage));
if ($page > $totalPages) $page = $totalPages;
$offset = ($page - 1) * $perPage;

$ratingSel = $hasRiderRating ? ", (SELECT r.rider_rating FROM reviews r WHERE r.order_id = o.id LIMIT 1) AS my_rating" : ", NULL AS my_rating";
$delSel = ", (SELECT d.delivered_at FROM rider_deliveries d WHERE d.order_id = o.id) AS delivered_at";
$listSql = "SELECT o.id, o.order_code, o.status, o.total, o.payment_method, o.delivery_address, o.phone, o.created_at,
                   u.username $delSel $ratingSel
            FROM orders o JOIN users u ON o.customer_id = u.id
            WHERE $where ORDER BY o.created_at DESC LIMIT $perPage OFFSET $offset";
$listRes = run($conn, $listSql, $types, $params);
$rows = [];
$ids = [];
if ($listRes) while ($r = $listRes->fetch_assoc()) { $rows[] = $r; $ids[] = (int)$r['id']; }

// Items per order (isang query lang)
$itemsMap = [];
if ($ids) {
    $res = $conn->query("SELECT order_id, product_name, quantity FROM order_items WHERE order_id IN (" . implode(',', $ids) . ")");
    if ($res) while ($i = $res->fetch_assoc()) $itemsMap[$i['order_id']][] = $i['quantity'] . "x " . $i['product_name'];
}

// Group by araw
$grouped = [];
foreach ($rows as $r) {
    $day = date('Y-m-d', strtotime($r['created_at']));
    $grouped[$day][] = $r;
}

function day_label($day) {
    if ($day === date('Y-m-d')) return 'Today';
    if ($day === date('Y-m-d', strtotime('-1 day'))) return 'Yesterday';
    return date('l, M d, Y', strtotime($day));
}
function status_info($s) {
    if ($s === 'out_for_delivery') return ['progress', 'In Progress', 'bx-cycling'];
    if ($s === 'completed')        return ['completed', 'Completed', 'bx-check-shield'];
    return ['delivered', 'Delivered', 'bx-check-double'];
}
function payment_info($m) {
    if ($m === 'GCash')  return ['gcash', 'GCash (Paid)'];
    if ($m === 'Redeem') return ['redeem', 'Points Redeemed'];
    return ['cod', 'COD'];
}
function page_url($p) {
    $qs = $_GET; $qs['page'] = $p;
    return '?' . http_build_query($qs);
}
function tab_url($status) {
    $qs = $_GET;
    unset($qs['page']);          // balik sa page 1 kapag lumipat ng tab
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
    <title>Activity Log - Kylyn Café</title>
    <link href='https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css' rel='stylesheet'>
    <link rel="stylesheet" href="admin.css">
    <link rel="stylesheet" href="notification.css">
    <style>
        /* ===== SIDEBAR ===== */
        .sidebar-brand { color: rgb(255, 250, 160); display: flex; align-items: center; gap: 10px; }
        .sidebar-brand span { color: #CEB180; }
        .sidebar-brand img { width: 35px; height: 35px; object-fit: contain; }
        button.logout-link { background: transparent; border: none; width: 100%; text-align: left; cursor: pointer; font-family: inherit; font-size: 14px; font-weight: 500; display: flex; align-items: center; gap: 12px; padding: 12px 25px; color: #ff7675; transition: all 0.3s ease; border-left: 3px solid transparent; margin-top: 20px; }
        button.logout-link:hover { background: rgba(255,118,117,0.1); color: #fff; border-left-color: #ff7675; transform: translateX(5px); }
        button.logout-link i { font-size: 20px; }

        /* ===== TOPBAR ===== */
        .topbar-right { display: flex; align-items: center; gap: 12px; }
        .topbar-profile { text-decoration: none; display: flex; align-items: center; gap: 10px; background: #fff; padding: 5px 15px 5px 20px; border-radius: 30px; box-shadow: 0 2px 10px rgba(0,0,0,0.05); transition: 0.3s; }
        .topbar-profile:hover { transform: translateY(-2px); box-shadow: 0 4px 15px rgba(0,0,0,0.1); }
        .topbar-profile span { font-weight: 600; color: #161515; }
        .topbar-pic { width: 35px; height: 35px; border-radius: 50%; object-fit: cover; border: 2px solid #CEB180; }

        /* ===== STATS ===== */
        .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 20px; margin-bottom: 25px; }
        .stat-card { background: #fff; border-radius: 15px; padding: 20px; display: flex; align-items: center; gap: 15px; box-shadow: 0 4px 15px rgba(0,0,0,0.03); }
        .stat-icon { width: 50px; height: 50px; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 24px; flex-shrink: 0; }
        .stat-icon.total { background: #fff4e5; color: #f39c12; }
        .stat-icon.delivered { background: #e8f8f5; color: #00b894; }
        .stat-icon.value { background: #fdf0e6; color: #d35400; }
        .stat-icon.rating { background: #e3f2fd; color: #0984e3; }
        .stat-data span { font-size: 13px; color: #777; }
        .stat-data h2 { font-size: 24px; margin: 4px 0 0; color: #161515; }
        .stat-sub { display: block; font-size: 11px; color: #999; margin-top: 2px; }

        /* ===== STATUS TABS ===== */
        .status-tabs { display: flex; gap: 8px; margin-bottom: 14px; overflow-x: auto; padding-bottom: 4px; -webkit-overflow-scrolling: touch; scrollbar-width: none; }
        .status-tabs::-webkit-scrollbar { display: none; }
        .status-tab { display: inline-flex; align-items: center; gap: 8px; padding: 10px 18px; border-radius: 30px; background: #fff; border: 1px solid #e5ddd0; color: #8a6d3b; font-size: 13px; font-weight: 700; text-decoration: none; white-space: nowrap; transition: .2s; box-shadow: 0 2px 8px rgba(0,0,0,0.03); }
        .status-tab:hover { background: #f5efe2; }
        .status-tab .tab-count { background: #f5efe2; color: #8a6d3b; font-size: 11px; padding: 2px 8px; border-radius: 20px; min-width: 18px; text-align: center; }
        .status-tab.active { background: #CEB180; border-color: #CEB180; color: #fff; }
        .status-tab.active .tab-count { background: rgba(255,255,255,0.3); color: #fff; }
        .status-tab.active.tab-out_for_delivery { background: #0984e3; border-color: #0984e3; }
        .status-tab.active.tab-delivered { background: #00b894; border-color: #00b894; }
        .status-tab.active.tab-completed { background: #6c5ce7; border-color: #6c5ce7; }

        /* ===== FILTER BAR ===== */
        .filter-bar { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; margin-bottom: 20px; background: #fff; padding: 14px 16px; border-radius: 14px; box-shadow: 0 4px 15px rgba(0,0,0,0.03); }
        .filter-bar select, .filter-bar input[type=text] { padding: 9px 16px; border: 1px solid #e5ddd0; border-radius: 20px; background: #fff; font-family: inherit; font-size: 13px; color: #444; outline: none; }
        .filter-bar select { font-weight: 600; color: #8a6d3b; cursor: pointer; }
        .filter-bar input[type=text] { flex: 1; min-width: 160px; }
        .filter-bar select:focus, .filter-bar input:focus { border-color: #CEB180; }
        .btn-filter { background: #CEB180; color: #fff; border: none; padding: 10px 20px; border-radius: 30px; cursor: pointer; font-weight: 700; font-family: inherit; font-size: 13px; display: inline-flex; align-items: center; gap: 5px; }
        .btn-filter:hover { background: #b89d6f; }
        .btn-reset { color: #999; font-size: 13px; text-decoration: none; font-weight: 600; }
        .btn-reset:hover { color: #CEB180; }

        /* ===== TIMELINE ===== */
        .day-group { margin-bottom: 26px; }
        .day-title { display: flex; align-items: center; gap: 10px; font-size: 14px; font-weight: 700; color: #8a6d3b; margin: 0 0 12px; }
        .day-title::after { content: ''; flex: 1; height: 1px; background: #e5ddd0; }
        .day-title small { background: #f5efe2; padding: 2px 10px; border-radius: 20px; font-size: 11px; }

        .log-card { background: #fff; border: 1px solid #eee5d3; border-left: 4px solid #CEB180; border-radius: 14px; padding: 16px 18px; margin-bottom: 12px; box-shadow: 0 2px 8px rgba(0,0,0,0.02); }
        .log-card.st-delivered { border-left-color: #00b894; }
        .log-card.st-completed { border-left-color: #6c5ce7; }
        .log-card.st-progress { border-left-color: #0984e3; }
        .log-head { display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; margin-bottom: 12px; }
        .log-code { font-size: 14px; font-weight: 700; color: #CEB180; word-break: break-all; }
        .log-time { font-size: 12px; color: #999; display: block; margin-top: 2px; font-weight: 500; }
        .head-tags { display: flex; gap: 6px; flex-wrap: wrap; }
        .tag { padding: 4px 12px; border-radius: 20px; font-size: 11px; font-weight: 700; white-space: nowrap; display: inline-flex; align-items: center; gap: 4px; }
        .tag.delivered { background: #e8f8f5; color: #00a383; }
        .tag.completed { background: #efeaff; color: #6c5ce7; }
        .tag.progress { background: #e3f2fd; color: #0984e3; }
        .payment-badge { padding: 4px 10px; border-radius: 20px; font-size: 11px; font-weight: 700; white-space: nowrap; }
        .payment-badge.cod { background: #fff3cd; color: #856404; }
        .payment-badge.gcash { background: #e3f2fd; color: #007bff; }
        .payment-badge.redeem { background: #f3e8ff; color: #8e44ad; }

        .log-body { display: grid; grid-template-columns: 1fr 1fr; gap: 8px 20px; }
        .log-body div { font-size: 13px; color: #555; display: flex; align-items: flex-start; gap: 8px; word-break: break-word; }
        .log-body div i { color: #999; font-size: 17px; flex-shrink: 0; }
        .log-body strong { color: #333; font-weight: 600; }
        .log-body .full { grid-column: 1 / -1; }
        .stars { color: #f1c40f; letter-spacing: 1px; }
        .stars .off { color: #ddd; }

        .log-foot { display: flex; justify-content: space-between; align-items: center; margin-top: 12px; padding-top: 12px; border-top: 1px dashed #eee; gap: 10px; flex-wrap: wrap; }
        .log-total { font-size: 15px; font-weight: 700; color: #161515; }
        .log-link { font-size: 13px; font-weight: 600; color: #0984e3; text-decoration: none; display: inline-flex; align-items: center; gap: 4px; }
        .log-link:hover { text-decoration: underline; }

        /* ===== PAGINATION ===== */
        .pager { display: flex; justify-content: center; align-items: center; gap: 6px; margin-top: 10px; flex-wrap: wrap; }
        .pager a, .pager span { padding: 8px 14px; border-radius: 10px; font-size: 13px; font-weight: 600; text-decoration: none; background: #fff; color: #8a6d3b; border: 1px solid #e5ddd0; }
        .pager a:hover { background: #f5efe2; }
        .pager .cur { background: #CEB180; color: #fff; border-color: #CEB180; }
        .pager .dis { opacity: .4; }

        .empty { text-align: center; color: #999; padding: 50px 10px; background: #fff; border-radius: 15px; }
        .empty i { display: block; font-size: 50px; color: #e0d6c2; margin-bottom: 8px; }

        /* ===== MOBILE ===== */
        .mobile-header { display: none; background: #161515; padding: 12px 16px; justify-content: space-between; align-items: center; position: fixed; top: 0; left: 0; width: 100%; box-sizing: border-box; z-index: 1001; box-shadow: 0 2px 10px rgba(0,0,0,0.3); }
        .mobile-header .logo { color: rgb(255,250,160); font-size: 20px; font-weight: 700; display: flex; align-items: center; gap: 10px; text-decoration: none; margin-right: 110px; }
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
            .main-content { margin-left: 0 !important; padding: 15px !important; padding-top: 80px !important; width: 100% !important; box-sizing: border-box; overflow-x: hidden; }
            .topbar { flex-direction: column !important; align-items: flex-start !important; gap: 12px; }
            .topbar-left h1 { font-size: 22px; }
            .topbar-profile span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 110px; }
            .stats-grid { grid-template-columns: 1fr 1fr; gap: 12px; }
            .stat-card { padding: 14px; gap: 10px; flex-direction: column; align-items: flex-start; }
            .stat-data h2 { font-size: 20px; }
            .status-tab { padding: 9px 14px; font-size: 12px; }
            .filter-bar select, .filter-bar input[type=text] { font-size: 16px; width: 100%; }
            .log-body { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>

    <div class="mobile-header">
        <button class="mobile-menu-btn" onclick="toggleSidebar()" aria-label="Toggle menu"><i class='bx bx-menu'></i></button>
        <a href="rider_dashboard.php" class="logo"><img src="./logo.png" alt="Kylyn Logo">Kylyn<span>Cafe</span></a>
    </div>
    <div class="sidebar-overlay" id="sidebarOverlay" onclick="toggleSidebar()"></div>

    <aside class="sidebar" id="sidebar">
        <div class="sidebar-brand"><img src="./logo.png" alt="Kylyn Logo">Kylyn<span>Cafe</span></div>
        <div class="sidebar-menu">
            <div class="menu-label">MAIN MENU</div>
            <a href="rider_dashboard.php"><i class='bx bxs-dashboard'></i> Dashboard</a>
            <a href="rider_activity.php" class="active"><i class='bx bx-history'></i> Activity Log</a>
            <a href="messages.php" id="nav-messages"><i class='bx bx-message-dots'></i> Messages <span id="sidebar-msg-badge" style="display:none; background:#e74c3c; color:#fff; font-size:11px; padding:2px 6px; border-radius:10px; margin-left:auto;"></span></a>

            <div class="menu-label" style="margin-top: 20px;">ACCOUNT</div>
            <a href="rider_profile.php"><i class='bx bx-user-circle'></i> My Profile</a>
            <button type="button" onclick="confirmLogout()" class="logout-link"><i class='bx bx-log-out'></i> Logout</button>
        </div>
    </aside>

    <main class="main-content">
        <header class="topbar">
            <div class="topbar-left">
                <h1>Activity Log</h1>
                <p>Your deliveries today, <strong><?= htmlspecialchars($username) ?></strong></p>
            </div>
            <div class="topbar-right">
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

        <!-- SUMMARY (sumusunod sa filter) -->
        <section class="stats-grid">
            <div class="stat-card">
                <div class="stat-icon total"><i class='bx bx-package'></i></div>
                <div class="stat-data"><span>Total Orders</span><h2><?= (int)$sum['total'] ?></h2></div>
            </div>
            <div class="stat-card">
                <div class="stat-icon delivered"><i class='bx bx-check-double'></i></div>
                <div class="stat-data"><span>Delivered</span><h2><?= (int)$sum['delivered'] ?></h2>
                    <?php if ((int)$sum['active'] > 0): ?><small class="stat-sub"><?= (int)$sum['active'] ?> in progress</small><?php endif; ?>
                </div>
            </div>
            <div class="stat-card">
                <div class="stat-icon value"><i class='bx bx-wallet'></i></div>
                <div class="stat-data"><span>Value Delivered</span><h2>₱<?= number_format((float)$sum['value'], 2) ?></h2></div>
            </div>
            <div class="stat-card">
                <div class="stat-icon rating"><i class='bx bx-star'></i></div>
                <div class="stat-data"><span>Avg. Rating</span>
                    <h2><?= $avgRating !== null ? number_format($avgRating, 1) . ' / 5' : '— / 5' ?></h2>
                    <small class="stat-sub"><?= $ratedCount ?> review<?= $ratedCount == 1 ? '' : 's' ?></small>
                </div>
            </div>
        </section>

        <!-- STATUS TABS -->
        <nav class="status-tabs" aria-label="Order status">
            <?php foreach ($statuses as $k => $l): ?>
                <a href="<?= tab_url($k) ?>" class="status-tab <?= $k === $status ? 'active' : '' ?> tab-<?= $k ?>">
                    <?= $l ?> <span class="tab-count"><?= (int)($tabCounts[$k] ?? 0) ?></span>
                </a>
            <?php endforeach; ?>
        </nav>

        <!-- FILTERS -->
        <form method="GET" class="filter-bar">
            <input type="hidden" name="status" value="<?= htmlspecialchars($status) ?>">
            <input type="text" name="q" value="<?= htmlspecialchars($q) ?>" placeholder="Search order code, customer, address...">
            <button type="submit" class="btn-filter"><i class='bx bx-search'></i> Filter</button>
            <?php if ($status !== 'all' || $q !== ''): ?>
                <a href="rider_activity.php" class="btn-reset">Reset</a>
            <?php endif; ?>
        </form>

        <!-- LOG -->
        <?php if (!$rows): ?>
            <div class="empty"><i class='bx bx-history'></i>No matching activities found</div>
        <?php else: foreach ($grouped as $day => $list): ?>
            <div class="day-group">
                <h3 class="day-title"><?= day_label($day) ?> <small><?= count($list) ?> order<?= count($list) == 1 ? '' : 's' ?></small></h3>

                <?php foreach ($list as $r):
                    list($stClass, $stText, $stIcon) = status_info($r['status']);
                    list($payClass, $payText) = payment_info($r['payment_method'] ?? 'COD');
                    $items = isset($itemsMap[$r['id']]) ? implode(', ', $itemsMap[$r['id']]) : '';
                    $rating = $r['my_rating'] !== null ? (int)$r['my_rating'] : 0;
                ?>
                <div class="log-card st-<?= $stClass ?>">
                    <div class="log-head">
                        <div>
                            <span class="log-code"><?= htmlspecialchars($r['order_code']) ?></span>
                            <span class="log-time">
                                <i class='bx bx-time-five'></i> Ordered: <?= date('h:i A', strtotime($r['created_at'])) ?>
                                <?php if (!empty($r['delivered_at'])): ?> • Delivered: <?= date('M d, h:i A', strtotime($r['delivered_at'])) ?><?php endif; ?>
                            </span>
                        </div>
                        <div class="head-tags">
                            <span class="payment-badge <?= $payClass ?>"><?= $payText ?></span>
                            <span class="tag <?= $stClass ?>"><i class='bx <?= $stIcon ?>'></i> <?= $stText ?></span>
                        </div>
                    </div>

                    <div class="log-body">
                        <div class="full"><i class='bx bx-map'></i> <span>Delivered to: <strong><?= htmlspecialchars($r['delivery_address'] ?? 'N/A') ?></strong></span></div>
                        <div><i class='bx bx-user'></i> <span>Customer: <strong><?= htmlspecialchars($r['username']) ?></strong></span></div>
                        <div><i class='bx bx-phone'></i> <span>Contact: <strong><?= htmlspecialchars($r['phone'] ?? 'N/A') ?></strong></span></div>
                        <?php if ($items !== ''): ?>
                            <div class="full"><i class='bx bx-coffee-togo'></i> <span>Items: <strong><?= htmlspecialchars($items) ?></strong></span></div>
                        <?php endif; ?>
                        <?php if ($hasRiderRating && in_array($r['status'], ['delivered','completed'])): ?>
                            <div class="full"><i class='bx bx-star'></i>
                                <span>Customer rating:
                                    <?php if ($rating > 0): ?>
                                        <span class="stars"><?= str_repeat('★', $rating) ?><span class="off"><?= str_repeat('★', 5 - $rating) ?></span></span>
                                    <?php else: ?><em style="color:#aaa;">No ratings yet</em><?php endif; ?>
                                </span>
                            </div>
                        <?php endif; ?>
                    </div>

                    <div class="log-foot">
                        <span class="log-total">₱<?= number_format($r['total'] ?? 0, 2) ?></span>
                        <?php if ($r['status'] === 'out_for_delivery'): ?>
                            <a class="log-link" href="rider_active_map.php?id=<?= intval($r['id']) ?>"><i class='bx bx-map'></i> Open Map / Deliver</a>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>

            <?php if ($totalPages > 1): ?>
            <div class="pager">
                <?php if ($page > 1): ?><a href="<?= page_url($page - 1) ?>">« Prev</a><?php else: ?><span class="dis">« Prev</span><?php endif; ?>
                <?php for ($p = max(1, $page - 2); $p <= min($totalPages, $page + 2); $p++): ?>
                    <?php if ($p === $page): ?><span class="cur"><?= $p ?></span><?php else: ?><a href="<?= page_url($p) ?>"><?= $p ?></a><?php endif; ?>
                <?php endfor; ?>
                <?php if ($page < $totalPages): ?><a href="<?= page_url($page + 1) ?>">Next »</a><?php else: ?><span class="dis">Next »</span><?php endif; ?>
            </div>
            <?php endif; ?>
        <?php endif; ?>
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