// ==============================
// KYLIN CAFE - MENU JS
// ==============================

let cart = JSON.parse(localStorage.getItem('kylyn_cart') || '[]');
let allAddons = [];
let currentProduct = null;
let czState = { size: null, serving: null, sugar: null, qty: 1, addons: [] };

let searchQuery = '';
let sortMode = 'default';

const params = new URLSearchParams(window.location.search);
let currentCategory = params.get('category') || 'all';

if (currentCategory.toLowerCase() === 'all') {
    currentCategory = 'all';
}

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
            a.href = 'menu.html?category=' + encodeURIComponent(name);
            a.textContent = name;
            tabs.insertBefore(a, promoTab); // laging huli ang Promos
        });
    } catch (err) {
        console.error('Categories Error:', err);
    }

    highlightActiveTab();
}

const titleEl = document.getElementById('menuTitle');
if (titleEl) {
    titleEl.textContent = currentCategory === 'all' ? "Full Menu" : currentCategory + " Menu";
}

// ==============================
// SUGAR (always cc) - tied to the Sugar Syrup ingredient in Inventory
// ==============================
// The amount the customer picks is always in cc (base unit: 1 cc = 1 ml = 1 g).
// The server converts it to the inventory unit (kilos, liters, etc.) when deducting.
const SUGAR_DEFAULTS = { 'X-Small': 5, 'Small': 10, 'Medium': 20, 'Large': 30 };
const SUGAR_LIMITS   = { 'X-Small': 5, 'Small': 10, 'Medium': 20, 'Large': 30 };
const SUGAR_MAX_DEFAULT = 50;

// From get_products.php: { id, name, available (cc), max, unit, is_syrup } or null if no Sugar in inventory
function getSugarInfo() { return window.sugarInfo || null; }

// Unit label shown next to the sugar value (default: cc)
function sugarUnit() {
    const info = getSugarInfo();
    return (info && info.unit) ? info.unit : 'cc';
}

// Slider cap from the server
function sugarMaxCap() {
    const info = getSugarInfo();
    return (info && info.max) ? parseFloat(info.max) : SUGAR_MAX_DEFAULT;
}

// How much sugar is already in the cart (numeric only; legacy "50%" strings are ignored)
function sugarUsedInCart(skipIndex = -1) {
    return cart.reduce((sum, item, i) => {
        if (i === skipIndex || typeof item.sugar !== 'number') return sum;
        return sum + item.sugar * item.qty;
    }, 0);
}

function sugarLeft(skipIndex = -1) {
    const info = getSugarInfo();
    if (!info) return Infinity;
    return Math.max(0, info.available - sugarUsedInCart(skipIndex));
}

// Maximum cc per drink for the given quantity and size
function maxSugarPerDrink(qty, size) {
    // 1. Hard limit based on size
    let sizeLimit = SUGAR_MAX_DEFAULT;
    if (size && SUGAR_LIMITS[size]) {
        sizeLimit = SUGAR_LIMITS[size];
    }

    // 2. Limit based on remaining stock
    const left = sugarLeft();
    const cap = sugarMaxCap();

    let availableLimit = cap;
    if (left !== Infinity) {
        availableLimit = Math.min(cap, Math.floor(left / Math.max(1, qty) + 0.000001));
    }

    // 3. Use the smaller of the two
    return Math.min(sizeLimit, availableLimit);
}

function isSugarVisible() {
    const g = document.getElementById('group-sugar');
    return !!g && g.style.display !== 'none';
}

function updateSugarUI() {
    const range = document.getElementById('sugarRange');
    if (!range) return;
    range.value = czState.sugar ?? 0;
    document.getElementById('sugarVal').textContent = (czState.sugar ?? 0) + sugarUnit();
}

function setSugar(amount, size) {
    const max = maxSugarPerDrink(czState.qty, size);
    const range = document.getElementById('sugarRange');
    if (range) range.max = max;

    // Make sure the value does not exceed the max
    czState.sugar = Math.max(0, Math.min(amount, max));
    updateSugarUI();

    const unit = sugarUnit();
    const rec = SUGAR_DEFAULTS[size];
    const hardLimit = SUGAR_LIMITS[size] || SUGAR_MAX_DEFAULT;

    let hint = rec != null ? `Recommended for ${size}: ${rec}${unit}` : '';
    if (max < hardLimit) {
        hint += (hint ? ' • ' : '') + `Limited sugar stock (max ${max}${unit})`;
    } else if (hardLimit) {
        hint += (hint ? ' • ' : '') + `Max ${hardLimit}${unit} for ${size}`;
    }
    document.getElementById('sugarHint').textContent = hint;
}

