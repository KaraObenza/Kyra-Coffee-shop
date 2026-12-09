<?php
// export_sales_report.php
// Nagbibigay ng data (JSON) para sa PDF Sales Report. Admin lang.
session_start();
include 'db_connect.php';
require_once 'losses_setup.php';
header('Content-Type: application/json; charset=utf-8');

function out($arr) { echo json_encode($arr, JSON_UNESCAPED_UNICODE); exit; }

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    http_response_code(403);
    out(['ok' => false, 'error' => 'Admin lang ang puwedeng mag-export ng report.']);
}
ensure_losses_table($conn);

function valid_date($d) {
    $d = trim((string)$d);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) return '';
    return checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4)) ? $d : '';
}

// Payment label: Redeem orders = "Points", at ang blangko / "0" = "COD"
function payment_label($code, $pm) {
    $pm = (string)$pm;
    if (strpos((string)$code, 'KYL-REDEEM-') === 0 || $pm === 'Redeem') return 'Points';
    if ($pm === '' || $pm === '0') return 'COD';
    return $pm;
}

$type  = $_GET['type'] ?? 'today';
$today = date('Y-m-d');
$title = '';

switch ($type) {
    case 'today':
        $from = $to = $today;
        $title = "Today's Transactions";
        break;

    case 'daily':
        $d = valid_date($_GET['date'] ?? '') ?: $today;
        $from = $to = $d;
        $title = 'Daily Sales Report';
        break;

    case 'weekly':   // Monday - Sunday ng linggo ng napiling date
        $d  = valid_date($_GET['date'] ?? '') ?: $today;
        $ts = strtotime($d);
        $from = date('Y-m-d', strtotime('monday this week', $ts));
        $to   = date('Y-m-d', strtotime('sunday this week', $ts));
        $title = 'Weekly Sales Report';
        break;

    case 'monthly':
        $m = $_GET['month'] ?? '';
        if (!preg_match('/^\d{4}-\d{2}$/', $m) || !checkdate((int)substr($m, 5, 2), 1, (int)substr($m, 0, 4))) {
            $m = date('Y-m');
        }
        $from = $m . '-01';
        $to   = date('Y-m-t', strtotime($from));
        $title = 'Monthly Sales Report';
        break;

    case 'range':
        $from = valid_date($_GET['date_from'] ?? '');
        $to   = valid_date($_GET['date_to'] ?? '');
        if ($from === '' && $to === '') out(['ok' => false, 'error' => 'Pumili ng From o To na date.']);
        if ($to === '') $to = $today;
        if ($from === '') {
            $r = $conn->query("SELECT MIN(DATE(created_at)) AS m FROM orders")->fetch_assoc();
            $from = $r['m'] ?: $to;
        }
        if ($from > $to) { $t = $from; $from = $to; $to = $t; }
        $title = 'Sales Report (Custom Range)';
        break;

    default:
        out(['ok' => false, 'error' => 'Hindi valid ang report type.']);
}

function run($conn, $sql, $types, $params) {
    $st = $conn->prepare($sql);
    if (!$st) return null;
    $st->bind_param($types, ...$params);
    $st->execute();
    return $st->get_result();
}

// Sales = delivered OR completed (pareho sa Total Sales ng dashboard)
$cond = "o.status IN ('delivered','completed') AND o.created_at >= ? AND o.created_at < DATE_ADD(?, INTERVAL 1 DAY)";
$T = 'ss';
$P = [$from . ' 00:00:00', $to];

// ---------- SUMMARY ----------
$s = run($conn, "SELECT COUNT(*) AS c, COALESCE(SUM(o.total),0) AS s FROM orders o WHERE $cond", $T, $P)->fetch_assoc();
$orders = (int)$s['c'];
$sales  = (float)$s['s'];

$cancelled = 0;
$cq = run($conn, "SELECT COUNT(*) AS c FROM orders o WHERE o.status = 'cancelled' AND o.created_at >= ? AND o.created_at < DATE_ADD(?, INTERVAL 1 DAY)", $T, $P);
if ($cq) $cancelled = (int)$cq->fetch_assoc()['c'];

