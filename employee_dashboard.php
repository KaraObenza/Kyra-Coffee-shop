<?php
session_start();
include 'db_connect.php';
require_once 'review_widget.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'employee') {
    header("Location: login.html");
    exit;
}

// KUNIN ANG PANGALAN AT PROFILE PIC
$myId = intval($_SESSION['user_id'] ?? 0);
$userQuery = $conn->query("SELECT username, profile_pic FROM users WHERE id = $myId");
$empData = $userQuery ? $userQuery->fetch_assoc() : null;
$empName = $empData['username'] ?? 'Employee';
$empPic = $empData['profile_pic'] ?? null;

// ===================== HELPERS =====================
// SQL condition para sa date column (week = Monday-Sunday)
function periodCond($col, $period) {
    switch ($period) {
        case 'today':     return "DATE($col) = CURDATE()";
        case 'week':      return "YEARWEEK($col, 1) = YEARWEEK(CURDATE(), 1)";
        case 'lastweek':  return "YEARWEEK($col, 1) = YEARWEEK(DATE_SUB(CURDATE(), INTERVAL 7 DAY), 1)";
        case 'month':     return "(YEAR($col) = YEAR(CURDATE()) AND MONTH($col) = MONTH(CURDATE()))";
        case 'lastmonth': return "(YEAR($col) = YEAR(DATE_SUB(DATE_FORMAT(CURDATE(), '%Y-%m-01'), INTERVAL 1 MONTH)) AND MONTH($col) = MONTH(DATE_SUB(DATE_FORMAT(CURDATE(), '%Y-%m-01'), INTERVAL 1 MONTH)))";
        default:          return "1=1";
    }
}

function valid_date($d) {
    $d = trim((string)$d);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) return '';
    return checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4)) ? $d : '';
}
function dshift($d, $n) {
    $x = new DateTime($d, new DateTimeZone('UTC'));
    $x->modify(($n >= 0 ? '+' : '') . $n . ' day');
    return $x->format('Y-m-d');
}
function dfmt($d, $f = 'M d') {
    return (new DateTime($d, new DateTimeZone('UTC')))->format($f);
}
function rangeText($a, $b) {
    if ($a === $b) return dfmt($a, 'M d, Y');
    if (substr($a, 0, 4) === substr($b, 0, 4)) return dfmt($a, 'M d') . ' – ' . dfmt($b, 'M d, Y');
    return dfmt($a, 'M d, Y') . ' – ' . dfmt($b, 'M d, Y');
}

// Petsa ayon sa database (para pareho ang "today" ng lahat ng query)
$dr = $conn->query("SELECT CURDATE() AS today, DATE_SUB(CURDATE(), INTERVAL WEEKDAY(CURDATE()) DAY) AS wk")->fetch_assoc();
$today   = $dr['today'];
$wkStart = $dr['wk'];

