<?php
session_start();
include 'db_connect.php';
require_once 'inventory_helper.php';   // ✅ dito na kinukuha ang unit_factor(), to_base(), etc.

if (!isset($_SESSION['role']) || ($_SESSION['role'] !== 'admin' && $_SESSION['role'] !== 'employee')) {
    header("Location: login.html");
    exit;
}

$isAdmin = ($_SESSION['role'] === 'admin');
$dashLink = $isAdmin ? 'admin_dashboard.php' : 'employee_dashboard.php';
if ($isAdmin) require_once 'remit_badge.php';

// ✅ Admin lang ang puwedeng mag-add / mag-delete ng recipe (kahit i-POST nang direkta)
if (!$isAdmin && (isset($_POST['add_recipe']) || isset($_POST['delete_recipe']))) {
    http_response_code(403);
    echo "error:Admin only.";
    exit;
}

// Kung ENUM ang size ng recipes, gawing VARCHAR para tanggapin ang 'X-Small'
$szCol = $conn->query("SHOW COLUMNS FROM product_recipes LIKE 'size'");
if ($szCol && ($szRow = $szCol->fetch_assoc()) && stripos($szRow['Type'], 'enum') === 0) {
    $conn->query("ALTER TABLE product_recipes MODIFY size VARCHAR(20) NOT NULL DEFAULT 'Small'");
}

// Kung ENUM ang unit column, gawing VARCHAR para tanggapin ang bagong units (mg, oz, cup, tsp)
foreach (['ingredients', 'product_recipes'] as $_tbl) {
    $_col = $conn->query("SHOW COLUMNS FROM $_tbl LIKE 'unit'");
    if ($_col && ($_colRow = $_col->fetch_assoc()) && stripos($_colRow['Type'], 'enum') === 0) {
        $conn->query("ALTER TABLE $_tbl MODIFY unit VARCHAR(20) NOT NULL DEFAULT 'grams'");
    }
}

// HANDLE BATCH ADD RECIPE
if (isset($_POST['add_recipe'])) {
    $product_id = intval($_POST['product_id']);
    $size = $_POST['size'] ?? '';

    $ingredient_ids = $_POST['ingredient_id'] ?? [];
    $amounts = $_POST['amount'] ?? [];
    $units = $_POST['unit'] ?? [];

    // Whitelist ng size at unit para walang kakaibang value na makapasok
    $allowed_sizes = ['X-Small', 'Small', 'Medium', 'Large'];
    $allowed_units = ['grams', 'cc', 'pcs', 'ml', 'kilos', 'liters', 'milligrams', 'ounces', 'cups', 'teaspoons'];

    if ($product_id <= 0 || !in_array($size, $allowed_sizes, true)) {
        $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Invalid product or size. Nothing was saved.'];
        header("Location: manage_recipe.php");
        exit;
    }

    // Kunin muna ang mga ingredient na nasa recipe na ng product + size na ito
    $existing = [];
    $chk = $conn->prepare("SELECT ingredient_id FROM product_recipes WHERE product_id = ? AND size = ?");
    $chk->bind_param("is", $product_id, $size);
    $chk->execute();
    $chk_res = $chk->get_result();
    while ($row = $chk_res->fetch_assoc()) {
        $existing[intval($row['ingredient_id'])] = true;
    }
    $chk->close();

    $stmt = $conn->prepare("INSERT INTO product_recipes (product_id, size, ingredient_id, amount, unit) VALUES (?, ?, ?, ?, ?)");

    $saved = 0;
    $skipped = 0;

    for ($i = 0; $i < count($ingredient_ids); $i++) {
        $ing_id = intval($ingredient_ids[$i]);
        $amt = floatval($amounts[$i] ?? 0);
        $unit = $units[$i] ?? '';

        if ($ing_id <= 0 || $amt <= 0 || !in_array($unit, $allowed_units, true)) continue;

        // Nasa recipe na (galing DB o inulit sa mismong form) -> laktawan
        if (isset($existing[$ing_id])) {
            $skipped++;
            continue;
        }

        $stmt->bind_param("isids", $product_id, $size, $ing_id, $amt, $unit);
        if ($stmt->execute()) {
            $existing[$ing_id] = true;
            $saved++;
        }
    }
    $stmt->close();

    // ✅ Pagkatapos mag-save, i-refresh ang availability ng product
    if ($saved > 0) refresh_product_availability($conn, $product_id);

    if ($saved > 0 && $skipped > 0) {
        $_SESSION['flash'] = ['type' => 'warning', 'msg' => "$saved ingredient(s) saved. $skipped skipped because they are already in this product's $size recipe."];
    } elseif ($saved > 0) {
        $_SESSION['flash'] = ['type' => 'success', 'msg' => "$saved ingredient(s) saved to the recipe."];
    } elseif ($skipped > 0) {
        $_SESSION['flash'] = ['type' => 'warning', 'msg' => "Nothing saved. Those ingredients are already in this product's $size recipe. Delete the old one first if you want to change the quantity."];
    } else {
        $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Nothing was saved. Please check the ingredients and quantity.'];
    }

    header("Location: manage_recipe.php");
    exit;
}

