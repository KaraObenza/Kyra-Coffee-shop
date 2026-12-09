<?php
include 'db_connect.php';
header('Content-Type: application/json');

$checkPhone = $conn->query("SHOW COLUMNS FROM orders LIKE 'phone'");
$hasPhone = ($checkPhone && $checkPhone->num_rows > 0);

$checkNotes = $conn->query("SHOW COLUMNS FROM orders LIKE 'notes'");
$hasNotes = ($checkNotes && $checkNotes->num_rows > 0);

$phoneSelect = $hasPhone ? "o.phone," : "'N/A' as phone,";
$notesSelect = $hasNotes ? "o.notes," : "'N/A' as notes,";

// 🔧 KASAMA NA ANG LAHAT NG STATUS
$query = "
    SELECT o.id, o.order_code, o.customer_id, o.total, o.status, o.created_at, 
           o.payment_method, o.payment_status, o.gcash_receipt, 
           o.delivery_address, $phoneSelect $notesSelect u.username 
    FROM orders o 
    JOIN users u ON o.customer_id = u.id 
    WHERE o.status IN ('pending', 'preparing', 'ready', 'out_for_delivery', 'delivered')
    ORDER BY o.created_at DESC
";

$result = $conn->query($query);

if (!$result) {
    echo json_encode(['error' => $conn->error]);
    exit;
}

$orders = [];
while($row = $result->fetch_assoc()) {
    $oid = $row['id'];
    $items_query = $conn->query("SELECT product_name, quantity FROM order_items WHERE order_id = $oid");
    $items = [];
    if ($items_query) {
        while($i = $items_query->fetch_assoc()) {
            $items[] = $i['quantity'] . 'x ' . $i['product_name'];
        }
    }
    $row['items_list'] = implode(', ', $items);
    
    $time_diff = time() - strtotime($row['created_at']);
    if ($time_diff < 60) $time = "Just now";
    elseif ($time_diff < 3600) $time = floor($time_diff / 60) . " mins ago";
    else $time = floor($time_diff / 3600) . " hours ago";
    $row['time_ago'] = $time;
    
    $orders[] = $row;
}
echo json_encode($orders);
?>