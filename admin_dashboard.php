<?php
session_start();
include 'db_connect.php';
require_once 'review_widget.php';
require_once 'remit_badge.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header("Location: login.html");
    exit;
}

// KUNIN ANG PANGALAN AT PROFILE PIC MULA SA DATABASE
$myId = intval($_SESSION['user_id'] ?? 0);
$userQuery = $conn->query("SELECT username, profile_pic FROM users WHERE id = $myId");
$adminData = $userQuery ? $userQuery->fetch_assoc() : null;

$adminName = $adminData['username'] ?? 'Admin';
$adminPic = $adminData['profile_pic'] ?? null;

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

// ===================== 📅 PREVIOUS SALES & ORDERS (AJAX) =====================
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

    $st = $conn->prepare("SELECT DATE(created_at) AS d, COUNT(*) AS orders,
                                 COALESCE(SUM(CASE WHEN status IN ('delivered','completed') THEN total ELSE 0 END), 0) AS sales
                          FROM orders
                          WHERE created_at >= ? AND created_at < DATE_ADD(?, INTERVAL 1 DAY)
                          GROUP BY DATE(created_at)");
    $fromTs = $from . ' 00:00:00';
    $st->bind_param('ss', $fromTs, $to);
    $st->execute();
    $res = $st->get_result();
    $map = [];
    if ($res) while ($r = $res->fetch_assoc()) $map[$r['d']] = ['orders' => (int)$r['orders'], 'sales' => (float)$r['sales']];

    $rows = []; $tOrders = 0; $tSales = 0.0;
    for ($d = $to; $d >= $from; $d = dshift($d, -1)) {
        $o = $map[$d]['orders'] ?? 0;
        $s = $map[$d]['sales'] ?? 0.0;
        $rows[] = ['date' => $d, 'orders' => $o, 'sales' => $s];
        $tOrders += $o; $tSales += $s;
    }
    echo json_encode(['ok' => true, 'from' => $from, 'to' => $to, 'rows' => $rows,
                      'totals' => ['orders' => $tOrders, 'sales' => $tSales]]);
    exit;
}

// ===================== PERIODS PARA SA TOTAL SALES / ORDERS / RATING =====================
// Default = Today (nire-reset kada araw). Available ang All Time pero hindi ito ang unang display.
$periods = ['today' => 'Today', 'week' => 'This Week', 'month' => 'This Month', 'all' => 'All Time'];
$defaultPeriod = 'today';

// Mga order na hindi binibilang sa best sellers
$excludedStatuses = "'cancelled','canceled','rejected'";

