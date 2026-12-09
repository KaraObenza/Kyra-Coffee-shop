// ================= CART STATE =================
let cart = JSON.parse(localStorage.getItem('kylyn_cart') || '[]');

function saveCart() {
    localStorage.setItem('kylyn_cart', JSON.stringify(cart));
    updateCartBadge();
}
//nag c-code na nga po akoooo, babyy ko
function updateCartBadge() {
    const badge = document.getElementById('cartBadge');
    if (badge) {
        const count = cart.reduce((sum, i) => sum + (i.qty || 0), 0);
        badge.textContent = count;
        badge.style.display = count > 0 ? 'flex' : 'none';
    }
}

// ================= WISHLIST BADGE =================
async function updateWishlistBadge() {
    try {
        const res = await fetch('get_wishlist.php');
        const items = await res.json();
        const badge = document.getElementById('nav-wish-badge');
        
        if (badge) {
            if (items && items.length > 0) {
                badge.textContent = items.length;
                badge.style.display = 'flex';
            } else {
                badge.style.display = 'none';
            }
        }
    } catch (err) {
        console.error('Wishlist Error:', err);
    }
}

function addToCart(id, name, price) {
    const existing = cart.find(item => item.id === id);
    if (existing) {
        existing.qty++;
    } else {
        cart.push({ id, name, price, qty: 1 });
    }
    saveCart();

    if (typeof showNotification === 'function') {
        showNotification('success', 'Added to Cart', name + ' was added to your cart!', {
            buttons: [
                { text: 'Continue Shopping', type: 'secondary', action: 'close' },
                { text: 'View Cart', type: 'primary', action: () => openCart() }
            ]
        });
    }
}

// ================= LOAD CATEGORIES =================
async function loadCategories() {
    try {
        const res = await fetch('get_categories.php');
        const categories = await res.json();

        const grid = document.getElementById('categoryGrid');
        if (!grid) return;

        grid.innerHTML = `
            <div class="category-card" data-cat="all">
                <i class='bx bx-grid-alt'></i>
                <h3>All</h3>
            </div>
        ` + categories.map(cat => `
            <div class="category-card" data-cat="${cat.name}">
                <i class='bx ${cat.icon}'></i>
                <h3>${cat.name}</h3>
            </div>
        `).join('') + `
            <div class="category-card promo-card" data-cat="promos" style="border: 2px solid #e74c3c; background: #fffdfd;">
                <span style="position: absolute; top: -10px; right: -10px; background: #e74c3c; color: #fff; font-size: 1.2rem; padding: 3px 10px; border-radius: 10px; font-weight: 700; box-shadow: 0 4px 10px rgba(231, 76, 60, 0.4);">HOT!</span>
                <i class='bx bx-purchase-tag-alt' style="color: #e74c3c;"></i>
                <h3 style="color: #e74c3c;">Promos</h3>
            </div>
        `;

        grid.querySelectorAll('.category-card').forEach(card => {
            card.addEventListener('click', () => {
                const cat = card.dataset.cat;
                if (cat === 'all') {
                    window.location.href = 'menu.html'; 
                } else if (cat === 'promos') {
                    window.location.href = 'menu.html?category=Promos';
                } else {
                    window.location.href = `menu.html?category=${encodeURIComponent(cat)}`;
                }
            });
        });
    } catch (err) {
        console.error('Error loading categories:', err);
    }
}

// ================= CART MODAL =================
function openCart() {
    const modal = document.getElementById('cartModal');
    if (modal) {
        modal.classList.add('active');
        renderCart();
    }
}

function closeCart() {
    const modal = document.getElementById('cartModal');
    if (modal) modal.classList.remove('active');
}

function renderCart() {
    const itemsEl = document.getElementById('cartItems');
    const footerEl = document.getElementById('cartFooter');
    if (!itemsEl || !footerEl) return;

    if (cart.length === 0) {
        itemsEl.innerHTML = '<p class="cart-empty">Your cart is empty.</p>';
        footerEl.style.display = 'none';
        return;
    }

    let total = 0;
    itemsEl.innerHTML = cart.map((item, index) => {
        total += (item.price || item.unitPrice) * item.qty;
        return `
            <div class="cart-item">
                <div class="cart-item-info">
                    <strong>${escapeHTML(item.name)}</strong>
                    <span>₱${(item.price || item.unitPrice).toFixed(2)}</span>
                </div>
                <div class="cart-item-qty">
                    <button onclick="changeQty(${index}, -1)">−</button>
                    <span>${item.qty}</span>
                    <button onclick="changeQty(${index}, 1)">+</button>
                </div>
                <div class="cart-item-sub">
                    ₱${((item.price || item.unitPrice) * item.qty).toFixed(2)}
                </div>
                <button class="cart-item-remove" onclick="removeFromCart(${index})">
                    <i class='bx bx-trash'></i>
                </button>
            </div>
        `;
    }).join('');

    document.getElementById('cartTotal').textContent = '₱' + total.toFixed(2);
    footerEl.style.display = 'block';
}

function changeQty(index, delta) {
    cart[index].qty += delta;
    if (cart[index].qty <= 0) cart.splice(index, 1);
    saveCart();
    renderCart();
}

function removeFromCart(index) {
    cart.splice(index, 1);
    saveCart();
    renderCart();
}

// ================= HELPERS =================
function escapeHTML(str) {
    return String(str).replace(/[&<>"']/g, c => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
    }[c]));
}

document.getElementById('cartClose')?.addEventListener('click', closeCart);

document.getElementById('cartModal')?.addEventListener('click', (e) => {
    if (e.target.id === 'cartModal') closeCart();
});

// ================= INITIAL LOAD & EVENT LISTENERS =================
document.addEventListener('DOMContentLoaded', () => {
    loadCategories();
    updateCartBadge();
    updateWishlistBadge(); // Tinatawag pagka-load
    
    // 🔧 NAKINIG SA CUSTOM EVENT GALING SA MENU.JS PARA MAG-UPDATE NG BADGE
    window.addEventListener('wishlistUpdated', () => {
        updateWishlistBadge();
    });
});

// Kung may nagbago sa cart (e.g. galing sa ibang tab)
window.addEventListener('storage', (e) => {
    if (e.key === 'kylyn_cart') {
        cart = JSON.parse(e.newValue || '[]');
        updateCartBadge();
        renderCart();
    }
});