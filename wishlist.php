<?php
session_start();
include 'db_connect.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'customer') {
    header("Location: login.html");
    exit;
}
$user_id = $_SESSION['user_id'] ?? 0;

$unreadQuery = $conn->query("SELECT COUNT(*) as total FROM messages WHERE receiver_id = $user_id AND is_read = 0");
$unreadCount = $unreadQuery->fetch_assoc()['total'] ?? 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Wishlist - Kylyn Café</title>
    <link href='https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css' rel='stylesheet'>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="notification.css">
    <style>
        @import url('https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700&display=swap');

        :root {
            --main-color: #CEB180;
            --yellow: yellow;
            --dark: #161515;
            --bg: #f5f5f5;
            --text: #333;
            --gray: #777;
        }

        * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Outfit', sans-serif; outline: none; border: none; text-decoration: none; }
        body { background: var(--bg); color: var(--text); }
        html { font-size: 62.5%; scroll-behavior: smooth; }
        section { padding: 2rem 9%; }

        /* HEADER */
        header.cust-header {
            background: var(--dark); padding: 2rem 9%; display: flex; align-items: center; justify-content: space-between; position: sticky; top: 0; z-index: 1000; box-shadow: 0 .5rem 1rem rgba(0,0,0,0.5);
        }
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
        
        /* LOGOUT BUTTON (WALANG PUTING KAHON) */
        .logout-btn { 
            display: flex; align-items: center; justify-content: center; 
            background: transparent; border: none; cursor: pointer; padding: 0; 
            color: var(--main-color); font-size: 2.5rem; transition: 0.3s; 
        }
        .logout-btn:hover { color: var(--yellow); }

        /* WISHLIST SECTION */
        .wishlist-section { padding: 4rem 9%; }
        .wishlist-section h1 { text-align: center; font-size: 4rem; color: var(--text); margin-bottom: 4rem; }
        .wishlist-section h1 span { color: var(--main-color); }
        
        .wishlist-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 2rem; }
        
        /* PRODUCT CARD */
        .product-box { background: #fff; border-radius: 12px; box-shadow: 0 4px 15px rgba(0,0,0,0.05); position: relative; overflow: hidden; display: flex; flex-direction: column; transition: transform 0.3s ease; }
        .product-box:hover { transform: translateY(-5px); box-shadow: 0 8px 25px rgba(0,0,0,0.1); }

        .product-box .image { position: relative; text-align: center; height: 180px; padding: 15px; overflow: hidden; background: #fafafa; display: flex; align-items: center; justify-content: center; }
        .product-box .image img { max-height: 100%; max-width: 100%; object-fit: contain; transition: transform 0.4s ease; }
        .product-box:hover .image img { transform: scale(1.1); }

        .product-box .image .icons { position: absolute; bottom: -60px; left: 0; right: 0; display: flex; transition: bottom 0.3s ease; }
        .product-box:hover .image .icons { bottom: 0; }
        .product-box .image .icons a { height: 45px; line-height: 45px; background: var(--yellow); color: var(--dark); text-align: center; cursor: pointer; flex: 1; font-size: 16px; transition: 0.3s; }
        .product-box .image .icons .cart-btn { flex: 2; font-size: 14px; font-weight: 700; font-family: inherit; border: none; text-transform: capitalize; }
        .product-box .image .icons a:hover { background: var(--dark); color: #fff; }
        .product-box .image .icons .btn-remove { background: #ff4757; color: #fff; }
        .product-box .image .icons .btn-remove:hover { background: #c0392b; }

        /* OUT OF STOCK */
        .product-box .image .icons { z-index: 20; }
        .stock-overlay { position: absolute; inset: 0; background: rgba(255,255,255,0.6); display: flex; align-items: center; justify-content: center; z-index: 10; }
        .stock-overlay span { background: #e74c3c; color: #fff; padding: 8px 16px; border-radius: 6px; font-weight: 700; font-size: 14px; letter-spacing: 1px; transform: rotate(-10deg); border: 3px solid #fff; box-shadow: 0 4px 10px rgba(0,0,0,0.2); }
        .product-box .image .icons .cart-btn.disabled { background: #ccc; color: #555; cursor: not-allowed; }

        .product-content { padding: 15px; text-align: center; flex: 1; display: flex; flex-direction: column; justify-content: space-between; }
        .product-content h3 { font-size: 18px; color: var(--text); margin-bottom: 5px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .product-content .price { font-size: 20px; color: var(--main-color); font-weight: 700; }

        .empty-state { grid-column: 1 / -1; text-align: center; padding: 60px 20px; background: #fff; border-radius: 12px; box-shadow: 0 4px 15px rgba(0,0,0,0.05); }
        .empty-state i { font-size: 60px; color: #ddd; margin-bottom: 20px; display: block; }
        .empty-state h2 { font-size: 24px; margin-bottom: 10px; }
        .empty-state p { color: var(--gray); margin-bottom: 20px; font-size: 1.5rem; }
        .btn-shop { display: inline-block; padding: 1.2rem 3rem; background: var(--main-color); color: #fff; text-decoration: none; border-radius: 5rem; font-weight: 600; font-size: 1.5rem; }
        .btn-shop:hover { background: #b89d6f; }

        /* MODALS */
        .modal-overlay { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(22, 21, 21, .75); backdrop-filter: blur(5px); display: flex; align-items: center; justify-content: center; z-index: 9999; opacity: 0; visibility: hidden; transition: .3s; }
        .modal-overlay.active { opacity: 1; visibility: visible; }
        .modal-box { background: #fff; width: 90%; max-width: 400px; border-radius: 2rem; padding: 4rem 3rem 3rem; border-top: .6rem solid var(--yellow); transform: scale(.9); transition: .3s; text-align: center; position: relative; }
        .modal-overlay.active .modal-box { transform: scale(1); }
        
        .modal-icon-wrapper { display: flex; align-items: center; justify-content: center; width: 8rem; height: 8rem; margin: 0 auto 2rem; border-radius: 50%; background: #161515; color: #f39c12; font-size: 3.5rem; border: .3rem dashed #f39c12; }
        .modal-box h2 { font-size: 2.5rem; color: var(--text); margin-bottom: 1rem; font-weight: 700; }
        .modal-box p { font-size: 1.6rem; color: #777; margin-bottom: 2.5rem; line-height: 1.5; }
        
        .modal-buttons { display: flex; gap: 1.2rem; flex-direction: column; }
        .modal-btn { display: block; width: 100%; padding: 1.3rem; border-radius: 5rem; font-size: 1.6rem; font-weight: 600; cursor: pointer; text-align: center; transition: 0.2s; }
        .btn-outline { background: transparent; border: 0.2rem solid var(--text); color: var(--text); }
        .btn-outline:hover { background: #f5f5f5; }
        .btn-danger { background: #e74c3c; color: #fff; border: 0.2rem solid #e74c3c; }
        .btn-danger:hover { background: #c0392b; border-color: #c0392b; }
        .btn-dark { background: var(--text); color: #fff; border: 0.2rem solid var(--text); }
        .btn-dark:hover { background: #333; }

        @media (max-width: 768px) {
            header .fa-bars { display: block; }
            header .cust-nav { position: absolute; top: 100%; left: 0; right: 0; background: #333; border-top: .1rem solid rgba(255, 255, 255, 0.1); clip-path: polygon(0 0, 100% 0, 100% 0, 0 0); flex-direction: column; padding: 1rem; transition: clip-path 0.3s ease; }
            header #toggler:checked ~ .cust-nav { clip-path: polygon(0 0, 100% 0, 100% 100%, 0 100%); }
            header .cust-nav a { margin: 1.5rem; padding: 1.5rem; background: #141313; border: .1rem solid rgba(0, 0, 0, 0.1); display: block; text-align: center; width: 100%; justify-content: center; }
            
            .wishlist-grid { grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 15px; }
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
            <a href="wishlist.php" class="active"><i class='bx bx-heart'></i> Wishlist <span id="wishBadge" class="nav-badge" style="display:none;">0</span></a>
            <a href="customer_messages.php"><i class='bx bx-message-dots'></i> Messages <?php if($unreadCount > 0) echo "<span class='nav-badge'>$unreadCount</span>"; ?></a>
            <a href="customer_profile.php"><i class='bx bx-user'></i> Profile</a>
        </nav>

        <div class="cust-actions">
            <a href="customer_cart.php" class="cart-icon" id="cartBtn">
                <i class='bx bx-cart'></i>
                <span class="cart-badge" id="cartBadge" style="display:none;">0</span>
            </a>
            
            <!-- 🔧 ITO NA YUNG ICON NA GUSTO MO (bx-exit) WITH MODAL -->
            <button class="logout-btn" onclick="openLogoutModal()" title="Logout">
                <i class='bx bx-exit'></i>
            </button>
        </div>
    </header>

    <section class="wishlist-section">
        <h1>My <span>Wishlist</span> ❤️</h1>
        
        <div class="wishlist-grid" id="wishlistGrid">
            <p style="text-align:center; grid-column: 1/-1;">Loading...</p>
        </div>
    </section>

    <!-- 🔧 REMOVE ITEM MODAL -->
    <div class="modal-overlay" id="deleteWishModal">
        <div class="modal-box">
            <div class="modal-icon-wrapper">
                <i class='bx bx-error'></i>
            </div>
            <h2>Remove Item?</h2>
            <p>Are you sure you want to remove this item from your wishlist?</p>
            
            <div class="modal-buttons">
                <button onclick="closeDeleteModal()" class="modal-btn btn-outline">Cancel</button>
                <button onclick="confirmDeleteWish()" class="modal-btn btn-danger">Yes, Remove</button>
            </div>
        </div>
    </div>

    <!-- 🔧 LOGOUT CONFIRMATION MODAL -->
    <div class="modal-overlay" id="logoutModal">
        <div class="modal-box">
            <div class="modal-icon-wrapper">
                <i class='bx bx-error'></i>
            </div>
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
        let deleteTargetId = null;

        // --- LOGOUT MODAL LOGIC ---
        function openLogoutModal() { document.getElementById('logoutModal').classList.add('active'); }
        function closeLogoutModal() { document.getElementById('logoutModal').classList.remove('active'); }
        document.getElementById('logoutModal').addEventListener('click', function(e) {
            if (e.target === this) closeLogoutModal();
        });

        // --- STOCK CHECK ---
        const SIZE_FIELDS = { 'X-Small': 'price_xsmall', 'Small': 'price_small', 'Medium': 'price_medium', 'Large': 'price_large' };

        // Pinakabagong stock galing sa server (kapareho ng gamit ng menu)
        async function fetchProducts() {
            const res = await fetch('get_products.php?category=all', { cache: 'no-store' });
            const list = await res.json();
            if (!Array.isArray(list)) throw new Error('Invalid product list');
            return list;
        }

        function sizesOf(p) {
            const list = Object.keys(SIZE_FIELDS).filter(s => parseFloat(p[SIZE_FIELDS[s]]) > 0);
            return list.length ? list : ['Small'];
        }

        // Ilan pa ang puwedeng i-add sa size na ito, bawas ang nasa cart na
        function getRemaining(p, size, products, cart) {
            if (!p || parseInt(p.is_available) === 0) return 0;
            const need = (p.size_recipes && p.size_recipes[size]) || [];
            if (need.length === 0) return 0;

            const used = {};
            cart.forEach(item => {
                const prod = products.find(x => String(x.id) === String(item.productId));
                if (!prod || !prod.size_recipes) return;
                const key = (!item.size || item.size === 'Standard') ? sizesOf(prod)[0] : item.size;
                (prod.size_recipes[key] || []).forEach(r => {
                    used[r.id] = (used[r.id] || 0) + r.amount * item.qty;
                });
            });

            return Math.max(0, Math.min(...need.map(r => Math.floor((r.stock - (used[r.id] || 0)) / r.amount + 0.000001))));
        }

        function isOutOfStock(p, products) {
            return !p || sizesOf(p).every(s => getRemaining(p, s, products, []) <= 0);
        }

        function showStockPopup(title, message) {
            if (typeof showNotification === 'function') showNotification('warning', title, message);
            else alert(message);
        }

        function showOutOfStock() {
            showStockPopup('Out of Stock', 'This item is currently out of stock, so it cannot be added to your cart. It will stay saved in your wishlist.');
        }

        // --- WISHLIST LOGIC ---
        async function loadWishlist() {
            const grid = document.getElementById('wishlistGrid');
            try {
                const res = await fetch('get_wishlist.php');
                const items = await res.json();

                if (!items || items.length === 0) {
                    grid.innerHTML = `
                        <div class="empty-state">
                            <i class='bx bx-heart'></i>
                            <h2>Your wishlist is empty</h2>
                            <p>Save your favorite products by clicking the heart icon.</p>
                            <a href="menu.html" class="btn-shop">Browse Menu</a>
                        </div>
                    `;
                    document.getElementById('wishBadge').style.display = 'none';
                    return;
                }

                const wishBadge = document.getElementById('wishBadge');
                wishBadge.textContent = items.length;
                wishBadge.style.display = 'flex';

                const products = await fetchProducts();

                grid.innerHTML = items.map(p => {
                    const soldOut = isOutOfStock(products.find(x => String(x.id) === String(p.id)), products);
                    const img = p.image_path ? p.image_path : 'Screenshot_20260304_232812_com_tayasui_sketches_MainActivity-removebg-preview.png';
                    return `
                        <div class="product-box" id="wish-item-${p.id}">
                            <div class="image">
                                <img src="${img}" alt="${p.name}">
                                ${soldOut ? '<div class="stock-overlay"><span>OUT OF STOCK</span></div>' : ''}
                                
                                <div class="icons">
                                    <a href="#" class="fas fa-trash btn-remove" onclick="openDeleteModal(${p.id}); return false;" title="Remove"></a>
                                    ${soldOut
                                        ? `<a href="#" class="cart-btn disabled" onclick="showOutOfStock(); return false;">out of stock</a>`
                                        : `<a href="#" class="cart-btn" onclick="addWishToCart(${p.id}, '${p.name.replace(/'/g, "\\'")}', ${p.price}); return false;">add to cart</a>`
                                    }
                                </div>
                            </div>
                            <div class="product-content">
                                <h3>${p.name}</h3>
                                <div class="price">₱${parseFloat(p.price).toFixed(2)}</div>
                            </div>
                        </div>
                    `;
                }).join('');
            } catch (err) {
                console.error(err);
                grid.innerHTML = '<p style="text-align:center; grid-column: 1/-1; color:#e74c3c;">Failed to load wishlist.</p>';
            }
        }

        function openDeleteModal(id) {
            deleteTargetId = id;
            document.getElementById('deleteWishModal').classList.add('active');
        }

        function closeDeleteModal() {
            deleteTargetId = null;
            document.getElementById('deleteWishModal').classList.remove('active');
        }

        document.getElementById('deleteWishModal').addEventListener('click', function(e) {
            if (e.target === this) closeDeleteModal();
        });

        async function confirmDeleteWish() {
            if (!deleteTargetId) return;

            try {
                const formData = new FormData();
                formData.append('product_id', deleteTargetId);
                const res = await fetch('add_to_wishlist.php', { method: 'POST', body: formData });
                const data = await res.json();
                
                if (data.status === 'removed') {
                    const el = document.getElementById(`wish-item-${deleteTargetId}`);
                    if(el) {
                        el.style.transform = 'scale(0)';
                        el.style.opacity = '0';
                        setTimeout(() => { el.remove(); loadWishlist(); }, 300);
                    }
                    if (typeof showNotification === 'function') {
                        showNotification('success', 'Removed', 'Item removed from wishlist.');
                    }
                    
                    window.dispatchEvent(new Event('wishlistUpdated'));
                }
            } catch (e) { 
                console.error(e); 
            } finally {
                closeDeleteModal();
            }
        }

        async function addWishToCart(id, name, price) {
            // I-check ulit ang stock sa mismong pag-click
            let products;
            try {
                products = await fetchProducts();
            } catch (e) {
                console.error(e);
                return showStockPopup('Error', 'We could not check the stock. Please try again.');
            }

            const product = products.find(x => String(x.id) === String(id));
            if (isOutOfStock(product, products)) {
                showOutOfStock();
                loadWishlist();
                return;
            }

            let cart = JSON.parse(localStorage.getItem('kylyn_cart') || '[]');
            const defaultSize = sizesOf(product)[0];

            if (getRemaining(product, defaultSize, products, cart) <= 0) {
                const otherSize = sizesOf(product).some(s => getRemaining(product, s, products, cart) > 0);
                return showStockPopup('Limited Stock', otherSize
                    ? `The ${defaultSize} size is not available. Please choose another size from the menu.`
                    : 'You already have all the available stock of this item in your cart.');
            }

            const unit = parseFloat(price) || 0;
            const existing = cart.find(item => String(item.productId) === String(id) && item.size === 'Standard' && !(item.addons || []).length);
            if (existing) {
                existing.qty++;
                existing.totalPrice = existing.unitPrice * existing.qty;
            } else {
                cart.push({
                    productId: id,
                    name: name,
                    image: product.image_path || 'Screenshot_20260304_232812_com_tayasui_sketches_MainActivity-removebg-preview.png',
                    size: 'Standard',
                    serving: 'N/A',
                    sugar: 'N/A',
                    addons: [],
                    qty: 1,
                    unitPrice: unit,
                    totalPrice: unit
                });
            }
            localStorage.setItem('kylyn_cart', JSON.stringify(cart));
            updateCartBadge();

            if (typeof showNotification === 'function') {
                showNotification('success', 'Added to Cart', name + ' was added to your cart!', {
                    buttons: [
                        { text: 'Continue Shopping', type: 'secondary', action: 'close' },
                        { text: 'View Cart', type: 'primary', action: () => window.location.href = 'customer_cart.php' }
                    ]
                });
            }
        }

        function updateCartBadge() {
            const cart = JSON.parse(localStorage.getItem('kylyn_cart') || '[]');
            const badge = document.getElementById('cartBadge');
            if (badge) {
                const count = cart.reduce((sum, i) => sum + (i.qty || 0), 0);
                badge.textContent = count;
                badge.style.display = count > 0 ? 'flex' : 'none';
            }
        }

        document.addEventListener('DOMContentLoaded', () => {
            loadWishlist();
            updateCartBadge();
            
            window.addEventListener('wishlistUpdated', () => {
                loadWishlist();
            });
        });
    </script>
</body>
</html>