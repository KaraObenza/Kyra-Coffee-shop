<?php
// Shared functions: auto-assign, delivery records, remittance

function ensure_rider_tables($conn) {
    $conn->query("CREATE TABLE IF NOT EXISTS rider_deliveries (
        order_id INT NOT NULL PRIMARY KEY,
        rider_id INT NOT NULL,
        assigned_at DATETIME NOT NULL,
        delivered_at DATETIME NULL,
        photo VARCHAR(255) NULL,
        expected_amount DECIMAL(10,2) NOT NULL DEFAULT 0,
        collected_amount DECIMAL(10,2) NOT NULL DEFAULT 0,
        rider_note VARCHAR(500) NULL,
        rated_on_rider_phone TINYINT(1) NOT NULL DEFAULT 0,
        remit_status VARCHAR(20) NOT NULL DEFAULT 'none',
        received_amount DECIMAL(10,2) NULL,
        admin_note VARCHAR(500) NULL,
        confirmed_by INT NULL,
        confirmed_at DATETIME NULL,
        KEY (rider_id), KEY (remit_status)
    )");
    $conn->query("CREATE TABLE IF NOT EXISTS rider_presence (rider_id INT NOT NULL PRIMARY KEY, last_seen DATETIME NOT NULL)");
}

function rider_seen($conn, $riderId) {
    $id = (int)$riderId;
    $conn->query("INSERT INTO rider_presence (rider_id, last_seen) VALUES ($id, NOW()) ON DUPLICATE KEY UPDATE last_seen = NOW()");
}

function cod_amount($method, $total) {
    return ($method === 'GCash' || $method === 'Redeem') ? 0.0 : (float)$total;
}

// Record para sa mga active order na wala pang record (hal. na-assign bago ang update na ito)
function backfill_active($conn) {
    $conn->query("INSERT IGNORE INTO rider_deliveries (order_id, rider_id, assigned_at)
        SELECT id, rider_id, created_at FROM orders WHERE status = 'out_for_delivery' AND rider_id IS NOT NULL");
}

// Bawat free + online na rider ay bibigyan ng pinakamatandang 'ready' order
function auto_assign($conn) {
    $lock = $conn->query("SELECT GET_LOCK('kylyn_auto_assign', 3) AS l")->fetch_assoc();
    if ((int)($lock['l'] ?? 0) !== 1) return;
    try {
        // Online = bukas ang rider page sa nakalipas na 90 segundo
        // Free = walang out_for_delivery. Uunahin ang may pinakakaunting delivery ngayong araw.
        $riders = $conn->query("SELECT u.id,
                (SELECT COUNT(*) FROM rider_deliveries d WHERE d.rider_id = u.id AND DATE(d.assigned_at) = CURDATE()) AS today_count,
                (SELECT MAX(d.assigned_at) FROM rider_deliveries d WHERE d.rider_id = u.id) AS last_job
            FROM users u JOIN rider_presence p ON p.rider_id = u.id
            WHERE u.role = 'rider' AND u.is_blocked = 0 AND p.last_seen >= NOW() - INTERVAL 90 SECOND
              AND NOT EXISTS (SELECT 1 FROM orders o WHERE o.rider_id = u.id AND o.status = 'out_for_delivery')
            ORDER BY today_count ASC, last_job ASC, u.id ASC");
        $free = [];
        while ($riders && $r = $riders->fetch_assoc()) $free[] = (int)$r['id'];

        foreach ($free as $rid) {
            $o = $conn->query("SELECT id FROM orders WHERE status = 'ready' AND COALESCE(payment_method, 'COD') <> 'Walk-in' ORDER BY created_at ASC, id ASC LIMIT 1")->fetch_assoc();
            if (!$o) break;
            $oid = (int)$o['id'];
            $conn->query("UPDATE orders SET rider_id = $rid, status = 'out_for_delivery' WHERE id = $oid AND status = 'ready'");
            if ($conn->affected_rows > 0) {
                $conn->query("REPLACE INTO rider_deliveries (order_id, rider_id, assigned_at) VALUES ($oid, $rid, NOW())");
                if (function_exists('send_order_message')) send_order_message($conn, $oid, 'out_for_delivery', $rid);
            }
        }
    } finally {
        $conn->query("SELECT RELEASE_LOCK('kylyn_auto_assign')");
    }
}

// SQL condition: order na na-assign o na-deliver NGAYONG ARAW
function today_cond() {
    return "(EXISTS (SELECT 1 FROM rider_deliveries t WHERE t.order_id = o.id AND (DATE(t.assigned_at) = CURDATE() OR DATE(t.delivered_at) = CURDATE()))
        OR (DATE(o.created_at) = CURDATE() AND NOT EXISTS (SELECT 1 FROM rider_deliveries t2 WHERE t2.order_id = o.id)))";
}

// Mga rider na online at walang active na delivery
function free_riders($conn) {
    $q = $conn->query("SELECT u.id, u.username FROM users u JOIN rider_presence p ON p.rider_id = u.id
        WHERE u.role = 'rider' AND u.is_blocked = 0 AND p.last_seen >= NOW() - INTERVAL 90 SECOND
          AND NOT EXISTS (SELECT 1 FROM orders o WHERE o.rider_id = u.id AND o.status = 'out_for_delivery')
        ORDER BY u.username");
    return $q ? $q->fetch_all(MYSQLI_ASSOC) : [];
}

// Admin: ilipat ang active delivery sa ibang free na rider (hal. na-lowbat ang rider)
function reassign_order($conn, $orderId, $newRider) {
    $oid = (int)$orderId; $rid = (int)$newRider;
    $lock = $conn->query("SELECT GET_LOCK('kylyn_auto_assign', 3) AS l")->fetch_assoc();
    if ((int)($lock['l'] ?? 0) !== 1) return false;
    try {
        if (!in_array($rid, array_map('intval', array_column(free_riders($conn), 'id')), true)) return false;
        $conn->query("UPDATE orders SET rider_id = $rid, rider_lat = NULL, rider_lng = NULL WHERE id = $oid AND status = 'out_for_delivery'");
        if ($conn->affected_rows < 1) return false;
        $conn->query("REPLACE INTO rider_deliveries (order_id, rider_id, assigned_at) VALUES ($oid, $rid, NOW())");
        if (function_exists('send_order_message')) send_order_message($conn, $oid, 'out_for_delivery', $rid);
        return true;
    } finally {
        $conn->query("SELECT RELEASE_LOCK('kylyn_auto_assign')");
    }
}