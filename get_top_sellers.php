<?php
// Public endpoint para sa Top Sellers ng index page.
// Pangalan at larawan lang ang ibinabalik (walang benta o kita).
include 'db_connect.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

// Kapareho ng filter sa dashboard: walang cancelled at custom orders
function weekTop($conn, $daysBack) {
    $daysBack = (int)$daysBack;
    $res = $conn->query("
        SELECT oi.product_name AS name, SUM(oi.quantity) AS total_sold, SUM(oi.price) AS revenue
        FROM order_items oi
        JOIN orders o ON oi.order_id = o.id
        WHERE o.status NOT IN ('cancelled','canceled','rejected')
          AND YEARWEEK(o.created_at, 1) = YEARWEEK(DATE_SUB(CURDATE(), INTERVAL $daysBack DAY), 1)
          AND oi.product_name IN (SELECT name FROM products)
          AND oi.product_name NOT LIKE '%(Drink)%'
          AND oi.product_name NOT LIKE '%(Food)%'
          AND oi.product_name NOT LIKE '%(Sugar:%'
          AND oi.product_name NOT LIKE 'Custom %'
        GROUP BY oi.product_name
        ORDER BY total_sold DESC, revenue DESC, oi.product_name ASC
        LIMIT 3
    ");
    $names = [];
    if ($res) while ($r = $res->fetch_assoc()) $names[] = $r['name'];
    return $names;
}

// Hanapin ang larawan sa products table (kung meron)
function productImages($conn, $names) {
    $out = [];
    try {
        $cols = $conn->query("SHOW COLUMNS FROM products");
        if (!$cols) return $out;
        $nameCol = null;
        $imgCol = null;
        while ($c = $cols->fetch_assoc()) {
            $f = $c['Field'];
            if (!$nameCol && preg_match('/^(name|product_name|title)$/i', $f)) $nameCol = $f;
            if (!$imgCol && preg_match('/image|img|photo|picture/i', $f)) $imgCol = $f;
        }
        if (!$nameCol || !$imgCol) return $out;

        $st = $conn->prepare("SELECT `$imgCol` AS img FROM products WHERE `$nameCol` = ? LIMIT 1");
        foreach ($names as $n) {
            $st->bind_param('s', $n);
            $st->execute();
            $row = $st->get_result()->fetch_assoc();
            if ($row && $row['img']) $out[$n] = $row['img'];
        }
    } catch (Throwable $e) {
        // Walang larawan, pangalan lang ang ipapakita
    }
    return $out;
}

try {
    // Last week (Lunes-Linggo): buo na, kaya nagpapalit lang tuwing Lunes
    $period = 'lastweek';
    $names = weekTop($conn, 7);

    // Kung walang benta last week, ipakita muna ang this week
    if (!$names) {
        $period = 'week';
        $names = weekTop($conn, 0);
    }

    $images = productImages($conn, $names);
    $items = [];
    foreach ($names as $n) {
        $items[] = ['name' => $n, 'image' => $images[$n] ?? null];
    }
    echo json_encode(['ok' => true, 'period' => $period, 'items' => $items]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false]);
}