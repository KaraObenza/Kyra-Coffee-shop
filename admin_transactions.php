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

// ===================== PERIODS (Today / This Week / This Month / All Time) =====================
$periods = ['today' => 'Today', 'week' => 'This Week', 'month' => 'This Month', 'all' => 'All Time'];

$defaultPeriod = $_GET['period'] ?? 'all';
if (!isset($periods[$defaultPeriod])) $defaultPeriod = 'all';

// SQL condition para sa date column (week = Monday-Sunday ng current week) - pareho sa dashboard
function periodCond($col, $period) {
    switch ($period) {
        case 'today': return "DATE($col) = CURDATE()";
        case 'week':  return "YEARWEEK($col, 1) = YEARWEEK(CURDATE(), 1)";
        case 'month': return "(YEAR($col) = YEAR(CURDATE()) AND MONTH($col) = MONTH(CURDATE()))";
        default:      return "1=1";
    }
}

// ===================== 📅 CUSTOM DATE RANGE (From - To) =====================
function valid_date($d) {
    $d = trim((string)$d);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) return '';
    return checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4)) ? $d : '';
}
$dateFrom = valid_date($_GET['date_from'] ?? '');
$dateTo   = valid_date($_GET['date_to'] ?? '');
if ($dateFrom !== '' && $dateTo !== '' && $dateFrom > $dateTo) {
    $tmp = $dateFrom; $dateFrom = $dateTo; $dateTo = $tmp;   // baliktad? i-swap
}
$useRange = ($dateFrom !== '' || $dateTo !== '');

$rangeLabel = '';
if ($dateFrom !== '' && $dateTo !== '') {
    $rangeLabel = date('M d, Y', strtotime($dateFrom)) . ' – ' . date('M d, Y', strtotime($dateTo));
} elseif ($dateFrom !== '') {
    $rangeLabel = 'From ' . date('M d, Y', strtotime($dateFrom)) . ' onwards';
} elseif ($dateTo !== '') {
    $rangeLabel = 'Up to ' . date('M d, Y', strtotime($dateTo));
}

// Ang $from/$to ay validated na (YYYY-MM-DD lang), kaya safe isama sa SQL
function rangeCond($col, $from, $to) {
    $rc = [];
    if ($from !== '') $rc[] = "$col >= '$from 00:00:00'";
    if ($to !== '')   $rc[] = "$col < DATE_ADD('$to', INTERVAL 1 DAY)";    // kasama ang buong araw ng "To"
    return $rc ? implode(' AND ', $rc) : '1=1';
}
if ($useRange) $defaultPeriod = 'range';

// Stats bawat period
// 🔧 Sales = delivered OR completed (EXACT na pareho sa "Total Sales" ng dashboard)
// 🔻 Revenue Loss = active na records sa revenue_losses (by date of incident)
// 💰 Net = Sales - Loss
function salesStats($conn, $salesCond, $lossCond) {
    $row = $conn->query("SELECT SUM(total) as s FROM orders WHERE (status = 'delivered' OR status = 'completed') AND $salesCond")->fetch_assoc();
    $revenue = (float)($row['s'] ?? 0);

    $loss = 0.0;
    $lr = $conn->query("SELECT SUM(amount) as s FROM revenue_losses WHERE status = 'active' AND $lossCond");
    if ($lr) $loss = (float)($lr->fetch_assoc()['s'] ?? 0);

    return ['revenue' => $revenue, 'loss' => $loss, 'net' => $revenue - $loss];
}
$stats = [];
foreach ($periods as $key => $label) {
    $stats[$key] = salesStats($conn, periodCond('created_at', $key), periodCond('loss_date', $key));
}

// Custom range stats
if ($useRange) {
    $stats['range'] = salesStats($conn, rangeCond('created_at', $dateFrom, $dateTo), rangeCond('loss_date', $dateFrom, $dateTo));
}
$defStats = $stats[$defaultPeriod];

// Options ng dropdown (may "Custom Range" lang kapag may napiling dates)
$periodOptions = $periods;
if ($useRange) $periodOptions['range'] = 'Custom Range';

// ============ DATA PREPARATION PARA SA GRAPH ============
$currentYear = (int)date('Y');
$lastYear = $currentYear - 1;

