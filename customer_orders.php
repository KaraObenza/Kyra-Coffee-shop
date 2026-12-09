<?php
session_start();
include 'db_connect.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'customer') {
    header("Location: login.html");
    exit;
}

$user_id = $_SESSION['user_id'] ?? 0;

// 🔧 IBINALIK KO ITO PARA SA NAVBAR BADGES
$unreadQuery = $conn->query("SELECT COUNT(*) as total FROM messages WHERE receiver_id = $user_id AND is_read = 0");
$unreadCount = $unreadQuery->fetch_assoc()['total'] ?? 0;

$wishQuery = $conn->query("SELECT COUNT(*) as total FROM wishlists WHERE user_id = $user_id");
$wishlistCount = $wishQuery->fetch_assoc()['total'] ?? 0;

// ===================== ORDER AGAIN: kunin ang mga item ng isang order (JSON) =====================
if (isset($_GET['reorder'])) {
    header('Content-Type: application/json; charset=utf-8');
    $rid = intval($_GET['reorder']);
    $uid = intval($user_id);

    // Sariling order lang ng customer
    $chk = $conn->prepare("SELECT id FROM orders WHERE id = ? AND customer_id = ?");
    $chk->bind_param("ii", $rid, $uid);
    $chk->execute();
    $chk->store_result();
    if ($chk->num_rows === 0) {
        echo json_encode(['ok' => false, 'message' => 'Hindi nahanap ang order.']);
        exit;
    }
    $chk->close();

    $st = $conn->prepare("SELECT product_id, product_name, size, quantity FROM order_items WHERE order_id = ?");
    $st->bind_param("i", $rid);
    $st->execute();
    $rs = $st->get_result();
    $items = [];
    while ($row = $rs->fetch_assoc()) {
        $items[] = [
            'product_id'   => (int)$row['product_id'],
            'product_name' => $row['product_name'],
            'size'         => $row['size'],
            'quantity'     => (int)$row['quantity']
        ];
    }
    echo json_encode(['ok' => true, 'items' => $items]);
    exit;
}

// HANDLE REVIEW SUBMISSION
if (isset($_POST['submit_review'])) {
    $oid = intval($_POST['order_id']);
    $p_rating = intval($_POST['product_rating'] ?? 0);
    $e_rating = 0;   // wala nang employee rating sa form
    $r_rating = intval($_POST['rider_rating'] ?? 0);
    
    $p_text = trim($_POST['product_feedback'] ?? '');
    $r_text = trim($_POST['rider_feedback'] ?? '');
    $overall_text = trim($_POST['overall_feedback'] ?? '');
    
    // Required: Product rating, Rider rating, at Overall Experience
    if ($p_rating < 1 || $p_rating > 5 || $r_rating < 1 || $r_rating > 5 || $overall_text === '') {
        header("Location: customer_orders.php?tab=delivered");
        exit;
    }

    $combined_text = "Product: $p_text | Rider: $r_text | Overall: $overall_text";
    
    $review_image = null;
    if (isset($_FILES['review_image']) && $_FILES['review_image']['error'] === UPLOAD_ERR_OK) {
        $uploadDir = 'uploads/reviews/';
        if (!is_dir($uploadDir)) mkdir($uploadDir, 0777, true);
        $ext = strtolower(pathinfo($_FILES['review_image']['name'], PATHINFO_EXTENSION));
        if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'])) {
            $filename = uniqid('review_') . '.' . $ext;
            if (move_uploaded_file($_FILES['review_image']['tmp_name'], $uploadDir . $filename)) {
                $review_image = $uploadDir . $filename;
            }
        }
    }
    
    // Sariling order lang na "delivered" ang puwedeng i-review
    $order_query = $conn->query("SELECT rider_id FROM orders WHERE id = $oid AND customer_id = " . intval($user_id) . " AND status = 'delivered'");
    $order_data = $order_query->fetch_assoc();
    if (!$order_data) { header("Location: customer_orders.php"); exit; }
    $rider_id = $order_data['rider_id'] ?? 0;

    $check_column = $conn->query("SHOW COLUMNS FROM reviews LIKE 'review_image'");
    $has_image_column = ($check_column && $check_column->num_rows > 0);

    if ($has_image_column) {
        $stmt = $conn->prepare("INSERT INTO reviews (order_id, customer_id, rider_id, product_rating, employee_rating, rider_rating, review_text, review_image) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        if ($stmt) {
            $stmt->bind_param("iiiiiiss", $oid, $user_id, $rider_id, $p_rating, $e_rating, $r_rating, $combined_text, $review_image);
            $stmt->execute();
        }
    } else {
        $stmt = $conn->prepare("INSERT INTO reviews (order_id, customer_id, rider_id, product_rating, employee_rating, rider_rating, review_text) VALUES (?, ?, ?, ?, ?, ?, ?)");
        if ($stmt) {
            $stmt->bind_param("iiiiiis", $oid, $user_id, $rider_id, $p_rating, $e_rating, $r_rating, $combined_text);
            $stmt->execute();
        }
    }

    $conn->query("UPDATE orders SET status = 'completed' WHERE id = $oid");
    header("Location: customer_orders.php?tab=completed");
    exit;
}

// ===== TABS, SEARCH, FILTER, SORT, PAGINATION =====
$tabs = [
    'all' => 'All', 'pending' => 'Pending', 'preparing' => 'Preparing',
    'out_for_delivery' => 'Out for Delivery', 'delivered' => 'Delivered', 'completed' => 'Completed', 'cancelled' => 'Cancelled'
];
$dates = ['all' => 'All Time', 'today' => 'Today', 'week' => 'This Week', 'month' => 'This Month'];
$payments = ['all' => 'All Payments', 'COD' => 'Cash on Delivery', 'GCash' => 'GCash', 'Redeem' => 'Points Redeemed'];
$sorts = ['newest' => 'Newest First', 'oldest' => 'Oldest First', 'high' => 'Total (High to Low)', 'low' => 'Total (Low to High)'];

function pick($key, $list, $default) {
    $v = $_GET[$key] ?? $default;
    return (is_string($v) && isset($list[$v])) ? $v : $default;
}
$tab = pick('tab', $tabs, 'all');
$date = pick('date', $dates, 'all');
$payment = pick('payment', $payments, 'all');
$sort = pick('sort', $sorts, 'newest');
$search = trim((string)($_GET['search'] ?? ''));
$page = max(1, intval($_GET['page'] ?? 1));
$per_page = 10;

