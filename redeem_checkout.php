<?php
session_start();
include 'db_connect.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'customer') {
    header("Location: login.html");
    exit;
}

$user_id = intval($_SESSION['user_id'] ?? 0);
$username = $_SESSION['username'] ?? 'Customer';
$address  = $_SESSION['address'] ?? '';

$item_id = isset($_GET['item_id']) ? intval($_GET['item_id']) : 0;

// Size lang na allowed
$size_columns = [
    'X-Small' => 'redeem_points_xsmall',
    'Small'  => 'redeem_points_small',
    'Medium' => 'redeem_points_medium',
    'Large'  => 'redeem_points_large'
];
$size = $_GET['size'] ?? 'Small';
if (!isset($size_columns[$size])) { $size = 'Small'; }
$col = $size_columns[$size];

// Kunin ang item at ang TOTOONG points cost galing sa database (hindi sa URL)
$stmt = $conn->prepare("SELECT name, image_path, description, $col AS cost FROM products WHERE id = ?");
$stmt->bind_param("i", $item_id);
$stmt->execute();
$item = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$item) { die("Invalid item."); }

$points_cost = intval($item['cost']);
if ($points_cost <= 0) { die("This size is not available for redemption."); }

// 🔧 ============================================================
// 🔧 OPTION B: Validation base sa COMPLETED orders (SUM-based)
// 🔧 ============================================================
$userQ = $conn->prepare("SELECT points_redeemed FROM users WHERE id = ?");
$userQ->bind_param("i", $user_id);
$userQ->execute();
$userRow = $userQ->get_result()->fetch_assoc();
$userQ->close();

$points_redeemed = intval($userRow['points_redeemed'] ?? 0);