function getYearlyData($conn, $year) {
    $year = (int)$year;
    $data = ['revenue' => [], 'loss' => []];
    for ($m = 1; $m <= 12; $m++) {
        $rev = $conn->query("SELECT SUM(total) as s FROM orders WHERE (status = 'delivered' OR status = 'completed') AND MONTH(created_at) = $m AND YEAR(created_at) = $year")->fetch_assoc()['s'] ?? 0;
        $data['revenue'][] = (float)$rev;

        $loss = 0;
        $lq = $conn->query("SELECT SUM(amount) as s FROM revenue_losses WHERE status = 'active' AND MONTH(loss_date) = $m AND YEAR(loss_date) = $year");
        if ($lq) $loss = $lq->fetch_assoc()['s'] ?? 0;
        $data['loss'][] = (float)$loss;
    }
    return $data;
}

$dataCurrentYear = getYearlyData($conn, $currentYear);
$dataLastYear = getYearlyData($conn, $lastYear);

$jsonData = json_encode([
    'currentYear' => ['year' => $currentYear, 'data' => $dataCurrentYear],
    'lastYear' => ['year' => $lastYear, 'data' => $dataLastYear]
]);

// ============ 📊 CHART DATA NA SUMUSUNOD SA PERIOD / DATE RANGE ============
// $from at $to ay validated na (YYYY-MM-DD), $mode = 'day' o 'month'
function buildSeries($conn, $from, $to, $mode, $title) {
    $selR = $mode === 'month' ? "DATE_FORMAT(created_at, '%Y-%m')" : "DATE(created_at)";
    $selL = $mode === 'month' ? "DATE_FORMAT(loss_date, '%Y-%m')"  : "loss_date";

    $rMap = [];
    $r = $conn->query("SELECT $selR AS grp, SUM(total) AS s FROM orders
                       WHERE (status = 'delivered' OR status = 'completed')
                         AND created_at >= '$from 00:00:00' AND created_at < DATE_ADD('$to', INTERVAL 1 DAY)
                       GROUP BY grp");
    if ($r) while ($row = $r->fetch_assoc()) $rMap[$row['grp']] = (float)$row['s'];

    $lMap = [];
    $l = $conn->query("SELECT $selL AS grp, SUM(amount) AS s FROM revenue_losses
                       WHERE status = 'active'
                         AND loss_date >= '$from' AND loss_date <= '$to'
                       GROUP BY grp");
    if ($l) while ($row = $l->fetch_assoc()) $lMap[$row['grp']] = (float)$row['s'];

    $labels = []; $rev = []; $loss = [];
    if ($mode === 'month') {
        $d = new DateTime(substr($from, 0, 7) . '-01');
        $end = new DateTime(substr($to, 0, 7) . '-01');
        for (; $d <= $end; $d->modify('+1 month')) {
            $k = $d->format('Y-m');
            $labels[] = $d->format('M Y');
            $rev[] = $rMap[$k] ?? 0;
            $loss[] = $lMap[$k] ?? 0;
        }
    } else {
        $d = new DateTime($from);
        $end = new DateTime($to);
        for (; $d <= $end; $d->modify('+1 day')) {
            $k = $d->format('Y-m-d');
            $labels[] = $d->format('M d');
            $rev[] = $rMap[$k] ?? 0;
            $loss[] = $lMap[$k] ?? 0;
        }
    }
    return ['labels' => $labels, 'revenue' => $rev, 'loss' => $loss, 'title' => $title];
}

function rangeText($f, $t) {
    if ($f === $t) return date('M d, Y', strtotime($f));
    if (substr($f, 0, 4) === substr($t, 0, 4)) return date('M d', strtotime($f)) . ' – ' . date('M d, Y', strtotime($t));
    return date('M d, Y', strtotime($f)) . ' – ' . date('M d, Y', strtotime($t));
}

$todayD  = date('Y-m-d');
$wkFrom  = date('Y-m-d', strtotime('monday this week'));
$wkTo    = date('Y-m-d', strtotime('sunday this week'));
$moFrom  = date('Y-m-01');
$moTo    = date('Y-m-t');

$chartSets = [
    'today' => buildSeries($conn, $todayD, $todayD, 'day', 'Sales & Losses – Today (' . rangeText($todayD, $todayD) . ')'),
    'week'  => buildSeries($conn, $wkFrom, $wkTo, 'day', 'Daily Sales & Losses – This Week (' . rangeText($wkFrom, $wkTo) . ')'),
    'month' => buildSeries($conn, $moFrom, $moTo, 'day', 'Daily Sales & Losses – This Month (' . date('F Y') . ')'),
];

if ($useRange) {
    $effFrom = $dateFrom;
    $effTo   = $dateTo !== '' ? $dateTo : $todayD;
    if ($effFrom === '') {
        // Walang "From": simulan sa pinakaunang order
        $minO = $conn->query("SELECT MIN(DATE(created_at)) AS m FROM orders")->fetch_assoc()['m'] ?? null;
        $effFrom = $minO ?: $effTo;
    }
    if ($effFrom > $effTo) {
        if ($dateFrom === '') $effFrom = $effTo; else $effTo = $effFrom;
    }
    $days = (int)round((strtotime($effTo) - strtotime($effFrom)) / 86400) + 1;
    $rMode = $days <= 62 ? 'day' : 'month';
    $chartSets['range'] = buildSeries($conn, $effFrom, $effTo, $rMode,
        ($rMode === 'day' ? 'Daily' : 'Monthly') . ' Sales & Losses – ' . rangeText($effFrom, $effTo));
}
$jsonSets = json_encode($chartSets);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Transactions & Sales - Kylyn Café</title>
    <link href='https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css' rel='stylesheet'>
    <link rel="stylesheet" href="admin.css">
    <link rel="stylesheet" href="notification.css">
    <!-- CHART.JS LIBRARY -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <style>
        /* =========================================
           🔧 MOBILE HEADER & SIDEBAR DRAWER
           ========================================= */
           .mobile-header .logo {
            margin-right: 110px;
        }
        .mobile-header { display: none; background: #161515; padding: 12px 16px; justify-content: space-between; align-items: center; position: fixed; top: 0; left: 0; width: 100%; box-sizing: border-box; z-index: 1001; box-shadow: 0 2px 10px rgba(0,0,0,0.3); }
        .mobile-header .logo { color: rgb(255, 250, 160); font-size: 20px; font-weight: 700; display: flex; align-items: center; gap: 10px; text-decoration: none; }
        .mobile-header .logo span { color: #CEB180; }
        .mobile-header .logo img { width: 30px; height: 30px; object-fit: contain; }
        .mobile-menu-btn { background: #2a2a2a; border: 1px solid #444; border-radius: 8px; color: #CEB180; font-size: 24px; cursor: pointer; padding: 5px 10px; display: flex; align-items: center; justify-content: center; }
        .sidebar-overlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.6); z-index: 1999; backdrop-filter: blur(2px); }
        .sidebar-overlay.active { display: block; }
        body.no-scroll { overflow: hidden; }

        /* Sidebar styles (pareho sa Order History) */
        button.logout-link { background: transparent; border: none; width: 100%; text-align: left; cursor: pointer; font-family: inherit; font-size: 14px; font-weight: 500; display: flex; align-items: center; gap: 12px; padding: 12px 25px; color: #ff7675; transition: all 0.3s ease; border-left: 3px solid transparent; margin-top: 20px; }
        button.logout-link:hover { background: rgba(255,118,117,0.1); color: #fff; border-left-color: #ff7675; transform: translateX(5px); }
        button.logout-link i { font-size: 20px; }
        .sidebar-brand { color: rgb(255, 250, 160); display: flex; align-items: center; gap: 10px; }
        .sidebar-brand span { color: #CEB180; }
        .sidebar-brand img { width: 35px; height: 35px; object-fit: contain; }

        /* =========================================
           💰 TRANSACTIONS STYLES
           ========================================= */
        .stats-grid { grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); margin-bottom: 30px; }
        .stat-icon.red { background: #fdeaea; color: #e74c3c; }
        #statLoss { color: #e74c3c; }

        .btn-loss { background: #e74c3c; color: #fff; padding: 10px 20px; border-radius: 8px; text-decoration: none; font-weight: 600; display: inline-flex; align-items: center; gap: 5px; font-size: 14px; white-space: nowrap; }
        .btn-loss:hover { background: #c0392b; }

        /* Period dropdowns (pareho sa dashboard) */
        .stat-head { display: flex; align-items: center; justify-content: space-between; gap: 10px; }
        .period-select { padding: 4px 10px; border: 1px solid #e5ddd0; border-radius: 20px; background: #fdfaf5; font-family: inherit; font-size: 11px; font-weight: 600; color: #8a6d3b; cursor: pointer; outline: none; }
        .period-select:hover, .period-select:focus { border-color: #CEB180; }
        .period-bar { display: flex; align-items: center; justify-content: flex-end; flex-wrap: wrap; gap: 10px; margin-bottom: 14px; }
        .period-label { font-size: 13px; font-weight: 600; color: #777; display: inline-flex; align-items: center; gap: 5px; }
        .period-select.main { font-size: 13px; padding: 8px 16px; background: #fff; }

        /* 📅 Date range (calendar) */
        .date-range { display: flex; gap: 8px; flex-wrap: wrap; }
        .date-field { display: inline-flex; align-items: center; gap: 6px; padding: 0 12px; border: 1px solid #e5ddd0; border-radius: 20px; background: #fff; cursor: pointer; }
        .date-field:focus-within { border-color: #CEB180; }
        .date-field i { color: #CEB180; font-size: 18px; }
        .date-field span { font-size: 12px; font-weight: 700; color: #8a6d3b; }
        .date-field input[type=date] { border: none; outline: none; background: transparent; padding: 8px 0; font-family: inherit; font-size: 13px; color: #444; cursor: pointer; min-width: 0; }
        .btn-apply { background: #CEB180; color: #fff; border: none; padding: 9px 18px; border-radius: 30px; cursor: pointer; font-weight: 700; font-family: inherit; font-size: 13px; display: inline-flex; align-items: center; gap: 5px; }
        .btn-apply:hover { background: #b89d6f; }
        .btn-reset { color: #999; font-size: 13px; text-decoration: none; font-weight: 600; }
        .btn-reset:hover { color: #CEB180; }
        .range-chip { display: inline-flex; align-items: center; gap: 8px; background: #fff4e5; color: #b9770e; border: 1px solid #f5deb3; padding: 8px 14px; border-radius: 20px; font-size: 13px; margin-bottom: 14px; }
        .range-chip i { font-size: 18px; }

        /* ✨ Animations */
        @keyframes riseIn { from { opacity: 0; transform: translateY(16px); } to { opacity: 1; transform: none; } }
        @keyframes titleFade { from { opacity: 0; transform: translateY(-6px); } to { opacity: 1; transform: none; } }
        .stat-card { animation: riseIn .6s ease both; transition: transform .25s ease, box-shadow .25s ease; }
        .stat-card:hover { transform: translateY(-3px); box-shadow: 0 8px 22px rgba(0,0,0,0.08); }
        .chart-container { animation: riseIn .7s ease .2s both; }
        .chart-header h3.fade-in { animation: titleFade .5s ease both; }
        .chart-empty { position: absolute; inset: 0; display: none; align-items: center; justify-content: center; text-align: center; color: #aaa; font-size: 14px; pointer-events: none; }
        @media (prefers-reduced-motion: reduce) { .stat-card, .chart-container, .chart-header h3.fade-in { animation: none !important; } }

        .chart-container { background: #fff; padding: 25px; border-radius: 15px; box-shadow: 0 4px 15px rgba(0,0,0,0.03); margin-bottom: 30px; }
        .chart-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; flex-wrap: wrap; gap: 15px; }
        .chart-header h3 { font-size: 18px; color: #333; }
        .chart-canvas-wrap { position: relative; height: 380px; width: 100%; }

        .toggle-group { display: flex; background: #f0f0f0; padding: 5px; border-radius: 10px; }
        .toggle-btn { padding: 8px 20px; border: none; background: transparent; border-radius: 8px; cursor: pointer; font-weight: 600; color: #777; transition: 0.3s; font-family: inherit; }
        .toggle-btn.active { background: #fff; color: #161515; box-shadow: 0 2px 8px rgba(0,0,0,0.1); }

        /* =========================================
           🔧 RESPONSIVE (MOBILE)
           ========================================= */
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
            .btn-loss { width: 100%; justify-content: center; box-sizing: border-box; }

            .stats-grid { grid-template-columns: 1fr !important; gap: 12px !important; margin-bottom: 20px; }
            .stat-card { min-width: 0; }
            .stat-data { min-width: 0; flex: 1; }
            .period-bar { justify-content: flex-start; }
            .period-select.main { font-size: 16px; }
            .date-range { width: 100%; flex-wrap: nowrap; }
            .date-field { flex: 1; min-width: 0; }
            .date-field input[type=date] { font-size: 16px; width: 100%; }

            .chart-container { padding: 15px; margin-bottom: 20px; }
            .chart-header { flex-direction: column; align-items: stretch; gap: 12px; margin-bottom: 15px; }
            .chart-header h3 { font-size: 16px; }
            .toggle-group { width: 100%; box-sizing: border-box; }
            .toggle-btn { flex: 1; padding: 8px 6px; font-size: 12px; }
            .chart-canvas-wrap { height: 280px; }

        }

        /* ===================== ✨ BAGONG DESIGN ===================== */
        .main-content { background: #faf7f2; }
        .topbar { background: linear-gradient(120deg, #161515 0%, #2c2620 60%, #4a3c28 100%); border-radius: 18px; padding: 24px 26px; margin-bottom: 24px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 16px; box-shadow: 0 10px 28px rgba(22,21,21,0.18); }
        .topbar .topbar-left h1 { color: #fff; margin: 0; }
        .topbar .topbar-left p { color: #d9c9a8; margin: 6px 0 0; }
        .topbar-actions { display: flex; gap: 10px; flex-wrap: wrap; }
        .btn-top { display: inline-flex; align-items: center; justify-content: center; gap: 6px; padding: 11px 20px; border-radius: 12px; border: none; font-family: inherit; font-size: 14px; font-weight: 700; text-decoration: none; cursor: pointer; transition: transform .2s, box-shadow .2s; white-space: nowrap; }
        .btn-top:hover { transform: translateY(-2px); box-shadow: 0 6px 16px rgba(0,0,0,0.3); }
        .btn-export { background: #CEB180; color: #161515; }
        .btn-view { background: #e74c3c; color: #fff; }
        @media (max-width: 768px) {
            .topbar { padding: 18px; align-items: stretch !important; }
            .topbar-actions { width: 100%; flex-direction: column; }
        }

        .stat-card { border: 1px solid #eee5d6; border-radius: 16px; position: relative; overflow: hidden; }
        .stat-card::before { content: ''; position: absolute; left: 0; top: 0; right: 0; height: 4px; background: #00b894; }
        .stat-card:nth-child(2)::before { background: #e74c3c; }
        .stat-card:nth-child(3)::before { background: #4a90e2; }
        .period-bar { background: #fff; border: 1px solid #eee5d6; border-radius: 16px; padding: 12px 16px; justify-content: flex-start; margin-bottom: 18px; }
        .chart-container { border: 1px solid #eee5d6; border-radius: 18px; }
    </style>
</head>
<body>

    <!-- MOBILE HEADER (Hamburger Menu) -->
    <div class="mobile-header">
        <button class="mobile-menu-btn" onclick="toggleSidebar()" aria-label="Toggle menu">
            <i class='bx bx-menu'></i>
        </button>
        <a href="admin_dashboard.php" class="logo">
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
            <a href="admin_dashboard.php"><i class='bx bxs-dashboard'></i> Dashboard</a>
            <a href="admin_orders.php"><i class='bx bx-receipt'></i> Manage Orders</a>
            <a href="admin_order_history.php"><i class='bx bx-history'></i> Order History</a>
            <a href="admin_products.php"><i class='bx bx-package'></i> Manage Products</a>
            <a href="inventory.php"><i class='bx bx-box'></i> Inventory</a>
            <a href="admin_transactions.php" class="active"><i class='bx bx-line-chart'></i> Transactions</a>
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
            <div class="topbar-left"><h1>Transactions & Sales</h1><p>Monitor your sales and revenue losses.</p></div>
            <div class="topbar-actions">
                <!-- Kinakabitan ng sales_export.js (id="btnExportPdf") -->
                <button type="button" class="btn-top btn-export" id="btnExportPdf"><i class='bx bx-export'></i> Export PDF</button>
                <a href="admin_losses.php" class="btn-top btn-view"><i class='bx bx-error'></i> View Losses</a>
            </div>
        </header>

        <!-- 📅 PERIOD + CALENDAR RANGE -->
        <form method="GET" class="period-bar" id="rangeForm">
            <span class="period-label"><i class='bx bx-calendar'></i> Showing</span>
            <select class="period-select main" id="periodSelect" onchange="onPeriodChange(this.value)" aria-label="Period">
                <?php foreach ($periodOptions as $k => $l): ?>
                    <option value="<?= $k ?>" <?= $k === $defaultPeriod ? 'selected' : '' ?>><?= $l ?></option>
                <?php endforeach; ?>
            </select>
            <div class="date-range">
                <label class="date-field"><i class='bx bx-calendar'></i><span>From</span>
                    <input type="date" name="date_from" id="dateFrom" value="<?= htmlspecialchars($dateFrom) ?>">
                </label>
                <label class="date-field"><i class='bx bx-calendar'></i><span>To</span>
                    <input type="date" name="date_to" id="dateTo" value="<?= htmlspecialchars($dateTo) ?>">
                </label>
            </div>
            <button type="submit" class="btn-apply"><i class='bx bx-check'></i> Apply</button>
            <?php if ($useRange): ?>
                <a href="admin_transactions.php" class="btn-reset">Reset</a>
            <?php endif; ?>
        </form>

        <?php if ($useRange): ?>
            <div class="range-chip"><i class='bx bx-calendar-check'></i> Showing sales for: <strong><?= htmlspecialchars($rangeLabel) ?></strong></div>
        <?php endif; ?>

        <section class="stats-grid">
            <div class="stat-card">
                <div class="stat-icon green"><i class='bx bx-money'></i></div>
                <div class="stat-data">
                    <div class="stat-head">
                        <span>Total Sales</span>
                    </div>
                    <h2 id="statRevenue">₱<?= number_format($defStats['revenue'], 2) ?></h2>
                </div>
            </div>
            <div class="stat-card">
                <div class="stat-icon red"><i class='bx bx-trending-down'></i></div>
                <div class="stat-data">
                    <div class="stat-head">
                        <span>Revenue Loss</span>
                    </div>
                    <h2 id="statLoss">₱<?= number_format($defStats['loss'], 2) ?></h2>
                </div>
            </div>
            <div class="stat-card">
                <div class="stat-icon blue"><i class='bx bx-wallet'></i></div>
                <div class="stat-data">
                    <div class="stat-head">
                        <span>Net Revenue</span>
                    </div>
                    <h2 id="statNet">₱<?= number_format($defStats['net'], 2) ?></h2>
                </div>
            </div>
        </section>

        <div class="chart-container">
            <div class="chart-header">
                <h3 id="chartTitle">Monthly Sales & Losses (<?= $currentYear ?>)</h3>
                <div class="toggle-group" id="toggleGroup">
                    <button class="toggle-btn active" onclick="switchChart('current', this)">This Year (<?= $currentYear ?>)</button>
                    <button class="toggle-btn" onclick="switchChart('last', this)">Last Year (<?= $lastYear ?>)</button>
                </div>
            </div>
            <div class="chart-canvas-wrap">
                <canvas id="financeChart"></canvas>
                <div class="chart-empty" id="chartEmpty"><span><i class='bx bx-bar-chart-alt-2' style="font-size:34px; display:block; margin-bottom:6px;"></i>Walang sales o loss sa napiling panahon.</span></div>
            </div>
        </div>

    </main>

    <script src="notification.js"></script>
    <!-- 📄 Export PDF (Preview / Save / Print, may Revenue Loss) -->
    <script src="sales_export.js"></script>

    <script>
        // ===== MOBILE SIDEBAR =====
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
        document.querySelectorAll('#sidebar a').forEach(a => a.addEventListener('click', closeSidebar));
        document.addEventListener('keydown', e => { if (e.key === 'Escape') closeSidebar(); });
        window.addEventListener('resize', () => { if (window.innerWidth > 768) closeSidebar(); });
        if (typeof confirmLogout !== 'function') {
            window.confirmLogout = function () {
                if (confirm("Are you sure you want to log out?")) window.location.href = 'logout.php';
            };
        }

        // ===== PERIOD STATS (Total Sales / Revenue Loss / Net Revenue) =====
        const STATS = <?= json_encode($stats) ?>;
        const USE_RANGE = <?= $useRange ? 'true' : 'false' ?>;

        function money(n) {
            return '₱' + Number(n).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        }

        // ✨ Count-up animation ng mga numero
        const shown = { revenue: 0, loss: 0, net: 0 };
        const rafs = {};
        const REDUCED = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

        function animateMoney(el, key, to) {
            cancelAnimationFrame(rafs[key]);
            const from = shown[key];
            shown[key] = to;
            if (REDUCED) { el.textContent = money(to); return; }
            const start = performance.now(), dur = 900;
            function step(now) {
                const p = Math.min(1, (now - start) / dur);
                const e = 1 - Math.pow(1 - p, 3);   // easeOutCubic
                el.textContent = money(from + (to - from) * e);
                if (p < 1) rafs[key] = requestAnimationFrame(step);
            }
            rafs[key] = requestAnimationFrame(step);
        }

        function updateStats(period) {
            const s = STATS[period];
            if (!s) return;
            animateMoney(document.getElementById('statRevenue'), 'revenue', s.revenue);
            animateMoney(document.getElementById('statLoss'), 'loss', s.loss);
            animateMoney(document.getElementById('statNet'), 'net', s.net);
            renderChart(period);   // 🔗 sumusunod ang graph sa napiling period / range
        }

        // Kapag may napiling date range at lumipat sa ibang period -> alisin ang range (reload)
        function onPeriodChange(value) {
            if (USE_RANGE && value !== 'range') {
                window.location.href = 'admin_transactions.php?period=' + encodeURIComponent(value);
                return;
            }
            updateStats(value);
        }

        // ===== 📅 DATE RANGE: limitahan ang From/To =====
        (function () {
            const from = document.getElementById('dateFrom');
            const to = document.getElementById('dateTo');
            if (!from || !to) return;
            function sync() {
                to.min = from.value || '';
                from.max = to.value || '';
            }
            from.addEventListener('change', () => { sync(); if (from.value && !to.value) to.focus(); });
            to.addEventListener('change', sync);
            sync();
        })();

        // ===== CHART (connected sa Period / Date Range) =====
        const financeData = <?= $jsonData ?>;
        const chartSets = <?= $jsonSets ?>;
        const DEFAULT_PERIOD = <?= json_encode($defaultPeriod) ?>;
        const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        let financeChart = null;
        let yearMode = 'current';

        function gradient(c, top, bottom) {
            const area = c.chart.chartArea;
            if (!area) return top;
            const g = c.chart.ctx.createLinearGradient(0, area.bottom, 0, area.top);
            g.addColorStop(0, bottom);
            g.addColorStop(1, top);
            return g;
        }

        // Kunin ang data ng graph para sa isang period
        function getView(period) {
            if (period === 'all') {
                const y = yearMode === 'current' ? financeData.currentYear : financeData.lastYear;
                return { labels: MONTHS, revenue: y.data.revenue, loss: y.data.loss,
                         title: `Monthly Sales & Losses (${y.year})`, yearly: true };
            }
            const s = chartSets[period];
            if (!s) return null;
            return { labels: s.labels, revenue: s.revenue, loss: s.loss, title: s.title, yearly: false };
        }

        function renderChart(period) {
            if (!financeChart) return;
            const v = getView(period);
            if (!v) return;

            // Year toggle: sa "All Time" lang
            document.getElementById('toggleGroup').style.display = v.yearly ? '' : 'none';

            const t = document.getElementById('chartTitle');
            t.classList.remove('fade-in'); void t.offsetWidth;
            t.textContent = v.title;
            t.classList.add('fade-in');

            const total = v.revenue.reduce((a, b) => a + b, 0) + v.loss.reduce((a, b) => a + b, 0);
            document.getElementById('chartEmpty').style.display = total === 0 ? 'flex' : 'none';

            // Magsimula sa zero para "tumataas" ang bars tuwing magpapalit
            financeChart.data.labels = v.labels;
            financeChart.data.datasets[0].data = v.labels.map(() => 0);
            financeChart.data.datasets[1].data = v.labels.map(() => 0);
            financeChart.update('none');

            financeChart.data.datasets[0].data = v.revenue;
            financeChart.data.datasets[1].data = v.loss;
            financeChart.update();
        }

        if (typeof Chart !== 'undefined') {
            if (REDUCED) Chart.defaults.animation = false;
            const ctx = document.getElementById('financeChart').getContext('2d');
            financeChart = new Chart(ctx, {
                type: 'bar',
                data: {
                    labels: [],
                    datasets: [
                        {
                            label: 'Sales (₱)',
                            data: [],
                            backgroundColor: c => gradient(c, 'rgba(85, 239, 196, 0.95)', 'rgba(85, 239, 196, 0.25)'),
                            borderColor: 'rgba(0, 184, 148, 1)',
                            hoverBackgroundColor: 'rgba(0, 184, 148, 0.95)',
                            borderWidth: 1,
                            borderRadius: 8,
                            maxBarThickness: 46
                        },
                        {
                            label: 'Revenue Loss (₱)',
                            data: [],
                            backgroundColor: c => gradient(c, 'rgba(255, 118, 117, 0.95)', 'rgba(255, 118, 117, 0.25)'),
                            borderColor: 'rgba(231, 76, 60, 1)',
                            hoverBackgroundColor: 'rgba(231, 76, 60, 0.95)',
                            borderWidth: 1,
                            borderRadius: 8,
                            maxBarThickness: 46
                        }
                    ]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    interaction: { mode: 'index', intersect: false },
                    // ✨ Staggered na pagtaas ng bars
                    animation: {
                        duration: 1000,
                        easing: 'easeOutQuart',
                        delay: ctx => (ctx.type === 'data' && ctx.mode === 'default')
                            ? Math.min(ctx.dataIndex * 40, 700) + ctx.datasetIndex * 120 : 0
                    },
                    plugins: {
                        legend: { position: 'top', labels: { usePointStyle: true, pointStyle: 'rectRounded' } },
                        tooltip: {
                            padding: 12,
                            cornerRadius: 10,
                            callbacks: { label: c => ' ' + c.dataset.label.replace(' (₱)', '') + ': ' + money(c.parsed.y) }
                        }
                    },
                    scales: {
                        x: { grid: { display: false } },
                        y: {
                            beginAtZero: true,
                            grid: { color: 'rgba(0,0,0,0.05)' },
                            ticks: { callback: v => '₱' + Number(v).toLocaleString('en-PH') }
                        }
                    }
                }
            });
        }

        // Year toggle (This Year / Last Year) - sa "All Time" view
        function switchChart(yearType, btn) {
            document.querySelectorAll('.toggle-btn').forEach(b => b.classList.remove('active'));
            btn.classList.add('active');
            yearMode = yearType;
            renderChart('all');
        }

        // (Inalis na ang lumang exportReport() - ang Export PDF ay hawak na ng sales_export.js)

        // Unang display: numero at graph ayon sa kasalukuyang period/range
        updateStats(DEFAULT_PERIOD);

    </script>
    <script>
    // Auto-update yung Notif sa Sidebar
    function checkSidebarNotif() {
        fetch('get_unread_count.php')
        .then(res => res.json())
        .then(data => {
            const badge = document.getElementById('sidebar-msg-badge');
            if (badge) {
                if(data.total > 0) {
                    badge.textContent = data.total;
                    badge.style.display = 'inline-block';
                } else {
                    badge.style.display = 'none';
                }
            }
        })
        .catch(err => console.log("Notif error:", err));
    }
    checkSidebarNotif();
    setInterval(checkSidebarNotif, 5000);
    </script>
</body>
</html>