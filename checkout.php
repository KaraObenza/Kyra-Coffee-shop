<?php
session_start();
include 'db_connect.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'customer') {
    header("Location: login.html");
    exit;
}

$username = $_SESSION['username'] ?? 'Customer';
$address  = $_SESSION['address'] ?? 'N/A';
$user_id  = $_SESSION['user_id'] ?? 0;

// Unread messages and wishlist counts for the navbar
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
    <title>Checkout - Kylyn Café</title>
    <link href='https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css' rel='stylesheet'>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
    <link rel="stylesheet" href="notification.css">
    <style>
        @import url('https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700&display=swap');
        :root {
            --main-color: #CEB180;
            --accent-dark: #b89d6f;
            --dark: #161515;
            --bg: #f5f5f5;
            --text: #333;
            --gray: #777;
        }
        * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Outfit', sans-serif; }
        body { background: var(--bg); color: var(--text); }
        html { font-size: 62.5%; }

        /* HEADER */
        header.cust-header {
            background: var(--dark); padding: 2rem 9%; display: flex; align-items: center; justify-content: space-between; position: sticky; top: 0; z-index: 1000; box-shadow: 0 .5rem 1rem rgba(0,0,0,0.5);
        }
        header.cust-header .logo { font-size: 3rem; font-weight: 700; color: rgb(255, 250, 160); text-decoration: none; }
        header.cust-header .logo span { color: var(--main-color); }

        header #toggler { display: none; }
        header .fa-bars {
            font-size: 3rem; color: var(--main-color); border-radius: .5rem;
            padding: .5rem; cursor: pointer; border: .1rem solid rgba(255,255,255,0.3);
            display: none;
        }

        .cust-nav { display: flex; align-items: center; gap: 2rem; }
        .cust-nav a { font-size: 2rem; color: var(--main-color); display: flex; align-items: center; gap: 0.5rem; text-decoration: none; position: relative; }
        .cust-nav a:hover, .cust-nav a.active { color: yellow; }
        .nav-badge { position: absolute; top: -5px; right: -10px; background: #e74c3c; color: #fff; font-size: 1.2rem; font-weight: 700; width: 20px; height: 20px; border-radius: 50%; display: flex; align-items: center; justify-content: center; }

        .cust-actions { display: flex; align-items: center; gap: 1.5rem; }
        .cart-icon { position: relative; font-size: 2.5rem; color: var(--main-color); text-decoration: none; }
        .cart-icon:hover { color: yellow; }
        .cart-badge { position: absolute; top: -5px; right: -10px; background: #e74c3c; color: #fff; font-size: 1.2rem; font-weight: 700; width: 20px; height: 20px; border-radius: 50%; display: flex; align-items: center; justify-content: center; }
        .logout-btn { display: flex; align-items: center; justify-content: center; background: transparent; border: none; cursor: pointer; padding: 0; color: var(--main-color); font-size: 2.5rem; transition: 0.3s; }
        .logout-btn:hover { color: yellow; }

        /* CHECKOUT CONTENT */
        .checkout-wrapper { max-width: 1100px; margin: 35px auto; padding: 0 20px; }
        .checkout-title { font-size: 26px; font-weight: 700; margin-bottom: 6px; display: flex; align-items: center; gap: 10px; }
        .checkout-title i { color: var(--main-color); }
        .checkout-subtitle { color: var(--gray); font-size: 14px; margin-bottom: 25px; }

        .checkout-grid { display: grid; grid-template-columns: 1fr 380px; gap: 25px; align-items: start; }
        @media (max-width: 860px) { .checkout-grid { grid-template-columns: 1fr; } }

        .checkout-card { background: #fff; border-radius: 16px; padding: 26px; box-shadow: 0 4px 20px rgba(0,0,0,0.05); margin-bottom: 20px; }
        .checkout-card h3 { font-size: 17px; font-weight: 700; margin-bottom: 18px; padding-bottom: 14px; border-bottom: 1px dashed #e5ddd0; display: flex; align-items: center; gap: 8px; }
        .checkout-card h3 i { color: var(--main-color); }

        .form-group { margin-bottom: 16px; }
        .form-group label { display: block; font-size: 13px; font-weight: 600; color: var(--dark); margin-bottom: 6px; }
        .form-group span { color: red; }
        .form-group input, .form-group textarea, .form-group select { width: 100%; padding: 11px 14px; border: 1px solid #e5ddd0; border-radius: 10px; font-family: inherit; font-size: 14px; outline: none; transition: 0.25s; background: #fafafa; }
        .form-group input:focus, .form-group textarea:focus, .form-group select:focus { border-color: var(--main-color); box-shadow: 0 0 0 3px rgba(206,177,128,0.15); background: #fff; }
        .form-group textarea { resize: vertical; min-height: 70px; }

        /* ADDRESS STATUS (Montalban checker) */
        .form-group textarea.invalid { border-color: #e74c3c; background: #fff5f4; }
        .form-group textarea.invalid:focus { box-shadow: 0 0 0 3px rgba(231,76,60,0.15); }
        .addr-status { display: none; align-items: flex-start; gap: 6px; margin-top: 8px; padding: 9px 12px; border-radius: 8px; font-size: 12.5px; line-height: 1.45; }
        .addr-status i { font-size: 16px; flex-shrink: 0; margin-top: 1px; }
        .addr-status.checking { display: flex; background: #f4f4f4; color: #666; }
        .addr-status.ok { display: flex; background: #eafaf1; color: #1e8449; }
        .addr-status.bad { display: flex; background: #fdecea; color: #c0392b; }

        #map { height: 250px; border-radius: 12px; margin-top: 10px; border: 1px solid #e5ddd0; z-index: 1; }
        .map-actions { display: flex; gap: 10px; margin-top: 10px; }
        .btn-locate { padding: 10px 18px; background: var(--main-color); color: #fff; border: none; border-radius: 8px; font-size: 13px; font-weight: 600; cursor: pointer; display: flex; align-items: center; gap: 6px; transition: 0.25s; }
        .btn-locate:hover { background: var(--accent-dark); }
        .btn-locate:disabled { background: #ccc; cursor: not-allowed; }
        .map-hint { font-size: 12px; color: var(--gray); margin-top: 6px; font-style: italic; }

        .payment-options { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
        .payment-option { padding: 16px; border: 2px solid #e5ddd0; border-radius: 12px; cursor: pointer; text-align: center; transition: 0.25s; background: #fafafa; }
        .payment-option:hover { border-color: var(--main-color); }
        .payment-option.selected { border-color: var(--main-color); background: #fdf6ec; box-shadow: 0 4px 15px rgba(206,177,128,0.2); }
        .payment-option i { font-size: 26px; color: var(--main-color); margin-bottom: 6px; display: block; }
        .payment-option span { font-size: 13px; font-weight: 600; color: var(--dark); }

        .order-summary { background: #fff; border-radius: 16px; padding: 24px; box-shadow: 0 4px 20px rgba(0,0,0,0.05); position: sticky; top: 90px; }
        .order-summary h3 { font-size: 17px; font-weight: 700; margin-bottom: 18px; padding-bottom: 14px; border-bottom: 1px dashed #e5ddd0; }
        .summary-item { display: flex; justify-content: space-between; align-items: flex-start; gap: 10px; font-size: 13px; margin-bottom: 12px; color: var(--gray); }
        .summary-item .item-left { flex: 1; }
        .summary-item .item-left strong { color: var(--dark); display: block; font-size: 13px; margin-bottom: 2px; }
        .summary-item .item-left small { font-size: 11px; color: #999; }
        .summary-item .item-price { font-weight: 700; color: var(--dark); white-space: nowrap; }
        .summary-divider { height: 1px; background: #eee; margin: 14px 0; }
        .summary-row { display: flex; justify-content: space-between; font-size: 14px; margin-bottom: 10px; color: var(--gray); }
        .summary-row.total { font-size: 18px; font-weight: 700; color: var(--dark); padding-top: 14px; margin-top: 14px; border-top: 1px solid #eee; }
        .summary-row.total span:last-child { color: var(--accent-dark); }

        .place-order-btn { width: 100%; padding: 15px; background: var(--main-color); color: #fff; border: none; border-radius: 10px; font-size: 15px; font-weight: 700; cursor: pointer; margin-top: 20px; transition: 0.25s; display: flex; align-items: center; justify-content: center; gap: 8px; }
        .place-order-btn:hover { background: var(--accent-dark); transform: translateY(-1px); }
        .place-order-btn:disabled { background: #ccc; cursor: not-allowed; transform: none; }

        .empty-cart { text-align: center; padding: 70px 20px; background: #fff; border-radius: 16px; box-shadow: 0 4px 20px rgba(0,0,0,0.05); }
        .empty-cart i { font-size: 70px; color: #ddd; margin-bottom: 15px; }
        .empty-cart h3 { font-size: 20px; margin-bottom: 8px; }
        .empty-cart p { color: var(--gray); font-size: 14px; margin-bottom: 22px; }
        .empty-cart .shop-btn { display: inline-flex; align-items: center; gap: 8px; background: var(--main-color); color: #fff; padding: 12px 28px; border-radius: 10px; text-decoration: none; font-weight: 700; font-size: 14px; }
        .hidden { display: none !important; }

        /* GCASH QR (bigger + click to zoom) */
        .qr-img { width: 100%; max-width: 340px; height: auto; max-height: 50vh; object-fit: contain; margin-bottom: 6px; border: 1px solid #eee; border-radius: 10px; cursor: zoom-in; transition: 0.2s; }
        .qr-img:hover { box-shadow: 0 4px 16px rgba(0,123,255,0.25); }
        .qr-hint { font-size: 11px; color: #999; margin-bottom: 15px; }
        #qrZoom { display: none; position: fixed; inset: 0; background: rgba(0,0,0,0.85); z-index: 2000; align-items: center; justify-content: center; cursor: zoom-out; padding: 20px; }
        #qrZoom img { max-width: 95vw; max-height: 95vh; object-fit: contain; background: #fff; border-radius: 12px; }

        /* LOGOUT MODAL STYLES */
        .modal-overlay { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(22, 21, 21, .75); backdrop-filter: blur(5px); display: flex; align-items: center; justify-content: center; z-index: 9999; opacity: 0; visibility: hidden; transition: .3s; }
        .modal-overlay.active { opacity: 1; visibility: visible; }
        .modal-box { background: #fff; width: 90%; max-width: 400px; border-radius: 2rem; padding: 4rem 3rem 3rem; border-top: .6rem solid var(--yellow); transform: scale(.9); transition: .3s; text-align: center; position: relative; }
        .modal-overlay.active .modal-box { transform: scale(1); }

        .modal-close-x { position: absolute; top: 1.5rem; right: 1.8rem; font-size: 2.5rem; color: #bbb; cursor: pointer; background: none; border: none; padding: 0; display: flex; align-items: center; justify-content: center; }
        .modal-close-x:hover { color: #e74c3c; }

        .modal-icon-wrapper { display: flex; align-items: center; justify-content: center; width: 8rem; height: 8rem; margin: 0 auto 2rem; border-radius: 50%; background: #161515; color: #f39c12; font-size: 3.5rem; border: .3rem dashed #f39c12; }
        .modal-box h2 { font-size: 2.5rem; color: var(--text); margin-bottom: 1rem; font-weight: 700; }
        .modal-box p { font-size: 1.6rem; color: #777; margin-bottom: 2.5rem; line-height: 1.5; }

        .modal-buttons { display: flex; gap: 1.2rem; flex-direction: column; }
        .modal-btn { display: block; width: 100%; padding: 1.3rem; border-radius: 5rem; font-size: 1.6rem; font-weight: 600; cursor: pointer; text-align: center; transition: 0.2s; text-decoration: none; border: none; }
        .btn-outline { background: transparent; border: 0.2rem solid var(--text); color: var(--text); }
        .btn-outline:hover { background: #f5f5f5; }
        .btn-dark { background: var(--text); color: #fff; border: 0.2rem solid var(--text); text-decoration: none; }
        .btn-dark:hover { background: #333; }

        /* RESPONSIVE */
        @media (max-width: 991px) {
            html { font-size: 55%; }
            header.cust-header { padding: 2rem; }
            section { padding: 2rem; }
        }

        @media (max-width: 768px) {
            header .fa-bars { display: block; }
            header .cust-nav { position: absolute; top: 100%; left: 0; right: 0; background: #333; border-top: .1rem solid rgba(255,255,255,0.1); clip-path: polygon(0 0, 100% 0, 100% 0, 0 0); flex-direction: column; padding: 1rem; transition: clip-path 0.3s ease; z-index: 1000; }
            header #toggler:checked ~ .cust-nav { clip-path: polygon(0 0, 100% 0, 100% 100%, 0 100%); }
            header .cust-nav a { margin: 1.5rem; padding: 1.5rem; background: #141313; display: block; text-align: center; width: 100%; justify-content: center; }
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
            <a href="wishlist.php"><i class='bx bx-heart'></i> Wishlist <?php if($wishlistCount > 0) echo "<span class='nav-badge'>$wishlistCount</span>"; ?></a>
            <a href="customer_messages.php"><i class='bx bx-message-dots'></i> Messages <?php if($unreadCount > 0) echo "<span class='nav-badge'>$unreadCount</span>"; ?></a>
            <a href="customer_profile.php"><i class='bx bx-user'></i> Profile</a>
        </nav>

        <div class="cust-actions">
            <a href="customer_cart.php" class="cart-icon">
                <i class='bx bx-cart'></i>
                <span class="cart-badge" id="cartBadge" style="display:none;">0</span>
            </a>

            <button class="logout-btn" onclick="openLogoutModal()" title="Logout">
                <i class='bx bx-exit'></i>
            </button>
        </div>
    </header>

    <div class="checkout-wrapper">
        <div class="checkout-title"><i class='bx bx-credit-card'></i> Checkout</div>
        <p class="checkout-subtitle">Complete your order details below.</p>

        <div id="emptyState" class="empty-cart hidden">
            <i class='bx bx-cart'></i>
            <h3>Your cart is empty</h3>
            <p>Add items before checking out.</p>
            <a href="menu.html" class="shop-btn"><i class='bx bx-store-alt'></i> Browse Menu</a>
        </div>

        <div id="checkoutContent" class="checkout-grid hidden">
            <div>
                <div class="checkout-card">
                    <h3><i class='bx bx-map'></i> Delivery Information</h3>

                    <div class="form-group">
                        <label>Choose a Saved Address (Optional)</label>
                        <select id="savedAddressSelect" onchange="loadSavedAddress(this.value)">
                            <option value="">-- Add a new address --</option>
                        </select>
                    </div>

                    <div class="form-group">
                        <label>Full Name</label>
                        <input type="text" id="custName" value="<?= htmlspecialchars($username) ?>" readonly>
                    </div>
                    <div class="form-group">
                        <label>Delivery Address<span> *</span></label>
                        <textarea id="custAddress" placeholder="Complete address (Montalban / Rodriguez, Rizal only)"><?= htmlspecialchars($address !== 'N/A' ? $address : '') ?></textarea>
                        <div class="addr-status" id="addressStatus"></div>
                    </div>

                    <div class="form-group">
                        <label>Location Preview (Optional)</label>
                        <div id="map"></div>
                        <div class="map-actions">
                            <button type="button" class="btn-locate" id="locateBtn" onclick="locateUser()">
                                <i class='bx bx-current-location'></i> Use My Current Location
                            </button>
                        </div>
                        <p class="map-hint">Type an address and the map will find it, or click the map / press the button to pick a location. Only Montalban (Rodriguez), Rizal is accepted as a delivery area.</p>
                    </div>

                    <div class="form-group" style="display: flex; align-items: center; gap: 10px; background: #fdf6ec; padding: 12px; border-radius: 8px; border: 1px dashed var(--main-color);">
                        <input type="checkbox" id="saveAddressCheck" style="width: 18px; height: 18px; cursor: pointer;">
                        <label for="saveAddressCheck" style="margin: 0; cursor: pointer; color: var(--accent-dark);">Save this address for next time</label>
                    </div>
                    <div class="form-group hidden" id="saveNameGroup">
                        <label>Address Nickname (e.g. Home, Work)</label>
                        <input type="text" id="saveAddressName" placeholder="e.g. Home, Office">
                    </div>

                    <div class="form-group">
                        <label>Phone Number<span> *</span></label>
                        <input type="tel" id="custPhone" placeholder="e.g. 09123456789" required minlength="11" maxlength="11" pattern="\d{11}" title="Phone number must be 11 digits.">
                    </div>
                    <div class="form-group">
                        <label>Notes / Special Instructions (Optional)</label>
                        <textarea id="custNotes" placeholder="e.g. Less ice, extra sugar..."></textarea>
                    </div>
                </div>

                <div class="checkout-card">
                    <h3><i class='bx bx-wallet'></i> Payment Method</h3>
                    <div class="payment-options">
                        <div class="payment-option selected" data-method="COD" onclick="selectPayment(this)">
                            <i class='bx bx-money'></i>
                            <span>Cash on Delivery</span>
                        </div>
                        <div class="payment-option" data-method="GCash" onclick="selectPayment(this)">
                            <i class='bx bx-mobile-alt'></i>
                            <span>GCash</span>
                        </div>
                    </div>
                </div>
            </div>

            <div class="order-summary">
                <h3><i class='bx bx-receipt'></i> Order Summary</h3>
                <div id="summaryItems"></div>
                <div class="summary-divider"></div>
                <div class="summary-row">
                    <span>Subtotal</span>
                    <span id="subtotal">₱0.00</span>
                </div>
                <div class="summary-row">
                    <span>Delivery Fee</span>
                    <span id="deliveryFee">Free</span>
                </div>
                <div class="summary-row total">
                    <span>Total</span>
                    <span id="grandTotal">₱0.00</span>
                </div>
                <button class="place-order-btn" id="placeOrderBtn" onclick="placeOrder()">
                    <i class='bx bx-check-circle'></i> Place Order
                </button>
            </div>
        </div>
    </div>

    <!-- GCASH PAYMENT MODAL -->
    <div id="gcashModal" style="display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.6); z-index: 1000; align-items: center; justify-content: center; backdrop-filter: blur(4px);">
        <div style="background: #fff; border-radius: 16px; width: 92%; max-width: 480px; padding: 24px; box-shadow: 0 10px 30px rgba(0,0,0,0.2); text-align: center; max-height: 92vh; overflow-y: auto;">
            <h2 style="font-size: 20px; margin-bottom: 10px; color: #007bff;"><i class='bx bx-mobile-alt'></i> GCash Payment</h2>

            <div style="background: #f0f7ff; padding: 15px; border-radius: 12px; margin-bottom: 15px; border: 1px solid #b3d7ff;">
                <p style="font-size: 12px; color: #555; margin-bottom: 5px;">Exact amount to pay:</p>
                <h1 style="color: #007bff; font-size: 28px; margin: 0;" id="gcashAmount">₱0.00</h1>
            </div>

            <div style="display: flex; justify-content: space-between; align-items: center; background: #f9f9f9; padding: 12px; border-radius: 8px; margin-bottom: 15px; border: 1px solid #eee;">
                <div style="text-align: left;">
                    <span style="font-size: 11px; color: #777; display: block;">GCash Number</span>
                    <strong style="font-size: 16px; color: #333;" id="gcashNumberText">09123456789</strong>
                </div>
                <button type="button" onclick="copyGcashNumber()" style="background: #007bff; color: #fff; border: none; padding: 8px 12px; border-radius: 6px; font-size: 12px; font-weight: 600; cursor: pointer; display: flex; align-items: center; gap: 4px;">
                    <i class='bx bx-copy'></i> Copy
                </button>
            </div>

            <p style="font-size: 12px; color: #777; margin-bottom: 10px;">You can also scan the QR code below:</p>
            <img src="./946658199_1207774948332241_6684603640652303670_n.jpg" alt="GCash QR" class="qr-img" onclick="openQrZoom()" title="Click to enlarge">
            <p class="qr-hint"><i class='bx bx-search-alt'></i> Click the QR code to enlarge</p>

            <div style="text-align: left; margin-bottom: 15px; background: #fffcf5; padding: 12px; border-radius: 8px; border: 1px dashed #CEB180;">
                <label style="font-size: 13px; font-weight: 600; color: #333; display: block; margin-bottom: 5px;">Upload your receipt:</label>
                <div id="receiptPreviewBox" style="display:none; height:220px; border:2px dashed #ddd; border-radius:8px; margin-bottom:10px; background:#fafafa; overflow:hidden;">
                    <img id="receiptPreview" alt="Receipt preview" style="width:100%; height:100%; object-fit:contain;">
                </div>
                <input type="file" id="gcashReceiptInput" accept="image/*" style="width: 100%; padding: 8px; border: 1px solid #ccc; border-radius: 6px; background: #fff;" required>
                <div id="receiptResult" style="display:none; margin-top:10px; padding:10px; border-radius:8px; font-size:12.5px; line-height:1.6;"></div>
            </div>

            <div style="display: flex; gap: 10px;">
                <button type="button" onclick="closeGcashModal()" style="flex: 1; padding: 12px; background: #eee; color: #333; border: none; border-radius: 8px; cursor: pointer; font-weight: 600;">Cancel</button>
                <button type="button" id="gcashConfirmBtn" onclick="confirmGcashOrder()" style="flex: 1; padding: 12px; background: #007bff; color: #fff; border: none; border-radius: 8px; cursor: pointer; font-weight: 600;">Submit</button>
            </div>
        </div>
    </div>

    <!-- QR ZOOM OVERLAY -->
    <div id="qrZoom" onclick="closeQrZoom()">
        <img src="./946658199_1207774948332241_6684603640652303670_n.jpg" alt="GCash QR enlarged">
    </div>

    <!-- LOGOUT CONFIRMATION MODAL -->
    <div class="modal-overlay" id="logoutModal">
        <div class="modal-box">
            <button class="modal-close-x" onclick="closeLogoutModal()"><i class='bx bx-x'></i></button>
            <div class="modal-icon-wrapper"><i class='bx bx-error'></i></div>
            <h2>Confirm Logout</h2>
            <p>Are you sure you want to log out of your account?</p>
            <div class="modal-buttons">
                <button onclick="closeLogoutModal()" class="modal-btn btn-outline">Cancel</button>
                <button onclick="window.location.href='logout.php'" class="modal-btn btn-dark">Yes, Log Out</button>
            </div>
        </div>
    </div>

    <script src="notification.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/tesseract.js@5.1.1/dist/tesseract.min.js"></script>
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
    <script>
        let cart = JSON.parse(localStorage.getItem('kylyn_cart') || '[]');
        const DELIVERY_FEE = 0;
        let selectedPayment = 'COD';
        let map = null;
        let marker = null;
        let selectedLatLng = null;

        // Center of Montalban (Rodriguez), Rizal
        const DEFAULT_LAT = 14.7336;
        const DEFAULT_LNG = 121.1450;

        // Wide box around Montalban (left, top, right, bottom) for searching.
        // The real check whether it is Montalban is based on the place name returned by the map.
        const MONTALBAN_VIEWBOX = '121.08,14.86,121.28,14.68';

        // Address checker state
        let addressValid = false;
        let addrState = '';          // '', 'checking', 'ok', 'bad'
        let lastCheckedText = null;  // last address text that was checked
        let checkToken = 0;          // to keep concurrent checks from clashing
        let typingTimer = null;

        const sleep = ms => new Promise(r => setTimeout(r, ms));

        // ==============================
        // LOGOUT MODAL LOGIC
        // ==============================
        function openLogoutModal() { document.getElementById('logoutModal').classList.add('active'); }
        function closeLogoutModal() { document.getElementById('logoutModal').classList.remove('active'); }
        document.getElementById('logoutModal').addEventListener('click', function(e) {
            if (e.target === this) closeLogoutModal();
        });

        // ==============================
        // PHONE NUMBER LIMITER
        // ==============================
        document.getElementById('custPhone').addEventListener('input', function (e) {
            this.value = this.value.replace(/[^0-9]/g, '').slice(0, 11);
        });

        // ==============================
        // SAVED ADDRESS LOGIC
        // ==============================
        function copyGcashNumber() {
            const numberText = document.getElementById('gcashNumberText').innerText;
            navigator.clipboard.writeText(numberText).then(() => {
                const btn = event.target.closest('button');
                const originalHTML = btn.innerHTML;
                btn.innerHTML = "<i class='bx bx-check'></i> Copied!";
                btn.style.background = "#00b894";
                setTimeout(() => {
                    btn.innerHTML = originalHTML;
                    btn.style.background = "#007bff";
                }, 2000);
            }).catch(err => { alert("Could not copy: " + err); });
        }

        function getSavedAddresses() {
            return JSON.parse(localStorage.getItem('kylyn_saved_addresses') || '[]');
        }

        function renderSavedAddresses() {
            const select = document.getElementById('savedAddressSelect');
            const saved = getSavedAddresses();
            let html = '<option value="">-- Add a new address --</option>';
            saved.forEach((addr, index) => {
                const preview = addr.address.length > 35 ? addr.address.substring(0, 35) + '...' : addr.address;
                html += `<option value="${index}">${escapeHtml(addr.name)} - ${escapeHtml(preview)}</option>`;
            });
            select.innerHTML = html;
        }

        function loadSavedAddress(index) {
            if (index === "") return;
            const saved = getSavedAddresses();
            const addr = saved[index];
            if (!addr) return;
            document.getElementById('custAddress').value = addr.address;
            if (addr.lat && addr.lng) {
                const latlng = { lat: parseFloat(addr.lat), lng: parseFloat(addr.lng) };
                placeMarker(latlng, false);
                verifyCoords(latlng.lat, latlng.lng, false);
            } else {
                detectAddress(addr.address);
            }
        }

        document.getElementById('saveAddressCheck').addEventListener('change', function() {
            const nameGroup = document.getElementById('saveNameGroup');
            if (this.checked) nameGroup.classList.remove('hidden');
            else nameGroup.classList.add('hidden');
        });

        // ==============================
        // MONTALBAN ADDRESS CHECKER
        // ==============================
        function setAddrStatus(state, msg) {
            addrState = state;
            addressValid = (state === 'ok');
            const el = document.getElementById('addressStatus');
            const icons = { checking: 'bx bx-loader-alt bx-spin', ok: 'bx bx-check-circle', bad: 'bx bx-error-circle' };
            el.className = 'addr-status' + (state ? ' ' + state : '');
            el.innerHTML = state ? `<i class='${icons[state]}'></i><span>${msg}</span>` : '';
            document.getElementById('custAddress').classList.toggle('invalid', state === 'bad');
        }

        // Is the map result inside Montalban (official name: Rodriguez), Rizal?
        function isMontalbanResult(data) {
            if (!data || !data.address) return false;
            const a = data.address;
            const cityLevel = [a.city, a.town, a.municipality, a.city_district].filter(Boolean).join('|');
            if (!/rodriguez|montalban/i.test(cityLevel)) return false;
            const region = [a.county, a.state, a.state_district].filter(Boolean).join('|');
            return !region || /rizal|calabarzon|region iv/i.test(region);
        }

        // Build up to 3 queries: full, then dropping the first part (e.g. house no.) if not found
        function buildQueries(text) {
            const parts = text.split(',').map(s => s.trim()).filter(Boolean);
            const suffix = /montalban|rodriguez/i.test(text) ? '' : ', Rodriguez, Rizal';
            const queries = [];
            for (let i = 0; i < parts.length && queries.length < 3; i++) {
                queries.push(parts.slice(i).join(', ') + suffix);
            }
            return queries;
        }

        // Typed address -> look it up on the map
        async function detectAddress(text) {
            clearTimeout(typingTimer);
            const token = ++checkToken;
            text = (text || '').trim();

            if (text.length < 3) {
                lastCheckedText = null;
                setAddrStatus('', '');
                return;
            }

            setAddrStatus('checking', 'Searching for the address on the map...');

            try {
                const queries = buildQueries(text);
                for (let i = 0; i < queries.length; i++) {
                    if (i > 0) await sleep(1100);   // respect the map service rate limit
                    if (token !== checkToken) return;

                    const url = 'https://nominatim.openstreetmap.org/search?format=jsonv2&addressdetails=1&limit=5'
                        + '&countrycodes=ph&accept-language=en&bounded=1&viewbox=' + MONTALBAN_VIEWBOX
                        + '&q=' + encodeURIComponent(queries[i]);
                    const res = await fetch(url);
                    const results = await res.json();
                    if (token !== checkToken) return;

                    const hit = (results || []).find(isMontalbanResult);
                    if (hit) {
                        lastCheckedText = text;
                        placeMarker({ lat: parseFloat(hit.lat), lng: parseFloat(hit.lon) }, false);
                        setAddrStatus('ok', 'You are within the delivery area.');
                        return;
                    }
                }

                lastCheckedText = text;
                setAddrStatus('bad', 'This address is outside the delivery area.');
            } catch (err) {
                if (token !== checkToken) return;
                console.error(err);
                lastCheckedText = null;
                setAddrStatus('bad', 'Could not check the address right now. Please try again.');
            }
        }

        // Pick on the map / GPS -> get the address and check whether it is in Montalban
        async function verifyCoords(lat, lng, updateText = true) {
            clearTimeout(typingTimer);
            const token = ++checkToken;
            const addressBox = document.getElementById('custAddress');
            const originalText = addressBox.value;

            if (updateText) addressBox.value = "Getting the address...";
            setAddrStatus('checking', 'Checking the location...');

            try {
                const res = await fetch(`https://nominatim.openstreetmap.org/reverse?format=jsonv2&addressdetails=1&accept-language=en&lat=${lat}&lon=${lng}`);
                const data = await res.json();
                if (token !== checkToken) return;

                if (updateText) {
                    addressBox.value = (data && data.display_name) ? data.display_name : originalText;
                }
                lastCheckedText = addressBox.value.trim();

                if (isMontalbanResult(data)) {
                    setAddrStatus('ok', 'The location is inside Montalban (Rodriguez), Rizal. Delivery is available.');
                } else {
                    setAddrStatus('bad', 'The selected location is outside Montalban (Rodriguez), Rizal. Only Montalban is accepted.');
                }
            } catch (err) {
                if (token !== checkToken) return;
                console.error(err);
                if (updateText) addressBox.value = originalText;
                lastCheckedText = null;
                setAddrStatus('bad', 'Could not check the location right now. Please try again.');
            }
        }

        // While typing: wait briefly, then look up on the map
        document.getElementById('custAddress').addEventListener('input', function () {
            clearTimeout(typingTimer);
            lastCheckedText = null;
            setAddrStatus('', '');
            const text = this.value.trim();
            if (text.length < 3) return;
            typingTimer = setTimeout(() => detectAddress(text), 900);
        });

        // ==============================
        // MAP LOGIC
        // ==============================
        function initMap() {
            if (map) return;
            map = L.map('map').setView([DEFAULT_LAT, DEFAULT_LNG], 13);
            L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
                maxZoom: 19, attribution: '© OpenStreetMap'
            }).addTo(map);

            map.on('click', function(e) {
                placeMarker(e.latlng);
            });
        }

        function placeMarker(latlng, shouldGeocode = true) {
            selectedLatLng = latlng;
            if (marker) marker.setLatLng(latlng);
            else marker = L.marker(latlng).addTo(map);

            marker.bindPopup('Delivery location').openPopup();
            map.setView(latlng, 16);

            if (shouldGeocode) {
                verifyCoords(latlng.lat, latlng.lng, true);
            }
        }

        function locateUser() {
            const btn = document.getElementById('locateBtn');
            btn.disabled = true;
            btn.innerHTML = "<i class='bx bx-loader-alt bx-spin'></i> Detecting...";

            if (!navigator.geolocation) {
                notify('error', 'Not Supported', 'Your browser does not support geolocation.');
                btn.disabled = false;
                btn.innerHTML = "<i class='bx bx-current-location'></i> Use My Current Location";
                return;
            }

            navigator.geolocation.getCurrentPosition(
                (position) => {
                    const latlng = { lat: position.coords.latitude, lng: position.coords.longitude };
                    placeMarker(latlng);
                    notify('success', 'Location Found', 'Your location has been detected.');
                    btn.disabled = false;
                    btn.innerHTML = "<i class='bx bx-current-location'></i> Use My Current Location";
                },
                (error) => {
                    notify('warning', 'Location Error', 'Could not get your location. Please make sure GPS is on.');
                    btn.disabled = false;
                    btn.innerHTML = "<i class='bx bx-current-location'></i> Use My Current Location";
                },
                { enableHighAccuracy: true, timeout: 10000, maximumAge: 0 }
            );
        }

        // ==============================
        // CHECKOUT & PAYMENT LOGIC
        // ==============================
        function renderCheckout() {
            cart = JSON.parse(localStorage.getItem('kylyn_cart') || '[]');
            const emptyState = document.getElementById('emptyState');
            const content = document.getElementById('checkoutContent');

            updateHeaderBadge();

            if (!cart || cart.length === 0) {
                emptyState.classList.remove('hidden');
                content.classList.add('hidden');
                return;
            }
            emptyState.classList.add('hidden');
            content.classList.remove('hidden');

            // Start the map, then immediately check the prefilled address
            setTimeout(() => {
                initMap();
                const initial = document.getElementById('custAddress').value.trim();
                if (initial) detectAddress(initial);
            }, 100);
            renderSavedAddresses();

            document.getElementById('summaryItems').innerHTML = cart.map(item => {
                const addons = (item.addons && item.addons.length > 0) ? item.addons.map(a => a.name).join(', ') : 'No add-ons';
                return `
                <div class="summary-item">
                    <div class="item-left">
                        <strong>${escapeHtml(item.name)} × ${item.qty}</strong>
                        <small>${escapeHtml(item.size)} • ${escapeHtml(item.serving)} • ${escapeHtml(item.sugar)}</small><br>
                        <small style="font-style:italic;">${escapeHtml(addons)}</small>
                    </div>
                    <div class="item-price">₱${item.totalPrice.toFixed(2)}</div>
                </div>`;
            }).join('');

            let subtotal = cart.reduce((sum, item) => sum + item.totalPrice, 0);
            let grandTotal = subtotal + DELIVERY_FEE;
            document.getElementById('subtotal').textContent = '₱' + subtotal.toFixed(2);
            document.getElementById('deliveryFee').textContent = DELIVERY_FEE > 0 ? '₱' + DELIVERY_FEE.toFixed(2) : 'Free';
            document.getElementById('grandTotal').textContent = '₱' + grandTotal.toFixed(2);
        }

        function selectPayment(el) {
            document.querySelectorAll('.payment-option').forEach(o => o.classList.remove('selected'));
            el.classList.add('selected');
            selectedPayment = el.dataset.method;
        }

        // Re-check stock before ordering (it might have run out while in the cart)
        async function checkStock() {
            try {
                const res = await fetch('get_products.php?category=all', { cache: 'no-store' });
                const products = await res.json();
                const used = {};
                for (const item of cart) {
                    const p = products.find(x => String(x.id) === String(item.productId));
                    const sizes = p ? Object.keys(p.size_recipes || {}) : [];
                    const key = (!item.size || item.size === 'Standard') ? sizes[0] : item.size;
                    const need = (p && p.size_recipes && p.size_recipes[key]) || [];
                    const left = need.length ? Math.max(0, Math.min(...need.map(r => Math.floor((r.stock - (used[r.id] || 0)) / r.amount + 0.000001)))) : 0;
                    if (item.qty > left) {
                        notify('error', 'Limited Stock', `${item.name} (${item.size || 'Standard'}): only ${left} left. Please lower the quantity in your cart.`);
                        return false;
                    }
                    need.forEach(r => used[r.id] = (used[r.id] || 0) + r.amount * item.qty);
                }
                return true;
            } catch (err) {
                console.error(err);
                notify('error', 'Error', 'Could not check stock right now. Please try again.');
                return false;
            }
        }

        async function placeOrder() {
            const address = document.getElementById('custAddress').value.trim();
            const phone = document.getElementById('custPhone').value.trim();

            if (!address) { notify('warning', 'Missing Address', 'Please enter your delivery address.'); return; }
            if (!phone || phone.length !== 11) { notify('warning', 'Invalid Phone', 'Please enter a valid 11-digit phone number.'); return; }

            // Wait if a check is currently in progress
            if (addrState === 'checking') {
                notify('warning', 'Please wait', 'The address is still being checked. Please try again in a few seconds.');
                return;
            }

            // If the address changed since the last check, check again before continuing
            if (lastCheckedText !== address) {
                await detectAddress(address);
            }

            if (!addressValid || lastCheckedText !== address) {
                notify('error', 'Outside Delivery Area', 'Only Montalban (Rodriguez), Rizal is accepted as a delivery address. Please fix the address or pick a location on the map.');
                document.getElementById('custAddress').focus();
                return;
            }

            if (!(await checkStock())) return;

            if (selectedPayment === 'COD') {
                submitFinalOrder(null);
            } else if (selectedPayment === 'GCash') {
                const subtotal = cart.reduce((sum, item) => sum + item.totalPrice, 0);
                const grandTotal = subtotal + DELIVERY_FEE;
                document.getElementById('gcashAmount').textContent = '₱' + grandTotal.toFixed(2);
                document.getElementById('gcashModal').style.display = 'flex';
            }
        }

        function closeGcashModal() {
            document.getElementById('gcashModal').style.display = 'none';
        }

        // ==============================
        // QR CODE ZOOM
        // ==============================
        function openQrZoom() { document.getElementById('qrZoom').style.display = 'flex'; }
        function closeQrZoom() { document.getElementById('qrZoom').style.display = 'none'; }
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') closeQrZoom();
        });

        // ==============================
        // GCASH RECEIPT: preview + read amount and reference number
        // ==============================
        let receiptData = null;
        let scanToken = 0;

        function showReceiptResult(state, html) {
            const el = document.getElementById('receiptResult');
            const colors = { checking: ['#f4f4f4', '#666'], ok: ['#eafaf1', '#1e8449'], bad: ['#fdecea', '#c0392b'] };
            el.style.display = state ? 'block' : 'none';
            if (state) { el.style.background = colors[state][0]; el.style.color = colors[state][1]; }
            el.innerHTML = html || '';
        }

        function parseReceipt(text) {
            const refMatch = text.match(/Ref[^0-9]{0,15}((?:\d[ ]?){13})/i);
            const amtMatch = text.match(/(?:Total\s*Amount\s*Sent|Amount)[^0-9\n]{0,12}([0-9][0-9,]*\.\d{2})/i);
            return {
                ref: refMatch ? refMatch[1].replace(/\D/g, '') : null,
                amount: amtMatch ? parseFloat(amtMatch[1].replace(/,/g, '')) : null
            };
        }

        async function sendReceipt(action, file, data, orderId) {
            const fd = new FormData();
            fd.append('action', action);
            fd.append('receipt', file);
            fd.append('ref_no', data.ref);
            fd.append('amount', data.amount);
            if (orderId) fd.append('order_id', orderId);
            const res = await fetch('verify_receipt.php', { method: 'POST', body: fd });
            return res.json();
        }

        async function scanReceipt() {
            const file = document.getElementById('gcashReceiptInput').files[0];
            const box = document.getElementById('receiptPreviewBox');
            const token = ++scanToken;
            receiptData = null;
            if (!file) { box.style.display = 'none'; showReceiptResult('', ''); return; }

            document.getElementById('receiptPreview').src = URL.createObjectURL(file);
            box.style.display = 'block';
            showReceiptResult('checking', 'Reading the receipt, please wait...');

            try {
                const { data: { text } } = await Tesseract.recognize(file, 'eng');
                if (token !== scanToken) return;
                const info = parseReceipt(text);
                const total = cart.reduce((sum, i) => sum + i.totalPrice, 0) + DELIVERY_FEE;

                if (!info.ref || info.amount === null) {
                    showReceiptResult('bad', 'Could not read the reference number or amount. Please upload a clear screenshot of the GCash receipt.');
                    return;
                }
                const details = `Reference No: <strong>${info.ref}</strong><br>Paid: <strong>₱${info.amount.toFixed(2)}</strong><br>Amount due: <strong>₱${total.toFixed(2)}</strong><br>`;
                if (Math.abs(info.amount - total) > 0.009) {
                    showReceiptResult('bad', details + (info.amount < total ? 'The amount paid is short.' : 'The amount paid is over and does not match the order.'));
                    return;
                }
                const check = await sendReceipt('check', file, info);
                if (token !== scanToken) return;
                if (!check.ok) { showReceiptResult('bad', details + escapeHtml(check.message)); return; }

                receiptData = info;
                showReceiptResult('ok', details + 'Amount matches. The admin will still verify the payment.');
            } catch (err) {
                if (token !== scanToken) return;
                console.error(err);
                showReceiptResult('bad', 'Could not check the receipt right now. Please try again.');
            }
        }

        document.getElementById('gcashReceiptInput').addEventListener('change', scanReceipt);

        function confirmGcashOrder() {
            const fileInput = document.getElementById('gcashReceiptInput');
            if (fileInput.files.length === 0) {
                notify('warning', 'Missing Receipt', 'Please upload the screenshot of your GCash receipt.');
                return;
            }
            if (!receiptData) {
                notify('error', 'Invalid Receipt', 'The receipt has not passed yet. Check the message below the image.');
                return;
            }
            submitFinalOrder(fileInput.files[0]);
        }

        function submitFinalOrder(receiptFile) {
            const address = document.getElementById('custAddress').value.trim();
            const phone = document.getElementById('custPhone').value.trim();
            const notes = document.getElementById('custNotes').value.trim();
            const isSaveChecked = document.getElementById('saveAddressCheck').checked;
            const saveName = document.getElementById('saveAddressName').value.trim();

            if (isSaveChecked && saveName) {
                const saved = getSavedAddresses();
                saved.push({
                    name: saveName, address: address,
                    lat: selectedLatLng ? selectedLatLng.lat : null,
                    lng: selectedLatLng ? selectedLatLng.lng : null
                });
                localStorage.setItem('kylyn_saved_addresses', JSON.stringify(saved));
            }

            const subtotal = cart.reduce((sum, i) => sum + i.totalPrice, 0);
            const grandTotal = subtotal + DELIVERY_FEE;

            const formData = new FormData();
            formData.append('cart', JSON.stringify(cart));
            formData.append('subtotal', subtotal);
            formData.append('delivery_fee', DELIVERY_FEE);
            formData.append('total', grandTotal);
            formData.append('address', address);
            formData.append('phone', phone);
            formData.append('notes', notes);
            formData.append('payment_method', selectedPayment);

            if (selectedLatLng) {
                formData.append('lat', selectedLatLng.lat);
                formData.append('lng', selectedLatLng.lng);
            }
            if (receiptFile) {
                formData.append('gcash_receipt', receiptFile);
                formData.append('ref_no', receiptData.ref);
                formData.append('paid_amount', receiptData.amount);
            }

            const btn = document.getElementById('placeOrderBtn');
            const gcashBtn = document.getElementById('gcashConfirmBtn');
            if (btn) { btn.disabled = true; btn.innerHTML = "<i class='bx bx-loader-alt bx-spin'></i> Placing..."; }
            if (gcashBtn) { gcashBtn.disabled = true; gcashBtn.innerHTML = "Placing..."; }

            fetch('place_order.php', {
                method: 'POST',
                body: formData
            })
            .then(res => res.json())
            .then(async data => {
                if (data.success) {
                    localStorage.removeItem('kylyn_cart');
                    closeGcashModal();

                    notify('success', 'Order Successfully Placed!', 'Thank you! Your order #' + data.order_id + ' has been received.', {
                        buttons: [{ text: 'View Orders', type: 'primary', action: () => window.location.href = 'customer_orders.php' }]
                    });

                    setTimeout(() => window.location.href = 'customer_orders.php', 3000);
                } else {
                    notify('error', 'Order Failed', data.message || 'An error occurred.');
                    if (btn) { btn.disabled = false; btn.innerHTML = "<i class='bx bx-check-circle'></i> Place Order"; }
                    if (gcashBtn) { gcashBtn.disabled = false; gcashBtn.innerHTML = "Submit"; }
                }
            })
            .catch(err => {
                console.error(err);
                notify('error', 'Error', 'Network error.');
                if (btn) { btn.disabled = false; btn.innerHTML = "<i class='bx bx-check-circle'></i> Place Order"; }
                if (gcashBtn) { gcashBtn.disabled = false; gcashBtn.innerHTML = "Submit"; }
            });
        }

        function notify(type, title, msg, opts) {
            if (typeof showNotification === 'function') showNotification(type, title, msg, opts);
            else alert(title + ': ' + msg);
        }

        function updateHeaderBadge() {
            const badge = document.getElementById('cartBadge');
            if (badge) {
                const count = cart.reduce((sum, i) => sum + i.qty, 0);
                badge.textContent = count;
                badge.style.display = count > 0 ? 'flex' : 'none';
            }
        }

        function escapeHtml(str) {
            return String(str || '').replace(/[&<>"']/g, m => ({
                '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
            }[m]));
        }

        document.addEventListener('DOMContentLoaded', renderCheckout);
    </script>
</body>
</html>