// Kunin ang message mula sa nakaraang save (isang beses lang ipapakita)
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

// HANDLE DELETE RECIPE (AJAX)
if (isset($_POST['delete_recipe'])) {
    $id = intval($_POST['recipe_id']);

    // Alamin muna kung anong product ang apektado para ma-refresh ang availability
    $pid = 0;
    $q = $conn->prepare("SELECT product_id FROM product_recipes WHERE id = ?");
    $q->bind_param("i", $id);
    $q->execute();
    $prow = $q->get_result()->fetch_assoc();
    $q->close();
    if ($prow) $pid = intval($prow['product_id']);

    $del = $conn->prepare("DELETE FROM product_recipes WHERE id = ?");
    $del->bind_param("i", $id);
    $ok = $del->execute();
    $del->close();

    if ($ok && $pid > 0) refresh_product_availability($conn, $pid);
    echo $ok ? "success" : "error:Failed to delete recipe.";
    exit;
}

$products = $conn->query("SELECT id, name FROM products ORDER BY name ASC");

// Ingredients, hinati ayon sa type para madaling hanapin sa dropdown
$ingredients = $conn->query("SELECT id, name, ingredient_type, ingredient_category FROM ingredients ORDER BY name ASC");
$ingredients_list = [];
$ing_groups = ['Drink' => [], 'Food' => [], 'Material' => []];
if ($ingredients) {
    while ($i = $ingredients->fetch_assoc()) {
        $ingredients_list[] = $i;
        $t = $i['ingredient_type'] ?? 'Material';
        if (!isset($ing_groups[$t])) $t = 'Material';
        $ing_groups[$t][] = $i;
    }
}
$group_labels = ['Drink' => 'Drinks', 'Food' => 'Food', 'Material' => 'Materials'];

// ✅ Tinanggal na ang sariling unit_factor() dito. Galing na ito sa inventory_helper.php.

// Reusable <option> list para sa ingredient dropdown
function ingredient_options($ing_groups, $group_labels) {
    $html = '<option value="">-- Choose Ingredient --</option>';
    foreach ($ing_groups as $type => $list) {
        if (empty($list)) continue;
        $html .= '<optgroup label="' . htmlspecialchars($group_labels[$type]) . '">';
        foreach ($list as $ing) {
            $cat = !empty($ing['ingredient_category']) ? ' (' . $ing['ingredient_category'] . ')' : '';
            $html .= '<option value="' . intval($ing['id']) . '">' . htmlspecialchars($ing['name'] . $cat) . '</option>';
        }
        $html .= '</optgroup>';
    }
    return $html;
}

