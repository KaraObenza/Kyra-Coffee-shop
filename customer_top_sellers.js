// Top Sellers for the customer dashboard.
// Renders into #topSellersContainer (the index version, top_sellers.js, only works on the index page).
(function () {
    const container = document.getElementById('topSellersContainer');
    const section = document.getElementById('topSellers');
    if (!container) return;

    const FALLBACK_IMG = './Screenshot_20260304_232812_com_tayasui_sketches_MainActivity-removebg-preview.png';
    const money = (n) => '₱' + Number(n).toFixed(2);
    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, m => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
    }[m]));

    function toast(msg) {
        let t = document.getElementById('tsToast');
        if (!t) {
            t = document.createElement('div');
            t.id = 'tsToast';
            t.className = 'ts-toast';
            document.body.appendChild(t);
        }
        t.textContent = msg;
        t.classList.add('show');
        clearTimeout(t._timer);
        t._timer = setTimeout(() => t.classList.remove('show'), 2000);
    }

    Promise.all([
        fetch('get_top_sellers.php?t=' + Date.now()).then(r => r.json()),
        fetch('get_products.php?category=all').then(r => r.json())
    ])
    .then(([data, products]) => {
        if (!data.ok || !data.items || !data.items.length) {
            if (section) section.style.display = 'none';   // no sales yet: hide the section
            return;
        }

        const findProduct = (item) => {
            const id = item.id ?? item.product_id;
            if (id != null) {
                const byId = products.find(p => Number(p.id) === Number(id));
                if (byId) return byId;
            }
            const nm = String(item.name || '').trim().toLowerCase();
            return products.find(p => String(p.name).trim().toLowerCase() === nm) || null;
        };

        const sub = section && section.querySelector('.ts-sub');
        if (sub) sub.textContent = data.period === 'lastweek' ? 'Best sellers of last week' : 'Best sellers this week';

        const list = data.items.map((item, i) => {
            const p = findProduct(item);
            const name = p ? p.name : item.name;
            const img = (p && p.image_path) || item.image || FALLBACK_IMG;
            const orig = p ? Number(p.price) : 0;
            const disc = p ? (Number(p.discount_percent) || 0) : 0;
            const finalPrice = disc > 0 ? orig - (orig * disc / 100) : orig;
            return { id: p ? Number(p.id) : null, name, img, orig, disc, finalPrice, hasProduct: !!p, rank: i + 1 };
        });

        container.innerHTML = list.map((it, i) => `
            <div class="ts-card ${i === 0 ? 'first' : ''}">
                <span class="ts-rank">No. ${it.rank}</span>
                ${it.disc > 0 ? `<span class="ts-discount">-${it.disc}%</span>` : ''}
                <img src="${esc(it.img)}" alt="${esc(it.name)}" onerror="this.onerror=null;this.src='${FALLBACK_IMG}'">
                <h3>${esc(it.name)}</h3>
                ${it.hasProduct ? `
                    <div class="ts-price">${money(it.finalPrice)}${it.disc > 0 ? ` <s>${money(it.orig)}</s>` : ''}</div>
                    <button type="button" class="ts-add" data-index="${i}"><i class='bx bx-cart-add'></i> Add to Cart</button>
                ` : `<a href="menu.html" class="ts-add ts-view">View in Menu</a>`}
            </div>`).join('');

        container.addEventListener('click', (e) => {
            const btn = e.target.closest('.ts-add[data-index]');
            if (!btn) return;
            const it = list[Number(btn.dataset.index)];
            if (!it || !it.hasProduct) return;

            const cart = JSON.parse(localStorage.getItem('kylyn_cart') || '[]');
            const existing = cart.find(c => String(c.productId) === String(it.id) && c.size === 'Standard' && !c.custom);
            if (existing) {
                existing.qty = (existing.qty || 1) + 1;
                existing.totalPrice = existing.unitPrice * existing.qty;
            } else {
                cart.push({
                    productId: it.id,
                    name: it.name,
                    image: it.img,
                    size: 'Standard',
                    serving: null,
                    sugar: null,
                    addons: [],
                    qty: 1,
                    unitPrice: it.finalPrice,
                    totalPrice: it.finalPrice
                });
            }
            localStorage.setItem('kylyn_cart', JSON.stringify(cart));
            if (typeof updateCartBadgeHeader === 'function') updateCartBadgeHeader();
            toast(it.name + ' added to cart!');
        });
    })
    .catch(err => {
        console.log('Top sellers error:', err);
        if (section) section.style.display = 'none';
    });
})();