// ===================== 📅 PREVIOUS TOTAL ORDERS (AJAX) =====================
if (($_GET['ajax'] ?? '') === 'history') {
    header('Content-Type: application/json; charset=utf-8');
    $from = valid_date($_GET['from'] ?? '');
    $to   = valid_date($_GET['to'] ?? '');
    if ($from === '' || $to === '') { echo json_encode(['ok' => false, 'error' => 'Pumili ng From at To date.']); exit; }
    if ($from > $to) { $t = $from; $from = $to; $to = $t; }
    if ($to > $today) $to = $today;
    if ($from > $to) $from = $to;
    $span = (new DateTime($from))->diff(new DateTime($to))->days + 1;
    if ($span > 366) { echo json_encode(['ok' => false, 'error' => 'Hanggang 1 taon lang ang puwedeng piliin.']); exit; }

    $st = $conn->prepare("SELECT DATE(created_at) AS d, COUNT(*) AS orders
                          FROM orders
                          WHERE created_at >= ? AND created_at < DATE_ADD(?, INTERVAL 1 DAY)
                          GROUP BY DATE(created_at)");
    $fromTs = $from . ' 00:00:00';
    $st->bind_param('ss', $fromTs, $to);
    $st->execute();
    $res = $st->get_result();
    $map = [];
    if ($res) while ($r = $res->fetch_assoc()) $map[$r['d']] = (int)$r['orders'];

    $rows = []; $tOrders = 0;
    for ($d = $to; $d >= $from; $d = dshift($d, -1)) {
        $o = $map[$d] ?? 0;
        $rows[] = ['date' => $d, 'orders' => $o];
        $tOrders += $o;
    }
    echo json_encode(['ok' => true, 'from' => $from, 'to' => $to, 'rows' => $rows, 'totals' => ['orders' => $tOrders]]);
    exit;
}

// ===================== PERIODS (Total Orders / Rating / Reviews) =====================
// Default = Today. Available ang All Time pero hindi ito ang unang display.
$periods = ['today' => 'Today', 'week' => 'This Week', 'month' => 'This Month', 'all' => 'All Time'];
$defaultPeriod = 'today';

// Mga order na hindi binibilang sa best sellers
$excludedStatuses = "'cancelled','canceled','rejected'";

// Hinahanap ang column ng image sa reviews table (image / review_image / photo / etc.)
$reviewImageCol = null;
$rcols = $conn->query("SHOW COLUMNS FROM reviews");
if ($rcols) {
    while ($col = $rcols->fetch_assoc()) {
        if (preg_match('/image|img|photo|picture|attachment|media/i', $col['Field'])) {
            $reviewImageCol = $col['Field'];
            break;
        }
    }
}

function parseReviewImages($val) {
    $val = trim((string)$val);
    if ($val === '') return [];
    if ($val[0] === '[') {
        $arr = json_decode($val, true);
        $list = is_array($arr) ? $arr : [];
    } else {
        $list = preg_split('/[,|;]+/', $val);
    }
    $out = [];
    foreach ($list as $p) {
        $p = trim((string)$p);
        if ($p === '' || preg_match('/^\s*(javascript|data):/i', $p)) continue;
        $out[] = $p;
    }
    return $out;
}

// Reviews na 1 month lang ang tagal
$reviewAge = "created_at >= DATE_SUB(NOW(), INTERVAL 1 MONTH)";

$stats = [];
$reviewsByPeriod = [];
foreach ($periods as $key => $label) {
    // Total Orders
    $c = periodCond('created_at', $key);
    $orders = $conn->query("SELECT COUNT(*) as c FROM orders WHERE $c")->fetch_assoc()['c'] ?? 0;

    // Average product rating (1 month lang ang binibilang)
    $ratingRow = $conn->query("SELECT AVG(product_rating) as r, COUNT(*) as n FROM reviews
                               WHERE product_rating > 0 AND $reviewAge AND $c")->fetch_assoc();

    $stats[$key] = [
        'orders' => (int)$orders,
        'rating' => $ratingRow['r'] !== null ? round((float)$ratingRow['r'], 1) : null,
        'rated'  => (int)($ratingRow['n'] ?? 0)
    ];

    // Recent reviews (3 pinakabago sa period na ito, hanggang 1 month lang)
    $rvc = periodCond('r.created_at', $key) . " AND r.created_at >= DATE_SUB(NOW(), INTERVAL 1 MONTH)";
    $rv = $conn->query("
        SELECT r.*, u.username,
               COALESCE(NULLIF(u.profile_pic, ''), NULLIF(u.profile_image, '')) AS reviewer_pic,
               ru.username AS replier_name
        FROM reviews r
        JOIN users u ON r.customer_id = u.id
        LEFT JOIN users ru ON r.replied_by = ru.id
        WHERE $rvc
        ORDER BY r.created_at DESC LIMIT 3
    ");
    $list = [];
    if ($rv) { while ($row = $rv->fetch_assoc()) $list[] = $row; }
    $reviewsByPeriod[$key] = $list;
}
$defStats = $stats[$defaultPeriod];

// ===================== 🏆 BEST SELLERS =====================
// Totoong products lang ang binibilang: walang add-ons/options (hal. "Blueberry (Sugar: 5cc)"),
// walang custom drinks, at walang cancelled orders. (Kapareho ng admin)
function topSellers($conn, $cond, $limit = 5) {
    global $excludedStatuses;
    $res = $conn->query("
        SELECT oi.product_name AS name, SUM(oi.quantity) AS total_sold, SUM(oi.price) AS revenue
        FROM order_items oi
        JOIN orders o ON oi.order_id = o.id
        WHERE o.status NOT IN ($excludedStatuses)
          AND $cond
          AND oi.product_name IN (SELECT name FROM products)
          AND oi.product_name NOT LIKE '%(Sugar:%'
          AND oi.product_name NOT LIKE '%(Drink)%'
          AND oi.product_name NOT LIKE '%(Food)%'
          AND oi.product_name NOT LIKE 'Custom %'
        GROUP BY oi.product_name
        ORDER BY total_sold DESC, revenue DESC, oi.product_name ASC
        LIMIT " . intval($limit));
    $rows = [];
    if ($res) while ($b = $res->fetch_assoc()) {
        $rows[] = ['name' => $b['name'], 'sold' => (int)$b['total_sold']];
    }
    return $rows;
}

// Saklaw ng bawat petsa (para sa caption)
$moStart = substr($today, 0, 7) . '-01';
$moEnd   = dfmt($moStart, 'Y-m-t');
$lmEnd   = dshift($moStart, -1);
$lmStart = substr($lmEnd, 0, 7) . '-01';

// 1) Top Best Sellers: weekly / monthly lang (walang "today")
$sellerSets = [
    'week'      => ['label' => 'This Week',  'range' => rangeText($wkStart, dshift($wkStart, 6)), 'final' => false, 'rows' => topSellers($conn, periodCond('o.created_at', 'week'))],
    'lastweek'  => ['label' => 'Last Week',  'range' => rangeText(dshift($wkStart, -7), dshift($wkStart, -1)), 'final' => true,  'rows' => topSellers($conn, periodCond('o.created_at', 'lastweek'))],
    'month'     => ['label' => 'This Month', 'range' => rangeText($moStart, $moEnd), 'final' => false, 'rows' => topSellers($conn, periodCond('o.created_at', 'month'))],
    'lastmonth' => ['label' => 'Last Month', 'range' => rangeText($lmStart, $lmEnd), 'final' => true,  'rows' => topSellers($conn, periodCond('o.created_at', 'lastmonth'))],
];

// 2) Ngayong araw: PARTIAL list (hindi pa final, final na bukas)
$todaySellers = topSellers($conn, periodCond('o.created_at', 'today'));

// 3) Per day: best seller ng bawat nakaraang araw (hindi kasama ang ngayon)
$byDay = [];
$dres = $conn->query("
    SELECT DATE(o.created_at) AS d, oi.product_name AS name, SUM(oi.quantity) AS sold, SUM(oi.price) AS revenue
    FROM order_items oi
    JOIN orders o ON oi.order_id = o.id
    WHERE o.status NOT IN ($excludedStatuses)
      AND o.created_at >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
      AND o.created_at < CURDATE()
      AND oi.product_name IN (SELECT name FROM products)
      AND oi.product_name NOT LIKE '%(Sugar:%'
      AND oi.product_name NOT LIKE '%(Drink)%'
      AND oi.product_name NOT LIKE '%(Food)%'
      AND oi.product_name NOT LIKE 'Custom %'
    GROUP BY d, oi.product_name
    ORDER BY d DESC, sold DESC, revenue DESC, oi.product_name ASC
");
if ($dres) while ($r = $dres->fetch_assoc()) {
    if (!isset($byDay[$r['d']])) $byDay[$r['d']] = [];
    if (count($byDay[$r['d']]) < 3) $byDay[$r['d']][] = ['name' => $r['name'], 'sold' => (int)$r['sold']];
}
$dailyList = [];
for ($i = 1; $i <= 30; $i++) {
    $d = dshift($today, -$i);
    $dailyList[] = ['date' => $d, 'top' => $byDay[$d] ?? []];
}

$jf = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Employee Dashboard - Kylyn Café</title>
    <link href='https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css' rel='stylesheet'>
    <link rel="stylesheet" href="admin.css">
    <link rel="stylesheet" href="notification.css">
    <style>
        /* ===== SIDEBAR (kapareho ng admin) ===== */
        .sidebar-brand { color: rgb(255, 250, 160); display: flex; align-items: center; gap: 10px; }
        .sidebar-brand span { color: #CEB180; }
        .sidebar-brand img { width: 35px; height: 35px; object-fit: contain; }

        button.logout-link {
            background: transparent; border: none; width: 100%; text-align: left; cursor: pointer;
            font-family: inherit; font-size: 14px; font-weight: 500; display: flex; align-items: center;
            gap: 12px; padding: 12px 25px; color: #ff7675; transition: all 0.3s ease;
            border-left: 3px solid transparent; margin-top: 20px;
        }
        button.logout-link:hover { background: rgba(255, 118, 117, 0.1); color: #fff; border-left-color: #ff7675; transform: translateX(5px); }
        button.logout-link i { font-size: 20px; transition: all 0.3s ease; }
        button.logout-link:hover i { transform: scale(1.2) rotate(-10deg); color: #ff7675; }

        /* ===== TOPBAR PROFILE ===== */
        .topbar-profile { text-decoration: none; cursor: pointer; display: flex; align-items: center; gap: 10px; background: #fff; padding: 5px 15px 5px 20px; border-radius: 30px; box-shadow: 0 2px 10px rgba(0,0,0,0.05); transition: 0.3s; }
        .topbar-profile:hover { transform: translateY(-2px); box-shadow: 0 4px 15px rgba(0,0,0,0.1); }
        .topbar-profile span { font-weight: 600; color: #161515; }
        .topbar-pic { width: 35px; height: 35px; border-radius: 50%; object-fit: cover; border: 2px solid #CEB180; }

        /* ===== STATS ===== */
        .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 20px; margin-bottom: 25px; }
        .stat-card { background: #fff; border-radius: 15px; padding: 20px; display: flex; align-items: center; gap: 15px; box-shadow: 0 4px 15px rgba(0,0,0,0.03); }
        .stat-icon { width: 50px; height: 50px; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 24px; flex-shrink: 0; }
        .stat-icon.pending { background: #fff4e5; color: #f39c12; }
        .stat-icon.preparing { background: #fdf0e6; color: #d35400; }
        .stat-icon.ready { background: #e8f8f5; color: #00b894; }
        .stat-icon.completed { background: #f0f3f4; color: #2c3e50; }
        .stat-icon.orders { background: #fdf6e3; color: #CEB180; }
        .stat-icon.rating { background: #e3f2fd; color: #0984e3; }
        .stat-data { min-width: 0; flex: 1; }
        .stat-data span { font-size: 13px; color: #777; }
        .stat-data h2 { font-size: 26px; margin: 4px 0 0; color: #161515; font-variant-numeric: tabular-nums; }
        .stat-sub { display: block; font-size: 11px; color: #999; margin-top: 2px; }

        /* ===== PERIOD DROPDOWN ===== */
        .period-bar { display: flex; align-items: center; justify-content: flex-end; gap: 10px; margin-bottom: 14px; }
        .period-label { font-size: 13px; font-weight: 600; color: #777; display: inline-flex; align-items: center; gap: 5px; }
        .period-select { padding: 8px 16px; border: 1px solid #e5ddd0; border-radius: 20px; background: #fff; font-family: inherit; font-size: 13px; font-weight: 600; color: #8a6d3b; cursor: pointer; outline: none; }
        .period-select:hover, .period-select:focus { border-color: #CEB180; }

        /* ===== TAGS / CAPTIONS ===== */
        .card-header.split { display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; }
        .tag { display: inline-block; font-size: 11px; font-weight: 700; padding: 3px 10px; border-radius: 20px; white-space: nowrap; }
        .tag.partial { background: #fff4e5; color: #e67e22; }
        .tag.final { background: #e8f8f5; color: #00a383; }
        .tag.live { background: #e3f2fd; color: #0984e3; }
        .caption { font-size: 12px; color: #999; margin: 0 0 12px; display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
        .muted { color: #999; }
        .center { text-align: center; }

        /* ===== BEST SELLERS ===== */
        .seller-rank { display: inline-flex; align-items: center; justify-content: center; width: 24px; height: 24px; border-radius: 50%; background: #f5efe2; color: #8a6d3b; font-size: 12px; font-weight: 700; margin-right: 8px; }
        .seller-rank.top1 { background: #CEB180; color: #fff; }
        .daily-sub { display: block; font-size: 11px; color: #999; margin-top: 3px; }
        .scroll-box { max-height: 380px; overflow-y: auto; }

        /* ===== PREVIOUS TOTAL ORDERS ===== */
        .hist-card { margin-bottom: 25px; }
        .chips { display: flex; gap: 8px; flex-wrap: wrap; }
        .chip { padding: 8px 14px; border: 1px solid #e5ddd0; background: #fff; border-radius: 20px; font-size: 12px; font-weight: 700; color: #8a6d3b; cursor: pointer; font-family: inherit; transition: .2s; }
        .chip:hover { background: #f5efe2; }
        .chip.active { background: #CEB180; color: #fff; border-color: #CEB180; }
        .hist-bar { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; margin: 12px 0 14px; }
        .date-range { display: flex; gap: 8px; flex-wrap: wrap; }
        .date-field { display: inline-flex; align-items: center; gap: 6px; padding: 0 12px; border: 1px solid #e5ddd0; border-radius: 20px; background: #fff; cursor: pointer; }
        .date-field:focus-within { border-color: #CEB180; }
        .date-field i { color: #CEB180; font-size: 18px; }
        .date-field span { font-size: 12px; font-weight: 700; color: #8a6d3b; }
        .date-field input[type=date] { border: none; outline: none; background: transparent; padding: 8px 0; font-family: inherit; font-size: 13px; color: #444; cursor: pointer; min-width: 0; }
        .btn-apply { background: #CEB180; color: #fff; border: none; padding: 9px 18px; border-radius: 30px; cursor: pointer; font-weight: 700; font-family: inherit; font-size: 13px; display: inline-flex; align-items: center; gap: 5px; }
        .btn-apply:hover { background: #b89d6f; }
        .hist-sum { display: flex; gap: 10px; flex-wrap: wrap; margin-bottom: 12px; }
        .hist-pill { background: #fdf6e3; border-radius: 10px; padding: 8px 14px; font-size: 13px; color: #666; }
        .hist-pill strong { color: #161515; }
        .hist-table { width: 100%; border-collapse: collapse; }
        .hist-table th { text-align: left; font-size: 12px; text-transform: uppercase; letter-spacing: .4px; color: #999; padding: 10px 12px; border-bottom: 1px solid #f0ebe0; position: sticky; top: 0; background: #fff; }
        .hist-table td { padding: 11px 12px; font-size: 13px; color: #444; border-bottom: 1px solid #f7f3ea; }
        .hist-table .num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; font-weight: 700; color: #161515; }
        .hist-table th.num { color: #999; font-weight: 600; }

        /* ===== REVIEWS ===== */
        .review-item { background: #fafafa; padding: 15px; border-radius: 10px; border: 1px solid #eee; }
        .review-top { display: flex; align-items: center; gap: 12px; margin-bottom: 10px; }
        .review-avatar { width: 42px; height: 42px; border-radius: 50%; object-fit: cover; border: 2px solid #CEB180; flex-shrink: 0; background: #CEB180; }
        .review-avatar.initials { display: flex; align-items: center; justify-content: center; color: #fff; font-weight: 700; font-size: 16px; }
        .review-user { flex: 1; min-width: 0; }
        .review-user strong { display: block; font-size: 14px; color: #161515; }
        .review-user small { color: #999; font-size: 11px; }
        .review-stars { color: #e67e22; font-size: 15px; white-space: nowrap; }
        .review-stars .off { color: #ddd; }
        .review-text { font-size: 13px; color: #666; font-style: italic; margin: 0 0 4px; word-break: break-word; }
        .review-images { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 10px; }
        .review-images img { width: 76px; height: 76px; object-fit: cover; border-radius: 8px; border: 1px solid #eee; cursor: zoom-in; transition: 0.2s; }
        .review-images img:hover { transform: scale(1.05); box-shadow: 0 4px 12px rgba(0,0,0,0.15); }
        .rev-block { display: none; flex-direction: column; gap: 15px; }
        .rev-block.active { display: flex; }

        .lightbox { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.8); z-index: 10000; align-items: center; justify-content: center; cursor: zoom-out; }
        .lightbox.active { display: flex; }
        .lightbox img { max-width: 90%; max-height: 90%; border-radius: 10px; box-shadow: 0 10px 40px rgba(0,0,0,0.5); }

        .card { min-width: 0; }

        /* ===== MOBILE HEADER & DRAWER ===== */
        .mobile-header {
            display: none; background: #161515; padding: 12px 16px;
            justify-content: space-between; align-items: center;
            position: fixed; top: 0; left: 0; width: 100%; box-sizing: border-box;
            z-index: 1001; box-shadow: 0 2px 10px rgba(0,0,0,0.3);
        }
        .mobile-header .logo { color: rgb(255, 250, 160); font-size: 20px; font-weight: 700; display: flex; align-items: center; gap: 10px; text-decoration: none; }
        .mobile-header .logo span { color: #CEB180; }
        .mobile-header .logo {
            margin-right: 110px;
        }
        .mobile-header .logo img { width: 30px; height: 30px; object-fit: contain; }
        .mobile-menu-btn { background: #2a2a2a; border: 1px solid #444; border-radius: 8px; color: #CEB180; font-size: 24px; cursor: pointer; padding: 5px 10px; display: flex; align-items: center; justify-content: center; }
        .sidebar-overlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.6); z-index: 1999; backdrop-filter: blur(2px); }
        .sidebar-overlay.active { display: block; }
        body.no-scroll { overflow: hidden; }

        @media (max-width: 900px) {
            .dashboard-grid { grid-template-columns: 1fr !important; gap: 20px !important; }
            .qa-card { order: -1; }
        }

        @media (max-width: 768px) {
            .sidebar {
                position: fixed !important; top: 0 !important; left: 0 !important;
                width: 260px !important; max-width: 82vw !important;
                height: 100vh !important; height: 100dvh !important;
                overflow-y: auto !important; overflow-x: hidden !important;
                padding-bottom: 30px !important; box-sizing: border-box;
                transform: translateX(-100%); transition: transform 0.3s ease;
                z-index: 2000 !important; -webkit-overflow-scrolling: touch;
            }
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
            .topbar-right { width: 100%; }
            .topbar-profile { padding: 5px 12px 5px 15px; max-width: 100%; box-sizing: border-box; }
            .topbar-profile span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 150px; }

            .stats-grid { grid-template-columns: 1fr 1fr; gap: 12px; margin-bottom: 20px; }
            .stat-card { padding: 14px; gap: 10px; flex-direction: column; align-items: flex-start; }
            .stat-icon { width: 42px; height: 42px; font-size: 20px; }
            .stat-data h2 { font-size: 22px; }
            .stat-data span { font-size: 12px; }
            .period-bar { justify-content: space-between; }
            .period-select { font-size: 16px; }

            .date-range { width: 100%; flex-wrap: nowrap; }
            .date-field { flex: 1; min-width: 0; }
            .date-field input[type=date] { font-size: 16px; width: 100%; }
            .btn-apply { width: 100%; justify-content: center; }

            .card { padding: 15px !important; overflow-x: auto; }
            .card-header { flex-wrap: wrap; gap: 8px; }
            .data-table { min-width: 0; }

            .review-top { flex-wrap: wrap; }
            .review-stars { width: 100%; padding-left: 54px; box-sizing: border-box; }
            .review-images img { width: 64px; height: 64px; }
        }
    </style>
</head>
<body>

    <!-- MOBILE HEADER (Hamburger Menu) -->
    <div class="mobile-header">
        <button class="mobile-menu-btn" onclick="toggleSidebar()" aria-label="Toggle menu">
            <i class='bx bx-menu'></i>
        </button>
        <a href="employee_dashboard.php" class="logo">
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
            <a href="employee_dashboard.php" class="active"><i class='bx bxs-dashboard'></i> Dashboard</a>
            <a href="employee_orders.php"><i class='bx bx-receipt'></i> Manage Orders</a>
            <a href="employee_order_history.php"><i class='bx bx-history'></i> Order History</a>
            <a href="inventory.php"><i class='bx bx-box'></i> Inventory</a>
            <a href="messages.php" id="nav-messages"><i class='bx bx-message-dots'></i> Messages <span id="sidebar-msg-badge" style="display:none; background: #e74c3c; color: #fff; font-size: 11px; padding: 2px 6px; border-radius: 10px; margin-left: auto;"></span></a>

            <div class="menu-label" style="margin-top: 20px;">ACCOUNT</div>
            <a href="employee_profile.php"><i class='bx bx-user-circle'></i> My Profile</a>

            <button type="button" onclick="confirmLogout()" class="logout-link">
                <i class='bx bx-log-out'></i> Logout
            </button>
        </div>
    </aside>

    <main class="main-content">
        <header class="topbar">
            <div class="topbar-left">
                <h1>Employee Dashboard</h1>
                <p>Welcome back, <strong><?= htmlspecialchars($empName) ?>!</strong></p>
            </div>

            <div class="topbar-right">
                <a href="employee_profile.php" class="topbar-profile">
                    <span><?= htmlspecialchars($empName) ?></span>
                    <?php if ($empPic): ?>
                        <img src="<?= htmlspecialchars($empPic) ?>" alt="Profile" class="topbar-pic">
                    <?php else: ?>
                        <i class='bx bx-user-circle' style="font-size: 32px; color: #CEB180;"></i>
                    <?php endif; ?>
                </a>
            </div>
        </header>

        <!-- LIVE STATS (real-time) -->
        <section class="stats-grid">
            <div class="stat-card">
                <div class="stat-icon pending"><i class='bx bx-time-five'></i></div>
                <div class="stat-data"><span>Pending Orders</span><h2 id="statPending">0</h2></div>
            </div>
            <div class="stat-card">
                <div class="stat-icon preparing"><i class='bx bx-coffee-togo'></i></div>
                <div class="stat-data"><span>Preparing</span><h2 id="statPreparing">0</h2></div>
            </div>
            <div class="stat-card">
                <div class="stat-icon ready"><i class='bx bx-check-circle'></i></div>
                <div class="stat-data"><span>Ready for Pickup</span><h2 id="statReady">0</h2></div>
            </div>
            <div class="stat-card">
                <div class="stat-icon completed"><i class='bx bx-package'></i></div>
                <div class="stat-data"><span>Completed Today</span><h2 id="statCompleted">0</h2></div>
            </div>
        </section>

        <!-- PERIOD DROPDOWN (Total Orders, Rating, Reviews): Today ang default -->
        <div class="period-bar">
            <span class="period-label"><i class='bx bx-calendar'></i> Showing</span>
            <select class="period-select" id="periodSelect" onchange="applyPeriod(this.value)" aria-label="Period">
                <?php foreach ($periods as $k => $l): ?>
                    <option value="<?= $k ?>" <?= $k === $defaultPeriod ? 'selected' : '' ?>><?= $l ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <section class="stats-grid">
            <div class="stat-card">
                <div class="stat-icon orders"><i class='bx bx-receipt'></i></div>
                <div class="stat-data"><span>Total Orders</span><h2 id="statOrders"><?= $defStats['orders'] ?></h2></div>
            </div>
            <div class="stat-card">
                <div class="stat-icon rating"><i class='bx bx-star'></i></div>
                <div class="stat-data">
                    <span>Avg Rating</span>
                    <h2 id="statRating"><?= $defStats['rating'] !== null ? number_format($defStats['rating'], 1) . ' / 5' : '— / 5' ?></h2>
                    <small class="stat-sub" id="statRatingSub"><?= $defStats['rated'] ?> review<?= $defStats['rated'] == 1 ? '' : 's' ?></small>
                </div>
            </div>
        </section>

        <!-- 📅 PREVIOUS TOTAL ORDERS -->
        <div class="card hist-card">
            <div class="card-header split">
                <h3>Previous Orders</h3>
                <span class="tag live" id="histRange">—</span>
            </div>
            <div class="chips" id="histChips">
                <button type="button" class="chip" data-q="yesterday">Yesterday</button>
                <button type="button" class="chip active" data-q="last7">Last 7 Days</button>
                <button type="button" class="chip" data-q="lastweek">Last Week</button>
                <button type="button" class="chip" data-q="lastmonth">Last Month</button>
            </div>
            <div class="hist-bar">
                <div class="date-range">
                    <label class="date-field"><i class='bx bx-calendar'></i><span>From</span>
                        <input type="date" id="histFrom">
                    </label>
                    <label class="date-field"><i class='bx bx-calendar'></i><span>To</span>
                        <input type="date" id="histTo">
                    </label>
                </div>
                <button type="button" class="btn-apply" id="histApply"><i class='bx bx-check'></i> Apply</button>
            </div>
            <div class="hist-sum">
                <div class="hist-pill">Total Orders: <strong id="histOrders">0</strong></div>
            </div>
            <div class="scroll-box">
                <table class="hist-table">
                    <thead><tr><th>Date</th><th class="num">Orders</th></tr></thead>
                    <tbody id="histBody"></tbody>
                </table>
            </div>
        </div>

        <div class="dashboard-grid">
            <div style="display: flex; flex-direction: column; gap: 25px; min-width: 0;">

                <!-- 🏆 TOP BEST SELLERS: weekly / monthly lang -->
                <div class="card">
                    <div class="card-header split">
                        <h3>Top Best Sellers</h3>
                        <select class="period-select" id="sellerSelect" onchange="renderMainSellers(this.value)" aria-label="Best sellers period">
                            <?php foreach ($sellerSets as $k => $s): ?>
                                <option value="<?= $k ?>" <?= $k === 'week' ? 'selected' : '' ?>><?= htmlspecialchars($s['label']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <p class="caption"><span id="sellerRange"></span> <span class="tag" id="sellerTag"></span></p>
                    <table class="data-table">
                        <thead><tr><th>Product</th><th>Sold</th></tr></thead>
                        <tbody id="sellersBody"></tbody>
                    </table>
                </div>

                <!-- 🕒 NGAYONG ARAW: PARTIAL LIST -->
                <div class="card">
                    <div class="card-header split">
                        <h3>Today's Best Sellers</h3>
                        <span class="tag partial">Partial</span>
                    </div>
                    <p class="caption">The list for today isn't final yet. The system will select it tomorrow, and it will appear in 'Daily Best Sellers</p>
                    <table class="data-table">
                        <thead><tr><th>Product</th><th>Sold</th></tr></thead>
                        <tbody id="todayBody"></tbody>
                    </table>
                </div>

                <!-- 📆 DAILY BEST SELLERS (bawat araw, final) -->
                <div class="card">
                    <div class="card-header split">
                        <h3>Daily Best Sellers</h3>
                        <select class="period-select" id="dailySelect" onchange="renderDaily(+this.value)" aria-label="Days to show">
                            <option value="7" selected>Last 7 Days</option>
                            <option value="14">Last 14 Days</option>
                            <option value="30">Last 30 Days</option>
                        </select>
                    </div>
                    <p class="caption">The final bestseller for each day, posted the next day.</p>
                    <div class="scroll-box">
                        <table class="hist-table">
                            <thead><tr><th>Date</th><th>Best Seller</th><th class="num">Sold</th></tr></thead>
                            <tbody id="dailyBody"></tbody>
                        </table>
                    </div>
                </div>

                <div class="card">
                    <div class="card-header"><h3>Recent Reviews</h3></div>
                    <?php foreach ($periods as $k => $l): ?>
                        <div class="rev-block <?= $k === $defaultPeriod ? 'active' : '' ?>" data-period="<?= $k ?>">
                            <?php if (count($reviewsByPeriod[$k]) > 0): ?>
                                <?php foreach ($reviewsByPeriod[$k] as $r) { renderReviewCard($r, $reviewImageCol, true); } ?>
                            <?php else: ?>
                                <p style="text-align: center; color: #999; margin: 0;">No reviews for this period yet.</p>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="card qa-card" style="height: fit-content;">
                <div class="card-header"><h3>Quick Actions</h3></div>
                <div class="quick-actions">
                    <a href="employee_orders.php" class="action-btn"><i class='bx bx-receipt'></i> Manage Orders</a>
                    <a href="inventory.php" class="action-btn"><i class='bx bx-box'></i> View Inventory</a>
                </div>
            </div>
        </div>
    </main>

    <!-- LIGHTBOX PARA SA REVIEW PHOTOS -->
    <div class="lightbox" id="lightbox" onclick="this.classList.remove('active')">
        <img src="" alt="Review photo" id="lightboxImg">
    </div>

    <!-- REVIEW CARD (expand + reply) -->
    <?php reviewWidgetAssets(); ?>

    <script src="notification.js"></script>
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
        window.addEventListener('resize', () => { if (window.innerWidth > 768) closeSidebar(); });

        // ===== LOGOUT CONFIRMATION POPUP =====
        function confirmLogout() {
            if (typeof showNotification === 'function') {
                showNotification('warning', 'Logout', 'Sigurado ka bang gusto mong mag-logout?', {
                    buttons: [
                        { text: 'Cancel', type: 'secondary', action: 'close' },
                        { text: 'Yes, Logout', type: 'primary', action: () => { window.location.href = 'logout.php'; } }
                    ]
                });
            } else if (confirm('Sigurado ka bang gusto mong mag-logout?')) {
                window.location.href = 'logout.php';
            }
        }

        // ===== DATA GALING SA SERVER =====
        const STATS         = <?= json_encode($stats, $jf) ?>;
        const SELLER_SETS   = <?= json_encode($sellerSets, $jf) ?>;
        const TODAY_SELLERS = <?= json_encode($todaySellers, $jf) ?>;
        const DAILY         = <?= json_encode($dailyList, $jf) ?>;
        const TODAY         = <?= json_encode($today) ?>;

        // ===== TOTAL ORDERS / RATING / REVIEWS =====
        function applyPeriod(period) {
            const s = STATS[period];
            if (s) {
                document.getElementById('statOrders').textContent = s.orders;
                document.getElementById('statRating').textContent = (s.rating !== null ? Number(s.rating).toFixed(1) : '—') + ' / 5';
                document.getElementById('statRatingSub').textContent = s.rated + ' review' + (s.rated === 1 ? '' : 's');
            }
            document.querySelectorAll('.rev-block').forEach(b => b.classList.toggle('active', b.dataset.period === period));
        }

        // ===== BEST SELLERS (generic) =====
        function fillSellers(bodyId, list, emptyText) {
            const body = document.getElementById(bodyId);
            body.innerHTML = '';

            if (!list || list.length === 0) {
                const tr = document.createElement('tr');
                const td = document.createElement('td');
                td.colSpan = 2;
                td.style.cssText = 'text-align:center; color:#999;';
                td.textContent = emptyText;
                tr.appendChild(td);
                body.appendChild(tr);
                return;
            }

            list.forEach((item, i) => {
                const tr = document.createElement('tr');

                const tdName = document.createElement('td');
                const rank = document.createElement('span');
                rank.className = 'seller-rank' + (i === 0 ? ' top1' : '');
                rank.textContent = i + 1;
                const strong = document.createElement('strong');
                strong.textContent = item.name;
                tdName.appendChild(rank);
                tdName.appendChild(strong);

                const tdSold = document.createElement('td');
                const badge = document.createElement('span');
                badge.className = 'badge ready';
                badge.textContent = item.sold + (item.sold === 1 ? ' item' : ' items');
                tdSold.appendChild(badge);

                tr.appendChild(tdName);
                tr.appendChild(tdSold);
                body.appendChild(tr);
            });
        }

        // Top Best Sellers (weekly / monthly)
        function renderMainSellers(key) {
            const set = SELLER_SETS[key];
            if (!set) return;
            document.getElementById('sellerRange').textContent = set.range;
            const tag = document.getElementById('sellerTag');
            tag.textContent = set.final ? 'Final' : 'In progress';
            tag.className = 'tag ' + (set.final ? 'final' : 'partial');
            fillSellers('sellersBody', set.rows, 'No sales data for this period yet.');
        }
        renderMainSellers('week');

        // Ngayong araw (partial)
        fillSellers('todayBody', TODAY_SELLERS, 'Wala pang benta ngayong araw.');

        // ===== DAILY BEST SELLERS =====
        function fmtDay(s) {
            return new Date(s + 'T00:00:00Z').toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: '2-digit', year: 'numeric', timeZone: 'UTC' });
        }
        function renderDaily(n) {
            const body = document.getElementById('dailyBody');
            body.innerHTML = '';
            DAILY.slice(0, n).forEach(day => {
                const tr = document.createElement('tr');

                const tdDate = document.createElement('td');
                tdDate.textContent = fmtDay(day.date);

                const tdName = document.createElement('td');
                const tdSold = document.createElement('td');
                tdSold.className = 'num';

                if (day.top.length === 0) {
                    tdName.className = 'muted';
                    tdName.textContent = 'No sales';
                    tdSold.textContent = '—';
                } else {
                    const strong = document.createElement('strong');
                    strong.textContent = day.top[0].name;
                    tdName.appendChild(strong);
                    if (day.top.length > 1) {
                        const sub = document.createElement('small');
                        sub.className = 'daily-sub';
                        sub.textContent = 'Next: ' + day.top.slice(1).map((t, i) => (i + 2) + '. ' + t.name + ' (' + t.sold + ')').join(' · ');
                        tdName.appendChild(sub);
                    }
                    tdSold.textContent = day.top[0].sold;
                }

                tr.appendChild(tdDate);
                tr.appendChild(tdName);
                tr.appendChild(tdSold);
                body.appendChild(tr);
            });
        }
        renderDaily(7);

        // ===== PREVIOUS TOTAL ORDERS =====
        function ymd(d) { return d.getUTCFullYear() + '-' + String(d.getUTCMonth() + 1).padStart(2, '0') + '-' + String(d.getUTCDate()).padStart(2, '0'); }
        function addDays(s, n) { const d = new Date(s + 'T00:00:00Z'); d.setUTCDate(d.getUTCDate() + n); return ymd(d); }

        const YESTERDAY = addDays(TODAY, -1);
        const histFrom = document.getElementById('histFrom');
        const histTo = document.getElementById('histTo');
        histFrom.max = YESTERDAY;
        histTo.max = YESTERDAY;

        function quickRange(k) {
            if (k === 'yesterday') return [YESTERDAY, YESTERDAY];
            if (k === 'last7') return [addDays(TODAY, -7), YESTERDAY];
            const dow = new Date(TODAY + 'T00:00:00Z').getUTCDay();
            const mon = addDays(TODAY, -((dow + 6) % 7));
            if (k === 'lastweek') return [addDays(mon, -7), addDays(mon, -1)];
            if (k === 'lastmonth') {
                const end = addDays(TODAY.slice(0, 7) + '-01', -1);
                return [end.slice(0, 7) + '-01', end];
            }
            return [YESTERDAY, YESTERDAY];
        }

        function histMsg(text) {
            const body = document.getElementById('histBody');
            body.innerHTML = '';
            const tr = document.createElement('tr');
            const td = document.createElement('td');
            td.colSpan = 2;
            td.className = 'muted center';
            td.textContent = text;
            tr.appendChild(td);
            body.appendChild(tr);
        }

        function loadHistory(from, to) {
            histMsg('Loading...');
            fetch('employee_dashboard.php?ajax=history&from=' + encodeURIComponent(from) + '&to=' + encodeURIComponent(to))
                .then(r => r.json())
                .then(d => {
                    if (!d.ok) { histMsg(d.error || 'May error. Subukan ulit.'); return; }

                    histFrom.value = d.from;
                    histTo.value = d.to;
                    document.getElementById('histRange').textContent =
                        d.from === d.to ? fmtDay(d.from) : fmtDay(d.from) + ' – ' + fmtDay(d.to);
                    document.getElementById('histOrders').textContent = d.totals.orders;

                    const body = document.getElementById('histBody');
                    body.innerHTML = '';
                    d.rows.forEach(r => {
                        const tr = document.createElement('tr');
                        const a = document.createElement('td'); a.textContent = fmtDay(r.date);
                        const b = document.createElement('td'); b.className = 'num'; b.textContent = r.orders;
                        tr.appendChild(a); tr.appendChild(b);
                        body.appendChild(tr);
                    });
                })
                .catch(() => histMsg('Hindi ma-reach ang server.'));
        }

        document.querySelectorAll('#histChips .chip').forEach(btn => btn.addEventListener('click', () => {
            document.querySelectorAll('#histChips .chip').forEach(b => b.classList.remove('active'));
            btn.classList.add('active');
            const r = quickRange(btn.dataset.q);
            loadHistory(r[0], r[1]);
        }));

        document.getElementById('histApply').addEventListener('click', () => {
            if (!histFrom.value || !histTo.value) {
                if (typeof showNotification === 'function') showNotification('warning', 'Pumili ng petsa', 'Piliin ang From at To date.');
                return;
            }
            document.querySelectorAll('#histChips .chip').forEach(b => b.classList.remove('active'));
            loadHistory(histFrom.value, histTo.value);
        });

        // Unang display: Last 7 Days (hanggang kahapon)
        (function () { const r = quickRange('last7'); loadHistory(r[0], r[1]); })();

        // ===== LIGHTBOX =====
        function openLightbox(src) {
            document.getElementById('lightboxImg').src = src;
            document.getElementById('lightbox').classList.add('active');
        }
        document.addEventListener('keydown', e => {
            if (e.key === 'Escape') { document.getElementById('lightbox').classList.remove('active'); closeSidebar(); }
        });

        // ===== LIVE STATS =====
        function fetchDashboardStats() {
            fetch('fetch_dashboard_stats.php?t=' + Date.now())
            .then(res => res.json())
            .then(data => {
                if (data.pending !== undefined) document.getElementById('statPending').textContent = data.pending;
                if (data.preparing !== undefined) document.getElementById('statPreparing').textContent = data.preparing;
                if (data.ready !== undefined) document.getElementById('statReady').textContent = data.ready;
                if (data.completed !== undefined) document.getElementById('statCompleted').textContent = data.completed;
            })
            .catch(err => console.log("Stats error:", err));
        }

        // ===== SIDEBAR MESSAGE BADGE =====
        function checkSidebarNotif() {
            fetch('get_unread_count.php')
            .then(res => res.json())
            .then(data => {
                const badge = document.getElementById('sidebar-msg-badge');
                if (badge) {
                    if (data.total > 0) { badge.textContent = data.total; badge.style.display = 'inline-block'; }
                    else { badge.style.display = 'none'; }
                }
            })
            .catch(() => {});
        }

        fetchDashboardStats();
        checkSidebarNotif();
        setInterval(fetchDashboardStats, 5000);
        setInterval(checkSidebarNotif, 5000);
    </script>
</body>
</html>