// ---------- REVENUE LOSSES (active lang, ayon sa date of incident) ----------
$reasonLabels = [
    'robbery' => 'Robbery / Holdap',
    'lost'    => 'Lost money',
    'stolen'  => 'Stolen',
    'scam'    => 'Scam / Fake payment',
    'other'   => 'Other',
];
$losses = [];
$lossTotal = 0.0;
$lq = run($conn, "SELECT l.loss_date, l.amount, l.reason, l.notes, o.order_code, r.username AS rider
                  FROM revenue_losses l
                  LEFT JOIN orders o ON o.id = l.order_id
                  LEFT JOIN users r ON r.id = l.rider_id
                  WHERE l.status = 'active' AND l.loss_date >= ? AND l.loss_date <= ?
                  ORDER BY l.loss_date ASC, l.id ASC", 'ss', [$from, $to]);
if ($lq) while ($r = $lq->fetch_assoc()) {
    $amt = (float)$r['amount'];
    $lossTotal += $amt;
    $losses[] = [
        'date'   => date('M d, Y', strtotime($r['loss_date'])),
        'code'   => $r['order_code'] ?? 'N/A',
        'rider'  => $r['rider'] ?? '-',
        'reason' => $reasonLabels[$r['reason']] ?? ucfirst($r['reason']),
        'notes'  => (string)($r['notes'] ?? ''),
        'amount' => $amt,
    ];
}

// ---------- BREAKDOWN ----------
$days = (int)round((strtotime($to) - strtotime($from)) / 86400) + 1;
if ($days === 1)      $mode = 'hour';
elseif ($days <= 62)  $mode = 'day';
else                  $mode = 'month';

$sel = ['hour' => 'HOUR(o.created_at)', 'day' => 'DATE(o.created_at)', 'month' => "DATE_FORMAT(o.created_at, '%Y-%m')"][$mode];
$map = [];
$br = run($conn, "SELECT $sel AS g, COUNT(*) AS c, SUM(o.total) AS s FROM orders o WHERE $cond GROUP BY g", $T, $P);
if ($br) while ($r = $br->fetch_assoc()) $map[$r['g']] = ['orders' => (int)$r['c'], 'sales' => (float)$r['s']];

// Revenue loss bawat araw / buwan (date lang ang loss, kaya walang per-hour)
$lossMap = [];
if ($mode !== 'hour') {
    $selL = $mode === 'month' ? "DATE_FORMAT(l.loss_date, '%Y-%m')" : "l.loss_date";
    $lg = run($conn, "SELECT $selL AS g, SUM(l.amount) AS s FROM revenue_losses l
                      WHERE l.status = 'active' AND l.loss_date >= ? AND l.loss_date <= ?
                      GROUP BY g", 'ss', [$from, $to]);
    if ($lg) while ($r = $lg->fetch_assoc()) $lossMap[$r['g']] = (float)$r['s'];
}

$breakdown = [];
if ($mode === 'hour') {
    ksort($map);
    foreach ($map as $h => $v) {
        $label = date('h:00 A', strtotime(sprintf('%02d:00', (int)$h)));
        $breakdown[] = ['label' => $label, 'orders' => $v['orders'], 'sales' => $v['sales'], 'loss' => 0];
    }
} elseif ($mode === 'day') {
    $d = new DateTime($from); $end = new DateTime($to);
    for (; $d <= $end; $d->modify('+1 day')) {
        $k = $d->format('Y-m-d');
        $breakdown[] = ['label' => $d->format('D, M d, Y'), 'orders' => $map[$k]['orders'] ?? 0, 'sales' => $map[$k]['sales'] ?? 0, 'loss' => $lossMap[$k] ?? 0];
    }
} else {
    $d = new DateTime(substr($from, 0, 7) . '-01'); $end = new DateTime(substr($to, 0, 7) . '-01');
    for (; $d <= $end; $d->modify('+1 month')) {
        $k = $d->format('Y-m');
        $breakdown[] = ['label' => $d->format('F Y'), 'orders' => $map[$k]['orders'] ?? 0, 'sales' => $map[$k]['sales'] ?? 0, 'loss' => $lossMap[$k] ?? 0];
    }
}
$bestLabel = ''; $bestSales = 0;
foreach ($breakdown as $b) if ($b['sales'] > $bestSales) { $bestSales = $b['sales']; $bestLabel = $b['label']; }

// ---------- PAYMENT METHODS ----------
// Redeem orders -> "Points", blangko/"0" -> "COD"
$payments = [];
$pr = run($conn, "SELECT CASE
                            WHEN o.order_code LIKE 'KYL-REDEEM-%' OR o.payment_method = 'Redeem' THEN 'Points'
                            WHEN o.payment_method IS NULL OR o.payment_method IN ('', '0') THEN 'COD'
                            ELSE o.payment_method
                         END AS pm, COUNT(*) AS c, SUM(o.total) AS s
                  FROM orders o WHERE $cond GROUP BY pm ORDER BY s DESC", $T, $P);
if ($pr) while ($r = $pr->fetch_assoc()) {
    $payments[] = ['method' => $r['pm'], 'orders' => (int)$r['c'], 'sales' => (float)$r['s']];
}

// ---------- TOP PRODUCTS (quantity lang, para tama kahit anong format ng price sa order_items) ----------
$products = [];
$tp = run($conn, "SELECT oi.product_name AS n, SUM(oi.quantity) AS q
                  FROM order_items oi JOIN orders o ON o.id = oi.order_id
                  WHERE $cond GROUP BY oi.product_name ORDER BY q DESC LIMIT 10", $T, $P);
if ($tp) while ($r = $tp->fetch_assoc()) $products[] = ['name' => $r['n'], 'qty' => (int)$r['q']];

// ---------- TRANSACTIONS ----------
$rows = []; $ids = [];
$lr = run($conn, "SELECT o.id, o.order_code, o.status, o.total, o.payment_method, o.created_at, u.username
                  FROM orders o LEFT JOIN users u ON o.customer_id = u.id
                  WHERE $cond ORDER BY o.created_at ASC LIMIT 5000", $T, $P);
if ($lr) while ($r = $lr->fetch_assoc()) { $rows[] = $r; $ids[] = (int)$r['id']; }

$itemsMap = [];
if ($ids) {
    $ir = $conn->query("SELECT order_id, product_name, quantity FROM order_items WHERE order_id IN (" . implode(',', $ids) . ")");
    if ($ir) while ($i = $ir->fetch_assoc()) $itemsMap[$i['order_id']][] = $i['quantity'] . 'x ' . $i['product_name'];
}

$transactions = [];
foreach ($rows as $r) {
    $pm = payment_label($r['order_code'], $r['payment_method']);
    $transactions[] = [
        'code'     => $r['order_code'] ?? 'N/A',
        'date'     => date('M d, Y h:i A', strtotime($r['created_at'])),
        'customer' => $pm === 'Walk-in' ? 'Walk-in' : ($r['username'] ?? 'Unknown'),
        'items'    => isset($itemsMap[$r['id']]) ? implode(', ', $itemsMap[$r['id']]) : '',
        'payment'  => $pm,
        'status'   => ucwords(str_replace('_', ' ', $r['status'])),
        'total'    => (float)$r['total'],
    ];
}

out([
    'ok'           => true,
    'title'        => $title,
    'type'         => $type,
    'from'         => $from,
    'to'           => $to,
    'period_text'  => ($from === $to)
        ? date('F d, Y', strtotime($from))
        : date('F d, Y', strtotime($from)) . ' - ' . date('F d, Y', strtotime($to)),
    'mode'         => $mode,
    'summary'      => [
        'orders'    => $orders,
        'sales'     => $sales,
        'average'   => $orders ? $sales / $orders : 0,
        'cancelled' => $cancelled,
        'best'      => $bestLabel,
        'best_sales'=> $bestSales,
        'loss'      => $lossTotal,
        'net'       => $sales - $lossTotal,
    ],
    'breakdown'    => $breakdown,
    'payments'     => $payments,
    'products'     => $products,
    'losses'       => $losses,
    'transactions' => $transactions,
    'truncated'    => $orders > count($transactions),
    'generated_by' => $_SESSION['username'] ?? 'Admin',
    'generated_at' => date('M d, Y h:i A'),
]);