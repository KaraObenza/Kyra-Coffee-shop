<?php
session_start();
include 'db_connect.php';
require_once 'archive_helper.php';
require_once 'remit_badge.php';
ensure_archive_schema($conn);

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header("Location: login.html");
    exit;
}

// 🔧 AUTO-SETUP: idagdag ang X-Small price column kung wala pa
$chk = $conn->query("SHOW COLUMNS FROM products LIKE 'price_xsmall'");
if ($chk && $chk->num_rows === 0) {
    $conn->query("ALTER TABLE products ADD COLUMN price_xsmall DECIMAL(10,2) NULL DEFAULT NULL AFTER price");
}
// Kung ENUM ang size ng recipes, gawing VARCHAR para tanggapin ang 'X-Small'
// Redeem points para sa X-Small
$rpChk = $conn->query("SHOW COLUMNS FROM products LIKE 'redeem_points_xsmall'");
if ($rpChk && $rpChk->num_rows === 0) {
    $conn->query("ALTER TABLE products ADD COLUMN redeem_points_xsmall INT NOT NULL DEFAULT 0");
}
$sz = $conn->query("SHOW COLUMNS FROM product_recipes LIKE 'size'");
if ($sz && ($szRow = $sz->fetch_assoc()) && stripos($szRow['Type'], 'enum') === 0) {
    $conn->query("ALTER TABLE product_recipes MODIFY size VARCHAR(20) NOT NULL DEFAULT 'Small'");
}

// 🔧 AUTO UPDATE PRODUCT STOCK STATUS
$conn->query("UPDATE products p SET p.is_available = 0 WHERE NOT EXISTS (SELECT 1 FROM product_recipes r WHERE r.product_id = p.id)");
$conn->query("UPDATE products p SET p.is_available = (
    SELECT CASE WHEN COUNT(*) > 0 THEN 1 ELSE 0 END FROM (
        SELECT r.product_id, r.size
        FROM product_recipes r JOIN ingredients i ON r.ingredient_id = i.id
        WHERE r.amount > 0
        GROUP BY r.product_id, r.size
        HAVING MIN((CASE WHEN i.unit IN ('kilos','liters') THEN i.stock * 1000 ELSE i.stock END) / r.amount) >= 1
    ) s
    WHERE s.product_id = p.id AND (
        (s.size = 'X-Small' AND p.price_xsmall > 0) OR
        (s.size = 'Small' AND (p.price_small > 0 OR (COALESCE(p.price_xsmall,0) <= 0 AND COALESCE(p.price_medium,0) <= 0 AND COALESCE(p.price_large,0) <= 0))) OR
        (s.size = 'Medium' AND p.price_medium > 0) OR
        (s.size = 'Large' AND p.price_large > 0)
    )
) WHERE EXISTS (SELECT 1 FROM product_recipes r WHERE r.product_id = p.id)");