$statusSql = "LOWER(REPLACE(o.status, ' ', '_'))";
$where = "o.customer_id = " . intval($user_id);
if ($date === 'today') $where .= " AND DATE(o.created_at) = CURDATE()";
if ($date === 'week')  $where .= " AND YEARWEEK(o.created_at, 1) = YEARWEEK(CURDATE(), 1)";
if ($date === 'month') $where .= " AND YEAR(o.created_at) = YEAR(CURDATE()) AND MONTH(o.created_at) = MONTH(CURDATE())";
if ($payment === 'COD') $where .= " AND (o.payment_method = 'COD' OR o.payment_method IS NULL)";
elseif ($payment !== 'all') $where .= " AND o.payment_method = '$payment'";
if ($search !== '') {
    $q = $conn->real_escape_string(addcslashes($search, '%_\\'));
    $where .= " AND (o.order_code LIKE '%$q%' OR EXISTS (SELECT 1 FROM order_items oi WHERE oi.order_id = o.id AND oi.product_name LIKE '%$q%'))";
}

// Bilang kada tab
$counts = array_fill_keys(array_keys($tabs), 0);
$cq = $conn->query("SELECT $statusSql AS s, COUNT(*) AS c FROM orders o WHERE $where GROUP BY s");
while ($cq && $row = $cq->fetch_assoc()) {
    if (isset($counts[$row['s']])) $counts[$row['s']] = intval($row['c']);
    $counts['all'] += intval($row['c']);
}

if ($tab !== 'all') $where .= " AND $statusSql = '$tab'";
$total_rows = $counts[$tab];
$total_pages = max(1, (int) ceil($total_rows / $per_page));
$page = min($page, $total_pages);
$offset = ($page - 1) * $per_page;
$orderBy = ['newest' => 'o.created_at DESC', 'oldest' => 'o.created_at ASC', 'high' => 'o.total DESC, o.created_at DESC', 'low' => 'o.total ASC, o.created_at DESC'][$sort];

