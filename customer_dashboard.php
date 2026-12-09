<?php
session_start();
include 'db_connect.php';
require_once 'inventory_helper.php';
ensure_inventory_schema($conn);

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'customer') {
    header("Location: login.html");
    exit;
}

$username = $_SESSION['username'] ?? 'Customer';
$address  = $_SESSION['address'] ?? 'N/A';
$user_id  = (int)($_SESSION['user_id'] ?? 0);

// Count unread messages
$unreadQuery = $conn->query("SELECT COUNT(*) as total FROM messages WHERE receiver_id = $user_id AND is_read = 0");
$unreadCount = $unreadQuery->fetch_assoc()['total'] ?? 0;

// Count wishlist items
$wishQuery = $conn->query("SELECT COUNT(*) as total FROM wishlists WHERE user_id = $user_id");
$wishlistCount = $wishQuery->fetch_assoc()['total'] ?? 0;

// Categories
$categories = [];
$catQuery = $conn->query("SELECT id, name, icon FROM categories ORDER BY name ASC");
if ($catQuery && $catQuery->num_rows > 0) {
    while ($row = $catQuery->fetch_assoc()) {
        $categories[] = $row;
    }
}

// Build Your Own: prices and limits (from inventory_helper.php)
$drinkCfg = custom_drink_config();

// Drink ingredients, grouped into Base / Powder / Syrup (based on the category set by the admin in Inventory)
$drinkIngredients = ['Base' => [], 'Powder' => [], 'Syrup' => []];
$ingQuery = $conn->query("SELECT id, name, unit, stock, ingredient_type, ingredient_category FROM ingredients ORDER BY name ASC");
if ($ingQuery && $ingQuery->num_rows > 0) {
    while ($row = $ingQuery->fetch_assoc()) {
        $stock_base = max(0, to_base($row['stock'], $row['unit']));
        $cat = $row['ingredient_category'] ?? '';

        if ($row['ingredient_type'] === 'Drink' && isset($drinkIngredients[$cat])) {
            $drinkIngredients[$cat][] = [
                'id'    => (int)$row['id'],
                'name'  => $row['name'],
                'stock' => round($stock_base, 2)   // in g / ml / cc
            ];
        }
    }
}