$stats = [];
foreach ($periods as $key => $label) {
    $c = periodCond('created_at', $key);
    $sales  = $conn->query("SELECT SUM(total) as s FROM orders WHERE (status = 'delivered' OR status = 'completed') AND $c")->fetch_assoc()['s'] ?? 0;
    $orders = $conn->query("SELECT COUNT(*) as c FROM orders WHERE $c")->fetch_assoc()['c'] ?? 0;
    // Reviews na 1 month lang ang tagal ang binibilang sa rating
    $ratingRow = $conn->query("SELECT AVG(product_rating) as r, COUNT(*) as n FROM reviews
                               WHERE product_rating > 0
                                 AND created_at >= DATE_SUB(NOW(), INTERVAL 1 MONTH)
                                 AND $c")->fetch_assoc();

    $stats[$key] = [
        'sales'  => (float)$sales,
        'orders' => (int)$orders,
        'rating' => $ratingRow['r'] !== null ? round((float)$ratingRow['r'], 1) : null,
        'rated'  => (int)($ratingRow['n'] ?? 0)
    ];
}

// ===================== 🏆 BEST SELLERS =====================
// Totoong products lang ang binibilang: walang add-ons/options (hal. "Blueberry (Sugar: 5cc)"),
// walang custom drinks, at walang cancelled orders.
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
        $rows[] = ['name' => $b['name'], 'sold' => (int)$b['total_sold'], 'revenue' => (float)$b['revenue']];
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

$totalCustomers = $conn->query("SELECT COUNT(*) as c FROM users WHERE role = 'customer'")->fetch_assoc()['c'] ?? 0;
$totalEmployees = $conn->query("SELECT COUNT(*) as c FROM users WHERE role = 'employee'")->fetch_assoc()['c'] ?? 0;
$totalRiders    = $conn->query("SELECT COUNT(*) as c FROM users WHERE role = 'rider'")->fetch_assoc()['c'] ?? 0;

// ===================== RECENT REVIEWS (may profile pic ng nag-review at mga larawan) =====================
// Hinahanap ng code ang column ng image sa reviews table (image / review_image / photo / etc.)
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
        if (is_array($arr)) $list = $arr; else $list = [];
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

// Reviews na 1 month lang ang tagal: mawawala na pagkalipas ng 1 buwan
$recentReviews = $conn->query("
    SELECT r.*, u.username,
           COALESCE(NULLIF(u.profile_pic, ''), NULLIF(u.profile_image, '')) AS reviewer_pic,
           ru.username AS replier_name
    FROM reviews r
    JOIN users u ON r.customer_id = u.id
    LEFT JOIN users ru ON r.replied_by = ru.id
    WHERE r.created_at >= DATE_SUB(NOW(), INTERVAL 1 MONTH)
    ORDER BY r.created_at DESC LIMIT 3
");

$defStats = $stats[$defaultPeriod];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Dashboard - Kylyn Café</title>
    <link href='https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css' rel='stylesheet'>
    <link rel="stylesheet" href="admin.css">
    <link rel="stylesheet" href="notification.css">
    <style>
        .loader-overlay {
            position: fixed; top: 0; left: 0; width: 100%; height: 100%;
            background: #eee; display: flex; align-items: center; justify-content: center;
            z-index: 9999; transition: opacity .5s ease, visibility .5s ease;
        }
        .loader-overlay.hide { opacity: 0; visibility: hidden; }

        .loader { width: 100px; height: 100px; position: relative; animation: shake 3s infinite ease-in-out; }
        .cup {
            position: absolute; bottom: 20px; left: 50%; transform: translateX(-50%);
            width: 40px; height: 30px; background-color: #5b4022cb; border: 1px solid #2e2e2e;
            border-radius: 3px 3px 10px 10px; z-index: 1; animation: cupPulse 6s infinite ease-in-out;
        }
        .cup::before {
            content: ""; position: absolute; bottom: -5px; width: calc(100% - 2px); height: 6px;
            background: #5b4022cb; border: 1px solid #2e2e2e; border-top: none;
            border-radius: 50%; z-index: -1; animation: cupPulse 6s infinite ease-in-out;
        }
        .cup::after {
            content: ""; position: absolute; top: -2px; left: 1px; width: calc(100% - 2px);
            height: 4px; background: #da8920ca; border: 1px solid #2e2e2e;
            border-radius: 50%; animation: coffeeGlow 6s infinite ease-in-out;
        }
        .cup-handle {
            position: absolute; top: 5px; right: -10px; width: 10px; height: 15px;
            border: 2px solid #2e2e2e; border-left: none; border-radius: 0 10px 10px 0; background: transparent;
        }
        .smoke {
            position: absolute; bottom: 100%; left: 50%; width: 10px; height: 25px;
            background: rgba(72, 67, 67, 0.501); border-radius: 50%;
            transform: translateX(-50%); animation: rise 3s infinite ease-in-out; filter: blur(8px);
        }
        .smoke.one { animation-delay: 0s; }
        .smoke.two { animation-delay: 0.8s; }
        .smoke.three { animation-delay: 1.6s; }
        .load {
            position: absolute; bottom: 0; left: 50%; transform: translateX(-50%);
            font-size: 12px; color: #2e2e2e; opacity: 0.6;
        }
        @keyframes rise {
            0% { transform: translate(-50%, 0) scale(0.4); opacity: 0; }
            30% { opacity: 0.7; } 60% { opacity: 0.4; }
            100% { transform: translate(-50%, -120px) scale(1); opacity: 0; }
        }
        @keyframes shake {
            0%, 100% { transform: translateX(0) translateY(0) rotate(0); }
            25% { transform: translateX(-4px) translateY(-2px) rotate(-2deg); }
            50% { transform: translateX(0) translateY(0) rotate(0); }
            75% { transform: translateX(4px) translateY(-2px) rotate(2deg); }
        }
        @keyframes cupPulse {
            0%, 100% { background-color: #5b4022cb; }
            50% { background-color: #f5f5f5bd; }
        }
        @keyframes coffeeGlow {
            0%, 100% { background: #da8920ca; }
            50% { background: #fed197d5; }
        }

        button.logout-link {
            background: transparent; border: none; width: 100%; text-align: left; cursor: pointer;
            font-family: inherit; font-size: 14px; font-weight: 500; display: flex; align-items: center;
            gap: 12px; padding: 12px 25px; color: #ff7675; transition: all 0.3s ease;
            border-left: 3px solid transparent; margin-top: 20px;
        }
        button.logout-link:hover {
            background: rgba(255, 118, 117, 0.1); color: #fff;
            border-left-color: #ff7675; transform: translateX(5px);
        }
        button.logout-link i { font-size: 20px; transition: all 0.3s ease; }
        button.logout-link:hover i { transform: scale(1.2) rotate(-10deg); color: #ff7675; }
        .sidebar-brand { color: rgb(255, 250, 160); display: flex; align-items: center; gap: 10px; }
        .sidebar-brand span { color: #CEB180; }
        .sidebar-brand img { width: 35px; height: 35px; object-fit: contain; }

        /* CSS para sa Topbar Profile */
        .topbar-profile {
            text-decoration: none; cursor: pointer; display: flex; align-items: center;
            gap: 10px; background: #fff; padding: 5px 15px 5px 20px; border-radius: 30px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.05); transition: 0.3s;
        }
        .topbar-profile:hover {
            transform: translateY(-2px); box-shadow: 0 4px 15px rgba(0,0,0,0.1);
        }
        .topbar-profile span { font-weight: 600; color: #161515; }
        .topbar-pic { width: 35px; height: 35px; border-radius: 50%; object-fit: cover; border: 2px solid #CEB180; }

        /* ===== PERIOD DROPDOWNS ===== */
        .stat-head { display: flex; align-items: center; justify-content: space-between; gap: 10px; }
        .period-select {
            padding: 4px 10px; border: 1px solid #e5ddd0; border-radius: 20px; background: #fdfaf5;
            font-family: inherit; font-size: 11px; font-weight: 600; color: #8a6d3b; cursor: pointer; outline: none;
        }
        .period-select:hover, .period-select:focus { border-color: #CEB180; }
        .period-bar { display: flex; align-items: center; justify-content: flex-end; flex-wrap: wrap; gap: 10px; margin-bottom: 14px; }
        .period-label { font-size: 13px; font-weight: 600; color: #777; display: inline-flex; align-items: center; gap: 5px; }
        .period-select.main { font-size: 13px; padding: 8px 16px; background: #fff; }
        .stat-sub { display: block; font-size: 11px; color: #999; margin-top: 2px; }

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
        .seller-rev { display: block; font-size: 11px; color: #999; margin-left: 32px; }
        .daily-sub { display: block; font-size: 11px; color: #999; margin-top: 3px; }
        .scroll-box { max-height: 380px; overflow-y: auto; }

        /* ===== PREVIOUS SALES & ORDERS ===== */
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
        .review-text { font-size: 13px; color: #666; font-style: italic; margin-bottom: 4px; }
        .review-images { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 10px; }
        .review-images img { width: 76px; height: 76px; object-fit: cover; border-radius: 8px; border: 1px solid #eee; cursor: zoom-in; transition: 0.2s; }
        .review-images img:hover { transform: scale(1.05); box-shadow: 0 4px 12px rgba(0,0,0,0.15); }

        .lightbox { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.8); z-index: 10000; align-items: center; justify-content: center; cursor: zoom-out; }
        .lightbox.active { display: flex; }
        .lightbox img { max-width: 90%; max-height: 90%; border-radius: 10px; box-shadow: 0 10px 40px rgba(0,0,0,0.5); }

        /* =========================================
           🔧 MOBILE HEADER, SIDEBAR DRAWER & RESPONSIVE
           ========================================= */
        .mobile-header {
            display: none; background: #161515; padding: 12px 16px;
            justify-content: space-between; align-items: center;
            position: fixed; top: 0; left: 0; width: 100%; box-sizing: border-box;
            z-index: 1001; box-shadow: 0 2px 10px rgba(0,0,0,0.3);
        }
        .mobile-header .logo {
            margin-right: 110px;
        }
        .mobile-header .logo { color: rgb(255, 250, 160); font-size: 20px; font-weight: 700; display: flex; align-items: center; gap: 10px; text-decoration: none; }
        .mobile-header .logo span { color: #CEB180; }
        .mobile-header .logo img { width: 30px; height: 30px; object-fit: contain; }
        .mobile-menu-btn { background: #2a2a2a; border: 1px solid #444; border-radius: 8px; color: #CEB180; font-size: 24px; cursor: pointer; padding: 5px 10px; display: flex; align-items: center; justify-content: center; }
        .sidebar-overlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.6); z-index: 1999; backdrop-filter: blur(2px); }
        .sidebar-overlay.active { display: block; }
        body.no-scroll { overflow: hidden; }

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

            /* Isang column lahat ng grids */
            .stats-grid { grid-template-columns: 1fr !important; gap: 12px !important; }
            .dashboard-grid { grid-template-columns: 1fr !important; gap: 20px !important; }
            .stat-card { min-width: 0; }
            .stat-data { min-width: 0; flex: 1; }
            .period-bar { justify-content: space-between; }
            .period-select.main { font-size: 16px; }
            .period-select { font-size: 14px; }

            .date-range { width: 100%; flex-wrap: nowrap; }
            .date-field { flex: 1; min-width: 0; }
            .date-field input[type=date] { font-size: 16px; width: 100%; }
            .btn-apply { width: 100%; justify-content: center; }

            .card { padding: 15px !important; min-width: 0; overflow-x: auto; }
            .card-header { flex-wrap: wrap; gap: 8px; }
            .data-table { min-width: 0; }

            .review-top { flex-wrap: wrap; }
            .review-stars { width: 100%; padding-left: 54px; box-sizing: border-box; }
            .review-images img { width: 64px; height: 64px; }
        }
    </style>
</head>
<body>
    <div class="loader-overlay" id="loaderOverlay">
        <div class="loader">
            <div class="cup">
                <div class="cup-handle"></div>
                <div class="smoke one"></div>
                <div class="smoke two"></div>
                <div class="smoke three"></div>
            </div>
            <div class="load">Loading...</div>
        </div>
    </div>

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
            <a href="admin_dashboard.php" class="active"><i class='bx bxs-dashboard'></i> Dashboard</a>
            <a href="admin_orders.php"><i class='bx bx-receipt'></i> Manage Orders</a>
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
                <h1>Dashboard Overview</h1>
                <p>Welcome back, <strong><?= htmlspecialchars($adminName) ?>!</strong></p>
            </div>

            <!-- TOPBAR PROFILE NA MAY DYNAMIC PIC -->
            <div class="topbar-right">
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

        <!-- TOTAL SALES / ORDERS / RATING: Today ang default, All Time ay mapipili lang -->
        <div class="period-bar">
            <span class="period-label"><i class='bx bx-calendar'></i> Showing</span>
            <select class="period-select main" id="periodSelect" onchange="applyPeriod(this.value)" aria-label="Period">
                <?php foreach ($periods as $k => $l): ?>
                    <option value="<?= $k ?>" <?= $k === $defaultPeriod ? 'selected' : '' ?>><?= $l ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <section class="stats-grid">
            <div class="stat-card">
                <div class="stat-icon green"><i class='bx bx-money'></i></div>
                <div class="stat-data">
                    <div class="stat-head">
                        <span>Total Sales</span>
                    </div>
                    <h2 id="statSales">₱<?= number_format($defStats['sales'], 2) ?></h2>
                </div>
            </div>
            <div class="stat-card">
                <div class="stat-icon gold"><i class='bx bx-receipt'></i></div>
                <div class="stat-data">
                    <div class="stat-head">
                        <span>Total Orders</span>
                    </div>
                    <h2 id="statOrders"><?= $defStats['orders'] ?></h2>
                </div>
            </div>
            <div class="stat-card">
                <div class="stat-icon blue"><i class='bx bx-star'></i></div>
                <div class="stat-data">
                    <div class="stat-head">
                        <span>Avg Rating</span>
                    </div>
                    <h2 id="statRating"><?= $defStats['rating'] !== null ? number_format($defStats['rating'], 1) . ' / 5' : '— / 5' ?></h2>
                    <small class="stat-sub" id="statRatingSub"><?= $defStats['rated'] ?> review<?= $defStats['rated'] == 1 ? '' : 's' ?></small>
                </div>
            </div>
        </section>

        <!-- 📅 PREVIOUS TOTAL SALES & TOTAL ORDERS -->
        <div class="card hist-card">
            <div class="card-header split">
                <h3>Previous Sales &amp; Orders</h3>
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
                <div class="hist-pill">Total Sales: <strong id="histSales">₱0.00</strong></div>
                <div class="hist-pill">Total Orders: <strong id="histOrders">0</strong></div>
            </div>
            <div class="scroll-box">
                <table class="hist-table">
                    <thead><tr><th>Date</th><th class="num">Orders</th><th class="num">Sales</th></tr></thead>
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
                        <select class="period-select main" id="sellerSelect" onchange="renderMainSellers(this.value)" aria-label="Best sellers period">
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
                        <select class="period-select main" id="dailySelect" onchange="renderDaily(+this.value)" aria-label="Days to show">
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
                    <div style="display: flex; flex-direction: column; gap: 15px;">
                        <?php if($recentReviews && $recentReviews->num_rows > 0): ?>
                            <?php while($r = $recentReviews->fetch_assoc()) { renderReviewCard($r, $reviewImageCol, true); } ?>
                        <?php else: ?>
                            <p style="text-align: center; color: #999;">No reviews yet.</p>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <div class="card" style="height: fit-content;">
                <div class="card-header"><h3>Quick Actions</h3></div>
                <div class="quick-actions">
                    <a href="admin_products.php" class="action-btn"><i class='bx bx-plus-circle'></i> Add / Edit Products</a>
                    <a href="admin_create_user.php" class="action-btn"><i class='bx bx-user-plus'></i> Create Employee/Rider</a>
                    <a href="admin_transactions.php" class="action-btn"><i class='bx bx-line-chart'></i> View Transactions</a>
                </div>
            </div>
        </div>
    </main>

    <!-- LIGHTBOX PARA SA REVIEW PHOTOS -->
    <div class="lightbox" id="lightbox" onclick="this.classList.remove('active')">
        <img src="" alt="Review photo" id="lightboxImg">
    </div>

    <script>
        window.addEventListener('load', () => {
            setTimeout(() => {
                document.getElementById('loaderOverlay').classList.add('hide');
            }, 1200);
        });
    </script>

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
    document.addEventListener('keydown', e => { if (e.key === 'Escape') closeSidebar(); });
    window.addEventListener('resize', () => { if (window.innerWidth > 768) closeSidebar(); });
    if (typeof confirmLogout !== 'function') {
        window.confirmLogout = function () {
            if (confirm("Are you sure you want to log out?")) window.location.href = 'logout.php';
        };
    }
    </script>
    <script>
    // ===== DATA GALING SA SERVER =====
    const STATS        = <?= json_encode($stats, $jf) ?>;
    const SELLER_SETS  = <?= json_encode($sellerSets, $jf) ?>;
    const TODAY_SELLERS = <?= json_encode($todaySellers, $jf) ?>;
    const DAILY        = <?= json_encode($dailyList, $jf) ?>;
    const TODAY        = <?= json_encode($today) ?>;

    function money(n) {
        return '₱' + Number(n).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    // ===== TOTAL SALES / ORDERS / RATING =====
    function applyPeriod(period) {
        const s = STATS[period];
        if (!s) return;
        document.getElementById('statSales').textContent = money(s.sales);
        document.getElementById('statOrders').textContent = s.orders;
        document.getElementById('statRating').textContent = (s.rating !== null ? Number(s.rating).toFixed(1) : '—') + ' / 5';
        document.getElementById('statRatingSub').textContent = s.rated + ' review' + (s.rated === 1 ? '' : 's');
    }

    // ===== BEST SELLERS (generic) =====
    function fillSellers(bodyId, list, withRevenue, emptyText) {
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
            if (withRevenue) {
                const rev = document.createElement('small');
                rev.className = 'seller-rev';
                rev.textContent = money(item.revenue);
                tdName.appendChild(rev);
            }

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
        fillSellers('sellersBody', set.rows, true, 'No sales data for this period yet.');
    }
    renderMainSellers('week');

    // Ngayong araw (partial)
    fillSellers('todayBody', TODAY_SELLERS, true, 'Wala pang benta ngayong araw.');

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

    // ===== PREVIOUS SALES & ORDERS =====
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
        td.colSpan = 3;
        td.className = 'muted center';
        td.textContent = text;
        tr.appendChild(td);
        body.appendChild(tr);
    }

    function loadHistory(from, to) {
        histMsg('Loading...');
        fetch('admin_dashboard.php?ajax=history&from=' + encodeURIComponent(from) + '&to=' + encodeURIComponent(to))
            .then(r => r.json())
            .then(d => {
                if (!d.ok) { histMsg(d.error || 'May error. Subukan ulit.'); return; }

                histFrom.value = d.from;
                histTo.value = d.to;
                document.getElementById('histRange').textContent =
                    d.from === d.to ? fmtDay(d.from) : fmtDay(d.from) + ' – ' + fmtDay(d.to);
                document.getElementById('histSales').textContent = money(d.totals.sales);
                document.getElementById('histOrders').textContent = d.totals.orders;

                const body = document.getElementById('histBody');
                body.innerHTML = '';
                d.rows.forEach(r => {
                    const tr = document.createElement('tr');
                    const a = document.createElement('td'); a.textContent = fmtDay(r.date);
                    const b = document.createElement('td'); b.className = 'num'; b.textContent = r.orders;
                    const c = document.createElement('td'); c.className = 'num'; c.textContent = money(r.sales);
                    tr.appendChild(a); tr.appendChild(b); tr.appendChild(c);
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
        if (e.key === 'Escape') document.getElementById('lightbox').classList.remove('active');
    });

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
    <?php include 'chat_widget.php'; ?>
</body>
</html>