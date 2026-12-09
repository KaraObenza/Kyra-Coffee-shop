<?php
session_start();
include 'db_connect.php';

if (!isset($_SESSION['role']) || ($_SESSION['role'] !== 'admin' && $_SESSION['role'] !== 'employee')) {
    header("Location: login.html");
    exit;
}
$myId = intval($_SESSION['user_id'] ?? 0);
$isAdmin = ($_SESSION['role'] === 'admin');
$dashLink = $isAdmin ? 'admin_dashboard.php' : 'employee_dashboard.php';
if ($isAdmin) require_once 'remit_badge.php';

// ===================== HELPERS =====================
// Mga size (label => price column)
$size_defs = [
    'X-Small' => 'price_xsmall',
    'Small'   => 'price_small',
    'Medium'  => 'price_medium',
    'Large'   => 'price_large',
];

// Stock sa inventory ay puwedeng kilos/liters, pero ang recipe amount ay grams/ml -> x1000
function wi_factor($unit) {
    return in_array(strtolower(trim((string)$unit)), ['kilos', 'kilo', 'kg', 'liters', 'liter', 'l'], true) ? 1000 : 1;
}

// Recipe rows ng product para sa isang size. Kung walang size na pinili (walang size prices),
// gamitin ang unang size na may recipe (Small muna).
function wi_recipe($conn, $productId, $size) {
    $productId = intval($productId);
    $tryList = ($size !== '') ? [$size] : ['Small', 'Medium', 'Large', 'X-Small'];
    foreach ($tryList as $sz) {
        $stmt = $conn->prepare("SELECT ingredient_id, amount FROM product_recipes WHERE product_id = ? AND size = ? AND amount > 0");
        $stmt->bind_param("is", $productId, $sz);
        $stmt->execute();
        $res = $stmt->get_result();
        $rows = [];
        while ($r = $res->fetch_assoc()) $rows[] = $r;
        $stmt->close();
        if ($rows) return $rows;
    }
    return [];
}

// Ilang servings pa ang kayang gawin ayon sa stock
function wi_max_servings($conn, $productId, $size) {
    $rows = wi_recipe($conn, $productId, $size);
    if (!$rows) return 0;
    $max = PHP_INT_MAX;
    foreach ($rows as $r) {
        $ing = $conn->query("SELECT stock, unit FROM ingredients WHERE id = " . intval($r['ingredient_id']))->fetch_assoc();
        if (!$ing) return 0;
        $base = floatval($ing['stock']) * wi_factor($ing['unit']);
        $max = min($max, (int)floor($base / floatval($r['amount'])));
    }
    return max(0, $max === PHP_INT_MAX ? 0 : $max);
}

function wi_json($arr) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($arr, JSON_UNESCAPED_UNICODE);
    exit;
}

// ===================== AUTO-SETUP =====================
// Kung ENUM ang payment_method ng orders at wala pang 'Walk-in', gawing VARCHAR
$pm = $conn->query("SHOW COLUMNS FROM orders LIKE 'payment_method'");
if ($pm && ($pmRow = $pm->fetch_assoc()) && stripos($pmRow['Type'], 'enum') === 0) {
    $conn->query("ALTER TABLE orders MODIFY payment_method VARCHAR(30) NULL DEFAULT 'COD'");
}

