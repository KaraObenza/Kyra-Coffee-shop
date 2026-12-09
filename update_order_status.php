<?php
session_start();
include 'db_connect.php';
require_once 'inventory_helper.php';
require_once 'chat_helper.php';
ensure_inventory_schema($conn);

// Para mahuli ng try/catch ang mga SQL error
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

if (!isset($_SESSION['role']) || ($_SESSION['role'] !== 'admin' && $_SESSION['role'] !== 'employee')) {
    header("Location: login.html");
    exit;
}

$order_id = isset($_GET['id']) ? intval($_GET['id']) : 0;
$new_status = isset($_GET['status']) ? strtolower(trim($_GET['status'])) : '';

$redirect = ($_SESSION['role'] === 'admin') ? 'admin_orders.php' : 'employee_dashboard.php';
$error = '';

if ($order_id > 0 && !empty($new_status)) {
    try {
        // ACCEPT ORDER: dito babawasan ang inventory (isang beses lang kada order)
        if ($new_status === 'preparing') {
            apply_order_stock($conn, $order_id);
        }

        $stmt = $conn->prepare("UPDATE orders SET status = ? WHERE id = ?");
        $stmt->bind_param("si", $new_status, $order_id);
        $stmt->execute();
        $changed = $stmt->affected_rows > 0;   // iwas dobleng message
        $stmt->close();

        if ($changed) send_order_message($conn, $order_id, $new_status);
    } catch (Throwable $e) {
        $error = ($e instanceof RuntimeException) ? $e->getMessage() : 'Could not update the order. Please try again.';
        error_log("update_order_status: " . $e->getMessage());
    }
}

if ($error !== '') {
    header("Location: $redirect?stock_error=" . urlencode($error));
} else {
    header("Location: $redirect");
}
exit;