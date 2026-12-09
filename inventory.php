<?php
session_start();
include 'db_connect.php';
require_once 'inventory_helper.php';
require_once 'archive_helper.php';

// ✅ Auth check MUNA bago ang kahit anong schema migration / ALTER TABLE
if (!isset($_SESSION['role']) || ($_SESSION['role'] !== 'admin' && $_SESSION['role'] !== 'employee')) {
    header("Location: login.html");
    exit;
}

ensure_inventory_schema($conn);
ensure_archive_schema($conn);

// Kung ENUM ang unit column, gawing VARCHAR para tanggapin ang bagong units (mg, oz, cup, tsp)
foreach (['ingredients', 'product_recipes'] as $_tbl) {
    $_col = $conn->query("SHOW COLUMNS FROM $_tbl LIKE 'unit'");
    if ($_col && ($_colRow = $_col->fetch_assoc()) && stripos($_colRow['Type'], 'enum') === 0) {
        $conn->query("ALTER TABLE $_tbl MODIFY unit VARCHAR(20) NOT NULL DEFAULT 'grams'");
    }
}

$isAdmin = ($_SESSION['role'] === 'admin');
$dashLink = $isAdmin ? 'admin_dashboard.php' : 'employee_dashboard.php';
if ($isAdmin) require_once 'remit_badge.php';

// Employee = view only: bawal ang add / edit / archive
if (!$isAdmin && (isset($_POST['add_ingredient']) || isset($_POST['edit_ingredient']) || isset($_POST['delete_ingredient']))) {
    http_response_code(403);
    echo "error:Admin lang ang puwedeng mag-edit ng inventory.";
    exit;
}

$allowed_units = ['grams', 'kilos', 'pcs', 'cc', 'ml', 'liters', 'milligrams', 'ounces', 'cups', 'teaspoons'];
$drink_categories = ['Base', 'Powder', 'Syrup', 'Add-ons'];

// Ginagawang type + category ang napili sa form
// Kind: Ingredient / Material  |  Used For: Drink / Food  |  Category (Drink lang): Base / Powder / Syrup / Add-ons
function resolve_ingredient_fields($post) {
    global $drink_categories;
    $kind = $post['ingredient_kind'] ?? 'Ingredient';
    $used_for = $post['ingredient_used_for'] ?? 'Drink';
    $category = trim($post['ingredient_category'] ?? '');

    if ($kind === 'Material') return ['Material', null];
    if ($used_for === 'Food') return ['Food', null];
    return ['Drink', in_array($category, $drink_categories, true) ? $category : null];
}

// Saang tab babalik pagkatapos mag-save
function tab_for_type($type) {
    if ($type === 'Material') return 'materials';
    if ($type === 'Food') return 'food';
    return 'drinks';
}

// HANDLE ADD INGREDIENT
if (isset($_POST['add_ingredient'])) {
    $name = trim($_POST['ingredient_name'] ?? '');
    $unit = in_array($_POST['ingredient_unit'] ?? '', $allowed_units, true) ? $_POST['ingredient_unit'] : 'grams';
    list($type, $category) = resolve_ingredient_fields($_POST);
    $stock = max(0, floatval($_POST['ingredient_stock'] ?? 0));

    // ✅ Bawal ang walang pangalan
    if ($name !== '') {
        $stmt = $conn->prepare("INSERT INTO ingredients (name, unit, ingredient_type, ingredient_category, stock) VALUES (?, ?, ?, ?, ?)");
        if ($stmt) {
            $stmt->bind_param("ssssd", $name, $unit, $type, $category, $stock);
            $stmt->execute();
            $stmt->close();
        }
    }
    header("Location: inventory.php?tab=" . tab_for_type($type));
    exit;
}

// HANDLE EDIT INGREDIENT
if (isset($_POST['edit_ingredient'])) {
    $id = intval($_POST['ingredient_id'] ?? 0);
    $name = trim($_POST['ingredient_name'] ?? '');
    $unit = in_array($_POST['ingredient_unit'] ?? '', $allowed_units, true) ? $_POST['ingredient_unit'] : 'grams';
    list($type, $category) = resolve_ingredient_fields($_POST);
    $stock = max(0, floatval($_POST['ingredient_stock'] ?? 0));

    // ✅ Bawal ang walang pangalan
    if ($id > 0 && $name !== '') {
        $stmt = $conn->prepare("UPDATE ingredients SET name = ?, unit = ?, ingredient_type = ?, ingredient_category = ?, stock = ? WHERE id = ?");
        if ($stmt) {
            $stmt->bind_param("ssssdi", $name, $unit, $type, $category, $stock, $id);
            $stmt->execute();
            $stmt->close();

            // ✅ Na-restock / nabago ang stock o unit: i-refresh ang availability ng mga product na gumagamit nito
            refresh_availability_for_ingredient($conn, $id);
        }
    }
    header("Location: inventory.php?tab=" . tab_for_type($type));
    exit;
}