// Add-ons (from Admin > Manage Products > Add-ons, priced separately). Food / Snack add-ons are excluded.
$drinkAddons = [];
$addonQuery = $conn->query("SELECT a.id, a.name, a.price, c.name AS cat_name FROM addons a LEFT JOIN categories c ON a.category_id = c.id ORDER BY a.name ASC");
if ($addonQuery && $addonQuery->num_rows > 0) {
    while ($row = $addonQuery->fetch_assoc()) {
        if (!empty($row['cat_name']) && preg_match('/food|snack/i', $row['cat_name'])) continue;
        $drinkAddons[] = [
            'id'    => (int)$row['id'],
            'name'  => $row['name'],
            'price' => (float)$row['price']
        ];
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Customer Home - Kylyn Café</title>
    <link href='https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css' rel='stylesheet'>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="notification.css">
    <style>
        @import url('https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700&display=swap');
        :root { --main-color: #CEB180; --yellow: yellow; --dark: #161515; --bg: #f5f5f5; --text: #333; }
        * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Outfit', sans-serif; outline: none; border: none; text-decoration: none; transition: .2s linear; }
        html { font-size: 62.5%; scroll-behavior: smooth; scroll-padding-top: 6rem; }
        body { background: var(--bg); color: var(--text); }
        section { padding: 2rem 9%; }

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

        .welcome-banner { display: flex; align-items: center; justify-content: space-between; padding: 4rem 9%; background: #fff; min-height: 50vh; gap: 2rem; margin-top: 2rem; }
        .welcome-content { flex: 1; max-width: 60rem; }
        .welcome-content h1 { font-size: 4.5rem; color: var(--text); margin-bottom: 1.5rem; line-height: 1.2; }
        .welcome-content h1 span { color: var(--main-color); }
        .welcome-content p { font-size: 1.8rem; color: #666; margin-bottom: 2rem; line-height: 1.6; }
        .btn-primary { display: inline-block; padding: 1.2rem 3.5rem; background: var(--dark); color: #fff; border-radius: 5rem; font-size: 1.7rem; font-weight: 600; cursor: pointer; }
        .btn-primary:hover { background: var(--yellow); color: var(--dark); }
        .welcome-image { flex: 1; display: flex; justify-content: flex-end; }
        .welcome-image img { max-width: 100%; height: auto; max-height: 400px; }

        /* ===== TOP SELLERS ===== */
        .top-sellers { padding: 4rem 9%; background: #fff7fb; text-align: center; }
        .top-sellers h2 { font-size: 3.5rem; color: var(--text); }
        .top-sellers h2 span { color: #a39a14; }
        .ts-sub { font-size: 1.4rem; color: #999; margin-bottom: 3rem; }
        .ts-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 280px)); gap: 2rem; justify-content: center; }
        .ts-card { position: relative; background: #fff; border-radius: 1.5rem; padding: 1rem 1rem 1.5rem; border: .5rem solid #e6e6e6; box-shadow: 0 .5rem 1.5rem rgba(0,0,0,.08); display: flex; flex-direction: column; align-items: center; }
        .ts-card.first { border-color: var(--main-color); }
        .ts-card:hover { transform: translateY(-5px); }
        .ts-rank { position: absolute; top: 1.5rem; right: 1.5rem; z-index: 2; background: var(--text); color: #fff; font-size: 1.2rem; font-weight: 700; padding: .3rem 1.2rem; border-radius: 5rem; box-shadow: 0 .3rem .8rem rgba(0,0,0,.25); }
        .ts-card.first .ts-rank { background: var(--main-color); }
        .ts-discount { position: absolute; top: 1.5rem; left: 1.5rem; z-index: 2; background: #e74c3c; color: #fff; font-size: 1.2rem; font-weight: 700; padding: .3rem 1rem; border-radius: 5rem; }
        .ts-card img { width: 100%; height: 22rem; object-fit: contain; }
        .ts-card h3 { font-size: 2rem; margin-top: 1rem; }
        .ts-price { font-size: 1.8rem; font-weight: 700; margin: .5rem 0 1rem; }
        .ts-price s { font-size: 1.3rem; font-weight: 500; color: #aaa; margin-left: .4rem; }
        .ts-add { display: inline-flex; align-items: center; justify-content: center; gap: .6rem; margin-top: auto; padding: 1rem 2.4rem; background: var(--main-color); color: #fff; border-radius: 5rem; font-size: 1.5rem; font-weight: 600; cursor: pointer; }
        .ts-add:hover { background: #b89d6f; transform: translateY(-2px); }
        .ts-toast { position: fixed; left: 50%; bottom: 3rem; z-index: 10001; transform: translate(-50%, 2rem); background: var(--dark); color: var(--main-color); padding: 1.1rem 2.4rem; border-radius: 5rem; font-size: 1.5rem; font-weight: 600; box-shadow: 0 .8rem 2.4rem rgba(0,0,0,.35); opacity: 0; pointer-events: none; }
        .ts-toast.show { opacity: 1; transform: translate(-50%, 0); }

        .categories { padding: 4rem 9%; background: var(--bg); }
        .categories h2 { text-align: center; font-size: 3.5rem; color: var(--text); margin-bottom: 3rem; }
        .customize-btn-wrapper { text-align: center; margin-bottom: 4rem; }
        .customize-btn { display: inline-flex; align-items: center; gap: 1rem; padding: 1.5rem 4rem; background: var(--main-color); color: #fff; border-radius: 5rem; font-size: 1.8rem; font-weight: 600; cursor: pointer; box-shadow: 0 1rem 2rem rgba(206, 177, 128, 0.4); }
        .customize-btn:hover { background: #b89d6f; transform: translateY(-3px); }

        .category-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 2rem; justify-content: center; align-items: stretch; }
        .category-card { background: #fff; padding: 3rem 2rem; border-radius: 1.5rem; text-align: center; box-shadow: 0 0.5rem 1.5rem rgba(0,0,0,.08); text-decoration: none; color: var(--text); display: flex; flex-direction: column; align-items: center; justify-content: center; position: relative; }
        .category-card:hover { transform: translateY(-5px); box-shadow: 0 1rem 2rem rgba(206, 177, 128, 0.3); }
        .category-card i { font-size: 5rem; color: var(--main-color); margin-bottom: 1.5rem; }
        .category-card h3 { font-size: 2rem; font-weight: 600; }
        .category-card.promo-card { border: 2px solid #e74c3c; background: #fffdfd; }
        .category-card.promo-card i { color: #e74c3c; }
        .promo-badge-tag { position: absolute; top: -10px; right: -10px; background: #e74c3c; color: #fff; font-size: 1.2rem; padding: 3px 10px; border-radius: 10px; font-weight: 700; box-shadow: 0 4px 10px rgba(231, 76, 60, 0.4); }

        .modal-overlay { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(22, 21, 21, .75); backdrop-filter: blur(5px); display: flex; align-items: center; justify-content: center; z-index: 9999; opacity: 0; visibility: hidden; transition: .3s; }
        .modal-overlay.active { opacity: 1; visibility: visible; }
        .modal-box { background: #fff; width: 90%; max-width: 500px; border-radius: 2rem; padding: 3rem; border-top: .6rem solid var(--yellow); transform: scale(.9); transition: .3s; max-height: 90vh; overflow-y: auto; text-align: center; position: relative; }
        .modal-overlay.active .modal-box { transform: scale(1); }
        .modal-close-btn { position: absolute; top: 1.5rem; right: 1.8rem; font-size: 2.5rem; color: #bbb; cursor: pointer; background: none; z-index: 6; }
        .modal-close-btn:hover { color: #333; }
        .modal-icon-wrapper { display: flex; align-items: center; justify-content: center; width: 8rem; height: 8rem; margin: 0 auto 2rem; border-radius: 50%; background: #161515; color: #f39c12; font-size: 3.5rem; border: .3rem dashed #f39c12; }
        .modal-box h2 { font-size: 2.5rem; color: var(--text); margin-bottom: 1rem; font-weight: 700; }
        .modal-box p { font-size: 1.6rem; color: #777; margin-bottom: 2.5rem; line-height: 1.5; text-transform: none; }
        .modal-buttons { display: flex; gap: 1.2rem; flex-direction: column; }
        .modal-btn { display: block; width: 100%; padding: 1.3rem; border-radius: 5rem; font-size: 1.6rem; font-weight: 600; cursor: pointer; text-align: center; transition: 0.2s; }
        .btn-outline { background: transparent; border: 0.2rem solid var(--text); color: var(--text); }
        .btn-outline:hover { background: #f5f5f5; }
        .btn-dark { background: var(--text); color: #fff; border: 0.2rem solid var(--text); }
        .btn-dark:hover { background: #333; }

        /* ===== BUILD YOUR OWN DRINK ===== */
        .cz-modal { max-width: 640px; padding: 0 3rem 3rem; border-top: none; border-radius: 2.4rem; }
        .cz-header { position: sticky; top: 0; z-index: 4; background: #fff; margin: 0 -3rem 2rem; padding: 3rem 3rem 1.5rem; border-bottom: 1px solid #f0f0f0; text-align: center; }
        .cz-header::before { content: ""; position: absolute; top: 0; left: 0; right: 0; height: .6rem; background: linear-gradient(90deg, var(--main-color), #f5d98b); border-radius: 2.4rem 2.4rem 0 0; }
        .cz-header-icon { width: 6rem; height: 6rem; margin: 0 auto 1rem; border-radius: 50%; background: #f5efe2; color: var(--main-color); font-size: 3rem; display: flex; align-items: center; justify-content: center; }
        .cz-header h2 { font-size: 2.4rem; margin-bottom: .3rem; }
        .cz-header p { font-size: 1.4rem; margin: 0; color: #888; }

        .dz-section { text-align: left; margin-bottom: 1.8rem; background: #fdfaf5; border-radius: 1.6rem; padding: 1.6rem; }
        .dz-title { display: flex; align-items: center; gap: .8rem; font-size: 1.6rem; font-weight: 700; color: var(--dark); margin-bottom: 1rem; }
        .dz-title .num { width: 2.6rem; height: 2.6rem; border-radius: 50%; background: var(--main-color); color: #fff; font-size: 1.3rem; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
        .dz-title small { font-weight: 400; color: #999; font-size: 1.2rem; }
        .dz-name-input { width: 100%; padding: 1rem 1.5rem; border: 1px solid #ddd; border-radius: 0.8rem; font-size: 1.5rem; font-family: inherit; background: #fff; }
        .dz-name-input:focus { border-color: var(--main-color); }

        .dz-pills { display: flex; flex-wrap: wrap; gap: 1rem; }
        .dz-pill { flex: 1; min-width: 9rem; padding: 1.2rem 1rem; border: 1px solid #ddd; border-radius: 1.2rem; background: #fff; cursor: pointer; font-size: 1.5rem; font-weight: 600; color: var(--text); text-align: center; box-shadow: 0 .2rem .6rem rgba(0,0,0,.04); }
        .dz-pill small { display: block; font-weight: 500; font-size: 1.2rem; color: #999; margin-top: .3rem; }
        .dz-pill:hover:not(:disabled) { border-color: var(--main-color); transform: translateY(-2px); }
        .dz-pill.active { border: 2px solid var(--main-color); background: #f5efe2; box-shadow: 0 .4rem 1rem rgba(206,177,128,.35); }
        .dz-pill.active small { color: #8a6d3b; }
        .dz-pill:disabled { background: #f2f2f2; color: #aaa; cursor: not-allowed; box-shadow: none; }

        .dz-meter { font-size: 1.3rem; font-weight: 600; color: #777; background: #fff; border-radius: 5rem; padding: .5rem 1.2rem; display: inline-block; margin-bottom: 1rem; }
        .dz-meter.full { background: #fdecea; color: #e74c3c; }

        .dz-row { display: flex; align-items: center; justify-content: space-between; gap: 1rem; padding: 1rem 1.2rem; border: 1px solid #eee; border-radius: 1.2rem; margin-bottom: .8rem; background: #fff; }
        .dz-row.active { border-color: var(--main-color); background: #fffcf6; }
        .dz-row.out { background: #f6f6f6; color: #aaa; }
        .dz-row-name { font-size: 1.5rem; font-weight: 600; text-align: left; }
        .dz-row-name small { display: block; font-size: 1.1rem; font-weight: 500; color: #e74c3c; }
        .dz-stepper { display: flex; align-items: center; gap: .6rem; flex-shrink: 0; }
        .dz-stepper button { width: 3.2rem; height: 3.2rem; border-radius: 50%; border: 1px solid var(--main-color); background: #fff; color: var(--main-color); font-size: 1.8rem; font-weight: 700; cursor: pointer; line-height: 1; }
        .dz-stepper button:hover:not(:disabled) { background: var(--main-color); color: #fff; }
        .dz-stepper button:disabled { border-color: #ddd; color: #ccc; cursor: not-allowed; background: #fafafa; }
        .dz-stepper input { width: 5rem; padding: .6rem .4rem; border: 1px solid #ddd; border-radius: .8rem; text-align: center; font-size: 1.5rem; font-weight: 600; font-family: inherit; -moz-appearance: textfield; }
        .dz-stepper input::-webkit-outer-spin-button, .dz-stepper input::-webkit-inner-spin-button { -webkit-appearance: none; margin: 0; }
        .dz-stepper input:disabled { background: #f2f2f2; }
        .dz-unit { font-size: 1.3rem; color: #888; width: 2.2rem; text-align: left; }

        .dz-addon { display: flex; align-items: center; justify-content: space-between; padding: 1rem 1.2rem; border: 1px solid #ddd; border-radius: 1.2rem; margin-bottom: .8rem; cursor: pointer; font-size: 1.5rem; font-weight: 600; background: #fff; }
        .dz-addon:hover { border-color: var(--main-color); }
        .dz-addon.active { border-color: var(--main-color); background: #f5efe2; }
        .dz-addon small { color: var(--main-color); font-weight: 700; font-size: 1.3rem; }
        .dz-empty { font-size: 1.3rem; color: #999; text-align: left; }
        .dz-notice { font-size: 1.2rem; color: #b26a00; background: #fff3cd; border-radius: .8rem; padding: .8rem 1.2rem; margin-bottom: 1.5rem; text-align: left; }

        .dz-summary { position: sticky; bottom: -3rem; margin: 2rem -3rem -3rem; padding: 1.5rem 3rem; background: #fff; border-top: 1px solid #eee; display: flex; align-items: center; justify-content: space-between; gap: 1.5rem; text-align: left; z-index: 3; box-shadow: 0 -.6rem 1.5rem rgba(0,0,0,.06); border-radius: 0 0 2.4rem 2.4rem; }
        .dz-summary .price-label { font-size: 1.2rem; color: #999; }
        .dz-summary .price { font-size: 2.4rem; font-weight: 700; color: var(--main-color); line-height: 1.1; }
        .dz-summary .dz-add { flex: 1; max-width: 22rem; padding: 1.3rem; background: var(--main-color); color: #fff; border-radius: 5rem; font-size: 1.6rem; font-weight: 700; cursor: pointer; box-shadow: 0 .6rem 1.4rem rgba(206,177,128,.45); }
        .dz-summary .dz-add:hover { background: #b89d6f; transform: translateY(-2px); }

        footer.cust-footer { background: var(--dark); color: var(--main-color); text-align: center; padding: 2.5rem; font-size: 1.6rem; margin-top: 4rem; }

        @media (max-width: 991px) {
            html { font-size: 55%; }
            header.cust-header { padding: 2rem; }
            section { padding: 2rem; }
            .welcome-banner { padding: 2rem; }
            .top-sellers { padding: 4rem 2rem; }
        }
        @media (max-width: 768px) {
            header .fa-bars { display: block; }
            header .cust-nav { position: absolute; top: 100%; left: 0; right: 0; background: #333; border-top: .1rem solid rgba(255, 255, 255, 0.1); clip-path: polygon(0 0, 100% 0, 100% 0, 0 0); flex-direction: column; padding: 1rem; transition: clip-path 0.3s ease; }
            header #toggler:checked ~ .cust-nav { clip-path: polygon(0 0, 100% 0, 100% 100%, 0 100%); }
            header .cust-nav a { margin: 1.5rem; padding: 1.5rem; background: #141313; border: .1rem solid rgba(0, 0, 0, 0.1); display: block; text-align: center; width: 100%; justify-content: center; }
            .welcome-banner { flex-direction: column; text-align: center; }
            .welcome-image { justify-content: center; margin-top: 2rem; }
            .dz-row { flex-wrap: wrap; }
            .dz-summary { padding: 1.2rem 2rem; margin: 2rem -3rem -3rem; }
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
            <a href="customer_profile.php"><i class='bx bx-user'></i> Profile</a>
        </nav>

        <div class="cust-actions">
            <a href="customer_cart.php" class="cart-icon" id="cartBtn">
                <i class='bx bx-cart'></i>
                <span class="cart-badge" id="cartBadge">0</span>
            </a>
            <button class="logout-btn" onclick="openLogoutModal()" title="Logout">
                <i class='bx bx-exit'></i>
            </button>
        </div>
    </header>

    <section class="welcome-banner">
        <div class="welcome-content">
            <h1>Welcome back, <span><?= htmlspecialchars($username) ?>!</span></h1>
            <p>Craving something? Order your favorites now and we'll deliver to <strong><?= htmlspecialchars($address) ?></strong>.</p>
            <a href="menu.html" class="btn-primary">Browse Menu <i class='bx bx-left-arrow-alt'></i></a>
        </div>
        <div class="welcome-image">
            <img src="./Screenshot_20260304_232812_com_tayasui_sketches_MainActivity-removebg-preview.png" alt="Kylyn">
        </div>
    </section>

    <!-- TOP SELLERS (filled by customer_top_sellers.js) -->
    <section class="top-sellers" id="topSellers">
        <h2>Top <span>Sellers</span></h2>
        <p class="ts-sub">Best sellers of the past week</p>
        <div class="ts-grid" id="topSellersContainer">
            <p class="dz-empty" style="text-align:center; grid-column:1/-1;">Loading top sellers...</p>
        </div>
    </section>

    <section class="categories">
        <h2>What are you craving today?</h2>

        <div class="customize-btn-wrapper">
            <button onclick="openCustomize()" class="customize-btn">
                <i class='bx bx-slider-alt'></i> Customize Your Drink
            </button>
        </div>

        <div class="category-grid" id="categoryGrid">
            <?php if (!empty($categories)): ?>
                <?php foreach ($categories as $cat):
                    $iconClass = !empty($cat['icon']) ? $cat['icon'] : 'bx-category';
                ?>
                    <a href="menu.html?category=<?= urlencode($cat['name']) ?>" class="category-card">
                        <i class='bx <?= htmlspecialchars($iconClass) ?>'></i>
                        <h3><?= htmlspecialchars($cat['name']) ?></h3>
                    </a>
                <?php endforeach; ?>
            <?php endif; ?>

            <a href="menu.html?category=Promos" class="category-card promo-card">
                <span class="promo-badge-tag">HOT!</span>
                <i class='bx bx-purchase-tag-alt'></i>
                <h3 style="color: #e74c3c;">Promos</h3>
            </a>
        </div>
    </section>

    <footer class="cust-footer">
        <p>© 2026 Kylyn Café. All rights reserved.</p>
    </footer>

    <!-- BUILD YOUR OWN DRINK MODAL -->
    <div class="modal-overlay" id="customizeModal">
        <div class="modal-box cz-modal">
            <div class="cz-header">
                <button class="modal-close-btn" onclick="closeCustomize()"><i class='bx bx-x'></i></button>
                <div class="cz-header-icon"><i class='bx bx-drink'></i></div>
                <h2>Build Your Own Drink</h2>
                <p>Pick your cup, base, flavors and add-ons.</p>
            </div>
            <div id="drinkBuilder"></div>
        </div>
    </div>

    <!-- LOGOUT CONFIRMATION MODAL -->
    <div class="modal-overlay" id="logoutModal">
        <div class="modal-box">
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

    <!-- CART MODAL -->
    <div class="modal-overlay" id="cartModal">
        <div class="modal-box" style="text-align: left;">
            <div style="display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid #eee; padding-bottom: 1.5rem; margin-bottom: 1.5rem;">
                <h2 style="font-size: 2rem; display: flex; align-items: center; gap: 1rem;"><i class='bx bx-cart'></i> Your Cart</h2>
                <button class="cart-close" id="cartClose" style="background: none; font-size: 3rem; cursor: pointer; color: #999;"><i class='bx bx-x'></i></button>
            </div>
            <div class="cart-items" id="cartItems" style="max-height: 40vh; overflow-y: auto;">
                <p class="cart-empty" style="text-align: center; color: #999;">Your cart is empty.</p>
            </div>
            <div class="cart-footer" id="cartFooter" style="display:none; border-top: 1px solid #eee; padding-top: 1.5rem; margin-top: 1.5rem;">
                <div style="display: flex; justify-content: space-between; font-size: 1.8rem; font-weight: 700; margin-bottom: 1.5rem;">
                    <span>Total:</span>
                    <strong id="cartTotal" style="color: var(--main-color);">₱0.00</strong>
                </div>
                <button class="btn-primary" id="checkoutBtn" style="width: 100%; text-align: center;">Checkout</button>
            </div>
        </div>
    </div>

    <script src="notification.js"></script>
    <script src="customer.js"></script>
    <script src="./customer_top_sellers.js"></script>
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

    function openLogoutModal() { document.getElementById('logoutModal').classList.add('active'); }
    function closeLogoutModal() { document.getElementById('logoutModal').classList.remove('active'); }
    document.getElementById('logoutModal').addEventListener('click', function(e) { if (e.target === this) closeLogoutModal(); });

    // =====================================================
    // OPEN / CLOSE BUILDER (opens straight to the drink builder)
    // =====================================================
    function openCustomize() {
        dzReset();
        document.getElementById('customizeModal').classList.add('active');
        renderDrink();
    }
    function closeCustomize() {
        document.getElementById('customizeModal').classList.remove('active');
    }
    document.getElementById('customizeModal').addEventListener('click', function(e) { if (e.target === this) closeCustomize(); });
    document.addEventListener('keydown', function(e) { if (e.key === 'Escape') closeCustomize(); });

    // =====================================================
    // DRINK BUILDER
    // 1 Cup size -> 2 Temperature -> 3 Base -> 4 Flavor (g) -> 5 Syrup (cc) -> 6 Add-ons
    // =====================================================
    const DZ_CFG    = <?= json_encode($drinkCfg) ?>;
    const DZ_ING    = <?= json_encode($drinkIngredients) ?>;   // { Base:[], Powder:[], Syrup:[] } stock in g/ml/cc
    const DZ_ADDONS = <?= json_encode($drinkAddons) ?>;        // prices come from Admin > Manage Products
    const DZ_IMG    = './Screenshot_20260304_232812_com_tayasui_sketches_MainActivity-removebg-preview.png';

    let dz = null;

    function dzReset() {
        dz = { name: '', size: 'Small', temp: 'Iced', base: null, powder: {}, syrup: {}, addons: [], notice: '' };
    }
    dzReset();

    function dzEsc(s) {
        return String(s).replace(/[&<>"']/g, m => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m]));
    }

    function dzList(group)  { return DZ_ING[group === 'powder' ? 'Powder' : 'Syrup'] || []; }
    function dzLimit(group) { return DZ_CFG.sizes[dz.size][group === 'powder' ? 'powder_max' : 'syrup_max']; }
    function dzUsed(group)  { return Object.values(dz[group]).reduce((a, b) => a + b, 0); }
    function dzAddonTotal() {
        return dz.addons.reduce((sum, id) => {
            const a = DZ_ADDONS.find(x => x.id === id);
            return sum + (a ? Number(a.price) : 0);
        }, 0);
    }

    function dzSetSize(size) {
        dz.size = size;
        dz.notice = '';
        // If the size got smaller and the total now exceeds the limit, reset that group
        ['powder', 'syrup'].forEach(group => {
            if (dzUsed(group) > dzLimit(group)) {
                dz[group] = {};
                dz.notice += (group === 'powder' ? 'Flavor' : 'Syrup') + ' amounts were reset because they exceeded the new size. ';
            }
        });
        renderDrink();
    }
    function dzSetTemp(t) { dz.temp = t; renderDrink(); }
    function dzSetBase(id) { dz.base = (dz.base === id) ? null : id; renderDrink(); }

    function dzChange(group, id, delta) {
        dzSet(group, id, (dz[group][id] || 0) + delta);
    }

    function dzSet(group, id, value) {
        const item = dzList(group).find(i => i.id === id);
        if (!item) return;

        let v = Math.floor(Number(value));
        if (!isFinite(v) || v < 0) v = 0;

        const current = dz[group][id] || 0;
        const remaining = dzLimit(group) - (dzUsed(group) - current);   // stay within the cup size
        v = Math.min(v, remaining, Math.floor(item.stock));             // and within available stock

        if (v <= 0) delete dz[group][id];
        else dz[group][id] = v;

        dz.notice = '';
        renderDrink();
    }

    function dzToggleAddon(id) {
        const i = dz.addons.indexOf(id);
        if (i > -1) dz.addons.splice(i, 1);
        else dz.addons.push(id);
        renderDrink();
    }

    function dzRows(group, unit) {
        const list = dzList(group);
        if (!list.length) return '<p class="dz-empty">No choices available yet.</p>';

        const limit = dzLimit(group);
        const used = dzUsed(group);

        let html = `<div class="dz-meter ${used >= limit ? 'full' : ''}">${used}${unit} / ${limit}${unit} used</div>`;
        html += list.map(it => {
            const out = it.stock <= 0;
            const val = dz[group][it.id] || 0;
            const canAdd = !out && used < limit && val < Math.floor(it.stock);
            return `
            <div class="dz-row ${out ? 'out' : ''} ${val > 0 ? 'active' : ''}">
                <span class="dz-row-name">${dzEsc(it.name)}${out ? '<small>Out of stock</small>' : ''}</span>
                <div class="dz-stepper">
                    <button type="button" onclick="dzChange('${group}', ${it.id}, -1)" ${val <= 0 ? 'disabled' : ''}>−</button>
                    <input type="number" min="0" step="1" value="${val}" ${out ? 'disabled' : ''} onchange="dzSet('${group}', ${it.id}, this.value)">
                    <span class="dz-unit">${unit}</span>
                    <button type="button" onclick="dzChange('${group}', ${it.id}, 1)" ${canAdd ? '' : 'disabled'}>+</button>
                </div>
            </div>`;
        }).join('');
        return html;
    }

    function renderDrink() {
        const box = document.getElementById('drinkBuilder');
        if (!box) return;

        const modal = document.querySelector('#customizeModal .modal-box');
        const scrollTop = modal ? modal.scrollTop : 0;

        const sizes = Object.keys(DZ_CFG.sizes);
        const price = Number(DZ_CFG.sizes[dz.size].price) + dzAddonTotal();

        let h = '';

        if (dz.notice) h += `<div class="dz-notice">${dzEsc(dz.notice)}</div>`;

        // NAME
        h += `
        <div class="dz-section">
            <div class="dz-title">Name your drink <small>(optional)</small></div>
            <input type="text" class="dz-name-input" placeholder="e.g. Kara's Special" value="${dzEsc(dz.name)}" oninput="dz.name = this.value">
        </div>`;

        // 1. CUP SIZE
        h += `
        <div class="dz-section">
            <div class="dz-title"><span class="num">1</span> Select your cup</div>
            <div class="dz-pills">
                ${sizes.map(s => `
                    <button type="button" class="dz-pill ${dz.size === s ? 'active' : ''}" onclick="dzSetSize('${s}')">
                        ${s}
                        <small>₱${Number(DZ_CFG.sizes[s].price).toFixed(2)}</small>
                        <small>${DZ_CFG.sizes[s].powder_max}g flavor • ${DZ_CFG.sizes[s].syrup_max}cc syrup</small>
                    </button>`).join('')}
            </div>
        </div>`;

        // 2. TEMPERATURE
        h += `
        <div class="dz-section">
            <div class="dz-title"><span class="num">2</span> Select temperature</div>
            <div class="dz-pills">
                ${DZ_CFG.temperatures.map(t => `
                    <button type="button" class="dz-pill ${dz.temp === t ? 'active' : ''}" onclick="dzSetTemp('${t}')">
                        <i class='bx ${t === 'Iced' ? 'bx-drink' : 'bx-coffee'}'></i> ${t}
                    </button>`).join('')}
            </div>
        </div>`;

        // 3. BASE
        h += `
        <div class="dz-section">
            <div class="dz-title"><span class="num">3</span> Select a base</div>
            ${DZ_ING.Base.length ? `
            <div class="dz-pills">
                ${DZ_ING.Base.map(b => {
                    const out = b.stock <= 0;
                    return `<button type="button" class="dz-pill ${dz.base === b.id ? 'active' : ''}" ${out ? 'disabled' : ''} onclick="dzSetBase(${b.id})">
                        ${dzEsc(b.name)}${out ? '<small>Out of stock</small>' : ''}
                    </button>`;
                }).join('')}
            </div>` : '<p class="dz-empty">No bases available yet.</p>'}
        </div>`;

        // 4. FLAVOR (POWDER)
        h += `
        <div class="dz-section">
            <div class="dz-title"><span class="num">4</span> Select a flavor <small>(optional • max ${dzLimit('powder')}g total)</small></div>
            ${dzRows('powder', 'g')}
        </div>`;

        // 5. SYRUP
        h += `
        <div class="dz-section">
            <div class="dz-title"><span class="num">5</span> Select a syrup <small>(optional • max ${dzLimit('syrup')}cc total)</small></div>
            ${dzRows('syrup', 'cc')}
        </div>`;

        // 6. ADD-ONS
        h += `
        <div class="dz-section">
            <div class="dz-title"><span class="num">6</span> Select add-ons <small>(optional)</small></div>
            ${DZ_ADDONS.length ? DZ_ADDONS.map(a => `
                <div class="dz-addon ${dz.addons.includes(a.id) ? 'active' : ''}" onclick="dzToggleAddon(${a.id})">
                    <span>${dzEsc(a.name)}</span>
                    <small>+₱${Number(a.price).toFixed(2)}</small>
                </div>`).join('') : '<p class="dz-empty">No add-ons available.</p>'}
        </div>`;

        // SUMMARY
        h += `
        <div class="dz-summary">
            <div>
                <div class="price-label">Total</div>
                <div class="price">₱${price.toFixed(2)}</div>
            </div>
            <button type="button" class="dz-add" onclick="dzAddToCart()">Add to Cart</button>
        </div>`;

        box.innerHTML = h;
        if (modal) modal.scrollTop = scrollTop;
    }

    function dzAddToCart() {
        if (!dz.size) return alert('Please select a cup size.');
        if (!dz.temp) return alert('Please select a temperature.');
        if (!dz.base) return alert('Please select a base.');

        const cfg = DZ_CFG.sizes[dz.size];
        const baseItem = DZ_ING.Base.find(b => b.id === dz.base);

        const powders = Object.keys(dz.powder).map(id => {
            const it = DZ_ING.Powder.find(p => p.id == id);
            return { id: Number(id), name: it ? it.name : 'Unknown', amount: dz.powder[id], unit: 'g' };
        });
        const syrups = Object.keys(dz.syrup).map(id => {
            const it = DZ_ING.Syrup.find(s => s.id == id);
            return { id: Number(id), name: it ? it.name : 'Unknown', amount: dz.syrup[id], unit: 'cc' };
        });
        const addons = dz.addons.map(id => DZ_ADDONS.find(a => a.id === id)).filter(Boolean);

        const unitPrice = Number(cfg.price) + addons.reduce((s, a) => s + Number(a.price), 0);

        // Cart display: base, flavors, syrups (price 0, already included in the cup price) + real add-ons (priced separately)
        const lines = [
            { name: 'Base: ' + (baseItem ? baseItem.name : 'Unknown'), price: 0 },
            ...powders.map(p => ({ name: p.name + ' ' + p.amount + 'g', price: 0 })),
            ...syrups.map(s => ({ name: s.name + ' ' + s.amount + 'cc', price: 0 })),
            ...addons.map(a => ({ id: a.id, name: a.name, price: Number(a.price) }))
        ];

        const customName = dz.name.trim();
        const finalName = customName ? `${customName} (Drink)` : 'Custom Drink';

        const cart = JSON.parse(localStorage.getItem('kylyn_cart') || '[]');
        cart.push({
            productId: 'custom_' + Date.now(),
            name: finalName,
            image: DZ_IMG,
            size: dz.size,
            serving: dz.temp,
            sugar: null,
            addons: lines,
            // Structured data for inventory deduction at checkout (all in g / ml / cc)
            custom: {
                type: 'Drink',
                size: dz.size,
                temperature: dz.temp,
                base: { id: dz.base, name: baseItem ? baseItem.name : '', amount: cfg.base_amount, unit: 'ml' },
                powders: powders,
                syrups: syrups,
                addons: addons.map(a => ({ id: a.id, name: a.name, price: Number(a.price) }))
            },
            qty: 1,
            unitPrice: unitPrice,
            totalPrice: unitPrice
        });
        localStorage.setItem('kylyn_cart', JSON.stringify(cart));

        alert(`${finalName} added to cart!\n${dz.size} • ${dz.temp} • ₱${unitPrice.toFixed(2)}`);

        closeCustomize();
        dzReset();
        updateCartBadgeHeader();
    }
    </script>
</body>
</html>