<?php
include 'db_connect.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');

$stats = [
    'pending'   => 0,
    'preparing' => 0,
    'ready'     => 0,
    'completed' => 0   // Completed TODAY lang
];

// ===== LIVE QUEUE: pending / preparing / ready =====
// Lahat ng kasalukuyang nasa pila (kahit anong petsa pa nagawa), kasi trabaho pa ito na kailangang gawin.
$res = $conn->query("SELECT LOWER(status) AS st, COUNT(*) AS c FROM orders WHERE LOWER(status) IN ('pending','preparing','ready') GROUP BY LOWER(status)");
if ($res) {
    while ($row = $res->fetch_assoc()) {
        $stats[$row['st']] = (int)$row['c'];
    }
}

// ===== COMPLETED TODAY =====
// Dati: binibilang ang LAHAT ng completed/delivered mula pa noon, kaya may "Completed Today" kahit wala naman ngayon.
// Ngayon: araw na natapos ang order ang titingnan, hindi araw na ginawa.
// Hahanapin ang pinaka-angkop na date column na meron sa orders table.
$dateCol = 'created_at';
foreach (['completed_at', 'delivered_at', 'updated_at', 'created_at'] as $candidate) {
    $chk = $conn->query("SHOW COLUMNS FROM orders LIKE '$candidate'");
    if ($chk && $chk->num_rows > 0) { $dateCol = $candidate; break; }
}

$done = $conn->query("SELECT COUNT(*) AS c FROM orders WHERE LOWER(status) IN ('completed','delivered') AND DATE(`$dateCol`) = CURDATE()");
if ($done) {
    $stats['completed'] = (int)($done->fetch_assoc()['c'] ?? 0);
}

echo json_encode($stats);
?>