// --- HANDLE ADD-ON (ADD / EDIT) ---
if (isset($_POST['save_addon'])) {
    $addon_id = intval($_POST['addon_id'] ?? 0);
    $a_name = trim($_POST['addon_name']);
    $a_price = floatval($_POST['addon_price']);
    $a_cat = !empty($_POST['addon_category']) ? intval($_POST['addon_category']) : NULL;
    $a_ing = !empty($_POST['addon_ingredient']) ? intval($_POST['addon_ingredient']) : NULL;
    $a_qty = floatval($_POST['addon_qty'] ?? 1);
    $a_unit = !empty($_POST['addon_unit']) ? $_POST['addon_unit'] : 'grams';

    if ($addon_id > 0) {
        $stmt = $conn->prepare("UPDATE addons SET name=?, price=?, category_id=?, ingredient_id=?, quantity=?, unit=? WHERE id=?");
        $stmt->bind_param("sdiidsi", $a_name, $a_price, $a_cat, $a_ing, $a_qty, $a_unit, $addon_id);
    } else {
        $stmt = $conn->prepare("INSERT INTO addons (name, price, category_id, ingredient_id, quantity, unit) VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->bind_param("sdiids", $a_name, $a_price, $a_cat, $a_ing, $a_qty, $a_unit);
    }
    $stmt->execute();
    header("Location: admin_products.php"); exit;
}

// --- HANDLE ARCHIVE ADD-ON (dating Delete) ---
if (isset($_POST['delete_addon'])) {
    $res = archive_entity($conn, 'addon', intval($_POST['addon_id'] ?? 0), $_SESSION['username'] ?? 'Admin');
    echo $res['ok'] ? "success" : "error:" . $res['error'];
    exit;
}

// Handle Add / Edit Product
if (isset($_POST['save_product'])) {
    $id = intval($_POST['id'] ?? 0);
    $name = trim($_POST['name']);
    $cat_id = intval($_POST['category_id']);
    $price = floatval($_POST['price']);

    // Blangko = hindi ibebenta ang size na iyon (hindi lalabas sa menu)
    $p_xsmall = !empty($_POST['price_xsmall']) ? floatval($_POST['price_xsmall']) : NULL;
    $p_small = !empty($_POST['price_small']) ? floatval($_POST['price_small']) : NULL;
    $p_medium = !empty($_POST['price_medium']) ? floatval($_POST['price_medium']) : NULL;
    $p_large = !empty($_POST['price_large']) ? floatval($_POST['price_large']) : NULL;

    $desc = trim($_POST['description']);
    $discount_percent = floatval($_POST['discount'] ?? 0);
    $promo_text = trim($_POST['promo_text'] ?? '');

    // 🔧 REDEEM POINTS PER SIZE
    $rp_xsmall = intval($_POST['redeem_points_xsmall'] ?? 0);
    $rp_small = intval($_POST['redeem_points_small'] ?? 0);
    $rp_medium = intval($_POST['redeem_points_medium'] ?? 0);
    $rp_large = intval($_POST['redeem_points_large'] ?? 0);

    $image_path = $_POST['existing_image'] ?? null;
    if (isset($_FILES['product_image']) && $_FILES['product_image']['error'] === UPLOAD_ERR_OK) {
        $uploadDir = 'uploads/';
        if (!is_dir($uploadDir)) mkdir($uploadDir, 0777, true);
        $fileExtension = strtolower(pathinfo($_FILES['product_image']['name'], PATHINFO_EXTENSION));
        if (in_array($fileExtension, ['jpg', 'jpeg', 'png', 'webp'])) {
            $newFileName = uniqid('prod_') . '.' . $fileExtension;
            if (move_uploaded_file($_FILES['product_image']['tmp_name'], $uploadDir . $newFileName)) {
                $image_path = $uploadDir . $newFileName;
            }
        }
    }

    if ($id > 0) {
        $stmt = $conn->prepare("UPDATE products SET name=?, category_id=?, price=?, price_xsmall=?, price_small=?, price_medium=?, price_large=?, description=?, image_path=?, discount_percent=?, promo_text=?, redeem_points_xsmall=?, redeem_points_small=?, redeem_points_medium=?, redeem_points_large=? WHERE id=?");
        $stmt->bind_param("sidddddssdsiiiii", $name, $cat_id, $price, $p_xsmall, $p_small, $p_medium, $p_large, $desc, $image_path, $discount_percent, $promo_text, $rp_xsmall, $rp_small, $rp_medium, $rp_large, $id);
    } else {
        $stmt = $conn->prepare("INSERT INTO products (name, category_id, price, price_xsmall, price_small, price_medium, price_large, description, image_path, discount_percent, promo_text, redeem_points_xsmall, redeem_points_small, redeem_points_medium, redeem_points_large, is_available) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)");
        $stmt->bind_param("sidddddssdsiiii", $name, $cat_id, $price, $p_xsmall, $p_small, $p_medium, $p_large, $desc, $image_path, $discount_percent, $promo_text, $rp_xsmall, $rp_small, $rp_medium, $rp_large);
    }
    $stmt->execute();
    header("Location: admin_products.php"); exit;
}

// Handle Toggle Stock Product
if (isset($_POST['toggle_stock'])) {
    $id = intval($_POST['product_id']);
    $current = intval($_POST['current_status']);
    $new = $current ? 0 : 1;
    $conn->query("UPDATE products SET is_available = $new WHERE id = $id");
    header("Location: admin_products.php"); exit;
}

// Handle Archive Product (dating Delete) -> mapupunta sa admin_archive.php, puwedeng i-restore
if (isset($_POST['delete_product'])) {
    $res = archive_entity($conn, 'product', intval($_POST['delete_id'] ?? 0), $_SESSION['username'] ?? 'Admin');
    echo $res['ok'] ? "success" : "error:" . $res['error'];
    exit;
}

$categories = $conn->query("SELECT id, name FROM categories");
$ingredients_list = [];
$ing_res = $conn->query("SELECT id, name, unit FROM ingredients ORDER BY name ASC");
while ($ing = $ing_res->fetch_assoc()) { $ingredients_list[] = $ing; }

// Mga size na puwedeng ibenta (label, price column, redeem column, badge class)
$size_defs = [
    ['label' => 'X-Small', 'price' => 'price_xsmall', 'rp' => 'redeem_points_xsmall',                  'cls' => 'serv-xs'],
    ['label' => 'Small',   'price' => 'price_small',  'rp' => 'redeem_points_small',  'cls' => 'serv-sm'],
    ['label' => 'Medium',  'price' => 'price_medium', 'rp' => 'redeem_points_medium', 'cls' => 'serv-md'],
    ['label' => 'Large',   'price' => 'price_large',  'rp' => 'redeem_points_large',  'cls' => 'serv-lg'],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Products - Kylyn Café</title>
    <link href='https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css' rel='stylesheet'>
    <link rel="stylesheet" href="admin.css">
    <link rel="stylesheet" href="notification.css">
    <style>
        /* ===== SIDEBAR (kapareho ng dashboard) ===== */
        .sidebar-brand { color: rgb(255, 250, 160); display: flex; align-items: center; gap: 10px; }
        .sidebar-brand span { color: #CEB180; }
        .sidebar-brand img { width: 35px; height: 35px; object-fit: contain; }

        button.logout-link {
            background: transparent; border: none; width: 100%; text-align: left; cursor: pointer;
            font-family: inherit; font-size: 14px; font-weight: 500; display: flex; align-items: center;
            gap: 12px; padding: 12px 25px; color: #ff7675; transition: all 0.3s ease;
            border-left: 3px solid transparent; margin-top: 20px;
        }
        button.logout-link:hover { background: rgba(255, 118, 117, 0.1); color: #fff; border-left-color: #ff7675; transform: translateX(5px); }
        button.logout-link i { font-size: 20px; transition: all 0.3s ease; }
        button.logout-link:hover i { transform: scale(1.2) rotate(-10deg); color: #ff7675; }

        /* ===== PAGE ===== */
        .btn-gold { background: #CEB180; color: #fff; padding: 10px 20px; border-radius: 8px; border: none; cursor: pointer; font-weight: 600; font-family: inherit; font-size: 14px; display: inline-flex; align-items: center; gap: 5px; transition: 0.3s; }
        .btn-gold:hover { background: #b89d6f; }

        .tabs-container { display: flex; gap: 10px; margin-bottom: 20px; overflow-x: auto; padding-bottom: 5px; -webkit-overflow-scrolling: touch; }
        .tab-btn { padding: 10px 20px; background: #fff; border: 1px solid #ddd; border-radius: 30px; cursor: pointer; font-weight: 600; color: #666; transition: 0.3s; white-space: nowrap; font-family: inherit; font-size: 14px; }
        .tab-btn:hover { background: #f5efe2; }
        .tab-btn.active { background: #CEB180; color: #fff; border-color: #CEB180; box-shadow: 0 4px 10px rgba(206, 177, 128, 0.3); }
        .tab-content { display: none; }
        .tab-content.active { display: block; animation: fadeIn 0.3s ease; }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(5px); } to { opacity: 1; transform: translateY(0); } }

        .card { overflow-x: auto; }
        .prod-table { min-width: 900px; }
        .addon-table { min-width: 620px; }
        .product-img-small { width: 40px; height: 40px; border-radius: 5px; object-fit: cover; border: 1px solid #eee; }
        .img-placeholder { width: 40px; height: 40px; background: #eee; border-radius: 5px; display: flex; align-items: center; justify-content: center; color: #aaa; }

        .icon-btn { background: none; border: none; cursor: pointer; padding: 2px; }
        .icon-btn i { font-size: 20px; }
        .icon-btn.edit { color: #0984e3; margin-right: 8px; }
        .icon-btn.del { color: #e67e22; margin-left: 8px; }
        .actions-cell { white-space: nowrap; }
        .btn-stock { padding: 6px 12px; border: none; border-radius: 5px; font-size: 11px; font-weight: 600; cursor: pointer; font-family: inherit; }

        /* SIZE / SERVINGS BADGES */
        .serving-badge { padding: 4px 8px; border-radius: 6px; font-size: 11px; font-weight: 700; display: inline-block; text-align: center; min-width: 45px; }
        .serv-xs { background: #f3e8ff; color: #8e44ad; }
        .serv-sm { background: #e8f8f5; color: #00b894; }
        .serv-md { background: #e3f2fd; color: #0984e3; }
        .serv-lg { background: #fdf0e6; color: #e67e22; }
        .serv-low { background: #ffeaa7 !important; color: #d63031 !important; }
        .size-price { display: block; font-size: 11px; color: #888; margin-top: 3px; }
        .redeem-tag { white-space: nowrap; }
        .size-off { color: #ccc; font-size: 12px; }

        .num { text-align: right !important; font-variant-numeric: tabular-nums; font-feature-settings: "tnum" 1; white-space: nowrap; }
        .num + th, .num + td { padding-left: 28px !important; }
        .size-price { font-variant-numeric: tabular-nums; font-feature-settings: "tnum" 1; }
        .data-table th { font-size: 11px; text-transform: uppercase; color: #777; }
        .data-table td { font-size: 13px; }

        .redeem-tag { background: #f1c40f; color: #333; font-size: 10px; padding: 2px 6px; border-radius: 4px; font-weight: 700; margin-top: 3px; display: inline-block; }

        /* ===== PAGINATION ===== */
        .pager { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-top: 15px; position: sticky; left: 0; }
        .pager-info { font-size: 12px; color: #888; }
        .pager-btns { display: flex; gap: 5px; flex-wrap: wrap; }
        .pager-btns button { min-width: 34px; height: 34px; padding: 0 10px; border: 1px solid #ddd; background: #fff; color: #666; border-radius: 8px; cursor: pointer; font-family: inherit; font-size: 13px; font-weight: 600; transition: 0.2s; }
        .pager-btns button:hover:not(:disabled):not(.active) { background: #f5efe2; }
        .pager-btns button.active { background: #CEB180; border-color: #CEB180; color: #fff; }
        .pager-btns button:disabled { opacity: 0.4; cursor: default; }
        .pager-dots { align-self: center; color: #999; padding: 0 3px; }

        /* ===== MODALS ===== */
        .pm-overlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); z-index: 3000; align-items: center; justify-content: center; backdrop-filter: blur(4px); padding: 16px; box-sizing: border-box; }
        .pm-overlay.active { display: flex; }
        .pm-box { background: #fff; padding: 0; border-radius: 14px; width: 560px; max-width: 100%; max-height: 92vh; max-height: 92dvh; display: flex; flex-direction: column; overflow: hidden; box-shadow: 0 20px 50px rgba(0,0,0,0.2); animation: popIn 0.25s ease; box-sizing: border-box; }
        .pm-box.small { width: 440px; }
        /* Modal: sticky header + scrollable body + sticky footer */
        .pm-box > form { display: flex; flex-direction: column; min-height: 0; flex: 1; margin: 0; }
        .pm-body { padding: 4px 26px 6px; overflow-y: auto; flex: 1; min-height: 0; -webkit-overflow-scrolling: touch; overscroll-behavior: contain; }
        .pm-box .pm-header { padding: 20px 26px 14px; margin-bottom: 0; border-bottom: 1px solid #f0f0f0; flex-shrink: 0; }
        .pm-box .pm-actions { margin-top: 0; padding: 14px 26px; border-top: 1px solid #f0f0f0; background: #fff; flex-shrink: 0; }
        .pm-body > .fg:first-child, .pm-body > .opt-box:first-child { margin-top: 16px; }
        @keyframes popIn { from { transform: scale(0.92); opacity: 0; } to { transform: scale(1); opacity: 1; } }
        .pm-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
        .pm-header h2 { font-size: 20px; color: #161515; margin: 0; }
        .pm-close { background: #f5f5f5; border: none; width: 34px; height: 34px; border-radius: 50%; cursor: pointer; font-size: 20px; display: flex; align-items: center; justify-content: center; transition: 0.3s; color: #666; }
        .pm-close:hover { background: #e74c3c; color: #fff; }

        .fg { margin-bottom: 14px; }
        body.modal-open { overflow: hidden; }
        .fg label { font-size: 13px; color: #666; display: block; margin-bottom: 6px; font-weight: 600; }
        .fg input, .fg select, .fg textarea { width: 100%; padding: 10px 12px; border: 1px solid #ddd; border-radius: 8px; font-family: inherit; font-size: 14px; outline: none; transition: 0.3s; box-sizing: border-box; background: #fff; }
        .fg input:focus, .fg select:focus, .fg textarea:focus { border-color: #CEB180; box-shadow: 0 0 0 3px rgba(206,177,128,0.15); }
        .fg input[type=file] { background: #fafafa; }

        .img-preview-container { width: 100%; height: 150px; border: 2px dashed #ddd; border-radius: 8px; display: flex; align-items: center; justify-content: center; margin-bottom: 10px; background: #fafafa; overflow: hidden; }
        .img-preview-container img { width: 100%; height: 100%; object-fit: contain; }
        .img-preview-text { color: #999; font-size: 13px; display: flex; flex-direction: column; align-items: center; gap: 5px; }

        .opt-box { padding: 15px; border-radius: 10px; margin-bottom: 15px; }
        .opt-box.gold { background: #fdfaf5; border: 1px dashed #CEB180; }
        .opt-box.blue { background: #f0f8ff; border: 1px dashed #0984e3; }
        .opt-title { font-size: 13px; font-weight: 700; margin-bottom: 4px; display: flex; align-items: center; gap: 5px; }
        .opt-box.gold .opt-title { color: #b89d6f; }
        .opt-box.blue .opt-title { color: #0984e3; }
        .opt-hint { color: #888; font-size: 11px; display: block; margin-bottom: 10px; line-height: 1.4; }
        .grid-4 { display: grid; grid-template-columns: repeat(4, 1fr); gap: 10px; }
        .grid-3 { display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px; }
        .grid-2f { display: grid; grid-template-columns: 1fr 2fr; gap: 10px; }
        .opt-box label { font-size: 12px; color: #666; display: block; margin-bottom: 4px; }
        .opt-box input { width: 100%; padding: 8px; border: 1px solid #ddd; border-radius: 6px; font-family: inherit; box-sizing: border-box; outline: none; }
        .opt-box input:focus { border-color: #CEB180; }

        .pm-actions { display: flex; gap: 10px; justify-content: flex-end; margin-top: 22px; }
        .pm-actions button { padding: 11px 22px; border-radius: 8px; border: none; cursor: pointer; font-weight: 600; font-size: 14px; transition: 0.3s; font-family: inherit; }
        .btn-cancel { background: #eee; color: #333; }
        .btn-cancel:hover { background: #ddd; }
        .btn-save { background: #CEB180; color: #fff; }
        .btn-save:hover { background: #b89d6f; }

        /* ===== MOBILE HEADER & DRAWER ===== */
        .mobile-header {
            display: none; background: #161515; padding: 12px 16px;
            justify-content: space-between; align-items: center;
            position: fixed; top: 0; left: 0; width: 100%; box-sizing: border-box;
            z-index: 1001; box-shadow: 0 2px 10px rgba(0,0,0,0.3);
        }
        .mobile-header .logo {
            margin-right: 110px;
        }
        .mobile-header .logo { color: rgb(255, 250, 160); font-size: 20px; font-weight: 700; display: flex; align-items: center; gap: 10px; text-decoration: none; }
        .mobile-header .logo span { color: #CEB180; }
        .mobile-header .logo img { width: 30px; height: 30px; object-fit: contain; }
        .mobile-menu-btn { background: #2a2a2a; border: 1px solid #444; border-radius: 8px; color: #CEB180; font-size: 24px; cursor: pointer; padding: 5px 10px; display: flex; align-items: center; justify-content: center; }
        .sidebar-overlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.6); z-index: 1999; backdrop-filter: blur(2px); }
        .sidebar-overlay.active { display: block; }
        body.no-scroll { overflow: hidden; }

        @media (max-width: 768px) {
            .sidebar {
                position: fixed !important; top: 0 !important; left: 0 !important;
                width: 260px !important; max-width: 82vw !important;
                height: 100vh !important; height: 100dvh !important;
                overflow-y: auto !important; overflow-x: hidden !important;
                padding-bottom: 30px !important; box-sizing: border-box;
                transform: translateX(-100%); transition: transform 0.3s ease;
                z-index: 2000 !important; -webkit-overflow-scrolling: touch;
            }
            .sidebar.active { transform: translateX(0); box-shadow: 4px 0 25px rgba(0,0,0,0.4); }
            .sidebar-brand { font-size: 22px !important; justify-content: flex-start !important; padding: 22px 25px !important; }
            .sidebar-brand span { display: inline !important; }
            .sidebar-menu { padding: 0 0 20px !important; }
            .sidebar-menu a { font-size: 14px !important; justify-content: flex-start !important; text-align: left !important; padding: 12px 25px !important; gap: 12px !important; }
            .sidebar-menu a i { font-size: 20px !important; margin: 0 !important; }
            .menu-label { display: block !important; font-size: 11px !important; text-align: left !important; padding: 0 25px !important; }
            button.logout-link { padding: 12px 25px !important; }

            .mobile-header { display: flex; }
            .main-content { margin-left: 0 !important; padding: 15px !important; padding-top: 80px !important; width: 100% !important; box-sizing: border-box; overflow-x: hidden; }

            .topbar { flex-direction: column !important; align-items: flex-start !important; gap: 12px; }
            .topbar-left h1 { font-size: 22px; }
            .topbar-left p { font-size: 13px; }
            .topbar > .btn-gold { width: 100%; justify-content: center; }

            .card { padding: 12px !important; min-width: 0; }
            .addon-head { flex-direction: column; align-items: stretch !important; gap: 10px; }
            .addon-head .btn-gold { justify-content: center; }

            /* Modal = bottom sheet sa phone */
            .pm-overlay { padding: 0; align-items: flex-end; }
            .pm-box, .pm-box.small { width: 100%; max-width: 100%; max-height: 94vh; max-height: 94dvh; border-radius: 18px 18px 0 0; animation: sheetUp 0.3s ease; }
            @keyframes sheetUp { from { transform: translateY(40px); opacity: 0; } to { transform: translateY(0); opacity: 1; } }
            .pm-box .pm-header { padding: 16px 18px 12px; }
            .pm-header h2 { font-size: 18px; }
            .pm-body { padding: 4px 18px 6px; }
            .pm-box .pm-actions { padding: 12px 18px calc(12px + env(safe-area-inset-bottom)); }
            .fg input, .fg select, .fg textarea, .opt-box input { font-size: 16px; }
            .img-preview-container { height: 120px; }
            .opt-box { padding: 12px; }
            .grid-4 { grid-template-columns: 1fr 1fr; }
            .grid-3 { grid-template-columns: 1fr 1fr 1fr; }
            .grid-2f { grid-template-columns: 1fr; }
            .pm-actions button { flex: 1; }
        }
    </style>
</head>
<body>

    <!-- MOBILE HEADER (Hamburger Menu) -->
    <div class="mobile-header">
         <button class="mobile-menu-btn" onclick="toggleSidebar()" aria-label="Toggle menu">
            <i class='bx bx-menu'></i>
        </button>
        <a href="admin_dashboard.php" class="logo">
            <img src="./logo.png" alt="Kylyn Logo">
            Kylyn<span>Cafe</span>
        </a>
       
    </div>
    <div class="sidebar-overlay" id="sidebarOverlay" onclick="toggleSidebar()"></div>

    <aside class="sidebar" id="sidebar">
        <div class="sidebar-brand">
            <img src="./logo.png" alt="Kylyn Logo">
            Kylyn<span>Cafe</span>
        </div>
        <div class="sidebar-menu">
            <div class="menu-label">MAIN MENU</div>
            <a href="admin_dashboard.php"><i class='bx bxs-dashboard'></i> Dashboard</a>
            <a href="admin_orders.php"><i class='bx bx-receipt'></i> Manage Orders</a>
            <a href="admin_order_history.php"><i class='bx bx-history'></i> Order History</a>
            <a href="admin_products.php" class="active"><i class='bx bx-package'></i> Manage Products</a>
            <a href="inventory.php"><i class='bx bx-box'></i> Inventory</a>
            <a href="admin_transactions.php"><i class='bx bx-line-chart'></i> Transactions</a>
            <?= remit_link($conn) ?>
            <a href="messages.php" id="nav-messages"><i class='bx bx-message-dots'></i> Messages <span id="sidebar-msg-badge" style="display:none; background: #e74c3c; color: #fff; font-size: 11px; padding: 2px 6px; border-radius: 10px; margin-left: auto;"></span></a>

            <div class="menu-label" style="margin-top: 20px;">MANAGEMENT</div>
            <a href="admin_staff.php"><i class='bx bx-group'></i> Staff (Employee/Rider)</a>
            <a href="admin_users.php"><i class='bx bx-user'></i> Customers</a>
            <a href="admin_archive.php"><i class='bx bx-archive'></i> Archive</a>
            <a href="admin_profile.php"><i class='bx bx-user-circle'></i> My Profile</a>

            <button type="button" onclick="confirmLogout()" class="logout-link"><i class='bx bx-log-out'></i> Logout</button>
        </div>
    </aside>

    <main class="main-content">
        <header class="topbar">
            <div class="topbar-left"><h1>Manage Products</h1><p>Add, edit, or update product availability.</p></div>
            <button onclick="openModal()" class="btn-gold"><i class='bx bx-plus'></i> Add Product</button>
        </header>

        <div class="tabs-container">
            <?php
            $isFirst = true;
            $catList = [];
            while ($c = $categories->fetch_assoc()) { $catList[] = $c; }
            foreach ($catList as $cat):
            ?>
                <button class="tab-btn <?= $isFirst ? 'active' : '' ?>" onclick="openTab(event, 'cat-<?= $cat['id'] ?>')"><?= htmlspecialchars($cat['name']) ?></button>
            <?php $isFirst = false; endforeach; ?>
        </div>

        <?php
        $isFirst = true;
        foreach ($catList as $cat):
            $catId = intval($cat['id']);
            $products = $conn->query("SELECT * FROM products WHERE category_id = $catId ORDER BY name ASC");
        ?>
        <div id="cat-<?= $catId ?>" class="tab-content <?= $isFirst ? 'active' : '' ?>">
            <div class="card">
                <table class="data-table prod-table">
                    <thead>
                        <tr>
                            <th>Image</th>
                            <th>Name</th>
                            <th class="num">Base Price</th>
                            <?php foreach ($size_defs as $sd): ?><th class="num"><?= $sd['label'] ?></th><?php endforeach; ?>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($products && $products->num_rows > 0): ?>
                            <?php while ($p = $products->fetch_assoc()):
                                // CALCULATE SERVINGS PER SIZE
                                $servings_per_size = [];
                                foreach ($size_defs as $sd) {
                                    $szName = $sd['label'];
                                    $servings_per_size[$szName] = PHP_INT_MAX;
                                    $recipe_check = $conn->query("SELECT i.stock, r.amount, i.unit as i_unit FROM product_recipes r JOIN ingredients i ON r.ingredient_id = i.id WHERE r.product_id = {$p['id']} AND r.size = '$szName'");
                                    if ($recipe_check && $recipe_check->num_rows > 0) {
                                        while ($rc = $recipe_check->fetch_assoc()) {
                                            $stock = floatval($rc['stock']);
                                            $amount = floatval($rc['amount']);
                                            if ($rc['i_unit'] == 'kilos') $stock = $stock * 1000;
                                            if ($rc['i_unit'] == 'liters') $stock = $stock * 1000;
                                            if ($amount > 0) {
                                                $serv = floor($stock / $amount);
                                                $servings_per_size[$szName] = min($servings_per_size[$szName], $serv);
                                            }
                                        }
                                    } else {
                                        $servings_per_size[$szName] = 0;
                                    }
                                    if ($servings_per_size[$szName] == PHP_INT_MAX) $servings_per_size[$szName] = 0;
                                }
                            ?>
                            <tr style="<?= !$p['is_available'] ? 'opacity: 0.6; background: #f9f9f9;' : '' ?>">
                                <td>
                                    <?php if ($p['image_path']): ?>
                                        <img src="<?= htmlspecialchars($p['image_path']) ?>" class="product-img-small" alt="img">
                                    <?php else: ?>
                                        <div class="img-placeholder"><i class='bx bx-image'></i></div>
                                    <?php endif; ?>
                                </td>
                                <td><strong><?= htmlspecialchars($p['name']) ?></strong></td>
                                <td class="num">₱<?= number_format($p['price'], 2) ?></td>

                                <?php foreach ($size_defs as $sd):
                                    $sizePrice = isset($p[$sd['price']]) ? floatval($p[$sd['price']]) : 0;
                                    $offered = $sizePrice > 0;
                                    $serv = $servings_per_size[$sd['label']];
                                ?>
                                <td class="num">
                                    <?php if ($offered): ?>
                                        <span class="serving-badge <?= $sd['cls'] ?> <?= $serv < 10 ? 'serv-low' : '' ?>"><?= $serv ?></span>
                                        <span class="size-price">₱<?= number_format($sizePrice, 2) ?></span>
                                        <?php if ($sd['rp'] && isset($p[$sd['rp']]) && $p[$sd['rp']] > 0): ?>
                                            <span class="redeem-tag"><i class='bx bx-gift'></i> <?= intval($p[$sd['rp']]) ?> pts</span>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="size-off" title="Hindi lalabas sa menu">—</span>
                                    <?php endif; ?>
                                </td>
                                <?php endforeach; ?>

                                <td>
                                    <?php if ($p['is_available']): ?>
                                        <span class="badge ready">Available</span>
                                    <?php else: ?>
                                        <span class="badge pending">Out of Stock</span>
                                    <?php endif; ?>
                                </td>
                                <td class="actions-cell">
                                    <button onclick='editProduct(<?= htmlspecialchars(json_encode($p), ENT_QUOTES) ?>)' class="icon-btn edit" title="Edit"><i class='bx bx-edit'></i></button>
                                    <form method="POST" style="display:inline;">
                                        <input type="hidden" name="product_id" value="<?= $p['id'] ?>">
                                        <input type="hidden" name="current_status" value="<?= $p['is_available'] ?>">
                                        <button type="submit" name="toggle_stock" class="btn-stock" style="background: <?= $p['is_available'] ? '#ff7675' : '#55efc4' ?>; color: <?= $p['is_available'] ? '#fff' : '#333' ?>;">
                                            <?= $p['is_available'] ? 'Out of Stock' : 'Mark Available' ?>
                                        </button>
                                    </form>
                                    <button onclick="confirmDelete(<?= intval($p['id']) ?>)" class="icon-btn del" title="Archive"><i class='bx bx-archive'></i></button>
                                </td>
                            </tr>
                            <?php endwhile; ?>
                        <?php else: ?>
                            <tr><td colspan="10" style="text-align: center; color: #999;">No products in this category yet.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php $isFirst = false; endforeach; ?>

        <!-- ADD-ONS MANAGEMENT -->
        <div class="card" style="margin-top: 30px;">
            <div class="card-header addon-head" style="display: flex; justify-content: space-between; align-items: center;">
                <h3 style="margin: 0;">Manage Add-ons (Extras)</h3>
                <button onclick="openAddonModal()" class="btn-gold"><i class='bx bx-plus'></i> Add Add-on</button>
            </div>

            <table class="data-table addon-table" style="margin-top: 20px;">
                <thead><tr><th>Add-on Name</th><th class="num">Price</th><th>Applicable To</th><th>Linked Ingredient</th><th>Action</th></tr></thead>
                <tbody>
                    <?php
                    $addonsQuery = "
                        SELECT a.*, c.name AS cat_name, i.name AS ing_name, i.unit AS ing_unit
                        FROM addons a
                        LEFT JOIN categories c ON a.category_id = c.id
                        LEFT JOIN ingredients i ON a.ingredient_id = i.id
                    ";
                    $addons = $conn->query($addonsQuery);

                    if ($addons && $addons->num_rows > 0) {
                        while ($a = $addons->fetch_assoc()) {
                            $catDisplay = $a['cat_name'] ? htmlspecialchars($a['cat_name']) : '<em>All Categories</em>';
                            $ingDisplay = $a['ing_name'] ? htmlspecialchars($a['ing_name']) . ' (' . htmlspecialchars($a['quantity']) . ' ' . htmlspecialchars($a['unit']) . ')' : '<em>None</em>';
                            $json = htmlspecialchars(json_encode($a), ENT_QUOTES);
                            echo "<tr>
                                <td>" . htmlspecialchars($a['name']) . "</td>
                                <td class='num'>₱" . number_format($a['price'], 2) . "</td>
                                <td>{$catDisplay}</td>
                                <td><span style='color: #0984e3; font-weight: 600;'>{$ingDisplay}</span></td>
                                <td class='actions-cell'>
                                    <button onclick='editAddon({$json})' class='icon-btn edit' title='Edit'><i class='bx bx-edit'></i></button>
                                    <button onclick='confirmDeleteAddon(" . intval($a['id']) . ")' class='icon-btn' style='color:#e67e22;' title='Archive'><i class='bx bx-archive'></i></button>
                                </td>
                            </tr>";
                        }
                    } else {
                        echo "<tr><td colspan='5' style='text-align: center; color: #999;'>No add-ons yet.</td></tr>";
                    }
                    ?>
                </tbody>
            </table>
        </div>
    </main>

    <!-- MODAL FORM FOR PRODUCTS -->
    <div id="productModal" class="pm-overlay">
        <div class="pm-box">
            <div class="pm-header">
                <h2 id="modalTitle">Add Product</h2>
                <button type="button" class="pm-close" onclick="closeModal()"><i class='bx bx-x'></i></button>
            </div>
            <form method="POST" enctype="multipart/form-data">
                <input type="hidden" name="id" id="prodId">
                <input type="hidden" name="existing_image" id="prodExistingImg">
                <div class="pm-body">

                <div class="fg">
                    <label>Product Image</label>
                    <div class="img-preview-container" id="imgPreviewBox">
                        <div class="img-preview-text" id="imgPreviewText">
                            <i class='bx bx-image-add' style="font-size: 30px;"></i>
                            <span>No image selected</span>
                        </div>
                        <img src="" id="imgPreview" style="display: none;" alt="">
                    </div>
                    <input type="file" name="product_image" id="prodImgInput" accept="image/*" onchange="previewImage(event)">
                </div>

                <div class="fg">
                    <label>Product Name</label>
                    <input type="text" name="name" id="prodName" required>
                </div>

                <div class="fg">
                    <label>Category</label>
                    <select name="category_id" id="prodCat" required>
                        <?php foreach ($catList as $c) echo "<option value='" . intval($c['id']) . "'>" . htmlspecialchars($c['name']) . "</option>"; ?>
                    </select>
                </div>

                <div class="fg">
                    <label>Base Price (Standard)</label>
                    <input type="number" step="0.01" name="price" id="prodPrice" required>
                </div>

                <div class="opt-box gold">
                    <div class="opt-title"><i class='bx bx-resize'></i> Size Prices (Optional)</div>
                    <span class="opt-hint">Lalabas lang sa menu ang mga size na may presyo. Iwan na blangko ang size na hindi mo ibebenta.</span>
                    <div class="grid-4">
                        <div>
                            <label>X-Small</label>
                            <input type="number" step="0.01" min="0" name="price_xsmall" id="prodPriceXSmall" placeholder="₱">
                        </div>
                        <div>
                            <label>Small</label>
                            <input type="number" step="0.01" min="0" name="price_small" id="prodPriceSmall" placeholder="₱">
                        </div>
                        <div>
                            <label>Medium</label>
                            <input type="number" step="0.01" min="0" name="price_medium" id="prodPriceMedium" placeholder="₱">
                        </div>
                        <div>
                            <label>Large</label>
                            <input type="number" step="0.01" min="0" name="price_large" id="prodPriceLarge" placeholder="₱">
                        </div>
                    </div>
                </div>

                <div class="opt-box gold">
                    <div class="opt-title"><i class='bx bx-purchase-tag'></i> Optional: Promo / Discount</div>
                    <div class="grid-2f" style="margin-top: 10px;">
                        <div>
                            <label>Discount (%)</label>
                            <input type="number" step="0.01" min="0" max="100" name="discount" id="prodDiscount" placeholder="e.g. 10">
                        </div>
                        <div>
                            <label>Promo Label</label>
                            <input type="text" name="promo_text" id="prodPromo" placeholder="e.g. Buy 1 Take 1">
                        </div>
                    </div>
                </div>

                <!-- 🔧 REDEEM POINTS FIELD (PER SIZE) -->
                <div class="opt-box blue">
                    <div class="opt-title"><i class='bx bx-gift'></i> Redeem Points (Optional)</div>
                    <div class="grid-4" style="margin-top: 10px;">
                        <div>
                            <label>X-Small Pts</label>
                            <input type="number" min="0" name="redeem_points_xsmall" id="prodRpXSmall" placeholder="0">
                        </div>
                        <div>
                            <label>Small Pts</label>
                            <input type="number" min="0" name="redeem_points_small" id="prodRpSmall" placeholder="0">
                        </div>
                        <div>
                            <label>Medium Pts</label>
                            <input type="number" min="0" name="redeem_points_medium" id="prodRpMedium" placeholder="0">
                        </div>
                        <div>
                            <label>Large Pts</label>
                            <input type="number" min="0" name="redeem_points_large" id="prodRpLarge" placeholder="0">
                        </div>
                    </div>
                    <span class="opt-hint" style="margin-top: 8px; margin-bottom: 0;">Iwan na 0 kung hindi kasama sa redeem ang size na iyon.</span>
                </div>

                <div class="fg">
                    <label>Description</label>
                    <textarea name="description" id="prodDesc" rows="2"></textarea>
                </div>
                </div>

                <div class="pm-actions">
                    <button type="button" class="btn-cancel" onclick="closeModal()">Cancel</button>
                    <button type="submit" name="save_product" id="prodSaveBtn" class="btn-save">Save Product</button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL FORM FOR ADD-ONS -->
    <div class="pm-overlay" id="addonModal">
        <div class="pm-box small">
            <div class="pm-header">
                <h2 id="addonModalTitle">Add Add-on</h2>
                <button type="button" class="pm-close" onclick="closeAddonModal()"><i class='bx bx-x'></i></button>
            </div>

            <form method="POST">
                <input type="hidden" name="addon_id" id="addonId">
                <div class="pm-body">

                <div class="fg">
                    <label>Add-on Name</label>
                    <input type="text" name="addon_name" id="addonName" required placeholder="e.g. Extra Shot, Pearl, Cheese">
                </div>

                <div class="fg">
                    <label>Price (₱)</label>
                    <input type="number" step="0.01" min="0" name="addon_price" id="addonPrice" required placeholder="e.g. 15.00">
                </div>

                <div class="fg">
                    <label>Applicable To (Category)</label>
                    <select name="addon_category" id="addonCategory">
                        <option value="">All Categories</option>
                        <?php foreach ($catList as $c): ?>
                            <option value="<?= $c['id'] ?>"><?= htmlspecialchars($c['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="fg">
                    <label>Linked Ingredient (Optional)</label>
                    <select name="addon_ingredient" id="addonIngredient">
                        <option value="">None</option>
                        <?php foreach ($ingredients_list as $ing): ?>
                            <option value="<?= $ing['id'] ?>" data-unit="<?= htmlspecialchars($ing['unit']) ?>">
                                <?= htmlspecialchars($ing['name']) ?> (<?= htmlspecialchars($ing['unit']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="fg">
                    <label>Quantity Used (per add-on)</label>
                    <input type="number" step="0.01" min="0" name="addon_qty" id="addonQty" value="1" placeholder="e.g. 1">
                </div>

                <div class="fg">
                    <label>Unit</label>
                    <select name="addon_unit" id="addonUnit">
                        <option value="grams">grams</option>
                        <option value="kilos">kilos</option>
                        <option value="ml">ml</option>
                        <option value="liters">liters</option>
                        <option value="pieces">pieces</option>
                        <option value="pcs">pcs</option>
                    </select>
                </div>
                </div>

                <div class="pm-actions">
                    <button type="button" class="btn-cancel" onclick="closeAddonModal()">Cancel</button>
                    <button type="submit" name="save_addon" id="addonSaveBtn" class="btn-save">Save Add-on</button>
                </div>
            </form>
        </div>
    </div>

    <!-- ===================== JAVASCRIPT ===================== -->
    <script src="notification.js"></script>
    <script>
        // ===== MOBILE SIDEBAR =====
        function toggleSidebar() {
            const sidebar = document.getElementById('sidebar');
            const overlay = document.getElementById('sidebarOverlay');
            const isOpen = sidebar.classList.toggle('active');
            overlay.classList.toggle('active', isOpen);
            document.body.classList.toggle('no-scroll', isOpen);
        }
        function closeSidebar() {
            document.getElementById('sidebar').classList.remove('active');
            document.getElementById('sidebarOverlay').classList.remove('active');
            document.body.classList.remove('no-scroll');
        }
        document.querySelectorAll('#sidebar a').forEach(a => a.addEventListener('click', closeSidebar));
        document.addEventListener('keydown', e => { if (e.key === 'Escape') { closeSidebar(); closeModal(); closeAddonModal(); } });
        window.addEventListener('resize', () => { if (window.innerWidth > 768) closeSidebar(); });

        // ===== TABS =====
        function openTab(evt, tabName) {
            document.querySelectorAll('.tab-content').forEach(t => t.classList.remove('active'));
            document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
            document.getElementById(tabName).classList.add('active');
            evt.currentTarget.classList.add('active');
        }

        // ===== PAGINATION (10 bawat page) =====
        const PER_PAGE = 10;

        function paginate(table, key) {
            // Hindi kasama ang "No products / add-ons yet" na row
            const rows = Array.from(table.tBodies[0].rows).filter(r => !(r.cells.length === 1 && r.cells[0].colSpan > 1));
            if (rows.length <= PER_PAGE) return;

            const total = Math.ceil(rows.length / PER_PAGE);
            const pager = document.createElement('div');
            pager.className = 'pager';
            table.after(pager);

            // Tandaan ang page para hindi bumalik sa 1 pagkatapos mag-update
            let page = 1;
            try { page = parseInt(sessionStorage.getItem(key), 10) || 1; } catch (e) {}

            function button(label, target, disabled, active) {
                const b = document.createElement('button');
                b.type = 'button';
                b.textContent = label;
                b.disabled = disabled;
                if (active) b.className = 'active';
                b.addEventListener('click', () => show(target));
                return b;
            }

            function show(p) {
                page = Math.min(Math.max(p, 1), total);
                try { sessionStorage.setItem(key, page); } catch (e) {}

                const start = (page - 1) * PER_PAGE;
                const end = Math.min(start + PER_PAGE, rows.length);
                rows.forEach((r, i) => r.style.display = (i >= start && i < end) ? '' : 'none');

                const info = document.createElement('span');
                info.className = 'pager-info';
                info.textContent = 'Showing ' + (start + 1) + '-' + end + ' of ' + rows.length;

                const btns = document.createElement('div');
                btns.className = 'pager-btns';
                btns.appendChild(button('Prev', page - 1, page === 1));
                let last = 0;
                for (let n = 1; n <= total; n++) {
                    if (n !== 1 && n !== total && Math.abs(n - page) > 1) continue;
                    if (n - last > 1) {
                        const dots = document.createElement('span');
                        dots.className = 'pager-dots';
                        dots.textContent = '...';
                        btns.appendChild(dots);
                    }
                    btns.appendChild(button(n, n, false, n === page));
                    last = n;
                }
                btns.appendChild(button('Next', page + 1, page === total));

                pager.replaceChildren(info, btns);
            }
            show(page);
        }

        document.querySelectorAll('.tab-content').forEach(tab => paginate(tab.querySelector('.prod-table'), 'prodPage-' + tab.id));
        paginate(document.querySelector('.addon-table'), 'addonPage');

        // Manatili sa category tab pagkatapos mag-save / update
        document.querySelectorAll('.tab-btn').forEach(btn => btn.addEventListener('click', () => {
            const m = btn.getAttribute('onclick').match(/'(cat-\d+)'/);
            try { if (m) sessionStorage.setItem('prodTab', m[1]); } catch (e) {}
        }));
        (function () {
            let saved = null;
            try { saved = sessionStorage.getItem('prodTab'); } catch (e) {}
            if (!saved) return;
            const btn = document.querySelector('.tab-btn[onclick*="\'' + saved + '\'"]');
            if (btn) btn.click();
        })();

        // ===== PRODUCT MODAL =====
        const productModal = document.getElementById('productModal');
        const sizeFields = ['prodPriceXSmall','prodPriceSmall','prodPriceMedium','prodPriceLarge'];

        function openModal() {
            document.getElementById('modalTitle').innerText = 'Add Product';
            document.getElementById('prodSaveBtn').innerText = 'Save Product';
            ['prodId','prodExistingImg','prodName','prodPrice','prodDiscount','prodPromo',
             'prodRpXSmall','prodRpSmall','prodRpMedium','prodRpLarge','prodDesc','prodImgInput', ...sizeFields]
                .forEach(id => document.getElementById(id).value = '');

            document.getElementById('imgPreview').style.display = 'none';
            document.getElementById('imgPreview').src = '';
            document.getElementById('imgPreviewText').style.display = 'flex';

            productModal.classList.add('active');
            document.body.classList.add('modal-open');
            productModal.querySelector('.pm-body').scrollTop = 0;
        }

        function closeModal() { productModal.classList.remove('active'); document.body.classList.remove('modal-open'); }

        function editProduct(p) {
            document.getElementById('modalTitle').innerText = 'Edit Product';
            document.getElementById('prodSaveBtn').innerText = 'Update Product';
            document.getElementById('prodId').value = p.id;
            document.getElementById('prodExistingImg').value = p.image_path || '';
            document.getElementById('prodName').value = p.name || '';
            document.getElementById('prodCat').value = p.category_id || '';
            document.getElementById('prodPrice').value = p.price || '';
            document.getElementById('prodPriceXSmall').value = p.price_xsmall || '';
            document.getElementById('prodPriceSmall').value = p.price_small || '';
            document.getElementById('prodPriceMedium').value = p.price_medium || '';
            document.getElementById('prodPriceLarge').value = p.price_large || '';
            document.getElementById('prodDiscount').value = p.discount_percent || '';
            document.getElementById('prodPromo').value = p.promo_text || '';
            document.getElementById('prodRpXSmall').value = p.redeem_points_xsmall || '';
            document.getElementById('prodRpSmall').value = p.redeem_points_small || '';
            document.getElementById('prodRpMedium').value = p.redeem_points_medium || '';
            document.getElementById('prodRpLarge').value = p.redeem_points_large || '';
            document.getElementById('prodDesc').value = p.description || '';
            document.getElementById('prodImgInput').value = '';

            const previewImg = document.getElementById('imgPreview');
            const previewText = document.getElementById('imgPreviewText');
            if (p.image_path) {
                previewImg.src = p.image_path;
                previewImg.style.display = 'block';
                previewText.style.display = 'none';
            } else {
                previewImg.style.display = 'none';
                previewText.style.display = 'flex';
            }

            productModal.classList.add('active');
            document.body.classList.add('modal-open');
            productModal.querySelector('.pm-body').scrollTop = 0;
        }

        function previewImage(event) {
            const file = event.target.files[0];
            if (!file) return;
            const reader = new FileReader();
            reader.onload = function(e) {
                document.getElementById('imgPreview').src = e.target.result;
                document.getElementById('imgPreview').style.display = 'block';
                document.getElementById('imgPreviewText').style.display = 'none';
            };
            reader.readAsDataURL(file);
        }

        productModal.addEventListener('click', function(e) { if (e.target === productModal) closeModal(); });

        // ===== ADD-ON MODAL =====
        const addonModal = document.getElementById('addonModal');

        function openAddonModal() {
            document.getElementById('addonModalTitle').innerText = 'Add Add-on';
            document.getElementById('addonSaveBtn').innerText = 'Save Add-on';
            document.getElementById('addonId').value = '';
            document.getElementById('addonName').value = '';
            document.getElementById('addonPrice').value = '';
            document.getElementById('addonCategory').value = '';
            document.getElementById('addonIngredient').value = '';
            document.getElementById('addonQty').value = '1';
            document.getElementById('addonUnit').value = 'grams';
            addonModal.classList.add('active');
            document.body.classList.add('modal-open');
        }

        function closeAddonModal() { addonModal.classList.remove('active'); document.body.classList.remove('modal-open'); }

        function editAddon(a) {
            document.getElementById('addonModalTitle').innerText = 'Edit Add-on';
            document.getElementById('addonSaveBtn').innerText = 'Update Add-on';
            document.getElementById('addonId').value = a.id;
            document.getElementById('addonName').value = a.name || '';
            document.getElementById('addonPrice').value = a.price || '';
            document.getElementById('addonCategory').value = a.category_id || '';
            document.getElementById('addonIngredient').value = a.ingredient_id || '';
            document.getElementById('addonQty').value = a.quantity || 1;
            document.getElementById('addonUnit').value = a.unit || 'grams';
            addonModal.classList.add('active');
            document.body.classList.add('modal-open');
        }

        document.getElementById('addonIngredient').addEventListener('change', function() {
            const selected = this.options[this.selectedIndex];
            const unit = selected.getAttribute('data-unit');
            if (unit) {
                const unitSelect = document.getElementById('addonUnit');
                for (let i = 0; i < unitSelect.options.length; i++) {
                    if (unitSelect.options[i].value === unit) {
                        unitSelect.selectedIndex = i;
                        break;
                    }
                }
            }
        });

        addonModal.addEventListener('click', function(e) { if (e.target === addonModal) closeAddonModal(); });

        // ===== ARCHIVE (styled popup, dating Delete) =====
        function notify(type, title, msg, opts) {
            if (typeof showNotification === 'function') showNotification(type, title, msg, opts);
            else alert(msg);
        }

        // Basahin ang sagot ng server: "success" o "error:mensahe"
        function handleArchiveResponse(data, fallback) {
            data = data.trim();
            if (data === 'success') { window.location.reload(); return; }
            notify('error', 'Archive Failed', data.indexOf('error:') === 0 ? data.slice(6) : fallback);
        }

        function confirmDelete(id) {
            notify('warning', 'Archive Product', 'Move this product to the Archive? It will no longer show in the menu. You can restore it anytime from the Archive page.', {
                buttons: [
                    { text: 'Cancel', type: 'secondary', action: 'close' },
                    { text: 'Yes, Archive', type: 'primary', action: () => {
                        const fd = new FormData();
                        fd.append('delete_product', '1');
                        fd.append('delete_id', id);
                        fetch('admin_products.php', { method: 'POST', body: fd })
                            .then(res => res.text())
                            .then(data => handleArchiveResponse(data, 'May error sa pag-archive ng product.'))
                            .catch(() => notify('error', 'Network Error', 'Hindi ma-reach ang server. Subukan ulit.'));
                    }}
                ]
            });
        }

        function confirmDeleteAddon(id) {
            notify('warning', 'Archive Add-on', 'Move this add-on to the Archive? You can restore it anytime from the Archive page.', {
                buttons: [
                    { text: 'Cancel', type: 'secondary', action: 'close' },
                    { text: 'Yes, Archive', type: 'primary', action: () => {
                        const fd = new FormData();
                        fd.append('delete_addon', '1');
                        fd.append('addon_id', id);
                        fetch('admin_products.php', { method: 'POST', body: fd })
                            .then(res => res.text())
                            .then(data => handleArchiveResponse(data, 'May error sa pag-archive ng add-on.'))
                            .catch(() => notify('error', 'Network Error', 'Hindi ma-reach ang server. Subukan ulit.'));
                    }}
                ]
            });
        }

        // Logout: ang styled popup ay galing sa notification.js
        if (typeof confirmLogout !== 'function') {
            window.confirmLogout = function () {
                if (confirm('Are you sure you want to log out?')) window.location.href = 'logout.php';
            };
        }

        // ===== SIDEBAR MESSAGE BADGE =====
        function checkSidebarNotif() {
            fetch('get_unread_count.php')
            .then(res => res.json())
            .then(data => {
                const badge = document.getElementById('sidebar-msg-badge');
                if (badge) {
                    if (data.total > 0) { badge.textContent = data.total; badge.style.display = 'inline-block'; }
                    else { badge.style.display = 'none'; }
                }
            })
            .catch(() => {});
        }
        checkSidebarNotif();
        setInterval(checkSidebarNotif, 5000);
    </script>
</body>
</html>