// Call this when the quantity changes (so we don't go over stock)
function refreshSugarLimit() {
    if (!isSugarVisible() || !getSugarInfo()) return;
    const max = maxSugarPerDrink(czState.qty, czState.size);
    const range = document.getElementById('sugarRange');
    if (range) range.max = max;
    if (czState.sugar !== null && czState.sugar > max) {
        czState.sugar = max;
        updateSugarUI();
        notifyMsg('Size Limit', `Only up to ${max}${sugarUnit()} of sugar is allowed for this size and quantity.`);
    }
}

function notifyMsg(title, msg) {
    if (typeof showNotification === 'function') showNotification('warning', title, msg);
    else alert(msg);
}

// ==============================
// SIZES: only sizes with a price appear in the menu
// ==============================
const SIZE_DEFS = [
    { name: 'X-Small', field: 'price_xsmall' },
    { name: 'Small',   field: 'price_small' },
    { name: 'Medium',  field: 'price_medium' },
    { name: 'Large',   field: 'price_large' }
];

// List of sizes that have a price (original price, before discount)
function getAvailableSizes(p) {
    const list = SIZE_DEFS
        .filter(s => parseFloat(p[s.field]) > 0)
        .map(s => ({ name: s.name, price: parseFloat(p[s.field]) }));

    // No size price set (legacy product): only 'Small' at the base price
    if (list.length === 0) list.push({ name: 'Small', price: parseFloat(p.price) || 0 });
    return list;
}

function applyDiscount(price, p) {
    const disc = parseFloat(p.discount_percent) || 0;
    return disc > 0 ? price - (price * (disc / 100)) : price;
}

// Price of the selected size (already discounted). If none selected, the first size.
function getUnitBase(p, size) {
    if (size === 'Standard') return applyDiscount(parseFloat(p.price) || 0, p);
    const sizes = getAvailableSizes(p);
    const found = sizes.find(s => s.name === size) || sizes[0];
    return applyDiscount(found.price, p);
}

// ==============================
// STOCK LIMIT (per size, minus what is already in the cart)
// ==============================
function sizeKey(p, size) {
    return (!size || size === 'Standard') ? getAvailableSizes(p)[0].name : size;
}

// How many more can be added. skipIndex = cart item not counted
function getRemaining(p, size, skipIndex = -1) {
    const need = (p.size_recipes && p.size_recipes[sizeKey(p, size)]) || [];
    if (need.length === 0) return 0;

    // Ingredients already used by cart items (shared across other sizes and products)
    const used = {};
    cart.forEach((item, i) => {
        if (i === skipIndex) return;
        const prod = (window.productList || []).find(x => String(x.id) === String(item.productId));
        if (!prod || !prod.size_recipes) return;
        (prod.size_recipes[sizeKey(prod, item.size)] || []).forEach(r => {
            used[r.id] = (used[r.id] || 0) + r.amount * item.qty;
        });
    });

    const remainders = need.map(r => Math.floor((r.stock - (used[r.id] || 0)) / r.amount + 0.000001));
    return Math.max(0, Math.min(...remainders));
}

function notifyLimit(left) {
    const msg = left > 0
        ? `You can only order up to ${left} more.`
        : 'Cannot add any more, you have reached the available stock.';
    if (typeof showNotification === 'function') showNotification('warning', 'Limited Stock', msg);
    else alert(msg);
}

async function loadAddons(categoryName) {
    try {
        let url = 'get_addons.php';
        if (categoryName && categoryName !== 'all' && categoryName !== 'Promos') {
            url += '?category=' + encodeURIComponent(categoryName);
        }
        const res = await fetch(url);
        const data = await res.json();
        return Array.isArray(data) ? data : [];
    } catch (e) {
        console.log("Error loading addons:", e);
        return [];
    }
}