// HANDLE ARCHIVE INGREDIENT (dating Delete) -> mapupunta sa admin_archive.php, puwedeng i-restore
if (isset($_POST['delete_ingredient'])) {
    $res = archive_entity($conn, 'ingredient', intval($_POST['ingredient_id'] ?? 0), $_SESSION['username'] ?? 'Admin');
    echo $res['ok'] ? "success" : "error:" . $res['error'];
    exit;
}

// Tabs: drinks / food / materials  (ang lumang "ingredients" ay napupunta sa drinks)
$tab = $_GET['tab'] ?? 'drinks';
if (!in_array($tab, ['drinks', 'food', 'materials'], true)) $tab = 'drinks';

// Sorting (ang stock sort ay base sa grams/ml para tama kahit magkaiba ang unit)
$sort = $_GET['sort'] ?? 'name_asc';
$stock_base_expr = "(stock * CASE WHEN unit IN ('kilos','kilo','kg','liters','liter','l') THEN 1000 WHEN unit = 'ounces' THEN 28.3495 WHEN unit = 'milligrams' THEN 0.001 WHEN unit = 'cups' THEN 240 WHEN unit = 'teaspoons' THEN 5 ELSE 1 END)";
$order_by = "name ASC";
if ($sort == 'name_desc') $order_by = "name DESC";
if ($sort == 'stock_asc') $order_by = "$stock_base_expr ASC";
if ($sort == 'stock_desc') $order_by = "$stock_base_expr DESC";

// Hatiin sa Drinks, Food at Materials
$drink_rows = [];
$food_rows = [];
$material_rows = [];
$res = $conn->query("SELECT * FROM ingredients ORDER BY $order_by");
if ($res) {
    while ($r = $res->fetch_assoc()) {
        $t = $r['ingredient_type'] ?? 'Material';
        if ($t === 'Material') $material_rows[] = $r;
        elseif ($t === 'Food') $food_rows[] = $r;
        else $drink_rows[] = $r;
    }
}

// Common computations para sa isang row
function inv_row_info($conn, $row) {
    $stock = floatval($row['stock']);
    $stock_base = to_base($stock, $row['unit']);

    if ($stock_base <= 0) {
        $status_class = 'badge-out'; $status_text = 'Out of Stock';
    } elseif ($stock_base <= low_stock_threshold($row['unit'])) {
        $status_class = 'badge-low'; $status_text = 'Low Stock';
    } else {
        $status_class = 'badge-good'; $status_text = 'Good';
    }

    // ✅ Pinakamaliit na recipe amount sa BASE unit (kino-convert na ang unit ng recipe)
    $ing_id = intval($row['id']);
    $min_amount = min_recipe_amount_base($conn, $ing_id);

    $max_servings = "N/A";
    if ($min_amount > 0) {
        $max_servings = max(0, floor($stock_base / $min_amount)) . " servings";
    }

    return [$stock, $status_class, $status_text, $max_servings];
}

