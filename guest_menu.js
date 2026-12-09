// ==============================
// KYLYN CAFE - GUEST MENU JS
// Pwedeng mag-browse, pero kailangan mag-sign in para mag-order / mag-wishlist.
// ==============================

let searchQuery = '';
let sortMode = 'default';

const params = new URLSearchParams(window.location.search);
let currentCategory = params.get('category') || 'all';
if (currentCategory.toLowerCase() === 'all') currentCategory = 'all';

// ==============================
// CATEGORY TABS - galing sa categories table (kapareho ng admin_products.php)
// ==============================
function highlightActiveTab() {
    const current = currentCategory.toLowerCase().trim();
    document.querySelectorAll('.category-tabs a').forEach(tab => {
        tab.classList.toggle('active', tab.textContent.trim().toLowerCase() === current);
    });
}

async function loadCategoryTabs() {
    const tabs = document.getElementById('categoryTabs');
    if (!tabs) return;
    const promoTab = tabs.querySelector('.promo-tab');

    try {
        const res = await fetch('get_categories.php', { cache: 'no-store' });
        const categories = await res.json();

        categories.forEach(c => {
            const name = c.name.trim();
            if (['all', 'promos'].includes(name.toLowerCase())) return; // iwas doble

            const a = document.createElement('a');
            a.href = 'guest_menu.html?category=' + encodeURIComponent(name);
            a.textContent = name;
            tabs.insertBefore(a, promoTab); // laging huli ang Promos
        });
    } catch (err) {
        console.error('Categories Error:', err);
    }

    highlightActiveTab();
}

const titleEl = document.getElementById('menuTitle');
if (titleEl) titleEl.textContent = currentCategory === 'all' ? 'Full Menu' : currentCategory + ' Menu';

// ==============================
// SIGN-IN MODAL
// ==============================
function openSigninModal(type) {
    const title = document.getElementById('signinTitle');
    const msg = document.getElementById('signinMessage');
    const icon = document.getElementById('signinIcon');

    if (type === 'wishlist') {
        title.textContent = 'Sign in to save this';
        msg.textContent = 'You need to be signed in to save items to your wishlist.';
        icon.className = 'bx bx-heart';
    } else {
        title.textContent = 'Sign in to order';
        msg.textContent = 'You need to be signed in to place an order.';
        icon.className = 'bx bx-lock-alt';
    }
    document.getElementById('signinModal').classList.add('active');
}
function closeSigninModal() {
    document.getElementById('signinModal').classList.remove('active');
}
document.getElementById('signinModal').addEventListener('click', e => {
    if (e.target === e.currentTarget) closeSigninModal();
});
document.addEventListener('keydown', e => { if (e.key === 'Escape') closeSigninModal(); });

// ==============================
// PRODUCTS
// ==============================
function escapeHtml(str) {
    return String(str).replace(/[&<>"']/g, m => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
    }[m]));
}

function getFinalPrice(p) {
    const base = parseFloat(p.price) || 0;
    const disc = parseFloat(p.discount_percent) || 0;
    return disc > 0 ? base * (1 - disc / 100) : base;
}

async function loadProducts() {
    const grid = document.getElementById('menuGrid');
    if (!grid) return;

    grid.innerHTML = '<p style="text-align:center; grid-column:1/-1; font-size:1.2rem; color:#777;">Loading menu...</p>';

    try {
        const res = await fetch(`get_products.php?category=${encodeURIComponent(currentCategory)}`);
        const products = await res.json();

        if (!products || products.length === 0) {
            grid.innerHTML = '<p style="text-align:center; grid-column:1/-1; font-size:1.2rem; color:#777;">No products available.</p>';
            return;
        }

        window.productList = products;
        applySearchAndSort();
    } catch (err) {
        console.error('Error:', err);
        grid.innerHTML = '<p style="text-align:center; grid-column:1/-1; font-size:1.2rem; color:#e74c3c;">Error loading menu. Please try again.</p>';
    }
}