// Gumawa ng link na hindi nawawala ang ibang filter
function orders_url($changes) {
    global $tab, $date, $payment, $sort, $search;
    $p = array_merge(['tab' => $tab, 'date' => $date, 'payment' => $payment, 'sort' => $sort, 'search' => $search, 'page' => 1], $changes);
    return htmlspecialchars('customer_orders.php?' . http_build_query($p));
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Orders - Kylyn Café</title>
    <link href='https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css' rel='stylesheet'>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
    <link rel="stylesheet" href="notification.css">
    <style>
        @import url('https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700&display=swap');
        :root { --accent: #CEB180; --accent-dark: #b89d6f; --dark: #161515; --gray: #777; --bg: #f5f5f5; }
        * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Outfit', sans-serif; }
        body { background: var(--bg); color: var(--dark); }
        html { font-size: 62.5%; }

        /* HEADER & NAV */
        header.cust-header {
            background: var(--dark); padding: 2rem 9%; display: flex; align-items: center; justify-content: space-between; position: sticky; top: 0; z-index: 1000; box-shadow: 0 .5rem 1rem rgba(0,0,0,0.5);
        }
        header.cust-header .logo { font-size: 3rem; font-weight: 700; color: rgb(255, 250, 160); text-decoration: none; }
        header.cust-header .logo span { color: var(--accent); }

        header #toggler { display: none; }
        header .fa-bars { font-size: 3rem; color: var(--accent); border-radius: .5rem; padding: .5rem; cursor: pointer; border: .1rem solid rgba(255,255,255,0.3); display: none; }

        .cust-nav { display: flex; align-items: center; gap: 2rem; }
        .cust-nav a { font-size: 2rem; color: var(--accent); display: flex; align-items: center; gap: 0.5rem; text-decoration: none; position: relative; }
        .cust-nav a:hover, .cust-nav a.active { color: yellow; }
        .nav-badge { position: absolute; top: -5px; right: -10px; background: #e74c3c; color: #fff; font-size: 1.2rem; font-weight: 700; width: 20px; height: 20px; border-radius: 50%; display: flex; align-items: center; justify-content: center; }
        .logout-btn:hover i { color: yellow !important; }
        .cust-actions { display: flex; align-items: center; gap: 1.5rem; }
        .cart-icon { position: relative; font-size: 2.5rem; color: var(--accent); text-decoration: none; }
        .cart-icon:hover { color: yellow; }
        .cart-badge { position: absolute; top: -5px; right: -10px; background: #e74c3c; color: #fff; font-size: 1.2rem; font-weight: 700; width: 20px; height: 20px; border-radius: 50%; display: flex; align-items: center; justify-content: center; }
        
        /* 🔧 LOGOUT BUTTON (FONT AWESOME PARA WALANG PUTING KAHON) */
        .logout-btn { font-size: 2.5rem; color: var(--accent); text-decoration: none; background: none; cursor: pointer; display: flex; align-items: center; justify-content: center; padding: 0; border: none; transition: 0.3s; }
        .logout-btn:hover { color: yellow; }

        /* ORDERS WRAPPER */
        .orders-wrapper { max-width: 900px; margin: 35px auto; padding: 0 20px; }
        .orders-title { font-size: 26px; font-weight: 700; margin-bottom: 25px; display: flex; align-items: center; gap: 10px; }
        .orders-title i { color: var(--accent); }

        .order-card { background: #fff; border-radius: 16px; box-shadow: 0 4px 20px rgba(0,0,0,0.05); margin-bottom: 20px; overflow: hidden; }
        .order-header { background: #f8f5f0; padding: 15px 25px; display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid #eee; }
        .order-header .order-info strong { display: block; font-size: 15px; color: var(--dark); margin-bottom: 3px; }
        .order-header .order-info span { font-size: 12px; color: var(--gray); }
        
        .order-status { padding: 6px 14px; border-radius: 20px; font-size: 12px; font-weight: 700; text-transform: uppercase; }
        .status-pending { background: #ffeaa7; color: #d63031; }
        .status-preparing { background: #74b9ff; color: #fff; }
        .status-ready { background: #fdcb6e; color: #333; }
        .status-out_for_delivery { background: #0984e3; color: #fff; }
        .status-delivered { background: #00b894; color: #fff; }
        .status-completed { background: #55efc4; color: #333; }
        .status-cancelled { background: #ff7675; color: #fff; }

        .order-body { padding: 20px 25px; display: flex; justify-content: space-between; align-items: flex-end; }
        .order-items { flex: 1; }
        .order-item { display: flex; justify-content: space-between; font-size: 14px; color: var(--dark); margin-bottom: 8px; }
        .order-total { text-align: right; min-width: 150px; margin-left: 20px; }
        .order-total span { display: block; font-size: 12px; color: var(--gray); margin-bottom: 5px; }
        .order-total strong { font-size: 20px; color: var(--accent-dark); }

        .action-area { padding: 0 25px 20px; display: flex; gap: 10px; }
        .btn-complete-large, .btn-order-again, .btn-track { flex: 1; padding: 12px; border: none; border-radius: 8px; font-weight: 600; font-size: 14px; cursor: pointer; display: flex; align-items: center; justify-content: center; gap: 8px; text-decoration: none; }
        .btn-complete-large { background: #00b894; color: #fff; }
        .btn-order-again { background: #f0f0f0; color: #333; }
        .btn-order-again:hover { background: #e4e4e4; }
        .btn-order-again:disabled { opacity: .6; cursor: wait; }
        .btn-track { background: #0984e3; color: #fff; }

        /* MODAL REVIEW */
        .modal-overlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.6); z-index: 9999; align-items: center; justify-content: center; backdrop-filter: blur(5px); }
        .modal-box { background: #fff; padding: 30px; border-radius: 16px; width: 95%; max-width: 500px; text-align: center; max-height: 90vh; overflow-y: auto; box-shadow: 0 10px 30px rgba(0,0,0,0.2); }
        .modal-box h3 { font-size: 2.2rem; margin-bottom: 2rem; color: var(--dark); }
        .modal-box label { font-weight: 600; display: block; margin-bottom: 8px; font-size: 1.5rem; color: var(--dark); text-align: left; }
        .feedback-box { width: 100%; padding: 12px; border: 1px solid #ddd; border-radius: 8px; margin-bottom: 20px; font-family: inherit; font-size: 1.4rem; resize: none; box-sizing: border-box; background: #fafafa; }
        .feedback-box:focus { border-color: var(--accent); outline: none; }
        
        .star-container { display: flex; gap: 8px; justify-content: flex-start; margin-bottom: 15px; }
        .star-svg { cursor: pointer; transition: 0.2s; }
        .upload-area { display: block; margin-bottom: 20px; padding: 15px; border: 2px dashed #ddd; border-radius: 8px; cursor: pointer; color: var(--gray); font-size: 1.4rem; }
        .upload-area:hover { border-color: var(--accent); }

        .req { color: #e74c3c; }
        .req-note { font-size: 1.2rem; color: var(--gray); text-align: left; margin-bottom: 1.5rem; }
        .field-error { display: none; color: #e74c3c; font-size: 1.3rem; text-align: left; margin: -12px 0 16px; }

        /* MAP MODAL */
        .map-modal { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.8); z-index: 9999; align-items: center; justify-content: center; }
        .map-modal-content { background: #fff; width: 90%; max-width: 600px; height: 80vh; border-radius: 16px; overflow: hidden; position: relative; }
        #customerTrackMap { height: 100%; width: 100%; }
        .close-map { position: absolute; top: 15px; right: 15px; background: #fff; border: none; width: 40px; height: 40px; border-radius: 50%; cursor: pointer; font-size: 24px; z-index: 1000; box-shadow: 0 2px 10px rgba(0,0,0,0.2); display: flex; align-items: center; justify-content: center; }
        
        .map-details-box { position: absolute; bottom: 20px; left: 20px; right: 20px; background: rgba(255,255,255,0.95); border-radius: 12px; padding: 15px; z-index: 1000; box-shadow: 0 4px 15px rgba(0,0,0,0.2); display: flex; justify-content: space-between; align-items: center; }
        .map-details-box .info p { margin: 5px 0; font-size: 14px; color: #333; display: flex; align-items: center; gap: 8px; }
        .map-details-box .info i { color: #007bff; }
        
        .btn-msg-rider { background: #0984e3; color: #fff; padding: 10px 20px; border-radius: 8px; text-decoration: none; font-weight: 600; display: inline-flex; align-items: center; gap: 8px; transition: 0.3s; }
        .btn-msg-rider:hover { background: #0873c4; }

        /* 🔧 LOGOUT CONFIRMATION MODAL STYLES */
        .logout-overlay { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(22, 21, 21, .75); backdrop-filter: blur(5px); display: flex; align-items: center; justify-content: center; z-index: 9999; opacity: 0; visibility: hidden; transition: .3s; }
        .logout-overlay.active { opacity: 1; visibility: visible; }
        .logout-modal-box { background: #fff; width: 90%; max-width: 400px; border-radius: 2rem; padding: 4rem 3rem 3rem; border-top: .6rem solid yellow; transform: scale(.9); transition: .3s; text-align: center; position: relative; }
        .logout-overlay.active .logout-modal-box { transform: scale(1); }
        .logout-icon-wrapper { display: flex; align-items: center; justify-content: center; width: 8rem; height: 8rem; margin: 0 auto 2rem; border-radius: 50%; background: #161515; color: #f39c12; font-size: 3.5rem; border: .3rem dashed #f39c12; }
        .logout-modal-box h2 { font-size: 2.5rem; color: var(--dark); margin-bottom: 1rem; font-weight: 700; }
        .logout-modal-box p { font-size: 1.6rem; color: #777; margin-bottom: 2.5rem; line-height: 1.5; }
        .logout-modal-buttons { display: flex; gap: 1.2rem; flex-direction: column; }
        .logout-modal-btn { display: block; width: 100%; padding: 1.3rem; border-radius: 5rem; font-size: 1.6rem; font-weight: 600; cursor: pointer; text-align: center; transition: 0.2s; }
        .logout-btn-outline { background: transparent; border: 0.2rem solid var(--dark); color: var(--dark); }
        .logout-btn-outline:hover { background: #f5f5f5; }
        .logout-btn-dark { background: var(--dark); color: #fff; border: 0.2rem solid var(--dark); }
        .logout-btn-dark:hover { background: #333; }

        .modal-close-x {
            position: absolute; top: 1.5rem; right: 1.8rem; font-size: 2.5rem; color: #bbb; 
            cursor: pointer; background: none; border: none; padding: 0; 
            display: flex; align-items: center; justify-content: center; transition: 0.3s;
        }
        .modal-close-x:hover { color: #e74c3c; }

        /* TABS, TOOLBAR, PAGINATION */
        .order-tabs { display: flex; flex-wrap: wrap; gap: 8px; padding-bottom: 8px; margin-bottom: 15px; }
        .order-tabs a { white-space: nowrap; text-decoration: none; background: #fff; color: var(--dark); padding: 9px 16px; border-radius: 30px; font-size: 13px; font-weight: 600; box-shadow: 0 2px 6px rgba(0,0,0,0.05); }
        .order-tabs a span { background: rgba(0,0,0,0.08); border-radius: 10px; padding: 1px 7px; margin-left: 4px; font-size: 11px; }
        .order-tabs a.active { background: var(--accent); color: #fff; }
        .order-toolbar { display: flex; flex-wrap: wrap; gap: 10px; margin-bottom: 15px; }
        .order-toolbar input, .order-toolbar select { padding: 11px 14px; border: 1px solid #ddd; border-radius: 10px; font-size: 13px; background: #fff; outline: none; }
        .order-toolbar input { flex: 1 1 100%; }
        .order-toolbar select { flex: 1; min-width: 140px; }
        .order-toolbar button, .order-toolbar .reset { padding: 11px 18px; border: none; border-radius: 10px; font-size: 13px; font-weight: 600; cursor: pointer; text-decoration: none; }
        .order-toolbar button { background: var(--accent); color: #fff; }
        .order-toolbar .reset { background: #e9e9e9; color: var(--dark); }
        .result-info { font-size: 13px; color: var(--gray); margin-bottom: 15px; }
        .pagination { display: flex; justify-content: center; flex-wrap: wrap; gap: 6px; margin: 25px 0; }
        .pagination a, .pagination span { min-width: 38px; padding: 9px 13px; text-align: center; border-radius: 8px; background: #fff; color: var(--dark); text-decoration: none; font-size: 13px; font-weight: 600; box-shadow: 0 2px 6px rgba(0,0,0,0.05); }
        .pagination a.active { background: var(--accent); color: #fff; }
        .pagination span { color: #bbb; }

        /* REVIEW PHOTO PREVIEW */
        .review-preview { display: none; position: relative; height: 200px; border: 2px dashed #ddd; border-radius: 8px; background: #fafafa; margin-bottom: 10px; overflow: hidden; }
        .review-preview img { width: 100%; height: 100%; object-fit: contain; }
        .review-preview button { position: absolute; top: 8px; right: 8px; width: 30px; height: 30px; border: none; border-radius: 50%; background: #e74c3c; color: #fff; font-size: 18px; cursor: pointer; }

        @media (max-width: 768px) {
            header .fa-bars { display: block; }
            header .cust-nav {
                position: absolute; top: 100%; left: 0; right: 0; background: #333;
                border-top: .1rem solid rgba(255, 255, 255, 0.1); clip-path: polygon(0 0, 100% 0, 100% 0, 0 0);
                flex-direction: column; padding: 1rem; transition: clip-path 0.3s ease;
            }
            header #toggler:checked ~ .cust-nav { clip-path: polygon(0 0, 100% 0, 100% 100%, 0 100%); }
            header .cust-nav a { margin: 1.5rem; padding: 1.5rem; background: #141313; display: block; text-align: center; width: 100%; justify-content: center; }
            .orders-wrapper { padding: 0 10px; }
            .order-body { flex-direction: column; align-items: flex-start; }
            .order-total { text-align: left; margin: 10px 0 0 0; }
        }
    </style>
</head>
<body>

    <header class="cust-header">
        <input type="checkbox" id="toggler">
        <label for="toggler" class="fas fa-bars"></label>

        <a href="customer_dashboard.php" class="logo">Kylyn <span>Cafe</span></a>
        
        <nav class="cust-nav">
            <a href="menu.html"><i class='bx bx-coffee'></i> Menu</a>
            <a href="customer_orders.php" class="active"><i class='bx bx-receipt'></i> My Orders</a>
            
            <a href="wishlist.php">
                <i class='bx bx-heart'></i> Wishlist 
                <?php if($wishlistCount > 0): ?>
                    <span class='nav-badge' id='nav-wish-badge'><?= $wishlistCount ?></span>
                <?php endif; ?>
            </a>
            
            <a href="customer_messages.php"><i class='bx bx-message-dots'></i> Messages <?php if($unreadCount > 0) echo "<span class='nav-badge'>$unreadCount</span>"; ?></a>
            <a href="customer_profile.php"><i class='bx bx-user'></i> Profile</a>
        </nav>

        <div class="cust-actions">
            <a href="customer_cart.php" class="cart-icon"><i class='bx bx-cart'></i><span class="cart-badge" id="cartBadge" style="display:none;">0</span></a>
            
           <button class="logout-btn" onclick="openLogoutModal()" title="Logout" style="background: none; border: none; cursor: pointer; display: flex; align-items: center; justify-content: center; padding: 0;">
                <i class='bx bx-exit' style="font-size: 2.5rem; color: var(--accent);"></i>
           </button>
        </div>
    </header>

    <div class="orders-wrapper">
        <div class="orders-title"><i class='bx bx-receipt'></i> My Orders</div>

        <div class="order-tabs">
            <?php foreach ($tabs as $key => $label): ?>
                <a href="<?= orders_url(['tab' => $key]) ?>" class="<?= $tab === $key ? 'active' : '' ?>"><?= $label ?> <span><?= $counts[$key] ?></span></a>
            <?php endforeach; ?>
        </div>

        <form method="get" action="customer_orders.php" class="order-toolbar">
            <input type="hidden" name="tab" value="<?= $tab ?>">
            <input type="search" name="search" value="<?= htmlspecialchars($search) ?>" placeholder="Search order ID o pangalan ng item, tapos pindutin ang Enter">
            <?php foreach (['date' => [$dates, $date], 'payment' => [$payments, $payment], 'sort' => [$sorts, $sort]] as $name => [$list, $current]): ?>
                <select name="<?= $name ?>" onchange="this.form.submit()">
                    <?php foreach ($list as $val => $label): ?>
                        <option value="<?= $val ?>" <?= $current === $val ? 'selected' : '' ?>><?= $label ?></option>
                    <?php endforeach; ?>
                </select>
            <?php endforeach; ?>
            <button type="submit"><i class='bx bx-search'></i> Search</button>
            <a href="customer_orders.php" class="reset">Reset</a>
        </form>

        <?php if ($total_rows > 0): ?>
            <p class="result-info">Showing <?= $offset + 1 ?>-<?= min($offset + $per_page, $total_rows) ?> of <?= $total_rows ?> orders</p>
        <?php endif; ?>

        <?php
        $result = $conn->query("
            SELECT o.*, r.username as rider_name
            FROM orders o
            LEFT JOIN users r ON o.rider_id = r.id
            WHERE $where
            ORDER BY $orderBy
            LIMIT $per_page OFFSET $offset
        ");

        if ($result->num_rows === 0) {
            echo '<div class="empty-orders" style="text-align:center; padding: 50px; background:#fff; border-radius:16px;"><h3>No orders found</h3><a href="menu.html" style="display:inline-block; margin-top:15px; padding:10px 20px; background:#CEB180; color:#fff; text-decoration:none; border-radius:5px;">Order Now</a></div>';
        } else {
            while ($order = $result->fetch_assoc()) {
                $status_raw = strtolower(str_replace(' ', '_', $order['status']));
                // Pinalitan ang 'ready' ng 'To Deliver'
                if ($status_raw === 'ready') {
                    $status_text = 'To Deliver';
                    $status_display_class = 'ready'; 
                } else {
                    $status_text = ucwords(str_replace('_', ' ', $status_raw));
                    $status_display_class = $status_raw;
                }
                
                echo '<div class="order-card">
                        <div class="order-header">
                            <div class="order-info">
                                <strong>Order #' . htmlspecialchars($order['order_code']) . '</strong>
                                <span>' . date('M d, Y h:i A', strtotime($order['created_at'])) . '</span>
                            </div>
                            <div class="order-status status-' . $status_display_class . '">' . $status_text . '</div>
                        </div>';

                echo '<div class="order-body">
                        <div class="order-items">';
                $item_stmt = $conn->prepare("SELECT * FROM order_items WHERE order_id = ?");
                $item_stmt->bind_param("i", $order['id']);
                $item_stmt->execute();
                $items = $item_stmt->get_result();
                while ($item = $items->fetch_assoc()) {
                    echo '<div class="order-item"><span>' . htmlspecialchars($item['product_name']) . ' x' . $item['quantity'] . '</span><span>₱' . number_format($item['price'], 2) . '</span></div>';
                }
                echo '</div>
                        <div class="order-total"><span>Total</span><strong>₱' . number_format($order['total'], 2) . '</strong></div>
                    </div>';

                if ($status_raw === 'out_for_delivery') {
                    echo '<div class="action-area">
                            <button onclick="openMap(' . $order['id'] . ', \'' . htmlspecialchars(addslashes($order['rider_name'] ?? 'Rider'), ENT_QUOTES) . '\', ' . intval($order['rider_id']) . ')" class="btn-track"><i class="bx bx-map"></i> Track Rider (Out for Delivery)</button>
                          </div>';
                } elseif ($status_raw === 'delivered') {
                    echo '<div class="action-area">
                            <button onclick="openReviewModal(' . $order['id'] . ')" class="btn-complete-large"><i class="bx bx-check-double"></i> Order Received & Rate</button>
                            <button type="button" onclick="orderAgain(' . intval($order['id']) . ', this)" class="btn-order-again"><i class="bx bx-refresh"></i> Order Again</button>
                          </div>';
                } elseif ($status_raw === 'completed') {
                    echo '<div class="action-area">
                            <button type="button" onclick="orderAgain(' . intval($order['id']) . ', this)" class="btn-order-again" style="width:100%;"><i class="bx bx-refresh"></i> Order Again</button>
                          </div>';
                }
                echo '</div>';
            }
        }
        ?>

        <?php if ($total_pages > 1): ?>
        <div class="pagination">
            <?php if ($page > 1): ?><a href="<?= orders_url(['page' => $page - 1]) ?>">&laquo; Prev</a><?php endif; ?>
            <?php $last = 0; for ($i = 1; $i <= $total_pages; $i++):
                if ($i !== 1 && $i !== $total_pages && abs($i - $page) > 2) continue;
                if ($i - $last > 1) echo '<span>...</span>';
                $last = $i; ?>
                <a href="<?= orders_url(['page' => $i]) ?>" class="<?= $i === $page ? 'active' : '' ?>"><?= $i ?></a>
            <?php endfor; ?>
            <?php if ($page < $total_pages): ?><a href="<?= orders_url(['page' => $page + 1]) ?>">Next &raquo;</a><?php endif; ?>
        </div>
        <?php endif; ?>
    </div>

    <!-- REVIEW MODAL -->
    <div id="reviewModal" class="modal-overlay">
        <div class="modal-box">
            <h3>Rate your order</h3>
            <p class="req-note"><span class="req">*</span> Required</p>
            <form method="POST" enctype="multipart/form-data" onsubmit="return validateReview()">
                <input type="hidden" name="order_id" id="review_order_id">
                
                <label>Product Quality <span class="req">*</span></label>
                <div class="star-container" id="product_rating">
                    <svg class="star-svg" data-val="1" onclick="setRating('product_rating', 1)" fill="#ccc" width="40" height="40" viewBox="0 0 24 24"><path d="M12 17.27L18.18 21l-1.64-7.03L22 9.24l-7.19-.61L12 2 9.19 8.63 2 9.24l5.46 4.73L5.82 21z"/></svg>
                    <svg class="star-svg" data-val="2" onclick="setRating('product_rating', 2)" fill="#ccc" width="40" height="40" viewBox="0 0 24 24"><path d="M12 17.27L18.18 21l-1.64-7.03L22 9.24l-7.19-.61L12 2 9.19 8.63 2 9.24l5.46 4.73L5.82 21z"/></svg>
                    <svg class="star-svg" data-val="3" onclick="setRating('product_rating', 3)" fill="#ccc" width="40" height="40" viewBox="0 0 24 24"><path d="M12 17.27L18.18 21l-1.64-7.03L22 9.24l-7.19-.61L12 2 9.19 8.63 2 9.24l5.46 4.73L5.82 21z"/></svg>
                    <svg class="star-svg" data-val="4" onclick="setRating('product_rating', 4)" fill="#ccc" width="40" height="40" viewBox="0 0 24 24"><path d="M12 17.27L18.18 21l-1.64-7.03L22 9.24l-7.19-.61L12 2 9.19 8.63 2 9.24l5.46 4.73L5.82 21z"/></svg>
                    <svg class="star-svg" data-val="5" onclick="setRating('product_rating', 5)" fill="#ccc" width="40" height="40" viewBox="0 0 24 24"><path d="M12 17.27L18.18 21l-1.64-7.03L22 9.24l-7.19-.61L12 2 9.19 8.63 2 9.24l5.46 4.73L5.82 21z"/></svg>
                </div>
                <input type="hidden" name="product_rating" id="input_product_rating" value="0">
                <p class="field-error" id="error_product_rating">Paki-rate ang produkto.</p>
                <textarea name="product_feedback" class="feedback-box" placeholder="Feedback sa produkto..."></textarea>

                <label>Rider Service <span class="req">*</span></label>
                <div class="star-container" id="rider_rating">
                    <svg class="star-svg" data-val="1" onclick="setRating('rider_rating', 1)" fill="#ccc" width="40" height="40" viewBox="0 0 24 24"><path d="M12 17.27L18.18 21l-1.64-7.03L22 9.24l-7.19-.61L12 2 9.19 8.63 2 9.24l5.46 4.73L5.82 21z"/></svg>
                    <svg class="star-svg" data-val="2" onclick="setRating('rider_rating', 2)" fill="#ccc" width="40" height="40" viewBox="0 0 24 24"><path d="M12 17.27L18.18 21l-1.64-7.03L22 9.24l-7.19-.61L12 2 9.19 8.63 2 9.24l5.46 4.73L5.82 21z"/></svg>
                    <svg class="star-svg" data-val="3" onclick="setRating('rider_rating', 3)" fill="#ccc" width="40" height="40" viewBox="0 0 24 24"><path d="M12 17.27L18.18 21l-1.64-7.03L22 9.24l-7.19-.61L12 2 9.19 8.63 2 9.24l5.46 4.73L5.82 21z"/></svg>
                    <svg class="star-svg" data-val="4" onclick="setRating('rider_rating', 4)" fill="#ccc" width="40" height="40" viewBox="0 0 24 24"><path d="M12 17.27L18.18 21l-1.64-7.03L22 9.24l-7.19-.61L12 2 9.19 8.63 2 9.24l5.46 4.73L5.82 21z"/></svg>
                    <svg class="star-svg" data-val="5" onclick="setRating('rider_rating', 5)" fill="#ccc" width="40" height="40" viewBox="0 0 24 24"><path d="M12 17.27L18.18 21l-1.64-7.03L22 9.24l-7.19-.61L12 2 9.19 8.63 2 9.24l5.46 4.73L5.82 21z"/></svg>
                </div>
                <input type="hidden" name="rider_rating" id="input_rider_rating" value="0">
                <p class="field-error" id="error_rider_rating">Paki-rate ang rider.</p>
                <textarea name="rider_feedback" class="feedback-box" placeholder="Feedback sa rider..."></textarea>

                <label>Overall Experience <span class="req">*</span></label>
                <textarea name="overall_feedback" id="overall_feedback" class="feedback-box" placeholder="Pangkalahatang feedback..." oninput="hideError('overall')"></textarea>
                <p class="field-error" id="error_overall">Paki-sulat ang iyong overall experience.</p>

                <label>Attach a Photo (Optional)</label>
                <div class="review-preview" id="reviewPreviewBox">
                    <img id="reviewPreview" alt="Preview ng larawan">
                    <button type="button" onclick="clearReviewImage()" title="Alisin">&times;</button>
                </div>
                <label for="reviewImage" class="upload-area" id="reviewUploadLabel">
                    <i class='bx bx-image-add' style="font-size: 24px; vertical-align: middle;"></i> Click to upload image
                </label>
                <input type="file" id="reviewImage" name="review_image" accept="image/*" style="display: none;" onchange="previewFileName(this)">

                <div style="display:flex; gap:10px; margin-top: 20px;">
                    <button type="button" onclick="closeReviewModal()" style="flex:1; padding:15px; background:#eee; border:none; border-radius:8px; font-weight:bold; cursor:pointer; font-size: 1.4rem;">Cancel</button>
                    <button type="submit" name="submit_review" style="flex:1; padding:15px; background:#00b894; color:#fff; border:none; border-radius:8px; font-weight:bold; cursor:pointer; font-size: 1.4rem;">Submit</button>
                </div>
            </form>
        </div>
    </div>

    <!-- MAP MODAL -->
    <div id="mapModal" class="map-modal">
        <div class="map-modal-content">
            <button class="close-map" onclick="closeMap()" style="display: flex; align-items: center; justify-content: center;"><i class="fas fa-times" style="font-size: 20px;"></i></button>
            <div id="customerTrackMap"></div>
            
            <div class="map-details-box">
                <div class="info">
                    <p><i class='bx bx-user'></i> Rider: <strong id="displayRiderName">-</strong></p>
                    <p><i class='bx bx-cycling'></i> Status: <strong style="color: #0984e3;">Out for Delivery</strong></p>
                </div>
                <a href="#" id="messageRiderBtn" class="btn-msg-rider">
                    <i class='bx bx-message-rounded-dots'></i> Message
                </a>
            </div>
        </div>
    </div>

    <!-- 🔧 LOGOUT CONFIRMATION MODAL -->
    <div class="logout-overlay" id="logoutModal">
        <div class="logout-modal-box">
            <button class="modal-close-x" onclick="closeLogoutModal()"><i class="fas fa-times"></i></button>
            
            <div class="logout-icon-wrapper"><i class='bx bx-error'></i></div>
            <h2>Confirm Logout</h2>
            <p>Are you sure you want to log out of your account?</p>
            <div class="logout-modal-buttons">
                <button onclick="closeLogoutModal()" class="logout-modal-btn logout-btn-outline">Cancel</button>
                <a href="logout.php" class="logout-modal-btn logout-btn-dark">Yes, Log Out</a>
            </div>
        </div>
    </div>

    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
    <script src="notification.js"></script>
    <script>
        function openReviewModal(orderId) {
            const modal = document.getElementById('reviewModal');
            modal.querySelector('form').reset();
            clearReviewImage();
            ['product_rating', 'rider_rating'].forEach(g => setRating(g, 0));
            ['product_rating', 'rider_rating', 'overall'].forEach(hideError);
            document.getElementById('review_order_id').value = orderId;
            document.getElementById('reviewModal').style.display = 'flex';
        }
        function closeReviewModal() { document.getElementById('reviewModal').style.display = 'none'; }
        
        function setRating(groupId, value) {
            const stars = document.querySelectorAll(`#${groupId} .star-svg`);
            stars.forEach(star => {
                if (parseInt(star.dataset.val) <= value) {
                    star.setAttribute('fill', '#f39c12'); 
                    star.style.transform = 'scale(1.1)';
                } else {
                    star.setAttribute('fill', '#ccc'); 
                    star.style.transform = 'scale(1)';
                }
            });
            document.getElementById('input_' + groupId).value = value;
            if (value > 0) hideError(groupId);
        }

        function hideError(key) { document.getElementById('error_' + key).style.display = 'none'; }

        // Required: Product rating, Rider rating, Overall Experience
        function validateReview() {
            const missing = ['product_rating', 'rider_rating'].filter(g => Number(document.getElementById('input_' + g).value) < 1);
            if (!document.getElementById('overall_feedback').value.trim()) missing.push('overall');
            missing.forEach(k => document.getElementById('error_' + k).style.display = 'block');
            if (missing.length) document.getElementById('error_' + missing[0]).scrollIntoView({ behavior: 'smooth', block: 'center' });
            return missing.length === 0;
        }

        const uploadLabelDefault = document.getElementById('reviewUploadLabel').innerHTML;

        function previewFileName(input) {
            const file = input.files && input.files[0];
            if (!file) return clearReviewImage();

            const label = document.getElementById('reviewUploadLabel');
            document.getElementById('reviewPreview').src = URL.createObjectURL(file);
            document.getElementById('reviewPreviewBox').style.display = 'block';
            label.textContent = file.name + ' (click para palitan)';
            label.style.borderColor = '#00b894';
        }

        function clearReviewImage() {
            document.getElementById('reviewImage').value = '';
            document.getElementById('reviewPreview').removeAttribute('src');
            document.getElementById('reviewPreviewBox').style.display = 'none';
            const label = document.getElementById('reviewUploadLabel');
            label.innerHTML = uploadLabelDefault;
            label.style.borderColor = '';
        }

        // FLAT MAP LOGIC
        let customerMap = null;
        let riderMarker = null;
        let routeLine = null;
        let currentOrderId = null;

        function openMap(orderId, riderName, riderId) {
            currentOrderId = orderId;
            document.getElementById('displayRiderName').innerText = riderName;
            document.getElementById('messageRiderBtn').href = 'customer_messages.php?chat=' + riderId;
            document.getElementById('mapModal').style.display = 'flex';
            
            setTimeout(() => {
                if (!customerMap) {
                    customerMap = L.map('customerTrackMap').setView([14.5995, 120.9842], 15);
                    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png').addTo(customerMap);
                }
                customerMap.invalidateSize();
                updateCustomerMap();
            }, 200);
        }

        function closeMap() { document.getElementById('mapModal').style.display = 'none'; }

        function updateCustomerMap() {
            if (!currentOrderId) return;
            
            fetch('get_rider_location.php?id=' + currentOrderId + '&t=' + new Date().getTime())
            .then(res => res.json())
            .then(data => {
                if (data.rider_lat && data.rider_lng) {
                    let riderLatLng = [data.rider_lat, data.rider_lng];
                    
                    if (riderMarker) {
                        riderMarker.setLatLng(riderLatLng);
                    } else {
                        var riderIcon = L.icon({ iconUrl: 'https://cdn-icons-png.flaticon.com/512/2830/2830305.png', iconSize: [40, 40] });
                        riderMarker = L.marker(riderLatLng, {icon: riderIcon}).addTo(customerMap).bindPopup('Rider is here!');
                    }
                    
                    customerMap.setView(riderLatLng, 15);

                    if (data.dest_lat && data.dest_lng) {
                        let destLatLng = [data.dest_lat, data.dest_lng];
                        fetch(`https://router.project-osrm.org/route/v1/driving/${data.rider_lng},${data.rider_lat};${data.dest_lng},${data.dest_lat}?overview=full&geometries=geojson`)
                            .then(res => res.json())
                            .then(routeData => {
                                if (routeData.routes && routeData.routes.length > 0) {
                                    let route = routeData.routes[0];
                                    if (routeLine) customerMap.removeLayer(routeLine);
                                    routeLine = L.geoJSON(route.geometry, { style: { color: '#0984e3', weight: 8, opacity: 0.8 } }).addTo(customerMap);
                                }
                            }).catch(err => console.log("Route Error:", err));
                    }
                }
            }).catch(err => console.log("Map Update Error:", err));
        }

        setInterval(() => {
            if (document.getElementById('mapModal').style.display === 'flex') {
                updateCustomerMap();
            }
        }, 5000);

        // 🔧 LOGOUT MODAL LOGIC
        function openLogoutModal() { document.getElementById('logoutModal').classList.add('active'); }
        function closeLogoutModal() { document.getElementById('logoutModal').classList.remove('active'); }
        document.getElementById('logoutModal').addEventListener('click', function(e) {
            if (e.target === this) closeLogoutModal();
        });

        function updateNavBadges() {
            const cart = JSON.parse(localStorage.getItem('kylyn_cart') || '[]');
            const cartBadge = document.getElementById('cartBadge');
            if (cartBadge) {
                const count = cart.reduce((sum, i) => sum + (i.qty || 0), 0);
                cartBadge.textContent = count;
                cartBadge.style.display = count > 0 ? 'flex' : 'none';
            }
        }

        document.addEventListener('DOMContentLoaded', updateNavBadges);
        window.addEventListener('storage', (e) => {
            if (e.key === 'kylyn_cart' || e.key === 'wishlist_updated') {
                updateNavBadges();
            }
        });

        // ==============================
        // 🔧 ORDER AGAIN -> DIRETSO SA CHECKOUT
        // ==============================
        const REORDER_PLACEHOLDER = 'Screenshot_20260304_232812_com_tayasui_sketches_MainActivity-removebg-preview.png';
        const SIZE_DEFS = [
            { name: 'X-Small', field: 'price_xsmall' },
            { name: 'Small',   field: 'price_small' },
            { name: 'Medium',  field: 'price_medium' },
            { name: 'Large',   field: 'price_large' }
        ];

        // Kapareho ng logic sa menu.js para pareho ang presyo at stock
        function getAvailableSizes(p) {
            const list = SIZE_DEFS
                .filter(s => parseFloat(p[s.field]) > 0)
                .map(s => ({ name: s.name, price: parseFloat(p[s.field]) }));
            if (list.length === 0) list.push({ name: 'Small', price: parseFloat(p.price) || 0 });
            return list;
        }
        function applyDiscount(price, p) {
            const disc = parseFloat(p.discount_percent) || 0;
            return disc > 0 ? price - (price * (disc / 100)) : price;
        }
        function getUnitBase(p, size) {
            if (size === 'Standard') return applyDiscount(parseFloat(p.price) || 0, p);
            const sizes = getAvailableSizes(p);
            const found = sizes.find(s => s.name === size) || sizes[0];
            return applyDiscount(found.price, p);
        }
        function sizeKey(p, size) {
            return (!size || size === 'Standard') ? getAvailableSizes(p)[0].name : size;
        }

        function reorderNotify(type, title, msg, opts) {
            if (typeof showNotification === 'function') showNotification(type, title, msg, opts);
            else alert(title + ': ' + msg);
        }

        function orderAgain(orderId, btn) {
            let existing = [];
            try { existing = JSON.parse(localStorage.getItem('kylyn_cart') || '[]'); } catch (e) {}

            // May laman na ang cart: ipaalam muna na papalitan ito
            if (Array.isArray(existing) && existing.length > 0) {
                if (typeof showNotification === 'function') {
                    showNotification('warning', 'Palitan ang cart?', 'May laman ang cart mo. Papalitan ito ng mga item sa order na ito.', {
                        buttons: [
                            { text: 'Cancel', type: 'secondary', action: 'close' },
                            { text: 'Oo, Order Again', type: 'primary', action: () => doOrderAgain(orderId, btn) }
                        ]
                    });
                } else if (confirm('May laman ang cart mo. Papalitan ito ng mga item sa order na ito. Tuloy?')) {
                    doOrderAgain(orderId, btn);
                }
                return;
            }
            doOrderAgain(orderId, btn);
        }

        async function doOrderAgain(orderId, btn) {
            const original = btn.innerHTML;
            btn.disabled = true;
            btn.innerHTML = "<i class='bx bx-loader-alt bx-spin'></i> Loading...";
            const restore = () => { btn.disabled = false; btn.innerHTML = original; };

            try {
                const [oRes, pRes] = await Promise.all([
                    fetch('customer_orders.php?reorder=' + encodeURIComponent(orderId), { cache: 'no-store' }),
                    fetch('get_products.php?category=all', { cache: 'no-store' })
                ]);
                const order = await oRes.json();
                const products = await pRes.json();
                if (!order.ok) throw new Error(order.message || 'Hindi makuha ang order.');

                const byId = {}, byName = {};
                products.forEach(p => {
                    byId[String(p.id)] = p;
                    byName[(p.name || '').trim().toLowerCase()] = p;
                });

                const newCart = [], skipped = [], adjusted = [];
                const used = {};   // ingredients na nagamit na ng mga nailagay sa cart

                for (const it of order.items) {
                    // Hanapin ang product: sa product_id muna, tapos sa pangalan
                    const rawName = (it.product_name || '').trim();
                    const p = (it.product_id > 0 && byId[String(it.product_id)])
                        || byName[rawName.toLowerCase()]
                        || byName[rawName.replace(/\s*\([^)]*\)\s*$/, '').toLowerCase()];

                    if (!p || parseInt(p.is_available) === 0) { skipped.push(rawName); continue; }

                    const cat = (p.category || '').toLowerCase();
                    const isTea = cat.includes('milk') || cat.includes('fruit');
                    const hasSizeGroup = cat.includes('coffee') || isTea || cat.includes('snack') || cat.includes('food');

                    // Size
                    const sizes = getAvailableSizes(p);
                    let size = (it.size || '').trim();
                    if (!hasSizeGroup) size = 'Standard';
                    else if (!sizes.some(s => s.name === size)) size = sizes[0].name;

                    // Stock
                    const need = (p.size_recipes && p.size_recipes[sizeKey(p, size)]) || [];
                    const left = need.length
                        ? Math.max(0, Math.min(...need.map(r => Math.floor((r.stock - (used[r.id] || 0)) / r.amount + 0.000001))))
                        : 0;
                    if (left <= 0) { skipped.push(p.name); continue; }

                    let qty = Math.max(1, parseInt(it.quantity) || 1);
                    if (qty > left) { qty = left; adjusted.push(p.name); }
                    need.forEach(r => used[r.id] = (used[r.id] || 0) + r.amount * qty);

                    const unitPrice = getUnitBase(p, size);
                    newCart.push({
                        productId: p.id,
                        name: p.name,
                        image: p.image_path || REORDER_PLACEHOLDER,
                        size: size,
                        serving: 'Iced',
                        sugar: isTea ? '100%' : null,
                        addons: [],
                        qty: qty,
                        unitPrice: unitPrice,
                        totalPrice: unitPrice * qty
                    });
                }

                if (newCart.length === 0) {
                    reorderNotify('error', 'Hindi ma-order ulit', 'Wala nang available na item mula sa order na ito (naubos na o wala na sa menu).');
                    restore();
                    return;
                }

                localStorage.setItem('kylyn_cart', JSON.stringify(newCart));

                // May hindi naidagdag o binawasan: ipaalam muna bago mag-checkout
                if (skipped.length || adjusted.length) {
                    let msg = '';
                    if (skipped.length) msg += 'Hindi naidagdag (naubos na o wala na sa menu): ' + skipped.join(', ') + '. ';
                    if (adjusted.length) msg += 'Binawasan ang dami dahil limitado ang stock: ' + adjusted.join(', ') + '.';
                    reorderNotify('warning', 'Na-update ang order mo', msg, {
                        buttons: [{ text: 'Go to Checkout', type: 'primary', action: () => { window.location.href = 'checkout.php'; } }]
                    });
                    restore();
                    return;
                }

                window.location.href = 'checkout.php';
            } catch (err) {
                console.error(err);
                reorderNotify('error', 'Error', err.message || 'May nangyaring error. Subukan ulit.');
                restore();
            }
        }
    </script>
</body>
</html>