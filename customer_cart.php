<?php
session_start();
include 'db_connect.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'customer') {
    header("Location: login.html");
    exit;
}

$username = $_SESSION['username'] ?? 'Customer';
$user_id  = $_SESSION['user_id'] ?? 0;

// Kunin ang unread messages at wishlist count para sa navbar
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
    <title>My Cart - Kylyn Café</title>
    <link href='https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css' rel='stylesheet'>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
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
            --yellow: yellow;
        }
        * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Outfit', sans-serif; }
        body { background: var(--bg); color: var(--text); }
        html { font-size: 62.5%; }

        /* HEADER (KAPAREHO NG DASHBOARD) */
        header.cust-header {
            background: var(--dark); padding: 2rem 9%; display: flex; align-items: center; justify-content: space-between; position: sticky; top: 0; z-index: 1000; box-shadow: 0 .5rem 1rem rgba(0,0,0,0.5);
        }
        header.cust-header .logo { font-size: 3rem; font-weight: 700; color: rgb(255, 250, 160); text-decoration: none; }
        header.cust-header .logo span { color: var(--main-color); }
        header #toggler { display: none; }
        header .fa-bars { font-size: 3rem; color: var(--main-color); border-radius: .5rem; padding: .5rem; cursor: pointer; border: .1rem solid rgba(255,255,255,0.3); display: none; }

        .cust-nav { display: flex; align-items: center; gap: 2rem; }
        .cust-nav a { font-size: 2rem; color: var(--main-color); display: flex; align-items: center; gap: 0.5rem; text-decoration: none; position: relative; }
        .cust-nav a:hover, .cust-nav a.active { color: var(--yellow); }
        .nav-badge { position: absolute; top: -5px; right: -10px; background: #e74c3c; color: #fff; font-size: 1.2rem; font-weight: 700; width: 20px; height: 20px; border-radius: 50%; display: flex; align-items: center; justify-content: center; }

        .cust-actions { display: flex; align-items: center; gap: 1.5rem; }
        
        /* ACTIVE STATE (GINAGAWANG YELLOW KAPAG NASA CART PAGE) */
        .cart-icon { position: relative; font-size: 2.5rem; color: var(--main-color); text-decoration: none; transition: 0.3s; }
        .cart-icon:hover, .cart-icon.active { color: var(--yellow); }
        
        .cart-badge { position: absolute; top: -5px; right: -10px; background: #e74c3c; color: #fff; font-size: 1.2rem; font-weight: 700; width: 20px; height: 20px; border-radius: 50%; display: flex; align-items: center; justify-content: center; }
        
        .logout-btn { display: flex; align-items: center; justify-content: center; background: transparent; border: none; cursor: pointer; padding: 0; color: var(--main-color); font-size: 2.5rem; transition: 0.3s; }
        .logout-btn:hover { color: var(--yellow); }

        /* CART CONTENT */
        .cart-wrapper { max-width: 1100px; margin: 35px auto; padding: 0 20px; }
        .cart-title { font-size: 26px; font-weight: 700; margin-bottom: 6px; display: flex; align-items: center; gap: 10px; }
        .cart-title i { color: var(--main-color); }
        .cart-subtitle { color: var(--gray); font-size: 14px; margin-bottom: 25px; }

        .cart-grid { display: grid; grid-template-columns: 1fr 340px; gap: 25px; align-items: start; }
        @media (max-width: 860px) { .cart-grid { grid-template-columns: 1fr; } }

        .cart-items-card { background: #fff; border-radius: 16px; padding: 8px 22px; box-shadow: 0 4px 20px rgba(0,0,0,0.05); }
        .cart-item { display: flex; align-items: center; gap: 16px; padding: 18px 0; border-bottom: 1px solid #f1ece4; }
        .cart-item:last-child { border-bottom: none; }
        .cart-item-img { width: 70px; height: 70px; border-radius: 12px; object-fit: cover; border: 1px solid #eee; background: #fafafa; flex-shrink: 0; }
        .cart-item-info { flex: 1; min-width: 0; }
        .cart-item-info h4 { font-size: 15px; font-weight: 700; margin-bottom: 3px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .cart-item-info .meta { font-size: 12px; color: var(--gray); display: flex; flex-wrap: wrap; gap: 6px; }
        .cart-item-info .meta span { background: #f5efe2; padding: 2px 8px; border-radius: 20px; font-size: 11px; color: #8a6d3b; }
        .cart-item-info .addons { font-size: 11px; color: #999; margin-top: 5px; font-style: italic; }
        .cart-item-price { font-weight: 700; color: var(--accent-dark); font-size: 15px; min-width: 80px; text-align: right; }

        .qty-control { display: inline-flex; align-items: center; gap: 0; border: 1px solid #e5ddd0; border-radius: 30px; overflow: hidden; background: #fff; }
        .qty-control button { width: 30px; height: 30px; border: none; background: #fff; color: var(--dark); font-size: 16px; cursor: pointer; transition: 0.2s; }
        .qty-control button:hover { background: var(--main-color); color: #fff; }
        .qty-control span { min-width: 30px; text-align: center; font-weight: 600; font-size: 13px; }

        .remove-btn { background: none; border: none; color: #e74c3c; cursor: pointer; font-size: 20px; padding: 4px; transition: 0.2s; display: flex; align-items: center; }
        .remove-btn:hover { transform: scale(1.15); }

        /* SUMMARY CARD */
        .summary-card { background: #fff; border-radius: 16px; padding: 24px; box-shadow: 0 4px 20px rgba(0,0,0,0.05); position: sticky; top: 90px; }
        .summary-card h3 { font-size: 17px; font-weight: 700; margin-bottom: 18px; padding-bottom: 14px; border-bottom: 1px dashed #e5ddd0; }
        
        .summary-item-list { margin-bottom: 15px; border-bottom: 1px solid #eee; padding-bottom: 15px; }
        .summary-mini-item { display: flex; justify-content: space-between; font-size: 13px; color: var(--text); margin-bottom: 8px; }
        .summary-mini-item:last-child { margin-bottom: 0; }
        .summary-mini-item .name { font-weight: 600; color: #333; }
        .summary-mini-item .qty { color: var(--gray); margin-left: 5px; }

        .summary-row { display: flex; justify-content: space-between; font-size: 14px; margin-bottom: 12px; color: var(--gray); }
        .summary-row strong { color: var(--dark); }
        .summary-row.total { font-size: 18px; font-weight: 700; color: var(--dark); padding-top: 14px; margin-top: 14px; border-top: 1px solid #eee; }
        .summary-row.total span:last-child { color: var(--accent-dark); }

        .checkout-btn { width: 100%; padding: 14px; background: var(--main-color); color: #fff; border: none; border-radius: 10px; font-size: 15px; font-weight: 700; cursor: pointer; margin-top: 20px; transition: 0.25s; display: flex; align-items: center; justify-content: center; gap: 8px; }
        .checkout-btn:hover { background: var(--accent-dark); transform: translateY(-1px); }

        /* EMPTY STATE */
        .empty-cart { text-align: center; padding: 70px 20px; background: #fff; border-radius: 16px; box-shadow: 0 4px 20px rgba(0,0,0,0.05); }
        .empty-cart i { font-size: 70px; color: #ddd; margin-bottom: 15px; }
        .empty-cart h3 { font-size: 20px; margin-bottom: 8px; color: var(--dark); }
        .empty-cart p { color: var(--gray); font-size: 14px; margin-bottom: 22px; }
        .empty-cart .shop-btn { display: inline-flex; align-items: center; gap: 8px; background: var(--main-color); color: #fff; padding: 12px 28px; border-radius: 10px; text-decoration: none; font-weight: 700; font-size: 14px; transition: 0.25s; }
        .empty-cart .shop-btn:hover { background: var(--accent-dark); }
        .hidden { display: none !important; }

        /* 🔧 MODAL OVERLAY & BOX (Ginamit natin para sa Logout at Remove Item) */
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
            header .cust-nav a { margin: 1.5rem; padding: 1.5rem; background: #141313; border: .1rem solid rgba(0,0,0,0.1); display: block; text-align: center; width: 100%; justify-content: center; }
            
            .cart-item { flex-wrap: wrap; }
            .cart-item-img { width: 50px; height: 50px; }
            .cart-item-info { flex: 1 1 100%; order: 2; margin-top: 10px; }
            .qty-control { order: 3; flex: 1; justify-content: center; }
            .cart-item-price { order: 4; flex: 1; text-align: right; }
            .remove-btn { order: 5; }
            .cart-item-price { min-width: auto; }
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
            <!-- CART ICON (ACTIVE / YELLOW) -->
            <a href="customer_cart.php" class="cart-icon active">
                <i class='bx bx-cart'></i>
                <!-- BADGE NUMBER -->
                <span class="cart-badge" id="cartBadge" style="display:none;">0</span>
            </a>
            
            <!-- LOGOUT BUTTON NA MAY MODAL -->
            <button class="logout-btn" onclick="openLogoutModal()" title="Logout">
                <i class='bx bx-exit'></i>
            </button>
        </div>
    </header>

    <div class="cart-wrapper">
        <div class="cart-title"><i class='bx bx-cart-alt'></i> My Cart</div>
        <p class="cart-subtitle">Review your items before checking out.</p>

        <div id="emptyState" class="empty-cart hidden">
            <i class='bx bx-cart'></i>
            <h3>Your cart is empty</h3>
            <p>Looks like you haven't added anything yet.</p>
            <a href="menu.html" class="shop-btn"><i class='bx bx-store-alt'></i> Browse Menu</a>
        </div>

        <div id="cartContent" class="cart-grid hidden">
            <div class="cart-items-card" id="cartItemsContainer"></div>

            <div class="summary-card">
                <h3>Order Summary</h3>
                
                <div class="summary-item-list" id="summaryItemList"></div>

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
                <button class="checkout-btn" id="checkoutBtn" onclick="goCheckout()">
                    <i class='bx bx-credit-card'></i> Proceed to Checkout
                </button>
            </div>
        </div>
    </div>

    <!-- 🔧 LOGOUT CONFIRMATION MODAL -->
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

    <!-- 🔧 REMOVE ITEM CONFIRMATION MODAL (BAGONG DAGDAG) -->
    <div class="modal-overlay" id="removeItemModal">
        <div class="modal-box">
            <button class="modal-close-x" onclick="closeRemoveModal()"><i class='bx bx-x'></i></button>
            <div class="modal-icon-wrapper"><i class='bx bx-error'></i></div>
            <h2>Remove Item</h2>
            <p>Are you sure you want to remove this item from your cart?</p>
            <div class="modal-buttons">
                <button onclick="closeRemoveModal()" class="modal-btn btn-outline">Cancel</button>
                <button onclick="confirmRemoveItem()" class="modal-btn btn-dark">Yes, Remove</button>
            </div>
        </div>
    </div>

    <script src="notification.js"></script>
    <script>
        const DELIVERY_FEE = 0;
        let removeIndexTarget = null;

        // --- LOGOUT MODAL LOGIC ---
        function openLogoutModal() { document.getElementById('logoutModal').classList.add('active'); }
        function closeLogoutModal() { document.getElementById('logoutModal').classList.remove('active'); }
        document.getElementById('logoutModal').addEventListener('click', function(e) {
            if (e.target === this) closeLogoutModal();
        });

        // --- REMOVE ITEM MODAL LOGIC ---
        function openRemoveModal(index) {
            removeIndexTarget = index;
            document.getElementById('removeItemModal').classList.add('active');
        }
        function closeRemoveModal() {
            removeIndexTarget = null;
            document.getElementById('removeItemModal').classList.remove('active');
        }
        document.getElementById('removeItemModal').addEventListener('click', function(e) {
            if (e.target === this) closeRemoveModal();
        });

        function confirmRemoveItem() {
            if (removeIndexTarget === null) return;
            
            let cart = JSON.parse(localStorage.getItem('kylyn_cart') || '[]');
            cart.splice(removeIndexTarget, 1);
            localStorage.setItem('kylyn_cart', JSON.stringify(cart));
            
            closeRemoveModal();
            renderCartPage();
        }

        // --- CART LOGIC ---
        function updateHeaderBadge(count) {
            const badge = document.getElementById('cartBadge');
            if (badge) {
                badge.textContent = count;
                badge.style.display = count > 0 ? 'flex' : 'none';
            }
        }

        function renderCartPage() {
            let cart = [];
            try {
                cart = JSON.parse(localStorage.getItem('kylyn_cart') || '[]');
                if (!Array.isArray(cart)) cart = [];
            } catch (e) {
                console.error("Cart parse error:", e);
                cart = [];
            }

            const emptyState = document.getElementById('emptyState');
            const cartContent = document.getElementById('cartContent');
            const container = document.getElementById('cartItemsContainer');
            const summaryList = document.getElementById('summaryItemList');

            const totalQty = cart.reduce((sum, item) => sum + (parseInt(item.qty) || 1), 0);
            updateHeaderBadge(totalQty);

            if (!cart || cart.length === 0) {
                emptyState.classList.remove('hidden');
                cartContent.classList.add('hidden');
                return;
            }

            emptyState.classList.add('hidden');
            cartContent.classList.remove('hidden');

            container.innerHTML = cart.map((item, index) => {
                const imgPath = item.image_path || item.image;
                const img = (imgPath && imgPath.trim() !== '') 
                    ? imgPath 
                    : 'Screenshot_20260304_232812_com_tayasui_sketches_MainActivity-removebg-preview.png';

                const name = item.name || 'Unknown Item';
                const size = item.size || 'Standard';
                const serving = item.serving || 'N/A';
                const sugar = item.sugar || 'N/A';
                const qty = item.qty || 1;
                
                const unitPrice = parseFloat(item.unitPrice || item.price || 0);
                const totalPrice = parseFloat(item.totalPrice) || (unitPrice * qty);

                const addonsText = (item.addons && item.addons.length > 0)
                    ? item.addons.map(a => a.name).join(', ')
                    : 'No add-ons';

                return `
                <div class="cart-item">
                    <img src="${img}" alt="${name}" class="cart-item-img" onerror="this.src='Screenshot_20260304_232812_com_tayasui_sketches_MainActivity-removebg-preview.png'">
                    <div class="cart-item-info">
                        <h4>${name}</h4>
                        <div class="meta">
                            <span>${size}</span>
                            <span>${serving}</span>
                            <span>${sugar}</span>
                        </div>
                        <div class="addons">${addonsText}</div>
                    </div>
                    <div class="qty-control">
                        <button onclick="changeQty(${index}, -1)">−</button>
                        <span>${qty}</span>
                        <button onclick="changeQty(${index}, 1)">+</button>
                    </div>
                    <div class="cart-item-price">₱${totalPrice.toFixed(2)}</div>
                    <!-- 🔧 PINALITAN KO YUNG onclick PARA TAWAGIN YUNG MODAL -->
                    <button class="remove-btn" onclick="openRemoveModal(${index})" title="Remove">
                        <i class='bx bx-trash'></i>
                    </button>
                </div>`;
            }).join('');

            summaryList.innerHTML = cart.map(item => {
                return `
                    <div class="summary-mini-item">
                        <span class="name">${item.name} <span class="qty">x${item.qty}</span></span>
                        <span>₱${parseFloat(item.totalPrice).toFixed(2)}</span>
                    </div>
                `;
            }).join('');

            let subtotal = cart.reduce((sum, item) => {
                const qty = parseInt(item.qty) || 1;
                const unit = parseFloat(item.unitPrice || item.price || 0);
                const total = parseFloat(item.totalPrice) || (unit * qty);
                return sum + total;
            }, 0);

            let grandTotal = subtotal + DELIVERY_FEE;

            document.getElementById('subtotal').textContent = '₱' + subtotal.toFixed(2);
            document.getElementById('grandTotal').textContent = '₱' + grandTotal.toFixed(2);
        }

        function changeQty(index, delta) {
            let cart = JSON.parse(localStorage.getItem('kylyn_cart') || '[]');
            const item = cart[index];
            
            const unit = parseFloat(item.unitPrice || item.price || 0);
            item.qty = (parseInt(item.qty) || 1) + delta;

            if (item.qty <= 0) {
                cart.splice(index, 1);
            } else {
                item.unitPrice = unit;
                item.totalPrice = unit * item.qty;
            }
            
            localStorage.setItem('kylyn_cart', JSON.stringify(cart));
            renderCartPage();
        }

        function goCheckout() {
            let cart = JSON.parse(localStorage.getItem('kylyn_cart') || '[]');
            if (!cart || cart.length === 0) {
                if (typeof showNotification === 'function') {
                    showNotification('warning', 'Empty Cart', 'Add items before checking out.');
                } else {
                    alert('Cart is empty!');
                }
                return;
            }
            window.location.href = 'checkout.php';
        }

        document.addEventListener('DOMContentLoaded', renderCartPage);
        
        window.addEventListener('storage', (e) => {
            if (e.key === 'kylyn_cart') renderCartPage();
        });
    </script>
</body>
</html>