function applySearchAndSort() {
    if (!window.productList) return;

    const resultsInfo = document.getElementById('resultsInfo');
    let filtered = [...window.productList];

    if (currentCategory.toLowerCase() === 'promos') {
        filtered = filtered.filter(p => parseFloat(p.discount_percent) > 0);
    } else if (currentCategory !== 'all') {
        filtered = filtered.filter(p =>
            p.category && p.category.toLowerCase().trim() === currentCategory.toLowerCase().trim()
        );
    }

    if (searchQuery.trim() !== '') {
        const q = searchQuery.toLowerCase().trim();
        filtered = filtered.filter(p =>
            (p.name && p.name.toLowerCase().includes(q)) ||
            (p.description && p.description.toLowerCase().includes(q))
        );
    }

    switch (sortMode) {
        case 'name-asc':   filtered.sort((a, b) => (a.name || '').localeCompare(b.name || '')); break;
        case 'name-desc':  filtered.sort((a, b) => (b.name || '').localeCompare(a.name || '')); break;
        case 'price-asc':  filtered.sort((a, b) => getFinalPrice(a) - getFinalPrice(b)); break;
        case 'price-desc': filtered.sort((a, b) => getFinalPrice(b) - getFinalPrice(a)); break;
        case 'discount':   filtered.sort((a, b) => (b.discount_percent || 0) - (a.discount_percent || 0)); break;
        default: break;
    }

    if (resultsInfo) {
        if (searchQuery.trim() !== '') {
            resultsInfo.style.display = 'block';
            resultsInfo.innerHTML = `Showing <strong>${filtered.length}</strong> result${filtered.length !== 1 ? 's' : ''} for "<strong>${escapeHtml(searchQuery)}</strong>"`;
        } else {
            resultsInfo.style.display = 'none';
        }
    }

    renderProducts(filtered);
}

function renderProducts(products) {
    const grid = document.getElementById('menuGrid');
    if (!grid) return;

    if (products.length === 0) {
        grid.innerHTML = `
            <div class="no-results">
                <i class='bx bx-search-alt'></i>
                <h3>No products found</h3>
                <p>Try a different search term or clear the search.</p>
            </div>`;
        return;
    }

    grid.innerHTML = products.map(p => {
        const imgSrc = p.image_path ? p.image_path : 'Screenshot_20260304_232812_com_tayasui_sketches_MainActivity-removebg-preview.png';
        let discountHTML = '';
        let priceHTML = `₱${parseFloat(p.price).toFixed(2)}`;

        if (p.discount_percent > 0) {
            discountHTML = `<span class="discount">-${p.discount_percent}%</span>`;
            const discountedPrice = p.price - (p.price * (p.discount_percent / 100));
            priceHTML = `<span>₱${parseFloat(p.price).toFixed(2)}</span> ₱${discountedPrice.toFixed(2)}`;
        }

        const isOutOfStock = parseInt(p.is_available) === 0;

        return `
        <div class="product-box" style="${isOutOfStock ? 'opacity: 0.8;' : ''}">
            ${discountHTML}
            <div class="image">
                <img src="${imgSrc}" alt="${escapeHtml(p.name)}" onerror="this.style.opacity='.3'">

                ${isOutOfStock ? `
                <div style="position:absolute; top:0; left:0; width:100%; height:100%; background:rgba(255,255,255,0.6); display:flex; align-items:center; justify-content:center; z-index:10;">
                    <div style="background:#e74c3c; color:#fff; padding:8px 16px; border-radius:6px; font-weight:bold; font-size:14px; letter-spacing:1px; transform:rotate(-10deg); border:3px solid #fff; box-shadow:0 4px 10px rgba(0,0,0,0.2);">OUT OF STOCK</div>
                </div>` : ''}

                <div class="icons">
                    <a href="#" class="fas fa-heart" title="Save to wishlist" onclick="openSigninModal('wishlist'); return false;"></a>
                    ${isOutOfStock
                        ? `<a class="cart-btn" style="background:#ccc; cursor:not-allowed;">out of stock</a>`
                        : `<a class="cart-btn" href="#" onclick="openSigninModal('order'); return false;">sign in to order</a>`
                    }
                </div>
            </div>
            <div class="product-content">
                <h3>${escapeHtml(p.name)}</h3>
                <p class="desc">${escapeHtml(p.description || '')}</p>
                <div class="price">${priceHTML}</div>
            </div>
        </div>`;
    }).join('');
}

// ==============================
// INIT
// ==============================
document.addEventListener('DOMContentLoaded', () => {
    loadCategoryTabs();
    loadProducts();

    const searchInput = document.getElementById('searchInput');
    const searchClear = document.getElementById('searchClear');

    if (searchInput) {
        searchInput.addEventListener('input', e => {
            searchQuery = e.target.value;
            if (searchClear) searchClear.classList.toggle('show', searchQuery.length > 0);
            applySearchAndSort();
        });
    }
    if (searchClear) {
        searchClear.addEventListener('click', () => {
            searchQuery = '';
            searchInput.value = '';
            searchClear.classList.remove('show');
            applySearchAndSort();
            searchInput.focus();
        });
    }

    const sortSelect = document.getElementById('sortSelect');
    if (sortSelect) {
        sortSelect.addEventListener('change', e => {
            sortMode = e.target.value;
            applySearchAndSort();
        });
    }
});