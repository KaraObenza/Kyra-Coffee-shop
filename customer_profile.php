<?php
session_start();
include 'db_connect.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'customer') {
    header("Location: login.html");
    exit;
}

$user_id = $_SESSION['user_id'] ?? 0;

// 🔧 AUTO-SETUP: redeem points column para sa X-Small
$rpChk = $conn->query("SHOW COLUMNS FROM products LIKE 'redeem_points_xsmall'");
if ($rpChk && $rpChk->num_rows === 0) {
    $conn->query("ALTER TABLE products ADD COLUMN redeem_points_xsmall INT NOT NULL DEFAULT 0");
}

$userQuery = $conn->query("SELECT * FROM users WHERE id = $user_id");
$user = $userQuery->fetch_assoc();

$username = $user['username'] ?? 'Customer';
$email = $user['email'] ?? '';

// 🔧 AYOS NA LOGIC PARA SA PROFILE PIC
$profile_pic = !empty($user['profile_pic']) ? $user['profile_pic'] : (!empty($user['profile_image']) ? $user['profile_image'] : null);

// 🔧 ============================================================
// 🔧 OPTION B: Points base sa COMPLETED orders (SUM-based)
// 🔧 Total Spent display = base din sa completed orders
// 🔧 ============================================================
$completedQuery = $conn->prepare("
    SELECT COALESCE(SUM(total), 0) AS completed_total
    FROM orders
    WHERE customer_id = ? AND status = 'completed'
");
$completedQuery->bind_param("i", $user_id);
$completedQuery->execute();
$completed_total = floatval($completedQuery->get_result()->fetch_assoc()['completed_total'] ?? 0);
$completedQuery->close();

// Total Spent display = completed total
$total_spent = $completed_total;

// Kada ₱50 na COMPLETED order = 1 point
$points_earned   = (int) floor($completed_total / 50);
$points_redeemed = intval($user['points_redeemed'] ?? 0);
$points          = max(0, $points_earned - $points_redeemed);

// Kunin ang mga products na may redeem points (kahit isang size lang may points)
$redeem_items = [];
$res = $conn->query("SELECT * FROM products WHERE redeem_points_xsmall > 0 OR redeem_points_small > 0 OR redeem_points_medium > 0 OR redeem_points_large > 0 ORDER BY name ASC");
if($res && $res->num_rows > 0) {
    while($row = $res->fetch_assoc()) { 
        $row['description'] = !empty($row['description']) ? $row['description'] : 'Available for redemption';
        $redeem_items[] = $row; 
    }
}

$unreadQuery = $conn->query("SELECT COUNT(*) as total FROM messages WHERE receiver_id = $user_id AND is_read = 0");
$unreadCount = $unreadQuery->fetch_assoc()['total'] ?? 0;
$wishQuery = $conn->query("SELECT COUNT(*) as total FROM wishlists WHERE user_id = $user_id");
$wishlistCount = $wishQuery->fetch_assoc()['total'] ?? 0;

// ===================== PRODUCT REVIEWED (mga review ng customer + reply ng admin/employee) =====================
// "Product: a | Employee: b | Rider: c | Overall: d"  ->  array (o null kung ibang format)
function cp_parse_text($text) {
    $out = ['Product' => '', 'Employee' => '', 'Rider' => '', 'Overall' => ''];
    $found = false;
    foreach (explode('|', (string)$text) as $part) {
        if (preg_match('/^\s*(Product|Employee|Rider|Overall)\s*:\s*(.*)$/is', $part, $m)) {
            $out[ucfirst(strtolower($m[1]))] = trim($m[2]);
            $found = true;
        }
    }
    return $found ? $out : null;
}
function cp_stars($n) {
    $n = max(0, min(5, (int)$n));
    $h = '';
    for ($i = 1; $i <= 5; $i++) {
        $h .= "<i class='bx bxs-star" . ($i <= $n ? ' on' : '') . "'></i>";
    }
    return $h;
}

$myReviews = [];
$rq = $conn->query("
    SELECT r.*, o.order_code, ru.username AS replier_name,
           (SELECT GROUP_CONCAT(CONCAT(oi.product_name, ' x', oi.quantity) SEPARATOR ', ')
              FROM order_items oi WHERE oi.order_id = r.order_id) AS items_summary
    FROM reviews r
    LEFT JOIN orders o ON r.order_id = o.id
    LEFT JOIN users ru ON r.replied_by = ru.id
    WHERE r.customer_id = " . intval($user_id) . "
    ORDER BY r.created_at DESC
");
if ($rq) { while ($row = $rq->fetch_assoc()) $myReviews[] = $row; }
$reviewedCount = count($myReviews);

// Handle Profile Update
if (isset($_POST['update_profile_ajax'])) {
    header('Content-Type: application/json');
    $new_username = trim($_POST['username']);
    $new_password = trim($_POST['password']);
    $image_path = $profile_pic;
    $uploaded = false;

    if (isset($_FILES['profile_pic']) && $_FILES['profile_pic']['error'] === UPLOAD_ERR_OK) {
        $uploadDir = 'uploads/profiles/';
        if (!is_dir($uploadDir)) mkdir($uploadDir, 0777, true);
        $ext = strtolower(pathinfo($_FILES['profile_pic']['name'], PATHINFO_EXTENSION));
        if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'])) {
            $filename = uniqid('user_') . '.' . $ext;
            if (move_uploaded_file($_FILES['profile_pic']['tmp_name'], $uploadDir . $filename)) {
                $image_path = $uploadDir . $filename;
                $uploaded = true;
            }
        }
    }

    if (!empty($new_password)) {
        $hashed_pass = password_hash($new_password, PASSWORD_DEFAULT);
        $stmt = $conn->prepare("UPDATE users SET username=?, password=?, profile_pic=? WHERE id=?");
        $stmt->bind_param("sssi", $new_username, $hashed_pass, $image_path, $user_id);
    } else {
        $stmt = $conn->prepare("UPDATE users SET username=?, profile_pic=? WHERE id=?");
        $stmt->bind_param("ssi", $new_username, $image_path, $user_id);
    }
    $stmt->execute();
    
    echo json_encode(['success' => true, 'new_image' => $uploaded ? $image_path : null, 'new_username' => $new_username]);
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Profile - Kylyn Café</title>
    <link href='https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css' rel='stylesheet'>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="notification.css">
    <style>
        @import url('https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700&display=swap');
        :root { --main-color: #CEB180; --yellow: yellow; --dark: #161515; --bg: #f5f5f5; --text: #333; --gray: #777; }
        * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Outfit', sans-serif; outline: none; border: none; text-decoration: none; transition: .2s linear; }
        body { background: var(--bg); color: var(--text); }
        html { font-size: 62.5%; scroll-behavior: smooth; scroll-padding-top: 6rem; }

        header.cust-header { background: var(--dark); padding: 2rem 9%; display: flex; align-items: center; justify-content: space-between; position: sticky; top: 0; z-index: 1000; box-shadow: 0 .5rem 1rem rgba(0,0,0,0.5); }
        header.cust-header .logo { font-size: 3rem; font-weight: 700; color: rgb(255, 250, 160); }
        header.cust-header .logo span { color: var(--main-color); }
        header #toggler { display: none; }
        header .fa-bars { font-size: 3rem; color: var(--main-color); border-radius: .5rem; padding: .5rem; cursor: pointer; border: .1rem solid rgba(255, 255, 255, 0.3); display: none; }

        .cust-nav { display: flex; align-items: center; gap: 2rem; }
        .cust-nav a { font-size: 2rem; color: var(--main-color); display: flex; align-items: center; gap: 0.5rem; position: relative; }
        .cust-nav a:hover, .cust-nav a.active { color: var(--yellow); }
        .nav-badge { position: absolute; top: -5px; right: -10px; background: #e74c3c; color: #fff; font-size: 1.2rem; font-weight: 700; width: 20px; height: 20px; border-radius: 50%; display: flex; align-items: center; justify-content: center; }

        .cust-actions { display: flex; align-items: center; gap: 1.5rem; }
        .cart-icon { position: relative; font-size: 2.5rem; color: var(--main-color); }
        .cart-icon:hover { color: var(--yellow); }
        .cart-badge { position: absolute; top: -5px; right: -10px; background: #e74c3c; color: #fff; font-size: 1.2rem; font-weight: 700; width: 20px; height: 20px; border-radius: 50%; display: flex; align-items: center; justify-content: center; }
        .logout-btn { font-size: 2.5rem; color: var(--main-color); cursor: pointer; background: none; }
        .logout-btn:hover { color: var(--yellow); }

        .profile-container { max-width: 1000px; margin: 50px auto; padding: 0 20px; }
        .profile-card { background: #fff; border-radius: 20px; padding: 50px; box-shadow: 0 10px 30px rgba(0,0,0,0.08); }

        .profile-header { display: flex; align-items: center; gap: 25px; margin-bottom: 40px; }
        .profile-pic-wrapper { position: relative; width: 120px; height: 120px; border-radius: 50%; overflow: hidden; background: #eee; border: 3px solid #fff; box-shadow: 0 4px 10px rgba(0,0,0,0.1); cursor: pointer; flex-shrink: 0; }
        .profile-pic-wrapper img { width: 100%; height: 100%; object-fit: cover; }
        
        .profile-info { flex: 1; min-width: 0; }
        .profile-info h2 { font-size: 2.8rem; color: var(--dark); margin-bottom: 5px; }
        .profile-info p { font-size: 1.6rem; color: var(--gray); }

        /* EDIT PROFILE BUTTON (pinaka-gilid, katabi ng pangalan) */
        .edit-btn-top { margin-left: auto; flex-shrink: 0; align-self: center; display: inline-flex; align-items: center; gap: 8px; padding: 11px 20px; background: #f0f0f0; color: #333; border: none; border-radius: 10px; font-weight: 600; cursor: pointer; font-size: 1.5rem; font-family: inherit; white-space: nowrap; }
        .edit-btn-top:hover { background: #e4e4e4; }
        .edit-btn-top i { font-size: 1.9rem; }

        .profile-actions { display: flex; justify-content: space-around; align-items: center; text-align: center; padding-top: 30px; border-top: 1px solid #eee; }
        .action-item { cursor: pointer; transition: 0.3s; padding: 10px 20px; border-radius: 10px; position: relative; }
        .action-item:hover { background: #fdfaf5; transform: translateY(-3px); }
        .action-item i { font-size: 4.5rem; color: var(--main-color); margin-bottom: 15px; display: block; }
        .action-item span { font-size: 1.5rem; color: var(--dark); font-weight: 600; }
        .action-count { position: absolute; top: 2px; right: 6px; background: #e74c3c; color: #fff; font-size: 1.1rem; font-weight: 700; min-width: 20px; height: 20px; padding: 0 5px; border-radius: 10px; display: flex; align-items: center; justify-content: center; }

        .edit-form { display: none; text-align: left; margin-top: 20px; }
        .edit-form.active { display: block; }
        .form-group { margin-bottom: 20px; }
        .form-group label { display: block; font-size: 1.5rem; font-weight: 600; margin-bottom: 8px; color: var(--dark); }
        .input-wrapper { position: relative; display: flex; align-items: center; }
        .form-group input[type="text"], .form-group input[type="password"] { width: 100%; padding: 14px 15px; border: 1px solid #ddd; border-radius: 10px; font-size: 1.6rem; font-family: inherit; }
        .eye-icon { position: absolute; right: 15px; cursor: pointer; color: #999; font-size: 20px; }
        .edit-profile-pic { display: flex; flex-direction: column; align-items: center; margin-bottom: 20px; }
        .form-actions { display: flex; gap: 15px; margin-top: 30px; }
        .btn-save, .btn-cancel { flex: 1; padding: 14px; border: none; border-radius: 10px; font-weight: 600; cursor: pointer; font-size: 1.6rem; }
        .btn-save { background: #00b894; color: #fff; }
        .btn-cancel { background: #eee; color: #333; }

        .modal-overlay { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(22, 21, 21, .75); backdrop-filter: blur(5px); display: flex; align-items: center; justify-content: center; z-index: 9999; opacity: 0; visibility: hidden; transition: .3s; }
        .modal-overlay.active { opacity: 1; visibility: visible; }
        .modal-box { background: #fff; width: 90%; max-width: 800px; border-radius: 2rem; padding: 4rem; border-top: .6rem solid var(--yellow); transform: scale(.9); transition: .3s; text-align: center; position: relative; max-height: 90vh; overflow-y: auto; }
        .modal-overlay.active .modal-box { transform: scale(1); }
        .modal-close-x { position: absolute; top: 1.5rem; right: 2rem; font-size: 3rem; color: #bbb; cursor: pointer; background: none; border: none; }
        
        .new-rewards-layout { display: flex; gap: 30px; align-items: stretch; text-align: left; }
        .new-rewards-left { flex: 1 1 300px; background: #fff; border-radius: 15px; padding: 30px; border: 1px solid #eee; text-align: center; }
        .new-rewards-left .profile-pic-wrapper { width: 100px; height: 100px; margin: 0 auto 15px; background: var(--main-color); display: flex; align-items: center; justify-content: center; }
        .new-rewards-left .profile-pic-wrapper img { width: 100%; height: 100%; object-fit: cover; }
        .new-rewards-left .initials { font-size: 3rem; color: #fff; font-weight: 600; }
        .new-rewards-left h2 { font-size: 2.2rem; color: var(--dark); margin-bottom: 5px; }
        .new-rewards-left p.email { font-size: 1.4rem; color: var(--gray); margin-bottom: 20px; }
        .new-rewards-left .total-spent-box { padding-top: 20px; border-top: 1px solid #eee; }
        .new-rewards-left .total-spent-box .amount { font-size: 2rem; color: var(--main-color); font-weight: 700; }
        .new-rewards-left .total-spent-box .label { font-size: 1.4rem; color: var(--gray); }

        .new-rewards-right { flex: 1.5 1 400px; background: #222; border-radius: 15px; padding: 30px; color: #fff; display: flex; flex-direction: column; justify-content: center; }
        .new-rewards-right h3 { font-size: 2.2rem; color: var(--main-color); margin-bottom: 10px; }
        .new-rewards-right p.desc { font-size: 1.4rem; color: #ccc; margin-bottom: 30px; line-height: 1.5; }
        .new-rewards-right .points-display { text-align: center; margin-bottom: 30px; }
        .new-rewards-right .points-display .number { font-size: 7rem; color: var(--yellow); font-weight: 800; line-height: 1; margin-bottom: 10px; }
        .new-rewards-right .points-display .label { font-size: 1.4rem; color: #fff; text-transform: uppercase; letter-spacing: 2px; }

        .btn-redeem-main { display: block; width: 100%; padding: 15px; background: var(--main-color); color: #fff; border: none; border-radius: 12px; font-weight: 700; font-size: 1.6rem; cursor: pointer; text-align: center; }

        .rewards-right h3 { font-size: 2rem; margin-bottom: 15px; color: var(--dark); text-align: left; }
        .reward-list { display: flex; flex-direction: column; gap: 15px; max-height: 400px; overflow-y: auto; padding-right: 10px; text-align: left; }
        .reward-item { display: flex; align-items: center; gap: 15px; background: #f9f9f9; padding: 15px; border-radius: 12px; border: 1px solid #eee; }
        .reward-item img { width: 60px; height: 60px; border-radius: 8px; object-fit: cover; }
        .reward-info { flex: 1; }
        .reward-info h4 { font-size: 1.6rem; color: var(--dark); margin-bottom: 3px; }
        .reward-info p { font-size: 1.3rem; color: var(--gray); }
        .reward-cost { font-size: 1.4rem; font-weight: 700; color: #e67e22; margin-right: 10px; }
        .btn-redeem-item { padding: 8px 15px; background: var(--main-color); color: #fff; border: none; border-radius: 8px; font-size: 1.3rem; font-weight: 600; cursor: pointer; }
        .btn-redeem-item:disabled { background: #ccc; cursor: not-allowed; }

        .redeem-modal-box { max-width: 400px; }
        .redeem-modal-box h2 { font-size: 2.4rem; margin-bottom: 1rem; color: var(--dark); }
        .redeem-modal-box p { font-size: 1.4rem; color: var(--gray); margin-bottom: 2rem; }
        .redeem-icon-wrapper { display: flex; align-items: center; justify-content: center; width: 8rem; height: 8rem; margin: 0 auto 2rem; border-radius: 50%; background: #161515; color: var(--main-color); font-size: 3.5rem; border: .3rem dashed var(--main-color); }
        .modal-buttons { display: flex; gap: 1.2rem; flex-direction: column; }
        .modal-btn { display: block; width: 100%; padding: 1.3rem; border-radius: 5rem; font-size: 1.6rem; font-weight: 600; cursor: pointer; text-align: center; text-decoration: none; border: none; }
        .btn-outline { background: transparent; border: 0.2rem solid var(--text); color: var(--text); }
        .btn-dark { background: var(--text); color: #fff; border: 0.2rem solid var(--text); }

        /* Size option buttons */
        .size-btn { display: block; width: 100%; padding: 14px; border-radius: 8px; font-size: 1.5rem; font-weight: 600; text-align: center; transition: 0.3s; border: 1px solid #CEB180; background: #fff; color: #333; cursor: pointer; }
        .size-btn:hover:not(:disabled) { background: #fdfaf5; }
        .size-btn:disabled { border-color: #ddd; background: #f2f2f2; color: #aaa; cursor: not-allowed; }
        .size-btn small { display: block; font-weight: 400; font-size: 1.2rem; margin-top: 3px; }

        /* ===== PRODUCT REVIEWED MODAL ===== */
        .rv-modal-box { max-width: 680px; text-align: left; padding: 3rem; }
        .rv-modal-box h3 { font-size: 2.4rem; color: var(--dark); margin-bottom: 2rem; display: flex; align-items: center; gap: 10px; }
        .rv-modal-box h3 i { color: var(--main-color); }
        .rv-list { display: flex; flex-direction: column; gap: 16px; }
        .rv-card { border: 1px solid #eee; border-radius: 14px; padding: 18px; background: #fafafa; }
        .rv-card-top { display: flex; justify-content: space-between; align-items: baseline; gap: 10px; flex-wrap: wrap; }
        .rv-order { font-weight: 700; font-size: 1.5rem; color: var(--dark); }
        .rv-date { font-size: 1.2rem; color: #999; }
        .rv-items { font-size: 1.3rem; color: var(--gray); margin: 4px 0 10px; word-break: break-word; }
        .rv-row { display: flex; gap: 12px; align-items: flex-start; padding: 8px 0; border-top: 1px solid #eee; }
        .rv-label { width: 68px; flex-shrink: 0; font-size: 1.1rem; font-weight: 700; color: #8a6d3b; text-transform: uppercase; letter-spacing: .5px; padding-top: 5px; }
        .rv-rowbody { flex: 1; min-width: 0; }
        .rv-stars { white-space: nowrap; font-size: 2rem; line-height: 1.2; }
        .rv-stars i { color: #ddd; }
        .rv-stars i.on { color: #f39c12; }
        .rv-comment { font-size: 1.3rem; color: #666; font-style: italic; margin-top: 3px; word-break: break-word; }
        .rv-overall { margin-top: 6px; padding: 10px 12px; background: #fdf6e3; border-radius: 8px; font-size: 1.3rem; color: #555; word-break: break-word; }
        .rv-photo { display: inline-block; margin-top: 10px; }
        .rv-photo img { width: 80px; height: 80px; object-fit: cover; border-radius: 10px; border: 1px solid #eee; display: block; }
        .rv-reply { margin-top: 12px; background: #f0faf7; border-left: 3px solid #00b894; border-radius: 8px; padding: 12px 14px; }
        .rv-reply-label { font-size: 1.2rem; font-weight: 700; color: #00997a; display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
        .rv-reply-label small { font-weight: 400; color: #999; }
        .rv-reply p { margin: 6px 0 0; font-size: 1.4rem; color: #444; white-space: pre-wrap; word-break: break-word; }
        .rv-msg-btn { display: inline-flex; align-items: center; gap: 6px; margin-top: 10px; padding: 9px 18px; background: var(--main-color); color: #fff; border-radius: 20px; font-size: 1.3rem; font-weight: 600; }
        .rv-msg-btn:hover { background: #b89d6f; }
        .rv-noreply { margin-top: 10px; font-size: 1.2rem; color: #aaa; font-style: italic; }
        .rv-empty { text-align: center; color: #999; font-size: 1.5rem; padding: 30px 10px; }
        .rv-empty a { color: var(--main-color); font-weight: 600; }

        /* Logout modal (same as dashboard) */
        .modal-close-btn { position: absolute; top: 1.5rem; right: 1.8rem; font-size: 2.5rem; color: #bbb; cursor: pointer; background: none; }
        .modal-close-btn:hover { color: #333; }
        .modal-icon-wrapper { display: flex; align-items: center; justify-content: center; width: 8rem; height: 8rem; margin: 0 auto 2rem; border-radius: 50%; background: #161515; color: #f39c12; font-size: 3.5rem; border: .3rem dashed #f39c12; }
        .logout-modal-box { max-width: 500px; padding: 3rem; }
        .logout-modal-box h2 { font-size: 2.5rem; color: var(--text); margin-bottom: 1rem; font-weight: 700; }
        .logout-modal-box p { font-size: 1.6rem; color: #777; margin-bottom: 2.5rem; line-height: 1.5; }
        .btn-outline:hover { background: #f5f5f5; }
        .btn-dark:hover { background: #333; }

        @media (max-width: 991px) {
            html { font-size: 55%; }
            header.cust-header { padding: 2rem; }
        }
        @media (max-width: 768px) {
            header .fa-bars { display: block; }
            header .cust-nav { position: absolute; top: 100%; left: 0; right: 0; background: #333; border-top: .1rem solid rgba(255, 255, 255, 0.1); clip-path: polygon(0 0, 100% 0, 100% 0, 0 0); flex-direction: column; padding: 1rem; transition: clip-path 0.3s ease; }
            header #toggler:checked ~ .cust-nav { clip-path: polygon(0 0, 100% 0, 100% 100%, 0 100%); }
            header .cust-nav a { margin: 1.5rem; padding: 1.5rem; background: #141313; border: .1rem solid rgba(0, 0, 0, 0.1); display: block; text-align: center; width: 100%; justify-content: center; }
            .new-rewards-layout { flex-direction: column; }
            .profile-card { padding: 30px 20px; }
            .profile-header { flex-direction: column; text-align: center; }
            .edit-btn-top { margin-left: 0; width: 100%; justify-content: center; }
            .rv-modal-box { padding: 2.5rem 1.5rem; }
            .rv-row { flex-direction: column; gap: 2px; }
            .rv-label { width: auto; padding-top: 0; }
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
            <a href="customer_orders.php"><i class='bx bx-receipt'></i> My Orders</a>
            <a href="wishlist.php">
                <i class='bx bx-heart'></i> Wishlist 
                <?php if($wishlistCount > 0): ?>
                    <span class='nav-badge' id='nav-wish-badge' style="display: flex;"><?= $wishlistCount ?></span>
                <?php endif; ?>
            </a>

            <a href="customer_messages.php"><i class='bx bx-message-dots'></i> Messages <?php if($unreadCount > 0) echo "<span class='nav-badge'>$unreadCount</span>"; ?></a>
            <a href="customer_profile.php" class="active"><i class='bx bx-user'></i> Profile</a>
        </nav>

        <div class="cust-actions">
            <a href="customer_cart.php" class="cart-icon" id="cartBtn">
                <i class='bx bx-cart'></i>
                <span class="cart-badge" id="cartBadge" style="display:none;">0</span>
            </a>
            <button class="logout-btn" onclick="openLogoutModal()" title="Logout"><i class='bx bx-exit'></i></button>
        </div>
    </header>

    <div class="profile-container">
        <div class="profile-card">
            <div id="viewMode">
                <div class="profile-header">
                    <div class="profile-pic-wrapper" onclick="toggleEdit()">
                        <img id="mainProfilePic" src="<?= ($profile_pic && file_exists($profile_pic)) ? htmlspecialchars($profile_pic) : 'https://ui-avatars.com/api/?name='.urlencode($username).'&background=CEB180&color=fff&size=150' ?>" alt="Profile">
                    </div>
                    <div class="profile-info">
                        <h2 id="mainUsername"><?= htmlspecialchars($username) ?></h2>
                        <p><?= htmlspecialchars($email) ?></p>
                    </div>
                    <button type="button" onclick="toggleEdit()" class="edit-btn-top"><i class='bx bx-edit'></i> Edit Profile</button>
                </div>

                <div class="profile-actions">
                    <div class="action-item" onclick="window.location.href='customer_orders.php'">
                        <i class='bx bx-drink'></i>
                        <span>Recent Purchases</span>
                    </div>
                    <div class="action-item" onclick="openNewRewardsModal()">
                        <i class='bx bx-medal'></i>
                        <span>Points Earned</span>
                    </div>
                    <div class="action-item" onclick="openReviewedModal()">
                        <i class='bx bx-star'></i>
                        <span>Product Reviewed</span>
                        <?php if ($reviewedCount > 0): ?><span class="action-count"><?= $reviewedCount ?></span><?php endif; ?>
                    </div>
                </div>
            </div>

            <div id="editMode" class="edit-form">
                <form id="editProfileForm" enctype="multipart/form-data">
                    <div class="edit-profile-pic">
                        <div class="profile-pic-wrapper" onclick="document.getElementById('profilePicInput').click()">
                            <img id="editProfilePic" src="<?= ($profile_pic && file_exists($profile_pic)) ? htmlspecialchars($profile_pic) : 'https://ui-avatars.com/api/?name='.urlencode($username).'&background=CEB180&color=fff&size=150' ?>" alt="Profile">
                        </div>
                        <input type="file" name="profile_pic" id="profilePicInput" accept="image/*" onchange="previewEditImage(event)">
                    </div>
                    <div class="form-group">
                        <label>Username</label>
                        <input type="text" name="username" id="editUsername" value="<?= htmlspecialchars($username) ?>" required>
                    </div>
                    <div class="form-group">
                        <label>New Password (Optional)</label>
                        <div class="input-wrapper">
                            <input type="password" name="password" id="passwordInput" placeholder="Leave blank to keep current">
                            <i class='bx bx-show eye-icon' id="toggleEye" onclick="togglePassword()"></i>
                        </div>
                    </div>
                    <div class="form-actions">
                        <button type="button" class="btn-cancel" onclick="toggleEdit()">Cancel</button>
                        <button type="submit" class="btn-save">Save</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- PRODUCT REVIEWED MODAL -->
    <div class="modal-overlay" id="reviewedModal">
        <div class="modal-box rv-modal-box">
            <button class="modal-close-x" onclick="closeReviewedModal()"><i class='bx bx-x'></i></button>
            <h3><i class='bx bx-star'></i> Product Reviewed</h3>

            <div class="rv-list">
                <?php if ($reviewedCount === 0): ?>
                    <p class="rv-empty">You haven't reviewed anything yet. Rate your order once it delivered <a href="customer_orders.php">My Orders</a>.</p>
                <?php else: ?>
                    <?php foreach ($myReviews as $rv):
                        $parts = cp_parse_text($rv['review_text'] ?? '');
                        $ratings = [
                            'Product'  => (int)($rv['product_rating'] ?? 0),
                            'Employee' => (int)($rv['employee_rating'] ?? 0),
                            'Rider'    => (int)($rv['rider_rating'] ?? 0),
                        ];
                        $overall = $parts ? $parts['Overall'] : trim((string)($rv['review_text'] ?? ''));
                        $photo = trim((string)($rv['review_image'] ?? ''));
                        $hasPhoto = ($photo !== '' && !preg_match('/^\s*(javascript|data):/i', $photo) && file_exists($photo));
                        $replyText = trim((string)($rv['reply_text'] ?? ''));
                        $hasReply = $replyText !== '';
                        $roleLabel = (($rv['replied_role'] ?? '') === 'admin') ? 'Admin' : 'Employee';
                        $replierId = (int)($rv['replied_by'] ?? 0);
                    ?>
                    <div class="rv-card">
                        <div class="rv-card-top">
                            <span class="rv-order">Order #<?= htmlspecialchars($rv['order_code'] ?? $rv['order_id']) ?></span>
                            <span class="rv-date"><?= !empty($rv['created_at']) ? date('M d, Y', strtotime($rv['created_at'])) : '' ?></span>
                        </div>
                        <?php if (!empty($rv['items_summary'])): ?>
                            <div class="rv-items"><?= htmlspecialchars($rv['items_summary']) ?></div>
                        <?php endif; ?>

                        <?php foreach ($ratings as $label => $val):
                            $cmt = $parts ? $parts[$label] : '';
                            if ($val <= 0 && $cmt === '') continue;
                        ?>
                            <div class="rv-row">
                                <div class="rv-label"><?= $label === 'Employee' ? 'Staff' : $label ?></div>
                                <div class="rv-rowbody">
                                    <div class="rv-stars"><?= cp_stars($val) ?></div>
                                    <?php if ($cmt !== ''): ?><div class="rv-comment"><?= htmlspecialchars($cmt) ?></div><?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>

                        <?php if ($overall !== ''): ?>
                            <div class="rv-overall"><b>Overall:</b> <?= htmlspecialchars($overall) ?></div>
                        <?php endif; ?>

                        <?php if ($hasPhoto): ?>
                            <a class="rv-photo" href="<?= htmlspecialchars($photo) ?>" target="_blank" rel="noopener"><img src="<?= htmlspecialchars($photo) ?>" alt="Review photo"></a>
                        <?php endif; ?>

                        <?php if ($hasReply): ?>
                            <div class="rv-reply">
                                <div class="rv-reply-label">
                                    <i class='bx bx-reply'></i> Reply from Kylyn Cafe <?= $roleLabel ?>
                                    <?php if (!empty($rv['replier_name'])): ?>(<?= htmlspecialchars($rv['replier_name']) ?>)<?php endif; ?>
                                    <?php if (!empty($rv['replied_at'])): ?><small>· <?= date('M d, Y', strtotime($rv['replied_at'])) ?></small><?php endif; ?>
                                </div>
                                <p><?= htmlspecialchars($replyText) ?></p>
                                <?php if ($replierId > 0): ?>
                                    <a href="customer_messages.php?chat=<?= $replierId ?>" class="rv-msg-btn"><i class='bx bx-message-rounded-dots'></i> Reply / Message <?= $roleLabel ?></a>
                                <?php endif; ?>
                            </div>
                        <?php else: ?>
                            <div class="rv-noreply">Wala pang reply mula sa Kylyn Cafe.</div>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="modal-overlay" id="newRewardsModal">
        <div class="modal-box" style="max-width: 900px;">
            <button class="modal-close-x" onclick="closeNewRewardsModal()"><i class='bx bx-x'></i></button>
            <div class="new-rewards-layout">
                <div class="new-rewards-left">
                    <div class="profile-pic-wrapper">
                        <?php if ($profile_pic && file_exists($profile_pic)): ?>
                            <img src="<?= htmlspecialchars($profile_pic) ?>" alt="Profile">
                        <?php else: ?>
                            <div class="initials"><?= strtoupper(substr($username, 0, 2)) ?></div>
                        <?php endif; ?>
                    </div>
                    <h2><?= htmlspecialchars($username) ?></h2>
                    <p class="email"><?= htmlspecialchars($email) ?></p>
                    <div class="total-spent-box">
                        <div class="amount">₱<?= number_format($total_spent, 2) ?></div>
                        <div class="label">Total Spent (Completed Orders)</div>
                    </div>
                </div>
                <div class="new-rewards-right">
                    <h3>Kylyn Rewards</h3>
                    <p class="desc">Every ₱50 spent on COMPLETED orders earns you 1 point. Redeem points for free drinks or food!</p>
                    <div class="points-display">
                        <div class="number"><?= $points ?></div>
                        <div class="label">Available Points</div>
                    </div>
                    <button class="btn-redeem-main" onclick="openRewardsItemsModal()"><i class='bx bx-gift'></i> Redeem Rewards</button>
                </div>
            </div>
        </div>
    </div>

    <div class="modal-overlay" id="rewardsItemsModal">
        <div class="modal-box" style="max-width: 600px;">
            <button class="modal-close-x" onclick="closeRewardsItemsModal()"><i class='bx bx-x'></i></button>
            <div class="rewards-right">
                <h3>Redeem Items</h3>
                <div class="reward-list">
                    <?php if(!empty($redeem_items)): ?>
                        <?php foreach($redeem_items as $item): 
                            $item_img = !empty($item['image_path']) ? $item['image_path'] : 'https://ui-avatars.com/api/?name='.urlencode($item['name']).'&background=eee&color=999&size=100';
                            $rpXS = (int)($item['redeem_points_xsmall'] ?? 0);
                            $rpS  = (int)($item['redeem_points_small'] ?? 0);
                            $rpM  = (int)($item['redeem_points_medium'] ?? 0);
                            $rpL  = (int)($item['redeem_points_large'] ?? 0);
                            $canRedeemAny = ($rpXS > 0 && $points >= $rpXS) || ($rpS > 0 && $points >= $rpS) || ($rpM > 0 && $points >= $rpM) || ($rpL > 0 && $points >= $rpL);
                        ?>
                            <div class="reward-item">
                                <img src="<?= htmlspecialchars($item_img) ?>" alt="">
                                <div class="reward-info">
                                    <h4><?= htmlspecialchars($item['name']) ?></h4>
                                    <p><?= htmlspecialchars($item['description']) ?></p>
                                </div>
                                <button class="btn-redeem-item" onclick="confirmRedeem(<?= (int)$item['id'] ?>, <?= $rpXS ?>, <?= $rpS ?>, <?= $rpM ?>, <?= $rpL ?>)" <?= !$canRedeemAny ? 'disabled' : '' ?>>Redeem</button>
                            </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <p style="text-align:center; color:#999;">No rewards available at the moment.</p>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <div class="modal-overlay" id="redeemConfirmModal">
        <div class="modal-box redeem-modal-box">
            <button class="modal-close-x" onclick="closeRedeemConfirmModal()"><i class='bx bx-x'></i></button>
            <div class="redeem-icon-wrapper"><i class='bx bx-gift'></i></div>
            <h2>Select Size</h2>
            <p>Pumili ng size na i-reredeem mo:</p>
            <div id="redeemConfirmSizeList" style="display:flex; flex-direction:column; gap:10px; margin-bottom:20px;">
            </div>
            <div class="modal-buttons">
                <button onclick="closeRedeemConfirmModal()" class="modal-btn btn-outline">Cancel</button>
            </div>
        </div>
    </div>

    <!-- LOGOUT CONFIRMATION MODAL -->
    <div class="modal-overlay" id="logoutModal">
        <div class="modal-box logout-modal-box">
            <button class="modal-close-btn" onclick="closeLogoutModal()"><i class='bx bx-x'></i></button>
            <div class="modal-icon-wrapper"><i class='bx bx-error'></i></div>
            <h2>Confirm Logout</h2>
            <p>Are you sure you want to log out of your account?</p>
            <div class="modal-buttons">
                <button onclick="closeLogoutModal()" class="modal-btn btn-outline">Cancel</button>
                <a href="logout.php" class="modal-btn btn-dark">Yes, Log Out</a>
            </div>
        </div>
    </div>

    <script src="notification.js"></script>
    <script>
        function updateCartBadgeHeader() {
            const cart = JSON.parse(localStorage.getItem('kylyn_cart') || '[]');
            const badge = document.getElementById('cartBadge');
            if (badge) {
                const count = cart.reduce((sum, i) => sum + (i.qty || 0), 0);
                badge.textContent = count;
                badge.style.display = count > 0 ? 'flex' : 'none';
            }
        }
        document.addEventListener('DOMContentLoaded', updateCartBadgeHeader);
        window.addEventListener('storage', updateCartBadgeHeader);
    </script>
    <script>
        function toggleEdit() {
            const viewMode = document.getElementById('viewMode');
            const editMode = document.getElementById('editMode');
            if (viewMode.style.display === 'none') {
                viewMode.style.display = 'block';
                editMode.classList.remove('active');
            } else {
                viewMode.style.display = 'none';
                editMode.classList.add('active');
            }
        }

        function togglePassword() {
            const input = document.getElementById('passwordInput');
            const icon = document.getElementById('toggleEye');
            if (input.type === 'password') {
                input.type = 'text'; icon.classList.remove('bx-show'); icon.classList.add('bx-hide');
            } else {
                input.type = 'password'; icon.classList.remove('bx-hide'); icon.classList.add('bx-show');
            }
        }

        function previewEditImage(event) {
            const file = event.target.files[0];
            if (file) {
                const reader = new FileReader();
                reader.onload = function(ev) { document.getElementById('editProfilePic').src = ev.target.result; };
                reader.readAsDataURL(file);
            }
        }

        document.getElementById('editProfileForm').addEventListener('submit', function(e) {
            e.preventDefault();
            const formData = new FormData(this);
            formData.append('update_profile_ajax', '1');
            const saveBtn = this.querySelector('.btn-save');
            saveBtn.innerText = 'Saving...'; saveBtn.disabled = true;

            fetch('customer_profile.php', { method: 'POST', body: formData })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    document.getElementById('mainUsername').innerText = data.new_username;
                    if (data.new_image) {
                        const newSrc = data.new_image + '?t=' + new Date().getTime();
                        document.getElementById('mainProfilePic').src = newSrc;
                    }
                    openSuccessModal(); toggleEdit();
                } else { alert(data.message || 'Failed.'); }
            }).finally(() => { saveBtn.innerText = 'Save'; saveBtn.disabled = false; });
        });

        function openReviewedModal() { document.getElementById('reviewedModal').classList.add('active'); }
        function closeReviewedModal() { document.getElementById('reviewedModal').classList.remove('active'); }
        function openNewRewardsModal() { document.getElementById('newRewardsModal').classList.add('active'); }
        function closeNewRewardsModal() { document.getElementById('newRewardsModal').classList.remove('active'); }
        function openRewardsItemsModal() { closeNewRewardsModal(); document.getElementById('rewardsItemsModal').classList.add('active'); }
        function closeRewardsItemsModal() { document.getElementById('rewardsItemsModal').classList.remove('active'); }
        function openLogoutModal() { document.getElementById('logoutModal').classList.add('active'); }
        function closeLogoutModal() { document.getElementById('logoutModal').classList.remove('active'); }
        
        document.querySelectorAll('.modal-overlay').forEach(overlay => {
            overlay.addEventListener('click', function(e) { if (e.target === this) this.classList.remove('active'); });
        });

        // --- SIZE REDEEM LOGIC ---
        let currentUserPoints = <?= $points ?>; 

        function confirmRedeem(itemId, costXSmall, costSmall, costMedium, costLarge) {
            let sizeOptions = '';

            const sizes = [
                { label: 'X-Small', cost: costXSmall },
                { label: 'Small',   cost: costSmall },
                { label: 'Medium',  cost: costMedium },
                { label: 'Large',   cost: costLarge }
            ];

            sizes.forEach(s => {
                if (s.cost > 0) {
                    if (currentUserPoints >= s.cost) {
                        sizeOptions += `<button class="size-btn" onclick="proceedRedeem(${itemId}, '${s.label}', ${s.cost})">${s.label} (${s.cost} pts)</button>`;
                    } else {
                        const need = s.cost - currentUserPoints;
                        sizeOptions += `<button class="size-btn" disabled>${s.label} (${s.cost} pts)<small>Kulang ng ${need} pts</small></button>`;
                    }
                }
            });

            if (sizeOptions === '') {
                sizeOptions = '<p style="color:#e74c3c; font-size:1.4rem;">Walang available na size para sa item na ito.</p>';
            }

            document.getElementById('redeemConfirmSizeList').innerHTML = sizeOptions;
            document.getElementById('redeemConfirmModal').classList.add('active');
        }

        function closeRedeemConfirmModal() {
            document.getElementById('redeemConfirmModal').classList.remove('active');
        }

        function proceedRedeem(itemId, size, cost) {
            window.location.href = 'redeem_checkout.php?item_id=' + itemId + '&size=' + encodeURIComponent(size) + '&points=' + cost;
        }
    </script>
</body>
</html>