// ===================== CHECKOUT (AJAX) =====================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'checkout') {
    $cart = json_decode($_POST['cart'] ?? '[]', true);
    if (!is_array($cart) || count($cart) === 0) wi_json(['ok' => false, 'error' => 'Walang laman ang order.']);

    try {
        $conn->begin_transaction();

        $lines = [];      // mga item na ilalagay sa order_items
        $need = [];       // ingredient_id => kabuuang kailangan (grams/ml)
        $total = 0.0;

        foreach ($cart as $c) {
            $pid  = intval($c['id'] ?? 0);
            $size = trim((string)($c['size'] ?? ''));
            $qty  = intval($c['qty'] ?? 0);
            if ($pid <= 0 || $qty < 1 || $qty > 99) throw new Exception('Hindi valid ang order.');
            if ($size !== '' && !isset($size_defs[$size])) throw new Exception('Hindi valid ang size.');

            $stmt = $conn->prepare("SELECT * FROM products WHERE id = ?");
            $stmt->bind_param("i", $pid);
            $stmt->execute();
            $p = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$p) throw new Exception('May product na hindi na makita.');

            $price = ($size === '') ? floatval($p['price']) : floatval($p[$size_defs[$size]] ?? 0);
            if ($price <= 0) throw new Exception($p['name'] . ($size ? " ($size)" : '') . ' ay walang presyo.');
            $disc = floatval($p['discount_percent'] ?? 0);
            if ($disc > 0 && $disc <= 100) $price = round($price * (1 - $disc / 100), 2);

            $recipe = wi_recipe($conn, $pid, $size);
            if (!$recipe) throw new Exception($p['name'] . ($size ? " ($size)" : '') . ' ay walang recipe, kaya hindi ito mababawasan ng stock.');
            foreach ($recipe as $r) {
                $iid = intval($r['ingredient_id']);
                $need[$iid] = ($need[$iid] ?? 0) + floatval($r['amount']) * $qty;
            }

            $lineTotal = round($price * $qty, 2);
            $total += $lineTotal;
            $lines[] = ['pid' => $pid, 'name' => $p['name'], 'size' => $size, 'qty' => $qty, 'unit_price' => $price, 'line' => $lineTotal];
        }

        // I-lock at i-check ang stock, tapos ibawas
        foreach ($need as $iid => $amount) {
            $stmt = $conn->prepare("SELECT name, unit, stock FROM ingredients WHERE id = ? FOR UPDATE");
            $stmt->bind_param("i", $iid);
            $stmt->execute();
            $ing = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$ing) throw new Exception('May ingredient na wala na sa inventory.');

            $f = wi_factor($ing['unit']);
            $baseStock = floatval($ing['stock']) * $f;
            if ($baseStock + 0.0001 < $amount) {
                throw new Exception('Kulang ang stock ng "' . $ing['name'] . '".');
            }
            $newStock = max(0, round(($baseStock - $amount) / $f, 4));
            $stmt = $conn->prepare("UPDATE ingredients SET stock = ? WHERE id = ?");
            $stmt->bind_param("di", $newStock, $iid);
            $stmt->execute();
            $stmt->close();
        }

        // ---- Order record (kinukuha ang mga column na meron talaga sa table) ----
        $cols = [];
        $cr = $conn->query("SHOW COLUMNS FROM orders");
        while ($c = $cr->fetch_assoc()) $cols[$c['Field']] = true;

        $code = 'WI-' . date('ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
        $data = [
            'order_code'       => $code,
            'customer_id'      => $myId,
            'total'            => number_format($total, 2, '.', ''),
            'status'           => 'delivered',
            'payment_method'   => 'Walk-in',
            'delivery_address' => 'Walk-in',
            'phone'            => '',
            'notes'            => 'Walk-in sale',
        ];
        $names = []; $vals = []; $ph = [];
        foreach ($data as $k => $v) {
            if (isset($cols[$k])) { $names[] = "`$k`"; $vals[] = (string)$v; $ph[] = '?'; }
        }
        if (isset($cols['created_at'])) { $names[] = '`created_at`'; $ph[] = 'NOW()'; }
        $stmt = $conn->prepare("INSERT INTO orders (" . implode(',', $names) . ") VALUES (" . implode(',', $ph) . ")");
        $stmt->bind_param(str_repeat('s', count($vals)), ...$vals);
        $stmt->execute();
        $orderId = $conn->insert_id;
        $stmt->close();

        // ---- Order items ----
        $icols = [];
        $ir = $conn->query("SHOW COLUMNS FROM order_items");
        while ($c = $ir->fetch_assoc()) $icols[$c['Field']] = true;

        foreach ($lines as $ln) {
            $row = [
                'order_id'     => $orderId,
                'product_id'   => $ln['pid'],
                'product_name' => $ln['name'],
                'size'         => $ln['size'],
                'quantity'     => $ln['qty'],
                'price'        => number_format($ln['line'], 2, '.', ''),
            ];
            $n = []; $v = [];
            foreach ($row as $k => $val) {
                if (isset($icols[$k])) { $n[] = "`$k`"; $v[] = (string)$val; }
            }
            $stmt = $conn->prepare("INSERT INTO order_items (" . implode(',', $n) . ") VALUES (" . implode(',', array_fill(0, count($v), '?')) . ")");
            $stmt->bind_param(str_repeat('s', count($v)), ...$v);
            $stmt->execute();
            $stmt->close();
        }

        $conn->commit();
        wi_json(['ok' => true, 'order_code' => $code, 'total' => round($total, 2)]);

    } catch (Throwable $e) {
        try { $conn->rollback(); } catch (Throwable $e2) {}
        wi_json(['ok' => false, 'error' => $e->getMessage()]);
    }
}

// ===================== PAGE DATA =====================
$me = $conn->query("SELECT username, profile_pic FROM users WHERE id = $myId");
$meRow = $me ? $me->fetch_assoc() : null;
$adminName = $meRow['username'] ?? 'Admin';

$categories = [];
$cr = $conn->query("SELECT id, name FROM categories ORDER BY id ASC");
if ($cr) while ($c = $cr->fetch_assoc()) $categories[] = $c;