$completedQ = $conn->prepare("
    SELECT COALESCE(SUM(total), 0) AS completed_total
    FROM orders
    WHERE customer_id = ? AND status = 'completed'
");
$completedQ->bind_param("i", $user_id);
$completedQ->execute();
$completed_total = floatval($completedQ->get_result()->fetch_assoc()['completed_total'] ?? 0);
$completedQ->close();

$points_earned = (int) floor($completed_total / 50);
$available_points = max(0, $points_earned - $points_redeemed);

if ($available_points < $points_cost) {
    die("Kulang ang iyong points. Kailangan mo ng {$points_cost} pts pero mayroon ka lang {$available_points} pts.");
}

$unreadQuery = $conn->query("SELECT COUNT(*) as total FROM messages WHERE receiver_id = $user_id AND is_read = 0");
$unreadCount = $unreadQuery->fetch_assoc()['total'] ?? 0;
$wishQuery = $conn->query("SELECT COUNT(*) as total FROM wishlists WHERE user_id = $user_id");
$wishlistCount = $wishQuery->fetch_assoc()['total'] ?? 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Redeem Checkout - Kylyn Café</title>
    <link href='https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css' rel='stylesheet'>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
    <link rel="stylesheet" href="notification.css">
    <style>
        @import url('https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700&display=swap');
        :root { --main-color: #CEB180; --yellow: yellow; --accent-dark: #b89d6f; --dark: #161515; --bg: #f5f5f5; --text: #333; --gray: #777; }
        * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Outfit', sans-serif; outline: none; border: none; text-decoration: none; transition: .2s linear; }
        body { background: var(--bg); color: var(--text); }
        html { font-size: 62.5%; scroll-behavior: smooth; scroll-padding-top: 6rem; }

        /* ===== HEADER (same as dashboard / profile) ===== */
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

        /* ===== PAGE ===== */
        .checkout-wrapper { max-width: 1100px; margin: 35px auto; padding: 0 20px; }
        .checkout-title { font-size: 26px; font-weight: 700; margin-bottom: 6px; display: flex; align-items: center; gap: 10px; }
        .checkout-subtitle { color: var(--gray); font-size: 14px; margin-bottom: 25px; }
        .checkout-grid { display: grid; grid-template-columns: 1fr 380px; gap: 25px; align-items: start; }
        
        .checkout-card { background: #fff; border-radius: 16px; padding: 26px; box-shadow: 0 4px 20px rgba(0,0,0,0.05); margin-bottom: 20px; }
        .checkout-card h3 { font-size: 17px; font-weight: 700; margin-bottom: 18px; padding-bottom: 14px; border-bottom: 1px dashed #e5ddd0; display: flex; align-items: center; gap: 8px; }
        
        .form-group { margin-bottom: 16px; }
        .form-group label { display: block; font-size: 13px; font-weight: 600; color: var(--dark); margin-bottom: 6px; }
        .form-group span { color: red; }
        .form-group input, .form-group textarea { width: 100%; padding: 11px 14px; border: 1px solid #e5ddd0; border-radius: 10px; font-family: inherit; font-size: 14px; outline: none; transition: 0.25s; background: #fafafa; }
        .form-group input:focus, .form-group textarea:focus { border-color: var(--main-color); box-shadow: 0 0 0 3px rgba(206,177,128,0.15); background: #fff; }

        #map { height: 250px; border-radius: 12px; margin-top: 10px; border: 1px solid #e5ddd0; z-index: 1; }
        .map-actions { display: flex; gap: 10px; margin-top: 10px; }
        .btn-locate { padding: 10px 18px; background: var(--main-color); color: #fff; border: none; border-radius: 8px; font-size: 13px; font-weight: 600; cursor: pointer; display: flex; align-items: center; gap: 6px; }
        
        .order-summary { background: #fff; border-radius: 16px; padding: 24px; box-shadow: 0 4px 20px rgba(0,0,0,0.05); position: sticky; top: 90px; }
        .order-summary h3 { font-size: 17px; font-weight: 700; margin-bottom: 18px; padding-bottom: 14px; border-bottom: 1px dashed #e5ddd0; }
        .summary-item { display: flex; justify-content: space-between; align-items: flex-start; gap: 10px; font-size: 13px; margin-bottom: 12px; }
        .summary-item .item-left strong { color: var(--dark); display: block; font-size: 14px; margin-bottom: 2px; }
        .summary-row.total { font-size: 18px; font-weight: 700; color: var(--dark); padding-top: 14px; margin-top: 14px; border-top: 1px solid #eee; display:flex; justify-content:space-between; }
        .summary-row.total span:last-child { color: var(--main-color); }

        .place-order-btn { width: 100%; padding: 15px; background: var(--main-color); color: #fff; border: none; border-radius: 10px; font-size: 15px; font-weight: 700; cursor: pointer; margin-top: 20px; display: flex; align-items: center; justify-content: center; gap: 8px; }
        .place-order-btn:disabled { opacity: .7; cursor: not-allowed; }

        /* ===== LOGOUT MODAL ===== */
        .modal-overlay { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(22, 21, 21, .75); backdrop-filter: blur(5px); display: flex; align-items: center; justify-content: center; z-index: 9999; opacity: 0; visibility: hidden; transition: .3s; }
        .modal-overlay.active { opacity: 1; visibility: visible; }
        .modal-box { background: #fff; width: 90%; max-width: 500px; border-radius: 2rem; padding: 3rem; border-top: .6rem solid var(--yellow); transform: scale(.9); transition: .3s; max-height: 90vh; overflow-y: auto; text-align: center; position: relative; }
        .modal-overlay.active .modal-box { transform: scale(1); }
        .modal-close-btn { position: absolute; top: 1.5rem; right: 1.8rem; font-size: 2.5rem; color: #bbb; cursor: pointer; background: none; }
        .modal-close-btn:hover { color: #333; }
        .modal-icon-wrapper { display: flex; align-items: center; justify-content: center; width: 8rem; height: 8rem; margin: 0 auto 2rem; border-radius: 50%; background: #161515; color: #f39c12; font-size: 3.5rem; border: .3rem dashed #f39c12; }
        .modal-box h2 { font-size: 2.5rem; color: var(--text); margin-bottom: 1rem; font-weight: 700; }
        .modal-box p { font-size: 1.6rem; color: #777; margin-bottom: 2.5rem; line-height: 1.5; }
        .modal-buttons { display: flex; gap: 1.2rem; flex-direction: column; }
        .modal-btn { display: block; width: 100%; padding: 1.3rem; border-radius: 5rem; font-size: 1.6rem; font-weight: 600; cursor: pointer; text-align: center; transition: 0.2s; }
        .btn-outline { background: transparent; border: 0.2rem solid var(--text); color: var(--text); }
        .btn-outline:hover { background: #f5f5f5; }
        .btn-dark { background: var(--text); color: #fff; border: 0.2rem solid var(--text); }
        .btn-dark:hover { background: #333; }

        /* ===== RESPONSIVE ===== */
        @media (max-width: 991px) {
            html { font-size: 55%; }
            header.cust-header { padding: 2rem; }
        }
        @media (max-width: 860px) { .checkout-grid { grid-template-columns: 1fr; } .order-summary { position: static; } }
        @media (max-width: 768px) {
            header .fa-bars { display: block; }
            header .cust-nav { position: absolute; top: 100%; left: 0; right: 0; background: #333; border-top: .1rem solid rgba(255, 255, 255, 0.1); clip-path: polygon(0 0, 100% 0, 100% 0, 0 0); flex-direction: column; padding: 1rem; transition: clip-path 0.3s ease; }
            header #toggler:checked ~ .cust-nav { clip-path: polygon(0 0, 100% 0, 100% 100%, 0 100%); }
            header .cust-nav a { margin: 1.5rem; padding: 1.5rem; background: #141313; border: .1rem solid rgba(0, 0, 0, 0.1); display: block; text-align: center; width: 100%; justify-content: center; }
            .checkout-card { padding: 20px; }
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
            <button class="logout-btn" onclick="openLogoutModal()" title="Logout">
                <i class='bx bx-exit'></i>
            </button>
        </div>
    </header>

    <div class="checkout-wrapper">
        <div class="checkout-title"><i class='bx bx-gift'></i> Redeem Checkout</div>
        <p class="checkout-subtitle">Complete the delivery details to complete your redeem order</p>

        <div class="checkout-grid">
            <div>
                <div class="checkout-card">
                    <h3><i class='bx bx-map'></i> Delivery Information</h3>

                    <div class="form-group">
                        <label>Full Name</label>
                        <input type="text" id="custName" value="<?= htmlspecialchars($username) ?>" readonly style="background:#eee; cursor:not-allowed;">
                    </div>
                    <div class="form-group">
                        <label>Delivery Address<span> *</span></label>
                        <textarea id="custAddress" placeholder="Complete address" required><?= htmlspecialchars($address) ?></textarea>
                    </div>

                    <div class="form-group">
                        <label>Location Preview (Optional)</label>
                        <div id="map"></div>
                        <div class="map-actions">
                            <button type="button" class="btn-locate" id="locateBtn" onclick="locateUser()"><i class='bx bx-current-location'></i> Use My Current Location</button>
                        </div>
                    </div>

                    <div class="form-group">
                        <label>Phone Number<span> *</span></label>
                        <input type="tel" id="custPhone" placeholder="e.g. 09123456789" required minlength="11" maxlength="11" pattern="\d{11}">
                    </div>
                    <div class="form-group">
                        <label>Notes / Special Instructions (Optional)</label>
                        <textarea id="custNotes" placeholder="e.g. Kunin sa store, o iwan sa guard..."></textarea>
                    </div>
                </div>
            </div>

            <div class="order-summary">
                <h3><i class='bx bx-receipt'></i> Redeem Summary</h3>
                
                <div class="summary-item">
                    <div class="item-left">
                        <strong><?= htmlspecialchars($item['name']) ?> (<?= htmlspecialchars($size) ?>) × 1</strong>
                        <small>Redeemed Item</small>
                    </div>
                    <div style="font-weight:700; color:#00b894;">FREE</div>
                </div>

                <div class="summary-item" style="border-top: 1px dashed #eee; padding-top:10px; margin-top:10px;">
                    <div class="item-left">
                        <strong>Points Deducted</strong>
                    </div>
                    <div style="font-weight:700; color:#e74c3c;">-<?= $points_cost ?> pts</div>
                </div>

                <div class="summary-row total">
                    <span>Total Payment</span>
                    <span>₱0.00</span>
                </div>

                <button class="place-order-btn" id="placeOrderBtn" onclick="submitRedeemOrder()">
                    <i class='bx bx-check-circle'></i> Confirm Redeem Order
                </button>
            </div>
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

    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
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

        function openLogoutModal() { document.getElementById('logoutModal').classList.add('active'); }
        function closeLogoutModal() { document.getElementById('logoutModal').classList.remove('active'); }
        document.getElementById('logoutModal').addEventListener('click', function(e) { if (e.target === this) closeLogoutModal(); });
    </script>
    <script>
        const itemId = <?= $item_id ?>;
        const size = <?= json_encode($size) ?>;
        const pointsCost = <?= $points_cost ?>;
        
        let map = null;
        let marker = null;
        let selectedLatLng = null;
        const DEFAULT_LAT = 14.5995;
        const DEFAULT_LNG = 120.9842;

        document.getElementById('custPhone').addEventListener('input', function (e) {
            this.value = this.value.replace(/[^0-9]/g, '').slice(0, 11);
        });

        function initMap() {
            if (map) return;
            map = L.map('map').setView([DEFAULT_LAT, DEFAULT_LNG], 13);
            L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19 }).addTo(map);
            map.on('click', function(e) { placeMarker(e.latlng); });
        }

        function placeMarker(latlng, shouldGeocode = true) {
            selectedLatLng = latlng;
            if (marker) marker.setLatLng(latlng);
            else marker = L.marker(latlng).addTo(map);
            marker.bindPopup('Delivery location').openPopup();
            map.setView(latlng, 16);
            if (shouldGeocode) reverseGeocode(latlng.lat, latlng.lng);
        }

        function reverseGeocode(lat, lng) {
            const addressBox = document.getElementById('custAddress');
            const originalText = addressBox.value;
            addressBox.value = "Kinukuha ang address...";
            fetch(`https://nominatim.openstreetmap.org/reverse?format=jsonv2&lat=${lat}&lon=${lng}`)
                .then(response => response.json())
                .then(data => {
                    if (data && data.display_name) addressBox.value = data.display_name;
                    else addressBox.value = originalText;
                }).catch(() => { addressBox.value = originalText; });
        }

        function locateUser() {
            const btn = document.getElementById('locateBtn');
            btn.disabled = true;
            btn.innerHTML = "<i class='bx bx-loader-alt bx-spin'></i> Detecting...";
            if (!navigator.geolocation) {
                alert('Not supported');
                btn.disabled = false;
                btn.innerHTML = "<i class='bx bx-current-location'></i> Use My Current Location";
                return;
            }
            navigator.geolocation.getCurrentPosition(
                (position) => {
                    placeMarker({ lat: position.coords.latitude, lng: position.coords.longitude });
                    btn.disabled = false;
                    btn.innerHTML = "<i class='bx bx-current-location'></i> Use My Current Location";
                },
                (error) => {
                    alert('Hindi makuha ang lokasyon.');
                    btn.disabled = false;
                    btn.innerHTML = "<i class='bx bx-current-location'></i> Use My Current Location";
                }, { enableHighAccuracy: true, timeout: 10000, maximumAge: 0 }
            );
        }

        function submitRedeemOrder() {
            const address = document.getElementById('custAddress').value.trim();
            const phone = document.getElementById('custPhone').value.trim();
            const notes = document.getElementById('custNotes').value.trim();

            if (!address) { alert('Please enter your delivery address.'); return; }
            if (!phone || phone.length !== 11) { alert('Please enter a valid 11-digit phone number.'); return; }

            const btn = document.getElementById('placeOrderBtn');
            btn.disabled = true;
            btn.innerHTML = "<i class='bx bx-loader-alt bx-spin'></i> Placing...";

            const formData = new FormData();
            formData.append('redeem_item_id', itemId);
            formData.append('size', size);
            formData.append('points_cost', pointsCost);
            formData.append('address', address);
            formData.append('phone', phone);
            formData.append('notes', notes);
            
            if (selectedLatLng) {
                formData.append('lat', selectedLatLng.lat);
                formData.append('lng', selectedLatLng.lng);
            }

            fetch('process_redeem.php', {
                method: 'POST',
                body: formData
            })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    alert('Successfully redeemed! Ang order mo ay napunta na sa admin.');
                    window.location.href = 'customer_orders.php';
                } else {
                    alert(data.message || 'Failed to redeem.');
                    btn.disabled = false;
                    btn.innerHTML = "<i class='bx bx-check-circle'></i> Confirm Redeem Order";
                }
            })
            .catch(err => {
                alert('Network error.');
                btn.disabled = false;
                btn.innerHTML = "<i class='bx bx-check-circle'></i> Confirm Redeem Order";
            });
        }

        document.addEventListener('DOMContentLoaded', initMap);
    </script>
</body>
</html>