// Kunin at i-group ang mga recipe
$grouped_recipes = [];
$recipes_query = $conn->query("
    SELECT r.id as recipe_id, p.id as product_id, p.name as p_name, r.size, i.name as i_name, i.id as i_id, i.stock, i.unit as i_unit, r.amount, r.unit
    FROM product_recipes r
    JOIN products p ON r.product_id = p.id
    JOIN ingredients i ON r.ingredient_id = i.id
    ORDER BY p.name ASC, r.size ASC
");
if ($recipes_query) {
    while ($r = $recipes_query->fetch_assoc()) {
        $grouped_recipes[$r['p_name']][$r['size']][] = $r;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Recipe - Kylyn Café</title>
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

        .req { color: #e74c3c; font-weight: 700; margin-left: 2px; }

        /* ===== FLASH MESSAGE ===== */
        .flash { display: flex; align-items: flex-start; gap: 10px; padding: 12px 16px; border-radius: 10px; font-size: 14px; font-weight: 600; margin-bottom: 18px; border: 1px solid transparent; }
        .flash i { font-size: 20px; flex-shrink: 0; }
        .flash.success { background: #e8f8f5; color: #00835f; border-color: #b6ebdc; }
        .flash.warning { background: #fff7e6; color: #a86a00; border-color: #f5dba4; }
        .flash.error { background: #ffeaea; color: #c0392b; border-color: #f5c0bb; }

        /* ===== PAGE ===== */
        .back-btn { display: inline-flex; align-items: center; gap: 6px; color: #777; text-decoration: none; font-weight: 600; font-size: 14px; margin-bottom: 18px; padding: 7px 14px; background: #fff; border: 1px solid #ede8df; border-radius: 30px; transition: 0.3s; }
        .back-btn:hover { color: #8a6d3b; border-color: #CEB180; transform: translateX(-3px); }

        .recipe-wrapper { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1.3fr); gap: 25px; align-items: start; }

        .r-card { background: #fff; border-radius: 14px; padding: 25px; box-shadow: 0 4px 15px rgba(0,0,0,0.03); border: 1px solid #ede8df; min-width: 0; }
        .r-card.sticky { position: sticky; top: 20px; }
        .r-head { margin-bottom: 20px; border-bottom: 1px solid #f3eee4; padding-bottom: 15px; display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap; }
        .r-head h3 { font-size: 17px; color: #161515; margin: 0; display: flex; align-items: center; gap: 10px; }
        .r-head h3 i { color: #fff; background: #CEB180; width: 32px; height: 32px; border-radius: 9px; display: inline-flex; align-items: center; justify-content: center; font-size: 18px; }
        .r-count { background: #f5efe2; color: #8a6d3b; font-size: 12px; font-weight: 700; padding: 4px 12px; border-radius: 20px; }

        .form-group { margin-bottom: 15px; }
        .form-group label { display: block; font-size: 13px; font-weight: 600; color: #666; margin-bottom: 6px; }
        .form-group select, .form-group input, .ingredient-row select, .ingredient-row input {
            width: 100%; padding: 11px 13px; border: 1px solid #e5ddd0; border-radius: 8px;
            font-family: inherit; font-size: 14px; outline: none; background: #fdfcfa; transition: 0.3s; box-sizing: border-box;
        }
        .form-group select:focus, .form-group input:focus, .ingredient-row select:focus, .ingredient-row input:focus {
            border-color: #CEB180; background: #fff; box-shadow: 0 0 0 3px rgba(206,177,128,0.15);
        }
        .row-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }

        .section-label { font-size: 12px; font-weight: 700; color: #8a6d3b; text-transform: uppercase; letter-spacing: .5px; margin: 5px 0 10px; display: flex; align-items: center; gap: 6px; }

        .ingredient-row { display: grid; grid-template-columns: minmax(0, 2fr) minmax(0, 1fr) 76px 34px; gap: 8px; margin-bottom: 10px; align-items: center; background: #faf8f4; padding: 10px; border-radius: 10px; border: 1px dashed #e0d5c0; }
        .ingredient-row select, .ingredient-row input { padding: 9px 10px; }
        .btn-remove { background: #ffeaea; color: #e74c3c; border: none; width: 34px; height: 34px; border-radius: 8px; cursor: pointer; font-size: 18px; display: flex; align-items: center; justify-content: center; transition: 0.2s; }
        .btn-remove:hover { background: #e74c3c; color: #fff; }

        .btn-add-more { background: #e8f8f5; color: #00a383; border: 1px dashed #00b894; padding: 10px 15px; border-radius: 8px; cursor: pointer; font-weight: 600; font-size: 13px; margin-bottom: 15px; display: inline-flex; align-items: center; gap: 5px; font-family: inherit; transition: 0.2s; }
        .btn-add-more:hover { background: #00b894; color: #fff; }

        .btn-primary { width: 100%; padding: 13px; background: #CEB180; color: #fff; border: none; border-radius: 10px; font-weight: 700; font-size: 15px; font-family: inherit; cursor: pointer; transition: 0.3s; display: flex; align-items: center; justify-content: center; gap: 8px; box-shadow: 0 4px 12px rgba(206,177,128,0.3); }
        .btn-primary:hover { background: #b89d6f; transform: translateY(-1px); }

        /* SEARCH SA RECIPES */
        .search-box { position: relative; margin-bottom: 15px; }
        .search-box i { position: absolute; left: 12px; top: 50%; transform: translateY(-50%); color: #999; font-size: 18px; pointer-events: none; }
        .search-box input { width: 100%; padding: 10px 14px 10px 38px; border: 1px solid #e5ddd0; border-radius: 8px; font-family: inherit; font-size: 14px; outline: none; box-sizing: border-box; background: #fdfcfa; transition: 0.3s; }
        .search-box input:focus { border-color: #CEB180; background: #fff; box-shadow: 0 0 0 3px rgba(206,177,128,0.15); }

        /* ACCORDION */
        .accordion-item { border: 1px solid #f0ece4; border-radius: 12px; margin-bottom: 10px; overflow: hidden; background: #fff; transition: 0.2s; }
        .accordion-item:hover { box-shadow: 0 3px 12px rgba(0,0,0,0.05); }
        .accordion-header { background: #faf8f4; padding: 14px 18px; cursor: pointer; display: flex; justify-content: space-between; align-items: center; gap: 10px; font-weight: 600; color: #333; transition: 0.2s; border-left: 4px solid #CEB180; }
        .accordion-header:hover { background: #f5efe2; }
        .accordion-header.active { background: #fdfaf5; border-left-color: #00b894; }
        .accordion-header .name { display: flex; align-items: center; gap: 4px; min-width: 0; }
        .accordion-header .name strong { overflow: hidden; text-overflow: ellipsis; }
        .size-pills { display: flex; gap: 4px; flex-shrink: 0; }
        .size-pill { background: #f1e9db; color: #8a6d3b; font-size: 10px; font-weight: 700; padding: 2px 8px; border-radius: 20px; }
        .accordion-content { display: none; padding: 15px; border-top: 1px solid #f5f5f5; background: #fff; }

        .arrow-icon { transition: 0.3s; display: inline-block; font-size: 20px; color: #CEB180; flex-shrink: 0; }
        .arrow-icon.rotated { transform: rotate(90deg); }

        .size-block { margin-bottom: 12px; background: #fafaf8; border: 1px solid #f0ece4; border-radius: 10px; padding: 12px; }
        .size-block:last-child { margin-bottom: 0; }
        .size-top { display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap; margin-bottom: 8px; padding-bottom: 8px; border-bottom: 1px solid #eee; }
        .badge-size { background: #f5efe2; color: #8a6d3b; padding: 4px 10px; border-radius: 6px; font-size: 11px; font-weight: 700; }
        .max-serving-badge { background: #e3f2fd; color: #0984e3; padding: 4px 10px; border-radius: 6px; font-size: 11px; font-weight: 700; display: inline-flex; align-items: center; gap: 4px; }
        .max-serving-badge.zero { background: #ffeaea; color: #e74c3c; }

        .recipe-item { display: flex; justify-content: space-between; align-items: center; gap: 10px; padding: 7px 0; font-size: 14px; }
        .recipe-item .info { display: flex; gap: 8px 15px; align-items: center; flex-wrap: wrap; min-width: 0; }
        .recipe-item .info .amt { color: #777; font-size: 13px; background: #fff; border: 1px solid #eee; padding: 1px 8px; border-radius: 20px; }
        .btn-delete { background: #ffeaea; color: #e74c3c; border: none; padding: 6px 10px; border-radius: 6px; cursor: pointer; font-size: 12px; font-weight: 600; font-family: inherit; display: inline-flex; align-items: center; gap: 3px; transition: 0.2s; flex-shrink: 0; }
        .btn-delete:hover { background: #e74c3c; color: #fff; }

        .empty-state { text-align: center; color: #999; padding: 35px 10px; }
        .empty-state i { font-size: 42px; color: #e5ddd0; display: block; margin-bottom: 8px; }

        /* ===== MOBILE HEADER & DRAWER ===== */
        .mobile-header .logo {
            margin-right: 110px;
        }
        .mobile-header {
            display: none; background: #161515; padding: 12px 16px;
            justify-content: space-between; align-items: center;
            position: fixed; top: 0; left: 0; width: 100%; box-sizing: border-box;
            z-index: 1001; box-shadow: 0 2px 10px rgba(0,0,0,0.3);
        }
        .mobile-header .logo { color: rgb(255, 250, 160); font-size: 20px; font-weight: 700; display: flex; align-items: center; gap: 10px; text-decoration: none; }
        .mobile-header .logo span { color: #CEB180; }
        .mobile-header .logo img { width: 30px; height: 30px; object-fit: contain; }
        .mobile-menu-btn { background: #2a2a2a; border: 1px solid #444; border-radius: 8px; color: #CEB180; font-size: 24px; cursor: pointer; padding: 5px 10px; display: flex; align-items: center; justify-content: center; }
        .sidebar-overlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.6); z-index: 1999; backdrop-filter: blur(2px); }
        .sidebar-overlay.active { display: block; }
        body.no-scroll { overflow: hidden; }

        @media (max-width: 1100px) {
            .recipe-wrapper { grid-template-columns: 1fr; }
            .r-card.sticky { position: static; }
        }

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

            .topbar { flex-direction: column !important; align-items: flex-start !important; gap: 8px; }
            .topbar-left h1 { font-size: 22px; }
            .topbar-left p { font-size: 13px; }

            .r-card { padding: 16px; border-radius: 12px; }
            .row-2 { grid-template-columns: 1fr; gap: 0; }

            /* Ingredient row: pangalan sa taas, quantity / unit / remove sa baba */
            .ingredient-row { grid-template-columns: minmax(0, 1fr) 76px 34px; }
            .ingredient-row select[name="ingredient_id[]"] { grid-column: 1 / -1; }
        }
    </style>
</head>
<body>

    <!-- MOBILE HEADER (Hamburger Menu) -->
    <div class="mobile-header">
        <button class="mobile-menu-btn" onclick="toggleSidebar()" aria-label="Toggle menu">
            <i class='bx bx-menu'></i>
        </button>
        <a href="<?= $dashLink ?>" class="logo">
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
            <?php if (!$isAdmin): ?>
            <div class="menu-label">MAIN MENU</div>
            <a href="employee_dashboard.php"><i class='bx bxs-dashboard'></i> Dashboard</a>
            <a href="employee_orders.php"><i class='bx bx-receipt'></i> Manage Orders</a>
            <a href="employee_order_history.php"><i class='bx bx-history'></i> Order History</a>
            <a href="inventory.php" class="active"><i class='bx bx-box'></i> Inventory</a>
            <a href="messages.php" id="nav-messages"><i class='bx bx-message-dots'></i> Messages <span id="sidebar-msg-badge" style="display:none; background: #e74c3c; color: #fff; font-size: 11px; padding: 2px 6px; border-radius: 10px; margin-left: auto;"></span></a>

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
            <a href="messages.php" id="nav-messages"><i class='bx bx-message-dots'></i> Messages <span id="sidebar-msg-badge" style="display:none; background: #e74c3c; color: #fff; font-size: 11px; padding: 2px 6px; border-radius: 10px; margin-left: auto;"></span></a>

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
        <a href="inventory.php" class="back-btn"><i class='bx bx-arrow-back'></i> Back to Inventory</a>

        <header class="topbar">
            <div class="topbar-left">
                <h1>Manage Recipe</h1>
                <p><?= $isAdmin ? 'Connect ingredients to your products' : 'View product recipes (view only)' ?></p>
            </div>
        </header>

        <?php if ($flash): ?>
        <div class="flash <?= htmlspecialchars($flash['type']) ?>">
            <i class='bx <?= $flash['type'] === 'success' ? 'bx-check-circle' : ($flash['type'] === 'warning' ? 'bx-error' : 'bx-x-circle') ?>'></i>
            <span><?= htmlspecialchars($flash['msg']) ?></span>
        </div>
        <?php endif; ?>

        <div class="recipe-wrapper">
            <?php if ($isAdmin): ?>
            <!-- FORM PARA MAG-ADD NG RECIPE (admin lang) -->
            <div class="r-card sticky">
                <div class="r-head">
                    <h3><i class='bx bx-plus'></i> Add Ingredients to Product</h3>
                </div>
                <form method="POST">
                    <div class="row-2">
                        <div class="form-group">
                            <label>Select Product <span class="req">*</span></label>
                            <select name="product_id" required>
                                <option value="">-- Choose Product --</option>
                                <?php
                                $products->data_seek(0);
                                while ($p = $products->fetch_assoc()): ?>
                                    <option value="<?= $p['id'] ?>"><?= htmlspecialchars($p['name']) ?></option>
                                <?php endwhile; ?>
                            </select>
                        </div>

                        <div class="form-group">
                            <label>Select Size <span class="req">*</span></label>
                            <select name="size" required>
                                <option value="X-Small">X-Small</option>
                                <option value="Small">Small</option>
                                <option value="Medium">Medium</option>
                                <option value="Large">Large</option>
                            </select>
                        </div>
                    </div>

                    <div class="section-label"><i class='bx bx-list-check'></i> Ingredients <span class="req">*</span></div>

                    <div id="ingredients-container">
                        <div class="ingredient-row">
                            <select name="ingredient_id[]" required>
                                <?= ingredient_options($ing_groups, $group_labels) ?>
                            </select>
                            <input type="number" step="0.01" min="0" name="amount[]" placeholder="Quantity" required>
                            <select name="unit[]" class="unit-select" required>
                                <option value="grams">g</option>
                                <option value="cc">cc</option>
                                <option value="pcs">pcs</option>
                                <option value="ml">ml</option>
                                <option value="kilos">kg</option>
                                <option value="liters">L</option>
                                <option value="milligrams">mg</option>
                                <option value="ounces">oz</option>
                                <option value="cups">cup</option>
                                <option value="teaspoons">tsp</option>
                            </select>
                            <button type="button" class="btn-remove" onclick="removeRow(this)" style="visibility: hidden;"><i class='bx bx-trash'></i></button>
                        </div>
                    </div>

                    <button type="button" class="btn-add-more" onclick="addRow()"><i class='bx bx-plus'></i> Add Another Ingredient</button>
                    <button type="submit" name="add_recipe" class="btn-primary"><i class='bx bx-save'></i> Save Recipe</button>
                </form>
            </div>
            <?php endif; ?>

            <!-- ACCORDION LISTAHAN NG MGA RECIPE (MAY MAX SERVINGS) -->
            <div class="r-card" <?= $isAdmin ? '' : 'style="grid-column: 1 / -1;"' ?>>
                <div class="r-head">
                    <h3><i class='bx bx-list-ul'></i> Current Recipes</h3>
                    <span class="r-count"><?= count($grouped_recipes) ?> product<?= count($grouped_recipes) === 1 ? '' : 's' ?></span>
                </div>

                <?php if (!empty($grouped_recipes)): ?>
                <div class="search-box">
                    <i class='bx bx-search'></i>
                    <input type="text" id="recipeSearch" placeholder="Search product or ingredient..." autocomplete="off" oninput="filterRecipes()">
                </div>

                <div id="recipeList">
                <?php foreach ($grouped_recipes as $product_name => $sizes):
                    // para sa search: pangalan ng product + lahat ng ingredient
                    $search_text = strtolower($product_name);
                    foreach ($sizes as $its) foreach ($its as $it) $search_text .= ' ' . strtolower($it['i_name']);
                ?>
                <div class="accordion-item" data-search="<?= htmlspecialchars($search_text) ?>">
                    <div class="accordion-header" onclick="toggleAccordion(this)">
                        <span class="name"><i class='bx bx-chevron-right arrow-icon'></i> <strong><?= htmlspecialchars($product_name) ?></strong></span>
                        <span class="size-pills">
                            <?php foreach (array_keys($sizes) as $sz): ?>
                                <span class="size-pill"><?= htmlspecialchars(substr($sz, 0, 1)) ?></span>
                            <?php endforeach; ?>
                        </span>
                    </div>
                    <div class="accordion-content">
                        <?php foreach ($sizes as $size => $items):
                            // CALCULATE MAX SERVINGS PARA SA SIZE NA ITO
                            // ✅ Parehong base unit ang recipe amount at stock (gamit ang to_base ng helper)
                            $max_servings = PHP_INT_MAX;
                            foreach ($items as $item):
                                $amount_base = to_base($item['amount'], $item['unit']);
                                $stock_base  = to_base($item['stock'], $item['i_unit']);

                                if ($amount_base > 0) {
                                    $servings = floor($stock_base / $amount_base);
                                    $max_servings = min($max_servings, $servings);
                                }
                            endforeach;
                            if ($max_servings == PHP_INT_MAX) $max_servings = 0;
                        ?>
                        <div class="size-block">
                            <div class="size-top">
                                <span class="badge-size"><?= htmlspecialchars($size) ?> Size</span>
                                <span class="max-serving-badge <?= $max_servings <= 0 ? 'zero' : '' ?>"><i class='bx bx-food-menu'></i> Max Servings: <?= $max_servings ?></span>
                            </div>
                            <?php foreach ($items as $item): ?>
                            <div class="recipe-item">
                                <div class="info">
                                    <span><?= htmlspecialchars($item['i_name']) ?></span>
                                    <span class="amt"><?= $item['amount'] ?> <?= htmlspecialchars($item['unit']) ?></span>
                                </div>
                                <?php if ($isAdmin): ?>
                                <button type="button" onclick="confirmDeleteRecipe(<?= intval($item['recipe_id']) ?>)" class="btn-delete"><i class='bx bx-trash'></i> Delete</button>
                                <?php endif; ?>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endforeach; ?>
                </div>

                <div class="empty-state" id="noMatch" style="display:none;">
                    <i class='bx bx-search-alt'></i> No recipes match your search.
                </div>
                <?php else: ?>
                    <div class="empty-state"><i class='bx bx-book-open'></i> No recipes yet.</div>
                <?php endif; ?>
            </div>
        </div>
    </main>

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
        document.addEventListener('keydown', e => { if (e.key === 'Escape') closeSidebar(); });
        window.addEventListener('resize', () => { if (window.innerWidth > 768) closeSidebar(); });
        if (typeof confirmLogout !== 'function') {
            window.confirmLogout = function () {
                if (confirm("Are you sure you want to log out?")) window.location.href = 'logout.php';
            };
        }

        // ===== INGREDIENT ROWS =====

        // Itago/i-disable sa ibang rows ang ingredient na napili na sa isang row
        function syncIngredientOptions() {
            const selects = document.querySelectorAll('#ingredients-container select[name="ingredient_id[]"]');
            const chosen = new Set();
            selects.forEach(s => { if (s.value) chosen.add(s.value); });

            selects.forEach(s => {
                s.querySelectorAll('option').forEach(opt => {
                    if (!opt.value) return;
                    const taken = chosen.has(opt.value) && opt.value !== s.value;
                    opt.disabled = taken;
                    opt.hidden = taken;
                });
            });
        }

        const _ingContainer = document.getElementById('ingredients-container');
        if (_ingContainer) {
            _ingContainer.addEventListener('change', function (e) {
                if (e.target.matches('select[name="ingredient_id[]"]')) syncIngredientOptions();
            });
        }

        function addRow() {
            const container = document.getElementById('ingredients-container');
            const newRow = document.createElement('div');
            newRow.className = 'ingredient-row';

            const firstRow = container.querySelector('.ingredient-row');
            newRow.innerHTML = firstRow.innerHTML;

            const removeBtn = newRow.querySelector('.btn-remove');
            if (removeBtn) removeBtn.style.visibility = 'visible';

            newRow.querySelector('select[name="ingredient_id[]"]').value = '';
            newRow.querySelector('input[name="amount[]"]').value = '';
            newRow.querySelector('select[name="unit[]"]').value = 'grams';

            container.appendChild(newRow);
            syncIngredientOptions();
        }

        function removeRow(btn) {
            const row = btn.closest('.ingredient-row');
            if (document.querySelectorAll('.ingredient-row').length > 1) {
                row.remove();
                syncIngredientOptions();
            }
        }

        // ===== ACCORDION =====
        function toggleAccordion(header) {
            const content = header.nextElementSibling;
            const icon = header.querySelector('.arrow-icon');

            if (content.style.display === 'block') {
                content.style.display = 'none';
                header.classList.remove('active');
                icon.classList.remove('rotated');
            } else {
                content.style.display = 'block';
                header.classList.add('active');
                icon.classList.add('rotated');
            }
        }

        // ===== SEARCH SA RECIPES =====
        function filterRecipes() {
            const q = document.getElementById('recipeSearch').value.trim().toLowerCase();
            let visible = 0;
            document.querySelectorAll('#recipeList .accordion-item').forEach(item => {
                const show = !q || item.dataset.search.includes(q);
                item.style.display = show ? '' : 'none';
                if (show) visible++;
            });
            document.getElementById('noMatch').style.display = visible === 0 ? 'block' : 'none';
        }

        // ===== DELETE =====
        function confirmDeleteRecipe(id) {
            showNotification('warning', 'Delete Recipe', 'Are you sure you want to delete this recipe? This cannot be undone.', {
                buttons: [
                    { text: 'Cancel', type: 'secondary', action: 'close' },
                    { text: 'Yes, Delete', type: 'primary', action: () => {
                        const fd = new FormData();
                        fd.append('delete_recipe', '1');
                        fd.append('recipe_id', id);
                        fetch('manage_recipe.php', { method: 'POST', body: fd })
                            .then(res => res.text())
                            .then(data => {
                                data = data.trim();
                                if (data === 'success') window.location.reload();
                                else showNotification('error', 'Delete Failed', data.indexOf('error:') === 0 ? data.slice(6) : 'May error sa pag-delete ng recipe.');
                            })
                            .catch(() => showNotification('error', 'Network Error', 'Hindi ma-reach ang server. Subukan ulit.'));
                    }}
                ]
            });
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