$products = [];
$pr = $conn->query("SELECT * FROM products ORDER BY name ASC");
if ($pr) {
    while ($p = $pr->fetch_assoc()) {
        $disc = floatval($p['discount_percent'] ?? 0);
        $disc = ($disc > 0 && $disc <= 100) ? $disc : 0;
        $sizes = [];
        foreach ($size_defs as $label => $col) {
            $price = floatval($p[$col] ?? 0);
            if ($price > 0) {
                $sizes[] = [
                    'label' => $label,
                    'price' => round($disc ? $price * (1 - $disc / 100) : $price, 2),
                    'max'   => wi_max_servings($conn, $p['id'], $label),
                ];
            }
        }
        if (!$sizes) { // walang size prices -> base price lang
            $base = floatval($p['price']);
            $sizes[] = [
                'label' => '',
                'price' => round($disc ? $base * (1 - $disc / 100) : $base, 2),
                'max'   => wi_max_servings($conn, $p['id'], ''),
            ];
        }
        $products[] = [
            'id'    => intval($p['id']),
            'name'  => $p['name'],
            'cat'   => intval($p['category_id']),
            'img'   => $p['image_path'] ?? '',
            'disc'  => $disc,
            'promo' => $p['promo_text'] ?? '',
            'sizes' => $sizes,
        ];
    }
}

// Walk-in sales ngayong araw
$todayCount = 0; $todayTotal = 0.0;
$tq = $conn->query("SELECT COUNT(*) AS c, COALESCE(SUM(total),0) AS t FROM orders WHERE payment_method = 'Walk-in' AND DATE(created_at) = CURDATE()");
if ($tq && ($tr = $tq->fetch_assoc())) { $todayCount = (int)$tr['c']; $todayTotal = (float)$tr['t']; }

$jsFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Walk-In - Kylyn Café</title>
    <link href='https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css' rel='stylesheet'>
    <link rel="stylesheet" href="admin.css">
    <link rel="stylesheet" href="notification.css">
    <style>
        .sidebar-brand { color: rgb(255, 250, 160); display: flex; align-items: center; gap: 10px; }
        .sidebar-brand span { color: #CEB180; }
        .sidebar-brand img { width: 35px; height: 35px; object-fit: contain; }
        button.logout-link { background: transparent; border: none; width: 100%; text-align: left; cursor: pointer; font-family: inherit; font-size: 14px; font-weight: 500; display: flex; align-items: center; gap: 12px; padding: 12px 25px; color: #ff7675; transition: all 0.3s ease; border-left: 3px solid transparent; margin-top: 20px; }
        button.logout-link:hover { background: rgba(255,118,117,0.1); color: #fff; border-left-color: #ff7675; transform: translateX(5px); }
        button.logout-link i { font-size: 20px; }

        .num { font-variant-numeric: tabular-nums; font-feature-settings: "tnum" 1; }

        /* ===== LAYOUT ===== */
        .pos { display: grid; grid-template-columns: minmax(0, 1fr) 360px; gap: 22px; align-items: start; }
        .back-link { display: inline-flex; align-items: center; gap: 4px; color: #8a6d3b; text-decoration: none; font-weight: 600; font-size: 13px; margin-bottom: 6px; }
        .chips { display: flex; gap: 10px; flex-wrap: wrap; }
        .chip { background: #fff; border: 1px solid #eee; border-radius: 10px; padding: 8px 14px; font-size: 12px; color: #777; display: flex; flex-direction: column; }
        .chip strong { font-size: 16px; color: #161515; }

        .pos-tools { display: flex; gap: 10px; flex-wrap: wrap; margin-bottom: 14px; }
        .search-box { position: relative; flex: 1 1 220px; min-width: 0; }
        .search-box i { position: absolute; left: 12px; top: 50%; transform: translateY(-50%); color: #999; font-size: 18px; }
        .search-box input { width: 100%; box-sizing: border-box; padding: 11px 12px 11px 38px; border: 1px solid #ddd; border-radius: 10px; font-family: inherit; font-size: 14px; outline: none; background: #fff; }
        .search-box input:focus { border-color: #CEB180; box-shadow: 0 0 0 3px rgba(206,177,128,0.15); }

        .cat-tabs { display: flex; gap: 8px; overflow-x: auto; padding-bottom: 6px; margin-bottom: 14px; -webkit-overflow-scrolling: touch; }
        .cat-tab { padding: 8px 18px; background: #fff; border: 1px solid #ddd; border-radius: 30px; cursor: pointer; font-weight: 600; color: #666; white-space: nowrap; font-family: inherit; font-size: 13px; transition: .2s; }
        .cat-tab.active { background: #CEB180; color: #fff; border-color: #CEB180; }

        .grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(165px, 1fr)); gap: 14px; }
        .pcard { background: #fff; border: 1px solid #eee; border-radius: 14px; overflow: hidden; cursor: pointer; text-align: left; padding: 0; font-family: inherit; display: flex; flex-direction: column; transition: .2s; }
        .pcard:hover:not(:disabled) { transform: translateY(-2px); box-shadow: 0 6px 18px rgba(0,0,0,0.08); border-color: #CEB180; }
        .pcard:disabled { opacity: .5; cursor: not-allowed; }
        .pimg { width: 100%; aspect-ratio: 4 / 3; background: #f3efe7; display: flex; align-items: center; justify-content: center; color: #c9b995; font-size: 34px; position: relative; overflow: hidden; }
        .pimg img { width: 100%; height: 100%; object-fit: cover; }
        .ptag { position: absolute; top: 8px; left: 8px; background: #e74c3c; color: #fff; font-size: 10px; font-weight: 700; padding: 3px 8px; border-radius: 20px; }
        .pbody { padding: 10px 12px 12px; display: flex; flex-direction: column; gap: 4px; flex: 1; }
        .pname { font-weight: 700; font-size: 14px; color: #161515; line-height: 1.25; }
        .pprice { font-size: 13px; color: #8a6d3b; font-weight: 600; }
        .pstock { font-size: 11px; color: #999; }
        .pstock.out { color: #e74c3c; font-weight: 700; }
        .empty { text-align: center; color: #999; padding: 40px 10px; grid-column: 1 / -1; }

        /* ===== CART ===== */
        .cart { background: #fff; border: 1px solid #eee; border-radius: 14px; position: sticky; top: 20px; display: flex; flex-direction: column; max-height: calc(100vh - 40px); }
        .cart-head { padding: 16px 18px; border-bottom: 1px solid #f0f0f0; display: flex; align-items: center; justify-content: space-between; font-weight: 700; font-size: 16px; }
        .cart-head button { display: none; background: #f5f5f5; border: none; width: 32px; height: 32px; border-radius: 50%; cursor: pointer; font-size: 20px; }
        .cart-items { padding: 6px 18px; overflow-y: auto; flex: 1; min-height: 80px; }
        .cart-empty { text-align: center; color: #aaa; padding: 30px 0; font-size: 13px; }
        .citem { display: grid; grid-template-columns: 1fr auto; gap: 4px 10px; padding: 12px 0; border-bottom: 1px dashed #eee; }
        .citem-name { font-weight: 600; font-size: 13px; color: #161515; }
        .citem-name small { display: block; color: #999; font-weight: 500; }
        .citem-amt { font-weight: 700; font-size: 13px; text-align: right; min-width: 78px; }
        .qty { display: inline-flex; align-items: center; gap: 8px; }
        .qty button { width: 28px; height: 28px; border-radius: 8px; border: 1px solid #ddd; background: #fff; cursor: pointer; font-size: 16px; line-height: 1; font-family: inherit; }
        .qty button:hover { background: #f5efe2; border-color: #CEB180; }
        .qty span { min-width: 20px; text-align: center; font-weight: 700; font-size: 14px; }
        .citem-rm { background: none; border: none; color: #e74c3c; cursor: pointer; font-size: 18px; justify-self: end; padding: 0; }
        .cart-foot { padding: 16px 18px; border-top: 1px solid #f0f0f0; }
        .totrow { display: flex; justify-content: space-between; align-items: center; font-size: 15px; font-weight: 700; margin-bottom: 12px; }
        .totrow .amt { font-size: 22px; color: #161515; }
        .btn-pay { width: 100%; padding: 14px; background: #161515; color: #fff; border: none; border-radius: 10px; font-weight: 700; font-size: 15px; cursor: pointer; font-family: inherit; display: flex; align-items: center; justify-content: center; gap: 8px; transition: .2s; }
        .btn-pay:hover:not(:disabled) { background: #CEB180; }
        .btn-pay:disabled { opacity: .45; cursor: not-allowed; }
        .btn-clear { width: 100%; margin-top: 8px; padding: 9px; background: none; border: none; color: #999; cursor: pointer; font-family: inherit; font-size: 12px; }
        .hint { font-size: 11px; color: #999; margin-top: 8px; text-align: center; }

        .cart-fab { display: none; }

        /* ===== SIZE PICKER ===== */
        .pk-overlay { display: none; position: fixed; inset: 0; background: rgba(0,0,0,.5); z-index: 3000; align-items: center; justify-content: center; padding: 16px; backdrop-filter: blur(3px); }
        .pk-overlay.active { display: flex; }
        .pk-box { background: #fff; border-radius: 16px; width: 380px; max-width: 100%; padding: 20px; box-sizing: border-box; }
        .pk-box h3 { margin: 0 0 4px; font-size: 18px; }
        .pk-box p { margin: 0 0 14px; color: #999; font-size: 12px; }
        .pk-opt { width: 100%; display: flex; justify-content: space-between; align-items: center; padding: 13px 14px; margin-bottom: 8px; background: #fff; border: 1px solid #ddd; border-radius: 10px; cursor: pointer; font-family: inherit; font-size: 14px; font-weight: 600; transition: .15s; }
        .pk-opt:hover:not(:disabled) { border-color: #CEB180; background: #fdfaf5; }
        .pk-opt:disabled { opacity: .45; cursor: not-allowed; }
        .pk-opt small { color: #999; font-weight: 500; display: block; }
        .pk-cancel { width: 100%; padding: 11px; background: #eee; border: none; border-radius: 10px; cursor: pointer; font-weight: 600; font-family: inherit; margin-top: 4px; }

        .toast { position: fixed; left: 50%; bottom: 24px; transform: translateX(-50%) translateY(30px); background: #161515; color: #fff; padding: 12px 20px; border-radius: 30px; font-size: 14px; z-index: 5000; opacity: 0; transition: .3s; pointer-events: none; max-width: 90vw; text-align: center; }
        .toast.show { opacity: 1; transform: translateX(-50%) translateY(0); }
        .toast.err { background: #c0392b; }

        /* ===== MOBILE HEADER & DRAWER ===== */
        .mobile-header .logo {
            margin-right: 110px;
        }
        .mobile-header { display: none; background: #161515; padding: 12px 16px; justify-content: space-between; align-items: center; position: fixed; top: 0; left: 0; width: 100%; box-sizing: border-box; z-index: 1001; box-shadow: 0 2px 10px rgba(0,0,0,0.3); }
        .mobile-header .logo { color: rgb(255,250,160); font-size: 20px; font-weight: 700; display: flex; align-items: center; gap: 10px; text-decoration: none; }
        .mobile-header .logo span { color: #CEB180; }
        .mobile-header .logo img { width: 30px; height: 30px; object-fit: contain; }
        .mobile-menu-btn { background: #2a2a2a; border: 1px solid #444; border-radius: 8px; color: #CEB180; font-size: 24px; cursor: pointer; padding: 5px 10px; display: flex; align-items: center; justify-content: center; }
        .sidebar-overlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.6); z-index: 1999; backdrop-filter: blur(2px); }
        .sidebar-overlay.active { display: block; }
        body.no-scroll { overflow: hidden; }

        @media (max-width: 1000px) {
            .pos { grid-template-columns: minmax(0, 1fr) 320px; }
        }
        @media (max-width: 768px) {
            .sidebar { position: fixed !important; top: 0 !important; left: 0 !important; width: 260px !important; max-width: 82vw !important; height: 100vh !important; height: 100dvh !important; overflow-y: auto !important; overflow-x: hidden !important; padding-bottom: 30px !important; box-sizing: border-box; transform: translateX(-100%); transition: transform 0.3s ease; z-index: 2000 !important; -webkit-overflow-scrolling: touch; }
            .sidebar.active { transform: translateX(0); box-shadow: 4px 0 25px rgba(0,0,0,0.4); }
            .sidebar-brand { font-size: 22px !important; justify-content: flex-start !important; padding: 22px 25px !important; }
            .sidebar-brand span { display: inline !important; }
            .sidebar-menu { padding: 0 0 20px !important; }
            .sidebar-menu a { font-size: 14px !important; justify-content: flex-start !important; text-align: left !important; padding: 12px 25px !important; gap: 12px !important; }
            .sidebar-menu a i { font-size: 20px !important; margin: 0 !important; }
            .menu-label { display: block !important; font-size: 11px !important; text-align: left !important; padding: 0 25px !important; }
            button.logout-link { padding: 12px 25px !important; }
            .mobile-header { display: flex; }
            .main-content { margin-left: 0 !important; padding: 15px !important; padding-top: 80px !important; padding-bottom: 100px !important; width: 100% !important; box-sizing: border-box; overflow-x: hidden; }
            .topbar { flex-direction: column !important; align-items: flex-start !important; gap: 12px; }
            .topbar-left h1 { font-size: 22px; }
            .topbar-left p { font-size: 13px; }

            .pos { display: block; }
            .grid { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
            .search-box input { font-size: 16px; }

            /* Cart = bottom sheet */
            .cart { position: fixed; left: 0; right: 0; bottom: 0; top: auto; max-height: 85vh; max-height: 85dvh; border-radius: 18px 18px 0 0; z-index: 2500; transform: translateY(105%); transition: transform .3s ease; box-shadow: 0 -8px 30px rgba(0,0,0,.25); }
            .cart.open { transform: translateY(0); }
            .cart-head button { display: flex; align-items: center; justify-content: center; }
            .cart-foot { padding-bottom: calc(16px + env(safe-area-inset-bottom)); }
            .cart-fab { display: flex; position: fixed; left: 12px; right: 12px; bottom: calc(12px + env(safe-area-inset-bottom)); z-index: 2400; background: #161515; color: #fff; border: none; border-radius: 14px; padding: 14px 18px; align-items: center; justify-content: space-between; font-family: inherit; font-size: 15px; font-weight: 700; cursor: pointer; box-shadow: 0 6px 20px rgba(0,0,0,.3); }
            .cart-fab .c { background: #CEB180; color: #161515; border-radius: 20px; padding: 2px 10px; font-size: 13px; margin-left: 8px; }
            .cart-fab.hidden { display: none; }
            .pk-overlay { align-items: flex-end; padding: 0; }
            .pk-box { width: 100%; border-radius: 18px 18px 0 0; padding-bottom: calc(20px + env(safe-area-inset-bottom)); }
        }
    </style>
</head>
<body>

    <div class="mobile-header">
        <button class="mobile-menu-btn" onclick="toggleSidebar()" aria-label="Toggle menu"><i class='bx bx-menu'></i></button>
        <a href="<?= $dashLink ?>" class="logo"><img src="./logo.png" alt="Kylyn Logo"> Kylyn<span>Cafe</span></a>
        
    </div>
    <div class="sidebar-overlay" id="sidebarOverlay" onclick="toggleSidebar()"></div>

    <aside class="sidebar" id="sidebar">
        <div class="sidebar-brand">
            <img src="./logo.png" alt="Kylyn Logo">
            Kylyn<span>Cafe</span>
        </div>
        <div class="sidebar-menu">
            <?php if (!$isAdmin): ?>
            <div class="menu-label">MAIN MENU</div>
            <a href="employee_dashboard.php"><i class='bx bxs-dashboard'></i> Dashboard</a>
            <a href="employee_orders.php"><i class='bx bx-receipt'></i> Manage Orders</a>
            <a href="employee_order_history.php"><i class='bx bx-history'></i> Order History</a>
            <a href="inventory.php" class="active"><i class='bx bx-box'></i> Inventory</a>
            <a href="messages.php" id="nav-messages"><i class='bx bx-message-dots'></i> Messages <span id="sidebar-msg-badge" style="display:none; background:#e74c3c; color:#fff; font-size:11px; padding:2px 6px; border-radius:10px; margin-left:auto;"></span></a>

            <div class="menu-label" style="margin-top: 20px;">ACCOUNT</div>
            <a href="employee_profile.php"><i class='bx bx-user-circle'></i> My Profile</a>
            <?php else: ?>
            <div class="menu-label">MAIN MENU</div>
            <a href="admin_dashboard.php"><i class='bx bxs-dashboard'></i> Dashboard</a>
            <a href="admin_orders.php"><i class='bx bx-receipt'></i> Manage Orders</a>
            <a href="admin_order_history.php"><i class='bx bx-history'></i> Order History</a>
            <a href="admin_products.php"><i class='bx bx-package'></i> Manage Products</a>
            <a href="inventory.php" class="active"><i class='bx bx-box'></i> Inventory</a>
            <a href="admin_transactions.php"><i class='bx bx-line-chart'></i> Transactions</a>
            <?= remit_link($conn) ?>
            <a href="messages.php" id="nav-messages"><i class='bx bx-message-dots'></i> Messages <span id="sidebar-msg-badge" style="display:none; background:#e74c3c; color:#fff; font-size:11px; padding:2px 6px; border-radius:10px; margin-left:auto;"></span></a>

            <div class="menu-label" style="margin-top: 20px;">MANAGEMENT</div>
            <a href="admin_staff.php"><i class='bx bx-group'></i> Staff (Employee/Rider)</a>
            <a href="admin_users.php"><i class='bx bx-user'></i> Customers</a>
            <a href="admin_archive.php"><i class='bx bx-archive'></i> Archive</a>
            <a href="admin_profile.php"><i class='bx bx-user-circle'></i> My Profile</a>
            <?php endif; ?>

            <button type="button" onclick="confirmLogout()" class="logout-link"><i class='bx bx-log-out'></i> Logout</button>
        </div>
    </aside>

    <main class="main-content">
        <header class="topbar">
            <div class="topbar-left">
                <a href="inventory.php" class="back-link"><i class='bx bx-chevron-left'></i> Back to Inventory</a>
                <h1>Walk-In Orders</h1>
                <p>Select a product. Automatically deducted from inventory and added to sales.</p>
            </div>
            <div class="chips">
                <div class="chip">Walk-ins today<strong class="num" id="chipCount"><?= $todayCount ?></strong></div>
                <div class="chip">Walk-in sales today<strong class="num" id="chipTotal">₱<?= number_format($todayTotal, 2) ?></strong></div>
            </div>
        </header>

        <div class="pos">
            <section>
                <div class="pos-tools">
                    <div class="search-box">
                        <i class='bx bx-search'></i>
                        <input type="text" id="q" placeholder="Search product..." autocomplete="off">
                    </div>
                </div>
                <div class="cat-tabs" id="catTabs"></div>
                <div class="grid" id="grid"></div>
            </section>

            <aside class="cart" id="cart">
                <div class="cart-head">
                    <span><i class='bx bx-cart'></i> Current Order</span>
                    <button type="button" onclick="toggleCart(false)" aria-label="Close"><i class='bx bx-x'></i></button>
                </div>
                <div class="cart-items" id="cartItems"></div>
                <div class="cart-foot">
                    <div class="totrow"><span>Total</span><span class="amt num" id="cartTotal">₱0.00</span></div>
                    <button type="button" class="btn-pay" id="btnPay" onclick="checkout()" disabled><i class='bx bx-check-circle'></i> Complete Sale</button>
                    <button type="button" class="btn-clear" onclick="clearCart()">Clear order</button>
                    <div class="hint">Cash sale. Ingredients will be deducted immediately according to the recipe.</div>
                </div>
            </aside>
        </div>
    </main>

    <button type="button" class="cart-fab hidden" id="cartFab" onclick="toggleCart(true)">
        <span><i class='bx bx-cart'></i> View Order <span class="c" id="fabCount">0</span></span>
        <span class="num" id="fabTotal">₱0.00</span>
    </button>

    <!-- SIZE PICKER -->
    <div class="pk-overlay" id="picker">
        <div class="pk-box">
            <h3 id="pkName"></h3>
            <p>Pick a size</p>
            <div id="pkOpts"></div>
            <button type="button" class="pk-cancel" onclick="closePicker()">Cancel</button>
        </div>
    </div>

    <div class="toast" id="toast"></div>

    <script src="notification.js"></script>
    <script>
        const PRODUCTS = <?= json_encode($products, $jsFlags) ?>;
        const CATS = <?= json_encode($categories, $jsFlags) ?>;

        // ===== sidebar =====
        function toggleSidebar() {
            const open = document.getElementById('sidebar').classList.toggle('active');
            document.getElementById('sidebarOverlay').classList.toggle('active', open);
            document.body.classList.toggle('no-scroll', open);
        }
        function closeSidebar() {
            document.getElementById('sidebar').classList.remove('active');
            document.getElementById('sidebarOverlay').classList.remove('active');
            document.body.classList.remove('no-scroll');
        }
        document.querySelectorAll('#sidebar a').forEach(a => a.addEventListener('click', closeSidebar));
        window.addEventListener('resize', () => { if (window.innerWidth > 768) { closeSidebar(); toggleCart(false); } });
        if (typeof confirmLogout !== 'function') {
            window.confirmLogout = function () { if (confirm('Are you sure you want to log out?')) window.location.href = 'logout.php'; };
        }

        // ===== helpers =====
        const money = n => '₱' + Number(n).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        function esc(s) { const d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
        let toastTimer;
        function toast(msg, isErr) {
            const t = document.getElementById('toast');
            t.textContent = msg; t.classList.toggle('err', !!isErr); t.classList.add('show');
            clearTimeout(toastTimer); toastTimer = setTimeout(() => t.classList.remove('show'), 3200);
        }

        // ===== catalog =====
        let activeCat = 0;   // 0 = lahat
        function renderTabs() {
            const el = document.getElementById('catTabs');
            const tabs = [{ id: 0, name: 'All' }].concat(CATS);
            el.innerHTML = tabs.map(c => `<button type="button" class="cat-tab ${c.id === activeCat ? 'active' : ''}" data-id="${c.id}">${esc(c.name)}</button>`).join('');
            el.querySelectorAll('.cat-tab').forEach(b => b.addEventListener('click', () => { activeCat = +b.dataset.id; renderTabs(); renderGrid(); }));
        }

        function renderGrid() {
            const q = document.getElementById('q').value.trim().toLowerCase();
            const list = PRODUCTS.filter(p => (!activeCat || p.cat === activeCat) && (!q || p.name.toLowerCase().includes(q)));
            const grid = document.getElementById('grid');
            if (!list.length) { grid.innerHTML = '<div class="empty">Walang product na nahanap.</div>'; return; }
            grid.innerHTML = list.map(p => {
                const prices = p.sizes.map(s => s.price);
                const lo = Math.min(...prices), hi = Math.max(...prices);
                const priceTxt = lo === hi ? money(lo) : money(lo) + ' – ' + money(hi);
                const totalMax = Math.max(...p.sizes.map(s => s.max));
                const out = totalMax <= 0;
                return `<button type="button" class="pcard" data-id="${p.id}" ${out ? 'disabled' : ''}>
                    <div class="pimg">${p.img ? `<img src="${esc(p.img)}" alt="" onerror="this.remove()">` : ''}<i class='bx bx-coffee-togo'></i>${p.disc ? `<span class="ptag">-${+p.disc}%</span>` : ''}</div>
                    <div class="pbody">
                        <div class="pname">${esc(p.name)}</div>
                        <div class="pprice num">${priceTxt}</div>
                        <div class="pstock ${out ? 'out' : ''}">${out ? 'Out of stock' : totalMax + ' left'}</div>
                    </div></button>`;
            }).join('');
            grid.querySelectorAll('.pcard').forEach(c => c.addEventListener('click', () => pick(+c.dataset.id)));
        }
        document.getElementById('q').addEventListener('input', renderGrid);

        // ===== size picker =====
        function pick(id) {
            const p = PRODUCTS.find(x => x.id === id);
            if (!p) return;
            if (p.sizes.length === 1) { addItem(p, p.sizes[0]); return; }
            document.getElementById('pkName').textContent = p.name;
            const box = document.getElementById('pkOpts');
            box.innerHTML = p.sizes.map((s, i) => `<button type="button" class="pk-opt" data-i="${i}" ${s.max <= 0 ? 'disabled' : ''}>
                <span>${esc(s.label)}<small>${s.max <= 0 ? 'Out of stock' : s.max + ' left'}</small></span><span class="num">${money(s.price)}</span></button>`).join('');
            box.querySelectorAll('.pk-opt').forEach(b => b.addEventListener('click', () => { addItem(p, p.sizes[+b.dataset.i]); closePicker(); }));
            document.getElementById('picker').classList.add('active');
        }
        function closePicker() { document.getElementById('picker').classList.remove('active'); }
        document.getElementById('picker').addEventListener('click', e => { if (e.target.id === 'picker') closePicker(); });

        // ===== cart =====
        let cart = [];   // {id, name, size, price, max, qty}
        function addItem(p, s) {
            const found = cart.find(c => c.id === p.id && c.size === s.label);
            if (found) {
                if (found.qty >= found.max) { toast('Hanggang ' + found.max + ' na lang ang stock.', true); return; }
                found.qty++;
            } else {
                if (s.max < 1) { toast('Out of stock.', true); return; }
                cart.push({ id: p.id, name: p.name, size: s.label, price: s.price, max: s.max, qty: 1 });
            }
            renderCart();
        }
        function changeQty(i, d) {
            const c = cart[i]; if (!c) return;
            const n = c.qty + d;
            if (n < 1) { cart.splice(i, 1); }
            else if (n > c.max) { toast('Hanggang ' + c.max + ' na lang ang stock.', true); return; }
            else c.qty = n;
            renderCart();
        }
        function removeItem(i) { cart.splice(i, 1); renderCart(); }
        function clearCart() { cart = []; renderCart(); }

        function renderCart() {
            const box = document.getElementById('cartItems');
            let total = 0, count = 0;
            if (!cart.length) {
                box.innerHTML = '<div class="cart-empty"><i class="bx bx-cart" style="font-size:34px;display:block"></i>No items in cart. Please select a product.</div>';
            } else {
                box.innerHTML = cart.map((c, i) => {
                    const line = c.price * c.qty; total += line; count += c.qty;
                    return `<div class="citem">
                        <div class="citem-name">${esc(c.name)}<small>${c.size ? esc(c.size) + ' · ' : ''}<span class="num">${money(c.price)}</span></small></div>
                        <div class="citem-amt num">${money(line)}</div>
                        <div class="qty"><button type="button" data-a="dec" data-i="${i}">−</button><span class="num">${c.qty}</span><button type="button" data-a="inc" data-i="${i}">+</button></div>
                        <button type="button" class="citem-rm" data-a="rm" data-i="${i}" aria-label="Remove"><i class='bx bx-trash'></i></button>
                    </div>`;
                }).join('');
                box.querySelectorAll('button[data-a]').forEach(b => b.addEventListener('click', () => {
                    const i = +b.dataset.i, a = b.dataset.a;
                    if (a === 'inc') changeQty(i, 1); else if (a === 'dec') changeQty(i, -1); else removeItem(i);
                }));
            }
            document.getElementById('cartTotal').textContent = money(total);
            document.getElementById('btnPay').disabled = !cart.length;
            document.getElementById('fabCount').textContent = count;
            document.getElementById('fabTotal').textContent = money(total);
            document.getElementById('cartFab').classList.toggle('hidden', !cart.length);
            if (!cart.length) toggleCart(false);
        }
        function toggleCart(open) { document.getElementById('cart').classList.toggle('open', !!open); }

        // ===== checkout =====
        let busy = false;
        function checkout() {
            if (busy || !cart.length) return;
            busy = true;
            const btn = document.getElementById('btnPay');
            btn.disabled = true; btn.innerHTML = "<i class='bx bx-loader-alt bx-spin'></i> Saving...";

            const fd = new FormData();
            fd.append('action', 'checkout');
            fd.append('cart', JSON.stringify(cart.map(c => ({ id: c.id, size: c.size, qty: c.qty }))));

            fetch('walk_in.php', { method: 'POST', body: fd })
                .then(r => r.json())
                .then(d => {
                    if (d.ok) {
                        toast('Saved! ' + d.order_code + ' · ' + money(d.total));
                        cart = []; renderCart();
                        setTimeout(() => location.reload(), 1100);   // i-refresh ang stock at totals
                    } else {
                        busy = false; btn.innerHTML = "<i class='bx bx-check-circle'></i> Complete Sale"; btn.disabled = false;
                        if (typeof showNotification === 'function') showNotification('error', 'Cannot Complete Sale', d.error || 'May error.');
                        else toast(d.error || 'May error.', true);
                    }
                })
                .catch(() => {
                    busy = false; btn.innerHTML = "<i class='bx bx-check-circle'></i> Complete Sale"; btn.disabled = false;
                    toast('Network error. Subukan ulit.', true);
                });
        }

        document.addEventListener('keydown', e => { if (e.key === 'Escape') { closePicker(); closeSidebar(); toggleCart(false); } });

        renderTabs(); renderGrid(); renderCart();

        // sidebar message badge
        function checkSidebarNotif() {
            fetch('get_unread_count.php').then(r => r.json()).then(d => {
                const b = document.getElementById('sidebar-msg-badge');
                if (b) { if (d.total > 0) { b.textContent = d.total; b.style.display = 'inline-block'; } else b.style.display = 'none'; }
            }).catch(() => {});
        }
        checkSidebarNotif(); setInterval(checkSidebarNotif, 5000);
    </script>
</body>
</html>