async function loadProducts() {
    const grid = document.getElementById('menuGrid');
    if (!grid) return;

    grid.innerHTML = '<p style="text-align:center; width:100%; font-size: 1.2rem; color: #777;">Loading menu...</p>';

    try {
        // Fetch all products so stock counts in the cart are accurate
        const res = await fetch('get_products.php?category=all', { cache: 'no-store' });
        const products = await res.json();

        if (!products || products.length === 0) {
            grid.innerHTML = '<p style="text-align:center; width:100%; font-size: 1.2rem; color: #777;">No products available.</p>';
            return;
        }

        window.productList = products;
        // Sugar stock (same for all products)
        const withSugar = products.find(p => p.sugar_info);
        window.sugarInfo = withSugar ? withSugar.sugar_info : null;

        applySearchAndSort();
        renderCart();
    } catch (err) {
        console.error('Error:', err);
        grid.innerHTML = '<p style="text-align:center; width:100%; font-size: 1.2rem; color: #e74c3c;">Error loading menu. Please check database.</p>';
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
        case 'name-asc': filtered.sort((a, b) => (a.name || '').localeCompare(b.name || '')); break;
        case 'name-desc': filtered.sort((a, b) => (b.name || '').localeCompare(a.name || '')); break;
        case 'price-asc': filtered.sort((a, b) => getFinalPrice(a) - getFinalPrice(b)); break;
        case 'price-desc': filtered.sort((a, b) => getFinalPrice(b) - getFinalPrice(a)); break;
        case 'discount': filtered.sort((a, b) => (b.discount_percent || 0) - (a.discount_percent || 0)); break;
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

function getFinalPrice(p) {
    const base = parseFloat(p.price) || 0;
    const disc = parseFloat(p.discount_percent) || 0;
    return disc > 0 ? base * (1 - disc / 100) : base;
}

function escapeHtml(str) {
    return String(str).replace(/[&<>"']/g, m => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
    }[m]));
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
            </div>
        `;
        return;
    }

    grid.innerHTML = products.map((p) => {
        const imgSrc = p.image_path ? p.image_path : 'Screenshot_20260304_232812_com_tayasui_sketches_MainActivity-removebg-preview.png';
        let discountHTML = '';
        let priceHTML = `₱${parseFloat(p.price).toFixed(2)}`;

        if (p.discount_percent > 0) {
            discountHTML = `<span class="discount">-${p.discount_percent}%</span>`;
            let discountedPrice = p.price - (p.price * (p.discount_percent / 100));
            priceHTML = `<span>₱${parseFloat(p.price).toFixed(2)}</span> ₱${discountedPrice.toFixed(2)}`;
        }

        const originalIndex = window.productList.indexOf(p);
        const isOutOfStock = parseInt(p.is_available) === 0;

        return `
        <div class="product-box" style="${isOutOfStock ? 'opacity: 0.8;' : ''}">
            ${discountHTML}
            <div class="image" style="position: relative;">
                <img src="${imgSrc}" alt="${escapeHtml(p.name)}">

                ${isOutOfStock ? `
                <div style="position: absolute; top: 0; left: 0; width: 100%; height: 100%; background: rgba(255,255,255,0.6); display: flex; align-items: center; justify-content: center; z-index: 10;">
                    <div style="background: #e74c3c; color: #fff; padding: 8px 16px; border-radius: 6px; font-weight: bold; font-size: 14px; letter-spacing: 1px; transform: rotate(-10deg); border: 3px solid #fff; box-shadow: 0 4px 10px rgba(0,0,0,0.2);">
                        OUT OF STOCK
                    </div>
                </div>
                ` : ''}

                <div class="icons">
                    <a href="#" class="fas fa-heart wishlist-btn" data-id="${p.id}" onclick="addToWishlist(${p.id}, this); return false;"></a>
                    ${isOutOfStock
                        ? `<a class="cart-btn" style="background: #ccc; cursor: not-allowed;">out of stock</a>`
                        : `<a class="cart-btn" onclick="openCustomize(${originalIndex})">add to cart</a>`
                    }
                </div>
            </div>
            <div class="product-content">
                <h3>${escapeHtml(p.name)}</h3>
                <p class="desc">${escapeHtml(p.description || '')}</p>
                <div class="price">${priceHTML}</div>
            </div>
        </div>
        `;
    }).join('');
}

async function openCustomize(index) {
    try {
        currentProduct = window.productList[index];
        if (!currentProduct) {
            if (typeof showNotification === 'function') showNotification('error', 'Error', 'Product not found.');
            else alert('Product not found.');
            return;
        }

        if (parseInt(currentProduct.is_available) === 0) {
            if (typeof showNotification === 'function') {
                showNotification('warning', 'Out of Stock', 'Sorry, this product is currently out of stock.');
            } else {
                alert('Out of Stock!');
            }
            return;
        }

        czState = { size: null, serving: null, sugar: null, qty: 1, addons: [] };

        document.getElementById('czImg').src = currentProduct.image_path || 'Screenshot_20260304_232812_com_tayasui_sketches_MainActivity-removebg-preview.png';
        document.getElementById('czName').textContent = currentProduct.name;
        document.getElementById('czDesc').textContent = currentProduct.description || '';
        document.getElementById('czQty').textContent = '1';

        document.querySelectorAll('.cz-btn').forEach(b => b.classList.remove('active'));

        // SIZE BUTTONS: only sizes that have a price
        const sizes = getAvailableSizes(currentProduct);
        const sizeOptions = document.querySelector('#group-size .cz-options');
        if (sizeOptions) {
            sizeOptions.innerHTML = sizes.map(s => {
                const left = getRemaining(currentProduct, s.name);
                return `
                <button class="cz-btn" ${left <= 0 ? 'disabled style="opacity:0.45; cursor:not-allowed;"' : ''} onclick="selectOption(this, '${s.name}')">${s.name}<br><small>₱${applyDiscount(s.price, currentProduct).toFixed(2)}</small><br><small>${left > 0 ? left + ' left' : 'Out of stock'}</small></button>
                `;
            }).join('');
        }

        // Nothing left (already in the cart) - still open the modal so the user can see it
        if (sizes.every(s => getRemaining(currentProduct, s.name) <= 0)) {
            notifyLimit(0);
        }

        const firstOk = sizes.find(s => getRemaining(currentProduct, s.name) > 0) || sizes[0];
        if (firstOk) {
            document.getElementById('czPrice').textContent = `₱${getUnitBase(currentProduct, firstOk.name).toFixed(2)}`;
        }

        const type = (currentProduct.category || '').toLowerCase();
        const isCoffee = type.includes('coffee');
        const isMilkTeaOrFruitTea = type.includes('milk') || type.includes('fruit');
        const isSnackOrFood = type.includes('snack') || type.includes('food');

        if (isCoffee) {
            document.getElementById('group-serving').style.display = 'block';
        } else {
            document.getElementById('group-serving').style.display = 'none';
            czState.serving = 'Iced';
        }

        const hasSizePrice = SIZE_DEFS.some(s => parseFloat(currentProduct[s.field]) > 0);

        if (isCoffee || isMilkTeaOrFruitTea || isSnackOrFood || hasSizePrice) {
            document.getElementById('group-size').style.display = 'block';
        } else {
            document.getElementById('group-size').style.display = 'none';
            czState.size = 'Standard';
        }

        // SUGAR SLIDER (cc) - only shown if a Sugar ingredient exists in inventory
        if (isMilkTeaOrFruitTea && getSugarInfo()) {
            document.getElementById('group-sugar').style.display = 'block';
            const defaultSize = firstOk ? firstOk.name : 'Small';
            setSugar(SUGAR_DEFAULTS[defaultSize] ?? 10, defaultSize);
        } else {
            document.getElementById('group-sugar').style.display = 'none';
            czState.sugar = null;
        }

        const addonGroup = document.getElementById('addonsContainer').parentElement;
        const addonsContainer = document.getElementById('addonsContainer');
        addonsContainer.innerHTML = '<p style="font-size:12px; color:#999;">Loading add-ons...</p>';
        if (addonGroup) addonGroup.style.display = 'block';

        let addonCategory = currentProduct.category || (currentCategory !== 'all' ? currentCategory : '');

        const addons = await loadAddons(addonCategory);
        allAddons = addons;

        if (addons.length > 0) {
            if (addonGroup) addonGroup.style.display = 'block';
            addonsContainer.innerHTML = '';
            addons.forEach(a => {
                addonsContainer.innerHTML += `
                    <div class="addon-item" onclick="toggleAddon(this, ${a.id}, '${a.name.replace(/'/g, "\\'")}', ${a.price})">
                        <span>${escapeHtml(a.name)}</span>
                        <small>+₱${parseFloat(a.price).toFixed(2)}</small>
                    </div>
                `;
            });
        } else {
            if (addonGroup) addonGroup.style.display = 'none';
        }

        updateCzTotal();
        document.getElementById('customizeModal').classList.add('active');
    } catch (err) {
        console.error('openCustomize Error:', err);
        if (typeof showNotification === 'function') showNotification('error', 'Error', 'Could not open customization. Please try again.');
        else alert('Error: ' + err.message);
    }
}

function closeCustomize() { document.getElementById('customizeModal').classList.remove('active'); }

function selectOption(btn, value) {
    const parent = btn.parentElement;
    parent.querySelectorAll('.cz-btn').forEach(b => b.classList.remove('active'));
    btn.classList.add('active');

    if (parent.parentElement.id === 'group-size') {
        czState.size = value;
        // Lower the quantity if it exceeds the selected size's stock
        const left = getRemaining(currentProduct, value);
        if (czState.qty > left) {
            czState.qty = Math.max(1, left);
            document.getElementById('czQty').textContent = czState.qty;
            notifyLimit(left);
        }
        // Price of the selected size (already discounted)
        document.getElementById('czPrice').textContent = `₱${getUnitBase(currentProduct, value).toFixed(2)}`;

        // Auto-set the sugar slider per size (X-Small 5, Small 10, Medium 20, Large 30)
        if (isSugarVisible() && getSugarInfo()) {
            setSugar(SUGAR_DEFAULTS[value] ?? 10, value);
        }

    } else if (parent.parentElement.id === 'group-serving') {
        czState.serving = value;
    }

    updateCzTotal();
}

function toggleAddon(el, id, name, price) {
    el.classList.toggle('active');
    const index = czState.addons.findIndex(a => a.id === id);
    if (index > -1) {
        czState.addons.splice(index, 1);
    } else {
        czState.addons.push({ id, name, price });
    }
    updateCzTotal();
}

function changeCzQty(delta) {
    if (delta > 0) {
        // If no size is selected yet, base the limit on the size with the most stock
        const left = czState.size
            ? getRemaining(currentProduct, czState.size)
            : Math.max(...getAvailableSizes(currentProduct).map(s => getRemaining(currentProduct, s.name)));
        if (czState.qty + delta > left) return notifyLimit(left);
    }
    czState.qty = Math.max(1, czState.qty + delta);
    document.getElementById('czQty').textContent = czState.qty;
    refreshSugarLimit();
    updateCzTotal();
}

function updateCzTotal() {
    const basePrice = getUnitBase(currentProduct, czState.size);
    const addonTotal = czState.addons.reduce((sum, a) => sum + parseFloat(a.price), 0);
    const total = (basePrice + addonTotal) * czState.qty;

    document.getElementById('czTotal').textContent = total.toFixed(2);
}

function confirmAddToCart() {
    if (!currentProduct) return;

    const type = (currentProduct.category || '').toLowerCase();
    const isCoffee = type.includes('coffee');
    const isMilkTeaOrFruitTea = type.includes('milk') || type.includes('fruit');
    const isSnackOrFood = type.includes('snack') || type.includes('food');
    const hasSugar = isMilkTeaOrFruitTea && !!getSugarInfo();

    if (isCoffee && !czState.serving) {
        if (typeof showNotification === 'function') showNotification('warning', 'Warning!', 'Please select if you want it Iced or Hot.');
        else alert('Please select Iced or Hot.');
        return;
    }

    const hasSizePrice = SIZE_DEFS.some(s => parseFloat(currentProduct[s.field]) > 0);

    if ((isCoffee || isMilkTeaOrFruitTea || isSnackOrFood || hasSizePrice) && !czState.size) {
        if (typeof showNotification === 'function') showNotification('warning', 'Warning!', 'Please select a size.');
        else alert('Please select a size.');
        return;
    }

    if (hasSugar && czState.sugar === null) {
        if (typeof showNotification === 'function') showNotification('warning', 'Warning!', 'Please set your sugar amount.');
        else alert('Please set your sugar amount.');
        return;
    }

    const left = getRemaining(currentProduct, czState.size);
    if (czState.qty > left) return notifyLimit(left);

    // Sugar stock check (cc x qty)
    if (hasSugar && czState.sugar * czState.qty > sugarLeft() + 0.000001) {
        return notifyMsg('Limited Stock', `Not enough sugar stock for ${czState.sugar}${sugarUnit()} × ${czState.qty}.`);
    }

    // Price of the selected size (already discounted)
    const basePrice = getUnitBase(currentProduct, czState.size);

    const addonTotal = czState.addons.reduce((sum, a) => sum + parseFloat(a.price), 0);
    const unitPrice = basePrice + addonTotal;
    const totalPrice = unitPrice * czState.qty;

    cart.push({
        productId: currentProduct.id,
        name: currentProduct.name,
        image: currentProduct.image_path || 'Screenshot_20260304_232812_com_tayasui_sketches_MainActivity-removebg-preview.png',
        size: czState.size || null,
        serving: czState.serving || null,
        sugar: hasSugar ? czState.sugar : null,   // cc (number), can be 0
        addons: [...czState.addons],
        qty: czState.qty,
        unitPrice: unitPrice,
        totalPrice: totalPrice
    });

    localStorage.setItem('kylyn_cart', JSON.stringify(cart));
    closeCustomize();

    renderCart();
    openCart();
    updateCartBadge();
}

function updateCartBadge() {
    const badge = document.getElementById('cartBadge');
    if (badge) {
        const count = cart.reduce((sum, item) => sum + item.qty, 0);
        badge.textContent = count;
        badge.style.display = count > 0 ? 'flex' : 'none';
    }
}

async function addToWishlist(productId, element) {
    try {
        const formData = new FormData();
        formData.append('product_id', productId);

        const res = await fetch('add_to_wishlist.php', { method: 'POST', body: formData });
        const data = await res.json();

        if (data.status === 'error') {
            if (typeof showNotification === 'function') showNotification('error', 'Oops!', data.message || 'Please login first.');
            else alert(data.message || 'Please login first.');
            return;
        }

        if (element) {
            if (data.status === 'added') element.style.color = '#e74c3c';
            else element.style.color = '';
        }

        await updateWishlistBadge();

        if (typeof showNotification === 'function') showNotification('success', 'Wishlist', data.message);
    } catch (err) {
        console.error('Wishlist Error:', err);
        if (typeof showNotification === 'function') showNotification('error', 'Error', 'Failed to connect to server.');
    }
}

function renderCart() {
    const cartItemsDiv = document.getElementById('cartItems');
    const cartFooter = document.getElementById('cartFooter');
    const cartTotalEl = document.getElementById('cartTotal');

    if (!cartItemsDiv) return;

    if (cart.length === 0) {
        cartItemsDiv.innerHTML = '<p class="cart-empty">Your cart is empty.</p>';
        if (cartFooter) cartFooter.style.display = 'none';
        return;
    }

    if (cartFooter) cartFooter.style.display = 'block';

    let total = 0;
    cartItemsDiv.innerHTML = cart.map((item, index) => {
        total += item.totalPrice;
        const addonsText = item.addons.length > 0 ? item.addons.map(a => a.name).join(', ') : 'No add-ons';

        let details = [];
        if (item.size && item.size !== 'Standard') details.push(item.size);
        if (item.serving) details.push(item.serving);
        // Sugar: numeric uses the unit (cc); legacy string stays as-is
        if (typeof item.sugar === 'number') details.push(item.sugar + sugarUnit() + ' sugar');
        else if (item.sugar) details.push(item.sugar);

        let detailsText = details.length > 0 ? details.join(' • ') : 'Standard';

        return `
            <div class="cart-item">
                <div class="cart-item-info">
                    <strong>${item.name}</strong>
                    <span>${detailsText}</span><br>
                    <span style="font-size: 10px; color: #999;">${addonsText}</span>
                </div>
                <div class="cart-item-qty">
                    <button onclick="updateCartQty(${index}, -1)">−</button>
                    <span>${item.qty}</span>
                    <button onclick="updateCartQty(${index}, 1)">+</button>
                </div>
                <div class="cart-item-sub">₱${item.totalPrice.toFixed(2)}</div>
                <button class="cart-item-remove" onclick="removeCartItem(${index})"><i class='bx bx-trash'></i></button>
            </div>
        `;
    }).join('');

    if (cartTotalEl) cartTotalEl.textContent = `₱${total.toFixed(2)}`;
}

function updateCartQty(index, delta) {
    if (delta > 0) {
        const item = cart[index];
        const prod = (window.productList || []).find(x => String(x.id) === String(item.productId));
        const max = prod ? getRemaining(prod, item.size, index) : 0;
        if (item.qty + delta > max) return notifyLimit(max);

        // Sugar stock check
        if (typeof item.sugar === 'number' && getSugarInfo()) {
            if (item.sugar * (item.qty + delta) > sugarLeft(index) + 0.000001) {
                return notifyMsg('Limited Stock', 'Not enough sugar stock to add more of this item.');
            }
        }
    }
    cart[index].qty += delta;
    if (cart[index].qty <= 0) cart.splice(index, 1);
    else cart[index].totalPrice = cart[index].unitPrice * cart[index].qty;

    localStorage.setItem('kylyn_cart', JSON.stringify(cart));
    renderCart();
    updateCartBadge();
}

function removeCartItem(index) {
    cart.splice(index, 1);
    localStorage.setItem('kylyn_cart', JSON.stringify(cart));
    renderCart();
    updateCartBadge();
}

function openCart() {
    const cartModal = document.getElementById('cartModal');
    if (cartModal) cartModal.classList.add('active');
    renderCart();
}

function closeCart() {
    const cartModal = document.getElementById('cartModal');
    if (cartModal) cartModal.classList.remove('active');
}

// Wishlist badge in the navbar
async function updateWishlistBadge() {
    try {
        const res = await fetch('get_wishlist.php', { cache: 'no-store' });
        const items = await res.json();
        const badge = document.getElementById('nav-wish-badge');

        if (badge) {
            if (Array.isArray(items) && items.length > 0) {
                badge.textContent = items.length;
                badge.style.display = 'flex';
            } else {
                badge.style.display = 'none';
            }
        }
    } catch (err) {
        console.error('Wishlist Badge Error:', err);
    }
}

// Unread messages badge
async function updateMessagesBadge() {
    try {
        const res = await fetch('get_unread_count.php');
        const data = await res.json();
        const badge = document.getElementById('msgBadge');

        if (badge) {
            if (data.total > 0) {
                badge.textContent = data.total;
                badge.style.display = 'flex';
            } else {
                badge.style.display = 'none';
            }
        }
    } catch (err) {
        console.error('Messages Badge Error:', err);
    }
}

document.addEventListener('DOMContentLoaded', () => {
    loadCategoryTabs();
    loadProducts();
    renderCart();
    updateCartBadge();
    updateWishlistBadge();
    updateMessagesBadge();

    const searchInput = document.getElementById('searchInput');
    const searchClear = document.getElementById('searchClear');

    if (searchInput) {
        searchInput.addEventListener('input', (e) => {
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
        sortSelect.addEventListener('change', (e) => {
            sortMode = e.target.value;
            applySearchAndSort();
        });
    }

    // SUGAR SLIDER
    const sugarRange = document.getElementById('sugarRange');
    if (sugarRange) {
        sugarRange.addEventListener('input', (e) => {
            czState.sugar = parseInt(e.target.value, 10) || 0;
            document.getElementById('sugarVal').textContent = czState.sugar + sugarUnit();
        });
    }

    const cartCloseBtn = document.getElementById('cartClose');
    if (cartCloseBtn) cartCloseBtn.addEventListener('click', closeCart);

    const checkoutBtn = document.getElementById('checkoutBtn');
    if (checkoutBtn) {
        checkoutBtn.addEventListener('click', () => {
            if (cart.length === 0) return alert('Cart is empty!');
            window.location.href = 'checkout.php';
        });
    }

    window.addEventListener('storage', (e) => {
        if (e.key === 'kylyn_cart') {
            cart = JSON.parse(e.newValue || '[]');
            updateCartBadge();
        }
    });

    // AUTO-REFRESH MESSAGES BADGE EVERY 10 SECONDS
    setInterval(updateMessagesBadge, 10000);
});