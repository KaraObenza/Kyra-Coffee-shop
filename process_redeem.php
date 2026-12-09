<?php
session_start();
include 'db_connect.php';
require_once 'inventory_helper.php';
require_once 'stock_helper.php';
ensure_inventory_schema($conn);

// So SQL errors are caught by try/catch
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

header('Content-Type: application/json');

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'customer') {
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

$user_id = intval($_SESSION['user_id'] ?? 0);
$item_id = intval($_POST['redeem_item_id'] ?? 0);
$size    = $_POST['size'] ?? 'Small';

$address = trim($_POST['address'] ?? 'N/A');
$phone   = trim($_POST['phone'] ?? 'N/A');
$notes   = trim($_POST['notes'] ?? '');

// Only allowed sizes (avoids SQL injection / wrong size)
$size_columns = [
    'X-Small' => 'redeem_points_xsmall',
    'Small'   => 'redeem_points_small',
    'Medium'  => 'redeem_points_medium',
    'Large'   => 'redeem_points_large'
];
if ($item_id <= 0 || !isset($size_columns[$size])) {
    echo json_encode(['success' => false, 'message' => 'Invalid item.']);
    exit;
}

try {
    // Fetch the product and the REAL points cost from the database (not from the browser)
    $col = $size_columns[$size];
    $stmt = $conn->prepare("SELECT id, name, $col AS cost FROM products WHERE id = ?");
    $stmt->bind_param("i", $item_id);
    $stmt->execute();
    $prod = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$prod) {
        echo json_encode(['success' => false, 'message' => 'Product not found.']);
        exit;
    }

    $cost = intval($prod['cost']);
    if ($cost <= 0) {
        echo json_encode(['success' => false, 'message' => 'This size is not available for redemption.']);
        exit;
    }

    // STOCK CHECK: same lock as place_order.php to avoid racing on the last stock
    $lock = $conn->query("SELECT GET_LOCK('kylyn_order', 10) AS l");
    if (!$lock || intval($lock->fetch_assoc()['l']) !== 1) throw new RuntimeException('System busy, please try again.');

    $recipes = sh_recipes($conn);
    $available_stock = sh_available($conn, $recipes);   // pending orders already deducted
    $need = sh_need([['t' => 'recipe', 'pid' => $item_id, 'size' => $size, 'qty' => 1]], $recipes);
    if (empty($need)) throw new RuntimeException('This size is not available right now.');
    foreach ($need as $iid => $amt) {
        if ($amt > ($available_stock[$iid] ?? 0) + 0.000001) {
            throw new RuntimeException("The $size size is out of stock.");
        }
    }

    $conn->begin_transaction();

    // 1. Lock the user row so a double-click can't double-redeem
    $stmt = $conn->prepare("SELECT points_redeemed FROM users WHERE id = ? FOR UPDATE");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$user) {
        $conn->rollback();
        echo json_encode(['success' => false, 'message' => 'User not found.']);
        exit;
    }

    // POINTS ARE BASED ON COMPLETED ORDERS (SUM-based)
    $completedQ = $conn->prepare("
        SELECT COALESCE(SUM(total), 0) AS completed_total
        FROM orders
        WHERE customer_id = ? AND status = 'completed'
    ");
    $completedQ->bind_param("i", $user_id);
    $completedQ->execute();
    $completed_total = floatval($completedQ->get_result()->fetch_assoc()['completed_total'] ?? 0);
    $completedQ->close();

    $earned    = (int) floor($completed_total / 50);
    $redeemed  = intval($user['points_redeemed']);
    $available = $earned - $redeemed;

    if ($available < $cost) {
        $conn->rollback();
        echo json_encode(['success' => false, 'message' => 'Not enough points. Available: ' . max(0, $available) . ' pts, Needed: ' . $cost . ' pts.']);
        exit;
    }

    // 2. Add to redeemed points (total_spent is NOT touched)
    $new_available = $available - $cost;
    $stmt = $conn->prepare("UPDATE users SET points_redeemed = points_redeemed + ?, points = ? WHERE id = ?");
    $stmt->bind_param("iii", $cost, $new_available, $user_id);
    $stmt->execute();
    $stmt->close();

    // 3. Create the Order
    $order_code     = 'KYL-REDEEM-' . strtoupper(uniqid());
    $total          = 0.00;
    $payment_method = 'Redeem';
    $status         = 'pending';
    $final_notes    = "Redeemed $size size using $cost points.";
    if (!empty($notes)) { $final_notes .= " | Notes: " . $notes; }

    $stmt = $conn->prepare("INSERT INTO orders (order_code, customer_id, total, payment_method, status, delivery_address, phone, notes, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())");
    $stmt->bind_param("sidsssss", $order_code, $user_id, $total, $payment_method, $status, $address, $phone, $final_notes);
    $stmt->execute();
    $order_id = $conn->insert_id;
    $stmt->close();

    // 4. Save the item (including SIZE)
    $qty = 1;
    $stmt = $conn->prepare("INSERT INTO order_items (order_id, product_name, quantity, price, size) VALUES (?, ?, ?, ?, ?)");
    $stmt->bind_param("isids", $order_id, $prod['name'], $qty, $total, $size);
    $stmt->execute();
    $stmt->close();

    // 5. INVENTORY: only save the stock plan; it is deducted when admin/employee accepts
    $plan = json_encode([['t' => 'recipe', 'pid' => $item_id, 'size' => (string)$size, 'qty' => 1]]);
    $stmt = $conn->prepare("UPDATE orders SET stock_plan = ?, stock_deducted = 0 WHERE id = ?");
    $stmt->bind_param("si", $plan, $order_id);
    $stmt->execute();
    $stmt->close();

    $conn->commit();
    echo json_encode(['success' => true, 'message' => 'Successfully redeemed!']);

} catch (Throwable $e) {
    @$conn->rollback();
    $msg = ($e instanceof RuntimeException) ? $e->getMessage() : 'Database error: ' . $e->getMessage();
    echo json_encode(['success' => false, 'message' => $msg]);
}
exit;
?>