// Isang table para sa lahat ng tab. $mode = 'drink' | 'food' | 'material'
function render_inv_table($conn, $rows, $mode, $canEdit) {
    $labels = ['drink' => 'Ingredient', 'food' => 'Food Ingredient', 'material' => 'Material'];
    $cols = (($mode === 'drink') ? 7 : 6) - ($canEdit ? 0 : 1);
    $emptyText = ['drink' => 'No drink ingredients yet.', 'food' => 'No food ingredients yet.', 'material' => 'No materials yet.'][$mode];
    ?>
    <div class="card">
        <table class="data-table inv-table" data-mode="<?= $mode ?>">
            <thead>
                <tr>
                    <th><?= $labels[$mode] ?></th>
                    <?php if ($mode === 'drink'): ?><th>Category</th><?php endif; ?>
                    <th class="num">Current Stock</th>
                    <th>Unit</th>
                    <th>Status</th>
                    <th>Max Servings (Estimates)</th>
                    <?php if ($canEdit): ?><th>Action</th><?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $row):
                    list($stock, $status_class, $status_text, $max_servings) = inv_row_info($conn, $row);
                    $cat = $row['ingredient_category'] ?? '';
                ?>
                <tr class="inv-row" data-name="<?= htmlspecialchars(strtolower($row['name'])) ?>" data-cat="<?= htmlspecialchars($cat) ?>">
                    <td><strong><?= htmlspecialchars($row['name']) ?></strong></td>
                    <?php if ($mode === 'drink'): ?>
                    <td>
                        <?php if ($cat !== ''): ?>
                            <span class="badge-cat"><?= htmlspecialchars($cat) ?></span>
                        <?php else: ?>
                            <span class="badge-warn" title="Hindi lalabas sa Build Your Own hangga't walang category">Set category</span>
                        <?php endif; ?>
                    </td>
                    <?php endif; ?>
                    <td class="num"><?= format_stock($stock, $row['unit']) ?></td>
                    <td><?= htmlspecialchars($row['unit']) ?></td>
                    <td><span class="<?= $status_class ?>"><?= $status_text ?></span></td>
                    <td><span class="servings"><?= $max_servings ?></span></td>
                    <?php if ($canEdit): ?>
                    <td class="actions-cell">
                        <button onclick="openEditModal(<?= htmlspecialchars(json_encode($row), ENT_QUOTES) ?>)" class="icon-btn edit" title="Edit"><i class='bx bx-edit'></i></button>
                        <button onclick="confirmDeleteIngredient(<?= intval($row['id']) ?>)" class="icon-btn del" title="Archive"><i class='bx bx-archive'></i></button>
                    </td>
                    <?php endif; ?>
                </tr>
                <?php endforeach; ?>
                <tr class="empty-row" style="<?= empty($rows) ? '' : 'display:none;' ?>">
                    <td colspan="<?= $cols ?>" style="text-align:center; color:#999;" data-default="<?= htmlspecialchars($emptyText) ?>"><?= htmlspecialchars($emptyText) ?></td>
                </tr>
            </tbody>
        </table>
    </div>
    <?php
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Inventory - Kylyn Café</title>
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
        .inv-header { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; }
        .btn-add { background: #CEB180; color: #fff; padding: 10px 20px; border-radius: 8px; text-decoration: none; font-weight: 600; display: inline-flex; align-items: center; gap: 5px; border: none; cursor: pointer; font-family: inherit; font-size: 14px; }
        .btn-add:hover { background: #b89d6f; }

        .badge-good { background: #e8f8f5; color: #00b894; padding: 4px 10px; border-radius: 20px; font-size: 11px; font-weight: 700; white-space: nowrap; }
        .badge-low { background: #ffeaa7; color: #d63031; padding: 4px 10px; border-radius: 20px; font-size: 11px; font-weight: 700; white-space: nowrap; }
        .badge-out { background: #ff7675; color: #fff; padding: 4px 10px; border-radius: 20px; font-size: 11px; font-weight: 700; white-space: nowrap; }
        .badge-cat { background: #f1e9db; color: #8a6d3b; padding: 4px 10px; border-radius: 20px; font-size: 11px; font-weight: 700; white-space: nowrap; }
        .badge-warn { background: #fff3cd; color: #b26a00; padding: 4px 10px; border-radius: 20px; font-size: 11px; font-weight: 700; white-space: nowrap; }
        .servings { font-size: 12px; color: #0984e3; font-weight: 600; white-space: nowrap; }

        .icon-btn { background: none; border: none; cursor: pointer; padding: 2px; }
        .icon-btn i { font-size: 20px; }
        .icon-btn.edit { color: #0984e3; margin-right: 8px; }
        .icon-btn.del { color: #e67e22; }
        .actions-cell { white-space: nowrap; }

        /* TABS */
        .tabs-container { display: flex; gap: 10px; margin-bottom: 20px; overflow-x: auto; padding-bottom: 5px; -webkit-overflow-scrolling: touch; }
        .tab-btn { padding: 10px 22px; background: #fff; border: 1px solid #ddd; border-radius: 30px; cursor: pointer; font-weight: 600; color: #666; transition: 0.3s; white-space: nowrap; display: inline-flex; align-items: center; gap: 6px; font-family: inherit; font-size: 14px; }
        .tab-btn:hover { background: #f5efe2; }
        .tab-btn.active { background: #CEB180; color: #fff; border-color: #CEB180; box-shadow: 0 4px 10px rgba(206, 177, 128, 0.3); }
        .tab-btn .count { background: rgba(0,0,0,0.08); border-radius: 20px; padding: 1px 8px; font-size: 11px; }
        .tab-btn.active .count { background: rgba(255,255,255,0.3); }
        .tab-content { display: none; }
        .tab-content.active { display: block; animation: fadeIn 0.3s ease; }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(5px); } to { opacity: 1; transform: translateY(0); } }

        /* TOOLBAR: search + filter + sort */
        .toolbar { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; margin-bottom: 15px; }
        .search-box { position: relative; flex: 1 1 240px; min-width: 0; }
        .search-box i { position: absolute; left: 12px; top: 50%; transform: translateY(-50%); color: #999; font-size: 18px; pointer-events: none; }
        .search-box input { width: 100%; padding: 10px 36px 10px 38px; border: 1px solid #ddd; border-radius: 8px; font-family: inherit; font-size: 14px; outline: none; box-sizing: border-box; background: #fff; transition: 0.3s; }
        .search-box input:focus { border-color: #CEB180; box-shadow: 0 0 0 3px rgba(206,177,128,0.15); }
        .search-clear { position: absolute; right: 8px; top: 50%; transform: translateY(-50%); background: none; border: none; cursor: pointer; color: #999; font-size: 18px; display: none; padding: 2px; }
        .toolbar select { padding: 10px; border: 1px solid #ddd; border-radius: 8px; font-family: inherit; font-size: 13px; background: #fff; outline: none; }
        .toolbar select:focus { border-color: #CEB180; }
        .sort-form { display: flex; gap: 6px; align-items: center; margin: 0; }
        .sort-form label { font-size: 13px; font-weight: 600; color: #555; white-space: nowrap; }

        .card { overflow-x: auto; }
        .inv-table { min-width: 640px; }
        .num { text-align: right !important; font-variant-numeric: tabular-nums; font-feature-settings: "tnum" 1; white-space: nowrap; }
        .num + th, .num + td { padding-left: 28px; }

        /* MODALS */
        .modal-overlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); z-index: 3000; align-items: center; justify-content: center; backdrop-filter: blur(4px); }
        .modal-box { background: #fff; padding: 30px; border-radius: 14px; width: 420px; max-width: 92%; max-height: 92vh; overflow-y: auto; box-shadow: 0 20px 50px rgba(0,0,0,0.2); animation: popIn 0.25s ease; box-sizing: border-box; }
        @keyframes popIn { from { transform: scale(0.92); opacity: 0; } to { transform: scale(1); opacity: 1; } }
        .modal-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
        .modal-header h2 { font-size: 20px; color: #161515; margin: 0; }
        .modal-close { background: #f5f5f5; border: none; width: 34px; height: 34px; border-radius: 50%; cursor: pointer; font-size: 20px; display: flex; align-items: center; justify-content: center; transition: 0.3s; color: #666; }
        .modal-close:hover { background: #e74c3c; color: #fff; }

        .form-group { margin-bottom: 15px; }
        .form-group label { font-size: 13px; color: #666; display: block; margin-bottom: 6px; font-weight: 600; }
        .form-group input, .form-group select { width: 100%; padding: 11px 13px; border: 1px solid #ddd; border-radius: 8px; font-family: inherit; font-size: 14px; outline: none; transition: 0.3s; box-sizing: border-box; }
        .form-group input:focus, .form-group select:focus { border-color: #CEB180; box-shadow: 0 0 0 3px rgba(206,177,128,0.15); }
        .form-hint { font-size: 11px; color: #999; margin-top: 5px; display: block; }
        .req { color: #e74c3c; font-weight: 700; margin-left: 2px; }

        .modal-actions { display: flex; gap: 10px; justify-content: flex-end; margin-top: 25px; }
        .modal-actions button { padding: 11px 22px; border-radius: 8px; border: none; cursor: pointer; font-weight: 600; font-size: 14px; transition: 0.3s; font-family: inherit; }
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
        .mobile-header .logo { color: rgb(255, 250, 160); font-size: 20px; font-weight: 700; display: flex; align-items: center; gap: 10px; text-decoration: none; }
        .mobile-header .logo span { color: #CEB180; }
        .mobile-header .logo { margin-right: 110px; }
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
            .inv-header { width: 100%; }
            .inv-header .btn-add { flex: 1 1 auto; justify-content: center; padding: 10px 14px; font-size: 13px; }

            .card { padding: 12px !important; min-width: 0; }
            .toolbar { flex-direction: column; align-items: stretch; }
            .search-box { flex: 1 1 auto; }
            .toolbar select, .sort-form select { width: 100%; }
            .sort-form { width: 100%; }
            .sort-form select { flex: 1; }

            .modal-box { padding: 20px; }
            .modal-actions button { flex: 1; }
        }
        /* ===== PAGINATION ===== */
        .pager { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-top: 15px; position: sticky; left: 0; }
        .pager-info { font-size: 12px; color: #888; }
        .pager-btns { display: flex; gap: 5px; flex-wrap: wrap; }
        .pager-btns button { min-width: 34px; height: 34px; padding: 0 10px; border: 1px solid #ddd; background: #fff; color: #666; border-radius: 8px; cursor: pointer; font-family: inherit; font-size: 13px; font-weight: 600; transition: 0.2s; }
        .pager-btns button:hover:not(:disabled):not(.active) { background: #f5efe2; }
        .pager-btns button.active { background: #CEB180; border-color: #CEB180; color: #fff; }
        .pager-btns button:disabled { opacity: 0.4; cursor: default; }
        .pager-dots { align-self: center; color: #999; padding: 0 3px; }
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
        <header class="topbar">
            <div class="topbar-left">
                <h1>Inventory Management</h1>
                <p><?= $isAdmin ? 'Monitor your stocks and recipes' : 'View current stock levels (view only)' ?></p>
            </div>
            <div class="inv-header">
                <?php if ($isAdmin): ?>
                <button onclick="openAddModal()" class="btn-add"><i class='bx bx-plus'></i> Add BOM</button>
                <a href="manage_recipe.php" class="btn-add" style="background: #0984e3;"><i class='bx bx-link'></i> Manage Recipe</a>
                <?php endif; ?>
                <a href="walk_in.php" class="btn-add" style="background: #6c5ce7;"><i class='bx bx-store-alt'></i> Walk-In Inventory</a>
            </div>
        </header>

        <div class="tabs-container">
            <button type="button" class="tab-btn <?= $tab === 'drinks' ? 'active' : '' ?>" onclick="openInvTab(event, 'drinks')">
                <i class='bx bx-coffee-togo'></i> Drinks <span class="count"><?= count($drink_rows) ?></span>
            </button>
            <button type="button" class="tab-btn <?= $tab === 'food' ? 'active' : '' ?>" onclick="openInvTab(event, 'food')">
                <i class='bx bx-bowl-hot'></i> Food <span class="count"><?= count($food_rows) ?></span>
            </button>
            <button type="button" class="tab-btn <?= $tab === 'materials' ? 'active' : '' ?>" onclick="openInvTab(event, 'materials')">
                <i class='bx bx-package'></i> Materials <span class="count"><?= count($material_rows) ?></span>
            </button>
        </div>

        <!-- SEARCH + CATEGORY FILTER + SORT -->
        <div class="toolbar">
            <div class="search-box">
                <i class='bx bx-search'></i>
                <input type="text" id="invSearch" placeholder="Search in this tab..." autocomplete="off" oninput="applyFilters(true)">
                <button type="button" class="search-clear" id="searchClear" onclick="clearSearch()" aria-label="Clear search"><i class='bx bx-x'></i></button>
            </div>

            <select id="catFilter" onchange="applyFilters(true)" title="Filter by category">
                <option value="">All Categories</option>
                <?php foreach ($drink_categories as $c): ?>
                    <option value="<?= htmlspecialchars($c) ?>"><?= htmlspecialchars($c) ?></option>
                <?php endforeach; ?>
                <option value="__none">No Category</option>
            </select>

            <form method="GET" class="sort-form">
                <input type="hidden" name="tab" id="sortTabInput" value="<?= htmlspecialchars($tab) ?>">
                <label for="sortSelect">Sort by:</label>
                <select name="sort" id="sortSelect" onchange="this.form.submit()">
                    <option value="name_asc" <?= $sort == 'name_asc' ? 'selected' : '' ?>>Name (A-Z)</option>
                    <option value="name_desc" <?= $sort == 'name_desc' ? 'selected' : '' ?>>Name (Z-A)</option>
                    <option value="stock_asc" <?= $sort == 'stock_asc' ? 'selected' : '' ?>>Stock (Low to High)</option>
                    <option value="stock_desc" <?= $sort == 'stock_desc' ? 'selected' : '' ?>>Stock (High to Low)</option>
                </select>
            </form>
        </div>

        <div id="tab-drinks" class="tab-content <?= $tab === 'drinks' ? 'active' : '' ?>">
            <?php render_inv_table($conn, $drink_rows, 'drink', $isAdmin); ?>
        </div>

        <div id="tab-food" class="tab-content <?= $tab === 'food' ? 'active' : '' ?>">
            <?php render_inv_table($conn, $food_rows, 'food', $isAdmin); ?>
        </div>

        <div id="tab-materials" class="tab-content <?= $tab === 'materials' ? 'active' : '' ?>">
            <?php render_inv_table($conn, $material_rows, 'material', $isAdmin); ?>
        </div>
    </main>

    <?php if ($isAdmin): ?>
    <!-- ADD INGREDIENT / MATERIAL MODAL -->
    <div id="addModal" class="modal-overlay">
        <div class="modal-box">
            <div class="modal-header">
                <h2>Add New Item</h2>
                <button class="modal-close" onclick="closeAddModal()"><i class='bx bx-x'></i></button>
            </div>
            <form method="POST">
                <div class="form-group">
                    <label>Name <span class="req">*</span></label>
                    <input type="text" name="ingredient_name" placeholder="e.g. Matcha Powder, Small Cup" required>
                </div>

                <div class="form-group">
                    <label>Kind <span class="req">*</span></label>
                    <select name="ingredient_kind" id="add_kind" onchange="syncKindFields('add')" required>
                        <option value="Ingredient">Ingredient (Powder, Syrup, Base, Add-ons, Food...)</option>
                        <option value="Material">Material (Cups, Lids, Straws...)</option>
                    </select>
                </div>

                <div class="form-group" id="add_usedfor_wrap">
                    <label>Used For</label>
                    <select name="ingredient_used_for" id="add_usedfor" onchange="syncKindFields('add')">
                        <option value="Drink">Drink</option>
                        <option value="Food">Food</option>
                    </select>
                </div>

                <div class="form-group" id="add_category_wrap">
                    <label>Drink Category <span class="req">*</span></label>
                    <select name="ingredient_category" id="add_category">
                        <option value="">-- Select Category --</option>
                        <option value="Base">Base (Coffee, Water, Tea)</option>
                        <option value="Powder">Powder / Flavor (Matcha, Dark Choco...)</option>
                        <option value="Syrup">Syrup (Fruit Tea Syrup...)</option>
                        <option value="Add-ons">Add-ons (Pearls, Cream Cheese, Jelly...)</option>
                    </select>
                    <span class="form-hint">Dito kukunin ng "Build Your Own" ang mga choices ng customer.</span>
                </div>

                <div class="form-group">
                    <label>Unit <span class="req">*</span></label>
                    <select name="ingredient_unit" required>
                        <option value="">-- Select Unit --</option>
                        <option value="grams">Grams (g)</option>
                        <option value="kilos">Kilos (kg)</option>
                        <option value="pcs">Pieces (pcs)</option>
                        <option value="cc">Cubic Centimeters (cc)</option>
                        <option value="ml">Milliliters (ml)</option>
                        <option value="liters">Liters (L)</option>
                        <option value="milligrams">Milligrams (mg)</option>
                        <option value="ounces">Ounces (oz)</option>
                        <option value="cups">Cups (cup)</option>
                        <option value="teaspoons">Teaspoons (tsp)</option>
                    </select>
                    <span class="form-hint">Auto-convert ang bawas. Hal. kilos ang stock pero 10g ang gamit, 0.01 kilos lang ang mababawas.</span>
                </div>
                <div class="form-group">
                    <label>Initial Stock <span class="req">*</span></label>
                    <input type="number" step="any" min="0" name="ingredient_stock" placeholder="e.g. 1000" required>
                </div>
                <div class="modal-actions">
                    <button type="button" class="btn-cancel" onclick="closeAddModal()">Cancel</button>
                    <button type="submit" name="add_ingredient" class="btn-save">Save</button>
                </div>
            </form>
        </div>
    </div>

    <!-- EDIT MODAL -->
    <div id="editModal" class="modal-overlay">
        <div class="modal-box">
            <div class="modal-header">
                <h2>Edit Item</h2>
                <button class="modal-close" onclick="closeEditModal()"><i class='bx bx-x'></i></button>
            </div>
            <form method="POST">
                <input type="hidden" name="ingredient_id" id="edit_id">
                <div class="form-group">
                    <label>Name <span class="req">*</span></label>
                    <input type="text" name="ingredient_name" id="edit_name" required>
                </div>

                <div class="form-group">
                    <label>Kind <span class="req">*</span></label>
                    <select name="ingredient_kind" id="edit_kind" onchange="syncKindFields('edit')" required>
                        <option value="Ingredient">Ingredient (Powder, Syrup, Base, Add-ons, Food...)</option>
                        <option value="Material">Material (Cups, Lids, Straws...)</option>
                    </select>
                </div>

                <div class="form-group" id="edit_usedfor_wrap">
                    <label>Used For</label>
                    <select name="ingredient_used_for" id="edit_usedfor" onchange="syncKindFields('edit')">
                        <option value="Drink">Drink</option>
                        <option value="Food">Food</option>
                    </select>
                </div>

                <div class="form-group" id="edit_category_wrap">
                    <label>Drink Category <span class="req">*</span></label>
                    <select name="ingredient_category" id="edit_category">
                        <option value="">-- Select Category --</option>
                        <option value="Base">Base (Coffee, Water, Tea)</option>
                        <option value="Powder">Powder / Flavor (Matcha, Dark Choco...)</option>
                        <option value="Syrup">Syrup (Fruit Tea Syrup...)</option>
                        <option value="Add-ons">Add-ons (Pearls, Cream Cheese, Jelly...)</option>
                    </select>
                </div>

                <div class="form-group">
                    <label>Unit <span class="req">*</span></label>
                    <select name="ingredient_unit" id="edit_unit" required>
                        <option value="grams">Grams (g)</option>
                        <option value="kilos">Kilos (kg)</option>
                        <option value="pcs">Pieces (pcs)</option>
                        <option value="cc">Cubic Centimeters (cc)</option>
                        <option value="ml">Milliliters (ml)</option>
                        <option value="liters">Liters (L)</option>
                        <option value="milligrams">Milligrams (mg)</option>
                        <option value="ounces">Ounces (oz)</option>
                        <option value="cups">Cups (cup)</option>
                        <option value="teaspoons">Teaspoons (tsp)</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>Current Stock <span class="req">*</span></label>
                    <input type="number" step="any" min="0" name="ingredient_stock" id="edit_stock" required>
                    <span class="form-hint">Nasa unit na napili sa itaas (hal. kilos).</span>
                </div>
                <div class="modal-actions">
                    <button type="button" class="btn-cancel" onclick="closeEditModal()">Cancel</button>
                    <button type="submit" name="edit_ingredient" class="btn-save">Update</button>
                </div>
            </form>
        </div>
    </div>

    <?php endif; ?>

    <script src="notification.js"></script>
    <script>
        let currentTab = <?= json_encode($tab) ?>;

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

        // ===== PAGINATION (10 bawat page) =====
        // rows = mga row na pasok sa search / filter; reset = bumalik sa page 1
        function paginate(table, rows, key, reset) {
            const PER_PAGE = 10;
            let pager = table.nextElementSibling;
            if (!pager || !pager.classList.contains('pager')) {
                pager = document.createElement('div');
                pager.className = 'pager';
                table.after(pager);
            }
            let page = 1;
            try { if (!reset) page = parseInt(sessionStorage.getItem(key), 10) || 1; } catch (e) {}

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
                const total = Math.max(1, Math.ceil(rows.length / PER_PAGE));
                page = Math.min(Math.max(p, 1), total);
                try { sessionStorage.setItem(key, page); } catch (e) {}

                const start = (page - 1) * PER_PAGE;
                const end = Math.min(start + PER_PAGE, rows.length);
                rows.forEach((r, i) => r.style.display = (i >= start && i < end) ? '' : 'none');

                // Walang pager kung 10 pababa lang
                pager.style.display = rows.length > PER_PAGE ? '' : 'none';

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

        // ===== TABS =====
        function openInvTab(evt, name) {
            currentTab = name;
            document.querySelectorAll('.tab-content').forEach(t => t.classList.remove('active'));
            document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
            document.getElementById('tab-' + name).classList.add('active');
            evt.currentTarget.classList.add('active');
            document.getElementById('sortTabInput').value = name;
            applyFilters();
        }

        // ===== SEARCH + CATEGORY FILTER =====
        function applyFilters(reset) {
            const input = document.getElementById('invSearch');
            const q = input.value.trim().toLowerCase();
            const catSel = document.getElementById('catFilter');
            const cat = catSel.value;

            // Category filter ay para sa Drinks tab lang
            catSel.style.display = (currentTab === 'drinks') ? '' : 'none';
            document.getElementById('searchClear').style.display = q ? 'block' : 'none';

            const pane = document.getElementById('tab-' + currentTab);
            const rows = pane.querySelectorAll('tr.inv-row');
            const matched = [];

            rows.forEach(tr => {
                const matchText = !q || tr.dataset.name.includes(q) || (tr.dataset.cat || '').toLowerCase().includes(q);
                let matchCat = true;
                if (currentTab === 'drinks' && cat) {
                    matchCat = (cat === '__none') ? (tr.dataset.cat === '') : (tr.dataset.cat === cat);
                }
                const show = matchText && matchCat;
                tr.style.display = show ? '' : 'none';
                if (show) matched.push(tr);
            });
            paginate(pane.querySelector('.inv-table'), matched, 'invPage-' + currentTab, reset === true);
            const visible = matched.length;

            const empty = pane.querySelector('tr.empty-row');
            const emptyCell = empty.querySelector('td');
            if (visible === 0) {
                emptyCell.textContent = rows.length === 0 ? emptyCell.dataset.default : 'No items match your search.';
                empty.style.display = '';
            } else {
                empty.style.display = 'none';
            }
        }
        function clearSearch() {
            document.getElementById('invSearch').value = '';
            applyFilters(true);
            document.getElementById('invSearch').focus();
        }

        // ===== KIND / USED FOR / CATEGORY =====
        // Material -> walang ibang tanong | Ingredient -> Used For | Ingredient + Drink -> Category
        function syncKindFields(prefix) {
            const kindEl = document.getElementById(prefix + '_kind');
            if (!kindEl) return;   // walang modal sa employee (view only)
            const kind = kindEl.value;
            const usedFor = document.getElementById(prefix + '_usedfor').value;
            const usedForWrap = document.getElementById(prefix + '_usedfor_wrap');
            const catWrap = document.getElementById(prefix + '_category_wrap');
            const catSelect = document.getElementById(prefix + '_category');

            const showUsedFor = kind === 'Ingredient';
            const showCategory = showUsedFor && usedFor === 'Drink';

            usedForWrap.style.display = showUsedFor ? 'block' : 'none';
            catWrap.style.display = showCategory ? 'block' : 'none';
            catSelect.required = showCategory;
            if (!showCategory) catSelect.value = '';
        }

        // ===== ADD ===== (nakaset na agad ayon sa tab na kinaroroonan)
        function openAddModal() {
            document.getElementById('add_kind').value = (currentTab === 'materials') ? 'Material' : 'Ingredient';
            document.getElementById('add_usedfor').value = (currentTab === 'food') ? 'Food' : 'Drink';
            document.getElementById('add_category').value = '';
            syncKindFields('add');
            document.getElementById('addModal').style.display = 'flex';
        }
        function closeAddModal() { document.getElementById('addModal').style.display = 'none'; }

        // ===== EDIT =====
        function openEditModal(data) {
            const type = data.ingredient_type || 'Material';
            document.getElementById('edit_id').value = data.id;
            document.getElementById('edit_name').value = data.name;
            document.getElementById('edit_unit').value = data.unit;
            document.getElementById('edit_stock').value = data.stock;

            document.getElementById('edit_kind').value = (type === 'Material') ? 'Material' : 'Ingredient';
            document.getElementById('edit_usedfor').value = (type === 'Food') ? 'Food' : 'Drink';
            syncKindFields('edit');
            document.getElementById('edit_category').value = data.ingredient_category || '';

            document.getElementById('editModal').style.display = 'flex';
        }
        function closeEditModal() { document.getElementById('editModal').style.display = 'none'; }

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

        function confirmDeleteIngredient(id) {
            notify('warning', 'Archive Item', 'Move this item to the Archive? It will no longer show in Inventory. You can restore it anytime from the Archive page.', {
                buttons: [
                    { text: 'Cancel', type: 'secondary', action: 'close' },
                    { text: 'Yes, Archive', type: 'primary', action: () => {
                        const fd = new FormData();
                        fd.append('delete_ingredient', '1');
                        fd.append('ingredient_id', id);
                        fetch('inventory.php', { method: 'POST', body: fd })
                            .then(res => res.text())
                            .then(data => handleArchiveResponse(data, 'May error sa pag-archive ng item.'))
                            .catch(() => notify('error', 'Network Error', 'Hindi ma-reach ang server. Subukan ulit.'));
                    }}
                ]
            });
        }

        const _addM = document.getElementById('addModal');
        if (_addM) _addM.addEventListener('click', function(e) { if (e.target === this) closeAddModal(); });
        const _editM = document.getElementById('editModal');
        if (_editM) _editM.addEventListener('click', function(e) { if (e.target === this) closeEditModal(); });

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

        syncKindFields('add');
        syncKindFields('edit');
        applyFilters();
    </script>
</body>
</html>