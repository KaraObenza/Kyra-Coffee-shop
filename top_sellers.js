// Top Sellers section sa index: kusang lumalabas sa itaas ng "Latest Products"
(function () {
    const productSection = document.getElementById('product');
    if (!productSection) return;

    const FALLBACK_IMG = './Screenshot_20260304_232812_com_tayasui_sketches_MainActivity-removebg-preview.png';
    const money = (n) => '₱' + Number(n).toFixed(2);

    // Ginagamit ng section ang class na "product" kaya sakop na siya ng CSS ng Latest Products
    // (card, hover, price, discount). Dito lang ang dagdag na ayos para sa Top Sellers.
    const style = document.createElement('style');
    style.textContent = `
        .product.ts-section { padding: 4rem 9%; background: #fff; }
        .ts-note { text-align: center; color: #999; font-size: 1.5rem; margin: -1rem 0 3rem; text-transform: none; }

        /* Rank badge */
        .ts-section .product-box .ts-rank {
            position: absolute; top: 1.2rem; right: 1.2rem; z-index: 2;
            background: #333; color: #fff; font-size: 1.4rem; font-weight: 700;
            padding: .5rem 1.4rem; border-radius: 5rem; box-shadow: 0 .3rem .8rem rgba(0,0,0,.25);
        }
        .product.ts-section .product-container .product-box.first { border-color: #CEB180; }
        .ts-section .product-box.first .ts-rank { background: #CEB180; color: #fff; }

        /* Picture */
        .product.ts-section .product-container .product-box .image img {
            max-width: 100%; height: 30rem; object-fit: contain;
        }

        /* Hover: heart + add to cart lang */
        .product.ts-section .product-container .product-box .image .icons .fa-heart {
            flex: 0 0 6rem; width: 6rem;
        }
        .product.ts-section .product-container .product-box .image .icons .cart-btn {
            flex: 1; width: auto; border-right: none;
            font-size: 1.6rem; font-weight: 600;
        }

        /* Price */
        .product.ts-section .product-container .product-box .product-content .price {
            font-size: 2.2rem; color: #333;
        }
    `;
    document.head.appendChild(style);

    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, m => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
    }[m]));

    Promise.all([
        fetch('get_top_sellers.php?t=' + Date.now()).then(r => r.json()),
        fetch('get_products.php?category=all').then(r => r.json())
    ])
    .then(([data, products]) => {
        if (!data.ok || !data.items || !data.items.length) return; // walang benta: walang section

        // I-match ang top seller sa totoong product (para makuha ang picture at price)
        const findProduct = (item) => {
            const id = item.id ?? item.product_id;
            if (id != null) {
                const byId = products.find(p => Number(p.id) === Number(id));
                if (byId) return byId;
            }
            const nm = String(item.name || '').trim().toLowerCase();
            return products.find(p => String(p.name).trim().toLowerCase() === nm) || null;
        };

        // 👇 BAGO: totoong product lang ang isasama (tanggal ang "Blueberry (Sugar: 5cc)" at kapareho)
        // Walang doble rin: isang beses lang lalabas ang bawat product.
        const seen = new Set();
        const real = [];
        data.items.forEach(item => {
            const p = findProduct(item);
            if (!p || seen.has(Number(p.id))) return;
            seen.add(Number(p.id));
            real.push({ item, p });
        });

        if (!real.length) return; // walang totoong product: walang section

        const cards = real.map(({ item, p }, i) => {
            const name = p.name;
            const img = p.image_path || item.image || FALLBACK_IMG;

            const orig = Number(p.price);
            const disc = Number(p.discount_percent) || 0;
            const finalPrice = disc > 0 ? orig - (orig * disc / 100) : orig;
            const priceHTML = `
                <div class="price">
                    ${money(finalPrice)}
                    ${disc > 0 ? `<span>${money(orig)}</span>` : ''}
                </div>`;
            const discHTML = disc > 0 ? `<span class="discount">-${disc}%</span>` : '';

            return `
                <div class="product-box ${i === 0 ? 'first' : ''}">
                    <span class="ts-rank">No. ${i + 1}</span>
                    ${discHTML}
                    <div class="image">
                        <img src="${esc(img)}" alt="${esc(name)}"
                             onerror="this.onerror=null;this.src='${FALLBACK_IMG}'">
                        <div class="icons">
                            <a href="#" class="fas fa-heart" data-action="wishlist"></a>
                            <a href="#" class="cart-btn" data-action="cart">add to cart</a>
                        </div>
                    </div>
                    <div class="product-content">
                        <h3>${esc(name)}</h3>
                        ${priceHTML}
                    </div>
                </div>`;
        }).join('');

        const section = document.createElement('section');
        section.className = 'product ts-section';
        section.id = 'topseller';
        section.innerHTML = `
            <h1 class="heading">Top <span>Sellers</span></h1>
            <p class="ts-note">${data.period === 'lastweek'
                ? 'Pinakamabenta noong nakaraang linggo'
                : 'Pinakamabenta ngayong linggo'}</p>
            <div class="product-container">${cards}</div>`;

        productSection.parentNode.insertBefore(section, productSection);

        // Parehong behavior sa Latest Products: popup kapag pinindot (openModal galing sa modal.js)
        section.querySelectorAll('.fa-heart').forEach(el =>
            el.addEventListener('click', e => { e.preventDefault(); openModal('wishlist'); }));
        section.querySelectorAll('.cart-btn').forEach(el =>
            el.addEventListener('click', e => { e.preventDefault(); openModal('cart'); }));
    })
    .catch(err => console.log('Top sellers error:', err));
})();